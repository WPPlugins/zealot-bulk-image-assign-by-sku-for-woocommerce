<?php
/**
 * Rollback store.
 *
 * Before an apply run touches a product, its prior featured image and gallery
 * are snapshotted here (one row per product per run). A completed run can then
 * be reverted in one click — the trust feature no competitor offers.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Rollback {

	/**
	 * How many past runs the admin screen lists.
	 *
	 * A deliberate "recent" window, not a paged history: the panel exists so
	 * someone can undo a run they just made. The UI names the number so nobody
	 * mistakes a full-looking list for the complete record.
	 */
	const RECENT_LIMIT = 20;

	/**
	 * Table name, for the $wpdb helpers that take one as an argument.
	 *
	 * SQL strings interpolate `{$wpdb->prefix}wpz_pis_rollback` directly instead
	 * of using this. That is not duplication for its own sake: a table name
	 * cannot be a prepared placeholder, so the only way to show a checker the
	 * name is safe is to build it where it is used. Assigning it to a variable
	 * first is exactly what Plugin Check's UnescapedDBParameter sniff flags, and
	 * it cannot follow the value back through a method call. Do not "tidy" the
	 * queries by hoisting the name into a variable again.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'wpz_pis_rollback';
	}

	/**
	 * Record a product's pre-apply state. No-op if already snapshotted for this
	 * run (keeps rollback restoring the TRUE original under retries).
	 *
	 * @param string $run_id      Run identifier.
	 * @param int    $product_id  Product.
	 * @param int    $prev_thumb  Previous featured attachment id (0 if none).
	 * @param int[]  $prev_gallery Previous gallery attachment ids.
	 */
	public static function snapshot( string $run_id, int $product_id, int $prev_thumb, array $prev_gallery ): void {
		global $wpdb;
		$table = self::table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- our own table; WordPress
		// has no API for custom tables, and there is nothing to cache: this is a
		// write path whose whole job is to read the current row before writing.
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}wpz_pis_rollback WHERE run_id = %s AND product_id = %d",
				$run_id,
				$product_id
			)
		);
		if ( $exists ) {
			return;
		}

		$wpdb->insert(
			$table,
			array(
				'run_id'            => $run_id,
				'product_id'        => $product_id,
				'prev_thumbnail_id' => $prev_thumb,
				'prev_gallery'      => implode( ',', array_map( 'intval', $prev_gallery ) ),
				'created_at'        => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%d', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Restore every product captured in a run to its pre-apply state, then clear
	 * the run's snapshots.
	 *
	 * @param string $run_id Run identifier.
	 * @return array { restored: int, missing: int }
	 */
	public static function restore_run( string $run_id ): array {
		global $wpdb;
		$table = self::table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- our own table. Caching a
		// rollback set would be actively wrong: it is read once, immediately acted
		// on, and deleted, so a cached copy could only ever be stale.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT product_id, prev_thumbnail_id, prev_gallery FROM {$wpdb->prefix}wpz_pis_rollback WHERE run_id = %s ORDER BY id ASC",
				$run_id
			)
		);

		$restored = 0;
		$missing  = 0;
		foreach ( (array) $rows as $row ) {
			$product = wc_get_product( (int) $row->product_id );
			if ( ! $product ) {
				++$missing;
				continue;
			}
			$product->set_image_id( (int) $row->prev_thumbnail_id );
			$gallery = array_filter( array_map( 'intval', explode( ',', (string) $row->prev_gallery ) ) );
			$product->set_gallery_image_ids( $gallery );
			$product->save();
			++$restored;
		}

		$wpdb->delete( $table, array( 'run_id' => $run_id ), array( '%s' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return array(
			'restored' => $restored,
			'missing'  => $missing,
		);
	}

	/**
	 * Undo one product's most recent apply.
	 *
	 * Snapshots stack: each run records a product's state as it was BEFORE that
	 * run, so the newest row is the state to return to, and removing it leaves
	 * the previous run's row in place. Undoing twice therefore walks back two
	 * applies, which is what someone clicking Undo on a row expects.
	 *
	 * The run-level restore_run() is unchanged and still deletes the whole run.
	 * The two can be mixed: a run rolled back after some of its products were
	 * undone individually simply finds fewer rows.
	 *
	 * @return array { restored:int, missing:int, remaining:int } remaining =
	 *         older snapshots still held for this product.
	 */
	public static function restore_product( int $product_id ): array {
		global $wpdb;
		$table = self::table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- our own table; no core API.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, prev_thumbnail_id, prev_gallery FROM {$wpdb->prefix}wpz_pis_rollback WHERE product_id = %d ORDER BY id DESC LIMIT 1",
				$product_id
			)
		);
		if ( ! $row ) {
			return array( 'restored' => 0, 'missing' => 0, 'remaining' => 0 );
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			// The product is gone; drop the snapshot so it stops being offered.
			$wpdb->delete( $table, array( 'id' => (int) $row->id ), array( '%d' ) );
			return array( 'restored' => 0, 'missing' => 1, 'remaining' => 0 );
		}

		$product->set_image_id( (int) $row->prev_thumbnail_id );
		$product->set_gallery_image_ids( array_filter( array_map( 'intval', explode( ',', (string) $row->prev_gallery ) ) ) );
		$product->save();

		$wpdb->delete( $table, array( 'id' => (int) $row->id ), array( '%d' ) );

		$remaining = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(1) FROM {$wpdb->prefix}wpz_pis_rollback WHERE product_id = %d",
				$product_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return array( 'restored' => 1, 'missing' => 0, 'remaining' => $remaining );
	}

	/**
	 * Which of these products have a snapshot to undo?
	 *
	 * One query for the whole page rather than one per row. This matters for
	 * more than speed: "Already applied" holds two different things, products we
	 * applied to (undoable) and products that simply already had the right image
	 * before we ever touched them (nothing to undo). Offering Undo on the second
	 * kind would promise something we cannot deliver.
	 *
	 * @param int[] $product_ids
	 * @return int[] Subset that has at least one snapshot.
	 */
	public static function products_with_snapshots( array $product_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $product_ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$ph    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $ph is a generated run of %d placeholders, all values prepared.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT product_id FROM {$wpdb->prefix}wpz_pis_rollback WHERE product_id IN ($ph)",
				...$ids
			)
		);
		// phpcs:enable
		return array_map( 'intval', (array) $found );
	}

	/**
	 * Recent runs still available to roll back, newest first.
	 *
	 * @param int $limit Max runs to return.
	 * @return array[] Each: { run_id, products, created_at }.
	 */
	public static function recent_runs( int $limit = self::RECENT_LIMIT ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- our own table, and a
		// GROUP BY that no core API expresses. Deliberately uncached: the list is
		// read once per admin page load on a table with a handful of rows, and a
		// cache here would need invalidating from four write paths to avoid
		// offering an Undo for a run that no longer exists.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT run_id, COUNT(*) AS products, MIN(created_at) AS created_at
				 FROM {$wpdb->prefix}wpz_pis_rollback GROUP BY run_id ORDER BY created_at DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return array_map(
			static function ( $r ) {
				return array(
					'run_id'     => (string) $r['run_id'],
					'products'   => (int) $r['products'],
					'created_at' => (string) $r['created_at'],
				);
			},
			(array) $rows
		);
	}
}
