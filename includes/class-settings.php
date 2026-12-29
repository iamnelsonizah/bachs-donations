<?php
/**
 * Donation plugin settings and admin screen.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings {
	const OPTION = 'bachs_donations_settings';

	public static function register_hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ), 13 );
		add_action( 'admin_post_bachs_donations_save_settings', array( __CLASS__, 'save' ) );
	}

	public static function register_page() {
		add_submenu_page(
			'bachs-donations',
			__( 'Payment Setup', 'bachs-donations' ),
			__( 'Payment Setup', 'bachs-donations' ),
			'manage_options',
			'bachs-donations-settings',
			array( __CLASS__, 'render_page' )
		);
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage donation settings.', 'bachs-donations' ) );
		}
		$environment = self::environment();
		echo '<div class="wrap bachs-fundraising"><h1>' . esc_html__( 'Payment Setup', 'bachs-donations' ) . ' ' . Admin::mode_badge() . '</h1>'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::render_notice();
		self::render_steps();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="bachs_donations_save_settings">';
		wp_nonce_field( 'bachs_donations_save_settings' );

		self::card_start( __( 'Bachs account', 'bachs-donations' ), __( 'Test in Sandbox first. Test gifts are kept apart and never count towards your goals or reports.', 'bachs-donations' ) );
		echo '<tr><th><label for="bachs-environment">' . esc_html__( 'Mode', 'bachs-donations' ) . '</label></th><td><select id="bachs-environment" name="settings[environment]" ' . disabled( defined( 'BACHS_DONATIONS_ENVIRONMENT' ), true, false ) . '>';
		foreach ( array( 'sandbox' => __( 'Sandbox (testing)', 'bachs-donations' ), 'live' => __( 'Live (real money)', 'bachs-donations' ) ) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $environment, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
		foreach ( array( 'sandbox' => __( 'Sandbox', 'bachs-donations' ), 'live' => __( 'Live', 'bachs-donations' ) ) as $env => $label ) {
			self::secret_row( $env, 'secret_key', sprintf( __( '%s API key', 'bachs-donations' ), $label ), 'sk_' . $env . '_…' );
			self::secret_row( $env, 'webhook_secret', sprintf( __( '%s webhook secret', 'bachs-donations' ), $label ), 'whsec_…' );
		}
		echo '</tbody></table></section>';

		self::card_start( __( 'Currencies', 'bachs-donations' ), __( 'What donors can give in. Bachs decides which currency reaches your balance.', 'bachs-donations' ) );
		echo '<tr><th>' . esc_html__( 'Accept', 'bachs-donations' ) . '</th><td>';
		foreach ( array( 'USD' => __( 'US dollars (card)', 'bachs-donations' ), 'NGN' => __( 'Nigerian naira (card or bank transfer)', 'bachs-donations' ) ) as $code => $label ) {
			echo '<label class="bachs-setting-choice"><input type="checkbox" name="settings[currencies][]" value="' . esc_attr( $code ) . '" ' . checked( in_array( $code, self::enabled_currencies(), true ), true, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '</td></tr><tr><th><label for="bachs-default-currency">' . esc_html__( 'Shown first', 'bachs-donations' ) . '</label></th><td><select id="bachs-default-currency" name="settings[default_currency]">';
		foreach ( array( 'USD', 'NGN' ) as $currency ) {
			echo '<option value="' . esc_attr( $currency ) . '" ' . selected( self::default_currency(), $currency, false ) . '>' . esc_html( $currency ) . '</option>';
		}
		echo '</select></td></tr></tbody></table></section>';

		self::card_start( __( 'Emails', 'bachs-donations' ), __( 'Sent once a gift is confirmed. Monthly donors always get an email when their gift starts and when it ends, because it holds the link to stop it.', 'bachs-donations' ) );
		echo '<tr><th>' . esc_html__( 'Donors', 'bachs-donations' ) . '</th><td><label><input type="checkbox" name="settings[donor_email]" value="1" ' . checked( self::email( 'donor_email' ), true, false ) . '> ' . esc_html__( 'Send a thank-you email', 'bachs-donations' ) . '</label></td></tr>';
		echo '<tr><th><label for="bachs-donor-message">' . esc_html__( 'Thank-you message', 'bachs-donations' ) . '</label></th><td><textarea id="bachs-donor-message" class="large-text" rows="4" maxlength="2000" name="settings[donor_message]">' . esc_textarea( self::email( 'donor_message' ) ) . '</textarea><p class="description">' . esc_html__( 'The amount, date and reference are added below your message.', 'bachs-donations' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Your team', 'bachs-donations' ) . '</th><td><label><input type="checkbox" name="settings[staff_email]" value="1" ' . checked( self::email( 'staff_email' ), true, false ) . '> ' . esc_html__( 'Tell us about new gifts, disputes, and monthly gifts that end', 'bachs-donations' ) . '</label></td></tr>';
		echo '<tr><th><label for="bachs-staff-address">' . esc_html__( 'Send to', 'bachs-donations' ) . '</label></th><td><input id="bachs-staff-address" class="regular-text" type="email" name="settings[staff_address]" value="' . esc_attr( self::email( 'staff_address' ) ) . '"></td></tr></tbody></table></section>';

		self::card_start( __( 'Receipts', 'bachs-donations' ), __( 'A PDF receipt for each gift, and a summary of each year. Donors download them from the thank-you page and emails, or ask for a link by email. Whether a receipt counts for tax depends on your country and your registration, so check what yours has to say.', 'bachs-donations' ) );
		echo '<tr><th>' . esc_html__( 'Donors', 'bachs-donations' ) . '</th><td><label><input type="checkbox" name="settings[receipts]" value="1" ' . checked( self::receipt( 'receipts' ), true, false ) . '> ' . esc_html__( 'Offer PDF receipts', 'bachs-donations' ) . '</label></td></tr>';
		echo '<tr><th><label for="bachs-receipt-name">' . esc_html__( 'Organization name', 'bachs-donations' ) . '</label></th><td><input id="bachs-receipt-name" class="regular-text" type="text" maxlength="150" name="settings[receipt_name]" value="' . esc_attr( self::receipt( 'receipt_name' ) ) . '"><p class="description">' . esc_html__( 'Your registered name, as it should appear on receipts.', 'bachs-donations' ) . '</p></td></tr>';
		echo '<tr><th><label for="bachs-receipt-address">' . esc_html__( 'Address', 'bachs-donations' ) . '</label></th><td><textarea id="bachs-receipt-address" class="large-text" rows="3" maxlength="300" name="settings[receipt_address]">' . esc_textarea( self::receipt( 'receipt_address' ) ) . '</textarea></td></tr>';
		echo '<tr><th><label for="bachs-receipt-registration">' . esc_html__( 'Registration number', 'bachs-donations' ) . '</label></th><td><input id="bachs-receipt-registration" class="regular-text" type="text" maxlength="100" name="settings[receipt_registration]" value="' . esc_attr( self::receipt( 'receipt_registration' ) ) . '"><p class="description">' . esc_html__( 'Your charity, company or tax number, if you have one.', 'bachs-donations' ) . '</p></td></tr>';
		echo '<tr><th><label for="bachs-receipt-note">' . esc_html__( 'Note at the bottom', 'bachs-donations' ) . '</label></th><td><textarea id="bachs-receipt-note" class="large-text" rows="3" maxlength="1000" name="settings[receipt_note]">' . esc_textarea( self::receipt( 'receipt_note' ) ) . '</textarea><p class="description">' . esc_html__( 'Use this for wording your tax office asks for, and how to reach you.', 'bachs-donations' ) . ' <a href="' . esc_url( Receipts::admin_url( array( 'id' => 0 ) ) ) . '">' . esc_html__( 'Download a sample', 'bachs-donations' ) . '</a> ' . esc_html__( '(save your changes first)', 'bachs-donations' ) . '</p></td></tr></tbody></table></section>';
		submit_button( __( 'Save settings', 'bachs-donations' ) );
		echo '</form></div>';
	}

	/** Show what is left to do before donors can give. */
	private static function render_steps() {
		$live      = 'live' === self::environment();
		$has_key   = '' !== self::api_key();
		$secret    = ! empty( self::webhook_secrets() );
		$confirmed = Connection::last_webhook( 'verified' );
		$rejected  = Connection::last_webhook( 'rejected' );
		if ( $rejected > $confirmed ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( __( 'A webhook was rejected %s ago because its signature did not match. Copy the signing secret from Bachs again, or choose Reconnect.', 'bachs-donations' ), human_time_diff( $rejected ) ) ) . '</p></div>';
		}
		echo '<section class="bachs-card"><ol class="bachs-steps">';
		self::step( Connection::key_works(), __( 'Add your API key', 'bachs-donations' ), Connection::key_works() ? __( 'The key works.', 'bachs-donations' ) : ( $has_key ? __( 'A key is saved. Test it to be sure Bachs accepts it.', 'bachs-donations' ) : __( 'Create a key in the Bachs Developer Portal, paste it below and save.', 'bachs-donations' ) ), $has_key ? array( 'key', Connection::key_works() ? __( 'Test again', 'bachs-donations' ) : __( 'Test connection', 'bachs-donations' ) ) : null );
		$known  = isset( self::all()[ self::environment() . '_webhook_events' ] ) ? self::all()[ self::environment() . '_webhook_events' ] : array();
		$detail = $secret ? __( 'The signing secret is saved.', 'bachs-donations' ) : __( 'Bachs uses this address to confirm gifts.', 'bachs-donations' );
		if ( $secret && array_diff( WebhookController::EVENTS, $known ) ) {
			$detail .= ' ' . __( 'This version listens to more events, for refunds, disputes and monthly gifts. Choose Reconnect to add them. To do it by hand, tick these in Bachs:', 'bachs-donations' ) . ' ' . implode( ', ', array_diff( WebhookController::EVENTS, $known ) ) . '.';
		}
		self::step( $secret, __( 'Connect the webhook', 'bachs-donations' ), $detail, $has_key && ! self::is_constant( 'webhook_secret' ) ? array( 'webhook', $secret ? __( 'Reconnect', 'bachs-donations' ) : __( 'Connect automatically', 'bachs-donations' ) ) : null, Connection::webhook_url() );
		self::step( (bool) $confirmed, $live ? __( 'Receive your first gift', 'bachs-donations' ) : __( 'Make a test gift', 'bachs-donations' ), $confirmed ? sprintf( __( 'Bachs last reached this site %s ago.', 'bachs-donations' ), human_time_diff( $confirmed ) ) : __( 'Give through one of your forms and check that the gift turns to Paid by itself.', 'bachs-donations' ) );
		if ( in_array( 'USD', self::enabled_currencies(), true ) ) {
			$ready = Monthly::is_ready();
			self::step( $ready, __( 'Monthly giving (optional)', 'bachs-donations' ), $ready ? __( 'Ready. Switch on "Offer monthly gifts" in each form that should have it.', 'bachs-donations' ) : __( 'Creates a "Monthly gift" product in your Bachs account. The API key also needs permission for products and subscriptions.', 'bachs-donations' ), Connection::key_works() && $secret ? array( 'monthly', $ready ? __( 'Check again', 'bachs-donations' ) : __( 'Set up monthly giving', 'bachs-donations' ) ) : null );
		}
		echo '</ol></section>';
	}

	private static function step( $done, $title, $detail, $button = null, $url = '' ) {
		echo '<li class="' . ( $done ? 'is-done' : '' ) . '"><span class="bachs-step-mark" aria-hidden="true"></span><div><strong>' . esc_html( $title ) . '</strong><span class="screen-reader-text"> ' . esc_html( $done ? __( '(done)', 'bachs-donations' ) : __( '(to do)', 'bachs-donations' ) ) . '</span><p>' . esc_html( $detail ) . '</p>';
		if ( $url ) {
			echo '<div class="bachs-webhook-copy"><code>' . esc_html( $url ) . '</code><button type="button" class="button button-small" data-bachs-copy="' . esc_attr( $url ) . '">' . esc_html__( 'Copy', 'bachs-donations' ) . '</button></div>';
		}
		echo '</div>';
		if ( $button ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="bachs_donations_connect"><input type="hidden" name="step" value="' . esc_attr( $button[0] ) . '">';
			wp_nonce_field( 'bachs_donations_connect' );
			echo '<button class="button">' . esc_html( $button[1] ) . '</button></form>';
		}
		echo '</li>';
	}

	private static function card_start( $title, $description ) {
		echo '<section class="bachs-card"><h2>' . esc_html( $title ) . '</h2><p class="description">' . esc_html( $description ) . '</p><table class="form-table" role="presentation"><tbody>';
	}

	/** Render a secret without ever sending its value to the browser. */
	private static function secret_row( $env, $name, $label, $placeholder ) {
		$id    = 'bachs-' . $env . '-' . str_replace( '_', '-', $name );
		$saved = ! empty( self::all()[ $env . '_' . $name ] );
		echo '<tr class="bachs-secret-' . esc_attr( $env ) . '"><th><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		if ( self::is_constant( $name, $env ) ) {
			echo '<p>' . esc_html__( 'Set in wp-config.php.', 'bachs-donations' ) . '</p></td></tr>';
			return;
		}
		echo '<input class="regular-text" type="password" autocomplete="new-password" id="' . esc_attr( $id ) . '" name="settings[' . esc_attr( $env . '_' . $name ) . ']" value="" placeholder="' . esc_attr( $saved ? __( 'Saved. Leave blank to keep it.', 'bachs-donations' ) : $placeholder ) . '">';
		if ( $saved ) {
			echo ' <label><input type="checkbox" name="settings[remove][]" value="' . esc_attr( $env . '_' . $name ) . '"> ' . esc_html__( 'Remove', 'bachs-donations' ) . '</label>';
		}
		echo '</td></tr>';
	}

	/** Keep one message for the current user until the next page. */
	public static function notice( $message, $type = 'success' ) {
		set_transient( 'bachs_donations_notice_' . get_current_user_id(), array( $type, $message ), MINUTE_IN_SECONDS );
	}

	public static function render_notice() {
		$key    = 'bachs_donations_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( is_array( $notice ) ) {
			delete_transient( $key );
			echo '<div class="notice notice-' . esc_attr( $notice[0] ) . ' is-dismissible"><p>' . esc_html( $notice[1] ) . '</p></div>';
		}
	}

	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to save donation settings.', 'bachs-donations' ) );
		}
		check_admin_referer( 'bachs_donations_save_settings' );
		$posted   = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$settings = self::all();
		$errors   = array();
		$text     = static function ( $key ) use ( $posted ) {
			return isset( $posted[ $key ] ) && is_scalar( $posted[ $key ] ) ? trim( (string) $posted[ $key ] ) : '';
		};

		if ( in_array( $text( 'environment' ), array( 'sandbox', 'live' ), true ) ) {
			$settings['environment'] = $text( 'environment' );
		}
		$currencies = isset( $posted['currencies'] ) && is_array( $posted['currencies'] ) ? array_values( array_intersect( array( 'USD', 'NGN' ), $posted['currencies'] ) ) : array();
		if ( $currencies ) {
			$settings['currencies']       = $currencies;
			$settings['default_currency'] = in_array( $text( 'default_currency' ), $currencies, true ) ? $text( 'default_currency' ) : $currencies[0];
		} else {
			$errors[] = __( 'Choose at least one currency.', 'bachs-donations' );
		}

		$remove = isset( $posted['remove'] ) && is_array( $posted['remove'] ) ? $posted['remove'] : array();
		foreach ( array( 'sandbox', 'live' ) as $env ) {
			foreach ( array( 'secret_key', 'webhook_secret' ) as $name ) {
				$field = $env . '_' . $name;
				$value = $text( $field );
				if ( '' === $value ) {
					if ( in_array( $field, $remove, true ) ) {
						unset( $settings[ $field ] );
					}
				} elseif ( 'secret_key' === $name && ! preg_match( '/^sk_' . $env . '_[A-Za-z0-9_-]{8,}$/', $value ) ) {
					$errors[] = sprintf( __( 'The %1$s API key was not saved: it should start with %2$s.', 'bachs-donations' ), ucfirst( $env ), 'sk_' . $env . '_' );
				} elseif ( strlen( $value ) > 255 || preg_match( '/[^\x21-\x7E]/', $value ) ) {
					$errors[] = sprintf( __( 'The %s webhook secret was not saved: it contains spaces or unusual characters.', 'bachs-donations' ), ucfirst( $env ) );
				} else {
					$settings[ $field ] = $value;
				}
			}
		}

		$settings['donor_email']   = '1' === $text( 'donor_email' );
		$settings['staff_email']   = '1' === $text( 'staff_email' );
		$settings['donor_message'] = substr( sanitize_textarea_field( $text( 'donor_message' ) ), 0, 2000 );
		$settings['receipts']      = '1' === $text( 'receipts' );
		foreach ( array( 'receipt_name' => 150, 'receipt_address' => 300, 'receipt_registration' => 100, 'receipt_note' => 1000 ) as $name => $length ) {
			$value             = in_array( $name, array( 'receipt_address', 'receipt_note' ), true ) ? sanitize_textarea_field( $text( $name ) ) : sanitize_text_field( $text( $name ) );
			$settings[ $name ] = mb_substr( $value, 0, $length );
		}
		$address                   = sanitize_email( $text( 'staff_address' ) );
		if ( is_email( $address ) ) {
			$settings['staff_address'] = $address;
		} elseif ( $settings['staff_email'] ) {
			$errors[] = __( 'Enter a valid email address for your team.', 'bachs-donations' );
		}
		update_option( self::OPTION, $settings, false );
		self::notice( $errors ? implode( ' ', $errors ) : __( 'Settings saved.', 'bachs-donations' ), $errors ? 'error' : 'success' );
		wp_safe_redirect( admin_url( 'admin.php?page=bachs-donations-settings' ) );
		exit;
	}

	/** Return one email setting, with its default. */
	public static function email( $name ) {
		$defaults = array(
			'donor_email'   => false,
			'staff_email'   => false,
			'staff_address' => (string) get_option( 'admin_email' ),
			'donor_message' => __( 'Thank you for your generosity. Your gift has been received and makes our work possible.', 'bachs-donations' ),
		);
		$options = self::all();
		return isset( $options[ $name ] ) && '' !== $options[ $name ] ? $options[ $name ] : $defaults[ $name ];
	}

	/** Return one receipt setting, with its default. */
	public static function receipt( $name ) {
		$options = self::all();
		if ( 'receipts' === $name ) {
			return ! empty( $options['receipts'] );
		}
		$value = isset( $options[ $name ] ) ? (string) $options[ $name ] : '';
		return '' === $value && 'receipt_name' === $name ? wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) : $value;
	}

	/** Whether wp-config.php sets this secret. */
	public static function is_constant( $name, $environment = '' ) {
		return defined( 'BACHS_DONATIONS_' . strtoupper( ( $environment ? $environment : self::environment() ) . '_' . $name ) );
	}

	public static function all() {
		$options = get_option( self::OPTION, array() );
		return is_array( $options ) ? $options : array();
	}

	public static function environment() {
		$environment = defined( 'BACHS_DONATIONS_ENVIRONMENT' ) ? constant( 'BACHS_DONATIONS_ENVIRONMENT' ) : ( isset( self::all()['environment'] ) ? self::all()['environment'] : 'sandbox' );
		return in_array( $environment, array( 'sandbox', 'live' ), true ) ? $environment : 'sandbox';
	}

	public static function api_key( $environment = '' ) {
		$environment = $environment ? $environment : self::environment();
		$constant = 'live' === $environment ? 'BACHS_DONATIONS_LIVE_SECRET_KEY' : 'BACHS_DONATIONS_SANDBOX_SECRET_KEY';
		$key = defined( $constant ) ? constant( $constant ) : ( isset( self::all()[ $environment . '_secret_key' ] ) ? self::all()[ $environment . '_secret_key' ] : '' );
		return is_string( $key ) ? trim( $key ) : '';
	}

	public static function webhook_secrets( $environment = '' ) {
		$environment = $environment ? $environment : self::environment();
		$current_constant = 'live' === $environment ? 'BACHS_DONATIONS_LIVE_WEBHOOK_SECRET' : 'BACHS_DONATIONS_SANDBOX_WEBHOOK_SECRET';
		$previous_constant = 'live' === $environment ? 'BACHS_DONATIONS_LIVE_WEBHOOK_SECRET_PREVIOUS' : 'BACHS_DONATIONS_SANDBOX_WEBHOOK_SECRET_PREVIOUS';
		$options = self::all();
		$current = defined( $current_constant ) ? constant( $current_constant ) : ( isset( $options[ $environment . '_webhook_secret' ] ) ? $options[ $environment . '_webhook_secret' ] : '' );
		$previous = defined( $previous_constant ) ? constant( $previous_constant ) : '';
		$secrets = array_filter( array_map( 'trim', array( is_string( $current ) ? $current : '', is_string( $previous ) ? $previous : '' ) ) );
		return array_values( array_unique( $secrets ) );
	}

	public static function enabled_currencies() {
		$options = self::all();
		$stored = isset( $options['currencies'] ) && is_array( $options['currencies'] ) ? $options['currencies'] : array( 'USD', 'NGN' );
		$currencies = array();
		foreach ( $stored as $currency ) {
			if ( is_string( $currency ) && in_array( $currency, array( 'USD', 'NGN' ), true ) ) {
				$currencies[] = $currency;
			}
		}
		$currencies = array_values( array_unique( $currencies ) );
		return empty( $currencies ) ? array( 'USD' ) : $currencies;
	}

	public static function default_currency() {
		$options = self::all();
		$default = isset( $options['default_currency'] ) && is_string( $options['default_currency'] ) ? strtoupper( $options['default_currency'] ) : 'USD';
		return in_array( $default, self::enabled_currencies(), true ) ? $default : self::enabled_currencies()[0];
	}

	public static function is_configured() {
		$environment = self::environment();
		$expected_prefix = 'live' === $environment ? 'sk_live_' : 'sk_sandbox_';
		return 0 === strpos( self::api_key(), $expected_prefix ) && ! empty( self::webhook_secrets() );
	}
}
