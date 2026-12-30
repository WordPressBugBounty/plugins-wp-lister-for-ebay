<?php
/**
 * WPL_Core
 *
 * This class contains methods that should be available for all classes
 * 
 */

if ( ! defined( 'DS' ) ) define( 'DS', DIRECTORY_SEPARATOR );

class WPL_Core {
	
	static public $PLUGIN_URL;
	static public $PLUGIN_DIR;
	static public $PLUGIN_VERSION;

	const ParentPermissions	= 'publish_ebay_listings';
	const ParentMenuId		= 'wplister';
	
	const InputPrefix 		= 'wpl_e2e_';
	const OptionPrefix 		= 'wplister_';

	var $logger;
	var $message;
	var $messages = array();

	/* @var EbayController */
	var $EC;

	var $app_name;
	
	public function __construct() {

		$this->app_name = apply_filters_deprecated( 'wplister_app_name', array('eBay'), '2.8.4', 'wple_app_name' );
		$this->app_name = apply_filters( 'wple_app_name', $this->app_name );

		add_action( 'init', 				array( &$this, 'onWpInit' ), 1 );
		add_action( 'admin_init', 			array( &$this, 'onWpAdminInit' ) );

		$this->config();
	}

	// these methods can be overriden
	public function config() {
	}
	public function onWpInit() {
	}	
	public function onWpAdminInit() {
	}

	/* Generic message display */
	public function showMessage($message, $errormsg = false, $echo = false) {		
		if ( defined('WPLISTER_RESELLER_VERSION') ) {
		    $message = apply_filters_deprecated( 'wplister_tooltip_text', array($message), '2.8.4', 'wple_tooltip_text' );
		    $message = apply_filters( 'wple_tooltip_text', $message );
        }
		$class = ($errormsg) ? 'error' : 'updated';			// error or success
		$class = ($errormsg == 2) ? 'update-nag' : $class; 	// top warning
		$this->message .= '<div id="message" class="'.$class.'" style="display:block !important"><p>'.$message.'</p></div>';
		if ($echo) echo $this->message;
	}


	// init eBay connection
	public function initEC( $account_id = null, $site_id = null ) { 

		// make sure the database is up to date
	 	WPLE_UpgradeHelper::maybe_upgrade_db();

	 	// init controller
		$this->EC = new EbayController();	

		// use current default account by default (WPL1)
		$ebay_site_id    = self::getOption('ebay_site_id'); 
		$sandbox_enabled = self::getOption('sandbox_enabled');
		$ebay_token      = self::getOption('ebay_token');

		// set site_id dynamically during authentication
		if ( isset( $_REQUEST['site_id'] ) && isset( $_REQUEST['sandbox'] ) ) {
			$ebay_site_id    = wple_clean($_REQUEST['site_id']);
			$sandbox_enabled = wple_clean($_REQUEST['sandbox']);
			$ebay_token      = '';
		}

		// use specific account if provided in request or parameter
		if ( ! $account_id ) {
		    if (isset( $_REQUEST['account_id'] ) ) {
                $account_id = wple_clean($_REQUEST['account_id']);
            } else {
                $account_id = get_option('wplister_default_account_id');
            }
		}

		if ( $account_id ) {
			$account = WPLE_eBayAccount::getAccount( $account_id );
			if ( $account ) {
			    $ebay_site_id    = $account->site_id;
				$sandbox_enabled = $account->sandbox_mode; 
				$ebay_token      = $account->token; 
				$oauth_token     = $account->oauth_token;
			} else {
				$msg = sprintf('<b>Warning: You are trying to use an account which does not exist in WP-Lister</b> (ID %s).',wple_esc_data( $account_id )) . '<br>';
				$msg .= 'This can happen when you delete an account from WP-Lister without removing all listings, profiles and orders first.'. '<br><br>';
				$msg .= 'In order to solve this issue, please visit your account settings and follow the instructions to assign all listings, orders and profiles to your default account.';
				wple_show_message($msg,'warn');
			}
		}

		if ( $site_id !== null ) $ebay_site_id = $site_id;

		$this->EC->initEbay( $ebay_site_id, 
							 $sandbox_enabled,
							 $ebay_token,
							 $oauth_token,
							 $account_id );
	}
	
	/** For everything that always stopped on a staging site: scheduled tasks, stock updates after a sale */
	public function isStagingSite() {
		return in_array( self::stagingSiteState(), array( 'yes', 'ask_blocked' ), true );
	}

	/** For everything that only stops since the rules changed. While the question is open, that goes on as before. */
	public function isConfirmedStagingSite() {
		return 'yes' === self::stagingSiteState();
	}

	/** The pattern somebody saved or confirmed since the rules of the pattern changed */
	const STAGING_APPLIED_OPTION = 'wplister_staging_pattern_applied';
	/** Hash of pattern and address where the answer was "No, this is my live shop" */
	const STAGING_LIVE_OPTION    = 'wplister_staging_pattern_live';

	/** true while WP-Lister itself writes the default pattern: nobody saved that one */
	public static $writing_default_pattern = false;

	/**
	 * Is this a staging site?
	 *
	 * The pattern matches more addresses than it used to (upper and lower case, slashes, a whole address). A live shop
	 * with such a pattern must not stop its sync because of an update, so a pattern from before the update only counts
	 * if it matched then, or after somebody said so: see WPLE_StagingQuestion.
	 *
	 * A pattern from before the update that is the complete address of this site matched then, too. But some sellers
	 * entered the address of their live shop there, so WP-Lister asks and does not stop more than it did before.
	 *
	 * @return string 'yes', 'no', 'ask' (matches, but only by the new rules), 'ask_blocked' (the address of this site,
	 *                matched before) or 'live' (one of these two, answered with no)
	 */
	public static function stagingSiteState() {
		$pattern = get_option( 'wplister_staging_site_pattern' );
		if ( ! $pattern ) {
			$pattern = 'staging'; // if no pattern set, use default 'staging'
			self::$writing_default_pattern = true;
			update_option( 'wplister_staging_site_pattern', $pattern );
			self::$writing_default_pattern = false;
		}

		// the whole address, not only the domain: a staging site can be a folder of the live site
		$url = get_bloginfo( 'url' );
		if ( false !== stripos( $url, 'wpstagecoach.com' ) ) return 'yes';

		$matches = self::stagingPatternMatches( $pattern, $url );
		if ( $pattern === get_option( self::STAGING_APPLIED_OPTION ) ) return $matches ? 'yes' : 'no';
		$before = self::stagingPatternMatchedBefore( $pattern, $url );
		if ( $before && ! self::isOwnAddress( $pattern, $url ) ) return 'yes';
		if ( ! $before && ! $matches ) return 'no';
		if ( self::stagingAnswerHash() === get_option( self::STAGING_LIVE_OPTION ) ) return 'live';

		return $before ? 'ask_blocked' : 'ask';
	}

	/** Is the pattern the complete address of this site, with or without http:// and www.? */
	private static function isOwnAddress( $pattern, $url ) {
		$clean = function ( $address ) {
			return rtrim( preg_replace( '#^(https?://)?(www\.)?#', '', strtolower( trim( (string) $address ) ) ), '/' );
		};
		return $clean( $pattern ) === $clean( $url );
	}

	/** A hash, so that search and replace on a copy of the shop can not carry the answer over to the new address */
	public static function stagingAnswerHash() {
		return md5( get_option( 'wplister_staging_site_pattern' ) . '|' . get_bloginfo( 'url' ) );
	}

	/** Did a pattern match before the rules changed (3.8.22-beta20)? */
	private static function stagingPatternMatchedBefore( $pattern, $url ) {
		return false !== strpos( $url, $pattern );
	}

	/**
	 * Is $url the address of a staging site? The pattern is a part of the address (domain and folder), or the
	 * whole address as copied from the browser. Upper and lower case do not matter.
	 *
	 * @param string $pattern
	 * @param string $url
	 * @return bool
	 */
	public static function stagingPatternMatches( $pattern, $url ) {
		$scheme = '#^https?://#';
		$typed  = strtolower( trim( (string) $pattern ) );
		$text   = preg_replace( $scheme, '', $typed );
		$url    = preg_replace( $scheme, '', strtolower( trim( (string) $url ) ) );
		$pasted = $text !== $typed;

		if ( $pasted ) {
			$text = preg_replace( '#([?\#]|/wp-admin|/wp-login\.php).*$#', '', $text );
			$text = preg_replace( '#^www\.#', '', $text );
			$url  = preg_replace( '#^www\.#', '', $url );
		}
		$text = rtrim( $text, '/' );
		if ( '' === $text ) return false;

		// A whole address has to match from its beginning: https://shop.com is not a part of https://test.shop.com
		$position = strpos( $url, $text );
		return $pasted ? 0 === $position : false !== $position;
	}

	/**
	 * What the settings pages say below the pattern.
	 *
	 * @return array match (bool) and message
	 */
	public function stagingSiteStatus() {
		$state = self::stagingSiteState();
		$match = 'yes' === $state;
		$site  = preg_replace( '#^https?://#', '', get_bloginfo( 'url' ) );

		if ( in_array( $state, array( 'ask', 'ask_blocked', 'live' ), true ) ) {
			return array(
				'match'   => false,
				'message' => 'live' !== $state
					? WPLE_StagingQuestion::question()
					/* translators: %s: address of this site */
					: sprintf( __( 'This site (%s) matches the pattern, but you said that it is your live shop. WP-Lister sends changes to eBay as usual.', 'wp-lister-for-ebay' ), $site ),
				'answers' => WPLE_StagingQuestion::answers( $state ),
			);
		}

		return array(
			'match'   => $match,
			'message' => $match
				/* translators: %s: address of this site */
				? sprintf( __( 'This site (%s) matches the pattern, so WP-Lister treats it as a staging site: no automatic updates to eBay, no scheduled order import, and no WooCommerce orders from "Update orders". If this is your live shop, please change the pattern.', 'wp-lister-for-ebay' ), $site )
				/* translators: %s: address of this site */
				: sprintf( __( 'This site (%s) does not match the pattern, so WP-Lister works here as in a live shop and sends changes to eBay.', 'wp-lister-for-ebay' ), $site ),
		);
	}


	/* prefixed request handlers */
	protected function getAnswerFromPost( $insKey, $insPrefix = null ) {
		if ( is_null( $insPrefix ) ) {
			$insKey = self::InputPrefix.$insKey;
		}
		return ( isset( $_POST[$insKey] )? 'Y': 'N' );
	}
	
	protected function getValueFromPost( $insKey, $insPrefix = null, $allow_html = false ) {
		if ( is_null( $insPrefix ) ) {
			$insKey = self::InputPrefix.$insKey;
		}

		$value = isset( $_POST[ $insKey ] ) ? $_POST[ $insKey ] : false;

		if ( $allow_html ) {
		    $value = wp_kses_post_deep( $value );
        } else {
            $value = wple_clean( $value );
        }

        return $value;
	}

	protected function requestAction() {
		if ( ( isset($_REQUEST['action']  ) ) && ( $_REQUEST['action']  != '' ) && ( $_REQUEST['action']  != '-1' ) ) return wple_clean($_REQUEST['action']);
		if ( ( isset($_REQUEST['action2'] ) ) && ( $_REQUEST['action2'] != '' ) && ( $_REQUEST['action2'] != '-1' ) ) return wple_clean($_REQUEST['action2']);
		return false;
	}

	
	/* prefixed option handlers */
	static public function getOption( $insKey, $default = null ) {
		return get_option( self::OptionPrefix.$insKey, $default );
	}
	
	static public function addOption( $insKey, $insValue ) {
		return add_option( self::OptionPrefix.$insKey, $insValue );
	}
	
	static public function updateOption( $insKey, $insValue ) {
		return update_option( self::OptionPrefix.$insKey, $insValue );
	}
	
	static public function deleteOption( $insKey ) {
		return delete_option( $insKey );
	}

	/* template methods */
	protected function getImageUrl( $insImage ) {
		return self::$PLUGIN_URL.'img/'.$insImage;
	}
	
	protected function getSubmenuPageTitle( $insTitle ) {
		return $insTitle.' - '.$this->app_name;
	}
	
	protected function getSubmenuId( $insId ) {
		return self::ParentMenuId.'-'.$insId;
	}

		
} // class WPL_Core

