<?php
/**
 * EbayOrdersModel class
 *
 * responsible for managing orders and talking to ebay
 *
 */

class EbayOrdersModel extends WPL_Model {

	const TABLENAME = 'ebay_orders';

	var $_session;
	/* @var EbatNs_ServiceProxy */
	var $_cs;

	var $count_total    = 0;
	var $count_skipped  = 0;
	var $count_updated  = 0;
	var $count_inserted = 0;
	var $count_failed   = 0;
	var $report         = array();
	var $ModTimeTo      = false;
	var $ModTimeFrom    = false;
	var $NumberOfDays   = false;
	var $found_orders   = array();
	var $found_ids      = array();
	var $duplicate_ids  = array();

	var $total_items;
	var $total_pages;
	var $current_page;
	var $current_lastdate;

	public function __construct() {
		parent::__construct();

		global $wpdb;
		$this->tablename = $wpdb->prefix . 'ebay_orders';
	}

    public function updateActiveOrders( $session ) {
        global $wpdb;

        $last_order_date = $this->getDateOfLastOrder( $this->account_id );

        if ( $last_order_date ) {
        $orders = $wpdb->get_col( $wpdb->prepare("SELECT order_id FROM {$wpdb->prefix}ebay_orders WHERE CompleteStatus = 'Active' AND LastTimeModified < %s", $last_order_date ) );

        if ( $orders ) {
            $this->updateOrders( $session, false, 1, $orders );
        }
        }
    }

	function updateOrders( $session, $days = false, $current_page = 1, $order_ids = false ) {
		WPLE()->logger->info('*** updateOrders('.$days.') - page '.$current_page);

		// this is a cron job if no number of days and no order IDs are requested
		$is_cron_job = $days == false && $order_ids == false ? true : false;

		$this->initServiceProxy($session);

		// set request handler
		$this->_cs->setHandler( 'OrderType', array( & $this, 'handleOrderType' ) );
		// $this->_cs->setHandler( 'PaginationResultType', array( & $this, 'handlePaginationResultType' ) );

		// build request
		$req = new GetOrdersRequestType();
		$req->setOrderRole( 'Seller' );
		$req->setIncludeFinalValueFee( true );
		// $req->setIncludeContainingOrder(true);

		// check if we need to calculate lastdate
        // check if we need to calculate lastdate
        if ( $this->current_lastdate ) {
            $lastdate = $this->current_lastdate;
            WPLE()->logger->info('used current_lastdate from last run: '.$lastdate);
        } else {

            // period 30 days, which is the maximum allowed
            //$now = time();
            $now = gmdate('U');
            $lastdate = $this->getDateOfLastOrder( $this->account_id );
            WPLE()->logger->info("getDateOfLastOrder( {$this->account_id} ) returned: ".$lastdate);
            if ($lastdate) {
                $lastdate = mysql2date('U', $lastdate);
                // Add 1 second to prevent re-fetching the same order (ModTimeFrom is inclusive)
                $lastdate = $lastdate + 1;
            }

            // if last date is older than 30 days (eBay's ModTimeFrom limit):
            // - account has order history -> there is a gap (cron/token down, site moved),
            //   so fetch as far back as eBay allows instead of only the last day (#78104).
            //   29 days leaves headroom for clock skew; a numeric lastdate is cached in
            //   current_lastdate, so every page of this run uses the same window.
            // - no history at all -> keep the 1-day default for fresh accounts.
            if ( $lastdate && $lastdate < $now - 3600 * 24 * 30 ) {
                $lastdate = $now - 3600 * 24 * 29;
                WPLE()->logger->info('last order older than 30 days - order gap, using ModTimeFrom 29 days back: '.$lastdate);
            } elseif ( $lastdate < $now - 3600 * 24 * 30 ) {
                WPLE()->logger->info('resetting lastdate - fall back default ');
                $lastdate = false;
            }

        }

        // save lastdate for next page
        $this->current_lastdate = $lastdate;

		// fetch orders by IDs
		if ( is_array( $order_ids ) ) {
			$OrderIDArray = new OrderIDArrayType();
			foreach ( $order_ids as $id ) {
                /**
                 * Since 3.0.6, $order_ids now contain raw eBay order IDs and not the internal IDs from WP-Lister
                 */
                //$order = $this->getItem( $id );
                //$OrderIDArray->addOrderID( $order['order_id'] );
                $OrderIDArray->addOrderID( $id );
			}
			$req->setOrderIDArray( $OrderIDArray );
		// parameter $days
		} elseif ( $days ) {
			$req->NumberOfDays  = $days;
			$this->NumberOfDays = $days;
			WPLE()->logger->info('NumberOfDays: '.$req->NumberOfDays);

		// default: orders since last change
		} elseif ( $lastdate ) {
			$req->ModTimeFrom  = gmdate( 'Y-m-d H:i:s', $lastdate );
			$req->ModTimeTo    = gmdate( 'Y-m-d H:i:s', time() );
			$this->ModTimeFrom = $req->ModTimeFrom;
			$this->ModTimeTo   = $req->ModTimeTo;
			WPLE()->logger->info('lastdate: '.$lastdate);
			WPLE()->logger->info('ModTimeFrom: '.$req->ModTimeFrom);
			WPLE()->logger->info('ModTimeTo: '.$req->ModTimeTo);

		// fallback: one day (max allowed by ebay: 30 days)
		} else {
			$days = 1;
			$req->NumberOfDays  = $days;
			$this->NumberOfDays = $days;
			WPLE()->logger->info('NumberOfDays (fallback): '.$req->NumberOfDays);
		}


		// $req->DetailLevel = $Facet_DetailLevelCodeType->ReturnAll;
		//if ( ! $this->is_ajax() ) $req->setDetailLevel('ReturnAll');
        // set DetailLevel to return all data to include external transactions
        $req->setDetailLevel('ReturnAll');

		// set pagination for first page
		$custom_page_size   = get_option( 'wplister_fetch_orders_page_size', 50 );
		$items_per_page     = $is_cron_job ? $custom_page_size : 100; // For GetOrders, the maximum value is 100 and the default value is 25 (which is too low in some rare cases)
		$this->current_page = $current_page;

		$Pagination = new PaginationType();
		$Pagination->setEntriesPerPage( $items_per_page );
		$Pagination->setPageNumber( $this->current_page );
		$req->setPagination( $Pagination );


		// get orders (single page)
		WPLE()->logger->info('fetching orders - page '.$this->current_page);
		$res = $this->_cs->GetOrders( $req );

		$this->total_pages = $res->PaginationResult->TotalNumberOfPages;
		$this->total_items = $res->PaginationResult->TotalNumberOfEntries;

		// get order with pagination helper (doesn't work as expected)
		// EbatNs_PaginationHelper($proxy, $callName, $request, $responseElementToMerge = '__COUNT_BY_HANDLER', $maxEntries = 200, $pageSize = 200, $initialPage = 1)
		// $helper = new EbatNs_PaginationHelper( $this->_cs, 'GetOrders', $req, 'OrderArray', 20, 10, 1);
		// $res = $helper->QueryAll();

		// process order data collected by handleOrderType()
		$this->processFoundOrders();

		// handle response and check if successful
		if ( $this->handleResponse($res) ) {
			WPLE()->logger->info( "*** Orders updated successfully." );
			// WPLE()->logger->info( "*** PaginationResult:".print_r($res->PaginationResult,1) );
			// WPLE()->logger->info( "*** processed response:".print_r($res,1) );

			WPLE()->logger->info( "*** current_page : ".$this->current_page );
			WPLE()->logger->info( "*** total_pages  : ".$this->total_pages );
			WPLE()->logger->info( "*** total_items  : ".$this->total_items );

			WPLE()->logger->info( "** count_inserted: ".$this->count_inserted );
			WPLE()->logger->info( "** count_updated : ".$this->count_updated );
			WPLE()->logger->info( "** count_skipped : ".$this->count_skipped );
			WPLE()->logger->info( "** count_failed  : ".$this->count_failed );

			// fetch next page recursively.
			// Cron mode used to stop after the first page that inserted a new order. The next run
			// starts at the newest LastTimeModified in the database, so orders on page 2+ that were
			// older than that were never fetched (a backlog larger than the page size lost orders, #77995).
			// Now cron follows HasMoreOrders too, capped per run to keep the request time bounded.
			if ( $res->HasMoreOrders && self::shouldFetchNextPage( $is_cron_job, $this->current_page ) ) {
				$this->current_page++;
				$this->updateOrders( $session, $days, $this->current_page );
			} elseif ( $res->HasMoreOrders ) {
				WPLE()->logger->warn( '*** Cron order sync stopped at page '.$this->current_page.' of '.$this->total_pages.' (wplister_fetch_orders_max_pages). Run "Update orders" manually with a number of days to fetch the rest.' );
			}


		} else {
			WPLE()->logger->error( "Error on orders update".print_r( $res, 1 ) );
		}
	}

	/**
	 * Whether to fetch the next GetOrders page. Manual (days / order IDs) runs follow every page;
	 * cron runs follow up to wplister_fetch_orders_max_pages pages (default 20, i.e. 1000 orders at page size 50).
	 */
	static function shouldFetchNextPage( $is_cron_job, $current_page ) {
		if ( ! $is_cron_job ) return true;
		$max_pages = intval( get_option( 'wplister_fetch_orders_max_pages', 20 ) );
		if ( $max_pages < 1 ) $max_pages = 20;
		return $current_page < $max_pages;
	}

	// function handlePaginationResultType( $type, $Detail ) {
	// 	//#type $Detail PaginationResultType
	// 	$this->total_pages = $Detail->TotalNumberOfPages;
	// 	$this->total_items = $Detail->TotalNumberOfEntries;
	// 	WPLE()->logger->info( 'handlePaginationResultType()'.print_r( $Detail, 1 ) );
	// }

	function handleOrderType( $type, $Detail ) {

		// check if OrderID was already seen in this request
		if ( in_array( $Detail->OrderID, $this->found_ids ) ) {
			$this->duplicate_ids[] = $Detail->OrderID;
		}

		// add order $Detail to found orders
		$this->found_orders[] = $Detail;
		$this->found_ids[]    = $Detail->OrderID;

		// this will remove item from result
		return true;
	}

	function processFoundOrders() {
		foreach ( $this->found_orders as $Detail ) {
			$this->processOrderType( $Detail );
		}
	}

	function processOrderType( $Detail ) {

		// skip OrderID if it occurs more than once in this request #38475
		if ( in_array( $Detail->OrderID, $this->duplicate_ids ) ) return;

		// map OrderType to DB columns
		$data = $this->mapItemDetailToDB( $Detail );
		// WPLE()->logger->info( 'handleOrderType() mapped data: '.print_r( $data, 1 ) );

		// skip invalid orders
		if ( ! $data ) return;

		// insert or update eBay Order record
		$this->insertOrUpdate( $data, $Detail );
	}

	/**
	 * Insert or update one eBay order - but never for the same eBay OrderID in two runs at once #72849
	 *
	 * Two overlapping order imports (cron + manual "Update orders", or two cron runs after a reconnect with a
	 * backlog) used to process the same eBay order in parallel: both runs found no processed transaction and
	 * no WooCommerce order yet, so both reduced stock and both created a WooCommerce order.
	 * A second run for the same OrderID now waits until the first one is done, then sees its results.
	 * The guard also covers every line item (OrderLineItemID / TransactionID) of the order, so a combined order
	 * (new OrderID) and the original single order can't reduce stock for the same sale in parallel either.
	 */
	function insertOrUpdate( $data, $Detail ) {
		$ebay_order_id = $data['order_id'];
		$guard_keys    = self::getOrderGuardKeys( $data );

		if ( ! self::acquireOrderGuards( $guard_keys ) ) {
			WPLE()->logger->warn( 'insertOrUpdate(): eBay order '.$ebay_order_id.' is being processed by another run - skipped in this run' );
			$this->addToReport( 'skipped', $data );
			return false;
		}

		try {
			return $this->insertOrUpdateGuarded( $data, $Detail );
		} finally {
			self::releaseOrderGuards( $guard_keys );
		}
	}

	/**
	 * Guard keys for one eBay order: the OrderID plus one key per line item #72849
	 * Sorted, so two runs always take them in the same order.
	 */
	static function getOrderGuardKeys( $data ) {
		$keys    = array( (string) $data['order_id'] );
		$Details = isset( $data['details'] ) ? maybe_unserialize( $data['details'] ) : false;

		// Read the property into a variable first, then test the variable. $Details is an EbatNs
		// OrderType: TransactionArray is a protected property behind __get(), and EbatNs_SimpleType
		// has no __isset() - so empty( $Details->TransactionArray ) is ALWAYS true on the real object
		// and the line item keys were never taken. Do not put isset()/empty() back on the property.
		$transactions = is_object( $Details ) ? $Details->TransactionArray : null;

		if ( is_array( $transactions ) ) {
			foreach ( $transactions as $Transaction ) {
				if ( ! is_object( $Transaction ) ) continue;
				$transaction_id = TransactionsModel::getRealTransactionID( $Transaction->TransactionID, $Transaction->OrderLineItemID );
				if ( $transaction_id ) $keys[] = 'line:' . $transaction_id;
			}
		}

		$keys = array_values( array_unique( $keys ) );
		sort( $keys, SORT_STRING );
		return $keys;
	}

	static function acquireOrderGuards( $keys, $max_wait = null ) {
		$taken = array();
		foreach ( $keys as $key ) {
			if ( ! self::acquireOrderGuard( $key, $max_wait ) ) {
				foreach ( array_reverse( $taken ) as $k ) self::releaseOrderGuard( $k );
				return false;
			}
			$taken[] = $key;
		}
		return true;
	}

	static function releaseOrderGuards( $keys ) {
		foreach ( array_reverse( $keys ) as $key ) self::releaseOrderGuard( $key );
	}

	const ORDER_GUARD_PREFIX    = 'wple_order_guard_';
	const ORDER_GUARD_STALE_SEC = 600; // a guard older than 10 minutes belongs to a run that died

	static $held_order_guards = array();
	static $order_guard_shutdown_registered = false;

	/**
	 * Take the per-eBay-order guard #72849
	 *
	 * INSERT IGNORE on the unique option_name is atomic in MySQL - exactly one of two concurrent runs gets the row
	 * (same pattern as WP_Upgrader::create_lock()). add_option() is not usable here: it runs
	 * INSERT ... ON DUPLICATE KEY UPDATE, which succeeds for the second run as well.
	 *
	 * @param string $ebay_order_id
	 * @param int|null $max_wait seconds to wait for another run to finish this order
	 * @return bool true if this run may process the order
	 */
	static function acquireOrderGuard( $ebay_order_id, $max_wait = null ) {
		global $wpdb;
		$name = self::ORDER_GUARD_PREFIX . md5( $ebay_order_id );

		// re-entrant within the same request
		if ( isset( self::$held_order_guards[ $name ] ) ) {
			self::$held_order_guards[ $name ]['depth']++;
			return true;
		}

		if ( $max_wait === null ) {
			$max_wait = (int) apply_filters( 'wple_order_guard_max_wait', 30, $ebay_order_id );
		}
		$deadline  = microtime( true ) + $max_wait;
		$took_over = false;

		while ( true ) {
			$token  = time() . '|' . uniqid( '', true );
			$result = $wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO `{$wpdb->options}` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'no' )",
				$name, $token
			) );

			if ( $result === false ) {
				// DB error - don't block order processing because of the guard, behave as before
				WPLE()->logger->error( 'acquireOrderGuard(): could not write guard for eBay order '.$ebay_order_id.' - MySQL said: '.$wpdb->last_error );
				self::$held_order_guards[ $name ] = array( 'token' => false, 'depth' => 1 );
				return true;
			}

			if ( $result ) {
				self::$held_order_guards[ $name ] = array( 'token' => $token, 'depth' => 1 );
				if ( ! self::$order_guard_shutdown_registered ) {
					register_shutdown_function( array( __CLASS__, 'releaseAllOrderGuards' ) );
					self::$order_guard_shutdown_registered = true;
				}
				return true;
			}

			// held by another run - take it over once if it is stale (run died without releasing it)
			$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $name ) );
			if ( ! $took_over && $current !== null && (int) $current < time() - self::ORDER_GUARD_STALE_SEC ) {
				WPLE()->logger->warn( 'acquireOrderGuard(): removing stale guard for eBay order '.$ebay_order_id.' ('.$current.')' );
				$wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE option_name = %s AND option_value = %s", $name, $current ) );
				$took_over = true;
				continue;
			}

			if ( microtime( true ) >= $deadline ) {
				return false;
			}
			usleep( 250000 );
		}
	}

	static function releaseOrderGuard( $ebay_order_id ) {
		global $wpdb;
		$name = self::ORDER_GUARD_PREFIX . md5( $ebay_order_id );

		if ( ! isset( self::$held_order_guards[ $name ] ) ) return;
		if ( --self::$held_order_guards[ $name ]['depth'] > 0 ) return;

		$token = self::$held_order_guards[ $name ]['token'];
		unset( self::$held_order_guards[ $name ] );

		// only remove our own guard - never one a later run has taken over
		if ( $token ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE option_name = %s AND option_value = %s", $name, $token ) );
		}
	}

	// release guards left behind by a fatal error or timeout in this request
	static function releaseAllOrderGuards() {
		global $wpdb;
		foreach ( self::$held_order_guards as $name => $guard ) {
			if ( $guard['token'] ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE option_name = %s AND option_value = %s", $name, $guard['token'] ) );
			}
		}
		self::$held_order_guards = array();
	}

	function insertOrUpdateGuarded( $data, $Detail ) {
		global $wpdb;

		WPLE()->logger->info( 'insertOrUpdate() ' . $data['order_id'] );
		WPLE()->logger->info( print_r( $data, true ) );

        // extract the ShippedTime
        if ( $item_details = maybe_unserialize( $data['details'] ) ) {
            $shipped_time = self::convertEbayDateToSql( $item_details->ShippedTime );
            if ( $shipped_time ) $data['ShippedTime'] = $shipped_time;
        }

        // count order line items
        $line_item_count = count( maybe_unserialize( $data['items'] ) );

		// try to get existing order by order id
		$order = $this->getOrderByOrderID( $data['order_id'] );

		if ( $order ) {

			$this->addToReport( 'updated', $data );
			WPLE()->logger->info( 'update ebay order #' . $data['order_id'] . ' - LastTimeModified: ' . $data['LastTimeModified'] );

			// update existing order
			$result    = $wpdb->update( $this->tablename, $data, array( 'order_id' => $data['order_id'] ) );
			$insert_id = $order['id'];

			// handle db error
			if ( $result === false ) {
				WPLE()->logger->error( 'failed to update order - MySQL said: '.$wpdb->last_error );
				wple_show_message( 'Failed to update order #'.wple_esc_data( $data['order_id'] ).' - MySQL said: '.wple_esc_data( $wpdb->last_error ), 'error' );
			}

			// check if order status has changed (Active/Completed/Cancelled)
			if ( $data['CompleteStatus'] != $order['CompleteStatus'] ) {

				// add history record
				$history_message = 'Order status has changed from '.$order['CompleteStatus'].' to '.$data['CompleteStatus'];
				$history_details = array( 'old_status' => $order['CompleteStatus'], 'new_status' => $data['CompleteStatus'] );
				$this->addHistory( $data['order_id'], 'order_status_changed', $history_message, $history_details );

                $wc_order = wc_get_order( $order['post_id'] );

                /******/

				if ( $data['CompleteStatus'] == 'Cancelled' ) {
                    /******/

                    // no further processing required
                    return;
                }
			}

			// skip already processed order listings #49554
            if ( $this->processed_order_listings( $data ) ) {
                WPLE()->logger->info( 'Skipping processListingItem() for this order.' );
                /******/
                return;
            }

			WPLE()->logger->info( 'Processing order transactions' );
			// process any NEW order line items (as it happens when transactions are combined)
			$tm      = new TransactionsModel();
			$Details = maybe_unserialize( $data['details'] );
			foreach ( $Details->TransactionArray as $Transaction ) {

				// make sure we have a valid transaction ID
				$transaction_id = TransactionsModel::getRealTransactionID( $Transaction->TransactionID, $Transaction->OrderLineItemID );

				// check if we already processed this TransactionID - which is to be expected here
				if ( $existing_transaction = TransactionsModel::getTransactionByTransactionID( $transaction_id ) ) {

					// update transaction status to reflect latest CompleteStatus, LastTimeModified, etc.
					TransactionsModel::updateTransactionStatusFromEbayOrderData( $transaction_id, $data );

					// find previous order record and update it (from status "Active" to "Merged"?)
					// first check if there is a previous (active) order, with a different OrderID, for that existing transaction
					if ( $existing_transaction['order_id'] != $data['order_id'] ) {

						// get previous order record
						$previous_order = self::getOrderByOrderID( $existing_transaction['order_id'] );

						// update CompleteStatus to Merged - and add history record
						self::updateExistingOrderStatusFromNewOrderData( $previous_order, $data, 'Merged' );
					}

					continue;
				}

                /**
                 * Instead of relying on the CompleteStatus value, we should sync stock levels as
                 * soon as the order gets marked as paid
                 */
				// check if order is still active - the default is to skip active orders and not to reduce stock levels
				$sync_incomplete_orders = get_option( 'wplister_sync_incomplete_orders', 0 );
				if ( ! $this->orderIsPaid( $data ) && ! $sync_incomplete_orders ) {
					//WPLE()->logger->info( 'skipped stock reduction for now - status is '.$data['CompleteStatus'].' - order id #'.$data['order_id'] );
					WPLE()->logger->info( 'skipped stock reduction for now - pending payment - order id #'.$data['order_id'] );
					continue;
				}

//                $sync_incomplete_orders = get_option( 'wplister_sync_incomplete_orders', 0 );
//                if ( $data['CompleteStatus'] != 'Completed' && ! $sync_incomplete_orders ) {
//                    WPLE()->logger->info( 'skipped stock reduction for now - status is '.$data['CompleteStatus'].' - order id #'.$data['order_id'] );
//                    continue;
//                }

				// update listing sold quantity and status
				$this->processListingItem( $data['order_id'], $Transaction->Item->ItemID, $Transaction->QuantityPurchased, $data, $Transaction );

				// create transaction record for future reference
				$tm->createTransactionFromEbayOrder( $data, $Transaction );
			}

            /**
             * Same goes for creating orders - use the self::orderIsPaid() method to determine if the order is complete
             */
			// check if order is still active - the default is to skip active orders and not to reduce stock levels - or do any other processing/checking
			$sync_incomplete_orders = get_option( 'wplister_sync_incomplete_orders', 0 );
			if ( ! $this->orderIsPaid( $data ) && ! $sync_incomplete_orders ) {
				WPLE()->logger->info( 'skipped stock reduction checks - pending payment - order id #'.$data['order_id'] );
				return;
			}

//            $sync_incomplete_orders = get_option( 'wplister_sync_incomplete_orders', 0 );
//            if ( $data['CompleteStatus'] != 'Completed' && ! $sync_incomplete_orders ) {
//                WPLE()->logger->info( 'skipped stock reduction checks - status is '.$data['CompleteStatus'].' - order id #'.$data['order_id'] );
//                return;
//            }

	        /******/

		} else {

			$this->addToReport( 'inserted', $data );
			WPLE()->logger->info( 'insert ebay order #' . $data['order_id'] . ' - LastTimeModified: ' . $data['LastTimeModified'] );

			// create new order
			$result    = $wpdb->insert( $this->tablename, $data );
			$insert_id = $wpdb->insert_id;

			// handle db error
			if ( $result === false ) {
				WPLE()->logger->error( 'insert order failed - MySQL said: '.$wpdb->last_error );
				$this->addToReport( 'error', $data, false, $wpdb->last_error );
				wple_show_message( 'Failed to insert order #'.wple_esc_data( $data['order_id'] ).' - MySQL said: '.wple_esc_data( $wpdb->last_error ), 'error' );
				return false;
			}

			// add history record
			$history_message = 'New order '.$data['order_id'].' ('.$data['CompleteStatus'].') with '.$line_item_count.' line items';
			$history_details = array( 'status' => $data['CompleteStatus'], 'line_item_count' => $line_item_count );
			$this->addHistory( $data['order_id'], 'new_order', $history_message, $history_details );


			// process order line items
			$tm      = new TransactionsModel();
			$Details = maybe_unserialize( $data['details'] );
			foreach ( $Details->TransactionArray as $Transaction ) {

				// make sure we have a valid transaction ID
				$transaction_id = TransactionsModel::getRealTransactionID( $Transaction->TransactionID, $Transaction->OrderLineItemID );

				// check if we already processed this TransactionID
				if ( $existing_transaction = TransactionsModel::getTransactionByTransactionID( $transaction_id ) ) {

					// add history record
					$history_message = "Skipped already processed transaction {$transaction_id}";
					$history_details = array( 'ebay_id' => $Transaction->Item->ItemID );
					$this->addHistory( $data['order_id'], 'skipped_transaction', $history_message, $history_details );

					// update transaction status to reflect latest CompleteStatus, LastTimeModified, etc.
					TransactionsModel::updateTransactionStatusFromEbayOrderData( $transaction_id, $data );

					// find previous order record and update it (from status "Active" to "Merged"?)
					// first check if there is a previous (active) order, with a different OrderID, for that existing transaction
					if ( $existing_transaction['order_id'] != $data['order_id'] ) {

						// get previous order record
						$previous_order = self::getOrderByOrderID( $existing_transaction['order_id'] );

						// update CompleteStatus to Merged - and add history record
						self::updateExistingOrderStatusFromNewOrderData( $previous_order, $data, 'Merged' );
					}

					continue;
				}

                /**
                 * Instead of relying on the CompleteStatus value, we should sync stock levels as
                 * soon as the order gets marked as paid
                 */
                // check if order is still active - the default is to skip active orders and not to reduce stock levels
                $sync_incomplete_orders = get_option( 'wplister_sync_incomplete_orders', 0 );
                if ( ! $this->orderIsPaid( $data ) && ! $sync_incomplete_orders ) {
                    //WPLE()->logger->info( 'skipped stock reduction for now - status is '.$data['CompleteStatus'].' - order id #'.$data['order_id'] );
                    WPLE()->logger->info( 'skipped stock reduction for now - pending payment - order id #'.$data['order_id'] );
                    continue;
                }

//				// check if order is still active - the default is to skip active orders and not to reduce stock levels
//				$sync_incomplete_orders = get_option( 'wplister_sync_incomplete_orders', 0 );
//				if ( $data['CompleteStatus'] != 'Completed' && ! $sync_incomplete_orders ) {
//					WPLE()->logger->info( 'skipped stock reduction for now - status is '.$data['CompleteStatus'].' - order id #'.$data['order_id'] );
//					continue;
//				}

				// update listing sold quantity and status
				$this->processListingItem( $data['order_id'], $Transaction->Item->ItemID, $Transaction->QuantityPurchased, $data, $Transaction );

				// create transaction record for future reference
				$tm->createTransactionFromEbayOrder( $data, $Transaction );
			}

            /**
             * Instead of relying on the CompleteStatus value, we should sync stock levels as
             * soon as the order gets marked as paid
             */
            // check if order is still active - the default is to skip active orders and not to reduce stock levels
            $sync_incomplete_orders = get_option( 'wplister_sync_incomplete_orders', 0 );
            if ( ! $this->orderIsPaid( $data ) && ! $sync_incomplete_orders ) {
                //WPLE()->logger->info( 'skipped stock reduction for now - status is '.$data['CompleteStatus'].' - order id #'.$data['order_id'] );
                WPLE()->logger->info( 'skipped stock reduction for now - pending payment - order id #'.$data['order_id'] );
                return;
            }
//			// check if order is still active - the default is to skip active orders and not to reduce stock levels - or do any other processing/checking
//			$sync_incomplete_orders = get_option( 'wplister_sync_incomplete_orders', 0 );
//			if ( $data['CompleteStatus'] != 'Completed' && ! $sync_incomplete_orders ) {
//				WPLE()->logger->info( 'skipped stock reduction checks - status is '.$data['CompleteStatus'].' - order id #'.$data['order_id'] );
//				return;
//			}


	        /******/


		} // if ( $order ) {} else {...}


	    /******/


	} // insertOrUpdateGuarded()

    /**
     * Listings are considered processed when the matching WC order's status is Completed
     *
     * @param array $data
     * @return bool
     */
    public function processed_order_listings( $data ) {
	    global $wpdb;

	    $processed  = false;
	    $order      = $this->getOrderByOrderID( $data['order_id'] );

	    if ( $order['post_id'] ) {
	        $wc_order = wc_get_order( $order['post_id'] );

	        if ( $wc_order && $wc_order->get_status() == 'completed' ) {
	            $processed = true;
            }
        }

	    return $processed;
    }


	function notifyAboutOrderStockCheckIssue( $data, $error_key, $history_message, $history_details ) {

		// do nothing if not enabled
		if ( get_option('wplister_enable_order_notify',0) == 0 ) return;

		// build link to order in WP-Lister
		$ebay_order_id  = $data['order_id'];
		$wple_order_url = admin_url( "admin.php" ).'?page=wplister-orders&s=' . $ebay_order_id;

		// get domain
		$urlparts    = parse_url(home_url());
		$site_domain = $urlparts['host'];

		// build email
		$to          = get_option( 'wplister_notify_custom_email', get_bloginfo( 'admin_email' ) );
		$subject     = 'WPLE Notification - order #' . $ebay_order_id .' - '. $site_domain;
		$from_name   = 'WP-Lister for eBay';
		$from_email  = 'wplister@'.$site_domain;
		$headers     = 'From: '.$from_name.' <'.$from_email.'>' . "\r\n";

		// wplister@<domain> is a generated sender, not a mailbox. Without a Reply-To,
		// every answer to this notification is lost (#78012).
		// Deliberately the site's own admin address and NOT $to: $to may list a
		// support address of the plugin vendor, and pointing Reply-To there would
		// send the shop's answer away from the shop.
		$reply_to    = get_bloginfo( 'admin_email' );
		if ( is_email( $reply_to ) && strtolower( $reply_to ) != strtolower( $from_email ) ) {
			// Bare address on purpose: a display name here would file the shop's own
			// admin under the plugin's name in the recipient's help desk.
			$headers .= 'Reply-To: '.$reply_to . "\r\n";
		}
		$attachments = array();

		$message  = '';
		$message .= 'WP-Lister has detected an issue with an eBay order that requires your attention:<br><br>';
		$message .= 'Order: '.$ebay_order_id.'<br>';
		$message .= 'Issue: '.$error_key.'<br>';
		$message .= 'Link: '.'<a href="'.$wple_order_url.'">'.$wple_order_url.'</a>'.'<br>';
		$message .= 'Message: <br><br>'.nl2br($history_message).'<br>';
		$message .= '<br>';
		$message .= 'Please check the order in question and/or report this issue to support.'.'<br>';
		$message .= '<br>';
		$message .= 'Thanks in advance!'.'<br>';
		$message .= 'sincerely, WP-Lister Pro for eBay on '.$site_domain.'<br>';

		// send email as html
		add_filter('wp_mail_content_type',function() { return "text/html"; });

		wp_mail($to, $subject, $message, $headers, $attachments);

	} // notifyAboutOrderStockCheckIssue()

    /******/


	static function isHposEnabled() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) &&
		       \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Find the lowest WooCommerce order ID that has this order meta value - HPOS aware #72849
	 *
	 * With HPOS enabled the wc_orders_meta table is searched first; wp_postmeta is the fallback
	 * (legacy storage, or orders created before the switch to HPOS).
	 *
	 * @return string|null order ID - check it with wooOrderExists() before using it
	 */
	static function findWooOrderIdByMeta( $meta_key, $meta_value ) {
		global $wpdb;
		$order_id = null;

		if ( self::isHposEnabled() ) {
			$meta_table = is_callable( array( '\Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore', 'get_meta_table_name' ) )
				? \Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::get_meta_table_name()
				: $wpdb->prefix . 'wc_orders_meta';

			$order_id = $wpdb->get_var( $wpdb->prepare("
				SELECT order_id FROM {$meta_table}
				WHERE meta_key   = %s
				  AND meta_value = %s
				ORDER BY order_id ASC
				LIMIT 1
			", $meta_key, $meta_value ) );
		}

		if ( ! $order_id ) {
			$order_id = $wpdb->get_var( $wpdb->prepare("
				SELECT post_id FROM {$wpdb->prefix}postmeta
				WHERE meta_key   = %s
				  AND meta_value = %s
				ORDER BY post_id ASC
				LIMIT 1
			", $meta_key, $meta_value ) );
		}

		return $order_id;
	} // findWooOrderIdByMeta()

	/**
	 * Existing (not trashed) WooCommerce order for an ebay_orders row - by stored post_id, then by _ebay_order_id meta #72849
	 * Used by the manual "Create order" button, which used to create a second order without any check.
	 *
	 * @param array $ebay_order row from ebay_orders
	 * @return int|false
	 */
	static function findExistingWooOrderId( $ebay_order ) {
		if ( ! empty( $ebay_order['post_id'] ) && self::wooOrderExists( $ebay_order['post_id'] ) ) {
			return (int) $ebay_order['post_id'];
		}
		if ( ! empty( $ebay_order['order_id'] ) ) {
			$post_id = self::findWooOrderIdByMeta( '_ebay_order_id', $ebay_order['order_id'] );
			if ( is_numeric( $post_id ) && self::wooOrderExists( $post_id ) ) return (int) $post_id;
		}
		return false;
	} // findExistingWooOrderId()

	// check if woocommcer order exists and has not been moved to the trash
	static function wooOrderExists( $post_id ) {

        $_order = wc_get_order( $post_id );

		if ( $_order ) {

			if ( $_order->get_status() == 'trash' ) return false;

			return wple_get_order_meta( $_order, 'id' );

		}

		return false;
	} // wooOrderExists()


	// update listing sold quantity and status
	function processListingItem( $order_id, $ebay_id, $quantity_purchased, $data, $Transaction ) {
		global $wpdb;
		$has_been_replenished = false;

		WPLE()->logger->info( 'processListingItem #'. $ebay_id .' for order #'. $order_id );

		// build $VariationSpecifics array
		$VariationSpecifics = array();
        if ( is_object( @$Transaction->Variation ) ) {
			foreach ($Transaction->Variation->VariationSpecifics as $spec) {
                $VariationSpecifics[ $spec->Name ] = $spec->Value[0];
            }
        }
        WPLE()->logger->info( 'VariationSpecifics: '. print_r( $VariationSpecifics, 1 ) );

		do_action( 'wple_before_process_listing_item', $ebay_id, $order_id, $quantity_purchased, $data, $VariationSpecifics, $Transaction );

		// check if this listing exists in WP-Lister
        $listing_sku = $Transaction->Item->SKU;
        WPLE()->logger->info( 'Item->SKU: '. $listing_sku );

        // Consider variable products where the parent has no SKU
        if ( empty( $listing_sku ) && is_object( @$Transaction->Variation ) ) {
            $listing_sku = $Transaction->Variation->SKU;
        }
        WPLE()->logger->info( 'listing_sku: '. $listing_sku );

        $listing_id = $this->getListingIdFromEbayId( $ebay_id, $listing_sku, $order_id );
        WPLE()->logger->info( 'Found listing_id: '. $listing_id );

        /*if ( ! $listing_id && get_option( 'wplister_match_sales_by_sku', 0 ) == 1 ) {
            // If no listing is found using the eBay Item ID, check if we need to match using the SKU
            $listing_sku = $Transaction->Item->SKU;

            // Consider variable products where the parent has no SKU
            if ( empty( $listing_sku ) && is_object( @$Transaction->Variation ) ) {
                $listing_sku = $Transaction->Variation->SKU;
            }
            $listingItem = WPLE_ListingQueryHelper::findItemBySku( $listing_sku, true );

            if ( $listingItem ) {
                $listing_id = $listingItem->id;

                $history_message = "Matched SKU ({$Transaction->Item->SKU}) to Listing #$listing_id";
                $history_details = array( 'ebay_id' => $ebay_id );
                $this->addHistory( $order_id, 'match_sku', $history_message, $history_details );
            }
        }*/

        if ( ! $listing_id ) {
            $history_message = "Skipped foreign item #{$ebay_id}";
            $history_details = array( 'ebay_id' => $ebay_id );
            $this->addHistory( $order_id, 'skipped_item', $history_message, $history_details );
            return;
        }

		// get current values from db
		$quantity_total = $wpdb->get_var( $wpdb->prepare("SELECT quantity      FROM {$wpdb->prefix}ebay_auctions WHERE id = %s", $listing_id ) );
		$quantity_sold  = $wpdb->get_var( $wpdb->prepare("SELECT quantity_sold FROM {$wpdb->prefix}ebay_auctions WHERE id = %s", $listing_id ) );

		// increase the listing's quantity_sold
		$quantity_sold = $quantity_sold + $quantity_purchased;
		$wpdb->update( $wpdb->prefix.'ebay_auctions',
			array( 'quantity_sold' => $quantity_sold ),
			array( 'id' => $listing_id )
		);

		// add history record
		$history_message = "Sold quantity increased by $quantity_purchased for listing #{$listing_id} ({$ebay_id}) - sold $quantity_sold";
		$history_details = array( 'listing_id' => $listing_id, 'ebay_id' => $ebay_id, 'quantity_sold' => $quantity_sold, 'quantity_total' => $quantity_total );
		$this->addHistory( $order_id, 'reduce_wple_stock', $history_message, $history_details );


        /******/

		// mark listing as sold when last item is sold - unless Out Of Stock Control (oosc) is enabled
        if ( ! ListingsModel::thisAccountUsesOutOfStockControl( $data['account_id'] ) ) {
			if ( $quantity_sold == $quantity_total && ! $has_been_replenished ) {

                // make sure this product is out of stock before we mark listing as sold - free version excluded
                $listing_item = ListingsModel::getItem( $listing_id );
                if ( WPLE_IS_LITE_VERSION || ListingsModel::checkStockLevel( $listing_item ) == false ) {

					$wpdb->update( $wpdb->prefix.'ebay_auctions',
						array( 'status' => 'sold', 'date_finished' => $data['date_created'], ),
						array( 'ebay_id' => $ebay_id )
					);
					WPLE()->logger->info( 'marked item #'.$ebay_id.' as SOLD ');

				}
			}
        }

	} // processListingItem()

    /**
     * @param $order_id eBay Order ID
     */
    public function revertOrderStockChanges( $order_id ) {
	    global $wpdb;

	    WPLE()->logger->info( 'revertOrderStockChanges for Order #'. $order_id );

        $order = $this->getOrderByOrderID( $order_id );

        // process any NEW order line items (as it happens when transactions are combined)
        $tm      = new TransactionsModel();
        $Details = maybe_unserialize( $order['details'] );

        foreach ( $Details->TransactionArray as $Transaction ) {

			$ebay_id = $Transaction->Item->ItemID;
			$sku     = $Transaction->Item->SKU;

            // build $VariationSpecifics array
            $VariationSpecifics = array();
            if ( is_object( @$Transaction->Variation ) ) {
                foreach ($Transaction->Variation->VariationSpecifics as $spec) {
                    $VariationSpecifics[ $spec->Name ] = $spec->Value[0];
                }
            }

            // Consider variable products where the parent has no SKU
            if ( empty( $sku ) && is_object( @$Transaction->Variation ) ) {
                $sku = $Transaction->Variation->SKU;
            }
			$quantity_purchased = $Transaction->QuantityPurchased;
			$listing_id         = $this->getListingIdFromEbayId( $ebay_id, $sku );

            WPLE()->logger->info( 'Processing eBay #'. $ebay_id .' (listing: '. $listing_id .')' );

            if ( ! $listing_id ) {
                $history_message = "Skipped reverting stock on foreign item #{$ebay_id}";
                $history_details = array( 'ebay_id' => $ebay_id );
                $this->addHistory( $order_id, 'skipped_item', $history_message, $history_details );
                WPLE()->logger->info( 'Skipped foreign item #'. $ebay_id );
                continue;
            }

            // get current values from db
            $quantity_total = $wpdb->get_var( $wpdb->prepare("SELECT quantity      FROM {$wpdb->prefix}ebay_auctions WHERE id = %s", $listing_id ) );
            $quantity_sold  = $wpdb->get_var( $wpdb->prepare("SELECT quantity_sold FROM {$wpdb->prefix}ebay_auctions WHERE id = %s", $listing_id ) );

            // deduct the quantity purchased from the sold total
            $quantity_sold = $quantity_sold - $quantity_purchased;
            $wpdb->update( $wpdb->prefix.'ebay_auctions',
                array( 'quantity_sold' => $quantity_sold ),
                array( 'id' => $listing_id )
            );

            // add history record
            $history_message = "Sold quantity reverted to $quantity_sold (deducted: $quantity_purchased) for listing #{$listing_id} ({$ebay_id}) - order cancelled";
            $history_details = array( 'listing_id' => $listing_id, 'ebay_id' => $ebay_id, 'quantity_sold' => $quantity_sold, 'quantity_total' => $quantity_total );
            $this->addHistory( $order_id, 'revert_wple_stock', $history_message, $history_details );

            /******/

        } // foreach ( $Transaction )

    } // revertOrderStockChanges()


	// add order history entry
	/**
	 * Fire a hook after stock was already reduced for a sale #78407
	 *
	 * Callbacks on these hooks (our own eBay revise call, WP-Lister for Amazon, custom code) run in the middle of
	 * an order import: stock is already reduced, but the transaction record and the WooCommerce order are not
	 * created yet. An exception thrown from a callback used to abort the whole import there - stock stayed
	 * reduced, the WooCommerce order was never created and the order history just ended. The failure is now
	 * written to the log and the order history, and the import continues.
	 *
	 * @return bool true if all callbacks returned normally
	 */
	function doActionAfterSale( $order_id, $hook, ...$args ) {
		try {
			do_action( $hook, ...$args );
			return true;
		} catch ( \Throwable $e ) {
			$where = basename( $e->getFile() ) . ':' . $e->getLine();
			WPLE()->logger->error( "doActionAfterSale(): '$hook' threw " . get_class( $e ) . ' at ' . $where . ': ' . $e->getMessage() );
			WPLE()->logger->error( $e->getTraceAsString() );

			// the order details view prints history messages unescaped - escape the exception text here
			$history_message = sprintf( "A callback on '%s' failed (%s: %s in %s). The order import continued.", esc_html( $hook ), esc_html( get_class( $e ) ), esc_html( $e->getMessage() ), esc_html( $where ) );
			$history_details = array( 'hook' => $hook, 'args' => $args, 'exception' => get_class( $e ), 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine() );
			$this->addHistory( $order_id, 'hook_failed', $history_message, $history_details, false );
			return false;
		}
	}

	function addHistory( $order_id, $action, $msg, $details = array(), $success = true ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		// load history
		$history = self::loadHistory( $order_id );

		// build history record
		$record = new stdClass();
		$record->action  = $action;
		$record->msg     = $msg;
		$record->details = $details;
		$record->success = $success;
		$record->time    = time();

		// add record
		$history[] = $record;

		// update history
		$history = serialize( $history );
		$wpdb->query( $wpdb->prepare("
			UPDATE $table
			SET history    = %s
			WHERE order_id = %s
		", $history, $order_id ) );

	}

	// add order history entry
	static function loadHistory( $order_id ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		// load history
		$history = $wpdb->get_var( $wpdb->prepare("
			SELECT history
			FROM $table
			WHERE order_id = %s
		", $order_id ) );

		// init with empty array
		$history = maybe_unserialize( $history );
		if ( ! $history ) $history = array();

		// prevent fatal error if $history is not an array
		if ( ! is_array( $history ) ) {
			WPLE()->logger->error( "invalid history value in EbayOrdersModel::addHistory(): ".$history);

			// build history record
			$rec = new stdClass();
			$rec->action  = 'reset_history';
			$rec->msg     = 'Corrupted history data was cleared';
			$rec->details = array();
			$rec->success = false;
			$rec->time    = time();

			$history = array();
			$history[] = $rec;
		}

		return $history;
	} // loadHistory()


	// check order for history record with specific action key
	function findHistoryRecord( $order_id, $action, $details = array() ) {

		// load history
		$history = self::loadHistory( $order_id );

		// loop records
		foreach ( $history as $rec ) {
			if ( $rec->action == $action ) {
				return $rec;
			}
		}

		return false;
	} // findHistoryRecord()


	function mapItemDetailToDB( $Detail ) {
		//#type $Detail OrderType

		$data['date_created']              = self::convertEbayDateToSql( $Detail->CreatedTime );
		$data['LastTimeModified']          = self::convertEbayDateToSql( $Detail->CheckoutStatus->LastModifiedTime );

		$data['order_id']            	   = $Detail->OrderID;
		$data['total']                     = $Detail->Total->value;
		$data['currency']                  = $Detail->Total->attributeValues['currencyID'];
		$data['buyer_userid']              = $Detail->BuyerUserID;

		$data['CompleteStatus']            = $Detail->OrderStatus;
		$data['eBayPaymentStatus']         = $Detail->CheckoutStatus->eBayPaymentStatus;
		$data['PaymentMethod']             = $Detail->CheckoutStatus->PaymentMethod;
		$data['CheckoutStatus']            = $Detail->CheckoutStatus->Status;

		$data['ShippingService']           = $Detail->ShippingServiceSelected->ShippingService;
		$data['ShippingAddress_City']      = is_object( $Detail->ShippingAddress ) ? $Detail->ShippingAddress->CityName : ''; // #78609
		$data['buyer_name']                = $Detail->Buyer->RegistrationAddress->Name ?? '';

		// Access to StaticAlias has been deprecated by eBay
		//$data['buyer_email']               = apply_filters( 'wple_use_static_buyer_email', false ) ? $Detail->TransactionArray[0]->Buyer->StaticAlias : $Detail->TransactionArray[0]->Buyer->Email;
		$data['buyer_email']               = $Detail->TransactionArray[0]->Buyer->Email;

		$data['site_id']    	 		   = $this->site_id;
		$data['account_id']    	 		   = $this->account_id;

		// use buyer name from shipping address if registration address is empty
		if ( $data['buyer_name'] == '' ) {
			$ShippingAddress    = $Detail->ShippingAddress;
			$data['buyer_name'] = is_object( $ShippingAddress ) ? (string) $ShippingAddress->Name : '';
		}

		// #78609: eBay can send an order without any address - use the buyer name on the order lines
		if ( $data['buyer_name'] == '' && class_exists( 'WPL_WooOrderBuilder' ) ) {
			$wob                = new WPL_WooOrderBuilder();
			$data['buyer_name'] = $wob->getBuyerNameFromTransactions( $Detail );
		}

		// process transactions / items
		$items = array();
		foreach ( $Detail->TransactionArray as $Transaction ) {
			$VariationSpecifics = false;
			$sku = $Transaction->Item->SKU;

			// process variation details
			if ( is_object( @$Transaction->Variation ) ) {
				$VariationSpecifics = array();
				$sku = $Transaction->Variation->SKU;

				if ( is_array($Transaction->Variation->VariationSpecifics) )
				foreach ( $Transaction->Variation->VariationSpecifics as $varspec ) {
					$attribute_name  = $varspec->Name;
					$attribute_value = $varspec->Value[0];
					$VariationSpecifics[ $attribute_name ] = $attribute_value;
				}
			}

			$newitem = array();
			$newitem['item_id']            = $Transaction->Item->ItemID;
			$newitem['title']              = $Transaction->Item->Title;
			$newitem['sku']                = $sku;
			$newitem['quantity']           = $Transaction->QuantityPurchased;
			$newitem['transaction_id']     = $Transaction->TransactionID;
			$newitem['OrderLineItemID']    = $Transaction->OrderLineItemID;
			$newitem['TransactionPrice']   = $Transaction->TransactionPrice->value;
			$newitem['VariationSpecifics'] = $VariationSpecifics;
			$items[] = $newitem;
			// echo "<pre>";print_r($Transaction);echo"</pre>";die();
		}
		$data['items'] = serialize( $items );


		// maybe skip orders from foreign sites
		if ( get_option( 'wplister_skip_foreign_site_orders' ) ) {

			// get WP-Lister eBay site
			$ebay_sites	   = EbayController::getEbaySites();
			$wplister_site = $ebay_sites[ get_option( 'wplister_ebay_site_id' ) ];

            // check if sites match - skip if they don't
            if ( $Transaction->TransactionSiteID != $wplister_site ) {
                // Allow 3rd-party code to override this check #27203
                $skip_order = apply_filters_deprecated( 'wplister_skip_foreign_order_override', array(true, $Transaction, $data, $Detail), '2.8.4', 'wple_skip_foreign_order_override' );
                $skip_order = apply_filters( 'wple_skip_foreign_order_override', $skip_order, $Transaction, $data, $Detail );

                if ( $skip_order ) {
                    WPLE()->logger->info( "skipped order #".$Detail->OrderID." from foreign site #".$Detail->Item->Site." / ".$Transaction->TransactionSiteID );
                    $this->addToReport( 'skipped', $data );
                    return false;
                } else {
                    WPLE()->logger->info( "wplister_skip_foreign_order_override used for Order #".$Detail->OrderID.": ".$Detail->Item->Site." / ".$Transaction->TransactionSiteID );
                }
            }
		}

		// skip orders that are older than the oldest order in WP-Lister / when WP-Lister was first connected to eBay
		if ( $first_order_date_created_ts = $this->getDateOfFirstOrder() ) {

			// convert to timestamps
			$this_order_date_created_ts = strtotime( $data['date_created'] );

			// skip if order date is older
			if ( $this_order_date_created_ts < $first_order_date_created_ts ) {
				WPLE()->logger->info( "skipped old order #".$Detail->OrderID." created at ".$data['date_created'] );
				WPLE()->logger->info( "timestamps: $this_order_date_created_ts / ".gmdate('Y-m-d H:i:s',$this_order_date_created_ts)." (order)  <  $first_order_date_created_ts ".gmdate('Y-m-d H:i:s',$first_order_date_created_ts)." (ref)" );
				$this->addToReport( 'skipped', $data );
				return false;
			}

		}


        // save GetOrders reponse in details
		//$data['details'] = self::encodeObject( $Detail );
		$data['details'] = maybe_serialize( $Detail );

		WPLE()->logger->info( "IMPORTING order #".$Detail->OrderID );

		return $data;
	} // mapItemDetailToDB()


	function addToReport( $status, $data, $wp_order_id = false, $error = false ) {

		$rep = new stdClass();
		$rep->status           = $status;
		$rep->order_id         = $data['order_id'];
		$rep->date_created     = $data['date_created'];
		$rep->OrderLineItemID  = $data['OrderLineItemID'] ?? '';
		$rep->LastTimeModified = $data['LastTimeModified'] ?? '';
		$rep->total            = $data['total'];
		$rep->data             = $data;
		// $rep->newstock         = $newstock;
		$rep->wp_order_id      = $wp_order_id;
		$rep->error            = $error;

		$this->report[] = $rep;

		switch ($status) {
			case 'skipped':
				$this->count_skipped++;
				break;
			case 'updated':
				$this->count_updated++;
				break;
			case 'inserted':
				$this->count_inserted++;
				break;
			case 'error':
			case 'failed':
				$this->count_failed++;
				break;
		}
		$this->count_total++;

	}

	function getHtmlTimespan() {
		if ( $this->NumberOfDays ) {
			return sprintf( __( 'the last %s days', 'wp-lister-for-ebay' ), $this->NumberOfDays );
		} elseif ( $this->ModTimeFrom ) {
			return sprintf( __( 'from %s to %s', 'wp-lister-for-ebay' ), $this->ModTimeFrom , $this->ModTimeTo );
		}
	}

	function getHtmlReport() {

		$html  = '<div class="ebay_order_report" style="display:none">';
		$html .= '<br>';
		$html .= __( 'New orders created', 'wp-lister-for-ebay' ) .': '. $this->count_inserted .' '. '<br>';
		$html .= __( 'Existing orders updated', 'wp-lister-for-ebay' )  .': '. $this->count_updated  .' '. '<br>';
		if ( $this->count_skipped ) $html .= __( 'Old or foreign orders skipped', 'wp-lister-for-ebay' )  .': '. $this->count_skipped  .' '. '<br>';
		if ( $this->count_failed ) $html .= __( 'Orders failed to create', 'wp-lister-for-ebay' )  .': '. $this->count_failed  .' '. '<br>';
		$html .= '<br>';

		if ( $this->count_skipped ) $html .= __( 'Note: Orders from foreign eBay sites were skipping during update.', 'wp-lister-for-ebay' ) . '<br><br>';

		$html .= '<table style="width:99%">';
		$html .= '<tr>';
		$html .= '<th align="left">'.__( 'Last modified', 'wp-lister-for-ebay' ).'</th>';
		$html .= '<th align="left">'.__( 'Order ID', 'wp-lister-for-ebay' ).'</th>';
		$html .= '<th align="left">'.__( 'Action', 'wp-lister-for-ebay' ).'</th>';
		$html .= '<th align="left">'.__( 'Total', 'wp-lister-for-ebay' ).'</th>';
		// $html .= '<th align="left">'.__( 'Title', 'wp-lister-for-ebay' ).'</th>';
		$html .= '<th align="left">'.__( 'Buyer ID', 'wp-lister-for-ebay' ).'</th>';
		$html .= '<th align="left">'.__( 'Date created', 'wp-lister-for-ebay' ).'</th>';
		$html .= '</tr>';

		foreach ($this->report as $item) {
			$html .= '<tr>';
			$html .= '<td>'.wple_esc_data( $item->LastTimeModified ).'</td>';
			$html .= '<td>'.wple_esc_data( $item->order_id ).'</td>';
			$html .= '<td>'.wple_esc_data( $item->status ).'</td>';
			$html .= '<td>'.wple_esc_data( $item->total ).'</td>';
			// $html .= '<td>'.@$item->data['item_title'].'</td>';
			$html .= '<td>'.wple_esc_data( @$item->data['buyer_userid'] ).'</td>';
			$html .= '<td>'.wple_esc_data( $item->date_created ).'</td>';
			$html .= '</tr>';
			if ( $item->error ) {
				$html .= '<tr>';
				$html .= '<td colspan="7" style="color:darkred;">ERROR: '.wple_esc_data( $item->error ).'</td>';
				$html .= '</tr>';
			}
		}

		$html .= '</table>';
		$html .= '</div>';
		return $html;
	}

	/* the following methods could go into another class, since they use wpdb instead of EbatNs_DatabaseProvider */

	function getAll() {
		global $wpdb;
		$items = $wpdb->get_results( "
			SELECT *
			FROM $this->tablename
			ORDER BY id DESC
		", ARRAY_A );

		return $items;
	}

	static function getItem( $id ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		$item = $wpdb->get_row( $wpdb->prepare("
			SELECT *
			FROM $table
			WHERE id = %s
		", $id
		), ARRAY_A );

		// decode OrderType object with eBay classes loaded
		$item['details'] = self::decodeObject( $item['details'], false, true );
		$item['history'] = maybe_unserialize( $item['history'] );
		$item['items']   = maybe_unserialize( $item['items'] );

		return $item;
	}

	static function getWhere( $column, $value ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $column ) ) return array();
		$items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i = %s', $table, $column, $value ), OBJECT_K );

		return $items;
	}

	function getOrderByOrderID( $order_id ) {
		global $wpdb;

		$order = $wpdb->get_row( $wpdb->prepare("
			SELECT *
			FROM $this->tablename
			WHERE order_id = %s
		", $order_id
		), ARRAY_A );

		return $order;
	}
	function getAllOrderByOrderID( $order_id ) {
		global $wpdb;

		$order = $wpdb->get_results( $wpdb->prepare("
			SELECT *
			FROM $this->tablename
			WHERE order_id = %s
		", $order_id
		), ARRAY_A );

		return $order;
	}

	static function geteBayOrderIds( $wpl_order_ids ) {
	    global $wpdb;

	    if ( !is_array( $wpl_order_ids ) ) {
	        $wpl_order_ids = array( $wpl_order_ids );
        }

        $wpl_order_ids = array_values( array_map( 'strval', $wpl_order_ids ) );
	    if ( empty( $wpl_order_ids ) ) return array();
	    $holders = implode( ',', array_fill( 0, count( $wpl_order_ids ), '%s' ) );

	    return $wpdb->get_col( $wpdb->prepare( "SELECT order_id FROM {$wpdb->prefix}ebay_orders WHERE id IN ( $holders )", $wpl_order_ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $holders is a list of %s placeholders only.
    }

	static function getAllIdsWithStatus( $status ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		$order_ids = $wpdb->get_results( $wpdb->prepare("
			SELECT id
			FROM $table
			WHERE CompleteStatus = %s
			ORDER BY id DESC
		", $status
		), ARRAY_A );

		return $order_ids;
	}

	function getOrderByPostID( $post_id ) {
		global $wpdb;

		$order = $wpdb->get_row( $wpdb->prepare("
			SELECT *
			FROM $this->tablename
			WHERE post_id = %s
		", $post_id
		), ARRAY_A );

		return $order;
	}

	function getAllDuplicateOrders() {
		global $wpdb;
		$items = $wpdb->get_results("
			SELECT order_id, COUNT(*) c
			FROM $this->tablename
			GROUP BY order_id 
			HAVING c > 1
		", OBJECT_K);

		if ( ! empty($items) ) {
			$order = array();
			foreach ($items as &$item) {
				$orders[] = $item->order_id;
			}
			$items = $orders;
		}

		return $items;
	}

	// get the newest modification date of all orders in WP-Lister
	function getDateOfLastOrder( $account_id ) {
		global $wpdb;
		$lastdate = $wpdb->get_var( $wpdb->prepare("
			SELECT LastTimeModified
			FROM $this->tablename
			WHERE account_id = %s
			ORDER BY LastTimeModified DESC LIMIT 1
		", $account_id ) );

		// if there are no orders yet, check the date of the last transaction
		if ( ! $lastdate ) {
			$lastdate = TransactionsModel::getDateOfLastCreatedTransaction( $account_id );
			if ($lastdate) {
				// add two minutes to prevent importing the same transaction again
				$lastdate = mysql2date('U', $lastdate) + 120;
				$lastdate = gmdate('Y-m-d H:i:s', $lastdate );
			}
		}
		return $lastdate;
	}

	// get the creation date of the oldest order in WP-Lister - as unix timestamp
	function getDateOfFirstOrder() {
		global $wpdb;

		// regard ignore_orders_before_ts timestamp if set
		if ( $ts = get_option('wplister_ignore_orders_before_ts') ) {
			WPLE()->logger->info( "getDateOfFirstOrder() - using ignore_orders_before_ts: $ts (raw)");
			return $ts;
		}

		$date = $wpdb->get_var( "
			SELECT date_created
			FROM $this->tablename
			ORDER BY date_created ASC LIMIT 1
		" );

		return strtotime($date);
	}

	function deleteItem( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare("
			DELETE
			FROM $this->tablename
			WHERE id = %s
		", $id ) );
	}

	function updateWpOrderID( $id, $wp_order_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare("
			UPDATE $this->tablename
			SET post_id = %s
			WHERE id    = %s
		", $wp_order_id, $id ) );
		echo wple_esc_data( $wpdb->last_error );
	}

	static public function updateByOrderId( $order_id, $data ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLENAME;

		// update
		$wpdb->update( $table, $data, array( 'order_id' => $order_id ) );
	}

	static function updateExistingOrderStatusFromNewOrderData( $previous_order, $new_order_data, $CompleteStatusOverwrite = false ) {
		// WPLE()->logger->debug( 'updateExistingOrderStatusFromNewOrderData()'.print_r( $data, 1 ) );
		if ( empty($new_order_data) ) return;

		// only update specific status columns from $new_order_data
		// copy only the columns the new order data carries: a missing key raised
		// "Undefined array key" and wrote NULL over the stored value
		$data = array();
		foreach ( array( 'CompleteStatus', 'CheckoutStatus', 'eBayPaymentStatus', 'PaymentMethod', 'LastTimeModified' ) as $column ) {
			if ( array_key_exists( $column, $new_order_data ) ) {
				$data[ $column ] = $new_order_data[ $column ];
			}
		}

		// $data['wp_order_id']          = $new_order_data['post_id'];
		// $data['ShippingService']      = $new_order_data['ShippingService'];
		// $data['ShippingAddress_City'] = $new_order_data['ShippingAddress_City'];

		// allow custom CompleteStatus, like "Merged"
		if ( $CompleteStatusOverwrite ) {
			$data['CompleteStatus']   = $CompleteStatusOverwrite;
		}

		// update order record
		self::updateByOrderId( $previous_order['order_id'], $data );

		// add history record
		$old_status      = $previous_order['CompleteStatus'] ?? '';
		$new_status      = $data['CompleteStatus'] ?? $old_status;
		$history_message = 'Order status has changed from '.$old_status.' to '.$new_status;
		$history_details = array( 'old_status' => $old_status, 'new_status' => $new_status );

        $ordersModel = new EbayOrdersModel();
        $ordersModel->addHistory( $previous_order['order_id'], 'order_status_changed', $history_message, $history_details );

	} // updateExistingOrderStatusFromNewOrderData()

	function getStatusSummary() {
		global $wpdb;
		$result = $wpdb->get_results("
			SELECT CompleteStatus, count(*) as total
			FROM $this->tablename
			GROUP BY CompleteStatus
		");

		$summary = new stdClass();
		foreach ($result as $row) {
			$CompleteStatus = $row->CompleteStatus;
			$summary->$CompleteStatus = $row->total;
		}

		// count total items as well
		$total_items = $wpdb->get_var("
			SELECT COUNT( id ) AS total_items
			FROM $this->tablename
			WHERE NOT CompleteStatus = 'Active' 
		");
		$summary->total_items = $total_items;

        // Shipped and Unshipped
        $total_items = $wpdb->get_var("
			SELECT COUNT( o.id ) AS total_items
			FROM $this->tablename o
			WHERE ShippedTime <> ''
			AND NOT o.CompleteStatus = 'Active' 
		");
        $summary->shipped    = $total_items;
        $summary->unshipped  = $summary->total_items - $total_items;

        // count orders which do (not) exist in WooCommerce
        $total_items = $wpdb->get_var("
			SELECT COUNT( o.id ) AS total_items
			FROM $this->tablename o
			LEFT JOIN {$wpdb->prefix}posts p ON o.post_id = p.ID 
			WHERE p.ID IS NOT NULL
		");
        $summary->has_wc_order    = $total_items;
        $summary->has_no_wc_order = $summary->total_items - $total_items;

		return $summary;
	}


	function getPageItems( $current_page, $per_page ) {
		global $wpdb;

        // CVE-2026-11973: whitelist orderby/order - esc_sql() does not sanitize SQL
        // identifiers and must never be used to build an ORDER BY clause from user input
        $allowed_orderby = array( 'date_created', 'LastTimeModified' );
        $orderby  = wple_sanitize_orderby( isset($_REQUEST['orderby']) ? $_REQUEST['orderby'] : '', $allowed_orderby, 'date_created' );
        $order    = wple_sanitize_order( isset($_REQUEST['order']) ? $_REQUEST['order'] : '', 'DESC' );
        $offset   = absint( ( $current_page - 1 ) * $per_page );
        $per_page = absint( $per_page );

        $join_sql  = '';
        $where_sql = 'WHERE 1 = 1 ';

        // filter order_status
		$order_status = ( isset($_REQUEST['order_status']) ? esc_sql( $_REQUEST['order_status'] ) : 'all');
		if ( $order_status != 'all' ) {
			$where_sql .= "AND o.CompleteStatus = '".$order_status."' ";
		}

		// filter shipped status
        $shipped = isset($_REQUEST['shipped']) ? esc_sql( $_REQUEST['shipped'] ) : '';
        if ( $shipped ) {
            $where_sql .= $shipped == 'yes' ? "AND ShippedTime <> '' " : "AND ShippedTime = ''";
        }

        // filter has_wc_order
        $has_wc_order = isset($_REQUEST['has_wc_order']) ? esc_sql( $_REQUEST['has_wc_order'] ) : '';
        if ( $has_wc_order ) {
            // $where_sql .= $has_wc_order == 'yes' ? "AND o.post_id IS NOT NULL " : "AND o.post_id IS NULL ";
            $join_sql  .= "LEFT JOIN {$wpdb->prefix}posts p ON o.post_id = p.ID ";
            $where_sql .= $has_wc_order == 'yes' ? "AND p.ID IS NOT NULL " : "AND p.ID IS NULL ";
        }

        // filter account_id
		$account_id = ( isset($_REQUEST['account_id']) ? esc_sql( $_REQUEST['account_id'] ) : false);
		if ( $account_id ) {
			$where_sql .= "
				 AND o.account_id = '".$account_id."'
			";
		}

        // filter search_query
		$search_query = ( isset($_REQUEST['s']) ? esc_sql( wple_clean($_REQUEST['s']) ) : false);
		if ( $search_query ) {
			$where_sql .= "
				AND  ( o.buyer_name   LIKE '%".$search_query."%'
					OR o.items        LIKE '%".$search_query."%'
					OR o.details      LIKE '%".$search_query."%'
					OR o.history      LIKE '%".$search_query."%'
					OR o.buyer_userid     = '".$search_query."'
					OR o.buyer_email      = '".$search_query."'
					OR o.order_id         = '".$search_query."'
					OR o.post_id          = '".$search_query."'
					OR o.ShippingAddress_City LIKE '%".$search_query."%' )
			";
		}

		// hide 'Active' orders when showing 'all' orders - unless we have an actual search query
		if ( $order_status == 'all' && empty($search_query) ) {
			$where_sql .= "AND NOT o.CompleteStatus = 'Active' ";
		}

        // get items
		$items = $wpdb->get_results("
			SELECT *
			FROM $this->tablename o
            $join_sql 
            $where_sql
			ORDER BY $orderby $order
            LIMIT $offset, $per_page
		", ARRAY_A);

		// get total items count - if needed
		if ( ( $current_page == 1 ) && ( count( $items ) < $per_page ) ) {
			$this->total_items = count( $items );
		} else {
			$this->total_items = $wpdb->get_var("
				SELECT COUNT(*)
				FROM $this->tablename o
	            $join_sql 
    	        $where_sql
				ORDER BY $orderby $order
			");
		}

		// foreach( $items as &$profile ) {
		// 	$profile['details'] = self::decodeObject( $profile['details'] );
		// }

		return $items;
	}



    /**
     * Check the payment status of the eBay order.
     * @param $order
     *
     * @return bool
     */
    public function orderIsPaid( $order ) {
        WPLE()->logger->info( 'orderIsPaid' );
        if ( is_numeric( $order ) ) {
            WPLE()->logger->info( 'Passed ID: '. $order );
            $order = $this->getOrderByOrderID( $order );
        }

        if ( !$order ) {
            WPLE()->logger->info( 'Order data invalid. Returning FALSE' );
            return false;
        }

        if ( is_string( $order['details'] ) ) {
            $order['details'] = maybe_unserialize( $order['details'] );
        }

        // OrderType::PaidTime will hold the date/time of the payment so if this isn't empty, it means the order's already been paid
        if ( is_callable( array( $order['details'], 'getPaidTime' ) ) && $order['details']->getPaidTime() ) {
            WPLE()->logger->info( 'Found PaidTime. Order is considered paid and complete' );
            return true;
        }

        // Some orders do not have a PaidTime property - but their CompleteStatus is already Completed so let's consider that as well #38125
        if ( $order['CompleteStatus'] == 'Completed' ) {
            WPLE()->logger->info( 'CompleteStatus is set to Completed' );
            return true;
        }

        WPLE()->logger->info( 'PaidTime not found. Order is active/incomplete' );
        return false;
    }

    /**
     * Check the shipped status of the eBay order.
     * @param $order
     *
     * @return bool
     */
    public function orderIsShipped( $order ) {
        if ( is_numeric( $order ) ) {
            $order = $this->getOrderByOrderID( $order );
        }

        if ( !$order ) {
            return false;
        }

        if ( $order['details']->getShippedTime() ) {
            return true;
        }

        return false;
    }

    /**
     * Get the matching Listing ID in WPLE from the given eBay Item ID. If the SKU Matching is enabled, the SKU is used
     * to retrieve the matching Listing ID. If no matches are found, this method returns FALSE.
     *
     * @param $ebay_id int
     * @param $sku string
     * @param $order_id int
     * @return int|bool Returns the local listing's ID or FALSE if no matches are found
     */
    /**
     * post_id of a listing that processListingItem() already matched by eBay Item ID #78109
     * (archived listings are not matched in the first place, see getListingIdFromEbayId())
     */
    protected function getPostIdForMatchedListing( $listing_id ) {
        global $wpdb;
        if ( ! $listing_id ) return false;
        $post_id = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->prefix}ebay_auctions WHERE id = %d AND status <> 'archived'", $listing_id ) );
        return $post_id ? $post_id : false;
    }

    private function getListingIdFromEbayId( $ebay_id, $sku = '', $order_id = 0 ) {
        global $wpdb;

        WPLE()->logger->info( 'getListingIdFromEbayId( '. $ebay_id .', '. $sku .', '. $order_id .')' );
        // check if this listing exists in WP-Lister
        $listing_id = $wpdb->get_var( $wpdb->prepare("SELECT id FROM {$wpdb->prefix}ebay_auctions WHERE ebay_id = %s AND status <> 'archived'", $ebay_id ) );
        WPLE()->logger->info( 'Found #'. $listing_id .' from ebay_auctions table' );


        if ( ! $listing_id && $sku && get_option( 'wplister_match_sales_by_sku', 0 ) == 1 ) {
            $listingItem = WPLE_ListingQueryHelper::findItemBySku( $sku, true );


            if ( $listingItem ) {
                $listing_id = $listingItem->id;
                WPLE()->logger->info( 'found #'. $listing_id .' from findItemBySku()' );
                $history_message = "Matched SKU ({$sku}) to Listing #$listing_id";
                $history_details = array( 'ebay_id' => $ebay_id );
                $this->addHistory( $order_id, 'match_sku', $history_message, $history_details );
            }
        }

        if ( !$listing_id ) {
            WPLE()->logger->info( 'Listing not found' );
            $listing_id = false;
        }

        return $listing_id;
    }


} // class EbayOrdersModel
