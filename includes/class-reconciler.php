<?php
/**
 * Confirms donations against Bachs and applies refunds and disputes.
 *
 * Every route to a paid donation ends in confirm(), so a gift is confirmed once
 * however many webhooks, return visits, and background checks report it.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reconciler {
	const CRON_HOOK = 'bachs_donations_check';

	/** Minutes to wait before each background check of an unfinished donation. */
	const SCHEDULE = array( 5, 15, 60, 180, 720, 1440, 2880 );

	public static function register_hooks() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_interval' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function add_interval( $schedules ) {
		$schedules['bachs_donations_10min'] = array( 'interval' => 10 * MINUTE_IN_SECONDS, 'display' => __( 'Every 10 minutes', 'bachs-donations' ) );
		return $schedules;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'bachs_donations_10min', self::CRON_HOOK );
		}
	}

	/** Check unfinished donations whose webhook may have been lost. */
	public static function run() {
		foreach ( DonationsStore::due_for_check( 15 ) as $donation ) {
			$count = (int) $donation['check_count'] + 1;
			$next  = isset( self::SCHEDULE[ $count ] ) ? gmdate( 'Y-m-d H:i:s', time() + self::SCHEDULE[ $count ] * MINUTE_IN_SECONDS ) : null;
			// Book the next check first, so a crash cannot repeat this one forever.
			DonationsStore::schedule_check( $donation['id'], $next, $count );
			if ( 'unreachable' === self::refresh( $donation, true, 8 ) ) {
				break; // Bachs is down. The rest can wait for the next run.
			}
		}
		Monthly::recover();
		DonationsStore::prune_events();
	}

	/**
	 * Refresh an unfinished donation from Bachs.
	 *
	 * Return-page visits are throttled, so repeated visits cannot cause an
	 * unlimited number of API calls. Trusted callers pass $force.
	 *
	 * @param array $donation Donation row.
	 * @param bool  $force Skip the throttle.
	 * @param int   $timeout Request timeout in seconds.
	 * @return string Resulting status, "error", or "unreachable".
	 */
	public static function refresh( $donation, $force = false, $timeout = 20 ) {
		if ( ! is_array( $donation ) || empty( $donation['id'] ) || empty( $donation['checkout_id'] ) ) {
			return 'pending';
		}
		if ( DonationsStore::is_received( $donation['status'] ) || 'refunded' === $donation['status'] ) {
			return $donation['status'];
		}
		$throttle = 'bachs_donations_reconcile_' . absint( $donation['id'] );
		if ( ! $force && get_transient( $throttle ) ) {
			return (string) $donation['status'];
		}
		set_transient( $throttle, 1, 15 );

		try {
			$session = PaymentGateways::for_environment( $donation['environment'], $timeout )->retrieve_checkout_session( $donation['checkout_id'] );
		} catch ( ApiException $exception ) {
			return 0 === $exception->get_http_status() || $exception->get_http_status() >= 500 ? 'unreachable' : 'error';
		} catch ( \Throwable $exception ) {
			self::log( 'Checkout reconciliation failed.' );
			return 'error';
		}
		$session = isset( $session['data'] ) && is_array( $session['data'] ) ? $session['data'] : ( is_array( $session ) ? $session : array() );
		$charge  = isset( $session['charge'] ) && is_array( $session['charge'] ) ? $session['charge'] : array();
		$status  = strtolower( self::text( $session, 'status' ) );

		if ( self::is_paid( $session, $charge ) ) {
			// The checkout carries the price that was asked. The charge can be in
			// another currency when the donor's card is.
			$asked = self::text( $session, 'amount' ) && self::text( $session, 'currency' ) ? $session : $charge;
			if ( ! Money::same( self::text( $asked, 'amount' ), $donation['amount'] ) || strtoupper( self::text( $asked, 'currency' ) ) !== $donation['currency'] ) {
				self::log( 'A retrieved checkout did not match its stored donation amount or currency.' );
				return (string) $donation['status'];
			}
			$charge_id = self::text( $charge, 'id' );
			$charge_id = '' !== $charge_id ? $charge_id : self::text( $charge, 'payment_id' );
			$charge_id = '' !== $charge_id ? $charge_id : self::text( $charge, 'charge_id' );
			$received  = strtoupper( self::text( $charge, 'currency' ) ) === $donation['currency'] ? self::text( $charge, 'amount_paid' ) : '';
			if ( ! self::confirm( $donation, $charge_id, $received ) ) {
				return 'error';
			}
			$charge_status = strtolower( self::text( $charge, 'status' ) );
			if ( in_array( $charge_status, array( 'refunded', 'auto_refunded' ), true ) ) {
				DonationsStore::apply_refund( $donation['id'], null, true );
			} elseif ( 'partially_refunded' === $charge_status ) {
				DonationsStore::apply_refund( $donation['id'], null, false );
			}
			$latest = DonationsStore::find_by_id( $donation['id'] );
			return is_array( $latest ) ? (string) $latest['status'] : 'error';
		}
		if ( in_array( $status, array( 'expired', 'failed', 'canceled', 'cancelled' ), true ) ) {
			$status = 'expired' === $status ? 'expired' : 'failed';
			DonationsStore::set_status( $donation['id'], $status );
			return $status;
		}
		return (string) $donation['status'];
	}

	/**
	 * Mark a donation paid, and tell the rest of the site the first time.
	 *
	 * @param array  $donation Donation row.
	 * @param string $charge_id Provider charge ID.
	 * @param string $received Amount that arrived in the donation currency, when known.
	 * @return bool False when the database could not be updated.
	 */
	public static function confirm( $donation, $charge_id, $received = '' ) {
		$changed = DonationsStore::mark_paid( $donation['id'], $charge_id, Money::normalize( $received ) );
		if ( false === $changed ) {
			return false;
		}
		if ( $changed > 0 ) {
			/** Runs once when a gift is confirmed. */
			do_action( 'bachs_donations_confirmed', (int) $donation['id'] );
		}
		return true;
	}

	/**
	 * Take a refund off a donation.
	 *
	 * Bachs reports refunds in the settlement currency. When that is not the
	 * donation currency, only a full refund can be recorded exactly.
	 *
	 * @param array $donation Donation row.
	 * @param array $refund Refund ID and amount from the event.
	 * @return bool False when Bachs should send the event again.
	 */
	public static function refund( $donation, $refund ) {
		$claim = 'refund:' . $refund['id'];
		if ( ! DonationsStore::record_event_once( $claim ) ) {
			return true;
		}
		try {
			$payment = PaymentGateways::for_environment( $donation['environment'] )->retrieve_payment( $donation['charge_id'] );
			$payment = isset( $payment['data'] ) && is_array( $payment['data'] ) ? $payment['data'] : $payment;
		} catch ( \Throwable $exception ) {
			DonationsStore::forget_event( $claim );
			return false;
		}
		$full     = in_array( strtolower( self::text( $payment, 'status' ) ), array( 'refunded', 'auto_refunded' ), true );
		$settled  = strtoupper( self::text( $payment, 'settlement_currency' ) );
		$amount   = $settled === $donation['currency'] && is_numeric( $refund['amount'] ) ? round( (float) $refund['amount'], 2 ) : null;
		if ( false === DonationsStore::apply_refund( $donation['id'], $amount, $full ) ) {
			DonationsStore::forget_event( $claim );
			return false;
		}
		return true;
	}

	private static function is_paid( $session, $charge ) {
		$finished = 'completed' === strtolower( self::text( $session, 'status' ) ) || in_array( strtolower( self::text( $session, 'payment_status' ) ), array( 'paid', 'succeeded' ), true );
		return $finished && in_array( strtolower( self::text( $charge, 'status' ) ), array( 'succeeded', 'accepted', 'overpaid', 'refunded', 'partially_refunded', 'auto_refunded' ), true );
	}

	private static function text( $data, $key ) {
		return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? trim( (string) $data[ $key ] ) : '';
	}

	public static function log( $message ) {
		error_log( '[Bachs Donations] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
