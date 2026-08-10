<?php
/**
 * Convention resolver.
 *
 * Parses a normalized filename base into { sku, role, position } following the
 * Amazon-style convention:
 *
 *   <sku>_main   → featured image
 *   <sku>_<n>    → gallery image at position n
 *   <sku>        → featured image (bare fallback, matches the common
 *                  exact-SKU-filename convention other tools require)
 *
 * The separator, the "main" keyword, and 1- vs 0-indexing are configurable.
 *
 * SKU-with-underscore ambiguity: a filename splits on the LAST separator, so
 * `AB_C123_main` reads as sku `AB_C123` + role `main` correctly. The only
 * genuinely ambiguous case is a bare `AB_C123` (no role token) whose SKU also
 * contains the separator — parse() returns the whole string as the SKU there,
 * and the WooCommerce-aware matcher (later milestone) can fall back to trying
 * candidate splits against real catalog SKUs. parse() itself stays pure and
 * deterministic so it can be unit-tested without WordPress.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Resolver {

	const ROLE_MAIN    = 'main';
	const ROLE_GALLERY = 'gallery';

	/** Default parsing options. */
	public static function defaults(): array {
		return array(
			'separator'    => '_',
			'main_keyword' => 'main',
			'index_base'   => 1, // gallery numbering starts at 1
		);
	}

	/**
	 * Convenience: normalize a raw filename then parse it.
	 *
	 * @param string $filename Raw stored/attachment filename.
	 * @param array  $opts     Parsing options (see defaults()).
	 * @return array { sku, role, position, matched_by }
	 */
	public static function from_filename( string $filename, array $opts = array() ): array {
		return self::parse( Wpz_Pis_Normalizer::normalize( $filename ), $opts );
	}

	/**
	 * Parse a normalized base into its convention parts.
	 *
	 * @param string $base Normalized filename base (no extension/size/scaled).
	 * @param array  $opts Parsing options (see defaults()).
	 * @return array {
	 *     @type string   $sku        Product SKU (empty string if base was empty).
	 *     @type string   $role       self::ROLE_MAIN or self::ROLE_GALLERY.
	 *     @type int|null $position   1-based gallery position, or null for main.
	 *     @type string   $matched_by 'main' | 'gallery' | 'bare'.
	 * }
	 */
	public static function parse( string $base, array $opts = array() ): array {
		$opts = array_merge( self::defaults(), $opts );
		$sep  = $opts['separator'];
		$base = trim( $base );

		// Guard the strrpos call: an empty separator (used by the matcher's
		// "whole base as SKU" candidate) must skip splitting entirely.
		$split = ( '' !== $sep ) ? strrpos( $base, $sep ) : false;
		if ( false !== $split ) {
			$head   = substr( $base, 0, $split );
			$suffix = substr( $base, $split + strlen( $sep ) );

			if ( '' !== $head && 0 === strcasecmp( $suffix, $opts['main_keyword'] ) ) {
				return self::result( $head, self::ROLE_MAIN, null, 'main' );
			}

			if ( '' !== $head && '' !== $suffix && ctype_digit( $suffix ) ) {
				$position = (int) $suffix;
				if ( 0 === (int) $opts['index_base'] ) {
					$position += 1; // normalize 0-based input to 1-based internally
				}
				return self::result( $head, self::ROLE_GALLERY, $position, 'gallery' );
			}
		}

		// No role token (or the suffix isn't a role): treat the whole base as the
		// SKU and default to the featured image.
		return self::result( $base, self::ROLE_MAIN, null, 'bare' );
	}

	/** Shape a result row. */
	private static function result( string $sku, string $role, ?int $position, string $matched_by ): array {
		return array(
			'sku'        => $sku,
			'role'       => $role,
			'position'   => $position,
			'matched_by' => $matched_by,
		);
	}
}
