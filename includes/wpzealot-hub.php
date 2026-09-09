<?php
/**
 * The "WPZealot" hub page: the family index, and the only place this plugin
 * family ever promotes itself.
 *
 * Copied into each WPZealot plugin and booted by wpzealot-hub-loader.php, which
 * picks the newest copy on the site. Bump VERSION on every change or older
 * copies will keep winning.
 *
 * ONE THING MUST BE CHANGED PER COPY: the 'wpzealot' text domain below has to
 * be swapped for the host plugin's own text domain, or Plugin Check reports a
 * domain mismatch. The canonical copy uses 'wpzealot'; run dev/sync-hub.sh
 * rather than hand-editing, because the last hand-edit drifted.
 *
 * Deliberate constraints, all of them from the WordPress.org rules:
 *
 * - Nothing here renders outside this screen. No admin notice, no dashboard
 *   widget, no filtering of the Add Plugins screen. Guideline 11 allows
 *   promotion "only on the plugin's setting page", and Jetpack was publicly
 *   warned in 2019 for pushing upsells into core's plugin search results.
 * - Only WordPress.org-hosted plugins get an install button. The Sept 2024
 *   guidance on plugins installing other plugins permits it for directory
 *   plugins and requires manual installation for everything else.
 * - One button per card, nothing pre-selected, one plugin at a time, every card
 *   links to the plugin's own directory page, and the install runs through
 *   core's wp.updates rather than a bespoke installer. That is the guidance's
 *   list of five, point for point.
 * - The promo section removes itself once everything is installed.
 *
 * Namespaced on purpose, and the namespace declaration has to be the first
 * statement in the file, so ABSPATH is checked just after it. These names are
 * shared across every WPZealot plugin, which is the design, but that also means
 * they match no single plugin's prefix. Keeping them out of the global
 * namespace is what stops Plugin Check's prefix scanner reading "wpzealot" as a
 * plugin's dominant prefix and then reporting that plugin's own correctly
 * prefixed globals against it. That is not hypothetical: it turned two
 * warnings into eleven on Bulk Product Import.
 */

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Shared across the WPZealot plugin family by design; one agreed name is what lets the newest copy win. Same pattern as a bundled library such as Action Scheduler.
namespace WPZealot\Hub;

defined( 'ABSPATH' ) || exit;

// No class_exists guard here, deliberately. PHP early-binds an unconditional
// top-level class declaration at COMPILE time, so a guard of the form
// `if ( class_exists( ... ) ) { return; }` at the top of this file sees the
// class this very file is declaring and returns every time, on the first
// include, in a clean process. The class still exists, so nothing looks broken,
// but the init() call at the bottom never runs and the menu never registers.
// That cost a debugging session; do not add it back.
//
// The loader owns the guard instead, which is where the loading decision is
// made anyway: it boots exactly one payload, once, with require_once.

class Menu {

	const VERSION   = '2.0.1';
	const MENU_SLUG = 'wpzealot';

	/** Directory lookups are slow and rate limited, so cache hard. */
	const CACHE_KEY = 'wpzealot_hub_directory_v1';
	const CACHE_TTL = 43200; // 12 hours.

	/** Shorter, so a transient outage does not blank the cards for half a day. */
	const CACHE_TTL_FAILED = 1800; // 30 minutes.

	/**
	 * The curated family, keyed by WordPress.org slug.
	 *
	 * Only plugins that are actually live in the directory belong here. An entry
	 * for an unreleased plugin would render a card whose button cannot work.
	 * Names and descriptions are fallbacks used when the directory API is
	 * unreachable; when it answers, its copy wins.
	 */
	private static function directory() {
		return array(
			'zealot-bulk-product-import-for-woocommerce' => array(
				'name'        => __( 'Bulk Product Import', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
				'description' => __( 'Map any spreadsheet, start the import, then close the tab. The cloud does the work and writes to your store in small, safe batches.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
			),
			'zealot-bulk-image-assign-by-sku-for-woocommerce' => array(
				'name'        => __( 'Bulk Image Assign by SKU', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
				'description' => __( 'Match media library images to products by SKU. Name files sku_main.jpg, scan, preview, then assign featured and gallery images at any scale.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
			),
		);
	}

	public static function init() {
		// Priority 5 is the takeover. Older copies of wpzealot-menu.php call
		// wpzealot_register_parent_menu() from their own admin_menu callback at
		// the default 10, and every one of them returns early when the parent
		// already exists, so getting there first is all that is needed. Their
		// add_submenu_page() calls still attach, because a submenu does not care
		// which plugin registered its parent.
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 5 );
		add_action( 'admin_menu', array( __CLASS__, 'rename_submenu' ), 999 );
	}

	public static function register_menu() {
		global $admin_page_hooks;

		if ( isset( $admin_page_hooks[ self::MENU_SLUG ] ) ) {
			return;
		}

		$hook = add_menu_page(
			__( 'WPZealot', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
			__( 'WPZealot', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
			// Lowest common denominator for WPZealot apps on this site. Each
			// app's own submenu capability does the real gating.
			'manage_options',
			self::MENU_SLUG,
			array( __CLASS__, 'render' ),
			self::icon(),
			56 // Just below Settings and WooCommerce.
		);

		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'on_load' ) );
		}
	}

	/** Rename the auto-created first submenu, which otherwise repeats the parent title. */
	public static function rename_submenu() {
		global $submenu;
		if ( isset( $submenu[ self::MENU_SLUG ][0][2] ) && self::MENU_SLUG === $submenu[ self::MENU_SLUG ][0][2] ) {
			$submenu[ self::MENU_SLUG ][0][0] = __( 'Apps', 'zealot-bulk-image-assign-by-sku-for-woocommerce' );
		}
	}

	public static function on_load() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	public static function enqueue() {
		// Core's updater JS. Registering it also localizes _wpUpdatesSettings
		// with the 'updates' nonce, which is what wp.updates.installPlugin uses,
		// so there is no nonce for this file to mint or manage.
		wp_enqueue_script( 'updates' );

		// Attached to list-tables, not common, because list-tables.css is where
		// core styles .plugin-card, the class every card here borrows (see
		// render_card()). When wp-admin's stylesheet concatenation is on, inline
		// styles print after the whole bundle and the handle does not matter.
		// When it is off, an inline style prints right after its own handle, and
		// common comes before list-tables, so core's card width and overflow
		// landed AFTER this CSS and won: every card collapsed to a third of its
		// column with its title clipped. Jetpack's Site Accelerator (the
		// photon-cdn module) switches concatenation off site-wide so each core
		// file can be served from c0.wp.com, which is common enough that this
		// was found on a real site. The selectors in css() also outrank core's
		// on specificity, so the handle is belt and the selectors are braces.
		wp_add_inline_style( 'list-tables', self::css() );
		wp_add_inline_script( 'updates', self::js() );
	}

	/**
	 * Brand menu icon: a monochrome "WZ" monogram built to a data URI at
	 * runtime, so the raw SVG stays readable here. Stroked in the default
	 * admin-menu grey so it sits natively in the sidebar and reads at 20px.
	 */
	private static function icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#a7aaad" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">'
			. '<path d="M2.5 6 L5 18 L7.5 10.5 L10 18 L12.5 6"/>'
			. '<path d="M14 6 H21.5 L14 18 H21.5"/>'
			. '</svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/* ---------------------------------------------------------------------
	 * State
	 * ------------------------------------------------------------------- */

	/**
	 * The plugin file for an installed slug, or '' when it is not installed.
	 *
	 * Matches on the containing directory, which is how the directory installs
	 * things, and falls back to the main file's basename because local dev sites
	 * symlink these plugins in under a directory named for the repo rather than
	 * the slug.
	 */
	private static function installed_file( $slug ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( array_keys( get_plugins() ) as $file ) {
			if ( dirname( $file ) === $slug || basename( $file, '.php' ) === $slug ) {
				return $file;
			}
		}

		return '';
	}

	/**
	 * Directory metadata for the curated slugs: icons, descriptions, install counts.
	 *
	 * Cached hard and never allowed to block the page. A failed lookup caches a
	 * negative result briefly so a directory outage does not mean an HTTP
	 * request on every page load, then falls back to the bundled copy above.
	 * Calling api.wordpress.org needs no consent under Guideline 7; it is
	 * WordPress's own API, and core queries it constantly.
	 */
	private static function directory_info() {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		if ( ! function_exists( 'plugins_api' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}

		$info   = array();
		$failed = false;

		foreach ( array_keys( self::directory() ) as $slug ) {
			$response = plugins_api(
				'plugin_information',
				array(
					'slug'   => $slug,
					'fields' => array(
						'icons'             => true,
						'short_description' => true,
						'active_installs'   => true,
						'sections'          => false,
						'tags'              => false,
						'contributors'      => false,
						'screenshots'       => false,
						'versions'          => false,
					),
				)
			);

			if ( is_wp_error( $response ) || ! is_object( $response ) ) {
				$failed = true;
				continue;
			}

			$icons = isset( $response->icons ) && is_array( $response->icons ) ? $response->icons : array();

			$info[ $slug ] = array(
				'name'        => isset( $response->name ) ? (string) $response->name : '',
				'description' => isset( $response->short_description ) ? (string) $response->short_description : '',
				'icon'        => isset( $icons['2x'] ) ? $icons['2x'] : ( isset( $icons['1x'] ) ? $icons['1x'] : ( isset( $icons['svg'] ) ? $icons['svg'] : '' ) ),
				'installs'    => isset( $response->active_installs ) ? (int) $response->active_installs : 0,
				'version'     => isset( $response->version ) ? (string) $response->version : '',
			);
		}

		set_transient( self::CACHE_KEY, $info, $failed ? self::CACHE_TTL_FAILED : self::CACHE_TTL );

		return $info;
	}

	/* ---------------------------------------------------------------------
	 * Render
	 * ------------------------------------------------------------------- */

	public static function render() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared family hook; identical in every WPZealot plugin by design.
		$registered = apply_filters( 'wpzealot_registered_apps', array() );
		$registered = is_array( $registered ) ? $registered : array();

		$curated = self::directory();
		$info    = self::directory_info();

		// Apps that are active. A curated plugin that is active belongs here and
		// not in the promo section, so the promo section is only ever things the
		// reader does not already have.
		$mine = array();
		foreach ( $registered as $app ) {
			if ( empty( $app['label'] ) ) {
				continue;
			}
			$mine[] = array(
				'name'        => $app['label'],
				'description' => isset( $app['description'] ) ? $app['description'] : '',
				'url'         => isset( $app['url'] ) ? $app['url'] : '',
				'slug'        => isset( $app['slug'] ) ? $app['slug'] : '',
				'icon'        => isset( $app['icon'] ) ? $app['icon'] : '',
			);
		}

		$claimed = wp_list_pluck( $mine, 'slug' );

		// Anything curated that is active but did not self-register: an older
		// copy of a sibling. Show it rather than advertising it back at someone
		// who already has it running.
		$promo = array();
		foreach ( $curated as $slug => $fallback ) {
			if ( in_array( $slug, $claimed, true ) ) {
				continue;
			}

			$file   = self::installed_file( $slug );
			$active = $file && is_plugin_active( $file );

			$card = array(
				'slug'        => $slug,
				'file'        => $file,
				'name'        => ! empty( $info[ $slug ]['name'] ) ? $info[ $slug ]['name'] : $fallback['name'],
				'description' => ! empty( $info[ $slug ]['description'] ) ? $info[ $slug ]['description'] : $fallback['description'],
				'icon'        => isset( $info[ $slug ]['icon'] ) ? $info[ $slug ]['icon'] : '',
				'installs'    => isset( $info[ $slug ]['installs'] ) ? $info[ $slug ]['installs'] : 0,
			);

			if ( $active ) {
				$card['url'] = '';
				$mine[]      = $card;
			} else {
				$promo[] = $card;
			}
		}

		echo '<div class="wrap wpz-hub">';

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared family hook; identical in every WPZealot plugin by design.
		$logo = apply_filters( 'wpzealot_logo_url', '' );
		if ( $logo ) {
			printf(
				'<img src="%s" alt="WPZealot" class="wpz-hub-logo" /><h1 class="screen-reader-text">%s</h1>',
				esc_url( $logo ),
				esc_html__( 'WPZealot', 'zealot-bulk-image-assign-by-sku-for-woocommerce' )
			);
		} else {
			echo '<h1>' . esc_html__( 'WPZealot', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) . '</h1>';
		}

		if ( $mine ) {
			echo '<h2>' . esc_html__( 'Your apps', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) . '</h2>';
			echo '<div class="wpz-hub-grid">';
			foreach ( $mine as $app ) {
				self::render_card( $app, 'active' );
			}
			echo '</div>';
		}

		if ( $promo ) {
			echo '<h2>' . esc_html__( 'More from WPZealot', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) . '</h2>';
			echo '<div class="wpz-hub-grid">';
			foreach ( $promo as $app ) {
				self::render_card( $app, $app['file'] ? 'inactive' : 'uninstalled' );
			}
			echo '</div>';
		}

		if ( ! $mine && ! $promo ) {
			echo '<p>' . esc_html__( 'No apps registered yet.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * One card.
	 *
	 * The plugin-card and plugin-card-{slug} class names are core's, and so is
	 * install-now on the button. That is not decoration: core's
	 * wp.updates.installPluginSuccess looks up '.plugin-card-' + slug and swaps
	 * the button to Activate itself, so matching its markup means the success,
	 * error and progress states are handled by core rather than reimplemented.
	 *
	 * Core also styles that class, so the layout rules in css() carry two classes
	 * and are attached to list-tables in enqueue(); the reasons are there.
	 *
	 * @param array  $app   Card data.
	 * @param string $state active|inactive|uninstalled
	 */
	private static function render_card( $app, $state ) {
		$slug = isset( $app['slug'] ) ? $app['slug'] : '';
		$name = isset( $app['name'] ) ? $app['name'] : '';

		printf(
			'<div class="plugin-card wpz-hub-card%s">',
			$slug ? ' plugin-card-' . esc_attr( $slug ) : ''
		);

		echo '<div class="wpz-hub-card-head">';

		if ( ! empty( $app['icon'] ) ) {
			printf( '<img src="%s" alt="" class="wpz-hub-icon" />', esc_url( $app['icon'] ) );
		} else {
			echo '<span class="wpz-hub-icon wpz-hub-icon-blank" aria-hidden="true"></span>';
		}

		echo '<h3>';
		if ( 'active' === $state && ! empty( $app['url'] ) ) {
			printf( '<a href="%s">%s</a>', esc_url( $app['url'] ), esc_html( $name ) );
		} else {
			echo esc_html( $name );
		}
		echo '</h3>';

		echo '</div>';

		if ( ! empty( $app['description'] ) ) {
			echo '<p class="wpz-hub-desc">' . esc_html( wp_strip_all_tags( $app['description'] ) ) . '</p>';
		}

		echo '<div class="wpz-hub-card-foot">';
		echo '<span class="wpz-hub-meta">';
		if ( 'active' === $state ) {
			echo '<span class="wpz-hub-active">' . esc_html__( 'Active', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ) . '</span>';
		} elseif ( ! empty( $app['installs'] ) ) {
			printf(
				/* translators: %s: number of active installations. */
				esc_html__( '%s+ active installs', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
				esc_html( number_format_i18n( $app['installs'] ) )
			);
		}
		echo '</span>';

		echo '<span class="wpz-hub-actions">';
		self::render_action( $app, $state );
		if ( $slug ) {
			printf(
				'<a href="%s" class="wpz-hub-details" target="_blank" rel="noopener noreferrer">%s<span class="screen-reader-text"> %s</span></a>',
				esc_url( 'https://wordpress.org/plugins/' . $slug . '/' ),
				esc_html__( 'View details', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
				esc_html__( '(opens in a new tab)', 'zealot-bulk-image-assign-by-sku-for-woocommerce' )
			);
		}
		echo '</span>';

		echo '</div></div>';
	}

	/**
	 * The one button on a card.
	 *
	 * Capability checks double as the multisite story: on a subsite an ordinary
	 * administrator has neither install_plugins nor activate_plugins, so they
	 * simply get the details link and no button, with no special casing.
	 */
	private static function render_action( $app, $state ) {
		if ( 'active' === $state ) {
			if ( ! empty( $app['url'] ) ) {
				printf(
					'<a href="%s" class="button button-secondary">%s</a>',
					esc_url( $app['url'] ),
					esc_html__( 'Settings', 'zealot-bulk-image-assign-by-sku-for-woocommerce' )
				);
			}
			return;
		}

		$slug = $app['slug'];

		if ( 'inactive' === $state ) {
			if ( ! current_user_can( 'activate_plugin', $app['file'] ) ) {
				return;
			}
			$url = wp_nonce_url(
				self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $app['file'] ) ),
				'activate-plugin_' . $app['file']
			);
			printf(
				'<a href="%s" class="button button-primary">%s</a>',
				esc_url( $url ),
				esc_html__( 'Activate', 'zealot-bulk-image-assign-by-sku-for-woocommerce' )
			);
			return;
		}

		if ( ! current_user_can( 'install_plugins' ) ) {
			return;
		}

		// href is core's real installer URL, so the button still works with
		// JavaScript unavailable. The inline script below intercepts the click
		// when it can and installs in place instead.
		$url = wp_nonce_url(
			self_admin_url( 'update.php?action=install-plugin&plugin=' . rawurlencode( $slug ) ),
			'install-plugin_' . $slug
		);
		printf(
			'<a href="%s" class="install-now button button-primary" data-slug="%s" data-name="%s">%s</a>',
			esc_url( $url ),
			esc_attr( $slug ),
			esc_attr( $app['name'] ),
			esc_html__( 'Install Now', 'zealot-bulk-image-assign-by-sku-for-woocommerce' )
		);
	}

	/* ---------------------------------------------------------------------
	 * Assets, inlined
	 *
	 * The family has no build step and copies files between plugins by hand, so
	 * keeping the copy-paste unit at exactly two files is worth more than
	 * separate .css and .js that would each need syncing four ways.
	 * ------------------------------------------------------------------- */

	private static function css() {
		return '
.wpz-hub-logo { max-width: 200px; height: auto; margin: 12px 0; display: block; }
.wpz-hub h2 { margin: 2em 0 .6em; font-size: 1.1em; }
.wpz-hub-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 16px; }
/* Two classes on purpose: core styles .plugin-card at one class (width, float,
   overflow, radius) and this must win whatever order the stylesheets print in. */
.wpz-hub .wpz-hub-card { display: flex; flex-direction: column; float: none; margin: 0; padding: 18px 20px;
	width: auto; overflow: visible; box-sizing: border-box;
	background: #fff; border: 1px solid #c3c4c7; border-radius: 4px; box-shadow: none; }
.wpz-hub-card-head { display: flex; align-items: center; gap: 12px; }
.wpz-hub-icon { width: 48px; height: 48px; flex: 0 0 48px; border-radius: 4px; object-fit: contain; }
.wpz-hub-icon-blank { background: #f0f0f1; display: inline-block; }
.wpz-hub .wpz-hub-card h3 { margin: 0; font-size: 1.05em; line-height: 1.4; }
.wpz-hub-desc { color: #50575e; margin: 12px 0 0; flex: 1 1 auto; }
.wpz-hub-card-foot { display: flex; align-items: center; justify-content: space-between;
	gap: 12px; margin-top: 16px; padding-top: 14px; border-top: 1px solid #f0f0f1; flex-wrap: wrap; }
.wpz-hub-meta { color: #646970; font-size: 12px; }
.wpz-hub-active { color: #007017; font-weight: 600; }
.wpz-hub-actions { display: flex; align-items: center; gap: 14px; }
.wpz-hub-details { font-size: 13px; text-decoration: none; }
@media screen and (max-width: 782px) { .wpz-hub-grid { grid-template-columns: 1fr; } }
';
	}

	private static function js() {
		// Core binds its own install handler to #plugin-filter, which only
		// exists on the Add Plugins screen, so this page has to bind its own.
		// It still hands off to wp.updates.installPlugin, which owns the request,
		// the nonce, the progress text and the swap to Activate on success.
		return '
( function () {
	document.addEventListener( "click", function ( event ) {
		var button = event.target.closest( ".wpz-hub .install-now" );
		if ( ! button || ! window.wp || ! wp.updates || ! wp.updates.installPlugin ) {
			return; // let the href do the work
		}
		if ( button.classList.contains( "updating-message" ) || button.classList.contains( "button-disabled" ) ) {
			event.preventDefault();
			return;
		}
		event.preventDefault();
		wp.updates.installPlugin( { slug: button.dataset.slug } );
	} );
}() );
';
	}
}

Menu::init();
