<?php
/**
 * WordPress runs this file when somebody deletes the plugin (Plugins page, WP-CLI "plugin uninstall").
 * It never runs when the plugin is deactivated or updated.
 *
 * The data is removed only
 *  - on sites where the setting "Uninstall" is on, and
 *  - when no other copy of WP-Lister for eBay (Lite, Pro, a 4.x beta) is installed: all copies share
 *    the same tables and options.
 *
 * WordPress loads this file on any PHP version, so it must stay PHP 5.6 parseable (CI: lint-php70).
 */
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

// Lite and Pro can be deleted in the same request, and both bring this file.
if ( ! class_exists( 'WPLE_Uninstall_Data', false ) ) {

	class WPLE_Uninstall_Data {

		/**
		 * @param string $folder folder name of the copy that is being deleted
		 */
		public static function run( $folder ) {
			global $wpdb;

			$other = self::find_other_copy( $folder );

			if ( ! is_multisite() ) {
				$kept = self::clean_site( $other );
			} else {
				$kept = false;
				foreach ( $wpdb->get_col( "SELECT blog_id FROM $wpdb->blogs" ) as $blog_id ) {
					switch_to_blog( $blog_id );
					$kept = self::clean_site( $other ) || $kept;
					restore_current_blog();
				}
			}

			if ( $kept && defined( 'WP_CLI' ) && WP_CLI ) {
				WP_CLI::warning( "The data of WP-Lister for eBay was kept, because another copy is installed and uses the same data: $other" );
			}
		}

		/**
		 * Another installed copy, active or not. Its data must survive.
		 *
		 * @param string $folder folder name of the copy that is being deleted
		 * @return string plugin file, or empty
		 */
		private static function find_other_copy( $folder ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			foreach ( get_plugins() as $file => $plugin ) {
				// WP_UNINSTALL_PLUGIN is not enough: it keeps the first name when several plugins are deleted at once
				if ( WP_UNINSTALL_PLUGIN === $file || dirname( $file ) === $folder || ! file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
					continue;
				}
				$name = isset( $plugin['Name'] ) ? $plugin['Name'] : '';
				if ( preg_match( '#(^|/)wp-lister(-(for-)?ebay[a-z0-9-]*)?\.php$#i', $file ) || preg_match( '#^WP-Lister\b.*\beBay\b#i', $name ) ) {
					return $file;
				}
			}

			return '';
		}

		/**
		 * @param string $other plugin file of another copy, or empty
		 * @return bool true if the data was kept because of the other copy
		 */
		private static function clean_site( $other ) {
			global $wpdb;

			if ( '1' !== (string) get_option( 'wplister_uninstall' ) ) {
				return false;
			}

			if ( $other ) {
				// the other copy tells the seller, see WPLister_Uninstall::show_data_kept_notice()
				update_option( 'wplister_uninstall_data_kept', '1' );
				return true;
			}


			$tables = array(
				'ebay_auctions', 'ebay_categories', 'ebay_store_categories', 'ebay_payment', 'ebay_profiles', 'ebay_shipping',
				'ebay_transactions', 'ebay_log', 'ebay_jobs', 'ebay_messages', 'ebay_orders', 'ebay_accounts', 'ebay_sites',
				'ebay_stocks_log', 'ebay_manufacturers', 'ebay_responsible_persons', 'ebay_documents',
				// left behind by a 4.x version
				'wpl_ai_conversations', 'wpl_ai_messages', 'ebay_chatbot_conversations', 'ebay_chatbot_messages',
			);
			foreach ( $tables as $table ) {
				$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" );
			}

			$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name REGEXP '^(_transient_(timeout_)?)?(wplister|wple)_'" );
			foreach ( $names as $name ) {
				if ( self::is_own_option( $name ) ) {
					delete_option( $name );
				}
			}

			$hooks = array(
				'wplister_update_auctions', 'wplister_cleanup_logs', 'wple_daily_schedule', 'wple_license_check', 'wple_overdue_orders_check',
				'wple_scope_check', 'wple_sync_error_knowledge', 'wple_scrub_pii', 'wple_licence_activation_retry', 'wple_licence_deactivation_retry',
			);
			foreach ( $hooks as $hook ) {
				wp_clear_scheduled_hook( $hook );
			}

			wp_cache_flush();
			return false;
		}

		/**
		 * Everything that starts with "wplister_" is ours. "wple_" is not: the plugin "WP Encryption" uses it
		 * for its certificates and keys. So these are listed one by one, with the names 4.x adds;
		 * tests/stub/uninstall-on-delete.php fails when a name used in the code is missing here.
		 *
		 * @param string $name option_name
		 * @return bool
		 */
		public static function is_own_option( $name ) {
			$name = preg_replace( '/^_transient_(timeout_)?/', '', $name );
			if ( 0 === strpos( $name, 'wplister_' ) ) {
				return true;
			}

			$names = array(
				// license
				'wple_activated_key', 'wple_activation_email', 'wple_api_key', 'wple_deactivate_checkbox', 'wple_instance', 'wple_last_active_license_email',
				'wple_last_active_license_key', 'wple_licence_activation_tries', 'wple_licence_deactivation', 'wple_license_activation_pending', 'wple_options', 'wple_product_id',
				// updates
				'wple_update_channel', 'wple_update_check_cache', 'wple_update_details', 'wple_update_info_cache',
				// AI assistant
				'wple_ai_anthropic_key', 'wple_ai_api_key', 'wple_ai_enabled', 'wple_ai_history_retention', 'wple_ai_model', 'wple_ai_openai_key',
				'wple_ai_provider', 'wple_ai_save_history', 'wple_anthropic_api_key', 'wple_anthropic_models_cache', 'wple_chatbot_enabled', 'wple_openai_api_key',
				// setup, notices
				'wple_admin_messages', 'wple_announcements', 'wple_announcements_failed', 'wple_enable_missing_details_warning', 'wple_install_missed_tried',
				'wple_last_announcement_check', 'wple_log_size_warning', 'wple_missing_tables', 'wple_onboarding_complete', 'wple_onboarding_dismissed',
				'wple_onboarding_progress', 'wple_onboarding_welcome_seen', 'wple_skip_gnu_tls_compatibility_error', 'wple_templates_optional_notice_shown',
				// eBay connection
				'wple_auth_state', 'wple_fulfillment_orders', 'wple_metadata_shipping', 'wple_oauth_pickup_guard', 'wple_retry_at_column',
				'wple_scope_health', 'wple_scope_health_rest', 'wple_scope_reauth_needed', 'wple_shipping_discount_refresh_failures',
				'wple_site_details_refresh_failures', 'wple_token_health',
				// jobs, logs, tools
				'wple_bg_inventory_check_queue_data', 'wple_daily_cron_last_run', 'wple_db95_log_cursor', 'wple_db_upgrade_retry', 'wple_default_matcher_selection',
				'wple_ebay_site', 'wple_enable_error_knowledge_sync', 'wple_error_knowledge_last_sync', 'wple_error_trends', 'wple_inventory_check_frequency',
				'wple_inventory_check_notification_email', 'wple_inventory_check_queue_data', 'wple_job_reapply_profile_id', 'wple_job_reapply_template_id',
				'wple_log_file_key', 'wple_old_logs_removed', 'wple_overdue_shipments', 'wple_run_background_inventory_check', 'wple_upgrade_test',
			);
			if ( in_array( $name, $names, true ) ) {
				return true;
			}

			// names with an id, a user or the folder of a side-by-side copy at the end
			$prefixes = array(
				'wple_ai_api_key_status', 'wple_conditions_map_', 'wple_dismissed_wple_notice_', 'wple_item_aspects_for_category_', 'wple_minting_failures_',
				'wple_oauth_', 'wple_order_guard_', 'wple_product_match_results_', 'wple_queued_toasts_', 'wple_status_summary_',
				'wple_update_channel__', 'wple_update_check_cache__', 'wple_update_details__', 'wple_update_info_cache__',
			);
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( $name, $prefix ) ) {
					return true;
				}
			}

			return false;
		}

	}
}

WPLE_Uninstall_Data::run( basename( dirname( __FILE__ ) ) );
