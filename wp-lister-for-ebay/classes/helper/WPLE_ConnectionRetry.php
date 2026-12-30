<?php
/**
 * WPLE_ConnectionRetry - sends a listing again after the connection to eBay failed (#78528).
 *
 * Listings with a stored error are left out of the automatic queue, because eBay would only repeat
 * the same error. A connection error is different: eBay never saw the request, and the stock on eBay
 * stays wrong until somebody revises by hand. These listings are retried with a growing delay.
 *
 * The state lives in the listing's last_errors, next to the error it belongs to:
 *   retry => count (attempts so far), next (timestamp), stock (true: send price and quantity only)
 * so a success or a real eBay error clears it without any extra code.
 */
class WPLE_ConnectionRetry {

	// cURL: DNS, connect, timeout, TLS handshake, certificate (51, 60), CA bundle
	const CURL_CODES = '6|7|28|35|51|60|77';

	// 15 min, 1 h, 6 h, then daily
	static function delay( $count ) {
		$delays = array( 1 => 900, 2 => 3600, 3 => 21600 );
		return $delays[ max( 1, (int) $count ) ] ?? 86400;
	}

	// true if the one and only error is a failed connection
	static function isConnectionError( $errors, $warnings = array() ) {
		if ( ! is_array( $errors ) || count( $errors ) !== 1 || ! empty( $warnings ) ) return false;
		$error = reset( $errors );
		return is_object( $error ) && (int) $error->ErrorCode === 80001
			&& preg_match( '/^curl_error (' . self::CURL_CODES . ') /', (string) $error->LongMessage );
	}

	private static function read( $id ) {
		global $wpdb;
		$data = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT last_errors FROM {$wpdb->prefix}ebay_auctions WHERE id = %d", $id ) ) );
		return is_array( $data ) ? $data : array();
	}

	// called before last_errors is stored: a first connection error starts the clock, a repeated one keeps it
	static function addState( $id, $data ) {
		if ( ! self::isConnectionError( $data['errors'], $data['warnings'] ) ) return $data;
		$stored        = self::read( $id );
		$data['retry'] = $stored['retry'] ?? array( 'count' => 1, 'next' => time() + self::delay( 1 ), 'stock' => false );
		return $data;
	}

	// the retries of an order are used up: keep trying to send the stock. False if eBay itself refused.
	static function handOver( $id ) {
		$data = self::read( $id );
		if ( ! self::isConnectionError( $data['errors'] ?? null, $data['warnings'] ?? null ) ) return false;
		$data['retry'] = array( 'count' => 1, 'next' => time() + self::delay( 1 ), 'stock' => true );
		ListingsModel::updateListing( $id, array( 'last_errors' => serialize( $data ) ) );
		return true;
	}

	// listings that are due, longest waiting first. Errors stored by older versions have no state and are due at once.
	static function getDue( $limit, $background_revisions ) {
		global $wpdb;
		$next  = "CAST( SUBSTRING_INDEX( last_errors, 's:4:\"next\";i:', -1 ) AS UNSIGNED )";
		$stock = "( status IN ('published','changed') AND last_errors LIKE '%%s:5:\"stock\";b:1;%%' )";
		$where = $background_revisions ? "( status = 'changed' OR $stock )" : $stock;
		return $wpdb->get_results( $wpdb->prepare( "
			SELECT id, account_id, status
			FROM {$wpdb->prefix}ebay_auctions
			WHERE $where
			  AND last_errors LIKE %s
			  AND last_errors REGEXP %s
			  AND $next <= %d
			ORDER BY $next, id
			LIMIT %d", '%"ErrorCode";i:80001;%', '"curl_error (' . self::CURL_CODES . ') ', time(), $limit ), ARRAY_A );
	}

	// called by the cron job
	static function queueDue() {
		$background = (bool) get_option( 'wplister_background_revisions', 0 );
		$limit      = max( 0, (int) apply_filters( 'wple_connection_retry_per_run', 50 ) );

		foreach ( (array) self::getDue( $limit, $background ) as $listing ) {
			$id   = (int) $listing['id'];
			$data = self::read( $id );

			// set the next date now, so a listing that never gets as far as eBay can not block the others
			$count         = (int) ( $data['retry']['count'] ?? 0 ) + 1;
			$data['retry'] = array( 'count' => $count, 'next' => time() + self::delay( $count ), 'stock' => ! empty( $data['retry']['stock'] ) );
			ListingsModel::updateListing( $id, array( 'last_errors' => serialize( $data ) ) );

			// "No automatic updates" keeps edits back, but stock after a sale is sent for these listings too
			$stock_only = $data['retry']['stock'] && wple_listing_excluded_from_auto_updates( $id );
			if ( $background && $listing['status'] === 'changed' && ! $stock_only ) {
				wple_async_revise_listing( $id );
			} else {
				wple_schedule_revise_inventory( $id, $listing['account_id'] );
			}
		}
	}

} // class WPLE_ConnectionRetry
