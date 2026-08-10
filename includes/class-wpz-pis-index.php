<?php
/**
 * SKU index.
 *
 * The scanner used to read EVERY image in the library, derive a source filename
 * for each (up to four lookups apiece), and parse it. On a large store that is
 * slow, memory-hungry, and it forced a 5,000-image cap that silently ignored
 * everything beyond it.
 *
 * Instead we parse once, at upload, and store the result as post meta:
 *
 *   _wpz_pis_sku   the SKU the filename resolves to ('' when it resolves to none)
 *   _wpz_pis_role  main | gallery
 *   _wpz_pis_pos   gallery position
 *
 * The scan then asks for "images whose indexed SKU is non-empty", which is an
 * indexed meta query that skips logos, banners and avatars entirely, and needs
 * no cap. Existing libraries are indexed by a batched background backfill, so
 * the plugin stays usable while it runs.
 *
 * @package Zealot_Bulk_Image_Assign_By_SKU
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Index {

	const META_SKU  = '_wpz_pis_sku';
	/** Resolved source filename, cached so the scan needs no per-image lookups. */
	const META_SRC  = '_wpz_pis_src';
	const META_ROLE = '_wpz_pis_role';
	const META_POS  = '_wpz_pis_pos';

	/** Marks an attachment as looked-at, even when it has no SKU. */
	const META_DONE = '_wpz_pis_indexed';

	/** Attachments per backfill batch. */
	const BATCH = 400;

	const HOOK_BACKFILL = 'wpz_pis_backfill_index';
	const OPT_BACKFILL  = 'wpz_pis_backfill_state';

	public static function init(): void {
		// Index right after the upload-capture hook has stored the raw filename.
		add_action( 'add_attachment', array( __CLASS__, 'index_attachment' ), 20 );
		add_action( self::HOOK_BACKFILL, array( __CLASS__, 'run_backfill' ) );
	}

	/**
	 * Parse one attachment's filename and store the result.
	 *
	 * Always writes META_DONE, even when nothing matched, so the backfill can
	 * tell "no SKU" apart from "not looked at yet" and never re-checks the same
	 * image twice.
	 *
	 * @param int   $attachment_id
	 * @param array $parse Parser options.
	 */
	public static function index_attachment( int $attachment_id, array $parse = array() ): void {
		if ( 0 !== strpos( (string) get_post_mime_type( $attachment_id ), 'image/' ) ) {
			return;
		}
		$source = Wpz_Pis_Upload_Capture::source_filename( $attachment_id );
		$base   = Wpz_Pis_Normalizer::normalize( $source );
		$parsed = Wpz_Pis_Resolver::parse( $base, $parse );

		$sku = is_array( $parsed ) ? (string) ( $parsed['sku'] ?? '' ) : '';
		update_post_meta( $attachment_id, self::META_SKU, $sku );
		update_post_meta( $attachment_id, self::META_SRC, $source );
		update_post_meta( $attachment_id, self::META_ROLE, is_array( $parsed ) ? (string) ( $parsed['role'] ?? '' ) : '' );
		update_post_meta( $attachment_id, self::META_POS, is_array( $parsed ) ? (int) ( $parsed['position'] ?? 0 ) : 0 );
		update_post_meta( $attachment_id, self::META_DONE, 1 );
	}

	/** How many image attachments still have no index entry. */
	public static function pending_count(): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- counting un-indexed attachments; no core API for this.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(1) FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				 WHERE p.post_type = 'attachment'
				   AND p.post_mime_type LIKE %s
				   AND m.post_id IS NULL",
				self::META_DONE,
				$wpdb->esc_like( 'image/' ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/** Is every image indexed? */
	public static function is_ready(): bool {
		return 0 === self::pending_count();
	}

	/** Kick off (or continue) the backfill, unless one is already queued. */
	public static function ensure_backfill(): void {
		if ( self::is_ready() ) {
			return;
		}
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK_BACKFILL ) ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK_BACKFILL, array(), 'wpz-pis' );
		} else {
			// No Action Scheduler: do one batch inline so it still progresses.
			self::run_backfill();
		}
	}

	/**
	 * Index one batch, then re-queue itself while work remains. Bounded per run
	 * so it can never blow a PHP time or memory limit.
	 */
	public static function run_backfill(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- batched backfill; no core API for "attachments lacking meta".
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				 WHERE p.post_type = 'attachment'
				   AND p.post_mime_type LIKE %s
				   AND m.post_id IS NULL
				 ORDER BY p.ID ASC
				 LIMIT %d",
				self::META_DONE,
				$wpdb->esc_like( 'image/' ) . '%',
				self::BATCH
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		foreach ( $ids as $id ) {
			self::index_attachment( (int) $id );
		}

		update_option(
			self::OPT_BACKFILL,
			array(
				'last_run' => time(),
				'pending'  => self::pending_count(),
			),
			false
		);

		if ( count( $ids ) === self::BATCH && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK_BACKFILL, array(), 'wpz-pis' );
		}
	}

	/**
	 * Every indexed image that carries a SKU, with its source filename, in ONE
	 * query.
	 *
	 * This is the whole point of the index. The unindexed path does a paged
	 * WP_Query and then up to four lookups per image to work out its original
	 * filename; on a 30,000-image library that is ~120,000 queries. Here it is
	 * a single join, and images that resolve to no SKU never load at all.
	 *
	 * @param int $limit Memory guard.
	 * @return array<int,array{attachment_id:int,source:string}>
	 */
	public static function indexed_items( int $limit ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- indexed lookup by our own meta keys.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sku.post_id AS id, COALESCE(src.meta_value, '') AS source
				 FROM {$wpdb->postmeta} sku
				 LEFT JOIN {$wpdb->postmeta} src
				        ON src.post_id = sku.post_id AND src.meta_key = %s
				 WHERE sku.meta_key = %s AND sku.meta_value <> ''
				 ORDER BY sku.post_id DESC
				 LIMIT %d",
				self::META_SRC,
				self::META_SKU,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		$items = array();
		foreach ( (array) $rows as $r ) {
			$items[] = array(
				'attachment_id' => (int) $r['id'],
				'source'        => (string) $r['source'],
			);
		}
		return $items;
	}

	/**
	 * Drop the whole index (used when parser options change).
	 *
	 * Uses the core API rather than a direct DELETE on postmeta, and not only to
	 * keep a linter quiet. `$wpdb->delete()` removes the rows but does not touch
	 * the object cache, so on a site running Redis or Memcached the deleted meta
	 * stays readable through get_post_meta() until the cache expires — and this
	 * runs precisely when the index is wrong and about to be rebuilt, which is
	 * the worst moment to keep serving stale values.
	 *
	 * delete_post_meta_by_key() invalidates each affected post as it goes. It is
	 * slower, which does not matter: this fires only when the parse options
	 * change, not on any hot path.
	 */
	public static function flush(): void {
		foreach ( array( self::META_SKU, self::META_SRC, self::META_ROLE, self::META_POS, self::META_DONE ) as $key ) {
			delete_post_meta_by_key( $key );
		}
		delete_option( self::OPT_BACKFILL );
	}
}
