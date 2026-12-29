<?php
/**
 * Small Bachs REST client using WordPress's HTTP API.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ApiClient {
	/** @var string */
	private $environment;

	/** @var string */
	private $api_key;

	/** @var int */
	private $timeout;

	public function __construct( $environment = '', $timeout = 20 ) {
		$this->environment = in_array( $environment, array( 'sandbox', 'live' ), true ) ? $environment : Settings::environment();
		$this->api_key     = Settings::api_key( $this->environment );
		$this->timeout     = $timeout;
	}

	/** Create a one-time, product-less donation checkout. */
	public function create_checkout_session( $payload, $idempotency_key ) {
		return $this->request( 'POST', '/v1/checkout-sessions', $payload, $idempotency_key );
	}

	/** Retrieve a checkout to reconcile an unconfirmed donation. */
	public function retrieve_checkout_session( $checkout_id ) {
		return $this->request( 'GET', '/v1/checkout-sessions/' . rawurlencode( $checkout_id ) );
	}

	/** Retrieve a payment by its charge ID. */
	public function retrieve_payment( $charge_id ) {
		return $this->request( 'GET', '/v1/payments/' . rawurlencode( $charge_id ) );
	}

	/** Read one payment. Used to prove that the key works. */
	public function test() {
		return $this->request( 'GET', '/v1/payments?limit=1' );
	}

	/** List completed payments, newest first. */
	public function list_payments( $offset = 0 ) {
		return $this->request( 'GET', '/v1/payments?status_filter=succeeded&limit=100&offset=' . absint( $offset ) );
	}

	public function create_product( $payload, $idempotency_key ) {
		return $this->request( 'POST', '/v1/products', $payload, $idempotency_key );
	}

	public function retrieve_product( $product_id ) {
		return $this->request( 'GET', '/v1/products/' . rawurlencode( $product_id ) );
	}

	public function list_subscriptions() {
		return $this->request( 'GET', '/v1/subscriptions?limit=1' );
	}

	public function retrieve_subscription( $subscription_id ) {
		return $this->request( 'GET', '/v1/subscriptions/' . rawurlencode( $subscription_id ) );
	}

	/** End a subscription at once, so the card is never charged again. */
	public function cancel_subscription( $subscription_id, $reason ) {
		return $this->request( 'DELETE', '/v1/subscriptions/' . rawurlencode( $subscription_id ), array( 'cancel_at_period_end' => false, 'reason' => substr( $reason, 0, 255 ) ) );
	}

	public function list_webhook_endpoints( $offset = 0 ) {
		return $this->request( 'GET', '/v1/webhooks/endpoints?limit=50&offset=' . absint( $offset ) );
	}

	/** Register a webhook endpoint. The answer carries its signing secret. */
	public function create_webhook_endpoint( $payload, $idempotency_key ) {
		return $this->request( 'POST', '/v1/webhooks/endpoints', $payload, $idempotency_key );
	}

	public function update_webhook_endpoint( $endpoint_id, $payload ) {
		return $this->request( 'PATCH', '/v1/webhooks/endpoints/' . rawurlencode( $endpoint_id ), $payload );
	}

	public function retrieve_webhook_secret( $endpoint_id ) {
		return $this->request( 'GET', '/v1/webhooks/endpoints/' . rawurlencode( $endpoint_id ) . '/secret' );
	}

	/** Send a request to one of the fixed Bachs API hosts. */
	private function request( $method, $path, $payload = null, $idempotency_key = '' ) {
		if ( ! in_array( $this->environment, array( 'sandbox', 'live' ), true ) ) {
			throw new ApiException( __( 'Bachs environment is not configured correctly.', 'bachs-donations' ) );
		}
		$prefix = 'live' === $this->environment ? 'sk_live_' : 'sk_sandbox_';
		if ( '' === $this->api_key || 0 !== strpos( $this->api_key, $prefix ) ) {
			throw new ApiException( __( 'The Bachs API key does not match the selected environment.', 'bachs-donations' ) );
		}
		if ( ! preg_match( '#^/v1/[A-Za-z0-9/_%-]+(\?[a-z0-9=&_]+)?$#', $path ) ) {
			throw new ApiException( __( 'The Bachs API path is invalid.', 'bachs-donations' ) );
		}

		$host = 'live' === $this->environment ? 'https://api.bachs.io' : 'https://sandbox-api.bachs.io';
		$args = array(
			'method'              => strtoupper( $method ),
			'timeout'             => $this->timeout,
			'redirection'         => 0,
			'limit_response_size' => 1048576,
			'sslverify'           => true,
			'headers'             => array(
				'Authorization' => 'Bearer ' . $this->api_key,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $payload ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body'] = wp_json_encode( $payload );
			if ( false === $args['body'] ) {
				throw new ApiException( __( 'The donation checkout could not be encoded.', 'bachs-donations' ) );
			}
		}
		if ( '' !== $idempotency_key ) {
			if ( strlen( $idempotency_key ) > 255 || preg_match( '/[\r\n]/', $idempotency_key ) ) {
				throw new ApiException( __( 'The Bachs idempotency key is invalid.', 'bachs-donations' ) );
			}
			$args['headers']['Idempotency-Key'] = $idempotency_key;
		}

		$response = wp_safe_remote_request( $host . $path, $args );
		if ( is_wp_error( $response ) ) {
			throw new ApiException( __( 'Bachs could not be reached. Please try again.', 'bachs-donations' ), 0, 'transport_error' );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			throw new ApiException( __( 'Bachs returned an unreadable response.', 'bachs-donations' ), $status, 'invalid_response' );
		}
		if ( $status < 200 || $status >= 300 ) {
			$error_code = isset( $body['error_code'] ) && is_scalar( $body['error_code'] ) ? sanitize_key( $body['error_code'] ) : 'api_error';
			throw new ApiException( self::explain( $status ), $status, $error_code );
		}
		return $body;
	}

	/** Say what staff can do about a refused request. */
	private static function explain( $status ) {
		if ( 401 === $status ) {
			return __( 'Bachs did not accept the API key. Copy it again from the Bachs Developer Portal.', 'bachs-donations' );
		}
		if ( 403 === $status ) {
			return __( 'The API key is missing a permission this needs. Add the scope in the Bachs Developer Portal.', 'bachs-donations' );
		}
		if ( 429 === $status || $status >= 500 ) {
			return __( 'Bachs is busy or unavailable. Try again in a minute.', 'bachs-donations' );
		}
		return sprintf( __( 'Bachs refused the request (HTTP %d).', 'bachs-donations' ), $status );
	}
}
