<?php
/**
 * EbayPaymentModel class
 *
 * responsible for managing payment methods and talking to ebay
 * 
 */

// list of used EbatNs classes:

// require_once 'EbatNs_ServiceProxy.php';

// require_once 'GeteBayDetailsRequestType.php';
// require_once 'PaymentOptionDetailsType.php';	
// require_once 'EbatNs_Logger.php';

class EbayPaymentModel extends WPL_Model {
	const table = 'ebay_payment';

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
	 * Site details ("Refresh details") - Sell Metadata API first, GeteBayDetails as fallback
	 * until eBay switches it off on 2027-06-30, and never a write without data. See
	 * EbayShippingModel / EbaySiteDetailsModel.
	 */

	protected function siteDetails( $session, $site_id ) {
		return new EbaySiteDetailsModel( $session->wple_account_id, $site_id );
	}

	protected function detailsFailed( $site_id, $detail, $rest, $trading_error = '' ) {
		$why = array_filter( array( $rest->last_error ? 'Metadata API: ' . $rest->last_error : '', $trading_error ) );
		EbaySiteDetailsModel::recordFailure( $site_id, $detail, implode( '; ', $why ) );
		return false;
	}

	public $_payment_rows = array();

	function downloadPaymentDetails( $session, $site_id )
	{
		global $wpdb;
		$this->site_id = $site_id;

		$stored = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->tablename} WHERE site_id = %s", $site_id ), ARRAY_A ) as $row ) {
			$stored[ $row['payment_name'] ] = $row;
		}

		$rest    = $this->siteDetails( $session, $site_id );
		$methods = $rest->getPaymentMethods();

		if ( ! empty( $methods ) ) {
			// REST knows the payment methods per category, not the site-wide list with
			// descriptions. ADD what is new, keep every stored option (profiles refer to them).
			$added = 0;
			foreach ( $methods as $name ) {
				if ( isset( $stored[ $name ] ) ) continue;
				$wpdb->insert( $this->tablename, array(
					'payment_name'        => $name,
					'payment_description' => $name,
					'version'             => 0,
					'site_id'             => $site_id,
				) );
				$added++;
			}
			WPLE()->logger->info( 'payment methods for site ' . $site_id . ': ' . count( $methods ) . ' from Metadata API, ' . $added . ' added, ' . count( $stored ) . ' kept' );
			EbaySiteDetailsModel::clearFailure( $site_id, 'PaymentOptionDetails' );
			return true;
		}

		$this->_payment_rows = array();
		$res  = $this->fetchEbayDetailsFromTrading( $session, 'PaymentOptionDetails', 'PaymentOptionDetailsType', array( $this, 'storePaymentDetail' ) );
		$rows = $res ? $this->_payment_rows : array();

		if ( empty( $rows ) ) {
			return $this->detailsFailed( $site_id, 'PaymentOptionDetails', $rest, $this->trading_details_error );
		}

		// only now - with the new list in hand - replace the stored options
		$wpdb->query( $wpdb->prepare("DELETE FROM {$this->tablename} WHERE site_id = %s ", $site_id ) );
		foreach ( $rows as $data ) {
			$data['site_id'] = $site_id;
			$wpdb->insert( $this->tablename, $data );
		}

		EbaySiteDetailsModel::clearFailure( $site_id, 'PaymentOptionDetails' );
		return true;
	}

	// GeteBayDetails handler - collects the rows, downloadPaymentDetails() writes them
	function storePaymentDetail( $type, $Detail )
	{
		//#type $Detail PaymentOptionDetailsType
		$data = array();
		$data['payment_name']        = $Detail->PaymentOption;
		$data['payment_description'] = $Detail->Description;
		$data['version']             = $Detail->DetailVersion;

		$this->_payment_rows[] = $data;
		return true;
	}
	
	
	function downloadMinimumStartPrices( $session, $site_id )
	{
		WPLE()->logger->info( "downloadMinimumStartPrices()" );

		$rest         = $this->siteDetails( $session, $site_id );
		$price_details = $rest->getMinimumStartPrices();

		if ( empty( $price_details ) && ( $res = $this->fetchEbayDetailsFromTrading( $session, 'ListingStartPriceDetails' ) ) ) {
			$price_details = array();
			foreach ( (array) $res->ListingStartPriceDetails as $Detail ) {
				if ( ! is_object( $Detail ) ) continue;
				$price_details[ $Detail->ListingType ] = $Detail->StartPrice->value;
			}
		}

		if ( empty( $price_details ) ) {
			return $this->detailsFailed( $site_id, 'ListingStartPriceDetails', $rest, $this->trading_details_error );
		}

		// update site property
		$Site = new WPLE_eBaySite( $site_id );
		$Site->MinListingStartPrices = serialize( $price_details );
		$Site->update();

		// update legacy option
		update_option('wplister_MinListingStartPrices', $price_details);

		EbaySiteDetailsModel::clearFailure( $site_id, 'ListingStartPriceDetails' );
		return true;
	} // downloadMinimumStartPrices()
	
	function downloadReturnPolicyDetails( $session, $site_id )
	{
		WPLE()->logger->info( "downloadReturnPolicyDetails()" );

		$Site           = new WPLE_eBaySite( $site_id );
		$stored_within  = (array) maybe_unserialize( $Site->ReturnsWithinOptions );
		$stored_paid_by = (array) maybe_unserialize( $Site->ShippingCostPaidByOptions );

		$rest    = $this->siteDetails( $session, $site_id );
		$options = $rest->getReturnPolicyOptions( $stored_within, $stored_paid_by );

		if ( $options ) {
			// REST gives periods per category and no descriptions: MERGE into the stored lists
			// (stored labels win, nothing a profile may still use disappears).
			$ReturnsWithinOptions      = array_merge( $options['ReturnsWithin'], array_diff_key( array_filter( $stored_within ), $options['ReturnsWithin'] ) );
			$ShippingCostPaidByOptions = array_merge( $options['ShippingCostPaidBy'], array_diff_key( array_filter( $stored_paid_by ), $options['ShippingCostPaidBy'] ) );
		} elseif ( ( $res = $this->fetchEbayDetailsFromTrading( $session, 'ReturnPolicyDetails' ) ) && is_object( $res->ReturnPolicyDetails ) ) { // EbatNs: protected + __get, isset() is always false
			$ReturnsWithinOptions = array();
			foreach ( (array) $res->ReturnPolicyDetails->ReturnsWithin as $Detail ) {
				if ( ! is_object( $Detail ) ) continue;
				$ReturnsWithinOptions[ $Detail->ReturnsWithinOption ] = $Detail->Description;
			}
			$ShippingCostPaidByOptions = array();
			foreach ( (array) $res->ReturnPolicyDetails->ShippingCostPaidBy as $Detail ) {
				if ( ! is_object( $Detail ) ) continue;
				$ShippingCostPaidByOptions[ $Detail->ShippingCostPaidByOption ] = $Detail->Description;
			}
		}

		if ( empty( $ReturnsWithinOptions ) ) {
			return $this->detailsFailed( $site_id, 'ReturnPolicyDetails', $rest, $this->trading_details_error );
		}

		// update legacy options
		update_option('wplister_ReturnsWithinOptions', $ReturnsWithinOptions);
		if ( ! empty( $ShippingCostPaidByOptions ) ) update_option('wplister_ShippingCostPaidByOptions', $ShippingCostPaidByOptions);

		// update site properties
		$Site->ReturnsWithinOptions = serialize( $ReturnsWithinOptions );
		if ( ! empty( $ShippingCostPaidByOptions ) ) $Site->ShippingCostPaidByOptions = serialize( $ShippingCostPaidByOptions );
		$Site->update();

		EbaySiteDetailsModel::clearFailure( $site_id, 'ReturnPolicyDetails' );
		return true;
	} // downloadReturnPolicyDetails()
	
	
	
	/* the following methods could go into another class, since they use wpdb instead of EbatNs_DatabaseProvider */
	
	static function getAll( $site_id ) {
		global $wpdb;	
		$table = $wpdb->prefix . self::table;
		$profiles = $wpdb->get_results( $wpdb->prepare("
			SELECT * 
			FROM $table
			WHERE site_id = %s
			ORDER BY payment_description
		", $site_id 
		), ARRAY_A);

		return $profiles;		
	}

	function getItem( $id ) {
		global $wpdb;	
		$this->tablename = $wpdb->prefix . self::table;
		$item = $wpdb->get_row( $wpdb->prepare("
			SELECT * 
			FROM $this->tablename
			WHERE payment_name = %s
		", $id 
		), ARRAY_A);		

		return $item;		
	}


	function getTitleByServiceName( $payment_name, $site_id = false ) {
		global $wpdb;	
		$this->tablename = $wpdb->prefix . self::table;

		$where_sql = $site_id ? "AND site_id = '".esc_sql($site_id)."'" : '';

		$payment_description = $wpdb->get_var( $wpdb->prepare("
			SELECT payment_description 
			FROM $this->tablename
			WHERE payment_name = %s
			$where_sql
		", $payment_name ) );		

		if ( ! $payment_description ) return $payment_name;
		return $payment_description;		
	}

	
} // class EbayPaymentModel
