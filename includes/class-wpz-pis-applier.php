<?php
/**
 * Apply engine: writes a matched image assignment onto a product using
 * WooCommerce CRUD (never raw meta), snapshotting the prior state first so the
 * run can be rolled back.
 *
 * Assignment is deliberate about what it touches: it sets the featured image
 * only when a main image was matched, and replaces the gallery only when
 * gallery images were matched. A product that only got a `_main` file keeps its
 * existing gallery untouched. The rollback snapshot always captures BOTH prior
 * values, so a revert fully restores the product regardless.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Applier {

	/**
	 * Apply one product's matched images.
	 *
	 * @param string   $run_id     Run this apply belongs to (for rollback grouping).
	 * @param int      $product_id Target product.
	 * @param int|null $main_id    Featured image attachment id, or null to leave as-is.
	 * @param int[]    $gallery_ids Ordered gallery attachment ids (empty = leave as-is).
	 * @return array { ok: bool, product_id, main_set: bool, gallery_count: int, error?: string }
	 */
	public static function apply( string $run_id, int $product_id, ?int $main_id, array $gallery_ids ): array {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return array(
				'ok'         => false,
				'product_id' => $product_id,
				'error'      => 'product_not_found',
			);
		}

		// Snapshot BEFORE any change.
		Wpz_Pis_Rollback::snapshot(
			$run_id,
			$product_id,
			(int) $product->get_image_id(),
			array_map( 'intval', (array) $product->get_gallery_image_ids() )
		);

		$main_set = false;
		if ( null !== $main_id && $main_id > 0 ) {
			$product->set_image_id( $main_id );
			$main_set = true;
		}

		// Variations carry a single image and have no gallery — set the image only.
		$is_variation = $product->is_type( 'variation' );
		$gallery_ids  = array_values( array_filter( array_map( 'intval', $gallery_ids ) ) );
		if ( ! $is_variation && ! empty( $gallery_ids ) ) {
			// Never let the featured image also sit in the gallery.
			if ( $main_set ) {
				$gallery_ids = array_values( array_diff( $gallery_ids, array( $main_id ) ) );
			}
			$product->set_gallery_image_ids( $gallery_ids );
		}

		$product->save();

		return array(
			'ok'            => true,
			'product_id'    => $product_id,
			'main_set'      => $main_set,
			'gallery_count' => $is_variation ? 0 : count( $gallery_ids ),
			'is_variation'  => $is_variation,
		);
	}
}
