<?php
/**
 * Tests the API key, registers the webhook in Bachs, and tracks deliveries.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Connection {
	const TESTED = 'bachs_donations_connection';
	const STATUS = 'bachs_donations_webhook_status';

	public static function register_hooks() {
		add_action( 'admin_post_bachs_donations_connect', array( __CLASS__, 'handle' ) );
	}

	public static function webhook_url() {
		return rest_url( WebhookController::ROUTE_NAMESPACE . '/webhook' );
	}

	/** Remember when Bachs last reached this site. Event contents are never kept. */
	public static function record_webhook( $environment, $result ) {
		$status = get_option( self::STATUS, array() );
		$status = is_array( $status ) ? $status : array();
		// Anyone can call the endpoint, so write at most once a minute.
		if ( isset( $status[ $environment ][ $result ] ) && time() - (int) $status[ $environment ][ $result ] < MINUTE_IN_SECONDS ) {
			return;
		}
		$status[ $environment ][ $result ] = time();
		update_option( self::STATUS, $status, false );
	}

	/** Return the time of the last verified or rejected webhook, or 0. */
	public static function last_webhook( $result, $environment = '' ) {
		$status      = get_option( self::STATUS, array() );
		$environment = $environment ? $environment : Settings::environment();
		return isset( $status[ $environment ][ $result ] ) ? (int) $status[ $environment ][ $result ] : 0;
	}

	/** Whether the key in use passed its last test. A changed key needs a new test. */
	public static function key_works() {
		$tested = get_option( self::TESTED, array() );
		return '' !== Settings::api_key() && isset( $tested[ Settings::environment() ] ) && $tested[ Settings::environment() ] === self::fingerprint();
	}

	/** Identify the API key in use without storing it. */
	public static function fingerprint() {
		return substr( hash_hmac( 'sha256', Settings::api_key(), wp_salt() ), 0, 32 );
	}

	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage donation settings.', 'bachs-donations' ) );
		}
		check_admin_referer( 'bachs_donations_connect' );
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';
		try {
			if ( 'webhook' === $step ) {
				self::connect_webhook( new ApiClient() );
				Settings::notice( __( 'Webhook connected. Bachs will now confirm gifts on this site.', 'bachs-donations' ) );
			} elseif ( 'monthly' === $step ) {
				Monthly::set_up( new ApiClient() );
				Settings::notice( __( 'Monthly giving is ready. Now switch it on in the forms that should offer it.', 'bachs-donations' ) );
			} else {
				self::test_key( new ApiClient() );
				Settings::notice( __( 'Connection works. Bachs accepted the API key.', 'bachs-donations' ) );
			}
		} catch ( \Exception $exception ) {
			Settings::notice( $exception->getMessage(), 'error' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=bachs-donations-settings' ) );
		exit;
	}

	public static function test_key( $client ) {
		$tested = get_option( self::TESTED, array() );
		$tested = is_array( $tested ) ? $tested : array();
		unset( $tested[ Settings::environment() ] );
		update_option( self::TESTED, $tested, false );
		$client->test();
		$tested[ Settings::environment() ] = self::fingerprint();
		update_option( self::TESTED, $tested, false );
	}

	/** Register this site's webhook in Bachs and save its signing secret. */
	public static function connect_webhook( $client ) {
		$url  = self::webhook_url();
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || preg_match( '/(^|\.)(localhost|local|test)$/', $host ) ) {
			throw new \RuntimeException( __( 'Bachs can only reach a public HTTPS address. Connect the webhook from the public site, or use a tunnel while developing.', 'bachs-donations' ) );
		}
		if ( Settings::is_constant( 'webhook_secret' ) ) {
			throw new \RuntimeException( __( 'The webhook secret is set in wp-config.php, so it cannot be changed here.', 'bachs-donations' ) );
		}

		// Reuse this site's endpoint when it exists, so events are not delivered twice.
		$endpoint = null;
		$offset   = 0;
		do {
			$page  = $client->list_webhook_endpoints( $offset );
			$items = isset( $page['items'] ) && is_array( $page['items'] ) ? $page['items'] : array();
			foreach ( $items as $item ) {
				if ( isset( $item['url'], $item['endpoint_id'] ) && untrailingslashit( $item['url'] ) === untrailingslashit( $url ) ) {
					$endpoint = $item;
					break 2;
				}
			}
			$offset += 50;
		} while ( $items && ! empty( $page['pagination']['has_more'] ) && $offset < 500 );

		if ( $endpoint ) {
			$current = isset( $endpoint['event_types'] ) && is_array( $endpoint['event_types'] ) ? $endpoint['event_types'] : array();
			// Read the secret first: without that permission, nothing should change.
			$answer = $client->retrieve_webhook_secret( $endpoint['endpoint_id'] );
			$secret = isset( $answer['secret'] ) ? $answer['secret'] : '';
			if ( array_diff( WebhookController::EVENTS, $current ) || empty( $endpoint['enabled'] ) ) {
				$client->update_webhook_endpoint( $endpoint['endpoint_id'], array( 'enabled' => true, 'event_types' => array_values( array_unique( array_merge( $current, WebhookController::EVENTS ) ) ) ) );
			}
		} else {
			$answer = $client->create_webhook_endpoint( array( 'name' => 'WordPress donations', 'url' => $url, 'event_types' => WebhookController::EVENTS ), 'bachs-donations-webhook-' . wp_generate_uuid4() );
			$secret = isset( $answer['signing_secret'] ) ? $answer['signing_secret'] : '';
		}
		if ( ! is_string( $secret ) || '' === $secret ) {
			throw new \RuntimeException( __( 'Bachs did not return a signing secret.', 'bachs-donations' ) );
		}
		$settings = Settings::all();
		$settings[ Settings::environment() . '_webhook_secret' ] = $secret;
		$settings[ Settings::environment() . '_webhook_events' ] = WebhookController::EVENTS;
		update_option( Settings::OPTION, $settings, false );
	}
}
