<?php

use WPLab\Ebay\Listings\Listing;

/**
 * ListingsModel class
 *
 * responsible for managing listings and talking to ebay
 *
 */

class ListingsModel extends WPL_Model {

	const TABLENAME = 'ebay_auctions';

	var $_session;
	var $_cs;
	var $errors = array();
	var $warnings = array();
	var $result;

	public $handle_error_code;

	// one stock-only update of a variable listing, see reviseInventoryStatus()
	private $listed_on_ebay = null;    // SKU => quantity left, read at most once. false: could not be read
	private $removed = array();        // SKUs that eBay has removed
	private $has_new = false;          // a removed one is in stock again

	public function __construct() {
		parent::__construct();

		global $wpdb;
		$this->tablename = $wpdb->prefix . 'ebay_auctions';
		$this->result = new stdClass(); // fix error "Attempt to assign property "success" on null" #51265
	}

	/* the following methods could go into WPLE_ListingQueryHelper since they use wpdb instead of EbatNs_DatabaseProvider */

	static function getItem( $id ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		$item = $wpdb->get_row( $wpdb->prepare("
			SELECT *
			FROM $table
			WHERE id = %s
		", $id
		), ARRAY_A );

		if ( !empty($item) ) $item['profile_data'] = self::decodeObject( $item['profile_data'], true );
		// $item['details'] = self::decodeObject( $item['details'] );

		return $item;
	}

	static function getItemByEbayID( $id, $decode_details = true ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		$item = $wpdb->get_row( $wpdb->prepare("
			SELECT *
			FROM $table
			WHERE ebay_id = %s
		", $id ) );
		if (!$item) return false;
		if (!$decode_details) return $item;

		$item->profile_data = self::decodeObject( $item->profile_data, true );
		$item->details = self::decodeObject( $item->details );

		return $item;
	}

	static function getEbayIDFromID( $id ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		$item = $wpdb->get_var( $wpdb->prepare("
			SELECT ebay_id
			FROM $table
			WHERE id         = %s
			  AND status <> 'archived'
		", $id ) );
		return $item;
	}


	static function getHistory( $ebay_id ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		$item = $wpdb->get_var( $wpdb->prepare("
			SELECT history
			FROM $table
			WHERE ebay_id = %s
		", $ebay_id ) );
		return maybe_unserialize( $item );
	}

	static function setHistory( $ebay_id, $history ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		$data = array(
			'history' => maybe_serialize( $history )
		);

		$result = $wpdb->update( $table, $data, array( 'ebay_id' => $ebay_id ) );
		return $result;
	}

	static function addItemIdToHistory( $ebay_id, $previous_id ) {

		$history = self::getHistory( $ebay_id );

		WPLE()->logger->info( "addItemIdToHistory($ebay_id, $previous_id) " );
		WPLE()->logger->info( "history: ".print_r($history,1) );

		// init empty history
		if ( ! isset($history['previous_ids'] ) ) {
			$history = array(
				'previous_ids' => array()
			);
		}

		// return if ID already exists in history
		if ( in_array( $previous_id, $history['previous_ids'] ) ) return;

		// add ID to history
		$history['previous_ids'][] = $previous_id;

		// update history
		self::setHistory( $ebay_id, $history );

	}


	static function isUsingEPS( $id ) {
		WPLE()->logger->info( "isUsingEPS( $id ) " );

		$listing_item    = self::getItem( $id );
		$profile_data    = $listing_item['profile_data'] ?? [];
		$profile_details = is_array( $profile_data ) ? ( $profile_data['details'] ?? [] ) : [];

        $with_additional_images = isset( $profile_details['with_additional_images'] ) ? $profile_details['with_additional_images'] : false;
        if ( $with_additional_images == '0' ) $with_additional_images = false;

        return $with_additional_images;
	}

	static function isUsingVariationImages( $id ) {
		WPLE()->logger->info( "isUsingVariationImages( $id ) " );

		$listing_item    = self::getItem( $id );
		$profile_data    = $listing_item['profile_data'] ?? [];
		$profile_details = is_array( $profile_data ) ? ( $profile_data['details'] ?? [] ) : [];

        $with_variation_images = isset( $profile_details['with_variation_images'] ) ? $profile_details['with_variation_images'] : false;
        if ( $with_variation_images == '0' ) $with_variation_images = false;

        return $with_variation_images;
	}


	// check if there are new variations in WooCommerce which do not exist in the cache
    static function matchCachedVariations( $item, $filter_unchanged = false, $force = false ) {
        $success   = true;
        $new_count = 0;

        // make sure we have an actual listing item
        if ( is_numeric( $item ) ) $item = self::getItem( $item );
        if ( ! $item ) {
            WPLE()->logger->info( '$item not found - returning FALSE' );
            return false;
        }

        $cached_variations  = maybe_unserialize( $item['variations'] );
        $product_variations = ProductWrapper::getListingVariations( $item['post_id'] );

        // TODO: update cache
        if ( empty($cached_variations) ) {
            WPLE()->logger->info( '$cached_variations is empty. Returning FALSE' );
            return false;
        }

        $something_left = self::hasStockLeft( $product_variations, $item );

        // loop product variations (what we want listed)
        foreach ( $product_variations as $key => $pv ) {

            // check if variation exists in cache
            if ( $cv = self::checkIfVariationExistsInCache( $pv, $cached_variations ) ) {

            	// check if price or quantity have changed - if told to do so
            	if ( $filter_unchanged && !$force ) {
            	    WPLE()->logger->info( 'filtering variation inventory '. $key );
            		if ( ! self::checkIfVariationInventoryHasChanged( $pv, $cv, $item ) ) {
            			// remove unchanged variations from the list
	                    unset( $product_variations[ $key ] );
            		}
            	}

            } else {

                // check stock level - a variation at the out of stock threshold is not new: eBay removed it when it sold out.
                // If nothing is left at all, the full revise ends the listing
                if ( $pv['stock'] > 0 && ( self::getVariationQuantity( $pv, $item ) > 0 || ! $something_left ) ) {

                    $new_count++;
                    $success = false;

                     WPLE()->logger->debug('found NEW variation: '.print_r( $pv, 1 ) );
                    // WPLE()->logger->info( 'found NEW variation: '.$pv['sku'] );

                } else {
                    // no stock, so just remove from list
                    unset( $product_variations[ $key ] );
                     WPLE()->logger->info( 'removed out of stock variation: '.$pv['sku'] );
                }

            }

        }

        $result = new stdClass();
        $result->success    = $success;
        $result->new_count  = $new_count;
        $result->variations = $product_variations;

        return $result;
    } // matchCachedVariations()

    static function checkIfVariationExistsInCache( $pv, &$cached_variations ) {

        // loop cached variations
        foreach ( $cached_variations as $key => $cv ) {

            // compare SKU
            if ( $pv['sku'] == $cv['sku'] ) {

                // remove from list
                unset( $cached_variations[ $key ] );

                WPLE()->logger->info('matched variation by SKU: '.$cv['sku'] );
                return $cv;
            }

            // compare variation attributes
            if ( serialize( $pv['variation_attributes'] ) == serialize( $cv['variation_attributes'] ) ) {

                // remove from list
                unset( $cached_variations[ $key ] );

                WPLE()->logger->info('matched variation by attributes: '.serialize($cv['variation_attributes']) );
                return $cv;
            }

        }

        return false;
    } // checkIfVariationExistsInCache()

    static function generateVariationKeyFromAttributes( $variation_attributes ) {
        // WPLE()->logger->info('generateVariationKeyFromAttributes() called: '.print_r($variation_attributes,1) );

    	// sort attributes alphabetically
    	ksort( $variation_attributes );
    	$key = '';

    	foreach ($variation_attributes as $attribute => $value) {
    		$key .= $attribute.'__'.$value.'|';
    	}

        WPLE()->logger->info('generateVariationKeyFromAttributes() returned: '.$key );
        return $key;
    } // generateVariationKeyFromAttributes()

    /** The quantity of a variation that would be sent to eBay, see reviseVariableInventoryStatus() */
    private static function getVariationQuantity( $pv, $listing_item ) {
        $details   = is_array( $listing_item['profile_data'] ?? null ) ? ( $listing_item['profile_data']['details'] ?? [] ) : [];
        $max       = intval( $details['max_quantity'] ?? 0 );
        $threshold = 1 == get_option( 'wplister_enable_out_of_stock_threshold' ) ? intval( get_option( 'woocommerce_notify_no_stock_amount' ) ) : 0;
        if ( intval( $details['quantity'] ?? 0 ) > 0 ) return $details['quantity'];
        return max( 0, min( $max > 0 ? $max : PHP_INT_MAX, intval( $pv['stock'] ) ) - $threshold );
    } // getVariationQuantity()

    static function checkIfVariationInventoryHasChanged( $pv, $cv, $listing_item ) {
        WPLE()->logger->debug( 'Product Variation Stock: '. $pv['stock'] );
        WPLE()->logger->debug( 'Cached Variation Stock: '. $cv['stock'] );

        // WooCommerce says "Out of stock" and "Manage stock" is off: there is no number to compare
        if ( false === self::isInStockWithoutNumber( $pv['post_id'] ?? 0 ) ) return true;

        // compare stock level - the cache holds what eBay has: with the threshold at 1, a stock of 1 is sold out, but looks
        // unchanged if eBay has 1 (stock was 2)
        if ( $pv['stock'] != $cv['stock'] || self::getVariationQuantity( $pv, $listing_item ) != $cv['stock'] ) {
            WPLE()->logger->info('found changed stock level for variation: '.$cv['sku'] );
            return true;
        }

		// apply profile price - if set
		$profile_data    = $listing_item['profile_data'] ?? [];
		$profile_details = is_array( $profile_data ) ? ( $profile_data['details'] ?? [] ) : [];
		$profile_price   = $profile_details['start_price'] ?? null;
		$pv['price']     = empty( $profile_price )  ?  $pv['price']  :  self::applyProfilePrice( $pv['price'], $profile_price );

        // compare price
        if ( $pv['price'] != $cv['price'] ) {
            WPLE()->logger->info('found changed price for variation: '.$cv['sku'] );
            return true;
        }

        return false;
    } // checkIfVariationInventoryHasChanged()



	static function listingUsesFixedPriceItem( $listing_item )
	{
		// regard auction_type by default
		$useFixedPriceItem = 'FixedPriceItem' == $listing_item['auction_type'];

		// but switch to AddItem if BestOffer is enabled
		$profile_data    = $listing_item['profile_data'] ?? [];
		$profile_details = is_array( $profile_data ) ? ( $profile_data['details'] ?? [] ) : [];
        if ( isset( $profile_details['bestoffer_enabled'] ) && $profile_details['bestoffer_enabled'] == '1' ) $useFixedPriceItem = false;

		// or switch to AddItem if product level listing type is Chinese
		$product_listing_type = get_post_meta( $listing_item['post_id'], '_ebay_auction_type', true );
        if ( $product_listing_type == 'Chinese' ) $useFixedPriceItem = false;

        // or switch to AddItem when relisting an ended auction as fixed price
        $ItemDetails = self::decodeObject( $listing_item['details'] );
        if ( $ItemDetails && is_object( $ItemDetails ) ) {
        	if (isset( $ItemDetails->ListingType ) && $ItemDetails->ListingType == 'Chinese' )
 				$useFixedPriceItem = false;
        }

        // never use FixedPriceItem if variations are disabled
        if ( get_option( 'wplister_disable_variations' ) == '1' ) $useFixedPriceItem = false;

		return $useFixedPriceItem;
	}

	// handle additional requests after AddItem(), ReviseItem(), etc.
	function postProcessListing( $id, $ItemID, $item, $listing_item, $res, $session ) {
	}

	function addItem( $id, $session )
	{
		// skip this item if item status not allowed
		$allowed_statuses = array( 'prepared', 'verified' );
		if ( ! $this->itemHasAllowedStatus( $id, $allowed_statuses ) ) return $this->result;

        // build item
		$ibm = new ItemBuilderModel();
		$item = $ibm->buildItem( $id, $session );
		if ( ! $ibm->checkItem($item) ) return $ibm->result;

        // Allow 3rd-party plugins to add their own checks
        $listing = ListingsModel::getItem( $id );
        $custom_check = apply_filters_deprecated( 'wplister_check_item', array(true, $listing), '2.8.4', 'wple_check_item' );
        $custom_check = apply_filters( 'wple_check_item', $custom_check, $listing, $item );

        if ( $custom_check !== true ) {
            // Assume now that $custom_check contains the error message
            // create error object
            $errorObj = new stdClass();
            $errorObj->SeverityCode = 'Info';
            $errorObj->ErrorCode 	= 103;
            $errorObj->ShortMessage = 'Listing failed requirements';
            $errorObj->LongMessage 	= $custom_check;
            $errorObj->HtmlMessage 	= $custom_check;
            // $errors[] = $errorObj;

            // save results as local property
            $this->result = new stdClass();
            $this->result->success = false;
            $this->result->errors  = array( $errorObj );
            wple_show_message( $custom_check, 'error' );
            return $this->result;
        }

		// eBay Motors (beta)
		if ( $item->Site == 'eBayMotors' ) $session->setSiteId( 100 );

		// preparation - set up new ServiceProxy with given session
		$this->initServiceProxy($session);

		// switch to FixedPriceItem if product has variations
		$listing_item = self::getItem( $id );
		// $useFixedPriceItem = ( ProductWrapper::hasVariations( $listing_item['post_id'] ) ) ? true : false;
		// $useFixedPriceItem = ( 'FixedPriceItem' == $listing_item['auction_type'] ) ? true : false;

		WPLE()->logger->info( "Adding #$id: ".$item->Title );
		if ( self::listingUsesFixedPriceItem( $listing_item ) ) {

			$req = new AddFixedPriceItemRequestType();
			$req->setItem($item);

			WPLE()->logger->debug( "Request: ".print_r($req,1) );
			$res = $this->_cs->AddFixedPriceItem($req);

		} else {

			$req = new AddItemRequestType();
			$req->setItem($item);

			WPLE()->logger->debug( "Request: ".print_r($req,1) );
			$res = $this->_cs->AddItem($req);

		}

		// handle response and check if successful
		if ( $this->handleResponse($res) ) {

			// save ebay ID and fees to db
			$listingFee = self::getListingFeeFromResponse( $res );
			$data['ebay_id'] = $res->ItemID;
			$data['fees'] = $listingFee;
			$data['status'] = 'published';
			self::updateListing( $id, $data );

			// get details like ViewItemURL from ebay automatically
			$this->updateItemDetails( $id, $session );
			$this->postProcessListing( $id, $res->ItemID, $item, $listing_item, $res, $session );

			WPLE()->logger->info( "Item #$id sent to ebay, ItemID is ".$res->ItemID );

		} // call successful
		self::processErrorsAndWarnings( $id, $this->result );

		do_action( 'wplister_listing_published', $id, $listing_item );

		return $this->result;

	} // addItem()

	function relistItem( $id, $session )
	{
		// skip this item if item status not allowed
		$allowed_statuses = array( 'ended', 'sold' );
		if ( ! $this->itemHasAllowedStatus( $id, $allowed_statuses ) ) return $this->result;

		// reapply profile before relisting an ended item
        $this->reapplyProfileToItem( $id );

		// build item
		$ibm = new ItemBuilderModel();
		$item = $ibm->buildItem( $id, $session );
		if ( ! $ibm->checkItem($item) ) return $ibm->result;

		// eBay Motors (beta)
		if ( $item->Site == 'eBayMotors' ) $session->setSiteId( 100 );

		// preparation - set up new ServiceProxy with given session
		$this->initServiceProxy($session);

		// switch to FixedPriceItem if product has variations
		$listing_item = self::getItem( $id );
		// $useFixedPriceItem = ( ProductWrapper::hasVariations( $listing_item['post_id'] ) ) ? true : false;
		// $useFixedPriceItem = ( 'FixedPriceItem' == $listing_item['auction_type'] ) ? true : false;

		// add old ItemID for relisting
		$item->setItemID( $listing_item['ebay_id'] );

		// tell eBay about a renamed variation axis instead of silently creating a new one (#77165, #77937)
		$item = $ibm->fixRenamedVariationAxis( $item, $listing_item );

		WPLE()->logger->info( "Relisting #$id (ItemID ".$listing_item['ebay_id'].") - ".$item->Title );
		if ( self::listingUsesFixedPriceItem( $listing_item ) ) {

			$req = new RelistFixedPriceItemRequestType();
			$req->setItem($item);

			WPLE()->logger->debug( "Request: ".print_r($req,1) );
			$res = $this->_cs->RelistFixedPriceItem($req);

		} else {

			$req = new RelistItemRequestType();
			$req->setItem($item);

			WPLE()->logger->debug( "Request: ".print_r($req,1) );
			$res = $this->_cs->RelistItem($req);

		}

		// handle response and check if successful
		if ( $this->handleResponse($res) ) {

			// save ebay ID and fees to db
			$listingFee = self::getListingFeeFromResponse( $res );
			$data['ebay_id'] = $res->ItemID;
			$data['fees'] = $listingFee;
			$data['status'] = 'published';

			// update listing status
			if ( 17 == $this->handle_error_code ) {
				$auto_archive_enabled = get_option( 'wplister_auto_archive_listings', 1 );
				$data['status'] = $auto_archive_enabled ? 'archived' : 'ended';
				if ( !$auto_archive_enabled ) {
					WPLE()->logger->info( sprintf( 'Error code 17 detected - Listing #%d status changed to "ended" (auto-archive disabled)', $id ) );
				}
			}
			self::updateListing( $id, $data );

			// get details like ViewItemURL from ebay automatically - unless item does not exist on eBay (17)
			if (  17 != $this->handle_error_code ) {
				$this->updateItemDetails( $id, $session, true );
				$this->postProcessListing( $id, $res->ItemID, $item, $listing_item, $res, $session );
			}

			WPLE()->logger->info( "Item #$id relisted on ebay, NEW ItemID is ".$res->ItemID );
			self::addItemIdToHistory( $res->ItemID, $listing_item['ebay_id'] );
			do_action( 'wplister_item_relisted', $listing_item, $res->ItemID );

		} // call successful
		self::processErrorsAndWarnings( $id, $this->result );

		return $this->result;

	} // relistItem()

	function autoRelistItem( $id, $session )
	{
		// skip this item if item status not allowed
		$allowed_statuses = array( 'ended', 'sold' );
		if ( ! $this->itemHasAllowedStatus( $id, $allowed_statuses ) ) return $this->result;

		// build item
		$ibm  = new ItemBuilderModel();
        $item = $ibm->buildItem( $id, $session );
        if ( ! $ibm->checkItem($item) ) return $ibm->result;

		//$ibm->setEbaySite();

		// add old ItemID for relisting
		$listing_item = self::getItem( $id );
		$item->setItemID( $listing_item['ebay_id'] );

		// tell eBay about a renamed variation axis instead of silently creating a new one (#77165, #77937)
		$item = $ibm->fixRenamedVariationAxis( $item, $listing_item );

		// use Item.Site from listing details - this way we don't need to check primary category for eBayMotors
		// $listing_details = maybe_unserialize( $listing_item['details'] );
        $listing_details = self::decodeObject( $listing_item['details'] );

		// Set Site from listing details if available, otherwise fall back to listing's account site
		if ( !empty($listing_details->Site) ) {
			$item->Site = $listing_details->Site;
		} else {
			// Fall back to listing's account site_id to prevent relist on wrong site
			$account = WPLE_eBayAccount::getAccount( $listing_item['account_id'] );
			if ( $account ) {
				$sites = EbayController::getEbaySites();
				$site_name = isset($sites[$account->site_id]) ? $sites[$account->site_id] : null;
				if ( $site_name ) {
					// if primary category's site_id is 100, set Site to eBayMotors
					$primary_category = EbayCategoriesModel::getItem( $item->getPrimaryCategory()->getCategoryID(), $account->site_id );
					if ( $primary_category && $primary_category['site_id'] == 100 ) {
						$site_name = 'eBayMotors';
					}

					$item->setSite( $site_name );
					WPLE()->logger->info( "Site not found in listing details for #$id, using account site: $site_name (site_id: {$account->site_id})" );
				}
			}
		}

		// eBay Motors (beta)
		if ( $item->Site == 'eBayMotors' ) $session->setSiteId( 100 );

		// preparation - set up new ServiceProxy with given session
		$this->initServiceProxy($session);

		// switch to FixedPriceItem if product has variations
		WPLE()->logger->info( "Auto-Relisting #$id (ItemID ".$listing_item['ebay_id'].") - ".$item->Title );
		if ( self::listingUsesFixedPriceItem( $listing_item ) ) {

			$req = new RelistFixedPriceItemRequestType();
			$req->setItem($item);

			WPLE()->logger->debug( "Request: ".print_r($req,1) );
			$res = $this->_cs->RelistFixedPriceItem($req);

		} else {

			$req = new RelistItemRequestType();
			$req->setItem($item);

			WPLE()->logger->debug( "Request: ".print_r($req,1) );
			$res = $this->_cs->RelistItem($req);

		}

		// handle response and check if successful
		if ( $this->handleResponse($res) ) {

			// save new ebay ID and details to db
			$listingFee = self::getListingFeeFromResponse( $res );
			$data['ebay_id']     = $res->ItemID;
			$data['fees']        = $listingFee;
			$data['status']      = 'published';
			$data['relist_date'] = NULL;

			// update listing status
			if ( 17 == $this->handle_error_code ) {
				$auto_archive_enabled = get_option( 'wplister_auto_archive_listings', 1 );
				$data['status'] = $auto_archive_enabled ? 'archived' : 'ended';
				if ( !$auto_archive_enabled ) {
					WPLE()->logger->info( sprintf( 'Error code 17 detected - Listing #%d status changed to "ended" (auto-archive disabled)', $id ) );
				}
			}
			self::updateListing( $id, $data );

			// get details like ViewItemURL from ebay automatically - unless item does not exist on eBay (17)
			if (  17 != $this->handle_error_code ) {
				$this->updateItemDetails( $id, $session, true );
				$this->postProcessListing( $id, $res->ItemID, $item, $listing_item, $res, $session );
			}

			WPLE()->logger->info( "Item #$id auto-relisted on ebay, NEW ItemID is ".$res->ItemID );
			self::addItemIdToHistory( $res->ItemID, $listing_item['ebay_id'] );

			do_action( 'wplister_item_relisted', $listing_item, $res->ItemID );

		} // call successful
		self::processErrorsAndWarnings( $id, $this->result );

		return $this->result;

	} // autoRelistItem()

    /**
     * Revise a changed listing on eBay. Locked listings will be switched to self::reviseInventoryStatus()
     *
     * @param $id
     * @param $session
     * @param bool $force_full_update
     * @param bool $restricted_mode
     * @return bool|stdClass
     */
	function reviseItem( $id, $session, $force_full_update = false, $restricted_mode = false )
	{
		// skip this item if item status not allowed
		$allowed_statuses = array( 'published', 'changed' );
		if ( ! $this->itemHasAllowedStatus( $id, $allowed_statuses ) ) return $this->result;

		// check if product has variations
		$listing_item = self::getItem( $id );
		// $useFixedPriceItem = ( ProductWrapper::hasVariations( $listing_item['post_id'] ) ) ? true : false;
		// $useFixedPriceItem = ( 'FixedPriceItem' == $listing_item['auction_type'] ) ? true : false;

        // Allow 3rd-party plugins to add their own checks
        $listing = ListingsModel::getItem( $id );
        $custom_check = apply_filters_deprecated( 'wplister_check_item', array(true, $listing), '2.8.4', 'wple_check_item' );
        $custom_check = apply_filters( 'wple_check_item', $custom_check, $listing );

        if ( $custom_check !== true ) {
            // Assume now that $custom_check contains the error message
            // create error object
            $errorObj = new stdClass();
            $errorObj->SeverityCode = 'Info';
            $errorObj->ErrorCode 	= 103;
            $errorObj->ShortMessage = 'Listing failed requirements';
            $errorObj->LongMessage 	= $custom_check;
            $errorObj->HtmlMessage 	= $custom_check;
            // $errors[] = $errorObj;

            // save results as local property
            $this->result = new stdClass();
            $this->result->success = false;
            $this->result->errors  = array( $errorObj );
            //wple_show_message( $custom_check, 'error' );
            return $this->result;
        }

		// handle locked items
		if ( $listing_item['locked'] && ! $force_full_update ) {
			return $this->reviseInventoryStatus( $id, $session, false );
		}

		// build item
		$ibm = new ItemBuilderModel();
		$item = $ibm->buildItem( $id, $session, true );
		if ( ! $ibm->checkItem( $item, true ) ) return $ibm->result;

		// check for variations to be deleted
		$item = $ibm->fixDeletedVariations( $item, $listing_item );

		// an existing variation can't change a variation specific value on eBay: send eBay's value (#78313)
		$item = $ibm->keepCachedVariationSpecificValues( $item, $listing_item );

		// keep MPN as a variation specific when eBay already holds it on this listing (#77937)
		$item = $ibm->keepCachedMpnVariationSpecific( $item, $listing_item );

		// tell eBay about a renamed variation axis instead of silently creating a new one (#77165, #77937)
		$item = $ibm->fixRenamedVariationAxis( $item, $listing_item );

		// handle restricted revise mode
		if ( $restricted_mode ) {
			$item = $ibm->applyRestrictedReviseMode( $item );
		}

		// if quantity is zero, end item instead
		if ( ( empty( intval($item->Quantity) ) ) && ( ! $ibm->VariationsHaveStock ) && ( ! $ibm->StockWithoutNumber ) && ( ! self::thisListingUsesOutOfStockControl( $listing_item ) ) ) {
			WPLE()->logger->info( "Item #$id has no stock, switching from reviseItem() to endItem()" );
			return $this->endItem( $id, $session );
		}

		// checkItem should run after check for zero quantity - not it shouldn't as VariationsHaveStock will be undefined
		// TODO: separate quantity checks from checkItem() and run checkQuantity() first, maybe end item, if not then run other sanity checks
		// (This helps users who use the import plugin and WP-Lister Pro but forgot to set a primary category in their profile)
		// if ( ! $ibm->checkItem($item) ) return $ibm->result;

		// eBay Motors (beta)
		if ( $item->Site == 'eBayMotors' ) $session->setSiteId( 100 );

		// preparation - set up new ServiceProxy with given session
		$this->initServiceProxy($session);

		// set ItemID to revise
		$item->setItemID( self::getEbayIDFromID($id) );
		WPLE()->logger->info( "Revising #$id: ".$listing_item['auction_title'] );

		// switch to FixedPriceItem if product has variations
		if ( self::listingUsesFixedPriceItem( $listing_item ) ) {

			$req = new ReviseFixedPriceItemRequestType();
			$req->setItem($item);
			$req = $ibm->setDeletedFields( $req, $listing_item );

			WPLE()->logger->debug( "Request: ".print_r($req,1) );
			$res = $this->_cs->ReviseFixedPriceItem($req);

		} else {

			$req = new ReviseItemRequestType();
			$req->setItem($item);
			$req = $ibm->setDeletedFields( $req, $listing_item );

			WPLE()->logger->debug( "Request: ".print_r($req,1) );
			$res = $this->_cs->ReviseItem($req);

		}

		// handle response and check if successful
		if ( $this->handleResponse($res) ) {

			// handle Error 21916734: Variation pictures cannot be removed during restricted revise.
			if ( 21916734 == $this->handle_error_code ) {
				if ( ! $restricted_mode ) { // make sure we try again only once
					WPLE()->logger->info( "Error 21916734 - switching to restricted revise mode for item $id" );
					return $this->reviseItem( $id, $session, $force_full_update, $restricted_mode = true );
				}
			}

			// update listing status
			$data['status'] = 'published';
			if ( 1047 == $this->handle_error_code ) $data['status'] = 'ended';
			if (  291 == $this->handle_error_code ) $data['status'] = 'ended';
			if (  21916750 == $this->handle_error_code ) $data['status'] = 'ended';
			if ( 17 == $this->handle_error_code ) {
				$auto_archive_enabled = get_option( 'wplister_auto_archive_listings', 1 );
				$data['status'] = $auto_archive_enabled ? 'archived' : 'ended';
				if ( !$auto_archive_enabled ) {
					WPLE()->logger->info( sprintf( 'Error code 17 detected - Listing #%d status changed to "ended" (auto-archive disabled)', $id ) );
				}
			}
			self::updateListing( $id, $data );

			// get details like ViewItemURL from ebay automatically - unless item does not exist on eBay (17)
			if (  17 != $this->handle_error_code ) {
				$this->updateItemDetails( $id, $session, true );
				$this->postProcessListing( $id, $res->ItemID, $item, $listing_item, $res, $session );
			}

			WPLE()->logger->info( "Item #$id was revised, ItemID is ".$res->ItemID );

		} // call successful
		self::processErrorsAndWarnings( $id, $this->result );

        do_action( 'wplister_listing_revised', $id, $listing_item );

		return $this->result;

	} // reviseItem()

	function reviseInventoryStatus( $id, $session, $cart_item = false, $force = false )
	{
	    WPLE()->logger->info( 'reviseInventoryStatus #'. $id );

	    if ( !$force ) {
            // skip this item if item status not allowed
            $allowed_statuses = array( 'published', 'changed' );
            if ( ! $this->itemHasAllowedStatus( $id, $allowed_statuses ) ) return $this->result;
        }

		// check listing type and if product has variations
		$listing_item = self::getItem( $id );
		$profile_details = $listing_item['profile_data']['details'] ?? [];
		$post_id = $listing_item['post_id'];

		// check listing type - ignoring best offer etc...
		$useFixedPriceItem = ( 'FixedPriceItem' == $listing_item['auction_type'] ) ? true : false;
		$product_listing_type = get_post_meta( $post_id, '_ebay_auction_type', true );
        if ( $product_listing_type == 'Chinese' ) $useFixedPriceItem = false;

		// ReviseInventoryStatus only works on FixedPriceItems so use ReviseItem otherwise
		if ( ! $useFixedPriceItem ) {
			WPLE()->logger->info( "Item #$id is not of type FixedPriceItem ({$listing_item['auction_type']}), switching to reviseItem()" );
			wple_show_message( 'Revising the inventory status (price and quantity) is only possible for fixed price items. This is item is not a fixed price item, so the entire listing will be revised on eBay.', 'warn' );
			return $this->reviseItem( $id, $session, true );
		}

		// check for single variation in cart
		$isVariationInCart = ( $cart_item && is_object($cart_item) && $cart_item->variation_id ) ? true : false;

		// check for variable product (update all variations)
		$isVariableProduct = ProductWrapper::hasVariations( $post_id );

		// fall back to reviseItem if cart variation without SKU
		if ( $isVariationInCart && ! $cart_item->sku ) {
			WPLE()->logger->info( "Item #$id has variations without SKU, switching to reviseItem()" );
			return $this->reviseItem( $id, $session, true );
		}

		// if stock level is zero, end item instead - a locked simple listing is sent the 0 first and only ended if eBay refuses it,
		// and so is one that is not locked, if something is left at the out of stock threshold
		$send_zero_first = self::isSimpleListing( $listing_item ) && ( $listing_item['locked'] || self::checkStockLevel( $listing_item ) );
		$no_number       = self::hasStockWithoutNumber( $listing_item ); // "Manage stock" is off and the product is in stock
		$no_stock_left   = $send_zero_first && ! $no_number && ( ! self::checkStockLevel( $listing_item ) || self::isCertainlySoldOut( $listing_item ) );
		// an older listing of this product that is over already, in a forced update after a sale: skipped, as in endItem()
		if ( $no_stock_left && ! self::thisListingUsesOutOfStockControl( $listing_item ) && ! $this->itemHasAllowedStatus( $id, array( 'published', 'changed' ) ) ) return $this->result;
		if ( ! $send_zero_first && ! $no_number && ( ! self::thisListingUsesOutOfStockControl( $listing_item ) ) && ! self::checkStockLevel( $listing_item ) ) {
			WPLE()->logger->info( "Item #$id has no stock, switching from reviseInventoryStatus() to endItem()" );
			return $this->endItem( $id, $session );
		}

        // get max_quantity and fixed qty from profile
        $max_quantity = ( isset( $profile_details['max_quantity'] ) && intval( $profile_details['max_quantity'] )  > 0 ) ? $profile_details['max_quantity'] : PHP_INT_MAX ;
        $fix_quantity = ( isset( $profile_details['quantity']     ) && intval( $profile_details['quantity']     )  > 0 ) ? $profile_details['quantity']     : false ;
		$wc_product   = wc_get_product( $post_id );

		// set inventory status
		if ( $isVariableProduct ) {

            // if this is a flattened variation, fall back to reviseItem
	        $variations_mode = isset( $profile_details['variations_mode'] ) ? $profile_details['variations_mode'] : null;
            if ( $variations_mode == 'flat' ) {
				WPLE()->logger->info( "Item #$id is a flattened variation, switching to reviseItem()" );
				wple_show_message( 'Revising only price and quantity is not possible for flattened variations, so the entire listing will be revised on eBay.', 'warn' );
				return $this->reviseItem( $id, $session, true );
            }

			// get all variations
			$variations = ProductWrapper::getVariations( $post_id );
			// echo "<pre>";print_r($variations);echo"</pre>";die();

            // check variations cache
            $result = self::matchCachedVariations( $listing_item, apply_filters( 'wple_filter_unchanged_variations', true, $post_id, $listing_item ), $force );
            if ( $result && $result->success )
                $variations = $result->variations;

            // if there are new variations, fall back to reviseItem - but send the others first: if the listing is refused as a
            // whole, for example because of missing item specifics, they would keep their old quantity
            $this->listed_on_ebay = null;
            $this->removed        = array();
            $this->has_new        = $result && ! $result->success;
            if ( $this->has_new ) {
				WPLE()->logger->info( "Item #$id has NEW variations, switching to reviseItem()" );
				wple_show_message( 'New variations have been added to this product. Revising only price and quantity is not possible when adding new variations, so the entire listing will be revised on eBay.', 'warn' );
				$stored     = self::getStoredQuantities( $id );
				$variations = array_values( array_filter( $result->variations, function ( $var ) use ( $stored ) { return '' != $var['sku'] && array_key_exists( $var['sku'], $stored ); } ) );
				if ( ! self::hasStockLeft( $result->variations, $listing_item ) || ! self::checkVariationSKUs( $variations ) ) $variations = array();
				if ( ! $variations ) return $this->reviseItem( $id, $session, true );
            }

            // without quantity and price there is nothing to send
            if ( self::skipsPriceUpdate( $id, $listing_item ) ) {
				$variations = array_filter( $variations, function ( $var ) use ( $profile_details ) { return null !== self::getQuantityWithoutNumber( 0, $var['post_id'], $profile_details ); } );
				if ( ! $variations && $this->has_new ) return $this->reviseItem( $id, $session, true ); // the new one is still missing on eBay
            }

            // do nothing if no changed variations found
            if ( sizeof( $variations ) == 0 ) {
				WPLE()->logger->info( "Item #$id has NO CHANGED variations - skipping revise request..." );
				wple_show_message( 'No variations have been modified, the revise request will be skipped.', 'info' );
				$this->result->success = true;
				$this->result->errors = false;

				// Reset status back to published if no variations have been modified #25818
                // And remove previous errors so it does not confuse users #55852
				if ( $listing_item['status'] == 'changed' ) {
                    self::updateListing( $id, array( 'status' => 'published', 'last_errors' => '' ) );
                }

            	return $this->result;
            }

            // check if all variations have unique SKUs
			if ( ! self::checkVariationSKUs( $variations ) ) {
				WPLE()->logger->info( "Item #$id does not have unique SKUs, switching to reviseItem()" );
				wple_show_message( 'Warning: Some variations have no SKU or are using the same SKU. Revising only the inventory status (price and quantity) requires unique SKUs for each variation, so the entire listing will be revised on eBay now.', 'warn' );
				return $this->reviseItem( $id, $session, true );
			}

			// calc number of requests
			$batch_size = 4;
			// $requests_required = intval( sizeof($variations) / $batch_size ) + 1;

			// revise inventory of up to 4 variations at a time
			$res = null;
			$refused = null;
			for ( $offset=0; $offset < sizeof($variations); $offset += $batch_size ) {

				// revise inventory status
				$batch_res = $this->reviseVariableInventoryStatus( $id, $post_id, $listing_item, $session, $variations, $max_quantity, $fix_quantity, $offset, $batch_size );
				if ( false === $batch_res ) continue; // only sold out variations that eBay has removed already
				$res = $batch_res;
				if ( ! $refused && ! self::isAccepted( $res ) ) $refused = $res;

				// only the last result is checked below: stop here, or a lost connection goes unnoticed (#78528)
				if ( $res instanceof EbatNs_ResponseError && WPLE_ConnectionRetry::isConnectionError( $res->getErrors() ) ) break;

			}

			$no_connection = $res instanceof EbatNs_ResponseError && WPLE_ConnectionRetry::isConnectionError( $res->getErrors() );
			if ( $refused && ! $no_connection ) $res = $refused; // not a success because a later request was

			if ( $this->has_new && ! $no_connection ) {
				WPLE()->logger->info( "Item #$id has variations that are not on eBay, switching to reviseItem()" );
				return $this->reviseItem( $id, $session, true );
			}

			// nothing was left to send
			if ( null === $res ) {
				$this->result          = new stdClass();
				$this->result->success = true;
				$this->result->errors  = false;
				self::updateListing( $id, array( 'status' => 'published', 'last_errors' => '' ) );
				return $this->result;
			}

		} else {

			// preparation - set up new ServiceProxy with given session
			$this->initServiceProxy($session);

			// build request
			$req = new ReviseInventoryStatusRequestType();

			// set ItemID
			$stat = new InventoryStatusType();
			$stat->setItemID( self::getEbayIDFromID($id) );

			if ( $isVariationInCart && $cart_item->sku ) {
                // Adding support for ATUM Multi Inventory #37394
                add_filter( 'atum/multi_inventory/bypass_mi_get_stock_quantity', '__return_false');

                // get stock level for this variation in cart
				$variation_qty = get_post_meta( $cart_item->variation_id, '_stock', true );

                remove_filter( 'atum/multi_inventory/bypass_mi_get_stock_quantity', '__return_false');
                // regard WooCommerce's Out Of Stock Threshold option - if enabled
                if ( $out_of_stock_threshold = get_option( 'woocommerce_notify_no_stock_amount' ) ) {
                    if ( 1 == get_option( 'wplister_enable_out_of_stock_threshold' ) ) {
                        $variation_qty = $variation_qty - $out_of_stock_threshold;
                    }
                }

                if ( $variation_qty < 0 ) $variation_qty = 0; // prevent error for negative qty

				$stat->setQuantity( min( $max_quantity, $variation_qty ) );
				$revised_quantity = min( $max_quantity, $variation_qty );

		        // handle fixed quantity
		    	if ( $fix_quantity ) {
				    if ( $wc_product && intval( $profile_details['restrict_fixed_quantity'] ) > 0 ) {
					    if ( $profile_details['restrict_fixed_quantity'] == 1 ) {
						    // only do this if the WC product is not out of stock #49283
						    if ( $wc_product->is_in_stock() ) {
							    $fix_quantity = $profile_details['quantity'];
							    WPLE()->logger->info( 'Quantity from profile_details: '. $fix_quantity );
							    $stat->setQuantity( $fix_quantity );
							    $revised_quantity = $fix_quantity;
						    }
					    } elseif ( $profile_details['restrict_fixed_quantity'] == 2 ) {
						    // only apply to WC products not using Manage Stock #49660
						    if ( ! $wc_product->managing_stock() ) {
							    $fix_quantity = $profile_details['quantity'];
							    WPLE()->logger->info( 'Quantity from profile_details: '. $fix_quantity );
							    $stat->setQuantity( $fix_quantity );
							    $revised_quantity = $fix_quantity;
						    }
					    }
				    } else {
					    $fix_quantity = $profile_details['quantity'];
					    WPLE()->logger->info( 'Quantity'. $fix_quantity );

						$stat->setQuantity( $fix_quantity );
					    $revised_quantity = $fix_quantity;
				    }

		    	}

				$revised_quantity = self::getQuantityWithoutNumber( $revised_quantity, $cart_item->variation_id, $profile_details );
				if ( null === $revised_quantity ) return $this->nothingToSend( $listing_item ); // no price in an order
				$stat->setQuantity( $revised_quantity );

				// do not set SKU for single split variations
				if ( ! $listing_item['parent_id'] ) {
					$stat->setSKU( $cart_item->sku );
				}

				$stat = apply_filters( 'wple_revise_inventory_status_object', $stat, $cart_item, $id, $listing_item );

				$req->addInventoryStatus( $stat );
				WPLE()->logger->info( "Revising inventory status for cart variation #$id ($post_id) - sku: ".$stat->SKU." - qty: ".$stat->Quantity );

			} else {
				// default - simple product
				$this->initServiceProxy($session);

				// regard custom eBay price for locked items as well
				if ( get_option( 'wplister_enable_custom_product_prices', 1 ) ) {
					if ( $ebay_start_price = get_post_meta( $post_id, '_ebay_start_price', true ) ) {
						if ( 0 == get_option( 'wplister_apply_profile_to_ebay_price', 0 ) ) {
							// default behavior - always use the _ebay_start_price if present
							$listing_item['price'] = wc_format_decimal( $ebay_start_price );
						} else {
							// Apply the profile pricing rule on the _ebay_start_price
							$listing_item['price'] = self::applyProfilePrice( $ebay_start_price, $profile_details['start_price'] ?? '' );
						}
					}
				}

				// skip price when revising inventory during checkout - or when promotional sale is active
				$skip_price_update = apply_filters_deprecated( 'wplister_revise_inventory_status_skip_price', array(false, $id, $listing_item), '2.8.4', 'wple_revise_inventory_status_skip_price' );
				$skip_price_update = apply_filters( 'wple_revise_inventory_status_skip_price', $skip_price_update, $id, $listing_item );
				if ( ! $cart_item && ! self::thisListingHasPromotionalSale( $id ) && ! $skip_price_update ) {
					$stat->setStartPrice( ItemBuilderModel::dbSafeFloatval( $listing_item['price'] ) );
				}

				// skip quantity updates when revising #49784
                $skip_qty_update = apply_filters( 'wple_revise_inventory_status_skip_quantity', false, $id, $listing_item );

				if ( !$skip_qty_update ) {
                    // get available stock
                    // $available_stock = $listing_item['quantity'] - intval( $listing_item['quantity_sold'] );
                    $available_stock = intval( ProductWrapper::getStock( $post_id ) );

                    // regard WooCommerce's Out Of Stock Threshold option - if enabled
                    if ( $out_of_stock_threshold = get_option( 'woocommerce_notify_no_stock_amount' ) ) {
                        if ( 1 == get_option( 'wplister_enable_out_of_stock_threshold' ) ) {
                            $available_stock = $available_stock - $out_of_stock_threshold;
                        }
                    }

                    if ( $available_stock < 0 ) $available_stock = 0; // prevent error for negative qty

                    $stat->setQuantity( min( $max_quantity, $available_stock ) );
                    $revised_quantity = min( $max_quantity, $available_stock );

                    // handle fixed quantity
					if ( $fix_quantity ) {
						if ( $wc_product && intval( $profile_details['restrict_fixed_quantity'] ) > 0 ) {
							if ( $profile_details['restrict_fixed_quantity'] == 1 ) {
								// only do this if the WC product is not out of stock #49283
								if ( $wc_product->is_in_stock() ) {
									$fix_quantity = $profile_details['quantity'];
									WPLE()->logger->info( 'Quantity from profile_details: '. $fix_quantity );
									$stat->setQuantity( $fix_quantity );
									$revised_quantity = $fix_quantity;
								}
							} elseif ( $profile_details['restrict_fixed_quantity'] == 2 ) {
								// only apply to WC products not using Manage Stock #49660
								if ( ! $wc_product->managing_stock() ) {
									$fix_quantity = $profile_details['quantity'];
									WPLE()->logger->info( 'Quantity from profile_details: '. $fix_quantity );
									$stat->setQuantity( $fix_quantity );
									$revised_quantity = $fix_quantity;
								}
							}
						} else {
							$fix_quantity = $profile_details['quantity'];
							WPLE()->logger->info( 'Quantity'. $fix_quantity );

							$stat->setQuantity( $fix_quantity );
							$revised_quantity = $fix_quantity;
						}

					}

					$revised_quantity = self::getQuantityWithoutNumber( $revised_quantity, $post_id, $profile_details );
					$stat->setQuantity( $revised_quantity );
					if ( null === $revised_quantity && ! $stat->getStartPrice() ) return $this->nothingToSend( $listing_item );
                }

                $stat = apply_filters( 'wple_revise_inventory_status_object', $stat, $cart_item, $id, $listing_item );

				$req->addInventoryStatus( $stat );
				WPLE()->logger->info( "Revising inventory status #$id ($post_id) - qty: ".$stat->Quantity );
			}

			// revise inventory
			WPLE()->logger->debug( "Request: ".print_r($req,1) );
			$res = $this->_cs->ReviseInventoryStatus($req);

			// eBay's answer counts, not our copy of the Out Of Stock Control setting, which is only refreshed by hand
			// (a callback on wple_revise_inventory_status_object may have returned nothing)
			if ( $send_zero_first && $stat instanceof InventoryStatusType && self::isZeroRefused( $res, $stat->getQuantity() ) && self::isCertainlySoldOut( $listing_item ) ) {
				WPLE()->logger->info( "Item #$id is sold out and eBay refused a quantity of 0, switching from reviseInventoryStatus() to endItem()" );
				return $this->endItem( $id, $session, true );
			}

		}

		// handle response and check if successful
		if ( $this->handleResponse($res) ) {

			// update listing quantity after revising inventory status
			// (The 'quantity' column holds the total qty of available and sold items! It's a mirror of Item.Quantity)
			// TODO: process Quantity returned in ReviseInventoryStatus response instead (or not?)
			if ( isset($revised_quantity) ) {
				$listing_quantity = $revised_quantity + intval( $listing_item['quantity_sold'] );
				self::updateListing( $id, array( 'quantity' => $listing_quantity ) );
			}

			// update listing status for ended items - a locked simple listing without stock is sold, or auto relist would pick it up
			$status_if_over = $no_stock_left ? 'sold' : 'ended';
			if ( 291 == $this->handle_error_code ) {
                self::updateListing( $id, array( 'status' => $status_if_over ) );
            } elseif ( 21916750 == $this->handle_error_code ) {
                self::updateListing( $id, array( 'status' => $status_if_over ) );
			} elseif ( 1047 == $this->handle_error_code ) {
				self::updateListing( $id, array( 'status' => $status_if_over ) );
			} elseif ( 17 == $this->handle_error_code ) {
				$auto_archive_enabled = get_option( 'wplister_auto_archive_listings', 1 );
				$status = $auto_archive_enabled ? 'archived' : 'ended';
				self::updateListing( $id, array( 'status' => $status ) );
				if ( !$auto_archive_enabled ) {
					WPLE()->logger->info( sprintf( 'Error code 17 detected - Listing #%d status changed to "ended" (auto-archive disabled)', $id ) );
				}
            } else {
			//} elseif ( ! $cart_item ) { // this is causing listings to be stuck in the changed status when bought via WC #28574
				self::updateListing( $id, array( 'status' => 'published' ) );
			}

			WPLE()->logger->info( "Inventory status for #$id was revised successfully" );

		} // call successful
		self::processErrorsAndWarnings( $id, $this->result );

		return $this->result;

	} // reviseInventoryStatus()

	/** "Manage stock" is off, the product is in stock, and the price is not sent either */
	private function nothingToSend( $listing_item ) {
		WPLE()->logger->info( "Item #{$listing_item['id']}: no stock number and no price to send" );
		$this->result->success = true;
		$this->result->errors  = false;
		if ( 'changed' == $listing_item['status'] ) self::updateListing( $listing_item['id'], array( 'status' => 'published', 'last_errors' => '' ) );
		return $this->result;
	} // nothingToSend()

	private static function skipsPriceUpdate( $id, $listing_item ) {
		$skip = apply_filters_deprecated( 'wplister_revise_inventory_status_skip_price', array(false, $id, $listing_item), '2.8.4', 'wple_revise_inventory_status_skip_price' );
		return apply_filters( 'wple_revise_inventory_status_skip_price', $skip, $id, $listing_item );
	} // skipsPriceUpdate()


	private function reviseVariableInventoryStatus( $id, $post_id, $listing_item, $session, $variations, $max_quantity, $fix_quantity, $offset = 0, $batch_size = 4 ) {
		WPLE()->logger->info( "reviseVariableInventoryStatus() #$id - variations: ".sizeof($variations)." - offset: ".$offset );

		// preparation - set up new ServiceProxy with given session
		$this->initServiceProxy($session);

		// build request
		$req = new ReviseInventoryStatusRequestType();

		// // set ItemID
		// $stat = new InventoryStatusType();
		// $stat->setItemID( self::getEbayIDFromID($id) );

		// slice variations array
		$variations = array_slice( $variations, $offset, $batch_size );

		// leave out the ones that eBay has removed. If one is in stock again, only a full revise can add it
		foreach ( $variations as $key => $var ) {
			if ( ! in_array( (string) $var['sku'], $this->removed, true ) ) continue;
			if ( self::getVariationQuantity( $var, $listing_item ) > 0 ) $this->has_new = true;
			unset( $variations[ $key ] );
		}
		if ( ! $variations ) return false;

		// check for profile price modifier
		$profile_data    = $listing_item['profile_data'] ?? [];
		$profile_details = is_array( $profile_data ) ? ( $profile_data['details'] ?? [] ) : [];
		$profile_price   = $profile_details['start_price'] ?? null;

		$variation_qtys = array();
		$sent           = array(); // the same after the filters
		foreach ( $variations as $var ) {
            $quantity = min( $max_quantity, $var['stock'] );

            // regard WooCommerce's Out Of Stock Threshold option - if enabled
            if ( $out_of_stock_threshold = get_option( 'woocommerce_notify_no_stock_amount' ) ) {
                if ( 1 == get_option( 'wplister_enable_out_of_stock_threshold' ) ) {
                    $quantity = $quantity - $out_of_stock_threshold;
                }
            }

            if ( $quantity < 0 ) $quantity = 0; // prevent error for negative qty

            // handle fixed quantity
            if ( $fix_quantity ) $quantity = $fix_quantity;

            $quantity = self::getQuantityWithoutNumber( $quantity, $var['post_id'], $profile_details );

            /**
             * Set the product's price.
             *
             * Check for a custom Start Price in the parent and use it if it exists. Otherwise, load the price of the
             * default variation.
             */
            $product_start_price = get_post_meta( $var['post_id'], '_ebay_start_price', true );
            if ( get_option( 'wplister_enable_custom_product_prices', 1 ) && $product_start_price ) {
                if ( 0 == get_option( 'wplister_apply_profile_to_ebay_price', 0 ) ) {
                    // default behavior - always use the _ebay_start_price if present
                    $start_price = $product_start_price;
                    WPLE()->logger->info( 'Custom product price: '. $product_start_price );
                } else {
                    // Apply the profile pricing rule on the _ebay_start_price
                    $start_price = ListingsModel::applyProfilePrice( $product_start_price, $profile_details['start_price'] );
                    WPLE()->logger->info( 'Custom product price from profile: '. $start_price );
                }
            } else {
                // Use the price of the default variation
                $start_price = $var['price'];
                $start_price = ListingsModel::applyProfilePrice( $start_price, $profile_details['start_price'] );
            }
            /*if ( get_option( 'wplister_apply_profile_to_ebay_price', 0 ) ) {
                // apply profile price - if set
                $var['price'] = empty( $profile_price ) ? $var['price'] : self::applyProfilePrice( $var['price'], $profile_price );
            }*/

			$stat = new InventoryStatusType();
			$stat->setItemID( self::getEbayIDFromID($id) );
			$stat->setSKU( $var['sku'] );
			if ( null !== $quantity ) $stat->setQuantity( $quantity );

            // skip price when revising inventory during checkout - or when promotional sale is active
            $skip_price_update = apply_filters_deprecated( 'wplister_revise_inventory_status_skip_price', array(false, $id, $listing_item), '2.8.4', 'wple_revise_inventory_status_skip_price' );
            $skip_price_update = apply_filters( 'wple_revise_inventory_status_skip_price', $skip_price_update, $id, $listing_item );
            if ( ! $skip_price_update ) {
                $stat->setStartPrice( ItemBuilderModel::dbSafeFloatval( $start_price ) );
            }

            $stat = apply_filters( 'wple_revise_variable_inventory_status_object', $stat, $var, $id, $post_id, $listing_item, $variations );

			$sent[ $var['sku'] ] = $stat instanceof InventoryStatusType ? $stat->getQuantity() : null;
			$req->addInventoryStatus( $stat );
			WPLE()->logger->info( "Revising inventory status for product variation #$id ($post_id) - sku: ".$stat->SKU." - qty: ".$stat->Quantity );

			$variation_qtys[ $var['sku'] ] = $quantity;
		}

		// revise inventory
		WPLE()->logger->debug( "Request: ".print_r($req,1) );
		$res = $this->_cs->ReviseInventoryStatus($req);

		// Without Out Of Stock Control eBay removes a variation that is sold out (21916620), and refuses the whole request if it
		// names a removed one (21916799, along with the general 36), without telling which. A stored 0 does not tell either, it can
		// be wrong: older versions stored quantities that eBay had refused.
		$codes = self::getErrorCodes( $res );
		if ( in_array( 21916799, $codes ) ) {
			return $this->reviseWithoutRemovedVariations( $res, $id, $post_id, $listing_item, $session, $variations, $max_quantity, $fix_quantity );
		}

		// process result and update variation cache
		$InventoryStatusNodes = ($res && method_exists($res, 'getInventoryStatus')) ? $res->getInventoryStatus() : false;
		WPLE()->logger->debug( "ReviseInventoryStatus response node: ".print_r( $InventoryStatusNodes, 1) );
		if ( is_array($InventoryStatusNodes) && 'Failure' !== $res->getAck() ) { // a refused request names the quantities as well

			$listing_item = self::getItem( $id );
			$item_variations = maybe_unserialize( $listing_item['variations'] );
			if ( ! is_array( $item_variations ) ) $item_variations = array();
			foreach ( $InventoryStatusNodes as $node ) {

				// find variation in cache
				// ReviseInventoryStatus is only used if there are SKUs, so we don't need to generate key from attributes (which are not provided in the result anyway)
				$key = $node->SKU;

                /**
                 * The $node->Quantity value should not be used to determine the current stock quantity
                 * of $variations[$key] because as per the [eBay API](https://developer.ebay.com/devzone/xml/docs/reference/ebay/types/InventoryStatusType.html),
                 * the Quantity attribute is actually the sum of the current quantity and the number of sold items.
                 *
                 * The most accurate way of doing this is to GetItem but for now, let's rely on the quantity value that was sent to eBay.
                 */

				// update variations cache
				if ( isset( $item_variations[$key] ) ) {
                    if ( isset( $variation_qtys[ $key ] ) ) $item_variations[$key]['stock'] = $variation_qtys[ $key ];
					$item_variations[$key]['price'] = $node->StartPrice->value;
				}

				// if zero stock, remove from cache - eBay does the same

                // node->Quantity is not always returned so make sure to skip removing the variation
                // from the cache if the Quantity is not available #560068
				if ( isset($node->Quantity) && $node->Quantity == 0 ) {
				    WPLE()->logger->info( 'node->Quantity is 0 - removing variation '. $key .' from the cache' );
				    unset( $item_variations[$key] );
                }

			}
			self::updateListing( $id, array( 'variations' => maybe_serialize( $item_variations ) ) );

			// node->Quantity includes what was sold, so it does not tell which ones eBay has removed, but the warning does.
			// Never the last one: that one stays on eBay
			$stored = self::getStoredQuantities( $id );
			if ( in_array( 21916620, self::getErrorCodes( $res, true ) ) && array_filter( $stored ) ) {
				self::forgetVariations( $id, array_keys( array_filter( $sent, function ( $quantity ) { return is_numeric( $quantity ) && 0 == $quantity; } ) ) );
			}

		}


		return $res;

	} // reviseVariableInventoryStatus()


	/**
	 * eBay refused these variations because at least one of them is not on the listing (21916799). The listing is read from eBay, and
	 * the others are sent again without it.
	 *
	 * @return object|false  eBay's answer: the refused one if an error is left, false if there is nothing else to send
	 */
	private function reviseWithoutRemovedVariations( $res, $id, $post_id, $listing_item, $session, $variations, $max_quantity, $fix_quantity ) {
		$listed = $this->getListedOnEbay( $listing_item['ebay_id'] );
		$skus   = array_map( 'strval', array_column( $variations, 'sku' ) );
		$name   = "Listing #$id: eBay refused the update of " . implode( ', ', $skus ) . ' (' . implode( ', ', self::getErrorCodes( $res ) ) . '). ';

		// not known which one: each on its own
		if ( false === $listed ) {
			self::logForSupport( $name . 'The listing could not be read from eBay. ' . ( count( $skus ) > 1 ? 'Each one is sent on its own.' : '' ) );
			if ( count( $skus ) < 2 ) return $res;
			$refused = $accepted = false;
			foreach ( $variations as $var ) {
				$one = $this->reviseVariableInventoryStatus( $id, $post_id, $listing_item, $session, array( $var ), $max_quantity, $fix_quantity, 0, 1 );
				if ( self::isConnectionLost( $one ) ) return $one;
				if ( self::isAccepted( $one ) ) $accepted = $one;
				elseif ( ! $refused ) $refused = $one;
			}
			return $refused ?: $accepted;
		}

		$stored   = array_map( 'strval', array_keys( self::getStoredQuantities( $id ) ) );
		$known    = array_merge( $stored, array_map( 'strval', array_column( ProductWrapper::getVariations( $post_id ), 'sku' ) ) );
		$for_sale = array_map( 'strval', array_keys( array_filter( $listed, function ( $left ) { return $left > 0; } ) ) );
		$unknown  = array_diff( $for_sale, array_diff( $known, array( '' ) ) );
		$error    = false;

		if ( $unknown ) {
			// the SKU was changed on eBay? Then the variation is still for sale: nothing is forgotten and the error stays visible
			$left_out = array_diff( $skus, $for_sale );
			$error    = $res;
			self::logForSupport( $name . "For sale on eBay, but not known to WP-Lister: '" . implode( "', '", $unknown ) . "'. Was the SKU changed on eBay?" );
		} else {
			// first the ones that are not listed at all. eBay can list a removed one because of earlier sales, with nothing left
			$left_out = array_diff( $skus, array_map( 'strval', array_keys( $listed ) ) );
			$removed  = $left_out ? array_diff( $stored, array_map( 'strval', array_keys( $listed ) ) ) : array_diff( $skus, $for_sale );
			if ( ! $left_out ) $left_out = $removed;
			if ( $removed ) {
				self::logForSupport( $name . 'Read from eBay: no longer for sale and not sent again until back in stock: ' . implode( ', ', $removed ) );
				self::forgetVariations( $id, $removed );
				$this->removed = array_merge( $this->removed, $removed );
				foreach ( $variations as $var ) {
					if ( in_array( (string) $var['sku'], $removed, true ) && self::getVariationQuantity( $var, $listing_item ) > 0 ) $this->has_new = true;
				}
			}
			// not stored: the SKU was changed in the shop, and the old one can still be for sale
			if ( array_diff( $left_out, $removed ) ) $error = $res;
		}
		if ( ! $left_out ) return $res;

		$others = array_filter( $variations, function ( $var ) use ( $left_out ) { return ! in_array( (string) $var['sku'], $left_out, true ); } );
		if ( ! $others ) return $error;
		$one = $this->reviseVariableInventoryStatus( $id, $post_id, $listing_item, $session, $others, $max_quantity, $fix_quantity, 0, count( $others ) );
		return self::isConnectionLost( $one ) || ! $error ? $one : $error;
	} // reviseWithoutRemovedVariations()

	// SKU => quantity left. Read once per update, false if that is not possible
	private function getListedOnEbay( $ebay_id ) {
		if ( null !== $this->listed_on_ebay ) return $this->listed_on_ebay;
		$req = new GetItemRequestType();
		$req->setItemID( $ebay_id );
		$res   = $this->_cs->GetItem( $req );
		$nodes = self::isAccepted( $res ) && is_object( $res->Item ) && is_object( $res->Item->Variations ) ? $res->Item->Variations->Variation : false;
		if ( ! is_array( $nodes ) || ! $nodes ) return $this->listed_on_ebay = false;
		$listed = array();
		foreach ( $nodes as $node ) { // no isset() and no ??: the fields of the eBay classes are protected, it would always be false
			$left = intval( $node->Quantity ) - ( is_object( $node->SellingStatus ) ? intval( $node->SellingStatus->QuantitySold ) : 0 );
			$listed[ (string) $node->SKU ] = max( $left, $listed[ (string) $node->SKU ] ?? 0 );
		}
		return $this->listed_on_ebay = $listed;
	} // getListedOnEbay()

	private static function isConnectionLost( $res ) {
		return $res instanceof EbatNs_ResponseError && WPLE_ConnectionRetry::isConnectionError( $res->getErrors() );
	} // isConnectionLost()

	// take these out of the variations cache, so they are not named again
	private static function forgetVariations( $id, $skus ) {
		$cached = maybe_unserialize( self::getItem( $id )['variations'] );
		if ( ! is_array( $cached ) ) return;
		$skus   = array_map( 'strval', $skus );
		$cached = array_filter( $cached, function ( $cv ) use ( $skus ) { return ! in_array( (string) ( $cv['sku'] ?? '' ), $skus, true ); } );
		self::updateListing( $id, array( 'variations' => maybe_serialize( $cached ) ) );
	} // forgetVariations()

	// SKU => quantity on eBay according to the variations cache
	private static function getStoredQuantities( $id ) {
		$stored = array();
		foreach ( (array) maybe_unserialize( self::getItem( $id )['variations'] ) as $cv ) {
			if ( isset( $cv['sku'] ) ) $stored[ $cv['sku'] ] = is_numeric( $cv['stock'] ?? null ) ? intval( $cv['stock'] ) : null;
		}
		return $stored;
	} // getStoredQuantities()

	private static function isAccepted( $res ) {
		return is_object( $res ) && is_callable( array( $res, 'getAck' ) ) && in_array( $res->getAck(), array( 'Success', 'Warning' ), true );
	} // isAccepted()

	// also under WooCommerce > Status > Logs, because our own log is off by default
	private static function logForSupport( $msg ) {
		WPLE()->logger->info( $msg );
		if ( function_exists( 'wc_get_logger' ) ) wc_get_logger()->notice( $msg, array( 'source' => 'WPLE' ) );
	} // logForSupport()

	// is any of these variations still for sale?
	private static function hasStockLeft( $variations, $listing_item ) {
		foreach ( (array) $variations as $var ) {
			if ( self::getVariationQuantity( $var, $listing_item ) > 0 ) return true;
		}
		return false;
	} // hasStockLeft()


	static function checkVariationSKUs( $variations ) {
		$VariationsSkuAreUnique = true;
		$VariationsSkuMissing   = false;
		$VariationsSkuArray     = array();

		// check each variation
		foreach ($variations as $var) {

			// SKUs must be unique - if present
			if ( ($var['sku']) != '' ) {
				if ( in_array( $var['sku'], $VariationsSkuArray )) {
					$VariationsSkuAreUnique = false;
				} else {
					$VariationsSkuArray[] = $var['sku'];
				}
			} else {
				$VariationsSkuMissing = true;
			}

		}

		if ( $VariationsSkuMissing )
			return false;

		if ( ! $VariationsSkuAreUnique )
			return false;

		return true;
	} // checkVariationSKUs()


	static function thisListingHasPromotionalSale( $listing ) {

		// fetch item from DB unless item array was provided
		if ( ! is_array( $listing ) ) {
			$listing = self::getItem( $listing );
			if ( ! $listing ) return false;
		}

		// get listing details
		$details = self::decodeObject( $listing['details'], false, true );
		if ( ! $details ) return false;
		if ( ! is_object($details) ) return false;

		// check whether promotional sale is enabled
        if ( !is_callable( array( $details, 'getSellingStatus' ) ) ) {
            return false;
        }

		$SellingStatus = $details->getSellingStatus();
		if ( ! $SellingStatus ) return false;

		$PromotionalSaleDetails = $SellingStatus->getPromotionalSaleDetails();
		if ( ! $PromotionalSaleDetails ) return false;

		// get promotional sale details
		$OriginalPrice = $PromotionalSaleDetails->getOriginalPrice()->value;
		$StartTime     = $PromotionalSaleDetails->getStartTime();
		$EndTime       = $PromotionalSaleDetails->getEndTime();

		// check whether sale is active
		if ( strtotime( $StartTime ) > time() ) return false;
		if ( strtotime( $EndTime   ) < time() ) return false;

		WPLE()->logger->info('Item '.$listing['id'].' has an active promotional sale. Original price: '.$OriginalPrice);
		return $OriginalPrice;
	} // thisListingHasPromotionalSale()

	static function thisListingUsesOutOfStockControl( $listing_item ) {
		if ( ! is_array( $listing_item ) ) return false;

		// only GTC listings can use OOSC
		if ( $listing_item['listing_duration'] != 'GTC' ) return false;

		return self::thisAccountUsesOutOfStockControl( $listing_item['account_id'] );
	} // thisListingUsesOutOfStockControl()

	static function thisAccountUsesOutOfStockControl( $account_id ) {
		if ( ! $account_id ) $account_id = get_option( 'wplister_default_account_id' );

		$accounts = WPLE()->accounts;
		if ( isset( $accounts[ $account_id ] ) && ( $accounts[ $account_id ]->oosc_mode == 1 ) ) {
			return true;
		}

		return false;
	} // thisAccountUsesOutOfStockControl()


	/**
	 * "Manage stock" is off: the stock status of WooCommerce counts, not a number that is still stored.
	 *
	 * @param int $post_id product or variation
	 * @return bool|null true: in stock, but nobody knows how many. false: sold out. null: there is a stock number to go by
	 */
	static function isInStockWithoutNumber( $post_id ) {
		$product = wc_get_product( $post_id );
		// not managing_stock(): with stock management off for the whole shop, the number of a product that has it on counts as before
		if ( ! $product || $product->get_manage_stock() || $product->is_type( 'bundle' ) ) return null;
		if ( 'on' == get_post_meta( $post_id, '_ebay_is_disabled', true ) ) return null; // a variation hidden from eBay has a stock of 0

		// a stock filter that knows the number gives the same answer for any value. intval( $stock ) and the like do not
		$filtered = array();
		foreach ( array( null, 1000000 ) as $stock ) {
			$stock      = apply_filters_deprecated( 'wplister_get_stock', array( $stock, $post_id ), '2.8.4', 'wple_get_stock' );
			$filtered[] = apply_filters( 'wple_get_stock', $stock, $post_id );
		}
		if ( is_numeric( $filtered[0] ) && ( $filtered[0] > 0 || $filtered[0] == $filtered[1] ) ) return null;

		return 'outofstock' !== $product->get_stock_status( 'edit' );
	} // isInStockWithoutNumber()

	/** Is something in stock without a number? Then there is no reason to end the listing */
	private static function hasStockWithoutNumber( $listing_item ) {
		$post_id = $listing_item['post_id'];
		$ids     = ProductWrapper::hasVariations( $post_id ) ? array_column( ProductWrapper::getVariations( $post_id ), 'post_id' ) : array( $post_id );
		foreach ( $ids as $id ) {
			if ( self::isInStockWithoutNumber( $id ) ) return true;
		}
		return false;
	} // hasStockWithoutNumber()

	/**
	 * The quantity to send if "Manage stock" is off
	 *
	 * @param int|null $quantity  worked out from the stored number and the fixed quantity
	 * @param array    $details   of the profile
	 * @return int|null           null: the quantity on eBay stays as it is
	 */
	static function getQuantityWithoutNumber( $quantity, $post_id, $details ) {
		$in_stock = self::isInStockWithoutNumber( $post_id );
		if ( null === $in_stock ) return $quantity;

		$fixed = intval( $details['quantity'] ?? 0 );
		$rule  = intval( $details['restrict_fixed_quantity'] ?? 0 );
		if ( $fixed > 0 && ( $in_stock || 1 !== $rule ) ) return $fixed; // rule 1: only products in stock
		return $in_stock ? null : 0;
	} // getQuantityWithoutNumber()

	/**
	 * A listing of a single product whose own stock is sent to eBay. Not a bundle, no fixed quantity from the profile,
	 * no stock kept on the parent, and no filter which leaves the quantity out. If it is not locked: no split variation and
	 * no product with "Manage stock" off either.
	 */
	private static function isSimpleListing( $listing_item ) {
		if ( intval( $listing_item['profile_data']['details']['quantity'] ?? 0 ) > 0 ) return false;
		if ( ProductWrapper::hasVariations( $listing_item['post_id'] ) ) return false;
		if ( apply_filters( 'wple_revise_inventory_status_skip_quantity', false, $listing_item['id'], $listing_item ) ) return false;

		$product = wc_get_product( $listing_item['post_id'] );
		if ( ! $product ) return false;
		if ( ! $listing_item['locked'] && ( $listing_item['parent_id'] || ! $product->managing_stock() ) ) return false;
		return ! $product->is_type( 'bundle' ) && 'parent' !== $product->managing_stock();
	} // isSimpleListing()

	/**
	 * Without Out Of Stock Control eBay refuses a quantity of 0 with error 515. Any other error along with it, or a 515 for
	 * any other quantity, is not that answer.
	 */
	private static function isZeroRefused( $res, $quantity ) {
		return is_numeric( $quantity ) && 0 == $quantity && array( 515 ) === self::getErrorCodes( $res );
	} // isZeroRefused()

	/** Codes of all errors (or all warnings), each one once */
	private static function getErrorCodes( $res, $warnings = false ) {
		// getErrors() is an empty string if eBay reports nothing
		$errors = is_object( $res ) ? $res->getErrors() : '';
		$codes  = array();
		foreach ( is_array( $errors ) ? $errors : array() as $error ) {
			if ( is_object( $error ) && ( $warnings ? 'Warning' : 'Error' ) == $error->getSeverityCode() ) $codes[ (int) $error->getErrorCode() ] = true;
		}
		return array_keys( $codes );
	} // getErrorCodes()

	/**
	 * Is a single product sold out for certain, at or below the out of stock threshold if that is enabled?
	 * Not if its stock is unknown. Backorders are not stock: 0 is sold out on eBay.
	 */
	private static function isCertainlySoldOut( $listing_item ) {
		$product = wc_get_product( $listing_item['post_id'] );
		if ( ! $product ) return false;
		$in_stock = self::isInStockWithoutNumber( $listing_item['post_id'] );
		if ( null !== $in_stock ) return ! $in_stock; // "Manage stock" is off: set by the seller
		if ( $product->managing_stock() && ! is_numeric( $product->get_stock_quantity( 'edit' ) ) ) return false;

		$stock     = ProductWrapper::getStock( $listing_item['post_id'] );
		$threshold = 1 == get_option( 'wplister_enable_out_of_stock_threshold' ) ? intval( get_option( 'woocommerce_notify_no_stock_amount' ) ) : 0;
		return is_numeric( $stock ) && intval( $stock ) <= $threshold;
	} // isCertainlySoldOut()


	static function checkStockLevel( $listing_item ) {
		if ( ! is_array( $listing_item) ) $listing_item = (array) $listing_item;

		$post_id         = $listing_item['post_id'];
		$profile_data    = $listing_item['profile_data'] ?? [];
		$profile_details = is_array( $profile_data ) ? ( $profile_data['details'] ?? [] ) : [];
		$locked          = $listing_item['locked'];

		if ( ProductWrapper::hasVariations( $post_id ) ) {

		    $variations = ProductWrapper::getVariations( $post_id );
		    $stock = 0;
		    $is_out = (bool) $variations;

		    foreach ( $variations as $var ) {
		        if ( false !== self::isInStockWithoutNumber( $var['post_id'] ) ) $is_out = false;
		        $var_stock = intval( self::getStockForLevel( $var['post_id'], $var['stock'], $profile_details ) );
                $stock += $var_stock > 0 ? $var_stock : 0;
		    }

		} else {

			$stock  = self::getStockForLevel( $post_id, ProductWrapper::getStock( $post_id ), $profile_details );
			$is_out = false === self::isInStockWithoutNumber( $post_id );

		}

		// fixed profile quantity will always be in stock - except for locked items, and if it is only for products in stock and WooCommerce says "Out of stock"
		$is_out = $is_out && 1 == ( $profile_details['restrict_fixed_quantity'] ?? 0 );
    	if ( ! $locked && ( intval( $profile_details['quantity'] ) > 0 ) && ! $is_out ) $stock = $profile_details['quantity'];
		WPLE()->logger->info( "checkStockLevel() result: ".$stock );

		return ( intval($stock) > 0 ) ? $stock : false;

	} // checkStockLevel()

	/** "Manage stock" off: the fixed quantity while in stock, 0 if WooCommerce says "Out of stock" */
	private static function getStockForLevel( $post_id, $stock, $details ) {
		$in_stock = self::isInStockWithoutNumber( $post_id );
		if ( false === $in_stock ) return 0;
		$fixed = intval( $details['quantity'] ?? 0 );
		return $in_stock && $fixed > 0 ? $fixed : $stock;
	} // getStockForLevel()


	function verifyAddItem( $id, $session )
	{
		// skip this item if item status not allowed
		$allowed_statuses = array( 'prepared', 'verified' );
		if ( ! $this->itemHasAllowedStatus( $id, $allowed_statuses ) ) return $this->result;

		// build item
		$ibm = new ItemBuilderModel();
		$item = $ibm->buildItem( $id, $session );
		if ( ! $ibm->checkItem($item) ) return $ibm->result;

		// eBay Motors (beta)
		if ( $item->Site == 'eBayMotors' ) $session->setSiteId( 100 );

		// preparation - set up new ServiceProxy with given session
		$this->initServiceProxy($session);

		// switch to FixedPriceItem if product has variations
		$listing_item = self::getItem( $id );
		// $useFixedPriceItem = ( ProductWrapper::hasVariations( $listing_item['post_id'] ) ) ? true : false;
		// $useFixedPriceItem = ( 'FixedPriceItem' == $listing_item['auction_type'] ) ? true : false;

		WPLE()->logger->info( "Verifying #$id: ".$item->Title );
		if ( self::listingUsesFixedPriceItem( $listing_item ) ) {

			$req = new VerifyAddFixedPriceItemRequestType();
			$req->setItem($item);

			WPLE()->logger->debug( "Request: ".print_r($req,1) );
			$res = $this->_cs->VerifyAddFixedPriceItem($req);

		} else {

			$req = new VerifyAddItemRequestType();
			$req->setItem($item);

			WPLE()->logger->debug( "Request: ".print_r($req,1) );
			$res = $this->_cs->VerifyAddItem($req);

		}

		// handle response and check if successful
		if ( $this->handleResponse($res) ) {

			// save listing fees to db
			$listingFee = self::getListingFeeFromResponse( $res );
			// $data['ebay_id'] = $res->ItemID;
			$data['fees'] = $listingFee;
			$data['status'] = 'verified';
			self::updateListing( $id, $data );

			WPLE()->logger->info( "Item #$id verified with ebay, getAck(): ".$res->getAck() );

		} // call successful
		self::processErrorsAndWarnings( $id, $this->result );

		return $this->result;

	} // verifyAddItem()


	static function processErrorsAndWarnings( $id, $preprocessed_result ) {
		// echo "<pre>preprocessed_result: ";print_r($preprocessed_result);echo"</pre>";#die();

		// handle errors and warnings
		$errors         = array();
		$warnings       = array();
		$listing_data   = array();

		if ( is_array( $preprocessed_result->errors ) )
		foreach ( $preprocessed_result->errors as $original_error_obj ) {

			// clone error object and remove HtmlMessage
			$error_obj = clone $original_error_obj;
			unset( $error_obj->HtmlMessage );

			if ( 'Error' == $error_obj->SeverityCode ) {
				$errors[]         = $error_obj;
			} elseif ( 'Warning' == $error_obj->SeverityCode ) {
				$warnings[]       = $error_obj;
			}

		} // foreach error or warning


		// update listing
		if ( ! empty( $errors ) ) {

			// $listing_data['status']  = 'failed';
			$listing_data['last_errors'] = serialize( WPLE_ConnectionRetry::addState( $id, array( 'errors' => $errors, 'warnings' => $warnings ) ) );
			self::updateListing( $id, $listing_data );
			// WPLE()->logger->info('changed status to FAILED: '.$id);

		} elseif ( ! empty( $warnings ) ) {

			// $listing_data['status']  = 'published';
			$listing_data['last_errors'] = serialize( array( 'errors' => $errors, 'warnings' => $warnings ) );
			self::updateListing( $id, $listing_data );
			// WPLE()->logger->info('changed status to published: '.$id);

		} else {

			$listing_data['last_errors'] = '';
			self::updateListing( $id, $listing_data );

		}

		// echo "<pre>id: ";print_r($id);echo"</pre>";#die();
		// echo "<pre>data: ";print_r($listing_data);echo"</pre>";#die();

	} // processErrorsAndWarnings()


	function endItem( $id, $session, $sold_out = false )
	{
		// skip this item if item status not allowed
		$allowed_statuses = array( 'published', 'changed' );
		if ( ! $this->itemHasAllowedStatus( $id, $allowed_statuses ) ) return $this->result;

		// preparation - set up new ServiceProxy with given session
		$this->initServiceProxy($session);

		// get eBay ID
		$item = self::getItem( $id );
		$item_id = $item['ebay_id'];

		$req = new EndItemRequestType(); # ***
        $req->setItemID( $item_id );
        // $req->setEndingReason('LostOrBroken');
        $req->setEndingReason('NotAvailable');

		WPLE()->logger->info( "calling EndItem($id) #$item_id " );
		WPLE()->logger->debug( "Request: ".print_r($req,1) );
		$res = $this->_cs->EndItem($req); # ***
		WPLE()->logger->info( "EndItem() Complete #$item_id" );
		WPLE()->logger->debug( "Response: ".print_r($res,1) );

		// handle response and check if successful
		if ( $this->handleResponse($res) ) {

			// save ebay ID and fees to db
			$data['end_date'] = $res->EndTime;
			$data['status'] = 'ended';

			// mark as sold if no stock remaining
			if ( $sold_out || ! self::checkStockLevel( $item ) )
				$data['status'] = 'sold';

			// update listing status
			if ( 17 == $this->handle_error_code ) {
				$auto_archive_enabled = get_option( 'wplister_auto_archive_listings', 1 );
				$data['status'] = $auto_archive_enabled ? 'archived' : 'ended';
				if ( !$auto_archive_enabled ) {
					WPLE()->logger->info( sprintf( 'Error code 17 detected - Listing #%d status changed to "ended" (auto-archive disabled)', $id ) );
				}
			}
			self::updateListing( $id, $data );

			WPLE()->logger->info( "Item #$id was ended manually. " );

			do_action( 'wplister_ended_item', $id, $item, $res );

		} // call successful
		self::processErrorsAndWarnings( $id, $this->result );

		return $this->result;

	} // endItem()


	function itemHasAllowedStatus( $id, $allowed_statuses )
	{
		$item = self::getItem( $id );
		if ( in_array( $item['status'], $allowed_statuses ) ) {
			return true;
		} else {
			WPLE()->logger->info("skipped item $id with status ".$item['status']);
			WPLE()->logger->debug("allowed_statuses: ".print_r($allowed_statuses,1) );
			$msg = sprintf( 'Skipped %s item "%s" as its listing status is neither %s', $item['status'], wple_esc_data( $item['auction_title'] ), join( ' nor ', $allowed_statuses ) );
			if ( sizeof($allowed_statuses) == 1 )
				$msg = sprintf( 'Skipped %s item "%s" as its listing status is not %s', $item['status'], wple_esc_data( $item['auction_title'] ), join( ' or ', $allowed_statuses ) );


            wple_show_message( $msg, 'error' );

			// create error object
			$errorObj = new stdClass();
			$errorObj->SeverityCode = 'Info';
			$errorObj->ErrorCode 	= 102;
			$errorObj->ShortMessage = 'Invalid listing status';
			$errorObj->LongMessage 	= $msg;
			$errorObj->HtmlMessage 	= $msg;
			// $errors[] = $errorObj;

			// save results as local property
			$this->result = new stdClass();
			$this->result->success = false;
			$this->result->errors  = array( $errorObj );

			return false;
		}

	} // itemHasAllowedStatus()


	static function getListingFeeFromResponse( $res )
	{

		$fees = new FeesType();
		$fees = $res->GetFees();
		if ( ! $fees ) return false;
		foreach ($fees->getFee() as $fee) {
			if ( $fee->GetName() == 'ListingFee' ) {
				$listingFee = $fee->GetFee()->getTypeValue();
			}
			WPLE()->logger->debug( 'FeeName: '.$fee->GetName(). ' is '. $fee->GetFee()->getTypeValue().' '.$fee->GetFee()->getTypeAttribute('currencyID') );
		}
		return $listingFee;

	} // getListingFeeFromResponse()


	public function getLatestDetails( $ebay_id, $session ) {

		// preparation
		$this->initServiceProxy($session);

		// $this->_cs->setHandler('ItemType', array(& $this, 'updateItemDetail'));

		// download the shipping data
		$req = new GetItemRequestType();
        $req->setItemID( $ebay_id );

		$res = $this->_cs->GetItem($req);

		// handle response and check if successful
		if ( $this->handleResponse($res) ) {
			WPLE()->logger->info( "Item #$ebay_id was fetched from eBay... ".$res->ItemID );
			return $res->Item;
		} // call successful

		return $this->result;

	}

	public function updateItemDetails( $id, $session, $is_second_request = false ) {

		// get item data
		$item = self::getItem( $id );

		// preparation
		$this->initServiceProxy($session);

		$this->_cs->setHandler('ItemType', array(& $this, 'handleItemDetail'));

		// download the shipping data
		$req = new GetItemRequestType();
        $req->setItemID( $item['ebay_id'] );
        $req->setIncludeWatchCount( true );
		#$req->setDetailName( 'PaymentOptionDetails' );
		#$req->setActiveList( true );

		$res = $this->_cs->GetItem($req);

		// handle response and check if successful
		if ( $this->handleResponse($res, $is_second_request ) ) {
			WPLE()->logger->info( "Item #$id was updated from eBay, ItemID is ".$item['ebay_id'] );

			// archive listing if API returned error 17: "This item cannot be accessed..."
			if ( 17 == $this->handle_error_code ) {
				$auto_archive_enabled = get_option( 'wplister_auto_archive_listings', 1 );
				$data = array();
				$data['status'] = $auto_archive_enabled ? 'archived' : 'ended';
				self::updateListing( $id, $data );
				if ( !$auto_archive_enabled ) {
					WPLE()->logger->info( sprintf( 'Error code 17 detected - Listing #%d status changed to "ended" (auto-archive disabled)', $id ) );
				}
			}

			do_action( 'wplister_updated_item_details', $id, $item );

		} // call successful

		return $this->result;

	}


	function handleItemDetail( $type, $Detail )
	{
		global $wpdb;
		$listing = new Listing();

		//#type $Detail ItemType

		// map ItemType to DB columns
		$data = self::mapItemDetailToDB( $Detail );

		$data = apply_filters( 'wple_data_pre_handleItemDetail', $data, $Detail );

		WPLE()->logger->debug('Detail: '.print_r($Detail,1) );
		WPLE()->logger->debug('data: '.print_r($data,1) );
		if ( ! $Detail->ItemID ) return true; // avoid problems when item does not exist anymore

        // Update WatchCount #50534
        if ( isset( $data['watch_count'] ) ) {
            $post_id  = WPLE_ListingQueryHelper::getPostIDFromEbayID( $Detail->ItemID );

            if ( $post_id ) {
                update_post_meta( $post_id, '_ebay_watch_count', $data['watch_count'] );
            }

            // unset so it doesnt get inserted into the ebay_auctions table
            unset( $data['watch_count'] );
        }

        if ( !empty( $data ) ) {
            $result = $wpdb->update( $this->tablename, $data, array( 'ebay_id' => $Detail->ItemID ) );
            if ( $result === false ) {
                WPLE()->logger->error('sql: '.$wpdb->last_query );
                WPLE()->logger->error( $wpdb->last_error );
            }
        }


		// check for an updated ItemID

		// if item was relisted manually on ebay.com
		if ( $Detail->ListingDetails->RelistedItemID ) {

			// keep item id in history
			self::addItemIdToHistory( $Detail->ItemID, $Detail->ItemID );

			// mark as relisted - ie. should be updated once again
			$wpdb->update( $this->tablename, array( 'status' => 'relisted' ), array( 'ebay_id' => $Detail->ItemID ) );

			// update the listings ebay_id
			$wpdb->update( $this->tablename, array( 'ebay_id' => $Detail->ListingDetails->RelistedItemID ), array( 'ebay_id' => $Detail->ItemID ) );

		}

		// if item was relisted through WP-Lister
		if ( $Detail->RelistParentID ) {

			// if listing is still active, it was not relisted!
			// RelistParentID can also be set when "Sell similar item" is used - even with the api docs saying otherwise
			if ( $Detail->SellingStatus->ListingStatus != 'Active' ) {

				// keep item id in history
				self::addItemIdToHistory( $Detail->ItemID, $Detail->RelistParentID );

			}

		}

		#WPLE()->logger->info('sql: '.$wpdb->last_query );
		#WPLE()->logger->info( $wpdb->last_error );
        do_action( 'wple_post_handleItemDetail', $Detail, $data );

		return true;
	} // handleItemDetail()

	/**
	 * Map the listing properties so the fieldnames match those used in the ebay_auctions table
	 * @param $listing_data
	 * @return array
	 */
	public static function mapListingToDB( $listing_data ) {
		$map = [
			'title'         => 'auction_title',
			'content'       => 'post_content',
			'type'          => 'auction_type',
			'duration'      => 'listing_duration',
			'view_item_url' => 'ViewItemURL',
			'gallery_url'   => 'GalleryURL',
		];

		// remove product_properties
		unset( $listing_data['product_properties'] );

		$new_data = [];
		foreach ( $listing_data as $field => $value ) {
			if ( isset( $map[ $field ] ) ) {
				$new_data[ $map[$field] ] = $value;
			} else {
				$new_data[ $field ] = $value;
			}
		}

		return $new_data;
	}
	static function mapItemDetailToDB( $Detail )
	{
		//#type $Detail ItemType
		$data['ebay_id'] 			= $Detail->ItemID;
		$data['auction_title'] 		= $Detail->Title;
		$data['auction_type'] 		= $Detail->ListingType;
		$data['listing_duration'] 	= $Detail->ListingDuration;
		$data['date_published']     = self::convertEbayDateToSql( $Detail->ListingDetails->StartTime );
		$data['end_date']     		= self::convertEbayDateToSql( $Detail->ListingDetails->EndTime );
		$data['price'] 				= $Detail->SellingStatus->CurrentPrice->value;
		$data['quantity_sold'] 		= $Detail->SellingStatus->QuantitySold;
		$data['quantity'] 			= $Detail->Quantity;
		$data['watch_count']		= $Detail->WatchCount;
		// $data['quantity'] 		= $Detail->Quantity - $Detail->SellingStatus->QuantitySold; // this is how it should work in the future...
		$data['ViewItemURL'] 		= $Detail->ListingDetails->ViewItemURL;
		$data['GalleryURL'] 		= $Detail->PictureDetails->PictureURL[0];

		// check if this item has variations
        if ( $Detail->getVariations() && count( $Detail->Variations->Variation ) > 0 ) {

			$variations = array();
			foreach ($Detail->Variations->Variation as $Variation ) {
				$new_var = array();
				$new_var['sku']      = $Variation->SKU;
				$new_var['price']    = $Variation->StartPrice->value;
				$new_var['stock']    = $Variation->Quantity - $Variation->SellingStatus->QuantitySold;
				$new_var['sold']     = $Variation->SellingStatus->QuantitySold;

				$new_var['variation_attributes'] = array();
				foreach ( $Variation->VariationSpecifics as $VariationSpecifics ) {
					$name = $VariationSpecifics->Name;
					$new_var['variation_attributes'][ $name ] = $VariationSpecifics->Value[0];
				}

				// use SKU as array key - or generate key from attributes
				$key = $Variation->SKU;
				if ( ! $key ) $key = self::generateVariationKeyFromAttributes( $new_var['variation_attributes'] );

				// add variation to cache
				$variations[$key] = $new_var;
			}
			$data['variations'] = maybe_serialize( $variations );
			WPLE()->logger->info('updated variations cache: '.print_r($variations,1) );
			// echo "<pre>";print_r($variations);echo"</pre>";

			// if this item has variations, we don't update quantity
			unset( $data['quantity'] );
			WPLE()->logger->info('skip quantity for variation #'.$Detail->ItemID );
		}

		// set status to ended if end_date is in the past
		// if ( time() > mysql2date('U', $data['end_date']) ) {

		// set status to ended if ListingStatus is Ended or Completed
		if ( $Detail->SellingStatus->ListingStatus != 'Active' ) {
			$data['status'] 		= 'ended';

			// but mark as sold if no stock remaining
			// $lm = new ListingsModel();
			$item = self::getItemByEbayID( $data['ebay_id'] );
			if ( $item && ! self::checkStockLevel( $item ) ) $data['status'] = 'sold';

			// a listing which was ended at the out of stock threshold stays sold, or auto relist would pick it up
			$item = (array) $item;
			if ( 'sold' == ( $item['status'] ?? '' ) && self::isSimpleListing( $item ) && self::isCertainlySoldOut( $item ) ) $data['status'] = 'sold';

		} else {
			$data['status'] 		= 'published';
		}

		$data['details'] = self::encodeObject( $Detail );

		return $data;
	} // mapItemDetailToDB()



	static public function updateListing( $id, $data ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		// handle NULL values
		foreach ($data as $key => $value) {
			if ( NULL === $value ) {
				if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $key ) ) { unset( $data[ $key ] ); continue; } // column names only
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = NULL WHERE id = %s', $table, $key, $id ) );
				WPLE()->logger->info('SQL to set NULL value: '.$wpdb->last_query );
				WPLE()->logger->info( $wpdb->last_error );
				unset( $data[$key] );
				if ( empty($data) ) return;
			}
		}

		// update
		$wpdb->update( $table, $data, array( 'id' => $id ) );

		WPLE()->logger->debug('sql: '.$wpdb->last_query );
		WPLE()->logger->info( $wpdb->last_error );
	}

	static public function updateWhere( $where, $data ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		// update
		$wpdb->update( $table, $data, $where );
	}

	/**
	 * Log an archive action with complete details
	 *
	 * @param int $listing_id The listing ID being archived
	 * @param string $context The context (e.g., 'user', 'bulk', 'api', 'reset')
	 */
	public static function logArchiveAction( $listing_id, $context = 'user' ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		// Get listing details
		$listing = $wpdb->get_row( $wpdb->prepare(
			"SELECT auction_title, status FROM {$table} WHERE id = %d",
			$listing_id
		), ARRAY_A );

		if ( ! $listing ) {
			WPLE()->logger->warn( sprintf( 'Attempted to log archive action for non-existent listing #%d', $listing_id ) );
			return;
		}

		// Get current user info
		$current_user = wp_get_current_user();
		$user_login = $current_user->ID > 0 ? $current_user->user_login : 'system';
		$user_id = $current_user->ID > 0 ? $current_user->ID : 0;

		// Format timestamp
		$timestamp = current_time( 'mysql' );

		// Log the archive action
		WPLE()->logger->info( sprintf(
			'User %s (ID:%d) archived listing #%d (%s) from status "%s" via %s at %s',
			$user_login,
			$user_id,
			$listing_id,
			$listing['auction_title'],
			$listing['status'],
			$context,
			$timestamp
		) );
	}

	public function updateEndedListings( $session ) {
		global $wpdb;


		// set listing status to archived for all listings with an end_date < 90 days in the past
		$auto_archive_enabled = get_option( 'wplister_auto_archive_listings', 1 );
		if ( $auto_archive_enabled ) {
			$items = WPLE_ListingQueryHelper::getAllOldListingsToBeArchived();
			WPLE()->logger->info('getAllOldListingsToBeArchived() found '.sizeof($items).' items');
			foreach ($items as $item) {
				// TODO: use self::updateWhere()
				$wpdb->update( $this->tablename, array( 'status' => 'archived' ), array( 'id' => $item['id'] ) );
				WPLE()->logger->info('updateEndedListings() changed item '.$item['id'].' to status archived');
			}
		} else {
			$items = WPLE_ListingQueryHelper::getAllOldListingsToBeArchived();
			WPLE()->logger->info( 'Skipping auto-archive of ' . sizeof($items) . ' old listings (disabled in settings)' );
		}


		// set listing status to ended for all listings with an end_date in the past
		$items = WPLE_ListingQueryHelper::getAllPastEndDate();
		WPLE()->logger->info('getAllPastEndDate() found '.sizeof($items).' items');

		$auto_update_ended_items = get_option( 'wplister_auto_update_ended_items' );

		foreach ($items as $item) {
			// if quantity sold is greater than quantity, mark as sold instead of ended
			// $status = intval( $item['quantity_sold'] ) < intval( $item['quantity'] ) ? 'ended' : 'sold';

            // check if details for ended items should be fetched from ebay automatically
			// diabled by default for performance reasons - it is not recommended to relist items on eBay anyway
            if ( $auto_update_ended_items ) {

				// check if an ended item has been relisted
				$oldItemID = $item['ebay_id'];
				$this->updateItemDetails( $item['id'], $session );

			}

			// default status is ended
			$status = 'ended';

			// load item details
			$item = self::getItem( $item['id'] );

			// check eBay available quantity first - if all were sold
			if ( intval( $item['quantity_sold'] ) >= intval( $item['quantity'] ) ) {

				// if eBay indicates item was sold, check WooCommerce stock - updateDetails does the same
				if ( ! self::checkStockLevel( $item ) )
					$status = 'sold';

			}

            WPLE()->logger->info( 'Checking for GTC listings' );
			// check item details to make sure we don't end GTC items
			// (if GTC listings are imported from eBay and assigned a listing profile not using GTC, they would be ended...)
            // #57454: Check for product-level ListingDuration and use it if present
            $product_listing_duration = get_post_meta( $item['post_id'], '_ebay_listing_duration', true );
            $actual_listing_duration = $product_listing_duration ? $product_listing_duration : $item['listing_duration'];

            WPLE()->logger->info( '$actual_listing_duration: '. $actual_listing_duration );
            if ( 'GTC' == $actual_listing_duration ) {
                WPLE()->logger->info('skipped GTC item, assuming it is still published: '.$item['ebay_id']);
                continue;
            } else {
                WPLE()->logger->debug( 'item[details]: '. print_r( $item['details'], 1 ) );
                //WPLE()->logger->debug( 'decoded item_details: '. print_r( $item_details, 1 ) );
            }

			// check if ebay ID has changed - ie. item has been relisted
            if ( $auto_update_ended_items ) {

				if ( $oldItemID != $item['ebay_id'] )
					$status = 'published';

			}


			$wpdb->update( $this->tablename, array( 'status' => $status ), array( 'id' => $item['id'] ) );
			WPLE()->logger->info('updateEndedListings() changed item '.$item['ebay_id'].' ('.$item['id'].') to status '.$status);
		}


		#WPLE()->logger->info('sql: '.$wpdb->last_query );
		#WPLE()->logger->info( $wpdb->last_error );
	}


	// set quantity and regarding quantity_sold
	// (Item.Quantity holds the total quantity of available and sold units combined)
	// $account_id is optional - default null preserves the previous cross-account behaviour
	// for any third-party caller; when given, only that account's listing rows are updated (#77653)
	static public function setListingQuantity( $post_id, $quantity, $account_id = null ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		// get current quantity_sold
		// an empty or zero $account_id means "unknown" - e.g. a profile created before
		// wplister_default_account_id was ever set (ProfilesModel.php:133 reads that option
		// without a default). Filtering on account_id = 0 would match no rows at all and the
		// quantity column would silently never be written, so fall back to the previous,
		// product-wide behaviour in that case (#77653)
		if ( ! empty( $account_id ) && intval( $account_id ) > 0 ) {
			$listings = WPLE_ListingQueryHelper::getAllListingsForProductAndAccount( $post_id, intval( $account_id ) );
		} else {
			$listings = WPLE_ListingQueryHelper::getAllListingsFromPostID( $post_id );
		}
		if ( empty($listings) ) return;

		foreach ( $listings as $listing_item ) {

			// get current quantity_sold
			$quantity_sold = $listing_item->quantity_sold;
			$row_qty       = $quantity + intval( $quantity_sold ); // local per-row sum, do NOT overwrite $quantity (#77653)

			$wpdb->update( $table, array( 'quantity' => $row_qty ), array( 'id' => $listing_item->id ) );

		}

	} // setListingQuantity()

	/**
	 * @param int $post_id
	 * @param Listing $listing
	 * @param string $sold_sku  the variation that was just sold on this eBay listing
	 * @param int $sold_quantity
	 *
	 * @return void
	 */
    public static function setListingVariationsQuantity( $post_id, $listing, $sold_sku = '', $sold_quantity = 0 ) {
	    global $wpdb;
        WPLE()->logger->info( 'setListingVariationsQuantity for post #'. $post_id );

        $table = $wpdb->prefix . self::TABLENAME;

	    $product_variations = ProductWrapper::getVariations( $post_id );
        $variations = maybe_unserialize( @$listing->getVariations() );

        if ( is_array( $product_variations ) ) WPLE()->logger->debug( 'Found product variations: '. count( $product_variations ) );
        if ( is_array( $variations ) ) WPLE()->logger->debug( 'Found listing variations: '. count( $variations ) );

        if ( empty( $product_variations ) || empty( $variations ) ) {
            WPLE()->logger->info( 'Empty variations. Skipping.' );
            return;
        }

        foreach ( $product_variations as $var ) {
            WPLE()->logger->debug( 'Processing variation '. print_r( $var, true ) );
            if ( empty( $var['sku'] ) ) {
                WPLE()->logger->info( 'Product variation has no SKU. Skipping' );
                continue;
            }

            $sku = $var['sku'];
            if ( isset( $variations[ $sku ] ) ) {
                // a stored 0 means that eBay has 0: it stays until a new quantity is sent, whatever the shop has. And a 0 is only
                // stored when it was sent, or it would look unchanged and never be sent
                $is_zero = $listing->getEbayId() && ( 0 == $var['stock'] || 0 == ( $variations[ $sku ]['stock'] ?? null ) );
                // sold out by the sale: eBay has 0 as well. Not if eBay had more than what was sold: then the 0 still has to be sent
                if ( 0 == $var['stock'] && '' != $sold_sku && $sku == $sold_sku && is_numeric( $variations[ $sku ]['stock'] ?? null ) && $variations[ $sku ]['stock'] <= $sold_quantity ) $is_zero = false;
                if ( ! $is_zero ) $variations[ $sku ]['stock'] = $var['stock'];
                $variations[ $sku ]['price'] = \ProductWrapper::getPrice( $var['post_id'] );
                WPLE()->logger->info( 'SKU '. $sku .' new stock: '. $var['stock'] .' / new price: '. $variations[$sku]['price'] );
            }
        }

        $variations = serialize( $variations );

        $wpdb->update( $table, array( 'variations' => $variations ), array( 'id' => $listing->getId() ) );
    } // setListingVariationsQuantity()

    /**
     * Returns an array Listing IDs that's been marked as modified/changed
     * @param $post_id
     * @return int[]
     */
	public function markItemAsModified( $post_id ) {
		global $wpdb;

		WPLE()->logger->info( 'markItemAsModified #'. $post_id );
        $changed_ids = [];

		// get single listing for post_id
		$listing_id = WPLE_ListingQueryHelper::getListingIDFromPostID( $post_id );
        $this->reapplyProfileToItem( $listing_id );
        $changed_ids[] = $listing_id;

        WPLE()->logger->debug( 'Found listing #'. $listing_id .' from post #'. $post_id );

        // process all listings for post_id
		$listings = WPLE_ListingQueryHelper::getAllListingsFromPostID( $post_id );
		WPLE()->logger->debug( 'Found listings for post #'. $post_id .': '. print_r( $listings, true ) );
        if ( is_array( $listings ) && ( sizeof( $listings ) > 1 ) ) {
        	foreach ( $listings as $listing_item ) {
        	    // skip the matching listing from the first query
                if ( $listing_id == $listing_item->id ) {
                    continue;
                }

		        $this->reapplyProfileToItem( $listing_item->id );
		        $changed_ids[] = $listing_item->id;
        	}
        }

        // process split variations - fetched by parent_id
		$listings = WPLE_ListingQueryHelper::getAllListingsFromParentID( $post_id );
        if ( is_array( $listings ) ) {
        	foreach ( $listings as $listing_item ) {
		        $this->reapplyProfileToItem( $listing_item->id );
                $changed_ids[] = $listing_item->id;
				WPLE()->logger->info('reapplied profile to SPLIT variation for post_id '.$post_id.' - listing_id: '.$listing_item->id );
        	}
        }

        return array_unique( $changed_ids );

		// set published items to changed
		// $wpdb->update( $this->tablename, array( 'status' => 'changed' ), array( 'status' => 'published', 'post_id' => $post_id ) );

		// set verified items to prepared
		// $wpdb->update( $this->tablename, array( 'status' => 'prepared' ), array( 'status' => 'verified', 'post_id' => $post_id ) );
	}


	static public function reSelectListings( $ids ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		foreach( $ids as $id ) {
			$status = WPLE_ListingQueryHelper::getStatus( $id );
			if ( ( $status == 'published' ) || ( $status == 'changed' ) ) {
				$wpdb->update( $table, array( 'status' => 'changed_profile' ), array( 'id' => $id ) );
			} elseif ( $status == 'ended' ) {
				$wpdb->update( $table, array( 'status' => 'reselected'      ), array( 'id' => $id ) );
			} else {
				$wpdb->update( $table, array( 'status' => 'selected'        ), array( 'id' => $id ) );
			}
		}
	}

	static public function cancelSelectingListings() {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		// $selectedProducts = WPLE_ListingQueryHelper::selectedProducts();
		$selected = WPLE_ListingQueryHelper::getAllSelected();

		foreach( $selected as $listing ) {
			$id     = $listing['id'];
			$status = $listing['status'];
			if ( ( $status == 'changed_profile' ) ) {
				$wpdb->update( $table, array( 'status' => 'changed'  ), array( 'id' => $id ) );
			} elseif ( $status == 'reselected' ) {
				$wpdb->update( $table, array( 'status' => 'ended'    ), array( 'id' => $id ) );
			} else {
				$wpdb->update( $table, array( 'status' => 'archived' ), array( 'id' => $id ) );
			}
		}
	}


	/**
	 * Pair split listings with the product's variations (#77438, "Fix Listing Title").
	 * Never by array position. Per listing: the SKU stored on the listing row decides if it names exactly
	 * one variation. Otherwise the listing's own product ID and its stored attribute set (names and values
	 * compared case- and space-insensitively) are asked; if both name a variation they must agree.
	 * A variation claimed by two listings, a conflict or no match at all leaves the listing out.
	 *
	 * @param array $listings   rows of getAllListingsFromParentID() (objects or arrays)
	 * @param array $variations ProductWrapper::getListingVariations()
	 * @return array listing id => variation index
	 */
	static function pairSplitListingsWithVariations( $listings, $variations ) {
		$only = function ( $test ) use ( $variations ) {
			$hit = null;
			foreach ( $variations as $idx => $var ) {
				if ( ! $test( $var ) ) continue;
				if ( $hit !== null ) return null; // more than one: no answer
				$hit = $idx;
			}
			return $hit;
		};

		$claims = array();
		foreach ( $listings as $l ) {
			$l   = (array) $l;
			$sku = isset( $l['sku'] ) ? trim( (string) $l['sku'] ) : '';
			$pid = isset( $l['post_id'] ) ? intval( $l['post_id'] ) : 0;
			$key = self::splitAttributeKey( isset( $l['variations'] ) ? $l['variations'] : '' );

			$by_sku = $sku === '' ? null : $only( function ( $var ) use ( $sku ) { return isset( $var['sku'] ) && trim( (string) $var['sku'] ) === $sku; } );
			if ( $by_sku !== null ) {
				$claims[ $l['id'] ] = $by_sku;
				continue;
			}
			$by_pid  = $pid <= 0   ? null : $only( function ( $var ) use ( $pid ) { return intval( $var['post_id'] ) === $pid; } );
			$by_attr = $key === '' ? null : $only( function ( $var ) use ( $key ) { return ListingsModel::splitAttributeKey( $var['variation_attributes'] ) === $key; } );
			if ( $by_pid !== null && $by_attr !== null && $by_pid !== $by_attr ) continue; // they disagree: don't guess
			$hit = $by_pid !== null ? $by_pid : $by_attr;
			if ( $hit !== null ) $claims[ $l['id'] ] = $hit;
		}

		// one variation, one listing
		$count = array_count_values( array_map( 'strval', $claims ) );
		$pairs = array();
		foreach ( $claims as $id => $idx ) {
			if ( $count[ (string) $idx ] === 1 ) $pairs[ $id ] = $idx;
		}
		return $pairs;
	}

	/**
	 * Attribute array stored on a split listing row (#77438). prepareProductForListing() serializes the
	 * attributes and Listing::save() runs maybe_serialize() over that string again, so rows written by
	 * splitVariation() hold them serialized TWICE; rows re-linked by Fix Listing Title hold them once.
	 * Both decode to the same array here; anything else is returned as it is.
	 */
	static function splitStoredAttributes( $variations ) {
		$attributes = maybe_unserialize( $variations );
		if ( is_string( $attributes ) ) $attributes = maybe_unserialize( $attributes );
		return $attributes;
	}

	// normalised attribute set of a split listing / variation, '' when there is none (#77438)
	static function splitAttributeKey( $attributes ) {
		$attributes = self::splitStoredAttributes( $attributes );
		if ( ! is_array( $attributes ) || empty( $attributes ) ) return '';
		$norm = array();
		foreach ( $attributes as $name => $value ) {
			if ( is_array( $value ) || is_object( $value ) ) return '';
			$norm[ self::splitNorm( $name ) ] = self::splitNorm( $value );
		}
		ksort( $norm );
		return serialize( $norm );
	}

	static function splitNorm( $v ) {
		$v = preg_replace( '/\s+/u', ' ', trim( wp_strip_all_tags( (string) $v ) ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $v ) : strtolower( $v );
	}

	/**
	 * Does a split listing's title lack its variation? (#77438: Fix Listing Title + "Title mismatch" view)
	 * True when the title is the bare parent title or the parent's custom eBay title, or when it misses
	 * one of the listing's stored attribute values. Without stored attributes only the first rule applies.
	 */
	static function splitTitleIsBroken( $title, $variations, $parent_title = '', $ebay_title = '' ) {
		$t = self::splitNorm( $title );
		if ( $t === '' ) return false;
		foreach ( array( $parent_title, $ebay_title ) as $bare ) {
			$b = self::splitNorm( $bare );
			if ( $b !== '' && $t === $b ) return true;
		}
		$attributes = self::splitStoredAttributes( $variations );
		if ( ! is_array( $attributes ) ) return false;
		foreach ( $attributes as $value ) {
			if ( is_array( $value ) || is_object( $value ) ) continue;
			$v = self::splitNorm( $value );
			if ( $v === '' || $v === '_all_' ) continue;
			if ( strpos( $t, $v ) === false ) return true;
		}
		return false;
	}

	static function processSingleVariationTitle( $title, $variation_attributes ) {

    	$title = trim( $title );
    	if ( ! is_array( $variation_attributes ) ) return $title;

    	foreach ( $variation_attributes as $attrib_name => $attrib_value ) {
    		$title .= ' - ' . $attrib_value;
    	}

    	return $title;
	}

	public function prepareListings( $ids, $profile_id = false ) {
		$listings = array();
		$prepared_count = 0;
		$skipped_count  = 0;
		$this->errors   = array();
		$this->warnings = array();

		foreach( $ids as $id ) {
			$listing_id = $this->prepareProductForListing( $id, $profile_id );
			if ( $listing_id ) {
				$listings[] = $listing_id;
				$prepared_count++;
			} else {
				$skipped_count++;
			}
		}

		// build response
		$response = new stdClass();
		// $response->success     = $prepared_count ? true : false;
		$response->success        = true;
		$response->prepared_count = $prepared_count;
		$response->skipped_count  = $skipped_count;
		$response->profile_id     = $profile_id;
		$response->errors         = $this->errors;
		$response->warnings       = $this->warnings;

		return $response;
	}

	public function prepareProductForListing( $post_id, $profile_id = false, $post_content = false, $post_title = false, $parent_id = false, $variation_attributes = null ) {
		global $wpdb;

		WPLE()->logger->info( 'prepareProductForListing #'. $post_id );

		// get wp post record
		$post = get_post( $post_id );
		$post_title   = $post_title ? $post_title : $post->post_title;
		$post_content = $post_content ? $post_content : $post->post_content;

		// skip pending products and drafts
		// if ( $post->post_status != 'publish' ) {
		if ( ! in_array( $post->post_status, get_option( 'wplister_allowed_product_status', array('publish','private') ) ) ) {
			if ( isset( $_REQUEST['action'] ) && $_REQUEST['action'] == 'wpl_prepare_single_listing' ) {
			    $msg = __( 'Skipped product with status', 'wp-lister-for-ebay' ) . ' <em>' . $post->post_status . '</em>: ' . wple_esc_data( $post_title );
			    WPLE()->logger->info( $msg );
				wple_show_message( $msg, 'warn' );
			}
			$msg = sprintf( __( 'Skipped product %s with status %s.', 'wp-lister-for-ebay' ), $post_id, $post->post_status );
			WPLE()->logger->info( $msg );
			$this->warnings[] = $msg;
			return false;
		}

		// skip duplicates
		if ( $profile_id ) {

			// get profile
			$pm      = new ProfilesModel();
			$profile = $pm->getItem( $profile_id );

			// check if this product already exists in profile account
			if ( WPLE_ListingQueryHelper::productExistsInAccount( $post_id, $profile['account_id'] ) ) {
			    $msg = sprintf( __( '"%s" already exists in account %s and has been skipped.', 'wp-lister-for-ebay' ), wple_esc_data( ProductWrapper::getProductTitle( $post_id ) ), $profile['account_id'] );
			    WPLE()->logger->info( $msg );
				$this->warnings[] = $msg;
				return false;
			}
		}

		// skip non-existing products
		$product = ProductWrapper::getProduct( $post_id );
		if ( ! $product || ! $product->exists() ) {
		    $msg = "Product $post_id could not be found.";
			$this->errors[] = $msg;
			WPLE()->logger->info( $msg );
			return false;
		}

		// support for qTranslate
		$account_id = ( $profile && isset( $profile['account_id'] ) ) ? $profile['account_id'] : null;
		if ( $account_id ) {
			$post_title   = WPLE_TranslationHelper::translateText( $post_title, $account_id );
			$post_content = WPLE_TranslationHelper::translateText( $post_content, $account_id );
		} elseif ( function_exists('qtrans_useCurrentLanguageIfNotFoundUseDefaultLanguage') ) {
			$post_title   = qtrans_useCurrentLanguageIfNotFoundUseDefaultLanguage( $post_title );
			$post_content = qtrans_useCurrentLanguageIfNotFoundUseDefaultLanguage( $post_content );
		}

		// trim title to 255 characters - longer titles will break $wpdb->insert()
		$post_title = strlen( $post_title ) < 255 ? $post_title : self::mb_substr( $post_title, 0, 80 ); // eBay titles can not be longer than 80 characters

		// gather product data
		$variations = $variation_attributes ? serialize($variation_attributes) : '';
		$listing = new Listing();
		$listing
			->setProductId( $post_id )
			->setParentId( $parent_id ?? 0 )
			->setTitle( $post_title )
			->setPrice( ProductWrapper::getPrice( $post_id ) )
			->setLockedStatus( 0 )
			->setStatus( 'selected' );

		if ( $variations ) {
			$listing->setVariations( $variations );
		}

		$result = $listing->save();

		WPLE()->logger->info('insert new auction '.$post_id.' - title: '.$listing->getTitle());
		WPLE()->logger->debug( print_r($post,1) );

		// handle unexpected SQL issues properly
		if ( is_wp_error( $result ) ) {
			WPLE()->logger->info( 'insert_id: '.$wpdb->insert_id );
			WPLE()->logger->info( 'result: ' . print_r($result,1) );
			WPLE()->logger->info( 'sql: '.$wpdb->last_query );
			WPLE()->logger->info( $wpdb->last_error );
			$this->errors[] = sprintf( __( 'Error: MySQL failed to create listing record for "%s" (%s) using profile %s. Please contact support and include this error message.', 'wp-lister-for-ebay' ), wple_esc_data( ProductWrapper::getProductTitle( $post_id ) ), $post_id, $profile['profile_id'] );
			return false;
		}

		return $wpdb->insert_id;
	} // prepareProductForListing()

	/**
	 * Reset a listing's state back to Prepared. This is usually used to list an ended or archived listing as a new listing instead of relisting it
	 *
	 * @param int $listing_id
	 * @return bool
	 */
	public function resetListing( $listing_id ) {
		$item = ListingsModel::getItem( $listing_id );

		if ( !$item ) {
			$this->errors[] = sprintf( 'Error resetting listing %d. Listing not found.', $listing_id );
			return false;
		}

		$status = $item['status'];
		if ( ! in_array( $status, array('ended','sold','archived') ) ) {
			$this->errors[] = sprintf( "Item with status <i>%s</i> was skipped. Only ended and sold items can have their status reset to <i>prepared</i>", wple_esc_data( $status ) );
			return false;
		}

		if ( ! $item['ebay_id'] ) {
			$this->errors[] = sprintf("Skipped item without an eBay ID (#%d)", $listing_id );
			return false;
		}

		$data = array(
			'status'         => 'prepared',
			'ebay_id'        => NULL,
			'end_date'       => NULL,
			'date_published' => NULL,
			'last_errors'    => '',
		);

		ListingsModel::updateListing( $listing_id, $data );
		$this->reapplyProfileToItem( $listing_id );

		return true;
	}

	static function applyProfilePrice( $product_price, $profile_price = 0 ) {
		if ( $profile_price ) {
			$product_price = self::calculateProfilePrice( $product_price, $profile_price );
		}

		$product_price = apply_filters_deprecated( 'wplister_ebay_price', array($product_price), '2.8.4', 'wple_ebay_price' );
		$product_price = apply_filters( 'wple_ebay_price', floatval( wc_format_decimal( $product_price ) ) );
		return $product_price;
	}

	/**
	 * Apply only the wple_ebay_price filter to a price without recalculating profile adjustments.
	 * Used when displaying prices that have already been adjusted.
	 *
	 * @param float $price The already-adjusted price
	 * @return float The price with filters applied
	 */
	static function applyPriceFilters( $price ) {
		$price = apply_filters_deprecated( 'wplister_ebay_price', array($price), '2.8.4', 'wple_ebay_price' );
		$price = apply_filters( 'wple_ebay_price', floatval( wc_format_decimal( $price ) ) );
		return $price;
	}

	static function calculateProfilePrice( $product_price, $profile_price ) {
		WPLE()->logger->debug('calculateProfilePrice(): '.$product_price.' - '.$profile_price );

		# Disable this check to allow empty WC prices and only use profile start prices #40129
		//if ( empty( $product_price ) ) {
		//    WPLE()->logger->debug( 'Skipping empty product price' );
		//   return $product_price;
        //}

		// remove all spaces from profile setting
		$profile_price = str_replace( ' ','', trim($profile_price) );

		// return product price if profile is empty
		if ( $profile_price == '' ) return $product_price;

		// parse percent syntax
		// examples: +10% | -10% | 90%
		if ( preg_match('/([\+\-]?)([0-9\.]+)(\%)/',$profile_price, $matches) ) {
			WPLE()->logger->debug('percent mode');
			WPLE()->logger->debug('matches:' . print_r($matches,1) );

			$modifier      = $matches[1];
			$value         = $matches[2];
			$fullexpr      = $matches[1].$matches[2].$matches[3];
			$profile_price = str_replace( $fullexpr, '', $profile_price ); // remove matched expression from profile price

            if ( $product_price ) {
                // Make sure these are floats #53125
                $product_price = floatval( wc_format_decimal( $product_price ) );
                $value = floatval( wc_format_decimal( $value ) );

                if ($modifier == '+') {
                    $product_price = $product_price + ( $product_price * $value/100 );
                } elseif ($modifier == '-') {
                    $product_price = $product_price - ( $product_price * $value/100 );
                } else {
                    $product_price =                  ( $product_price * $value/100 );
                }
            }

		}

		// return product price if profile is empty - or has been emptied
		if ( $profile_price == '' ) return $product_price;


		// parse value syntax
		// examples: +5 | -5 | 5
		if ( preg_match('/([\+\-]?)([0-9\.]+)/',$profile_price, $matches) ) {
			WPLE()->logger->debug('value mode');
			WPLE()->logger->debug('matches:' . print_r($matches,1) );

			$modifier = $matches[1];
			$value = floatval( wc_format_decimal( $matches[2] ) );
			$product_price = floatval( wc_format_decimal( $product_price ) );

			if ($modifier == '+') {
				$product_price = $product_price + $value;
			} elseif ($modifier == '-') {
				$product_price = $product_price - $value;
			} else {
				$product_price =                  $value;
			}

		}

		return $product_price;
	} // calculateProfilePrice()

    // Get all changed listings and queue them up for background revision
    static function queueChangedListings() {
        WPLE()->logger->info('Running queueChangedListings');

        // listings that could not be sent because the connection to eBay failed (#78528)
        WPLE_ConnectionRetry::queueDue();

        if ( ! get_option( 'wplister_background_revisions', 0 ) ) {
            WPLE()->logger->info('Background revisions disabled. Skipping.');
            return;
        }

        $listings = WPLE_ListingQueryHelper::getAllChangedItemsToRevise();

        WPLE()->logger->info(sprintf('Found %d changed listings', count($listings)));

        if ( $listings ) {
            foreach ( $listings as $listing ) {
                wple_async_revise_listing( $listing['id'] );
            }
        }

    }

    static function countQueuedChangedListings() {
        $items = as_get_scheduled_actions(array(
            'hook'      => 'wple_revise_item',
            'status'    => ActionScheduler_Store::STATUS_PENDING,
            'per_page'  => 5000,
        ), 'ids');

        return count( $items );
    }

	/**
	 * @param $profile
	 * @param Listing $listing
	 * @param bool $update_title
	 *
	 * @return void
	 */
	public function applyProfileToListing( $profile, $listing, $update_title = true ) {
		global $wpdb;

		// get item data
		$id 		= $listing->getId();
		$post_id 	= $listing->getProductId();
		$parent_id  = 0;
		$status 	= WPLE_ListingQueryHelper::getStatus( $id );
		$ebay_id 	= $listing->getEbayId();
		$post_title = ProductWrapper::getProductTitle( $post_id );
		$item = ListingsModel::getItem( $listing->getId() ); // backwards compatibility

		WPLE()->logger->info("applyProfileToItem() - listing_id: $id / post_id: $post_id");
		if ( $update_title ) WPLE()->logger->info( 'update_title enabled' );
		// WPLE()->logger->callStack( debug_backtrace() );

		// skip ended auctions - or not, if you want to relist them...
		// if ( $status == 'ended' ) return;

		// use parent title for single (split) variation
		if ( $listing->isSplitVariation() ) {
			WPLE()->logger->debug( 'Working with a single variation product (split)' );
			$parent_id  = $listing->getParentId();
			$post_title = ProductWrapper::getProductTitle( $parent_id );

			WPLE()->logger->debug( 'Parent product title: '. $post_title );
			// check if parent product has a custom eBay title set
			if ( get_post_meta( $parent_id, '_ebay_title', true ) ) {
				$post_title = trim( get_post_meta( $parent_id, '_ebay_title', true ) );
				WPLE()->logger->debug( 'Found title from _ebay_title: '. $post_title );
			}

			// get variations
			$variations = ProductWrapper::getListingVariations( $parent_id );

			// find this variation in all variations of this parent
			WPLE()->logger->debug( 'listing->getVariations: '. serialize( maybe_unserialize($listing->getVariations()) ) );
			foreach ($variations as $var) {
				WPLE()->logger->debug( 'Working on variation #'. $var['post_id'] );
				WPLE()->logger->debug( 'var[variation_attributes]: '. serialize( $var['variation_attributes'] ) );
				###
				# Matching if variation attributes can now be enabled in the Advanced Settings page
				# for those who are having issues with split listing titles
				###

				/**
				 * Reverted 0fe90490 because it's causing issues in generating split variation titles for others
				 */
				### Compare the variations instead of the Post ID to also match variable products with no default variation selected #26135
				//WPLE()->logger->info( 'comparing attributes' );
				if ( apply_filters( 'wple_split_variation_match_variation_attributes', true ) === false ) {
					$match = $var['post_id'] == $post_id;
				} else {
					$match = $var['post_id'] == $post_id && serialize( $var['variation_attributes'] ) == maybe_serialize( maybe_unserialize($listing->getVariations()) );
				}

				if ( $match ) {
					WPLE()->logger->info( 'match found for '. serialize( $listing->getVariations() ) .': '. serialize( $var['variation_attributes'] ) );
					//if ( serialize( $var['variation_attributes'] ) == $item['variations'] ) {
					//if ( $var['post_id'] == $post_id ) {
					// append attribute values to title
					$post_title = self::processSingleVariationTitle( $post_title, $var['variation_attributes'] );
					$post_title = apply_filters( 'wple_process_single_variation_title', $post_title, $item, $var );
					WPLE()->logger->info( 'processed title: '. $post_title );
					break;
				}
			}

		}

		// gather profile data
		$data = array();
		$data['profile_id'] 		= $profile['profile_id'];
		$data['account_id'] 		= $profile['account_id'];
		$data['site_id'] 			= $profile['site_id'];
		$data['auction_type'] 		= $profile['type'];
		$data['listing_duration'] 	= $profile['listing_duration'];
		$data['template'] 			= $profile['details']['template'];
		$data['quantity'] 			= $profile['details']['quantity'];
		$data['date_created'] 		= gmdate( 'Y-m-d H:i:s' );
		$data['profile_data'] 		= self::encodeObject( $profile );
		// echo "<pre>";print_r($data);echo"</pre>";die();

		// add prefix and suffix to product title
		if ( $update_title ) {
			if ( function_exists( 'qtranxf_use' ) ) {
				$lang = WPLE_eBayAccount::getAccountLocale( $data['account_id'] );
				$post_title = qtranxf_use( $lang, $post_title );
			}

			// append space to prefix, prepend space to suffix
			// TODO: make this an option
			$title_prefix = trim( $profile['details']['title_prefix'] ) . ' ';
			$title_suffix = ' ' . trim( $profile['details']['title_suffix'] );

			// custom post meta fields override profile values
			if ( get_post_meta( $post_id, 'ebay_title_prefix', true ) ) {
				$title_prefix = trim( get_post_meta( $post_id, 'ebay_title_prefix', true ) ) . ' ';
			}
			if ( get_post_meta( $post_id, 'ebay_title_suffix', true ) ) {
				$title_suffix = ' ' . trim( get_post_meta( $post_id, 'ebay_title_suffix', true ) );
			}

			$data['auction_title'] = trim( $title_prefix . $post_title . $title_suffix );
			WPLE()->logger->info( 'New auction_title: '. $data['auction_title'] );

			// custom post meta title override
			if ( get_post_meta( $post_id, '_ebay_title', true ) ) {
				$data['auction_title']  = trim( $title_prefix . get_post_meta( $post_id, '_ebay_title', true ) . $title_suffix );
			} elseif ( get_post_meta( $post_id, 'ebay_title', true ) ) {
				$data['auction_title']  = trim( $title_prefix . get_post_meta( $post_id, 'ebay_title', true ) . $title_suffix );
			}


			// process attribute shortcodes in title - like [[attribute_Brand]]
			if ( strpos( $data['auction_title'], ']]' ) > 0 ) {
				$templatesModel = new TemplatesModel();
				WPLE()->logger->info('auction_title before processing: '.$data['auction_title']);
				$data['auction_title'] = $templatesModel->processAllTextShortcodes( $listing->getProductId(), $data['auction_title'], 80 );

				/*$title_product_id = $listing->getProductId();
				if ( $listing->isSplitVariation() ) {
					$title_product_id = $listing->getProduct()->get_parent_id();
				}

				$data['auction_title'] = $templatesModel->processAllTextShortcodes( $title_product_id, $data['auction_title'], 80 );*/
			}
			WPLE()->logger->info('auction_title after processing : '.$data['auction_title']);

			// trim title to 255 characters - longer titles will break $wpdb->update()
			if ( strlen( $data['auction_title'] ) > 255 ) {
				$data['auction_title'] = self::mb_substr( $data['auction_title'], 0, 80 ); // eBay titles can not be longer than 80 characters
			}

			$data['auction_title'] = apply_filters_deprecated( 'wplister_apply_profile_auction_title', array($data['auction_title'], $listing, $profile), '2.8.4', 'wple_apply_profile_auction_title' );
			$data['auction_title'] = apply_filters( 'wple_apply_profile_auction_title', $data['auction_title'], $listing, $profile );

		}

		// apply profile price

		// Support for AELIA Currency Switcher - use the profile's currency value #40393
		if ( $profile['details']['currency'] ) {
			$profile_currency = $profile['details']['currency'];

			add_filter('wc_aelia_cs_selected_currency', function( $currency ) use ( $profile_currency ) {
				return $profile_currency;
			}, 0);
		}

		$data['price'] = ProductWrapper::getPrice( $post_id );
		$data['price'] = self::applyProfilePrice( $data['price'], $profile['details']['start_price'] );

		// fetch product stock if no quantity set in profile - and apply max_quantity limit
		if ( intval( $data['quantity'] ) == 0 ) {
			$max = ( isset( $profile['details']['max_quantity'] ) && intval( $profile['details']['max_quantity'] )  > 0 ) ? $profile['details']['max_quantity'] : PHP_INT_MAX ;
			$data['quantity'] = min( $max , intval( ProductWrapper::getStock( $post_id ) ) );

			// update listing quantity properly - using setListingQuantity() which regards current quantity_sold
			// pass this row's own account so sibling listings under other accounts are not touched (#77653)
			self::setListingQuantity( $post_id, $data['quantity'], $data['account_id'] );
			unset( $data['quantity'] );
		}

		/**
		 * Update cached variable quantities so the Inventory Check tool wouldn't report false issues.
		 *
		 * However, updating the cache will make WPLister think that there is nothing to update on eBay
		 * since the quantity in WC will match what's in the cache. To prevent that, here are some exceptions:
		 *
		 *  # Do not update cache if the update is coming from WPLA (#13006 #13858 #13775)
		 *  # Do not update listing variations when updating from the Edit Product screen (#15470)
		 *  # Do not update when updating from the REST API #21943
		 *  # Do not update when the wplister_set_listing_variations_quantity filter is FALSE
		 */
		$set_var_quantity = apply_filters_deprecated( 'wplister_set_listing_variations_quantity', array(true), '2.8.4', 'wple_set_listing_variations_quantity' );
		$set_var_quantity = apply_filters( 'wple_set_listing_variations_quantity', $set_var_quantity );

		if (
			did_action( 'wpla_inventory_status_changed' ) === 0 &&
			did_action( 'woocommerce_process_product_meta' ) === 0 &&
			did_action( 'woocommerce_rest_insert_product_object' ) === 0 &&
			did_action( 'woocommerce_rest_insert_product_variation_object' ) === 0 &&
			did_action( 'woocommerce_variation_set_stock' ) === 0 &&
			did_action( 'pmxi_saved_post' ) === 0 &&
			$set_var_quantity
		) {
			self::setListingVariationsQuantity( $post_id, $listing );
		}

		// default new status is 'prepared'
		$data['status'] = 'prepared';

		// except for already published items where it is 'changed'
		if ( intval($ebay_id) > 0 ) 		$data['status'] = 'changed';

		// ended items stay 'ended' and sold items stay sold
		if ( $status == 'ended' ) 			$data['status'] = 'ended';
		if ( $status == 'sold'  ) 			$data['status'] = 'sold';
		if ( $status == 'archived' ) 		$data['status'] = 'archived';

		// locked items simply keep their status
		if ( $listing->isLocked() ) 			$data['status'] = $status;

		// but if apply_changes_to_all_locked checkbox is ticked, even locked published items will be marked as 'changed'
		if ( $listing->isLocked() && ($status == 'published') && isset($_POST['wpl_e2e_apply_changes_to_all_locked']) )
			$data['status'] = 'changed';

		// and if this item is a split variation and is locked, switch it to changed so it will get revised automatically #15922
		if  ( $listing->isLocked() && $status == 'published' && $parent_id > 0 ) {
			$data['status'] = 'changed';
		}

		// except for selected items which shouldn't be locked in the first place
		if ( $status == 'selected' ) 		$data['status'] = 'prepared';
		// and reselected items which have already been 'ended'
		if ( $status == 'reselected' ) 		$data['status'] = 'ended';
		// and items which have already been 'changed' and now had a new profile applied
		if ( $status == 'changed_profile' ) $data['status'] = 'changed';

		// debug
		if ( $status != $data['status'] ) {
			WPLE()->logger->info('applyProfileToItem('.$id.') old status: '.$status );
			WPLE()->logger->info('applyProfileToItem('.$id.') new status: '.$data['status'] );
		}

		$data = apply_filters( 'wple_apply_profile_to_item_data', $data, $profile, $listing );

		// update auctions table
		$wpdb->update( $this->tablename, $data, array( 'id' => $id ) );

		// WPLE()->logger->info('updating listing ID '.$id);
		WPLE()->logger->debug('Listing update using data: '.print_r($data,1));
		// WPLE()->logger->info('sql: '.$wpdb->last_query);
		// WPLE()->logger->info('error: '.$wpdb->last_error);

	}

	// applyProfileToItem() received a limited $item array with only id, post_id, locked and status
	public function applyProfileToItem( $profile, $item, $update_title = true ) {
		$listing = new Listing( $item['id'] );

		$this->applyProfileToListing( $profile, $listing, $update_title );
	} // applyProfileToItem()

	public function applyProfileToItems( $profile, $items, $update_title = true ) {

		// apply profile to all items
		$current     = 1;
		$total_count = sizeof($items);
		foreach( $items as $item ) {
			WPLE()->logger->info('applying profile to item '.$item['id'].' ( '.$current.' / '.$total_count.' )');
			$this->applyProfileToItem( $profile, $item, $update_title );
			$current++;
		}

		return $items;
	}


	public function applyProfileToNewListings( $profile, $items = false, $update_title = true ) {

		// get selected items - if no items provided
		if (!$items) $items = WPLE_ListingQueryHelper::getAllSelected();

		$items = $this->applyProfileToItems( $profile, $items, $update_title );

		return $items;
	}

	public function reapplyProfileToItem( $id ) {

		// get item
		if ( !$id ) return;
		$item = self::getItem( $id );
		if ( empty($item) ) return;

		// get profile
		$profilesModel = new ProfilesModel();
        $profile = $profilesModel->getItem( $item['profile_id'] );

        // re-apply profile
        $this->applyProfileToItem( $profile, $item );

	}

	public function reapplyProfileToItems( $ids ) {
		foreach( $ids as $id ) {
			$this->reapplyProfileToItem( $id );
		}
	}

	public function cleanListingPolicies( $listing ) {
	    if ( is_numeric( $listing ) ) {
	        $listing = self::getItem( $listing );
        }

        $post_id = ( $listing['parent_id'] ) ? $listing['parent_id'] : $listing['post_id'];

	    // delete product meta
        delete_post_meta( $post_id, '_ebay_seller_payment_profile_id' );
        delete_post_meta( $post_id, '_ebay_seller_shipping_profile_id' );
        delete_post_meta( $post_id, '_ebay_seller_return_profile_id' );

        $details = ListingsModel::decodeObject( $listing['details'], false, true );

        if ( $details && is_object( $details ) ) {
            $details->SellerProfiles = null;
        }

        $details_str = serialize( $details );

        ListingsModel::updateListing( $listing['id'], array( 'details' => $details_str ) );
    }


} // class ListingsModel
