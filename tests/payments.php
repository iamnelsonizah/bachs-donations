<?php
/** Webhooks, confirmation, refunds, disputes, recovery, and emails. */

use BachsDonations\{DonationsStore as Store, Reconciler, Money, Connection, ApiClient};

require __DIR__ . '/bootstrap.php';

// Money.
foreach ( array( '25' => '25.00', '25.5' => '25.50', '025.10' => '25.10', '25.000000' => '25.00' ) as $input => $expected ) {
	same( Money::normalize( (string) $input ), $expected, "normalize $input" );
}
foreach ( array( '', '0', '-5', '1e3', '25.005', 'abc', '25,00' ) as $input ) {
	same( Money::normalize( $input ), false, "refuse amount '$input'" );
}
check( Money::same( '25.00', '25.000000' ), 'stored and reported amounts match' );
check( ! Money::same( '25.00', '25.01' ), 'one cent apart does not match' );
check( ! Money::same( '', '' ), 'empty amounts never match' );
same( Money::format( '25.000000', 'USD' ), '$25', 'whole dollars' );
same( Money::format( '1250.5', 'NGN' ), '₦1,250.50', 'naira with kobo' );

// An exact payment, told once.
$told = 0;
add_action( 'bachs_donations_confirmed', static function () use ( &$told ) { ++$told; } );
$d = make_donation();
same( webhook( 'collection.succeeded', payment( $d ), 'whsec_test', 'evt_once_' . $d['id'] ), 200, 'payment accepted' );
same( again( $d )['status'], 'paid', 'exact payment is confirmed' );
same( again( $d )['charge_id'], 'ch_' . $d['id'], 'payment ID kept' );
webhook( 'collection.succeeded', payment( $d ), 'whsec_test', 'evt_once_' . $d['id'] );
webhook( 'collection.succeeded', payment( $d ) );
same( $told, 1, 'repeated events confirm once' );
webhook( 'checkout.expired', array( 'reference' => $d['reference'] ) );
same( again( $d )['status'], 'paid', 'a late expiry cannot undo a payment' );

// checkout.completed carries the same news.
$d = make_donation();
webhook( 'checkout.completed', payment( $d, array( 'status' => 'completed', 'payment_status' => 'paid', 'charge' => array( 'id' => 'ch_x' . $d['id'], 'status' => 'succeeded' ) ) ) );
same( again( $d )['status'], 'paid', 'checkout.completed confirms' );

// Bad signatures.
$d = make_donation();
same( webhook( 'collection.succeeded', payment( $d ), 'wrong' ), 400, 'wrong secret refused' );
same( webhook( 'collection.succeeded', payment( $d ), 'whsec_test', '', time() - 3600 ), 400, 'old signature refused' );
same( again( $d )['status'], 'pending', 'refused events change nothing' );
check( Connection::last_webhook( 'rejected' ) > 0, 'rejection remembered' );

// Overpaid transfer.
$d = make_donation( '5000.00', 'NGN' );
webhook( 'collection.succeeded', payment( $d, array( 'status' => 'OVERPAID', 'received_amount' => '5500.00' ) ) );
same( again( $d )['status'], 'paid', 'overpaid transfer confirmed' );
same( Money::normalize( again( $d )['amount'] ), '5500.00', 'the amount that arrived is recorded' );

// Paid with a card in another currency: the checkout price decides.
$d = make_donation();
routes( array( 'GET /v1/checkout-sessions/' . $d['checkout_id'] => paid_session( $d, array(), array( 'amount' => '19.70', 'currency' => 'GBP' ) ) ) );
same( webhook( 'collection.succeeded', payment( $d, array( 'amount' => '19.70', 'currency' => 'GBP' ) ) ), 200, 'foreign card accepted' );
same( again( $d )['status'], 'paid', 'dollar gift paid with a pound card is confirmed' );
same( Money::normalize( again( $d )['amount'] ), '25.00', 'the dollar amount stays' );

// A checkout for another price is never trusted.
$d = make_donation();
routes( array( 'GET /v1/checkout-sessions/' . $d['checkout_id'] => paid_session( $d, array( 'amount' => '1.00' ) ) ) );
webhook( 'collection.succeeded', payment( $d, array( 'amount' => '1.00' ) ) );
same( again( $d )['status'], 'pending', 'a smaller payment does not confirm the gift' );

// Bachs is down while we ask.
$d = make_donation();
routes( array( 'GET /v1/checkout-sessions/' . $d['checkout_id'] => 'timeout' ) );
same( webhook( 'collection.succeeded', payment( $d, array( 'status' => 'ACCEPTED' ) ) ), 500, 'Bachs is asked to send it again' );
routes( array( 'GET /v1/checkout-sessions/' . $d['checkout_id'] => paid_session( $d ) ) );
same( webhook( 'collection.succeeded', payment( $d, array( 'status' => 'ACCEPTED' ) ) ), 200, 'the second delivery works' );
same( again( $d )['status'], 'paid', 'confirmed on the second delivery' );

// Sandbox and Live stay apart.
$form = make_form( array( 'goal_amount' => '100', 'goal_currency' => 'USD' ) );
$d    = make_donation( '60.00', 'USD', $form );
settings( array( 'environment' => 'live' ) );
same( webhook( 'collection.succeeded', payment( $d ) ), 200, 'Sandbox event after a switch to Live' );
same( again( $d )['status'], 'paid', 'Sandbox gift finishes after a switch' );
same( (float) Store::campaign_total( $form, 'USD' ), 0.0, 'test gifts do not count in Live' );
$live = make_donation( '40.00', 'USD', $form );
webhook( 'collection.succeeded', payment( $live ), 'whsec_test' );
same( again( $live )['status'], 'pending', 'a Sandbox event cannot confirm a Live gift' );
webhook( 'collection.succeeded', payment( $live ), 'whsec_live' );
same( (float) Store::campaign_total( $form, 'USD' ), 40.0, 'Live gift counts' );
settings( array( 'environment' => 'sandbox' ) );
same( (float) Store::campaign_total( $form, 'USD' ), 60.0, 'Sandbox total' );

// Refunds.
$paid = static function ( $amount = '25.00', $currency = 'USD', $form = 0 ) {
	$d = make_donation( $amount, $currency, $form );
	webhook( 'collection.succeeded', payment( $d ) );
	return again( $d );
};
$refund = static function ( $d, $amount, $status, $settled = 'USD', $id = '' ) {
	routes( array( 'GET /v1/payments/' . $d['charge_id'] => array( 200, array( 'status' => $status, 'settlement_currency' => $settled ) ) ) );
	return webhook( 'refund.paid', array( 'refund_id' => $id ? $id : 'rf_' . wp_generate_uuid4(), 'charge_id' => $d['charge_id'], 'refunded_amount' => $amount ) );
};
$d = $paid( '25.00', 'USD', $form );
$refund( $d, '10.00', 'partially_refunded', 'USD', 'rf_a' . $d['id'] );
$refund( $d, '10.00', 'partially_refunded', 'USD', 'rf_a' . $d['id'] );
same( again( $d )['status'], 'partially_refunded', 'part refund' );
same( Money::normalize( again( $d )['refunded_amount'] ), '10.00', 'the same refund counts once' );
same( (float) Store::campaign_total( $form, 'USD' ), 75.0, 'goal goes down by the refund' );
$refund( $d, '15.00', 'refunded' );
same( again( $d )['status'], 'refunded', 'full refund' );
same( (float) Store::campaign_total( $form, 'USD' ), 60.0, 'a refunded gift leaves the goal' );
$d = $paid( '5000.00', 'NGN' );
$refund( $d, '3.00', 'refunded', 'USD' );
same( again( $d )['status'], 'refunded', 'full refund settled in another currency' );
$d = $paid();
routes( array( 'GET /v1/payments/' . $d['charge_id'] => 'timeout' ) );
same( webhook( 'refund.paid', array( 'refund_id' => 'rf_retry' . $d['id'], 'charge_id' => $d['charge_id'], 'refunded_amount' => '25.00' ) ), 500, 'refund is retried when Bachs is down' );
same( $refund( $d, '25.00', 'refunded', 'USD', 'rf_retry' . $d['id'] ), 200, 'the retry is not mistaken for a repeat' );
same( again( $d )['status'], 'refunded', 'refund applied on retry' );

// Disputes and emails.
mails();
$d = $paid();
same( count( mails() ), 0, 'emails are off at first' );
settings( array( 'donor_email' => true, 'staff_email' => true, 'staff_address' => 'team@example.test', 'donor_message' => 'You are kind.' ) );
$d    = $paid();
$mail = mails();
webhook( 'collection.succeeded', payment( $d ) );
same( wp_list_pluck( $mail, 'to' ), array( 'ada@example.test', 'team@example.test' ), 'donor and team are told' );
same( count( mails() ), 0, 'told once' );
contains( $mail[0]['subject'], '[Test]', 'Sandbox emails are marked' );
contains( $mail[0]['message'], 'You are kind.', 'own message used' );
contains( $mail[0]['message'], '$25', 'amount in the email' );
webhook( 'dispute.created', array( 'charge_id' => $d['charge_id'] ) );
webhook( 'dispute.created', array( 'charge_id' => $d['charge_id'] ) );
same( again( $d )['dispute'], 'open', 'dispute recorded' );
$mail = mails();
same( count( $mail ), 1, 'one dispute email' );
contains( $mail[0]['subject'], 'disputed', 'dispute subject' );
webhook( 'dispute.lost', array( 'charge_id' => $d['charge_id'] ) );
same( again( $d )['dispute'], 'lost', 'dispute lost' );
settings( array( 'donor_email' => false, 'staff_email' => false ) );

// Recovery without a webhook.
global $wpdb;
$table = $wpdb->prefix . 'bachs_donations';
$wpdb->query( "UPDATE $table SET next_check_at = NULL" ); // phpcs:ignore WordPress.DB
$lost = make_donation();
$gone = make_donation();
$wpdb->query( "UPDATE $table SET next_check_at = '2020-01-01 00:00:00' WHERE id IN ({$lost['id']}, {$gone['id']})" ); // phpcs:ignore WordPress.DB
routes( array(
	'GET /v1/checkout-sessions/' . $lost['checkout_id'] => paid_session( $lost ),
	'GET /v1/checkout-sessions/' . $gone['checkout_id'] => array( 200, array( 'status' => 'expired' ) ),
) );
Reconciler::run();
same( again( $lost )['status'], 'paid', 'a gift with a lost webhook is found' );
same( again( $gone )['status'], 'expired', 'an abandoned checkout is closed' );
same( again( $lost )['next_check_at'], null, 'finished gifts are not checked again' );
$d = make_donation();
$wpdb->query( "UPDATE $table SET next_check_at = '2020-01-01 00:00:00' WHERE id = {$d['id']}" ); // phpcs:ignore WordPress.DB
routes( array( 'GET /v1/checkout-sessions/' . $d['checkout_id'] => array( 200, array( 'status' => 'open' ) ) ) );
Reconciler::run();
check( strtotime( again( $d )['next_check_at'] . ' UTC' ) > time() + 600, 'an open checkout is checked later' );
webhook( 'collection.succeeded', payment( $gone ) );
same( again( $gone )['status'], 'paid', 'a late transfer still confirms an expired checkout' );

// One-click webhook.
$fails = static function () {
	try {
		Connection::connect_webhook( new ApiClient() );
	} catch ( Exception $exception ) {
		return $exception->getMessage();
	}
	return '';
};
contains( $fails(), 'public HTTPS', 'local sites are refused' );
add_filter( 'rest_url', static function () { return 'https://give.example.org/wp-json/bachs-donations/v1/webhook'; } );
routes( array( 'GET /v1/webhooks/endpoints' => array( 200, array( 'items' => array() ) ), 'POST /v1/webhooks/endpoints' => array( 201, array( 'endpoint_id' => 'we_1', 'signing_secret' => 'whsec_new' ) ) ) );
same( $fails(), '', 'webhook created' );
same( get_option( 'bachs_donations_settings' )['sandbox_webhook_secret'], 'whsec_new', 'secret saved' );
check( in_array( 'refund.paid', requests( 'POST /v1/webhooks/endpoints' )[0]['body']['event_types'], true ), 'refunds requested' );
$item = array( 'endpoint_id' => 'we_1', 'url' => 'https://give.example.org/wp-json/bachs-donations/v1/webhook', 'event_types' => array( 'payout.paid' ), 'enabled' => true );
routes( array( 'GET /v1/webhooks/endpoints' => array( 200, array( 'items' => array( $item ) ) ), 'GET /v1/webhooks/endpoints/we_1/secret' => array( 200, array( 'secret' => 'whsec_again' ) ), 'PATCH /v1/webhooks/endpoints/we_1' => array( 200, array() ), 'PUT /v1/webhooks/endpoints/we_1' => array( 200, array() ) ) );
same( $fails(), '', 'existing webhook reused' );
same( count( requests( 'POST /v1/webhooks/endpoints' ) ), 0, 'no duplicate endpoint' );
$update = array_values( array_filter( requests(), static function ( $r ) { return is_array( $r['body'] ); } ) );
check( in_array( 'payout.paid', $update[0]['body']['event_types'], true ), 'existing events kept' );

finish( 'payments' );
