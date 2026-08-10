<?php
/**
 * Records each attachment's ORIGINAL upload filename as post meta
 * (`_wpz_pis_source_filename`) at upload time.
 *
 * Why: matching keys off the filename, but WordPress rewrites it after upload
 * (sanitizing, adding `-1` on collisions, `-scaled` on big images). Capturing
 * the raw name the user chose — before any of that — gives the matcher a
 * first-class, exact key that survives every later transformation, including
 * re-optimization by Imagify/ShortPixel/etc. This is the single biggest
 * reliability edge over competitors, which only ever see the mangled name.
 *
 * The WordPress media uploader sends ONE file per request, so a per-request
 * static reliably pairs the raw name (seen in sanitize_file_name) with the
 * attachment created moments later (add_attachment).
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Upload_Capture {

	const META_KEY = '_wpz_pis_source_filename';

	/** Raw filename seen for the file being processed this request. */
	private static $raw_name = null;

	public static function init(): void {
		add_filter( 'sanitize_file_name', array( __CLASS__, 'remember_raw_name' ), 1, 2 );
		add_action( 'add_attachment', array( __CLASS__, 'store_on_attachment' ) );
	}

	/**
	 * Capture the raw filename before WordPress sanitizes it. Runs at priority 1
	 * so we see the user's name before other plugins can alter it. Non-mutating.
	 *
	 * @param string $filename     Sanitized name (returned unchanged).
	 * @param string $filename_raw Original name as uploaded.
	 * @return string
	 */
	public static function remember_raw_name( string $filename, string $filename_raw ): string {
		self::$raw_name = $filename_raw;
		return $filename;
	}

	/**
	 * Persist the captured raw name on the new attachment (images only).
	 *
	 * @param int $attachment_id New attachment post ID.
	 */
	public static function store_on_attachment( int $attachment_id ): void {
		if ( null === self::$raw_name ) {
			return;
		}
		$raw            = self::$raw_name;
		self::$raw_name = null;

		if ( 0 !== strpos( (string) get_post_mime_type( $attachment_id ), 'image/' ) ) {
			return;
		}
		update_post_meta( $attachment_id, self::META_KEY, sanitize_text_field( $raw ) );
	}

	/**
	 * Best available "source filename" for an existing attachment, in order of
	 * confidence. Used by the scanner so matching works on attachments uploaded
	 * before this plugin (or this feature) existed.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string A filename to feed the normalizer (may be empty).
	 */
	public static function source_filename( int $attachment_id ): string {
		// 1. Exact name captured at upload.
		$captured = get_post_meta( $attachment_id, self::META_KEY, true );
		if ( is_string( $captured ) && '' !== $captured ) {
			return $captured;
		}

		// 2. WordPress's own pre-`-scaled` original, when present.
		if ( function_exists( 'wp_get_original_image_path' ) ) {
			$original = wp_get_original_image_path( $attachment_id );
			if ( is_string( $original ) && '' !== $original ) {
				return basename( $original );
			}
		}

		// 3. The attachment slug/title (WP derives these from the upload name).
		$post = get_post( $attachment_id );
		if ( $post && '' !== $post->post_name ) {
			return $post->post_name;
		}

		// 4. Fall back to the stored file basename.
		$file = get_post_meta( $attachment_id, '_wp_attached_file', true );
		return is_string( $file ) ? basename( $file ) : '';
	}
}
