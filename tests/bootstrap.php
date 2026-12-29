<?php
/**
 * Shared helpers for the test suites. See tests/README.md.
 *
 * Suites run inside a real WordPress. Only Bachs is simulated: every outside
 * request is answered here or blocked, and no email is sent.
 *
 * @package BachsDonations
 */

use BachsDonations\DonationForms;
use BachsDonations\DonationsStore;

if ( ! defined( 'BACHS_DONATIONS_TEST_SITE' ) || ! BACHS_DONATIONS_TEST_SITE ) {
	fwrite( STDERR, "Refusing to run: tests create donations, so they need a throwaway site made by tests/setup.sh.\n" );
	exit( 1 );
}

$GLOBALS['donation_test'] = array(
	'routes'   => array(),
	'requests' => array(),
	'mail'     => array(),
	'passed'   => 0,
	'failed'   => 0,
	'options'  => array(
		'bachs_donations_webhook_status' => array(),
		'bachs_donations_connection'     => array(),
		'bachs_donations_products'       => array(),
		'bachs_donations_settings'       => array(
			'environment'            => 'sandbox',
			'sandbox_secret_key'     => 'sk_sandbox_test1234',
			'sandbox_webhook_secret' => 'whsec_test',
			'live_secret_key'        => 'sk_live_test1234',
			'live_webhook_secret'    => 'whsec_live',
			'currencies'             => array( 'USD', 'NGN' ),
			'default_currency'       => 'USD',
		),
	),
);

// Keep options in memory, so suites can run side by side without affecting each other.
foreach ( array_keys( $GLOBALS['donation_test']['options'] ) as $donation_option ) {
	add_filter( "pre_option_$donation_option", static function () use ( $donation_option ) {
		return $GLOBALS['donation_test']['options'][ $donation_option ];
	} );
	add_filter( "pre_update_option_$donation_option", static function ( $value, $old ) use ( $donation_option ) {
		$GLOBALS['donation_test']['options'][ $donation_option ] = $value;
		return $old;
	}, 10, 2 );
}
add_filter( 'pre_wp_mail', static function ( $sent, $mail ) {
	$GLOBALS['donation_test']['mail'][] = $mail;
	return true;
}, 10, 2 );
// Emails wait for cron on a real site. Here they are sent at once.
add_filter( 'pre_schedule_event', static function ( $result, $event ) {
	if ( in_array( $event->hook, array( BachsDonations\Emails::HOOK, BachsDonations\Emails::LINKS_HOOK, BachsDonations\Emails::RECEIPTS_HOOK ), true ) ) {
		do_action_ref_array( $event->hook, $event->args );
		return true;
	}
	return $result;
}, 10, 2 );
add_filter( 'pre_http_request', static function ( $response, $args, $url ) {
	if ( ! in_array( wp_parse_url( $url, PHP_URL_HOST ), array( 'api.bachs.io', 'sandbox-api.bachs.io' ), true ) ) {
		return new WP_Error( 'blocked', 'Tests do not use the network.' );
	}
	$route = $args['method'] . ' ' . wp_parse_url( $url, PHP_URL_PATH );
	$body  = isset( $args['body'] ) && is_string( $args['body'] ) ? json_decode( $args['body'], true ) : null;
	$GLOBALS['donation_test']['requests'][] = array( 'route' => $route, 'host' => wp_parse_url( $url, PHP_URL_HOST ), 'body' => $body );
	$routes = $GLOBALS['donation_test']['routes'];
	$answer = isset( $routes[ $route ] ) ? $routes[ $route ] : array( 404, array( 'detail' => 'Not found' ) );
	if ( 'timeout' === $answer ) {
		return new WP_Error( 'http_request_failed', 'Timed out' );
	}
	return array( 'headers' => array(), 'body' => wp_json_encode( $answer[1] ), 'response' => array( 'code' => $answer[0], 'message' => '' ), 'cookies' => array(), 'filename' => null );
}, 10, 3 );

/** Replace the simulated Bachs answers and forget earlier requests. */
function routes( $routes = array() ) {
	$GLOBALS['donation_test']['routes']   = $routes;
	$GLOBALS['donation_test']['requests'] = array();
}

function requests( $route = '' ) {
	return array_values( array_filter( $GLOBALS['donation_test']['requests'], static function ( $request ) use ( $route ) { return '' === $route || $route === $request['route']; } ) );
}

function settings( $changes ) {
	$GLOBALS['donation_test']['options']['bachs_donations_settings'] = array_merge( $GLOBALS['donation_test']['options']['bachs_donations_settings'], $changes );
}

function mails() {
	$mail = $GLOBALS['donation_test']['mail'];
	$GLOBALS['donation_test']['mail'] = array();
	return $mail;
}

function check( $condition, $message ) {
	if ( $condition ) {
		++$GLOBALS['donation_test']['passed'];
		return;
	}
	++$GLOBALS['donation_test']['failed'];
	echo "  FAIL: $message\n";
}

function same( $actual, $expected, $message ) {
	check( $actual === $expected, $message . '. Expected ' . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual ) );
}

function contains( $text, $needle, $message ) {
	check( false !== strpos( (string) $text, $needle ), $message . '. Missing "' . $needle . '"' );
}

function lacks( $text, $needle, $message ) {
	check( false === strpos( (string) $text, $needle ), $message . '. Found "' . $needle . '"' );
}

function finish( $suite ) {
	$test = $GLOBALS['donation_test'];
	echo "$suite: {$test['passed']} passed, {$test['failed']} failed\n";
	exit( $test['failed'] ? 1 : 0 );
}

function make_form( $settings = array(), $post = array() ) {
	$id = wp_insert_post( array_merge( array( 'post_type' => DonationForms::POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Clean water' ), $post ) );
	DonationForms::save_settings( $id, array_merge( array( 'currencies' => array( 'USD', 'NGN' ), 'amounts' => array( 'USD' => '10,25', 'NGN' => '5000' ), 'custom_amount' => 1, 'donor_name' => 1 ), $settings ), true );
	return $id;
}

/** Create a donation that has reached Bachs. */
function make_donation( $amount = '25.00', $currency = 'USD', $form = 0, $email = 'ada@example.test' ) {
	$donation = DonationsStore::create( $currency, $amount, 'Ada', $email, $form, $form ? get_the_title( $form ) : '' );
	DonationsStore::set_checkout( $donation['id'], 'chk_' . $donation['id'] );
	return DonationsStore::find_by_id( $donation['id'] );
}

function again( $donation ) {
	return DonationsStore::find_by_id( $donation['id'] );
}

/** Return `collection.succeeded` data for a donation. */
function payment( $donation, $changes = array() ) {
	return array_merge( array( 'charge_id' => 'ch_' . $donation['id'], 'checkout_id' => $donation['checkout_id'], 'reference' => $donation['reference'], 'amount' => BachsDonations\Money::normalize( $donation['amount'] ), 'currency' => $donation['currency'], 'status' => 'SUCCEEDED' ), $changes );
}

/** Return the Bachs answer for a paid checkout. */
function paid_session( $donation, $session = array(), $charge = array() ) {
	return array( 200, array_merge( array( 'checkout_id' => $donation['checkout_id'], 'status' => 'completed', 'payment_status' => 'succeeded', 'amount' => BachsDonations\Money::normalize( $donation['amount'] ), 'currency' => $donation['currency'], 'charge' => array_merge( array( 'payment_id' => 'ch_' . $donation['id'], 'amount' => BachsDonations\Money::normalize( $donation['amount'] ), 'currency' => $donation['currency'], 'status' => 'succeeded' ), $charge ) ), $session ) );
}

/** Deliver a signed webhook and return the HTTP status. */
function webhook( $type, $data, $secret = 'whsec_test', $id = '', $time = 0 ) {
	$time    = $time ? $time : time();
	$body    = wp_json_encode( array( 'id' => $id ? $id : 'evt_' . wp_generate_uuid4(), 'type' => $type, 'data' => $data ) );
	$request = new WP_REST_Request( 'POST', '/bachs-donations/v1/webhook' );
	$request->set_body( $body );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_header( 'x-bachs-signature-v2', "t=$time,v1=" . hash_hmac( 'sha256', "$time.$body", $secret ) );
	return rest_do_request( $request )->get_status();
}

/** Run a callback that redirects or stops, and return the address or message. */
function outcome( $callback ) {
	$redirect = static function ( $url ) {
		throw new RuntimeException( $url );
	};
	$die = static function () {
		return static function ( $message ) {
			throw new RuntimeException( 'stopped: ' . ( is_wp_error( $message ) ? $message->get_error_message() : $message ) );
		};
	};
	add_filter( 'wp_redirect', $redirect, 1 );
	add_filter( 'wp_die_handler', $die );
	try {
		$callback();
		return '';
	} catch ( RuntimeException $exception ) {
		return $exception->getMessage();
	} finally {
		remove_filter( 'wp_redirect', $redirect, 1 );
		remove_filter( 'wp_die_handler', $die );
		$_POST = array();
		$_GET  = array();
	}
}

function html( $callback ) {
	ob_start();
	$callback();
	return ob_get_clean();
}

function make_user( $role ) {
	return wp_insert_user( array( 'user_login' => 'user-' . strtolower( wp_generate_password( 10, false ) ), 'user_email' => wp_generate_uuid4() . '@example.test', 'user_pass' => wp_generate_password(), 'role' => $role ) );
}

/** Sign the next request, so it passes its nonce check. */
function sign( $action ) {
	$_REQUEST['_wpnonce'] = wp_create_nonce( $action );
}
