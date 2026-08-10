<?php
/**
 * Media scanner: reads image attachments from the library, derives each one's
 * best source filename, and builds a per-product assignment plan enriched with
 * the display data the preview UI needs (thumbnails, product names, edit links).
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Scanner {

	/**
	 * Memory guard for the slow path (unindexed libraries). The indexed path
	 * only ever loads images that actually carry a SKU, so it uses the much
	 * higher INDEXED_MAX instead of silently ignoring most of the library.
	 */
	const MAX_ATTACHMENTS = 5000;

	/** Ceiling for the indexed fast path. */
	const INDEXED_MAX = 100000;

	/**
	 * How many unmatched images to send to the UI. It is a diagnostic sample,
	 * not a work queue, and each entry costs a thumbnail lookup.
	 */
	const UNMATCHED_SHOWN = 100;

	/**
	 * How many conflict notes to send to the UI.
	 *
	 * Also a diagnostic sample. A catalogue with a systematic naming problem
	 * can produce a conflict for every product, and shipping thousands of
	 * near-identical sentences bloats the response and buries the point. The
	 * true count travels in totals.conflicts.
	 */
	const CONFLICTS_SHOWN = 50;

	/**
	 * Scan the media library and build the preview plan.
	 *
	 * @param array $opts { @type array $parse Parser options. @type int $max Cap. }
	 * @return array { products, unmatched, conflicts, totals, truncated }
	 */
	public static function scan( array $opts = array() ): array {
		$max   = min( (int) ( $opts['max'] ?? self::MAX_ATTACHMENTS ), self::MAX_ATTACHMENTS );
		$parse = (array) ( $opts['parse'] ?? array() );

		$items     = array();
		$truncated = false;

		// Fast path: the index knows which images carry a SKU, so we read only
		// those instead of every image in the library. No blanket cap needed.
		if ( Wpz_Pis_Index::is_ready() ) {
			return self::build( Wpz_Pis_Index::indexed_items( self::INDEXED_MAX ), $opts, false );
		}

		// Slow path: index still building. Scan directly so the plugin stays
		// usable, and make sure the backfill is progressing in the background.
		Wpz_Pis_Index::ensure_backfill();

		$paged     = 1;
		$per_page  = 200;

		do {
			$q = new WP_Query(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'post_mime_type' => 'image',
					'posts_per_page' => $per_page,
					'paged'          => $paged,
					'fields'         => 'ids',
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'no_found_rows'  => true,
				)
			);
			foreach ( $q->posts as $att_id ) {
				$items[] = array(
					'attachment_id' => (int) $att_id,
					'source'        => Wpz_Pis_Upload_Capture::source_filename( (int) $att_id ),
				);
				if ( count( $items ) >= $max ) {
					$truncated = true;
					break 2;
				}
			}
			++$paged;
		} while ( count( $q->posts ) === $per_page );

		return self::build( $items, $opts, $truncated );
	}

	/**
	 * Turn a list of { attachment_id, source } into the preview plan.
	 *
	 * @param array $items
	 * @param array $opts
	 * @param bool  $truncated Whether the caller had to stop early.
	 */
	private static function build( array $items, array $opts, bool $truncated ): array {
		$parse   = (array) ( $opts['parse'] ?? array() );
		$matcher = new Wpz_Pis_Matcher( null, $parse );
		$plan    = $matcher->build_plan( $items );

		$variation_notes = array();
		$products        = self::enrich_products( $plan['products'], $variation_notes );
		// Notes raised while enriching sit alongside the matcher's own conflicts;
		// to the reader they are the same kind of thing.
		$plan['conflicts'] = array_merge( $plan['conflicts'], $variation_notes );
		$changes           = 0;
		foreach ( $products as $row ) {
			if ( $row['changed'] ) {
				++$changes;
			}
		}

		return array(
			'products'  => $products,
			'unmatched' => self::enrich_unmatched( $plan['unmatched'] ),
			'conflicts' => array_slice( $plan['conflicts'], 0, self::CONFLICTS_SHOWN ),
			'totals'    => array(
				'scanned'    => count( $items ),
				'products'   => count( $plan['products'] ),
				'changes'    => $changes,
				'up_to_date' => count( $plan['products'] ) - $changes,
				'unmatched'  => count( $plan['unmatched'] ),
				'unmatched_shown' => min( count( $plan['unmatched'] ), self::UNMATCHED_SHOWN ),
				'conflicts'       => count( $plan['conflicts'] ),
				'conflicts_shown' => min( count( $plan['conflicts'] ), self::CONFLICTS_SHOWN ),
			),
			'truncated' => $truncated,
			'indexing'  => array(
				'ready'   => Wpz_Pis_Index::is_ready(),
				'pending' => Wpz_Pis_Index::pending_count(),
			),
		);
	}

	/**
	 * Give a variation its one image.
	 *
	 * A variation holds a single image, so `<variation-sku>_1.jpg` has nowhere
	 * to go as a gallery entry. Rather than match it and silently write nothing,
	 * the lowest-numbered file becomes the variation's image and the rest are
	 * handed back so the caller can say what happened to them.
	 *
	 * A file that already said `_main` is left alone: it is the explicit
	 * instruction and outranks a numbered one.
	 *
	 * Pure, so the rule is testable without WooCommerce.
	 *
	 * @param array $p Product plan row { sku, main, main_source, gallery }.
	 * @return array{0:array,1:array} Adjusted row, and the entries that cannot be applied.
	 */
	public static function promote_variation_image( array $p ): array {
		if ( ! empty( $p['main'] ) || empty( $p['gallery'] ) ) {
			return array( $p, array() );
		}
		$promoted = $p['gallery'][0];
		$extras   = array_slice( $p['gallery'], 1 );

		$p['main']        = (int) $promoted['attachment_id'];
		$p['main_source'] = $promoted['source'];
		$p['gallery']     = array();

		return array( $p, $extras );
	}

	/**
	 * Add product name / edit link / thumbnails, plus a `changed` flag that says
	 * whether applying would actually alter the product — computed by replaying
	 * exactly what Wpz_Pis_Applier would do, so "Already applied" products are
	 * never shown as pending work.
	 */
	private static function enrich_products( array $products, array &$notes = array() ): array {
		// Which of these can actually be undone, in one query rather than one
		// per row. Only products we previously applied to have a snapshot;
		// products that already happened to hold the matching image do not.
		$undoable = array_flip( Wpz_Pis_Rollback::products_with_snapshots( array_keys( $products ) ) );

		$out = array();
		foreach ( $products as $product_id => $p ) {
			$product         = wc_get_product( $product_id );
			$is_variation    = $product && $product->is_type( 'variation' );
			$current_main    = $product ? (int) $product->get_image_id() : 0;
			$current_gallery = $product ? array_map( 'intval', (array) $product->get_gallery_image_ids() ) : array();

			$matched_main    = $p['main'] ? (int) $p['main'] : 0;
			$matched_gallery = array_map(
				static function ( $g ) {
					return (int) $g['attachment_id'];
				},
				$p['gallery']
			);

			/*
			 * A variation holds one image. Someone who names files
			 * `<variation-sku>_1.jpg` has said clearly which product they mean,
			 * so use the lowest-numbered one as that variation's image rather
			 * than matching it and then quietly doing nothing — which is what
			 * used to happen, and which showed up in the preview as "already
			 * applied" when in fact nothing had been written at all.
			 *
			 * The rest cannot go anywhere, so say so instead of dropping them
			 * silently. Promotion happens here so the preview, the selection
			 * the browser sends back, and the applier all see the same thing.
			 */
			$ignored_extras = array();
			if ( $is_variation ) {
				list( $p, $ignored_extras ) = self::promote_variation_image( $p );
				if ( $p['main'] ) {
					$matched_main    = (int) $p['main'];
					$matched_gallery = array();
				}
				$promoted_from = array( 'source' => $p['main_source'] );

				if ( ! empty( $ignored_extras ) ) {
					$notes[] = sprintf(
						/* translators: 1: variation SKU, 2: filename used, 3: number ignored, 4: filenames ignored */
						__( 'Variation %1$s: a variation has one image, so %2$s was used and %3$d other file(s) could not be applied (%4$s). Move them to the parent product if you want them in a gallery.', 'zealot-bulk-image-assign-by-sku-for-woocommerce' ),
						$p['sku'],
						$promoted_from['source'],
						count( $ignored_extras ),
						implode( ', ', array_slice( array_column( $ignored_extras, 'source' ), 0, 4 ) )
					);
				}
			}

			// Replay the Applier: it only writes the gallery when images were
			// matched, and keeps the featured image out of the gallery.
			// Variations carry a single image (no gallery), so only main counts.
			$effective_gallery = $matched_gallery;
			if ( $matched_main ) {
				$effective_gallery = array_values( array_diff( $effective_gallery, array( $matched_main ) ) );
			}
			$main_changed    = $matched_main && $matched_main !== $current_main;
			$gallery_changed = ! $is_variation && ! empty( $matched_gallery ) && $effective_gallery !== $current_gallery;

			// Variation display: parent name + the attribute combination.
			$parent_name     = '';
			$variation_label = '';
			if ( $is_variation ) {
				$parent          = wc_get_product( $product->get_parent_id() );
				$parent_name     = $parent ? $parent->get_name() : '';
				$variation_label = wc_get_formatted_variation( $product, true );
			}

			$out[] = array(
				'product_id'      => $product_id,
				'sku'             => $p['sku'],
				'name'            => $product ? $product->get_name() : '',
				'edit_link'       => get_edit_post_link( $is_variation ? $product->get_parent_id() : $product_id, 'raw' ),
				'is_variation'    => (bool) $is_variation,
				'parent_name'     => $parent_name,
				'variation_label' => $variation_label,
				'can_undo'        => isset( $undoable[ $product_id ] ),
				'current_image'   => $current_main,
				'main_changed'    => (bool) $main_changed,
				'gallery_changed' => (bool) $gallery_changed,
				'changed'         => (bool) ( $main_changed || $gallery_changed ),
				'main'            => $p['main']
					? array(
						'attachment_id' => $p['main'],
						'source'        => $p['main_source'],
						'thumb'         => self::thumb( $p['main'] ),
						'is_current'    => $matched_main === $current_main,
					)
					: null,
				'gallery'         => array_map(
					static function ( $g ) use ( $current_gallery ) {
						return array(
							'attachment_id' => $g['attachment_id'],
							'position'      => $g['position'],
							'source'        => $g['source'],
							'thumb'         => self::thumb( $g['attachment_id'] ),
							'is_current'    => in_array( (int) $g['attachment_id'], $current_gallery, true ),
						);
					},
					$p['gallery']
				),
			);
		}
		return $out;
	}

	/**
	 * Unmatched images, capped.
	 *
	 * Every unmatched entry costs a thumbnail lookup, and on a library where
	 * most images are not products this list is the single biggest cost in the
	 * whole scan. It is also a diagnostic list, not a work queue: nobody reads
	 * 3,000 rows of "this did not match". So we enrich a sample and report the
	 * true total alongside it.
	 */
	private static function enrich_unmatched( array $unmatched ): array {
		$shown = array_slice( $unmatched, 0, self::UNMATCHED_SHOWN );
		return array_map(
			static function ( $u ) {
				return array(
					'attachment_id' => $u['attachment_id'],
					'source'        => $u['source'],
					'sku'           => $u['sku'],
					'thumb'         => self::thumb( $u['attachment_id'] ),
				);
			},
			$shown
		);
	}

	private static function thumb( int $attachment_id ): string {
		$src = wp_get_attachment_image_url( $attachment_id, 'thumbnail' );
		return $src ? $src : '';
	}
}
