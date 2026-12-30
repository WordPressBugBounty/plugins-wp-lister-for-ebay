<?php

use WPLab\Ebay\Listings\Listing;
require_once WPLE_PLUGIN_PATH .'/includes/EbatNs/ItemType.php';

/**
 * ItemBuilderModel class
 *
 * responsible for building listing items
 *
 */

class ItemBuilderModel extends WPL_Model {
	private ItemType $item;
	protected Listing $listing;

	protected $variationAttributes = array();
	protected $variationSplitAttributes = array();
	private $tmpVariationSpecificsSet = array();
	public $VariationsHaveStock;
	private $is_revise = false;
	public $StockWithoutNumber = false; // "Manage stock" is off, something is in stock, and its quantity on eBay stays as it is

	public $result = false;

	/**
	 * true while the main picture of this listing is served from the shop itself rather than
	 * from eBay Picture Services - every other picture of the same listing then has to be
	 * self hosted as well, see pictureUrlForListing(). Set by buildImages(), which runs
	 * before buildVariations().
	 */
	public $main_image_is_self_hosted = true;

	/**
	 * Number of distinct pictures the WooCommerce product has (main image + gallery), set by
	 * buildImages(). keepLiveGalleryOnRevise() needs it to tell "the product only has one
	 * picture" apart from "the profile only sends one picture". #78040
	 */
	public $product_picture_count = 0;

	/**
	 * Pictures of this listing that were below eBay's 500 px minimum and were replaced by an
	 * enlarged copy while building the item - see WPLE_SmallPictureHelper.
	 */
	public $enlarged_pictures = array();

	public $site_id = null;
	public $listing_id = null;
	public $account_id = null;

	protected ListingsModel $lm;
	protected int $product_id;
	protected array $profile_details;
	protected EbatNs_Session $session;

	public function __construct() {
		parent::__construct();

		// provide listings model
		$this->lm       = new ListingsModel();
		$this->item     = new ItemType();
		$this->listing  = new Listing();
	}

	private function prepareItem() {

	}


	/**
	 * @param int $id Listing ID
	 * @param EbatNs_Session $session
	 * @param bool $reviseItem
	 * @param bool $preview
	 *
	 * @return ItemType
	 */
	public function buildItem( $id, $session, $reviseItem = false, $preview = false ) {
        // allow 3rd-party plugins to run code prior to building item listings
        do_action( 'wplister_before_build_item', $id );

		$listing            = new Listing( $id );
		$post_id            = $listing->getProductId();
		$profile_details    = $listing->getProfileDetails();
		$hasVariations      = $listing->isVariable();
		$isVariation        = $listing->isSplitVariation();


		// remember listing id and account id for checkItem() and buildPayment()
		$this->listing      = $listing;
		$this->listing_id   = $id;
		$this->product_id   = (int) $post_id;
		$this->account_id   = $listing->getAccountId();
		$this->profile_details = $profile_details;
		$this->session = $session;

		WPLE_SmallPictureHelper::reset();
		$this->enlarged_pictures = array();

		$this->is_revise = (bool) $reviseItem;
		$this->setQuantity();

		// set listing title
		$this->item->setTitle( $this->prepareTitle( $listing->getTitle() ) );

		// set listing duration
		$product_listing_duration = get_post_meta( $post_id, '_ebay_listing_duration', true );
		$product_listing_duration = $product_listing_duration  ? $product_listing_duration : $listing->getDuration();
		$this->item->setListingDuration( $product_listing_duration );

		// omit ListingType when revising item
		if ( ! $reviseItem ) {
			$product_listing_type = get_post_meta( $post_id, '_ebay_auction_type', true );
			$ListingType = $product_listing_type ? $product_listing_type : $listing->getType();

			// handle classified ads
			if ( $ListingType == 'ClassifiedAd' ) {
				$ListingType = 'LeadGeneration';
				$this->item->setListingSubtype2( 'ClassifiedAd' );
			}
			$this->item->setListingType( $ListingType );
		}


		// set eBay Site
		$this->setEbaySite();

		// add prices
		$this->buildPrices();

		// add images
		$this->buildImages();


		// if this is a split variation, use parent post_id for all further processing
		if ( $isVariation ) {

			// prepare item specifics / variation attributes
			$this->prepareSplitVariation( $id, $this->product_id, $this->listing );

			// use parent post_id for all further processing
			$this->product_id = ProductWrapper::getVariationParent( $this->product_id );
		}


		// add ebay categories and store categories
        // for split variations, load categories from the parent product
        if ( ! $hasVariations && $this->listing->getParentId() > 0 ) {
            $this->buildCategories( $this->listing->getParentId() );
        } else {
            $this->buildCategories( $this->product_id );
        }

		// add various options from $profile_details
		$this->buildProfileOptions();


		// add various options that depend on $profile_details and $post_id
		$this->buildProductOptions();

		// add payment and return options
		$this->buildPayment();

		// add shipping services and options
		$this->buildShipping();

		// add seller profiles
		$this->buildSellerProfiles();

		// add variations
		if ( $hasVariations ) {
			if ( @$this->profile_details['variations_mode'] == 'flat' ) {
				// don't build variations - list as flat item
				$this->flattenVariations();
			} else {
				// default: list as variations
				$this->buildVariations();
			}
		}

		// add item specifics (attributes) - after variations
		$this->buildItemSpecifics();

		$this->buildGpsr();

		// add part compatibility list
		$this->buildCompatibilityList();

		// set listing description - after $item has been built
		$this->item->setDescription( $this->getFinalHTML( $id, $this->item, $preview ) );

		// qTranslate support - translate title and description
        $this->item->setTitle( WPLE_TranslationHelper::translateText( $this->item->getTitle(), $listing->getAccountId() ) );
        $this->item->setDescription( WPLE_TranslationHelper::translateText( $this->item->getDescription(), $listing->getAccountId() ) );

		// #78005: guard against a vanished/unreadable template folder producing a near-empty
		// description (e.g. just the empty <style> wrapper left by TemplatesModel::getContent())
		// that would silently wipe the live eBay description. Image/video-only templates with no
		// visible text are NOT considered empty.
		$final_description    = $this->item->getDescription();
		$description_is_empty = trim( strip_tags( (string) $final_description ) ) === ''
			&& ! preg_match( '#<(img|iframe|video|audio|embed|object|source|svg|picture)\b#i', (string) $final_description );

		if ( $description_is_empty ) {
			$template_folder = $listing->getTemplate() ? ( new TemplatesModel( $listing->getTemplate() ) )->folderpath : '(no template assigned)';

			if ( $reviseItem ) {
				// real omission: EbatNs_Client::encodeMessage() serializes with $preserveNull = true and
				// EbatNs_SimpleType::serialize() checks isset() first, so setting null drops the whole
				// <Description> element from the XML. '' would still serialize as
				// <Description><![CDATA[]]></Description> - present and empty - which wipes the live
				// description on eBay just the same. Never use '' here.
				$this->item->setDescription( null );
				WPLE()->logger->error( "ItemBuilderModel::buildItem() - listing #{$id}: empty description detected on revise, omitting <Description> instead of wiping the live eBay listing. Template folder: {$template_folder}" );
			} else {
				WPLE()->logger->error( "ItemBuilderModel::buildItem() - listing #{$id}: empty description detected on build, refusing to publish an empty description. Template folder: {$template_folder}" );
			}
		}

		// adjust item if this is a ReviseItem request
		if ( $reviseItem ) {
			$this->adjustItemForRevision();
		} else {
			$this->buildSchedule();
		}

		// add UUID to prevent duplicate AddItem or RelistItem calls
		if ( ! $reviseItem ) {
			// build UUID from listing Title, product_id, previous ItemID and today's date and hour
			$uuid_src = $this->item->getTitle() . $this->product_id . $this->listing->getEbayId() . gmdate('Y-m-d h');
			$this->item->setUUID( md5( $uuid_src ) );
			WPLE()->logger->info('UUID src: '.$uuid_src);
		}

		// tell the seller which pictures were enlarged for eBay. Flash only: this also runs for
		// every background revise (stock/price sync), and a persistent notice per run would
		// pile up. The preview shows it explicitly, the logfile has one line per picture.
		$this->enlarged_pictures = WPLE_SmallPictureHelper::getEnlarged();
		if ( ! empty( $this->enlarged_pictures ) && ! $preview ) {
			wple_show_message( WPLE_SmallPictureHelper::getNoticeText( count( $this->enlarged_pictures ) ), 'info' );
		}

		// filter final item object before it's sent to eBay
		$this->item = apply_filters_deprecated( 'wplister_filter_listing_item', array($this->item, $this->listing, $this->profile_details, $this->product_id), '2.8.4', 'wple_filter_listing_item' );
		$this->item = apply_filters( 'wple_filter_listing_item', $this->item, $this->listing, $this->profile_details, $this->product_id, $reviseItem );

		return $this->item;
	} /* end of buildItem() */

	/**
	 * adjust item for ReviseItem request
	 */
	public function adjustItemForRevision() {

		// never shrink a live eBay gallery as a side effect of a revise #78040
		$this->keepLiveGalleryOnRevise();

		// remove a secondary category that is still on the eBay listing when the profile
		// doesn't allow one (eBay keeps fields that ReviseItem leaves out, and charges for them).
		// Only on ReviseItem: AddItem/RelistItem simply leave it out. #78162
		if ( ! $this->listing->isSecondaryCategoryEnabled() && ! $this->item->getSecondaryCategory() ) {
			$category = new CategoryType();
			$category->setCategoryID( 0 );
			$this->item->setSecondaryCategory( $category );
		}

		// check if title should be omitted:
		// The title or subtitle cannot be changed if an auction-style listing has a bid or ends within 12 hours,
		// or a fixed price listing has a sale or a pending Best Offer.
		if ( LISTING::TYPE_AUCTION == $this->listing->getType() ) {
			// auction listing
			$hours_left = ( strtotime($this->listing->getEndDate()) - gmdate('U') ) / 3600;
			if ( $hours_left < 12 ) {
				$this->item->setTitle( null );
				$this->item->setSubTitle( null );
			}
		} else {
			// fixed price listing
			// (disabled for now - eBay does seem to allow title changes when an item has sales)
			// if ( $listing['quantity_sold'] > 0 ) {
			// 	$item->setTitle( null );
			// 	$item->setSubTitle( null );
			// }
		}

	} /* end of adjustItemForRevision() */

	/**
	 * ReviseItem only: leave the pictures on eBay alone instead of cutting a live gallery down
	 * to one picture. #78040
	 *
	 * With "Upload to EPS" = No, buildImages() sends only the main image - fine for AddItem,
	 * but on ReviseItem eBay REPLACES the whole picture set with what we send. A listing that
	 * was published with its full gallery (EPS on, or EPS gone and the seller switched to "No"
	 * as advised) therefore lost every picture but the first on the next automatic stock or
	 * price revise - silently, the revise itself succeeds.
	 *
	 * Rule: when we would send exactly one picture, the product has more than one, and eBay
	 * is known to hold more than one (or we don't know how many it holds), drop PictureDetails
	 * from the request. An omitted element is left unchanged by eBay, and checkItem() already
	 * accepts a missing PictureDetails on revise as deliberate (#77239). When the stored
	 * GetItem details say eBay has at most one picture, nothing changes, so a new main image
	 * still reaches single-picture listings.
	 *
	 * Variation listings: Variations->Pictures goes as well whenever PictureDetails goes.
	 * buildVariations() has already put the variation pictures in as self hosted URLs, and eBay
	 * checks them against the gallery it keeps. When that gallery is eBay hosted (the listing
	 * was published with EPS on) the whole revise fails with error 20004 "A mixture of Self
	 * Hosted and EPS pictures are not allowed" (#77821) - measured 2026-11-23 on a live EPS
	 * variation listing: the 3.8.19-beta1 request shape got 20004, the same request without
	 * Variations->Pictures went through. The stored picture URLs cannot tell the two classes
	 * apart (eBay serves self hosted pictures from i.ebayimg.com too), so the picture side of
	 * the listing is left alone completely. An omitted Variations->Pictures keeps the live
	 * variation pictures (measured 2026-11-15, #77995) - the same shape the restricted revise
	 * mode sends (applyRestrictedReviseMode()).
	 */
	public function keepLiveGalleryOnRevise() {
		$mode = $this->profile_details['with_additional_images'] ?? false;
		if ( $mode && $mode != '0' ) return; // EPS modes build the full set themselves

		$pictures = $this->item->getPictureDetails();
		if ( ! is_object( $pictures ) ) return; // already omitted
		$sending = self::countPictureURLs( $pictures );
		if ( $sending !== 1 ) return;
		if ( $this->product_picture_count <= 1 ) return; // the product really has one picture

		$on_ebay = null; // unknown
		$details = $this->listing->getListingDetails();
		if ( is_object( $details ) && method_exists( $details, 'getPictureDetails' ) ) {
			$on_ebay = self::countPictureURLs( $details->getPictureDetails() );
		} elseif ( is_array( $details ) && isset( $details['PictureDetails'] ) ) {
			$on_ebay = self::countPictureURLs( $details['PictureDetails'] );
		}
		if ( $on_ebay !== null && $on_ebay <= 1 ) return; // nothing on eBay that could be lost

		$this->item->setPictureDetails( null );

		// never self hosted variation pictures next to a kept (possibly eBay hosted) gallery - 20004, see above
		$variation_pictures_kept = false;
		$variations = $this->item->getVariations();
		if ( is_object( $variations ) && method_exists( $variations, 'getPictures' ) && $variations->getPictures() ) {
			$variations->setPictures( null );
			$variation_pictures_kept = true;
		}

		WPLE()->logger->info( sprintf(
			'listing #%d: "Upload to EPS" is No, so only the main image would be sent, but the product has %d pictures and eBay holds %s - leaving the eBay pictures%s unchanged on this revise (#78040)',
			$this->listing_id, $this->product_picture_count, $on_ebay === null ? 'an unknown number' : $on_ebay,
			$variation_pictures_kept ? ' and the variation pictures' : ''
		) );
	}

	/**
	 * Count the PictureURLs of a PictureDetailsType object or of its decoded array form.
	 * Returns null when the input carries no picture information at all.
	 */
	public static function countPictureURLs( $pictures ) {
		if ( is_object( $pictures ) && method_exists( $pictures, 'getPictureURL' ) ) {
			$urls = $pictures->getPictureURL();
		} elseif ( is_array( $pictures ) && array_key_exists( 'PictureURL', $pictures ) ) {
			$urls = $pictures['PictureURL'];
		} else {
			return null;
		}
		if ( ! is_array( $urls ) ) $urls = ( $urls === null || $urls === '' ) ? array() : array( $urls );
		return count( array_filter( $urls, function ( $u ) { return is_string( $u ) && trim( $u ) !== ''; } ) );
	}

	/**
	 * @return void
	 */
    public function setQuantity() {
		$stock = $this->listing->getStockQuantity();
		if ( $this->is_revise && ! ProductWrapper::hasVariations( $this->product_id ) ) $stock = $this->getQuantityWithoutNumber( $stock, $this->product_id );

	    $this->item->setQuantity( $stock );
    }

	/** @return int|null null: the quantity on eBay stays as it is, see ListingsModel::getQuantityWithoutNumber() */
	private function getQuantityWithoutNumber( $quantity, $post_id ) {
		$quantity = ListingsModel::getQuantityWithoutNumber( $quantity, $post_id, $this->profile_details );
		if ( null === $quantity ) $this->StockWithoutNumber = true;
		return $quantity;
	}

	/** @return array|null the variations of the listing that WP-Lister knows on eBay. null: it knows none, so it can't tell which one is new */
	private function getVariationsOnEbay() {
		$on_ebay = maybe_unserialize( ListingsModel::getItem( $this->listing_id )['variations'] ?? '' );
		return is_array( $on_ebay ) && $on_ebay ? $on_ebay : null;
	}

	/**
	 * The same for a variation. One that is not on eBay yet needs a number: it keeps what WooCommerce has stored
	 *
	 * @param array|null $on_ebay from getVariationsOnEbay(), each one is found once: an empty list means that all have been found
	 */
	private function getVariationQuantityWithoutNumber( $quantity, $var, &$on_ebay ) {
		$in_stock = ListingsModel::isInStockWithoutNumber( $var['post_id'] );
		$is_new   = ! $this->is_revise || ( is_array( $on_ebay ) && ! ListingsModel::checkIfVariationExistsInCache( $var, $on_ebay ) );
		return $in_stock && $is_new ? $quantity : $this->getQuantityWithoutNumber( $quantity, $var['post_id'] );
	}

	/**
	 * Set the listing's marketplace
	 *
	 * @return void
	 */
	public function setEbaySite() {

		// set eBay site from global site iD
		// http://developer.ebay.com/DevZone/XML/docs/Reference/eBay/types/SiteCodeType.html
		$site_id = $this->session->getSiteId();
		$sites = EbayController::getEbaySites();
		$site_name = $sites[$site_id];
		$this->item->setSite( $site_name );

		// remember site_id for checkItem()
		$this->site_id = $site_id;
	} /* end of setEbaySite() */

	/**
	 * @param int $product_id
	 */
	public function buildCategories( $product_id ) {
		$profile_details    = $this->profile_details;
		$listing            = $this->listing;
        $mapped_categories = $this->getMappedCategories( $product_id, $listing->getAccountId() );

		$primary_category = $listing->getPrimaryCategory( $product_id );
		$category = new CategoryType();
		$category->setCategoryID( $primary_category );
		$this->item->setPrimaryCategory( $category );

		$secondary_category = $listing->getSecondaryCategory( $product_id );

		if ( $secondary_category && $secondary_category != $primary_category ) {
			$category = new CategoryType();
			$category->setCategoryID( $secondary_category );
			$this->item->setSecondaryCategory( $category );
		}

		/**
		 * Disabled this block since SecondaryCategory is already being set above #72307
		 */
		// if no secondary category, set to zero
		// Also set to zero if Secondary Category in the profile is disabled
		/*$secondary = $this->item->getSecondaryCategory();
		if ( empty( $secondary ) || @$profile_details['enable_secondary_category'] == 0 ) {
			$category = new CategoryType();
			$category->setCategoryID( 0 );

			$this->item->setSecondaryCategory( $category );
		}*/

		$primary_store_category = $listing->getPrimaryStoreCategory( $product_id);
		$secondary_store_category = $listing->getSecondaryStoreCategory( $product_id );

		// Only set Storefront if at least one store category has a valid ID
		if ( intval( $primary_store_category ) > 0 || intval( $secondary_store_category ) > 0 ) {
			$storefront = new StorefrontType();
			if ( intval( $primary_store_category ) > 0 ) {
				$storefront->setStoreCategoryID( $primary_store_category );
			}

			// Only set secondary store category if it's a valid ID (> 0) and different from primary
			if ( intval( $secondary_store_category ) > 0 && $secondary_store_category != $primary_store_category ) {
				$storefront->setStoreCategory2ID( $secondary_store_category );
			}

			$this->item->setStorefront( $storefront );
		}

		// adjust Site if required - eBay Motors (beta)
		if ( $this->item->getSite() == 'US' ) {
			// if primary category's site_id is 100, set Site to eBayMotors
			$primary_category = EbayCategoriesModel::getItem( $this->item->getPrimaryCategory()->getCategoryID(), $this->site_id );
			if ( $primary_category && $primary_category['site_id'] == 100 ) {
				$this->item->setSite('eBayMotors');
			}
		}

	} /* end of buildCategories() */


	/**
	 * adjust profile details from product level options
	 *
	 * @param int $id Listing ID
	 * @param int $post_id Product ID
	 * @param array $profile_details
	 * @depecated Use ProfilesModel::getProfileDetailsforProduct() instead
	 */
	public function adjustProfileDetails( $id, $post_id, $profile_details ) {
		_deprecated_function( 'ItemBuilderModel::adjustProfileDetails()', '3.6.0', 'ProfilesModel::getProfileDetailsforProduct()');

		// use parent post_id for split variations
		if ( ProductWrapper::isSingleVariation( $post_id ) ) {
			$post_id = ProductWrapper::getVariationParent( $post_id );
		}

		// check for custom product level condition options
		if ( get_post_meta( $post_id, '_ebay_condition_id', true ) )
			$profile_details['condition_id']						= get_post_meta( $post_id, '_ebay_condition_id', true );
		if ( get_post_meta( $post_id, '_ebay_condition_description', true ) )
			$profile_details['condition_description']				= get_post_meta( $post_id, '_ebay_condition_description', true );
		if ( get_post_meta( $post_id, '_ebay_professional_grader', true ) )
			$profile_details['professional_grader']				= get_post_meta( $post_id, '_ebay_professional_grader', true );
		if ( get_post_meta( $post_id, '_ebay_grade', true ) )
			$profile_details['grade']				= get_post_meta( $post_id, '_ebay_grade', true );
		if ( get_post_meta( $post_id, '_ebay_certification_number', true ) )
			$profile_details['certification_number']				= get_post_meta( $post_id, '_ebay_certification_number', true );
		if ( get_post_meta( $post_id, '_ebay_numerical_grade', true ) )
			$profile_details['numerical_grade']				= get_post_meta( $post_id, '_ebay_numerical_grade', true );

		// check for custom product level bestoffer options
		if ( get_post_meta( $post_id, '_ebay_bestoffer_enabled', true ) )
			$profile_details['bestoffer_enabled']					= get_post_meta( $post_id, '_ebay_bestoffer_enabled', true );
		if ( get_post_meta( $post_id, '_ebay_bo_autoaccept_price', true ) )
			$profile_details['bo_autoaccept_price']					= get_post_meta( $post_id, '_ebay_bo_autoaccept_price', true );
		if ( get_post_meta( $post_id, '_ebay_bo_minimum_price', true ) )
			$profile_details['bo_minimum_price']					= get_post_meta( $post_id, '_ebay_bo_minimum_price', true );

		// check for custom product level autopay options
		if ( get_post_meta( $post_id, '_ebay_autopay', true ) )
			$profile_details['autopay']								= get_post_meta( $post_id, '_ebay_autopay', true );

		// check for custom product level ebayplus options
		if ( get_post_meta( $post_id, '_ebay_ebayplus_enabled', true ) )
			$profile_details['ebayplus_enabled']					= get_post_meta( $post_id, '_ebay_ebayplus_enabled', true ) == 'yes' ? 1 : 0;

		// check for custom product level seller profiles
		// if ( get_post_meta( $post_id, '_ebay_seller_shipping_profile_id', true ) )
		// 	$profile_details['seller_shipping_profile_id']			= get_post_meta( $post_id, '_ebay_seller_shipping_profile_id', true );
		if ( get_post_meta( $post_id, '_ebay_seller_payment_profile_id', true ) )
			$profile_details['seller_payment_profile_id']			= get_post_meta( $post_id, '_ebay_seller_payment_profile_id', true );
		if ( get_post_meta( $post_id, '_ebay_seller_return_profile_id', true ) )
			$profile_details['seller_return_profile_id']			= get_post_meta( $post_id, '_ebay_seller_return_profile_id', true );

		// check for custom product level shipping options - if enabled
		$product_shipping_service_type = get_post_meta( $post_id, '_ebay_shipping_service_type', true );
		if ( ( $product_shipping_service_type != '' ) && ( $product_shipping_service_type != 'disabled' ) ) {

			$profile_details['shipping_service_type']               = $product_shipping_service_type;
			$profile_details['loc_shipping_options']                = get_post_meta( $post_id, '_ebay_loc_shipping_options', true );
			$profile_details['int_shipping_options']                = get_post_meta( $post_id, '_ebay_int_shipping_options', true );
			$profile_details['PackagingHandlingCosts']              = get_post_meta( $post_id, '_ebay_PackagingHandlingCosts', true );
			$profile_details['InternationalPackagingHandlingCosts'] = get_post_meta( $post_id, '_ebay_InternationalPackagingHandlingCosts', true );
			$profile_details['shipping_loc_enable_free_shipping']   = get_post_meta( $post_id, '_ebay_shipping_loc_enable_free_shipping', true );

			// retain the profile's shipping package if the product-level package isn't set
			$shipping_package = get_post_meta( $post_id, '_ebay_shipping_package', true );

			if ( ! empty( $shipping_package ) ) {
                $profile_details['shipping_package'] = $shipping_package;
            }

			// check for custom product level seller profiles
			if ( get_post_meta( $post_id, '_ebay_seller_shipping_profile_id', true ) ) {

				$product_level_profile_id = get_post_meta( $post_id, '_ebay_seller_shipping_profile_id', true );
				$profile_details['seller_shipping_profile_id'] = $product_level_profile_id;

				// // check if shipping profile id exists (done in buildSellerProfiles())
				// $seller_shipping_profiles	= get_option('wplister_ebay_seller_shipping_profiles');
				// foreach ( $seller_shipping_profiles as $profile ) {
				// 	if ( $profile->ProfileID == $product_level_profile_id )
				// 		$profile_details['seller_shipping_profile_id'] = $product_level_profile_id;
				// }

			}

			// check for custom product level ship to locations
			if ( get_post_meta( $post_id, '_ebay_shipping_ShipToLocations', true ) )
				$profile_details['ShipToLocations']					= get_post_meta( $post_id, '_ebay_shipping_ShipToLocations', true );
			if ( get_post_meta( $post_id, '_ebay_shipping_ExcludeShipToLocations', true ) )
				$profile_details['ExcludeShipToLocations']			= get_post_meta( $post_id, '_ebay_shipping_ExcludeShipToLocations', true );

		}

		// Product-level shipping profile shouldn't be used if the shipping service type is disabled for the product #38483
//		elseif ( ( $product_level_profile_id = get_post_meta( $post_id, '_ebay_seller_shipping_profile_id', true ) ) ) {
//            $profile_details['seller_shipping_profile_id'] = $product_level_profile_id;
//        }

		return apply_filters( 'wple_adjusted_profile_details', $profile_details, $post_id );

	} /* end of adjustProfileDetails() */


	/**
	 * Build the listing's seller profile properties
	 */
	public function buildSellerProfiles() {

		$SellerProfiles = new SellerProfilesType();

		if ( @$this->profile_details['seller_shipping_profile_id'] ) {

			// get seller profiles for account
			$accounts = WPLE()->accounts;
			if ( isset( $accounts[ $this->account_id ] ) && ( $accounts[ $this->account_id ]->shipping_profiles ) ) {
				$seller_shipping_profiles = maybe_unserialize( $accounts[ $this->account_id ]->shipping_profiles );
			} else {
				$seller_shipping_profiles = get_option( 'wplister_ebay_seller_shipping_profiles' );
			}

			// check if shipping profile id exists
			$profile_exists = false;
			if ( is_array( $seller_shipping_profiles ) ) {
				foreach ( $seller_shipping_profiles as $profile ) {
					if ( $profile->ProfileID == $this->profile_details['seller_shipping_profile_id'] )
						$profile_exists = true;
				}
			}

			// There is no list, although the account uses policies: earlier versions emptied it when eBay did not send one.
			// Then the ID is sent like the payment and return policy below, and eBay checks it.
			$opted_out = isset( $accounts[ $this->account_id ] ) && '0' === (string) $accounts[ $this->account_id ]->seller_profiles;
			$no_own_list = isset( $accounts[ $this->account_id ] ) && ! $accounts[ $this->account_id ]->shipping_profiles; // the option may hold the list of another account
			if ( ( ! $seller_shipping_profiles || $no_own_list ) && ! $opted_out ) $profile_exists = true;

			if ( $profile_exists ) {
				$SellerProfiles->SellerShippingProfile = new SellerShippingProfileType();
				$SellerProfiles->SellerShippingProfile->setShippingProfileID( $this->profile_details['seller_shipping_profile_id'] );
			} else {
				// Say so instead of dropping the policy silently (#77223).
				// Payment and return policies below are attached without any such check,
				// so the listing would go out with those two but without a shipping policy.
				$this->warnAboutMissingShippingPolicy( $this->profile_details['seller_shipping_profile_id'] );
			}

		}

		if ( @$this->profile_details['seller_payment_profile_id'] ) {
			$SellerProfiles->SellerPaymentProfile = new SellerPaymentProfileType();
			$SellerProfiles->SellerPaymentProfile->setPaymentProfileID( $this->profile_details['seller_payment_profile_id'] );
		}

		if ( @$this->profile_details['seller_return_profile_id'] ) {
			$SellerProfiles->SellerReturnProfile = new SellerReturnProfileType();
			$SellerProfiles->SellerReturnProfile->setReturnProfileID( $this->profile_details['seller_return_profile_id'] );
		}

		$this->item->setSellerProfiles( $SellerProfiles );
	} /* end of buildSellerProfiles() */


	/**
	 * Tell the user when a stored eBay shipping policy could not be found (#77223)
	 *
	 * The policy ID is left out of the request either way - but leaving it out silently means
	 * the listing is published with the shipping details from its listing profile instead of
	 * the selected policy, with no error and nothing in the log. Typical cause: the account was
	 * re-authorized, switched, or moved to a different eBay site, so the stored policy ID no
	 * longer matches the business policies fetched for that account.
	 *
	 * @param string $profile_id the shipping policy ID that was not found
	 */
	private function warnAboutMissingShippingPolicy( $profile_id ) {

		// error() and not warn(): warn() only reaches the logfile from log level 4 (Warning) up,
		// and a fresh install has no log level set at all - the line would be missing on exactly
		// the systems where this bites. error() also writes to the WooCommerce log
		// (WooCommerce > Status > Logs, source WPLE), which is on by default. One line per
		// listing, so the trace stays complete even though the notice below appears once.
		WPLE()->logger->error(
			'Shipping policy #' . $profile_id . ' was not found in the business policies of eBay account #' . $this->account_id .
			' - the listing for product #' . $this->product_id . ' is submitted without a shipping policy.'
		);

		// Not dismissible on purpose: a persistent notice is dropped from the transient once it
		// has been displayed, so the X buys nothing - but it writes wple_dismissed_<md5(text)>
		// with no expiry and no user, and this text only varies by policy ID. One click would
		// silence that policy for every user, for good. Duplicates are collapsed in
		// WPLE_AdminMessages::add_message(), which sees the transient - a static would not,
		// because a bulk publish runs one request per listing.
		wple_show_message(
			sprintf(
				__( '<b>Note:</b> The selected eBay shipping policy (ID %s) was not found in the business policies stored for this eBay account and was skipped. Affected listings are submitted with the shipping details from their listing profile instead of the policy. Please reload your business policies on the Accounts page, then check the shipping policy on the affected listings.', 'wp-lister-for-ebay' ),
				esc_html( $profile_id )
			),
			'warn',
			array( 'persistent' => true )
		);
	} /* end of warnAboutMissingShippingPolicy() */


	/**
	 * @return void
	 */
	public function buildPrices() {
        WPLE()->logger->info( 'buildPrices #'. $this->product_id );


		// price has been calculated when applying the profile
		$start_price  = $this->listing->getStartPrice();
		WPLE()->logger->info( 'listing[price]: '. $start_price );

		$price = new AmountType();
		$price->setTypeValue( self::dbSafeFloatval( $start_price ) );
		$price->setTypeAttribute('currencyID', $this->profile_details['currency'] );
		$this->item->setStartPrice( $price );

		// optional BuyItNow price
		$bin_price = $this->listing->getBuyItNowPrice();

		if ( $bin_price ) {
			$price = new AmountType();
			$price->setTypeValue( $bin_price );
			$price->setTypeAttribute('currencyID', $this->profile_details['currency'] );
			$this->item->setBuyItNowPrice( $price );
            WPLE()->logger->info( 'BIN Price: '. $bin_price );
		}

		// optional ReservePrice
        $product_reserve_price = $this->listing->getReservePrice();

        if ( $this->listing->getType() == Listing::TYPE_AUCTION && !$product_reserve_price ) {
            // Delete the reserve price by setting it to 0
            $price = new AmountType();
            $price->setTypeValue( 0 );
            $price->setTypeAttribute('currencyID', $this->profile_details['currency'] );
			$this->item->setReservePrice( $price );
        }

		if ( $product_reserve_price ) {
			$price = new AmountType();
			$price->setTypeValue( $product_reserve_price );
			$price->setTypeAttribute('currencyID', $this->profile_details['currency'] );
			$this->item->setReservePrice( $price );
            WPLE()->logger->info( 'Product Reserve Price: '. $product_reserve_price );
		}

		// optional DiscountPriceInfo.OriginalRetailPrice
		if ( intval($this->profile_details['strikethrough_pricing']) != 0) {
			// mode 1 - use sale price
			if ( 1 == $this->profile_details['strikethrough_pricing'] ) {
				$original_price = ProductWrapper::getOriginalPrice( $this->listing->getProductId() );
				if ( ( $original_price ) && ( $start_price != $original_price ) ) {
					$retail = new AmountType();
					$retail->setTypeValue( $original_price );
					$retail->setTypeAttribute( 'currencyID', $this->profile_details['currency'] );

					$discount = new DiscountPriceInfoType();
					$discount->setOriginalRetailPrice( $retail );

					$this->item->setDiscountPriceInfo( $discount );
				}
			}

			// mode 2 - use MSRP
			if ( 2 == $this->profile_details['strikethrough_pricing'] ) {
				$msrp_price = $this->listing->getMsrpPrice();
				if ( ( $msrp_price ) && ( $start_price != $msrp_price ) ) {
					$price = new AmountType();
					$price->setTypeValue( $msrp_price );
					$price->setTypeAttribute('currencyID', $this->profile_details['currency'] );

					$discount = new DiscountPriceInfoType();
					$discount->setOriginalRetailPrice( $price );

					$this->item->setDiscountPriceInfo( $discount );
				}
			}

		} // OriginalRetailPrice / STP

        // Minimum Advertised Price (MAP)
        if ( 1 == @$this->profile_details['map_pricing'] ) {
            $original_price = ProductWrapper::getOriginalPrice( $this->listing->getProductId() );
            $sale_price     = ProductWrapper::getPrice( $this->listing->getProductId() );

            if ( ( $original_price ) && ( $start_price != $original_price ) ) {
                // set the StartPrice to the Original Price
	            $this->item->getStartPrice()->setTypeValue( self::dbSafeFloatval( $start_price ) );

                $exposure = empty( $this->profile_details['map_exposure'] ) ? 'DuringCheckout' : $this->profile_details['map_exposure'];

                if ( !$this->item->DiscountPriceInfo || !is_a( $this->item->DiscountPriceInfo, 'DiscountPriceInfoType' ) ) {
                    $this->item->setDiscountPriceInfo( new DiscountPriceInfoType() );
                }

				$price = new AmountType();
				$price->setTypeValue( $original_price );
				$price->setTypeAttribute( 'currencyID', $this->profile_details['currency'] );
				$this->item->getDiscountPriceInfo()->setOriginalRetailPrice( $price );

				$price = new AmountType();
				$price->setTypeValue( $sale_price );
				$price->setTypeAttribute('currencyID', $this->profile_details['currency'] );

				$this->item->getDiscountPriceInfo()->setMinimumAdvertisedPrice( $price );
                $this->item->getDiscountPriceInfo()->setMinimumAdvertisedPriceExposure( $exposure );
                $this->item->getDiscountPriceInfo()->setPricingTreatment( 'MAP' );
            }
        }

	} /* end of buildPrices() */


	public function buildImages() {
		$images         = $this->listing->getImages( true );
		$main_image     = $this->listing->getPrimaryImage( $this->listing->getProductId(), true );

		if ( ( trim($main_image) == '' ) && ( sizeof($images) > 0 ) ) $main_image = $images[0];

		// how many distinct pictures the product really has - see keepLiveGalleryOnRevise() #78040
		$all_pictures = array_merge( array( $main_image ), is_array( $images ) ? $images : array() );
		$all_pictures = array_filter( array_map( function ( $u ) { return is_string( $u ) ? trim( $u ) : ''; }, $all_pictures ), 'strlen' );
		$this->product_picture_count = count( array_unique( $all_pictures ) );

		// handle product image
		$pic = new PictureDetailsType();
		$pic->addPictureURL( wple_encode_url( WPLE_SmallPictureHelper::maybeEnlarge( $main_image ) ) );

		// handle gallery type
		$gallery_type = $this->profile_details['gallery_type'] ??  'Gallery';
		$gallery_type = in_array( $gallery_type, array('Gallery','Plus','Featured') ) ? $gallery_type : 'Gallery';

		if ( $this->profile_details['with_gallery_image'] ) {
			$pic->setGalleryType( $gallery_type );
		}

		$this->item->setPictureDetails( $pic );


	} /* end of buildImages() */


	/**
	 * Returns the URL to put into a listing's PictureDetails/VariationSpecificPictureSet for
	 * one local image: the EPS URL when the listing's pictures are eBay hosted, the local URL
	 * when they are not.
	 *
	 * eBay refuses a listing whose pictures mix eBay hosted (EPS) and self hosted URLs -
	 * AddItem/ReviseItem then fails COMPLETELY with error 20004 "A mixture of Self Hosted and
	 * EPS pictures are not allowed". Measured against a live account on 2026-10-29 (#77821),
	 * in BOTH directions, and Item.PictureDetails counts together with
	 * Item.Variations.Pictures: a self hosted main image next to one variation picture that
	 * came back from the EPS cache is a hard failure, and so is the other way round.
	 *
	 * buildImages() records which class the main image ended up in ($main_image_is_self_hosted,
	 * true whenever the EPS upload failed - which is every picture while EPS is unreachable)
	 * and it runs before buildVariations(), so every other picture of the listing can follow
	 * it. When the main image is self hosted there is deliberately NO upload attempt: it would
	 * either fail the same way, or return a cached EPS URL that must not stand next to a self
	 * hosted one.
	 *
	 * @param string $image_url local image URL, already run through wple_encode_url()
	 *
	 * @return string|false|null EPS URL, the unchanged local URL, or false/null on a failed upload
	 */
	private function pictureUrlForListing( $image_url ) {

		if ( $this->main_image_is_self_hosted ) {
			// below 500 px: eBay fetches an enlarged copy from the shop instead
			return WPLE_SmallPictureHelper::maybeEnlarge( $image_url );
		}

		return $this->lm->uploadPictureToEPS( $image_url, $this->listing_id, $this->session );
	}


	public function buildProductListingDetails( $product_sku ) {
		$product_id = $this->product_id;
		$product    = $this->listing->getProduct();
		$global_id  = is_callable( [$product, 'get_global_unique_id'] ) ? $product->get_global_unique_id() : '';
		$hasVariations   = ProductWrapper::hasVariations( $this->listing->getProductId() );
		$isVariation     = ProductWrapper::isSingleVariation( $this->listing->getProductId() );

		// if this is a variable product to be flattened, set $hasVariations to false (allow UPC/EAN to be set to "Does not apply")
		if ( $hasVariations && $this->profile_details['variations_mode'] == 'flat' ) {
			$hasVariations = false;
		}

		// if this is a single split variation, use variation post_id - but remember parent_id to fetch Brand
		$parent_id = $product_id;
		if ( $isVariation ) {
			$product_id = $this->listing->getProductId();
		}

		// handle Product ID (UPC, EAN, MPN, etc.)
		$autofill_missing_gtin = get_option('wplister_autofill_missing_gtin');
		$DoesNotApplyText = WPLE_eBaySite::getSiteObj( $this->site_id )->DoesNotApplyText;
		$DoesNotApplyText = empty( $DoesNotApplyText ) ? 'Does not apply' : $DoesNotApplyText;
		WPLE()->logger->info('DoesNotApplyText for site ID '.$this->site_id.': '.$DoesNotApplyText);

		// check if primary category requires UPC or EAN
		$primary_category_id = $this->item->getPrimaryCategory()->getCategoryID();
		$UPCEnabled          = EbayCategoriesModel::getUPCEnabledForCategory( $primary_category_id, $this->site_id, $this->account_id );
		$EANEnabled          = EbayCategoriesModel::getEANEnabledForCategory( $primary_category_id, $this->site_id, $this->account_id );
		if ( $UPCEnabled == 'Required' && $autofill_missing_gtin != 'both' ) $autofill_missing_gtin = 'upc';
		if ( $EANEnabled == 'Required' && $autofill_missing_gtin != 'both' ) $autofill_missing_gtin = 'ean';
		//WPLE()->logger->info('UPCEnabled for category ID '.$primary_category_id.': '.$UPCEnabled);
		//WPLE()->logger->info('EANEnabled for category ID '.$primary_category_id.': '.$EANEnabled);

		// build ProductListingDetails
        $tplModel              = new TemplatesModel();
		$ProductListingDetails = new ProductListingDetailsType();
		$has_details           = false;

		// set UPC from product - if provided
		$product_upc = get_post_meta( $product_id, '_ebay_upc', true );
		if ( $product_upc ) {
			$product_upc = $tplModel->processAttributeShortcodes( $product_id, $product_upc );
			$product_upc = $tplModel->processCustomMetaShortcodes( $product_id, $product_upc );
		}

		if ( !empty( $product_upc ) ) {
		    $product_upc = $tplModel->processAttributeShortcodes( $product_id, $product_upc );
		    $product_upc = $tplModel->processCustomMetaShortcodes( $product_id, $product_upc );

            $ProductListingDetails->setUPC( $product_upc );
            $has_details = true;
        } elseif ( $product_sku && ( $this->profile_details['use_sku_as_upc'] == '1' ) ) {
			// Set UPC from SKU
			$ProductListingDetails->setUPC( $product_sku );
			$has_details = true;
		} elseif ( $global_id && !empty( $this->profile_details['use_global_id_as_upc'] ) ) {
			// Set UPC from SKU
			$ProductListingDetails->setUPC( $global_id );
			$has_details = true;
		} elseif ( ( $autofill_missing_gtin == 'upc' || $autofill_missing_gtin == 'both' )  && ! $hasVariations ) {
			$ProductListingDetails->setUPC( $DoesNotApplyText );
			$has_details = true;
		}

		// set EAN from product - if provided
        if ( !$hasVariations ) {
	        $product_ean = get_post_meta( $product_id, '_ebay_ean', true );
            if ( $product_ean ) {
	            $product_ean = $tplModel->processAttributeShortcodes( $product_id, $product_ean );
	            $product_ean = $tplModel->processCustomMetaShortcodes( $product_id, $product_ean );
            }

	        if ( $product_ean ) {
                $ProductListingDetails->setEAN( $product_ean );
                $has_details = true;
            } elseif ( $product_sku && ( @$this->profile_details['use_sku_as_ean'] == '1' ) ) {
	            // Set EAN from SKU
	            $ProductListingDetails->setEAN( $product_sku );
	            $has_details = true;
            } elseif ( $global_id && !empty( $this->profile_details['use_global_id_as_ean'] ) ) {
	            // Set EAN from SKU
	            $ProductListingDetails->setEAN( $global_id );
	            $has_details = true;
            } elseif ( class_exists( 'WPM_Product_GTIN_WC' ) && $product_ean = get_post_meta( $product_id, '_wpm_gtin_code', true ) ) {
                // Support for the Product GTIN plugin (https://wordpress.org/plugins/product-gtin-ean-upc-isbn-for-woocommerce/) #39320
                $ProductListingDetails->setEAN( $product_ean );
                $has_details = true;
            } elseif ( $autofill_missing_gtin == 'ean' || $autofill_missing_gtin == 'both' ) {
                $ProductListingDetails->setEAN( $DoesNotApplyText );
                $has_details = true;
            }
        }

		// set ISBN from product - if provided
		if ( $product_isbn = get_post_meta( $product_id, '_ebay_isbn', true ) ) {
            $product_isbn = $tplModel->processAttributeShortcodes( $product_id, $product_isbn );
            $product_isbn = $tplModel->processCustomMetaShortcodes( $product_id, $product_isbn );

			$ProductListingDetails->setISBN( $product_isbn );
			$has_details = true;
		}

		// set EPID from product - if provided
		if ( $product_epid = get_post_meta( $product_id, '_ebay_epid', true ) ) {
            $product_epid = $tplModel->processAttributeShortcodes( $product_id, $product_epid );
            $product_epid = $tplModel->processCustomMetaShortcodes( $product_id, $product_epid );

			$ProductListingDetails->setProductReferenceID( $product_epid );
			$has_details = true;
		}

		// set Brand/MPN from product - if provided
		$product_brand = get_post_meta( $parent_id, '_ebay_brand', true );
		$product_mpn   = get_post_meta( $product_id,   '_ebay_mpn',   true );

        if ( $product_sku && ( @$this->profile_details['use_sku_as_mpn'] == '1' ) ) {
            $product_mpn = $product_sku;
        } elseif ( $global_id && !empty( $this->profile_details['use_global_id_as_mpn'] ) ) {
			$product_mpn = $global_id;
        }


		if ( $product_brand && $product_mpn ) {
            $product_brand = $tplModel->processAttributeShortcodes( $product_id, $product_brand );
            $product_brand = $tplModel->processCustomMetaShortcodes( $product_id, $product_brand );

            $product_mpn = $tplModel->processAttributeShortcodes( $product_id, $product_mpn );
            $product_mpn = $tplModel->processCustomMetaShortcodes( $product_id, $product_mpn );

			// Note: MPN is always paired with Brand for single-variation listings,
			// but for multiple-variation listings, only the Brand value should be specified in the BrandMPN container
			// and the MPN for each product variation will be specified through a VariationSpecifics.NameValueList container.
			// (the above might be wrong - submitting a BrandMPN container without MPN set results in error 37...)
			$ProductListingDetails->BrandMPN = new BrandMPNType();
			$ProductListingDetails->BrandMPN->setBrand( $product_brand );

			if ( $product_mpn ) {
				$ProductListingDetails->BrandMPN->setMPN( $product_mpn );
			}

			$has_details = true;
		} elseif ( $this->listing->getDuration() == 'GTC' && !$product_brand && !$product_mpn ) {
		    // For GTC listings, brand and MPN cannot be both empty! #17790
            $ProductListingDetails->BrandMPN = new BrandMPNType();
            $ProductListingDetails->BrandMPN->setBrand( 'Unbranded' );
            $ProductListingDetails->BrandMPN->setMPN( 'Does not apply' );

            $has_details = true;
        }

		// include prefilled info (default) - if enabled in profile
		$include_prefilled_info = isset( $this->profile_details['include_prefilled_info'] ) ? (bool)$this->profile_details['include_prefilled_info'] : true;

		// Set IncludePrefilledItemInformation to pass it on to eBay even if $include_prefilled_info is false #16018
		// $ProductListingDetails->setIncludePrefilledItemInformation( $include_prefilled_info ? 1 : 0 ); // does not exist in API version 1045

		if ( $include_prefilled_info ) {
            $ProductListingDetails->setIncludeeBayProductDetails( 'true' ); // #52060
			$ProductListingDetails->setUseFirstProduct( true );
			$ProductListingDetails->setIncludeStockPhotoURL( true );
			//$ProductListingDetails->setIncludePrefilledItemInformation( $include_prefilled_info ? 1 : 0 );
			// $ProductListingDetails->setUseStockPhotoURLAsGallery( true );
		} else {
            $ProductListingDetails->setIncludeeBayProductDetails( 'false' );  // #52060
        }

		// only set ProductListingDetails if at least one product ID is set
		if ( $has_details ) {
			$this->item->setProductListingDetails( $ProductListingDetails );
			// WPLE()->logger->info("buildProductListingDetails: " . print_r($item->getProductListingDetails(),1) );
		}

	} /* end of buildProductListingDetails() */


	/**
	 * Set item properties based on data from the WC Product
	 */
	public function buildProductOptions() {
		$product_id = $this->product_id;
		$hasVariations   = ProductWrapper::hasVariations( $this->listing->getProductId() );
		$isVariation     = ProductWrapper::isSingleVariation( $this->listing->getProductId() );

		// get product SKU
		$product_sku = ProductWrapper::getSKU( $product_id );

		// if this is a single split variation, use variation SKU instead of parent SKU
		if ( $isVariation ) {
			$product_sku = ProductWrapper::getSKU( $this->listing->getProductId() );
		}

		// set SKU - if not empty
		if ( trim( $product_sku ) == '' ) $product_sku = false;
		if ( $product_sku ) {
			$this->item->setSKU( $product_sku );
		}

		// build buildProductListingDetails (UPC, EAN, MPN, etc.)
		//$item = $this->buildProductListingDetails( $id, $item, $post_id, $profile_details, $listing, $hasVariations, $isVariation, $product_sku );
		$this->buildProductListingDetails( $product_sku );

		// add subtitle if enabled
		if ( @$this->profile_details['subtitle_enabled'] == 1 ) {

			// check if custom post meta field '_ebay_subtitle' exists
			if ( get_post_meta( $product_id, '_ebay_subtitle', true ) ) {
				$subtitle = get_post_meta( $product_id, '_ebay_subtitle', true );
			} elseif ( get_post_meta( $product_id, 'ebay_subtitle', true ) ) {
				$subtitle = get_post_meta( $product_id, 'ebay_subtitle', true );
			} else {
				// check for custom subtitle from profile
				$subtitle = @$this->profile_details['custom_subtitle'];
			}

			// if empty use product excerpt
			if ( $subtitle == '' && apply_filters( 'wple_use_excerpt_as_subtitle', true ) ) {
				$the_post = get_post( $product_id );
				$subtitle = strip_tags( $the_post->post_excerpt );
			}

			if ( !empty( $subtitle ) ) {
                // limit to 55 chars to avoid error
                // decode HTML characters so they are sent to eBay in its normal form #23656
                $subtitle = html_entity_decode( $subtitle, ENT_QUOTES, 'UTF-8' );
                $subtitle = mb_substr( $subtitle, 0, 55 );

                $this->item->setSubTitle( $subtitle );
                WPLE()->logger->debug( 'setSubTitle: '.$subtitle );
            }

		}

		// item condition description
		//
		// condition_description is the two-meanings column (free text for
		// most categories, a structured ConditionDescriptors value id for categories that
		// use the block built in buildProfileOptions()). Suppression is coupled through
		// EbayCategoriesModel::categoryUsesConditionDescriptors() - still the trading-card
		// whitelist underneath for this commit, see that method's docblock for why it is
		// not accessor-driven yet.
		$condition_description = false;
		if ( @$this->profile_details['condition_description'] != '' && $this->item->getPrimaryCategory() && !EbayCategoriesModel::categoryUsesConditionDescriptors( $this->item->getPrimaryCategory()->getCategoryID(), $this->site_id, $this->account_id ) ) {
			$condition_description =  $this->profile_details['condition_description'];
			$templatesModel = new TemplatesModel();
			$condition_description = $templatesModel->processAllTextShortcodes( $product_id, $condition_description );
			$this->item->setConditionDescription( $condition_description );
		}

	} /* end of buildProductOptions() */

    /**
     * Set listing properties based on the profile data
     */
	public function buildProfileOptions() {

		// Set Local Info
		$this->item->Currency        = $this->profile_details['currency'];
		$this->item->Country         = $this->profile_details['country'];
		$this->item->Location        = $this->profile_details['location'];
		$this->item->DispatchTimeMax = $this->profile_details['dispatch_time'];

		// disable GetItFast if dispatch time does not allow it - fixes revising imported items
		if ( intval($this->profile_details['dispatch_time']) > 1 ) {
			$this->item->setGetItFast( 0 );
		}

		// item condition
		if ( $this->profile_details['condition_id'] != 'none' && !empty( $this->profile_details['condition_id'] ) ) {
			$this->item->setConditionID( $this->profile_details['condition_id'] );

			// For "Ungraded"/"Graded" trading cards, we'll need to include the ConditionDescriptorType
			// in the request #62252. The NameIDs used to be hard-coded (40001/27501/27502/27503) -
			// those are trading-card IDs only; coin categories use a fully disjoint range (1-5). They are now read
			// from EbayCategoriesModel::getConditionDescriptorsForCategory() - the live eBay metadata
			// for this category - and fall back to the historical literals only when that accessor has
			// no answer yet (cold cache, or a marketplace that genuinely reports none, e.g. EBAY_DE).
			// The gate itself is intentionally still the whitelist - see
			// EbayCategoriesModel::categoryUsesConditionDescriptors() for why.
			if ( $this->item->getPrimaryCategory() && EbayCategoriesModel::categoryUsesConditionDescriptors( $this->item->getPrimaryCategory()->getCategoryID(), $this->site_id, $this->account_id ) ) {
				$category_id = $this->item->getPrimaryCategory()->getCategoryID();
				$descriptor_map = EbayCategoriesModel::getConditionDescriptorsForCategory( $category_id, $this->site_id, $this->account_id );
				// 3.8.18 - the historical card NameIDs (40001/27501-27503) are trading-card ids only;
				// a coin category with no live data must not fall back to them
				$is_trading_card = in_array( (string) $category_id, EbayCategoriesModel::getTradingCardsCategories() );

				$conditionDescContainer = new ConditionDescriptorsType();
				if ( $this->item->getConditionID() == 4000 ) {

					$descriptors_for_condition = isset( $descriptor_map[4000] ) && is_array( $descriptor_map[4000] ) ? $descriptor_map[4000] : array();
					$entries = self::resolveSingleConditionDescriptor(
						$descriptors_for_condition,
						@$this->profile_details['condition_description'],
						$is_trading_card ? '40001' : null // legacy trading-card fallback when the live map is empty
					);
					foreach ( $entries as $entry ) {
						$conditionType = new ConditionDescriptorType();
						$conditionType->setName( $entry['name'] );
						if ( $entry['value'] !== null )           $conditionType->setValue( $entry['value'] );
						if ( $entry['additional_info'] !== null ) $conditionType->setAdditionalInfo( $entry['additional_info'] );
						$conditionDescContainer->addConditionDescriptor( $conditionType );
					}
					//$item->setConditionDescriptors( $conditionDescContainer );
					$this->item->ConditionDescriptors = $conditionDescContainer;
				} elseif ( $this->item->getConditionID() == 2750 ) {

					$descriptors_for_condition = isset( $descriptor_map[2750] ) && is_array( $descriptor_map[2750] ) ? $descriptor_map[2750] : array();
					$entries = self::resolveGradedConditionDescriptors(
						$descriptors_for_condition,
						$this->profile_details,
						$is_trading_card ? array( // legacy trading-card fallback when the live map is empty
							'professional_grader' => '27501',
							'grade'                => '27502',
							'certification_number' => '27503',
						) : array()
					);
					foreach ( $entries as $entry ) {
						$conditionType = new ConditionDescriptorType();
						$conditionType->setName( $entry['name'] );
						if ( $entry['value'] !== null )           $conditionType->setValue( $entry['value'] );
						if ( $entry['additional_info'] !== null ) $conditionType->setAdditionalInfo( $entry['additional_info'] );
						$conditionDescContainer->addConditionDescriptor( $conditionType );
					}

				}
				// 3.8.18 - never send an empty <ConditionDescriptors/> container to eBay: only
				// attach it when at least one descriptor was resolved
				$resolved = $conditionDescContainer->getConditionDescriptors();
				if ( ! empty( $resolved ) ) {
					$this->item->ConditionDescriptors = $conditionDescContainer;
				} else {
					$this->item->ConditionDescriptors = null;
					WPLE()->logger->info( 'buildProfileOptions(): no condition descriptors resolved for category '. $category_id .' / condition '. $this->item->getConditionID() .' - not sending ConditionDescriptors' );
				}
			}
		}

		// postal code
		if ( $this->profile_details['postcode'] != '' ) {
			$this->item->setPostalCode( $this->profile_details['postcode'] );
		}

		// handle VAT (percent)
		if ( $this->profile_details['tax_mode'] == 'fix' ) {
			$this->item->VATDetails = new VATDetailsType();
			$this->item->VATDetails->VATPercent = self::dbSafeFloatval( $this->profile_details['vat_percent'] );
		}

		// handle B2B option
		if ( @$this->profile_details['b2b_only'] == 1 ) {
			if ( $this->item->getVATDetails() == null ) $this->item->VATDetails = new VATDetailsType();
			$this->item->VATDetails->BusinessSeller = true;
			$this->item->VATDetails->RestrictedToBusiness = true;
		}

		// handle eBay Plus option
		if ( @$this->profile_details['ebayplus_enabled'] == 1 ) {
			$this->item->seteBayPlus( 'true' );
		} else {
		    // dont set it at all
			//$item->eBayPlus = false;
		}

		// use Sales Tax Table if enabled
        $this->item->setUseTaxTable( 0 );
        if ( $this->profile_details['tax_mode'] == 'ebay_table' ) {
			$this->item->setUseTaxTable( 1 );
		}

		// private listing - disabled as of version 2.0.34
		// "The PrivateListing field has been deprecated and removed from the WSDL with Version 1045. This field should no longer be used."
		// https://developer.ebay.com/devzone/xml/docs/reference/ebay/AddFixedPriceItem.html
		// if ( @$profile_details['private_listing'] == 1 ) {
		// 	$item->setPrivateListing( true );
		// }

		// bold title
		if ( @$this->profile_details['bold_title'] == 1 ) {
			$this->item->addListingEnhancement('BoldTitle');
		}

		// Removed in WSDL v.1311
		//$this->item->setHitCounter( $this->profile_details['counter_style'] );
		// $item->addListingEnhancement('Highlight');



	} /* end of buildProfileOptions() */

	/**
	 * Guarded logger for the pure resolve*ConditionDescriptor* helpers below - they are
	 * documented as callable without WordPress loaded (the offline harness does exactly
	 * that), so this must not fatal when WPLE() does not exist.
	 */
	private static function logDescriptorResolution( $message ) {
		if ( function_exists( 'WPLE' ) && WPLE() && isset( WPLE()->logger ) ) {
			WPLE()->logger->debug( $message );
		}
	}

	/**
	 * Resolve the ConditionDescriptor(s) for an item sitting on ConditionID 4000
	 * ("Ungraded"/"Not professionally graded" - the one condition that always carries
	 * exactly one descriptor: 40001 "Card Condition" for trading cards, 2 "Coin Condition"
	 * for coins). Pure function - no WordPress, no eBay calls - so it can be fed a
	 * decoded get_item_condition_policies response directly.
	 *
	 * Deliberately NOT category-branched: whichever single descriptor the live map
	 * reports for this condition gets used, by its OWN id and OWN mode - that is what
	 * makes this one function correct for both the card and the coin namespace without
	 * knowing which category it is looking at.
	 *
	 * SELECTION_ONLY is the measured mode for both 40001 (cards) and 2 (coins) - a stored
	 * value that is not one of the live enum ids is not sent at all; free text can never
	 * satisfy a SELECTION_ONLY field (hard constraint from the build order; coin descriptor
	 * 2 "Coin Condition" is REQUIRED + SELECTION_ONLY with exactly 4 values: 7/8/9/10).
	 * FREE_TEXT would be sent as AdditionalInfo, matching how 27503/5 "Certification
	 * number" is sent elsewhere in this class - no live descriptor is known to use
	 * FREE_TEXT under 4000 today, this branch exists so the function does not silently
	 * misuse Value for a mode it was not measured against.
	 *
	 * @param array       $descriptors_for_condition  array( descriptor_id => spec ) for condition
	 *                                                 4000 only, as returned by
	 *                                                 EbayCategoriesModel::getConditionDescriptorsForCategory().
	 *                                                 Empty when the live map has no answer.
	 * @param string|null $profile_value               profile_details['condition_description']
	 * @param string|null $legacy_name_id              NameID to fall back to, UNVALIDATED, when
	 *                                                  $descriptors_for_condition is empty - keeps the
	 *                                                  three trading-card categories byte-identical to
	 *                                                  today's payload while the live map is cold. Pass
	 *                                                  null for categories that never had a hard-coded
	 *                                                  NameID (i.e. everything that is not a trading card).
	 * @return array  list of array( 'name' => string, 'value' => string|null, 'additional_info' => string|null )
	 */
	public static function resolveSingleConditionDescriptor( array $descriptors_for_condition, $profile_value, $legacy_name_id = null ) {
		$entries = array();

		if ( empty( $descriptors_for_condition ) ) {
			// no live answer - fall back to the historical, unvalidated literal so the
			// three trading-card categories never regress while the live map is cold
			if ( $legacy_name_id !== null && ! empty( $profile_value ) ) {
				$entries[] = array( 'name' => (string) $legacy_name_id, 'value' => $profile_value, 'additional_info' => null );
			}
			return $entries;
		}

		foreach ( $descriptors_for_condition as $descriptor_id => $spec ) {
			$descriptor_id = (string) $descriptor_id; // numeric keys get cast to int by PHP - see parseConditionDescriptors()
			$mode = isset( $spec['mode'] ) ? $spec['mode'] : '';

			if ( $mode === 'FREE_TEXT' ) {
				if ( ! empty( $profile_value ) ) {
					$entries[] = array( 'name' => $descriptor_id, 'value' => null, 'additional_info' => $profile_value );
				}
				continue;
			}

			if ( $mode === 'SELECTION_ONLY' ) {
				$values = isset( $spec['values'] ) && is_array( $spec['values'] ) ? $spec['values'] : array();
				if ( $profile_value !== null && $profile_value !== '' && isset( $values[ $profile_value ] ) ) {
					$entries[] = array( 'name' => $descriptor_id, 'value' => (string) $profile_value, 'additional_info' => null );
				} else {
					self::logDescriptorResolution( 'resolveSingleConditionDescriptor(): descriptor '. $descriptor_id .' is SELECTION_ONLY/REQUIRED but the stored condition_description ('. var_export( $profile_value, true ) .') is not one of its live enum values - sending no descriptor for this item instead of an invalid one.' );
				}
				continue;
			}

			// unknown/unmeasured mode - do not guess which setter to use
			self::logDescriptorResolution( 'resolveSingleConditionDescriptor(): descriptor '. $descriptor_id .' has an unmeasured mode ('. var_export( $mode, true ) .') - skipping.' );
		}

		return $entries;
	} // resolveSingleConditionDescriptor()

	/**
	 * Resolve the ConditionDescriptor(s) for an item sitting on ConditionID 2750
	 * ("Graded"/"Professionally graded"). Pure function, same contract as
	 * resolveSingleConditionDescriptor() above.
	 *
	 * Matches descriptors to profile fields BY NAME, not by id or position, because the
	 * ids themselves are category-specific (cards: 27501/27502/27503, coins: 1/3/4/5) -
	 * name text is the only thing both namespaces agree on ("grader", "grade", "certif...").
	 * "Numerical grade" (coin descriptor 4, REQUIRED, dependsOn Letter grade) is fed by the
	 * numerical_grade profile field since 3.8.18 and is only sent when its value is allowed
	 * for the chosen Letter grade (eBay's per-value constraints); a required descriptor with
	 * nothing valid to send is skipped and logged, never guessed.
	 *
	 * @param array $descriptors_for_condition  array( descriptor_id => spec ) for condition 2750
	 * @param array $profile_details            profile_details array (professional_grader / grade /
	 *                                           certification_number)
	 * @param array $legacy_name_ids             array( profile_field => NameID ), fallback used
	 *                                           UNVALIDATED only when $descriptors_for_condition is
	 *                                           empty - same cold-cache safety net as above.
	 * @return array  list of array( 'name' => string, 'value' => string|null, 'additional_info' => string|null )
	 */
	public static function resolveGradedConditionDescriptors( array $descriptors_for_condition, array $profile_details, array $legacy_name_ids = array() ) {
		$entries = array();

		if ( empty( $descriptors_for_condition ) ) {
			// no live answer - fall back to the historical, unvalidated literals
			foreach ( array(
				'professional_grader' => null, // Value
				'grade'                => null, // Value
			) as $field => $unused ) {
				if ( isset( $legacy_name_ids[ $field ] ) && ! empty( $profile_details[ $field ] ) ) {
					$entries[] = array( 'name' => (string) $legacy_name_ids[ $field ], 'value' => $profile_details[ $field ], 'additional_info' => null );
				}
			}
			if ( isset( $legacy_name_ids['certification_number'] ) && ! empty( $profile_details['certification_number'] ) ) {
				$entries[] = array( 'name' => (string) $legacy_name_ids['certification_number'], 'value' => null, 'additional_info' => $profile_details['certification_number'] );
			}
			return $entries;
		}

		foreach ( $descriptors_for_condition as $descriptor_id => $spec ) {
			$descriptor_id = (string) $descriptor_id;
			$name = isset( $spec['name'] ) ? $spec['name'] : '';
			$mode = isset( $spec['mode'] ) ? $spec['mode'] : '';

			// 3.8.18 - by descriptor id first, name only for unknown ids: eBay localizes the names
			// (EBAY_DE "Bewertungsexperte"/"Bewertung"), see EbayCategoriesModel::getGradedDescriptorProfileField()
			$profile_field = EbayCategoriesModel::getGradedDescriptorProfileField( $descriptor_id, $name );
			if ( $profile_field === null ) {
				self::logDescriptorResolution( 'resolveGradedConditionDescriptors(): descriptor '. $descriptor_id .' ('. $name .') does not match a known profile field - skipping.' );
				continue;
			}

			$profile_value = isset( $profile_details[ $profile_field ] ) ? $profile_details[ $profile_field ] : null;

			if ( $mode === 'FREE_TEXT' ) {
				if ( ! empty( $profile_value ) ) {
					$entries[] = array( 'name' => $descriptor_id, 'value' => null, 'additional_info' => $profile_value );
				}
				continue;
			}

			if ( $mode === 'SELECTION_ONLY' ) {
				$values = isset( $spec['values'] ) && is_array( $spec['values'] ) ? $spec['values'] : array();
				$value_constraints = isset( $spec['value_constraints'] ) && is_array( $spec['value_constraints'] ) ? $spec['value_constraints'] : array();
				if ( $profile_field === 'numerical_grade' && empty( $values ) ) {
					// 3.8.18 - eBay listed descriptor 4 without values: validate against the built-in list,
					// 3.8.21 - but only where its (EBAY_US) ids are the marketplace's ids - not on EBAY_GB
					$letter_values = array();
					foreach ( $descriptors_for_condition as $other_id => $other_spec ) {
						if ( EbayCategoriesModel::getGradedDescriptorProfileField( $other_id, $other_spec['name'] ?? '' ) === 'grade' ) {
							$letter_values = isset( $other_spec['values'] ) && is_array( $other_spec['values'] ) ? $other_spec['values'] : array();
						}
					}
					if ( EbayCategoriesModel::coinNumericalGradeStaticFieldFits( $letter_values ) ) {
						$static = EbayCategoriesModel::getCoinNumericalGradeStaticField();
						$values = $static['values']; $value_constraints = $static['value_constraints'];
					}
				}
				if ( $profile_value !== null && $profile_value !== '' && isset( $values[ $profile_value ] ) ) {
					// 3.8.18 - per-value constraints (coin Numerical grade 65 only with Letter grade MS/PR):
					// a value whose required companion value is not chosen is not sent
					$mismatch = self::conditionDescriptorValueMismatch( (string) $profile_value, $value_constraints, $descriptors_for_condition, $profile_details );
					if ( $mismatch !== null ) {
						self::logDescriptorResolution( 'resolveGradedConditionDescriptors(): descriptor '. $descriptor_id .' ('. $name .') value '. $profile_value .' requires descriptor '. $mismatch .' to be one of its allowed values - sending no descriptor '. $descriptor_id .' instead of an invalid combination.' );
						continue;
					}
					$entries[] = array( 'name' => $descriptor_id, 'value' => (string) $profile_value, 'additional_info' => null );
				} else {
					self::logDescriptorResolution( 'resolveGradedConditionDescriptors(): descriptor '. $descriptor_id .' ('. $name .') is SELECTION_ONLY but the stored '. $profile_field .' ('. var_export( $profile_value, true ) .') is not one of its live enum values - sending no descriptor for this item instead of an invalid one.' );
				}
				continue;
			}

			self::logDescriptorResolution( 'resolveGradedConditionDescriptors(): descriptor '. $descriptor_id .' ('. $name .') has an unmeasured mode ('. var_export( $mode, true ) .') - skipping.' );
		}

		return $entries;
	} // resolveGradedConditionDescriptors()

	/**
	 * 3.8.18 - check one chosen descriptor value against its per-value constraints
	 * (parseConditionDescriptors() 'value_constraints'). Pure.
	 *
	 * @param string $value_id
	 * @param array  $value_constraints          array( value_id => array( other_descriptor_id => allowed value ids ) )
	 * @param array  $descriptors_for_condition  to find which profile field feeds the other descriptor
	 * @param array  $profile_details
	 * @return string|null  the other descriptor id that is not satisfied, or null when the value is fine
	 */
	private static function conditionDescriptorValueMismatch( $value_id, array $value_constraints, array $descriptors_for_condition, array $profile_details ) {
		if ( empty( $value_constraints[ $value_id ] ) || ! is_array( $value_constraints[ $value_id ] ) ) {
			return null;
		}
		foreach ( $value_constraints[ $value_id ] as $other_id => $allowed ) {
			$other_id   = (string) $other_id;
			$other_name = isset( $descriptors_for_condition[ $other_id ]['name'] ) ? $descriptors_for_condition[ $other_id ]['name'] : '';
			$other_field = EbayCategoriesModel::getGradedDescriptorProfileField( $other_id, $other_name );
			$other_value = $other_field && isset( $profile_details[ $other_field ] ) ? (string) $profile_details[ $other_field ] : '';
			if ( $other_value === '' || ! in_array( $other_value, array_map( 'strval', (array) $allowed ), true ) ) {
				return $other_id;
			}
		}
		return null;
	}


	// schedule listing
	public function buildSchedule() {

	} /* end of buildSchedule() */


	public function buildPayment() {

		// no payment options for classified ads
		if ( $this->item->getListingType() == 'LeadGeneration' ) {
			return;
		}

		// get paypal email address
		$accounts = WPLE()->accounts;
		if ( isset( $accounts[ $this->account_id ] ) && ( $accounts[ $this->account_id ]->paypal_email ) ) {
			$PayPalEmailAddress = $accounts[ $this->account_id ]->paypal_email;
		} else {
			$PayPalEmailAddress = get_option( 'wplister_paypal_email' );
		}

		// set payment methods
		foreach ( (array)$this->profile_details['payment_options'] as $payment_method ) {
            // check to prevent fatal errors reported in #48872
            if ( !isset( $payment_method ) || empty( $payment_method['payment_name'] ) ) continue;

			# BuyerPaymentMethodCodeType
			$this->item->addPaymentMethods( $payment_method['payment_name'] );
			if ( $payment_method['payment_name'] == 'PayPal' ) {
				$this->item->PayPalEmailAddress = $PayPalEmailAddress;
			}
		}

        // handle require immediate payment option
        if ( @$this->profile_details['autopay'] == '1' ) {
			$this->item->setAutoPay( true );
        } else {
			$this->item->setAutoPay( 0 );
        }

		// ReturnPolicy - only set this if there is no Return Profile ID selected
		if ( empty( $this->profile_details['seller_return_profile_id'] ) ) {
			$this->item->ReturnPolicy = new ReturnPolicyType();
			if ( $this->profile_details['returns_accepted'] == 1 ) {
				$this->item->ReturnPolicy->ReturnsAcceptedOption = 'ReturnsAccepted';
				$this->item->ReturnPolicy->ReturnsWithinOption   = $this->profile_details['returns_within'];
				$this->item->ReturnPolicy->Description           = stripslashes( $this->profile_details['returns_description'] );

				if ( ( isset( $this->profile_details['RestockingFee'] ) ) && ( $this->profile_details['RestockingFee'] != '' ) ) {
					$this->item->ReturnPolicy->RestockingFeeValueOption = $this->profile_details['RestockingFee'];
				}

				if ( ( isset( $this->profile_details['ShippingCostPaidBy'] ) ) && ( $this->profile_details['ShippingCostPaidBy'] != '' ) ) {
					$this->item->ReturnPolicy->ShippingCostPaidByOption = $this->profile_details['ShippingCostPaidBy'];
				}

				if ( ( isset( $this->profile_details['RefundOption'] ) ) && ( $this->profile_details['RefundOption'] != '' ) ) {
					$this->item->ReturnPolicy->RefundOption = $this->profile_details['RefundOption'];
				}

			} else {
				$this->item->ReturnPolicy->ReturnsAcceptedOption = 'ReturnsNotAccepted';
			}
		}
	} /* end of buildPayment() */


	public function buildShipping() {
		$product_id = $this->product_id;
		$isVariation = ProductWrapper::isSingleVariation( $product_id );

		// no shipping options for classified ads
		if ( $this->item->getListingType() == 'LeadGeneration' ) return;

		// handle flat and calc shipping
		WPLE()->logger->info('shipping_service_type: '.$this->profile_details['shipping_service_type'] );
		// $isFlat = $profile_details['shipping_service_type'] != 'calc' ? true : false;
		// $isCalc = $profile_details['shipping_service_type'] == 'calc' ? true : false;

		// if this is a single split variation, use variation post_id instead of parent post_id for weight and dimensions
		$actual_post_id = $isVariation ? $this->listing->getProductId() : $product_id;

		// handle flat and calc shipping (new version)
		$service_type = $this->profile_details['shipping_service_type'];
		if ( $service_type == '' )     $service_type = 'Flat';
		if ( $service_type == 'flat' ) $service_type = 'Flat';
		if ( $service_type == 'calc' ) $service_type = 'Calculated';
		$isFlatLoc = ( in_array( $service_type, array('Flat','FreightFlat','FlatDomesticCalculatedInternational') ) ) ? true : false;
		$isFlatInt = ( in_array( $service_type, array('Flat','FreightFlat','CalculatedDomesticFlatInternational') ) ) ? true : false;
		$hasWeight = ( in_array( $service_type, array('Calculated','FreightFlat','FlatDomesticCalculatedInternational','CalculatedDomesticFlatInternational') ) ) ? true : false;
		$isCalcLoc = ! $isFlatLoc;
		$isCalcInt = ! $isFlatInt;

		$shippingDetails = new ShippingDetailsType();
		$shippingDetails->setShippingType( $service_type );
		WPLE()->logger->info('shippingDetails->ShippingType: '.$shippingDetails->getShippingType() );

		// local shipping options
		$localShippingOptions = (array)$this->profile_details['loc_shipping_options'];
		WPLE()->logger->debug('localShippingOptions: '.print_r($localShippingOptions,1));

        $pr = 1;
        $localShippingServices = array();
        $lastShippingCategory = '';

		// Add a ShippingService value for Freight service #58749
		if ( $service_type == 'FreightFlat' && apply_filters( 'wple_add_freight_shipping_service_value', false ) ) {
            $shipping_service = new ShippingServiceOptionsType();
            $shipping_service->setShippingService( 'Freight' );

            $localShippingServices[] = $shipping_service;
        }

		foreach ( array_filter( $localShippingOptions ) as $opt) {

			$price = $this->getDynamicShipping( $opt['price'], $product_id );
			$add_price = $this->getDynamicShipping( $opt['add_price'], $product_id );
			if ( $price == '' ) $price = 0;
			if ( $opt['service_name'] == '' ) continue;

			// Freight service must submit an empty ShippingServiceOptions container #56994
            if ( $service_type == 'FreightFlat' ) continue;

            $ShippingServiceOptions = new ShippingServiceOptionsType();
			$ShippingServiceOptions->setShippingService( $opt['service_name'] );
			$ShippingServiceOptions->setShippingServicePriority($pr);

			// set shipping costs for flat services
			if ( $isFlatLoc ) {
				$ShippingServiceOptions->setShippingServiceCost( $price );
				// FreeShipping is only allowed for the first shipping service
				if ( ( $price == 0 ) && ( $pr == 1 ) ) $ShippingServiceOptions->setFreeShipping( true );

				// price for additonal items
				if ( trim( $add_price ) == '' ) {
					$ShippingServiceOptions->setShippingServiceAdditionalCost( $price );
				} else {
					$ShippingServiceOptions->setShippingServiceAdditionalCost( $add_price );
				}
			} else {
				// enable FreeShipping option for calculated shipping services if specified in profile (or product meta)
				$free_shipping_enabled = isset( $this->profile_details['shipping_loc_enable_free_shipping'] ) ? $this->profile_details['shipping_loc_enable_free_shipping'] : false;
				// $free_shipping_enabled = $free_shipping_enabled || get_post_meta( $post_id, '_ebay_shipping_loc_enable_free_shipping', true );
				if ( ( $free_shipping_enabled ) && ( $pr == 1 ) ) $ShippingServiceOptions->setFreeShipping( true );
			}

			$localShippingServices[] = $ShippingServiceOptions;
			$pr++;

			$EbayShippingModel = new EbayShippingModel();
			$lastShippingCategory = $EbayShippingModel->getShippingCategoryByServiceName( $opt['service_name'] );
			WPLE()->logger->debug('ShippingCategory: '.print_r($lastShippingCategory,1));
		}
		// apply filter and set shipping services
		$localShippingServices = apply_filters( 'wple_local_shipping_services', $localShippingServices, $product_id, $actual_post_id, $this->listing );
		$shippingDetails->setShippingServiceOptions( $localShippingServices, null );


		// $intlShipping = array(
		// 	'UK_RoyalMailAirmailInternational' => array (
		// 		'Europe' => 1,
		// 		'Worldwide' => 1.50
		// 	),
		// 	'UK_RoyalMailInternationalSignedFor' => array (
		// 		'Europe' => 5,
		// 	)
		// );
		$intlShipping = $this->profile_details['int_shipping_options'];
		if ( empty( $intlShipping ) ) $intlShipping = array();
		WPLE()->logger->debug('intlShipping: '.print_r($intlShipping,1));

		$pr = 1;
		$shippingInternational = array();
		foreach ($intlShipping as $opt) {
		    if ( !is_array( $opt ) || empty( $opt ) ) continue;

		    // foreach ($opt as $loc=>$price) {
				$price = $this->getDynamicShipping( $opt['price'], $product_id );
				$add_price = $this->getDynamicShipping( $opt['add_price'], $product_id );
				// if ( ( $price == '' ) || ( $opt['service_name'] == '' ) ) continue;
				if ( empty( $price ) ) $price = 0;
				if ( empty( $opt['location'] ) ) continue;
				if ( empty( $opt['service_name'] ) ) continue;

				$InternationalShippingServiceOptions = new InternationalShippingServiceOptionsType();
				$InternationalShippingServiceOptions->setShippingService( $opt['service_name'] );
				$InternationalShippingServiceOptions->setShippingServicePriority($pr);
				// $InternationalShippingServiceOptions->setShipToLocation( $opt['location'] );
				if ( is_array( $opt['location'] ) ) {
					foreach ( $opt['location'] as $location ) {
						if ( '' === trim( (string) $location ) ) continue;   // #77911
						$InternationalShippingServiceOptions->addShipToLocation( $location );
					}
				} else {
					$InternationalShippingServiceOptions->setShipToLocation( $opt['location'] );
				}

				// #77911: the unconditional setShipToLocation() that stood here overwrote the
				// array branch above with the raw list (including any empty element).
				// It was a verbatim repeat of the else-branch, so dropping it is a no-op for scalars.

				// set shipping costs for flat services
				if ( $isFlatInt ) {
					$InternationalShippingServiceOptions->setShippingServiceCost( $price );
					if ( trim( $add_price ) == '' ) {
						$InternationalShippingServiceOptions->setShippingServiceAdditionalCost( $price );
					} else {
						$InternationalShippingServiceOptions->setShippingServiceAdditionalCost( $add_price );
					}
				}
				$shippingInternational[] = $InternationalShippingServiceOptions;
				$pr++;
			// }
		}

		// filter international shipping services
		$shippingInternational = apply_filters( 'wple_international_shipping_services', $shippingInternational, $product_id, $actual_post_id, $this->listing );

		// only set international shipping if $intlShipping array contains one or more valid items
		if ( isset( $intlShipping[0]['service_name'] ) && ( $intlShipping[0]['service_name'] != '' ) )
			$shippingDetails->setInternationalShippingServiceOption( $shippingInternational, null );


		// set CalculatedShippingRate
		if ( $isCalcLoc || $isCalcInt ) {
			$calculatedShippingRate = new CalculatedShippingRateType();

			// deprecated
			//$calculatedShippingRate->setOriginatingPostalCode( $profile_details['postcode'] );

            if ( $isCalcLoc ) {
                $calculatedShippingRate->setPackagingHandlingCosts( self::dbSafeFloatval( @$this->profile_details['PackagingHandlingCosts'] ) );
            }
            if ( $isCalcInt ) {
                // $calculatedShippingRate->setPackagingHandlingCosts( self::dbSafeFloatval( @$profile_details['PackagingHandlingCosts'] ) );
                $calculatedShippingRate->setInternationalPackagingHandlingCosts( self::dbSafeFloatval( @$this->profile_details['InternationalPackagingHandlingCosts'] ) );
            }

            /**
             * Commented out because in the latest EbatNS, shipping packages are to be defined in ShipPackageDetailsType

			// set ShippingPackage if calculated shipping is used
			//if ( $isCalcInt ) $calculatedShippingRate->setShippingPackage( $profile_details['shipping_package'] );
			//if ( $isCalcLoc ) $calculatedShippingRate->setShippingPackage( $profile_details['shipping_package'] );



			list( $weight_major, $weight_minor ) = ProductWrapper::getEbayWeight( $actual_post_id );
			$calculatedShippingRate->setWeightMajor( self::dbSafeFloatval( $weight_major) );
			$calculatedShippingRate->setWeightMinor( self::dbSafeFloatval( $weight_minor) );

			$dimensions = ProductWrapper::getDimensions( $actual_post_id );
			if ( trim( @$dimensions['width']  ) != '' ) $calculatedShippingRate->setPackageWidth( $dimensions['width'] );
			if ( trim( @$dimensions['length'] ) != '' ) $calculatedShippingRate->setPackageLength( $dimensions['length'] );
			if ( trim( @$dimensions['height'] ) != '' ) $calculatedShippingRate->setPackageDepth( $dimensions['height'] );
             */

            $calculatedShippingRate = apply_filters_deprecated( 'wplister_item_shipping_rate', array($calculatedShippingRate, $actual_post_id, [], $this->item, $this->profile_details), '2.8.4', 'wple_item_shipping_rate' );
            $calculatedShippingRate = apply_filters( 'wple_item_shipping_rate', $calculatedShippingRate, $actual_post_id, [], $this->item, $this->profile_details );

			$shippingDetails->setCalculatedShippingRate( $calculatedShippingRate );
		}

		// handle option to always send weight and dimensions
		if ( get_option( 'wplister_send_weight_and_size', 'default' ) == 'always' ) {
			$hasWeight = ProductWrapper::getWeight( $actual_post_id );
		}

		// set ShippingPackageDetails
		if ( $hasWeight ) {
			$shippingPackageDetails = new ShipPackageDetailsType();

			// set ShippingPackage if calculated shipping is used
			if ( $isCalcInt ) $shippingPackageDetails->setShippingPackage( $this->profile_details['shipping_package'] );
			if ( $isCalcLoc ) $shippingPackageDetails->setShippingPackage( $this->profile_details['shipping_package'] );
			if ( $isFlatInt && !empty( $this->profile_details['shipping_package'] ) ) $shippingPackageDetails->setShippingPackage( $this->profile_details['shipping_package'] );
			if ( $isFlatLoc && !empty( $this->profile_details['shipping_package'] ) ) $shippingPackageDetails->setShippingPackage( $this->profile_details['shipping_package'] );

			list( $weight_major, $weight_minor ) = ProductWrapper::getEbayWeight( $actual_post_id );
			$shippingPackageDetails->setWeightMajor( self::dbSafeFloatval( $weight_major) );
			$shippingPackageDetails->setWeightMinor( self::dbSafeFloatval( $weight_minor) );

			// getDimensions() substitutes 0 for an empty Woo dimension (#26102), so an
			// unset dimension no longer arrives here as an empty string. Sending 0 makes
			// eBay compute a girth of 0 and warn 21920338 on every listing and revision,
			// which is why clearing the dimensions never helped the seller. #77095
			$dimensions = ProductWrapper::getDimensions( $actual_post_id );
			if ( (float) @$dimensions['width']  > 0 ) $shippingPackageDetails->setPackageWidth( $dimensions['width'] );
			if ( (float) @$dimensions['length'] > 0 ) $shippingPackageDetails->setPackageLength( $dimensions['length'] );
			if ( (float) @$dimensions['height'] > 0 ) $shippingPackageDetails->setPackageDepth( $dimensions['height'] );

			// debug
			// $weight = ProductWrapper::getWeight( $actual_post_id ) ;
			// WPLE()->logger->info('weight: '.print_r($weight,1));
			// WPLE()->logger->info('dimensions: '.print_r($dimensions,1));

			$this->item->setShippingPackageDetails( $shippingPackageDetails );
		}


		// set local shipping discount profile
		if ( $isFlatLoc ) {
			$local_profile_id = $this->profile_details['shipping_loc_flat_profile'] ?? false;
			if ( $custom_profile_id = get_post_meta( $product_id, '_ebay_shipping_loc_flat_profile', true ) ) $local_profile_id = $custom_profile_id;
		} else {
			$local_profile_id = $this->profile_details['shipping_loc_calc_profile'] ?? false;
			if ( $custom_profile_id = get_post_meta( $product_id, '_ebay_shipping_loc_calc_profile', true ) ) $local_profile_id = $custom_profile_id;
		}
		if ( $local_profile_id ) {
			$shippingDetails->setShippingDiscountProfileID( $local_profile_id );
		}

		// set international shipping discount profile
		if ( $isFlatLoc ) {
			$int_profile_id = $this->profile_details['shipping_int_flat_profile'] ?? false;
			if ( $custom_profile_id = get_post_meta( $product_id, '_ebay_shipping_int_flat_profile', true ) ) $int_profile_id = $custom_profile_id;
		} else {
			$int_profile_id = $this->profile_details['shipping_int_calc_profile'] ?? false;
			if ( $custom_profile_id = get_post_meta( $product_id, '_ebay_shipping_int_calc_profile', true ) ) $int_profile_id = $custom_profile_id;
		}
		if ( $int_profile_id ) {
			$shippingDetails->setInternationalShippingDiscountProfileID( $int_profile_id );
		}

		// PromotionalShippingDiscount
		$PromotionalShippingDiscount = $this->profile_details['PromotionalShippingDiscount'] ?? false;
		if ( $PromotionalShippingDiscount == '1' )
			$shippingDetails->setPromotionalShippingDiscount( true );

		// InternationalPromotionalShippingDiscount
		$InternationalPromotionalShippingDiscount = $this->profile_details['InternationalPromotionalShippingDiscount'] ?? false;
		if ( $InternationalPromotionalShippingDiscount == '1' )
			$shippingDetails->setInternationalPromotionalShippingDiscount( true );


		// ShipToLocations
		if ( is_array( $ShipToLocations = maybe_unserialize( $this->profile_details['ShipToLocations'] ?? false ) ) ) {
			foreach ( $ShipToLocations as $location ) {
				if ( '' === trim( (string) $location ) ) continue;   // #77911
				$this->item->addShipToLocations( $location );
			}
		}

		// ExcludeShipToLocations
		if ( is_array( $ExcludeShipToLocations = maybe_unserialize( $this->profile_details['ExcludeShipToLocations'] ?? false ) ) ) {
			foreach ( $ExcludeShipToLocations as $location ) {
				if ( '' === trim( (string) $location ) ) continue;   // #77911
				$shippingDetails->addExcludeShipToLocation( $location );
			}
		}

		// global shipping
		if ( @$this->profile_details['global_shipping'] == 1 ) {
			$shippingDetails->setGlobalShipping( true ); // available since api version 781
		}
		if ( get_post_meta( $product_id, '_ebay_global_shipping', true ) == 'yes' ) {
			$shippingDetails->setGlobalShipping( true );
		}

		// store pickup
		if ( @$this->profile_details['store_pickup'] == 1 ) {
			$this->item->PickupInStoreDetails = new PickupInStoreDetailsType();
			$this->item->PickupInStoreDetails->setEligibleForPickupInStore( true );
		}

		// Payment Instructions
		if ( trim( @$this->profile_details['payment_instructions'] ) != '' ) {
			$shippingDetails->setPaymentInstructions( nl2br( $this->profile_details['payment_instructions'] ) );
		}
		if ( trim( get_post_meta( $product_id, '_ebay_payment_instructions', true ) ) != '' ) {
			$shippingDetails->setPaymentInstructions( nl2br( get_post_meta( $product_id, '_ebay_payment_instructions', true ) ) );
		}

		// COD cost
		if ( isset( $this->profile_details['cod_cost'] ) && trim( $this->profile_details['cod_cost'] ) ) {
			$shippingDetails->setCODCost( str_replace( ',', '.', $this->profile_details['cod_cost'] ) );
		}

		// check if we have local pickup only
		if ( ( count($localShippingOptions) == 1 ) && ( $lastShippingCategory == 'PICKUP' ) ) {

			$this->item->setShipToLocations( 'None' );
			$this->item->setDispatchTimeMax( null );
			WPLE()->logger->info('PICKUP ONLY mode');

			// don't set ShippingDetails for pickup-only in UK!
			if ( $this->item->getSite() != 'UK' ) {
				$this->item->setShippingDetails($shippingDetails);
			}

		} else {
			$this->item->setShippingDetails($shippingDetails);
		}

		// force AutoPay off for Freight shipping
		if ( $service_type == 'FreightFlat' ) {
			$this->item->setAutoPay( 0 );
		}

	} /* end of buildShipping() */

	public function buildItemSpecifics() {
        $tm = new TemplatesModel();
		$profile_data = $this->listing->getProfileDetails();

        /**
         * Convert certain item specific names to pass eBay validation #59486
         */
        $name_translations = apply_filters( 'wple_item_specific_name_translations', [
            'Merk'  => 'Brand'
        ], $this->listing_id, $this->item, $this->listing, $this->product_id );

    	// new ItemSpecifics
    	$ItemSpecifics = new NameValueListArrayType();

		// get listing data
		// $listing = ListingsModel::getItem( $id );

        $convert_attributes_mode = get_option( 'wplister_convert_attributes_mode', 'all' );

		// get product attributes
		$processed_attributes = array();
        $attributes = ProductWrapper::getAttributes( $this->product_id );
		WPLE()->logger->info('product attributes: '. ( sizeof($attributes)>0 ? print_r($attributes,1) : '-- empty --' ) );

        // Account locale for i18n
        $locale = WPLE_eBayAccount::getAccountLocale( $this->account_id );

		// apply item specifics from profile
		$specifics = $profile_data['item_specifics'];

		// merge item specifics from product
		$product_specifics = get_post_meta( $this->product_id, '_ebay_item_specifics', true );
		if ( ! empty($product_specifics) ) {
			$specifics = array_merge( (array)$product_specifics, (array)$specifics );
		}

		// WPLE()->logger->info('item_specifics: '.print_r($specifics,1));
		// WPLE()->logger->debug('get variationAttributes: '.print_r($this->variationAttributes,1));
		// WPLE()->logger->debug('get variationSplitAttributes: '.print_r($this->variationSplitAttributes,1));
        $added_specs = array();
        foreach ((array)$specifics as $spec) {
            if ( !is_array( $spec ) || !isset( $spec['name'] ) ) {
                WPLE()->logger->info( 'Skipping invalid specific: '. print_r( $spec, 1 ) );
                continue;
            }

            // run translations for the attribute name
            if ( array_key_exists( $spec['name'], $name_translations ) ) {
                $spec['name'] = $name_translations[ $spec['name'] ];
            }
            
            if ( in_array( $spec['name'], $added_specs ) ) {
                WPLE()->logger->info( 'Skipping duplicate specific: '. $spec['name'] );
                continue;
            }

        	if ( $spec['value'] != '' ) {

        		// fixed value
        		$value = stripslashes( $spec['value'] );
        		$value = html_entity_decode( $value, ENT_QUOTES );

        		// Pull from postmeta #38685
                if ( preg_match_all("/\\[meta_(.*)\\]/uUsm", $value, $matches ) ) {
                    foreach ( $matches[1] as $meta_name ) {

                        $meta_value = get_post_meta( $this->product_id, $meta_name, true );
                        // $meta_value = wpautop( $meta_value ); // might do more harm than good

                        // Allow 3rd-party code to disable the nl2br in the postmeta value
                        $nl2br_value = apply_filters_deprecated( 'wplister_meta_nl2br_value', array(true), '2.8.4', 'wple_meta_nl2br_value' );
                        $nl2br_value = apply_filters( 'wple_meta_nl2br_value', $nl2br_value );

                        if ( $nl2br_value ) {
                            $meta_value = nl2br( $meta_value ); // nl2br() is required for WYSIWYG fields by Advanced Custom Field plugin (and probably others)
                        }

                        $meta_value = apply_filters_deprecated( 'wplister_meta_shortcode_value', array($meta_value, $meta_name, $this->product_id), '2.8.4', 'wple_meta_shortcode_value' );
                        $meta_value = apply_filters( 'wple_meta_shortcode_value', $meta_value, $meta_name, $this->product_id );
                        $meta_value = html_entity_decode( $meta_value ); // Decode HTML entities that have been encoded by update_post_meta #25722
                        $processed_html = str_replace( '[meta_'.$meta_name.']', $meta_value,  $value );

                        $value = $processed_html;

                    }
                }

                // process template shortcodes in item specifics custom values
				$value = $tm->processAllTextShortcodes( $this->product_id, $value );

                /**
                 * Move this check further down to allow for the $value to be processed first #59704
                 */
				// skip values longer than 65 characters
        		//if ( $this->mb_strlen( $value ) > 65 ) continue;

                // qTranslate support
                $spec['name']   = WPLE_TranslationHelper::translateText( $spec['name'], $this->account_id );
                $value          = WPLE_TranslationHelper::translateText( $value, $this->account_id );

                // support for multi value attributes
                // $value = 'blue|red|green';
                // Preserve comma in numeric values (e.g., "0,75" for German sites)
                if ( apply_filters( 'wple_attribute_comma_separated_values', true ) && !$this->isNumericValue( $value ) ) {
                    $value = str_replace( ',', '|', $value );
                }

                $values = explode('|', $value);

	            $NameValueList = new NameValueListType();
		    	$NameValueList->setName ( $spec['name']  );

		    	foreach ( $values as $value ) {
                    // skip values longer than 65 characters
                    if ( $this->mb_strlen( $value ) > 65 ) {
                        WPLE()->logger->info( 'Skipping value due to its length' );
                        WPLE()->logger->debug( $value );
                        continue;
                    }

                    $NameValueList->addValue( $value );
                }

	        	if ( ! in_array( $spec['name'], $this->variationAttributes ) ) {
		        	$ItemSpecifics->addNameValueList( $NameValueList );
		        	$processed_attributes[] = $spec['name'];
					WPLE()->logger->info("specs: added custom value: {$spec['name']} - $value");
	        	}

                $added_specs[] = $spec['name'];

        	} elseif ( $spec['attribute'] != '' ) {

        		// pull value from product attribute
        		$value = $attributes[ $spec['attribute'] ] ?? '';
        		$value = html_entity_decode( $value, ENT_QUOTES );

        		// process custom attributes
        		$custom_attributes = apply_filters_deprecated( 'wplister_custom_attributes', array(array()), '2.8.4', 'wple_custom_attributes' );
        		$custom_attributes = apply_filters( 'wple_custom_attributes', $custom_attributes );
        		foreach ( $custom_attributes as $attrib ) {
        			if ( $spec['attribute'] == $attrib['id'] ) {

        				// pull value from attribute
        				if ( isset( $attrib['meta_key'] ) ) {
	        				$value = get_post_meta( $this->product_id, $attrib['meta_key'], true );

	        				// for split variations, check for value on variation level
	        				if ( $this->product_id != $this->listing->getProductId() ) {
	        					$variation_value = get_post_meta( $this->listing->getProductId(), $attrib['meta_key'], true );
								if ( $variation_value ) $value = $variation_value;
								// WPLE()->logger->info("specs: variation_value for: {$spec['name']} - " . $variation_value );
	        				}
        				}

        				// set fixed value (since 2.0.9.5)
        				if ( isset( $attrib['value'] ) ) {
	        				$value = $attrib['value'];
        				}

        				// use callback (since 2.0.9.6)
        				if ( isset( $attrib['callback'] ) && is_callable( $attrib['callback'] ) ) {
	        				$value = call_user_func( $attrib['callback'], $this->product_id, $this->listing_id );
        				}

        			}
        		}
        		// if ( '_sku' == $spec['attribute'] ) $value = ProductWrapper::getSKU( $post_id );

        		// handle variation attributes for a single split variation
        		// instead of listing all values, use the correct attribute value from variationSplitAttributes
        		if ( array_key_exists( $spec['attribute'], $this->variationSplitAttributes ) ) {
        			$value = $this->variationSplitAttributes[ $spec['attribute'] ];
        		}

        		// skip empty values
        		if ( ! $value ) {
					WPLE()->logger->info("specs: skipped empty product attribute: {$spec['name']} - " . $value );
        			continue;
        		}

                // qTranslate support
                $spec['name']   = WPLE_TranslationHelper::translateText( $spec['name'], $this->account_id );
                $value          = WPLE_TranslationHelper::translateText( $value, $this->account_id );

		        $value = $this->processSizeMapReplacements( $spec['attribute'], $value, $this->profile_details );

	            $NameValueList = new NameValueListType();
		    	$NameValueList->setName ( $spec['name'] );
	    		// $NameValueList->setValue( $value );

	    		// support for multi value attributes
	    		// $value = 'blue|red|green';
                // Preserve comma in numeric values (e.g., "0,75" for German sites)
                if ( apply_filters( 'wple_attribute_comma_separated_values', true ) && !$this->isNumericValue( $value ) ) {
                    $value = str_replace( ',', '|', $value );
                }

	    		$values = explode('|', $value);
	    		foreach ($values as $value) {
	        		if ( $this->mb_strlen( $value ) > 65 ) continue;
		    		$NameValueList->addValue( $value );

                    if ( $convert_attributes_mode == 'single' ) break; // only use first value in 'single' mode
	    		}

	        	if ( ! in_array( $spec['name'], $this->variationAttributes ) ) {
		        	$ItemSpecifics->addNameValueList( $NameValueList );
		        	$processed_attributes[] = $spec['attribute'];
                    $processed_attributes[] = $spec['name']; // Need to store the name as well to make sure the unit info meta doesn't get re-added/duplicated #47608
					WPLE()->logger->info("specs: added product attribute: {$spec['name']} - " . join(', ',$values) );
	        	}

	        	$added_specs[] = $spec['name'];
        	}
        } // foreach $specifics

        // skip if item has no attributes
        // if ( count($attributes) == 0 ) return $item;

        // get excluded attributes and merge with processed attributes
        $excluded_attributes  = $this->getExcludedAttributes();
        $excluded_profile_attributes = $this->getProfileExcludedAttributes( $this->listing );
		$processed_attributes = apply_filters_deprecated( 'wplister_item_specifics_processed_attributes', array(array_merge( $processed_attributes, $excluded_attributes, $excluded_profile_attributes ), $this->item, $this->listing), '2.8.4', 'wple_item_specifics_processed_attributes' );
		$processed_attributes = apply_filters( 'wple_item_specifics_processed_attributes', $processed_attributes, $this->item, $this->listing );

    	// add ItemSpecifics from product attributes - if enabled
        foreach ($attributes as $name => $value) {

    		$value = html_entity_decode( $value, ENT_QUOTES );
    		if ( $this->mb_strlen( $value ) > 65 ) continue;
			if ( $convert_attributes_mode == 'none' ) continue;

            // run translations for the attribute name
            if ( array_key_exists( $name, $name_translations ) ) {
                $name = $name_translations[ $name ];
            }

    		// handle variation attributes for a single split variation
    		// instead of listing all values, use the correct attribute value from variationSplitAttributes
    		if ( array_key_exists( $name, $this->variationSplitAttributes ) ) {
    			$value = $this->variationSplitAttributes[ $name ];
    		}

            // qTranslate support
            $name = WPLE_TranslationHelper::translateText( $name, $this->account_id );

	        $name = apply_filters( 'wple_item_specifics_attribute_name', $name, $this );

            $NameValueList = new NameValueListType();
	    	$NameValueList->setName ( $name  );

    		// support for multi value attributes
    		// $value = 'blue|red|green';
            // Preserve comma in numeric values (e.g., "0,75" for German sites)
            if ( apply_filters( 'wple_attribute_comma_separated_values', true ) && !$this->isNumericValue( $value ) ) {
                $value = str_replace( ',', '|', $value );
            }

    		$values = explode('|', $value);
    		foreach ($values as $value) {
                $value = WPLE_TranslationHelper::translateText( $value, $this->account_id );

                $value = $this->processSizeMapReplacements( $name, $value, $this->profile_details );

	    		$NameValueList->addValue( $value );
	    		if ( $convert_attributes_mode == 'single' ) break; // only use first value in 'single' mode
    		}

        	// only add attribute to ItemSpecifics if not already present in variations or processed attributes
        	if ( ( ! in_array( $name, $this->variationAttributes ) ) && ( ! in_array( $name, $processed_attributes ) ) ) {
	        	$ItemSpecifics->addNameValueList( $NameValueList );
	        	$processed_attributes[] = $name;
				WPLE()->logger->info("attrib: added product attribute: {$name} - " . join(', ',$values) );
        	}
        }

        // include the MPN, if set
        if ( !$this->listing->getVariations() && !in_array( 'MPN', $added_specs ) && ( $product_mpn = get_post_meta( $this->product_id, '_ebay_mpn', true ) ) ) {
            $product_mpn = $tm->processAllTextShortcodes( $this->product_id, $product_mpn );
            $NameValueList = new NameValueListType();
            $NameValueList->setName ( 'MPN' );
            $NameValueList->setValue( $product_mpn );
            $ItemSpecifics->addNameValueList( $NameValueList );
        }

        $unit_quantity  = false;
        $unit_type      = false;

        // Add UnitInfo from WC Germanized #32412
        // reference https://developer.ebay.com/devzone/shopping/docs/callref/types/UnitInfoType.html
        // reference https://ebaydts.com/eBayKBDetails?KBid=2202
        if ( class_exists( 'WooCommerce_Germanized' ) ) {
            $unit_quantity = get_post_meta( $this->product_id, '_unit_product', true );
            $unit_type = get_post_meta( $this->product_id, '_unit', true );
        }

        // And add support for the German Market plugin as well #34774
        if ( $this->is_plugin_active( 'woocommerce-german-market/WooCommerce-German-Market.php' ) ) {
            $unit_quantity = get_post_meta( $this->product_id, '_unit_regular_price_per_unit_mult', true );
            $unit_type = get_post_meta( $this->product_id, '_unit_regular_price_per_unit', true );
        }

        // Added filters for #43788
        $unit_type      = apply_filters( 'wple_item_unit_type', $unit_type, $this->listing_id, $this->item, $this->listing, $this->product_id );
        $unit_quantity  = apply_filters( 'wple_item_unit_quantity', $unit_quantity, $this->listing_id, $this->item, $this->listing, $this->product_id );

        if( $unit_quantity && $unit_type ) {
            // only applies for quantities > 1

            // Only record Maßeinheit if it hasn't been processed yet #38611
            if ( !in_array( 'Maßeinheit', $processed_attributes ) ) {
                $NameValueList1 = new NameValueListType();
                $NameValueList1->setName( 'Maßeinheit' );
                $NameValueList1->setValue($unit_type);
                $ItemSpecifics->addNameValueList( $NameValueList1 );
                WPLE()->logger->info("attrib: added product attribute: Maßeinheit - " . $unit_type );
            }

            if ( !in_array( 'Anzahl der Einheiten', $processed_attributes ) ) {
                $NameValueList2 = new NameValueListType();
                $NameValueList2->setName( 'Anzahl der Einheiten' );
                $NameValueList2->setValue($unit_quantity);
                $ItemSpecifics->addNameValueList( $NameValueList2 );
                WPLE()->logger->info("attrib: added product attribute: Anzahl der Einheiten - " . $unit_quantity );
            }
        }

        if ( $ItemSpecifics->getNameValueList() && @count( $ItemSpecifics->getNameValueList() ) > 0 ) {
    		$this->item->setItemSpecifics( $ItemSpecifics );
			WPLE()->logger->info( @count($ItemSpecifics->getNameValueList() ) . " item specifics were added.");
        }

	} /* end of buildItemSpecifics() */

	/**
	 * Check if a value is numeric, allowing both comma and dot as decimal separators.
	 * Used to preserve locale-specific decimal formatting in ItemSpecifics.
	 *
	 * @param string $value The value to check
	 * @return bool True if the value is numeric (e.g., "75", "0.75", "0,75"), false otherwise
	 */
	private function isNumericValue( $value ) {
		// Match: digits, optional comma/dot, optional digits
		// Examples: "75", "0.75", "0,75", "100"
		return preg_match('/^\d+[,.]?\d*$/', trim($value)) === 1;
	}

	/**
	 * @return EnergyEfficiencyType
	 */
	private function getEnergyEfficiencyProperties() {
		// Energy Efficiency Label
		$ee = new EnergyEfficiencyType();

		$product_image_id       = $this->listing->getGpsrEnergyEfficiencyImageId();
		$product_image_url_eps  = $this->listing->getGpsrEnergyEfficiencyImageEps();

		//$product_image_id       = $this->listing->getProductProperty( '_ebay_gpsr_energy_efficiency_image' );
		$product_image_url      = $this->listing->getProductProperty( '_ebay_gpsr_energy_efficiency_image_url' );
		//$product_image_url_eps  = $this->listing->getProductProperty( '_ebay_gpsr_energy_efficiency_image_eps' );

		if ( ! $product_image_url_eps ) {
			// if there's no EPS URL, upload this to EPS if an ID or URL is provided
			if ( $product_image_id ) {
				// Upload to EPS
				$product_image_url = wp_get_attachment_url( $product_image_id );
			}

			if ( $product_image_url ) {
				$result = WPLE()->EC->uploadToEPS( $product_image_url, $this->session );

				if ( is_wp_error( $result ) ) {
					// let the user know which image failed to upload if there was an error
					// persistent: buildItem() runs in the AJAX task, where a flash message is
					// invisible - same measurement as in ListingsModel::uploadPictureToEPS()
					wple_show_message( wp_kses_post( $result->get_error_message() ), 'error', array( 'persistent' => true ) );
				} else {
					// assign URL to $product_image_url_eps
					$product_image_url_eps = $result->SiteHostedPictureDetails->FullURL;
					update_post_meta( $this->product_id, '_ebay_gpsr_energy_efficiency_image_eps', $product_image_url_eps );
				}
			}
		}

		if ( $product_image_url_eps ) {
			$ee->setImageURL( $product_image_url_eps );
		}

		$product_sheet_image_id     = $this->listing->getGpsrEnergyEfficiencySheetImageId();
		$product_sheet_image_url    = $this->listing->getProductProperty( '_ebay_gpsr_energy_efficiency_sheet_image_url' );
		$product_sheet_image_eps    = $this->listing->getGpsrEnergyEfficiencySheetImageEps();

		if ( empty( $product_sheet_image_eps ) ) {
			// If there's an ID but no EPS URL, we need to upload to EPS to get one
			if ( $product_sheet_image_id  ) {
				$product_sheet_image_url = wp_get_attachment_url( $product_sheet_image_id );
			}

			if ( $product_sheet_image_url ) {
				$result = WPLE()->EC->uploadToEPS( $product_sheet_image_url, $this->session );

				if ( is_wp_error( $result ) ) {
					// let the user know which image failed to upload if there was an error
					// persistent: see the energy efficiency label branch above - AJAX task path
					wple_show_message( wp_kses_post( $result->get_error_message() ), 'error', array( 'persistent' => true ) );
				} else {
					// assign URL to $product_image_url_eps
					$product_sheet_image_eps = $result->SiteHostedPictureDetails->FullURL;
					update_post_meta( $this->product_id, '_ebay_gpsr_energy_efficiency_sheet_image_eps', $product_sheet_image_eps );
				}
			}
		}

		if ( $product_sheet_image_eps ) {
			$ee->setProductInformationsheet( $product_sheet_image_eps );
		}

		$product_label_description  = $this->listing->getGpsrEnergyEfficiencyLabelDescription();

		if ( $product_label_description ) {
			$ee->setImageDescription( $product_label_description );
		}

		return $ee;
	}

	/**
	 * @return HazmatType|bool
	 */
	private function getHazmatProperties() {
		$hazmat = new HazmatType();

		$component  = $this->listing->getGpsrHazmatComponent();
		$pictograms = $this->listing->getGpsrHazmatPictograms();
		$signalword = $this->listing->getGpsrHazmatSignalWord();
		$statements = $this->listing->getGpsrHazmatStatements();

		$pictograms_type = new PictogramsType();
		$statements_type = new StatementsType();

		foreach ( $pictograms as $pictogram ) {
			$pictograms_type->addPictogram( $pictogram );
		}

		foreach ( $statements as $statement ) {
			$statements_type->addStatement( $statement );
		}

		if ( $component || $pictograms || $statements ) {
			$hazmat->setComponent( $component );

			if ( !empty($pictograms) ) {
				$hazmat->setPictograms( $pictograms_type );
			}

			if ( !empty($signalword) ) {
				$hazmat->setSignalWord( $signalword );
			}

			if ( !empty($statements) ) {
				$hazmat->setStatements( $statements_type );
			}


			return $hazmat;
		}

		return false;
	}

	/**
	 * @return ManufacturerType
	 */
	private function getManufacturer() {
		$manufacturer = new ManufacturerType();

		$street1 = $this->listing->getProductProperty( '_ebay_gpsr_manufacturer_street1' );
		$street2 = $this->listing->getProductProperty( '_ebay_gpsr_manufacturer_street2' );
		$city    = $this->listing->getProductProperty( '_ebay_gpsr_manufacturer_city' );
		$state   = $this->listing->getProductProperty( '_ebay_gpsr_manufacturer_state' );
		$country = $this->listing->getProductProperty( '_ebay_gpsr_manufacturer_country' );
		$postcode= $this->listing->getProductProperty( '_ebay_gpsr_manufacturer_postcode' );
		$company = $this->listing->getProductProperty( '_ebay_gpsr_manufacturer_company' );
		$phone   = $this->listing->getProductProperty( '_ebay_gpsr_manufacturer_phone' );
		$email   = $this->listing->getProductProperty( '_ebay_gpsr_manufacturer_email' );

		if ( !empty( $street1 ) && !empty( $city ) && !empty( $country ) ) {
			$manufacturer
				->setStreet1( $street1 )
				->setStreet2( $street2 )
				->setCityName( $city )
				->setStateOrProvince( $state )
				->setCountry( $country )
				->setPostalCode( $postcode )
				->setCompanyName( $company )
				->setPhone( $phone )
				->setEmail( $email );

			return $manufacturer;
		} else {
			$product_manufacturer = $this->listing->getProductProperty( '_ebay_gpsr_manufacturer' );

			if ( empty( $product_manufacturer ) ) {
				$product_manufacturer = $this->profile_details['gpsr_manufacturer'] ?? '';
			}

			if ( $product_manufacturer ) {
				$obj = new \WPLab\Ebay\Models\EbayManufacturer( $product_manufacturer );

				$manufacturer
					->setStreet1( $obj->getStreet1() )
					->setStreet2( $obj->getStreet2() )
					->setCityName( $obj->getCity() )
					->setStateOrProvince( $obj->getState() )
					->setPostalCode( $obj->getPostcode() )
					->setCountry( $obj->getCountry() )
					->setCompanyName( $obj->getCompany() )
					->setPhone( $obj->getPhone() )
					->setEmail( $obj->getEmail() );

				return $manufacturer;
			}
		}
	}

	/**
	 * @return ProductSafetyType|bool
	 */
	private function getProductSafetyProperties() {
		$safety = new ProductSafetyType();

		$component  = $this->listing->getGpsrProductSafetyComponent();
		$pictograms = $this->listing->getGpsrProductSafetyPictograms();
		$statements = $this->listing->getGpsrProductSafetyStatements();

		$pictograms_type = new PictogramsType();
		$statements_type = new StatementsType();

		foreach ( $pictograms as $pictogram ) {
			$pictograms_type->addPictogram( $pictogram );
		}

		foreach ( $statements as $statement ) {
			$statements_type->addStatement( $statement );
		}

		if ( $component || $pictograms || $statements ) {
			// Every setter that fires emits an element, even for '' - EbatNs_Client serializes with
			// preserveNull = true, so an assigned-but-empty container becomes <Element></Element>.
			// Only send what the seller actually filled in. #74542
			if ( !empty( $component ) ) {
				$safety->setComponent( $component );
			}

			if ( !empty( $pictograms ) ) {
				$safety->setPictograms( $pictograms_type );
			}

			if ( !empty( $statements ) ) {
				$safety->setStatements( $statements_type );
			}

			return $safety;
		}

		return false;
	}

	public function buildGpsr() {
		if ( !$this->listing->isGpsrEnabled() ) {
			return;
		}

		WPLE()->initEC( $this->account_id );

		$regulatory = new RegulatoryType();

		$energy_efficiency  = $this->getEnergyEfficiencyProperties();
		$hazmat             = $this->getHazmatProperties();
		$manufacturer       = $this->listing->getGpsrManufacturer();
		$product_safety     = $this->getProductSafetyProperties();
		$persons            = $this->listing->getGpsrResponsiblePersons();
		$repair_score       = $this->listing->getGpsrRepairScore();

		$regulatory->setRepairScore( floatval( $repair_score ) );
		$regulatory->setEnergyEfficiencyLabel( $energy_efficiency );
		$regulatory->setResponsiblePersons( $persons );

		if ( $manufacturer ) {
			$regulatory->setManufacturer( $manufacturer );
		}

		if ( $hazmat ) {
			$regulatory->setHazmat( $hazmat );
		}

		if ( $product_safety ) {
			$regulatory->setProductSafety( $product_safety );
		}

		$this->item->setRegulatory( $regulatory );
	}

    /**
     * The one place that turns a WooCommerce variation attribute into the name/value pair eBay is
     * sent: profile attribute mapping, translation, the wple_variation_attribute_* filters, size
     * map, URL-decode. Pictures must use exactly the value VariationSpecifics and
     * VariationSpecificsSet carry - a changed value ('10' vs 'US 10') that reaches only some of
     * them gives eBay 21916664 "Variation Specifics Mismatch" (#78313).
     *
     * @return array|null array( $name, $value ) or null if the attribute is excluded by the profile
     */
    public function resolveVariationAttribute( $name, $value, $var, $excluded_attributes, $specifics_map ) {
        if ( in_array( $name, $excluded_attributes ) ) return null;

        if ( !isset( $this->profile_details['enable_attribute_mapping'] ) || $this->profile_details['enable_attribute_mapping'] ) {
            foreach ( (array) $specifics_map as $spec ) {
                if ( $name == $spec['attribute'] ) {
                    $name = $spec['name'];
                }
            }
        }

        $name  = WPLE_TranslationHelper::translateText( $name, $this->account_id );
        $value = WPLE_TranslationHelper::translateText( $value, $this->account_id );

        $name  = apply_filters( 'wple_variation_attribute_name', $name, $var, $this );
        $value = apply_filters( 'wple_variation_attribute_value', $value, $name, $var, $this );
        $value = $this->processSizeMapReplacements( $name, $value, $this->profile_details );

        // Decode URL-encoded values (fixes issue with %c2%b2 encoding of ² character) #72430
        $value = rawurldecode( $value );

        return array( $name, $value );
    }

    private function processSizeMapReplacements( $attr_name, $attr_value, $profile_details ) {
        if ( empty( $profile_details['sizemap_field'] ) ) {
            return $attr_value;
        }

        if ( $attr_name != $profile_details['sizemap_field'] ) {
            return $attr_value;
        }

        foreach ( $profile_details['sizemap_wc'] as $idx => $wc_value ) {
            $ebay_value = $profile_details['sizemap_ebay'][ $idx ];

            if ( empty( $wc_value ) || empty( $ebay_value ) ) {
                continue;
            }

            if ( $attr_value == $wc_value ) {
                $attr_value = $ebay_value;
                break;
            }

        }

        return $attr_value;
    }

	/**
	 * Get the mapped categories for the given product.
	 *
	 * @param int $post_id
	 * @param int $account_id
	 *
	 * @see \WPLab\Ebay\Listings\Listing::getMappedCategories()
	 * @depecated
	 * @return array
	 */
    public function getMappedCategories( $post_id, $account_id = 0 ) {
		//_deprecated_function( 'ItemBuilderModel::getMappedCategories', '3.6', '\WPLab\Ebay\Listings\Listing::getMappedCategories' );
		return $this->listing->getMappedCategories( $post_id );
    }

	public function getExcludedAttributes() {
		$excluded_attributes = get_option('wplister_exclude_attributes');
		if ( ! $excluded_attributes ) return array();

		$attribute_names = explode( ',', $excluded_attributes );
		$attributes = array();
		foreach ($attribute_names as $name) {
			$attributes[] = trim($name);
		}

		return $attributes;
	} // getExcludedAttributes()

	/**
	 * @param Listing $listing
	 *
	 * @return array
	 */
    public function getProfileExcludedAttributes( $listing ) {
		$profile_data = $listing->getProfileDetails();
        $excluded_attributes = @$profile_data['exclude_attributes'];
        if ( ! $excluded_attributes ) return array();

        $attribute_names = explode( ',', $excluded_attributes );
        $attributes = array();
        foreach ($attribute_names as $name) {
            $attributes[] = trim($name);
        }

        return $attributes;
    }

	public function buildCompatibilityList() {
		if ( get_option( 'wplister_disable_compat_list' ) == 1 ) {
			return;
		}

		// get compatibility list and names from product
		$compatibility_list   = wple_get_compatibility_list( $this->product_id );
		$compatibility_names  = wple_get_compatibility_names( $this->product_id );
		if ( empty($compatibility_list) ) {
			return;
		}

    	// new ItemCompatibilityList
    	$ItemCompatibilityList = new ItemCompatibilityListType();
    	$ItemCompatibilityList->setReplaceAll( 1 );

        foreach ($compatibility_list as $comp) {

        	$ItemCompatibility = new ItemCompatibilityType();
        	$ItemCompatibility->setCompatibilityNotes( $comp->notes );

        	foreach ( $comp->applications as $app ) {

        		$value = html_entity_decode( $app->value, ENT_QUOTES );

	            $NameValueList = new NameValueListType();
		    	$NameValueList->setName ( $app->name  );
	    		$NameValueList->setValue( $value );

	        	$ItemCompatibility->addNameValueList( $NameValueList );
        	}

        	// add to list
        	$ItemCompatibilityList->addCompatibility( $ItemCompatibility );
        }

		$this->item->setItemCompatibilityList( $ItemCompatibilityList );
		//WPLE()->logger->info( count($ItemCompatibilityList) . " compatible applications were added.");
	} /* end of buildCompatibilityList() */

    public function buildVariations() {

        // build variations
        $this->item->setVariations( new VariationsType() );
		$parent_dimensions = $this->listing->getProduct()->get_dimensions( false );

        // get product variations
        // $listing = ListingsModel::getItem( $id );
        $variations = ProductWrapper::getVariations( $this->listing->getProductId(), false, $this->listing->getAccountId() );

        // Account locale for i18n
        $locale = WPLE_eBayAccount::getAccountLocale( $this->account_id );

        // get max_quantity from profile
        $max_quantity = ( isset( $this->profile_details['max_quantity'] ) && intval( $this->profile_details['max_quantity'] )  > 0 ) ? $this->profile_details['max_quantity'] : PHP_INT_MAX ;

        // get variation attributes / item specifics map according to profile
        $specifics_map = $this->profile_details['item_specifics'];
        $collectedMPNs = array();

        // check if primary category requires UPC or EAN
        $primary_category_id = $this->item->getPrimaryCategory()->getCategoryID();
        $UPCEnabled          = EbayCategoriesModel::getUPCEnabledForCategory( $primary_category_id, $this->site_id, $this->account_id );
        $EANEnabled          = EbayCategoriesModel::getEANEnabledForCategory( $primary_category_id, $this->site_id, $this->account_id );

        $profile_excluded_attributes = $this->getProfileExcludedAttributes( $this->listing );

        $on_ebay = $this->getVariationsOnEbay();

        // loop each combination
        foreach ($variations as $var) {
            $newvar = new VariationType();

            // handle price
	        $start_price = ListingsModel::applyProfilePrice( $var['price'], $this->profile_details['start_price'] );

            // handle StartPrice on product level
            if ( get_option( 'wplister_enable_custom_product_prices', 1 ) ) {
                // handle StartPrice on parent product level
	            $product_start_price = $this->listing->getProductProperty( '_ebay_start_price' );

                // handle StartPrice on variation level
                if ( $var_start_price = get_post_meta( $var['post_id'], '_ebay_start_price', true ) ) {
                    $product_start_price = self::dbSafeFloatval( wc_format_decimal( $var_start_price ) );
                }

                if ( $product_start_price ) {
                    if ( 0 == get_option( 'wplister_apply_profile_to_ebay_price', 0 ) ) {
                        // default behavior - always use the _ebay_start_price if present
                        $start_price = wc_format_decimal( $product_start_price );
                    } else {
                        // Apply the profile pricing rule on the _ebay_start_price
                        $start_price = ListingsModel::applyProfilePrice( wc_format_decimal( $product_start_price ), $this->profile_details['start_price'] );
                    }
                }
            }

	        $newvar->setStartPrice( $start_price );

            // handle variation quantity - if no quantity set in profile
            // if ( intval( $item->Quantity ) == 0 ) {
            if ( intval( $this->profile_details['quantity'] ) == 0 ) {
                $newvar->setQuantity( min( $max_quantity, intval( $var['stock'] ) ) );
            } else {
                $newvar->setQuantity( min( $max_quantity, $this->item->getQuantity() ) ); // should be removed in future versions
            }

            // regard WooCommerce's Out Of Stock Threshold option - if enabled
            if ( $out_of_stock_threshold = get_option( 'woocommerce_notify_no_stock_amount' ) ) {
                if ( 1 == get_option( 'wplister_enable_out_of_stock_threshold' ) ) {
                    $newvar->setQuantity( $newvar->getQuantity() - $out_of_stock_threshold );
                }
            }

            if ( $newvar->getQuantity() < 0 ) $newvar->setQuantity(0); // prevent error for negative qty

            $newvar->setQuantity( $this->getVariationQuantityWithoutNumber( $newvar->getQuantity(), $var, $on_ebay ) );

            // handle sku
            if ( $var['sku'] != '' ) {
                $newvar->setSKU( $var['sku'] );
            }

            // // add VariationSpecifics (v2)
            // $VariationSpecifics = new NameValueListArrayType();
            // foreach ($var['variation_attributes'] as $name => $value) {
            //     $NameValueList = new NameValueListType();
            //  $NameValueList->setName ( $name  );
            //  $NameValueList->setValue( $value );
            //  $VariationSpecifics->addNameValueList( $NameValueList );
            // }
            // $newvar->setVariationSpecifics( $VariationSpecifics );

            // add VariationSpecifics (v3 - regard profile mapping)
            $VariationSpecifics = new NameValueListArrayType();
            foreach ($var['variation_attributes'] as $name => $value) {


                if ( in_array( $name, $profile_excluded_attributes ) ) continue;

                if ( !isset( $this->profile_details['enable_attribute_mapping'] ) || $this->profile_details['enable_attribute_mapping'] ) {
                    // check for matching attribute name - replace woo attribute name with eBay attribute name
                    foreach ( $specifics_map as $spec ) {
                        if ( $name == $spec['attribute'] ) {
                            $name = $spec['name'];
                        }
                    }
                }

                $name  = WPLE_TranslationHelper::translateText( $name, $this->account_id );
                $value = WPLE_TranslationHelper::translateText( $value, $this->account_id );

				$name  = apply_filters( 'wple_variation_attribute_name', $name, $var, $this );
				$value = apply_filters( 'wple_variation_attribute_value', $value, $name, $var, $this );
                $value = $this->processSizeMapReplacements( $name, $value, $this->profile_details);

                // Decode URL-encoded values (fixes issue with %c2%b2 encoding of ² character) #72430
                $value = rawurldecode( $value );

                $NameValueList = new NameValueListType();
                $NameValueList->setName ( $name  );
                $NameValueList->setValue( $value );
                $VariationSpecifics->addNameValueList( $NameValueList );
            }

            $newvar->setVariationSpecifics( $VariationSpecifics );

            // optional Variation.DiscountPriceInfo.OriginalRetailPrice
            $post_id     = $var['post_id'];
            $start_price = $newvar->getStartPrice();
            if ( intval($this->profile_details['strikethrough_pricing']) != 0) {

                // mode 1 - use sale price
                if ( 1 == $this->profile_details['strikethrough_pricing'] ) {
                    $original_price = ProductWrapper::getOriginalPrice( $post_id );
                    if ( ( $original_price ) && ( $start_price != $original_price ) ) {
                        $newvar->DiscountPriceInfo = new DiscountPriceInfoType();
                        $newvar->DiscountPriceInfo->OriginalRetailPrice = new AmountType();
                        $newvar->DiscountPriceInfo->OriginalRetailPrice->setTypeValue( $original_price );
                        $newvar->DiscountPriceInfo->OriginalRetailPrice->setTypeAttribute('currencyID', $this->profile_details['currency'] );
                    }
                }

                // mode 2 - use MSRP
                if ( 2 == $this->profile_details['strikethrough_pricing'] ) {
                    $msrp_price = get_post_meta( $post_id, '_msrp', true ); // variation
                    if ( ( $msrp_price ) && ( $start_price != $msrp_price ) ) {
                        $newvar->DiscountPriceInfo = new DiscountPriceInfoType();
                        $newvar->DiscountPriceInfo->OriginalRetailPrice = new AmountType();
                        $newvar->DiscountPriceInfo->OriginalRetailPrice->setTypeValue( $msrp_price );
                        $newvar->DiscountPriceInfo->OriginalRetailPrice->setTypeAttribute('currencyID', $this->profile_details['currency'] );
                    }
                }

            } // OriginalRetailPrice / STP


            // handle variation level Product ID (UPC/EAN)
            $autofill_missing_gtin = get_option('wplister_autofill_missing_gtin');
            $DoesNotApplyText = WPLE_eBaySite::getSiteObj( $this->site_id )->DoesNotApplyText;
            $DoesNotApplyText = empty( $DoesNotApplyText ) ? 'Does not apply' : $DoesNotApplyText;

            if ( $UPCEnabled == 'Required' && $autofill_missing_gtin != 'both' ) $autofill_missing_gtin = 'upc';
            if ( $EANEnabled == 'Required' && $autofill_missing_gtin != 'both' ) $autofill_missing_gtin = 'ean';

            // build VariationProductListingDetails
            $VariationProductListingDetails = new VariationProductListingDetailsType();
            $has_details                    = false;

            // set UPC from SKU - if enabled
            if ( $var['sku'] && ( @$this->profile_details['use_sku_as_upc'] == '1' ) ) {
                $VariationProductListingDetails->setUPC( $var['sku'] );
                $has_details = true;
            } elseif ( $product_upc = get_post_meta( $post_id, '_ebay_upc', true ) ) {
                $VariationProductListingDetails->setUPC( $product_upc );
                $has_details = true;
            } elseif ( $autofill_missing_gtin == 'upc' || $autofill_missing_gtin == 'both' ) {
                $VariationProductListingDetails->setUPC( $DoesNotApplyText );
                $has_details = true;
            }

            // set EAN
            if ( $var['sku'] && ( @$this->profile_details['use_sku_as_ean'] == '1' ) ) {
                $VariationProductListingDetails->setEAN( $var['sku'] );
                $has_details = true;
            } elseif ( $product_ean = get_post_meta( $post_id, '_ebay_ean', true ) ) {
                $VariationProductListingDetails->setEAN( $product_ean );
                $has_details = true;
            } elseif ( $autofill_missing_gtin == 'ean' || $autofill_missing_gtin == 'both' ) {
                $VariationProductListingDetails->setEAN( $DoesNotApplyText );
                $has_details = true;
            }

            // set ISBN
            if ( $product_isbn = get_post_meta( $post_id, '_ebay_isbn', true ) ) {
                $VariationProductListingDetails->setISBN( $product_isbn );
                $has_details = true;
            } elseif ( $autofill_missing_gtin == 'isbn') {
                $VariationProductListingDetails->setISBN( $DoesNotApplyText );
                $has_details = true;
            }

            // only set VariationProductListingDetails if at least one product ID is set
            if ( $has_details ) {
                $newvar->setVariationProductListingDetails( $VariationProductListingDetails );
            }

            // set MPN
            // Note: If Brand and MPN are being used to identify product variations in a multiple-variation listing,
            // the Brand must be specified at the item level (ItemSpecifics container)
            // and the MPN for each product variation must be specified at the variation level (VariationSpecifics container).
            // The Brand name must be the same for all variations within a single listing.
            // Only add MPN to variations if the setting is enabled (1 = Yes, not 2 = Hide for variations)
            $enable_mpn_for_variations = get_option( 'wplister_enable_mpn_and_isbn_fields', 2 ) == 1;

	        if ( $enable_mpn_for_variations && ( $product_mpn = get_post_meta( $post_id, '_ebay_mpn', true ) ) ) {
            //if ( $product_mpn = $this->listing->getProductProperty( '_ebay_mpn' ) ) {

                $NameValueList = new NameValueListType();
                $NameValueList->setName ( 'MPN' );
                $NameValueList->setValue( $product_mpn );
                $VariationSpecifics->addNameValueList( $NameValueList );

                $newvar->setVariationSpecifics( $VariationSpecifics );

                $collectedMPNs[] = $product_mpn;
            } elseif ( $enable_mpn_for_variations && $var['sku'] && ( $this->profile_details['use_sku_as_mpn'] == '1' ) ) {
                $NameValueList = new NameValueListType();
                $NameValueList->setName ( 'MPN' );
                $NameValueList->setValue( $var['sku'] );
                $VariationSpecifics->addNameValueList( $NameValueList );

                $newvar->setVariationSpecifics( $VariationSpecifics );

                $collectedMPNs[] = $var['sku'];
            }

            $newvar = apply_filters( 'wple_item_builder_variation', $newvar, $var, $post_id, $this->item, $this->profile_details );
            $this->item->getVariations()->addVariation( $newvar );

        } // each variation


        // build temporary array for VariationSpecificsSet
        $this->tmpVariationSpecificsSet = array();
        foreach ($variations as $var) {
            foreach ($var['variation_attributes'] as $name => $value) {

                if ( in_array( $name, $profile_excluded_attributes ) ) continue;

                if ( !isset( $this->profile_details['enable_attribute_mapping'] ) || $this->profile_details['enable_attribute_mapping'] ) {
                    // check for matching attribute name - replace woo attribute name with eBay attribute name
                    foreach ( $specifics_map as $spec ) {
                        if ( $name == $spec['attribute'] ) {
                            $this->variationAttributes[] = $name; // remember original name to exclude in builtItemSpecifics()
                            $name                        = $spec['name'];
                        }
                    }
                }

                $name  = WPLE_TranslationHelper::translateText( $name, $this->account_id );
                $value = WPLE_TranslationHelper::translateText( $value, $this->account_id );

	            $name = apply_filters( 'wple_variation_attribute_name', $name, $var, $this );
	            $value = apply_filters( 'wple_variation_attribute_value', $value, $name, $var, $this );
                $value = $this->processSizeMapReplacements( $name, $value, $this->profile_details );

                // Decode URL-encoded values (fixes issue with %c2%b2 encoding of ² character) #72430
                $value = rawurldecode( $value );

                if ( ! isset($this->tmpVariationSpecificsSet[ $name ]) || ! is_array($this->tmpVariationSpecificsSet[ $name ]) ) {
                    $this->tmpVariationSpecificsSet[ $name ] = array();
                }
                if ( ! in_array( $value, $this->tmpVariationSpecificsSet[ $name ], true ) ) {
                    $this->tmpVariationSpecificsSet[ $name ][] = $value;
                }
            }

        }

        // add collected MPNs to tmp array
        // Only add if MPNs are enabled for variations (setting = 1)
        $enable_mpn_for_variations = get_option( 'wplister_enable_mpn_and_isbn_fields', 2 ) == 1;
        if ( $enable_mpn_for_variations ) {
            foreach ( $collectedMPNs as $value ) {
                $name = 'MPN';

                if ( ! is_array($this->tmpVariationSpecificsSet[ $name ]) ) {
                    $this->tmpVariationSpecificsSet[ $name ] = array();
                }
                if ( ! in_array( $value, $this->tmpVariationSpecificsSet[ $name ], true ) ) {
                    $this->tmpVariationSpecificsSet[ $name ][] = $value;
                }
            }
        }

        // build VariationSpecificsSet
        $VariationSpecificsSet = new NameValueListArrayType();
        foreach ($this->tmpVariationSpecificsSet as $name => $values) {

            $NameValueList = new NameValueListType();
            $NameValueList->setName ( $name );

            // Skip duplicate values in VariationSpecificsSet #23713
            WPLE()->logger->info( 'Setting VariationSpecificsSet for '. $name );
            WPLE()->logger->info( 'values: '. print_r( $values, true ) );

            $added_values = array();
            foreach ($values as $value) {
                $lowered = strtolower( $value );
                if ( in_array( $lowered, $added_values ) ) {
                    WPLE()->logger->info( $lowered .' has already been added. Skipping.' );
                    continue;
                }
                WPLE()->logger->info( 'Adding '. $lowered );
                $added_values[] = $lowered;

                $NameValueList->addValue( $value );
            }
            $VariationSpecificsSet->addNameValueList( $NameValueList );

        }
        $this->item->getVariations()->setVariationSpecificsSet( $VariationSpecificsSet );


        // build array of variation attributes, which will be needed in builtItemSpecifics()
        // $this->variationAttributes = array();
        foreach ($this->tmpVariationSpecificsSet as $key => $value) {
            $this->variationAttributes[] = $key;
        }
        WPLE()->logger->debug('set variationAttributes: '.print_r($this->variationAttributes,1));


        // select *one* VariationSpecificsSet for Pictures set
        // currently the first one is selected automatically, but there will be preferences for this later
        $VariationValuesForPictures =  reset($this->tmpVariationSpecificsSet);
        $VariationNameForPictures   =    key($this->tmpVariationSpecificsSet);

        // apply variation image attribute from profile - if set
        $variation_image_attribute = $this->profile_details['variation_image_attribute'] ?? false;
        if ( $variation_image_attribute && isset( $this->tmpVariationSpecificsSet[ $variation_image_attribute ] ) ) {
            $VariationValuesForPictures = $this->tmpVariationSpecificsSet[ $variation_image_attribute ];
            $VariationNameForPictures   = $variation_image_attribute;
        } else {
            // handle case where variation attribute is mapped to different item specifics
            // example: attribute 'Color' is mapped to item specific 'Main Color'
            foreach ( $specifics_map as $spec ) {
                if ( $variation_image_attribute == $spec['attribute'] ) {
                    if ( isset( $this->tmpVariationSpecificsSet[ $spec['name'] ] ) ) {
                        $VariationValuesForPictures = $this->tmpVariationSpecificsSet[ $spec['name'] ];
                        $VariationNameForPictures   = $spec['name'];
                        $VariationIndexForPictures  = $variation_image_attribute;
                    }
                }
            }
        }


        // build Pictures
        $Pictures = new PicturesType();
        $Pictures->setVariationSpecificName ( $VariationNameForPictures );
        foreach ($variations as $var) {

            $VariationValue = $var['variation_attributes'][$VariationNameForPictures];
            // handle case where variation attribute is mapped to different item specifics
            if ( isset($VariationIndexForPictures) && isset( $var['variation_attributes'][$VariationIndexForPictures] ) ) {
                $VariationValue = $var['variation_attributes'][$VariationIndexForPictures];
            }

            // Decode URL-encoded values (fixes issue with %c2%b2 encoding of ² character) #72430
            $VariationValue = rawurldecode( $VariationValue );

            // use the same (mapped / size-mapped / filtered) value the VariationSpecifics and the
            // VariationSpecificsSet carry, or the picture set no longer matches (#78313)
            foreach ( $var['variation_attributes'] as $attr_name => $attr_value ) {
                $resolved = $this->resolveVariationAttribute( $attr_name, $attr_value, $var, $profile_excluded_attributes, $specifics_map );
                if ( $resolved && $resolved[0] === $VariationNameForPictures ) { $VariationValue = $resolved[1]; break; }
            }

            if ( in_array( $VariationValue, (array)$VariationValuesForPictures ) ) {

                $image_url = wple_encode_url( $var['image'] );
                // $image_url = $this->removeHttpsFromUrl( $image_url );


                // self hosted (Upload to EPS off): below 500 px eBay gets an enlarged copy, like the main image
                if ( empty( $with_additional_images ) )
                    $image_url = WPLE_SmallPictureHelper::maybeEnlarge( $image_url );

                if ( ! $image_url ) continue;
                if ( $image_url == $this->item->getPictureDetails()->PictureURL[0] ) {
                    if ( ! ProductWrapper::getImageURL( $var['post_id'] ) ) continue; // avoid duplicate main image, if no variation image is set
                }
                WPLE()->logger->info( "using variation image: ".$image_url );

                $VariationSpecificPictureSet = new VariationSpecificPictureSetType();
                $VariationSpecificPictureSet->setVariationSpecificValue( $VariationValue );
                $VariationSpecificPictureSet->addPictureURL( $image_url );

                // additional pictures for this variation value: every variation gallery source in one
                // place (AVI extension, WooThumbs, RTWPVG, WooCommerce's native variation gallery) #74509 #78119
                // eBay accepts at most 12 pictures per VariationSpecificValue - the variation image above
                // is the first of them. Each picture follows the class of the main image (EPS or self
                // hosted, never mixed #77821); self hosted ones below 500 px go out enlarged.
                $max_pictures = max( 1, intval( apply_filters( 'wple_max_pictures_per_variation_value', 12 ) ) );
                $gallery_urls = ProductWrapper::getVariationGalleryImageURLs( $var['post_id'], array( wple_encode_url( $var['image'] ) ), $max_pictures - 1 );

                foreach ( $gallery_urls as $gallery_url ) {
                    WPLE()->logger->info( "found additional variation image: ".$gallery_url );

                    $local_gallery_url = $gallery_url;
                    $gallery_url       = $this->pictureUrlForListing( $gallery_url );
                    if ( ! $gallery_url ) {
                        // was a silent skip - the log then only showed "found", never the failure #77855
                        WPLE()->logger->error( "additional variation image NOT added, EPS upload failed: $local_gallery_url ($VariationValue)" );
                        continue;
                    }

                    $VariationSpecificPictureSet->addPictureURL( $gallery_url );
                    WPLE()->logger->info( "added additional variation image: ".$gallery_url );
                }

                // only list variation images if enabled
                if ( @$this->profile_details['with_variation_images'] != '0' ) {
                    $Pictures->addVariationSpecificPictureSet( $VariationSpecificPictureSet );
                }

                // remove value from VariationValuesForPictures to avoid duplicates
                if ( is_array( $VariationValuesForPictures ) ) {
                    unset( $VariationValuesForPictures[ array_search( $VariationValue, $VariationValuesForPictures ) ] );
                }

            }

        }
        
        // Only set Pictures if it has content to avoid empty XML tags
        if ( $Pictures && is_array($Pictures->getVariationSpecificPictureSet()) && count($Pictures->getVariationSpecificPictureSet()) > 0 ) {
            $this->item->getVariations()->setPictures( $Pictures );
        }

        // ebay doesn't allow different weight and dimensions for varations
        // so for calculated shipping services we just fetch those from the first variation
        // and overwrite

        // $isCalc = $profile_details['shipping_service_type'] == 'calc' ? true : false;
        $service_type = $this->profile_details['shipping_service_type'];
        $isCalc = in_array( $service_type, array('calc','FlatDomesticCalculatedInternational' ,'CalculatedDomesticFlatInternational') );

        if ( $isCalc ) {

            // get weight and dimensions from first variation
            $first_variation = reset( $variations );
            $weight_major = $first_variation['weight_major'];
            $weight_minor = $first_variation['weight_minor'];
            $dimensions   = $first_variation['dimensions'];

            // Commented out because shipping package properties should be defined in ShipPackageDetailsType
            //$item->ShippingDetails->CalculatedShippingRate->setWeightMajor( self::dbSafeFloatval( $weight_major ) );
            //$item->ShippingDetails->CalculatedShippingRate->setWeightMinor( self::dbSafeFloatval( $weight_minor ) );

            //if ( trim( @$dimensions['width']  ) != '' ) $item->ShippingDetails->CalculatedShippingRate->setPackageWidth( $dimensions['width'] );
            //if ( trim( @$dimensions['length'] ) != '' ) $item->ShippingDetails->CalculatedShippingRate->setPackageLength( $dimensions['length'] );
            //if ( trim( @$dimensions['height'] ) != '' ) $item->ShippingDetails->CalculatedShippingRate->setPackageDepth( $dimensions['height'] );

            // update ShippingPackageDetails with weight and dimensions of first variations
            $shippingPackageDetails = new ShipPackageDetailsType();
            $shippingPackageDetails->setWeightMajor( self::dbSafeFloatval( $weight_major) );
            $shippingPackageDetails->setWeightMinor( self::dbSafeFloatval( $weight_minor) );
			$width  = $parent_dimensions['width'];
			$length = $parent_dimensions['length'];
			$height = $parent_dimensions['height'];

			if ( !empty( $dimensions['width'] ) ) {
				$width = $dimensions['width'];
			}

			if ( !empty( $dimensions['length'] ) ) {
				$length = $dimensions['length'];
			}

			if ( !empty( $dimensions['height'] ) ) {
				$height = $dimensions['height'];
			}

            if ( !empty( $width ) ) $shippingPackageDetails->setPackageWidth( $width );
            if ( !empty( $length )  ) $shippingPackageDetails->setPackageLength( $length );
            if ( !empty( $height ) ) $shippingPackageDetails->setPackageDepth( $height );
            $this->item->setShippingPackageDetails( $shippingPackageDetails );

            // debug
            //WPLE()->logger->info('first variations weight: '.print_r($weight,1));
            WPLE()->logger->info('first variations dimensions: '.print_r([$length,$width,$height],1));
        }


        // remove some settings from single item
        if ( apply_filters( 'wple_remove_variable_item_parent_sku', true ) ) {
            $this->item->setSKU(null);
        }

        $this->item->setQuantity(null);
        $this->item->setStartPrice(null);
        $this->item->setBuyItNowPrice(null);

        /* this we should get:
        <Variations>
            <Variation>
                <SKU />
                <StartPrice>15</StartPrice>
                <Quantity>1</Quantity>
                <VariationSpecifics>
                    <NameValueList>
                        <Name>Size</Name>
                        <Value>large</Value>
                    </NameValueList>
                </VariationSpecifics>
            </Variation>
            <Variation>
                <SKU />
                <StartPrice>10</StartPrice>
                <Quantity>1</Quantity>
                <VariationSpecifics>
                    <NameValueList>
                        <Name>Size</Name>
                        <Value>small</Value>
                    </NameValueList>
                </VariationSpecifics>
            </Variation>
            <Pictures>
                <VariationSpecificName>Size</VariationSpecificName>
                <VariationSpecificPictureSet>
                    <VariationSpecificValue>large</VariationSpecificValue>
                    <PictureURL>http://www.example.com/wp-content/uploads/2011/09/grateful-dead.jpg</PictureURL>
                </VariationSpecificPictureSet>
                <VariationSpecificPictureSet>
                    <VariationSpecificValue>small</VariationSpecificValue>
                    <PictureURL>www.example.com/wp-content/uploads/2011/09/grateful-dead.jpg</PictureURL>
                </VariationSpecificPictureSet>
            </Pictures>
            <VariationSpecificsSet>
                <NameValueList>
                    <Name>Size</Name>
                    <Value>large</Value>
                    <Value>small</Value>
                </NameValueList>
            </VariationSpecificsSet>
        </Variations>
        */

    } /* end of buildVariations() */

	public function getVariationImages( $post_id ) {

		// check if product has variations
        if ( ! ProductWrapper::hasVariations( $post_id ) ) return array();

		// get variations
        $variations = ProductWrapper::getVariations( $post_id );
        $variation_images = array();

        foreach ( $variations as $var ) {

        	if ( ! in_array( $var['image'], $variation_images ) ) {
        		$variation_images[] = wple_normalize_url( $var['image'], true );
        	}

        }
		WPLE()->logger->info("variation images: ".print_r($variation_images,1));

        return $variation_images;
	} // getVariationImages()


	public function prepareSplitVariation() {
		WPLE()->logger->info("prepareSplitVariation( $this->listing_id ) - parent_id: ".$this->listing->getParentId());
		$parent_id = $this->listing->getParentId();

		// get (all) parent variations
        $variations = ProductWrapper::getVariations( $parent_id );

        // find this single variation
        $single_variation = false;
        foreach ($variations as $var) {
        	if ( $var['post_id'] == $this->product_id ) {
        		$single_variation = $var;
        	}
        }
        if ( ! $single_variation ) return;

	    // add variation attributes to $this->variationSplitAttributes - to be used in builtItemSpecifics()
        foreach ($single_variation['variation_attributes'] as $name => $value) {
        	$this->variationSplitAttributes[ $name ] = $value;
        }
        WPLE()->logger->debug('set variationSplitAttributes: '.print_r($this->variationSplitAttributes,1));

	} // prepareSplitVariation()


	public function flattenVariations() {
		WPLE()->logger->info("flattenVariations($this->listing_id)");

		// get product variations
		// $p = ListingsModel::getItem( $id );
        $variations = ProductWrapper::getVariations( $this->product_id );
        $product    = wc_get_product( $this->product_id );

        $this->variationAttributes = array();
        $total_stock = 0;
        $unknown = false;
        $variation_prices = array();

        // find default variation
        $default_variation = reset( $variations );
        foreach ( $variations as $var ) {

	        // find default variation
        	if ( $var['is_default'] ) $default_variation = $var;

		    // build array of variation attributes, which will be needed in builtItemSpecifics()
            foreach ($var['variation_attributes'] as $name => $value) {
	        	$this->variationAttributes[] = $name;
	        }

	        // count total stock
	        $quantity     = $this->is_revise ? ListingsModel::getQuantityWithoutNumber( intval( $var['stock'] ), $var['post_id'], array() ) : $var['stock'];
	        $unknown      = $unknown || null === $quantity;
	        $total_stock += (int) $quantity;

	        // collect prices from filtered variations (excludes hidden variations)
	        $variation_prices[] = $var['price'];
        }

        // list accumulated stock quantity if not set in profile
        if ( ! $this->item->Quantity ) {
        	$this->item->Quantity = $unknown ? null : $total_stock;
        	if ( $unknown ) $this->StockWithoutNumber = true;
        }

        /**
         * Set the product's price from filtered variations.
         *
         * Calculate minimum price from filtered variations (excludes hidden variations)
         * and pass to getStartPrice() which handles custom prices and profile modifiers.
         */
        $min_variation_price = !empty($variation_prices) ? min($variation_prices) : 0;
        $start_price = $this->listing->getStartPrice($min_variation_price);

        $this->item->getStartPrice()->setTypeValue( self::dbSafeFloatval( $start_price ) );
        WPLE()->logger->info("using start price from filtered variations: ".print_r($this->item->getStartPrice()->getTypeValue(),1));


    	// ebay doesn't allow different weight and dimensions for varations
    	// so for calculated shipping services we just fetch those from the default variation
    	// and overwrite

		// $isCalc = $profile_details['shipping_service_type'] == 'calc' ? true : false;
		$service_type = $this->profile_details['shipping_service_type'];
		$isCalc    = ( in_array( $service_type, array('calc','FlatDomesticCalculatedInternational' ,'CalculatedDomesticFlatInternational') ) ) ? true : false;
		$hasWeight = ( in_array( $service_type, array('calc','FreightFlat','FlatDomesticCalculatedInternational','CalculatedDomesticFlatInternational') ) ) ? true : false;

		if ( $isCalc ) {

			// get weight and dimensions from default variation
			$weight_major = $default_variation['weight_major'];
			$weight_minor = $default_variation['weight_minor'];
			$dimensions   = $default_variation['dimensions'];

			//$item->ShippingDetails->CalculatedShippingRate->setWeightMajor( self::dbSafeFloatval( $weight_major ) );
			//$item->ShippingDetails->CalculatedShippingRate->setWeightMinor( self::dbSafeFloatval( $weight_minor ) );

			//if ( trim( @$dimensions['width']  ) != '' ) $item->ShippingDetails->CalculatedShippingRate->setPackageWidth( $dimensions['width'] );
			//if ( trim( @$dimensions['length'] ) != '' ) $item->ShippingDetails->CalculatedShippingRate->setPackageLength( $dimensions['length'] );
			//if ( trim( @$dimensions['height'] ) != '' ) $item->ShippingDetails->CalculatedShippingRate->setPackageDepth( $dimensions['height'] );

			// debug
			//WPLE()->logger->info('default variations weight: '.print_r($weight,1));
			WPLE()->logger->info('default variations dimensions: '.print_r($dimensions,1));
		}

		// set ShippingPackageDetails
		if ( $hasWeight ) {

			// get weight and dimensions from default variation
			$weight_major = $default_variation['weight_major'];
			$weight_minor = $default_variation['weight_minor'];
			$dimensions   = $default_variation['dimensions'];

			$shippingPackageDetails = new ShipPackageDetailsType();
			$shippingPackageDetails->setWeightMajor( self::dbSafeFloatval( $weight_major) );
			$shippingPackageDetails->setWeightMinor( self::dbSafeFloatval( $weight_minor) );

			// a dimension of 0 is not a dimension - see #77095
			if ( (float) @$dimensions['width']  > 0 ) $shippingPackageDetails->setPackageWidth( $dimensions['width'] );
			if ( (float) @$dimensions['length'] > 0 ) $shippingPackageDetails->setPackageLength( $dimensions['length'] );
			if ( (float) @$dimensions['height'] > 0 ) $shippingPackageDetails->setPackageDepth( $dimensions['height'] );

			$this->item->setShippingPackageDetails( $shippingPackageDetails );
		}

	} /* end of flattenVariations() */

	// remove specific item details to allow revising in restricted mode
	// called from ListingsModel::reviseItem()
    function applyRestrictedReviseMode( $item ) {

    	// remove Item->Variations->Pictures node
    	if ( $item->Variations ) {
	    	$item->Variations->setPictures( null );
    	}

    	return $item;
	} // applyRestrictedReviseMode()



	// set DeletedField container to allow removing SubTitle and BoldTitle
	// called from ListingsModel::reviseItem()
    function setDeletedFields( $req, $listing_item ) {

    	WPLE()->logger->info("SUBTITLE: ".$req->Item->getSubTitle());
    	if ( ! $req->Item->getSubTitle() ) {
			$req->addDeletedField('Item.SubTitle');
    	}

    	WPLE()->logger->info("ListingEnhancement: ".$req->Item->getListingEnhancement());
    	if ( ! $req->Item->getListingEnhancement() ) {
			$req->addDeletedField('Item.ListingEnhancement[BoldTitle]');
    	}

		return $req;
	} // setDeletedFields()



	// check if there are existing variations on eBay which do not exist in WooCommerce and need to be deleted
	// called from ListingsModel::reviseItem()
    function fixDeletedVariations( $item, $listing_item ) {

        $cached_variations = maybe_unserialize( $listing_item['variations'] );
        if ( empty($cached_variations) ) return $item;

        // do nothing if this is not a variable item
        // if a user switches a variable product to simple, addVariation() below will throw a fatal error otherwise
		if ( ! is_object( $item->Variations ) ) return $item;

        // loop cached variations
        foreach ($cached_variations as $key => $var) {

        	if ( ! $this->checkIfVariationExistsInItem( $var, $item ) ) {

        		// build new variation to be deleted
	        	$newvar = new VariationType();

	        	// set quantity to zero - effectively remove variations that have sales
	        	$newvar->Quantity = 0;
				
				// eBay now apparently requires the StartPrice when deleting variations
				$start_price = $this->getVariationPriceForDeletion( $var );
				
				// Set the processed price using the proper method
				if ( !empty($start_price) && $start_price > 0 ) {
					// Round to 2 decimal places to avoid eBay price validation errors
					$rounded_price = round( $start_price, 2 );
					$newvar->setStartPrice( self::dbSafeFloatval( $rounded_price ) );
				}

				// handle sku
	        	if ( $var['sku'] != '' ) {
	        		$newvar->SKU = $var['sku'];
	        	}

	        	// add VariationSpecifics (v2)
	        	$VariationSpecifics = new NameValueListArrayType();
	            foreach ($var['variation_attributes'] as $name => $value) {
                    // Decode URL-encoded values (fixes issue with %c2%b2 encoding of ² character) #72430
                    $value = rawurldecode( $value );

		            $NameValueList = new NameValueListType();
	    	    	$NameValueList->setName ( $name  );
	        		$NameValueList->setValue( $value );
		        	$VariationSpecifics->addNameValueList( $NameValueList );
	            }
	        	$newvar->setVariationSpecifics( $VariationSpecifics );

	        	// Check if account uses Out-of-Stock Control
	        	if ( \ListingsModel::thisAccountUsesOutOfStockControl( $this->account_id ) ) {
	        	    // With OOSC enabled, just set quantity to 0 - don't try to delete
	        	    WPLE()->logger->info('OOSC enabled - setting variation quantity to 0 instead of deleting. SKU: ' . $var['sku']);
	        	    // Variation will be added with quantity 0, no deletion flag needed
	        	} else {
	        	    // Original deletion logic for accounts without OOSC
	        	    $delete_unsold = apply_filters( 'wplister_delete_unsold_variations', array(true), '2.8.4', 'wple_delete_unsold_variations' );
	        	    $delete_unsold = apply_filters( 'wple_delete_unsold_variations', $delete_unsold );
	        	    if ( isset($var['sold']) && ( intval($var['sold']) == 0 ) && $delete_unsold ) {
	        	        $newvar->setDelete( true );
	        	        WPLE()->logger->info('setDelete(true) - sold qty: '.$var['sold']);
	        	    } elseif ( isset($var['sold']) && intval($var['sold']) > 0 && apply_filters( 'wple_keep_sold_deleted_variations_at_zero', true, $var ) ) {
	        	        // eBay refuses to delete a variation with sales. Leaving it out of the request
	        	        // also drops its values from VariationSpecificsSet below, which eBay rejects
	        	        // with 21916664 "Variation Specifics Mismatch" (#78318). Send it at quantity 0
	        	        // instead: eBay hides it (warning 21916620) and keeps the sales history.
	        	        WPLE()->logger->info('sold variation removed in WooCommerce - keeping it on eBay at quantity 0. SKU: '.$var['sku'].' - sold qty: '.$var['sold']);
	        	    } else {
	        	        // It doesn't make sense to continue if this variation cannot be deleted
	        	        continue;
	        	    }
	        	}

				$item->Variations->addVariation( $newvar );
                if ( \ListingsModel::thisAccountUsesOutOfStockControl( $this->account_id ) ) {
                    WPLE()->logger->info('added variation with 0 quantity (OOSC): '.print_r($newvar,1) );
                } else {
                    WPLE()->logger->info('added variation to be deleted: '.print_r($newvar,1) );
                }

                //
                // update VariationSpecificsSet - to avoid Error 21916608: Variation cannot be deleted during restricted revise
                //

		        // build extra (!) temporary array for VariationSpecificsSet
		    	$extraVariationSpecificsSet = array();
	            foreach ($var['variation_attributes'] as $name => $value) {
                    // Decode URL-encoded values (fixes issue with %c2%b2 encoding of ² character) #72430
                    $value = rawurldecode( $value );

	    	    	if ( ! is_array($this->tmpVariationSpecificsSet[ $name ]) ) {
			        	$this->tmpVariationSpecificsSet[ $name ] = array(); 	// make sure the second level array exists
	    	    	}
	    	    	if ( ! is_array($extraVariationSpecificsSet[ $name ]) ) {
			        	$extraVariationSpecificsSet[ $name ] = array();			// make sure the second level array exists
	    	    	}
		        	if ( ! in_array( $value, $this->tmpVariationSpecificsSet[ $name ] ) ) {
		        		$extraVariationSpecificsSet[ $name ][]     = $value;	// add extra value which doesn't exist yet
		        		$this->tmpVariationSpecificsSet[ $name ][] = $value;	// add extra value which doesn't exist yet
		        		
		        		// Also update variationAttributes to exclude this from ItemSpecifics
		        		if ( ! in_array( $name, $this->variationAttributes ) ) {
		        			$this->variationAttributes[] = $name;
		        			WPLE()->logger->info('Added variation attribute from deleted variation: ' . $name);
		        		}
		        	}
	            }
		        // build VariationSpecificsSet - update existing one with deleted variation attributes
		        WPLE()->logger->info('Updating VariationSpecificsSet with deleted variation attributes: ' . print_r($extraVariationSpecificsSet, true));
		        foreach ($extraVariationSpecificsSet as $name => $values) {
		        	$attribute_found = false;
		        	
		        	// Check if VariationSpecificsSet exists and has NameValueList
		        	if ($item->Variations->VariationSpecificsSet && $item->Variations->VariationSpecificsSet->NameValueList) {
		        		foreach ($item->Variations->VariationSpecificsSet->NameValueList as $NameValueList) {
		        			// check if this is the attribute we're looking for
		        			if ( $NameValueList->Name == $name ) {
		        				$attribute_found = true;
		        				// add missing attribute values to existing attribute
		        				foreach ($values as $value) {
		        					$NameValueList->addValue( $value );
		        				}
		        				break;
		        			}
		        		}
		        	}
		        	
		        	// If attribute doesn't exist in VariationSpecificsSet, add it as new attribute
		        	if ( !$attribute_found ) {
		        		WPLE()->logger->info('Adding new attribute to VariationSpecificsSet: ' . $name);
		        		
		        		// Create VariationSpecificsSet if it doesn't exist
		        		if (!$item->Variations->VariationSpecificsSet) {
		        			$item->Variations->VariationSpecificsSet = new NameValueListArrayType();
		        		}
		        		
		        		$NameValueList = new NameValueListType();
		        		$NameValueList->setName( $name );
		        		foreach ($values as $value) {
		        			$NameValueList->addValue( $value );
		        		}
		        		$item->Variations->VariationSpecificsSet->addNameValueList( $NameValueList );
		        	}
		        } // foreach $extraVariationSpecificsSet
		        
		        // Remove any variation attributes from ItemSpecifics to avoid eBay's "Requires Unique Variation Specifics and Item Specifics" error
		        $this->removeVariationAttributesFromItemSpecifics( $extraVariationSpecificsSet );

        	} // if checkIfVariationExistsInItem()

        } // foreach $cached_variations

    	return $item;
	} // fixDeletedVariations()


	// detect a renamed Variation Specific (axis) name - e.g. after a profile's item-specifics
	// mapping changes - and tell eBay about it via Variations.ModifyNameList, instead of
	// silently creating a new axis while checkItem() stamps the old, now-empty one with the
	// "does not apply" placeholder (#77165, #77937). Source for the OLD name is the locally
	// cached, eBay-confirmed state ($listing_item['variations'], written by mapItemDetailToDB()
	// after GetItem) - never the local product definition, or the delta would never be empty.
	// called from ListingsModel::reviseItem() / relistItem()
    function fixRenamedVariationAxis( $item, $listing_item ) {

        $cached_variations = maybe_unserialize( $listing_item['variations'] );
        if ( empty( $cached_variations ) ) return $item;

        // do nothing if this is not a variable item, or if there is nothing to compare against.
        // NOTE: these EbatNs classes only define __get(), not __isset() - so empty()/isset() on
        // $item->Variations->Variation always reads as "not set" no matter its real content.
        // Negate a plain read instead, same pattern checkIfVariationExistsInItem() relies on.
        if ( ! is_object( $item->Variations ) || ! $item->Variations->Variation ) return $item;

        // index the new (about to be sent) variations by SKU
        $new_attrs_by_sku = array();
        foreach ( $item->Variations->Variation as $Variation ) {
            if ( ! $Variation->SKU ) continue; // can't match reliably without a stable SKU
            $attrs = array();
            if ( $Variation->VariationSpecifics && $Variation->VariationSpecifics->NameValueList ) {
                foreach ( $Variation->VariationSpecifics->NameValueList as $spec ) {
                    if ( $spec->Name == 'MPN' ) continue; // virtual Item Specific, not a real axis
                    $attrs[ $spec->Name ] = $spec->Value;
                }
            }
            $new_attrs_by_sku[ $Variation->SKU ] = $attrs;
        }
        if ( empty( $new_attrs_by_sku ) ) return $item;

        // for every cached (= eBay-confirmed) variation matched by SKU, diff the axis names.
        // collect old_name => [ new_name => true ] candidates; only an unambiguous 1-for-1
        // rename (same SKU, same value, exactly one name added + one name removed) is handled -
        // anything else is left alone, which is today's (safe) behaviour.
        $candidates = array();
        foreach ( $cached_variations as $var ) {
            $sku = isset( $var['sku'] ) ? $var['sku'] : '';
            if ( $sku === '' || ! isset( $new_attrs_by_sku[ $sku ] ) ) continue;

            $old_attrs = is_array( $var['variation_attributes'] ) ? $var['variation_attributes'] : array();
            unset( $old_attrs['MPN'] );
            $new_attrs = $new_attrs_by_sku[ $sku ];

            $removed = array_values( array_diff( array_keys( $old_attrs ), array_keys( $new_attrs ) ) );
            $added   = array_values( array_diff( array_keys( $new_attrs ), array_keys( $old_attrs ) ) );

            if ( empty( $removed ) && empty( $added ) ) continue; // axis names unchanged for this SKU

            if ( count( $removed ) !== 1 || count( $added ) !== 1 ) continue; // ambiguous, don't guess

            $old_name = $removed[0];
            $new_name = $added[0];

            // the value may change together with the name (eBay "Helmet Size = XXL" -> Woo
            // "Size = 2XL", same SKU, #78287). Before, a changed value meant "no rename", so no
            // ModifyNameList was sent at all and eBay rejected the revise (21916664 + 21916587).
            // The ambiguity checks below (one old name -> exactly one new name across ALL matched
            // SKUs, and vice versa) still decide whether this counts as a rename.
            if ( (string) $old_attrs[ $old_name ] !== (string) $new_attrs[ $new_name ] ) {
                WPLE()->logger->info( "fixRenamedVariationAxis: SKU $sku: '$old_name' -> '$new_name' with a changed value ('" . $old_attrs[ $old_name ] . "' -> '" . $new_attrs[ $new_name ] . "')" );
            }

            $candidates[ $old_name ][ $new_name ] = true;
        }

        if ( empty( $candidates ) ) return $item;

        // drop any old_name that mapped to more than one new_name across different SKUs, and
        // any new_name that more than one old_name claims - both are ambiguous, never guess
        $pairs           = array();
        $claimed_by_name = array();
        foreach ( $candidates as $old_name => $new_names ) {
            if ( count( $new_names ) !== 1 ) {
                WPLE()->logger->info( "fixRenamedVariationAxis: ambiguous rename source '$old_name', skipping ModifyNameList" );
                continue;
            }
            $new_name                      = key( $new_names );
            $pairs[ $old_name ]             = $new_name;
            $claimed_by_name[ $new_name ][] = $old_name;
        }
        foreach ( $claimed_by_name as $new_name => $old_names ) {
            if ( count( $old_names ) > 1 ) {
                WPLE()->logger->info( "fixRenamedVariationAxis: ambiguous rename target '$new_name', skipping ModifyNameList" );
                foreach ( $old_names as $old_name ) unset( $pairs[ $old_name ] );
            }
        }

        if ( empty( $pairs ) ) return $item;

        $ModifyNameList = new ModifyNameArrayType();
        foreach ( $pairs as $old_name => $new_name ) {
            WPLE()->logger->info( "fixRenamedVariationAxis: detected renamed variation axis '$old_name' -> '$new_name'" );
            $ModifyName = new ModifyNameType();
            $ModifyName->setName( $old_name );
            $ModifyName->setNewName( $new_name );
            $ModifyNameList->addModifyName( $ModifyName );
        }
        $item->Variations->setModifyNameList( $ModifyNameList );

        // eBay applies ModifyNameList first, so the rest of the request must already use the NEW
        // name. fixDeletedVariations() runs before this and copies variations that are gone from
        // WooCommerce (Delete / quantity 0) from the cache - with the OLD name, also into the
        // VariationSpecificsSet. Left like that, eBay sees the new name twice and rejects the
        // revise with 21916581 "Duplicate names in variation specifics" (#78287, listing 1071).
        $this->renameVariationAxisInItem( $item, $pairs );

        return $item;
	} // fixRenamedVariationAxis()


	// rewrite old => new axis names in every Variation, the VariationSpecificsSet (merging the
	// values when both names are present) and Pictures.VariationSpecificName (#78287)
    function renameVariationAxisInItem( $item, $pairs ) {

        foreach ( $item->Variations->Variation as $Variation ) {
            if ( ! $Variation->VariationSpecifics || ! $Variation->VariationSpecifics->NameValueList ) continue;
            foreach ( $Variation->VariationSpecifics->NameValueList as $spec ) {
                if ( isset( $pairs[ $spec->Name ] ) ) $spec->setName( $pairs[ $spec->Name ] );
            }
        }

        $Set = $item->Variations->VariationSpecificsSet;
        if ( $Set && $Set->NameValueList ) {
            $by_name = array();   // name => [ values ] in first-seen order
            foreach ( $Set->NameValueList as $nv ) {
                $name = isset( $pairs[ $nv->Name ] ) ? $pairs[ $nv->Name ] : $nv->Name;
                if ( ! isset( $by_name[ $name ] ) ) $by_name[ $name ] = array();
                $values = $nv->Value;
                if ( ! is_array( $values ) ) $values = ( $values === null || $values === '' ) ? array() : array( $values );
                foreach ( $values as $value ) {
                    if ( ! in_array( (string) $value, $by_name[ $name ], true ) ) $by_name[ $name ][] = (string) $value;
                }
            }
            $NewSet = new NameValueListArrayType();
            foreach ( $by_name as $name => $values ) {
                $nv = new NameValueListType();
                $nv->setName( $name );
                foreach ( $values as $value ) $nv->addValue( $value );
                $NewSet->addNameValueList( $nv );
            }
            $item->Variations->setVariationSpecificsSet( $NewSet );
        }

        $Pictures = $item->Variations->Pictures;
        if ( $Pictures ) {
            foreach ( ( is_array( $Pictures ) ? $Pictures : array( $Pictures ) ) as $Picture ) {
                if ( is_object( $Picture ) && isset( $pairs[ $Picture->VariationSpecificName ] ) ) {
                    $Picture->setVariationSpecificName( $pairs[ $Picture->VariationSpecificName ] );
                }
            }
        }

        return $item;
	} // renameVariationAxisInItem()


	// keep MPN as a variation specific if eBay already has it on this listing (#77937).
	// Before 3.8.5 (f9ccab088, #72237) WPLE always sent MPN in VariationSpecifics when a variation
	// had _ebay_mpn or the profile used "SKU as MPN". Since 3.8.5 it only does so when the MPN
	// setting is "Yes" (the default is "Hide for variations"), so a revise of a listing created
	// earlier drops the MPN name - and eBay rejects that on a listing with sales (21916664 /
	// 21916585). Source of truth is the cached, eBay-confirmed state ($listing_item['variations'],
	// written by mapItemDetailToDB() after GetItem). Nothing is removed or renamed here, only the
	// MPN that eBay already holds is sent again, per SKU (or per matching attributes).
	// called from ListingsModel::reviseItem()
    function keepCachedMpnVariationSpecific( $item, $listing_item ) {

        $cached_variations = maybe_unserialize( $listing_item['variations'] );
        if ( empty( $cached_variations ) || ! is_array( $cached_variations ) ) return $item;

        // see fixRenamedVariationAxis(): EbatNs has no __isset(), so read plainly
        if ( ! is_object( $item->Variations ) || ! $item->Variations->Variation ) return $item;

        // does eBay hold MPN as a variation specific on this listing?
        $cached_mpn_by_sku = array();
        $cached_with_mpn   = array();
        foreach ( $cached_variations as $var ) {
            $attrs = ( isset( $var['variation_attributes'] ) && is_array( $var['variation_attributes'] ) ) ? $var['variation_attributes'] : array();
            if ( ! isset( $attrs['MPN'] ) || $attrs['MPN'] === '' ) continue;
            $cached_with_mpn[] = $attrs;
            if ( ! empty( $var['sku'] ) ) $cached_mpn_by_sku[ $var['sku'] ] = $attrs['MPN'];
        }
        if ( empty( $cached_with_mpn ) ) return $item;

        // NOTE (#78313, beta9): beta7 skipped this when "Hide MPN for variations" was set and the
        // listing had no sales. That was wrong for listings where eBay already holds MPN on the
        // existing variations: eBay does not allow a variation to lose a variation specific name
        // (21916664 / 21916585), sales or not. So whenever eBay
        // holds MPN on this listing, it is sent again, independent of the Hide setting.

        // does eBay's MPN follow the SKU on every cached variation? Then a variation eBay doesn't
        // hold yet (e.g. a size that was at quantity 0) gets its own SKU too, not "Does not apply" (#78313)
        $mpn_follows_sku = ! empty( $cached_mpn_by_sku );
        foreach ( $cached_mpn_by_sku as $cached_sku => $cached_mpn ) {
            if ( (string) $cached_sku !== (string) $cached_mpn ) { $mpn_follows_sku = false; break; }
        }

        $DoesNotApplyText = '';
        $mpn_values       = array();
        $restored         = 0;

        foreach ( $item->Variations->Variation as $Variation ) {

            $other_specs = array();
            $mpn         = null;
            if ( $Variation->VariationSpecifics && $Variation->VariationSpecifics->NameValueList ) {
                foreach ( $Variation->VariationSpecifics->NameValueList as $spec ) {
                    if ( $spec->Name == 'MPN' ) $mpn = $spec->Value;
                    else $other_specs[ $spec->Name ] = $spec->Value;
                }
            }

            if ( $mpn === null ) {
                // 1. same SKU on eBay
                if ( $Variation->SKU && isset( $cached_mpn_by_sku[ $Variation->SKU ] ) ) {
                    $mpn = $cached_mpn_by_sku[ $Variation->SKU ];
                }
                // 2. no SKU match - same (non-MPN) attributes on eBay
                if ( $mpn === null && ! empty( $other_specs ) ) {
                    foreach ( $cached_with_mpn as $attrs ) {
                        $cached_other = $attrs;
                        unset( $cached_other['MPN'] );
                        if ( $cached_other == $other_specs ) { $mpn = $attrs['MPN']; break; }
                    }
                }
                // 3. a variation eBay doesn't have yet - every variation needs the MPN name (21916587)
                if ( $mpn === null && $mpn_follows_sku && $Variation->SKU ) {
                    $mpn = $Variation->SKU;
                }
                if ( $mpn === null ) {
                    if ( $DoesNotApplyText === '' ) $DoesNotApplyText = $this->getDoesNotApplyTextForSite();
                    $mpn = $DoesNotApplyText;
                }

                if ( ! $Variation->VariationSpecifics ) $Variation->setVariationSpecifics( new NameValueListArrayType() );
                $NameValueList = new NameValueListType();
                $NameValueList->setName( 'MPN' );
                $NameValueList->setValue( $mpn );
                $Variation->VariationSpecifics->addNameValueList( $NameValueList );
                $restored++;
            }

            if ( ! in_array( (string) $mpn, $mpn_values, true ) ) $mpn_values[] = (string) $mpn;
        }

        if ( ! $restored ) return $item; // MPN already sent for every variation (setting "Yes")

        // VariationSpecificsSet: add MPN, or complete the values of an existing MPN entry
        if ( ! $item->Variations->VariationSpecificsSet ) {
            $item->Variations->VariationSpecificsSet = new NameValueListArrayType();
        }
        $set_entry = null;
        if ( $item->Variations->VariationSpecificsSet->NameValueList ) {
            foreach ( $item->Variations->VariationSpecificsSet->NameValueList as $NameValueList ) {
                if ( $NameValueList->Name == 'MPN' ) { $set_entry = $NameValueList; break; }
            }
        }
        if ( ! $set_entry ) {
            $set_entry = new NameValueListType();
            $set_entry->setName( 'MPN' );
            $item->Variations->VariationSpecificsSet->addNameValueList( $set_entry );
        }
        $existing = $set_entry->Value ? (array) $set_entry->Value : array();
        foreach ( $mpn_values as $value ) {
            if ( ! in_array( $value, $existing, true ) ) { $set_entry->addValue( $value ); $existing[] = $value; }
        }

        // a name can't be both an item specific and a variation specific
        if ( $item->ItemSpecifics && $item->ItemSpecifics->NameValueList ) {
            $kept = array();
            foreach ( $item->ItemSpecifics->NameValueList as $NameValueList ) {
                if ( $NameValueList->Name == 'MPN' ) continue;
                $kept[] = $NameValueList;
            }
            $item->ItemSpecifics->NameValueList = $kept;
        }

        WPLE()->logger->info( "keepCachedMpnVariationSpecific: eBay holds MPN as a variation specific, sent it again for $restored variation(s)" );

        return $item;
	} // keepCachedMpnVariationSpecific()

	// An existing variation (same SKU) can't change any variation specific on eBay: neither a
	// value ('10' -> 'US 10', size map / renamed Woo term) nor drop a name (MPN under "Hide MPN for
	// variations") - eBay answers 21916664 / 21916585 (#78313). Source of truth is the cached,
	// eBay-confirmed state ($listing_item['variations']). For every outgoing variation whose SKU
	// is cached, each name that eBay holds AND that the outgoing variation also carries is sent with
	// eBay's value. Decisions on edge cases:
	//  - variations eBay doesn't have (new SKU, or no SKU): untouched.
	//  - a name eBay holds but the outgoing variation lacks: untouched here, except MPN which
	//    keepCachedMpnVariationSpecific() restores; other names are an axis rename, which
	//    fixRenamedVariationAxis() (#78287) handles - not undone here.
	//  - a name the outgoing variation carries but eBay doesn't hold: untouched (nothing to compare).
	//  - VariationSpecificsSet gets eBay's value added, and the replaced outgoing value removed
	//    when no variation uses it any more; Pictures sets with the replaced value are renamed.
	// called from ListingsModel::reviseItem(), before keepCachedMpnVariationSpecific()
    function keepCachedVariationSpecificValues( $item, $listing_item ) {

        $cached_variations = maybe_unserialize( $listing_item['variations'] );
        if ( empty( $cached_variations ) || ! is_array( $cached_variations ) ) return $item;
        if ( ! is_object( $item->Variations ) || ! $item->Variations->Variation ) return $item;

        $cached_by_sku = array();
        foreach ( $cached_variations as $var ) {
            if ( empty( $var['sku'] ) || empty( $var['variation_attributes'] ) || ! is_array( $var['variation_attributes'] ) ) continue;
            $cached_by_sku[ (string) $var['sku'] ] = $var['variation_attributes'];
        }
        if ( empty( $cached_by_sku ) ) return $item;

        $changes = array(); // name => [ outgoing value => eBay value ]
        $count   = 0;
        foreach ( $item->Variations->Variation as $Variation ) {
            if ( ! $Variation->SKU || ! isset( $cached_by_sku[ (string) $Variation->SKU ] ) ) continue;
            if ( ! $Variation->VariationSpecifics || ! $Variation->VariationSpecifics->NameValueList ) continue;
            $held = $cached_by_sku[ (string) $Variation->SKU ];
            foreach ( $Variation->VariationSpecifics->NameValueList as $spec ) {
                if ( ! isset( $held[ $spec->Name ] ) || $held[ $spec->Name ] === '' || is_array( $held[ $spec->Name ] ) ) continue;
                $out = is_array( $spec->Value ) ? reset( $spec->Value ) : $spec->Value;
                if ( (string) $out === (string) $held[ $spec->Name ] ) continue;
                $changes[ $spec->Name ][ (string) $out ] = (string) $held[ $spec->Name ];
                $spec->setValue( (string) $held[ $spec->Name ] );
                $count++;
            }
        }
        if ( ! $count ) return $item;

        // values still used by some variation, per name
        $used = array();
        foreach ( $item->Variations->Variation as $Variation ) {
            if ( ! $Variation->VariationSpecifics || ! $Variation->VariationSpecifics->NameValueList ) continue;
            foreach ( $Variation->VariationSpecifics->NameValueList as $spec ) {
                $v = is_array( $spec->Value ) ? reset( $spec->Value ) : $spec->Value;
                $used[ $spec->Name ][ (string) $v ] = true;
            }
        }

        $Set = $item->Variations->VariationSpecificsSet;
        if ( $Set && $Set->NameValueList ) {
            foreach ( $Set->NameValueList as $nv ) {
                if ( ! isset( $changes[ $nv->Name ] ) ) continue;
                $values = $nv->Value;
                if ( ! is_array( $values ) ) $values = ( $values === null || $values === '' ) ? array() : array( $values );
                $new = array();
                foreach ( $values as $value ) {
                    $value = (string) $value;
                    if ( isset( $changes[ $nv->Name ][ $value ] ) && empty( $used[ $nv->Name ][ $value ] ) ) $value = $changes[ $nv->Name ][ $value ];
                    if ( ! in_array( $value, $new, true ) ) $new[] = $value;
                }
                foreach ( $changes[ $nv->Name ] as $ebay_value ) {
                    if ( ! in_array( $ebay_value, $new, true ) ) $new[] = $ebay_value;
                }
                $nv->setValue( $new );
            }
        }

        $Pictures = $item->Variations->Pictures;
        if ( $Pictures ) {
            foreach ( ( is_array( $Pictures ) ? $Pictures : array( $Pictures ) ) as $Picture ) {
                if ( ! is_object( $Picture ) || ! isset( $changes[ $Picture->VariationSpecificName ] ) ) continue;
                $sets = $Picture->VariationSpecificPictureSet;
                if ( ! $sets ) continue;
                foreach ( ( is_array( $sets ) ? $sets : array( $sets ) ) as $PictureSet ) {
                    $value = (string) $PictureSet->VariationSpecificValue;
                    if ( isset( $changes[ $Picture->VariationSpecificName ][ $value ] ) && empty( $used[ $Picture->VariationSpecificName ][ $value ] ) ) {
                        $PictureSet->setVariationSpecificValue( $changes[ $Picture->VariationSpecificName ][ $value ] );
                    }
                }
            }
        }

        WPLE()->logger->info( "keepCachedVariationSpecificValues: sent the value eBay holds for $count variation specific(s) of existing SKUs" );

        return $item;
	} // keepCachedVariationSpecificValues()


    private function getDoesNotApplyTextForSite() {
        $text = '';
        if ( class_exists( 'WPLE_eBaySite' ) ) {
            $site = WPLE_eBaySite::getSiteObj( $this->site_id );
            if ( is_object( $site ) && ! empty( $site->DoesNotApplyText ) ) $text = $site->DoesNotApplyText;
        }
        return $text === '' ? 'Does not apply' : $text;
    }

    function checkIfVariationExistsInItem( $variation, $item ) {
        WPLE()->logger->info( 'checkIfVariationExistsInItem' );
    	$variation_attributes = $variation['variation_attributes'];

        // Decode URL-encoded attribute values (fixes issue with %c2%b2 encoding of ² character) #72430
        foreach ( $variation_attributes as $key => $value ) {
            $variation_attributes[ $key ] = rawurldecode( $value );
        }

        // loop existing item variations
        foreach ( $item->Variations->Variation as $Variation ) {
            $found_match = true;

            // compare variation SKU
            if ( ! empty( $variation['sku'] ) ) {
            	if ( $variation['sku'] == $Variation->SKU ) {
	                // WPLE()->logger->info('found matching variation by SKU: '.$Variation->SKU);
	                return true;
            	}
            }

            // compare variation attributes
        	foreach ($Variation->VariationSpecifics->NameValueList as $spec) {
        		$name = $spec->Name;
        		$val  = $spec->Value;
        		if ( $name == 'MPN' ) continue; // ignore virtual Item Specific 'MPN'
        		if ( isset( $variation_attributes[ $name ] ) ) {

        			if ( $variation_attributes[ $name ] == $val ) {
	                	// WPLE()->logger->info('found matching name value pair: '.print_r($spec,1) );
        				// $found_match = true;
        			} else {
        			    WPLE()->logger->info('variation spec value does not match with "'.$variation_attributes[ $name ].'": '.print_r($spec,1) );
        				$found_match = false;
        			}

        		} else {
                	WPLE()->logger->info('variation spec name does not exist "'.$name.'" does not exist in attributes: '.print_r($variation_attributes,1) );
    				$found_match = false;
        		}
        	}

            if ( $found_match ) {
                // WPLE()->logger->info('found matching variation by attributes: '.print_r($Variation->VariationSpecifics->NameValueList,1) );
                return true;
            }

        }

        return false;
    } // checkIfVariationExistsInItem()

	/**
	 * @param ItemType $item
	 * @param bool $reviseItem
	 *
	 * @return bool
	 */
	public function checkItem( ?ItemType $item = null, bool $reviseItem = false ) {
		$item = $item ?? $this->item;

		$success = true;
		$longMessage = '';
		$this->VariationsHaveStock = false;

		// check StartPrice, Quantity and SKU
		if ( is_object( $item->getVariations() ) ) {
			// item has variations

			$VariationsHaveStock = false;
			$VariationsSkuArray = array();
			$VariationsSkuAreUnique = true;
			$VariationsSkuMissing = false;
			$VariationsHaveMPNs = false;

			// check each variation
			foreach ($item->Variations->Variation as $var) {

				// StartPrice must be greater than 0
				if ( self::dbSafeFloatval( $var->StartPrice ) == 0 ) {
					$longMessage = __( 'Some variations seem to have no price.', 'wp-lister-for-ebay' );
					$success = false;
				}

				// Quantity must be greater than 0 - at least for one variation
				if ( intval($var->Quantity) > 0 ) $VariationsHaveStock = true;

				// SKUs must be unique - if present
				if ( ($var->SKU) != '' ) {
					if ( in_array( $var->SKU, $VariationsSkuArray )) {
						$VariationsSkuAreUnique = false;
					} else {
						$VariationsSkuArray[] = $var->SKU;
					}
				} else {
					$VariationsSkuMissing = true;
				}

				// VariationSpecifics values can't be longer than 65 characters
				foreach ($var->VariationSpecifics->NameValueList as $spec) {
					if ( self::mb_strlen( $spec->Value ) > 65 ) {
						$longMessage = __( 'eBay does not allow attribute values longer than 65 characters.', 'wp-lister-for-ebay' );
						$longMessage .= '<br>';
						$longMessage .= __( 'You need to shorten this value:', 'wp-lister-for-ebay' ) . ' <code>'.wple_esc_data( $spec->Value ).'</code>';
						$success = false;
					}
				}

				// check for MPNs in VariationSpecifics container
				// Only check if MPNs are enabled for variations
				$enable_mpn_for_variations = get_option( 'wplister_enable_mpn_and_isbn_fields', 2 ) == 1;
				if ( $enable_mpn_for_variations ) {
					foreach ($var->VariationSpecifics->NameValueList as $spec) {
						if ( $spec->Name == 'MPN' ) $VariationsHaveMPNs = true;
					}
				}

			}

			// fix missing MPNs in VariationSpecifics container - prevent Error: Missing name in name-value list. (21916587)
			// Only fix if MPNs are enabled for variations
			$enable_mpn_for_variations = get_option( 'wplister_enable_mpn_and_isbn_fields', 2 ) == 1;
			if ( $enable_mpn_for_variations && $VariationsHaveMPNs ) {

				$DoesNotApplyText = WPLE_eBaySite::getSiteObj( $this->site_id )->DoesNotApplyText;
				$DoesNotApplyText = empty( $DoesNotApplyText ) ? 'Does not apply' : $DoesNotApplyText;

				foreach ($item->Variations->Variation as &$var) {

					$thisVariationHasMPN = false;
					foreach ($var->VariationSpecifics->NameValueList as $spec) {
						if ( $spec->Name == 'MPN' ) $thisVariationHasMPN = true;
					}

					if ( ! $thisVariationHasMPN ) {

			            $NameValueList = new NameValueListType();
		    	    	$NameValueList->setName ( 'MPN' );
		        		$NameValueList->setValue( $DoesNotApplyText );
			        	$var->VariationSpecifics->addNameValueList( $NameValueList );

						$longMessage = __( 'Only some variations have MPNs.', 'wp-lister-for-ebay' );
						$longMessage .= '<br>';
						$longMessage .= __( 'To prevent listing errors, missing MPNs have been filled in with "Does not apply".', 'wp-lister-for-ebay' );
					}
				}
			}

			if ( ! $VariationsSkuAreUnique ) {
				foreach ($item->Variations->Variation as &$var) {
					$var->SKU = '';
				}
				$longMessage = __( 'You are using the same SKU for more than one variations which is not allowed by eBay.', 'wp-lister-for-ebay' );
				$longMessage .= '<br>';
				$longMessage .= __( 'To circumvent this issue, your item will be listed without SKU.', 'wp-lister-for-ebay' );
				// $success = false;
			}

			if ( $VariationsSkuMissing ) {
				$longMessage = __( 'Some variations are missing a SKU.', 'wp-lister-for-ebay' );
				$longMessage .= '<br>';
				$longMessage .= __( 'It is required to assign a unique SKU to each variation to prevent issues syncing sales.', 'wp-lister-for-ebay' );
				// $success = false;
			}

			if ( ! $VariationsHaveStock && ! $reviseItem && ! \ListingsModel::thisAccountUsesOutOfStockControl( $this->account_id ) ) {
				$longMessage = __( 'None of these variations are in stock.', 'wp-lister-for-ebay' );
				// say how to get past it
				$longMessage .= '<br>';
				$longMessage .= __( 'To list it anyway, do one of these: add stock to at least one variation in WooCommerce, set a custom Quantity in the listing profile, or turn on Out Of Stock Control in your eBay account preferences on eBay and then refresh the account in WP-Lister.', 'wp-lister-for-ebay' );
				$success = false;
			}

			// make this info available to reviseItem()
			$this->VariationsHaveStock = $VariationsHaveStock;

		} else {
			// item has no variations

			// StartPrice must be greater than 0
			if ( self::dbSafeFloatval( $item->StartPrice->value ) == 0 ) {
				$longMessage = __( 'Price can not be zero.', 'wp-lister-for-ebay' );
				$success = false;
			}

			// check minimum start price if found
			// $min_prices = get_option( 'wplister_MinListingStartPrices', array() );
			$min_prices = $this->site_id ? maybe_unserialize( WPLE_eBaySite::getSiteObj( $this->site_id )->MinListingStartPrices ) : array();
			if ( ! is_array($min_prices) ) $min_prices = array();

			$listing_type = $item->ListingType ?? 'FixedPriceItem';
			if ( isset( $min_prices[ $listing_type ] ) ) {
				$min_price = $min_prices[ $listing_type ];
				if ( $item->StartPrice->value < $min_price ) {
					$longMessage = sprintf( __( 'eBay requires a minimum price of %s for this listing type.', 'wp-lister-for-ebay' ), $min_price );
					$success = false;
				}
			}

		}


		// check if any required item specifics are missing
		$primary_category_id = $item->PrimaryCategory->CategoryID;
		$specifics           = EbayCategoriesModel::getItemSpecificsForCategory( $primary_category_id, $this->site_id, $this->account_id );

		foreach ( $specifics as $req_spec ) {

			// skip non-required specs
			if ( ! $req_spec->MinValues ) continue;

			// skip if Name already exists in ItemSpecifics
			if ( is_object( $item->ItemSpecifics ) && self::thisNameExistsInNameValueList( $req_spec->Name, $item->ItemSpecifics->NameValueList ) ) {
				continue;
			}

			// skip if Name already exists in VariationSpecificsSet
			if ( is_object( $item->Variations ) ) {
				$VariationSpecificsSet = $item->Variations->getVariationSpecificsSet();
				if ( self::thisNameExistsInNameValueList( $req_spec->Name, $VariationSpecificsSet->NameValueList ) ) {
					continue;
				}
			}

			$DoesNotApplyText = WPLE_eBaySite::getSiteObj( $this->site_id )->DoesNotApplyText;
			$DoesNotApplyText = empty( $DoesNotApplyText ) ? 'Does not apply' : $DoesNotApplyText;

			// // add missing item specifics
			$NameValueList = new NameValueListType();
			$NameValueList->setName ( $req_spec->Name  );
			$NameValueList->setValue( $DoesNotApplyText );

            if ( ! $item->ItemSpecifics ) {
                // new ItemSpecifics
                $item->ItemSpecifics = new NameValueListArrayType();
            }

			$item->ItemSpecifics->addNameValueList( $NameValueList );

			wple_show_message( '<b>Note:</b> Missing item specifics <b>'.wple_esc_data( $req_spec->Name ).'</b> was set to "'.wple_esc_data( $DoesNotApplyText ).'" in order to prevent listing errors.', 'warn' );
		}

		// check if any item specific have more values than allowed
		foreach ( $specifics as $req_spec ) {

			// skip specs without limit
			if ( ! $req_spec->MaxValues ) continue;

			// count values for this item specific
			$number_of_values = self::countValuesForNameInNameValueList( $req_spec->Name, $item->ItemSpecifics->NameValueList );
			if ( $number_of_values <= $req_spec->MaxValues ) continue;

			// remove additional values from item specific
			for ( $i=0; $i < sizeof( $item->ItemSpecifics->NameValueList ); $i++ ) {
				if ( $item->ItemSpecifics->NameValueList[ $i ]->Name != $req_spec->Name ) continue;
				$values_array =	$item->ItemSpecifics->NameValueList[ $i ]->Value;
				$item->ItemSpecifics->NameValueList[ $i ]->Value = is_array( $values_array ) ? reset( $values_array ) : $values_array;
			}

			wple_show_message( '<b>Note:</b> The item specifics <b>'.wple_esc_data( $req_spec->Name ).'</b> has '.$number_of_values.' values, but eBay allows only '.$req_spec->MaxValues.' value(s).<br>In order to prevent listing errors, additional values will be omitted.', 'warn' );
		}

		// eBay's size-standardisation enforcement (Apparel/Footwear; FR/IT/ES since 2026-08-31,
		// DE/UK/CA since 2026-09-08, AU 2026-09-15, US 2026-09-22) rejects values that are not on
		// its own recommended-values list for size-family aspects - even though the aspect itself
		// reports SelectionMode=FREE_TEXT (measured live for UK Shoe Size / DE Groesse, #77327,
		// #77400: eBay validates submitted values against its recommended list independently of
		// aspectMode). So this has to be a value denylist, not an aspectMode check - and it has to
		// run here, AFTER buildItemSpecifics()/buildVariations() and AFTER the required-item-specifics
		// filler above, because that filler would otherwise stamp a doomed "Does not apply" into a
		// size aspect that has no such value on eBay's list (the exact trap that produced #77327:
		// a self-typed Tagify tag survives because enforceWhitelist is disabled by design).
		// Runs for both AddItem and ReviseItem (checkItem() is called from both in ListingsModel),
		// which also covers the automatic background revise queued by queueChangedListings() /
		// wple_do_background_revise_items() whenever a sale marks a listing "changed" - not just
		// the manual Revise button or the profile editor.
		// The generic "no real answer" values (Does not apply / N/A / ...) are only rejected inside
		// eBay's Apparel/Footwear tree, where the standardisation actually applies. Everywhere else
		// eBay accepts them - and the required-item-specifics filler a few lines above stamps exactly
		// those values into empty required aspects, so an ungated denylist makes WPLE block listings
		// it broke itself (measured on the shipped 3.8.13 bytes, 2026-09-12: Screen Size / Ring Size
		// / Wheel Size / Band Size = "Does not apply" were rejected although eBay accepts them there).
		// When the category tree is not available locally the gate fails OPEN - worst case the seller
		// sees eBay's own error, which is the pre-3.8.13 status quo, never a listing blocked that eBay
		// would have accepted. The real placeholders ("Multiple sizes" & co, the measured #77327 case)
		// are never a valid size in any category and stay global.
		$bad_size_aspects    = array();
		$invalid_size_values = self::getSizeAspectInvalidValues( $this->site_id );
		$apparel_only_values = self::getSizeAspectApparelOnlyValues( $this->site_id );
		$is_apparel_category = EbayCategoriesModel::isApparelOrFootwearCategory( $primary_category_id, $this->site_id );

		$scan_for_bad_size_values = function ( $name_value_list ) use ( &$bad_size_aspects, $invalid_size_values, $apparel_only_values, $is_apparel_category ) {
			if ( ! is_array( $name_value_list ) ) return;
			foreach ( $name_value_list as $nvl ) {
				if ( ! self::isSizeFamilyAspectName( $nvl->Name ) ) continue;
				$values = is_array( $nvl->Value ) ? $nvl->Value : array( $nvl->Value );
				foreach ( $values as $value ) {
					$value_key = strtolower( trim( (string) $value ) );
					if ( ! in_array( $value_key, $invalid_size_values, true ) ) continue;
					if ( ! $is_apparel_category && in_array( $value_key, $apparel_only_values, true ) ) continue;
					$bad_size_aspects[ $nvl->Name ] = $value;
				}
			}
		};

		if ( $item->ItemSpecifics ) {
			$scan_for_bad_size_values( $item->ItemSpecifics->NameValueList );
		}

		if ( is_object( $item->Variations ) ) {
			$VariationSpecificsSet = $item->Variations->getVariationSpecificsSet();
			if ( is_object( $VariationSpecificsSet ) ) {
				$scan_for_bad_size_values( $VariationSpecificsSet->NameValueList );
			}
			foreach ( (array) $item->Variations->Variation as $var ) {
				if ( is_object( $var->VariationSpecifics ) ) {
					$scan_for_bad_size_values( $var->VariationSpecifics->NameValueList );
				}
			}
		}

		if ( ! empty( $bad_size_aspects ) ) {
			$bad_pairs = array();
			foreach ( $bad_size_aspects as $aspect_name => $bad_value ) {
				$bad_pairs[] = '<b>' . wple_esc_data( $aspect_name ) . '</b> = "' . wple_esc_data( $bad_value ) . '"';
			}

			$longMessage  = __( 'eBay will reject this listing because of a placeholder size value.', 'wp-lister-for-ebay' );
			$longMessage .= '<br>' . sprintf(
				__( 'This item specific is set to a placeholder instead of a real size: %s.', 'wp-lister-for-ebay' ),
				implode( ', ', $bad_pairs )
			);
			$longMessage .= '<br>' . __( 'eBay is now enforcing standardised size values for Apparel/Footwear listings and blocks anything not on its recommended list. Edit the Item Specifics on the profile or product and replace the placeholder with an actual size.', 'wp-lister-for-ebay' );
			$success = false;
		}


		// ItemSpecifics values can't be longer than 65 characters
		if ( $item->ItemSpecifics ) foreach ( $item->ItemSpecifics->NameValueList as $spec ) {
			$values = is_array( $spec->Value ) ? $spec->Value : array( $spec->Value );
			foreach ($values as $value) {
				if ( self::mb_strlen( $value ) > 65 ) {
					$longMessage = __( 'eBay does not allow attribute values longer than 65 characters.', 'wp-lister-for-ebay' );
					$longMessage .= '<br>';
					$longMessage .= __( 'You need to shorten this value:', 'wp-lister-for-ebay' ) . ' <code>'.wple_esc_data( $value ).'</code>';
					$success = false;
				}
			}
		}

		// PrimaryCategory->CategoryID must be greater than 0
		if ( intval( @$item->PrimaryCategory->CategoryID ) == 0 ) {
			$longMessage = __( 'There has been no primary category assigned.', 'wp-lister-for-ebay' );
			$success = false;
		}

		// check for main image
		// A filter on wple_filter_listing_item may drop PictureDetails on a revise on purpose,
		// so eBay keeps the pictures already on the listing. buildImages() always assigns a
		// PictureDetailsType, so a missing container can only come from 3rd party code and is
		// deliberate - an empty container (no image in WooCommerce) still has to be caught. #77239
		$pictures_omitted_on_purpose = $reviseItem && ! is_object( $item->getPictureDetails() );

		if ( ! $pictures_omitted_on_purpose && trim( @$item->PictureDetails->PictureURL[0] ) == '' ) {
			$longMessage = __( 'You need to add at least one image to your product.', 'wp-lister-for-ebay' );
			$success = false;
		}

		// #78005: a non-revise listing must never be published with an empty description - e.g.
		// after its assigned template folder went missing. Omitting the description is only a
		// safe fix on revise (see the guard in buildItem()); here there is no live listing to
		// protect, so refuse to publish instead.
		if ( ! $reviseItem ) {
			$desc            = $item->getDescription();
			$desc_is_empty   = trim( strip_tags( (string) $desc ) ) === ''
				&& ! preg_match( '#<(img|iframe|video|audio|embed|object|source|svg|picture)\b#i', (string) $desc );
			if ( $desc_is_empty ) {
				$longMessage = __( 'The listing description is empty. This usually means the assigned template could not be found - please check your template settings.', 'wp-lister-for-ebay' );
				$success     = false;
			}
		}

		// remove ReservedPrice on fixed price items
		if ( $item->getReservePrice() && $item->getListingType() == 'FixedPriceItem' ) {
			$item->setReservePrice( null );
			$longMessage = __( 'Reserve price does not apply to fixed price listings.', 'wp-lister-for-ebay' );
			// $success = false;
		}

		// omit price and shipping cost when revising an item with promotional sale enabled
		if ( $reviseItem && ListingsModel::thisListingHasPromotionalSale( $this->listing_id ) ) {
			$item->setStartPrice( null );
			$item->setShippingDetails( null );
			wple_show_message( __( 'Price and shipping were omitted since this item has promotional sale enabled.', 'wp-lister-for-ebay' ), 'info' );
		}

		if ( ! $success ) {
			if ( (!defined('DOING_AJAX') || !DOING_AJAX ) && (!defined('DOING_CRON') || !DOING_CRON ) ) {
			//if ( ! DOING_AJAX && ! DOING_CRON ) {
				wple_show_message( $longMessage, 'error', ['persistent' => true] );
			}
		} elseif ( ( $longMessage != '' ) ) {
			wple_show_message( $longMessage, 'warn' );
		}

		$htmlMsg  = '<div id="message" class="error" style="display:block !important;"><p>';
		$htmlMsg .= '<b>' . 'This item did not pass the validation check' . ':</b>';
		$htmlMsg .= '<br>' . $longMessage . '';
		$htmlMsg .= '</p></div>';

		// save error as array of objects
		$errorObj = new stdClass();
		$errorObj->SeverityCode = 'Validation';
		$errorObj->ErrorCode 	= '42';
		$errorObj->ShortMessage = $longMessage;
		$errorObj->LongMessage 	= $longMessage;
		$errorObj->HtmlMessage 	= $htmlMsg;
		$errors = array( $errorObj );

		// save results as local property
		$this->result = new stdClass();
		$this->result->success = $success;
		$this->result->errors  = $errors;

		return $success;

	} /* end of checkItem() */

	/**
	 * Whether an item specific / aspect name belongs to eBay's size-standardisation family
	 * (Size, UK/US/EU/AU Shoe Size, Groesse, Taille, Pointure, Talla, Taglia, ...). A substring
	 * match rather than an exact name list, so category-specific variants (e.g. "Ring Size",
	 * "Shoe Size (UK)") are covered without needing every marketplace's literal aspect name.
	 * #77327 / eBay size-standardisation enforcement (FR/IT/ES 2026-08-31, DE/UK/CA 2026-09-08,
	 * AU 2026-09-15, US 2026-09-22).
	 *
	 * @param string $name
	 * @return bool
	 */
	static public function isSizeFamilyAspectName( $name ) {
		$name = strtolower( (string) $name );
		if ( $name === '' ) return false;

		$needles = apply_filters( 'wple_size_aspect_name_needles', array(
			'size', 'größe', 'grösse', 'taille', 'pointure', 'talla', 'taglia',
			// eBay IT does not call a shoe size "Taglia" - the aspect is named
			// "Numero di scarpa EU/UK/US", which carries none of the needles above and
			// therefore walked straight past this gate (#77887: error 21920468 on a
			// ReviseFixedPriceItem, 2026-11-05 11:16Z, category 45333 / site Italy).
			'numero di scarpa',
		) );

		foreach ( (array) $needles as $needle ) {
			$needle = strtolower( (string) $needle );
			if ( $needle !== '' && false !== strpos( $name, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Known-bad literal values that are never real size values but can end up in a size
	 * aspect - either typed by the seller (Tagify's enforceWhitelist is deliberately disabled,
	 * see views/profile/edit_item_specifics.php:335/352) or stamped in by our own
	 * required-item-specifics filler in checkItem() above, which has no way to know a size
	 * aspect's "FREE_TEXT" SelectionMode is validated against a recommended-values list on
	 * eBay's side regardless. "Multiple sizes" is confirmed live (HelpScout #77327, eBay error
	 * 21920468 "Enter a valid value for UK Shoe Size"); the rest are the same
	 * no-real-answer family and are here defensively.
	 *
	 * @return string[] lowercased
	 */
	static public function getSizeAspectInvalidValues( $site_id = null ) {
		$values = array(
			// real placeholders - never a valid size in ANY category, rejected everywhere
			'multiple sizes',
			'multiple size',
			'various sizes',
			'various',
			'assorted',
			'assorted sizes',
			'mixed sizes',
		);

		// generic "no real answer" values - only rejected inside Apparel/Footwear,
		// see getSizeAspectApparelOnlyValues() and the gate in checkItem()
		foreach ( self::getSizeAspectApparelOnlyValues( $site_id ) as $generic ) {
			if ( ! in_array( $generic, $values, true ) ) $values[] = $generic;
		}

		return array_map( 'strtolower', apply_filters( 'wple_size_aspect_invalid_values', $values ) );
	}

	/**
	 * The subset of getSizeAspectInvalidValues() that is only rejected inside eBay's
	 * Apparel/Footwear tree. These are generic "no real answer" values, not size placeholders:
	 * outside Apparel/Footwear eBay accepts them in size-family aspects (Screen Size, Ring Size,
	 * Wheel Size, Band Size ...), and our own required-item-specifics filler in checkItem()
	 * stamps them in there itself - so rejecting them globally would have WPLE block listings
	 * it filled in itself (measured on the shipped 3.8.13 bytes, 2026-09-12).
	 *
	 * The site's own DoesNotApplyText is included because that is literally the value the filler
	 * writes, and it is localised per site (ProductIdentifierUnavailableText, see
	 * EbayShippingModel::fetchDoesNotApplyText()) - the English literal below does not cover
	 * DE/FR/IT/ES, which are the sites where eBay's size enforcement started first.
	 *
	 * @param int|string|null $site_id
	 * @return string[] lowercased
	 */
	static public function getSizeAspectApparelOnlyValues( $site_id = null ) {
		$values = array(
			'does not apply',
			'n/a',
			'not applicable',
			'see description',
			'tbd',
		);

		if ( $site_id !== null && $site_id !== false && $site_id !== '' ) {
			$site = WPLE_eBaySite::getSiteObj( $site_id );
			if ( is_object( $site ) && ! empty( $site->DoesNotApplyText ) ) {
				$values[] = $site->DoesNotApplyText;
			}
		}

		$values = apply_filters( 'wple_size_aspect_apparel_only_values', $values, $site_id );

		return array_map( function( $value ) {
			return strtolower( trim( (string) $value ) );
		}, (array) $values );
	}


	static public function thisNameExistsInNameValueList( $name, $NameValueList ) {
		if ( ! is_array( $NameValueList ) ) return false;
		foreach ( $NameValueList as $listitem ) {
		    // test the natural and lowercased name for a match #46778
			if ( $listitem->Name == $name || strtolower( $listitem->Name ) == strtolower( $name ) ) {
				// name exists, check value
				if ( is_array( $listitem->Value ) ) {
					if ( ! $listitem->Value[0]  &&  $listitem->Value[0] !== '0' ) return false;
				} else {
					if ( ! $listitem->Value     &&  $listitem->Value    !== '0' ) return false;
				}
				return true;
			}
		}
		return false;
	}

	static public function countValuesForNameInNameValueList( $name, $NameValueList ) {
		foreach ( $NameValueList as $listitem ) {
			if ( $listitem->Name == $name ) {
				// name found, count array values
				if ( is_array( $listitem->Value ) ) {
					return sizeof( $listitem->Value );
				} else {
					return 1;
				}
			}
		}
		return false;
	}


	public function getDynamicShipping( $price, $post_id ) {

		// return price if no mapping
		if ( ! substr( $price, 0, 1 ) == '[' ) return self::dbSafeFloatval($price);

		// split values list
		$values = substr( $price, 1, -1 );
		$values = explode( '|', $values );

		// first item is mode
		$mode = array_shift($values);


		// weight mode
		if ( $mode == 'weight' ) {

			$product_weight = ProductWrapper::getWeight( $post_id );
			foreach ($values as $val) {
				list( $limit, $price ) = explode(':', $val);
				if ( $product_weight >= $limit) $shipping_cost = $price;
			}
			return self::dbSafeFloatval($shipping_cost);
		}

		// convert '0.00' to '0' - ebay api doesn't like '0.00'
		if ( $price == 0 ) $price = '0';

		return self::dbSafeFloatval($price);

	}

	// this version of floatval() makes sure to use decimal points, no matter what locale is set for PHP
	static public function dbSafeFloatval( $value ) {
		// WPLE()->logger->info('dbSafeFloatval()  IN: '.$value);

		// set locale to use C style floats for numeric calculations
		setlocale( LC_NUMERIC, 'C' );
		$value = floatval( $value );

		// WPLE()->logger->info('dbSafeFloatval() OUT: '.$value);
	    return $value;
	}


	static public function prepareTitleAsHTML( $title ) {

		WPLE()->logger->debug('prepareTitleAsHTML()  in: ' . $title );
		$title = htmlentities( strip_tags( $title ), ENT_QUOTES, 'UTF-8', false );
		WPLE()->logger->debug('prepareTitleAsHTML() out: ' . $title );
		return $title;
	}


	public function prepareTitle( $title ) {

		WPLE()->logger->info('prepareTitle()  in: ' . $title );
		$title = html_entity_decode( strip_tags( $title ), ENT_QUOTES, 'UTF-8' );

        // limit item title to 80 characters
        // Except when the title contains [:] which means the title contains translations so it's meant to be really long
        if ( $this->mb_strlen($title) > 80 && false === strpos( $title, '[:]' ) ) {
            $use_ellipsis = apply_filters_deprecated( 'wplister_use_title_ellipsis', array(true), '2.8.4', 'wple_use_title_ellipsis' );
            $use_ellipsis = apply_filters( 'wple_use_title_ellipsis', $use_ellipsis );
            if (  $use_ellipsis === true ) {
                $title = self::mb_substr( $title, 0, 77 ) . '...';
            } else {
                $title = self::mb_substr( $title, 0, 80 );
            }

        }

        // remove control characters disallowed in XML (like 0x1f)
        $title = preg_replace('/[[:cntrl:]]/i', '', $title);

		WPLE()->logger->info('prepareTitle() out: ' . $title );
		return $title;
	}

	/**
	 * TODO Convert to use the new Listing class
	 * @param $id
	 * @param $ItemObj
	 * @param $preview
	 *
	 * @return array|string|string[]|null
	 */
	public function getFinalHTML( $id, $ItemObj, $preview = false ) {

		// get item data
		$listing = new Listing( $id );

		// load template
		$template = new TemplatesModel( $listing->getTemplate() );
		$html = $template->processItem( $listing, $ItemObj, $preview );

		// strip invalid XML characters
		$html = $this->stripInvalidXml( $html );

		// run through the description blacklist
        $html = $this->stripBlacklistedWords( $html );

		// remove all <script> tags as well #47376
        $html = preg_replace('#<script(.*?)>(.*?)</script>#is', '', $html);

		// return html
		return $html;
	}

	public function getPreviewHTML( $template_id, $id = false ) {

		// get item data
		if ( $id ) {
			$listing = new Listing( $id );
		} else {
			$listing = WPLE_ListingQueryHelper::getItemForPreview();
		}
		if ( ! $listing ) {
			return '<div style="text-align:center; margin-top:5em;">You need to prepare at least one listing in order to preview a listing template.</div>';
		}

		// use latest post_content from product - moved to TemplatesModel
		// $post = get_post( $item['post_id'] );
		// if ( ! empty($post->post_content) ) $item['post_content'] = $post->post_content;

		// load template
		if ( ! $template_id ) {
			$template_id = $listing->getTemplate();
		}

		$template = new TemplatesModel( $template_id );
		$html = $template->processItem( $listing, false, true );

		// return html
		return $html;
	}

	/**
	 * @param $post_id
	 * @param $allow_https
	 * @param $checking_parent
	 * @depecated Use \WPLab\Ebay\Listings\Listing::getPrimaryImage() instead
	 * @return string
	 */
	public function getProductMainImageURL( $post_id, $allow_https = false, $checking_parent = false ) {

		// check if custom post meta field '_ebay_gallery_image_url' exists
		if ( get_post_meta( $post_id, '_ebay_gallery_image_url', true ) ) {
			return wple_normalize_url( get_post_meta( $post_id, '_ebay_gallery_image_url', true ), $allow_https );
		}
		// check if custom post meta field 'ebay_image_url' exists
		if ( get_post_meta( $post_id, 'ebay_image_url', true ) ) {
			return wple_normalize_url( get_post_meta( $post_id, 'ebay_image_url', true ), $allow_https );
		}

		// get main product image (post thumbnail)
		$image_url = ProductWrapper::getImageURL( $post_id );

		// check if featured image comes from nextgen gallery
		if ( $this->is_plugin_active('nextgen-gallery/nggallery.php') ) {
			$thumbnail_id = get_post_meta($post_id, '_thumbnail_id', true);
			if ( 'ngg' == substr($thumbnail_id, 0, 3) ) {
				$imageID   = str_replace('ngg-', '', $thumbnail_id);
				$picture   = nggdb::find_image($imageID);
				$image_url = $picture->imageURL;
				WPLE()->logger->info( "NGG - image_url: " . print_r($image_url,1) );
			}
		}

		// check for the WP Intense External Images plugin #30840
		if ( function_exists( 'ei_get_external_image' ) ) {
            $image_url = ei_get_external_image( $post_id );
        }

		// filter image_url hook
		$image_url = apply_filters_deprecated( 'wplister_get_product_main_image', array($image_url, $post_id), '2.8.4', 'wple_get_product_main_image' );
		$image_url = apply_filters( 'wple_get_product_main_image', $image_url, $post_id );

		// if no main image found, check parent product
		if ( ( $image_url == '' ) && ( ! $checking_parent ) ) {
			$post      = get_post( $post_id );
			$parent_id = isset( $post->post_parent ) ? $post->post_parent : false;
			if ( $parent_id ) {
				return $this->getProductMainImageURL( $parent_id, $allow_https, true );
			}
		}

		// ebay doesn't accept https - only http and ftp
		$image_url = wple_normalize_url( $image_url, $allow_https );

		WPLE()->logger->debug( "getProductMainImageURL( $post_id $allow_https ) returned: " . print_r($image_url,1) );
		return $image_url;

	} // getProductMainImageURL()

	/**
	 * @param $id
	 * @param $allow_https
	 * @depecated Use \WPLab\Ebay\Listings\Listing::getImages() instead
	 * @return mixed|null
	 */
	public function getProductImagesURL( $id, $allow_https = false ) {
		global $wpdb;

		if ( version_compare( WC_VERSION, '3.0', '>=' ) ) {
            $product = wc_get_product( $id );
            $results = $product ? $product->get_gallery_image_ids() : array();
        } else {
            $results = $wpdb->get_col( $wpdb->prepare(" 
			SELECT id 
			FROM {$wpdb->prefix}posts
			WHERE post_type = 'attachment' 
			  AND post_parent = %s
			ORDER BY menu_order
		", $id ) );
        }

		WPLE()->logger->debug( "getProductImagesURL( $id ) : " . print_r($results,1) );
        #echo "<pre>";print_r($results);echo"</pre>";#die();

		// fetch images using default size
		$size = get_option( 'wplister_default_image_size', 'full' );

		$images = array();
		foreach($results as $row) {
            $url = wp_get_attachment_url( $row );
            // $url = $row->guid ? $row->guid : wp_get_attachment_url( $row->id ); // disabled due to SSL issues #19164
			$images[] = $url;
		}

		// support for WooCommerce 2.0 Product Gallery
		if ( get_option( 'wplister_wc2_gallery_fallback','none' ) == 'none' ) $images = array(); // discard images if fallback is disabled

		// H.Nieri : Check if _ebay_image_gallery meta field exists and set $product_image_gallery if _ebay_image_gallery field exists
		$product_image_gallery = get_post_meta( $id, '_ebay_image_gallery', true );
		if ( empty ( $product_image_gallery ) )
			$product_image_gallery = get_post_meta( $id, '_product_image_gallery', true );

		// use parent product for single (split) variation
		if ( ProductWrapper::isSingleVariation( $id ) ) {
			$parent_id = ProductWrapper::getVariationParent( $id );

            // H.Nieri : Check if _ebay_image_gallery meta field exists and set $product_image_gallery if _ebay_image_gallery field exists
            $product_image_gallery = get_post_meta( $parent_id, '_ebay_image_gallery', true );
            if ( empty ( $product_image_gallery ) )
                $product_image_gallery = get_post_meta( $parent_id, '_product_image_gallery', true );

            // check for additional variation images - every variation gallery source in one place:
            // AVI extension, WooThumbs, RTWPVG and WooCommerce's native variation gallery #74509 #78119
            $variation_main_image = ProductWrapper::getImageURL( $id );
            if ( empty( $variation_main_image ) ) $variation_main_image = $this->getProductMainImageURL( $id, $allow_https );
            $variation_gallery    = ProductWrapper::getVariationGalleryImageURLs( $id, array( wple_encode_url( $variation_main_image ) ) );

            if ( ! empty( $variation_gallery ) ) {
            	// Unset the $product_image_gallery and use the additional variation images instead #44939
            	if ( apply_filters( 'wple_exclusive_split_variation_gallery', true ) ) {
            		// clear the image gallery so the main product gallery doesn't get included in the split variation's
            		$product_image_gallery = array();
            		$images = array(); // #78119: native gallery URLs may already be in $images; the variation image goes first
            	} else {
            		// merge gallery with the parent product
            		$product_image_gallery = implode( ',', ProductWrapper::getVariationGalleryImageIDs( $id ) ) .','. $product_image_gallery;
            	}

            	// use the main variation image as the first/primary image
            	if ( $variation_main_image && ! in_array( $variation_main_image, $images ) ) $images[] = $variation_main_image;
            	foreach ( $variation_gallery as $image_url ) {
            		if ( in_array( $image_url, $images ) ) continue;
            		$images[] = $image_url;
            		WPLE()->logger->info( "found additional variation image: ".$image_url );
            	}
            }
		}

		if ( $product_image_gallery ) {

			// build clean array with main image as first item
			$images = array();
			$images[] = $this->getProductMainImageURL( $id, $allow_https );

			$image_ids = explode(',', $product_image_gallery );
			foreach ( $image_ids as $image_id ) {
	            $url = wp_get_attachment_url( $image_id );
				if ( $url && ! in_array($url, $images) ) $images[] = $url;
			}

			WPLE()->logger->info( "found WC2 product gallery images for product #$id " . print_r($images,1) );
		}

		$product_images = array();
		foreach( $images as $imageurl ) {
			$product_images[] = wple_normalize_url( $imageurl, $allow_https );
		}

		// call wplister_product_images filter
		// hook into this from your WP theme's functions.php - this won't work in listing templates!
		$product_images = apply_filters_deprecated( 'wplister_product_images', array($product_images, $id), '2.8.4', 'wple_product_images' );
		$product_images = apply_filters( 'wple_product_images', $product_images, $id );

		WPLE()->logger->debug( "getProductImagesURL( $id $allow_https ) returned: " . print_r($product_images,1) );
		return $product_images;
	} // getProductImagesURL()


	/**
     * @deprecated 2.0.43 Misleading name
     * @see ItemBuilderModel::normalizeUrl()
     */
	function removeHttpsFromUrl( $url, $allow_https = false ) {
	    return wple_normalize_url( $url, $allow_https );
	}

    /**
     * Fix content URLs and convert to HTTPS if necessary
     *
     * @param string    $url
     * @param bool      $allow_https
     *
     * @return string
     */
	function normalizeUrl( $url, $allow_https = false ) {
		_deprecated_function( 'ItemBuilderModel::normalizeUrl', '3.6', 'wple_normalize_url');
        return wple_normalize_url( $url, $allow_https );
    }

	// encode special characters and spaces for PictureURL
	function encodeUrl( $url ) {
		_deprecated_function( 'ItemBuilderModel::encodeUrl', '3.6', 'wple_encode_url');
		return wple_encode_url( $url );
	}

	// Removes invalid XML characters
	// Not all valid utf-8 characters are allowed in XML documents. For XML 1.0 the standard says:
	// Char ::= #x9 | #xA | #xD | [#x20-#xD7FF] | [#xE000-#xFFFD] | [#x10000-#x10FFFF]
	function stripInvalidXml( $value ) {
	    $ret = "";
//	    $current;
	    if (empty($value))
	        return $ret;

	    $length = strlen($value);
	    for ($i=0; $i < $length; $i++) {

	        $current = ord($value[$i]);
	        if (($current == 0x9) ||
	            ($current == 0xA) ||
	            ($current == 0xD) ||
	            (($current >= 0x20) && ($current <= 0xD7FF)) ||
	            (($current >= 0xE000) && ($current <= 0xFFFD)) ||
	            (($current >= 0x10000) && ($current <= 0x10FFFF))) {

	            $ret .= chr($current);

	        } else {

	            $ret .= " ";

	        }
	    }

	    return $ret;
	} // stripInvalidXml()

    public function stripBlacklistedWords( $html ) {
	    $blacklist = get_option( 'wplister_description_blacklist', '' );

	    // fix newlines
        $blacklist = str_replace( "\r\n", "\n", $blacklist );
        $blacklist = str_replace( "\n\n", "\n", $blacklist );

        $lines = explode( "\n", $blacklist );

        $html = str_ireplace( $lines, '', $html );
        return $html;
    }

    /**
     * Get the price for a variation being deleted, with comprehensive fallback logic
     * 
     * @param array $var Variation data from cache
     * @return float|string The price to use for deletion
     */
    private function getVariationPriceForDeletion( $var ) {
        $start_price = $var['price'];
        
        // Helper function to apply profile pricing only if price is valid
        $applyProfilePricing = function( $price ) {
            return !empty($price) && $price > 0 
                ? ListingsModel::applyProfilePrice( $price, $this->profile_details['start_price'] )
                : $price;
        };
        
        // Step 1: Try cached price
        if ( !empty($start_price) && $start_price > 0 ) {
            return $applyProfilePricing( $start_price );
        }
        
        // Step 2: Try WooCommerce variation price using post_id
        if ( isset($var['post_id']) ) {
            $variation_product = wc_get_product($var['post_id']);
            if ( $variation_product && is_a($variation_product, 'WC_Product_Variation') ) {
                $start_price = $variation_product->get_price();
                if ( !empty($start_price) && $start_price > 0 ) {
                    return $applyProfilePricing( $start_price );
                }
            }
        }
        
        // Step 3: Handle custom eBay start price if available
        if ( get_option( 'wplister_enable_custom_product_prices', 1 ) && isset($var['post_id']) ) {
            $product_start_price = get_post_meta( $var['post_id'], '_ebay_start_price', true );
            if ( $product_start_price ) {
                if ( 0 == get_option( 'wplister_apply_profile_to_ebay_price', 0 ) ) {
                    $start_price = wc_format_decimal( $product_start_price );
                } else {
                    $start_price = $applyProfilePricing( wc_format_decimal( $product_start_price ) );
                }
                
                if ( !empty($start_price) && $start_price > 0 ) {
                    return $start_price;
                }
            }
        }
        
        // Step 4: Try SKU lookup
        WPLE()->logger->info('start_price is empty. Trying to find post_id from SKU: ' . $var['sku']);
        if ( !empty($var['sku']) && function_exists('wc_get_product_id_by_sku') ) {
            $post_id = wc_get_product_id_by_sku($var['sku']);
            if ( $post_id ) {
                WPLE()->logger->info('Found post_id: ' . $post_id . ' for SKU: ' . $var['sku']);
                $start_price = \ProductWrapper::getPrice( $post_id );
                WPLE()->logger->info('start_price from SKU lookup: ' . $start_price);
                $start_price = $applyProfilePricing( $start_price );
                
                if ( !empty($start_price) && $start_price > 0 ) {
                    return $start_price;
                }
            }
        }
        
        // Step 5: Try ProductWrapper with post_id (if different from step 2)
        if ( isset($var['post_id']) ) {
            WPLE()->logger->info('SKU lookup failed. Loading price from ProductWrapper::getPrice() with post_id');
            $start_price = \ProductWrapper::getPrice( $var['post_id'] );
            WPLE()->logger->info('start_price: ' . $start_price);
            $start_price = $applyProfilePricing( $start_price );
            
            if ( !empty($start_price) && $start_price > 0 ) {
                return $start_price;
            }
        }
        
        // Step 6: Final fallback - use listing price
        WPLE()->logger->info('Still no price found. Using listing price as final fallback.');
        $start_price = $this->listing->getStartPrice();
        $start_price = $applyProfilePricing( $start_price );
        WPLE()->logger->info('Final fallback price: ' . $start_price);
        
        return $start_price;
    }

    /**
     * Remove variation attributes from ItemSpecifics to avoid eBay's uniqueness validation
     * 
     * @param array $variation_attributes Attributes that are used in variations
     */
    private function removeVariationAttributesFromItemSpecifics( $variation_attributes ) {
        if ( !$this->item->ItemSpecifics || !$this->item->ItemSpecifics->NameValueList ) {
            return; // No ItemSpecifics to clean up
        }
        
        $cleaned_item_specifics = array();
        foreach ( $this->item->ItemSpecifics->NameValueList as $nameValueList ) {
            $attribute_name = $nameValueList->Name;
            
            // Keep only attributes that are NOT used in variations
            if ( !array_key_exists( $attribute_name, $variation_attributes ) ) {
                $cleaned_item_specifics[] = $nameValueList;
            } else {
                WPLE()->logger->info('Removed variation attribute from ItemSpecifics: ' . $attribute_name);
            }
        }
        
        // Replace the ItemSpecifics with cleaned version
        $this->item->ItemSpecifics->NameValueList = $cleaned_item_specifics;
        WPLE()->logger->info('ItemSpecifics cleaned. Remaining count: ' . count($cleaned_item_specifics));
    }

} // class ItemBuilderModel
