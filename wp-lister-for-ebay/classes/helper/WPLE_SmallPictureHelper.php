<?php
/**
 * Small pictures: send eBay an enlarged copy of any product image whose longest side is
 * below eBay's 500 px minimum - automatically, per image, while a listing is built.
 *
 * eBay rejects AddItem/ReviseItem/RelistItem with error 21919137 when a picture is smaller
 * than 500 px on its longest side. Listings created before July 2013 were exempt only until
 * they were revised again, so a plain price or stock update can suddenly fail. This replaces
 * the old "Resize all" button on the Tools page, which overwrote the original media files and
 * cleared the EPS cache of every affected listing.
 *
 * What this does instead:
 * - the ORIGINAL file is never touched; a derivative is written to
 *   uploads/wp-lister/enlarged-pictures/ and reused as long as the original is unchanged
 *   (the file name carries a fingerprint of the original's path, size and mtime)
 * - the derivative URL is what goes to EPS (or to eBay directly for self hosted pictures).
 *   Because the EPS cache is keyed by the local URL, a small copy that was uploaded to EPS
 *   earlier is not reused - which is the case the field reports show (eBay names an
 *   i.ebayimg.com URL in the 21919137 error).
 * - images that are not local files (CDN / offloaded media) are left alone.
 *
 * Setting: WP-Lister > Settings > Advanced > "Enlarge small pictures" (default: on).
 * Filters: wple_enlarge_small_pictures (bool), wple_small_picture_target_size (int, px).
 */
class WPLE_SmallPictureHelper {

	const OPTION   = 'wplister_enlarge_small_pictures';
	const SUBDIR   = 'wp-lister/enlarged-pictures';

	/**
	 * Images enlarged while building the current item, keyed by original file path.
	 * @var array
	 */
	protected static $enlarged = array();

	/** @var int|null target size used by the upscale filter while it is active */
	protected static $filter_target = null;

	public static function reset() {
		self::$enlarged = array();
	}

	/**
	 * @return array list of array( 'url', 'width', 'height', 'new_width', 'new_height', 'derivative_url' )
	 */
	public static function getEnlarged() {
		return array_values( self::$enlarged );
	}

	public static function isEnabled() {
		return (bool) apply_filters( 'wple_enlarge_small_pictures', get_option( self::OPTION, '1' ) == '1' );
	}

	/** eBay's minimum on the longest side - same filters the Tools page check uses */
	public static function getMinSize() {
		$min_width  = intval( apply_filters( 'wple_listing_image_min_width', 500 ) );
		$min_height = intval( apply_filters( 'wple_listing_image_min_height', 500 ) );
		return max( 1, min( $min_width, $min_height ) );
	}

	public static function getTargetSize() {
		$min = self::getMinSize();
		return max( $min, intval( apply_filters( 'wple_small_picture_target_size', $min ) ) );
	}

	/**
	 * Return the URL to send to eBay for a local image URL: the URL of an enlarged copy when
	 * the image is smaller than the minimum on its longest side, otherwise the URL unchanged.
	 *
	 * @param string $url image URL (may be percent-encoded)
	 * @return string
	 */
	public static function maybeEnlarge( $url ) {
		if ( empty( $url ) || ! is_string( $url ) ) return $url;
		if ( ! self::isEnabled() ) return $url;

		// never enlarge an enlarged copy again
		if ( strpos( $url, '/' . self::SUBDIR . '/' ) !== false ) return $url;

		$path = self::getLocalPath( $url );
		if ( ! $path ) return $url;

		$size = @getimagesize( $path );
		if ( ! $size || empty( $size[0] ) || empty( $size[1] ) ) return $url;
		list( $width, $height ) = $size;

		$min = self::getMinSize();
		if ( max( $width, $height ) >= $min ) return $url;

		$derivative = self::getDerivative( $path, $width, $height );
		if ( ! $derivative ) {
			WPLE()->logger->error( "small picture: $url is {$width}x{$height} px (below the {$min} px eBay minimum) and could not be enlarged - sending the original" );
			return $url;
		}

		$new_url = self::pathToUrl( $derivative['path'], $url );
		if ( ! $new_url ) return $url;

		if ( ! isset( self::$enlarged[ $path ] ) ) {
			WPLE()->logger->info( "small picture: $url is {$width}x{$height} px (below the {$min} px eBay minimum) - sending an enlarged copy of {$derivative['width']}x{$derivative['height']} px instead: $new_url (original file unchanged)" );
		}
		self::$enlarged[ $path ] = array(
			'url'            => $url,
			'width'          => $width,
			'height'         => $height,
			'new_width'      => $derivative['width'],
			'new_height'     => $derivative['height'],
			'derivative_url' => $new_url,
		);

		return $new_url;
	}

	/**
	 * Map an image URL to a readable file below the uploads folder, or false.
	 */
	public static function getLocalPath( $url ) {
		$upload_dir = wp_upload_dir();
		if ( empty( $upload_dir['basedir'] ) || empty( $upload_dir['baseurl'] ) ) return false;

		$clean   = rawurldecode( strtok( $url, '?#' ) );
		$baseurl = preg_replace( '#^https?://#i', '', $upload_dir['baseurl'] );
		$plain   = preg_replace( '#^(https?:)?//#i', '', $clean );

		$path = false;
		if ( stripos( $plain, $baseurl . '/' ) === 0 ) {
			$path = $upload_dir['basedir'] . substr( $plain, strlen( $baseurl ) );
		} elseif ( function_exists( 'attachment_url_to_postid' ) && ( $attachment_id = attachment_url_to_postid( $clean ) ) ) {
			$path = get_attached_file( $attachment_id );
		}

		if ( ! $path ) return false;

		// stay inside the uploads folder
		$real = realpath( $path );
		$base = realpath( $upload_dir['basedir'] );
		if ( ! $real || ! $base || strpos( $real, $base . DIRECTORY_SEPARATOR ) !== 0 ) return false;
		if ( ! is_file( $real ) || ! is_readable( $real ) ) return false;

		return $real;
	}

	protected static function pathToUrl( $path, $original_url ) {
		$upload_dir = wp_upload_dir();
		$base = realpath( $upload_dir['basedir'] );
		if ( ! $base || strpos( $path, $base . DIRECTORY_SEPARATOR ) !== 0 ) return false;

		$url = $upload_dir['baseurl'] . str_replace( DIRECTORY_SEPARATOR, '/', substr( $path, strlen( $base ) ) );

		// keep the scheme of the URL we were given (HTTPS setting, mixed setups)
		if ( stripos( $original_url, 'https://' ) === 0 ) $url = preg_replace( '#^http://#i', 'https://', $url );
		if ( stripos( $original_url, 'http://' )  === 0 ) $url = preg_replace( '#^https://#i', 'http://', $url );

		return $url;
	}

	/**
	 * Create (or reuse) the enlarged copy of $path.
	 *
	 * @return array|false array( 'path', 'width', 'height' )
	 */
	protected static function getDerivative( $path, $width, $height ) {
		$target = self::getTargetSize();

		$upload_dir = wp_upload_dir();
		$dir = $upload_dir['basedir'] . '/' . self::SUBDIR;
		if ( ! wp_mkdir_p( $dir ) ) return false;
		$dir = realpath( $dir );

		$info = pathinfo( $path );
		$ext  = strtolower( isset( $info['extension'] ) ? $info['extension'] : '' );
		$mime = null;
		if ( ! in_array( $ext, array( 'jpg', 'jpeg', 'png', 'gif' ) ) ) {
			// webp, avif, bmp ...: eBay is safest with JPEG
			$ext  = 'jpg';
			$mime = 'image/jpeg';
		}

		$fingerprint = substr( md5( $path . '|' . filesize( $path ) . '|' . filemtime( $path ) ), 0, 10 );
		$name = sanitize_file_name( $info['filename'] ) . '-' . $fingerprint . '-' . $target . 'px.' . $ext;
		$dest = $dir . DIRECTORY_SEPARATOR . $name;

		if ( is_file( $dest ) ) {
			$size = @getimagesize( $dest );
			if ( $size && max( $size[0], $size[1] ) >= self::getMinSize() ) {
				return array( 'path' => $dest, 'width' => $size[0], 'height' => $size[1] );
			}
			@unlink( $dest );
		}

		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			WPLE()->logger->error( 'small picture: no image editor for ' . $path . ': ' . $editor->get_error_message() );
			return false;
		}

		self::$filter_target = $target;
		add_filter( 'image_resize_dimensions', array( __CLASS__, 'filterUpscaleDimensions' ), 999, 6 );
		$resized = $editor->resize( $target, $target, false );
		remove_filter( 'image_resize_dimensions', array( __CLASS__, 'filterUpscaleDimensions' ), 999 );
		self::$filter_target = null;

		if ( is_wp_error( $resized ) ) {
			WPLE()->logger->error( 'small picture: resize failed for ' . $path . ': ' . $resized->get_error_message() );
			return false;
		}

		$editor->set_quality( 90 );
		$saved = $editor->save( $dest, $mime );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
			WPLE()->logger->error( 'small picture: could not save enlarged copy of ' . $path . ( is_wp_error( $saved ) ? ': ' . $saved->get_error_message() : '' ) );
			return false;
		}

		$size = @getimagesize( $saved['path'] );
		if ( ! $size || max( $size[0], $size[1] ) < self::getMinSize() ) {
			@unlink( $saved['path'] );
			return false;
		}

		return array( 'path' => realpath( $saved['path'] ), 'width' => $size[0], 'height' => $size[1] );
	}

	/**
	 * image_resize_dimensions filter, active only inside getDerivative(): scale up (or down)
	 * so the longest side is exactly the target, keeping the aspect ratio, no crop.
	 */
	public static function filterUpscaleDimensions( $default, $orig_w, $orig_h, $dest_w, $dest_h, $crop ) {
		if ( ! self::$filter_target || $crop || $orig_w <= 0 || $orig_h <= 0 ) return $default;

		$ratio = self::$filter_target / max( $orig_w, $orig_h );
		$new_w = max( 1, (int) round( $orig_w * $ratio ) );
		$new_h = max( 1, (int) round( $orig_h * $ratio ) );

		return array( 0, 0, 0, 0, $new_w, $new_h, (int) $orig_w, (int) $orig_h );
	}

	/**
	 * Admin notice text for the images enlarged while building one listing.
	 */
	public static function getNoticeText( $count = null ) {
		if ( $count === null ) $count = count( self::$enlarged );
		if ( ! $count ) return '';
		$min = self::getMinSize();
		return sprintf(
			/* translators: 1: number of images, 2: minimum size in px */
			_n(
				'%1$d image of this listing was smaller than %2$d px on its longest side and was enlarged for eBay. Your original image file was not changed. Enlarged pictures look softer - a real photo of 1000 px or more looks best.',
				'%1$d images of this listing were smaller than %2$d px on their longest side and were enlarged for eBay. Your original image files were not changed. Enlarged pictures look softer - real photos of 1000 px or more look best.',
				$count,
				'wp-lister-for-ebay'
			),
			$count,
			$min
		);
	}

}
