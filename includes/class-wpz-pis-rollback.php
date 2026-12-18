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
	 * "Keep run history for" setting, in days; 0 keeps it forever.
	 *
	 * Forever is the default on purpose: this history IS the undo store, so
	 * clearing it on a timer takes Undo away, and that has to be chosen.
	 * Named outside Wpz_Pis_Queue::OPTION_PREFIX, which clean-up deletes by.
	 */
	const OPT_HISTORY_DAYS = 'wpz_pis_history_days';

	/** The choices the admin screen offers. Anything else is refused. */
	const HISTORY_DAY_CHOICES = array( 0, 30, 90, 180 );

	/** Daily Action Scheduler hook that applies the setting. */
	const PRUNE_HOOK = 'wpz_pis_prune_runs';

	/** One-off background clean-up of pre-0.11.0 progress records. */
	const PURGE_HOOK = 'wpz_pis_purge_progress';

	public static function init(): void {
		add_action( self::PRUNE_HOOK, array( __CLASS__, 'run_prune' ) );
		add_action( self::PURGE_HOOK, array( __CLASS__, 'purge_orphan_progress' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_schedule' ) );
	}

	public static function history_days(): int {
		$days = (int) get_option( self::OPT_HISTORY_DAYS, 0 );
		return in_array( $days, self::HISTORY_DAY_CHOICES, true ) ? $days : 0;
	}

	/**
	 * Save the setting and bring the daily job in line with it.
	 *
	 * @return bool False if $days is not one of HISTORY_DAY_CHOICES.
	 */
	public static function set_history_days( int $days ): bool {
		if ( ! in_array( $days, self::HISTORY_DAY_CHOICES, true ) ) {
			return false;
		}
		update_option( self::OPT_HISTORY_DAYS, $days, false );
		if ( 0 === $days ) {
			self::unschedule();
		} else {
			self::ensure_schedule();
		}
		return true;
	}

	/**
	 * Schedule the daily prune when a window is set, unschedule it when not.
	 *
	 * Runs on admin_init as well as on save, so a site that was deactivated
	 * (which unschedules) gets its job back without anyone re-saving.
	 */
	public static function ensure_schedule(): void {
		// The default (forever) costs no query on any admin page. Switching to
		// forever unschedules in set_history_days(); a job left behind would
		// only find a 0 window and do nothing anyway.
		if ( 0 === self::history_days() || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::PRUNE_HOOK, array(), Wpz_Pis_Queue::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::PRUNE_HOOK, array(), Wpz_Pis_Queue::GROUP );
		}
	}

	/** Stop the daily job (switched to forever, deactivated, uninstalled). */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::PRUNE_HOOK, array(), Wpz_Pis_Queue::GROUP );
		}
	}

	/** The daily job. Re-reads the setting, so a change made since applies. */
	public static function run_prune(): void {
		self::prune_older_than( self::history_days() );
	}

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

		// The run has left the list, so its progress record is dead weight. Not
		// while chunks are still pending, though: they read and advance it.
		if ( ! Wpz_Pis_Queue::is_running( $run_id ) ) {
			Wpz_Pis_Queue::delete_progress( $run_id );
		}

		return array(
			'restored' => $restored,
			'missing'  => $missing,
		);
	}

	/**
	 * Remove a run from the history WITHOUT changing any product.
	 *
	 * This is the opposite of restore_run(): products keep the images the run
	 * gave them, and the snapshots that made Undo possible are gone. The admin
	 * screen says so before calling this; nothing here can bring them back.
	 *
	 * @return int|WP_Error Snapshot rows removed, or an error while the run is
	 *                      still applying (see Wpz_Pis_Queue::is_running()).
	 */
	public static function delete_run( string $run_id ) {
		global $wpdb;

		if ( Wpz_Pis_Queue::is_running( $run_id ) ) {
			return new WP_Error(
				'wpz_pis_run_in_progress',
				__( 'This run is still applying. Delete it when it finishes.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
				array( 'status' => 409 )
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table; nothing is cached for it.
		$deleted = $wpdb->delete( self::table(), array( 'run_id' => $run_id ), array( '%s' ) );
		Wpz_Pis_Queue::delete_progress( $run_id );

		return (int) $deleted;
	}

	/**
	 * Remove every run from the history, skipping any still applying.
	 *
	 * @return array { runs: int, skipped: int } runs = runs removed.
	 */
	public static function delete_all(): array {
		global $wpdb;

		$running = self::running_run_ids();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- our own table; no core API, nothing cached.
		$before = self::count_runs();
		if ( empty( $running ) ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}wpz_pis_rollback" );
		} else {
			$ph = implode( ',', array_fill( 0, count( $running ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $ph is a generated run of %s placeholders, all values prepared.
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->prefix}wpz_pis_rollback WHERE run_id NOT IN ($ph)",
					...$running
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}
		$after = self::count_runs();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		foreach ( self::progress_run_ids() as $run_id ) {
			if ( ! in_array( $run_id, $running, true ) ) {
				Wpz_Pis_Queue::delete_progress( $run_id );
			}
		}

		return array(
			'runs'    => max( 0, $before - $after ),
			'skipped' => $after,
		);
	}

	/**
	 * Remove runs whose newest snapshot is older than $days, for the optional
	 * "Keep run history for" setting. Runs still applying are left alone.
	 *
	 * @return int Runs removed.
	 */
	public static function prune_older_than( int $days ): int {
		global $wpdb;
		if ( $days <= 0 ) {
			return 0;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- our own table and a GROUP BY that no core API expresses.
		$old = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT run_id FROM {$wpdb->prefix}wpz_pis_rollback GROUP BY run_id HAVING MAX(created_at) < %s",
				$cutoff
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		$removed = 0;
		foreach ( (array) $old as $run_id ) {
			if ( ! is_wp_error( self::delete_run( (string) $run_id ) ) ) {
				++$removed;
			}
		}
		self::purge_orphan_progress();
		return $removed;
	}

	/**
	 * Delete finished progress records that belong to no listed run.
	 *
	 * Before 0.11.0 nothing deleted a progress record, so every run since
	 * install left one behind in wp_options, including runs that were undone
	 * and runs that snapshotted nothing. Progress is only read while a run is
	 * applying, so removing a finished one changes nothing anybody can see.
	 *
	 * @return int Records removed.
	 */
	public static function purge_orphan_progress(): int {
		global $wpdb;
		$ids = self::progress_run_ids();
		if ( empty( $ids ) ) {
			return 0;
		}

		// Every listed run, rather than an IN() over the leftover ids: a site
		// that has used the plugin for a year can hold thousands of leftovers,
		// while the table holds only the runs still offered for Undo.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- our own table and a single clean-up read.
		$listed = $wpdb->get_col( "SELECT DISTINCT run_id FROM {$wpdb->prefix}wpz_pis_rollback" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		$listed = array_flip( array_map( 'strval', (array) $listed ) );

		$removed = 0;
		foreach ( $ids as $run_id ) {
			if ( isset( $listed[ $run_id ] ) || Wpz_Pis_Queue::is_running( $run_id ) ) {
				continue;
			}
			Wpz_Pis_Queue::delete_progress( $run_id );
			++$removed;
		}
		return $removed;
	}

	/** How many runs the history holds in total, not just the ones listed. */
	public static function count_runs(): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- our own table and uncached for the reason recent_runs() gives.
		$count = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT run_id) FROM {$wpdb->prefix}wpz_pis_rollback" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return $count;
	}

	/**
	 * Run ids that have a progress record in wp_options.
	 *
	 * @return string[]
	 */
	private static function progress_run_ids(): array {
		global $wpdb;
		$prefix = Wpz_Pis_Queue::OPTION_PREFIX;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- no core API lists options by prefix and this is a single clean-up read.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		$ids = array();
		foreach ( (array) $names as $name ) {
			$ids[] = substr( (string) $name, strlen( $prefix ) );
		}
		return $ids;
	}

	/**
	 * Run ids still applying.
	 *
	 * @return string[]
	 */
	private static function running_run_ids(): array {
		return array_values( array_filter( self::progress_run_ids(), array( 'Wpz_Pis_Queue', 'is_running' ) ) );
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
