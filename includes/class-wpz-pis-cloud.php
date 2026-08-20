<?php
/**
 * Cloud client for the OPTIONAL Pro features (licensing/metering + image
 * resize/optimization). The core match/apply workflow never touches this.
 *
 * Requests to the WPZealot cloud are HMAC-signed with a per-site secret set at
 * pairing — the same scheme as the Easy Import sibling, so both plugins can sit
 * behind one shared WPZealot account service in the same AWS account. The
 * signature covers timestamp + nonce + method + route + body hash:
 *
 *   ts \n nonce \n METHOD \n /route \n sha256(body)
 *
 * The signing + gating helpers are pure static functions (no WordPress) so they
 * are unit-tested directly and mirror the cloud verifier exactly.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Cloud {

	const OPT_SECRET  = 'wpz_pis_secret';
	const OPT_SITE_ID = 'wpz_pis_site_id';
	const OPT_PLAN    = 'wpz_pis_plan_cache';
	const PAIR_TOKEN  = 'wpz_pis_pairing_token';
	const PAIR_TTL    = 300; // one-time pairing token lifetime, seconds

	/** @var callable|null Injected HTTP transport for tests: fn($url,$args):array|WP_Error */
	private $transport;

	public function __construct( ?callable $transport = null ) {
		// The filter lets tests (and future adapters) inject a transport without
		// touching callers. Falls back to wp_remote_request in request().
		$this->transport = $transport ?? apply_filters( 'wpz_pis_cloud_transport', null );
	}

	// --- Pure, unit-tested helpers -------------------------------------------

	/**
	 * Compute the request signature. Pure — mirrors the cloud verifier byte for
	 * byte. Kept identical to the sibling layout so one cloud signer serves all
	 * WPZealot plugins.
	 */
	public static function signature( string $secret, string $ts, string $nonce, string $method, string $route, string $body ): string {
		$payload = $ts . "\n" . $nonce . "\n" . strtoupper( $method ) . "\n" . $route . "\n" . hash( 'sha256', $body );
		return hash_hmac( 'sha256', $payload, $secret );
	}

	/**
	 * Verify a request the CLOUD signed and sent to us.
	 *
	 * The reverse of every other call in this class. Scheduled runs originate in
	 * the service, so it signs with the same shared secret and this side checks
	 * it: same payload layout, same ±5 minute window, constant-time compare. A
	 * site that has never paired has no secret, so this can only ever return
	 * false there.
	 *
	 * @param array $headers { timestamp, nonce, signature } from the request.
	 */
	public static function verify_incoming( string $method, string $route, string $body, array $headers ): bool {
		$secret = self::secret();
		if ( '' === $secret ) {
			return false;
		}
		$ts        = (string) ( $headers['timestamp'] ?? '' );
		$nonce     = (string) ( $headers['nonce'] ?? '' );
		$signature = (string) ( $headers['signature'] ?? '' );
		if ( '' === $ts || '' === $nonce || '' === $signature ) {
			return false;
		}
		if ( abs( time() - (int) $ts ) > 300 ) {
			return false;
		}
		return hash_equals( self::signature( $secret, $ts, $nonce, $method, $route, $body ), $signature );
	}

	/**
	 * Does the given entitlements payload permit cloud resize? Pure gating so
	 * the free/Pro boundary is testable and enforced identically wherever
	 * it's checked.
	 *
	 * @param array $entitlements Decoded /me payload: { plan, features?: string[], resize_remaining?: int }.
	 */
	public static function plan_allows_resize( array $entitlements ): bool {
		$plan = (string) ( $entitlements['plan'] ?? 'free' );
		if ( 'free' === $plan || '' === $plan ) {
			return false;
		}
		// A subscription Stripe is still trying to collect on keeps its plan, so
		// the plan alone no longer answers this. Without the status check the UI
		// would offer a store with a failed card a button the cloud then 402s.
		$sub_status = (string) ( $entitlements['subscriptionStatus'] ?? 'active' );
		if ( 'past_due' === $sub_status || 'unpaid' === $sub_status ) {
			return false;
		}
		$features = (array) ( $entitlements['features'] ?? array() );
		if ( ! empty( $features ) && ! in_array( 'resize', $features, true ) ) {
			return false;
		}
		// A metered plan with a remaining balance, or an unmetered paid plan.
		if ( array_key_exists( 'resize_remaining', $entitlements ) ) {
			return (int) $entitlements['resize_remaining'] > 0;
		}
		return true;
	}

	/**
	 * Why resizing is unavailable, in the merchant's own terms.
	 *
	 * plan_allows_resize() answers three different situations with one false:
	 * never subscribed, card failed, allowance spent. Reporting all three as
	 * "not available on your plan" sends two of them looking for an upgrade
	 * they already have, and one of those paths starts a second subscription.
	 *
	 * @param array $status A status() payload.
	 */
	public static function resize_blocked_reason( array $status ): string {
		$sub_status = (string) ( $status['subscription_status'] ?? 'active' );
		if ( 'past_due' === $sub_status || 'unpaid' === $sub_status ) {
			return __( 'Your last payment failed. Update your card under Manage billing to keep using image resizing.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' );
		}
		if ( ! empty( $status['has_subscription'] ) && 0 === (int) ( $status['resize_remaining'] ?? -1 ) ) {
			return __( 'You have used every resize credit on your plan this month. Your allowance resets on the 1st.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' );
		}
		return __( 'Image resizing is not included in your plan.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' );
	}

	// --- Connection state -----------------------------------------------------

	public static function is_connected(): bool {
		return '' !== (string) get_option( self::OPT_SECRET, '' );
	}

	public static function secret(): string {
		return (string) get_option( self::OPT_SECRET, '' );
	}

	public static function site_id(): string {
		return (string) get_option( self::OPT_SITE_ID, '' );
	}

	/** Store pairing credentials (called after the cloud handshake). */
	public static function connect( string $secret, string $site_id ): void {
		update_option( self::OPT_SECRET, $secret, false );
		update_option( self::OPT_SITE_ID, $site_id, false );
	}

	/**
	 * Mint (or rotate) this site's shared secret and return the credentials the
	 * cloud stores against the user's WPZealot account. Called from the pairing
	 * handshake once the one-time token is verified. The siteId is stable across
	 * re-pairings so the cloud keeps one identity per site.
	 *
	 * @return array { siteId:string, secret:string }
	 */
	public static function create_credentials(): array {
		$site_id = self::site_id();
		if ( '' === $site_id ) {
			$site_id = wp_generate_uuid4();
			update_option( self::OPT_SITE_ID, $site_id, false );
		}
		$secret = wp_generate_password( 64, false, false );
		update_option( self::OPT_SECRET, $secret, false );
		delete_transient( self::OPT_PLAN ); // force a fresh entitlements fetch
		return array(
			'siteId' => $site_id,
			'secret' => $secret,
		);
	}

	/** Connection + entitlement summary for the UI (never throws; safe default). */
	public function status(): array {
		$ent = $this->entitlements();
		return array(
			'connected'           => self::is_connected(),
			'plan'                => (string) ( $ent['plan'] ?? 'free' ),
			'features'            => array_values( (array) ( $ent['features'] ?? array() ) ),
			'can_resize'          => self::plan_allows_resize( $ent ),
			'resize_remaining'    => isset( $ent['resize_remaining'] ) ? (int) $ent['resize_remaining'] : null,
			// Whether a subscription exists at all, which is not the same as
			// being on Pro. The UI needs both: a store whose card failed has a
			// subscription and no Pro access, and must be sent to the billing
			// portal rather than to a second checkout.
			'has_subscription'    => (bool) ( $ent['hasSubscription'] ?? false ),
			'subscription_status' => (string) ( $ent['subscriptionStatus'] ?? 'active' ),
		);
	}

	/** Does the current plan include a gated feature (resize|undo|variations|scheduling)? */
	public function can_use( string $feature ): bool {
		return in_array( $feature, (array) ( $this->entitlements()['features'] ?? array() ), true );
	}

	/**
	 * Start a Stripe Checkout for the Pro upgrade. Returns the hosted checkout
	 * URL to redirect the browser to, or WP_Error.
	 *
	 * @param string $interval   'monthly' | 'yearly'.
	 * @param string $return_url Where Stripe bounces back to.
	 * @return string|WP_Error
	 */
	public function start_checkout( string $interval, string $return_url ) {
		$res = $this->request( 'POST', '/billing/checkout', array( 'interval' => $interval, 'returnUrl' => $return_url ) );
		return self::url_from( $res );
	}

	/** Open the Stripe Customer Portal to manage the subscription. */
	public function billing_portal( string $return_url ) {
		$res = $this->request( 'POST', '/billing/portal', array( 'returnUrl' => $return_url ) );
		return self::url_from( $res );
	}

	/** Pull a { url } out of a cloud response, or a WP_Error with the reason. */
	private static function url_from( $res ) {
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 200 !== (int) ( $res['status'] ?? 0 ) || empty( $res['data']['url'] ) ) {
			return new WP_Error( 'wpz_pis_billing', (string) ( $res['data']['error'] ?? __( 'Billing is unavailable right now.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) ) );
		}
		return (string) $res['data']['url'];
	}

	/**
	 * Forget the cloud connection.
	 *
	 * Revokes the SECRET only. The site id is deliberately kept: it is this
	 * site's identity in the cloud and the key a subscription hangs off, so
	 * deleting it stranded the paid record and made the next Connect mint a
	 * fresh id, which then needed its own checkout. Disconnecting and
	 * reconnecting therefore billed a merchant twice and left the first
	 * subscription unreachable from Manage billing.
	 *
	 * is_connected() reads the secret, so this still reports as disconnected.
	 * create_credentials() reuses the kept id on the next pairing.
	 */
	public static function disconnect(): void {
		delete_option( self::OPT_SECRET );
		delete_transient( self::OPT_PLAN );
	}

	// --- Requests -------------------------------------------------------------

	/** Signed headers for a request, using the stored secret. */
	private function sign_headers( string $method, string $route, string $body ): array {
		$ts    = (string) time();
		$nonce = wp_generate_password( 32, false, false );
		return array(
			'Content-Type'    => 'application/json',
			'X-Wpz-Site'      => self::site_id(),
			'X-Wpz-Timestamp' => $ts,
			'X-Wpz-Nonce'     => $nonce,
			'X-Wpz-Signature' => self::signature( self::secret(), $ts, $nonce, $method, $route, $body ),
		);
	}

	/**
	 * Perform a signed cloud request.
	 *
	 * @return array|WP_Error { status:int, data:array } on success.
	 */
	public function request( string $method, string $route, array $payload = array() ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'wpz_pis_not_connected', __( 'Not connected to the WPZealot cloud.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) );
		}
		$body    = empty( $payload ) ? '' : (string) wp_json_encode( $payload );
		$args    = array(
			'method'  => strtoupper( $method ),
			'headers' => $this->sign_headers( $method, $route, $body ),
			'body'    => $body,
			'timeout' => 30,
		);
		$url     = WPZ_PIS_CLOUD_URL . $route;
		$transport = $this->transport ?? 'wp_remote_request';
		$res       = call_user_func( $transport, $url, $args );

		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$status = (int) wp_remote_retrieve_response_code( $res );
		$data   = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		return array( 'status' => $status, 'data' => is_array( $data ) ? $data : array() );
	}

	/**
	 * Current entitlements (plan/usage), cached briefly. Returns a safe free
	 * default when disconnected or the cloud is unreachable.
	 */
	public function entitlements(): array {
		$cached = get_transient( self::OPT_PLAN );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$default = array( 'plan' => 'free' );
		if ( ! self::is_connected() ) {
			return $default;
		}
		$res = $this->request( 'GET', '/me' );
		if ( is_wp_error( $res ) || 200 !== $res['status'] ) {
			return $default;
		}
		set_transient( self::OPT_PLAN, $res['data'], 5 * MINUTE_IN_SECONDS );
		return $res['data'];
	}

	public function can_resize(): bool {
		return self::plan_allows_resize( $this->entitlements() );
	}

	/**
	 * Ask the cloud to resize/optimize one image. The cloud fetches + transforms
	 * it through the image CDN and returns the optimized bytes (base64), so the
	 * CDN credentials + transform recipe never touch the site.
	 *
	 * @param int    $attachment_id Attachment being optimized (for cloud logging/metering).
	 * @param string $url           Public URL of the source image.
	 * @param array  $options       { max_dim:int, quality:int|'auto', format:'auto'|'webp'|'keep' }.
	 * @return array|WP_Error { status:int, data:{ data:base64, bytes:int, format:string, remaining?:int } }
	 */
	public function resize_image( int $attachment_id, string $url, array $options ) {
		return $this->request(
			'POST',
			'/resize',
			array(
				'image'   => array( 'id' => $attachment_id, 'url' => $url ),
				'options' => $options,
			)
		);
	}

	/**
	 * Fetch a batch of remote images through the cloud.
	 *
	 * The cloud does the downloading — it validates that each response really is
	 * an image, enforces a size cap and timeout, and blocks private/internal
	 * hosts. That keeps slow or hostile sources from tying up a PHP request, and
	 * works on hosts that block outbound HTTP. Returns the raw response; the
	 * caller sideloads the bytes into the media library.
	 *
	 * @param string[] $urls Up to 20 per call (the cloud truncates beyond that).
	 * @return array|WP_Error
	 */
	public function ingest_urls( array $urls ) {
		return $this->request( 'POST', '/ingest', array( 'urls' => array_values( $urls ) ) );
	}

	/**
	 * SFTP source.
	 *
	 * The connection, the credentials and the fetching all live in the cloud.
	 * This plugin never opens an SSH connection and never stores a supplier
	 * password: it asks the service to do the work and sideloads what comes
	 * back, exactly as it does for remote URLs.
	 *
	 * @return array|WP_Error
	 */
	public function sftp_get() {
		return $this->request( 'GET', '/sftp' );
	}

	/** @return array|WP_Error */
	public function sftp_save( array $config ) {
		return $this->request( 'POST', '/sftp/save', $config );
	}

	/** @return array|WP_Error */
	public function sftp_forget() {
		return $this->request( 'POST', '/sftp/forget' );
	}

	/** @return array|WP_Error */
	public function sftp_test() {
		return $this->request( 'POST', '/sftp/test' );
	}

	/**
	 * Fetch a batch. The cloud caps the batch itself; `skip` walks a large
	 * folder over several calls so this site only ever holds a few images at a
	 * time, which is what its memory limit, not the cloud's, can take.
	 *
	 * @return array|WP_Error
	 */
	public function sftp_pull( int $skip = 0 ) {
		return $this->request( 'POST', '/sftp/pull', array( 'skip' => max( 0, $skip ) ) );
	}
}
