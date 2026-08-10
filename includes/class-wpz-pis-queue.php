<?php
/**
 * Apply queue.
 *
 * Applies a plan in bounded background chunks via Action Scheduler (bundled with
 * WooCommerce) so a catalog of any size never times out and keeps running after
 * the admin closes the tab — the answer to competitors' 10–20 image caps. If
 * Action Scheduler is unavailable, it degrades to a synchronous apply.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Queue {

	const HOOK       = 'wpz_pis_apply_chunk';
	const GROUP      = 'wpz-pis';
	const CHUNK_SIZE = 25;

	public static function init(): void {
		add_action( self::HOOK, array( __CLASS__, 'handle_chunk' ), 10, 1 );
	}

	/**
	 * Dispatch a plan for application.
	 *
	 * @param string $run_id Run identifier.
	 * @param array  $rows   List of [ product_id, main_id, gallery_ids ].
	 * @return array Progress record (initial state).
	 */
	public static function dispatch( string $run_id, array $rows ): array {
		$rows  = array_values( $rows );
		$total = count( $rows );
		self::put_progress(
			$run_id,
			array(
				'status' => 'running',
				'total'  => $total,
				'done'   => 0,
				'errors' => array(),
			)
		);

		$chunks = array_chunk( $rows, self::CHUNK_SIZE );

		// Small runs (one chunk) apply inline for instant feedback and immediate
		// rollback availability. Larger runs go to Action Scheduler so they can't
		// time out and survive the tab closing.
		$background = function_exists( 'as_enqueue_async_action' ) && count( $chunks ) > 1;

		if ( $background ) {
			foreach ( $chunks as $chunk ) {
				as_enqueue_async_action( self::HOOK, array( array( 'run_id' => $run_id, 'rows' => $chunk ) ), self::GROUP );
			}
		} else {
			foreach ( $chunks as $chunk ) {
				self::handle_chunk( array( 'run_id' => $run_id, 'rows' => $chunk ) );
			}
		}

		return self::get_progress( $run_id );
	}

	/**
	 * Apply one chunk and advance progress. Called by Action Scheduler (or inline).
	 *
	 * @param array $payload { run_id, rows }.
	 */
	public static function handle_chunk( array $payload ): void {
		$run_id = (string) ( $payload['run_id'] ?? '' );
		$rows   = (array) ( $payload['rows'] ?? array() );
		if ( '' === $run_id ) {
			return;
		}

		$progress = self::get_progress( $run_id );
		foreach ( $rows as $row ) {
			$result = Wpz_Pis_Applier::apply(
				$run_id,
				(int) ( $row['product_id'] ?? 0 ),
				isset( $row['main_id'] ) && $row['main_id'] ? (int) $row['main_id'] : null,
				array_map( 'intval', (array) ( $row['gallery_ids'] ?? array() ) )
			);
			++$progress['done'];
			if ( empty( $result['ok'] ) ) {
				$progress['errors'][] = array(
					'product_id' => $result['product_id'] ?? 0,
					'error'      => $result['error'] ?? 'unknown',
				);
			}
		}
		if ( $progress['done'] >= $progress['total'] ) {
			$progress['status'] = 'done';
		}
		self::put_progress( $run_id, $progress );
	}

	/** Progress option name. */
	private static function option( string $run_id ): string {
		return 'wpz_pis_run_' . $run_id;
	}

	public static function get_progress( string $run_id ): array {
		$p = get_option( self::option( $run_id ), array() );
		return is_array( $p ) ? $p : array();
	}

	private static function put_progress( string $run_id, array $progress ): void {
		update_option( self::option( $run_id ), $progress, false );
	}
}
