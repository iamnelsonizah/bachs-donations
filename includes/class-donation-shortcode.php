<?php
/**
 * Public donation form, goal progress, and return messages.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DonationShortcode {
	public static function register_hooks() {
		add_shortcode( 'bachs_donation_form', array( __CLASS__, 'render' ) );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_early' ) );
		add_action( 'template_redirect', array( __CLASS__, 'protect_return_page' ) );
	}

	public static function register_assets() {
		wp_register_style( 'bachs-donations-form', plugins_url( 'assets/css/donation-form.css', BACHS_DONATIONS_FILE ), array(), BACHS_DONATIONS_VERSION );
		wp_register_script( 'bachs-donations-form', plugins_url( 'assets/js/donation-form.js', BACHS_DONATIONS_FILE ), array(), BACHS_DONATIONS_VERSION, true );
	}

	/** Put the styles in the head when we know a form is coming. render() covers the rest. */
	public static function enqueue_early() {
		$post = is_singular() ? get_post() : null;
		if ( $post instanceof \WP_Post && ( DonationForms::POST_TYPE === $post->post_type || has_shortcode( $post->post_content, 'bachs_donation_form' ) ) ) {
			wp_enqueue_style( 'bachs-donations-form' );
		}
	}

	/** A return page belongs to one donor: keep it out of caches and referrers. */
	public static function protect_return_page() {
		if ( isset( $_GET['bachs_donation'] ) || isset( $_GET['bachs_donation_cancel'] ) || isset( $_GET['bachs_donation_result'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true );
			nocache_headers();
			if ( ! headers_sent() ) {
				header( 'Referrer-Policy: same-origin' );
				header( 'X-Robots-Tag: noindex' );
			}
		}
	}

	public static function render( $attributes = array() ) {
		$attributes = shortcode_atts( array( 'id' => 0 ), $attributes, 'bachs_donation_form' );
		$form_id = absint( $attributes['id'] );
		if ( $form_id && ( DonationForms::POST_TYPE !== get_post_type( $form_id ) || 'publish' !== get_post_status( $form_id ) ) ) {
			return current_user_can( 'edit_posts' ) ? '<p class="bachs-donation-notice">' . esc_html__( 'This donation form is not published yet. Only your team can see this message.', 'bachs-donations' ) . '</p>' : '';
		}
		wp_enqueue_style( 'bachs-donations-form' );
		wp_enqueue_script( 'bachs-donations-form' );

		$config = DonationForms::settings( $form_id );
		$style  = '--bachs-accent:' . $config['accent_color'] . ';--bachs-on-accent:' . DonationForms::contrast_text( $config['accent_color'] );
		ob_start();
		echo '<div id="bachs-donation-' . esc_attr( (string) $form_id ) . '" class="bachs-donation bachs-donation--' . esc_attr( $config['form_style'] ) . ' bachs-donation--' . esc_attr( $config['corner_style'] ) . '" style="' . esc_attr( $style ) . '">';
		if ( ! self::render_message( $form_id ) ) {
			self::render_form( $form_id, $config );
		}
		echo '</div>';
		return ob_get_clean();
	}

	/**
	 * Show the result of the last attempt, on the form it was made with.
	 *
	 * @return bool Whether the message replaces the form.
	 */
	private static function render_message( $form_id ) {
		// phpcs:disable WordPress.Security.NonceVerification
		$token = isset( $_GET['bachs_donation'] ) && is_string( $_GET['bachs_donation'] ) ? sanitize_key( $_GET['bachs_donation'] ) : '';
		if ( '' !== $token ) {
			$donation = DonationsStore::find_by_token( $token );
			return is_array( $donation ) && (int) $donation['campaign_id'] === $form_id && self::render_return_state( $donation );
		}
		$token = isset( $_GET['bachs_donation_cancel'] ) && is_string( $_GET['bachs_donation_cancel'] ) ? sanitize_key( $_GET['bachs_donation_cancel'] ) : '';
		if ( '' !== $token ) {
			$donation = DonationsStore::find_by_token( $token );
			if ( is_array( $donation ) && (int) $donation['campaign_id'] === $form_id ) {
				self::notice( __( 'You left before paying, so nothing was taken. You can give below whenever you are ready.', 'bachs-donations' ) );
			}
			return false;
		}
		if ( isset( $_GET['bachs_donation_result'] ) && is_string( $_GET['bachs_donation_result'] ) && isset( $_GET['bachs_donation_on'] ) && absint( $_GET['bachs_donation_on'] ) === $form_id ) {
			self::render_result_notice( sanitize_key( $_GET['bachs_donation_result'] ) );
		}
		// phpcs:enable
		return false;
	}

	private static function render_return_state( $donation ) {
		if ( in_array( $donation['status'], array( 'pending', 'expired', 'failed' ), true ) ) {
			Reconciler::refresh( $donation, false, 8 );
			$donation = DonationsStore::find_by_id( $donation['id'] );
		}
		$again = '<a class="bachs-donation-again" href="' . esc_url( remove_query_arg( array( 'bachs_donation', 'checkout_id' ) ) ) . '">';
		if ( DonationsStore::is_received( $donation['status'] ) ) {
			echo '<div class="bachs-donation-panel" role="status" data-bachs-done><span class="bachs-donation-tick" aria-hidden="true"><svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 13l4.5 4.5L19 7"/></svg></span><h2>' . esc_html__( 'Thank you', 'bachs-donations' ) . '</h2>';
			$gift = Money::format( $donation['amount'], $donation['currency'] );
			echo '<p>' . esc_html( '' !== $donation['campaign_title'] ? sprintf( __( 'Your gift of %1$s to %2$s is confirmed.', 'bachs-donations' ), $gift, $donation['campaign_title'] ) : sprintf( __( 'Your gift of %s is confirmed.', 'bachs-donations' ), $gift ) ) . '</p>';
			if ( 'month' === $donation['frequency'] ) {
				echo '<p>' . esc_html__( 'You will give the same amount every month. We are sending you an email with a private link to see or stop your gift.', 'bachs-donations' ) . '</p>';
			}
			echo '<p class="bachs-donation-reference">' . esc_html( sprintf( __( 'Reference: %s', 'bachs-donations' ), $donation['reference'] ) ) . '</p>';
			if ( 'sandbox' === $donation['environment'] ) {
				echo '<p class="bachs-donation-test">' . esc_html__( 'Test mode. No real money was taken.', 'bachs-donations' ) . '</p>';
			}
			if ( Receipts::available( $donation ) ) {
				echo '<p><a href="' . esc_url( Receipts::gift_url( $donation ) ) . '" rel="nofollow">' . esc_html__( 'Download your receipt (PDF)', 'bachs-donations' ) . '</a></p>';
			}
			echo $again . esc_html__( 'Give again', 'bachs-donations' ) . '</a></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
			return true;
		}
		if ( 'pending' === $donation['status'] ) {
			echo '<div class="bachs-donation-panel" role="status" data-bachs-pending><span class="bachs-donation-spinner" aria-hidden="true"></span><h2>' . esc_html__( 'Confirming your gift', 'bachs-donations' ) . '</h2><p>' . esc_html__( 'This usually takes a few seconds. Bank transfers can take longer. You can close this page: your gift will still be recorded.', 'bachs-donations' ) . '</p>' . $again . esc_html__( 'Back to the form', 'bachs-donations' ) . '</a></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
			return true;
		}
		self::notice( 'refunded' === $donation['status'] ? __( 'This gift was refunded.', 'bachs-donations' ) : __( 'This payment was not completed. You can try again below.', 'bachs-donations' ), 'error' );
		return false;
	}

	private static function render_result_notice( $result ) {
		$messages = array(
			'invalid'      => __( 'This form has changed. Check your choices and try again.', 'bachs-donations' ),
			'amount'       => __( 'Choose an amount, or enter one using numbers only.', 'bachs-donations' ),
			'minimum_usd'  => sprintf( __( 'The smallest gift is %s.', 'bachs-donations' ), Money::format( Money::minimum( 'USD' ), 'USD' ) ),
			'minimum_ngn'  => sprintf( __( 'The smallest gift is %s.', 'bachs-donations' ), Money::format( Money::minimum( 'NGN' ), 'NGN' ) ),
			'email'        => __( 'Enter a valid email address.', 'bachs-donations' ),
			'name'         => __( 'Enter your name.', 'bachs-donations' ),
			'phone'        => __( 'Enter your phone number with its country code, for example +2348012345678.', 'bachs-donations' ),
			'monthly'      => __( 'Monthly gifts are not available for these choices. Give once, or choose US dollars.', 'bachs-donations' ),
			'question'     => __( 'Answer every required question.', 'bachs-donations' ),
			'unavailable'  => __( 'We could not open the payment page, and nothing was taken. Try again in a minute, or contact us.', 'bachs-donations' ),
			'rate_limited' => __( 'Too many attempts came from this connection. Wait 15 minutes and try again.', 'bachs-donations' ),
		);
		if ( isset( $messages[ $result ] ) ) {
			self::notice( $messages[ $result ], 'error', true );
		}
	}

	/** Show a message. $restore tells the script to refill what the donor typed. */
	private static function notice( $message, $type = 'info', $restore = false ) {
		echo '<p class="bachs-donation-notice bachs-donation-notice--' . esc_attr( $type ) . '" role="' . ( 'error' === $type ? 'alert' : 'status' ) . '"' . ( $restore ? ' data-bachs-restore' : '' ) . '>' . esc_html( $message ) . '</p>';
	}

	private static function render_form( $form_id, $config ) {
		if ( $form_id ) {
			self::render_goal( $form_id, $config );
		}
		if ( ! PaymentGateways::active()->is_configured() ) {
			self::notice( __( 'Donations are not open yet. Please check back soon.', 'bachs-donations' ) );
			if ( current_user_can( 'manage_options' ) ) {
				echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=bachs-donations-settings' ) ) . '">' . esc_html__( 'Finish Payment Setup (only you can see this)', 'bachs-donations' ) . '</a></p>';
			}
			return;
		}
		$currencies = $config['currencies'];
		$key        = wp_unique_id( 'bachs-donation-' . $form_id . '-' );
		// Taken from the page itself, so a cached form cannot carry another donor's address.
		$return_to  = is_singular() ? get_permalink( get_queried_object_id() ) : '';

		echo '<form class="bachs-donation-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="bachs_donation_start"><input type="hidden" name="campaign_id" value="' . esc_attr( (string) $form_id ) . '"><input type="hidden" name="return_to" value="' . esc_url( $return_to ) . '">';
		if ( 'sandbox' === Settings::environment() ) {
			echo '<p class="bachs-donation-test">' . esc_html__( 'Test mode. No real money will be taken.', 'bachs-donations' ) . '</p>';
		}

		$monthly = $config['monthly'] && Monthly::is_ready();
		if ( $monthly ) {
			echo '<fieldset class="bachs-donation-currencies bachs-donation-frequency"><legend>' . esc_html__( 'How often', 'bachs-donations' ) . '</legend><div>';
			foreach ( array( 'once' => __( 'Give once', 'bachs-donations' ), 'month' => __( 'Give monthly', 'bachs-donations' ) ) as $value => $label ) {
				echo '<label><input type="radio" name="frequency" value="' . esc_attr( $value ) . '" ' . checked( $value, 'once', false ) . '><span>' . esc_html( $label ) . '</span></label>';
			}
			echo '</div></fieldset>';
		}
		if ( 1 === count( $currencies ) ) {
			echo '<input type="hidden" name="currency" value="' . esc_attr( $currencies[0] ) . '" data-symbol="' . esc_attr( Money::symbol( $currencies[0] ) ) . '" data-minimum="' . esc_attr( (string) Money::minimum( $currencies[0] ) ) . '">';
		} else {
			$names = array( 'USD' => __( 'US dollars', 'bachs-donations' ), 'NGN' => __( 'Naira', 'bachs-donations' ) );
			echo '<fieldset class="bachs-donation-currencies"><legend>' . esc_html__( 'Currency', 'bachs-donations' ) . '</legend><div>';
			foreach ( $currencies as $currency ) {
				echo '<label><input type="radio" name="currency" value="' . esc_attr( $currency ) . '" data-symbol="' . esc_attr( Money::symbol( $currency ) ) . '" data-minimum="' . esc_attr( (string) Money::minimum( $currency ) ) . '" ' . checked( $config['default_currency'], $currency, false ) . '><span>' . esc_html( trim( Money::symbol( $currency ) ) . ' ' . $names[ $currency ] ) . '</span></label>';
			}
			echo '</div></fieldset>';
		}

		$has_presets = false;
		foreach ( $currencies as $currency ) {
			$has_presets = $has_presets || ! empty( $config['amounts'][ $currency ] );
		}
		if ( $has_presets ) {
			echo '<fieldset class="bachs-donation-amounts"><legend>' . esc_html__( 'Your gift', 'bachs-donations' ) . '</legend><div>';
			foreach ( $currencies as $currency ) {
				foreach ( $config['amounts'][ $currency ] as $amount ) {
					echo '<label data-currency="' . esc_attr( $currency ) . '"><input type="radio" name="preset_amount" value="' . esc_attr( $currency . ':' . $amount ) . '"><span>' . esc_html( Money::format( $amount, $currency ) ) . '</span></label>';
				}
			}
			echo '</div></fieldset>';
		}
		if ( $config['custom_amount'] ) {
			echo '<div class="bachs-donation-field"><label for="' . esc_attr( $key . 'custom' ) . '">' . esc_html( $has_presets ? __( 'Or enter another amount', 'bachs-donations' ) : __( 'Your gift', 'bachs-donations' ) ) . '</label><div class="bachs-donation-money"><span aria-hidden="true" data-bachs-symbol>' . esc_html( trim( Money::symbol( $config['default_currency'] ) ) ) . '</span><input id="' . esc_attr( $key . 'custom' ) . '" type="text" name="custom_amount" inputmode="decimal" autocomplete="off" maxlength="18"></div></div>';
		}
		echo '<p class="bachs-donation-validation" role="alert" hidden data-choose="' . esc_attr__( 'Choose an amount to continue.', 'bachs-donations' ) . '" data-number="' . esc_attr__( 'Enter the amount using numbers only.', 'bachs-donations' ) . '" data-minimum="' . esc_attr__( 'The smallest gift is %s.', 'bachs-donations' ) . '"></p>';

		if ( $config['donor_name'] ) {
			self::field_start( $key . 'name', __( 'Name', 'bachs-donations' ), $config['donor_name_required'] );
			echo '<input id="' . esc_attr( $key . 'name' ) . '" type="text" name="name" maxlength="191" autocomplete="name"' . ( $config['donor_name_required'] ? ' required' : '' ) . '></div>';
		}
		self::field_start( $key . 'email', __( 'Email', 'bachs-donations' ), true );
		echo '<input id="' . esc_attr( $key . 'email' ) . '" type="email" name="email" maxlength="191" autocomplete="email" required></div>';
		if ( $config['donor_phone'] ) {
			self::field_start( $key . 'phone', __( 'Phone', 'bachs-donations' ), $config['donor_phone_required'] );
			echo '<input id="' . esc_attr( $key . 'phone' ) . '" type="tel" name="phone" maxlength="24" autocomplete="tel" pattern="\+[0-9 ().\-]{7,22}" title="' . esc_attr__( 'Start with + and your country code', 'bachs-donations' ) . '" aria-describedby="' . esc_attr( $key . 'phone-help' ) . '"' . ( $config['donor_phone_required'] ? ' required' : '' ) . '><small id="' . esc_attr( $key . 'phone-help' ) . '">' . esc_html__( 'With country code, for example +234 801 234 5678', 'bachs-donations' ) . '</small></div>';
		}
		foreach ( $config['custom_fields'] as $field ) {
			self::render_custom_field( $key . 'custom-' . $field['key'], $field );
		}
		echo '<div class="bachs-donation-honeypot" aria-hidden="true"><label for="' . esc_attr( $key . 'website' ) . '">' . esc_html__( 'Leave this field empty', 'bachs-donations' ) . '</label><input id="' . esc_attr( $key . 'website' ) . '" name="website" type="text" tabindex="-1" autocomplete="off"></div>';
		if ( $monthly ) {
			echo '<p class="bachs-donation-monthly-note" hidden data-amount="' . esc_attr__( 'Your card will be charged %s today, and again every month until you stop it. You can stop at any time.', 'bachs-donations' ) . '" data-plain="' . esc_attr__( 'Your card will be charged today, and again every month until you stop it. You can stop at any time.', 'bachs-donations' ) . '"></p>';
		}
		echo '<button type="submit">' . esc_html( $config['button_text'] ) . '</button>';
		echo '<p class="bachs-donation-privacy">' . esc_html__( 'You will pay on a secure page run by Bachs, which receives your contact details. We never see your card number.', 'bachs-donations' );
		if ( get_privacy_policy_url() ) {
			echo ' ' . get_the_privacy_policy_link(); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</p>';
		if ( $monthly ) {
			echo '<p class="bachs-donation-privacy"><a href="' . esc_url( MonthlyPage::url() ) . '" rel="nofollow">' . esc_html__( 'Manage a monthly gift', 'bachs-donations' ) . '</a></p>';
		}
		if ( Receipts::enabled() ) {
			echo '<p class="bachs-donation-privacy"><a href="' . esc_url( Receipts::page_url() ) . '" rel="nofollow">' . esc_html__( 'Find your receipts', 'bachs-donations' ) . '</a></p>';
		}
		echo '</form>';
	}

	private static function field_start( $id, $label, $required ) {
		echo '<div class="bachs-donation-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . ( $required ? '' : ' <span>' . esc_html__( '(optional)', 'bachs-donations' ) . '</span>' ) . '</label>';
	}

	private static function render_custom_field( $id, $field ) {
		$name     = 'custom_fields[' . $field['key'] . ']';
		$required = $field['required'] ? ' required' : '';
		if ( 'checkbox' === $field['type'] ) {
			echo '<div class="bachs-donation-field bachs-donation-check"><label for="' . esc_attr( $id ) . '"><input id="' . esc_attr( $id ) . '" type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . $required . '> <span>' . esc_html( $field['label'] ) . '</span></label></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
			return;
		}
		self::field_start( $id, $field['label'], $field['required'] );
		if ( 'textarea' === $field['type'] ) {
			echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" maxlength="2000" rows="3"' . $required . '></textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput
		} elseif ( 'select' === $field['type'] ) {
			echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $required . '><option value="">' . esc_html__( 'Choose an option', 'bachs-donations' ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput
			foreach ( $field['options'] as $option ) {
				echo '<option value="' . esc_attr( $option ) . '">' . esc_html( $option ) . '</option>';
			}
			echo '</select>';
		} else {
			echo '<input id="' . esc_attr( $id ) . '" type="text" name="' . esc_attr( $name ) . '" maxlength="1000"' . $required . '>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</div>';
	}

	/** Show progress in the goal currency only. Other currencies are never converted. */
	private static function render_goal( $form_id, $config ) {
		if ( '' === $config['goal_amount'] ) {
			return;
		}
		$summary = DonationsStore::campaign_summary( $form_id );
		$raised  = isset( $summary['totals'][ $config['goal_currency'] ] ) ? $summary['totals'][ $config['goal_currency'] ] : 0;
		$percent = min( 100, floor( $raised / (float) $config['goal_amount'] * 100 ) );
		echo '<div class="bachs-donation-goal"><p><strong>' . esc_html( Money::format( $raised, $config['goal_currency'] ) ) . '</strong> ' . esc_html( sprintf( __( 'raised of %s', 'bachs-donations' ), Money::format( $config['goal_amount'], $config['goal_currency'] ) ) ) . '</p>';
		echo '<div class="bachs-donation-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( (string) $percent ) . '" aria-label="' . esc_attr__( 'Progress towards the goal', 'bachs-donations' ) . '"><span style="width:' . esc_attr( (string) $percent ) . '%"></span></div>';
		echo '<p class="bachs-donation-count"><span>' . esc_html( $percent . '%' ) . '</span><span>' . esc_html( sprintf( _n( '%s gift', '%s gifts', $summary['count'], 'bachs-donations' ), number_format_i18n( $summary['count'] ) ) ) . '</span></p></div>';
	}
}
