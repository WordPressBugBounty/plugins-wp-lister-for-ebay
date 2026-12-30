<?php
/**
 * EbayCategoriesModel class
 *
 * responsible for managing ebay categories and store categories and talking to ebay
 * 
 */

// list of used EbatNs classes:

// require_once 'EbatNs_ServiceProxy.php';
// require_once 'GetCategoriesRequestType.php';
// require_once 'GetStoreRequestType.php';
// require_once 'CategoryType.php';	
// require_once 'EbatNs_Logger.php';
// require_once 'GetCategoryFeaturesRequestType.php';

class EbayCategoriesModel extends WPL_Model {
	const table = 'ebay_categories';

	var $_session;
	var $_cs;
	var $_categoryVersion;
	var $_siteid;

	public function __construct() {
		parent::__construct();
		
		global $wpdb;
		$this->tablename = $wpdb->prefix . self::table;
	}
	
	function initCategoriesUpdate( $session, $site_id )
	{
		WPLE()->logger->info("initCategoriesUpdate( $site_id )");

		global $wpdb;

		$account_id = $session->wple_account_id;

		$wpl_site         = WPLE_eBaySite::getSite( $site_id );
		$category_tree_id = $wpl_site->default_category_tree_id;

		// Fetch BEFORE deleting anything. This used to delete first and fetch
		// second, so any failed call left the customer with an empty category
		// table and no way to recover by retrying. See #74289.
		WPLE_eBayAccount::maybeMintToken( $account_id );
		$taxonomy = new EbayTaxonomyModel( $account_id );
		$tree     = $taxonomy->getCategoryTree( $category_tree_id );

		$root_children = ( $tree && $tree->getRootCategoryNode() )
			? $tree->getRootCategoryNode()->getChildCategoryTreeNodes()
			: null;

		if ( ! is_array( $root_children ) || empty( $root_children ) ) {
			// Keep the existing categories - a failed download is not a reason
			// to throw away a working mapping.
			$msg = sprintf(
				__( 'eBay did not return any categories for site %1$s (category tree %2$s). Your existing category mappings have been left untouched - please try again later.', 'wp-lister-for-ebay' ),
				$site_id,
				$category_tree_id
			);
			WPLE()->logger->error( 'initCategoriesUpdate() aborted - empty category tree for site ' . $site_id . ' (tree id ' . $category_tree_id . '); existing categories preserved' );
			$this->showMessage( $msg, true );

			return array();
		}

		$this->_categoryVersion = $tree->getCategoryTreeVersion();
		$this->_siteid          = $site_id;

		// Only the top level is renewed here. Everything below stays as it is until
		// loadEbayCategoriesBranch() has downloaded the branch: one task, one request per
		// branch (#74556), and a branch that fails must keep the categories it had.
		$this->storeTopLevel( $root_children, $site_id );

		// include other site specific update tasks
		$tasks = array();
		/*$tasks[] = array(
			'task'        => 'loadShippingServices', 
			'displayName' => 'update shipping services', 
			'params'      => array(),
			'site_id'     => $site_id,
		);*/

        $tasks[] = array(
            'task'        => 'getCountryDetails',
            'displayName' => 'Downloading country details',
            'params'      => array(),
            'site_id'     => $site_id,
            'account_id'    => $account_id
        );

        $tasks[] = array(
            'task'        => 'getShippingLocations',
            'displayName' => 'Downloading shipping locations',
            'params'      => array(),
            'site_id'     => $site_id,
            'account_id'    => $account_id
        );

        $tasks[] = array(
            'task'        => 'getShippingDetails',
            'displayName' => 'Downloading shipping details',
            'params'      => array(),
            'site_id'     => $site_id,
            'account_id'    => $account_id
        );

        $tasks[] = array(
            'task'        => 'getDispatchTimes',
            'displayName' => 'Downloading dispatch times',
            'params'      => array(),
            'site_id'     => $site_id,
        );

        $tasks[] = array(
            'task'        => 'getShippingPackages',
            'displayName' => 'Downloading shipping packages',
            'params'      => array(),
            'site_id'     => $site_id,
            'account_id'    => $account_id
        );

        $tasks[] = array(
            'task'        => 'getExcludeShippingLocations',
            'displayName' => 'Downloading excluded shipping locations',
            'params'      => array(),
            'site_id'     => $site_id,
            'account_id'    => $account_id
        );

        $tasks[] = array(
            'task'        => 'getDoesNotApplyText',
            'displayName' => 'Downloading "Does not apply" text',
            'params'      => array(),
            'site_id'     => $site_id,
            'account_id'    => $account_id
        );

		/*$tasks[] = array(
			'task'        => 'loadPaymentOptions', 
			'displayName' => 'update payment options',
			'site_id'     => $site_id,
		);*/

        $tasks[] = array(
            'task'        => 'getPaymentDetails',
            'displayName' => 'Downloading payment details',
            'params'      => array(),
            'site_id'     => $site_id,
            'account_id'    => $account_id
        );

        $tasks[] = array(
            'task'        => 'getMinimumStartPrices',
            'displayName' => 'Downloading minimum start prices',
            'params'      => array(),
            'site_id'     => $site_id,
            'account_id'    => $account_id
        );

        $tasks[] = array(
            'task'        => 'getReturnPolicyDetails',
            'displayName' => 'Downloading return policy details',
            'params'      => array(),
            'site_id'     => $site_id,
            'account_id'    => $account_id
        );


		// include eBay Motors for US site - automatically
		// if ( ( $site_id === 0 ) && ( get_option( 'wplister_enable_ebay_motors' ) == 1 ) ) {
        // Allow users to skip fetching categories for eBay Motors - the implications for this, if any, is still unknown #59867
		if ( $site_id === 0 || $site_id === '0' && apply_filters( 'wple_fetch_ebay_motors_categories', true ) ) {

			// add the top level motors category manually; its branch is replaced once it is downloaded
			if ( ! $this->getItem( 6000, 100 ) ) {
				$data['cat_id']        = 6000;
				$data['parent_cat_id'] = 0;
				$data['level']         = 1;
				$data['leaf']          = 0;
				$data['cat_name']      = 'eBay Motors';
				$data['site_id']       = 100;
				$wpdb->insert( $this->tablename, $data );
			}

			$task = array( 
				'task'        => 'loadEbayCategoriesBranch', 
				'displayName' => 'eBay Motors', 
				'cat_id'      =>  6000,
				'site_id'     =>  100,
                'account_id'    => $account_id
			);
			$tasks[] = $task;

		}

		// fetch the data back from the db and add a task for each top-level id
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT cat_id, cat_name, site_id FROM {$this->tablename} WHERE parent_cat_id = 0 AND site_id = %s ", $site_id ), ARRAY_A );
		foreach ($rows as $row)
		{
			WPLE()->logger->info('adding task for category #'.$row['cat_id'] . ' - '.$row['cat_name']);

			$task = array( 
				'task'        => 'loadEbayCategoriesBranch', 
				'displayName' => $row['cat_name'], 
				'cat_id'      => $row['cat_id'],
				'site_id'     => $row['site_id'],
                'account_id'    => $account_id
			);
			$tasks[] = $task;
		}

		// GeteBayDetails sunset: the Sell Metadata API returns payment methods and return
		// policies per LEAF category (EbaySiteDetailsModel::leafCategoryFilter()), and the
		// leaves were deleted above - they come back with the branch tasks. So these two run
		// last; getReturnPolicyDetails also stamps last_refresh, which belongs at the end anyway.
		$late = array();
		foreach ( $tasks as $i => $t ) {
			if ( in_array( $t['task'], array( 'getPaymentDetails', 'getReturnPolicyDetails' ), true ) ) {
				$late[] = $t;
				unset( $tasks[ $i ] );
			}
		}
		$tasks = array_merge( array_values( $tasks ), $late );

		return $tasks;
	}
	
	/**
	 * Download one top level category with everything below it and replace the stored branch.
	 *
	 * @return array empty if the branch was replaced, otherwise one error for the job window -
	 *               the categories stored before are still there then
	 */
	function loadEbayCategoriesBranch( $cat_id, $session, $site_id )
	{
		WPLE()->logger->info("loadEbayCategoriesBranch() - cat_id: $cat_id, site_id: $site_id" );

		// Handle eBay Motors category (US only)
		if ( $cat_id == 6000 && $site_id == 0 ) $site_id = 100;
		$this->_siteid = $site_id;

		$account_id = $session->wple_account_id;

		$wpl_site         = WPLE_eBaySite::getSite( $site_id );
		$category_tree_id = $wpl_site->default_category_tree_id;

		WPLE_eBayAccount::maybeMintToken( $account_id );
		$taxonomy = new EbayTaxonomyModel( $account_id );
		$subtree  = $taxonomy->getCategorySubtree( $cat_id, $category_tree_id );

		$node     = $subtree ? $subtree->getCategorySubtreeNode() : null;
		$complete = $node && ( $node->getLeafCategoryTreeNode() || $node->getChildCategoryTreeNodes() );

		if ( $complete ) {
			$this->_categoryVersion = $subtree->getCategoryTreeVersion();
			if ( $this->replaceBranch( $node, $cat_id, $site_id ) ) return array();
			$reason = 'could not store the categories';
		} else {
			$reason = 'no subtree returned';
		}

		// Do not fail silently - the customer has to know that this section is not up to date.
		WPLE()->logger->error( 'loadEbayCategoriesBranch() - ' . $reason . ' for cat_id ' . $cat_id . ' on site ' . $site_id . ' (tree id ' . $category_tree_id . '); the categories stored before are kept' );

		$item  = $this->getItem( $cat_id, $site_id );
		$title = $item ? $item['cat_name'] : $cat_id;
		return array( array(
			'SeverityCode' => 'Error',
			'HtmlMessage'  => sprintf(
				__( 'The eBay category "%s" could not be updated. The subcategories you already had are still there. Please run the update again later.', 'wp-lister-for-ebay' ),
				esc_html( $title )
			),
		) );
	}	
	
	/**
	 * Renew the top level of a site: update what is there, add what is new, and remove the
	 * categories eBay does not list any more together with everything below them.
	 *
	 * @param \Swagger\Client\Model\CategoryTreeNode[] $nodes
	 * @param int|string $site_id
	 */
	private function storeTopLevel( $nodes, $site_id ) {
		global $wpdb;

		$stored = $wpdb->get_col( $wpdb->prepare( "SELECT cat_id FROM {$this->tablename} WHERE parent_cat_id = 0 AND site_id = %s", $site_id ) );
		$listed = array();

		foreach ( $nodes as $node ) {
			$data     = $this->categoryRow( $node, 0, $site_id );
			$listed[] = $data['cat_id'];
			if ( in_array( $data['cat_id'], $stored ) ) {
				$wpdb->update( $this->tablename, $data, array( 'cat_id' => $data['cat_id'], 'parent_cat_id' => 0, 'site_id' => $site_id ) );
			} else {
				$this->deleteCategories( array( $data['cat_id'] ), $site_id ); // was further down before
				$this->insertCategory( $data );
			}
		}

		$gone = array_diff( $stored, $listed );
		if ( $gone ) $this->deleteCategories( $this->withDescendants( $gone, $site_id ), $site_id );
	}

	/**
	 * Replace everything below a top level category in one transaction, so a request that dies
	 * half way leaves the old branch in place.
	 *
	 * @param \Swagger\Client\Model\CategoryTreeNode $root
	 * @param int|string $cat_id  the top level category
	 * @param int|string $site_id
	 * @return bool false if nothing could be stored (the old branch is back then)
	 */
	private function replaceBranch( $root, $cat_id, $site_id ) {
		global $wpdb;

		$rows = array();
		$this->collectRows( $root, $cat_id, $site_id, $rows );

		// the old branch, and categories that moved here from another one
		$old = $this->withDescendants( array_merge( array( $cat_id ), wp_list_pluck( $rows, 'cat_id' ) ), $site_id );
		$old = array_diff( $old, array( $cat_id ) );

		$wpdb->query( 'START TRANSACTION' );
		$this->deleteCategories( $old, $site_id );
		$count = 0;
		foreach ( $rows as $row ) {
			// a single category the database refuses is logged and left out, as before
			if ( $this->insertCategory( $row ) ) $count++;
		}
		if ( $rows && ! $count ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}
		$wpdb->query( 'COMMIT' );

		WPLE()->logger->info( "replaceBranch() - stored $count categories below $cat_id on site $site_id" );
		return true;
	}

	// all categories below $node as table rows
	private function collectRows( $node, $cat_id, $site_id, &$rows ) {
		foreach ( (array) $node->getChildCategoryTreeNodes() as $child ) {
			$row    = $this->categoryRow( $child, $cat_id, $site_id );
			$rows[] = $row;
			$this->collectRows( $child, $row['cat_id'], $site_id, $rows );
		}
	}

	private function categoryRow( $node, $parent_id, $site_id ) {
		return array(
			'cat_id'        => $node->getCategory()->getCategoryId(),
			'parent_cat_id' => $parent_id,
			'cat_name'      => $node->getCategory()->getCategoryName(),
			'level'         => $node->getCategoryTreeNodeLevel(),
			'leaf'          => $node->getLeafCategoryTreeNode() ? 1 : 0,
			'version'       => $this->_categoryVersion ?: 0,
			'site_id'       => $site_id,
		);
	}

	private function insertCategory( $data ) {
		global $wpdb;

		$ok = $wpdb->insert( $this->tablename, $data );
		if ( ! $ok ) {
			// capture first - wple_column_charset_hint() runs a query and clears last_error
			$db_error = $wpdb->last_error;
			$hint     = wple_column_charset_hint( $this->tablename, 'cat_name' );
			WPLE()->logger->error( 'failed to insert category '. $data['cat_id'] .' - '. $data['cat_name'] );
			WPLE()->logger->error( 'mysql said: '. $db_error );
			if ( $hint ) WPLE()->logger->error( 'column: '. $hint );
		}
		return (bool) $ok;
	}

	// the given categories and everything stored below them
	private function withDescendants( $ids, $site_id ) {
		global $wpdb;

		$all  = array_fill_keys( array_map( 'intval', $ids ), true );
		$next = array_keys( $all );
		while ( $next ) {
			$found = array();
			foreach ( array_chunk( $next, 1000 ) as $chunk ) {
				$found = array_merge( $found, $wpdb->get_col( $wpdb->prepare( "SELECT cat_id FROM {$this->tablename} WHERE site_id = %s AND parent_cat_id IN ( " . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ' )', array_merge( array( $site_id ), $chunk ) ) ) );
			}
			$next = array();
			foreach ( $found as $id ) {
				$id = (int) $id;
				if ( isset( $all[ $id ] ) ) continue;
				$all[ $id ] = true;
				$next[]     = $id;
			}
		}
		return array_keys( $all );
	}

	private function deleteCategories( $ids, $site_id ) {
		global $wpdb;

		foreach ( array_chunk( array_map( 'intval', $ids ), 1000 ) as $chunk ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$this->tablename} WHERE site_id = %s AND cat_id IN ( " . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ' )', array_merge( array( $site_id ), $chunk ) ) );
		}
	}

	function storeCategory( $type, $Category )
	{
		global $wpdb;
		
		//#type $Category CategoryType
		$data['cat_id'] = $Category->CategoryID;
		if ( $Category->CategoryParentID[0] == $Category->CategoryID ) {

			// avoid duplicate main categories due to the structure of the response
			if ( $this->getItem( $Category->CategoryID, $this->_siteid ) ) return true;

			$data['parent_cat_id'] = '0';

		} else {
			$data['parent_cat_id'] = $Category->CategoryParentID[0];			
		}
		$data['cat_name'] = $Category->CategoryName;
		$data['level']    = $Category->CategoryLevel;
		$data['leaf']     = $Category->LeafCategory ? $Category->LeafCategory : 0;
		$data['version']  = $this->_categoryVersion ? $this->_categoryVersion : 0;
		$data['site_id']  = $this->_siteid;
		
		// remove unrecognizable chars from category name
		// $data['cat_name'] = trim(str_replace('?','', $data['cat_name'] ));

		$wpdb->insert( $this->tablename, $data );
		if ( $wpdb->last_error ) {
			// capture first - wple_column_charset_hint() runs a query and clears last_error
			$db_error = $wpdb->last_error;
			$hint     = wple_column_charset_hint( $this->tablename, 'cat_name' );
			WPLE()->logger->error('failed to insert category '.$data['cat_id'] . ' - ' . $data['cat_name'] );
			WPLE()->logger->error('mysql said: '.$db_error );
			if ( $hint ) WPLE()->logger->error('column: '. $hint );
			WPLE()->logger->error('data: '. print_r( $data, 1 ) );
		} else {
			WPLE()->logger->info('category inserted() '.$data['cat_id'] . ' - ' . $data['cat_name'] );
		}
					
		return true;
	}
	
	

	function downloadStoreCategories( $session, $account_id )
	{
		global $wpdb;
		$this->initServiceProxy($session);
		WPLE()->logger->info('downloadStoreCategories()');
		$this->account_id = $account_id;
		
		// download store categories
		$req = new GetStoreRequestType();
		$req->CategoryStructureOnly = true;
		
		$res = $this->_cs->GetStore($req);

		// no answer from eBay (e.g. the certificate could not be verified): keep the stored store categories
		if ( ! is_object( $res ) || $res instanceof EbatNs_ResponseError ) {
			WPLE()->logger->error( 'downloadStoreCategories() failed, stored store categories kept. Account: ' . $account_id );
			return;
		}
		
		// empty table
		$wpdb->query( $wpdb->prepare("DELETE FROM {$wpdb->prefix}ebay_store_categories WHERE account_id = %s ", $account_id ) );
		
		// insert each category

		if ( is_array($res->Store->CustomCategories) ) {
			foreach( $res->Store->CustomCategories as $Category ) {
				$this->handleStoreCategory( $Category, 1, 0 );
			}
		}

	}
		
	
	function handleStoreCategory( $Category, $level, $parent_cat_id )
	{
		global $wpdb;
		if ( $level > 5 ) return false;		

		$data = array();
		$data['cat_id'] 		= $Category->CategoryID;
		$data['cat_name'] 		= $Category->Name;
		$data['order'] 			= $Category->Order;
		$data['leaf'] 			= is_array( $Category->ChildCategory ) ? '0' : '1';
		$data['level'] 			= $level;
		$data['parent_cat_id'] 	= $parent_cat_id;
		$data['account_id']     = $this->account_id;
		$data['site_id']        = WPLE()->accounts[ $this->account_id ]->site_id;

		// move "Other" category to the end of the list
        // Fix: Use cat_id==1 instead of order==0 to look for the "Other" category
		//if ( $data['order'] == 0 ) $data['order'] = 999;
		if ( $data['cat_id'] == 1 ) $data['order'] = 999;

		// insert row - and manually set field type to string. 
		// without parameter '%s' $wpdb would convert cat_id to int instead of bigint - on some servers!
		$wpdb->insert( $wpdb->prefix.'ebay_store_categories', $data, '%s' );

		// handle children recursively
		if ( is_array( $Category->ChildCategory ) ) {
			foreach ( $Category->ChildCategory as $ChildCategory ) {
				$this->handleStoreCategory( $ChildCategory, $level + 1, $Category->CategoryID );
			}
		}

	}
	

	
	function fetchCategoryConditions( $session, $category_id, $site_id )
	{

		// adjust Site if required - eBay Motors (beta)
		$test_site_id = $site_id == 0 ? 100 : $site_id;
		$primary_category = $this->getItem( $category_id, $test_site_id );
		WPLE()->logger->info("fetchCategoryConditions( $category_id, $test_site_id ) primary_category: ".print_r($primary_category,1));
		if ( $primary_category && $primary_category['site_id'] == 100 ) {
			$session->setSiteId( 100 );
			$site_id = 100;
		}

		$this->initServiceProxy($session);
		
		// download store categories
		$req = new GetCategoryFeaturesRequestType();
		$req->setCategoryID( $category_id );
		$req->setDetailLevel( 'ReturnAll' );
		
		$res = $this->_cs->GetCategoryFeatures($req);
		WPLE()->logger->info('fetchCategoryConditions() for category ID '.$category_id);
		// #74289 / #74564 - a failed call must never overwrite what is already stored.
		// GetCategoryFeatures is decommissioned and answers HTTP 410 with an empty body,
		// which arrives here as $res === null. Everything below then builds an EMPTY
		// features object from it, and the update at the end of this function writes
		// that over a perfectly good condition list. Because last_updated is
		// deliberately not touched, a never-stamped or stale row repeats the wipe on
		// every single page load. Bail out and keep what we have.
		if ( ! is_object( $res ) || ! is_array( $res->Category ) || empty( $res->Category ) ) {
			WPLE()->logger->error( 'fetchCategoryConditions() got no usable response for category ' . $category_id . ' (site ' . $session->getSiteId() . ') - existing category features left untouched' );

			$existing   = self::getItem( $category_id, $session->getSiteId() );
			$features   = $existing ? maybe_unserialize( $existing['features'] ) : false;
			$conditions = ( is_object( $features ) && is_array( $features->conditions ) ) ? $features->conditions : array();

			return array( $category_id => $conditions );
		}

		// WPLE()->logger->info('fetchCategoryConditions: '.print_r($res,1));

		// build $conditions array
		$conditions = array();
		if ( @$res->Category[0]->ConditionValues && $res->Category[0]->ConditionValues->Condition && count($res->Category[0]->ConditionValues->Condition) > 0 )
		foreach ($res->Category[0]->ConditionValues->Condition as $Condition) {
			$conditions[$Condition->ID] = $Condition->DisplayName;
		}
		//WPLE()->logger->info('fetchCategoryConditions: '.print_r($conditions,1));

        ###
        # This does not work due to the version of the Ebat_NS library that WPLE is using - it does not recognize the SpecialFeatures element in the response #51239
        ###
		// Include SpecialFeatures in the conditions array
        if ( isset( $res->Category[0] ) && $res->Category[0]->SpecialFeatures && is_object( $res->Category[0]->SpecialFeatures) && $res->Category[0]->SpecialFeatures->Condition && count( $res->Category[0]->SpecialFeatures->Condition ) > 0 ) {
            foreach ($res->Category[0]->SpecialFeatures->Condition as $Condition) {
                $conditions[$Condition->ID] = $Condition->DisplayName;
            }
            WPLE()->logger->info('fetchCategoryConditions: '.print_r($conditions,1));
        }
		
		if (!is_array($conditions)) $conditions = 'none';

		// build features object
		$features = new stdClass();
		$features->conditions = $conditions;
		$features->ConditionEnabled          = !is_array($res->Category) ? null : $res->Category[0]->getConditionEnabled();
		$features->UPCEnabled                = !is_array($res->Category) ? null : $res->Category[0]->getUPCEnabled();
		$features->EANEnabled                = !is_array($res->Category) ? null : $res->Category[0]->getEANEnabled();
		$features->ISBNEnabled               = !is_array($res->Category) ? null : $res->Category[0]->getISBNEnabled();
		$features->BrandMPNIdentifierEnabled = !is_array($res->Category) ? null : $res->Category[0]->getBrandMPNIdentifierEnabled();
		$features->ItemCompatibilityEnabled  = !is_array($res->Category) ? null : $res->Category[0]->getItemCompatibilityEnabled();
		$features->VariationsEnabled         = !is_array($res->Category) ? null : $res->Category[0]->getVariationsEnabled();

		// #77127 - stamp the conditions blob itself. The row's last_updated column is
		// written by the item specifics path only (fetchCategorySpecifics), so it says
		// nothing about whether the conditions below came from a real answer. Without a
		// stamp of its own an empty list is indistinguishable from a failed lookup and
		// getConditionsForCategory() has to guess. Set on the success path only - the
		// guard above returns before this point when the call did not answer usably.
		$features->conditions_updated = date('Y-m-d H:i:s');

		// store result in ebay_categories table
		global $wpdb;
		$data = array();
		$data['features']     = serialize( $features );
		// $data['last_updated'] = date('Y-m-d H:i:s'); // will be updated when storing item specifics
		$wpdb->update( $wpdb->prefix . self::table, $data, array( 'cat_id' => $category_id, 'site_id' => $session->getSiteId() ) );
		WPLE()->logger->info('category features / conditions were stored...'.$wpdb->last_error);
		
		// legacy return format
		return array( $category_id => $conditions );

	} // fetchCategoryConditions()

    /**
     * @deprecated Use EbayTaxonomyModel::getItemAspectsForCategory() instead
     * @param $session
     * @param $category_id
     * @param bool $site_id
     * @return array[]|string[]
     */
	function fetchCategorySpecifics( $session, $category_id, $site_id = false )
	{
	    global $wpdb;
	    //_deprecated_function( 'EbayCategoriesModel::fetchCategorySpecifics', '3.2', 'EbayTaxonomyModel::getItemAspectsForCategory' );

		// adjust Site if required - eBay Motors (beta)
		$test_site_id = $site_id == 0 ? 100 : $site_id;
		$primary_category = $this->getItem( $category_id, $test_site_id );
		WPLE()->logger->info("fetchCategorySpecifics( $category_id, $test_site_id ) primary_category: ".print_r($primary_category,1));
		if ( $primary_category && $primary_category['site_id'] == 100 ) {
			$session->setSiteId( 100 );
			$site_id = 100;
		}

		$account = WPLE()->accounts[ $session->wple_account_id ];

		if ( $account && $account->oauth_token ) {
            // make sure we have a valid oauth token
            WPLE_eBayAccount::maybeMintToken( $session->wple_account_id );

            $taxonomy_mdl = new EbayTaxonomyModel( $session->wple_account_id );

            $wpl_site = WPLE_eBaySite::getSite( $site_id );
            $category_tree_id = $wpl_site->default_category_tree_id;
            $aspects = $taxonomy_mdl->getItemAspectsForCategory( $category_id, $category_tree_id );

            // #74289 - a failed lookup must never overwrite stored item specifics.
            // getItemAspectsForCategory() returns false only when the taxonomy endpoint
            // could not be reached or answered something unusable; a category that
            // genuinely has no item specifics returns an empty array and is stored as
            // before. Without this the loop below is skipped, an empty specifics blob is
            // written AND last_updated is stamped fresh - so the empty result is then
            // served from cache for a month while the row looks perfectly healthy.
            if ( false === $aspects ) {
                WPLE()->logger->error( 'fetchCategorySpecifics() got no usable response for category ' . $category_id . ' (site ' . $site_id . ') - existing item specifics left untouched' );

                $existing  = self::getItem( $category_id, $site_id );
                $specifics = $existing ? maybe_unserialize( $existing['specifics'] ) : array();

                return is_array( $specifics ) ? $specifics : array();
            }

            $specifics = [];

            if ( $aspects ) foreach ( $aspects as $aspect ) {
                $name = $aspect->localizedAspectName;

                $min_value = '';
                if ( $aspect->aspectConstraint->aspectRequired ) {
                    $min_value = 1;
                }

                $new_specs = new stdClass();
                $new_specs->Name          = $name;
                $new_specs->ValueType     = $aspect->aspectConstraint->aspectDataType;
                $new_specs->MinValues     = $min_value;
                $new_specs->MaxValues     = $aspect->aspectConstraint->itemToAspectCardinality == 'SINGLE' ? 1 : '';
                $new_specs->SelectionMode = $aspect->aspectConstraint->aspectMode;
                // store the Usage to be able to display the recommended Item Specifics #54107
                $new_specs->Usage         = $aspect->aspectConstraint->aspectUsage;
                $new_specs->recommendedValues = [];

                if ( !empty($aspect->aspectValues) ) {
	                $aspect_values = $aspect->aspectValues;
                    foreach ( $aspect_values as $value ) {
                        // WPLE()->logger->info('*** '.$Recommendation->Name.' recommendedValue: '.$recommendedValue->Value);
                        $value = $value->localizedValue;

                        if ( strpos( $value, chr(239) ) ) continue; // skip values with 0xEF / BOM (these are broken on eBay and cause problems on some servers)
                        if ( strpos( $value, chr(226) ) ) continue; // skip values with 0xE2
                        if ( strpos( $value, chr(128) ) ) continue; // skip values with 0x80
                        if ( strpos( $value, chr(139) ) ) continue; // skip values with 0x8B
                        $value = preg_replace('/[[:cntrl:]]/i', '', $value); // remove control characters (not encountered yet)
                        $new_specs->recommendedValues[] = $value;
                    }
                }


                $specifics[] = $new_specs;
            }
            WPLE()->logger->debug( 'Got specifics: '. print_r( $specifics, 1 ) );

            // store result in ebay_categories table
            $data = array();
            $data['specifics']    = serialize( $specifics );
            $data['last_updated'] = date('Y-m-d H:i:s');
            $wpdb->update( $wpdb->prefix . self::table, $data, array( 'cat_id' => $category_id, 'site_id' => $site_id ) );
            WPLE()->logger->info('category specifics were stored...'.$wpdb->last_error);

            return $specifics;
        }

		$this->initServiceProxy($session);
		
		// download store categories
		$req = new GetCategorySpecificsRequestType();
		$req->setCategoryID( $category_id );
		$req->setDetailLevel( 'ReturnAll' );
		$req->setMaxNames( apply_filters( 'wple_category_specifics_max_names', get_option( 'wplister_item_specifics_limit', 100 ) ) ); 			// eBay default is 30
		$req->setMaxValuesPerName( apply_filters( 'wple_category_specifics_max_name_value', 1000 ) ); 	// eBay default is 25 - no maximum
		
		$res = $this->_cs->GetCategorySpecifics($req);
		WPLE()->logger->info('fetchCategorySpecifics() for category ID '.$category_id);
		// #74289 - same guard for the legacy Trading call. A gated or failed call arrives
		// here as $res === null, which builds an empty $specifics array and writes it -
		// with a fresh last_updated - over the stored item specifics.
		// Since #77127 an empty eBay reply (HTTP 410 with a zero-byte body) arrives as an
		// EbatNs_ResponseError object instead of null, so "is it an object" is no longer
		// enough: an error object, or any Failure without recommendations, is not usable either.
		if ( ! is_object( $res ) || $res instanceof EbatNs_ResponseError
			|| ( 'Failure' == $res->Ack && empty( $res->Recommendations ) ) ) {
			WPLE()->logger->error( 'fetchCategorySpecifics() got no usable GetCategorySpecifics response for category ' . $category_id . ' (site ' . $site_id . ') - existing item specifics left untouched' );

			$existing  = self::getItem( $category_id, $site_id );
			$specifics = $existing ? maybe_unserialize( $existing['specifics'] ) : array();

			return array( $category_id => ( is_array( $specifics ) ? $specifics : array() ) );
		}

		// build $specifics array
		$specifics = array();
		if ( @$res->Recommendations[0]->NameRecommendation && count($res->Recommendations[0]->NameRecommendation) > 0 ) {
			foreach ($res->Recommendations[0]->NameRecommendation as $Recommendation) {

				// ignore invalid data - Name is required
				// if ( empty( $Recommendation->getName() ) ) continue; // does not work in PHP 5.4 and before (Fatal Error: Can't use method return value in write context)
                if ( ! $Recommendation->getName() ) continue;			// works in all PHP versions

				$new_specs                = new stdClass();
				$new_specs->Name          = $Recommendation->Name;
				$new_specs->ValueType     = $Recommendation->ValidationRules->ValueType;
				$new_specs->MinValues     = $Recommendation->ValidationRules->MinValues;
				$new_specs->MaxValues     = $Recommendation->ValidationRules->MaxValues;
				$new_specs->SelectionMode = $Recommendation->ValidationRules->SelectionMode;

				if ( is_array( $Recommendation->ValueRecommendation ) ) {
					foreach ($Recommendation->ValueRecommendation as $recommendedValue) {
						// WPLE()->logger->info('*** '.$Recommendation->Name.' recommendedValue: '.$recommendedValue->Value);
						if ( strpos( $recommendedValue->Value, chr(239) ) ) continue; // skip values with 0xEF / BOM (these are broken on eBay and cause problems on some servers)
						if ( strpos( $recommendedValue->Value, chr(226) ) ) continue; // skip values with 0xE2
						if ( strpos( $recommendedValue->Value, chr(128) ) ) continue; // skip values with 0x80
						if ( strpos( $recommendedValue->Value, chr(139) ) ) continue; // skip values with 0x8B
        				$value = preg_replace('/[[:cntrl:]]/i', '', $recommendedValue->Value); // remove control characters (not encountered yet)
						$new_specs->recommendedValues[] = $value;
					}
				}

				$specifics[] = $new_specs;
			}		
		}
		// WPLE()->logger->info('fetchCategorySpecifics: '.print_r($specifics,1));
		if (!is_array($specifics)) $specifics = 'none';

		// store result in ebay_categories table
		global $wpdb;
		$data = array();
		$data['specifics']    = serialize( $specifics );
		$data['last_updated'] = date('Y-m-d H:i:s');
		$wpdb->update( $wpdb->prefix . self::table, $data, array( 'cat_id' => $category_id, 'site_id' => $site_id ) );
		WPLE()->logger->info('category specifics were stored...'.$wpdb->last_error);
		
		// legacy return format
		return array( $category_id => $specifics );

	} // fetchCategorySpecifics()
		
	
	static function getItemSpecificsForCategory( $category_id, $site_id = false, $account_id = false ) {
		// if site_id is empty, get it from account_id or default account
		if ( ! $site_id && ! $account_id ) {
		    if ( empty( WPLE()->accounts ) ) {
		        // no accounts exist, return an empty array
                return array();
            }

			$account = WPLE()->accounts[ get_option('wplister_default_account_id') ];
			$site_id = $account->site_id;
		}
		if ( ! $site_id && $account_id && array_key_exists( $account_id, WPLE()->accounts ) ) {
			$account = WPLE()->accounts[ $account_id ];
			$site_id = $account->site_id;
		}

		// get category from db
		$category = self::getItem( $category_id, $site_id );
		if ( ! $category_id ) return array();
		if ( ! $category    ) return array();

		// if timestamp is recent, return item specifics
        $item_specifics = maybe_unserialize( $category['specifics'] );
        $cache_lifetime = apply_filters( 'wple_item_specifics_cache_lifetime', '1 month' );
		if ( !empty( $item_specifics ) && get_option( 'wplister_disable_item_specifics_cache', 0 ) == 0 && strtotime( $category['last_updated']  ) > strtotime("-{$cache_lifetime}") ) {
			// WPLE()->logger->info('found recent item specifics from '.$category['last_updated'] );
			return maybe_unserialize( $category['specifics'] );
		}
		WPLE()->logger->info('updating outdated item specifics - last update: '.$category['last_updated'] );

		// fetch info from eBay
		WPLE()->initEC( $account_id );
		$result = WPLE()->EC->getCategorySpecifics( $category_id );
		WPLE()->EC->closeEbay();

		// always return an array
		return $result;
		//return is_array($result) ? reset($result) : array();

	} // getItemSpecificsForCategory()

	static function mergeItemSpecifics( $specifics1, $specifics2 ) {
		$new_specifics = $specifics1;

		$names = wp_list_pluck( $specifics1, 'Name' );

		foreach ( $specifics2 as $spec ) {
			if ( in_array( $spec->Name, $names ) ) {
				continue;
			}

			$new_specifics[] = $spec;
		}

		return $new_specifics;
	}

	
	static function getConditionsForCategory( $category_id, $site_id = false, $account_id = false ) {

		// if site_id is empty, get it from account_id or default account
		if ( ! $site_id && ! $account_id ) {
            if ( empty( WPLE()->accounts ) ) {
                // no accounts exist, return an empty array
                return apply_filters( 'wple_get_conditions_for_category', array(), $category_id, $site_id, $account_id );
            }

			$account = WPLE()->accounts[ get_option('wplister_default_account_id') ];
			$site_id = $account->site_id;
		}
		if ( ! $site_id && $account_id ) {
			$account = WPLE()->accounts[ $account_id ] ?? false;
			$site_id =  ($account) ? $account->site_id : $site_id;
		}

		// get category from db
		$category = self::getItem( $category_id, $site_id );
        if ( ! $category_id ) return apply_filters( 'wple_get_conditions_for_category', array(), $category_id, $site_id, $account_id );
        if ( ! $category    ) return apply_filters( 'wple_get_conditions_for_category', array(), $category_id, $site_id, $account_id );

        // if timestamp is recent, return category conditions
        // #77127 - this used to read $category['last_updated'], which is written by the
        // ITEM SPECIFICS path only (fetchCategorySpecifics stamps it, fetchCategoryConditions
        // deliberately does not). Any page load that refreshed specifics after a failed
        // conditions lookup therefore left a freshly stamped row holding an EMPTY list, and
        // this branch served that empty list for a month without ever retrying - to a seller
        // who had never had working data in the first place. Gate on a stamp that belongs to
        // the conditions blob instead. Rows written before this fix carry no such stamp and
        // fall through to a refresh, so no database migration is needed.
        $features         = maybe_unserialize( $category['features'] );
        $conditions_stamp = ( is_object( $features ) && ! empty( $features->conditions_updated ) )
            ? $features->conditions_updated
            : null;

        if ( $conditions_stamp && strtotime( $conditions_stamp ) > strtotime('-1 month') && get_option( 'wplister_log_level', 0 ) < 7 ) {

            // #77642 - rows stamped by 3.8.15 / 3.8.16-beta2 carry a fresh conditions stamp but
            // no condition_descriptors key (those builds never wrote one). The descriptor gate
            // (categoryHasStoredConditionDescriptors) is read-only, so without a refresh here a
            // coin category kept its plain-text "Condition description" field for up to a month.
            // Refresh such a row once, scoped to this category: refreshConditionsFromMarketplaceApi()
            // writes the key on every row it updates - an empty array when eBay reports no
            // descriptors - so after one successful refresh isset() is true and this branch
            // serves from storage again. If the refresh fails, keep serving the stored (still
            // fresh) list below instead of falling through to the decommissioned Trading call;
            // the negative transient in getConditionsMapForSite() limits retries to one per hour.
            if ( ! isset( $features->condition_descriptors ) ) {
                WPLE()->logger->info( 'getConditionsForCategory(): category '. $category_id .' has a conditions stamp but no condition_descriptors - refreshing once (#77642)' );
                if ( self::refreshConditionsFromMarketplaceApi( $site_id, $account_id, array( $category_id ) ) ) {
                    $refreshed = self::getItem( $category_id, $site_id );
                    $refreshed = $refreshed ? maybe_unserialize( $refreshed['features'] ) : false;
                    if ( is_object( $refreshed ) && ! empty( $refreshed->conditions_updated ) ) {
                        $features = $refreshed;
                    }
                }
            }

            // an empty list IS a valid answer here - plenty of categories genuinely offer no
            // condition choice. It is only trustworthy because the stamp is set on success only.
            $cached = isset( $features->conditions ) ? $features->conditions : array();
            return apply_filters( 'wple_get_conditions_for_category', $cached, $category_id, $site_id, $account_id );
        }
		WPLE()->logger->info('updating outdated category conditions - conditions last updated: '. ( $conditions_stamp ? $conditions_stamp : 'never' ) );

        // #77127 - refresh from the Sell Metadata API first. GetCategoryFeatures, which the
        // Trading call below depends on, is decommissioned and answers HTTP 410 with an empty
        // body (measured 2026-08-06, endpoint-wide, both DE and US), so that path can no longer
        // put a condition list back - it can only confirm that there is none. The REST endpoint
        // answers 200 and returns the whole marketplace in one call.
        // #77166 - ALWAYS scoped to the category we were asked about. An unscoped call returns
        // the condition policies for the entire marketplace; on a large site (EBAY_US) that body
        // is big enough to exhaust a 256M memory_limit inside json_decode(), and because the
        // fatal happens before the negative transient is written it repeats on EVERY page load.
        // The product edit metabox reaches this method, so an unscoped refresh here takes out
        // every product edit screen on the shop. See getConditionsMapForSite().
        if ( self::refreshConditionsFromMarketplaceApi( $site_id, $account_id, array( $category_id ) ) ) {
            $category = self::getItem( $category_id, $site_id );
            $features = $category ? maybe_unserialize( $category['features'] ) : false;
            if ( is_object( $features ) && ! empty( $features->conditions_updated ) ) {
                $conditions = isset( $features->conditions ) ? $features->conditions : array();
                return apply_filters( 'wple_get_conditions_for_category', $conditions, $category_id, $site_id, $account_id );
            }
        }

        // fetch info from eBay
        WPLE()->initEC( $account_id );
        $result = WPLE()->EC->getCategoryConditions( $category_id );
        WPLE()->EC->closeEbay();

		// always return an array
		//return is_array($result) ? reset($result) : array();
        $conditions = is_array($result) ? reset($result) : array();

        // Neither refresh produced anything - fall back to whatever is stored.
        //
        // The stamp gate above deliberately distrusts a row that carries no
        // conditions stamp, because such a row may hold the empty list that
        // #77127 wrote. But distrusting it is only safe as long as SOMETHING
        // can put a list back. On an install that still runs on a legacy
        // Auth'n'Auth token the REST refresh cannot run (no OAuth token) and
        // GetCategoryFeatures is decommissioned, so both refreshes come back
        // empty and a seller whose stored list was perfectly good would lose
        // the condition dropdown he had before the update. Measured against
        // 3.8.8 on a token-less install: 3.8.8 served the stored list, this
        // method returned an empty one.
        //
        // A stored NON-EMPTY list is strictly better than nothing here. An
        // empty stored list is still not trusted - that is the #77127 case
        // and it must keep falling through to a retry.
        if ( empty( $conditions ) ) {
            $stored = ( isset( $features ) && is_object( $features ) && ! empty( $features->conditions ) )
                ? $features->conditions
                : array();
            if ( ! empty( $stored ) ) {
                WPLE()->logger->info( 'getConditionsForCategory(): no refresh available, serving the stored condition list for category '. $category_id );
                $conditions = $stored;
            }
        }

        return apply_filters( 'wple_get_conditions_for_category', $conditions, $category_id, $site_id, $account_id );

    } // getConditionsForCategory()

	/**
	 * Refresh the stored condition lists for one site from the Sell Metadata API.
	 *
	 * #74289 / #77127 - the live replacement for the decommissioned GetCategoryFeatures
	 * ConditionValues. Category rows are written lazily from the parsed map, one UPDATE per
	 * matching row.
	 *
	 * #77166 - $category_ids is what keeps the request small. eBay's filter returns the
	 * policies for the given node plus every leaf below it, so a leaf category costs one
	 * small response. Passing an empty list asks for the WHOLE marketplace and can produce a
	 * body that no longer fits in memory - never do that from a page load.
	 *
	 * @param int       $site_id
	 * @param int|false $account_id
	 * #77918 - the request is grouped by the site_id the STORED category row carries, not by
	 * the account's site: a US tree keeps every eBay Motors category under site_id 100 and only
	 * EBAY_MOTORS_US answers for those leaves.
	 *
	 * @param array     $category_ids  eBay category IDs to scope the request to (max 50)
	 * @return bool  true when a usable map is available
	 */
	static function refreshConditionsFromMarketplaceApi( $site_id, $account_id = false, $category_ids = array() ) {
		global $wpdb;

		if ( ! function_exists( 'wp_remote_get' ) ) return false;

		$now = date('Y-m-d H:i:s');

		// #77918 / #74607 - the STORED CATEGORY ROW decides which marketplace holds the
		// condition policies, not the account. For a US account (site_id 0) every category
		// below "eBay Motors" is stored under site_id 100: downloadCategories() inserts the
		// Motors root (6000) with site_id 100 and storeCategoryNode() passes that site_id down
		// the whole branch recursively. get_item_condition_policies answers HTTP 204 with an
		// EMPTY BODY when such a leaf is asked for under EBAY_US, and HTTP 200 with the real
		// list under EBAY_MOTORS_US - measured 2026-11-11 against the live endpoint for
		// category 179679 (#77918, "Wheels") and 33654 (#74607, "Body Moldings & Trims"),
		// six conditions each, itemConditionRequired = true for both. An unknown marketplace
		// answers 404 errorId 46001, so the 204 is eBay saying "valid marketplace, nothing
		// here", not "bad request".
		//
		// Two separate things went wrong with a Motors category before this fix:
		//   1. getConditionsMapForSite() treats a 204 as a failure, caches a NEGATIVE result
		//      for an hour and returns false - so the call never produced a map at all.
		//   2. even with a map, the SELECT and the UPDATE below pinned site_id to the site we
		//      were CALLED with (0), so no Motors row could ever match: $updated stayed 0,
		//      this method returned false and getConditionsForCategory() fell back to
		//      GetCategoryFeatures, which is decommissioned (HTTP 410). Result: an empty
		//      condition dropdown on the profile page for every Motors category, on every
		//      page load, that no cache and no retry could ever fill.
		// getItem() already widens the READ to ( site_id = 0 OR site_id = 100 ); this write
		// path did not. Fixing only one of the two changes nothing.
		//
		// So: find out which site_id the requested rows actually carry, then refresh each
		// group against its own marketplace. For a non-Motors category this resolves to the
		// single site we were called with and behaves exactly as before.
		$req_ids = array_slice( array_unique( array_filter( array_map( 'strval', (array) $category_ids ), 'strlen' ) ), 0, 50 );

		// same widening as getItem(), and the same esc_sql() idiom - do NOT nest a
		// $wpdb->prepare() fragment inside the prepared statements below.
		$site_sql = ( $site_id === 0 || $site_id === '0' )
			? "site_id IN ( 0, 100 )"
			: "site_id = '" . esc_sql( $site_id ) . "'";

		// requested category ids grouped by the site_id their stored row carries
		$ids_by_site = array();
		if ( ! empty( $req_ids ) ) {
			$holders = implode( ',', array_fill( 0, count( $req_ids ), '%s' ) );
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name = {$wpdb->prefix} + class constant; the site fragment is a literal, an esc_sql() value inside quotes or a %d placeholder; ids are bound as placeholders.
			$found   = $wpdb->get_results( $wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name = {$wpdb->prefix} + class constant; the site fragment is a literal, an esc_sql() value inside quotes or a %d placeholder; ids are bound as placeholders.
				"SELECT cat_id, site_id FROM {$wpdb->prefix}" . self::table . " WHERE $site_sql AND cat_id IN ($holders)",
				$req_ids
			), ARRAY_A );
			foreach ( (array) $found as $f ) {
				$ids_by_site[ (string) $f['site_id'] ][] = (string) $f['cat_id'];
			}
			if ( empty( $ids_by_site ) ) {
				WPLE()->logger->info( 'refreshConditionsFromMarketplaceApi(): no stored category row for site '. $site_id .' and category '. implode( ',', $req_ids ) .' - nothing to refresh' );
				return false;
			}
		} else {
			// unscoped refresh (never from a page load, see #77166) - a US tree spans two
			// marketplaces, so ask both rather than silently skipping Motors.
			foreach ( ( ( $site_id === 0 || $site_id === '0' ) ? array( '0', '100' ) : array( (string) $site_id ) ) as $s ) {
				$ids_by_site[ $s ] = array();
			}
		}

		// The token comes from an account on the site we were CALLED with, never from the
		// row's site_id: there is NO account with site_id 100, so letting
		// getConditionsMapForSite() resolve 100 itself finds nothing and the method returns
		// before it ever makes the HTTP request (measured 2026-11-11). A US account's token
		// is the right token for EBAY_MOTORS_US - the marketplace is a path parameter, not an
		// identity.
		if ( ! $account_id || ! isset( WPLE()->accounts[ $account_id ] ) ) {
			$account_id = false;
			foreach ( (array) WPLE()->accounts as $acc ) {
				if ( $acc->site_id == $site_id ) { $account_id = $acc->id; break; }
			}
		}

		$updated   = 0;
		$rows_read = 0;
		foreach ( $ids_by_site as $row_site_id => $ids_for_site ) {

			$map = self::getConditionsMapForSite( $row_site_id, $account_id, $ids_for_site );
			if ( ! is_array( $map ) || empty( $map ) ) continue;

			// #77166 / coin descriptors - the same response also carries the condition
			// DESCRIPTORS. Only categories that actually offer them appear in this map, so it
			// stays small: on EBAY_DE not a single one of the 51,634 conditions in the 2026-07-31
			// sweep carried a descriptor, cards included. An empty map is therefore normal and
			// must not stop the condition refresh below. Fetched per GROUP site ($row_site_id),
			// not the site this method was called with - a Motors leaf's descriptors live under
			// EBAY_MOTORS_US, same marketplace as its conditions (#77918/#74607).
			$descriptor_map = self::getConditionDescriptorsMapForSite( $row_site_id, $account_id, $ids_for_site );
			if ( ! is_array( $descriptor_map ) ) $descriptor_map = array();

			// #77166 - only read back the rows the map can actually fill. Reading every row of
			// a large site pulls thousands of serialized features blobs into memory for nothing.
			$cat_ids = array_map( 'strval', array_keys( $map ) );
			$holders = implode( ',', array_fill( 0, count( $cat_ids ), '%s' ) );
			$rows    = $wpdb->get_results( $wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name = {$wpdb->prefix} + class constant; the site fragment is a literal, an esc_sql() value inside quotes or a %d placeholder; ids are bound as placeholders.
				"SELECT cat_id, features FROM {$wpdb->prefix}" . self::table . " WHERE site_id = %s AND cat_id IN ($holders)",
				array_merge( array( $row_site_id ), $cat_ids )
			), ARRAY_A );
			$rows_read += count( (array) $rows );

			foreach ( (array) $rows as $row ) {
				if ( ! array_key_exists( $row['cat_id'], $map ) ) continue;

				$features = maybe_unserialize( $row['features'] );
				if ( ! is_object( $features ) ) $features = new stdClass();

				$features->conditions         = $map[ $row['cat_id'] ];
				$features->conditions_updated = $now;

				// written from the same response as the conditions above, so it shares their
				// stamp. Storing the empty array explicitly matters: it is the difference
				// between "this category offers no descriptors" and "never looked".
				$features->condition_descriptors = isset( $descriptor_map[ $row['cat_id'] ] )
					? $descriptor_map[ $row['cat_id'] ]
					: array();

				$wpdb->update(
					$wpdb->prefix . self::table,
					array( 'features' => serialize( $features ) ),
					array( 'cat_id' => $row['cat_id'], 'site_id' => $row_site_id )
				);
				$updated++;
			}
		}

		WPLE()->logger->info(
			'refreshConditionsFromMarketplaceApi(): updated '. $updated .' of '. $rows_read
			.' matching stored categories for site '. $site_id
			.' (stored under site_id: '. implode( ', ', array_keys( $ids_by_site ) ) .')'
		);

		return $updated > 0;
	} // refreshConditionsFromMarketplaceApi()

	/**
	 * The parsed marketplace condition map, cached in a transient.
	 *
	 * A failed lookup caches a short negative result so a dead or throttled endpoint is
	 * not called again on every single page load - the defect this whole fix is about.
	 *
	 * #77166 - $category_ids is passed to eBay as filter=categoryIds:{a|b|c}. Without it the
	 * marketplace answers with its ENTIRE condition-policy set; on EBAY_US that body does not
	 * survive json_decode() under a 256M memory_limit and the request dies with a fatal before
	 * the negative transient below can be written, so it repeats on every request forever.
	 * The cache key is scoped along with the request - a map fetched for one category must
	 * never be served as if it covered the whole site.
	 *
	 * @param int       $site_id
	 * @param int|false $account_id
	 * @param array     $category_ids  eBay category IDs; empty means the whole marketplace
	 * @return array|false  array( cat_id => array( condition_id => label ) )
	 */
	static function getConditionsMapForSite( $site_id, $account_id = false, $category_ids = array() ) {
		// eBay accepts at most 50 ids per filter and returns a warning beyond that
		$category_ids = array_slice( array_unique( array_filter( array_map( 'strval', (array) $category_ids ), 'strlen' ) ), 0, 50 );
		sort( $category_ids );

		$scope     = self::conditionsCacheScope( $category_ids );
		$transient = 'wple_conditions_map_' . (int) $site_id . '_' . $scope;
		$cached    = get_transient( $transient );
		if ( 'none' === $cached ) return false;          // recent failure, do not hammer
		// #77642 - the descriptor map is cached under the SAME scope. Only a hit on both counts:
		// a conditions hit without its descriptors (expired separately, or written by a build
		// that kept descriptors per site) must fetch again, or the caller reads "no descriptors".
		if ( is_array( $cached ) && is_array( get_transient( self::descriptorsTransientName( $site_id, $scope ) ) ) ) return $cached;

		$site        = WPLE_eBaySite::getSite( $site_id );
		$marketplace = ( $site && ! empty( $site->code ) ) ? $site->code : false;
		if ( ! $marketplace ) {
			WPLE()->logger->error( 'getConditionsMapForSite(): no marketplace code stored for site '. $site_id );
			set_transient( $transient, 'none', HOUR_IN_SECONDS );
			return false;
		}

		// an account on this site - the call needs a user access token
		if ( ! $account_id || ! isset( WPLE()->accounts[ $account_id ] ) ) {
			$account_id = false;
			foreach ( (array) WPLE()->accounts as $acc ) {
				if ( $acc->site_id == $site_id ) { $account_id = $acc->id; break; }
			}
		}
		if ( ! $account_id ) {
			set_transient( $transient, 'none', HOUR_IN_SECONDS );
			return false;
		}

		// re-read the account after minting - WPLE()->accounts can still hold the old token
		WPLE_eBayAccount::maybeMintToken( $account_id );
		$account = WPLE_eBayAccount::getAccount( $account_id );
		$token   = $account ? $account->oauth_token : '';
		if ( empty( $token ) ) {
			WPLE()->logger->error( 'getConditionsMapForSite(): no access token for account '. $account_id );
			set_transient( $transient, 'none', HOUR_IN_SECONDS );
			return false;
		}

		$host = $account->sandbox_mode ? 'https://api.sandbox.ebay.com' : 'https://api.ebay.com';
		$url  = $host . '/sell/metadata/v1/marketplace/' . rawurlencode( $marketplace ) . '/get_item_condition_policies';

		// #77166 - scope the request. eBay documents the filter as
		// filter=categoryIds:{183521|183523} and says URL-encoding is no longer required, but
		// the percent-encoded form is the one we have actually measured at HTTP 200
		// (probe 2026-07-31, EBAY_DE, one and three ids), so send exactly that. Note that
		// add_query_arg() would leave the ':' '{' '}' '|' raw - do not use it here.
		if ( ! empty( $category_ids ) ) {
			$url .= '?filter=' . rawurlencode( 'categoryIds:{' . implode( '|', $category_ids ) . '}' );
		} else {
			WPLE()->logger->warn( 'getConditionsMapForSite(): asking '. $marketplace .' for the WHOLE marketplace - this response can be very large' );
		}

		$response = wp_remote_get( $url, array(
			'timeout' => 60,
			'headers' => array(
				'Authorization'   => 'Bearer ' . $token,
				'Accept'          => 'application/json',
				'Accept-Encoding' => 'gzip',
			),
		) );

		if ( is_wp_error( $response ) ) {
			WPLE()->logger->error( 'getConditionsMapForSite(): '. $response->get_error_message() );
			set_transient( $transient, 'none', HOUR_IN_SECONDS );
			return false;
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 != $status ) {
			WPLE()->logger->error( 'getConditionsMapForSite(): '. $marketplace .' answered HTTP '. $status );
			set_transient( $transient, 'none', HOUR_IN_SECONDS );
			return false;
		}

		$body = wp_remote_retrieve_body( $response );

		// #77166 - never hand json_decode() a body we cannot afford. Measured on this response
		// shape: decoding into assoc arrays costs ~8.3x the raw byte size, and the body string
		// is still held while it happens. An unfiltered EBAY_DE body was 5,082,854 B / 14,917
		// policies (measured 2026-07-31), so the unfiltered fetch adds ~50 MB on DE and
		// proportionally more on a larger tree - on top of a WooCommerce product edit screen
		// that already holds well over 100 MB. Running out here is a FATAL, not a caught error:
		// it takes the page down before the negative transient below is ever written, so it
		// repeats on every single request. Refusing the body instead lets the caller fall back
		// to the stored condition list. Factor 10 = the measured 8.3x plus the body itself.
		$limit = self::phpMemoryLimitInBytes();
		if ( $limit > 0 && ( memory_get_usage( true ) + ( strlen( $body ) * 10 ) ) > ( $limit * 0.9 ) ) {
			WPLE()->logger->error(
				'getConditionsMapForSite(): refusing a '. size_format( strlen( $body ) ) .' response from '. $marketplace
				.' - decoding it would exhaust the '. size_format( $limit ) .' PHP memory limit.'
				.( empty( $category_ids ) ? ' The request was not scoped to a category.' : '' )
			);
			unset( $body, $response );
			set_transient( $transient, 'none', HOUR_IN_SECONDS );
			return false;
		}

		$data = json_decode( $body, true );
		unset( $body );
		if ( empty( $data['itemConditionPolicies'] ) || ! is_array( $data['itemConditionPolicies'] ) ) {
			WPLE()->logger->error( 'getConditionsMapForSite(): no itemConditionPolicies in the response for '. $marketplace );
			set_transient( $transient, 'none', HOUR_IN_SECONDS );
			return false;
		}

		$map = array();
		foreach ( $data['itemConditionPolicies'] as $policy ) {
			if ( empty( $policy['categoryId'] ) ) continue;
			$conditions = array();
			if ( ! empty( $policy['itemConditions'] ) && is_array( $policy['itemConditions'] ) ) {
				foreach ( $policy['itemConditions'] as $item_condition ) {
					if ( ! isset( $item_condition['conditionId'] ) ) continue;
					$conditions[ (string) $item_condition['conditionId'] ] = isset( $item_condition['conditionDescription'] )
						? $item_condition['conditionDescription']
						: (string) $item_condition['conditionId'];
				}
			}
			// an empty list is stored as such - many categories genuinely offer no choice
			$map[ (string) $policy['categoryId'] ] = $conditions;
		}

		WPLE()->logger->info( 'getConditionsMapForSite(): '. $marketplace .' returned condition policies for '. count( $map ) .' categories' );
		set_transient( $transient, $map, WEEK_IN_SECONDS );

		// the same response also carries the descriptors - parse them here rather than
		// calling the endpoint a second time. Categories without descriptors are dropped,
		// so this map is a small fraction of the one above (zero entries on EBAY_DE).
		$descriptor_map = self::parseConditionDescriptors( $data );
		set_transient( self::descriptorsTransientName( $site_id, $scope ), $descriptor_map, WEEK_IN_SECONDS );
		WPLE()->logger->info( 'getConditionsMapForSite(): '. $marketplace .' carries condition descriptors for '. count( $descriptor_map ) .' of those categories' );

		return $map;
	} // getConditionsMapForSite()

	/**
	 * The PHP memory limit in bytes, or 0 when there is none.
	 *
	 * #77166 - wp_convert_hr_to_bytes() handles the K/M/G suffixes; -1 and '' mean unlimited.
	 */
	static function phpMemoryLimitInBytes() {
		$limit = @ini_get( 'memory_limit' );
		if ( false === $limit || '' === $limit || '-1' == $limit ) return 0;
		return (int) wp_convert_hr_to_bytes( $limit );
	} // phpMemoryLimitInBytes()

	

	/**
	 * Cache scope for one get_item_condition_policies request: 'all' for an unscoped call,
	 * otherwise a hash of the (normalised, sorted) category id list.
	 */
	static function conditionsCacheScope( $category_ids ) {
		$category_ids = array_slice( array_unique( array_filter( array_map( 'strval', (array) $category_ids ), 'strlen' ) ), 0, 50 );
		sort( $category_ids );
		return empty( $category_ids ) ? 'all' : substr( md5( implode( '|', $category_ids ) ), 0, 12 );
	}

	/**
	 * Transient name for the parsed descriptor map of one request scope.
	 *
	 * #77642 - this used to be one transient per SITE while the conditions map next to it is
	 * cached per category scope. Every scoped fetch then overwrote the site transient with only
	 * its own categories: fetch 139806, and the next refresh of 39464 (conditions still cached
	 * for 39464's scope, so no new request) read 39464's descriptors from a map that only held
	 * 139806 - stored [], gate closed, freetext field back, and the stamp kept it so for a
	 * month (measured 2026-11-16).
	 */
	static function descriptorsTransientName( $site_id, $scope = 'all' ) {
		return 'wple_condition_descriptors_map_' . (int) $site_id . '_' . $scope;
	}

	/**
	 * The parsed condition DESCRIPTOR map for one site.
	 *
	 * Filled by getConditionsMapForSite() from the same response, so it never costs a second
	 * request. Returns an empty array for a marketplace that has no descriptors at all -
	 * that is a real answer, not a failure (EBAY_DE, measured 2026-07-31: 51,634 conditions,
	 * not one descriptor, the three trading card categories included).
	 *
	 * @return array  array( cat_id => array( condition_id => array( descriptor_id => spec ) ) )
	 */
	static function getConditionDescriptorsMapForSite( $site_id, $account_id = false, $category_ids = array() ) {
		// #77642 - same scope as the conditions map; pass the same category ids as the
		// getConditionsMapForSite() call whose answer this belongs to
		$name   = self::descriptorsTransientName( $site_id, self::conditionsCacheScope( $category_ids ) );
		$cached = get_transient( $name );
		if ( is_array( $cached ) ) return $cached;

		// not parsed yet (or expired) - the conditions lookup fills both transients
		self::getConditionsMapForSite( $site_id, $account_id, $category_ids );

		$cached = get_transient( $name );
		return is_array( $cached ) ? $cached : array();
	} // getConditionDescriptorsMapForSite()

	/**
	 * Turn a get_item_condition_policies response into a descriptor map.
	 *
	 * Deliberately free of WordPress and of eBay calls: this is the half of the coin
	 * descriptor work that can be verified without a US seller account, against the raw
	 * response captured on 2026-08-11.
	 *
	 * Everything kept here is load-bearing and was measured on a real answer:
	 *  - usage        REQUIRED is what rejects a publish. Descriptor 4 "Numerical grade" is
	 *                 REQUIRED under condition 2750, which is the error #74357 reported.
	 *  - max_length   descriptor 5 is FREE_TEXT with maxLength 20 in cat 39455. A hard-coded
	 *                 30 (the trading card limit) sends over-long values that only pass while
	 *                 the seller's certification numbers happen to be short.
	 *  - depends_on   descriptor 4 carries applicableToConditionDescriptorIds ["3"], i.e. it
	 *                 cannot be sent without 3.
	 *  - value_constraints  per-value: numerical grade 70 (value 32) is only valid with letter
	 *                 grade value 18. This is what makes an "obviously wrong" combination
	 *                 predictable before eBay rejects it.
	 *
	 * One trap for whoever wires this into the payload: every key here is a numeric string
	 * and PHP silently turns those into integers, so array_key_exists('4', ...) works but
	 * === '4' against a key does not. Compare loosely or cast.
	 *
	 * @param array $data  decoded get_item_condition_policies response
	 * @return array       array( cat_id => array( condition_id => array( descriptor_id => spec ) ) )
	 */
	static function parseConditionDescriptors( $data ) {
		$map = array();

		if ( empty( $data['itemConditionPolicies'] ) || ! is_array( $data['itemConditionPolicies'] ) ) {
			return $map;
		}

		foreach ( $data['itemConditionPolicies'] as $policy ) {
			if ( empty( $policy['categoryId'] ) ) continue;
			if ( empty( $policy['itemConditions'] ) || ! is_array( $policy['itemConditions'] ) ) continue;

			$per_condition = array();

			foreach ( $policy['itemConditions'] as $item_condition ) {
				if ( ! isset( $item_condition['conditionId'] ) ) continue;
				if ( empty( $item_condition['conditionDescriptors'] ) ) continue;
				if ( ! is_array( $item_condition['conditionDescriptors'] ) ) continue;

				$descriptors = array();

				foreach ( $item_condition['conditionDescriptors'] as $descriptor ) {
					if ( ! isset( $descriptor['conditionDescriptorId'] ) ) continue;

					$constraint = isset( $descriptor['conditionDescriptorConstraint'] ) && is_array( $descriptor['conditionDescriptorConstraint'] )
						? $descriptor['conditionDescriptorConstraint']
						: array();

					$spec = array(
						'name'        => isset( $descriptor['conditionDescriptorName'] ) ? $descriptor['conditionDescriptorName'] : '',
						'help'        => isset( $descriptor['conditionDescriptorHelpText'] ) ? $descriptor['conditionDescriptorHelpText'] : '',
						// absent usage means optional - descriptor 5 carries no usage key at all
						'usage'       => isset( $constraint['usage'] ) ? $constraint['usage'] : 'OPTIONAL',
						'mode'        => isset( $constraint['mode'] ) ? $constraint['mode'] : '',
						'cardinality' => isset( $constraint['cardinality'] ) ? $constraint['cardinality'] : '',
						// null, not 0 - "no limit stated" must not read as "limit zero"
						'max_length'  => isset( $constraint['maxLength'] ) ? (int) $constraint['maxLength'] : null,
						'depends_on'  => array(),
						'values'      => array(),
						'value_constraints' => array(),
					);

					if ( ! empty( $constraint['applicableToConditionDescriptorIds'] ) && is_array( $constraint['applicableToConditionDescriptorIds'] ) ) {
						foreach ( $constraint['applicableToConditionDescriptorIds'] as $depends_on_id ) {
							$spec['depends_on'][] = (string) $depends_on_id;
						}
					}

					if ( ! empty( $descriptor['conditionDescriptorValues'] ) && is_array( $descriptor['conditionDescriptorValues'] ) ) {
						foreach ( $descriptor['conditionDescriptorValues'] as $value ) {
							if ( ! isset( $value['conditionDescriptorValueId'] ) ) continue;
							$value_id = (string) $value['conditionDescriptorValueId'];

							$spec['values'][ $value_id ] = isset( $value['conditionDescriptorValueName'] )
								? $value['conditionDescriptorValueName']
								: $value_id;

							if ( empty( $value['conditionDescriptorValueConstraints'] ) ) continue;
							if ( ! is_array( $value['conditionDescriptorValueConstraints'] ) ) continue;

							foreach ( $value['conditionDescriptorValueConstraints'] as $value_constraint ) {
								if ( ! isset( $value_constraint['applicableToConditionDescriptorId'] ) ) continue;
								$other_id = (string) $value_constraint['applicableToConditionDescriptorId'];
								$allowed  = array();
								if ( ! empty( $value_constraint['applicableToConditionDescriptorValueIds'] ) && is_array( $value_constraint['applicableToConditionDescriptorValueIds'] ) ) {
									foreach ( $value_constraint['applicableToConditionDescriptorValueIds'] as $allowed_id ) {
										$allowed[] = (string) $allowed_id;
									}
								}
								$spec['value_constraints'][ $value_id ][ $other_id ] = $allowed;
							}
						}
					}

					$descriptors[ (string) $descriptor['conditionDescriptorId'] ] = $spec;
				}

				if ( ! empty( $descriptors ) ) {
					$per_condition[ (string) $item_condition['conditionId'] ] = $descriptors;
				}
			}

			// categories without a single descriptor are left out entirely - that keeps the
			// map at a few hundred entries instead of tens of thousands
			if ( ! empty( $per_condition ) ) {
				$map[ (string) $policy['categoryId'] ] = $per_condition;
			}
		}

		return $map;
	} // parseConditionDescriptors()

	/**
	 * The condition descriptors eBay offers for one category, live data, no hard-coded table.
	 *
	 * The counterpart to getConditionsForCategory(): same source, same stamp, same cache.
	 * Nothing calls this yet - the payload and the input forms are the next two steps. It is
	 * committed on its own because it is the half that can be measured without a US account.
	 *
	 * @param int|string $category_id
	 * @param int|false  $site_id
	 * @param int|false  $account_id
	 * @return array  array( condition_id => array( descriptor_id => spec ) ), empty when the
	 *                category offers none
	 */
	static function getConditionDescriptorsForCategory( $category_id, $site_id = false, $account_id = false ) {

		// resolve the site the same way getConditionsForCategory() does
		if ( ! $site_id && ! $account_id ) {
			if ( empty( WPLE()->accounts ) ) {
				return apply_filters( 'wple_get_condition_descriptors_for_category', array(), $category_id, $site_id, $account_id );
			}
			$account = WPLE()->accounts[ get_option('wplister_default_account_id') ] ?? false;
			$site_id = $account ? $account->site_id : false;
		}
		if ( ! $site_id && $account_id ) {
			$account = WPLE()->accounts[ $account_id ] ?? false;
			$site_id = $account ? $account->site_id : $site_id;
		}

		if ( ! $category_id ) {
			return apply_filters( 'wple_get_condition_descriptors_for_category', array(), $category_id, $site_id, $account_id );
		}

		$category = self::getItem( $category_id, $site_id );
		$features = $category ? maybe_unserialize( $category['features'] ) : false;

		// the descriptors share the conditions stamp - they are written from the same answer
		$stamp = ( is_object( $features ) && ! empty( $features->conditions_updated ) )
			? $features->conditions_updated
			: null;

		// isset(), not empty(): an empty descriptor list is a valid answer for most
		// categories and must not trigger a refresh on every page load
		if ( $stamp && isset( $features->condition_descriptors ) && strtotime( $stamp ) > strtotime('-1 month') ) {
			$cached = is_array( $features->condition_descriptors ) ? $features->condition_descriptors : array();
			return apply_filters( 'wple_get_condition_descriptors_for_category', $cached, $category_id, $site_id, $account_id );
		}

		// rows written before this build carry conditions but no descriptors - refresh once
		//
		// "once" has to be enforced here, not left to the stamp, because this method is now
		// called from ItemBuilderModel::buildProfileOptions() - that is once per item being
		// listed, not once per page load. The stamp gate above only closes for a category
		// whose stored row actually RECEIVES a condition_descriptors key, and
		// refreshConditionsFromMarketplaceApi() only writes rows that appear in the
		// conditions map. A whitelisted category that eBay reports no conditions for
		// therefore never gets the key, fails isset() forever, and would re-enter the
		// refresh on every single item in a bulk listing run - each time a full
		// "SELECT cat_id, features WHERE site_id" sweep over every stored category.
		// One attempt per site per request is enough: the answer cannot change mid-request.
		static $refresh_attempted = array();
		// per site AND category now that the refresh below is scoped to one category
		$refresh_key = (string) $site_id . '|' . (string) $category_id;

		// 3.8.18 - the answer of the first attempt is remembered for the rest of the request.
		// Before, every later call (item 2..n of a listing run) skipped the refresh AND the map
		// lookup and got an empty list, i.e. no descriptors for every item but the first.
		if ( isset( $refresh_attempted[ $refresh_key ] ) && is_array( $refresh_attempted[ $refresh_key ] ) ) {
			return apply_filters( 'wple_get_condition_descriptors_for_category', $refresh_attempted[ $refresh_key ], $category_id, $site_id, $account_id );
		}

		// 3.8.18 - keep the previously stored descriptors: if the refresh below fails (eBay
		// down, throttled, no OAuth token), a stale but non-empty list beats an empty one.
		$stored_descriptors = ( is_object( $features ) && ! empty( $features->condition_descriptors ) && is_array( $features->condition_descriptors ) )
			? $features->condition_descriptors
			: array();

		$descriptors  = array();
		$refreshed_ok = false;
		$refresh_attempted[ $refresh_key ] = true;

		// #77166 - scoped to this category, like getConditionsForCategory(). This method runs
		// on the product edit screen and once per item in a listing run; an unscoped refresh
		// asks for the whole marketplace, and on EBAY_US that answer exhausts memory_limit.
		if ( self::refreshConditionsFromMarketplaceApi( $site_id, $account_id, array( $category_id ) ) ) {
			$refreshed_ok = true;
			$category = self::getItem( $category_id, $site_id );
			$features = $category ? maybe_unserialize( $category['features'] ) : false;
			if ( is_object( $features ) && isset( $features->condition_descriptors ) && is_array( $features->condition_descriptors ) ) {
				$descriptors = $features->condition_descriptors;
			}
		}

		// the category row may not exist locally at all - fall back to the site map, which
		// is keyed by category id and needs no stored row
		if ( empty( $descriptors ) ) {
			$map = self::getConditionDescriptorsMapForSite( $site_id, $account_id, array( $category_id ) );
			if ( isset( $map[ (string) $category_id ] ) ) {
				$descriptors = $map[ (string) $category_id ];
			}
		}

		// eBay could not be asked - serve what was stored before rather than nothing
		if ( empty( $descriptors ) && ! $refreshed_ok && ! empty( $stored_descriptors ) ) {
			WPLE()->logger->info( 'getConditionDescriptorsForCategory(): refresh failed, serving the stored condition descriptors for category '. $category_id );
			$descriptors = $stored_descriptors;
		}

		$refresh_attempted[ $refresh_key ] = $descriptors;

		return apply_filters( 'wple_get_condition_descriptors_for_category', $descriptors, $category_id, $site_id, $account_id );
	} // getConditionDescriptorsForCategory()

	/**
	 * Generic, metadata-driven condition-descriptor fields for ONE category - build-order
	 * step 2b, the admin-UI counterpart of ItemBuilderModel::resolveSingleConditionDescriptor()
	 * / resolveGradedConditionDescriptors(), which build the OUTBOUND payload from the same
	 * live getConditionDescriptorsForCategory() map. This builds the INBOUND form data those
	 * two resolvers need something valid to send: the "Condition description" dropdown
	 * options for condition 4000, and the "Professional grader" / "Grade" /
	 * "Certification number" fields for condition 2750.
	 *
	 * Replaces getTradingCardsConditionDescriptions()/getTradingCardsDescriptorFields() for
	 * the profile-edit and product-metabox screens. getTradingCardsCategories() and categoryUsesConditionDescriptors() are NOT
	 * touched by this method and stay the gate exactly as they are - this only changes what
	 * POPULATES the form once that gate has already said yes. The two legacy accessors
	 * above still exist unchanged because WPL_RestController.php (label->id lookups for the
	 * REST API, out of scope for this build step) still calls them directly.
	 *
	 * Matches descriptors to profile fields BY NAME, same rule and same order as
	 * ItemBuilderModel::resolveGradedConditionDescriptors(): "grader" is checked before
	 * "grade" (the names differ by one letter), "numerical" is skipped (Numerical grade has
	 * no profile field yet - build-order step 5, #74357) - so a value rendered here is
	 * guaranteed to be one the payload resolvers can send back out, and vice versa.
	 *
	 * No category-keyed sub-array anywhere in the result, unlike the retired static tables
	 * (grader_ids keyed by category id). That keying is what produced `array(...) + null`
	 * for any category not already in the hard-coded list
	 * (WooProductMetaBox.php:372) - a category with no
	 * live answer yet (cold cache, or a marketplace that reports none, e.g. EBAY_DE) returns
	 * empty 'values' arrays here, never null, so "array(...) + (...)" cannot fatal regardless
	 * of which category is asked about.
	 *
	 * @param string|int $category_id
	 * @param int|false  $site_id
	 * @param int|false  $account_id
	 * @return array {
	 *     'condition_4000' => array|[]  single-descriptor render spec, see
	 *                                    toConditionDescriptorRenderSpec(); [] when the live
	 *                                    map has no answer for condition 4000.
	 *     'condition_2750' => array(
	 *         'professional_grader'   => array|[],
	 *         'grade'                 => array|[],
	 *         'certification_number'  => array|[],
	 *         'numerical_grade'       => array|[],  coin descriptor 4 (3.8.18), [] for cards
	 *     ),
	 * }
	 */
	static function getConditionDescriptorFieldsForCategory( $category_id, $site_id = false, $account_id = false ) {

		$descriptor_map = self::getConditionDescriptorsForCategory( $category_id, $site_id, $account_id );

		$result = array(
			'condition_4000' => array(),
			'condition_2750' => array(
				'professional_grader'   => array(),
				'grade'                 => array(),
				'certification_number'  => array(),
				'numerical_grade'       => array(),
			),
		);

		// condition 4000 always carries exactly one descriptor (40001 "Card Condition" for
		// cards, 2 "Coin Condition" for coins) - same "not category-branched" rule as
		// ItemBuilderModel::resolveSingleConditionDescriptor().
		if ( isset( $descriptor_map[4000] ) && is_array( $descriptor_map[4000] ) ) {
			foreach ( $descriptor_map[4000] as $descriptor_id => $spec ) {
				$result['condition_4000'] = self::toConditionDescriptorRenderSpec( $descriptor_id, $spec );
				break; // exactly one, by design of the condition
			}
		}

		if ( isset( $descriptor_map[2750] ) && is_array( $descriptor_map[2750] ) ) {
			foreach ( $descriptor_map[2750] as $descriptor_id => $spec ) {
				$name  = isset( $spec['name'] ) ? $spec['name'] : '';
				$field = self::getGradedDescriptorProfileField( $descriptor_id, $name );

				if ( $field === null ) {
					// an unknown id with an unmeasured name - do not guess which form field it belongs to
					continue;
				}

				$result['condition_2750'][ $field ] = self::toConditionDescriptorRenderSpec( $descriptor_id, $spec );
			}
		}

		// 3.8.18 - trading cards: when eBay gave no usable answer (fetch failed, cold cache, or a
		// marketplace like EBAY_DE that reports no descriptors), fill the empty fields from the
		// static card tables 3.8.17 used, so the grader/grade selects are never empty for a card
		// seller. Filled per field: live data that IS there always wins.
		// 'fallback' tells the screens to show a notice instead of silently rendering.
		$result['fallback'] = false;
		if ( in_array( (string) $category_id, self::getTradingCardsCategories() ) ) {
			$static = self::getTradingCardsStaticDescriptorFields( $category_id );
			if ( empty( $result['condition_4000']['values'] ) ) {
				$result['condition_4000'] = $static['condition_4000'];
				$result['fallback']       = 'static';
			}
			foreach ( array( 'professional_grader', 'grade', 'certification_number' ) as $field ) {
				$is_text = ( $field === 'certification_number' );
				if ( $is_text ? empty( $result['condition_2750'][ $field ] ) : empty( $result['condition_2750'][ $field ]['values'] ) ) {
					$result['condition_2750'][ $field ] = $static['condition_2750'][ $field ];
					$result['fallback'] = 'static';
				}
			}
		} elseif ( empty( $result['condition_4000']['values'] )
			&& empty( $result['condition_2750']['professional_grader']['values'] )
			&& empty( $result['condition_2750']['grade']['values'] ) ) {
			// gate is open (stored descriptors exist) but nothing could be read - say so
			$result['fallback'] = 'none';
		}

		// 3.8.18 - coins: eBay requires "Numerical grade" (4) next to "Letter grade" (3) for a
		// graded coin. If eBay lists descriptor 4 but without a usable value list, show the
		// built-in list instead of leaving the required field empty.
		// 3.8.21 - the built-in list carries EBAY_US value ids. EBAY_GB numbers the same
		// descriptors differently (Letter grade MS/PR = 10, not 18; measured 2026-11-28 on cat 524),
		// so it is only used when the live Letter grade ids are the ones it was built for.
		if ( ( $result['condition_2750']['numerical_grade']['descriptor_id'] ?? '' ) !== ''
			&& empty( $result['condition_2750']['numerical_grade']['values'] ) ) {
			if ( self::coinNumericalGradeStaticFieldFits( $result['condition_2750']['grade']['values'] ?? array() ) ) {
				$result['condition_2750']['numerical_grade'] = self::getCoinNumericalGradeStaticField();
				$result['fallback'] = 'static';
			} elseif ( $result['fallback'] === false ) {
				$result['fallback'] = 'none';
			}
		}

		return apply_filters( 'wple_get_condition_descriptor_fields_for_category', $result, $category_id, $site_id, $account_id );
	} // getConditionDescriptorFieldsForCategory()

	/**
	 * 3.8.18 - which profile field feeds one graded (condition 2750) descriptor. Pure.
	 *
	 * By descriptor ID first, by name only for ids not listed here. eBay localizes
	 * conditionDescriptorName per marketplace: EBAY_DE answers "Bewertungsexperte" (27501),
	 * "Bewertung" (27502) and "Zertifikationsnummer" (27503) - measured live 2026-11-23 for
	 * 183454/261328/183050. Name matching alone found none of them, so on every non-English
	 * site a graded card went out with NO descriptors and eBay rejected it
	 * (21920355 "Bewertung (27502) ist ein erforderliches Feld"), while 3.8.17 sent the
	 * hard-coded ids. The ids are the measured ones: cards 27501/27502/27503, coins 1/3/4/5.
	 *
	 * Used by getConditionDescriptorFieldsForCategory() (form) and
	 * ItemBuilderModel::resolveGradedConditionDescriptors() (payload), so both always agree.
	 *
	 * @param string|int $descriptor_id
	 * @param string     $name  conditionDescriptorName as eBay sent it (any language)
	 * @return string|null  'professional_grader', 'grade', 'certification_number',
	 *                      'numerical_grade' (coins, descriptor 4), or null (unknown)
	 */
	public static function getGradedDescriptorProfileField( $descriptor_id, $name ) {
		$by_id = array(
			// trading cards
			'27501' => 'professional_grader',
			'27502' => 'grade',
			'27503' => 'certification_number',
			// coins
			'1'     => 'professional_grader',
			'3'     => 'grade',            // "Letter grade"
			'4'     => 'numerical_grade',  // "Numerical grade", depends on 3
			'5'     => 'certification_number',
		);
		$descriptor_id = (string) $descriptor_id;
		if ( isset( $by_id[ $descriptor_id ] ) ) {
			return $by_id[ $descriptor_id ];
		}

		// unknown id - English name matching; "grader" before "grade" (one letter apart)
		$name = (string) $name;
		if ( stripos( $name, 'numerical' ) !== false ) return 'numerical_grade';
		if ( stripos( $name, 'grader' ) !== false )    return 'professional_grader';
		if ( stripos( $name, 'grade' ) !== false )     return 'grade';
		if ( stripos( $name, 'certif' ) !== false )    return 'certification_number';
		return null;
	} // getGradedDescriptorProfileField()

	/**
	 * One descriptor spec, normalized for rendering. Pure - no WordPress, no eBay call.
	 *
	 * @param string|int $descriptor_id
	 * @param array      $spec  one entry of getConditionDescriptorsForCategory()'s per-condition array
	 * @return array
	 */
	private static function toConditionDescriptorRenderSpec( $descriptor_id, array $spec ) {
		return array(
			'descriptor_id'     => (string) $descriptor_id,
			'name'              => isset( $spec['name'] ) ? $spec['name'] : '',
			'mode'              => isset( $spec['mode'] ) ? $spec['mode'] : '',
			'usage'             => isset( $spec['usage'] ) ? $spec['usage'] : 'OPTIONAL',
			'max_length'        => isset( $spec['max_length'] ) ? $spec['max_length'] : null,
			'depends_on'        => isset( $spec['depends_on'] ) && is_array( $spec['depends_on'] ) ? $spec['depends_on'] : array(),
			'values'            => isset( $spec['values'] ) && is_array( $spec['values'] ) ? $spec['values'] : array(),
			'value_constraints' => isset( $spec['value_constraints'] ) && is_array( $spec['value_constraints'] ) ? $spec['value_constraints'] : array(),
		);
	} // toConditionDescriptorRenderSpec()


	static function getUPCEnabledForCategory( $category_id, $site_id = false, $account_id = false ) {

		// if site_id is empty, get it from account_id or default account
		if ( ! $site_id && ! $account_id ) {
			$account = WPLE()->accounts[ get_option('wplister_default_account_id') ];
			$site_id = $account->site_id;
		}
		if ( ! $site_id && $account_id ) {
			$account = WPLE()->accounts[ $account_id ];
			$site_id = $account->site_id;
		}

		// get category from db
		$category = self::getItem( $category_id, $site_id );
		if ( ! $category_id ) return array();
		if ( ! $category    ) return false;

		// if timestamp is recent, return category features
		if ( strtotime( $category['last_updated']  ) > strtotime('-1 month') ) {
			// WPLE()->logger->info('found recent category features from '.$category['last_updated'] );
			$features = maybe_unserialize( $category['features'] );
			if ( is_object($features) )
				return isset( $features->UPCEnabled ) ? $features->UPCEnabled : null;
		}
		WPLE()->logger->info('updating outdated category features (UPCEnabled) - last update: '.$category['last_updated'] );

		// fetch info from eBay
		WPLE()->initEC( $account_id );
		$result = WPLE()->EC->getCategoryConditions( $category_id );
		WPLE()->EC->closeEbay();

		// fetch updated category details from DB
		$category = self::getItem( $category_id, $site_id );
		$features = maybe_unserialize( $category['features'] );
		if ( is_object($features) ) {
			return isset( $features->UPCEnabled ) ? $features->UPCEnabled : null;
		}

		// nothing found
		return false;
	} // getUPCEnabledForCategory()

	static function getEANEnabledForCategory( $category_id, $site_id = false, $account_id = false ) {

		// if site_id is empty, get it from account_id or default account
		if ( ! $site_id && ! $account_id ) {
			$account = WPLE()->accounts[ get_option('wplister_default_account_id') ];
			$site_id = $account->site_id;
		}
		if ( ! $site_id && $account_id ) {
			$account = WPLE()->accounts[ $account_id ];
			$site_id = $account->site_id;
		}

		// get category from db
		$category = self::getItem( $category_id, $site_id );
		if ( ! $category_id ) return array();
		if ( ! $category    ) return false;

		// if timestamp is recent, return category features
		if ( strtotime( $category['last_updated']  ) > strtotime('-1 month') ) {
			// WPLE()->logger->info('found recent category features from '.$category['last_updated'] );
			$features = maybe_unserialize( $category['features'] );
			if ( is_object($features) )
				return isset( $features->EANEnabled ) ? $features->EANEnabled : null;
		}
		WPLE()->logger->info('updating outdated category features (EANEnabled) - last update: '.$category['last_updated'] );

		// fetch info from eBay
		WPLE()->initEC( $account_id );
		$result = WPLE()->EC->getCategoryConditions( $category_id );
		WPLE()->EC->closeEbay();

		// fetch updated category details from DB
		$category = self::getItem( $category_id, $site_id );
		$features = maybe_unserialize( $category['features'] );
		if ( is_object($features) ) {
			return isset( $features->EANEnabled ) ? $features->EANEnabled : null;
		}

		// nothing found
		return false;
	} // getEANEnabledForCategory()

	

	/* the following methods could go into another class, since they use wpdb instead of EbatNs_DatabaseProvider */
	
	static function getAll() {
		global $wpdb;	
		$table = $wpdb->prefix . self::table;
		$profiles = $wpdb->get_results("
			SELECT * 
			FROM $table
			ORDER BY cat_name
		", ARRAY_A);		

		return $profiles;		
	}

	static function getItem( $id, $site_id = false ) {
		global $wpdb;	
		$table = $wpdb->prefix . self::table;
		
		// when site is US (0), find eBay Motors categories (100) as well
		$where_site_sql = $site_id === false ? '' : "AND site_id ='".esc_sql($site_id)."'";
		if ( $site_id === 0 || $site_id === '0' ) $where_site_sql = "AND ( site_id = 0 OR site_id = 100 )";

        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name = {$wpdb->prefix} + class constant; the site fragment is a literal, an esc_sql() value inside quotes or a %d placeholder; ids are bound as placeholders.
        $item = $wpdb->get_row( $wpdb->prepare("
			SELECT * 
			FROM $table
			WHERE cat_id = %s
			$where_site_sql
		", $id
		), ARRAY_A);

		return $item;		
	}

	/**
	 * Root (top level) category ID and name for a category, resolved from the locally stored
	 * category tree - no eBay call. Returns 0 when the tree is not available locally or is
	 * broken, so callers can fail open instead of guessing.
	 *
	 * @param int|string $cat_id
	 * @param int|bool   $site_id
	 * @return array root category ID (0 = unknown) and root category name
	 */
	static function getRootCategory( $cat_id, $site_id = false ) {
		$cat_id = intval( $cat_id );
		if ( ! $cat_id ) return array( 0, '' );

		$seen = array();
		for ( $depth = 0; $depth < 12; $depth++ ) {
			// a self-referencing or circular tree must not spin here
			if ( isset( $seen[ $cat_id ] ) ) return array( 0, '' );
			$seen[ $cat_id ] = true;

			$row = self::getItem( $cat_id, $site_id );
			if ( ! $row ) return array( 0, '' );

			$parent = intval( $row['parent_cat_id'] );
			if ( ! $parent ) return array( intval( $row['cat_id'] ), (string) $row['cat_name'] );

			$cat_id = $parent;
		}

		return array( 0, '' );
	}

	/**
	 * Whether a category sits in eBay's Apparel/Footwear tree - the scope of eBay's size
	 * standardisation enforcement (FR/IT/ES 2026-08-31, DE/UK/CA 2026-09-08, AU 2026-09-15,
	 * US 2026-09-22, MSKU global 2026-10-20). Used by ItemBuilderModel::checkItem() to decide
	 * whether a generic value like "Does not apply" in a size aspect is fatal (#77327) or
	 * perfectly acceptable (Screen Size, Ring Size, Wheel Size, Band Size ...).
	 *
	 * Two offline signals, either is enough: the root category ID, and the root category name
	 * (eBay localises the name per site, hence the needles). Unknown root = false, so an
	 * incomplete local category tree can never block a listing that eBay would have accepted.
	 *
	 * @param int|string $cat_id
	 * @param int|bool   $site_id
	 * @return bool
	 */
	static function isApparelOrFootwearCategory( $cat_id, $site_id = false ) {
		list( $root_id, $root_name ) = self::getRootCategory( $cat_id, $site_id );
		if ( ! $root_id ) return false;

		// 11450 = "Clothing, Shoes & Accessories" / "Kleidung & Accessoires" / ...
		$root_ids = apply_filters( 'wple_apparel_root_category_ids', array( 11450 ), $cat_id, $site_id );
		if ( in_array( intval( $root_id ), array_map( 'intval', (array) $root_ids ), true ) ) return true;

		$needles = apply_filters( 'wple_apparel_root_category_needles', array(
			'clothing', 'clothes', 'kleidung', 'bekleidung', 'vetements', 'vêtements',
			'abbigliamento', 'ropa', 'kleding', 'shoes', 'schuhe', 'scarpe', 'chaussures',
			'calzado', 'footwear',
		), $cat_id, $site_id );

		$root_name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $root_name, 'UTF-8' ) : strtolower( $root_name );
		foreach ( (array) $needles as $needle ) {
			$needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $needle, 'UTF-8' ) : strtolower( (string) $needle );
			if ( $needle !== '' && false !== strpos( $root_name, $needle ) ) return true;
		}

		return false;
	}

	static function getCategoryName( $id, $site_id = null ) {
		global $wpdb;

		$table = $wpdb->prefix . self::table;
		$args = array( $id );
		$site_id_sql = '';

		if ( !is_null($site_id) ) {
		    $site_id_sql = " AND (site_id = %d";
			if ( $site_id == 0 ) {
				$site_id_sql .= " OR site_id = 100";
			}
			$site_id_sql .= ")";

		    $args[] = $site_id;
        }

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name = {$wpdb->prefix} + class constant; the site fragment is a literal, an esc_sql() value inside quotes or a %d placeholder; ids are bound as placeholders.
		$value = $wpdb->get_var( $wpdb->prepare("
			SELECT cat_name 
			FROM $table
			WHERE cat_id = %s
			$site_id_sql
		", $args ) );

		return $value;		
	}

	static function getCategoryType( $id, $site_id ) {
		global $wpdb;	
		$table = $wpdb->prefix . self::table;
		$ebay_motors_sql = $site_id == 0 ? 'OR site_id = 100' : '';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name = {$wpdb->prefix} + class constant; the site fragment is a literal, an esc_sql() value inside quotes or a %d placeholder; ids are bound as placeholders.
		$value = $wpdb->get_var( $wpdb->prepare("
			SELECT leaf 
			FROM $table
			WHERE cat_id    = %s
			  AND ( site_id = %s
			  $ebay_motors_sql )
		", $id, $site_id ) );		

		$value = apply_filters_deprecated('wplister_get_ebay_category_type', array($value, $id), '2.8.4', 'wple_get_ebay_category_type' );
		$value = apply_filters('wple_get_ebay_category_type', $value, $id );
		return $value ? 'leaf' : 'parent';
	}

	static function getChildrenOf( $id, $site_id ) {
		global $wpdb;	
		$table = $wpdb->prefix . self::table;
		$ebay_motors_sql = $site_id == 0 ? 'OR site_id = 100' : '';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name = {$wpdb->prefix} + class constant; the site fragment is a literal, an esc_sql() value inside quotes or a %d placeholder; ids are bound as placeholders.
		$items = $wpdb->get_results( $wpdb->prepare("
			SELECT DISTINCT * 
			FROM $table
			WHERE parent_cat_id = %s
			  AND ( site_id     = %s
			  $ebay_motors_sql )
		", $id, $site_id 
		), ARRAY_A);		

		return $items;		
	}

	static function getStoreCategoryName( $id ) {
		global $wpdb;	
		$table = $wpdb->prefix . 'ebay_store_categories';
		$value = $wpdb->get_var( $wpdb->prepare("
			SELECT cat_name 
			FROM $table
			WHERE cat_id = %s
		", $id ) );		

		return $value;		
	}
	static function getStoreCategoryType( $id, $account_id ) {
		global $wpdb;	
		// $this->tablename = $wpdb->prefix . self::table;
		$table = $wpdb->prefix . 'ebay_store_categories';
		$value = $wpdb->get_var( $wpdb->prepare("
			SELECT leaf 
			FROM $table
			WHERE cat_id     = %s
			  AND account_id = %s
		", $id, $account_id ) );		

		return $value ? 'leaf' : 'parent';		
	}
	static function getChildrenOfStoreCategory( $id, $account_id ) {
		global $wpdb;	
		$table = $wpdb->prefix . 'ebay_store_categories';
		$sortby = ( get_option( 'wplister_store_categories_sorting', 'default' ) == 'default' ) ? 'order' : 'cat_name';
		$items = $wpdb->get_results( $wpdb->prepare("
			SELECT DISTINCT * 
			FROM $table
			WHERE parent_cat_id = %s
			  AND account_id    = %s
			ORDER BY `$sortby` ASC
		", $id, $account_id 
		), ARRAY_A);		

		return $items;		
	}

	// recursive method to get entire store category tree
	static function getEntireStoreCategoryTree( $id, $account_id ) {		

		// get account
		$accounts = WPLE()->accounts;
		$account  = isset( $accounts[ $account_id ] ) ? $accounts[ $account_id ] : false;
		if ( ! $account ) die('Invalid account!');

		// get StoreURL for account
		$user_details = maybe_unserialize( $account->user_details );
		$StoreURL     = $user_details->StoreURL;

		$items = self::getChildrenOfStoreCategory( $id, $account_id );
		foreach ( $items as &$item ) {

			// add store url
			$item['url'] = $StoreURL . '/?_fsub=' . $item['cat_id'];

			// these should be left out when returning JSON
			unset( $item['parent_cat_id'] );
			unset( $item['wp_term_id'] );
			unset( $item['version'] );
			unset( $item['site_id'] );
			unset( $item['account_id'] );

			if ( $item['leaf']      ) continue;
			if ( $item['level'] > 5 ) continue;
			$item['children'] = self::getEntireStoreCategoryTree( $item['cat_id'], $account_id );
		}

		return $items;		
	}


		
	/* recursively get full ebay category name */	
	static function getFullEbayCategoryName( $cat_id, $site_id = false ) {
		global $wpdb;
		$table = $wpdb->prefix . self::table;

		if ( intval($cat_id) == 0 ) return null;
		if ( $site_id === false ) $site_id = get_option('wplister_ebay_site_id');
		$ebay_motors_sql = $site_id == 0 ? 'OR site_id = 100' : '';

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name = {$wpdb->prefix} + class constant; the site fragment is a literal, an esc_sql() value inside quotes or a %d placeholder; ids are bound as placeholders.
		$result = $wpdb->get_row( $wpdb->prepare("
			SELECT * 
			FROM $table
			WHERE cat_id    = %s
			  AND ( site_id = %s
			  $ebay_motors_sql )
		", $cat_id, $site_id ) );

		if ( $result ) { 
			if ( $result->parent_cat_id != 0 ) {
				$parentname = self::getFullEbayCategoryName( $result->parent_cat_id, $site_id ) . ' &raquo; ';
			} else {
				$parentname = '';
			}
			return $parentname . $result->cat_name;
		}

		// if there is a category ID, but no category found, return warning
        return '<span style="color:darkred;">' . __( 'Unknown category ID', 'wp-lister-for-ebay' ).': '.$cat_id . '</span>';
	}

	/* recursively get full store category name */	
	static function getFullStoreCategoryName( $cat_id, $account_id = false ) {
		global $wpdb;
		if ( intval($cat_id) == 0 ) return null;
		if ( ! $account_id ) $account_id = get_option('wplister_default_account_id');

		$result = $wpdb->get_row( $wpdb->prepare("
			SELECT * 
			FROM {$wpdb->prefix}ebay_store_categories
			WHERE cat_id     = %s
			  AND account_id = %s
		", $cat_id, $account_id ) );
		// $result = $wpdb->get_row('SELECT * FROM '.$wpdb->prefix.'ebay_store_categories WHERE cat_id = '.$cat_id.' AND account_id = '.$account_id );

		if ( $result ) { 
			if ( $result->parent_cat_id != 0 ) {
				$parentname = self::getFullStoreCategoryName( $result->parent_cat_id, $account_id ) . ' &raquo; ';
			} else {
				$parentname = '';
			}
			return $parentname . $result->cat_name;
		}

		// if there is a category ID, but no category found, return warning
        return '<span style="color:darkred;">' . __( 'Unknown category ID', 'wp-lister-for-ebay' ).': '.$cat_id . '</span>';
	}

	public static function getTradingCardsCategories() {
	    return ['183050', '183454', '261328'];
    }

	/**
	 * Single source of truth for "does this category's condition_description mean a
	 * free-text ConditionDescription, or a structured ConditionDescriptors value id" -
	 * the two-meanings trap.
	 *
	 * This is intentionally still the hard-coded trading-card whitelist, NOT
	 * getConditionDescriptorsForCategory() directly, even though build-order step 4
	 * calls for "coupling the suppression to the accessor". Measured reason it stays
	 * this way for THIS commit:
	 *
	 *  - the descriptor transient for a category is warmed as a side effect of the
	 *    UNCONDITIONAL getConditionsForCategory() call every profile-edit page load
	 *    already makes (ProfilesPage.php, regardless of category). On EBAY_US that
	 *    transient genuinely reports descriptors for coin categories today (measured
	 *    2026-08-11/2026-10-14). Checking
	 *    the accessor alone (or accessor-OR-list) would therefore start suppressing the
	 *    free-text ConditionDescription for every EXISTING coin seller the next time
	 *    their page loads - without the replacement ConditionDescriptors block, because
	 *    that only gets emitted inside this same whitelist until the renderer for the
	 *    three static tables (steps 2's remaining half, and steps 5-6) ships. That is
	 *    strictly worse than today for those sellers - free text AND structured
	 *    descriptors both missing - which is exactly the regression to
	 *    avoid.
	 *  - checking accessor-AND-list (narrowing only) is almost safe, but EBAY_DE reports
	 *    zero descriptors for ANY category, cards included (measured 2026-07-31, 51,634
	 *    conditions, zero descriptors) - so an accessor-AND-list check would flip
	 *    suppression OFF for every DE trading-card seller, which is a behaviour change
	 *    hard constraint #1 forbids just as much as the coin case.
	 *
	 * Net effect: no accessor-driven combination of this one boolean can both (a) never
	 * widen past the three known categories and (b) never narrow away from them. The
	 * list is therefore kept as the floor and the ceiling. What DOES become accessor-
	 * driven in this build (see ItemBuilderModel::resolveSingleConditionDescriptor() /
	 * resolveGradedConditionDescriptors()) is which NameID gets sent once this gate is
	 * already true - that part is provably safe because the live eBay data for the
	 * three card categories is a superset of (183454/40001, 2750's 27501/27502/27503)
	 * or identical to (183454/40001) the historical hard-coded tables, measured
	 * 2026-08-26.
	 *
	 * Widening this past the whitelist is exactly the "opening the gate" the hard
	 * constraints forbid until the renderer exists - that is a later commit's job.
	 *
	 * UPDATE #77642 (2026-11-15): the renderer exists now (step 2b) and the profile selects
	 * have an explicit empty option (step 6 minimum), so the gate is opened data-driven:
	 * the card list stays the floor (unchanged on every marketplace), and beyond it the gate
	 * opens only for categories whose stored row has eBay-supplied descriptors for 4000/2750
	 * - see categoryHasStoredConditionDescriptors(). No row / no stored data = closed, as before.
	 */
	public static function categoryUsesConditionDescriptors( $category_id, $site_id = false, $account_id = false ) {
		// floor: the three trading-card categories keep exactly the old behaviour, on every
		// marketplace (EBAY_DE reports zero descriptors, cards included - see above)
		if ( in_array( $category_id, self::getTradingCardsCategories() ) ) {
			return true;
		}

		// #77642 gate flip (readiness review 2026-11-15 step 1): any other category opens only
		// when its STORED category row already carries eBay-supplied descriptor metadata for a
		// condition the renderer handles (4000 single descriptor, 2750 graded). A row without
		// that data - or no row at all - keeps the gate closed, i.e. exactly the old behaviour.
		return self::categoryHasStoredConditionDescriptors( $category_id, $site_id, $account_id );
	}

	/**
	 * True when the locally stored category row has non-empty eBay-supplied condition
	 * descriptors (features->condition_descriptors, written by
	 * refreshConditionsFromMarketplaceApi()) for condition 4000 or 2750.
	 *
	 * Read-only on purpose: no refresh, no eBay call, no site-map transient. The gate must
	 * never trigger an API sweep and must never open on data that is not stored yet - a cold
	 * row is "closed", same as before the flip.
	 *
	 * @param string|int $category_id
	 * @param int|false  $site_id
	 * @param int|false  $account_id
	 * @return bool
	 */
	public static function categoryHasStoredConditionDescriptors( $category_id, $site_id = false, $account_id = false ) {
		if ( ! $category_id ) {
			return false;
		}

		// resolve the site the same way getConditionDescriptorsForCategory() does
		if ( ( $site_id === false || $site_id === null || $site_id === '' ) && $account_id && isset( WPLE()->accounts[ $account_id ] ) ) {
			$site_id = WPLE()->accounts[ $account_id ]->site_id;
		}
		if ( ( $site_id === false || $site_id === null || $site_id === '' ) && ! empty( WPLE()->accounts ) ) {
			$account = WPLE()->accounts[ get_option('wplister_default_account_id') ] ?? false;
			$site_id = $account ? $account->site_id : false;
		}
		if ( $site_id === null || $site_id === '' ) {
			$site_id = false;
		}

		$category = self::getItem( $category_id, $site_id );
		if ( ! $category || empty( $category['features'] ) ) {
			return false;
		}

		$features = maybe_unserialize( $category['features'] );
		if ( ! is_object( $features ) || empty( $features->condition_descriptors ) || ! is_array( $features->condition_descriptors ) ) {
			return false;
		}

		$descriptors = $features->condition_descriptors;
		$has = ( ! empty( $descriptors[4000] ) && is_array( $descriptors[4000] ) )
			|| ( ! empty( $descriptors[2750] ) && is_array( $descriptors[2750] ) );

		return (bool) apply_filters( 'wple_category_has_stored_condition_descriptors', $has, $category_id, $site_id, $account_id );
	}

	public static function getTradingCardsConditionDescriptions() {
		$conditions_and_descriptions = [
			261328 => [
				400010  => 'Near mint or better',
				400011  => 'Excellent',
				400012  => 'Very good',
				400013  => 'Poor'
			],
			183050  => [
				400010  => 'Near mint or better',
				400011  => 'Excellent',
				400012  => 'Very good',
				400013  => 'Poor'
			],
			183454  => [
				400010  => 'Near mint or better',
				400015  => 'Lightly Played (Excellent)',
				400016  => 'Moderately Played (Very Good)',
				400017  => 'Heavily Played (Poor)',
			]
		];
		return $conditions_and_descriptions;
	}

	public static function getTradingCardsDescriptorFields() {
		$fields = [
			27501   => [
				'name'  => 'Professional Grader',
				'grader_ids'  => [
					183050 => [
						275010  => 'PSA',
						275011  => 'BCCG',
						275012  => 'BVG',
						275013  => 'BGS',
						275015  => 'CGC',
						275016  => 'SGC',
						275017  => 'KSA',
						275018  => 'GMA',
						275019  => 'HGA',
						2750110 => 'ISA',
						2750112 => 'GSG',
						2750113 => 'PGS',
						2750114 => 'MNT',
						2750115 => 'TAG',
						2750116 => 'Rare',
						2750117 => 'RCG',
						2750120 => 'CGA',
						2750123 => 'Other'
					],
					261328 => [
						275010  => 'PSA',
						275011  => 'BCCG',
						275012  => 'BVG',
						275013  => 'BGS',
						275014  => 'CSG',
						275015  => 'CGC',
						275016  => 'SGC',
						275017  => 'KSA',
						275018  => 'GMA',
						275019  => 'HGA',
						2750110 => 'ISA',
						2750112 => 'GSG',
						2750113 => 'PGS',
						2750114 => 'MNT',
						2750115 => 'TAG',
						2750116 => 'Rare',
						2750117 => 'RCG',
						2750120 => 'CGA',
						2750123 => 'Other'
					],
					183454 => [
						275010  => 'PSA',
						275011  => 'BCCG',
						275012  => 'BVG',
						275013  => 'BGS',
						275015  => 'CGC',
						275016  => 'SGC',
						275017  => 'KSA',
						275018  => 'GMA',
						275019  => 'HGA',
						2750110 => 'ISA',
						2750111 => 'PCA',
						2750112 => 'GSG',
						2750113 => 'PGS',
						2750114 => 'MNT',
						2750115 => 'TAG',
						2750116 => 'Rare',
						2750117 => 'RCG',
						2750118 => 'PCG',
						2750119 => 'Ace',
						2750120 => 'CGA',
						2750121 => 'TCG',
						2750122 => 'ARK',
						2750123 => 'Other'
					],
				]
			],
			27502   => [
				'name'  => 'Grade',
				'grade_ids' => [
					275020  => 10,
					275021  => 9.5,
					275022  => 9,
					275023  => 8.5,
					275024  => 8,
					275025  => 7.5,
					275026  => 7,
					275027  => 6.5,
					275028  => 6,
					275029  => 5.5,
					2750210 => 5,
					2750211 => 4.5,
					2750212 => 4,
					2750213 => 3.5,
					2750214 => 3,
					2750215 => 2.5,
					2750216 => 2,
					2750217 => 1.5,
					2750218 => 1,
					2750219 => 'Authentic',
					2750220 => 'Authentic Altered',
					2750221 => 'Authentic - Trimmed',
					2750222 => 'Authentic - Coloured'
				]
			],
			27503 => [
				'name'  => 'Certification Number',
				'value' => ''
			]
		];

		return $fields;
	}

	/**
	 * 3.8.18 - the static trading-card tables above in the render-spec shape of
	 * getConditionDescriptorFieldsForCategory(). Used only as a fallback for the three card
	 * categories when eBay gave no usable descriptor data. The ids are the ones 3.8.17 sent.
	 *
	 * @param string|int $category_id  one of getTradingCardsCategories()
	 * @return array  same shape as getConditionDescriptorFieldsForCategory() (without 'fallback')
	 */
	public static function getTradingCardsStaticDescriptorFields( $category_id ) {
		$descriptions = self::getTradingCardsConditionDescriptions();
		$fields       = self::getTradingCardsDescriptorFields();
		$category_id  = (int) $category_id;

		return array(
			'condition_4000' => self::toConditionDescriptorRenderSpec( '40001', array(
				'name'   => 'Card Condition',
				'mode'   => 'SELECTION_ONLY',
				'usage'  => 'REQUIRED',
				'values' => $descriptions[ $category_id ] ?? array(),
			) ),
			'condition_2750' => array(
				'professional_grader'  => self::toConditionDescriptorRenderSpec( '27501', array(
					'name'   => $fields[27501]['name'],
					'mode'   => 'SELECTION_ONLY',
					'usage'  => 'REQUIRED',
					'values' => $fields[27501]['grader_ids'][ $category_id ] ?? array(),
				) ),
				'grade'                => self::toConditionDescriptorRenderSpec( '27502', array(
					'name'   => $fields[27502]['name'],
					'mode'   => 'SELECTION_ONLY',
					'usage'  => 'REQUIRED',
					'values' => $fields[27502]['grade_ids'],
				) ),
				'certification_number' => self::toConditionDescriptorRenderSpec( '27503', array(
					'name'       => $fields[27503]['name'],
					'mode'       => 'FREE_TEXT',
					'usage'      => 'OPTIONAL',
					'max_length' => 30,
				) ),
			),
		);
	}

	/**
	 * 3.8.18 - built-in render spec for coin descriptor 4 "Numerical grade", used when eBay's
	 * answer has no usable list for it. Values and the letter-grade constraint of each value
	 * (descriptor 3) are eBay's own, measured for EBAY_US 139806/39464 on 2026-10-14: e.g. 65 (value 55) is only
	 * valid with letter grade MS/PR (value 18), "None" (77) with every letter grade.
	 *
	 * @return array  render spec, see toConditionDescriptorRenderSpec()
	 */
	/**
	 * 3.8.21 - may getCoinNumericalGradeStaticField() stand in for this marketplace? Pure.
	 *
	 * Its value ids and Letter grade constraints are the EBAY_US ones (MS/PR = 18 ... P = 52).
	 * EBAY_GB sends the same descriptor ids 1-5 for coins but its own value ids (MS/PR = 10,
	 * AU = 11, ... P = 41; Numerical grade 14-64) - measured 2026-11-28, category 524. With
	 * GB ids the built-in list would offer grades no GB Letter grade can satisfy. So: only
	 * when every live Letter grade id is one of the EBAY_US ids the built-in list refers to.
	 *
	 * @param array $letter_grade_values  live descriptor 3 values (value_id => label)
	 * @return bool
	 */
	public static function coinNumericalGradeStaticFieldFits( $letter_grade_values ) {
		if ( empty( $letter_grade_values ) || ! is_array( $letter_grade_values ) ) {
			return false;
		}
		$us_letter_ids = array( '18', '19', '20', '46', '47', '48', '49', '50', '51', '52' );
		$live_ids      = array_map( 'strval', array_keys( $letter_grade_values ) );
		return array_diff( $live_ids, $us_letter_ids ) === array();
	}

	public static function getCoinNumericalGradeStaticField() {
		$by_letter = array(
			'18' => array( '32' => '70', '25' => '69', '26' => '68', '53' => '67', '54' => '66', '55' => '65',
			               '56' => '64', '57' => '63', '58' => '62', '59' => '61', '60' => '60' ), // MS/PR
			'19' => array( '27' => '58', '28' => '55', '29' => '53', '61' => '50' ),                 // AU
			'20' => array( '30' => '45', '31' => '40' ),                                             // EX/XF
			'46' => array( '62' => '35', '63' => '30', '64' => '25', '65' => '20' ),                 // VF
			'47' => array( '66' => '15', '67' => '12' ),                                             // F
			'48' => array( '68' => '10', '69' => '8' ),                                              // VG
			'49' => array( '70' => '6', '71' => '4' ),                                               // G
			'50' => array( '72' => '3' ),                                                            // AG
			'51' => array( '73' => '2' ),                                                            // FR
			'52' => array( '74' => '1' ),                                                            // P
		);
		$values = array(); $constraints = array();
		foreach ( $by_letter as $letter_id => $grades ) {
			foreach ( $grades as $value_id => $label ) {
				$values[ (string) $value_id ]      = $label;
				$constraints[ (string) $value_id ] = array( '3' => array( (string) $letter_id ) );
			}
		}
		$values['77']      = 'None';
		$constraints['77'] = array( '3' => array_map( 'strval', array_keys( $by_letter ) ) );

		return self::toConditionDescriptorRenderSpec( '4', array(
			'name'              => 'Numerical grade',
			'mode'              => 'SELECTION_ONLY',
			'usage'             => 'REQUIRED',
			'depends_on'        => array( '3' ),
			'values'            => $values,
			'value_constraints' => $constraints,
		) );
	}

	/**
	 * 3.8.18 - admin notice text for getConditionDescriptorFieldsForCategory()['fallback'],
	 * or '' when the fields came from eBay. Shown on the profile and product edit screens.
	 */
	public static function getConditionDescriptorFallbackMessage( $fallback ) {
		if ( $fallback === 'static' ) {
			return __( 'WP-Lister could not load the current condition details (grader, grade, card condition) for this category from eBay. The built-in list is shown instead. Please check your eBay account connection, then refresh the category under Settings > Categories.', 'wp-lister-for-ebay' );
		}
		if ( $fallback === 'none' ) {
			return __( 'WP-Lister could not load the condition details (grader, grade, condition) for this category from eBay, and no stored copy is available. Items in this category will be listed without these details until they can be loaded. Please check your eBay account connection, then refresh the category under Settings > Categories.', 'wp-lister-for-ebay' );
		}
		return '';
	}

} // class EbayCategoriesModel
