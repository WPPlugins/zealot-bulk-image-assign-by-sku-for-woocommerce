<?php
/**
 * Admin screen: registers this app under the shared "WPZealot" menu, enqueues
 * the React SPA bundle, and renders its mount point. The SPA talks to the local
 * wpz-pis/v1 REST API (authenticated by the logged-in user's cookie + nonce).
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Admin {

	const SLUG       = 'zealot-bulk-image-assign-by-sku-for-woocommerce';
	const CAPABILITY = 'manage_woocommerce';

	/** Hook suffix of our page, for scoping asset enqueues. */
	private static $page_hook = '';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'wpzealot_registered_apps', array( __CLASS__, 'register_app' ) );
		add_action( 'admin_post_wpz_pis_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_wpz_pis_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_wpz_pis_wc_match_off', array( __CLASS__, 'handle_wc_match_off' ) );
	}

	private static function page_url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Add our submenu under the shared WPZealot hub.
	 *
	 * The shared hub registers the parent on admin_menu priority 5. This runs at
	 * the default 10, so the parent is always already there.
	 */
	public static function register_menu(): void {
		self::$page_hook = (string) add_submenu_page(
			'wpzealot',
			__( 'Bulk Image Assign by SKU', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
			__( 'Bulk Image Assign by SKU', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Self-register for the hub landing page listing.
	 *
	 * The 'slug' is the WordPress.org slug, and it is what stops the hub
	 * advertising this plugin back at someone who is already running it: the hub
	 * carries a curated card for the same slug and drops it when it sees this.
	 */
	public static function register_app( array $apps ): array {
		$apps[] = array(
			'label'       => __( 'Bulk Image Assign by SKU', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
			'url'         => admin_url( 'admin.php?page=' . self::SLUG ),
			'description' => __( 'Match media library images to products by SKU', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
			'slug'        => 'zealot-bulk-image-assign-by-sku-for-woocommerce',
		);
		return $apps;
	}

	/** Enqueue the built SPA + config on our page only. */
	public static function enqueue( string $hook ): void {
		if ( $hook !== self::$page_hook ) {
			return;
		}

		// Stripe bounces back here with ?upgraded=1 straight after checkout. The
		// entitlement cache is minutes old at that point and still says "free",
		// so without this the customer pays and is told they're on the free plan
		// — the worst possible moment for a stale read. Drop the cache so the
		// status below is fetched fresh.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only cache bust on a redirect we initiated.
		if ( isset( $_GET['upgraded'] ) ) {
			delete_transient( Wpz_Pis_Cloud::OPT_PLAN );
		}

		$js  = WPZ_PIS_PLUGIN_DIR . 'assets/app/wpz-pis.js';
		$css = WPZ_PIS_PLUGIN_DIR . 'assets/app/wpz-pis.css';

		if ( file_exists( $js ) ) {
			// The watermark logo is chosen with the standard media modal, so the
			// merchant picks (or uploads) a file instead of pasting a URL.
			wp_enqueue_media();
			// React comes from WordPress, not the bundle: wp-element loads
			// window.React and wp.element (createRoot) before the app.
			wp_enqueue_script(
				'wpz-pis-app',
				WPZ_PIS_PLUGIN_URL . 'assets/app/wpz-pis.js',
				array( 'wp-element' ),
				WPZ_PIS_VERSION,
				true
			);
			wp_add_inline_script(
				'wpz-pis-app',
				'window.wpzPis = ' . wp_json_encode(
					array(
						'restUrl' => esc_url_raw( rest_url( Wpz_Pis_Rest::NS ) ),
						'nonce'   => wp_create_nonce( 'wp_rest' ),
						'cloud'   => array_merge(
							( new Wpz_Pis_Cloud() )->status(),
							array( 'enabled' => self::cloud_enabled() )
						),
					)
				) . ';',
				'before'
			);
		}
		if ( file_exists( $css ) ) {
			wp_enqueue_style( 'wpz-pis-app', WPZ_PIS_PLUGIN_URL . 'assets/app/wpz-pis.css', array(), WPZ_PIS_VERSION );
		}
	}

	/** Render the app page. */
	public static function render_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$built = file_exists( WPZ_PIS_PLUGIN_DIR . 'assets/app/wpz-pis.js' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Bulk Image Assign by SKU', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Name your image files after the product SKU, then scan to assign them in bulk.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ); ?>
			</p>

			<?php self::render_notices(); ?>
			<?php self::render_wc_match_notice(); ?>

			<?php if ( ! wpz_pis_wc_active() ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'WooCommerce is not active. Activate it to scan and match products.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ); ?></p></div>
			<?php elseif ( ! $built ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'The app bundle is not built yet. Run "npm install && npm run build" in the app/ directory.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ); ?></p></div>
			<?php else : ?>
				<div id="wpz-pis-app"></div>
			<?php endif; ?>

			<?php self::render_cloud_section(); ?>
		</div>
		<?php
	}

	/** ?paired / ?disconnected admin notices after the pairing round-trip. */
	private static function render_notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display flags on a redirect back.
		if ( isset( $_GET['paired'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Connected to the WPZealot cloud. Image resizing is available on paid plans.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) . '</p></div>';
		} elseif ( isset( $_GET['wc_match_off'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'WooCommerce SKU matching is off. New uploads now wait for you to scan, preview and apply them.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) . '</p></div>';
		} elseif ( isset( $_GET['disconnected'] ) ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'Disconnected from the WPZealot cloud.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) . '</p></div>';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Is the cloud layer live? Off by default until the backend is deployed, so
	 * we never show a Connect button that redirects nowhere. Flip on with
	 * `define( 'WPZ_PIS_CLOUD_ENABLED', true )` in wp-config.php (or the filter),
	 * and it always shows once a site is already connected.
	 */
	/**
	 * Should the cloud section and the Pro upsells be shown?
	 *
	 * Defaults to ON. It used to require WPZ_PIS_CLOUD_ENABLED or an existing
	 * connection, which meant a free site showed no cloud section, no Connect
	 * button and no Pro teasers at all: the upsell only ever reached people who
	 * had already opted in, and a merchant on the free plan had no way to
	 * discover that resize, URL import or SFTP existed. Nothing here enables a
	 * paid feature; the entitlement checks are server-side and unchanged.
	 *
	 * Set `define( 'WPZ_PIS_CLOUD_ENABLED', false )` to hide it (agencies who
	 * do not want the upsell in front of their clients), or filter it. A
	 * connected site always shows the section so it can be managed.
	 */
	private static function cloud_enabled(): bool {
		$enabled = defined( 'WPZ_PIS_CLOUD_ENABLED' ) ? (bool) WPZ_PIS_CLOUD_ENABLED : true;
		$enabled = $enabled || Wpz_Pis_Cloud::is_connected();
		return (bool) apply_filters( 'wpz_pis_cloud_enabled', $enabled );
	}

	/** The "Cloud (optional)" panel: connect to unlock resize/optimization. */
	private static function render_cloud_section(): void {
		if ( ! self::cloud_enabled() ) {
			return;
		}
		$status = ( new Wpz_Pis_Cloud() )->status();
		$action = esc_url( admin_url( 'admin-post.php' ) );
		?>
		<hr style="margin:2em 0 1em;">
		<h2 id="wpz-pis-cloud"><?php esc_html_e( 'Cloud (optional)', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ); ?></h2>
		<?php if ( $status['connected'] ) : ?>
			<p>
				<span class="wpz-pis-ok" style="color:#00a32a;font-weight:700;">✓</span>
				<?php
				printf(
					/* translators: %s: plan name */
					esc_html__( 'Connected to the WPZealot cloud. Plan: %s.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
					'<strong>' . esc_html( ucfirst( $status['plan'] ) ) . '</strong>'
				);
				if ( null !== $status['resize_remaining'] ) {
					printf(
						/* translators: %d: number of image resize credits left on the current plan */
						' ' . esc_html__( '%d resize credits remaining this month.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
						(int) $status['resize_remaining']
					);
				}
				// The plan still reads Pro while Stripe retries a failed card, which
				// is correct but would otherwise leave the merchant wondering why
				// every cloud action is refused.
				if ( in_array( $status['subscription_status'], array( 'past_due', 'unpaid' ), true ) ) {
					echo ' <strong>' . esc_html__( 'Your last payment failed. Open the plugin page and choose Manage billing to update your card.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) . '</strong>';
				}
				?>
			</p>
			<form method="post" action="<?php echo $action; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>">
				<?php wp_nonce_field( 'wpz_pis_disconnect' ); ?>
				<input type="hidden" name="action" value="wpz_pis_disconnect">
				<button class="button"><?php esc_html_e( 'Disconnect', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ); ?></button>
			</form>
		<?php else : ?>
			<p class="description" style="max-width:640px;">
				<?php esc_html_e( 'The plugin works fully without the cloud. Connect only if you want to resize and optimize product images without a separate image-optimization plugin.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ); ?>
			</p>
			<form method="post" action="<?php echo $action; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>">
				<?php wp_nonce_field( 'wpz_pis_connect' ); ?>
				<input type="hidden" name="action" value="wpz_pis_connect">
				<button class="button button-secondary"><?php esc_html_e( 'Connect to WPZealot cloud', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ); ?></button>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * Start pairing: mint a one-time token and hand off to the cloud, which will
	 * call back POST /pairing/claim to redeem it for credentials.
	 */
	public static function handle_connect(): void {
		if ( ! current_user_can( self::CAPABILITY ) || ! check_admin_referer( 'wpz_pis_connect' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) );
		}
		$token = wp_generate_password( 64, false, false );
		set_transient( Wpz_Pis_Cloud::PAIR_TOKEN, $token, Wpz_Pis_Cloud::PAIR_TTL );

		// The REST base the cloud will call back to. Local/dev sites aren't
		// internet-reachable — define WPZ_PIS_REST_URL in wp-config.php with a
		// tunnel URL so pairing advertises an address the cloud can reach.
		$rest = defined( 'WPZ_PIS_REST_URL' ) ? WPZ_PIS_REST_URL : esc_url_raw( rest_url( Wpz_Pis_Rest::NS ) );

		$url = add_query_arg(
			array(
				'site'   => rawurlencode( home_url() ),
				'rest'   => rawurlencode( $rest ),
				'token'  => $token,
				'return' => rawurlencode( self::page_url() ),
			),
			WPZ_PIS_CLOUD_URL . '/pair'
		);
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external cloud URL we own
		exit;
	}

	public static function handle_disconnect(): void {
		if ( ! current_user_can( self::CAPABILITY ) || ! check_admin_referer( 'wpz_pis_disconnect' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) );
		}
		Wpz_Pis_Cloud::disconnect();
		wp_safe_redirect( add_query_arg( 'disconnected', '1', self::page_url() ) );
		exit;
	}

	/** WooCommerce core's own "match featured image by SKU" setting (8.3+). */
	const WC_MATCH_OPTION = 'woocommerce_product_match_featured_image_by_sku';

	/** Is WooCommerce setting featured images by filename behind our back? */
	public static function wc_match_enabled(): bool {
		return function_exists( 'wc_string_to_bool' )
			? wc_string_to_bool( get_option( self::WC_MATCH_OPTION ) )
			: 'yes' === get_option( self::WC_MATCH_OPTION );
	}

	/**
	 * Explain WooCommerce's own SKU matching, and offer to switch it off.
	 *
	 * Deliberately not an activation-time write and not a dashboard-wide
	 * notice. It is somebody else's setting, so it is shown only on our screen,
	 * only while it is on, and only ever changed by an explicit click.
	 *
	 * It matters because the two do different things and the difference is
	 * invisible: core sets a featured image the moment a file is uploaded, so
	 * that image never passes through our preview and never gets resized,
	 * optimized or watermarked. A merchant sees images appear "already applied"
	 * and reasonably assumes we did it.
	 */
	public static function render_wc_match_notice(): void {
		if ( ! self::wc_match_enabled() ) {
			return;
		}
		$settings_url = admin_url( 'admin.php?page=wc-settings&tab=products&section=advanced' );
		?>
		<div class="notice notice-warning inline">
			<p>
				<strong><?php esc_html_e( 'WooCommerce is also matching images by SKU.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ); ?></strong>
			</p>
			<p>
				<?php esc_html_e( 'WooCommerce has its own setting that sets a product\'s featured image as soon as you upload a file whose name matches the SKU. It is on right now, which is why some images appear on products before you scan.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ); ?>
			</p>
			<p>
				<?php esc_html_e( 'Those uploads skip this plugin entirely: no preview before anything is written, no undo, no gallery or variation images, and no resizing, optimizing or watermarking. We recommend turning it off and letting this plugin handle matching.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ); ?>
			</p>
			<p>
				<a
					class="button button-primary"
					href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wpz_pis_wc_match_off' ), 'wpz_pis_wc_match_off' ) ); ?>"
				>
					<?php esc_html_e( 'Turn off WooCommerce SKU matching', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( $settings_url ); ?>">
					<?php esc_html_e( 'View the setting', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/** Switch WooCommerce's setting off, on an explicit click and never otherwise. */
	public static function handle_wc_match_off(): void {
		if ( ! current_user_can( self::CAPABILITY ) || ! check_admin_referer( 'wpz_pis_wc_match_off' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) );
		}
		update_option( self::WC_MATCH_OPTION, 'no' );
		wp_safe_redirect( add_query_arg( 'wc_match_off', '1', self::page_url() ) );
		exit;
	}
}
