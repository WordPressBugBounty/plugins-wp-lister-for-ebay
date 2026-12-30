<?php
/**
 * WPLE_ScopeHealth - finds eBay accounts whose OAuth grant lacks the permissions WP-Lister
 * asks for today, and asks the seller to reconnect them.
 *
 * WHY (#77821):
 * auth.wplister.com requests sell.inventory (eBay Media API picture uploads, Inventory API)
 * only since 2025-12-07. Accounts connected before that day hold an older grant.
 * eBay ignores a scope parameter on the refresh grant, so the old grant can never be widened
 * in the background - only a new consent (Connect with eBay + Fetch eBay Token) helps.
 *
 * eBay does not return the granted scopes in the token response, so the plugin has nothing
 * stored to compare against. Two signals instead:
 *
 *  1. Consent date, free: refresh_token_expiry is written only at consent time and is consent
 *     + 18 months. An expiry at or after 2027-06-07 22:58:57 therefore means "granted after the fix" -> full, no API call.
 *  2. Probe, for everything older or unknown: GET /sell/inventory/v1/inventory_item?limit=1
 *     with the account's access token. 200 = scope present, 403 (errorId 1100 / insufficient
 *     permissions) = scope missing, anything else = unknown, try again tomorrow.
 *     At most one probe per account per 24 h; a "full" result is kept until the refresh
 *     token changes, "missing" is re-checked weekly.
 *
 * Probes run from the daily WP-Lister schedule (and one single event soon after a WP-Lister
 * admin page shows an account that was never checked) - never inside a page load.
 * State is bound to the same 12 char sha256 prefix of the refresh token that WPLE_TokenHealth
 * uses, so a reconnect invalidates it. No token is stored or printed.
 */
class WPLE_ScopeHealth {

	const OPTION          = 'wple_scope_health';
	const REQUIRED_SCOPE  = 'https://api.ebay.com/oauth/api_scope/sell.inventory';
	// refresh_token_expiry of the first grant known to include sell.inventory
	const FIX_EXPIRY      = '2027-06-07 22:58:57';
	const PROBE_INTERVAL  = 86400;   // unknown result: retry after 24 h (hard minimum between probes)
	const MISSING_RECHECK = 604800;  // missing: re-probe weekly
	const NOTICE_SNOOZE   = 604800;  // "Remind me in 7 days"
	const DISMISS_META    = 'wple_scope_notice_dismissed';
	const CHECK_HOOK      = 'wple_scope_check';

	/** @var callable|null test hook: function( $account ) returns array( 'status' => ..., 'http' => int ) */
	public static $prober = null;

	public static function now() {
		return WPLE_TokenHealth::now();
	}

	/* ------------------------------------------------------------------ */
	/* Decision                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Does this account take part at all? Legacy (Auth'n'Auth) accounts, sandbox accounts,
	 * disabled accounts and accounts with a dead refresh token (WPLE_TokenHealth has its own
	 * notice for those) are left out.
	 */
	public static function isEligible( $account ) {
		if ( ! is_object( $account ) || empty( $account->id ) ) return false;
		if ( empty( $account->active ) ) return false;
		if ( ! empty( $account->sandbox_mode ) ) return false;
		if ( empty( $account->refresh_token ) ) return false;
		if ( WPLE_TokenHealth::needsReconnect( $account->id, $account->refresh_token ) ) return false;
		return true;
	}

	/**
	 * TRUE when refresh_token_expiry proves a consent given after the scope fix.
	 */
	public static function grantedAfterFix( $account ) {
		if ( empty( $account->refresh_token_expiry ) ) return false;
		$exp = strtotime( $account->refresh_token_expiry . ' UTC' );
		return $exp && $exp >= strtotime( self::FIX_EXPIRY . ' UTC' );
	}

	public static function getAll() {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	protected static function saveAll( $all ) {
		if ( empty( $all ) ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $all, false );
		}
	}

	/**
	 * Stored probe state for the account's CURRENT refresh token, or NULL.
	 */
	public static function stored( $account ) {
		$all = self::getAll();
		$id  = (int) $account->id;
		if ( ! isset( $all[ $id ] ) ) return null;
		$fp = WPLE_TokenHealth::fingerprint( isset( $account->refresh_token ) ? $account->refresh_token : '' );
		if ( ! isset( $all[ $id ]['fp'] ) || $all[ $id ]['fp'] !== $fp ) return null; // reconnected since
		return $all[ $id ];
	}

	/**
	 * Read-only status, never calls eBay: 'full', 'missing', 'unknown', or NULL (not eligible).
	 */
	public static function status( $account ) {
		if ( ! self::isEligible( $account ) ) return null;
		if ( self::grantedAfterFix( $account ) ) return 'full';
		$state = self::stored( $account );
		return $state ? $state['status'] : 'unknown';
	}

	/**
	 * Is a probe due for this account? FALSE for accounts that are full by date or by probe,
	 * and for anything probed less than 24 h (missing: 7 days) ago.
	 */
	public static function probeDue( $account ) {
		if ( ! self::isEligible( $account ) ) return false;
		if ( self::grantedAfterFix( $account ) ) return false;
		$state = self::stored( $account );
		if ( ! $state ) return true;
		if ( $state['status'] === 'full' ) return false;
		return self::now() >= (int) $state['next_check'];
	}

	/**
	 * Probe the account if due and store the result. Returns the status after the check.
	 */
	public static function check( $account ) {
		if ( ! self::probeDue( $account ) ) return self::status( $account );

		$result = self::$prober ? call_user_func( self::$prober, $account ) : self::probe( $account );
		$status = isset( $result['status'] ) && in_array( $result['status'], array( 'full', 'missing', 'unknown' ), true ) ? $result['status'] : 'unknown';
		$now    = self::now();

		$all = self::getAll();
		$all[ (int) $account->id ] = array(
			'status'     => $status,
			'checked'    => $now,
			'next_check' => $now + ( $status === 'missing' ? self::MISSING_RECHECK : self::PROBE_INTERVAL ),
			'http'       => isset( $result['http'] ) ? (int) $result['http'] : 0,
			'fp'         => WPLE_TokenHealth::fingerprint( $account->refresh_token ),
		);
		self::saveAll( $all );

		self::log( sprintf( 'scope check for eBay account #%d: %s (HTTP %d)', (int) $account->id, $status, isset( $result['http'] ) ? (int) $result['http'] : 0 ) );
		return $status;
	}

	/**
	 * Daily schedule / single event: check every account that is due.
	 */
	public static function checkAll( $accounts = null ) {
		if ( $accounts === null ) {
			$accounts = class_exists( 'WPLE_eBayAccount' ) ? WPLE_eBayAccount::getAll( false ) : array();
		}
		if ( empty( $accounts ) || ! is_array( $accounts ) ) return;
		foreach ( $accounts as $account ) {
			self::check( $account );
		}
	}

	public static function clear( $account_id ) {
		$all = self::getAll();
		if ( ! isset( $all[ (int) $account_id ] ) ) return;
		unset( $all[ (int) $account_id ] );
		self::saveAll( $all );
	}

	/**
	 * One real probe: GET inventory_item?limit=1 with the account's access token.
	 *
	 * @return array( 'status' => 'full'|'missing'|'unknown', 'http' => int )
	 */
	public static function probe( $account ) {
		$minted = WPLE_eBayAccount::maybeMintToken( $account->id );
		$fresh  = WPLE_eBayAccount::getAccount( $account->id );
		$token  = $minted ? $minted : ( $fresh ? $fresh->oauth_token : '' );
		$expiry = $fresh && ! empty( $fresh->oauth_token_expiry ) ? strtotime( $fresh->oauth_token_expiry . ' UTC' ) : 0;

		// no usable access token (mint failed / backing off): no call, try again tomorrow
		if ( ! $token || ( ! $minted && $expiry && $expiry <= time() ) ) {
			return array( 'status' => 'unknown', 'http' => 0 );
		}

		$url = 'https://api.ebay.com/sell/inventory/v1/inventory_item?limit=1';
		$res = wp_remote_get( $url, array(
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			),
		) );
		if ( is_wp_error( $res ) ) return array( 'status' => 'unknown', 'http' => 0 );

		$code = (int) wp_remote_retrieve_response_code( $res );
		return array( 'status' => self::classify( $code, wp_remote_retrieve_body( $res ) ), 'http' => $code );
	}

	/**
	 * 200 -> full. 403 with eBay's "Access denied" / "Insufficient permissions" (errorId 1100)
	 * -> missing. Everything else (401 expired token, 5xx, 429, network) -> unknown.
	 */
	public static function classify( $http_code, $body ) {
		$http_code = (int) $http_code;
		if ( $http_code === 200 ) return 'full';
		if ( $http_code !== 403 ) return 'unknown';
		$text = is_scalar( $body ) ? (string) $body : json_encode( $body );
		if ( preg_match( '/"errorId"\s*:\s*1100\b/', $text ) ) return 'missing';
		if ( stripos( $text, 'insufficient permissions' ) !== false ) return 'missing';
		if ( stripos( $text, 'insufficient_scope' ) !== false ) return 'missing';
		return 'unknown';
	}

	protected static function log( $msg ) {
		if ( function_exists( 'WPLE' ) && WPLE()->logger ) WPLE()->logger->info( $msg );
	}

	/* ------------------------------------------------------------------ */
	/* Admin notice                                                        */
	/* ------------------------------------------------------------------ */

	public static function init() {
		add_action( 'wple_daily_schedule', array( __CLASS__, 'checkAll' ), 20 );
		add_action( self::CHECK_HOOK, array( __CLASS__, 'checkAll' ) );
		add_action( 'admin_init', array( __CLASS__, 'handleDismiss' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybeScheduleCheck' ), 20 );
		add_action( 'admin_notices', array( __CLASS__, 'showNotices' ) );
	}

	/** Only administrators of WP-Lister (the capability of the Settings page). */
	public static function userMaySee() {
		return current_user_can( 'manage_ebay_options' ) && current_user_can( 'manage_woocommerce' );
	}

	public static function isWpListerPage() {
		return isset( $_GET['page'] ) && strpos( sanitize_key( wp_unslash( $_GET['page'] ) ), 'wplister' ) === 0;
	}

	protected static function accounts() {
		return function_exists( 'WPLE' ) && isset( WPLE()->accounts ) && is_array( WPLE()->accounts ) ? WPLE()->accounts : array();
	}

	/**
	 * A WP-Lister page shows an account that is due for a check: run the check in the
	 * background shortly after, not in this request.
	 */
	public static function maybeScheduleCheck() {
		if ( ! self::isWpListerPage() || ! self::userMaySee() ) return;
		if ( wp_next_scheduled( self::CHECK_HOOK ) ) return;
		foreach ( self::accounts() as $account ) {
			if ( self::probeDue( $account ) ) {
				wp_schedule_single_event( time() + 30, self::CHECK_HOOK );
				return;
			}
		}
	}

	/**
	 * Accounts with a missing scope whose notice this user has not snoozed.
	 */
	public static function accountsForNotice( $accounts, $user_id ) {
		$out = array();
		if ( empty( $accounts ) || ! is_array( $accounts ) ) return $out;

		$dismissed = get_user_meta( $user_id, self::DISMISS_META, true );
		if ( ! is_array( $dismissed ) ) $dismissed = array();

		foreach ( $accounts as $account ) {
			if ( self::status( $account ) !== 'missing' ) continue;
			$snoozed = isset( $dismissed[ (int) $account->id ] ) ? (int) $dismissed[ (int) $account->id ] : 0;
			if ( $snoozed && self::now() - $snoozed < self::NOTICE_SNOOZE ) continue;
			$out[] = $account;
		}
		return $out;
	}

	public static function noticeHtml( $account, $dismiss_url ) {
		$text = sprintf(
			/* translators: %s: eBay account title */
			__( "WP-Lister for eBay: Reconnect your eBay account '%s' to grant new permissions.", 'wp-lister-for-ebay' ),
			esc_html( $account->title )
		);
		$why = __( 'eBay authorized this account before WP-Lister started asking for access to the eBay Inventory and Media APIs, so picture uploads through the Media API are refused. Orders and stock keep syncing.', 'wp-lister-for-ebay' );
		$how = __( 'On the account screen click "Connect with eBay", sign in and agree, then click "Fetch eBay Token". Do not delete the account.', 'wp-lister-for-ebay' );

		return '<div class="wple-notice notice notice-warning wple-scope-notice" data-account="' . (int) $account->id . '">'
			. '<p><b>' . $text . '</b><br>' . esc_html( $why ) . '<br>' . esc_html( $how ) . '</p>'
			. '<p><a href="' . esc_url( WPLE_TokenHealth::reconnectUrl( $account->id ) ) . '" class="button button-primary">' . esc_html__( 'Reconnect now', 'wp-lister-for-ebay' ) . '</a>'
			. ' &nbsp; <a href="' . esc_url( $dismiss_url ) . '">' . esc_html__( 'Remind me in 7 days', 'wp-lister-for-ebay' ) . '</a></p>'
			. '</div>';
	}

	public static function showNotices() {
		if ( ! self::isWpListerPage() || ! self::userMaySee() ) return;
		foreach ( self::accountsForNotice( self::accounts(), get_current_user_id() ) as $account ) {
			$dismiss_url = wp_nonce_url( add_query_arg( 'wple_snooze_scope', (int) $account->id ), 'wple_snooze_scope_' . (int) $account->id );
			echo self::noticeHtml( $account, $dismiss_url ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in noticeHtml()
		}
	}

	/** One line for the accounts table / OAuth box, or '' */
	public static function inlineHint( $account ) {
		if ( self::status( $account ) !== 'missing' ) return '';
		return '<i style="color:#b26200">' . esc_html__( 'eBay permissions are out of date - reconnect this account (Connect with eBay, then Fetch eBay Token).', 'wp-lister-for-ebay' ) . '</i>';
	}

	public static function handleDismiss() {
		if ( empty( $_GET['wple_snooze_scope'] ) ) return;
		$id = (int) $_GET['wple_snooze_scope'];
		if ( ! self::userMaySee() ) return;
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wple_snooze_scope_' . $id ) ) return;

		self::snoozeNotice( get_current_user_id(), $id );
		wp_safe_redirect( remove_query_arg( array( 'wple_snooze_scope', '_wpnonce' ) ) );
		exit;
	}

	public static function snoozeNotice( $user_id, $account_id ) {
		$dismissed = get_user_meta( $user_id, self::DISMISS_META, true );
		if ( ! is_array( $dismissed ) ) $dismissed = array();
		$dismissed[ (int) $account_id ] = self::now();
		update_user_meta( $user_id, self::DISMISS_META, $dismissed );
	}

} // class WPLE_ScopeHealth
