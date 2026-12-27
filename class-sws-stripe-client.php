<?php
/**
 * SWS_Stripe_Client — minimal wrapper around the Stripe REST API using
 * wp_remote_request (no SDK/Composer dependency needed for this scope).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SWS_Stripe_Client {

	/** @var string */
	private $api_key;

	const API_BASE = 'https://api.stripe.com/v1';

	public function __construct( $api_key ) {
		$this->api_key = $api_key;
	}

	/**
	 * Fetch ALL active Stripe products, each with its default_price expanded,
	 * following pagination until exhausted.
	 *
	 * IMPORTANT: unlike the first version of this method, an API error is
	 * NOT swallowed into "return whatever we got so far" — a failure on
	 * ANY page aborts the whole fetch and returns a WP_Error. The caller
	 * (SWS_Sync::run()) must treat that as "do nothing this run", never as
	 * "the shop genuinely has fewer products now". Returning a partial/empty
	 * list on a transient API error previously caused every synced product
	 * to get auto-archived, which is far worse than skipping a sync cycle.
	 *
	 * @return array|WP_Error List of Stripe product objects, or a WP_Error.
	 */
	public function list_active_products() {
		$products       = array();
		$starting_after = null;

		do {
			$query = array(
				'active'   => 'true',
				'limit'    => 100,
				'expand[]' => 'data.default_price',
			);
			if ( $starting_after ) {
				$query['starting_after'] = $starting_after;
			}

			$response = $this->request( 'GET', '/products', $query );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			if ( empty( $response['data'] ) ) {
				break;
			}

			foreach ( $response['data'] as $product ) {
				$products[] = $product;
			}

			$has_more       = ! empty( $response['has_more'] );
			$starting_after = $has_more ? end( $response['data'] )['id'] : null;
		} while ( $has_more );

		return $products;
	}

	/**
	 * Create a Payment Link for a given price ID. Idempotent: calling this
	 * twice for the SAME price always returns the SAME Payment Link object
	 * (via a deterministic Idempotency-Key derived from the price id),
	 * instead of creating a second, duplicate link on a retried request.
	 *
	 * @param string $price_id
	 * @return array|WP_Error Stripe Payment Link object, or WP_Error.
	 */
	public function create_payment_link( $price_id ) {
		return $this->request(
			'POST',
			'/payment_links',
			array(
				'line_items' => array(
					array(
						'price'    => $price_id,
						'quantity' => 1,
					),
				),
			),
			array(
				'Idempotency-Key' => 'sws_payment_link_' . md5( $price_id ),
			)
		);
	}

	/**
	 * Deactivate a Payment Link (used when a product's price changes — the
	 * OLD link must stop accepting payments at the OLD price, otherwise a
	 * customer with a bookmarked/shared old link keeps buying at a stale
	 * price indefinitely).
	 *
	 * @param string $payment_link_id
	 * @return array|WP_Error
	 */
	public function deactivate_payment_link( $payment_link_id ) {
		return $this->request(
			'POST',
			'/payment_links/' . rawurlencode( $payment_link_id ),
			array( 'active' => 'false' )
		);
	}

	/**
	 * Reactivate a previously deactivated Payment Link — used when a
	 * product's price reverts to a value it had before (A -> B -> A),
	 * instead of calling create_payment_link() again (which, within
	 * Stripe's ~24h idempotency-key cache window, would just return the
	 * OLD, still-deactivated link object instead of a usable new one).
	 *
	 * @param string $payment_link_id
	 * @return array|WP_Error
	 */
	public function reactivate_payment_link( $payment_link_id ) {
		return $this->request(
			'POST',
			'/payment_links/' . rawurlencode( $payment_link_id ),
			array( 'active' => 'true' )
		);
	}

	/**
	 * Max attempts for a request that hits a retryable error (429 / 5xx).
	 */
	const MAX_RETRIES = 4;

	private function request( $method, $path, $params = array(), $extra_headers = array() ) {
		$url = self::API_BASE . $path;

		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array_merge(
				array( 'Authorization' => 'Bearer ' . $this->api_key ),
				$extra_headers
			),
		);

		if ( 'GET' === $method ) {
			$url = add_query_arg( $params, $url );
		} else {
			$args['body'] = $this->to_form_params( $params );
		}

		$attempt = 0;
		while ( true ) {
			$attempt++;
			$response = wp_remote_request( $url, $args );

			if ( is_wp_error( $response ) ) {
				// Network-level failure (timeout, DNS, ...) — also retryable.
				if ( $attempt <= self::MAX_RETRIES ) {
					$this->backoff_sleep( $attempt );
					continue;
				}
				return $response;
			}

			$code = wp_remote_retrieve_response_code( $response );

			// 429 (rate limited) and 5xx (Stripe-side transient error) are
			// worth retrying with exponential backoff; anything else (4xx
			// client errors like bad request/auth) is not — retrying the
			// same malformed/unauthorized request will just fail again.
			$retryable = 429 === $code || $code >= 500;
			if ( $retryable && $attempt <= self::MAX_RETRIES ) {
				$this->backoff_sleep( $attempt, $response );
				continue;
			}

			$body = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( $code < 200 || $code >= 300 ) {
				$message = isset( $body['error']['message'] ) ? $body['error']['message'] : 'Unknown Stripe API error';
				return new WP_Error( 'stripe_api_error', $message, array( 'status' => $code ) );
			}

			return $body;
		}
	}

	/**
	 * Exponential backoff with jitter. Honors Stripe's `Retry-After` header
	 * when present (common on 429s), otherwise doubles each attempt
	 * starting at 1s, capped at 20s.
	 *
	 * @param int        $attempt
	 * @param array|null $response wp_remote_request() result, if any.
	 */
	private function backoff_sleep( $attempt, $response = null ) {
		$retry_after = $response ? wp_remote_retrieve_header( $response, 'retry-after' ) : null;
		$seconds     = $retry_after ? (float) $retry_after : min( 20, pow( 2, $attempt - 1 ) );
		$seconds    += wp_rand( 0, 1000 ) / 1000; // jitter, avoid thundering herd
		usleep( (int) ( $seconds * 1000000 ) );
	}

	/**
	 * Flatten a nested PHP array into Stripe's expected bracket-notation
	 * form-encoded body, e.g. line_items[0][price]=price_123.
	 *
	 * @param array  $params
	 * @param string $prefix
	 * @return string
	 */
	private function to_form_params( $params, $prefix = '' ) {
		$pairs = array();
		foreach ( $params as $key => $value ) {
			$form_key = $prefix ? $prefix . '[' . $key . ']' : $key;
			if ( is_array( $value ) ) {
				$pairs[] = $this->to_form_params( $value, $form_key );
			} else {
				$pairs[] = urlencode( $form_key ) . '=' . urlencode( $value );
			}
		}
		return implode( '&', $pairs );
	}
}
