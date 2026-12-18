<?php
/**
 * REST API for the admin SPA: scan → preview → apply → status → rollback.
 *
 * These are user-initiated admin endpoints, so they use standard WordPress
 * auth: a `manage_woocommerce` capability check plus the cookie nonce the SPA
 * sends as X-WP-Nonce (verified by core). This is intentionally different from
 * the sibling cloud→plugin endpoints, which are HMAC-signed machine calls.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Rest {

	const NS = 'wpz-pis/v1';

	/**
	 * Batches of 5 to fetch in one scheduled run, so at most 20 files.
	 *
	 * A ceiling on an unattended request, not on the folder: the rest is picked
	 * up next time. Sized so a supplier's overnight drop lands within a few
	 * runs without any single request holding more decoded images than a 256 MB
	 * site can survive.
	 */
	const SCHEDULED_PULL_BATCHES = 4;

	public static function register_routes(): void {
		$auth = array( __CLASS__, 'can_manage' );

		register_rest_route(
			self::NS,
			'/scan',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'scan' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NS,
			'/apply',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'apply' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NS,
			'/status/(?P<run_id>[A-Za-z0-9\-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NS,
			'/rollback',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rollback' ),
				'permission_callback' => $auth,
			)
		);
		// Undo a single product's last apply, from the "Already applied" row.
		register_rest_route(
			self::NS,
			'/rollback/product',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rollback_product' ),
				'permission_callback' => $auth,
			)
		);
		// The run history. GET lists it; DELETE clears it WITHOUT touching any
		// product, which also removes the ability to undo those runs.
		register_rest_route(
			self::NS,
			'/runs',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'runs' ),
					'permission_callback' => $auth,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'delete_all_runs' ),
					'permission_callback' => $auth,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/runs/(?P<run_id>[A-Za-z0-9\-]{1,64})',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( __CLASS__, 'delete_run' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NS,
			'/history-days',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'save_history_days' ),
				'permission_callback' => $auth,
			)
		);
		// Pro: optimize/resize matched images through the cloud.
		register_rest_route(
			self::NS,
			'/optimize',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'optimize' ),
				'permission_callback' => $auth,
			)
		);
		// Pro: pull images from remote URLs into the media library.
		register_rest_route(
			self::NS,
			'/ingest',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'ingest' ),
				'permission_callback' => $auth,
			)
		);
		// SFTP source. These are thin proxies: the cloud holds the credentials,
		// opens the connection and fetches the files. Nothing here connects to
		// anything, which is why there is no local feature to lock.
		register_rest_route(
			self::NS,
			'/sftp',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'sftp_get' ),
					'permission_callback' => $auth,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'sftp_save' ),
					'permission_callback' => $auth,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'sftp_forget' ),
					'permission_callback' => $auth,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/sftp/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'sftp_test' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NS,
			'/sftp/sync',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'sftp_sync' ),
				'permission_callback' => $auth,
			)
		);
		// Billing: proxy to the cloud's Stripe Checkout / Customer Portal.
		register_rest_route(
			self::NS,
			'/billing/checkout',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'billing_checkout' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NS,
			'/billing/portal',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'billing_portal' ),
				'permission_callback' => $auth,
			)
		);
		// Scheduled run, triggered by the service. The schedule itself lives in
		// the cloud; this site owns no timer and decides nothing about when to
		// run. Signed by the cloud with the shared site secret, so the
		// permission check is the signature rather than a browser nonce.
		register_rest_route(
			self::NS,
			'/cloud/run',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'cloud_run' ),
				'permission_callback' => array( __CLASS__, 'verify_cloud' ),
			)
		);
		// Cloud pairing callback: the cloud POSTs the one-time token here to
		// claim credentials. Guarded by the token itself, not the admin nonce,
		// because the caller is the cloud, not the logged-in browser.
		register_rest_route(
			self::NS,
			'/pairing/claim',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'pairing_claim' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function can_manage(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	/** POST /scan — build the preview plan. */
	public static function scan( WP_REST_Request $request ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return new WP_Error( 'wpz_pis_no_wc', 'WooCommerce is not active.', array( 'status' => 400 ) );
		}
		$parse = (array) $request->get_param( 'parse' );
		return rest_ensure_response( Wpz_Pis_Scanner::scan( array( 'parse' => $parse ) ) );
	}

	/** POST /apply — queue the (possibly user-edited) selections. */
	public static function apply( WP_REST_Request $request ) {
		$selections = $request->get_param( 'selections' );
		if ( ! is_array( $selections ) || empty( $selections ) ) {
			return new WP_Error( 'wpz_pis_empty', 'No selections to apply.', array( 'status' => 400 ) );
		}

		$rows = array();
		foreach ( $selections as $s ) {
			$product_id = (int) ( $s['product_id'] ?? 0 );
			if ( $product_id <= 0 ) {
				continue;
			}
			$rows[] = array(
				'product_id'  => $product_id,
				'main_id'     => isset( $s['main_id'] ) ? (int) $s['main_id'] : 0,
				'gallery_ids' => array_map( 'intval', (array) ( $s['gallery_ids'] ?? array() ) ),
			);
		}
		if ( empty( $rows ) ) {
			return new WP_Error( 'wpz_pis_empty', 'No valid selections to apply.', array( 'status' => 400 ) );
		}

		$run_id   = wp_generate_uuid4();
		$progress = Wpz_Pis_Queue::dispatch( $run_id, $rows );

		return rest_ensure_response(
			array(
				'run_id'   => $run_id,
				'progress' => $progress,
			)
		);
	}

	/** GET /status/{run_id} — apply progress. */
	public static function status( WP_REST_Request $request ) {
		$run_id   = (string) $request->get_param( 'run_id' );
		$progress = Wpz_Pis_Queue::get_progress( $run_id );
		if ( empty( $progress ) ) {
			return new WP_Error( 'wpz_pis_unknown_run', 'Unknown run.', array( 'status' => 404 ) );
		}
		return rest_ensure_response( array( 'run_id' => $run_id, 'progress' => $progress ) );
	}

	/** POST /rollback — revert a completed run. */
	public static function rollback( WP_REST_Request $request ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return new WP_Error( 'wpz_pis_no_wc', 'WooCommerce is not active.', array( 'status' => 400 ) );
		}
		$run_id = (string) $request->get_param( 'run_id' );
		if ( '' === $run_id ) {
			return new WP_Error( 'wpz_pis_no_run', 'Missing run_id.', array( 'status' => 400 ) );
		}
		return rest_ensure_response( Wpz_Pis_Rollback::restore_run( $run_id ) );
	}

	/**
	 * POST /rollback/product — undo one product's last apply.
	 *
	 * Same snapshots as the run-level undo; it just walks back a single row
	 * instead of a whole run, which is what someone looking at one wrong product
	 * in "Already applied" actually wants.
	 */
	public static function rollback_product( WP_REST_Request $request ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return new WP_Error( 'wpz_pis_no_wc', 'WooCommerce is not active.', array( 'status' => 400 ) );
		}
		$product_id = (int) $request->get_param( 'product_id' );
		if ( $product_id <= 0 ) {
			return new WP_Error( 'wpz_pis_no_product', 'Missing product_id.', array( 'status' => 400 ) );
		}

		$result = Wpz_Pis_Rollback::restore_product( $product_id );
		if ( 0 === $result['restored'] && 0 === $result['missing'] ) {
			return new WP_Error(
				'wpz_pis_nothing_to_undo',
				__( 'There is nothing to undo for this product. Its images were not applied by this plugin.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
				array( 'status' => 404 )
			);
		}
		return rest_ensure_response( $result );
	}

	/** POST /billing/checkout — return a Stripe Checkout URL for the Pro upgrade. */
	public static function billing_checkout( WP_REST_Request $request ) {
		$interval = 'yearly' === $request->get_param( 'interval' ) ? 'yearly' : 'monthly';
		$return   = admin_url( 'admin.php?page=' . Wpz_Pis_Admin::SLUG );
		$url      = ( new Wpz_Pis_Cloud() )->start_checkout( $interval, $return );
		if ( is_wp_error( $url ) ) {
			return new WP_Error( $url->get_error_code(), $url->get_error_message(), array( 'status' => 400 ) );
		}
		return rest_ensure_response( array( 'url' => $url ) );
	}

	/** POST /billing/portal — return a Stripe Customer Portal URL. */
	public static function billing_portal( WP_REST_Request $request ) {
		$return = admin_url( 'admin.php?page=' . Wpz_Pis_Admin::SLUG );
		$url    = ( new Wpz_Pis_Cloud() )->billing_portal( $return );
		if ( is_wp_error( $url ) ) {
			return new WP_Error( $url->get_error_code(), $url->get_error_message(), array( 'status' => 400 ) );
		}
		return rest_ensure_response( array( 'url' => $url ) );
	}

	/** GET /runs — recent rollback-able runs. */
	public static function runs(): WP_REST_Response {
		// Send the cap alongside the rows so the UI can say "the 20 most recent"
		// without hardcoding 20 on its own side and drifting if this changes.
		$limit = Wpz_Pis_Rollback::RECENT_LIMIT;
		return rest_ensure_response(
			array(
				'runs'         => Wpz_Pis_Rollback::recent_runs( $limit ),
				'limit'        => $limit,
				// The true count, so "Delete all" can name what it removes
				// rather than the 20 on screen.
				'total'        => Wpz_Pis_Rollback::count_runs(),
				'history_days' => Wpz_Pis_Rollback::history_days(),
			)
		);
	}

	/** DELETE /runs/{run_id}: remove one run from the history, keep its images. */
	public static function delete_run( WP_REST_Request $request ) {
		$result = Wpz_Pis_Rollback::delete_run( (string) $request->get_param( 'run_id' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'deleted' => $result > 0 ) );
	}

	/** DELETE /runs: remove every run from the history, keep all images. */
	public static function delete_all_runs() {
		return rest_ensure_response( Wpz_Pis_Rollback::delete_all() );
	}

	/** POST /history-days: the "Keep run history for" choice, in days (0 = forever). */
	public static function save_history_days( WP_REST_Request $request ) {
		$days = $request->get_param( 'history_days' );
		if ( ! is_numeric( $days ) || ! Wpz_Pis_Rollback::set_history_days( (int) $days ) ) {
			return new WP_Error( 'wpz_pis_bad_days', 'history_days must be 0, 30, 90 or 180.', array( 'status' => 400 ) );
		}
		return rest_ensure_response( array( 'history_days' => Wpz_Pis_Rollback::history_days() ) );
	}

	/**
	 * POST /optimize — resize/optimize the given attachments via the cloud.
	 * Gated server-side by the plan (not just the UI), so the Pro boundary
	 * can't be bypassed by calling the endpoint directly.
	 */
	public static function optimize( WP_REST_Request $request ) {
		$cloud  = new Wpz_Pis_Cloud();
		$status = $cloud->status();
		if ( empty( $status['can_resize'] ) ) {
			// 402 rather than 403: the cloud answers the same way, and the two
			// states that are not "wrong plan" (a failed card, a spent monthly
			// allowance) are both payment matters the merchant can fix.
			return new WP_Error( 'wpz_pis_no_resize', Wpz_Pis_Cloud::resize_blocked_reason( $status ), array( 'status' => 402 ) );
		}
		$ids = array_values( array_filter( array_map( 'intval', (array) $request->get_param( 'attachment_ids' ) ) ) );
		if ( empty( $ids ) ) {
			return new WP_Error( 'wpz_pis_empty', 'No images to optimize.', array( 'status' => 400 ) );
		}
		$options = Wpz_Pis_Optimizer::sanitize_options( (array) $request->get_param( 'options' ) );

		// The cloud fetches the watermark logo over HTTP just like the source
		// image, so it needs the same rewrite on sites whose media isn't
		// publicly reachable (local dev, private hosts, auth-walled uploads).
		// Without this the logo 404s for the cloud and the watermark is silently
		// dropped — the image comes back resized but unmarked.
		if ( ! empty( $options['watermark']['url'] ) ) {
			$logo_url = (string) $options['watermark']['url'];
			$options['watermark']['url'] = (string) apply_filters(
				'wpz_pis_resize_source_url',
				$logo_url,
				attachment_url_to_postid( $logo_url )
			);
		}

		$results = Wpz_Pis_Optimizer::optimize( $ids, $options, $cloud );
		return rest_ensure_response( array( 'results' => $results, 'options' => $options ) );
	}

	/**
	 * POST /ingest — pull remote images into the media library so the normal
	 * scan → preview → apply flow can match them by SKU.
	 *
	 * The plugin does not decide whether this is allowed. It asks the service,
	 * and the service answers — including with a 402 when the plan does not
	 * cover it, which this passes straight through. Nothing is fetched here, so
	 * there is no local capability to switch on or off.
	 */
	public static function ingest( WP_REST_Request $request ) {
		$cloud = new Wpz_Pis_Cloud();

		// Accept either a real array or a pasted block of text, one URL per line.
		$raw = $request->get_param( 'urls' );
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\r\n,]+/', $raw ) ?: array();
		}
		$urls = array_values( array_filter( array_map( 'trim', (array) $raw ) ) );
		if ( empty( $urls ) ) {
			return new WP_Error(
				'wpz_pis_empty',
				__( 'Add at least one image URL.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$total = count( $urls );
		$out   = Wpz_Pis_Ingest::run( $urls, $cloud );
		// The cloud caps each call; tell the UI how many are still queued so it
		// can walk a long list over several requests.
		$out['remaining'] = max( 0, $total - Wpz_Pis_Ingest::BATCH );
		return rest_ensure_response( $out );
	}

	/**
	 * SFTP: proxy the admin UI through to the cloud.
	 *
	 * Every one of these forwards and returns whatever the service says,
	 * including its 402 when the plan does not cover it. The plugin holds no
	 * credentials, opens no connections and makes no decisions of its own, so
	 * there is nothing here that could be unlocked by a licence check.
	 */
	public static function sftp_get() {
		return self::cloud_reply( ( new Wpz_Pis_Cloud() )->sftp_get() );
	}

	public static function sftp_save( WP_REST_Request $request ) {
		$config = array(
			'host'       => (string) $request->get_param( 'host' ),
			'port'       => (int) ( $request->get_param( 'port' ) ?: 22 ),
			'username'   => (string) $request->get_param( 'username' ),
			'path'       => (string) $request->get_param( 'path' ),
			'password'   => (string) $request->get_param( 'password' ),
			'privateKey' => (string) $request->get_param( 'privateKey' ),
		);
		// Send only what was filled in, so saving other settings does not blank
		// a credential the merchant entered earlier.
		$config = array_filter( $config, static fn( $v ) => '' !== $v && 0 !== $v );
		return self::cloud_reply( ( new Wpz_Pis_Cloud() )->sftp_save( $config ) );
	}

	public static function sftp_forget() {
		return self::cloud_reply( ( new Wpz_Pis_Cloud() )->sftp_forget() );
	}

	public static function sftp_test() {
		return self::cloud_reply( ( new Wpz_Pis_Cloud() )->sftp_test() );
	}

	/**
	 * POST /sftp/sync — ask the cloud for a batch and sideload it here.
	 *
	 * `skip` walks a large folder over several calls. The batch stays small
	 * because THIS site decodes every image and renders each registered
	 * thumbnail size from it; the cloud could hand over far more than the
	 * merchant's memory limit can survive.
	 */
	public static function sftp_sync( WP_REST_Request $request ) {
		$res = ( new Wpz_Pis_Cloud() )->sftp_pull( (int) $request->get_param( 'skip' ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$status = (int) ( $res['status'] ?? 0 );
		if ( 200 !== $status ) {
			return new WP_Error(
				'wpz_pis_sftp_failed',
				(string) ( $res['data']['error'] ?? 'The cloud could not read the SFTP folder.' ),
				array( 'status' => $status ?: 502 )
			);
		}

		$data   = is_array( $res['data'] ?? null ) ? $res['data'] : array();
		$stored = Wpz_Pis_Ingest::store_rows( is_array( $data['results'] ?? null ) ? $data['results'] : array() );

		return rest_ensure_response(
			array_merge(
				$stored,
				array(
					'total'     => (int) ( $data['total'] ?? 0 ),
					'remaining' => (int) ( $data['remaining'] ?? 0 ),
				)
			)
		);
	}

	/** Hand a cloud response back to the SPA, preserving its status code. */
	private static function cloud_reply( $res ) {
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$status = (int) ( $res['status'] ?? 0 );
		if ( $status >= 400 ) {
			return new WP_Error(
				'wpz_pis_cloud',
				(string) ( $res['data']['error'] ?? 'The WPZealot service could not complete that.' ),
				array( 'status' => $status )
			);
		}
		return rest_ensure_response( is_array( $res['data'] ?? null ) ? $res['data'] : array() );
	}

	/** Permission check for cloud-initiated calls: a valid signature, nothing else. */
	public static function verify_cloud( WP_REST_Request $request ): bool {
		return Wpz_Pis_Cloud::verify_incoming(
			'POST',
			'/cloud/run',
			(string) $request->get_body(),
			array(
				'timestamp' => $request->get_header( 'x_wpz_timestamp' ),
				'nonce'     => $request->get_header( 'x_wpz_nonce' ),
				'signature' => $request->get_header( 'x_wpz_signature' ),
			)
		);
	}

	/**
	 * POST /cloud/run — the service asks for a scheduled run.
	 *
	 * Two halves, and the whole point is that they happen in order: fetch what
	 * the supplier dropped, then match and apply it. The service says whether
	 * there is a source to pull from; how much to pull in one go is decided
	 * HERE, because the constraint is this site's memory, not the cloud's.
	 *
	 * Applies only products the scan says would actually change, which makes a
	 * repeat run a no-op rather than a rewrite. Every write is snapshotted the
	 * same way a manual run is, so an unattended run is just as undoable.
	 */
	public static function cloud_run( WP_REST_Request $request ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return new WP_Error( 'wpz_pis_no_wc', 'WooCommerce is not active.', array( 'status' => 400 ) );
		}

		$imported = 0;
		if ( $request->get_param( 'pull' ) ) {
			$imported = self::pull_batches();
		}

		$plan = Wpz_Pis_Scanner::scan();
		$rows = array();
		foreach ( (array) ( $plan['products'] ?? array() ) as $p ) {
			if ( empty( $p['changed'] ) ) {
				continue;
			}
			$rows[] = array(
				'product_id'  => (int) $p['product_id'],
				'main_id'     => (int) ( $p['main']['attachment_id'] ?? 0 ),
				'gallery_ids' => array_map(
					static fn( $g ) => (int) ( $g['attachment_id'] ?? 0 ),
					(array) ( $p['gallery'] ?? array() )
				),
			);
		}

		if ( empty( $rows ) ) {
			return rest_ensure_response(
				array( 'run_id' => '', 'imported' => $imported, 'applied' => 0, 'message' => 'Nothing to apply.' )
			);
		}

		$run_id = wp_generate_uuid4();
		return rest_ensure_response(
			array(
				'run_id'   => $run_id,
				'imported' => $imported,
				'applied'  => count( $rows ),
				'progress' => Wpz_Pis_Queue::dispatch( $run_id, $rows ),
			)
		);
	}

	/**
	 * Walk the SFTP folder for a scheduled run, a few files at a time.
	 *
	 * Bounded deliberately. Each file is decoded here and WordPress renders
	 * every registered thumbnail size from it, so an unattended run that
	 * emptied a large folder in one request is exactly how a modest memory
	 * limit dies with nobody watching. Whatever is left is picked up by the
	 * next scheduled run.
	 */
	private static function pull_batches(): int {
		$cloud    = new Wpz_Pis_Cloud();
		$imported = 0;
		$skip     = 0;

		for ( $i = 0; $i < self::SCHEDULED_PULL_BATCHES; $i++ ) {
			$res = $cloud->sftp_pull( $skip );
			if ( is_wp_error( $res ) || 200 !== (int) ( $res['status'] ?? 0 ) ) {
				break;
			}
			$data   = is_array( $res['data'] ?? null ) ? $res['data'] : array();
			$stored = Wpz_Pis_Ingest::store_rows( is_array( $data['results'] ?? null ) ? $data['results'] : array() );

			$imported += (int) $stored['imported'];
			$skip     += (int) $stored['imported'] + (int) $stored['failed'];

			if ( (int) ( $data['remaining'] ?? 0 ) <= 0 ) {
				break;
			}
		}

		return $imported;
	}

	/**
	 * POST /pairing/claim — the cloud redeems the one-time token for credentials.
	 * The plugin mints + stores a shared secret and returns it; the cloud stores
	 * it against the user's WPZealot account. From then on both sides HMAC-sign.
	 */
	public static function pairing_claim( WP_REST_Request $request ) {
		$token  = (string) $request->get_param( 'token' );
		$stored = get_transient( Wpz_Pis_Cloud::PAIR_TOKEN );
		if ( '' === $token || ! $stored || ! hash_equals( (string) $stored, $token ) ) {
			return new WP_Error( 'wpz_pis_bad_token', 'Invalid or expired pairing token.', array( 'status' => 403 ) );
		}
		delete_transient( Wpz_Pis_Cloud::PAIR_TOKEN ); // single use

		$credentials = Wpz_Pis_Cloud::create_credentials();
		return rest_ensure_response(
			array_merge(
				$credentials,
				array(
					'siteUrl' => home_url(),
					'plugin'  => WPZ_PIS_VERSION,
					'wc'      => class_exists( 'WooCommerce' ) ? WC()->version : null,
				)
			)
		);
	}
}
