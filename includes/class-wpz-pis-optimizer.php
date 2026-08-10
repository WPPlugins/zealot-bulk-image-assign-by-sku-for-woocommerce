<?php
/**
 * Applies cloud-resized bytes back onto attachments.
 *
 * For each image: fetch the optimized bytes from the cloud, back up the
 * original once (so the operation is reversible), write the new bytes, and
 * regenerate WordPress's thumbnail sizes. When the cloud converts the format
 * (e.g. JPEG → WebP), the file is rewritten with the correct extension and the
 * attachment's `_wp_attached_file`, MIME type, and guid are updated so
 * WordPress serves it correctly. Pro/optional — the caller must confirm the
 * plan allows resize before invoking.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Pis_Optimizer {

	/** Path to the pre-optimization backup, and the original file/mime to restore. */
	const BACKUP_META    = '_wpz_pis_orig_backup';
	const ORIG_FILE_META = '_wpz_pis_orig_file';
	const ORIG_MIME_META = '_wpz_pis_orig_mime';

	/**
	 * Optimize a set of attachments.
	 *
	 * @param int[]              $attachment_ids Attachments to optimize.
	 * @param array              $options        Sanitized resize options.
	 * @param Wpz_Pis_Cloud|null $cloud          Injectable for tests.
	 * @return array[] Per-image result rows.
	 */
	public static function optimize( array $attachment_ids, array $options, ?Wpz_Pis_Cloud $cloud = null ): array {
		$cloud = $cloud ?? new Wpz_Pis_Cloud();
		require_once ABSPATH . 'wp-admin/includes/image.php'; // wp_generate_attachment_metadata()

		$results = array();
		foreach ( $attachment_ids as $raw ) {
			$results[] = self::optimize_one( (int) $raw, $options, $cloud );
		}
		return $results;
	}

	private static function optimize_one( int $id, array $options, Wpz_Pis_Cloud $cloud ): array {
		$file = get_attached_file( $id );
		// The cloud fetches this URL to transform it, so it must be reachable from
		// the internet. Sites whose media sits behind auth, a private host, or a
		// local dev domain can rewrite it here to a publicly-reachable address
		// (e.g. a tunnel).
		$url = apply_filters( 'wpz_pis_resize_source_url', wp_get_attachment_url( $id ), $id );
		if ( ! $file || ! $url || ! file_exists( $file ) ) {
			return array( 'id' => $id, 'ok' => false, 'error' => 'file_missing' );
		}

		$res = $cloud->resize_image( $id, $url, $options );
		if ( is_wp_error( $res ) ) {
			return array( 'id' => $id, 'ok' => false, 'error' => $res->get_error_code() );
		}
		if ( 200 !== (int) ( $res['status'] ?? 0 ) ) {
			return array( 'id' => $id, 'ok' => false, 'error' => 'cloud_' . ( $res['status'] ?? 'error' ) );
		}

		$bytes = base64_decode( (string) ( $res['data']['data'] ?? '' ), true );
		if ( false === $bytes || '' === $bytes ) {
			return array( 'id' => $id, 'ok' => false, 'error' => 'empty_response' );
		}

		self::backup_original( $id, $file );

		// Did the cloud change the format? If so, the file needs a new extension.
		$new_ext = self::ext_from_format( (string) ( $res['data']['format'] ?? '' ) );
		$cur_ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
		$target  = $file;
		if ( '' !== $new_ext && self::canon_ext( $new_ext ) !== self::canon_ext( $cur_ext ) ) {
			$target = preg_replace( '/\.[^.\/\\\\]+$/', '.' . $new_ext, $file );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writing the attachment file.
		if ( false === file_put_contents( $target, $bytes ) ) {
			return array( 'id' => $id, 'ok' => false, 'error' => 'write_failed' );
		}

		if ( $target !== $file ) {
			self::repoint_attachment( $id, $file, $target, $new_ext );
		}

		$meta = wp_generate_attachment_metadata( $id, $target );
		if ( is_array( $meta ) ) {
			wp_update_attachment_metadata( $id, $meta );
		}

		return array(
			'id'        => $id,
			'ok'        => true,
			'bytes'     => strlen( $bytes ),
			'format'    => $new_ext ?: $cur_ext,
			'remaining' => isset( $res['data']['remaining'] ) ? (int) $res['data']['remaining'] : null,
		);
	}

	/** Move WordPress's pointers to the new-extension file and drop the old one. */
	private static function repoint_attachment( int $id, string $old_file, string $new_file, string $new_ext ): void {
		wp_delete_file( $old_file );

		$upload  = wp_upload_dir();
		$new_rel = _wp_relative_upload_path( $new_file );
		update_post_meta( $id, '_wp_attached_file', $new_rel );

		wp_update_post(
			array(
				'ID'             => $id,
				'post_mime_type' => self::mime_from_ext( $new_ext ),
				'guid'           => str_replace( $upload['basedir'], $upload['baseurl'], $new_file ),
			)
		);
	}

	/** Copy the original aside once, recording what it takes to fully restore. */
	private static function backup_original( int $id, string $file ): void {
		if ( get_post_meta( $id, self::BACKUP_META, true ) ) {
			return; // already backed up on a prior run
		}
		$backup = $file . '.wpzbak';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
		if ( @copy( $file, $backup ) ) {
			update_post_meta( $id, self::BACKUP_META, $backup );
			update_post_meta( $id, self::ORIG_FILE_META, (string) get_post_meta( $id, '_wp_attached_file', true ) );
			update_post_meta( $id, self::ORIG_MIME_META, (string) get_post_mime_type( $id ) );
		}
	}

	/** Restore a previously-optimized attachment to its backed-up original (path, mime, and all). */
	public static function restore( int $id ): bool {
		$backup    = (string) get_post_meta( $id, self::BACKUP_META, true );
		$orig_rel  = (string) get_post_meta( $id, self::ORIG_FILE_META, true );
		$orig_mime = (string) get_post_meta( $id, self::ORIG_MIME_META, true );
		if ( '' === $backup || ! file_exists( $backup ) ) {
			return false;
		}

		$upload   = wp_upload_dir();
		$orig_abs = '' !== $orig_rel ? trailingslashit( $upload['basedir'] ) . $orig_rel : get_attached_file( $id );
		$current  = get_attached_file( $id );

		// Drop the (possibly different-extension) optimized file.
		if ( $current && $current !== $orig_abs && file_exists( $current ) ) {
			wp_delete_file( $current );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
		if ( ! @copy( $backup, $orig_abs ) ) {
			return false;
		}

		update_post_meta( $id, '_wp_attached_file', '' !== $orig_rel ? $orig_rel : _wp_relative_upload_path( $orig_abs ) );
		if ( '' !== $orig_mime ) {
			wp_update_post(
				array(
					'ID'             => $id,
					'post_mime_type' => $orig_mime,
					'guid'           => str_replace( $upload['basedir'], $upload['baseurl'], $orig_abs ),
				)
			);
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		$meta = wp_generate_attachment_metadata( $id, $orig_abs );
		if ( is_array( $meta ) ) {
			wp_update_attachment_metadata( $id, $meta );
		}

		wp_delete_file( $backup );
		delete_post_meta( $id, self::BACKUP_META );
		delete_post_meta( $id, self::ORIG_FILE_META );
		delete_post_meta( $id, self::ORIG_MIME_META );
		return true;
	}

	/** Map a returned format/content-type to a file extension ('' if unknown). */
	public static function ext_from_format( string $format ): string {
		$map = array(
			'image/jpeg' => 'jpg',
			'image/jpg'  => 'jpg',
			'jpeg'       => 'jpg',
			'jpg'        => 'jpg',
			'image/png'  => 'png',
			'png'        => 'png',
			'image/webp' => 'webp',
			'webp'       => 'webp',
			'image/avif' => 'avif',
			'avif'       => 'avif',
			'image/gif'  => 'gif',
			'gif'        => 'gif',
		);
		// Content-type may carry parameters ("image/webp; charset=..."); take the type.
		$key = strtolower( trim( explode( ';', $format )[0] ) );
		return $map[ $key ] ?? '';
	}

	private static function mime_from_ext( string $ext ): string {
		$map = array(
			'jpg'  => 'image/jpeg',
			'png'  => 'image/png',
			'webp' => 'image/webp',
			'avif' => 'image/avif',
			'gif'  => 'image/gif',
		);
		return $map[ $ext ] ?? 'application/octet-stream';
	}

	/** Treat jpeg/jpg as the same extension family for change detection. */
	private static function canon_ext( string $ext ): string {
		$ext = strtolower( $ext );
		return 'jpeg' === $ext ? 'jpg' : $ext;
	}

	/**
	 * Clamp/normalize transform options from the UI.
	 *
	 * The cloud re-validates everything, but sanitizing here keeps obviously
	 * broken values off the wire and makes the shape explicit. Keys that are
	 * left at their defaults are omitted, so the cloud produces the same
	 * delivery URL it always has (and its CDN cache still hits).
	 */
	public static function sanitize_options( array $o ): array {
		// Resizing and optimizing are independent, so someone can add a
		// watermark without touching dimensions or re-encoding for delivery.
		// Both default to on: an older client that sends neither key gets the
		// behaviour it has always had.
		$resize   = ! array_key_exists( 'resize', $o ) || (bool) $o['resize'];
		$optimize = ! array_key_exists( 'optimize', $o ) || (bool) $o['optimize'];

		$out = array(
			'resize'   => $resize,
			'optimize' => $optimize,
		);

		/*
		 * A step that is switched off sends none of its settings.
		 *
		 * Greying a control out in the UI stops the merchant changing it; it
		 * does not stop the value travelling. The panel remembers its settings,
		 * so a Shape chosen weeks ago was still on the wire with Resize
		 * unticked — and a server that had not yet learned about these flags
		 * happily squared the image to it. Not sending a setting we have told
		 * someone is off is the only version of this that cannot mislead.
		 */
		if ( $resize ) {
			$max            = (int) ( $o['max_dim'] ?? 2048 );
			$out['max_dim'] = max( 256, min( 8000, $max ) );

			// Aspect ratio, e.g. '1:1' or '4:5'. Padding never crops; 'crop' uses
			// the cloud's content-aware gravity instead.
			$aspect = trim( (string) ( $o['aspect'] ?? '' ) );
			if ( '' !== $aspect && preg_match( '/^(\d{1,3}:\d{1,3}|\d+(\.\d+)?)$/', $aspect ) ) {
				$out['aspect'] = $aspect;
				$out['fit']    = 'crop' === ( $o['fit'] ?? 'pad' ) ? 'crop' : 'pad';
				$pad           = trim( (string) ( $o['pad_color'] ?? '' ) );
				if ( '' !== $pad && preg_match( '/^(#?[0-9a-f]{6}|[a-z_]+)$/i', $pad ) ) {
					$out['pad_color'] = $pad;
				}
			}
		}

		if ( $optimize ) {
			$quality = $o['quality'] ?? 'auto';
			if ( 'auto' !== $quality ) {
				$quality = max( 1, min( 100, (int) $quality ) );
			}
			$out['quality'] = $quality;

			// Resolve first, then validate — testing `$o['format'] ?? 'auto'` but
			// reading `$o['format']` in the true branch warns when the key is absent.
			$format         = (string) ( $o['format'] ?? 'auto' );
			$out['format']  = in_array( $format, array( 'auto', 'webp', 'keep' ), true ) ? $format : 'auto';
		}

		$watermark = self::sanitize_watermark( is_array( $o['watermark'] ?? null ) ? $o['watermark'] : array() );
		if ( $watermark ) {
			$out['watermark'] = $watermark;
		}

		return $out;
	}

	/**
	 * Normalize the watermark block, or return null when it isn't usable.
	 *
	 * An image watermark is referenced by URL — the cloud fetches it directly,
	 * so the merchant's logo never has to be uploaded to the image CDN.
	 *
	 * @param array $w
	 * @return array|null
	 */
	private static function sanitize_watermark( array $w ): ?array {
		$type = 'image' === ( $w['type'] ?? '' ) ? 'image' : 'text';
		$out  = array(
			'type'     => $type,
			'opacity'  => max( 1, min( 100, (int) ( $w['opacity'] ?? 60 ) ) ),
			'position' => in_array(
				$w['position'] ?? '',
				array( 'north_west', 'north', 'north_east', 'west', 'center', 'east', 'south_west', 'south', 'south_east' ),
				true
			) ? $w['position'] : 'south_east',
		);

		if ( 'text' === $type ) {
			$text = trim( wp_strip_all_tags( (string) ( $w['text'] ?? '' ) ) );
			if ( '' === $text ) {
				return null;
			}
			$out['text']     = $text;
			$out['fontSize'] = max( 8, min( 400, (int) ( $w['fontSize'] ?? 48 ) ) );
			$color           = trim( (string) ( $w['color'] ?? '' ) );
			if ( '' !== $color && preg_match( '/^(#?[0-9a-f]{6}|[a-z_]+)$/i', $color ) ) {
				$out['color'] = $color;
			}
			return $out;
		}

		$url = esc_url_raw( (string) ( $w['url'] ?? '' ) );
		if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
			return null;
		}
		$out['url']   = $url;
		$out['scale'] = max( 1, min( 100, (int) ( $w['scale'] ?? 20 ) ) );
		return $out;
	}
}
