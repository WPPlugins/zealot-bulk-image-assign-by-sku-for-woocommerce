<?php
/**
 * Remote image ingestion.
 *
 * Pulls images the merchant points us at (a supplier feed, a shared folder, an
 * export bucket) through the cloud and drops them into the media library as
 * ordinary attachments. Nothing here knows about SKUs: once a file lands with
 * its original filename intact, the normal scan → preview → apply flow matches
 * it like any other upload.
 *
 * The cloud does the fetching (validation, size cap, timeout, SSRF guard) so a
 * slow or hostile source can never hold a PHP request open, and it works on
 * hosts that block outbound HTTP.
 *
 * @package Zealot_Bulk_Image_Assign_By_SKU
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Ingest {

	/** The cloud caps a batch at 20; mirror it so we chunk the same way. */
	const BATCH = 20;

	/** Extensions we will write into the media library. */
	const ALLOWED_EXT = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' );

	/**
	 * Ingest one batch of URLs.
	 *
	 * @param string[]           $urls
	 * @param Wpz_Pis_Cloud|null $cloud Injectable for tests.
	 * @return array{imported:int,failed:int,results:array[]}
	 */
	public static function run( array $urls, ?Wpz_Pis_Cloud $cloud = null ): array {
		$cloud = $cloud ?? new Wpz_Pis_Cloud();
		$urls  = array_slice( array_values( array_filter( array_map( 'trim', $urls ) ) ), 0, self::BATCH );

		if ( empty( $urls ) ) {
			return array( 'imported' => 0, 'failed' => 0, 'results' => array() );
		}

		$res = $cloud->ingest_urls( $urls );
		if ( is_wp_error( $res ) ) {
			return self::all_failed( $urls, $res->get_error_message() );
		}
		if ( 200 !== (int) ( $res['status'] ?? 0 ) ) {
			$msg = (string) ( $res['data']['error'] ?? 'The cloud could not fetch these images.' );
			return self::all_failed( $urls, $msg );
		}

		return self::store_rows( is_array( $res['data']['results'] ?? null ) ? $res['data']['results'] : array() );
	}

	/**
	 * Sideload a batch of rows the cloud fetched for us.
	 *
	 * Both sources land here: /ingest for remote URLs and /sftp/pull for a
	 * supplier folder. The cloud deliberately returns the same row shape for
	 * each, so there is one sideload path and one set of behaviours to reason
	 * about, rather than two that drift.
	 *
	 * @param array $rows Rows from the cloud, each { ok, filename, format, data }.
	 * @return array{imported:int,failed:int,results:array[]}
	 */
	public static function store_rows( array $rows ): array {
		$results = array();
		foreach ( $rows as $row ) {
			$results[] = self::store_one( is_array( $row ) ? $row : array() );
		}

		return array(
			'imported' => count( array_filter( $results, static fn( $r ) => ! empty( $r['ok'] ) ) ),
			'failed'   => count( array_filter( $results, static fn( $r ) => empty( $r['ok'] ) ) ),
			'results'  => $results,
		);
	}


	/**
	 * Write one fetched image into the media library.
	 *
	 * @param array $row One entry from the cloud's /ingest response.
	 * @return array
	 */
	private static function store_one( array $row ): array {
		$url = (string) ( $row['url'] ?? '' );
		if ( empty( $row['ok'] ) ) {
			return array( 'url' => $url, 'ok' => false, 'error' => (string) ( $row['error'] ?? 'Could not fetch.' ) );
		}

		$bytes = base64_decode( (string) ( $row['data'] ?? '' ), true );
		if ( false === $bytes || '' === $bytes ) {
			return array( 'url' => $url, 'ok' => false, 'error' => 'Empty image data.' );
		}

		return self::store_bytes( $url, (string) ( $row['filename'] ?? '' ), $bytes, (string) ( $row['format'] ?? '' ) );
	}

	/**
	 * Write fetched bytes into the media library.
	 *
	 * The shared tail of every import path. The cloud URL fetch and the SFTP
	 * pull differ only in how they obtain bytes; everything that decides how an
	 * image ends up matchable — filename safety, dedup, the meta the matcher
	 * reads — has to behave identically or the two sources would quietly match
	 * differently.
	 *
	 * @param string $source_id    Where it came from: an http(s) URL, or an
	 *                             sftp:// identifier. Stored as the dedup key.
	 * @param string $raw_filename Remote name; carries the SKU.
	 * @param string $bytes        Raw image data.
	 * @param string $format       Content type or format hint, used only when
	 *                             the name has no usable extension.
	 */
	public static function store_bytes( string $source_id, string $raw_filename, string $bytes, string $format = '' ): array {
		// The filename is the whole point — it carries the SKU. Keep it, but run
		// it through WordPress's sanitizer and make sure the extension is one we
		// allow (never trust a remote path).
		$filename = self::safe_filename( $raw_filename, $format );
		if ( '' === $filename ) {
			return array( 'url' => $source_id, 'ok' => false, 'error' => 'Unsupported file type.' );
		}

		// Skip anything we already pulled from this exact source, so re-running
		// a list — or a nightly folder sweep — doesn't fill the library with
		// duplicates.
		$existing = self::find_by_source( $source_id );
		if ( $existing ) {
			return array( 'url' => $source_id, 'ok' => true, 'id' => $existing, 'skipped' => true, 'filename' => $filename );
		}

		$upload = wp_upload_bits( $filename, null, $bytes );
		if ( ! empty( $upload['error'] ) ) {
			return array( 'url' => $source_id, 'ok' => false, 'error' => (string) $upload['error'] );
		}

		$type = wp_check_filetype( $upload['file'] );
		if ( empty( $type['type'] ) || 0 !== strpos( (string) $type['type'], 'image/' ) ) {
			wp_delete_file( $upload['file'] );
			return array( 'url' => $source_id, 'ok' => false, 'error' => 'Not an image.' );
		}

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => $type['type'],
				'post_title'     => sanitize_text_field( pathinfo( $filename, PATHINFO_FILENAME ) ),
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$upload['file']
		);
		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			wp_delete_file( $upload['file'] );
			return array( 'url' => $source_id, 'ok' => false, 'error' => 'Could not create the attachment.' );
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		$meta = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
		if ( is_array( $meta ) ) {
			wp_update_attachment_metadata( $attachment_id, $meta );
		}

		// Record the original upload name for the matcher (the same meta the
		// upload-capture hook writes), plus where it came from, so a second run
		// of the same list is a no-op.
		update_post_meta( $attachment_id, '_wpz_pis_source_filename', $filename );
		update_post_meta( $attachment_id, '_wpz_pis_source_url', self::store_source_id( $source_id ) );

		return array( 'url' => $source_id, 'ok' => true, 'id' => (int) $attachment_id, 'filename' => $filename );
	}

	/**
	 * Normalize a source identifier for storage and lookup.
	 *
	 * esc_url_raw() strips the sftp:// scheme unless it is whitelisted, which
	 * would collapse every SFTP file to the same key and break dedup. Rather
	 * than widen the global allowed-protocols list for every plugin on the
	 * site, sanitize the two shapes we actually store on their own terms.
	 */
	private static function store_source_id( string $source_id ): string {
		if ( 0 === strpos( $source_id, 'sftp://' ) ) {
			return sanitize_text_field( $source_id );
		}
		return esc_url_raw( $source_id );
	}

	/** Existing attachment previously ingested from this source, if any. */
	private static function find_by_source( string $url ): int {
		if ( '' === $url ) {
			return 0;
		}
		// Must normalize exactly as store_bytes() did, or nothing ever matches
		// and every sweep re-imports the whole folder.
		$key = self::store_source_id( $url );
		if ( '' === $key ) {
			return 0;
		}
		$found = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => false,
				'meta_key'         => '_wpz_pis_source_url',   // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $key,                     // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return $found ? (int) $found[0] : 0;
	}

	/**
	 * A safe, SKU-preserving filename. Falls back to the content type when the
	 * source URL has no usable extension (common with CDN/download links).
	 */
	private static function safe_filename( string $raw, string $content_type ): string {
		$name = sanitize_file_name( wp_basename( $raw ) );
		$ext  = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );

		if ( ! in_array( $ext, self::ALLOWED_EXT, true ) ) {
			$from_type = Wpz_Pis_Optimizer::ext_from_format( $content_type );
			if ( '' === $from_type ) {
				return '';
			}
			$stem = trim( (string) pathinfo( $name, PATHINFO_FILENAME ) );
			if ( '' === $stem ) {
				return '';
			}
			$name = $stem . '.' . $from_type;
		}
		return $name;
	}

	/** Uniform failure rows when the whole batch could not be fetched. */
	private static function all_failed( array $urls, string $error ): array {
		$results = array();
		foreach ( $urls as $u ) {
			$results[] = array( 'url' => $u, 'ok' => false, 'error' => $error );
		}
		return array( 'imported' => 0, 'failed' => count( $results ), 'results' => $results );
	}
}
