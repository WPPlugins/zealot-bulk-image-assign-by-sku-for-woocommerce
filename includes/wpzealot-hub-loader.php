<?php
/**
 * WPZealot hub loader.
 *
 * FROZEN CONTRACT. Do not change register() or boot(). Put new logic in the
 * payload (wpzealot-hub.php), never here.
 *
 * Every WPZealot plugin ships a copy of this shim and a copy of the payload.
 * The shim collects every copy present on the site and boots only the newest,
 * so a site running an old plugin alongside a freshly updated one still gets
 * the new hub.
 *
 * That is the entire reason it exists. The previous wpzealot-menu.php guarded
 * on function_exists(), which meant the OLDEST copy on the site won and
 * silently shadowed every newer one. A site with a stale plugin would keep
 * rendering a stale hub with no error and nothing to debug.
 *
 * This file has the same weakness by construction: guarded on class_exists(),
 * so the oldest SHIM wins. That is deliberate and safe only as long as an old
 * shim keeps working with a new payload, which is why the two methods below
 * must stay exactly as they are, forever.
 *
 * Namespaced on purpose. These names are shared across every WPZealot plugin,
 * which is the whole design, but that also means they are not prefixed with any
 * single plugin's prefix. Keeping them out of the global namespace is both
 * better practice for a bundled shared library and what stops Plugin Check's
 * prefix scanner reading "wpzealot" as a plugin's dominant prefix and then
 * flagging that plugin's own correctly-prefixed globals against it.
 *
 * No user-facing strings live here, so this file needs no text domain and is
 * byte-identical in every plugin.
 */

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Shared across the WPZealot plugin family by design; one agreed name is what lets the newest copy win. Same pattern as a bundled library such as Action Scheduler.
namespace WPZealot\Hub;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPZealot\Hub\Loader' ) ) {

	class Loader {

		/**
		 * Registered payloads, version string => absolute path.
		 *
		 * @var array<string,string>
		 */
		private static $copies = array();

		/**
		 * Register this plugin's copy of the payload.
		 *
		 * Called at plugin load time, which is always before plugins_loaded
		 * fires, so every copy on the site is known by the time boot() runs.
		 *
		 * @param string $version Payload version, compared with version_compare.
		 * @param string $file    Absolute path to the payload file.
		 */
		public static function register( $version, $file ) {
			self::$copies[ (string) $version ] = (string) $file;
		}

		/** Load the highest registered version and no other. */
		public static function boot() {
			// The payload carries no guard of its own, because a class_exists
			// check inside a file that declares that class always sees the
			// hoisted declaration and returns early. So the check lives here.
			if ( empty( self::$copies ) || class_exists( 'WPZealot\Hub\Menu' ) ) {
				return;
			}

			uksort( self::$copies, 'version_compare' );
			$newest = end( self::$copies );

			if ( is_string( $newest ) && is_readable( $newest ) ) {
				require_once $newest;
			}
		}
	}

	add_action( 'plugins_loaded', array( Loader::class, 'boot' ), 5 );
}
