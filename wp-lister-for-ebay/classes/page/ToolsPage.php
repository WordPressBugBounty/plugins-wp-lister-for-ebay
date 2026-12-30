<?php
/**
 * ToolsPage class
 *
 */

class ToolsPage extends WPL_Page {

	const slug = 'tools';
	var $debug = false;
	var $resultsHtml = '';

	public function onWpInit() {
		// parent::onWpInit();

		// custom (raw) screen options for tools page
		add_screen_options_panel('wplister_tools_options', '', array( &$this, 'renderSettingsOptions'), $this->main_admin_menu_slug.'_page_wplister-tools' );

		// load scripts for this page only
		add_action( 'admin_enqueue_scripts', array( &$this, 'onWpEnqueueScripts' ) );
		add_thickbox();
	}

	public function onWpAdminMenu() {
		parent::onWpAdminMenu();

		add_submenu_page( self::ParentMenuId, $this->getSubmenuPageTitle( 'Tools' ), __( 'Tools', 'wp-lister-for-ebay' ),
						  'manage_ebay_options', $this->getSubmenuId( 'tools' ), array( &$this, 'onDisplayToolsPage' ) );
	}

	public function handleSubmit() {
		if ( ! current_user_can('manage_ebay_listings') ) return;

		// force wp update check
		if ( $this->requestAction() == 'force_update_check') {
		    check_admin_referer( 'wplister_force_update_check' );

            // global $wpdb;
            // set_site_transient('update_plugins', null);
            delete_site_transient('update_plugins');

		}

	}


	public function getCurrentSqlTime( $gmt = false ) {
		global $wpdb;
		if ( $gmt ) $wpdb->query("SET time_zone='+0:00'");
		$sql_time = $wpdb->get_var("SELECT NOW()");
		return $sql_time;
	}


	public function handleActions() {
		global $wpdb;
		if ( ! current_user_can('manage_ebay_listings') ) return;

		// check action

		if ( isset($_REQUEST['action']) && $_REQUEST['action'] != "-1" ) {

			// check_ebay_connection
			if ( $_REQUEST['action'] == 'check_ebay_connection') {
				check_admin_referer( 'e2e_tools_page' );
				$msg = $this->checkEbayConnection();
				return;
			}

			// check_wc_stock_reduction_mismatch (no nonce needed)
			if ( $_REQUEST['action'] == 'check_wc_stock_reduction_mismatch') {
				require_once( WPLE_PLUGIN_PATH . '/classes/core/WPL_InventoryCheck.php' );
				WPL_InventoryCheck::checkOrdersForStockReductionsMismatch();
			}

			// custom debug code
			if ( $_REQUEST['action'] == 'wple_debug_1') {
				check_admin_referer( 'e2e_tools_page' );
				global $wpdb;

				$post_title = 'this string is 256 characters long - which is 1 too many........................................................................................................................................................................................................';

				$data = array();
				$data['auction_title'] = $post_title;
				$data['status']        = 'TEST';

				$table = $wpdb->prefix . 'ebay_auctions';
				$result = $wpdb->insert( $table, $data );

				echo "<pre>result: ";print_r($result);echo"</pre>";#die();
				echo "<pre>length: ";print_r(strlen($post_title));echo"</pre>";#die();
				echo "<pre>insert_id: ";print_r($wpdb->insert_id);echo"</pre>";#die();
				echo "<pre>last query: ";print_r($wpdb->last_query);echo"</pre>";#die();

				return;
			}

			// check nonce
			if ( check_admin_referer( 'e2e_tools_page' ) ) {

				// check_ebay_time_offset
				if ( $_REQUEST['action'] == 'check_ebay_time_offset') {
					$this->checkEbayTimeOffset();
				}
				// view_logfile
				if ( $_REQUEST['action'] == 'view_logfile') {
					$this->viewLogfile();
				}
				// wplister_clear_log
				if ( $_REQUEST['action'] == 'wplister_clear_log') {
					$this->clearLogfile();
					$this->showMessage('Log file was cleared.');
				}


				// check_wc_out_of_sync
				if ( $_REQUEST['action'] == 'check_wc_out_of_sync') {
					require_once( WPLE_PLUGIN_PATH . '/classes/core/WPL_InventoryCheck.php' );

					$ic = new WPL_InventoryCheck();
					$mode            = isset( $_REQUEST['mode'] )   		 ? sanitize_key($_REQUEST['mode'])   			: 'published';
					$prices          = isset( $_REQUEST['prices'] ) 		 ? sanitize_key($_REQUEST['prices']) 			: false;
					$mark_as_changed = isset( $_REQUEST['mark_as_changed'] ) ? sanitize_key($_REQUEST['mark_as_changed'])	: false;
					$step            = isset( $_REQUEST['step']   ) 		 ? absint($_REQUEST['step'])   			: 0;
					$batch_size      = get_option( 'wplister_inventory_check_batch_size', 200 );

					// check new batch of items
					$new_items_were_processed = $ic->checkProductInventory( $mode, $prices, $step );

					if ( $new_items_were_processed ) {

						// continue with step+1
						$msg = 'Checking inventory, please wait... ';
						if ( $mark_as_changed == 'yes' ) {
							$msg = 'Updating listing status, please wait... ';
						}
						$msg .= '<img src="'.WPLE_PLUGIN_URL.'img/ajax-loader.gif" style="float:left; margin-right:1em; margin-top:0.3em;"/>';

						$step++;
						$msg .= '<br><small>Step '.$step.' / '.($step * $batch_size).' items checked </small>';

						// build button, which is triggered by js automatically
						$url  = 'admin.php?page=wplister-tools&action=check_wc_out_of_sync&mode='.$mode.'&prices='.$prices.'&mark_as_changed='.$mark_as_changed.'&step='.$step.'&_wpnonce='.wp_create_nonce('e2e_tools_page');
						$msg .= '<a href="'.$url.'" id="wple_auto_next_step" class="button" style="display:none">Next</a>';
						wple_show_message( $msg );

					} else {

						// show results
						$ic->showProductInventoryCheckResult( $mode );

						// clear tmp data
						update_option('wple_inventory_check_queue_data', '', 'no');

					}

				} // check_wc_out_of_sync

				// check_wc_out_of_stock
				if ( $_REQUEST['action'] == 'check_wc_out_of_stock') {
					require_once( WPLE_PLUGIN_PATH . '/classes/core/WPL_InventoryCheck.php' );

					$ic = new WPL_InventoryCheck();
					$mark_as_changed = isset( $_REQUEST['mark_as_changed'] ) ? sanitize_key($_REQUEST['mark_as_changed'])	: false;
					$step            = isset( $_REQUEST['step']   ) 		 ? absint($_REQUEST['step'])   			: 0;
					$batch_size      = get_option( 'wplister_inventory_check_batch_size', 200 );

					// check new batch of items
					$new_items_were_processed = $ic->checkProductStock( $step );

					if ( $new_items_were_processed ) {

						// continue with step+1
						$msg = 'Checking for out of stock products, please wait... ';
						if ( $mark_as_changed == 'yes' ) {
							$msg = 'Updating listing status, please wait... ';
						}
						$msg .= '<img src="'.WPLE_PLUGIN_URL.'img/ajax-loader.gif" style="float:left; margin-right:1em; margin-top:0.3em;"/>';

						$step++;
						$msg .= '<br><small>Step '.$step.' / '.($step * $batch_size).' items checked </small>';

						// build button, which is triggered by js automatically
						$url  = 'admin.php?page=wplister-tools&action=check_wc_out_of_stock&mark_as_changed='.$mark_as_changed.'&step='.$step.'&_wpnonce='.wp_create_nonce('e2e_tools_page');
						$msg .= '<a href="'.$url.'" id="wple_auto_next_step" class="button" style="display:none">Next</a>';
						wple_show_message( $msg );

					} else {

						// show results
						$ic->showProductStockCheckResult();

						// clear tmp data
						update_option('wple_inventory_check_queue_data', '', 'no');

					}

				} // check_wc_out_of_stock

				// check_wc_sold_stock
				if ( $_REQUEST['action'] == 'check_wc_sold_stock') {
					require_once( WPLE_PLUGIN_PATH . '/classes/core/WPL_InventoryCheck.php' );
					$ic = new WPL_InventoryCheck();

                    $step            = isset( $_REQUEST['step']   ) 		 ? absint($_REQUEST['step'])   			: 0;
                    $batch_size      = get_option( 'wplister_inventory_check_batch_size', 200 );

                    // check new batch of items
                    $new_items_were_processed = $ic->checkSoldStock( $step );

                    if ( $new_items_were_processed ) {

                        // continue with step+1
                        $msg = 'Checking for sold products, please wait... ';

                        $msg .= '<img src="'.WPLE_PLUGIN_URL.'img/ajax-loader.gif" style="float:left; margin-right:1em; margin-top:0.3em;"/>';

                        $step++;
                        $msg .= '<br><small>Step '.$step.' ('.($step * $batch_size).' items checked)</small>';

                        // build button, which is triggered by js automatically
                        $url  = 'admin.php?page=wplister-tools&action=check_wc_sold_stock&step='.$step.'&_wpnonce='.wp_create_nonce('e2e_tools_page');
                        $msg .= '<a href="'.$url.'" id="wple_auto_next_step" class="button" style="display:none">Next</a>';
                        wple_show_message( $msg );

                    } else {

                        // show results
                        $ic->showCheckSoldStockResult();

                        // clear tmp data
                        update_option('wple_inventory_check_queue_data', '', 'no');

                    }
				}

				// check_ebay_image_requirements
				if ( $_REQUEST['action'] == 'check_ebay_image_requirements') {
					$this->checkProductImages();
				}

                if ( $_REQUEST['action'] == 'wple_clear_eps' ) {
                    $this->clearEpsCache();
                }

				// check_missing_ebay_transactions
				if ( $_REQUEST['action'] == 'check_missing_ebay_transactions') {
					$this->checkTransactions( true );
				}

				// fix_cog_on_imported_orders
				if ( $_REQUEST['action'] == 'fix_cog_on_imported_orders') {
					$this->fixCostOfGoods();
				}

				// lock_all_listings
				if ( $_REQUEST['action'] == 'wple_lock_all_listings') {
					$count = WPLE_ListingQueryHelper::lockAll( 1 );
		    		$this->showMessage( $count .' '. 'items were locked.' );
				}
				// unlock_all_listings
				if ( $_REQUEST['action'] == 'wple_unlock_all_listings') {
					$count = WPLE_ListingQueryHelper::lockAll( 0 );
		    		$this->showMessage( $count .' '. 'items were unlocked.' );
				}

				// archive sold listings
				if ( $_REQUEST['action'] == 'wple_archive_sold_listings') {
					$count = WPLE_ListingQueryHelper::archiveSoldListings();
					$this->showMessage( $count .' '. 'items were archived.' );
				}

				// archive sold listings
				if ( $_REQUEST['action'] == 'wple_archive_ended_listings') {
					$count = WPLE_ListingQueryHelper::archiveEndedListings();
					$this->showMessage( $count .' '. 'items were archived.' );
				}

				// import_wpla_product_ids
				if ( $_REQUEST['action'] == 'import_wpla_product_ids') {
					self::importWplaProductIds();
				}

				// update shipped time from orders
                if ( $_REQUEST['action'] == 'update_orders_shipped_time' ) {
				    $om              = new EbayOrdersModel();
                    $step            = isset( $_REQUEST['step'] ) ? absint($_REQUEST['step']) : 0;
                    $batch_size      = get_option( 'wplister_inventory_check_batch_size', 200 );

                    EbayController::loadEbayClasses();

                    // check new batch of items
                    $page = $step + 1;
                    $_REQUEST['shipped'] = 'no';
                    $orders = $om->getPageItems( $page, $batch_size );

                    if ( $orders ) {

                        // continue with step+1
                        $msg = 'Updating orders, please wait... ';
                        $msg .= '<img src="'.WPLE_PLUGIN_URL.'img/ajax-loader.gif" style="float:left; margin-right:1em; margin-top:0.3em;"/>';

                        foreach ( $orders as $order ) {
                            // extract the ShippedTime
                            $item_details = maybe_unserialize( $order['details'] );
                            if ( $item_details ) {
                                $shipped_time = EbayOrdersTable::convertEbayDateToSql( $item_details->ShippedTime );
                                if ( $shipped_time ) {
                                    $wpdb->update( $wpdb->prefix .'ebay_orders', array( 'ShippedTime' => $shipped_time ), array( 'id' => $order['id'] ) );
                                }
                            }
                        }

                        $step++;
                        $msg .= '<br><small>Step '.$step.' / '.($step * $batch_size).' orders checked </small>';

                        // build button, which is triggered by js automatically
                        $url  = 'admin.php?page=wplister-tools&action=update_orders_shipped_time&step='.$step.'&_wpnonce='.wp_create_nonce('e2e_tools_page');
                        $msg .= '<a href="'.$url.'" id="wple_auto_next_step" class="button" style="display:none">Next</a>';
                        wple_show_message( $msg );

                    } else {
                        // show results
                        wple_show_message( 'Orders have been updated.' );
                    }
                }

				// assign_all_data_to_default_account
				if ( $_REQUEST['action'] == 'assign_all_data_to_default_account') {
					WPL_Setup::assignAllDataToDefaultAccount();
		    		$this->showMessage( sprintf( 'All listings, orders and profiles have been assigned to your default account %s.', get_option('wplister_default_account_id') ) );
				}


				// GetTokenStatus
				if ( $_REQUEST['action'] == 'GetTokenStatus') {

					$account_id = isset( $_REQUEST['account_id'] ) ? wple_clean( $_REQUEST['account_id'] ) : get_option('wplister_default_account_id');
					$account    = $account_id ? WPLE_eBayAccount::getAccount( $account_id ) : false;

					// wplister_default_account_id is only written when an account is connected
					// through the Accounts page, so it can be missing on an otherwise working
					// install. Without this fallback an OAuth account drops into the legacy
					// branch below and the check measures nothing at all. (#77127)
					if ( ! $account ) {
						foreach ( WPLE_eBayAccount::getAll() as $candidate ) {
							if ( ! empty( $candidate->oauth_token ) ) {
								$account = $candidate;
								break;
							}
						}
					}

					if ( $account && ! empty( $account->oauth_token ) ) {

						// OAuth account: GetTokenStatus belongs to the legacy Auth'n'Auth call family
						// and always answers eBay error 16112 "Invalid authentication method" here.
						// Measure what can actually expire instead: mint a fresh access token from
						// the stored refresh token, which is the credential that really goes stale.
						$minted = WPLE_eBayAccount::maybeMintToken( $account->id, true, true ); // user clicked: ignore the dead-token backoff

						if ( $minted ) {
							$account = WPLE_eBayAccount::getAccount( $account->id );
							$msg  = sprintf( __( 'Your eBay account %s uses OAuth. A fresh access token was just obtained from eBay, so your connection is working.', 'wp-lister-for-ebay' ), wple_esc_data( $account->title ) );
							if ( $account->refresh_token_expiry ) {
								$msg .= ' ' . sprintf( __( 'You will need to reconnect this account on %s (in %s).', 'wp-lister-for-ebay' ), $account->refresh_token_expiry, human_time_diff( strtotime( $account->refresh_token_expiry ) ) );
							}
							$this->showMessage( $msg );
						} else {
							$refresh_url = 'admin.php?page=wplister-settings&tab=accounts&action=wple_edit_account&ebay_account=' . $account->id;
							$msg  = sprintf( __( 'Could not obtain a fresh access token for your eBay account %s. Please reconnect this account.', 'wp-lister-for-ebay' ), wple_esc_data( $account->title ) );
							$msg .= ' &nbsp; <a href="'.$refresh_url.'" class="button button-primary">' . __( 'Refresh Token', 'wp-lister-for-ebay' ) . '</a>';
							$this->showMessage( $msg, true );
						}

					} else {

						$this->initEC();
						$expdate = $this->EC->GetTokenStatus();
						$this->EC->closeEbay();

						if ( ! empty( $expdate ) ) {
							$msg  = __( 'Your token will expire on', 'wp-lister-for-ebay' ) . ' ' . $expdate;
							$msg .= ' (' . human_time_diff( strtotime($expdate) ) . ' from now)';
							$this->showMessage( $msg );
						} else {
							// Never fall through to human_time_diff() with an empty date - strtotime('')
							// is false and the diff is then measured from the Unix epoch, which renders
							// as "(57 years from now)" and reads like a clean bill of health. See #77127.
							$this->showMessage( __( 'Could not read the token expiration date from eBay. Any error message eBay returned is shown above. Note that the date shown for this account on your Accounts page was not verified by this check.', 'wp-lister-for-ebay' ), true );
						}

					}
				}
				// GetUser
				if ( $_REQUEST['action'] == 'GetUser') {
					$this->initEC();
					$UserID = $this->EC->GetUser();
					$this->EC->GetUserPreferences();
					$this->EC->closeEbay();
					$this->showMessage( __( 'Your UserID is', 'wp-lister-for-ebay' ) . ' ' . wple_esc_data( $UserID ) );
				}


				// update_ebay_transactions
				if ( $_REQUEST['action'] == 'update_ebay_transactions_30') {
					$this->initEC();
					$tm = $this->EC->loadTransactions( 30 );
					$this->EC->updateListings();
					$this->EC->closeEbay();

					// show transaction report
					$msg  = $tm->count_total .' '. __( 'Transactions were loaded from eBay.', 'wp-lister-for-ebay' ) . '<br>';
					$msg .= __( 'Timespan', 'wp-lister-for-ebay' ) .': '. $tm->getHtmlTimespan();
					$msg .= '&nbsp;&nbsp;';
					$msg .= '<a href="#" onclick="jQuery(\'#transaction_report\').toggle();return false;">'.__( 'show details', 'wp-lister-for-ebay' ).'</a>';
					$msg .= $tm->getHtmlReport();
					$this->showMessage( $msg );
				}

				// update_ebay_orders
				if ( $_REQUEST['action'] == 'update_ebay_orders_30') {
					$this->initEC();
					$om = $this->EC->loadEbayOrders( 30 );
					$this->EC->updateListings();
					$this->EC->closeEbay();

					// show report
					$msg  = $om->count_total .' '. __( 'Orders were loaded from eBay.', 'wp-lister-for-ebay' ) . '<br>';
					$msg .= __( 'Timespan', 'wp-lister-for-ebay' ) .': '. $om->getHtmlTimespan();
					$msg .= '&nbsp;&nbsp;';
					$msg .= '<a href="#" onclick="jQuery(\'.ebay_order_report\').toggle();return false;">'.__( 'show details', 'wp-lister-for-ebay' ).'</a>';
					$msg .= $om->getHtmlReport();
					$this->showMessage( $msg );
				}

				// wple_upgrade_tables_to_utf8mb4
				if ( $_REQUEST['action'] == 'wple_upgrade_tables_to_utf8mb4') {
					$this->upgradeTablesUTF8MB4();
				}

				// wple_repair_crashed_tables
				if ( $_REQUEST['action'] == 'wple_repair_crashed_tables') {
					$this->repairCrashedTables();
				}

				// wple_run_daily_schedule
				if ( $_REQUEST['action'] == 'wple_run_daily_schedule') {
					do_action( 'wple_daily_schedule' );
				}

				// wple_run_update_schedule
				if ( $_REQUEST['action'] == 'wple_run_update_schedule') {
					do_action( 'wplister_update_auctions' );
				}

				// clear policies
                if ( $_REQUEST['action'] == 'wple_clean_policies' ) {
                    $lm = new ListingsModel();

                    $step            = isset( $_REQUEST['step']   ) ? absint($_REQUEST['step']) : 0;
                    $batch_size      = 200;

                    // run cleaner
                    $offset = $batch_size * $step;
                    $published = WPLE_ListingQueryHelper::getAllPublished( $batch_size, $offset );
                    $prepared = WPLE_ListingQueryHelper::getAllPrepared();
                    $verified = WPLE_ListingQueryHelper::getAllVerified();

                    $listings = array_merge( $published, $prepared, $verified );
                    $listings = array_slice( $listings, $offset, $batch_size );

                    if ( $listings ) {
                        foreach ( $listings as $listing ) {
                            $lm->cleanListingPolicies( $listing );
                        }

                        // continue with step+1
                        $msg = 'Removing policies, please wait... ';
                        $msg .= '<img src="'.WPLE_PLUGIN_URL.'img/ajax-loader.gif" style="float:left; margin-right:1em; margin-top:0.3em;"/>';

                        $step++;
                        $msg .= '<br><small>Step '.$step.': '.($step * $batch_size).' item policies removed </small>';

                        // build button, which is triggered by js automatically
                        $url  = 'admin.php?page=wplister-tools&action=wple_clean_policies&step='.$step.'&_wpnonce='.wp_create_nonce('e2e_tools_page');
                        $msg .= '<a href="'.$url.'" id="wple_auto_next_step" class="button" style="display:none">Next</a>';
                        wple_show_message( $msg );
                    } else {
                        // show results
                        wple_show_message('Policies from all published listings have been removed.');
                    }

                }

                if ( $_REQUEST['action'] == 'wple_fix_template_functions' ) {
				    $report = TemplatesModel::check_template_function_conflicts();

				    if ( !empty( $report['conflicts'] ) ) {
				        // append _X to the function for each of the templates using it
				        foreach ( $report['conflicts'] as $func => $templates ) {
				            $x = 1;
                            foreach ( $templates as $template ) {
                                $dir_name = $report['paths'][ $template['id'] ];

                                $tpl = new TemplatesModel( $dir_name );

                                if ( $tpl ) {
                                    $src = $tpl->getFunctions();
                                    $x = rand(1, 9999);
                                    $new_function = wple_add_name_prefix_index( $func, $x );
                                    $src = str_replace( $func, $new_function, $src );

                                     file_put_contents( $tpl->folderpath .'/functions.php', $src );
                                }
                                $x++;
                            }
                        }
                    }

                    wple_show_message('Template functions have been renamed.');
                }

				if ( $_REQUEST['action'] == 'wple_fix_delayed_listing_update_loop' ) {
                    delete_option( 'wple_job_reapply_profile_id' );
                    delete_option( 'wple_job_reapply_template_id' );

					wple_show_message('Pending profile updates have been cleared.');
				}

			} else {
				die ('not allowed');
			}

		} // if $_REQUEST['action']

	} // handleActions()


	public function onDisplayToolsPage() {

		$this->check_wplister_setup();

		$this->handleActions();

		// nav tabs
        $active_tab = isset( $_GET[ 'tab' ] ) ? sanitize_key($_GET[ 'tab' ]) : 'inventory';
		if ( $active_tab == 'stock_log' ) {
			return $this->displayStockLogPage();
		}
        
		$aData = array(
			'plugin_url'				=> self::$PLUGIN_URL,
			'message'					=> $this->message,
			'results'					=> isset($this->results) ? $this->results : '',
			'resultsHtml'				=> isset($this->resultsHtml) ? $this->resultsHtml : '',
			'debug'						=> isset($debug) ? $debug : '',
			'tools_url'	 				=> 'admin.php?page='.self::ParentMenuId.'-tools',
			'form_action'				=> 'admin.php?page='.self::ParentMenuId.'-tools'
		);

		if ( $active_tab == 'developer' ) {
	        $aData['form_action'] = 'admin.php?page='.self::ParentMenuId.'-tools'.'&tab=developer';
			$this->display( 'tools_debug', $aData );
			return;
		}

		$this->display( 'tools_page', $aData );
	}

    public function displayStockLogPage() {
        // If WPLA is available, stock logging will be disabled in WPLE so display a notification about that
        if ( class_exists( 'WPLA_Core' ) ) {
            $stocks_url = admin_url( 'admin.php?page=wpla-tools&tab=stock_log' );
            $msg = sprintf( __( 'WP-Lister Amazon is active so stock logging in eBay is disabled. View the stocks log <a href="%s">here</a> instead.', 'wp-lister-for-ebay' ), $stocks_url );
            wple_show_message( $msg );
        }

        // create table and fetch items to show
        $stockslogTable = new WPLE_StocksLogTable();
        $stockslogTable->prepare_items();

        $form_action = 'admin.php?page='.self::ParentMenuId.'-tools'.'&tab=stock_log';

        $aData = array(
            'plugin_url'				=> self::$PLUGIN_URL,
            'message'					=> $this->message,

            'listingsTable'				=> $stockslogTable,
            'tableSize'					=> $stockslogTable->get_table_size(),

            'tools_url'				    => 'admin.php?page='.self::ParentMenuId.'-tools',
            'form_action'				=> $form_action,
        );
        $this->display( 'settings_dev_stockslog', $aData );
    }

	public function checkEbayTimeOffset() {

		$this->initEC();

		// Two different clocks, and they must not be confused. This line used to read
		// 'eBay time GMT' while carrying the NTP value, so a screenshot of the green box
		// looked like proof of a working eBay connection. It never was: all it showed was
		// that outbound UDP/123 to Google works. Support read it as a connection test and
		// so did customers, which sent at least one import diagnosis down the wrong path.
		//
		//   NTP  - time.google.com over UDP. Says whether this server's clock is right.
		//          Never touches api.ebay.com and says nothing about the connection.
		//   eBay - GetUser over the real API transport. This one *is* the
		//          connection test, and it returns eBay's own clock.
		//
		// Show both, label both, and never let one stand in for the other. (#77195)
		$ntp_time   = $this->EC->getNTPTime();
		$ebay_time  = false;
		$ebay_error = '';

		// Only ask eBay when there is an account to ask with - otherwise the call fails for
		// a reason that has nothing to do with clocks and would read as a broken connection.
		$has_account = (bool) WPLE_eBayAccount::getAll();

		if ( $has_account ) {
			$ebay_raw = $this->EC->getEbayServerTime();

			// getEbayServerTime() returns a formatted string when eBay answered and the response
			// *object* on every other Ack - and an object is always truthy in PHP, so only
			// is_string() tells a real answer apart from a failed call. (#77127)
			if ( is_string( $ebay_raw ) && '' !== $ebay_raw ) {
				$ebay_time = $ebay_raw;
			} else {
				$ebay_error = $this->getEbayErrorMessage( $ebay_raw );
			}
		}

		// Reference clock for the offset: NTP by preference, because it is independent of
		// eBay and still answers when the connection is down - which is exactly when this
		// page gets opened. Fall back to eBay's clock where outbound UDP/123 is blocked,
		// which is common on shared hosting.
		$reference_time  = ( false !== $ntp_time ) ? $ntp_time : $ebay_time;
		$reference_label = ( false !== $ntp_time ) ? 'NTP' : 'eBay';

		if ( false === $reference_time ) {
			$this->showMessage( __( 'Could not read the time from time.google.com (NTP) or from eBay, so no clock offset could be measured.', 'wp-lister-for-ebay' ), true );
			$this->EC->closeEbay();
			return;
		}

		$php_time     = date( 'Y-m-d H:i:s', time() );
		$php_time_gmt = gmdate( 'Y-m-d H:i:s', time() );
		$sql_time     = $this->getCurrentSqlTime( false );
		$sql_time_gmt = $this->getCurrentSqlTime( true );

		$reference_ts = strtotime( substr( $reference_time, 0, 16 ) );
		$sql_time_ts  = strtotime( substr( $sql_time, 0, 16 ) );
		$time_diff    = $reference_ts - $sql_time_ts;
		$hours_offset = intval( $time_diff / 3600 );

		if ( false !== $ntp_time ) {
			$ntp_line = $ntp_time;
		} else {
			$ntp_line = __( 'no answer - outbound UDP port 123 is most likely blocked on this server. This says nothing about eBay.', 'wp-lister-for-ebay' );
		}

		if ( false !== $ebay_time ) {
			$ebay_line = $ebay_time . ' - ' . __( 'eBay answered, so the connection works.', 'wp-lister-for-ebay' );
		} elseif ( ! $has_account ) {
			$ebay_line = __( 'not checked - no eBay account is connected on this site.', 'wp-lister-for-ebay' );
		} else {
			$ebay_line = __( 'NO ANSWER - the connection to eBay is not working.', 'wp-lister-for-ebay' );
			if ( '' !== $ebay_error ) {
				$ebay_line .= '<br>&nbsp; &nbsp; &nbsp; eBay: ' . wp_kses_post( $ebay_error );
			}
		}

		$msg  = '';
		$msg .= '<strong>' . __( 'Server clock', 'wp-lister-for-ebay' ) . '</strong> &ndash; ' . __( 'does not involve eBay', 'wp-lister-for-ebay' ) . '<br>';
		$msg .= 'NTP time GMT (time.google.com): '. $ntp_line . "<br><br>";
		$msg .= '<strong>' . __( 'eBay connection', 'wp-lister-for-ebay' ) . '</strong> &ndash; ' . __( 'a real API call to eBay', 'wp-lister-for-ebay' ) . '<br>';
		$msg .= 'eBay time GMT (GetUser): '. $ebay_line . "<br><br>";
		$msg .= 'SQL time GMT : '. $sql_time_gmt . "<br>";
		$msg .= 'PHP time GMT : '. $php_time . " - date()<br>";
		$msg .= 'PHP time GMT : '. $php_time_gmt . " - gmdate()<br><br>";
		$msg .= 'Local SQL time: '. $sql_time . "<br>";
		$msg .= sprintf( __( 'Time difference (local SQL vs %s):', 'wp-lister-for-ebay' ), $reference_label ) . ' ' . human_time_diff( $reference_ts, $sql_time_ts );
		$msg .= ' ( offset: '.	$hours_offset . " )<br>";
		$this->showMessage( $msg );

		$this->EC->closeEbay();
	}

	/**
	 * eBay's own reason for a failed call, or '' when there is none.
	 *
	 * Neither isset() nor empty() may be used on an EbatNs response or on the error
	 * objects inside it: EbatNs_SimpleType declares __get() but no __isset(), and both
	 * constructs consult __isset() first. On a protected property with no __isset() that
	 * answers "not set" for every populated message, so an empty()-guarded reader is dead
	 * code that always returns ''. Read the properties directly - the patched __get()
	 * hands back '' for anything it cannot read. (#77195, #77127)
	 *
	 * @param  mixed  $response  EbatNs response object, or whatever the caller got instead
	 * @return string
	 */
	protected function getEbayErrorMessage( $response ) {

		if ( ! is_object( $response ) ) return '';

		$error_set = $response->Errors;

		if ( ! is_array( $error_set ) ) {
			$error_set = is_object( $error_set ) ? array( $error_set ) : array();
		}

		foreach ( $error_set as $error ) {
			if ( ! is_object( $error ) ) continue;

			$long = (string) $error->LongMessage;
			if ( '' !== $long ) return $long;

			$short = (string) $error->ShortMessage;
			if ( '' !== $short ) return $short;
		}

		return '';
	}

	public function viewLogfile() {

		echo "<pre>";
		if ( is_readable( WPLE()->logger->file ) ) echo wple_esc_data( file_get_contents( WPLE()->logger->file ) );
		echo "<br>logfile: " . wple_esc_data( WPLE()->logger->file ) . "<br>";
		echo "</pre>";

	}

	public function clearLogfile() {
		file_put_contents( WPLE()->logger->file, '' );
	}

	public function renderSettingsOptions() {
		?>
		<div class="hidden" id="screen-options-wrap" style="display: block;">
			<form method="post" action="" id="dev-settings">
				<h5>Show on screen</h5>
				<div class="metabox-prefs">
						<label for="dev-hide">
							<input type="checkbox" onclick="jQuery('.dev_box').toggle();" value="dev" id="dev-hide" name="dev-hide" class="hide-column-tog">
							Developer options
						</label>
					<br class="clear">
				</div>
			</form>
		</div>
		<?php
	}



	public function onWpEnqueueScripts() {

		// testing:
		// jQuery UI progressbar
        wp_enqueue_script('jquery-ui-core');
        wp_enqueue_script('jquery-ui-progressbar');

        // only enqueue JobRunner.js on WP-Lister's pages
        if ( ! isset( $_REQUEST['page'] ) ) return;
       	if ( substr( $_REQUEST['page'], 0, 8 ) != 'wplister' ) return;

		// JobRunner
		wp_register_script( 'wpl_JobRunner', self::$PLUGIN_URL.'js/classes/JobRunner.js', array( 'jquery', 'jquery-ui-core', 'jquery-ui-progressbar' ), WPLE_PLUGIN_VERSION );
		wp_enqueue_script( 'wpl_JobRunner' );

		wp_localize_script('wpl_JobRunner', 'wpl_JobRunner_i18n', array(
				'msg_loading_tasks' 	=> __( 'fetching list of tasks', 'wp-lister-for-ebay' ).'...',
				'msg_estimating_time' 	=> __( 'estimating time left', 'wp-lister-for-ebay' ).'...',
				'msg_finishing_up' 		=> __( 'finishing up', 'wp-lister-for-ebay' ).'...',
				'msg_all_completed' 	=> __( 'All {0} tasks have been completed.', 'wp-lister-for-ebay' ),
				'msg_processing' 		=> __( 'processing {0} of {1}', 'wp-lister-for-ebay' ),
				'msg_time_left' 		=> __( 'about {0} remaining', 'wp-lister-for-ebay' ),
				'footer_dont_close' 	=> __('Please don\'t close this window until all tasks are completed.', 'wp-lister-for-ebay'),
                'request_threads'       => get_option( 'wplister_multi_threading_limit', 1 ),
				'wple_ajax_nonce'       => wp_create_nonce('wple_ajax_nonce')
			)
		);

	    // jQuery UI Dialog
    	// wp_enqueue_style( 'wp-jquery-ui-dialog' );
	    // wp_enqueue_script ( 'jquery-ui-dialog' );

	} // onWpEnqueueScripts



	// convert plugin tables to utf8mb4
	// (this should happen automatically on WP4.2, but WordPress only converts utf8 tables and leaves latin1 tables unchanged)
	public function upgradeTablesUTF8MB4() {
		global $wpdb;

		// get list of our tables
		$tables = $wpdb->get_col( "SHOW TABLES LIKE '{$wpdb->prefix}ebay_%'" );
		if ( empty($tables) ) {
			wple_show_message('no tables found.','error');
			return;
		}

		// convert all tables
		foreach ( $tables as $table ) {
			$converted = WPLE_UpgradeHelper::convert_custom_table_to_utf8mb4( $table );
			if ( $converted ) {
				wple_show_message('Table <i>'.$table.'</i> was converted.');
			} else {
				wple_show_message('Table <i>'.$table.'</i> was not converted.','error');
			}
		}

	} // upgradeTablesUTF8MB4()

	// check and repair all SQL tables
	public function repairCrashedTables() {
		global $wpdb;
		$repaired = 0;

		// get list of all tables
		$tables = $wpdb->get_col( "SHOW TABLES" );
		if ( empty($tables) ) {
			wple_show_message('no tables found.','error');
			return;
		}

		// convert all tables
		foreach ( $tables as $table ) {

			// check table
			// $check_result = $wpdb->get_results( "CHECK TABLE `$table`" );
			$check_result = $wpdb->get_results( "CHECK TABLE `$table` QUICK" );
			if ( empty( $check_result ) ) continue;
			if ( ! is_array( $check_result ) ) continue;

			// check result
			$msg_text = $check_result[0]->Msg_text;
            if( $msg_text == 'Table is already up to date' || $msg_text == 'OK' ) continue;

            // table needs to be repaired
			$repair_result = $wpdb->get_results( "REPAIR TABLE `$table`" );
			// echo "<pre>";print_r($repair_result);echo"</pre>";
			// echo "<pre>";print_r($wpdb->last_error);echo"</pre>";

			wple_show_message('Table <i>'.$table.'</i> was repaired.');
			$repaired++;
		}

		wple_show_message( $repaired . ' table(s) have been repaired.');

	} // repairCrashedTables()



	// Import WPLA Product IDs
	public function importWplaProductIds() {
		global $wpdb;

		// fetch all UPCs
		$products = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", '_amazon_id_type', 'UPC' ) );
		$upc_count = 0;
		foreach ( $products as $post_id ) {
			$upc = get_post_meta( $post_id, '_amazon_product_id', true );
			if ( empty( $upc ) ) continue;
			update_post_meta( $post_id, '_ebay_upc', $upc );
			wp_cache_flush();
			$upc_count++;
		}

		// fetch all EANs
		$products = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", '_amazon_id_type', 'EAN' ) );
		$ean_count = 0;
		foreach ( $products as $post_id ) {
			$ean = get_post_meta( $post_id, '_amazon_product_id', true );
			if ( empty( $ean ) ) continue;
			update_post_meta( $post_id, '_ebay_ean', $ean );
			wp_cache_flush();
			$ean_count++;
		}

        // get product id for products with the product ID type set to 'profile settings'
        // (only available if WPLA is active)
        if ( class_exists( 'WPLA_AmazonProfile' ) ) {
            $products = $wpdb->get_col( "SELECT post_id FROM `{$wpdb->prefix}postmeta` WHERE meta_key = '_amazon_id_type' AND meta_value = ''" );

            foreach ( $products as $post_id ) {
                // get profile_id from product ID
                $listing_profile_id = $wpdb->get_var( $wpdb->prepare( "SELECT profile_id FROM {$wpdb->prefix}amazon_listings WHERE post_id = %d", $post_id ) );

                if ( ! $listing_profile_id ) {
                    continue;
                }

                $profile = new WPLA_AmazonProfile( $listing_profile_id );

                if ( empty( $profile->fields['external_product_id_type'] ) ) {
                    continue;
                }

                $id_type = $profile->fields['external_product_id_type'];

                if ( $id_type == 'UPC' ) {
                    $upc = get_post_meta( $post_id, '_amazon_product_id', true );
                    if ( empty( $upc ) ) {
                        continue;
                    }
                    update_post_meta( $post_id, '_ebay_upc', $upc );
                    wp_cache_flush();
                    $upc_count++;
                } elseif ( $id_type == 'EAN' ) {
                    $ean = get_post_meta( $post_id, '_amazon_product_id', true );
                    if ( empty( $ean ) ) {
                        continue;
                    }
                    update_post_meta( $post_id, '_ebay_ean', $ean );
                    wp_cache_flush();
                    $ean_count++;
                }
            }
        }

        wple_show_message( $upc_count .' '. 'UPCs were imported.' );
        wple_show_message( $ean_count .' '. 'EANs were imported.' );
		//return $count;
	} // importWplaProductIds()



	// create missing COG data eBay orders
	public function fixCostOfGoods() {

		$om = new EbayOrdersModel();
		$orders = $om->getAll();
		// echo "<pre>";print_r($orders);echo"</pre>";#die();

		$updated_orders = 0;

		// loop orders
		foreach ($orders as $order) {

			$post_id = $order['post_id'];
			if ( ! $post_id ) continue;

			// check if order exist - prevent fatal error in WC_COG::set_order_item_cost_meta()
			$_order = wc_get_order( $post_id );
			if ( ! $_order ) continue;

			// skip orders with existing cog data
			if ( get_post_meta( $post_id, '_wc_cog_order_total_cost', true ) ) continue;


			// trigger COG update
			do_action( 'wplister_after_create_order', $post_id );
			// WC_COG::set_order_item_cost_meta( $post_id ); // might work as well...

			$updated_orders++;
		}


		$msg = $updated_orders . ' orders were updated.<br><br>';
		wple_show_message( $msg );

	} // fixCostOfGoods



	// create missing transactions from eBay orders
	public function checkTransactions( $show_message = false ) {

		$om = new EbayOrdersModel();
		$tm = new TransactionsModel();
		$orders = $om->getAll();
		// echo "<pre>";print_r($orders);echo"</pre>";#die();
		$created_transactions = 0;
		$pending_orders = 0;

		// loop orders
		foreach ($orders as $order) {

			$order_details = $om->decodeObject( $order['details'], false, true );
			// echo "<pre>";print_r($order_details);echo"</pre>";#die();

			// skip if this order has been processed already
			if ( $tm->getTransactionByEbayOrderID( $order['order_id'] ) )
				continue;

			// limit processing to 500 orders at a time
			if ( $created_transactions >= 500 ) {
				$pending_orders++;
				continue;
			}

			// loop transactions
			$transactions = $order_details->TransactionArray;
			foreach ($transactions as $Transaction) {

				// echo "<pre>";print_r($Transaction->TransactionID);echo"</pre>";#die();
				// $transaction_id = $Transaction->TransactionID;

				// create transaction
				$txn_id = $tm->createTransactionFromEbayOrder( $order, $Transaction );
				// echo "<pre>created transaction ";print_r($Transaction->TransactionID);echo"</pre>";#die();
				$created_transactions++;
			}

		}

		$msg = $created_transactions . ' transactions were created.<br><br>';
		if ( $pending_orders ) {
			$msg .= 'There are ' . $pending_orders . ' more orders to process. Please run this check again until all orders have been processed.';
		} else {
			$msg .= 'Please visit the <a href="admin.php?page=wplister-transactions">Transactions</a> page to check for duplicates.';
		}
		if ( $show_message ) $this->showMessage( $msg );

		// return number of orders which still need to be processed
		return $pending_orders;
	} // checkTransactions




	public function checkProductImages() {

		// get all listings
		$listings       = WPLE_ListingQueryHelper::getAll();
		$found_images   = array();
		$found_products = array();
		$min_width      = intval( apply_filters( 'wple_listing_image_min_width', 500 ) );
		$min_height     = intval( apply_filters( 'wple_listing_image_min_height', 500 ) );
		$smallest_side = min( $min_height, $min_width );


		// process published listings
		foreach ( $listings as $item ) {

			// get featured image id
			$post_id = $item['post_id'];
			$thumbnail_id = get_post_thumbnail_id( $post_id );
			if ( ! $thumbnail_id ) continue;

			$attachment_ids   = array();
			$attachment_ids[] = $thumbnail_id;

			// get gallery images
			$gallery_images = get_post_meta( $post_id, '_product_image_gallery', true );
			if ( ! empty( $gallery_images ) ) {
				$gallery_image_ids = explode( ',', $gallery_images );
				foreach ( $gallery_image_ids as $image_id ) {
					$attachment_ids[] = $image_id;
				}
				$attachment_ids = array_unique( $attachment_ids );
			}

			// process each found image
			foreach ( $attachment_ids as $attachment_id ) {

				// get attachment meta data
				$meta = wp_get_attachment_metadata( $attachment_id );
				if ( empty ( $meta ) ) continue;
				// echo "<pre>";print_r($meta);echo"</pre>";#die();

				// check if at least one side is 500px or longer
				if ( ( $meta['width'] >= $min_width ) || ( $meta['height'] >= $min_height ) ) {

					if ( isset($_REQUEST['deep_scan']) && $_REQUEST['deep_scan'] == 'yes' ) {
				        $filepath  = get_attached_file( $attachment_id );
				        if ( ! file_exists( $filepath ) ) continue;
				        $imagesize = getimagesize( $filepath ); // check actual image size instead of relying on WP meta data
				        $meta['width']  = $imagesize[0];
				        $meta['height'] = $imagesize[1];
						if ( ( $meta['width'] >= $min_width ) || ( $meta['height'] >= $min_height ) ) {
							continue;
						}
					} else {
						continue;
					}
				}

				// echo "<pre>";print_r($attachment_id);echo"</pre>";#die();

				// get image url
				$image_attributes    = wp_get_attachment_image_src( $attachment_id, 'full' );
				$meta['url']         = $image_attributes[0];

				$meta['post_id']     = $post_id;
				$meta['ebay_id']     = $item['ebay_id'];
				$meta['ViewItemURL'] = $item['ViewItemURL'];

				// add to list of found images
				$found_images[ $attachment_id ] = $meta;

			} // each $attachment_id

		} // each $item
		// echo "<pre>";print_r($found_images);echo"</pre>";

		// return if empty
		if ( empty( $found_images ) ) {
			$msg  = '<p>'.'<b>All images seems to be okay.</b>';
			$msg .= '</p><p>';
			$url = 'admin.php?page=wplister-tools&action=check_ebay_image_requirements&deep_scan=yes&_wpnonce='.wp_create_nonce('e2e_tools_page');
			$msg .= '<a href="'.$url.'" class="button">'.__( 'Perform Deep Scan', 'wp-lister-for-ebay' ).'</a> &nbsp; ';
			$msg .= 'Click this button to examine each image file and calculate its actual dimensions.';
			$msg .= '</p>';
			$this->showMessage( $msg );
			return;
		}


		$msg = '<p>';
		$msg .= 'Warning: Some product images do not meet the requirements.';
		$msg .= '</p>';

		// table header
		$msg .= '<table style="width:100%">';
		$msg .= "<tr>";
		$msg .= "<th style='text-align:left'>Width</th>";
		$msg .= "<th style='text-align:left'>Height</th>";
		$msg .= "<th style='text-align:left'>File</th>";
		$msg .= "<th style='text-align:left'>Product</th>";
		$msg .= "<th style='text-align:left'>eBay ID</th>";
		$msg .= "<th style='text-align:left'>ID</th>";
		$msg .= "</tr>";

		// table rows
		foreach ( $found_images as $attachment_id => $item ) {

			// get column data
			$post_id = $item['post_id'];
			$ebay_id = wple_esc_data( $item['ebay_id'] );
			$width   = $item['width'];
			$height  = $item['height'];
			$file    = wple_esc_data( $item['file'] );
			$url     = $item['url'];
			$title   = wple_esc_data( ProductWrapper::getProductTitle( $item['post_id'] ) );

			// build links
			$ebay_url = $item['ViewItemURL'] ? $item['ViewItemURL'] : $ebay_url = 'http://www.ebay.com/itm/'.$ebay_id;
			$ebay_link = '<a href="'.esc_url( $ebay_url ).'" target="_blank">'.$ebay_id.'</a>';
			$edit_link = '<a href="post.php?action=edit&post='.$post_id.'" target="_blank">'.$title.'</a>';
			$file_link = '<a href="'.esc_url( $url ).'" target="_blank">'.$file.'</a>';

			// build table row
			$msg .= "<tr>";
			$msg .= "<td>$width</td>";
			$msg .= "<td>$height</td>";
			$msg .= "<td>$file_link</td>";
			$msg .= "<td>$edit_link (ID $post_id)</td>";
			$msg .= "<td>$ebay_link</td>";
			$msg .= "<td>$attachment_id</td>";
			$msg .= "</tr>";
		}
		$msg .= '</table>';


		// The old "Resize all" button overwrote the original media files and cleared the EPS
		// cache of every affected listing. Small pictures are now enlarged per listing, as a
		// separate copy, whenever a listing is published or revised - WPLE_SmallPictureHelper.
		$msg .= '<p>';
		if ( WPLE_SmallPictureHelper::isEnabled() ) {
			$msg .= sprintf( __( 'You do not need to change these files: when one of these listings is published, revised or relisted, WP-Lister sends eBay an enlarged copy of each picture below %d px. Your original files stay as they are. Replacing them with real photos of 1000 px or more still gives the sharpest result.', 'wp-lister-for-ebay' ), $smallest_side );
		} else {
			$msg .= sprintf( __( 'eBay rejects pictures below %d px. Replace them with larger photos, or enable "Enlarge small pictures" in WP-Lister > Settings > Advanced to send eBay an enlarged copy automatically.', 'wp-lister-for-ebay' ), $smallest_side );
		}
		$msg .= '</p>';

		$this->showMessage( $msg, 1 );


	} // checkProductImages()

    public function clearEpsCache() {
        global $wpdb;

        $wpdb->query( "UPDATE {$wpdb->prefix}ebay_auctions SET eps = NULL" );

	    wple_show_message( 'EPS Cache has been cleared.' );
    }

	public function sendCurlRequestForDebugging( $url, $usePost = false ) {


		// Setup cURL Session
		$cURLhandle = curl_init() ;
		curl_setopt($cURLhandle, CURLOPT_URL, $url ) ;
		// curl_setopt($cURLhandle, CURLOPT_FOLLOWLOCATION, TRUE) ;
		curl_setopt($cURLhandle, CURLOPT_MAXREDIRS, 5 ) ;
		// curl_setopt($cURLhandle, CURLOPT_USERAGENT, $c_cURLopt_UserAgent) ;
		curl_setopt($cURLhandle, CURLOPT_NOBODY, FALSE) ;
		curl_setopt($cURLhandle, CURLOPT_POST, $usePost) ;
		// same certificate check (and filter) as the real eBay requests, see EbatNs_Client::setTlsOptions()
		$verify = (bool) apply_filters( 'wple_ebay_api_sslverify', true, $url );
		curl_setopt($cURLhandle, CURLOPT_SSL_VERIFYPEER, $verify) ;
		curl_setopt($cURLhandle, CURLOPT_SSL_VERIFYHOST, $verify ? 2 : 0) ;
		if ( $verify && is_readable( ABSPATH . WPINC . '/certificates/ca-bundle.crt' ) ) {
			curl_setopt($cURLhandle, CURLOPT_CAINFO, ABSPATH . WPINC . '/certificates/ca-bundle.crt' ) ;
		}
		// curl_setopt($cURLhandle, CURLOPT_MAXCONNECTS, 10) ;
		curl_setopt($cURLhandle, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1) ;
		// curl_setopt($cURLhandle, CURLOPT_CLOSEPOLICY, CURLCLOSEPOLICY_LEAST_RECENTLY_USED) ;
		curl_setopt($cURLhandle, CURLOPT_TIMEOUT, 10 ) ;
		curl_setopt($cURLhandle, CURLOPT_CONNECTTIMEOUT, 5 ) ;
		// curl_setopt($cURLhandle, CURLOPT_FAILONERROR, TRUE); // there w
		// curl_setopt($cURLhandle, CURLOPT_HTTPHEADER, $In_Headers) ;
		if ($usePost) {
			curl_setopt($cURLhandle, CURLOPT_POSTFIELDS, $In_POST) ;
		}
		curl_setopt($cURLhandle, CURLOPT_HEADER, FALSE) ;
		curl_setopt($cURLhandle, CURLOPT_VERBOSE, FALSE) ;
		curl_setopt($cURLhandle, CURLOPT_RETURNTRANSFER, TRUE) ;

		// only enable CURLOPT_FOLLOWLOCATION if safe_mode and open_base_dir are not in use
        if ( ini_get('open_basedir') == '' && ! ini_get('safe_mode') )
			curl_setopt($cURLhandle, CURLOPT_FOLLOWLOCATION, TRUE);

		// force SSLv3 - prevent SSL23_GET_SERVER_HELLO:unknown protocol error (?)
		// curl_setopt($cURLhandle, CURLOPT_SSLVERSION, 3);

		// Make cURL Call - For Debugging Purposes Only!
		$cURLresponse_data        = curl_exec($cURLhandle) ;
		$cURLresponse_errorNumber = curl_errno($cURLhandle) ;

		// in case XML response has leading junk characters, or no XML declaration...
		// $cURLresponse_data = stristr($cURLresponse_data,"<?xml") ;



		// Acquire More Info About Last cURL Call
		$cURLresponse_errorString    = curl_error($cURLhandle) ;
		$cURLresponse_info           = curl_getinfo($cURLhandle) ;
		$cURLresponse_info_HTTPcode  = (string) ((isset($cURLresponse_info["http_code"])) ? ($cURLresponse_info["http_code"]) : ("")) ;
		$cURLresponse_info_TotalTime = (string) ((isset($cURLresponse_info["total_time"])) ? ($cURLresponse_info["total_time"]) : ("")) ;
		$cURLresponse_info_DLsize    = (string) ((isset($cURLresponse_info["size_download"])) ? ($cURLresponse_info["size_download"]) : ("")) ;

		// Close cURL Session
		curl_close($cURLhandle) ;


		$result = array();
		$result['body']     	= $cURLresponse_data ;
		$result['error_number'] = $cURLresponse_errorNumber ;
		$result['error_string'] = $cURLresponse_errorString ;
		$result['httpcode']     = $cURLresponse_info_HTTPcode ;
		$result['total_time']   = $cURLresponse_info_TotalTime ;
		$result['dlsize']       = $cURLresponse_info_DLsize ;
		$result['post']         = $usePost ;

        if ( $this->debug )	$this->showMessage( '<b>CURL returned:</b><pre>' . htmlspecialchars($cURLresponse_data).'</pre>' );
        if ( $this->debug )	$this->showMessage( '<b>CURL request details:</b><pre>' . htmlspecialchars(print_r($cURLresponse_data,1)).'</pre>' );
		// echo "<pre>";print_r($result);echo"</pre>";#die();

		return $result;

	}

	public function sendWpRequest( $url, $usePost = false ) {
	}


	public function checkPaypalConnection() {

		$url = 'https://www.paypal.com/cgi-bin/webscr';
		$response = wp_remote_get( $url );

		if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) >= 200 && wp_remote_retrieve_response_code( $response ) < 300 ) {
    		$this->showMessage('Connection to paypal.com established' );
    		$success = true;
    	} elseif ( is_wp_error( $response ) ) {
    		$this->showMessage( 'wp_remote_post() failed. WP-Lister won\'t work with your server. Contact your hosting provider. Error:', 'woocommerce' ) . ' ' . $response->get_error_message();
    		$success = false;
    	} else {
        	$this->showMessage( 'wp_remote_post() failed. WP-Lister may not work with your server.' );
            $this->showMessage( 'HTTP status code: ' . wp_remote_retrieve_response_code( $response ) );
    		$success = false;
    	}

    	return $success;
	}


	public function addLogMessage( $msg, $success = true, $details = false ) {

		if ( $success ) {
			$this->resultsHtml .= $this->icon_success;
		} else {
			$this->resultsHtml .= $this->icon_error;
		}

		if ( $details ) {
			$details = '<div class="details">'.$details.'</div>';
		}

		$this->resultsHtml .= $msg.'<br>'.$details;

	}


	public function checkUrl( $url, $display_url, $expected_http_code = 200, $match_content = false, $use_curl = false ) {

		// set user agent - paypal.com return 403 for default WP user agent
		$args = array(
		    'timeout'     => 5,
		    'redirection' => 5,
		    // 'user-agent'  => 'WordPress/' . $wp_version . '; ' . get_bloginfo( 'url' ),
		    'user-agent'  => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_10_4) AppleWebKit/600.7.12 (KHTML, like Gecko) Version/8.0.7 Safari/600.7.12',
		    'sslverify'   => true,
		);

		// wp_remote_get()
		$response = wp_remote_get( $url, $args );
        $body = wp_remote_retrieve_body( $response );

		if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) == $expected_http_code ) {
    		$this->addLogMessage( 'Connection to '.$display_url.' established' );
    		$success = true;
    	} elseif ( is_wp_error( $response ) ) {
    		$details  = 'wp_remote_get() failed to connect to ' . $url . '<br>';
    		$details .= 'Error:' . ' ' . wple_esc_data( $response->get_error_message() ) . '<br>';
    		// $details .= 'Please contact your hosting provider.<br>';
    		$this->addLogMessage( 'Connection to '.$display_url.' failed', false, $details );
    		$success = false;
    	} else {
    		$details  = 'wp_remote_get() returned an unexpected HTTP status code: ' . wp_remote_retrieve_response_code( $response );
    		$details .= '<br>url: ' . $url;
    		$this->addLogMessage( 'Connection to '.$display_url.' failed', false, $details );
    		$success = false;
    	}

        // show raw result (if debug enabled)
		if ( $this->debug )	$this->showMessage( '<b>returned content:</b><pre>' . htmlspecialchars($body).'</pre>' );

    	// should we check the response as well?
    	if ( ! $success || ! $match_content ) return $success;

    	if ( ! strpos( $body, $match_content ) ) {
    		$details  = 'Failed to match the servers response.';
    		$this->addLogMessage( 'Connection to '.$display_url.' failed', false, $details );
    		$success = false;
    	}

    	return $success;

	}


	public function runEbayChecks() {

        // first check with cURL - proxy
		$url = 'https://api.wplister.com/';
        $response = $this->sendCurlRequestForDebugging( $url );
		if ( $response['httpcode'] == 200 ) {
			$this->results->successEbayProxy_curl = true;
			$this->addLogMessage( 'Connection to api.wplister.com established via cURL' );
		} else {
			$this->results->successEbayProxy_curl = false;
            $this->addLogMessage( 'Failed to contact api.wplister.com via cURL.', false, 'Error: '. $response['error_string'] );
		}

        // first check with cURL
		$url = 'https://api.ebay.com/wsapi';
        $response = $this->sendCurlRequestForDebugging( $url );
		if ( $response['httpcode'] == 200 ) {
			$this->results->successEbay_curl = true;
			$this->addLogMessage( 'Connection to api.ebay.com established via cURL' );
		} else {
			$this->results->successEbay_curl = false;
            $this->addLogMessage( 'Failed to contact api.ebay.com via cURL.', false, 'Error: '. $response['error_string'] );
		}

		// NOTE: there used to be a GeteBayOfficialTime probe here whose result was stored in
		// successEbay_1. The call was deprecated and removed in 7f70ce65c, but nothing replaced
		// the flag - and views/tools_debug.php went on using it to pick the summary sentence.
		// If you reintroduce a probe here, do not resurrect successEbay_1: the summary now reads
		// successEbay_curl / successEbay_2, which are the flags this method actually writes.

		// alternative url #1
		$url = 'https://api.ebay.com/wsapi';
		$this->results->successEbay_2 = $this->checkUrl( $url, 'eBay API (base)', 200 );
		// if ( $this->results->successEbay_2 ) return false;

		// alternative url #2
		//$url = 'https://api.ebay.com/';
		//$this->results->successEbay_3 = $this->checkUrl( $url, 'eBay API (root)', 202 );

		// The eBay storefront (www.ebay.com) used to be probed here for HTTP 200 and its result
		// stored in successEbay_4. Removed: eBay serves 403 to datacenter IP ranges as a matter of
		// policy, so this reported a red failure on practically every hosting environment, while
		// WP-Lister never talks to www.ebay.com at all - only to api.ebay.com. The flag had no
		// reader anywhere in the codebase; its only effect was to worry people.

		return false;
	}


	public function checkEbayConnection() {

		if ( isset($_GET['debug']) ) $this->debug = true;
		$this->icon_success = '<img src="'.WPLE_PLUGIN_URL.'img/icon-success.png" class="inline_status" />';
		$this->icon_error   = '<img src="'.WPLE_PLUGIN_URL.'img/icon-error.png"   class="inline_status" />';
		$this->results  	= new stdClass();

		// $this->checkPaypalConnection();
		$this->runEbayChecks();


		// try PayPal
		// $url = 'https://www.paypal.com/cgi-bin/webscr';
		$url = 'https://www.paypal.com/';
		$this->results->successPaypal = $this->checkUrl( $url, 'PayPal' );

		// try wordpress.org
		$url = 'https://www.wordpress.org/';
		$this->results->successWordPress = $this->checkUrl( $url, 'WordPress.org' );

		// try PayPal
		// if ( ! $this->results->successWordPress ) {
		// 	$url = 'https://www.paypal.com/cgi-bin/webscr';
		// 	$this->results->successPaypal = $this->checkUrl( $url, 'PayPal' );
		// }

		// try update.wplab.com
		$url = 'https://update.wplister.com/api/';
		$this->results->successWplabApi = $this->checkUrl( $url, 'WP Lab update server' );

		// try wplister.com
		if ( ! $this->results->successWplabApi ) {
			$url = 'https://www.wplister.com/';
			$this->results->successWplabWeb = $this->checkUrl( $url, 'WP Lab web server' );
		}

        // now the same with cURL
        // $response = $this->sendCurlRequestForDebugging( $url );

		// if ( $response['httpcode'] == 200 ) {
		// 	$this->showMessage( 'Connection to api.ebay.com established (curl)' );
		// }

		// $body = $response['body'];
		// if ( preg_match("/<ns1:ErrorCode>(.*)<\/ns1:ErrorCode>/", $body, $matches) ) {
            // $this->showMessage( $this->icon_success.'Connection to api.ebay.com established (curl)' );
		// } else {
            // $this->showMessage( 'Error while contacting api.ebay.com via cURL: ' . $response['error_string'], 1 );
		// }

		// call GetApiAccessRules
		$this->initEC();
		$result = $this->EC->GetApiAccessRules();
		$this->EC->closeEbay();

	} // checkEbayConnection()

} // class ToolsPage
