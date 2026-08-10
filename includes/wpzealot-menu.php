<?php
/**
 * Shared "WPZealot" parent admin menu.
 *
 * Copied verbatim into each WPZealot plugin. The function_exists + the
 * $admin_page_hooks guard mean whichever WPZealot plugin loads first defines
 * these and creates the top-level menu; the rest reuse it and just add their
 * own submenu. Each app self-registers for the hub via the
 * 'wpzealot_registered_apps' filter. When a dedicated WPZealot core
 * plugin/library exists, this file can move there unchanged.
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wpzealot_register_parent_menu' ) ) {

	/** Register the top-level "WPZealot" menu once. Call from each plugin's admin_menu. */
	function wpzealot_register_parent_menu(): void {
		global $admin_page_hooks;
		if ( isset( $admin_page_hooks['wpzealot'] ) ) {
			return; // another WPZealot plugin already created the parent
		}
		add_menu_page(
			__( 'WPZealot', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
			__( 'WPZealot', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
			// Lowest common denominator for WPZealot apps on this site; each
			// app's own submenu capability does the real gating.
			'manage_options',
			'wpzealot',
			'wpzealot_render_hub',
			wpzealot_menu_icon(),
			56 // just below Settings/WooCommerce
		);
	}

	/**
	 * Brand menu icon: a monochrome "WZ" monogram, built to a data URI at
	 * runtime (raw SVG stays readable/tweakable here). Stroked in the default
	 * admin-menu grey so it sits natively in the sidebar and reads at 20px.
	 */
	function wpzealot_menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#a7aaad" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">'
			. '<path d="M2.5 6 L5 18 L7.5 10.5 L10 18 L12.5 6"/>'
			. '<path d="M14 6 H21.5 L14 18 H21.5"/>'
			. '</svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/** The hub landing page: lists the installed WPZealot apps that self-registered. */
	function wpzealot_render_hub(): void {
		$apps = apply_filters( 'wpzealot_registered_apps', array() );
		$logo = apply_filters( 'wpzealot_logo_url', '' ); // any app can supply the brand logo
		echo '<div class="wrap">';
		if ( $logo ) {
			echo '<img src="' . esc_url( $logo ) . '" alt="WPZealot" style="max-width:200px;height:auto;margin:12px 0;display:block;" />';
			echo '<h1 class="screen-reader-text">WPZealot</h1>';
		} else {
			echo '<h1>WPZealot</h1>';
		}
		echo '<p>' . esc_html__( 'Your installed WPZealot apps:', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) . '</p><ul class="ul-disc">';
		if ( empty( $apps ) ) {
			echo '<li>' . esc_html__( 'No apps registered yet.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) . '</li>';
		} else {
			foreach ( $apps as $app ) {
				printf(
					'<li><a href="%s"><strong>%s</strong></a>%s</li>',
					esc_url( $app['url'] ?? '#' ),
					esc_html( $app['label'] ?? '' ),
					isset( $app['description'] ) ? ': ' . esc_html( $app['description'] ) : ''
				);
			}
		}
		echo '</ul></div>';
	}

	/** Rename the auto-created first submenu (repeats the parent title) to "Apps". */
	function wpzealot_rename_hub_submenu(): void {
		global $submenu;
		if ( isset( $submenu['wpzealot'][0][2] ) && 'wpzealot' === $submenu['wpzealot'][0][2] ) {
			$submenu['wpzealot'][0][0] = __( 'Apps', 'zealot-bulk-image-assign-by-sku-for-woocommerce' );
		}
	}
	add_action( 'admin_menu', 'wpzealot_rename_hub_submenu', 999 );
}
