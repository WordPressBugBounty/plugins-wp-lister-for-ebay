<?php
/**
 * WPLE_TokenHealth - remembers which eBay accounts have a dead OAuth refresh token.
 *
 * WHY: when eBay revokes or expires a
 * refresh token, auth.wplister.com answers every mint_access_token call with HTTP 400
 * "invalid_grant". The plugin used to retry that on every single API call while the seller
 * never learned that orders and stock had stopped syncing.
 *
 * What this class does:
 *  - invalid_grant  -> the account "needs reconnect": automatic refresh attempts stop and
 *                      only one probe per 24 h is allowed, so a token that comes back
 *                      (eBay restored the consent) recovers by itself.
 *  - anything else  -> transient (network error, 5xx, 429, or a 400 without invalid_grant -
 *                      the relay maps every non-200 from eBay to 400): retry with
 *                      exponential backoff, 1 min doubling up to 1 h. Never "needs reconnect".
 *  - success        -> state cleared. A new refresh token (reconnect) clears it as well,
 *                      because the state is bound to a fingerprint of the refresh token.
 *
 * State lives in one option (account id => state array); no secrets are stored, only a
 * 12 char sha256 prefix of the refresh token.
 */
class WPLE_TokenHealth {

	const OPTION             = 'wple_token_health';
	const DEAD_RETRY_SECONDS = 86400;  // one probe per 24 h for a dead token
	const TRANSIENT_BASE     = 60;     // first transient retry after 1 min
	const TRANSIENT_MAX      = 3600;   // backoff cap 1 h
	const NOTICE_SNOOZE      = 604800; // "dismiss" hides the notice for 7 days
	const DISMISS_META       = 'wple_reconnect_notice_dismissed';

	/** @var callable|null test hook: returns "now" as unix time */
	public static $clock = null;

	public static function now() {
		return self::$clock ? (int) call_user_func( self::$clock ) : time();
	}

	public static function fingerprint( $refresh_token ) {
		return substr( hash( 'sha256', (string) $refresh_token ), 0, 12 );
	}

	/**
	 * Classify a failed token response.
	 *
	 * @param int|string   $http_code HTTP status, 0 for a transport error
	 * @param mixed        $body      decoded JSON body (object/array) or raw string
	 * @return string 'dead' or 'transient'
	 */
	public static function classify( $http_code, $body ) {
		$http_code = (int) $http_code;
		if ( $http_code !== 400 && $http_code !== 401 ) {
			return 'transient'; // 0 (network), 429, 5xx, anything odd
		}

		$text = is_scalar( $body ) ? (string) $body : json_encode( $body );
		if ( stripos( $text, 'invalid_grant' ) !== false ) {
			return 'dead';
		}
		// eBay's wording for a revoked / expired refresh token, also when the relay drops the code
		if ( stripos( $text, 'refresh token is invalid' ) !== false ) {
			return 'dead';
		}
		return 'transient';
	}

	public static function getAll() {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	protected static function saveAll( $all ) {
		if ( empty( $all ) ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $all, true );
		}
	}

	/**
	 * State for an account, or NULL. State bound to an older refresh token (the seller has
	 * reconnected since) is dropped here, so a reconnect always clears the flag.
	 */
	public static function get( $account_id, $refresh_token = null ) {
		$all = self::getAll();
		$id  = (int) $account_id;
		if ( ! isset( $all[ $id ] ) ) return null;

		$state = $all[ $id ];
		if ( $refresh_token !== null && isset( $state['fp'] ) && $state['fp'] !== self::fingerprint( $refresh_token ) ) {
			self::clear( $id, 'refresh token changed (account reconnected)' );
			return null;
		}
		return $state;
	}

	public static function needsReconnect( $account_id, $refresh_token = null ) {
		$state = self::get( $account_id, $refresh_token );
		return $state && $state['status'] === 'dead';
	}

	/**
	 * May we call the token relay for this account right now?
	 */
	public static function mayAttempt( $account_id, $refresh_token = null ) {
		$state = self::get( $account_id, $refresh_token );
		if ( ! $state ) return true;
		return self::now() >= (int) $state['next_attempt'];
	}

	/**
	 * Record a failed refresh. Returns the new state.
	 */
	public static function recordFailure( $account_id, $refresh_token, $http_code, $body ) {
		$id     = (int) $account_id;
		$now    = self::now();
		$kind   = self::classify( $http_code, $body );
		$all    = self::getAll();
		$prev   = isset( $all[ $id ] ) ? $all[ $id ] : null;
		$fp     = self::fingerprint( $refresh_token );
		if ( $prev && isset( $prev['fp'] ) && $prev['fp'] !== $fp ) $prev = null;

		$failures = $prev ? (int) $prev['failures'] + 1 : 1;

		if ( $kind === 'dead' ) {
			$state = array(
				'status'       => 'dead',
				'since'        => ( $prev && $prev['status'] === 'dead' ) ? (int) $prev['since'] : $now,
				'last_attempt' => $now,
				'next_attempt' => $now + self::DEAD_RETRY_SECONDS,
				'failures'     => $failures,
				'http'         => (int) $http_code,
				'fp'           => $fp,
			);
		} else {
			// a dead token stays dead until a success or a reconnect: one transient answer
			// from the probe must not shorten the 24 h rhythm to one minute
			if ( $prev && $prev['status'] === 'dead' ) {
				$state = $prev;
				$state['last_attempt'] = $now;
				$state['next_attempt'] = $now + self::DEAD_RETRY_SECONDS;
				$state['failures']     = $failures;
			} else {
				$delay = min( self::TRANSIENT_MAX, self::TRANSIENT_BASE * (int) pow( 2, min( 12, $failures - 1 ) ) );
				$state = array(
					'status'       => 'transient',
					'since'        => $prev ? (int) $prev['since'] : $now,
					'last_attempt' => $now,
					'next_attempt' => $now + $delay,
					'failures'     => $failures,
					'http'         => (int) $http_code,
					'fp'           => $fp,
				);
			}
		}

		$all[ $id ] = $state;
		self::saveAll( $all );

		if ( function_exists( 'WPLE' ) && WPLE()->logger ) {
			WPLE()->logger->error( sprintf(
				'token refresh for account #%d failed (HTTP %d, %s, failure %d) - next attempt in %s',
				$id, (int) $http_code, $state['status'], $failures, self::humanDelay( $state['next_attempt'] - $now )
			) );
		}
		return $state;
	}

	public static function recordSuccess( $account_id ) {
		self::clear( $account_id, 'access token minted' );
	}

	public static function clear( $account_id, $reason = '' ) {
		$all = self::getAll();
		$id  = (int) $account_id;
		if ( ! isset( $all[ $id ] ) ) return;
		$was = $all[ $id ]['status'];
		unset( $all[ $id ] );
		self::saveAll( $all );
		if ( function_exists( 'WPLE' ) && WPLE()->logger ) {
			WPLE()->logger->info( sprintf( 'token health for account #%d cleared (was %s): %s', $id, $was, $reason ) );
		}
	}

	/**
	 * Should a scheduled job (cron order/stock sync, background inventory check) skip this
	 * account? TRUE for a dead token. Once every 24 h the job probes the relay instead; if the
	 * token works again the flag is cleared and the job runs.
	 *
	 * @param int    $account_id
	 * @param string $refresh_token
	 * @param string $job short job name for the log line
	 * @param callable|null $probe returns truthy on a fresh access token (default: maybeMintToken)
	 * @return bool
	 */
	public static function skipScheduledJob( $account_id, $refresh_token, $job, $probe = null ) {
		if ( ! self::needsReconnect( $account_id, $refresh_token ) ) return false;

		if ( self::mayAttempt( $account_id, $refresh_token ) ) {
			$minted = $probe ? call_user_func( $probe, $account_id ) : WPLE_eBayAccount::maybeMintToken( $account_id, true );
			if ( $minted ) {
				self::clear( $account_id, 'daily probe succeeded' );
				return false;
			}
		}

		if ( function_exists( 'WPLE' ) && WPLE()->logger ) {
			$state = self::get( $account_id );
			WPLE()->logger->warn( sprintf(
				'%s: skipping eBay account #%d - eBay rejected its authorization (invalid_grant) since %s UTC. Reconnect the account under WP-Lister > Settings > Accounts.',
				$job, (int) $account_id, $state ? gmdate( 'Y-m-d H:i', $state['since'] ) : '?'
			) );
		}
		return true;
	}

	protected static function humanDelay( $seconds ) {
		$seconds = max( 0, (int) $seconds );
		if ( $seconds >= 3600 ) return round( $seconds / 3600, 1 ) . ' h';
		if ( $seconds >= 60 ) return round( $seconds / 60 ) . ' min';
		return $seconds . ' s';
	}

	/* ------------------------------------------------------------------ */
	/* Admin notice                                                        */
	/* ------------------------------------------------------------------ */

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'handleDismiss' ) );
		add_action( 'admin_notices', array( __CLASS__, 'showReconnectNotices' ) );
	}

	public static function reconnectUrl( $account_id ) {
		return admin_url( 'admin.php?page=wplister-settings&tab=accounts&action=wple_edit_account&ebay_account=' . (int) $account_id ) . '#OAuthTokenBox';
	}

	/**
	 * Accounts that need a reconnect and whose notice this user has not snoozed.
	 *
	 * @param array $accounts account objects (id, title, active, refresh_token)
	 * @param int   $user_id
	 * @return array account objects
	 */
	public static function accountsForNotice( $accounts, $user_id ) {
		$out = array();
		if ( empty( $accounts ) || ! is_array( $accounts ) ) return $out;

		$dismissed = get_user_meta( $user_id, self::DISMISS_META, true );
		if ( ! is_array( $dismissed ) ) $dismissed = array();

		foreach ( $accounts as $account ) {
			if ( empty( $account->active ) ) continue;
			$refresh = isset( $account->refresh_token ) ? $account->refresh_token : null;
			if ( ! self::needsReconnect( $account->id, $refresh ) ) continue;
			$snoozed = isset( $dismissed[ (int) $account->id ] ) ? (int) $dismissed[ (int) $account->id ] : 0;
			if ( $snoozed && self::now() - $snoozed < self::NOTICE_SNOOZE ) continue;
			$out[] = $account;
		}
		return $out;
	}

	public static function noticeHtml( $account, $dismiss_url ) {
		$text = sprintf(
			/* translators: %s: eBay account title */
			__( "WP-Lister for eBay: your eBay account '%s' was disconnected by eBay (the authorization expired or was revoked). Orders and stock are not syncing for this account.", 'wp-lister-for-ebay' ),
			esc_html( $account->title )
		);
		return '<div class="wple-notice notice notice-error wple-reconnect-notice" data-account="' . (int) $account->id . '">'
			. '<p><b>' . $text . '</b></p>'
			. '<p><a href="' . esc_url( self::reconnectUrl( $account->id ) ) . '" class="button button-primary">' . esc_html__( 'Reconnect now', 'wp-lister-for-ebay' ) . '</a>'
			. ' &nbsp; <a href="' . esc_url( $dismiss_url ) . '">' . esc_html__( 'Remind me in 7 days', 'wp-lister-for-ebay' ) . '</a></p>'
			. '</div>';
	}

	public static function showReconnectNotices() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) return;

		// not on the edit screen of the account itself - the reconnect button is right there
		$editing = ( isset( $_GET['action'] ) && $_GET['action'] === 'wple_edit_account' && isset( $_GET['ebay_account'] ) ) ? (int) $_GET['ebay_account'] : 0;

		$accounts = function_exists( 'WPLE' ) && isset( WPLE()->accounts ) ? WPLE()->accounts : array();
		foreach ( self::accountsForNotice( $accounts, get_current_user_id() ) as $account ) {
			if ( $editing && $editing === (int) $account->id ) continue;
			$dismiss_url = wp_nonce_url( add_query_arg( 'wple_snooze_reconnect', (int) $account->id ), 'wple_snooze_reconnect_' . (int) $account->id );
			echo self::noticeHtml( $account, $dismiss_url ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in noticeHtml()
		}
	}

	public static function handleDismiss() {
		if ( empty( $_GET['wple_snooze_reconnect'] ) ) return;
		$id = (int) $_GET['wple_snooze_reconnect'];
		if ( ! current_user_can( 'manage_woocommerce' ) ) return;
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wple_snooze_reconnect_' . $id ) ) return;

		self::snoozeNotice( get_current_user_id(), $id );
		wp_safe_redirect( remove_query_arg( array( 'wple_snooze_reconnect', '_wpnonce' ) ) );
		exit;
	}

	public static function snoozeNotice( $user_id, $account_id ) {
		$dismissed = get_user_meta( $user_id, self::DISMISS_META, true );
		if ( ! is_array( $dismissed ) ) $dismissed = array();
		$dismissed[ (int) $account_id ] = self::now();
		update_user_meta( $user_id, self::DISMISS_META, $dismissed );
	}

} // class WPLE_TokenHealth
