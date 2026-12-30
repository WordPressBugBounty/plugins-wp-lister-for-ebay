<?php
/**
 * EbayCombinedShippingModel
 *
 * Shipping discount profiles ("combined shipping rules") used to come from the Trading call
 * GetShippingDiscountProfiles. eBay decommissions that call on 2027-01-19 (Trading API
 * reference page + Q3 2026 newsletter; the deprecation status page also shows 2027-01-30 and
 * 2027-06-30 - we plan for the earliest). eBay's replacement is the Sell Account API v2:
 *
 *   GET /sell/account/v2/combined_shipping_rules   (header X-EBAY-C-MARKETPLACE-ID)
 *   OAuth user token with scope https://api.ebay.com/oauth/api_scope/sell.account.readonly
 *
 * auth.wplister.com requests sell.account.readonly since 2025-12-07 (same consent fix as
 * sell.inventory). Older grants answer 403 here; only a reconnect widens them.
 *
 * Mapping to the legacy shape WP-Lister stores (option wplister_ShippingDiscountProfiles and
 * ebay_accounts.shipping_discount_profiles, read by ProfilesPage and WooProductMetaBox):
 *
 *   flatShippingRule.combinedShippingRules[]        -> ['FlatShippingDiscount'][ id ]
 *   calculatedShippingRule.combinedShippingRules[]  -> ['CalculatedShippingDiscount'][ id ]
 *   combinedShippingRuleId                -> DiscountProfileID (sent as ShippingDiscountProfileID)
 *   combinedShippingRuleName              -> DiscountProfileName
 *   eachAdditionalAmount.value            -> EachAdditionalAmount
 *   eachAdditionalAmountOffShippingCost   -> EachAdditionalAmountOff
 *   eachAdditionalPercentOffShippingCost  -> EachAdditionalPercentOff
 *
 * Same rule as EbaySiteDetailsModel: a failed or empty answer NEVER replaces stored profiles.
 * A failure is remembered per account and shown as ONE admin notice on WP-Lister pages (only
 * for accounts that actually have stored profiles), until the next successful refresh.
 */
class EbayCombinedShippingModel extends EbaySiteDetailsModel {

	const TRADING_DECOMMISSION = '2027-01-19';
	const FAILURES_OPTION      = 'wple_shipping_discount_refresh_failures';

	/** @var bool the last answer was 403 - the account's OAuth grant lacks sell.account(.readonly) */
	public $scope_missing = false;

	public function __construct( $account_id, $site_id ) {
		parent::__construct( $account_id, $site_id );
		$sandbox        = $this->account && ! empty( $this->account->sandbox_mode );
		$this->api_base = $sandbox ? 'https://api.sandbox.ebay.com/sell/account/v2' : 'https://api.ebay.com/sell/account/v2';
	}

	/**
	 * GetShippingDiscountProfiles is only tried before its decommission date.
	 */
	public static function tradingAvailable( $today = null ) {
		$today = $today ? $today : gmdate( 'Y-m-d' );
		return (bool) apply_filters( 'wple_shipping_discount_use_trading', $today < self::TRADING_DECOMMISSION );
	}

	public function restAvailable() {
		$ok = $this->account && ! empty( $this->account->oauth_token ) && '' !== $this->marketplace_id;
		return (bool) apply_filters( 'wple_shipping_discount_use_rest', $ok, $this->site_id );
	}

	/**
	 * Same seam as the parent; the Account API needs the marketplace header.
	 */
	protected function httpGet( $url ) {
		$response = wp_remote_get( $url, array(
			'timeout' => apply_filters( 'wple_site_details_api_timeout', 60 ),
			'headers' => array(
				'Authorization'           => 'Bearer ' . $this->account->oauth_token,
				'Accept'                  => 'application/json',
				'Accept-Encoding'         => 'gzip',
				'X-EBAY-C-MARKETPLACE-ID' => $this->marketplace_id,
			),
		) );
		if ( is_wp_error( $response ) ) {
			return array( 0, $response->get_error_message() );
		}
		return array( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * @return array|null  legacy-shaped profiles (possibly empty = seller has none), or null on ANY failure
	 */
	public function getDiscountProfiles() {
		$this->last_error    = '';
		$this->last_code     = 0;
		$this->scope_missing = false;

		if ( ! $this->restAvailable() ) {
			$this->last_error = 'no OAuth token for this account';
			return null;
		}

		$url = $this->api_base . '/combined_shipping_rules';
		list( $code, $body ) = $this->httpGet( $url );
		$this->last_code = $code;
		$data = ( 200 === $code ) ? json_decode( $body, true ) : null;

		if ( ! is_array( $data ) ) {
			$this->last_error = 200 === $code ? 'eBay returned no valid JSON' : 'HTTP ' . ( $code ? $code : 'error' ) . ( $code ? '' : ': ' . substr( (string) $body, 0, 200 ) );
			if ( $code && 200 !== $code ) {
				$err = json_decode( $body, true );
				if ( isset( $err['errors'][0]['message'] ) ) $this->last_error .= ' - ' . $err['errors'][0]['message'];
			}
			if ( 403 === $code ) $this->scope_missing = true;
			$this->log( 'getCombinedShippingRules', $url, $this->last_error, 'Failure' );
			return null;
		}

		$profiles = array();
		$groups   = array( 'flatShippingRule' => 'FlatShippingDiscount', 'calculatedShippingRule' => 'CalculatedShippingDiscount' );
		foreach ( $groups as $key => $legacy ) {
			if ( empty( $data[ $key ]['combinedShippingRules'] ) || ! is_array( $data[ $key ]['combinedShippingRules'] ) ) continue;
			foreach ( $data[ $key ]['combinedShippingRules'] as $rule ) {
				if ( ! is_array( $rule ) || empty( $rule['combinedShippingRuleId'] ) ) continue;
				$id = (string) $rule['combinedShippingRuleId'];
				$p  = new stdClass();
				$p->DiscountProfileID        = $id;
				$p->DiscountProfileName      = isset( $rule['combinedShippingRuleName'] ) && '' !== (string) $rule['combinedShippingRuleName'] ? (string) $rule['combinedShippingRuleName'] : 'default';
				$p->EachAdditionalAmount     = isset( $rule['eachAdditionalAmount']['value'] ) ? $rule['eachAdditionalAmount']['value'] : null;
				$p->EachAdditionalAmountOff  = isset( $rule['eachAdditionalAmountOffShippingCost']['value'] ) ? $rule['eachAdditionalAmountOffShippingCost']['value'] : null;
				$p->EachAdditionalPercentOff = isset( $rule['eachAdditionalPercentOffShippingCost'] ) ? $rule['eachAdditionalPercentOffShippingCost'] : null;
				$profiles[ $legacy ][ $id ] = $p;
			}
		}

		$n = 0;
		foreach ( $profiles as $list ) $n += count( $list );
		$this->log( 'getCombinedShippingRules', $url, $n . ' combined shipping rules', 'Success' );
		return $profiles;
	}

	/* ------------------------------------------------------------------ */
	/* Failure bookkeeping + one admin notice                               */
	/* ------------------------------------------------------------------ */

	public static function recordDiscountFailure( $account_id, $reason, $scope_missing = false ) {
		$failures = get_option( self::FAILURES_OPTION, array() );
		if ( ! is_array( $failures ) ) $failures = array();
		$failures[ (int) $account_id ] = array( 'reason' => substr( (string) $reason, 0, 300 ), 'scope' => (bool) $scope_missing, 'time' => time() );
		update_option( self::FAILURES_OPTION, $failures, false );
		if ( function_exists( 'WPLE' ) && isset( WPLE()->logger ) ) WPLE()->logger->error( "shipping discount profiles for account $account_id could not be refreshed ($reason) - stored profiles kept" );
	}

	public static function clearDiscountFailure( $account_id ) {
		$failures = get_option( self::FAILURES_OPTION, array() );
		if ( ! is_array( $failures ) || ! isset( $failures[ (int) $account_id ] ) ) return;
		unset( $failures[ (int) $account_id ] );
		update_option( self::FAILURES_OPTION, $failures, false );
	}

	public static function initNotice() {
		add_action( 'admin_notices', array( __CLASS__, 'showDiscountNotice' ) );
	}

	/** profiles this account relies on - a failure for an account without any is not worth a notice */
	public static function hasStoredProfiles( $account_id ) {
		$account = class_exists( 'WPLE_eBayAccount' ) ? WPLE_eBayAccount::getAccount( $account_id ) : null;
		if ( $account && ! empty( $account->shipping_discount_profiles ) ) {
			$p = maybe_unserialize( $account->shipping_discount_profiles );
			if ( ! empty( $p ) ) return true;
		}
		// single-account installs read the legacy option (written by "Refresh details")
		if ( (int) get_option( 'wplister_default_account_id' ) === (int) $account_id ) {
			$legacy = get_option( 'wplister_ShippingDiscountProfiles', array() );
			if ( ! empty( $legacy ) ) return true;
		}
		return false;
	}

	/**
	 * @param array $failures     account_id => array( reason, scope, time )
	 * @param array $titles       account_id => title
	 */
	public static function discountNoticeHtml( $failures, $titles = array() ) {
		if ( empty( $failures ) || ! is_array( $failures ) ) return '';
		$items = ''; $scope = false;
		foreach ( $failures as $account_id => $info ) {
			$name   = isset( $titles[ $account_id ] ) ? $titles[ $account_id ] : 'account ' . (int) $account_id;
			$items .= '<li>' . esc_html( $name ) . '</li>';
			if ( ! empty( $info['scope'] ) ) $scope = true;
		}
		if ( '' === $items ) return '';
		$html = '<div class="notice notice-warning wple-shipping-discount-notice"><p><b>'
			. esc_html__( 'WP-Lister for eBay: your eBay shipping discount profiles (combined shipping rules) could not be refreshed.', 'wp-lister-for-ebay' ) . '</b> '
			. esc_html__( 'Your stored profiles have been kept and your listings continue to use them.', 'wp-lister-for-ebay' );
		if ( $scope ) {
			$html .= ' ' . esc_html__( 'eBay requires a new permission for this. Please reconnect the account (Accounts - Edit - Connect with eBay) to grant it.', 'wp-lister-for-ebay' );
		}
		return $html . '</p><ul style="list-style:disc;margin-left:2em">' . $items . '</ul></div>';
	}

	public static function showDiscountNotice() {
		if ( ! current_user_can( 'manage_ebay_options' ) ) return;
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 0 !== strpos( $page, 'wplister' ) ) return;
		$failures = get_option( self::FAILURES_OPTION, array() );
		if ( empty( $failures ) || ! is_array( $failures ) ) return;
		$shown = array(); $titles = array();
		foreach ( $failures as $account_id => $info ) {
			if ( ! self::hasStoredProfiles( $account_id ) ) continue;
			$shown[ $account_id ] = $info;
			$account = WPLE_eBayAccount::getAccount( $account_id );
			if ( $account && ! empty( $account->title ) ) $titles[ $account_id ] = $account->title;
		}
		echo self::discountNoticeHtml( $shown, $titles ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in noticeHtml()
	}

} // class EbayCombinedShippingModel
