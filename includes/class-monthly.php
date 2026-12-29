<?php
/**
 * Monthly gifts: setup, payments, recovery, and stopping.
 *
 * Bachs runs the schedule and charges the card. Every payment is recorded as a
 * donation whose reference comes from the Bachs invoice, so it is counted once
 * however many events and checks report it.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Monthly {
	const OPTION = 'bachs_donations_products';

	/** A first invoice opens with the checkout. A renewal opens weeks later. */
	const FIRST_INVOICE_DAYS = 20;

	/* ---------- Setup ---------- */

	/** Whether donors can start monthly gifts in the current mode. */
	public static function is_ready() {
		return PaymentGateways::active() instanceof BachsGateway && Settings::is_configured() && in_array( 'USD', Settings::enabled_currencies(), true ) && '' !== self::product_id();
	}

	/** Return the Bachs product that monthly gifts use, or an empty string. */
	public static function product_id() {
		$products = get_option( self::OPTION, array() );
		$product  = isset( $products[ Settings::environment() ] ) ? $products[ Settings::environment() ] : array();
		// A new API key can belong to another Bachs account, which has other products.
		return isset( $product['id'], $product['key'] ) && Connection::fingerprint() === $product['key'] ? $product['id'] : '';
	}

	/** Create the recurring product, or keep the one already in this Bachs account. */
	public static function set_up( $client ) {
		$environment = Settings::environment();
		$client->list_subscriptions(); // Fails early when the key cannot see monthly gifts.
		$products = get_option( self::OPTION, array() );
		$products = is_array( $products ) ? $products : array();
		$id       = isset( $products[ $environment ]['id'] ) ? $products[ $environment ]['id'] : '';
		if ( '' !== $id ) {
			try {
				$product = $client->retrieve_product( $id );
				$id      = isset( $product['status'], $product['billing_cycle']['interval'] ) && 'active' === $product['status'] && 'month' === $product['billing_cycle']['interval'] ? $id : '';
			} catch ( ApiException $exception ) {
				if ( 404 !== $exception->get_http_status() ) {
					throw $exception;
				}
				$id = '';
			}
		}
		if ( '' === $id ) {
			$product = $client->create_product(
				array(
					/* translators: %s: site name */
					'name'          => sprintf( __( 'Monthly gift to %s', 'bachs-donations' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
					// Each checkout replaces this price with the amount the donor chose.
					'price'         => array( 'currency' => 'USD', 'price_type' => 'fixed', 'amount' => '1.00' ),
					'billing_cycle' => array( 'interval' => 'month', 'frequency' => 1 ),
					'metadata'      => array( 'integration' => 'wordpress-donations' ),
				),
				'bachs-donations-product-' . wp_generate_uuid4()
			);
			$id = self::text( $product, 'id' );
			if ( '' === $id ) {
				throw new \RuntimeException( __( 'Bachs did not return a product.', 'bachs-donations' ) );
			}
		}
		$products[ $environment ] = array( 'id' => $id, 'key' => Connection::fingerprint() );
		update_option( self::OPTION, $products );
	}

	/** Turn a one-time checkout request into a monthly one. */
	public static function checkout_payload( $payload, $reference ) {
		$amount = $payload['pricing']['amount'];
		unset( $payload['pricing'] );
		$payload['product_cart']     = array( array( 'product_id' => self::product_id(), 'quantity' => 1, 'pricing' => array( 'price_type' => 'fixed', 'amount' => $amount ) ) );
		$payload['billing_currency'] = 'USD';
		// Bachs copies this onto the subscription, which is how we recognize it.
		$payload['metadata']['donation_reference'] = $reference;
		return $payload;
	}

	/* ---------- News from Bachs. These return false when Bachs should send it again. ---------- */

	/** Handle customer.subscription.created, updated, and deleted. */
	public static function subscription_event( $data, $environment ) {
		$id = self::text( $data, 'subscription_id' );
		if ( '' === $id || ( ! MonthlyStore::find_by_subscription( $id ) && ! self::starting_donation( $data, $environment ) ) ) {
			return true; // Another product on the same Bachs account.
		}
		// Events can arrive in any order, so read the state as it is now.
		$result = self::sync( $id, $environment );
		return 'unreachable' !== $result && ( 'error' !== $result || self::save( $id, $data, $environment ) );
	}

	/** Handle invoice.paid and invoice.payment_failed. */
	public static function invoice_event( $type, $invoice, $environment ) {
		$subscription_id = isset( $invoice['subscription'] ) && is_array( $invoice['subscription'] ) ? self::text( $invoice['subscription'], 'subscription_id' ) : '';
		if ( '' === $subscription_id ) {
			return true;
		}
		$plan = self::plan( $subscription_id, $environment );
		if ( ! is_array( $plan ) ) {
			return 'unreachable' !== $plan;
		}
		if ( 'invoice.payment_failed' === $type ) {
			return 'unreachable' !== self::sync( $subscription_id, $environment );
		}
		$charge    = isset( $invoice['charge'] ) && is_array( $invoice['charge'] ) ? $invoice['charge'] : array();
		$charge_id = '';
		foreach ( array( 'id', 'charge_id', 'payment_id' ) as $key ) {
			$charge_id = '' !== $charge_id ? $charge_id : self::text( $charge, $key );
		}
		$opened = strtotime( self::text( $invoice, 'created_at' ) );
		$opened = $opened ? $opened : strtotime( self::text( $invoice, 'period_start' ) );
		if ( ! $opened || $opened < strtotime( $plan['created_at'] . ' UTC' ) + self::FIRST_INVOICE_DAYS * DAY_IN_SECONDS ) {
			return true; // The first payment. It confirms the donation that started the gift.
		}
		if ( ! self::record( $plan, self::text( $invoice, 'invoice_id' ), self::text( $invoice, 'amount_paid' ), self::text( $invoice, 'currency' ), $charge_id, time() ) ) {
			return false;
		}
		self::sync( $subscription_id, $environment ); // For the next payment date. Not worth a retry.
		return true;
	}

	/** Look up a payment and record it when it belongs to a monthly gift. */
	public static function record_charge( $charge_id, $environment ) {
		try {
			$payment = self::data( ( new ApiClient( $environment ) )->retrieve_payment( $charge_id ) );
		} catch ( ApiException $exception ) {
			return ! self::is_temporary( $exception );
		}
		return self::record_payment( $payment, $charge_id, $environment );
	}

	private static function record_payment( $payment, $charge_id, $environment ) {
		$subscription_id = self::text( $payment, 'subscription_id' );
		$invoice         = isset( $payment['invoice'] ) && is_array( $payment['invoice'] ) ? $payment['invoice'] : array();
		$status          = strtolower( self::text( $payment, 'status' ) );
		if ( '' === $subscription_id || 'subscription_create' === self::text( $payment, 'billing_reason' ) || ! in_array( $status, array( 'succeeded', 'accepted', 'overpaid', 'refunded', 'partially_refunded', 'auto_refunded' ), true ) ) {
			return true;
		}
		$plan = self::plan( $subscription_id, $environment );
		if ( ! is_array( $plan ) ) {
			return 'unreachable' !== $plan;
		}
		$paid = self::text( $payment, 'amount_paid' );
		$date = strtotime( self::text( $payment, 'completed_at' ) );
		if ( ! self::record( $plan, self::text( $invoice, 'invoice_id' ), '' !== $paid ? $paid : self::text( $payment, 'amount' ), self::text( $payment, 'currency' ), $charge_id, $date ? $date : time() ) ) {
			return false;
		}
		if ( in_array( $status, array( 'refunded', 'auto_refunded' ), true ) ) {
			$donation = DonationsStore::find_by_charge_id( $charge_id );
			return ! $donation || false !== DonationsStore::apply_refund( $donation['id'], null, true );
		}
		return true;
	}

	/** Add one monthly payment to the donations, once per invoice. */
	private static function record( $plan, $invoice_id, $amount, $currency, $charge_id, $paid_at ) {
		$amount = Money::normalize( $amount );
		if ( '' === $invoice_id || false === $amount ) {
			return true; // Nothing was paid.
		}
		if ( strtoupper( $currency ) !== $plan['currency'] ) {
			$amount = Money::normalize( $plan['amount'] ); // The card was charged in another currency.
		}
		$donation_id = DonationsStore::add_renewal( $plan, 'don-' . $invoice_id, $amount, $charge_id, $paid_at );
		if ( false === $donation_id ) {
			return false;
		}
		if ( $donation_id > 0 ) {
			do_action( 'bachs_donations_confirmed', $donation_id );
		}
		return true;
	}

	/* ---------- State ---------- */

	/**
	 * Return a monthly gift by its Bachs ID, reading it from Bachs when it is new here.
	 *
	 * @return array|string|null Row, "unreachable", or null when it is not ours.
	 */
	private static function plan( $subscription_id, $environment ) {
		$plan = MonthlyStore::find_by_subscription( $subscription_id );
		if ( $plan ) {
			return $plan['environment'] === $environment ? $plan : null;
		}
		// The same Bachs account can sell other subscriptions. Remember those.
		$other = 'bachs_donations_other_' . md5( $subscription_id );
		if ( get_transient( $other ) ) {
			return null;
		}
		$result = self::sync( $subscription_id, $environment );
		if ( 'other' === $result ) {
			set_transient( $other, 1, WEEK_IN_SECONDS );
		}
		return 'unreachable' === $result ? $result : MonthlyStore::find_by_subscription( $subscription_id );
	}

	/** Read a monthly gift from Bachs. Returns ok, other, error, or unreachable. */
	public static function sync( $subscription_id, $environment, $timeout = 20 ) {
		try {
			$data = self::data( ( new ApiClient( $environment, $timeout ) )->retrieve_subscription( $subscription_id ) );
		} catch ( ApiException $exception ) {
			return self::is_temporary( $exception ) ? 'unreachable' : 'error';
		}
		if ( ! MonthlyStore::find_by_subscription( $subscription_id ) && ! self::starting_donation( $data, $environment ) ) {
			return 'other';
		}
		return self::save( $subscription_id, $data, $environment ) ? 'ok' : 'unreachable';
	}

	/** Find the donation that started a subscription, from the metadata we sent. */
	private static function starting_donation( $data, $environment ) {
		$reference = isset( $data['metadata'] ) && is_array( $data['metadata'] ) ? self::text( $data['metadata'], 'donation_reference' ) : '';
		$donation  = '' !== $reference ? DonationsStore::find_by_reference( $reference ) : null;
		return $donation && $donation['environment'] === $environment && 'month' === $donation['frequency'] ? $donation : null;
	}

	private static function save( $subscription_id, $data, $environment ) {
		$plan     = MonthlyStore::find_by_subscription( $subscription_id );
		$donation = $plan ? DonationsStore::find_by_id( $plan['donation_id'] ) : self::starting_donation( $data, $environment );
		$status   = strtolower( self::text( $data, 'status' ) );
		$amount   = Money::normalize( self::text( $data, 'amount' ) );
		if ( ! $donation || $donation['environment'] !== $environment || ! in_array( $status, array_merge( MonthlyStore::RUNNING, array( 'canceled' ) ), true ) ) {
			return true;
		}
		$next  = strtotime( self::text( $data, 'next_billed_at' ) );
		$saved = MonthlyStore::save(
			$subscription_id,
			$donation,
			array(
				'customer_id'        => isset( $data['customer'] ) && is_array( $data['customer'] ) ? self::text( $data['customer'], 'customer_id' ) : '',
				'currency'           => $donation['currency'],
				'amount'             => $amount ? $amount : $donation['amount'],
				'status'             => $status,
				'ends_at_period_end' => empty( $data['cancel_at_period_end'] ) ? 0 : 1,
				'next_billed_at'     => $next ? gmdate( 'Y-m-d H:i:s', $next ) : '',
			)
		);
		$row = MonthlyStore::find_by_subscription( $subscription_id );
		if ( ! $saved || ! $row ) {
			return false;
		}
		DonationsStore::set_plan( $donation['id'], $row['id'] );
		if ( 'canceled' === $row['status'] && DonationsStore::record_event_once( 'plan-ended:' . $row['id'] ) ) {
			/** Runs once when a monthly gift ends for good. */
			do_action( 'bachs_donations_monthly_ended', (int) $row['id'] );
		}
		return true;
	}

	/** Connect a first payment to its monthly gift, for when the event was lost. */
	public static function link( $donation, $timeout = 20 ) {
		if ( 'month' !== $donation['frequency'] || (int) $donation['plan_id'] || '' === $donation['charge_id'] ) {
			return $donation;
		}
		try {
			$payment = self::data( ( new ApiClient( $donation['environment'], $timeout ) )->retrieve_payment( $donation['charge_id'] ) );
			$id      = self::text( $payment, 'subscription_id' );
			if ( '' !== $id ) {
				self::sync( $id, $donation['environment'], $timeout );
			}
		} catch ( ApiException $exception ) {
			return $donation;
		}
		return DonationsStore::find_by_id( $donation['id'] );
	}

	/** Find monthly gifts and payments whose events never arrived. */
	public static function recover() {
		foreach ( DonationsStore::unlinked_monthly( 5 ) as $donation ) {
			self::link( $donation, 8 );
		}
		foreach ( MonthlyStore::overdue( 5 ) as $plan ) {
			MonthlyStore::touch( $plan['id'] );
			$last = self::sync( $plan['subscription_id'], $plan['environment'], 8 );
			if ( 'unreachable' === $last || ! self::find_missed_payments( $plan ) ) {
				return; // Bachs is down. The rest can wait.
			}
		}
	}

	/** Look through recent payments for one that belongs to this gift. */
	private static function find_missed_payments( $plan ) {
		$since  = strtotime( $plan['next_billed_at'] . ' UTC' ) - DAY_IN_SECONDS;
		$client = new ApiClient( $plan['environment'], 8 );
		try {
			for ( $offset = 0; $offset < 500; $offset += 100 ) {
				$page  = $client->list_payments( $offset );
				$items = isset( $page['items'] ) && is_array( $page['items'] ) ? $page['items'] : array();
				foreach ( $items as $item ) {
					$date = strtotime( self::text( $item, 'transaction_date' ) );
					if ( $date && $date < $since ) {
						return true; // Newest first, so the rest is older.
					}
					$id = self::text( $item, 'id' );
					if ( '' === $id || 0 !== strcasecmp( self::text( $item, 'customer_email' ), $plan['donor_email'] ) || DonationsStore::find_by_charge_id( $id ) ) {
						continue;
					}
					$payment = self::data( $client->retrieve_payment( $id ) );
					if ( self::text( $payment, 'subscription_id' ) === $plan['subscription_id'] ) {
						self::record_payment( $payment, $id, $plan['environment'] );
					}
				}
				if ( count( $items ) < 100 ) {
					break;
				}
			}
		} catch ( ApiException $exception ) {
			return ! self::is_temporary( $exception );
		}
		return true;
	}

	/**
	 * Stop a monthly gift now. Earlier payments stay as they are.
	 *
	 * @param array  $plan Monthly gift row.
	 * @param string $reason Short note kept in Bachs.
	 * @return bool Whether Bachs confirmed that it ended.
	 */
	public static function stop( $plan, $reason ) {
		if ( 'canceled' === $plan['status'] ) {
			return true;
		}
		try {
			( new ApiClient( $plan['environment'] ) )->cancel_subscription( $plan['subscription_id'], $reason );
		} catch ( ApiException $exception ) {
			Reconciler::log( 'A monthly gift could not be stopped (' . $exception->get_error_code() . ').' );
		}
		// Ask Bachs instead of assuming: a timeout can still have worked.
		self::sync( $plan['subscription_id'], $plan['environment'] );
		$plan = MonthlyStore::find( $plan['id'] );
		return $plan && 'canceled' === $plan['status'];
	}

	private static function is_temporary( $exception ) {
		$status = $exception->get_http_status();
		return 0 === $status || 429 === $status || $status >= 500;
	}

	private static function data( $answer ) {
		return isset( $answer['data'] ) && is_array( $answer['data'] ) ? $answer['data'] : ( is_array( $answer ) ? $answer : array() );
	}

	private static function text( $data, $key ) {
		return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? trim( (string) $data[ $key ] ) : '';
	}
}
