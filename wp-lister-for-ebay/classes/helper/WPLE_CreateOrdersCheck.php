<?php
/**
 * Up to 3.8.22-beta19, scheduled tasks emptied "Create orders" on every site that matched the staging pattern. An empty
 * value still created orders, although the settings page showed "No". Since 3.8.22-beta22 it counts as off, so a live
 * shop that had been taken for a staging site once would lose its orders without a word.
 *
 * This decides once what an empty value meant: if WP-Lister created WooCommerce orders here in the last 30 days, the
 * setting is switched on. Otherwise it stays off and a notice says so. A longer break proves nothing (the staging
 * pattern may have blocked a live shop for months), so the notice does not depend on older orders.
 *
 * Nothing is decided on a staging site, or while WPLE_StagingQuestion waits for an answer: a copy brings the orders of
 * the live shop along. The decision is made when that changes, however long it takes.
 */
class WPLE_CreateOrdersCheck {

	/** Not set: nothing decided yet. 'notice': stays off, tell the seller. 'done': switched on, or notice dismissed */
	const OPTION = 'wplister_create_orders_check';
	const ACTION = 'wple_create_orders_notice';
	const DAYS   = 30;

	private static $shown = false;

	public static function init() {
		if ( WPLE_IS_LITE_VERSION ) return; // no order creation

		// every kind of request: admin, scheduled tasks, WP-CLI. After WooCommerce has registered its order types
		add_action( 'init', array( __CLASS__, 'run' ), 20, 0 );

		// both hooks: WP-Lister's own pages remove admin_notices
		add_action( 'admin_notices', array( __CLASS__, 'showNotice' ) );
		add_action( 'wple_admin_notices', array( __CLASS__, 'showNotice' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'dismiss' ) );
	}

	/** Emptied by a scheduled task? A setting that was never saved is false, not '' */
	private static function isEmpty() {
		return '' === get_option( 'wplister_create_orders' );
	}

	/**
	 * @param bool $is_live_shop somebody just said that this is the live shop
	 */
	public static function run( $is_live_shop = false ) {
		if ( ! self::isEmpty() || false !== get_option( self::OPTION ) || ! function_exists( 'wc_get_orders' ) ) return;
		if ( ! in_array( WPL_Core::stagingSiteState(), array( 'no', 'live' ), true ) ) return;

		// first the mark, so that this never runs twice. If the request dies here, the seller gets the notice
		if ( ! add_option( self::OPTION, 'notice' ) ) return;

		// A license that belongs to another address: maybe a copy that the pattern does not know. Better ask the seller
		if ( ! $is_live_shop && '' !== WPLEUP()->foreign_instance() ) return;
		if ( ! self::createdOrdersLately() ) return;

		update_option( 'wplister_create_orders', '1' );
		update_option( self::OPTION, 'done' );
		WPLE()->logger->info( '"Create orders" was empty, but orders were created in the last ' . self::DAYS . ' days: switched on' );
	}

	/** Real WooCommerce orders that WP-Lister created on its own, not with the button "Create Order" */
	private static function createdOrdersLately() {
		$orders = wc_get_orders( array(
			'type'         => 'shop_order',
			'created_via'  => 'ebay',
			'date_created' => '>' . ( time() - self::DAYS * DAY_IN_SECONDS ),
			'limit'        => 50,
		) );
		foreach ( $orders as $order ) {
			$ebay_order_id = $order->get_meta( '_ebay_order_id' );
			if ( $ebay_order_id && ! self::createdByHand( $ebay_order_id ) ) return true;
		}
		return false;
	}

	private static function createdByHand( $ebay_order_id ) {
		foreach ( (array) EbayOrdersModel::loadHistory( $ebay_order_id ) as $record ) {
			if ( isset( $record->action, $record->msg ) && 'create_order' === $record->action && false !== strpos( $record->msg, 'created manually' ) ) return true;
		}
		return false;
	}

	private static function mayDismiss() {
		return current_user_can( 'manage_ebay_options' ) || current_user_can( 'manage_options' );
	}

	/** Until somebody dismisses it or saves the setting. Not on a staging site: orders are off there anyway */
	public static function showNotice() {
		if ( self::$shown || ! self::isEmpty() || 'notice' !== get_option( self::OPTION ) || ! self::mayDismiss() ) return;
		if ( ! in_array( WPL_Core::stagingSiteState(), array( 'no', 'live' ), true ) ) return;
		self::$shown = true;

		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );
		echo '<div class="notice notice-warning" id="wple_create_orders_notice"><p><strong>' . esc_html__( 'WP-Lister for eBay', 'wp-lister-for-ebay' ) . ':</strong> '
			. esc_html__( '"Create orders" is off now. If you used it, switch it on again.', 'wp-lister-for-ebay' ) . '</p><p>'
			. '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=wplister-settings#wpl-option-create_orders' ) ) . '">' . esc_html__( 'Open the setting', 'wp-lister-for-ebay' ) . '</a> '
			. '<a class="button" href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'wp-lister-for-ebay' ) . '</a></p></div>';
	}

	public static function dismiss() {
		check_admin_referer( self::ACTION );
		if ( ! self::mayDismiss() ) wp_die( esc_html__( 'Insufficient permissions', 'wp-lister-for-ebay' ), 403 );

		update_option( self::OPTION, 'done' );

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=wplister-settings' ) );
		exit;
	}
}
