<?php
/**
 * EbayShippingModel class
 *
 * responsible for managing shipping methods and talking to ebay
 * 
 */

// list of used EbatNs classes:

// require_once 'EbatNs_ServiceProxy.php';

// require_once 'GeteBayDetailsRequestType.php';  (fallback only - see EbaySiteDetailsModel)
// require_once 'ShippingServiceDetailsType.php';	
// require_once 'ShippingLocationDetailsType.php';	
// require_once 'CountryDetailsType.php';	
// require_once 'EbatNs_Logger.php';

class EbayShippingModel extends WPL_Model {
	const table = 'ebay_shipping';

	var $_session;
	var $_cs;
	var $site_id;

	public $handle_error_code;

	public function __construct() {
		parent::__construct();
		
		global $wpdb;
		$this->tablename = $wpdb->prefix . self::table;
	}
	

	/*
	 * Site details ("Refresh details").
	 *
	 * GeteBayDetails is deprecated and decommissioned by eBay on 2027-06-30. Every download
	 * below asks the Sell Metadata API first (EbaySiteDetailsModel), falls back to
	 * GeteBayDetails while eBay still serves it, and - the rule that matters - writes
	 * NOTHING when neither produced data. The old code deleted the shipping table before the
	 * call and serialized an undefined array on failure, so an error or a 410 emptied the
	 * customer's data (same pattern as GetCategories in August 2026, #74289).
	 */

	protected function siteDetails( $session, $site_id ) {
		return new EbaySiteDetailsModel( $session->wple_account_id, $site_id );
	}

	protected function detailsFailed( $site_id, $detail, $rest, $trading_error = '' ) {
		$why = array_filter( array( $rest->last_error ? 'Metadata API: ' . $rest->last_error : '', $trading_error ) );
		EbaySiteDetailsModel::recordFailure( $site_id, $detail, implode( '; ', $why ) );
		return false;
	}

	function downloadShippingDetails( $session, $site_id )
	{
		global $wpdb;

		$stored = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->tablename} WHERE site_id = %s", $site_id ), ARRAY_A ) as $row ) {
			$stored[ $row['service_name'] ] = $row;
		}

		$rest = $this->siteDetails( $session, $site_id );
		$rows = $rest->getShippingServices( $stored );

		if ( empty( $rows ) ) {
			// eBay motors (100) uses shipping services from ebay.com (1)
			if ( $session->getSiteId() == 100 ) {
				$session->setSiteId( 1 );
			}
			$this->_shipping_rows = array();
			$res = $this->fetchEbayDetailsFromTrading( $session, 'ShippingServiceDetails', 'ShippingServiceDetailsType', array( $this, 'storeShippingDetail' ) );
			$rows = $res ? $this->_shipping_rows : array();
		}

		if ( empty( $rows ) ) {
			return $this->detailsFailed( $site_id, 'ShippingServiceDetails', $rest, $this->trading_details_error );
		}

		// only now - with the new list in hand - replace the stored services
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$this->tablename} WHERE site_id = %s ", $site_id ) );
		foreach ( $rows as $data ) {
			$data['site_id'] = $site_id;
			$wpdb->insert( $this->tablename, $data );
		}
		WPLE()->logger->info( 'stored ' . count( $rows ) . ' shipping services for site ' . $site_id );

		EbaySiteDetailsModel::clearFailure( $site_id, 'ShippingServiceDetails' );
		return true;
	}

	public $_shipping_rows = array();

	// GeteBayDetails handler - collects the rows, downloadShippingDetails() writes them
	function storeShippingDetail( $type, $Detail )
	{
		//#type $Detail ShippingServiceDetailsType
		$data = array();
		$data['service_id'] = $Detail->ShippingServiceID;

		#$data['carrier'] = $Detail->ShippingCarrier[0];
		if ( is_array( $Detail->ShippingCarrier ) )
			$data['carrier'] = $Detail->ShippingCarrier[0];
		else
			$data['carrier'] = '';
		
		$data['service_name']        = $Detail->ShippingService;
		$data['service_description'] = $Detail->Description;
		$data['international']       = $Detail->InternationalService ? 1 : 0;
		$data['version']             = $Detail->DetailVersion;	

		$data['ShippingCategory']    = $Detail->ShippingCategory;
		$data['DimensionsRequired']  = $Detail->DimensionsRequired ? 1 : 0;
		$data['WeightRequired']      = $Detail->WeightRequired ? 1 : 0;

		// ShippingServices can have multiple ServiceTypes
		foreach ( (array) $Detail->ServiceType as $ServiceType) {
			if ( $ServiceType == 'Flat') 		$data['isFlat'] = 1;
			if ( $ServiceType == 'Calculated') 	$data['isCalculated'] = 1;
		}
		
		// only keep valid shipping services
		if ( $Detail->ValidForSellingFlow == 1) {
			$this->_shipping_rows[] = $data;
		}
					
		return true;
	}

	function downloadShippingLocations($session, $site_id )
	{
		$rest      = $this->siteDetails( $session, $site_id );
		$locations = $rest->getShippingLocations();

		if ( empty( $locations ) && ( $res = $this->fetchEbayDetailsFromTrading( $session, 'ShippingLocationDetails' ) ) ) {
			$locations = array();
			foreach ( (array) $res->ShippingLocationDetails as $Location ) {
				if ( ! is_object( $Location ) ) continue;
				$locations[ $Location->ShippingLocation ] = $Location->Description;
			}
		}

		if ( empty( $locations ) ) {
			return $this->detailsFailed( $site_id, 'ShippingLocationDetails', $rest, $this->trading_details_error );
		}

		// update site property
		$Site = new WPLE_eBaySite( $site_id );
		$Site->ShippingLocationDetails = serialize( $locations );
		$Site->update();

		// update legacy option
		update_option( 'wplister_ShippingLocationDetails', serialize($locations) );

		EbaySiteDetailsModel::clearFailure( $site_id, 'ShippingLocationDetails' );
		return true;
	}

	function downloadExcludeShippingLocations($session, $site_id )
	{
		$rest      = $this->siteDetails( $session, $site_id );
		$locations = $rest->getExcludeShippingLocations();

		if ( empty( $locations ) && ( $res = $this->fetchEbayDetailsFromTrading( $session, 'ExcludeShippingLocationDetails' ) ) ) {
			$locations = array();
			foreach ( (array) $res->ExcludeShippingLocationDetails as $Location ) {
				if ( ! is_object( $Location ) ) continue;
				$locations[ $Location->Location ] = $Location->Description;
			}
		}

		if ( empty( $locations ) ) {
			return $this->detailsFailed( $site_id, 'ExcludeShippingLocationDetails', $rest, $this->trading_details_error );
		}

		// update site property
		$Site = new WPLE_eBaySite( $site_id );
		$Site->ExcludeShippingLocationDetails = serialize( $locations );
		$Site->update();

		// update legacy option
		update_option( 'wplister_ExcludeShippingLocationDetails', serialize($locations), false );

		EbaySiteDetailsModel::clearFailure( $site_id, 'ExcludeShippingLocationDetails' );
		return true;
	}

	// CountryDetails has no Metadata replacement (eBay: use ISO 3166 codes). GeteBayDetails is
	// used while it exists; after that the stored list is kept, and an empty one is seeded
	// from WooCommerce's ISO 3166 country list.
	function downloadCountryDetails($session, $site_id )
	{
		$countries = array();
		if ( $res = $this->fetchEbayDetailsFromTrading( $session, 'CountryDetails' ) ) {
			foreach ( (array) $res->CountryDetails as $Country ) {
				if ( ! is_object( $Country ) ) continue;
				$countries[ $Country->Country ] = $Country->Description;
			}
		}

		$Site = new WPLE_eBaySite( $site_id );

		if ( empty( $countries ) ) {
			$stored = maybe_unserialize( $Site->CountryDetails );
			if ( ! empty( $stored ) ) {
				// nothing to replace it with - keep it; only an actual eBay error is worth a notice
				if ( EbaySiteDetailsModel::tradingAvailable() ) {
					EbaySiteDetailsModel::recordFailure( $site_id, 'CountryDetails', $this->trading_details_error ? $this->trading_details_error : 'eBay returned no countries' );
				} else {
					EbaySiteDetailsModel::clearFailure( $site_id, 'CountryDetails' );
				}
				return false;
			}
			if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) ) {
				$countries = WC()->countries->get_countries();
			}
			if ( empty( $countries ) ) {
				EbaySiteDetailsModel::recordFailure( $site_id, 'CountryDetails', $this->trading_details_error );
				return false;
			}
		}

		// update site property
		$Site->CountryDetails = serialize( $countries );
		$Site->update();

		// update legacy option
		update_option( 'wplister_CountryDetails', serialize($countries), false );

		EbaySiteDetailsModel::clearFailure( $site_id, 'CountryDetails' );
		return true;
	}





	function downloadDispatchTimes( $session, $site_id )
	{
		WPLE()->logger->info( "downloadDispatchTimes()" );

		$rest           = $this->siteDetails( $session, $site_id );
		$dispatch_times = $rest->getHandlingTimes();

		if ( empty( $dispatch_times ) && ( $res = $this->fetchEbayDetailsFromTrading( $session, 'DispatchTimeMaxDetails' ) ) ) {
			$dispatch_times = array();
			foreach ( (array) $res->DispatchTimeMaxDetails as $Detail ) {
				if ( ! is_object( $Detail ) ) continue;
				$dispatch_times[ $Detail->DispatchTimeMax ] = $Detail->Description;
			}
		}

		if ( empty( $dispatch_times ) ) {
			return $this->detailsFailed( $site_id, 'DispatchTimeMaxDetails', $rest, $this->trading_details_error );
		}

		// update site property
		$Site = new WPLE_eBaySite( $site_id );
		$Site->DispatchTimeMaxDetails = serialize( $dispatch_times );
		$Site->update();

		// update legacy option
		update_option('wplister_DispatchTimeMaxDetails', $dispatch_times );

		EbaySiteDetailsModel::clearFailure( $site_id, 'DispatchTimeMaxDetails' );
		return true;
	}
	
	function downloadShippingPackages( $session, $site_id )
	{
		WPLE()->logger->info( "downloadShippingPackages()" );

		// No Metadata replacement (package limits moved into getShippingServices). Use
		// GeteBayDetails while it exists; afterwards the stored packages are kept as they are.
		$res = $this->fetchEbayDetailsFromTrading( $session, 'ShippingPackageDetails' );

		// save array of allowed shipping packages
		$shipping_packages = array();
		if ( $res && $res->ShippingPackageDetails ) { // EbatNs: __get, empty() would always be true
			foreach ( (array) $res->ShippingPackageDetails as $Detail ) {
				if ( ! is_object( $Detail ) || '' === (string) $Detail->PackageID ) continue;
				$package = new stdClass();
				$package->ShippingPackage     = $Detail->ShippingPackage;
				$package->Description         = $Detail->Description;
				$package->PackageID           = $Detail->PackageID;
				$package->DefaultValue        = $Detail->DefaultValue;
				$package->DimensionsSupported = $Detail->DimensionsSupported;
				$shipping_packages[ $Detail->PackageID ] = $package;
			}
		}

		if ( ! empty( $shipping_packages ) ) {

			// update site property
			$Site = new WPLE_eBaySite( $site_id );
			$Site->ShippingPackageDetails = serialize( $shipping_packages );
			$Site->update();

			// update legacy option
			update_option('wplister_ShippingPackageDetails', $shipping_packages);

			EbaySiteDetailsModel::clearFailure( $site_id, 'ShippingPackageDetails' );
			return true;

		} // call successful

		// stored packages stay. Only a failed call is worth a notice: some sites (EBAY_DE,
		// measured 2026-12-08) answer Success without any package, and after the sunset there
		// is nothing left to call.
		if ( EbaySiteDetailsModel::tradingAvailable() && $this->trading_details_error ) {
			EbaySiteDetailsModel::recordFailure( $site_id, 'ShippingPackageDetails', $this->trading_details_error );
		} else {
			EbaySiteDetailsModel::clearFailure( $site_id, 'ShippingPackageDetails' );
		}
		return false;
	}
	
	
	
	/**
	 * Shipping discount profiles (combined shipping rules) of the account.
	 *
	 * GetShippingDiscountProfiles is decommissioned on 2027-01-19. Trading is asked while it
	 * lives, then the Sell Account API v2 (EbayCombinedShippingModel). The rules that matter:
	 *  - a failed, missing or empty answer NEVER replaces stored profiles (option and account),
	 *  - a failure is remembered for ONE admin notice, not shown per request,
	 *  - nothing here may throw: "update account details" / "Refresh details" carry on.
	 *
	 * @return array|false  the profiles that were stored, or false (stored data unchanged)
	 */
	function downloadShippingDiscountProfiles( $session )
	{
		WPLE()->logger->info( "downloadShippingDiscountProfiles()" );

		$account_id = is_object( $session ) && isset( $session->wple_account_id ) ? (int) $session->wple_account_id : 0;
		$site_id    = is_object( $session ) && method_exists( $session, 'getSiteId' ) ? (int) $session->getSiteId() : 0;
		$errors     = array();
		$profiles   = null;
		$scope      = false;

		if ( EbayCombinedShippingModel::tradingAvailable() ) {
			try {
				$profiles = $this->fetchShippingDiscountProfilesFromTrading( $session );
			} catch ( Exception $e ) {
				$profiles = null; $this->shipping_discount_error = 'exception: ' . $e->getMessage();
			} catch ( Error $e ) {
				$profiles = null; $this->shipping_discount_error = 'error: ' . $e->getMessage();
			}
			if ( null === $profiles ) $errors[] = 'GetShippingDiscountProfiles: ' . $this->shipping_discount_error;
		}

		if ( null === $profiles ) {
			try {
				$rest     = $this->combinedShippingRules( $account_id, $site_id );
				$profiles = $rest->getDiscountProfiles();
				$scope    = $rest->scope_missing;
				if ( null === $profiles ) $errors[] = 'Account API: ' . $rest->last_error;
			} catch ( Exception $e ) {
				$profiles = null; $errors[] = 'Account API exception: ' . $e->getMessage();
			} catch ( Error $e ) {
				$profiles = null; $errors[] = 'Account API error: ' . $e->getMessage();
			}
		}

		if ( null === $profiles ) {
			EbayCombinedShippingModel::recordDiscountFailure( $account_id, implode( '; ', $errors ), $scope );
			return false;
		}

		EbayCombinedShippingModel::clearDiscountFailure( $account_id );

		// a valid answer without any profile: keep what is stored (GetCategories lesson, #74289)
		if ( empty( $profiles ) ) {
			WPLE()->logger->info( "downloadShippingDiscountProfiles(): eBay returned no profiles - stored profiles kept" );
			return false;
		}

		update_option( 'wplister_ShippingDiscountProfiles', $profiles );
		return $profiles;
	}

	/** seam for the stub test */
	protected function combinedShippingRules( $account_id, $site_id ) {
		return new EbayCombinedShippingModel( $account_id, $site_id );
	}

	/** @var string why the last Trading call produced nothing */
	public $shipping_discount_error = '';

	/**
	 * GetShippingDiscountProfiles without handleResponse(): its errors (e.g. the decommission
	 * answer) must not reach the user once per request; the caller records one notice instead.
	 *
	 * @return array|null  legacy-shaped profiles (possibly empty), or null on any failure
	 */
	protected function fetchShippingDiscountProfilesFromTrading( $session )
	{
		$this->shipping_discount_error = '';
		$this->initServiceProxy( $session );

		$req = new GetShippingDiscountProfilesRequestType();
		$res = $this->_cs->GetShippingDiscountProfiles( $req );

		$errors = array();
		if ( is_object( $res ) && method_exists( $res, 'getErrors' ) && $res->getErrors() ) {
			foreach ( (array) $res->getErrors() as $error ) {
				if ( is_object( $error ) && method_exists( $error, 'getErrorCode' ) ) $errors[] = '#' . $error->getErrorCode() . ' ' . $error->getShortMessage();
			}
		}
		if ( ! is_object( $res ) || ! method_exists( $res, 'getAck' ) ) {
			$this->shipping_discount_error = $errors ? implode( ', ', $errors ) : 'eBay response is invalid';
			return null;
		}
		$ack = (string) $res->getAck();
		if ( 'Success' !== $ack && 'Warning' !== $ack ) {
			$this->shipping_discount_error = 'Ack=' . ( '' !== $ack ? $ack : 'none' ) . ( $errors ? ' ' . implode( ', ', $errors ) : '' );
			return null;
		}

		$profiles = array();
		foreach ( array( 'FlatShippingDiscount', 'CalculatedShippingDiscount' ) as $type ) {
			$group = $res->$type; // EbatNs: __get
			if ( ! is_object( $group ) ) continue;
			$list = $group->DiscountProfile;
			if ( is_object( $list ) ) $list = array( $list );
			if ( ! is_array( $list ) ) continue;
			foreach ( $list as $Detail ) {
				if ( ! is_object( $Detail ) || '' === (string) $Detail->DiscountProfileID ) continue;
				$profile = new stdClass();
				$profile->DiscountProfileID        = $Detail->DiscountProfileID;
				$profile->DiscountProfileName      = $Detail->DiscountProfileName != '' ? $Detail->DiscountProfileName : 'default';
				$profile->EachAdditionalAmount     = is_object( $Detail->EachAdditionalAmount ) ? $Detail->EachAdditionalAmount->value : null;
				$profile->EachAdditionalAmountOff  = is_object( $Detail->EachAdditionalAmountOff ) ? $Detail->EachAdditionalAmountOff->value : null;
				$profile->EachAdditionalPercentOff = is_object( $Detail->EachAdditionalPercentOff ) ? $Detail->EachAdditionalPercentOff->value : $Detail->EachAdditionalPercentOff;
				$profiles[ $type ][ $Detail->DiscountProfileID ] = $profile;
			}
		}
		return $profiles;
	}

	// this should go into another class eventually
	function fetchDoesNotApplyText( $session, $site_id )
	{
		WPLE()->logger->info( "fetchDoesNotApplyText()" );

		// No Metadata replacement - eBay documents the text per marketplace as static. Use
		// GeteBayDetails while it exists; afterwards keep the stored text, or fill an empty
		// one from the static table.
		$res  = $this->fetchEbayDetailsFromTrading( $session, 'ProductDetails' );
		$text = ( $res && is_object( $res->ProductDetails ) ) ? trim( (string) $res->ProductDetails->ProductIdentifierUnavailableText ) : ''; // EbatNs: __get, no isset()

		$Site = new WPLE_eBaySite( $site_id );
		if ( '' === $text ) {
			if ( '' !== trim( (string) $Site->DoesNotApplyText ) ) return false; // keep stored
			$text = EbaySiteDetailsModel::defaultDoesNotApplyText( $Site->code );
		}

		// update site property
		$Site->DoesNotApplyText = $text;
		$Site->update();
		return true;
				
	} // fetchDoesNotApplyText()
	
	


	
	/* the following methods could go into another class, since they use wpdb instead of EbatNs_DatabaseProvider */
	
	function getAll( $site_id ) {
		global $wpdb;	
		$this->tablename = $wpdb->prefix . self::table;
		$services = $wpdb->get_results( $wpdb->prepare("
			SELECT * 
			FROM $this->tablename
			WHERE isFlat  = 1
			  AND site_id = %s
			ORDER BY ShippingCategory, service_description
		", $site_id 
		), ARRAY_A );

		$services = self::fixShippingCategory( $services );
		return $services;		
	}
	static function getAllLocal( $site_id, $type = 'flat' ) {
		global $wpdb;	
		$table = $wpdb->prefix . self::table;

		// either find only flat or only calculated services
		$type_sql = $type == 'flat' ? 'isFlat = 1' : 'isCalculated = 1';

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $type_sql is one of two fixed literals.
		$services = $wpdb->get_results( $wpdb->prepare("
			SELECT * 
			FROM $table
			WHERE international = 0
			  AND site_id       = %s
			  AND $type_sql
			ORDER BY ShippingCategory, service_description
		", $site_id 
		), ARRAY_A );

		$services = self::fixShippingCategory( $services );
		return $services;		
	}
	static function getAllInternational( $site_id, $type = 'flat' ) {
		global $wpdb;	
		$table = $wpdb->prefix . self::table;

		// either find only flat or only calculated services
		$type_sql = $type == 'flat' ? 'isFlat = 1' : 'isCalculated = 1';

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $type_sql is one of two fixed literals.
		$services = $wpdb->get_results( $wpdb->prepare("
			SELECT * 
			FROM $table
			WHERE international = 1
			  AND site_id       = %s
			  AND $type_sql
			ORDER BY ShippingCategory, service_description
		", $site_id 
		), ARRAY_A );

		$services = self::fixShippingCategory( $services );
		return $services;		
	}
	function getShippingCategoryByServiceName( $service_name ) {
		global $wpdb;	
		$this->tablename = $wpdb->prefix . self::table;

		$ShippingCategory = $wpdb->get_var( $wpdb->prepare("
			SELECT ShippingCategory 
			FROM $this->tablename
			WHERE service_name = %s
		", $service_name ) );

		return $ShippingCategory;		
	}

	function getTitleByServiceName( $service_name ) {
		global $wpdb;	
		$this->tablename = $wpdb->prefix . self::table;

		$service_description = $wpdb->get_var( $wpdb->prepare("
			SELECT service_description 
			FROM $this->tablename
			WHERE service_name = %s
		", $service_name ) );		

		if ( ! $service_description ) return $service_name;
		return $service_description;		
	}

	function getItem( $id ) {
		global $wpdb;	
		$this->tablename = $wpdb->prefix . self::table;
		$item = $wpdb->get_row( $wpdb->prepare("
			SELECT * 
			FROM $this->tablename
			WHERE service_id = %s
		", $id 
		), ARRAY_A );

		return $item;		
	}

	static function getShippingLocations( $site_id ) {
		// $locations = maybe_unserialize( get_option( 'wplister_ShippingLocationDetails' ) );
		// WPLE()->logger->info('wplister_ShippingLocationDetails'.print_r($locations,1));
        $locations = array();

        if ( isset(WPLE_eBaySite::getSiteObj( $site_id )->ShippingLocationDetails) ) {
            $locations = maybe_unserialize( WPLE_eBaySite::getSiteObj( $site_id )->ShippingLocationDetails );

            if ( ! is_array($locations) ) {
                $locations = array();
            }
        }

		return $locations;
	}
	static function getExcludeShippingLocations( $site_id ) {
		// $locations = maybe_unserialize( get_option( 'wplister_ExcludeShippingLocationDetails' ) );
		// WPLE()->logger->info('wplister_ExcludeShippingLocationDetails'.print_r($locations,1));
        $locations = array();

        if ( isset(WPLE_eBaySite::getSiteObj( $site_id )->ExcludeShippingLocationDetails) ) {
            $locations = maybe_unserialize( WPLE_eBaySite::getSiteObj( $site_id )->ExcludeShippingLocationDetails );

            if ( ! is_array($locations) ) return array();
        }

		// add NONE value to remove all previously sent locations
		$locations['NONE'] = 'NONE';
		
		return $locations;
	}
	static function getEbayCountries( $site_id ) {
		// $countries = maybe_unserialize( get_option( 'wplister_CountryDetails' ) );
		// WPLE()->logger->info('wplister_CountryDetails'.print_r($countries,1));
        $countries = [];

        if ( isset(WPLE_eBaySite::getSiteObj( $site_id )->CountryDetails) ) {
            $countries = maybe_unserialize( WPLE_eBaySite::getSiteObj( $site_id )->CountryDetails );

            if ( ! is_array($countries) ) return array();
        }

		asort($countries);
		return $countries;
	}

	static function fixShippingCategory( $services ) {
		foreach ($services as &$service) {

			switch ( $service['ShippingCategory'] ) {
				case 'ECONOMY':
					$service['ShippingCategory'] = __( 'Economy services', 'wp-lister-for-ebay' );
					break;
				
				case 'STANDARD':
					$service['ShippingCategory'] = __( 'Standard services', 'wp-lister-for-ebay' );
					break;
				
				case 'EXPEDITED':
					$service['ShippingCategory'] = __( 'Expedited services', 'wp-lister-for-ebay' );
					break;
				
				case 'ONE_DAY':
					$service['ShippingCategory'] = __( 'One-day services', 'wp-lister-for-ebay' );
					break;
				
				case 'PICKUP':
					$service['ShippingCategory'] = __( 'Pickup services', 'wp-lister-for-ebay' );
					break;
				
				case 'OTHER':
					$service['ShippingCategory'] = __( 'Other services', 'wp-lister-for-ebay' );
					break;
				
				case 'NONE':
					$service['ShippingCategory'] = __( 'International services', 'wp-lister-for-ebay' );
					break;
				
				case 'EBAY_SHIPPING':
					$service['ShippingCategory'] = __( 'eBay shipping services', 'wp-lister-for-ebay' );
					break;
				
				default:
					# do nothing
					break;
			}

		}
		return $services;
	} // fixShippingCategory()

	static function sortSellerProfiles( $profiles ) {
		usort( $profiles, array( 'EbayShippingModel', 'cmpSellerProfiles' ) );
		return $profiles;		
	}
	static function cmpSellerProfiles( $a, $b ) {
	    return strcmp( $a->ProfileName, $b->ProfileName );
	}

} // class EbayShippingModel
