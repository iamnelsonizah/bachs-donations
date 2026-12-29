<?php
/**
 * Public REST route for signed Bachs donation events.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WebhookController {
	const ROUTE_NAMESPACE = 'bachs-donations/v1';
	const MAX_BODY_BYTES  = 1048576;

	/** Event types this plugin acts on. */
	const EVENTS = array( 'checkout.completed', 'checkout.expired', 'collection.succeeded', 'refund.paid', 'dispute.created', 'dispute.updated', 'dispute.won', 'dispute.lost', 'customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted', 'invoice.paid', 'invoice.payment_failed' );

	public static function register_hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	public static function register_route() {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/webhook',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'receive' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function receive( $request ) {
		$raw_body = $request->get_body();
		if ( strlen( $raw_body ) > self::MAX_BODY_BYTES ) {
			return self::error( 'payload_large', __( 'The webhook payload is too large.', 'bachs-donations' ), 413 );
		}
		$gateway = PaymentGateways::active();
		if ( ! $gateway->webhook_is_configured() ) {
			return self::error( 'webhook_unconfigured', __( 'The webhook signing secret is not configured.', 'bachs-donations' ), 503 );
		}
		$headers = array_map(
			static function ( $value ) {
				return is_array( $value ) ? implode( ',', $value ) : (string) $value;
			},
			$request->get_headers()
		);
		// WordPress stores header names with underscores.
		$headers = array_combine( array_map( static function ( $name ) { return str_replace( '_', '-', $name ); }, array_keys( $headers ) ), $headers );
		$event   = $gateway->parse_webhook( $raw_body, $headers );
		if ( ! is_array( $event ) || empty( $event['id'] ) || empty( $event['type'] ) ) {
			if ( ! empty( $headers['x-bachs-signature-v2'] ) || ! empty( $headers['x-bachs-signature'] ) ) {
				Connection::record_webhook( Settings::environment(), 'rejected' );
			}
			return self::error( 'bad_webhook', __( 'The webhook signature or event is invalid.', 'bachs-donations' ), 400 );
		}
		$environment = isset( $event['environment'] ) ? $event['environment'] : Settings::environment();
		Connection::record_webhook( $environment, 'verified' );

		if ( ! in_array( $event['type'], self::EVENTS, true ) || self::apply( $event, $environment ) ) {
			return new \WP_REST_Response( array( 'received' => true ), 200 );
		}
		// A 5xx answer makes Bachs send the event again later.
		return self::error( 'not_applied', __( 'The donation could not be updated.', 'bachs-donations' ), 500 );
	}

	/** Apply a verified event. Returns false when Bachs should send it again. */
	private static function apply( $event, $environment ) {
		if ( ! empty( $event['data'] ) && is_array( $event['data'] ) ) {
			if ( 0 === strpos( $event['type'], 'customer.subscription.' ) ) {
				return Monthly::subscription_event( $event['data'], $environment );
			}
			if ( 0 === strpos( $event['type'], 'invoice.' ) ) {
				return Monthly::invoice_event( $event['type'], $event['data'], $environment );
			}
		}
		$donation  = self::find_donation( $event );
		$charge_id = isset( $event['charge_id'] ) && is_scalar( $event['charge_id'] ) ? (string) $event['charge_id'] : '';
		if ( self::is_later_payment( $event, $donation, $charge_id, $environment ) ) {
			// A later payment of a monthly gift. Bachs knows which one.
			if ( ! Monthly::record_charge( $charge_id, $environment ) ) {
				return false;
			}
			$donation = DonationsStore::find_by_charge_id( $charge_id );
			if ( ! empty( $event['paid'] ) ) {
				return true;
			}
		}
		// A Sandbox event must never change a Live donation, or the reverse.
		if ( ! $donation || $donation['environment'] !== $environment ) {
			return true;
		}
		if ( 'checkout.expired' === $event['type'] ) {
			return false !== DonationsStore::set_status( $donation['id'], 'expired' );
		}
		if ( 'refund.paid' === $event['type'] ) {
			return empty( $event['refund']['id'] ) || Reconciler::refund( $donation, $event['refund'] );
		}
		if ( 0 === strpos( $event['type'], 'dispute.' ) ) {
			$states = array( 'dispute.won' => 'won', 'dispute.lost' => 'lost' );
			$state  = isset( $states[ $event['type'] ] ) ? $states[ $event['type'] ] : 'open';
			$result = DonationsStore::set_dispute( $donation['id'], $state );
			if ( $result && 'dispute.created' === $event['type'] ) {
				do_action( 'bachs_donations_disputed', (int) $donation['id'] );
			}
			return false !== $result;
		}
		if ( empty( $event['paid'] ) ) {
			return true;
		}
		$matches = Money::same( isset( $event['amount'] ) ? $event['amount'] : '', $donation['amount'] ) && isset( $event['currency'] ) && strtoupper( (string) $event['currency'] ) === $donation['currency'];
		if ( $matches && empty( $event['check'] ) ) {
			return Reconciler::confirm( $donation, isset( $event['charge_id'] ) ? (string) $event['charge_id'] : '', isset( $event['received'] ) ? $event['received'] : '' );
		}
		// The donor paid in another currency, or an unusual amount. Ask Bachs which
		// price was on the checkout before trusting it.
		return ! in_array( Reconciler::refresh( $donation, true ), array( 'error', 'unreachable' ), true );
	}

	/** Whether an event is about a payment after the first one of a monthly gift. */
	private static function is_later_payment( $event, $donation, $charge_id, $environment ) {
		if ( '' === $charge_id || 'checkout.expired' === $event['type'] ) {
			return false;
		}
		if ( $donation ) {
			return 'month' === $donation['frequency'] && '' !== $donation['charge_id'] && $charge_id !== $donation['charge_id'] && ! DonationsStore::find_by_charge_id( $charge_id );
		}
		if ( 0 === strpos( $event['type'], 'refund.' ) || 0 === strpos( $event['type'], 'dispute.' ) ) {
			return (bool) get_option( Monthly::OPTION );
		}
		return ! empty( $event['customer_id'] ) && MonthlyStore::has_customer( $event['customer_id'], $environment );
	}

	private static function find_donation( $event ) {
		// Refunds and disputes are about one payment, whatever started it.
		if ( 0 === strpos( $event['type'], 'refund.' ) || 0 === strpos( $event['type'], 'dispute.' ) ) {
			$donation = ! empty( $event['charge_id'] ) && is_scalar( $event['charge_id'] ) ? DonationsStore::find_by_charge_id( (string) $event['charge_id'] ) : null;
			if ( $donation ) {
				return $donation;
			}
		}
		$reference = isset( $event['reference'] ) && is_scalar( $event['reference'] ) ? sanitize_text_field( (string) $event['reference'] ) : '';
		if ( 0 === strpos( $reference, 'don-' ) ) {
			return DonationsStore::find_by_reference( $reference );
		}
		if ( ! empty( $event['checkout_id'] ) && is_scalar( $event['checkout_id'] ) ) {
			return DonationsStore::find_by_checkout_id( (string) $event['checkout_id'] );
		}
		if ( ! empty( $event['donation_id'] ) ) {
			return DonationsStore::find_by_id( absint( $event['donation_id'] ) );
		}
		return ! empty( $event['charge_id'] ) && is_scalar( $event['charge_id'] ) ? DonationsStore::find_by_charge_id( (string) $event['charge_id'] ) : null;
	}

	private static function error( $code, $message, $status ) {
		return new \WP_Error( 'bachs_donations_' . $code, $message, array( 'status' => $status ) );
	}
}
