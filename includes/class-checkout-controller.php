<?php
/**
 * Validates donation submissions and creates hosted Bachs checkout sessions.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CheckoutController {
	/** @var int Form being submitted, so its message shows in the right place. */
	private static $form_id = 0;

	public static function register_hooks() {
		add_action( 'admin_post_nopriv_bachs_donation_start', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_bachs_donation_start', array( __CLASS__, 'start' ) );
	}

	public static function start() {
		// No nonce: visitors are signed out, and a cached page would carry an expired
		// one. Starting a checkout changes nothing until the donor pays on Bachs.
		$return_url = self::return_url();

		// Quietly reject bots that fill this visually hidden form field.
		if ( ! empty( $_POST['website'] ) ) {
			wp_safe_redirect( $return_url );
			exit;
		}
		self::$form_id = $campaign_id = isset( $_POST['campaign_id'] ) && is_scalar( $_POST['campaign_id'] ) ? absint( wp_unslash( $_POST['campaign_id'] ) ) : 0;
		$campaign = null;
		if ( ! PaymentGateways::active()->is_configured() ) {
			self::redirect_with_result( $return_url, 'unavailable' );
		}
		if ( $campaign_id ) {
			$campaign = get_post( $campaign_id );
			if ( ! $campaign instanceof \WP_Post || DonationForms::POST_TYPE !== $campaign->post_type || 'publish' !== $campaign->post_status ) {
				self::redirect_with_result( $return_url, 'invalid' );
			}
		}
		$form_settings = DonationForms::settings( $campaign_id );
		$submitted_custom_fields = isset( $_POST['custom_fields'] ) && is_array( $_POST['custom_fields'] ) ? wp_unslash( $_POST['custom_fields'] ) : array();
		$custom_field_responses = self::custom_field_responses( $submitted_custom_fields, $form_settings['custom_fields'] );
		if ( false === $custom_field_responses ) {
			self::redirect_with_result( $return_url, 'question' );
		}

		$currency = isset( $_POST['currency'] ) && is_scalar( $_POST['currency'] ) ? strtoupper( sanitize_text_field( (string) wp_unslash( $_POST['currency'] ) ) ) : '';
		$email = isset( $_POST['email'] ) && is_scalar( $_POST['email'] ) ? sanitize_email( wp_unslash( (string) $_POST['email'] ) ) : '';
		$name = isset( $_POST['name'] ) && is_scalar( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '';
		$phone = isset( $_POST['phone'] ) && is_scalar( $_POST['phone'] ) ? preg_replace( '/[\s().-]+/', '', wp_unslash( (string) $_POST['phone'] ) ) : '';
		if ( ! is_email( $email ) || strlen( $email ) > 191 ) {
			self::redirect_with_result( $return_url, 'email' );
		}
		if ( ! $form_settings['donor_name'] ) {
			$name = '';
		} elseif ( $form_settings['donor_name_required'] && '' === trim( $name ) ) {
			self::redirect_with_result( $return_url, 'name' );
		}
		$name = mb_substr( $name, 0, 191 );
		if ( ! $form_settings['donor_phone'] ) {
			$phone = '';
		} elseif ( ( $form_settings['donor_phone_required'] && '' === $phone ) || ( '' !== $phone && ! preg_match( '/^\+[1-9][0-9]{6,14}$/', $phone ) ) ) {
			self::redirect_with_result( $return_url, 'phone' );
		}

		$monthly = isset( $_POST['frequency'] ) && 'month' === $_POST['frequency'];
		if ( $monthly && ( ! $form_settings['monthly'] || 'USD' !== $currency || ! Monthly::is_ready() ) ) {
			self::redirect_with_result( $return_url, 'monthly' );
		}
		$amount_input = isset( $_POST['custom_amount'] ) && is_scalar( $_POST['custom_amount'] ) ? str_replace( array( ',', ' ' ), '', (string) wp_unslash( $_POST['custom_amount'] ) ) : '';
		if ( '' !== $amount_input && ! $form_settings['custom_amount'] ) {
			self::redirect_with_result( $return_url, 'invalid' );
		}
		if ( '' === $amount_input && isset( $_POST['preset_amount'] ) && is_scalar( $_POST['preset_amount'] ) ) {
			$preset = explode( ':', trim( (string) wp_unslash( $_POST['preset_amount'] ) ), 2 );
			$preset_currency = 2 === count( $preset ) ? strtoupper( $preset[0] ) : '';
			if ( 2 === count( $preset ) && in_array( $preset_currency, $form_settings['currencies'], true ) ) {
				$preset_amount = self::normalize_amount( $preset[1] );
				if ( false !== $preset_amount && in_array( $preset_amount, $form_settings['amounts'][ $preset_currency ], true ) ) {
					$amount_input = $preset_amount;
					$currency = $preset_currency;
				}
			}
		}
		if ( ! in_array( $currency, $form_settings['currencies'], true ) ) {
			self::redirect_with_result( $return_url, 'invalid' );
		}
		$amount = self::normalize_amount( $amount_input );
		if ( false === $amount ) {
			self::redirect_with_result( $return_url, 'amount' );
		}
		if ( (float) $amount < Money::minimum( $currency ) ) {
			self::redirect_with_result( $return_url, 'NGN' === $currency ? 'minimum_ngn' : 'minimum_usd' );
		}
		if ( self::rate_limited() ) {
			self::redirect_with_result( $return_url, 'rate_limited' );
		}

		$donation = null;
		$failure  = '';
		$detail   = '';
		try {
			$gateway = PaymentGateways::active();
			$campaign_title = $campaign instanceof \WP_Post ? sanitize_text_field( $campaign->post_title ) : '';
			$donation = DonationsStore::create( $currency, $amount, $name, $email, $campaign_id, $campaign_title, $phone, $custom_field_responses, $monthly ? 'month' : 'once' );
			$token = $donation['token'];
			$success_url = add_query_arg( 'bachs_donation', $token, $return_url );
			$cancel_url = add_query_arg( 'bachs_donation_cancel', $token, $return_url );
			$payload = array(
				'pricing' => array( 'currency' => $currency, 'amount' => $amount ),
				'customer' => array_filter( array( 'email' => $email, 'name' => $name, 'phone_number' => $phone ) ),
				'payment_method_types' => $gateway->payment_method_types( $currency, $form_settings['payment_methods'][ $currency ] ),
				'success_url' => $success_url,
				'cancel_url'  => $cancel_url,
				'reference'   => $donation['reference'],
				'metadata'    => array(
					'integration' => 'wordpress-donations',
					'donation_id' => (string) $donation['id'],
					'form_id' => (string) $campaign_id,
				),
			);
			if ( $monthly ) {
				$payload = Monthly::checkout_payload( $payload, $donation['reference'] );
			}
			$idempotency_key = 'bachs-donation-' . substr( hash( 'sha256', $donation['reference'] ), 0, 48 );
			$session = $gateway->create_checkout_session( $payload, $idempotency_key );
			$checkout_id = isset( $session['checkout_id'] ) && is_scalar( $session['checkout_id'] ) ? sanitize_text_field( (string) $session['checkout_id'] ) : '';
			$checkout_url = isset( $session['checkout_url'] ) && is_string( $session['checkout_url'] ) ? esc_url_raw( $session['checkout_url'] ) : '';
			if ( '' === $checkout_id || ! $gateway->is_checkout_url_allowed( $checkout_url ) ) {
				$failure = 'invalid_checkout_session';
				$detail  = __( 'Bachs answered with an unexpected payment page address.', 'bachs-donations' );
			} elseif ( 1 !== (int) DonationsStore::set_checkout( $donation['id'], $checkout_id ) ) {
				$failure = 'checkout_id_not_stored';
				$detail  = __( 'The donation could not be saved in the database.', 'bachs-donations' );
			}
		} catch ( ApiException $exception ) {
			$failure = $exception->get_error_code();
			$detail  = $exception->getMessage();
		} catch ( \Throwable $exception ) {
			$failure = get_class( $exception );
			$detail  = __( 'An unexpected error happened. See the PHP error log.', 'bachs-donations' );
		}
		if ( $failure ) {
			if ( $donation ) {
				DonationsStore::set_status( $donation['id'], 'session_error' );
			}
			self::log_failure( $failure );
			set_transient( 'bachs_donations_checkout_error', $detail, DAY_IN_SECONDS );
			self::redirect_with_result( $return_url, 'unavailable' );
		}
		if ( get_transient( 'bachs_donations_checkout_error' ) ) {
			delete_transient( 'bachs_donations_checkout_error' );
		}
		wp_redirect( $checkout_url, 303, 'Bachs Donations' ); // phpcs:ignore WordPress.Security.SafeRedirect -- checked against the Bachs hosts above.
		exit;
	}

	public static function normalize_amount( $amount ) {
		return Money::normalize( $amount );
	}

	/** Validate donor answers against the fields configured on the published form. */
	private static function custom_field_responses( $submitted, $definitions ) {
		$submitted = is_array( $submitted ) ? $submitted : array();
		$responses = array();
		foreach ( DonationForms::sanitize_custom_fields( $definitions ) as $field ) {
			$key = $field['key'];
			$value = isset( $submitted[ $key ] ) && is_scalar( $submitted[ $key ] ) ? (string) $submitted[ $key ] : '';
			if ( 'checkbox' === $field['type'] ) {
				if ( '1' !== $value ) {
					if ( $field['required'] ) {
						return false;
					}
					continue;
				}
				$value = __( 'Yes', 'bachs-donations' );
			} elseif ( 'select' === $field['type'] ) {
				if ( '' === $value ) {
					if ( $field['required'] ) {
						return false;
					}
					continue;
				}
				$value = sanitize_text_field( $value );
				if ( ! in_array( $value, $field['options'], true ) ) {
					return false;
				}
			} elseif ( 'textarea' === $field['type'] ) {
				$value = sanitize_textarea_field( $value );
			} else {
				$value = sanitize_text_field( $value );
			}
			if ( $field['required'] && '' === trim( $value ) ) {
				return false;
			}
			if ( strlen( $value ) > ( 'textarea' === $field['type'] ? 2000 : 1000 ) ) {
				return false;
			}
			if ( '' !== $value ) {
				$responses[ $key ] = array(
					'label' => $field['label'],
					'value' => $value,
				);
			}
		}
		return $responses;
	}

	public static function is_bachs_checkout_url( $url ) {
		$parts = wp_parse_url( $url );
		return is_array( $parts )
			&& isset( $parts['scheme'], $parts['host'] )
			&& 'https' === strtolower( $parts['scheme'] )
			&& in_array( strtolower( $parts['host'] ), 'live' === Settings::environment() ? array( 'checkout.bachs.io' ) : array( 'checkout.bachs.io', 'sandbox-checkout.bachs.io' ), true )
			&& ! isset( $parts['user'], $parts['pass'], $parts['port'] );
	}

	/** Return the page the donor gave from, without our own query arguments. */
	public static function return_url() {
		$url = isset( $_POST['return_to'] ) && is_string( $_POST['return_to'] ) ? esc_url_raw( wp_unslash( $_POST['return_to'] ) ) : '';
		$url = '' !== $url ? $url : (string) wp_get_raw_referer();
		return remove_query_arg( array( 'bachs_donation', 'bachs_donation_result', 'bachs_donation_cancel', 'bachs_donation_on', 'checkout_id' ), wp_validate_redirect( $url, home_url( '/' ) ) );
	}

	private static function redirect_with_result( $url, $result ) {
		$args = array( 'bachs_donation_result' => $result, 'bachs_donation_on' => self::$form_id );
		wp_safe_redirect( add_query_arg( $args, $url ) . '#bachs-donation-' . self::$form_id );
		exit;
	}

	private static function log_failure( $code ) {
		error_log( '[Bachs Donations] Checkout request failed (' . sanitize_key( $code ) . ').' );
	}

	/**
	 * Limit automated checkout creation per address in each 15 minutes.
	 *
	 * Many donors can share one address behind a mobile network or a proxy, so the
	 * limit is generous. Sites behind a proxy can supply the real address.
	 */
	public static function rate_limited() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? trim( $_SERVER['REMOTE_ADDR'] ) : '';
		$ip = (string) apply_filters( 'bachs_donations_client_ip', $ip );
		if ( '' === $ip ) {
			return false;
		}
		$window = floor( time() / ( 15 * MINUTE_IN_SECONDS ) );
		$key = 'bachs_donation_rate_' . substr( hash_hmac( 'sha256', $window . $ip, wp_salt( 'auth' ) ), 0, 32 );
		$count = (int) get_transient( $key );
		if ( $count >= (int) apply_filters( 'bachs_donations_rate_limit', 40 ) ) {
			return true;
		}
		set_transient( $key, $count + 1, 15 * MINUTE_IN_SECONDS );
		return false;
	}
}
