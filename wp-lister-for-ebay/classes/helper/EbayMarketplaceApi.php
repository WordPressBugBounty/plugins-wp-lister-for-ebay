<?php

require_once WPLE_PLUGIN_PATH . '/includes/ebay-rest-api/vendor/autoload.php';

class EbayMarketplaceApi {
	protected $api_url;
	protected $wpl_account;

	/* @var Swagger\Client\Configuration */
	protected $api_config;

	public function __construct( $account_id ) {
		// Not WPLE()->accounts: that array is loaded once per request and is never
		// refreshed when a token is minted mid-request, which configures the client
		// with an expired token (first call 401, second one fine). getAccount()
		// reads past it - update() drops the object cache when a token is written.
		$account = WPLE_eBayAccount::getAccount( $account_id );

		$this->wpl_account  = $account;
		$this->api_url      = $account->sandbox_mode
			? 'https://api.sandbox.ebay.com/sell/metadata/v1'
			: 'https://api.ebay.com/sell/metadata/v1';

		$this->api_config = Swagger\Client\Configuration::getDefaultConfiguration()
		                                                ->setAccessToken($account->oauth_token)
		                                                ->setHost( $this->api_url );
	}

	/**
	 * Mint before the call, not after it, and put the result where the request
	 * actually reads it. The generated client takes the bearer token from the
	 * Configuration when it builds the request, and that Configuration is a
	 * process-wide singleton (Configuration::getDefaultConfiguration()), so any
	 * other API class constructed in this request has already re-pointed both the
	 * token and the host. Set both again, immediately before the call.
	 */
	protected function refreshApiConfig() {
		$minted = WPLE_eBayAccount::maybeMintToken( $this->wpl_account->id );
		if ( $minted ) {
			$this->wpl_account->oauth_token = $minted;
		}

		$this->api_config->setAccessToken( $this->wpl_account->oauth_token )
		                 ->setHost( $this->api_url );
	}


	/**
	 * @return false|\Swagger\Client\Model\HazardousMaterialDetailsResponse
	 * @throws Exception
	 */
	public function getHazardousMaterialsLabels() {
		WPLE()->initEC( $this->wpl_account->id );
		$this->refreshApiConfig();

		$api = new \Swagger\Client\Api\MarketplaceApi( new \GuzzleHttp\Client(), $this->api_config );

		try {
			$site = WPLE_eBaySite::getSite( $this->wpl_account->site_id );
			$resp = $api->getHazardousMaterialsLabels( $site->code );
		} catch ( Exception $e ) {
			return false;
		}
		return $resp;
	}

	/**
	 * @return false|\Swagger\Client\Model\ProductSafetyLabelsResponse
	 * @throws Exception
	 */
	public function getProductSafetyLabels() {
		WPLE()->initEC( $this->wpl_account->id );
		$this->refreshApiConfig();

		$api = new \Swagger\Client\Api\MarketplaceApi( new \GuzzleHttp\Client(), $this->api_config );

		try {
			$site = WPLE_eBaySite::getSite( $this->wpl_account->site_id );
			$resp = $api->getProductSafetyLabels( $site->code );
		} catch ( Exception $e ) {
			return false;
		}
		return $resp;
	}

}