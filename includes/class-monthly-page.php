<?php
/**
 * A private page where a donor sees and stops a monthly gift, without an account.
 *
 * It draws its own document, so it looks the same with every theme.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MonthlyPage {
	const ARGUMENT = 'bachs_monthly';

	public static function register_hooks() {
		add_action( 'template_redirect', array( __CLASS__, 'route' ), 1 );
	}

	/** Return a page address: a gift's private token, or "find" to ask for a link. */
	public static function url( $token = 'find' ) {
		return add_query_arg( self::ARGUMENT, $token, home_url( '/' ) );
	}

	public static function route() {
		// phpcs:disable WordPress.Security.NonceVerification -- the token in the address is the proof.
		if ( ! isset( $_GET[ self::ARGUMENT ] ) || ! is_string( $_GET[ self::ARGUMENT ] ) ) {
			return;
		}
		$token = sanitize_key( $_GET[ self::ARGUMENT ] );
		$posts = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
		if ( 'find' === $token ) {
			if ( $posts ) {
				self::request_link( isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '', Emails::LINKS_HOOK, self::url() );
			}
			self::page( __( 'Manage a monthly gift', 'bachs-donations' ), self::find_html( isset( $_GET['sent'] ), isset( $_GET['limited'] ) ) );
		}
		$plan = MonthlyStore::find_by_token( $token );
		if ( ! $plan ) {
			self::page( __( 'This link does not work', 'bachs-donations' ), '<p>' . esc_html__( 'It may be incomplete. You can ask for a new one.', 'bachs-donations' ) . '</p><p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Send me a new link', 'bachs-donations' ) . '</a></p>', 404 );
		}
		if ( $posts && isset( $_POST['stop'] ) ) {
			$stopped = Monthly::stop( $plan, 'Stopped by the donor' );
			wp_safe_redirect( add_query_arg( $stopped ? 'stopped' : 'failed', '1', self::url( $token ) ), 303 );
			exit;
		}
		self::page( __( 'Your monthly gift', 'bachs-donations' ), self::plan_html( $plan, isset( $_GET['failed'] ) ) );
		// phpcs:enable
	}

	/** Email private links. The answer never tells whether the address is known. */
	public static function request_link( $email, $hook, $return_url ) {
		if ( CheckoutController::rate_limited() ) {
			$result = 'limited';
		} else {
			$result = 'sent';
			if ( is_email( $email ) ) {
				// WordPress ignores a second identical job within ten minutes.
				wp_schedule_single_event( time(), $hook, array( strtolower( $email ) ) );
			}
		}
		wp_safe_redirect( add_query_arg( $result, '1', $return_url ), 303 );
		exit;
	}

	private static function find_html( $sent, $limited ) {
		if ( $sent ) {
			return '<p role="status">' . esc_html__( 'If that address gives monthly, a link is on its way. It can take a few minutes. Check your spam folder too.', 'bachs-donations' ) . '</p>';
		}
		return self::email_form( self::url(), __( 'Enter the email address you gave with. We will send you a private link to see or stop your gift.', 'bachs-donations' ), $limited );
	}

	/** Return a form that asks for an email address. */
	public static function email_form( $action, $intro, $limited ) {
		return ( $limited ? '<p class="bachs-donation-notice bachs-donation-notice--error" role="alert">' . esc_html__( 'Too many attempts came from this connection. Wait 15 minutes and try again.', 'bachs-donations' ) . '</p>' : '' )
			. '<p>' . esc_html( $intro ) . '</p><form class="bachs-donation-form" method="post" action="' . esc_url( $action ) . '"><div class="bachs-donation-field"><label for="bachs-email">' . esc_html__( 'Email', 'bachs-donations' ) . '</label><input id="bachs-email" type="email" name="email" autocomplete="email" maxlength="191" required></div><button type="submit">' . esc_html__( 'Send me the link', 'bachs-donations' ) . '</button></form>';
	}

	private static function plan_html( $plan, $failed ) {
		$running = 'canceled' !== $plan['status'];
		$amount  = Money::format( $plan['amount'], $plan['currency'] );
		$html    = '';
		if ( $failed && $running ) {
			$html .= '<p class="bachs-donation-notice bachs-donation-notice--error" role="alert">' . esc_html__( 'We could not stop your gift just now, so it is still running. Please try again in a minute. If it keeps failing, contact us.', 'bachs-donations' ) . '</p>';
		} elseif ( ! $running ) {
			$html .= '<p class="bachs-donation-notice" role="status">' . esc_html__( 'This monthly gift has ended. Your card will not be charged again. Thank you for everything you gave.', 'bachs-donations' ) . '</p>';
		} elseif ( 'past_due' === $plan['status'] || 'unpaid' === $plan['status'] ) {
			$html .= '<p class="bachs-donation-notice bachs-donation-notice--error" role="status">' . esc_html__( 'The last payment did not go through. Look for an email from Bachs with a link to update your card.', 'bachs-donations' ) . '</p>';
		}
		/* translators: %s: amount */
		$html .= '<p class="bachs-monthly-amount"><strong>' . esc_html( $amount ) . '</strong> ' . esc_html__( 'every month', 'bachs-donations' ) . '</p><dl class="bachs-monthly-facts">';
		if ( '' !== $plan['campaign_title'] ) {
			$html .= '<dt>' . esc_html__( 'For', 'bachs-donations' ) . '</dt><dd>' . esc_html( $plan['campaign_title'] ) . '</dd>';
		}
		$html .= '<dt>' . esc_html__( 'Started', 'bachs-donations' ) . '</dt><dd>' . esc_html( self::date( $plan['created_at'] ) ) . '</dd>';
		if ( $running && $plan['next_billed_at'] ) {
			$html .= '<dt>' . esc_html( $plan['ends_at_period_end'] ? __( 'Ends', 'bachs-donations' ) : __( 'Next payment', 'bachs-donations' ) ) . '</dt><dd>' . esc_html( self::date( $plan['next_billed_at'] ) ) . '</dd>';
		}
		$html .= '</dl>';
		if ( $running ) {
			$html .= '<details class="bachs-monthly-stop"><summary>' . esc_html__( 'Stop this monthly gift', 'bachs-donations' ) . '</summary><p>' . esc_html__( 'It stops right away and your card will not be charged again. Payments you already made are not returned.', 'bachs-donations' ) . '</p><form class="bachs-donation-form" method="post" action="' . esc_url( self::url( $plan['token'] ) ) . '"><button type="submit" name="stop" value="1">' . esc_html__( 'Yes, stop my gift', 'bachs-donations' ) . '</button></form></details>';
		}
		$payments = DonationsStore::by_plan( $plan['id'] );
		if ( $payments ) {
			$html .= '<h2>' . esc_html__( 'Payments', 'bachs-donations' ) . '</h2><ul class="bachs-monthly-payments">';
			foreach ( $payments as $payment ) {
				$html .= '<li><span>' . esc_html( self::date( $payment['created_at'] ) ) . '</span><span>' . esc_html( Money::format( $payment['amount'], $payment['currency'] ) ) . ( Receipts::available( $payment ) ? ' · <a href="' . esc_url( Receipts::gift_url( $payment ) ) . '" aria-label="' . esc_attr( sprintf( __( 'Receipt for %s', 'bachs-donations' ), self::date( $payment['created_at'] ) ) ) . '">' . esc_html__( 'Receipt', 'bachs-donations' ) . '</a>' : '' ) . '</span></li>';
			}
			$html .= '</ul>';
		}
		if ( 'sandbox' === $plan['environment'] ) {
			$html .= '<p class="bachs-donation-test">' . esc_html__( 'Test mode. No real money was taken.', 'bachs-donations' ) . '</p>';
		}
		return $html;
	}

	private static function date( $utc ) {
		return get_date_from_gmt( $utc, get_option( 'date_format' ) );
	}

	/** Draw the document and stop. $content is escaped HTML. */
	public static function page( $title, $content, $status = 200 ) {
		defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true );
		status_header( $status );
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex' );
		header( 'X-Frame-Options: DENY' );
		$site = get_bloginfo( 'name' );
		echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $title . ' – ' . $site ) . '</title>'; // phpcs:ignore WordPress.Security.EscapeOutput
		// phpcs:ignore WordPress.WP.EnqueuedResources -- a page of its own, without the theme.
		echo '<link rel="stylesheet" href="' . esc_url( plugins_url( 'assets/css/donation-form.css', BACHS_DONATIONS_FILE ) . '?ver=' . BACHS_DONATIONS_VERSION ) . '"></head><body class="bachs-monthly-page"><main class="bachs-donation"><h1>' . esc_html( $title ) . '</h1>' . $content . '</main><p><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html( $site ) . '</a></p></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}
}
