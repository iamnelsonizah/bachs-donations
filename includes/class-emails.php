<?php
/**
 * Thank-you emails to donors and gift alerts to staff. Both start switched off.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Emails {
	const HOOK       = 'bachs_donations_send_emails';
	const LINKS_HOOK = 'bachs_donations_send_links';

	const RECEIPTS_HOOK = 'bachs_donations_send_receipts';

	public static function register_hooks() {
		add_action( 'bachs_donations_confirmed', array( __CLASS__, 'queue_confirmed' ) );
		add_action( 'bachs_donations_disputed', array( __CLASS__, 'queue_disputed' ) );
		add_action( 'bachs_donations_monthly_ended', array( __CLASS__, 'queue_ended' ) );
		add_action( self::HOOK, array( __CLASS__, 'send' ), 10, 2 );
		add_action( self::LINKS_HOOK, array( __CLASS__, 'send_links' ) );
		add_action( self::RECEIPTS_HOOK, array( __CLASS__, 'send_receipts' ) );
	}

	public static function queue_confirmed( $donation_id ) {
		self::queue( $donation_id, 'confirmed' );
	}

	public static function queue_disputed( $donation_id ) {
		self::queue( $donation_id, 'disputed' );
	}

	public static function queue_ended( $plan_id ) {
		wp_schedule_single_event( time(), self::HOOK, array( (int) $plan_id, 'ended' ) );
	}

	/** Send in the background, so a slow mail server cannot delay a webhook. */
	private static function queue( $donation_id, $type ) {
		$donation = DonationsStore::find_by_id( $donation_id );
		$starts   = 'confirmed' === $type && $donation && 'month' === $donation['frequency'];
		if ( $starts || Settings::email( 'donor_email' ) || Settings::email( 'staff_email' ) ) {
			wp_schedule_single_event( time(), self::HOOK, array( (int) $donation_id, $type ) );
		}
	}

	public static function send( $donation_id, $type ) {
		if ( 'ended' === $type ) {
			self::send_ended( MonthlyStore::find( $donation_id ) );
			return;
		}
		$donation = DonationsStore::find_by_id( $donation_id );
		if ( ! is_array( $donation ) ) {
			return;
		}
		$starts = 'month' === $donation['frequency'];
		if ( 'confirmed' === $type && $starts ) {
			$donation = Monthly::link( $donation );
		}
		if ( 'confirmed' === $type && ( $starts || Settings::email( 'donor_email' ) ) && is_email( $donation['donor_email'] ) && DonationsStore::is_received( $donation['status'] ) && DonationsStore::record_event_once( 'mail:donor:' . $donation['id'] ) ) {
			self::thank_donor( $donation );
		}
		// Staff hear about a monthly gift when it starts and ends, not every month.
		if ( Settings::email( 'staff_email' ) && ! ( 'confirmed' === $type && 'renewal' === $donation['frequency'] ) && DonationsStore::record_event_once( 'mail:' . $type . ':' . $donation['id'] ) ) {
			self::tell_staff( $donation, $type );
		}
	}

	private static function thank_donor( $donation ) {
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = sprintf( __( 'Thank you for your gift to %s', 'bachs-donations' ), $site );
		$lines   = array(
			'' !== $donation['donor_name'] ? sprintf( __( 'Dear %s,', 'bachs-donations' ), $donation['donor_name'] ) : __( 'Hello,', 'bachs-donations' ),
			trim( Settings::email( 'donor_message' ) ),
			implode( "\n", self::details( $donation ) ),
			Receipts::available( $donation ) ? sprintf( __( 'Your receipt (PDF): %s', 'bachs-donations' ), Receipts::gift_url( $donation ) ) : '',
			self::monthly_note( $donation ),
			$site . "\n" . home_url( '/' ),
		);
		self::mail( $donation, $donation['donor_email'], $subject, $lines );
	}

	private static function tell_staff( $donation, $type ) {
		$gift = Money::format( $donation['amount'], $donation['currency'] );
		if ( 'disputed' === $type ) {
			$subject = sprintf( __( 'A donor disputed a gift of %s', 'bachs-donations' ), $gift );
			$intro   = __( 'A donor asked their bank to reverse this gift. Answer in the Bachs dashboard before the deadline, or the bank usually decides for the donor. Do not refund it while the dispute is open.', 'bachs-donations' );
		} else {
			$subject = sprintf( __( 'New gift: %s', 'bachs-donations' ), $gift );
			$intro   = __( 'A gift was confirmed.', 'bachs-donations' );
			if ( 'month' === $donation['frequency'] ) {
				$subject = sprintf( __( 'New monthly gift: %s', 'bachs-donations' ), $gift );
				$intro   = __( 'A donor started a monthly gift.', 'bachs-donations' );
			}
		}
		$details = self::details( $donation );
		if ( '' !== $donation['donor_name'] ) {
			$details[] = sprintf( __( 'Donor: %s', 'bachs-donations' ), $donation['donor_name'] );
		}
		$details[] = sprintf( __( 'Email: %s', 'bachs-donations' ), $donation['donor_email'] );
		$lines     = array( $intro, implode( "\n", $details ), admin_url( 'admin.php?page=bachs-donations-ledger&s=' . rawurlencode( $donation['reference'] ) ) );
		self::mail( $donation, Settings::email( 'staff_address' ), $subject, $lines );
	}

	/** Tell a monthly donor what happens next and how to stop it. */
	private static function monthly_note( $donation ) {
		if ( 'once' === $donation['frequency'] ) {
			return '';
		}
		$plan = MonthlyStore::find( $donation['plan_id'] );
		return sprintf( __( 'You give this amount every month. To see or stop your gift: %s', 'bachs-donations' ), MonthlyPage::url( $plan ? $plan['token'] : 'find' ) );
	}

	/** Confirm to the donor that the card will not be charged again, and tell staff. */
	private static function send_ended( $plan ) {
		if ( ! $plan ) {
			return;
		}
		$gift  = Money::format( $plan['amount'], $plan['currency'] );
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$cause = '' !== $plan['campaign_title'] ? sprintf( __( 'For: %s', 'bachs-donations' ), $plan['campaign_title'] ) : '';
		if ( is_email( $plan['donor_email'] ) && DonationsStore::record_event_once( 'mail:ended:' . $plan['id'] ) ) {
			self::mail(
				$plan,
				$plan['donor_email'],
				sprintf( __( 'Your monthly gift to %s has ended', 'bachs-donations' ), $site ),
				array( sprintf( __( 'Your monthly gift of %s has ended. Your card will not be charged again.', 'bachs-donations' ), $gift ), $cause, __( 'Thank you for everything you gave.', 'bachs-donations' ), $site . "\n" . home_url( '/' ) )
			);
		}
		if ( Settings::email( 'staff_email' ) && DonationsStore::record_event_once( 'mail:staff-ended:' . $plan['id'] ) ) {
			self::mail(
				$plan,
				Settings::email( 'staff_address' ),
				sprintf( __( 'A monthly gift of %s ended', 'bachs-donations' ), $gift ),
				array( __( 'The donor stopped it, your team stopped it, or the card kept failing.', 'bachs-donations' ), $cause, sprintf( __( 'Email: %s', 'bachs-donations' ), $plan['donor_email'] ), admin_url( 'admin.php?page=' . MonthlyAdmin::PAGE ) )
			);
		}
	}

	/** Send a donor the private links to their monthly gifts. */
	public static function send_links( $email ) {
		$plans = MonthlyStore::running_by_email( $email, Settings::environment() );
		if ( ! $plans ) {
			return;
		}
		$lines = array( __( 'You asked for a link to your monthly gift. Keep it to yourself: anyone who has it can stop the gift.', 'bachs-donations' ) );
		foreach ( $plans as $plan ) {
			$lines[] = sprintf( __( '%s every month', 'bachs-donations' ), Money::format( $plan['amount'], $plan['currency'] ) ) . ( '' !== $plan['campaign_title'] ? ' – ' . $plan['campaign_title'] : '' ) . "\n" . MonthlyPage::url( $plan['token'] );
		}
		$lines[] = __( 'If you did not ask for this, you can ignore it.', 'bachs-donations' );
		self::mail( $plans[0], $email, __( 'Your monthly gift', 'bachs-donations' ), $lines );
	}

	/** Send a donor a private link to all their receipts. */
	public static function send_receipts( $email ) {
		$gifts = Receipts::enabled() ? DonationsStore::received_from( $email, Settings::environment() ) : array();
		if ( ! $gifts ) {
			return;
		}
		self::mail(
			$gifts[0],
			$email,
			__( 'Your donation receipts', 'bachs-donations' ),
			array(
				__( 'You asked for your donation receipts. This private link shows everything you gave, with a receipt for each gift and a summary for each year:', 'bachs-donations' ),
				Receipts::make_link( $gifts[0]['donor_email'] ),
				sprintf( __( 'It works for %d days. Keep it to yourself.', 'bachs-donations' ), Receipts::LINK_DAYS ),
				__( 'If you did not ask for this, you can ignore it.', 'bachs-donations' ),
			)
		);
	}

	private static function details( $donation ) {
		return array_filter(
			array(
				sprintf( __( 'Gift: %1$s (%2$s)', 'bachs-donations' ), Money::format( $donation['amount'], $donation['currency'] ), $donation['currency'] ),
				'' !== $donation['campaign_title'] ? sprintf( __( 'For: %s', 'bachs-donations' ), $donation['campaign_title'] ) : '',
				sprintf( __( 'Date: %s', 'bachs-donations' ), get_date_from_gmt( $donation['paid_at'] ? $donation['paid_at'] : $donation['created_at'], get_option( 'date_format' ) ) ),
				sprintf( __( 'Reference: %s', 'bachs-donations' ), $donation['reference'] ),
			)
		);
	}

	private static function mail( $donation, $to, $subject, $lines ) {
		if ( 'sandbox' === $donation['environment'] ) {
			$subject = __( '[Test]', 'bachs-donations' ) . ' ' . $subject;
			array_unshift( $lines, __( 'This is a test. No real money was taken.', 'bachs-donations' ) );
		}
		$body = implode( "\n\n", array_filter( $lines ) ) . "\n";
		wp_mail( $to, str_replace( array( "\r", "\n" ), ' ', $subject ), $body );
	}
}
