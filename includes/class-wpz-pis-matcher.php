<?php
/**
 * Matcher: turns a set of media files into a per-product assignment plan.
 *
 * For each filename it derives candidate { sku, role, position } interpretations
 * in priority order and picks the first whose SKU actually exists in the
 * catalog. This is where the "contextual" handling the plan calls for lives:
 *
 *   1. primary            — the straight convention parse of the normalized base
 *   2. duplicate-stripped — retry after removing a trailing WP `-N` suffix
 *   3. whole-base         — treat the whole base as a bare SKU (rescues SKUs
 *                           that contain the separator, e.g. `PROD_5`)
 *   4. whole-base + strip
 *
 * Convention-first: a real SKU under interpretation (1) always wins over (3),
 * so galleries parse correctly; we only assume the separator was part of the
 * SKU when the convention SKU doesn't exist. Ambiguity is surfaced for preview,
 * never silently guessed.
 *
 * SKU lookup is injected so the whole pipeline is unit-testable against a fake
 * catalog with no WordPress/WooCommerce loaded.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Matcher {

	/** @var callable fn(string $sku): ?int */
	private $sku_lookup;

	/** @var array Parse options (see Wpz_Pis_Resolver::defaults()). */
	private $opts;

	/**
	 * @param callable|null $sku_lookup fn(string $sku): ?int. Defaults to WooCommerce.
	 * @param array         $opts       Parse options.
	 */
	public function __construct( ?callable $sku_lookup = null, array $opts = array() ) {
		$this->sku_lookup = $sku_lookup ?? array( __CLASS__, 'wc_lookup' );
		$this->opts       = $opts;
	}

	/**
	 * SKU => product id (0 for "no such product"), so each SKU is resolved once.
	 * Warmed in a single query by {@see warm()} before a plan is built.
	 */
	private static $sku_cache = array();

	/** Default SKU lookup via WooCommerce, cache-first. */
	public static function wc_lookup( string $sku ): ?int {
		if ( '' === $sku ) {
			return null;
		}
		if ( array_key_exists( $sku, self::$sku_cache ) ) {
			return self::$sku_cache[ $sku ] ?: null;
		}
		if ( ! function_exists( 'wc_get_product_id_by_sku' ) ) {
			return null;
		}
		// wc_get_product_id_by_sku() compares through the column collation as
		// well, so it can hand back a product whose SKU differs only in case.
		// Hold this path to the same exact-spelling rule warm() applies, or the
		// two would disagree about the same filename again.
		$id = (int) wc_get_product_id_by_sku( $sku );
		if ( $id > 0 && (string) get_post_meta( $id, '_sku', true ) !== $sku ) {
			$id = 0;
		}
		self::$sku_cache[ $sku ] = $id;
		return $id ?: null;
	}

	/**
	 * Resolve many SKUs in one query.
	 *
	 * Without this, a scan runs one `wc_get_product_id_by_sku()` per candidate
	 * filename. On a library of 30,000 images that is tens of thousands of
	 * queries, and almost all of them are MISSES (most images are not products),
	 * so there is nothing to cache per-hit. Doing the whole set at once turns
	 * that into a handful of queries.
	 *
	 * Mirrors WooCommerce's own lookup: `_sku` meta on a non-trashed product or
	 * product_variation. Misses are cached as 0 so they are never re-queried.
	 *
	 * @param string[] $skus
	 */
	public static function warm( array $skus ): void {
		global $wpdb;
		$skus = array_values( array_unique( array_filter( array_map( 'strval', $skus ) ) ) );
		$skus = array_values( array_diff( $skus, array_keys( self::$sku_cache ) ) );
		if ( empty( $skus ) ) {
			return;
		}
		foreach ( array_chunk( $skus, 400 ) as $chunk ) {
			$ph = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $ph is a generated run of %s placeholders, one per SKU, and every value is passed through prepare(). The sniff cannot see placeholders it did not read literally.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT pm.meta_value AS sku, pm.post_id AS id
					 FROM {$wpdb->postmeta} pm
					 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					 WHERE pm.meta_key = '_sku'
					   AND pm.meta_value IN ($ph)
					   AND p.post_type IN ('product','product_variation')
					   AND p.post_status <> 'trash'",
					...$chunk
				),
				ARRAY_A
			);
			// phpcs:enable

			/*
			 * Matching is case-SENSITIVE: a filename has to spell the SKU
			 * exactly. The query cannot enforce that on its own, because it
			 * compares through the column collation, which is case-insensitive
			 * on a stock WordPress install, so asking for 'menshoes' can come
			 * back with a product stored as 'Menshoes'.
			 *
			 * Narrowed in PHP rather than with BINARY or COLLATE in the SQL. A
			 * COLLATE clause has to name a collation valid for the column's
			 * charset, which differs per install (latin1 on the dev store,
			 * utf8mb4 on a modern one), so a hardcoded one is a query error
			 * waiting to happen. BINARY is portable but non-sargable: free
			 * against wp_postmeta.meta_value, which WordPress does not index,
			 * and a full table scan if this ever moves to
			 * wc_product_meta_lookup, whose sku column is indexed. PHP array
			 * keys are byte-exact, cost nothing, and behave identically on
			 * every install whatever its collation.
			 *
			 * Keying by the requested spelling is also what stops the cache
			 * from lying. Filing hits under the STORED spelling left the
			 * requested one holding a pre-filled 0, and since wc_lookup()
			 * short-circuits on array_key_exists() that 0 suppressed the
			 * fallback too, so the two paths disagreed about the same SKU.
			 */
			$by_exact = array();
			foreach ( (array) $rows as $r ) {
				$by_exact[ (string) $r['sku'] ] = (int) $r['id'];
			}
			foreach ( $chunk as $sku ) {
				self::$sku_cache[ $sku ] = $by_exact[ $sku ] ?? 0;
			}
		}
	}

	/** Forget cached lookups (tests, or after the catalog changes mid-request). */
	public static function reset_cache(): void {
		self::$sku_cache = array();
	}

	/**
	 * Resolve one source filename to its interpretation + product (if any).
	 *
	 * @param string $source Source filename (from Upload_Capture::source_filename()).
	 * @return array {
	 *     @type string   $source
	 *     @type string   $base       Normalized base.
	 *     @type string   $sku        Resolved SKU (of the winning candidate, else primary).
	 *     @type string   $role       'main' | 'gallery'.
	 *     @type int|null $position   Gallery position or null.
	 *     @type int|null $product_id Matched product, or null if unmatched.
	 *     @type string   $via        Which candidate matched: primary|dup_strip|whole_base|whole_base_dup_strip|none.
	 *     @type string   $confidence high | medium | none.
	 * }
	 */
	public function resolve( string $source ): array {
		$base = Wpz_Pis_Normalizer::normalize( $source );

		foreach ( $this->candidates( $base ) as $via => $parsed ) {
			$product_id = (int) call_user_func( $this->sku_lookup, $parsed['sku'] );
			if ( $product_id > 0 ) {
				return array(
					'source'     => $source,
					'base'       => $base,
					'sku'        => $parsed['sku'],
					'role'       => $parsed['role'],
					'position'   => $parsed['position'],
					'product_id' => $product_id,
					'via'        => $via,
					'confidence' => 'primary' === $via ? 'high' : 'medium',
				);
			}
		}

		// Nothing resolved — report the primary interpretation for the UI.
		$primary = Wpz_Pis_Resolver::parse( $base, $this->opts );
		return array(
			'source'     => $source,
			'base'       => $base,
			'sku'        => $primary['sku'],
			'role'       => $primary['role'],
			'position'   => $primary['position'],
			'product_id' => null,
			'via'        => 'none',
			'confidence' => 'none',
		);
	}

	/**
	 * Candidate interpretations for a base, in priority order, keyed by `via`.
	 *
	 * @return array<string,array> via => parsed row
	 */
	private function candidates( string $base ): array {
		$out     = array();
		$stripped = Wpz_Pis_Normalizer::strip_duplicate_suffix( $base );
		$has_dup  = ( $stripped !== $base );

		$out['primary'] = Wpz_Pis_Resolver::parse( $base, $this->opts );
		if ( $has_dup ) {
			$out['dup_strip'] = Wpz_Pis_Resolver::parse( $stripped, $this->opts );
		}
		// Whole-base-as-SKU rescues separator-containing SKUs. Only meaningful
		// when the primary parse actually split something off.
		if ( 'bare' !== $out['primary']['matched_by'] ) {
			$out['whole_base'] = Wpz_Pis_Resolver::parse( $base, array_merge( $this->opts, array( 'separator' => '' ) ) );
			if ( $has_dup ) {
				$out['whole_base_dup_strip'] = Wpz_Pis_Resolver::parse( $stripped, array_merge( $this->opts, array( 'separator' => '' ) ) );
			}
		}
		return $out;
	}

	/**
	 * Build a per-product assignment plan from many resolved items.
	 *
	 * @param array $items List of [ 'attachment_id' => int, 'source' => string ].
	 * @return array {
	 *     @type array $products  product_id => { sku, main, main_source, gallery[] }
	 *     @type array $unmatched Rows with no product.
	 *     @type array $conflicts Human-readable conflict notes.
	 * }
	 */
	public function build_plan( array $items ): array {
		$products  = array();
		$unmatched = array();
		$conflicts = array();
		// Collision buckets, keyed by product, formatted into $conflicts at the
		// end so each product reports one line per kind of problem.
		$extra_main = array();
		$extra_slot = array();

		// Resolve every candidate SKU up front in one query. Only worthwhile for
		// the real WooCommerce lookup; an injected lookup (tests) is left alone.
		if ( array( __CLASS__, 'wc_lookup' ) === $this->sku_lookup ) {
			$all = array();
			foreach ( $items as $item ) {
				$base = Wpz_Pis_Normalizer::normalize( (string) ( $item['source'] ?? '' ) );
				foreach ( $this->candidates( $base ) as $parsed ) {
					$all[] = $parsed['sku'];
				}
			}
			self::warm( $all );
		}

		foreach ( $items as $item ) {
			$att = (int) ( $item['attachment_id'] ?? 0 );
			$r   = $this->resolve( (string) ( $item['source'] ?? '' ) );

			if ( null === $r['product_id'] ) {
				$unmatched[] = array(
					'attachment_id' => $att,
					'source'        => $r['source'],
					'sku'           => $r['sku'],
				);
				continue;
			}

			$pid = $r['product_id'];
			if ( ! isset( $products[ $pid ] ) ) {
				$products[ $pid ] = array(
					'sku'         => $r['sku'],
					'main'        => null,
					'main_source' => null,
					'gallery'     => array(),
				);
			}

			if ( Wpz_Pis_Resolver::ROLE_MAIN === $r['role'] ) {
				if ( null !== $products[ $pid ]['main'] ) {
					// Collect rather than report. One product with six images
					// claiming the main slot is ONE problem, not five, and
					// emitting a line per losing pair produced pages of
					// near-identical text. Formatted once, below.
					$extra_main[ $pid ][] = $r['source'];
					continue;
				}
				$products[ $pid ]['main']        = $att;
				$products[ $pid ]['main_source'] = $r['source'];
			} else {
				$products[ $pid ]['gallery'][] = array(
					'position'      => $r['position'],
					'attachment_id' => $att,
					'source'        => $r['source'],
				);
			}
		}

		// Order galleries and flag duplicate positions.
		foreach ( $products as $pid => &$p ) {
			usort(
				$p['gallery'],
				static function ( $a, $b ) {
					return ( $a['position'] <=> $b['position'] ) ?: strcmp( $a['source'], $b['source'] );
				}
			);
			$seen = array();
			foreach ( $p['gallery'] as $g ) {
				if ( isset( $seen[ $g['position'] ] ) ) {
					$extra_slot[ $pid ][ $g['position'] ][] = $g['source'];
				}
				$seen[ $g['position'] ] = $g['source'];
			}
		}
		unset( $p );

		// One line per real problem, built after everything is known.
		foreach ( $extra_main as $pid => $ignored ) {
			$conflicts[] = self::describe_main_conflict(
				$pid,
				(string) $products[ $pid ]['sku'],
				(string) $products[ $pid ]['main_source'],
				$ignored
			);
		}
		foreach ( $extra_slot as $pid => $by_position ) {
			foreach ( $by_position as $position => $ignored ) {
				$conflicts[] = sprintf(
					'Product #%d (SKU %s): %d images claim gallery position %d (%s). Keeping the first.',
					$pid,
					$products[ $pid ]['sku'],
					count( $ignored ) + 1,
					$position,
					self::name_list( $ignored )
				);
			}
		}

		return array(
			'products'  => $products,
			'unmatched' => $unmatched,
			'conflicts' => $conflicts,
		);
	}

	/**
	 * Describe a main-image collision in one line.
	 *
	 * Two shapes, because they mean different things to the person reading it.
	 * When every candidate carries the SAME filename the merchant has duplicate
	 * uploads of one photo, and repeating that name three times explains
	 * nothing; they need the count. When the names DIFFER they have genuinely
	 * different photos competing, and the names are the whole point.
	 *
	 * @param string[] $ignored Sources that lost, in match order.
	 */
	private static function describe_main_conflict( int $pid, string $sku, string $kept, array $ignored ): string {
		$distinct = array_values( array_unique( array_merge( array( $kept ), $ignored ) ) );
		$total    = count( $ignored ) + 1;

		if ( 1 === count( $distinct ) ) {
			return sprintf(
				'Product #%d (SKU %s): %d copies of %s all match the main image. Keeping one.',
				$pid,
				$sku,
				$total,
				$kept
			);
		}

		return sprintf(
			'Product #%d (SKU %s): %d images match the main image (%s). Keeping %s.',
			$pid,
			$sku,
			$total,
			self::name_list( $distinct ),
			$kept
		);
	}

	/** Comma-separated filenames, deduplicated and trimmed so one line stays one line. */
	private static function name_list( array $names, int $max = 4 ): string {
		$names = array_values( array_unique( array_filter( $names ) ) );
		if ( count( $names ) <= $max ) {
			return implode( ', ', $names );
		}
		return implode( ', ', array_slice( $names, 0, $max ) ) . sprintf( ' and %d more', count( $names ) - $max );
	}
}
