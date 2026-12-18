<?php
/**
 * Plugin Name: Zealot Bulk Image Assign by SKU for WooCommerce
 * Plugin URI:  https://wpzealot.com/docs/product-images-by-sku/
 * Description: Bulk-match media library images to WooCommerce products by SKU. Name files <sku>_main.jpg and <sku>_1.jpg (the Amazon convention), scan, preview, and assign featured + gallery images at any scale.
 * Version:     0.11.1
 * Author:      WPZealot
 * Author URI:  https://wpzealot.com
 * License:     GPL-2.0-or-later
 * Text Domain: zealot-bulk-image-assign-by-sku-for-woocommerce
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 *
 * Matching runs locally on your server (filename → SKU is plain string work; no
 * images leave the site). The optional resize/optimization feature connects to
 * the WPZealot cloud service — see readme.txt for what data is exchanged.
 */

defined( 'ABSPATH' ) || exit;

define( 'WPZ_PIS_VERSION', '0.11.1' );
define( 'WPZ_PIS_PLUGIN_FILE', __FILE__ );
define( 'WPZ_PIS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPZ_PIS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Cloud service base URL (optional resize/optimization + licensing).
 *
 * A domain we own, never the raw execute-api hostname: every installed site
 * is pinned to whatever ships here, so an AWS-generated name would tie every
 * merchant to one API id and strand them all if the stack were ever recreated
 * or moved. This one can be repointed without anybody noticing.
 *
 * Override in wp-config.php for staging/dev:
 *   define( 'WPZ_PIS_CLOUD_URL', 'https://dev.example.com' );
 */
if ( ! defined( 'WPZ_PIS_CLOUD_URL' ) ) {
	define( 'WPZ_PIS_CLOUD_URL', 'https://images-by-sku.wpzealot.com' );
}

// Shared WPZealot hub menu. The loader boots the newest copy present on the
// site, so a stale sibling can no longer shadow this one.
require_once WPZ_PIS_PLUGIN_DIR . 'includes/wpzealot-hub-loader.php';
\WPZealot\Hub\Loader::register( '2.0.3', WPZ_PIS_PLUGIN_DIR . 'includes/wpzealot-hub.php' );

require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-normalizer.php';
require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-resolver.php';
require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-upload-capture.php';
require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-index.php';
require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-matcher.php';
require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-rollback.php';
require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-applier.php';
require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-scanner.php';
require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-queue.php';
require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-cloud.php';
require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-optimizer.php';
require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-ingest.php';
require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-rest.php';
require_once WPZ_PIS_PLUGIN_DIR . 'includes/class-wpz-pis-admin.php';

/**
 * Activation: create the rollback table. Every apply run snapshots each
 * product's prior featured image + gallery here before writing, so a completed
 * run can be reverted in one click.
 */
function wpz_pis_activate() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = $wpdb->prefix . 'wpz_pis_rollback';
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			run_id VARCHAR(64) NOT NULL,
			product_id BIGINT UNSIGNED NOT NULL,
			prev_thumbnail_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			prev_gallery VARCHAR(2000) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY run (run_id),
			KEY product (product_id)
		) {$charset};"
	);
	update_option( 'wpz_pis_db_version', WPZ_PIS_VERSION, false );
}
register_activation_hook( __FILE__, 'wpz_pis_activate' );

/** Deactivation: stop the optional daily history clean-up (admin_init restores it). */
function wpz_pis_deactivate() {
	Wpz_Pis_Rollback::unschedule();
}
register_deactivation_hook( __FILE__, 'wpz_pis_deactivate' );

/**
 * One-time steps for sites updating in place, where the activation hook never
 * runs. Compares the stored version, so each step runs once per site.
 */
function wpz_pis_maybe_upgrade() {
	$from = (string) get_option( 'wpz_pis_db_version', '' );
	if ( '' === $from || version_compare( $from, WPZ_PIS_VERSION, '>=' ) ) {
		return;
	}
	if ( version_compare( $from, '0.11.0', '<' ) ) {
		// Before 0.11.0 every run left a progress record in wp_options forever.
		// Clear them in the background: an old store can hold thousands.
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( Wpz_Pis_Rollback::PURGE_HOOK, array(), Wpz_Pis_Queue::GROUP );
		} else {
			Wpz_Pis_Rollback::purge_orphan_progress();
		}
	}
	update_option( 'wpz_pis_db_version', WPZ_PIS_VERSION, false );
}
add_action( 'admin_init', 'wpz_pis_maybe_upgrade' );

add_action( 'init', array( 'Wpz_Pis_Admin', 'init' ) );
add_action( 'rest_api_init', array( 'Wpz_Pis_Rest', 'register_routes' ) );
Wpz_Pis_Upload_Capture::init();
Wpz_Pis_Index::init();
Wpz_Pis_Queue::init();
Wpz_Pis_Rollback::init();

/** WooCommerce is required for every match/apply path; degrade loudly, not fatally. */
function wpz_pis_wc_active(): bool {
	return class_exists( 'WooCommerce' );
}
add_action(
	'admin_notices',
	function () {
		if ( ! wpz_pis_wc_active() && current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>' .
				esc_html__( 'Bulk Image Assign by SKU requires WooCommerce to be installed and active.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) .
				'</p></div>';
		}
	}
);
