<?php
/**
 * Filename normalizer.
 *
 * Turns a stored/attachment filename back into the meaningful convention part
 * (`<sku>_main`, `<sku>_3`, or a bare `<sku>`) by peeling off the mangling that
 * WordPress itself adds after upload. Image OPTIMIZERS (Imagify, ShortPixel,
 * Smush, EWWW, WebP plugins) do NOT rename originals — so the corruption we
 * defend against is all core WordPress behavior.
 *
 * normalize() strips only UNAMBIGUOUS WordPress artifacts:
 *   - the file extension, incl. a doubled ext from format conversion (.jpg.webp)
 *   - the `-scaled` suffix on images past big_image_size_threshold (WP 5.3+)
 *   - intermediate size suffixes like `-768x1024`, `-150x150`
 * These can appear stacked (a sub-size of the scaled original,
 * `..-scaled-768x1024.jpg`), so they are peeled in a loop until stable.
 *
 * The duplicate-upload suffix (`-1`, `-2` …) is deliberately NOT stripped here:
 * a hyphen+digits tail is ambiguous with a real SKU that ends in digits
 * (`WIDGET-2024`). Stripping it blindly would corrupt such SKUs. Instead it is
 * offered via strip_duplicate_suffix() and applied by the matcher ONLY as a
 * fallback when the un-stripped SKU fails to match a product — the "contextual"
 * handling the plan calls for.
 *
 * Pure PHP — no WordPress dependency — so it is unit-tested directly.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Normalizer {

	/** Extensions we recognize and peel (case-insensitive). */
	const EXTENSIONS = 'jpe?g|png|gif|webp|avif';

	/**
	 * Normalize a filename to its convention base.
	 *
	 * @param string $filename e.g. "ABC123_main-scaled.jpg" or "ABC123_1.jpg.webp".
	 * @return string e.g. "ABC123_main" or "ABC123_1".
	 */
	public static function normalize( string $filename ): string {
		$base = basename( $filename );

		// Peel extensions — twice, to cover a doubled ext (.jpg.webp) left by
		// format conversion.
		$base = self::strip_extension( $base );
		$base = self::strip_extension( $base );

		// Peel stacked WordPress size/scaled suffixes until the base is stable.
		do {
			$prev = $base;
			$base = preg_replace( '/-scaled$/', '', $base );   // WP big-image copy
			$base = preg_replace( '/-\d+x\d+$/', '', $base );  // intermediate size
		} while ( $base !== $prev );

		return trim( $base );
	}

	/**
	 * Remove a single trailing WordPress duplicate-upload suffix (`-\d+`).
	 *
	 * Blunt by design: `WIDGET-2024` → `WIDGET`. The caller must only use this
	 * when the un-stripped SKU did not match a product, so a legitimate
	 * digit-tailed SKU is never truncated in the common case.
	 *
	 * @param string $base A normalized base.
	 * @return string The base with one trailing `-\d+` removed, or unchanged.
	 */
	public static function strip_duplicate_suffix( string $base ): string {
		return preg_replace( '/-\d+$/', '', $base );
	}

	/** Remove a single recognized trailing extension, if present. */
	private static function strip_extension( string $name ): string {
		return preg_replace( '/\.(' . self::EXTENSIONS . ')$/i', '', $name );
	}
}
