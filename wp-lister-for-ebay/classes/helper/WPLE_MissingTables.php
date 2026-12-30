<?php
// The text domain is the one of the free version on wordpress.org, as everywhere in the plugin. Plugin Check expects the folder name of the Pro version.
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch
// Looks at and creates the plugin's own tables: there is no WordPress function for that, and a cached answer would be wrong.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Finds missing WP-Lister database tables, tells the shop owner about them and creates them.
 *
 * Only missing tables are created. Existing tables and their rows are never changed or deleted.
 */
class WPLE_MissingTables {

	const ACTION = 'wple_create_missing_tables';

	/**
	 * The db version get_definitions() and get_site_rows() describe. When upgradeDB() gets a new step,
	 * update them and raise this number too (tests/stub/missing-tables.php checks that).
	 */
	const DB_VERSION = 78;

	/**
	 * @return string[] names of missing tables, without prefix
	 */
	static public function get_missing() {
		global $wpdb;

		$tables = $wpdb->get_col( "SHOW TABLES LIKE '{$wpdb->prefix}ebay%'" );
		if ( $wpdb->last_error ) return array(); // no answer from the database does not mean that tables are missing

		$missing = array();
		foreach ( array_keys( self::get_definitions() ) as $table ) {
			if ( ! in_array( $wpdb->prefix . $table, $tables ) ) $missing[] = $table;
		}
		return $missing;
	}

	/**
	 * The message for the settings page.
	 *
	 * @param string[] $missing table names without prefix
	 * @return string HTML
	 */
	static public function get_message( $missing ) {
		global $wpdb;

		$names = array();
		foreach ( $missing as $table ) $names[] = '<code>' . esc_html( $wpdb->prefix . $table ) . '</code>';

		/* translators: %s: list of database tables */
		$msg = '<b>' . sprintf( esc_html( _n( 'A database table of WP-Lister for eBay is missing: %s', 'Some database tables of WP-Lister for eBay are missing: %s', count( $missing ), 'wp-lister-for-ebay' ) ), join( ', ', $names ) ) . '</b><br><br>';

		// these can be downloaded from eBay again or hold no shop data - all others do
		$no_shop_data = array( 'ebay_categories', 'ebay_store_categories', 'ebay_payment', 'ebay_shipping', 'ebay_sites', 'ebay_jobs', 'ebay_log', 'ebay_stocks_log' );
		if ( array_diff( $missing, $no_shop_data ) ) {
			$msg .= esc_html__( 'Your settings and the data in all other tables are safe. A new table is empty: if you have a database backup that contains the missing table, please contact support first.', 'wp-lister-for-ebay' );
		} else {
			$msg .= esc_html__( 'Your listings, profiles, orders and settings are safe.', 'wp-lister-for-ebay' );
		}

		$support = '<a href="https://www.wplab.com/support/" target="_blank" rel="noopener">' . esc_html__( 'contact support', 'wp-lister-for-ebay' ) . '</a>';

		if ( self::can_create() ) {
			$url  = wp_nonce_url( admin_url( 'admin.php?page=wplister-settings&action=' . self::ACTION ), self::ACTION );
			$msg .= ' ' . esc_html__( 'WP-Lister can create what is missing. Existing tables are not changed.', 'wp-lister-for-ebay' );
			$msg .= '<br><br><a href="' . esc_url( $url ) . '" class="button button-primary">' . esc_html__( 'Create missing tables', 'wp-lister-for-ebay' ) . '</a><br><br>';
			/* translators: %s: link "contact support" */
			$msg .= sprintf( esc_html__( 'If this message stays, please %s.', 'wp-lister-for-ebay' ), $support );
		} else {
			/* translators: %s: link "contact support" */
			$msg .= ' ' . sprintf( esc_html__( 'Please %s.', 'wp-lister-for-ebay' ), $support );
		}

		return $msg;
	}

	/**
	 * May this user create the tables, and do the definitions below fit this database?
	 * (After a downgrade from 4.x the database is newer than this version of the plugin.)
	 */
	static public function can_create() {
		return current_user_can( 'manage_ebay_options' ) && self::DB_VERSION == get_option( 'wplister_db_version', 0 );
	}

	/**
	 * Create the missing tables. The caller checks nonce and permission.
	 *
	 * @return array created: table names, errors: table name => database error
	 */
	static public function create() {
		global $wpdb;

		$result = array( 'created' => array(), 'errors' => array() );
		if ( ! self::can_create() ) return $result;

		$definitions = self::get_definitions();
		foreach ( self::get_missing() as $table ) {

			// fixed SQL from get_definitions(), $table is one of its keys
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			if ( false === $wpdb->query( $definitions[ $table ] ) ) {
				$result['errors'][ $table ] = $wpdb->last_error;
				WPLE()->logger->error( "could not create missing table {$wpdb->prefix}{$table}: " . $wpdb->last_error );
				continue;
			}

			$result['created'][] = $table;
			WPLE()->logger->info( "created missing table {$wpdb->prefix}{$table}" );

			if ( 'ebay_sites' == $table ) self::fill_sites();
		}

		return $result;
	}

	/**
	 * Fill the new table ebay_sites like a fresh install does, and enable the sites the accounts use.
	 */
	static private function fill_sites() {
		global $wpdb;

		foreach ( self::get_site_rows() as $row ) {
			$wpdb->insert( $wpdb->prefix . 'ebay_sites', $row );
		}
		foreach ( WPLE()->accounts as $account ) {
			$wpdb->update( $wpdb->prefix . 'ebay_sites', array( 'enabled' => 1 ), array( 'id' => $account->site_id ) );
		}
	}

	/**
	 * The rows of ebay_sites after a fresh install.
	 */
	static public function get_site_rows() {

		// site id => marketplace code, category tree id
		$codes = array(
			0   => array( 'EBAY_US', 0 ),
			2   => array( 'EBAY_CA', 2 ),
			3   => array( 'EBAY_GB', 3 ),
			15  => array( 'EBAY_AU', 15 ),
			16  => array( 'EBAY_AT', 16 ),
			23  => array( 'EBAY_BE', 23 ),
			71  => array( 'EBAY_FR', 71 ),
			77  => array( 'EBAY_DE', 77 ),
			100 => array( 'EBAY_MOTORS_US', 100 ),
			101 => array( 'EBAY_IT', 101 ),
			123 => array( 'EBAY_NLBE', 123 ),
			146 => array( 'EBAY_NL', 146 ),
			186 => array( 'EBAY_ES', 186 ),
			193 => array( 'EBAY_CH', 193 ),
			201 => array( 'EBAY_HK', 201 ),
			203 => array( 'EBAY_IN', 203 ),
			205 => array( 'EBAY_IE', 205 ),
			207 => array( 'EBAY_MY', 207 ),
			210 => array( 'EBAY_CA', 2 ),
			211 => array( 'EBAY_PH', 211 ),
			212 => array( 'EBAY_PL', 212 ),
			216 => array( 'EBAY_SG', 216 ),
		);

		$rows = array();
		foreach ( EbayController::getEbaySites() as $site_id => $title ) {
			$rows[] = array(
				'id'                       => $site_id,
				'title'                    => $title,
				'code'                     => $codes[ $site_id ][0],
				'url'                      => EbayController::getDomainnameBySiteId( $site_id ),
				'sort_order'               => count( $rows ) + 1,
				'default_category_tree_id' => $codes[ $site_id ][1],
			);
		}
		return $rows;
	}

	/**
	 * The tables as they are after a fresh install, i.e. after all steps of WPLE_UpgradeHelper::upgradeDB().
	 * tests/integration/missing-tables.php compares them with a real fresh install.
	 *
	 * @return string[] table name without prefix => SQL
	 */
	static public function get_definitions() {
		global $wpdb;

		return array(

			'ebay_accounts' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_accounts` (
			  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			  `title` varchar(128) NOT NULL,
			  `site_id` int(11) DEFAULT NULL,
			  `site_code` varchar(16) DEFAULT NULL,
			  `sandbox_mode` varchar(16) DEFAULT NULL,
			  `user_name` varchar(128) DEFAULT NULL,
			  `user_details` text NOT NULL,
			  `active` int(11) DEFAULT NULL,
			  `token` text NOT NULL,
			  `oauth_token` text NOT NULL,
			  `oauth_token_expiry` datetime DEFAULT NULL,
			  `refresh_token` text NOT NULL,
			  `refresh_token_expiry` datetime DEFAULT NULL,
			  `valid_until` datetime DEFAULT NULL,
			  `ebay_motors` int(11) DEFAULT NULL,
			  `oosc_mode` int(11) DEFAULT NULL,
			  `seller_profiles` int(11) DEFAULT NULL,
			  `shipping_profiles` mediumtext DEFAULT NULL,
			  `payment_profiles` mediumtext DEFAULT NULL,
			  `return_profiles` mediumtext DEFAULT NULL,
			  `shipping_discount_profiles` mediumtext DEFAULT NULL,
			  `categories_map_ebay` mediumtext DEFAULT NULL,
			  `categories_map_store` mediumtext DEFAULT NULL,
			  `default_ebay_category_id` bigint(20) DEFAULT NULL,
			  `paypal_email` varchar(64) DEFAULT NULL,
			  `sync_orders` int(11) DEFAULT NULL,
			  `sync_products` int(11) DEFAULT NULL,
			  `last_orders_sync` datetime DEFAULT NULL,
			  PRIMARY KEY (`id`)
			) DEFAULT CHARSET=utf8",

			'ebay_auctions' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_auctions` (
			  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			  `ebay_id` bigint(255) DEFAULT NULL,
			  `auction_title` varchar(255) DEFAULT NULL,
			  `auction_type` varchar(255) DEFAULT NULL,
			  `listing_duration` varchar(255) DEFAULT NULL,
			  `date_created` datetime DEFAULT NULL,
			  `date_published` datetime DEFAULT NULL,
			  `date_finished` datetime DEFAULT NULL,
			  `end_date` datetime DEFAULT NULL,
			  `relist_date` datetime DEFAULT NULL,
			  `price` decimal(13,2) DEFAULT NULL,
			  `quantity` int(11) DEFAULT NULL,
			  `quantity_sold` int(11) DEFAULT NULL,
			  `status` varchar(50) DEFAULT NULL,
			  `locked` int(11) NOT NULL DEFAULT 0,
			  `details` mediumtext DEFAULT NULL,
			  `variations` mediumtext DEFAULT NULL,
			  `ViewItemURL` varchar(255) DEFAULT NULL,
			  `GalleryURL` varchar(255) DEFAULT NULL,
			  `post_content` text DEFAULT NULL,
			  `post_id` bigint(20) DEFAULT NULL,
			  `parent_id` bigint(20) NOT NULL,
			  `profile_id` int(11) DEFAULT NULL,
			  `profile_data` text DEFAULT NULL,
			  `template` varchar(255) DEFAULT '',
			  `fees` float DEFAULT NULL,
			  `history` mediumtext DEFAULT NULL,
			  `last_errors` text DEFAULT NULL,
			  `eps` text DEFAULT NULL,
			  `account_id` int(11) DEFAULT NULL,
			  `site_id` int(11) DEFAULT NULL,
			  PRIMARY KEY (`id`),
			  KEY `ebay_id` (`ebay_id`),
			  KEY `status` (`status`),
			  KEY `post_id` (`post_id`),
			  KEY `profile_id` (`profile_id`),
			  KEY `locked` (`locked`),
			  KEY `relist_date` (`relist_date`),
			  KEY `parent_id` (`parent_id`),
			  KEY `site_id` (`site_id`),
			  KEY `account_id` (`account_id`),
			  KEY `listing_duration` (`listing_duration`),
			  KEY `end_date` (`end_date`),
			  KEY `auction_title` (`auction_title`),
			  KEY `template` (`template`),
			  KEY `auction_type` (`auction_type`)
			)",

			'ebay_categories' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_categories` (
			  `id` bigint(20) NOT NULL AUTO_INCREMENT,
			  `cat_id` bigint(16) NOT NULL,
			  `parent_cat_id` bigint(11) DEFAULT NULL,
			  `level` int(11) DEFAULT NULL,
			  `leaf` tinyint(4) DEFAULT NULL,
			  `version` int(11) DEFAULT NULL,
			  `cat_name` varchar(255) DEFAULT NULL,
			  `features` mediumtext DEFAULT NULL,
			  `specifics` mediumtext DEFAULT NULL,
			  `last_updated` datetime DEFAULT NULL,
			  `site_id` int(10) unsigned DEFAULT NULL,
			  PRIMARY KEY (`id`),
			  UNIQUE KEY `id` (`id`),
			  KEY `parent_cat_id` (`parent_cat_id`),
			  KEY `cat_id` (`cat_id`)
			)",

			'ebay_documents' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_documents` (
			  `id` bigint(11) NOT NULL AUTO_INCREMENT,
			  `account_id` bigint(11) NOT NULL,
			  `attachment_id` bigint(11) NOT NULL,
			  `document_id` varchar(25) NOT NULL,
			  `document_type` varchar(50) NOT NULL,
			  `date_added` datetime NOT NULL,
			  PRIMARY KEY (`id`),
			  KEY `account_id` (`account_id`),
			  KEY `attachment_id` (`attachment_id`)
			)",

			'ebay_jobs' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_jobs` (
			  `id` int(11) NOT NULL AUTO_INCREMENT,
			  `job_key` varchar(64) DEFAULT NULL,
			  `job_name` varchar(64) DEFAULT NULL,
			  `tasklist` text DEFAULT NULL,
			  `results` text DEFAULT NULL,
			  `success` varchar(16) DEFAULT NULL,
			  `date_created` datetime DEFAULT NULL,
			  `date_finished` datetime DEFAULT NULL,
			  `user_id` int(11) DEFAULT NULL,
			  PRIMARY KEY (`id`)
			)",

			'ebay_log' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_log` (
			  `id` int(11) NOT NULL AUTO_INCREMENT,
			  `timestamp` datetime DEFAULT NULL,
			  `request_url` text DEFAULT NULL,
			  `request` longtext DEFAULT NULL,
			  `response` longtext DEFAULT NULL,
			  `callname` varchar(64) DEFAULT NULL,
			  `success` varchar(16) DEFAULT NULL,
			  `ebay_id` bigint(255) DEFAULT NULL,
			  `user_id` int(11) DEFAULT NULL,
			  `account_id` int(11) DEFAULT NULL,
			  `site_id` int(11) DEFAULT NULL,
			  PRIMARY KEY (`id`),
			  KEY `timestamp` (`timestamp`),
			  KEY `callname` (`callname`),
			  KEY `success` (`success`)
			)",

			'ebay_manufacturers' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_manufacturers` (
			  `id` int(6) NOT NULL AUTO_INCREMENT,
			  `street1` varchar(100) NOT NULL,
			  `street2` varchar(100) DEFAULT NULL,
			  `city` varchar(100) DEFAULT NULL,
			  `state` varchar(100) NOT NULL,
			  `postcode` varchar(100) NOT NULL,
			  `country` varchar(100) NOT NULL,
			  `email` varchar(100) DEFAULT NULL,
			  `phone` varchar(100) NOT NULL,
			  `company` varchar(150) NOT NULL,
			  `date_added` datetime NOT NULL,
			  PRIMARY KEY (`id`)
			)",

			'ebay_messages' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_messages` (
			  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			  `message_id` varchar(128) DEFAULT NULL,
			  `received_date` datetime DEFAULT NULL,
			  `subject` text CHARACTER SET utf8 COLLATE utf8_general_ci DEFAULT NULL,
			  `sender` varchar(255) DEFAULT NULL,
			  `flag_read` varchar(1) DEFAULT NULL,
			  `flag_replied` varchar(1) DEFAULT NULL,
			  `flag_flagged` varchar(1) DEFAULT NULL,
			  `item_title` varchar(255) DEFAULT NULL,
			  `item_id` bigint(255) DEFAULT NULL,
			  `folder_id` bigint(255) DEFAULT NULL,
			  `msg_text` text DEFAULT NULL,
			  `msg_content` longtext CHARACTER SET utf8 COLLATE utf8_general_ci DEFAULT NULL,
			  `details` longtext CHARACTER SET utf8 COLLATE utf8_general_ci DEFAULT NULL,
			  `expiration_date` datetime DEFAULT NULL,
			  `response_url` text CHARACTER SET utf8 COLLATE utf8_general_ci DEFAULT NULL,
			  `status` varchar(50) DEFAULT NULL,
			  `account_id` int(11) DEFAULT NULL,
			  `site_id` int(11) DEFAULT NULL,
			  PRIMARY KEY (`id`)
			)",

			'ebay_orders' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_orders` (
			  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			  `order_id` varchar(128) DEFAULT NULL,
			  `date_created` datetime DEFAULT NULL,
			  `total` decimal(13,2) DEFAULT NULL,
			  `currency` varchar(16) DEFAULT NULL,
			  `status` varchar(50) DEFAULT NULL,
			  `post_id` bigint(20) DEFAULT NULL,
			  `items` text DEFAULT NULL,
			  `details` longtext DEFAULT NULL,
			  `history` mediumtext DEFAULT NULL,
			  `buyer_userid` varchar(255) DEFAULT NULL,
			  `buyer_name` varchar(255) DEFAULT NULL,
			  `buyer_email` varchar(255) DEFAULT NULL,
			  `eBayPaymentStatus` varchar(50) DEFAULT NULL,
			  `CheckoutStatus` varchar(50) DEFAULT NULL,
			  `ShippedTime` varchar(128) NOT NULL,
			  `ShippingService` varchar(75) DEFAULT NULL,
			  `PaymentMethod` varchar(50) DEFAULT NULL,
			  `ShippingAddress_City` varchar(100) DEFAULT NULL,
			  `CompleteStatus` varchar(50) DEFAULT NULL,
			  `LastTimeModified` datetime DEFAULT NULL,
			  `account_id` int(11) DEFAULT NULL,
			  `site_id` int(11) DEFAULT NULL,
			  PRIMARY KEY (`id`),
			  KEY `order_id` (`order_id`),
			  KEY `LastTimeModified` (`LastTimeModified`),
			  KEY `post_id` (`post_id`)
			)",

			'ebay_payment' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_payment` (
			  `id` int(11) NOT NULL AUTO_INCREMENT,
			  `payment_name` varchar(255) DEFAULT NULL,
			  `payment_description` varchar(255) DEFAULT NULL,
			  `version` int(11) DEFAULT NULL,
			  `site_id` int(11) DEFAULT NULL,
			  PRIMARY KEY (`id`)
			)",

			'ebay_profiles' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_profiles` (
			  `profile_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			  `profile_name` varchar(255) DEFAULT NULL,
			  `profile_description` varchar(255) DEFAULT NULL,
			  `listing_duration` varchar(255) DEFAULT NULL,
			  `type` varchar(255) DEFAULT NULL,
			  `sort_order` int(11) NOT NULL,
			  `details` text DEFAULT NULL,
			  `conditions` text DEFAULT NULL,
			  `category_specifics` text DEFAULT NULL,
			  `account_id` int(11) DEFAULT NULL,
			  `site_id` int(11) DEFAULT NULL,
			  PRIMARY KEY (`profile_id`)
			)",

			'ebay_responsible_persons' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_responsible_persons` (
			  `id` int(6) NOT NULL AUTO_INCREMENT,
			  `street1` varchar(100) NOT NULL,
			  `street2` varchar(100) DEFAULT NULL,
			  `city` varchar(100) DEFAULT NULL,
			  `state` varchar(100) NOT NULL,
			  `postcode` varchar(100) NOT NULL,
			  `country` varchar(100) NOT NULL,
			  `email` varchar(100) DEFAULT NULL,
			  `phone` varchar(100) NOT NULL,
			  `company` varchar(150) NOT NULL,
			  `date_added` datetime NOT NULL,
			  PRIMARY KEY (`id`)
			)",

			'ebay_shipping' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_shipping` (
			  `id` int(11) NOT NULL AUTO_INCREMENT,
			  `service_id` int(11) DEFAULT NULL,
			  `service_name` varchar(255) DEFAULT NULL,
			  `service_description` varchar(255) DEFAULT NULL,
			  `carrier` varchar(255) DEFAULT NULL,
			  `ShippingCategory` varchar(64) DEFAULT NULL,
			  `international` tinyint(4) DEFAULT NULL,
			  `isFlat` int(10) unsigned NOT NULL DEFAULT 0,
			  `isCalculated` int(10) unsigned NOT NULL DEFAULT 0,
			  `DimensionsRequired` int(10) unsigned NOT NULL DEFAULT 0,
			  `WeightRequired` int(10) unsigned NOT NULL DEFAULT 0,
			  `version` int(11) DEFAULT NULL,
			  `site_id` int(11) DEFAULT NULL,
			  PRIMARY KEY (`id`)
			)",

			'ebay_sites' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_sites` (
			  `id` int(11) NOT NULL,
			  `title` varchar(128) NOT NULL,
			  `code` varchar(16) DEFAULT NULL,
			  `url` varchar(64) DEFAULT NULL,
			  `enabled` int(11) DEFAULT NULL,
			  `sort_order` int(11) DEFAULT NULL,
			  `last_refresh` datetime DEFAULT NULL,
			  `default_category_tree_id` int(3) NOT NULL,
			  `categories_map_ebay` text NOT NULL,
			  `DispatchTimeMaxDetails` text NOT NULL,
			  `MinListingStartPrices` text NOT NULL,
			  `ReturnsWithinOptions` text NOT NULL,
			  `CountryDetails` text NOT NULL,
			  `ShippingPackageDetails` text NOT NULL,
			  `ShippingCostPaidByOptions` text NOT NULL,
			  `ShippingLocationDetails` text NOT NULL,
			  `ExcludeShippingLocationDetails` text NOT NULL,
			  `DoesNotApplyText` varchar(128) NOT NULL,
			  `HazardousMaterialsLabels` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
			  `ProductSafetyLabels` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
			  PRIMARY KEY (`id`)
			) DEFAULT CHARSET=utf8",

			'ebay_stocks_log' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_stocks_log` (
			  `id` int(11) NOT NULL AUTO_INCREMENT,
			  `timestamp` datetime DEFAULT NULL,
			  `product_id` int(11) DEFAULT NULL,
			  `sku` varchar(64) DEFAULT NULL,
			  `old_stock` int(11) DEFAULT NULL,
			  `new_stock` int(11) DEFAULT NULL,
			  `caller` varchar(64) DEFAULT NULL,
			  `method` varchar(128) DEFAULT NULL,
			  `user_id` int(11) DEFAULT NULL,
			  `backtrace` text DEFAULT NULL,
			  PRIMARY KEY (`id`)
			) DEFAULT CHARSET=utf8",

			'ebay_store_categories' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_store_categories` (
			  `id` int(11) NOT NULL AUTO_INCREMENT,
			  `cat_id` bigint(20) DEFAULT NULL,
			  `parent_cat_id` bigint(20) DEFAULT NULL,
			  `level` int(11) DEFAULT NULL,
			  `leaf` tinyint(4) DEFAULT NULL,
			  `version` int(11) DEFAULT NULL,
			  `cat_name` varchar(255) DEFAULT NULL,
			  `order` int(11) DEFAULT NULL,
			  `wp_term_id` int(11) DEFAULT NULL,
			  `account_id` int(11) DEFAULT NULL,
			  `site_id` int(11) DEFAULT NULL,
			  PRIMARY KEY (`id`),
			  KEY `cat_id` (`cat_id`),
			  KEY `parent_cat_id` (`parent_cat_id`)
			)",

			'ebay_transactions' => "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}ebay_transactions` (
			  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			  `item_id` bigint(255) DEFAULT NULL,
			  `transaction_id` bigint(255) DEFAULT NULL,
			  `order_id` varchar(64) DEFAULT NULL,
			  `OrderLineItemID` varchar(64) DEFAULT NULL,
			  `date_created` datetime DEFAULT NULL,
			  `item_title` varchar(255) DEFAULT NULL,
			  `price` float DEFAULT NULL,
			  `quantity` int(11) DEFAULT NULL,
			  `status` varchar(50) DEFAULT NULL,
			  `details` mediumtext DEFAULT NULL,
			  `history` mediumtext DEFAULT NULL,
			  `post_id` bigint(20) DEFAULT NULL,
			  `wp_order_id` bigint(20) DEFAULT NULL,
			  `buyer_userid` varchar(255) DEFAULT NULL,
			  `buyer_name` varchar(255) DEFAULT NULL,
			  `buyer_email` varchar(255) DEFAULT NULL,
			  `eBayPaymentStatus` varchar(50) DEFAULT NULL,
			  `CheckoutStatus` varchar(50) DEFAULT NULL,
			  `ShippingService` varchar(75) DEFAULT NULL,
			  `PaymentMethod` varchar(50) DEFAULT NULL,
			  `ShippingAddress_City` varchar(100) DEFAULT NULL,
			  `CompleteStatus` varchar(50) DEFAULT NULL,
			  `LastTimeModified` datetime DEFAULT NULL,
			  `account_id` int(11) DEFAULT NULL,
			  `site_id` int(11) DEFAULT NULL,
			  PRIMARY KEY (`id`),
			  KEY `item_id` (`item_id`),
			  KEY `transaction_id` (`transaction_id`),
			  KEY `order_id` (`order_id`)
			)",

		);
	}

}
