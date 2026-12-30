<?php
/**
 * globally available functions
 */


/**
 * get instance of WP-Lister object
 * @return WPL_WPLister
 */
function WPLE() {
    return WPL_WPLister::get_instance();
}

/**
 * @return \WPLab\Ebay\Models\EbayManufacturer[]
 */
function wple_get_manufacturers() {
	global $wpdb;

	$manufacturers = [];
	$rows = $wpdb->get_results("SELECT id FROM {$wpdb->prefix}ebay_manufacturers ORDER BY company ASC");

	if ( $rows ) {
		foreach ( $rows as $row ) {
			$manufacturers[] = new \WPLab\Ebay\Models\EbayManufacturer( $row->id );
		}
	}

	return $manufacturers;
}

/**
 * @return \WPLab\Ebay\Models\EbayResponsiblePerson[]
 */
function wple_get_responsible_persons() {
    global $wpdb;

    $persons = [];
    $rows = $wpdb->get_results("SELECT id FROM {$wpdb->prefix}ebay_responsible_persons ORDER BY company ASC");

    if ( $rows ) {
        foreach ( $rows as $row ) {
	        $persons[] = new \WPLab\Ebay\Models\EbayResponsiblePerson( $row->id );
        }
    }

    return $persons;
}

/**
 * @return \WPLab\Ebay\Models\EbayDocument[]
 */
function wple_get_documents( $account = null ) {
	global $wpdb;

    $where = "WHERE 1=1";

    if ( $account ) {
        $where .= " AND account_id = '". intval( $account ) ."' ";
    }

	$docs = [];
	$rows = $wpdb->get_results("SELECT id FROM {$wpdb->prefix}ebay_documents $where ORDER BY date_added DESC");

	if ( $rows ) {
		foreach ( $rows as $row ) {
			$docs[] = new \WPLab\Ebay\Models\EbayDocument( $row->id );
		}
	}

	return $docs;
}

function wple_get_license_email() {
	$api_email = get_option( 'wple_last_active_license_email', false );

	if ( !$api_email ) {
		$api_email = get_option( 'wple_activation_email', '' );
	}

	return $api_email;
}

function wple_get_license_key() {
	$api_key   = get_option( 'wple_last_active_license_key', false );

	if ( !$api_key ) {
		$api_key = get_option( 'wple_api_key' );
	}

	return $api_key;
}

/**
 * Escape plain data (titles, names, SKUs, buyer data, API answers) for output in HTML text or in a
 * quoted attribute. Entities which are already in the value are kept, so nothing is escaped twice.
 * For output only - never use it on values which are saved or sent to eBay.
 *
 * @param mixed $var
 * @return string
 */
function wple_esc_data( $var ) {
	if ( is_array( $var ) || is_object( $var ) ) $var = print_r( $var, true );
	return htmlspecialchars( (string) $var, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
}

/**
 * Listing HTML (description, template) for a page in the admin area: in a sandboxed frame, as on eBay,
 * where the HTML has no access to the page around it.
 *
 * @param string $html
 * @param string $style CSS for the frame
 * @return string
 */
function wple_preview_frame( $html, $style ) {
	return '<iframe class="wple-preview-frame" sandbox="allow-popups allow-popups-to-escape-sandbox" style="display:block; width:100%; border:0; ' . esc_attr( $style ) . '"'
		. ' title="' . esc_attr__( 'Preview', 'wp-lister-for-ebay' ) . '"'
		. ' srcdoc="' . htmlspecialchars( '<base target="_blank">' . $html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '"></iframe>';
}

/**
 * Text from a request, ready to be written to the log: control characters removed, length limited.
 *
 * @param mixed $var
 * @param int   $max maximum length in bytes
 * @return string
 */
function wple_log_excerpt( $var, $max = 10000 ) {
	$text = is_scalar( $var ) || $var === null ? (string) $var : print_r( $var, true );
	$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
	if ( strlen( $text ) <= $max ) return $text;
	return preg_replace( '/[\xC0-\xFF][\x80-\xBF]*$/', '', substr( $text, 0, $max ) ) . ' [... ' . ( strlen( $text ) - $max ) . ' more bytes not logged]';
}

/**
 * Escape HTML for a data-tip attribute. tipTip decodes the attribute and inserts it as HTML,
 * so esc_attr() alone is not enough - only plain text formatting is kept.
 * Escape data with wple_esc_data() before it is added to the tooltip text.
 *
 * @param string $html
 * @return string
 */
function wple_esc_tip( $html ) {
	$allowed = array_fill_keys( array( 'br', 'hr', 'b', 'strong', 'i', 'em', 'small', 'code', 'p', 'span', 'ul', 'ol', 'li' ), array() );
	return htmlspecialchars( wp_kses( (string) $html, $allowed ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

// custom tooltips
function wplister_tooltip( $desc ) {
	if ( defined('WPLISTER_RESELLER_VERSION') ) {
	    $desc = apply_filters_deprecated( 'wplister_tooltip_text', array($desc), '2.8.4', 'wple_tooltip_text' );
	    $desc = apply_filters( 'wple_tooltip_text', $desc );
    }
	if ( defined('WPLISTER_RESELLER_VERSION') && apply_filters_deprecated( 'wplister_reseller_disable_tooltips', array(false), '2.8.4', 'wple_reseller_disable_tooltips' ) ) return;
	if ( defined('WPLISTER_RESELLER_VERSION') && apply_filters( 'wple_reseller_disable_tooltips', false ) ) return;
    echo '<img class="help_tip" data-tip="' . esc_attr( $desc ) . '" src="' . WPLE_PLUGIN_URL . 'img/help.png" height="16" width="16" />';
}

/**
 * @deprecated
 * @param int $post_id
 * @return string|null
 */
function wplister_get_ebay_id_from_post_id( $post_id ) {
	_deprecated_function( 'wplister_get_ebay_id_from_post_id', '3.5.5', 'wple_get_ebay_id_from_post_id' );
	return wple_get_ebay_id_from_post_id( $post_id );
}

/**
 * Fetch eBay ItemID for a specific product_id / variation_id
 * Note: this function does not return archived listings
 * @param int $post_id
 * @return string|null
 */
function wple_get_ebay_id_from_post_id( $post_id ) {
	return WPLE_ListingQueryHelper::getEbayIDFromPostID( $post_id );
}

// fetch fetch eBay items by column
// example: wple_get_listings_where( 'status', 'changed', 'auction_title', SORT_ASC|SORT_DESC );
function wple_get_listings_where( $column, $value, $sort_by = null, $sort_direction = null ) {
	return WPLE_ListingQueryHelper::getWhere( $column, $value, $sort_by, $sort_direction );
}


/**
 * Show admin message
 * @param $message
 * @param string $type info, warn or error
 * @param array $params accepts persistent and dismissible keys
 *
 * $params keys:
 * bool params[persistent]  Set to TRUE to store message as a transient to be shown on the next page load
 * bool params[dismissible] Set to TRUE to make the notification dismissible
 */
function wple_show_message( $message, $type = 'info', $params = [] ) {
    if ( is_bool( $params ) ) {
        $persistent = $params;
        $params['persistent'] = $persistent;
    }

    $params = wp_parse_args( $params, array(
        'persistent'    => false,
        'dismissible'   => false,
    ));

	WPLE()->messages->add_message( $message, $type, $params );
}

// Return TRUE if the current request is done via AJAX
function wple_request_is_ajax() {
    return ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'WOOCOMMERCE_CHECKOUT' ) && WOOCOMMERCE_CHECKOUT ) || ( isset($_POST['action']) && ( $_POST['action'] == 'editpost' ) ) ;
}

// Return TRUE if the current request is done via the REST API
function wple_request_is_rest() {
    return ( (defined( 'WC_API_REQUEST' ) && WC_API_REQUEST) || (defined( 'REST_REQUEST' ) && REST_REQUEST) );
}

// Shorthand way to access a product's property
function wple_get_product_meta( $product_id, $key ) {
    //return WPL_WooProductDataStore::getProperty( $product_id, $key );
    if ( is_object( $product_id ) ) {
        $product_id = is_callable( array( $product_id, 'get_id' ) ) ? $product_id->get_id() : $product_id->id;
    }

    $product = ProductWrapper::getProduct( $product_id );

    // Check for a valid product object
    if ( ! $product || ! $product->exists() ) {
        return false;
    }

    if ( $key == 'product_type' && is_callable( array( $product, 'get_type' ) ) ) {
        return call_user_func( array( $product, 'get_type' ) );
    }

    // custom WPLE postmeta
    if ( substr( $key, 0, 5 ) == 'ebay_' ) {
        return get_post_meta( $product_id, '_'. $key, true );
    }

    if ( is_callable( array( $product, 'get_'. $key ) ) ) {
        return call_user_func( array( $product, 'get_'. $key ) );
    } else {
        return $product->$key;
    }
}


function wple_get_order_meta( $order_id, $key ) {
    $order = $order_id;
    if ( ! is_object( $order ) ) {
        $order = wc_get_order( $order_id );
    }

    if ( !$order ) return false;

    if ( is_callable( array( $order, 'get_'. $key ) ) ) {
        return call_user_func( array( $order, 'get_'. $key ) );
    } elseif (property_exists( $order, $key )) {
        return $order->$key;
    } else {
        return false;
    }
}

/**
 * Our own version of wc_clean to prevent errors in case WC gets deactivated
 * @param  array|string $var
 * @return array|string
 */
function wple_clean( $var ) {
    if ( is_callable( 'wc_clean' ) ) {
        return wc_clean( $var );
    } else {
        if ( is_array( $var ) ) {
            return array_map( 'wple_clean', $var );
        } else {
            return is_scalar( $var ) ? sanitize_text_field( $var ) : $var;
        }
    }
}

/**
 * Sanitize an untrusted request payload - keys AND values - before it is
 * persisted to the log table.
 *
 * The external cron endpoint is registered for wp_ajax_nopriv_*, so the whole
 * of $_REQUEST is attacker controlled on any site, and the serialized result
 * is later rendered back into the admin Logs screen. wple_clean() alone is not
 * enough here: it sanitizes values but leaves array keys untouched, and PHP
 * keeps characters such as < > and / in query-string parameter names. A key
 * like "<ItemID><svg/onload=...></ItemID>" would therefore survive into the
 * stored string. sanitize_key() reduces keys to [a-z0-9_-], which removes the
 * markup entirely.
 *
 * @param  mixed $data
 * @return mixed
 */
function wple_clean_log_payload( $data ) {
    if ( is_array( $data ) ) {
        $clean = array();
        foreach ( $data as $key => $value ) {
            $clean[ sanitize_key( $key ) ] = wple_clean_log_payload( $value );
        }
        return $clean;
    }

    return is_scalar( $data ) ? sanitize_text_field( (string) $data ) : '';
}


/**
 * CVE-2026-11973: Whitelist-validate a requested ORDER BY column name.
 *
 * esc_sql() only escapes string-literal contexts (e.g. values inside quotes).
 * It does NOT neutralise commas, parentheses or subqueries, so it must never
 * be used to sanitize a SQL identifier such as an ORDER BY column name - doing
 * so allows authenticated SQL injection via the orderby/order query params.
 *
 * This validates the requested column against a fixed list of known-safe
 * column names for the query in question, and falls back to $default for
 * anything that isn't an exact, case-sensitive match.
 *
 * @param  mixed  $requested Raw value, usually from $_REQUEST['orderby'].
 * @param  array  $allowed   Whitelist of valid column names for this query.
 * @param  string $default   Column to use if $requested is missing/invalid.
 * @return string            A safe column name (always a member of $allowed).
 */
function wple_sanitize_orderby( $requested, array $allowed, $default ) {
    $requested = is_scalar( $requested ) ? (string) $requested : '';

    if ( $requested !== '' && in_array( $requested, $allowed, true ) ) {
        return $requested;
    }

    return $default;
}


/**
 * CVE-2026-11973: Sanitize a requested ORDER direction to strictly ASC/DESC.
 *
 * @param  mixed  $requested Raw value, usually from $_REQUEST['order'].
 * @param  string $default   'ASC' or 'DESC' to use if $requested is invalid.
 * @return string            Either 'ASC' or 'DESC' - never anything else.
 */
function wple_sanitize_order( $requested, $default = 'ASC' ) {
    $default   = ( strtoupper( (string) $default ) === 'DESC' ) ? 'DESC' : 'ASC';
    $requested = is_scalar( $requested ) ? strtoupper( (string) $requested ) : '';

    return ( $requested === 'ASC' || $requested === 'DESC' ) ? $requested : $default;
}


//
// Template API functions
//

function wplister_register_custom_fields( $type, $id, $default, $label, $config = array() ) {
    global $wpl_tpl_fields;
    if ( ! $wpl_tpl_fields ) $wpl_tpl_fields = array();

    if ( ! $type || ! $id ) return;

    // create field
    $field = new stdClass();
    $field->id      = $id;
    $field->type    = $type;
    $field->label   = $label;
    $field->default = $default;
    $field->value   = $default;
    $field->slug    = isset($config['slug']) ? $config['slug'] : $id;
    $field->options = isset($config['options']) ? $config['options'] : array();

    // add to template fields
    $wpl_tpl_fields[$id] = $field;

}

//
// Scheduler functions
//

/**
 * Schedule a ReviseItem call so it runs in the background
 * @param int $id
 * @param int $account_id
 */
function wple_schedule_revise_items( $id, $account_id ) {
    WPLE()->logger->info( 'wple_schedule_revise_items for #'. $id );
    as_schedule_single_action( null, 'wple_do_background_revise_items', array( $id, $account_id ), 'WPLE' );
}

/**
 * Schedule a ReviseInventoryStatus call so it runs in the background
 * @param int $id
 * @param int $account_id
 * @param int $order_id
 */
function wple_schedule_revise_inventory( $id, $account_id = null, $order_id = null ) {
    WPLE()->logger->info( 'wple_schedule_revise_inventory for #'. $id );

    // Use async background action instead of single_action
    //as_schedule_single_action( null, 'wple_do_background_revise_items', array( $id, $account_id, true, $order_id ), 'wple' );
    wple_enqueue_async_action( 'wple_do_background_revise_items', array( $id, $account_id, true, $order_id, true ), 'wple' );
}

/**
 * Customize the parameters in Action-Scheduler to get larger queues processed quicker
 */
function wple_action_scheduler_settings() {
    if ( !function_exists( 'as_get_scheduled_actions' ) ) {
        return;
    }

    if ( ListingsModel::countQueuedChangedListings() > 50 ) {
        // Set time limit to the max_execution_time. Fallback to 60 seconds if unable to get the max_execution_time value
        /*add_filter( 'action_scheduler_queue_runner_time_limit', function() {
            $max_time_limit = @ini_get('max_execution_time');
            $max_time_limit = ( $max_time_limit ) ? $max_time_limit : 60;
            return $max_time_limit;
        }, 100 );*/

        // Increase the batch size
        add_filter( 'action_scheduler_queue_runner_batch_size', function() {
            return 50;
        }, 100 );

        /*add_filter( 'action_scheduler_queue_runner_concurrent_batches', function() {
            return 5;
        });*/
    }

}

/**
 * Revises a listing. This is usually ran in the background through ActionScheduler.
 * @param int       $id The WP-Lister listing ID to revise
 * @param int|null  $account_id The account ID of the listing to revise
 * @param bool      $reviseInventoryOnly Pass TRUE to only run a ReviseInventoryStatus call instead of the default ReviseItem
 * @param int|null  $order_id If provided, an order note will be added to the order with the status of the revision
 * @param bool      $force Set to TRUE to push revision regardless of the Background Revisions setting
 */
function wple_do_background_revise_items( $id, $account_id = null, $reviseInventoryOnly = false, $order_id = null, $force = false ) {
    WPLE()->logger->info( 'wple_do_background_revise_items for #'. $id );
    WPLE()->logger->info( 'id: '. $id .' / account: '. $account_id .' / order: '. $order_id );
    WPLE()->logger->info( 'reviseInventoryOnly: '. ($reviseInventoryOnly) ? 'true' : 'false' );

    if ( !$force && ! get_option( 'wplister_background_revisions', 0 ) ) {
        WPLE()->logger->info( 'Skipping bg revisions because it is disabled in the settings' );
        return;
    }

    if ( WPLE()->isStagingSite() ) {
        WPLE()->logger->info("WP-CRON: staging site detected! terminating execution...");
        return;
    }

    $listing = ListingsModel::getItem( $id );

    if ( !$account_id ) {
        $account_id = $listing['account_id'];
    }

    WPLE()->initEC( $account_id );
    $ec = WPLE()->EC;
    $sm = new ListingsModel();

    if ( $reviseInventoryOnly ) {
        //$results = $sm->reviseInventoryStatus( $id, WPLE()->EC->sesssion );
        $ec->reviseInventoryForListing( $id, true );
        $ec->closeEbay();
        $results = $ec->lastResults;
    } else {
        $results = $ec->reviseItems( $id );
    }

    $ec->closeEbay();

    WPLE()->logger->info( 'wple_do_background_revise_items #'. $id .' complete' );
    WPLE()->logger->info( print_r( $results, 1 ) );

    if ( $order_id ) {
        $order = wc_get_order( $order_id );

        if ( $ec->isSuccess ) {
            $order->add_order_note( sprintf(__( 'eBay inventory was updated successfully for <em>%s</em>.', 'wp-lister-for-ebay' ), wple_esc_data( $listing['auction_title'] ) ) );
        } else {
            // isSuccess is false when WPLE fails to revise a listing because it had already been ended so check for the ended status first
            $listing = ListingsModel::getItem( $id );

            if ( $listing['status'] == 'ended' || $listing['status'] == 'sold' ) {
                // No need to revise because the listing has already been ended
                $order->add_order_note( sprintf(__( 'eBay listing has been marked as ended for <em>%s</em>.', 'wp-lister-for-ebay' ), wple_esc_data( $listing['auction_title'] ) ) );
            } else {
                WPLE()->logger->error('EC::lastResults:' . print_r($ec->lastResults,1) );
                // set a max of 10 revision retries per order
                $revision_retries = $order->get_meta( '_wple_stock_revision_retries', true );

                if ( ! $revision_retries ) $revision_retries = 0;

                if ( $revision_retries <= 10 ) {
                    $order->add_order_note( sprintf( __( 'There was a problem revising the inventory on eBay for <em>%s</em>! Revision will be retried in 5 minutes. Please check the database log and contact support.', 'wp-lister-for-ebay' ), wple_esc_data( $listing['auction_title'] ) ) );

                    // Schedule a retry of the inventory sync in 5 minutes
                    as_schedule_single_action( time() + 300, 'wple_do_background_revise_items', array( $id, $account_id, true, $order_id, true ), 'WPLE' );

                    $revision_retries++;
                    $order->update_meta_data( '_wple_stock_revision_retries', $revision_retries );
                    $order->save_meta_data();
                } elseif ( WPLE_ConnectionRetry::handOver( $id ) ) {
                    $order->add_order_note( sprintf( __( 'eBay could not be reached to update the inventory for <em>%s</em>. WP-Lister keeps trying in the background, less often.', 'wp-lister-for-ebay' ), wple_esc_data( $listing['auction_title'] ) ) );
                } else {
                    $order->add_order_note( sprintf( __( 'There was a problem revising the inventory on eBay for <em>%s</em> and the revision retry limit has been reached. Please check the database log and contact support.', 'wp-lister-for-ebay' ), wple_esc_data( $listing['auction_title'] ) ) );
                }
            }
        }
    }
} // wple_do_background_revise_items()

// Schedule an as-soon-as-possible task to revise $listing_id
function wple_async_revise_listing( $listing_id ) {
    WPLE()->logger->info("Async revise listing #{$listing_id}");

    if ( WPLE()->isStagingSite() ) {
        WPLE()->logger->info( 'Staging site pattern match! Skipping.' );
        return;
    }

    if ( ! get_option( 'wplister_background_revisions', 0 ) ) {
        WPLE()->logger->info('Background revisions disabled. Skipping.');
        return;
    }

    // #74553: product set to "No automatic updates"
    if ( wple_listing_excluded_from_auto_updates( $listing_id ) ) {
        return;
    }

    if ( as_next_scheduled_action( 'wple_revise_item', array( $listing_id ), 'WPLE' ) ) {
        WPLE()->logger->info('Revise schedule found for listing. Skipping.');
        return;
    }

    wple_enqueue_async_action( 'wple_revise_item', array( $listing_id ), 'WPLE' );
    WPLE()->logger->info('Revision scheduled');
}

/**
 * Wrapper function for as_enqueue_async_action since it is not available in some old WC installations. If the async
 * function is not available, as_schedule_single_action() is called instead and passing in the current time so it is triggered
 * on the next cron run.
 *
 * @param string $hook The hook to trigger.
 * @param array  $args Arguments to pass when the hook triggers.
 * @param string $group The group to assign this job to.
 * @return int The action ID.
 */
function wple_enqueue_async_action( $hook, $args = array(), $group = '' ) {
    if ( function_exists( 'as_enqueue_async_action' ) ) {
        return as_enqueue_async_action( $hook, $args, $group );
    } else {
        return as_schedule_single_action( time(), $hook, $args, $group );
    }
}

/**
 * Get all registered custom attributes.
 *
 * @return stdClass[]
 */
function wple_get_custom_attributes() {
    $wpl_custom_attributes = array();
    $custom_attributes = apply_filters_deprecated( 'wplister_custom_attributes', array(array()), '2.8.4', 'wple_custom_attributes' );
    $custom_attributes = apply_filters( 'wple_custom_attributes', $custom_attributes );
    if ( is_array( $custom_attributes ) )
        foreach ( $custom_attributes as $attrib ) {
            $new_attribute = new stdClass();
            $new_attribute->name  = $attrib['id'];
            $new_attribute->label = $attrib['label'];
            $wpl_custom_attributes[] = $new_attribute;
        }

    return $wpl_custom_attributes;
}

function wple_get_compatibility_list( $id ) {
    if ( apply_filters( 'wple_item_compatibility_default_storage', true ) ) {
        return get_post_meta( $id, '_ebay_item_compatibility_list', true );
    } else {
        return apply_filters( 'wple_get_item_compatibility_list', '', $id );
    }

}

function wple_get_compatibility_names( $id ) {
    if ( apply_filters( 'wple_item_compatibility_default_storage', true ) ) {
        return get_post_meta( $id, '_ebay_item_compatibility_names', true );
    } else {
        return apply_filters( 'wple_get_item_compatibility_names', '', $id );
    }
}

function wple_set_compatibility_list( $id, $list ) {
    if ( apply_filters( 'wple_item_compatibility_default_storage', true ) ) {
        update_post_meta( $id, '_ebay_item_compatibility_list', $list );
    } else {
        do_action( 'wple_set_compatibility_list', $id, $list );
    }
}

function wple_set_compatibility_names( $id, $names ) {
    if ( apply_filters( 'wple_item_compatibility_default_storage', true ) ) {
        update_post_meta( $id, '_ebay_item_compatibility_names', $names );
    } else {
        do_action( 'wple_set_compatibility_names', $id, $names );
    }

}

function wple_add_name_prefix_index( $name, $new_index = null ) {
	$parts = explode( '_', $name );

	if ( !empty( $parts ) ) {
		$end = count( $parts ) - 1;
		$index = $parts[ $end ];

		if ( is_numeric( $index ) ) {
			$index++;
			$parts[ $end ] = $index;

			if ( !is_null( $new_index ) ) {
				$parts[ $end ] = $new_index;
			}

			$name = implode( '_', $parts );
		}
	}

	return $name;
}


// encode special characters and spaces for PictureURL
function wple_encode_url( $url ) {
	// Parse the URL to separate the components
	$parsed = parse_url( $url );
	
	if ( $parsed === false || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
		// Fallback to original behavior for malformed URLs
		$url = rawurlencode( $url );
		$url = str_replace('%2F', '/', $url );
		$url = str_replace('%3A', ':', $url );
		return wple_normalize_url( $url, true );
	}
	
	// Rebuild the URL with proper encoding
	$encoded_url = $parsed['scheme'] . '://' . $parsed['host'];
	
	// Add port if present
	if ( isset( $parsed['port'] ) ) {
		$encoded_url .= ':' . $parsed['port'];
	}
	
	// Encode the path while preserving slashes
	if ( isset( $parsed['path'] ) ) {
		// Split path into segments and encode each segment individually
		$path_segments = explode( '/', $parsed['path'] );
		$encoded_segments = array();
		
		foreach ( $path_segments as $segment ) {
			// Check if segment is already encoded by attempting to decode it
			$decoded = rawurldecode( $segment );
			if ( $decoded !== $segment && rawurlencode( $decoded ) === $segment ) {
				// Segment is already properly encoded, keep as-is
				$encoded_segments[] = $segment;
			} else {
				// Segment needs encoding
				$encoded_segments[] = rawurlencode( $segment );
			}
		}
		
		$encoded_url .= implode( '/', $encoded_segments );
	}
	
	// Preserve the query string as-is (don't double-encode)
	if ( isset( $parsed['query'] ) ) {
		$encoded_url .= '?' . $parsed['query'];
	}
	
	// Preserve the fragment as-is
	if ( isset( $parsed['fragment'] ) ) {
		$encoded_url .= '#' . $parsed['fragment'];
	}
	
	return wple_normalize_url( $encoded_url, true );
}

/**
 * Fix content URLs and convert to HTTPS if necessary
 *
 * @param string    $url
 * @param bool      $allow_https
 *
 * @return string
 */
function wple_normalize_url( $url, $allow_https = false ) {
	// fix relative urls
	if ( '/wp-content/' == substr( $url, 0, 12 ) ) {
		$url = str_replace( '/wp-content', content_url(), $url );
	}
	if ( '//wp-content/' == substr( $url, 0, 13 ) ) {
		$url = str_replace( '//wp-content', content_url(), $url );
	}

	// handle SSL conversion for listing template
	$ssl_mode = get_option( 'wplister_template_ssl_mode', '' );
	if ( $ssl_mode && $allow_https ) {
		// force HTTPS for all image urls
		$url = str_replace( 'http://', 'https://', $url );

		return $url;
	}

	// allow https in listing template
	if ( $allow_https ) {
		return $url;
	}

	// fix https urls
	$url = str_replace( 'https://', 'http://', $url );
	$url = str_replace( ':443', '', $url );

	return apply_filters( 'wple_normalize_url', $url, $allow_https );
}

function wple_display_lite_order_stats() {
	$om = new EbayOrdersModel();
	$summary = $om->getStatusSummary();

	if ( !$summary->total_items ) return;
	?>
	<div class="notice notice-warning">
		<h3><?php _e( sprintf('You have %d eBay orders that you can sync with WooCommerce!', $summary->total_items ), 'wp-lister-for-ebay' ); ?></h3>

		<p><?php _e( 'WP-Lister Pro for eBay can help you save countless hours with automatic order syncing and easier listing management!', 'wp-lister-for-ebay' ); ?></p>

		<p><a class="button primary" href="https://www.wplister.com/buy-wp-lister-pro-for-ebay-today/">Upgrade to WP-Lister Pro</a></p>
	</div>
	<?php
}

function wple_maybe_display_pro_overlay() {
    if ( WPLE_IS_LITE_VERSION ):
    ?>
        <img class="wple-pro-tag" src="<?php echo WPLE_PLUGIN_URL; ?>img/pro.png" height="20" />
        <div class="wple-lite-overlay"></div>
    <?php
    endif;
}

function wple_render_pro_select_option( $value, $display, $selected = false ) {
    $disabled_text = '';
    if ( WPLE_IS_LITE_VERSION ) {
        $disabled_text = 'disabled';
        $display .= ' (PRO)';
    }
    $selected_text = $selected ? 'selected' : '';
    echo '<option value="'. wple_esc_data( $value ) .'" '. $selected_text .' '. $disabled_text .'>'. wple_esc_data( $display ) .'</option>';
}

function wple_json_validate($json, $depth = 512, $flags = 0) {
    if ( is_null( $json ) ) return false;
    if ( function_exists( 'json_validate' ) ) {
        return json_validate( $json, $depth, $flags );
    }

    // Decode the JSON string
	$decoded = json_decode($json);
	return $decoded && $json != $decoded;
}

function wple_is_json($str) {
	$json = json_decode($str);
	return $json && $str != $json;
}

/**
 * Describe a column's character set for use in an error message.
 *
 * When a value contains a character the target column cannot represent,
 * wpdb::strip_invalid_text() aborts the write and wpdb reports only
 * "The supplied value may be too long or contains invalid data." - which names
 * neither the length nor the character set, so the actual cause has to be
 * guessed. This returns the column's collation so the log line can carry it.
 *
 * Measured for #77699 (a latin2_general_ci cat_name after a server migration):
 * latin1 is the only character set that cannot produce that message at all -
 * wpdb exempts latin1 columns and pure-ASCII values from the check
 * (wp-includes/class-wpdb.php, strip_invalid_text()). So a latin1 or utf8mb4
 * column is reported but not blamed.
 *
 * @since 3.8.16
 *
 * @param string $table  Table name, including the prefix.
 * @param string $column Column name.
 * @return string One sentence, or '' if the column cannot be read.
 */
function wple_column_charset_hint( $table, $column ) {
	global $wpdb;
	static $cache = array();

	$key = $table . '.' . $column;
	if ( isset( $cache[ $key ] ) ) return $cache[ $key ];

	// Note: this query clears $wpdb->last_error - callers must capture the
	// error they want to log BEFORE calling this function.
	$table_safe = str_replace( '`', '', $table );
	$row = $wpdb->get_row( $wpdb->prepare( "SHOW FULL COLUMNS FROM `{$table_safe}` LIKE %s", $column ) );

	if ( ! $row || empty( $row->Collation ) ) return $cache[ $key ] = '';

	list( $charset ) = explode( '_', $row->Collation );
	$charset = strtolower( $charset );
	$where   = sprintf( '%s.%s is %s %s', $table, $column, $row->Type, $row->Collation );

	if ( 'utf8mb4' === $charset || 'latin1' === $charset ) {
		// Cannot be the cause of a strip_invalid_text() failure for a 1-3 byte
		// character; utf8mb4 cannot be the cause at all.
		$cache[ $key ] = $where . ' - the character set is not the cause here.';
	} else {
		$alter = sprintf(
			'ALTER TABLE `%s` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
			$table_safe
		);

		// Only point at the built-in tool when it will actually accept this
		// character set - it refuses anything outside its allow list.
		$tool = class_exists( 'WPLE_UpgradeHelper' )
			&& in_array( $charset, WPLE_UpgradeHelper::CONVERTIBLE_CHARSETS, true )
				? 'WP-Lister > Tools > Convert Tables to UTF8MB4, or '
				: '';

		$cache[ $key ] = $where . sprintf(
			' - %s cannot store every character. Repair: %s%s',
			$charset,
			$tool,
			$alter
		);
	}

	return $cache[ $key ];
}

/**
 * #74553: per-product switch "No automatic updates" (Edit Product > eBay Options > Advanced).
 *
 * "Automatic" is everything WP-Lister sends to eBay on its own: the background revision of
 * changed listings, the immediate stock/price update of locked listings, and the inventory
 * update after a WooCommerce or eBay order. The listing is still marked as changed, so a
 * revise started by hand (Listings page, product page, REST API) sends everything as usual.
 * Split variations follow their parent product.
 *
 * @param int|array|object $listing listing ID or listing row
 * @param bool             $log     write a log line when the listing is skipped
 * @return bool
 */
function wple_listing_excluded_from_auto_updates( $listing, $log = true ) {
    if ( is_numeric( $listing ) ) {
        $listing = ListingsModel::getItem( $listing );
    }
    if ( is_object( $listing ) ) {
        $listing = get_object_vars( $listing );
    }
    if ( ! is_array( $listing ) || empty( $listing['id'] ) ) {
        return false;
    }

    // a staging copy must not change the live listings on its own (refunds, locked listings, imports)
    if ( WPLE()->isConfirmedStagingSite() ) {
        if ( $log ) WPLE()->logger->info( 'Listing #'. $listing['id'] .' skipped: staging site pattern matches' );
        return true;
    }

    $excluded = false;
    foreach ( array( $listing['post_id'] ?? 0, $listing['parent_id'] ?? 0 ) as $post_id ) {
        if ( $post_id && 'yes' === get_post_meta( $post_id, '_ebay_exclude_auto_updates', true ) ) {
            $excluded = true;
            break;
        }
    }

    $excluded = (bool) apply_filters( 'wple_exclude_listing_from_auto_updates', $excluded, $listing );

    if ( $excluded && $log ) {
        WPLE()->logger->info( 'Listing #'. $listing['id'] .' skipped: automatic updates to eBay are off for this product (#74553)' );
    }

    return $excluded;
}

/**
 * #77618: state of an eBay order's "dispatch by" date (eBay's HandleByTime, stored in UTC
 * as order meta _ebay_handle_by_time) for the WooCommerce orders list.
 *
 * @param string   $handle_by_utc 'Y-m-d H:i:s' in UTC
 * @param bool     $shipped       order is marked as shipped
 * @param int|null $now           unix timestamp, default time()
 * @return array|false [ 'ts' => unix timestamp, 'state' => shipped|overdue|due_soon|open ]
 */
function wple_dispatch_by_state( $handle_by_utc, $shipped, $now = null ) {
    if ( empty( $handle_by_utc ) || ! is_string( $handle_by_utc ) ) {
        return false;
    }
    $ts = strtotime( $handle_by_utc . ' UTC' );
    if ( ! $ts ) {
        return false;
    }
    $now = $now ?? time();

    if ( $shipped ) {
        $state = 'shipped';
    } elseif ( $ts < $now ) {
        $state = 'overdue';
    } elseif ( $ts - $now <= 86400 ) {
        $state = 'due_soon';
    } else {
        $state = 'open';
    }

    return array( 'ts' => $ts, 'state' => $state );
}

/**
 * #78481: WooCommerce order statuses that never get a "dispatch by" date in the orders list.
 * The same statuses the "Overdue eBay Orders" notice skips (EbayOrdersModel::getOverdueUnshippedOrders()).
 *
 * @return string[] statuses without the 'wc-' prefix
 */
function wple_dispatch_by_skipped_statuses() {
    return array( 'refunded', 'cancelled', 'failed' );
}

/**
 * #78481: eBay's ShippedTime for a WooCommerce order, from its row in the ebay_orders table
 * ('Y-m-d H:i:s' UTC, set on every order update from eBay, also when the order was marked as
 * shipped on eBay by another tool). Empty string if eBay has no shipped time for it.
 *
 * @param int $wc_order_id
 * @return string
 */
function wple_ebay_order_shipped_time( $wc_order_id ) {
    global $wpdb;
    $wc_order_id = (int) $wc_order_id;
    if ( ! $wc_order_id || ! is_object( $wpdb ) ) {
        return '';
    }
    $shipped = $wpdb->get_var( $wpdb->prepare(
        "SELECT ShippedTime FROM `{$wpdb->prefix}ebay_orders` WHERE post_id = %d AND ShippedTime <> '' ORDER BY id DESC LIMIT 1",
        $wc_order_id
    ) );
    return $shipped ? (string) $shipped : '';
}

/**
 * #78481: "dispatch by" state of a WooCommerce order for the orders list.
 * Refunded, cancelled and failed orders are skipped. An order counts as shipped when WP-Lister
 * marked it as shipped (_ebay_marked_as_shipped), it has a shipping date (_date_shipped), or
 * eBay has a ShippedTime for it (marked as shipped on eBay by another tool). The ebay_orders
 * lookup only runs when the order meta does not already say it was shipped.
 *
 * @param WC_Order $order
 * @param int|null $now unix timestamp, default time()
 * @return array|false see wple_dispatch_by_state(); false for skipped orders and orders without a date
 */
function wple_order_dispatch_by_state( $order, $now = null ) {
    if ( ! $order || ! is_object( $order ) ) {
        return false;
    }
    if ( in_array( $order->get_status(), wple_dispatch_by_skipped_statuses(), true ) ) {
        return false;
    }
    $handle_by = $order->get_meta( '_ebay_handle_by_time', true );
    if ( empty( $handle_by ) ) {
        return false;
    }

    $shipped = $order->get_meta( '_ebay_marked_as_shipped', true ) || $order->get_meta( '_date_shipped', true );
    if ( ! $shipped ) {
        $shipped = '' !== wple_ebay_order_shipped_time( $order->get_id() );
    }

    return wple_dispatch_by_state( $handle_by, $shipped, $now );
}

/**
 * The business policies to choose from, always with the one that is stored: a choice that is not on the page would be lost with the
 * next "Save", although nobody has changed it.
 *
 * @param object[]|mixed $policies from the account, not an array if WP-Lister does not know them
 * @param string         $stored   ID of the policy in the product or profile
 * @return object[]|mixed
 */
function wple_add_stored_policy( $policies, $stored ) {
    if ( empty( $stored ) ) return $policies;
    foreach ( is_array( $policies ) ? $policies : array() as $policy ) {
        if ( $policy->ProfileID == $stored ) return $policies;
    }

    $policies   = is_array( $policies ) ? $policies : array();
    $policies[] = (object) array( 'ProfileID' => $stored, 'ProfileName' => $stored, 'ShortSummary' => __( 'not in the list of policies from eBay', 'wp-lister-for-ebay' ) );
    return $policies;
}
