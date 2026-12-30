<?php
/**
 * EbaySiteDetailsModel
 *
 * The site details behind "Refresh details" (shipping services, shipping and exclude
 * locations, handling times, minimum start prices, return policy options, payment
 * methods) used to come from the Trading call GeteBayDetails. eBay deprecated that call
 * and decommissions it on 2027-06-30 (developer mail 2026-12-02; an earlier mail said
 * 2027-03-15). Everything it returned that is still supported now lives in the Sell
 * Metadata API (GeteBayDetails Migration Guide):
 *
 *   ShippingServiceDetails          -> GET /shipping/marketplace/{id}/get_shipping_services
 *   ShippingLocationDetails         -> GET /shipping/marketplace/{id}/get_shipping_locations
 *   ExcludeShippingLocationDetails  -> GET /shipping/marketplace/{id}/get_exclude_shipping_locations
 *   DispatchTimeMaxDetails          -> GET /shipping/marketplace/{id}/get_handling_times
 *   ListingStartPriceDetails        -> GET /marketplace/{id}/get_minimum_listing_price_policies
 *   ReturnPolicyDetails             -> GET /marketplace/{id}/get_return_policies (per leaf category)
 *   PaymentOptionDetails            -> GET /marketplace/{id}/get_category_policies (per leaf category)
 *   CountryDetails, ShippingPackageDetails, ProductDetails -> no replacement (stored data is kept)
 *
 * All of these take the basic https://api.ebay.com/oauth/api_scope, which every user token
 * WP-Lister has ever minted carries - no reconnect is needed for them.
 *
 * The one rule that matters more than any mapping (lesson from GetCategories, HTTP 410
 * since 2026-08-04, #74289): a failed or empty answer NEVER replaces stored data. The
 * callers in EbayShippingModel / EbayPaymentModel only write when this class (or the
 * Trading fallback) hands them a non-empty result; otherwise they keep what is stored,
 * record the failure here and an admin notice tells the user.
 */
class EbaySiteDetailsModel {

	const TRADING_DECOMMISSION = '2027-06-30';
	const FAILURES_OPTION      = 'wple_site_details_refresh_failures';

	/** @var array errors for the running AJAX task, shown by JobRunner.js as warnings */
	public static $task_errors = array();

	public $last_error = '';
	public $last_code  = 0;

	protected $account;
	protected $site_id;
	protected $marketplace_id;
	protected $shipping_marketplace_id;
	protected $api_base;

	public function __construct( $account_id, $site_id ) {
		$this->site_id = (int) $site_id;

		if ( $account_id && class_exists( 'WPLE_eBayAccount' ) ) {
			WPLE_eBayAccount::maybeMintToken( $account_id );
			$this->account = WPLE_eBayAccount::getAccount( $account_id );
		}

		$site = class_exists( 'WPLE_eBaySite' ) ? WPLE_eBaySite::getSite( $this->site_id ) : null;
		$this->marketplace_id = $site && ! empty( $site->code ) ? $site->code : '';

		// eBay Motors uses the shipping services of ebay.com - same rule as the Trading path
		$this->shipping_marketplace_id = ( 100 === $this->site_id || 'EBAY_MOTORS_US' === $this->marketplace_id ) ? 'EBAY_US' : $this->marketplace_id;

		$sandbox        = $this->account && ! empty( $this->account->sandbox_mode );
		$this->api_base = $sandbox ? 'https://api.sandbox.ebay.com/sell/metadata/v1' : 'https://api.ebay.com/sell/metadata/v1';
	}

	/* ------------------------------------------------------------------ */
	/* Which source                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * REST needs an OAuth user token and a marketplace id. Legacy Auth'n'Auth accounts have
	 * no OAuth token and can only use GeteBayDetails until it is switched off.
	 */
	public function restAvailable() {
		$ok = $this->account && ! empty( $this->account->oauth_token ) && '' !== $this->marketplace_id;
		return (bool) apply_filters( 'wple_site_details_use_rest', $ok, $this->site_id );
	}

	/**
	 * GeteBayDetails is only tried while eBay still serves it. After the decommission date
	 * the call is skipped - the answer would be HTTP 410 anyway.
	 */
	public static function tradingAvailable( $today = null ) {
		$today = $today ? $today : gmdate( 'Y-m-d' );
		return (bool) apply_filters( 'wple_site_details_use_trading', $today <= self::TRADING_DECOMMISSION );
	}

	/* ------------------------------------------------------------------ */
	/* HTTP                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Seam for the stub test.
	 * @return array( int $code, string $body )
	 */
	protected function httpGet( $url ) {
		$response = wp_remote_get( $url, array(
			'timeout' => apply_filters( 'wple_site_details_api_timeout', 60 ),
			'headers' => array(
				'Authorization'   => 'Bearer ' . $this->account->oauth_token,
				'Accept'          => 'application/json',
				'Accept-Encoding' => 'gzip',
			),
		) );
		if ( is_wp_error( $response ) ) {
			return array( 0, $response->get_error_message() );
		}
		return array( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * GET a Metadata path and return the list under $key - or null for ANY failure
	 * (no token, network, non-200, not JSON, key missing, empty list).
	 */
	protected function getList( $path, $key ) {
		$this->last_error = '';
		$this->last_code  = 0;

		if ( ! $this->restAvailable() ) {
			$this->last_error = 'no OAuth token for this account';
			return null;
		}

		$url = $this->api_base . $path;
		list( $code, $body ) = $this->httpGet( $url );
		$this->last_code = $code;

		$data = ( 200 === $code ) ? json_decode( $body, true ) : null;
		$list = ( is_array( $data ) && isset( $data[ $key ] ) && is_array( $data[ $key ] ) ) ? $data[ $key ] : null;

		if ( empty( $list ) ) {
			$this->last_error = 200 === $code
				? 'eBay returned no ' . $key
				: 'HTTP ' . ( $code ? $code : 'error' ) . ( $code ? '' : ': ' . substr( $body, 0, 200 ) );
			if ( 200 !== $code && $code ) {
				$err = json_decode( $body, true );
				if ( isset( $err['errors'][0]['message'] ) ) $this->last_error .= ' - ' . $err['errors'][0]['message'];
			}
			$list = null;
		}

		$this->log( basename( strtok( $path, '?' ) ), $url, $list ? count( $list ) . ' ' . $key : $this->last_error, $list ? 'Success' : 'Failure' );
		return $list;
	}

	protected function log( $callname, $url, $response, $success ) {
		if ( function_exists( 'WPLE' ) && isset( WPLE()->logger ) ) {
			WPLE()->logger->info( "site details REST $callname: $response" );
		}
		if ( get_option( 'wplister_log_to_db' ) == '1' && class_exists( 'WPL_EbatNs_Logger' ) ) {
			$dblogger = new WPL_EbatNs_Logger( false, 'db', $this->account ? $this->account->id : 0, $this->site_id );
			$dblogger->updateLog( array(
				'callname'    => $callname,
				'request_url' => $url,
				'request'     => '',
				'response'    => $response,
				'success'     => $success,
			) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Detail types - each returns the legacy shape, or null               */
	/* ------------------------------------------------------------------ */

	/**
	 * Rows for the ebay_shipping table (without site_id), valid for the selling flow only,
	 * one per service name. ShippingServiceID / DimensionsRequired / WeightRequired no longer
	 * exist in REST; they are carried over from the stored row of the same service.
	 *
	 * @param array $stored  service_name => stored row (ARRAY_A)
	 */
	public function getShippingServices( $stored = array() ) {
		$list = $this->getList( '/shipping/marketplace/' . rawurlencode( $this->shipping_marketplace_id ) . '/get_shipping_services', 'shippingServices' );
		if ( null === $list ) return null;

		$rows = array();
		foreach ( $list as $s ) {
			if ( empty( $s['shippingService'] ) ) continue;
			if ( isset( $s['validForSellingFlow'] ) && ! $s['validForSellingFlow'] ) continue;
			$name = (string) $s['shippingService'];
			if ( isset( $rows[ $name ] ) ) continue; // eBay lists one entry per package variant

			$old   = isset( $stored[ $name ] ) ? $stored[ $name ] : array();
			$types = isset( $s['shippingCostTypes'] ) ? array_map( 'strtoupper', (array) $s['shippingCostTypes'] ) : array();

			$row = array(
				'service_id'          => isset( $old['service_id'] ) ? $old['service_id'] : null,
				'carrier'             => isset( $s['shippingCarrier'] ) ? (string) $s['shippingCarrier'] : '',
				'service_name'        => $name,
				'service_description' => isset( $s['description'] ) ? (string) $s['description'] : $name,
				'international'       => ! empty( $s['internationalService'] ) ? 1 : 0,
				'version'             => isset( $old['version'] ) ? $old['version'] : 0,
				'ShippingCategory'    => isset( $s['shippingCategory'] ) ? (string) $s['shippingCategory'] : '',
				'DimensionsRequired'  => ! empty( $old['DimensionsRequired'] ) ? 1 : 0,
				'WeightRequired'      => ! empty( $old['WeightRequired'] ) ? 1 : 0,
			);
			if ( in_array( 'FLAT', $types, true ) || in_array( 'FLAT_RATE', $types, true ) ) $row['isFlat'] = 1;
			if ( in_array( 'CALCULATED', $types, true ) ) $row['isCalculated'] = 1;
			$rows[ $name ] = $row;
		}
		return $rows ? array_values( $rows ) : null;
	}

	/** @return array ShippingLocation => Description, or null */
	public function getShippingLocations() {
		$list = $this->getList( '/shipping/marketplace/' . rawurlencode( $this->shipping_marketplace_id ) . '/get_shipping_locations', 'shippingLocations' );
		return $this->pairs( $list, 'shippingLocation', 'description' );
	}

	/** @return array Location => Description, or null */
	public function getExcludeShippingLocations() {
		$list = $this->getList( '/shipping/marketplace/' . rawurlencode( $this->shipping_marketplace_id ) . '/get_exclude_shipping_locations', 'excludeShippingLocations' );
		return $this->pairs( $list, 'location', 'description' );
	}

	/** @return array DispatchTimeMax (int) => Description, or null */
	public function getHandlingTimes() {
		$list = $this->getList( '/shipping/marketplace/' . rawurlencode( $this->shipping_marketplace_id ) . '/get_handling_times', 'handlingTimes' );
		if ( null === $list ) return null;
		$out = array();
		foreach ( $list as $h ) {
			if ( ! isset( $h['maxHandlingTime'] ) || ! is_numeric( $h['maxHandlingTime'] ) ) continue;
			$out[ (int) $h['maxHandlingTime'] ] = isset( $h['description'] ) ? (string) $h['description'] : $h['maxHandlingTime'] . ' Days';
		}
		return $out ? $out : null;
	}

	/** @return array legacy ListingType => start price, or null */
	public function getMinimumStartPrices() {
		$list = $this->getList( '/marketplace/' . rawurlencode( $this->marketplace_id ) . '/get_minimum_listing_price_policies', 'minimumListingPricePolicies' );
		if ( null === $list ) return null;
		$map = array( 'AUCTION' => 'Chinese', 'FIXED_PRICE_ITEM' => 'FixedPriceItem' );
		$out = array();
		foreach ( $list as $p ) {
			if ( empty( $p['listingType'] ) || ! isset( $p['startPrice']['value'] ) ) continue;
			$type = isset( $map[ $p['listingType'] ] ) ? $map[ $p['listingType'] ] : $p['listingType'];
			$out[ $type ] = (string) $p['startPrice']['value'];
		}
		return $out ? $out : null;
	}

	/**
	 * Union of the return periods and cost payers over a few stored leaf categories.
	 * REST has no site-wide list and no descriptions; stored descriptions (localized by
	 * GeteBayDetails) are reused for known keys.
	 *
	 * @return array( 'ReturnsWithin' => [Days_30 => '30 Days'], 'ShippingCostPaidBy' => [Buyer => 'Buyer'] ) or null
	 */
	public function getReturnPolicyOptions( $stored_within = array(), $stored_paid_by = array() ) {
		$filter = $this->leafCategoryFilter();
		if ( '' === $filter ) {
			$this->last_error = 'no stored leaf categories for this site - run Update categories first';
			return null;
		}
		$list = $this->getList( '/marketplace/' . rawurlencode( $this->marketplace_id ) . '/get_return_policies' . $filter, 'returnPolicies' );
		if ( null === $list ) return null;

		$within = array();
		$paid   = array();
		foreach ( $list as $policy ) {
			foreach ( array( 'domestic', 'international' ) as $scope ) {
				if ( empty( $policy[ $scope ] ) ) continue;
				foreach ( (array) ( isset( $policy[ $scope ]['returnPeriods'] ) ? $policy[ $scope ]['returnPeriods'] : array() ) as $p ) {
					if ( ! isset( $p['value'] ) ) continue;
					$unit = isset( $p['unit'] ) ? strtoupper( $p['unit'] ) : 'DAY';
					$key  = ( 'MONTH' === $unit ? 'Months_' : 'Days_' ) . (int) $p['value'];
					$within[ $key ] = isset( $stored_within[ $key ] ) ? $stored_within[ $key ] : (int) $p['value'] . ( 'MONTH' === $unit ? ' Months' : ' Days' );
				}
				foreach ( (array) ( isset( $policy[ $scope ]['returnShippingCostPayers'] ) ? $policy[ $scope ]['returnShippingCostPayers'] : array() ) as $payer ) {
					$key = ucfirst( strtolower( (string) $payer ) ); // BUYER -> Buyer
					$paid[ $key ] = isset( $stored_paid_by[ $key ] ) ? $stored_paid_by[ $key ] : $key;
				}
			}
		}
		if ( empty( $within ) && empty( $paid ) ) {
			$this->last_error = 'eBay returned no return periods';
			return null;
		}
		uksort( $within, array( __CLASS__, 'compareReturnPeriod' ) );
		return array( 'ReturnsWithin' => $within, 'ShippingCostPaidBy' => $paid );
	}

	public static function compareReturnPeriod( $a, $b ) {
		$days = function ( $k ) { list( $u, $n ) = array_pad( explode( '_', $k ), 2, 0 ); return (int) $n * ( 'Months' === $u ? 30 : 1 ); };
		return $days( $a ) - $days( $b );
	}

	/**
	 * Payment methods (legacy PaymentOption names) offered in a few stored leaf categories.
	 * @return string[] or null
	 */
	public function getPaymentMethods() {
		$filter = $this->leafCategoryFilter();
		if ( '' === $filter ) {
			$this->last_error = 'no stored leaf categories for this site - run Update categories first';
			return null;
		}
		$list = $this->getList( '/marketplace/' . rawurlencode( $this->marketplace_id ) . '/get_category_policies' . $filter, 'categoryPolicies' );
		if ( null === $list ) return null;

		$out = array();
		foreach ( $list as $policy ) {
			foreach ( (array) ( isset( $policy['paymentMethods'] ) ? $policy['paymentMethods'] : array() ) as $method ) {
				$name = self::legacyPaymentName( $method );
				$out[ $name ] = $name;
			}
		}
		if ( empty( $out ) ) {
			$this->last_error = 'eBay returned no payment methods';
			return null;
		}
		return array_values( $out );
	}

	/** REST PaymentMethodTypeEnum -> Trading BuyerPaymentMethodCodeType */
	public static function legacyPaymentName( $method ) {
		$map = array(
			'CASH_ON_PICKUP'          => 'CashOnPickup',
			'CASH_ON_DELIVERY'        => 'COD',
			'COD'                     => 'COD',
			'PAYMENT_SEE_DESCRIPTION' => 'PaymentSeeDescription',
			'PAYPAL'                  => 'PayPal',
			'CREDIT_CARD'             => 'CCAccepted',
			'CASHIER_CHECK'           => 'CashierCheck',
			'MONEY_ORDER'             => 'MOCC',
			'PERSONAL_CHECK'          => 'PersonalCheck',
			'ESCROW'                  => 'Escrow',
			'LOAN_CHECK'              => 'LoanCheck',
			'CASH_IN_PERSON'          => 'CashInPerson',
		);
		$method = strtoupper( (string) $method );
		if ( isset( $map[ $method ] ) ) return $map[ $method ];
		return str_replace( ' ', '', ucwords( strtolower( str_replace( '_', ' ', $method ) ) ) );
	}

	/** filter=categoryIds:{a|b|c} for up to 5 stored leaf categories of this site, or '' */
	protected function leafCategoryFilter() {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT cat_id FROM {$wpdb->prefix}ebay_categories WHERE site_id = %d AND leaf = 1 ORDER BY cat_id LIMIT 5",
			$this->site_id
		) );
		$ids = array_filter( array_map( 'intval', (array) $ids ) );
		if ( empty( $ids ) ) return '';
		return '?filter=' . rawurlencode( 'categoryIds:{' . implode( '|', $ids ) . '}' );
	}

	protected function pairs( $list, $key, $label ) {
		if ( null === $list ) return null;
		$out = array();
		foreach ( $list as $item ) {
			if ( ! isset( $item[ $key ] ) || '' === (string) $item[ $key ] ) continue;
			$out[ (string) $item[ $key ] ] = isset( $item[ $label ] ) ? (string) $item[ $label ] : (string) $item[ $key ];
		}
		return $out ? $out : null;
	}

	/* ------------------------------------------------------------------ */
	/* Static values for details without a replacement                      */
	/* ------------------------------------------------------------------ */

	/** eBay "Product Identifier Text" per marketplace - only used when nothing is stored */
	public static function defaultDoesNotApplyText( $marketplace_id ) {
		$map = array(
			'EBAY_DE' => 'Nicht zutreffend', 'EBAY_AT' => 'Nicht zutreffend', 'EBAY_CH' => 'Nicht zutreffend',
			'EBAY_FR' => 'Non applicable',  'EBAY_BE' => 'Non applicable',  'EBAY_CA' => 'Does not apply',
			'EBAY_IT' => 'Non applicabile', 'EBAY_ES' => 'No aplicable',    'EBAY_NL' => 'Niet van toepassing',
			'EBAY_PL' => 'Nie dotyczy',
		);
		return isset( $map[ $marketplace_id ] ) ? $map[ $marketplace_id ] : 'Does not apply';
	}

	public function getMarketplaceId() {
		return $this->marketplace_id;
	}

	/* ------------------------------------------------------------------ */
	/* Failure bookkeeping + admin notice                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Remember that a detail could not be refreshed (stored data was kept), and hand the
	 * message to the running AJAX task so the progress window shows it as a warning.
	 */
	public static function recordFailure( $site_id, $detail, $reason ) {
		$failures = get_option( self::FAILURES_OPTION, array() );
		if ( ! is_array( $failures ) ) $failures = array();
		$failures[ (int) $site_id ][ $detail ] = array( 'reason' => substr( (string) $reason, 0, 300 ), 'time' => time() );
		update_option( self::FAILURES_OPTION, $failures, false );

		$msg = sprintf(
			'eBay did not return %1$s for this site (%2$s). Your existing %1$s have been kept unchanged.',
			self::detailLabel( $detail ),
			esc_html( (string) $reason )
		);
		if ( function_exists( 'WPLE' ) && isset( WPLE()->logger ) ) WPLE()->logger->error( "site details refresh: $detail for site $site_id failed ($reason) - stored data kept" );

		$err               = new stdClass();
		$err->SeverityCode = 'Warning';
		$err->ErrorCode    = 'site_details';
		$err->ShortMessage = $msg;
		$err->LongMessage  = $msg;
		$err->HtmlMessage  = '<b>' . esc_html__( 'Warning', 'wp-lister-for-ebay' ) . ':</b> ' . $msg . '<br>';
		self::$task_errors[] = $err;
	}

	public static function clearFailure( $site_id, $detail ) {
		$failures = get_option( self::FAILURES_OPTION, array() );
		if ( ! is_array( $failures ) || ! isset( $failures[ (int) $site_id ][ $detail ] ) ) return;
		unset( $failures[ (int) $site_id ][ $detail ] );
		if ( empty( $failures[ (int) $site_id ] ) ) unset( $failures[ (int) $site_id ] );
		update_option( self::FAILURES_OPTION, $failures, false );
	}

	/** errors collected for the AJAX task that is running now, then reset */
	public static function takeTaskErrors() {
		$e = self::$task_errors;
		self::$task_errors = array();
		return $e;
	}

	public static function detailLabel( $detail ) {
		$labels = array(
			'ShippingServiceDetails'         => 'shipping services',
			'ShippingLocationDetails'        => 'shipping locations',
			'ExcludeShippingLocationDetails' => 'excluded shipping locations',
			'CountryDetails'                 => 'country details',
			'DispatchTimeMaxDetails'         => 'handling times',
			'ShippingPackageDetails'         => 'shipping packages',
			'ProductDetails'                 => '"Does not apply" text',
			'PaymentOptionDetails'           => 'payment options',
			'ListingStartPriceDetails'       => 'minimum start prices',
			'ReturnPolicyDetails'            => 'return policy options',
		);
		return isset( $labels[ $detail ] ) ? $labels[ $detail ] : $detail;
	}

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'showFailureNotice' ) );
	}

	public static function noticeHtml( $failures, $site_titles = array() ) {
		if ( empty( $failures ) || ! is_array( $failures ) ) return '';
		$items = '';
		foreach ( $failures as $site_id => $details ) {
			$names = array();
			foreach ( (array) $details as $detail => $info ) $names[] = self::detailLabel( $detail );
			if ( ! $names ) continue;
			$site   = isset( $site_titles[ $site_id ] ) ? $site_titles[ $site_id ] : 'site ' . (int) $site_id;
			$items .= '<li>' . esc_html( $site . ': ' . implode( ', ', $names ) ) . '</li>';
		}
		if ( '' === $items ) return '';
		return '<div class="notice notice-warning wple-site-details-notice"><p><b>'
			. esc_html__( 'WP-Lister for eBay: some eBay site details could not be refreshed.', 'wp-lister-for-ebay' ) . '</b> '
			. esc_html__( 'Your existing data has been kept and listing continues to work with it. Please try "Refresh details" again later; if this persists, contact support.', 'wp-lister-for-ebay' )
			. '</p><ul style="list-style:disc;margin-left:2em">' . $items . '</ul></div>';
	}

	public static function showFailureNotice() {
		if ( ! current_user_can( 'manage_ebay_options' ) ) return;
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 0 !== strpos( $page, 'wplister' ) ) return;
		$failures = get_option( self::FAILURES_OPTION, array() );
		if ( empty( $failures ) ) return;
		$titles = array();
		foreach ( array_keys( (array) $failures ) as $sid ) {
			$titles[ $sid ] = class_exists( 'WPLE_eBaySite' ) ? WPLE_eBaySite::getSiteTitle( $sid ) : '';
		}
		echo self::noticeHtml( $failures, array_filter( $titles ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in noticeHtml()
	}

} // class EbaySiteDetailsModel
