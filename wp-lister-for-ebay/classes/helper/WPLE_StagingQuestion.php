<?php
/**
 * The "Staging site pattern" matches more addresses than it used to: upper and lower case, slashes, a whole address.
 * A pattern from before that update which matches this site only now could belong to a live shop, and WP-Lister would
 * silently stop its sync. So it is not applied, and a lasting notice asks what this site is.
 *
 * The same question comes up if the pattern is the complete address of this site ('ask_blocked'). Such a pattern
 * matched before, too: what it stopped then stays off until the answer, and everything else goes on.
 *
 * Patterns saved after the update apply at once. The decision itself is in WPL_Core::stagingSiteState().
 */
class WPLE_StagingQuestion {

	const ACTION       = 'wple_staging_answer';
	const INTERVAL_SET = 'wple_interval_set';

	private static $shown = false;

	public static function init() {
		// whoever saves it: both settings pages, WP-CLI. WordPress fires these only when the value really changes
		add_action( 'update_option_wplister_staging_site_pattern', array( __CLASS__, 'patternSaved' ), 10, 2 );
		add_action( 'add_option_wplister_staging_site_pattern', array( __CLASS__, 'patternSaved' ), 10, 2 );

		// both hooks: WP-Lister's own pages remove admin_notices
		add_action( 'admin_notices', array( __CLASS__, 'showNotice' ) );
		add_action( 'wple_admin_notices', array( __CLASS__, 'showNotice' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handleAnswer' ) );
	}

	/** @param mixed $ignored old value, or the name of a new option */
	public static function patternSaved( $ignored, $pattern ) {
		if ( WPL_Core::$writing_default_pattern ) return;
		update_option( WPL_Core::STAGING_APPLIED_OPTION, $pattern );
		delete_option( WPL_Core::STAGING_LIVE_OPTION );
	}

	private static function mayAnswer() {
		return current_user_can( 'manage_ebay_options' ) || current_user_can( 'manage_options' );
	}

	public static function question() {
		return __( 'Your staging pattern matches this site. Is this a staging copy?', 'wp-lister-for-ebay' );
	}

	/**
	 * Buttons, for the notice and the settings pages.
	 *
	 * @param string $state 'ask' or 'ask_blocked', or 'live' to change the answer later
	 * @return array[] label and url
	 */
	public static function answers( $state = 'ask' ) {
		if ( ! self::mayAnswer() ) return array();
		$url     = add_query_arg( array( 'action' => self::ACTION, '_wpnonce' => wp_create_nonce( self::ACTION ) ), admin_url( 'admin-post.php' ) );
		$answers = array( array( 'label' => __( 'Yes, this is a staging copy', 'wp-lister-for-ebay' ), 'url' => $url . '&answer=staging' ) );
		if ( 'live' !== $state ) $answers[] = array( 'label' => __( 'No, this is my live shop', 'wp-lister-for-ebay' ), 'url' => $url . '&answer=live' );
		return $answers;
	}

	public static function buttons( $answers ) {
		$html = '';
		foreach ( $answers as $answer ) $html .= '<a class="button" href="' . esc_url( $answer['url'] ) . '">' . esc_html( $answer['label'] ) . '</a> ';
		return $html;
	}

	public static function showNotice() {
		if ( self::$shown || ! self::mayAnswer() ) return;
		$state = WPL_Core::stagingSiteState();

		if ( 'live' === $state && isset( $_GET[ self::INTERVAL_SET ] ) ) {
			self::$shown = true;
			echo '<div class="notice notice-success"><p><strong>' . esc_html__( 'WP-Lister for eBay', 'wp-lister-for-ebay' ) . ':</strong> ' . esc_html__( 'This is your live shop, so WP-Lister syncs with eBay again. The staging pattern had switched off scheduled updates. "Update interval" is set to 15 minutes now.', 'wp-lister-for-ebay' );
			if ( ! in_array( get_option( 'wplister_create_orders' ), array( '1', '' ), true ) ) echo ' ' . esc_html__( '"Create orders" is off now. If you used it, switch it on again.', 'wp-lister-for-ebay' );
			echo '</p></div>';
			return;
		}
		if ( 'ask' !== $state && 'ask_blocked' !== $state ) return;
		self::$shown = true;

		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'WP-Lister for eBay', 'wp-lister-for-ebay' ) . ': ' . esc_html( self::question() ) . '</strong></p><p>';
		echo esc_html( sprintf(
			'ask_blocked' === $state
			/* translators: 1: staging site pattern, 2: address of this site */
			? __( 'The pattern "%1$s" is the address of this site (%2$s). Until you answer, WP-Lister works as before the last update: scheduled tasks and stock updates after a sale are off, but other changes, like refunds and completed orders, are sent to eBay. If this is your live shop, everything is sent again after your answer. On a staging copy, all automatic updates to eBay stop.', 'wp-lister-for-ebay' )
			/* translators: 1: staging site pattern, 2: address of this site */
			: __( 'The pattern "%1$s" did not match %2$s before the last update, but it does now. Until you answer, WP-Lister works here as in a live shop and sends changes to eBay. On a staging copy it does not: no automatic updates to eBay and no order import.', 'wp-lister-for-ebay' ),
			get_option( 'wplister_staging_site_pattern' ), preg_replace( '#^https?://#', '', get_bloginfo( 'url' ) )
		) );
		echo '</p><p>' . self::buttons( self::answers() ) . '</p></div>';
	}

	public static function handleAnswer() {
		check_admin_referer( self::ACTION );
		if ( ! self::mayAnswer() ) wp_die( esc_html__( 'Insufficient permissions', 'wp-lister-for-ebay' ), 403 );

		$answer = isset( $_GET['answer'] ) ? sanitize_key( $_GET['answer'] ) : '';
		$back   = wp_get_referer();
		$back   = remove_query_arg( self::INTERVAL_SET, $back ? $back : admin_url( 'admin.php?page=wplister-settings' ) );
		if ( 'staging' === $answer ) {
			update_option( WPL_Core::STAGING_APPLIED_OPTION, get_option( 'wplister_staging_site_pattern' ) );
			delete_option( WPL_Core::STAGING_LIVE_OPTION );
		} elseif ( 'live' === $answer ) {
			if ( 'ask_blocked' === WPL_Core::stagingSiteState() && self::restoreInterval() ) $back = add_query_arg( self::INTERVAL_SET, 1, $back );
			update_option( WPL_Core::STAGING_LIVE_OPTION, WPL_Core::stagingAnswerHash() ); // the pattern stays, but is not applied here
			WPLE_CreateOrdersCheck::run( true );
		}

		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Up to 3.8.22-beta19 and 4.0.0-beta15, scheduled tasks on a site that matched the pattern emptied "Update interval"
	 * and "Create orders". Without an interval, a live shop would still not sync after the answer. "Create orders" is
	 * not touched here: WPLE_CreateOrdersCheck decides that.
	 *
	 * @return bool was there something to restore?
	 */
	public static function restoreInterval() {
		if ( get_option( 'wplister_cron_auctions' ) ) return false;

		update_option( 'wplister_cron_auctions', 'fifteen_min' );
		wp_clear_scheduled_hook( 'wplister_update_auctions' );
		wp_schedule_event( time(), 'fifteen_min', 'wplister_update_auctions' );
		return true;
	}
}
