<?php
/** Monthly gifts: setup, checkout, renewals, refunds, recovery, stopping, and permissions. */

use BachsDonations\{DonationsStore as Store, MonthlyStore, Monthly, MonthlyPage, MonthlyAdmin, CheckoutController, DonationShortcode, DonationForms, Reconciler, Settings, Connection, Money, Privacy, ApiClient};

require __DIR__ . '/bootstrap.php';

const PRODUCT = array( 'id' => 'prod_m', 'status' => 'active', 'billing_cycle' => array( 'interval' => 'month', 'frequency' => 1 ) );

/** Start a monthly gift the way a paid checkout does. */
function start_gift( $amount = '25.00', $email = 'ada@example.test', $form = 0 ) {
	$donation = Store::create( 'USD', $amount, 'Ada', $email, $form, $form ? get_the_title( $form ) : '', '', array(), 'month' );
	Store::set_checkout( $donation['id'], 'chk_' . $donation['id'] );
	return again( $donation );
}

function gift_state( $donation, $changes = array() ) {
	return array_merge( array( 'subscription_id' => 'sub_' . $donation['reference'], 'customer' => array( 'customer_id' => 'cus_' . $donation['reference'], 'email' => $donation['donor_email'] ), 'status' => 'active', 'currency' => 'USD', 'amount' => Money::normalize( $donation['amount'] ), 'next_billed_at' => gmdate( 'c', time() + 30 * DAY_IN_SECONDS ), 'cancel_at_period_end' => false, 'metadata' => array( 'donation_reference' => $donation['reference'] ) ), $changes );
}

function gift_routes( $donation, $state = array(), $more = array() ) {
	routes( array_merge( array( 'GET /v1/subscriptions/sub_' . $donation['reference'] => array( 200, gift_state( $donation, $state ) ) ), $more ) );
}

function gift( $donation ) {
	return MonthlyStore::find_by_subscription( 'sub_' . $donation['reference'] );
}

function invoice( $donation, $id, $changes = array() ) {
	return array_merge( array( 'invoice_id' => $id, 'subscription' => array( 'subscription_id' => 'sub_' . $donation['reference'] ), 'customer' => array( 'customer_id' => 'cus_' . $donation['reference'] ), 'charge' => null, 'status' => 'paid', 'currency' => 'USD', 'total' => '25.00', 'amount_paid' => '25.00', 'created_at' => gmdate( 'c', time() + 30 * DAY_IN_SECONDS ) ), $changes );
}

function later_payment( $donation, $charge, $invoice, $changes = array() ) {
	return array( 200, array_merge( array( 'payment_id' => $charge, 'billing_reason' => 'subscription_cycle', 'status' => 'succeeded', 'amount' => '25.00', 'amount_paid' => '25.00', 'currency' => 'USD', 'subscription_id' => 'sub_' . $donation['reference'], 'invoice' => array( 'invoice_id' => $invoice ), 'completed_at' => gmdate( 'c' ) ), $changes ) );
}

function payments_of( $donation ) {
	return count( Store::by_plan( gift( $donation )['id'], 100 ) );
}

function active_gift( $amount = '25.00', $email = 'ada@example.test', $form = 0 ) {
	$d = start_gift( $amount, $email, $form );
	gift_routes( $d );
	webhook( 'collection.succeeded', payment( $d ) );
	webhook( 'customer.subscription.created', gift_state( $d ) );
	mails();
	return again( $d );
}

// Setup.
check( ! Monthly::is_ready(), 'not offered before setup' );
routes( array( 'GET /v1/subscriptions' => array( 200, array( 'items' => array() ) ), 'POST /v1/products' => array( 201, PRODUCT ) ) );
Monthly::set_up( new ApiClient() );
check( Monthly::is_ready(), 'ready after setup' );
same( requests( 'POST /v1/products' )[0]['body']['billing_cycle']['interval'], 'month', 'the product repeats monthly' );
routes( array( 'GET /v1/subscriptions' => array( 200, array() ), 'GET /v1/products/prod_m' => array( 200, PRODUCT ) ) );
Monthly::set_up( new ApiClient() );
same( count( requests( 'POST /v1/products' ) ), 0, 'setting up again keeps the product' );
settings( array( 'sandbox_secret_key' => 'sk_sandbox_other' ) );
check( ! Monthly::is_ready(), 'another API key needs setup again' );
routes( array( 'GET /v1/subscriptions' => array( 200, array() ), 'POST /v1/products' => array( 201, array_merge( PRODUCT, array( 'id' => 'prod_n' ) ) ) ) );
Monthly::set_up( new ApiClient() );
same( Monthly::product_id(), 'prod_n', 'a product missing from the account is replaced' );
settings( array( 'environment' => 'live' ) );
check( ! Monthly::is_ready(), 'Live is set up on its own' );
settings( array( 'environment' => 'sandbox', 'currencies' => array( 'NGN' ) ) );
check( ! Monthly::is_ready(), 'needs US dollars' );
settings( array( 'currencies' => array( 'USD', 'NGN' ) ) );
routes( array( 'GET /v1/subscriptions' => array( 403, array( 'detail' => 'Forbidden' ) ) ) );
try {
	Monthly::set_up( new ApiClient() );
	check( false, 'a key without permission is refused' );
} catch ( Exception $exception ) {
	check( ! requests( 'POST /v1/products' ), 'a key without permission creates nothing' );
}

// The form.
$form  = make_form( array( 'monthly' => 1 ) );
$plain = make_form();
contains( DonationShortcode::render( array( 'id' => $form ) ), 'name="frequency"', 'the choice is offered' );
lacks( DonationShortcode::render( array( 'id' => $plain ) ), 'name="frequency"', 'only where it is switched on' );
check( ! DonationForms::settings( make_form( array( 'monthly' => 1, 'currencies' => array( 'NGN' ) ) ) )['monthly'], 'a naira form cannot offer it' );

// Checkout.
$submit = static function ( $changes ) use ( $form ) {
	$_SERVER['REMOTE_ADDR'] = '10.' . wp_rand( 0, 255 ) . '.' . wp_rand( 0, 255 ) . '.' . wp_rand( 0, 255 );
	routes( array( 'POST /v1/checkout-sessions' => array( 201, array( 'checkout_id' => 'chk_' . wp_generate_uuid4(), 'checkout_url' => 'https://sandbox-checkout.bachs.io/c/x', 'status' => 'open', 'expires_at' => gmdate( 'c', time() + 3600 ) ) ) ) );
	$_POST = array_merge( array( 'campaign_id' => (string) $form, 'currency' => 'USD', 'preset_amount' => 'USD:25.00', 'name' => 'Ada', 'email' => 'ada@example.test', 'return_to' => home_url( '/' ), 'frequency' => 'month' ), $changes );
	return outcome( array( CheckoutController::class, 'start' ) );
};
$submit( array() );
$sent = requests( 'POST /v1/checkout-sessions' );
same( count( $sent ), 1, 'one checkout' );
$body = $sent ? $sent[0]['body'] : array();
same( isset( $body['product_cart'] ) ? $body['product_cart'][0]['pricing']['amount'] : '', '25.00', 'the donor sets the monthly price' );
check( ! isset( $body['pricing'] ), 'no one-time price is sent' );
$row = Store::find_by_reference( isset( $body['metadata']['donation_reference'] ) ? $body['metadata']['donation_reference'] : '' );
same( $row ? $row['frequency'] : '', 'month', 'the donation is marked monthly' );
contains( $submit( array( 'currency' => 'NGN', 'preset_amount' => 'NGN:5000.00' ) ), 'monthly', 'monthly naira is refused' );
same( count( requests() ), 0, 'and never reaches Bachs' );
contains( $submit( array( 'campaign_id' => (string) $plain ) ), 'monthly', 'refused on a form without it' );
$submit( array( 'frequency' => 'once' ) );
check( isset( requests( 'POST /v1/checkout-sessions' )[0]['body']['pricing'] ), 'one-time gifts are unchanged' );

// The first payment, in either order of events.
foreach ( array( 'payment first', 'subscription first' ) as $order ) {
	$d = start_gift( '25.00', 'ada@example.test', $form );
	gift_routes( $d );
	$steps = array( array( 'collection.succeeded', payment( $d ) ), array( 'customer.subscription.created', gift_state( $d ) ) );
	foreach ( 'payment first' === $order ? $steps : array_reverse( $steps ) as $step ) {
		same( webhook( $step[0], $step[1] ), 200, "$order: {$step[0]}" );
	}
	webhook( 'invoice.paid', invoice( $d, 'inv_first_' . $d['id'], array( 'created_at' => gmdate( 'c' ) ) ) );
	same( again( $d )['status'], 'paid', "$order: confirmed" );
	same( (int) again( $d )['plan_id'], (int) gift( $d )['id'], "$order: connected" );
	same( payments_of( $d ), 1, "$order: the first invoice is not counted twice" );
	$mail = mails();
	contains( wp_json_encode( $mail, JSON_UNESCAPED_SLASHES ), 'bachs_monthly=', "$order: the donor gets a link" );
}

// The start email goes out even when donor emails are off.
settings( array( 'donor_email' => false, 'staff_email' => false ) );
$d = start_gift();
gift_routes( $d );
webhook( 'customer.subscription.created', gift_state( $d ) );
webhook( 'collection.succeeded', payment( $d ) );
$mail = mails();
same( count( $mail ), 1, 'the start email is always sent' );
contains( $mail ? $mail[0]['message'] : '', gift( $d )['token'], 'with the private link' );

// Renewals: once per invoice, whichever event comes first.
$told = 0;
add_action( 'bachs_donations_confirmed', static function () use ( &$told ) { ++$told; } );
$d = active_gift( '25.00', 'ada@example.test', $form );
$told = 0;
$ref  = $d['id'];
gift_routes( $d, array(), array( "GET /v1/payments/ch_r1_$ref" => later_payment( $d, "ch_r1_$ref", "inv_1_$ref" ), "GET /v1/payments/ch_r2_$ref" => later_payment( $d, "ch_r2_$ref", "inv_2_$ref" ) ) );
$charge = static function ( $id ) use ( $d ) {
	return array( 'charge_id' => $id, 'amount' => '25.00', 'currency' => 'USD', 'status' => 'SUCCEEDED', 'customer' => array( 'id' => 'cus_' . $d['reference'] ) );
};
same( webhook( 'invoice.paid', invoice( $d, "inv_1_$ref" ) ), 200, 'renewal invoice' );
same( payments_of( $d ), 2, 'renewal recorded' );
webhook( 'collection.succeeded', $charge( "ch_r1_$ref" ) );
webhook( 'invoice.paid', invoice( $d, "inv_1_$ref" ) );
same( payments_of( $d ), 2, 'the same renewal is counted once' );
check( (bool) Store::find_by_charge_id( "ch_r1_$ref" ), 'the payment ID is filled in later' );
webhook( 'collection.succeeded', $charge( "ch_r2_$ref" ) );
webhook( 'invoice.paid', invoice( $d, "inv_2_$ref" ) );
same( payments_of( $d ), 3, 'payment before invoice counts once' );
same( $told, 2, 'each renewal is announced once' );
$renewal = Store::find_by_charge_id( "ch_r2_$ref" );
same( (int) $renewal['campaign_id'], $form, 'it counts for the form' );
same( $renewal['status'], 'paid', 'it is paid' );
webhook( 'invoice.paid', invoice( $d, "inv_0_$ref", array( 'amount_paid' => '0.00' ) ) );
same( payments_of( $d ), 3, 'an empty invoice is ignored' );
same( count( mails() ), 0, 'no renewal emails when donor emails are off' );
settings( array( 'donor_email' => true, 'staff_email' => true, 'staff_address' => 'staff@example.test' ) );
webhook( 'invoice.paid', invoice( $d, "inv_3_$ref" ) );
$mail = mails();
same( count( $mail ), 1, 'a renewal thanks the donor and does not alert staff' );

// A renewal's refund and dispute touch that payment only.
gift_routes( $d, array(), array( "GET /v1/payments/ch_r2_$ref" => later_payment( $d, "ch_r2_$ref", "inv_2_$ref", array( 'status' => 'refunded' ) ) ) );
same( webhook( 'refund.paid', array( 'refund_id' => "re_$ref", 'charge_id' => "ch_r2_$ref", 'refunded_amount' => '25.00' ) ), 200, 'renewal refund' );
same( Store::find_by_charge_id( "ch_r2_$ref" )['status'], 'refunded', 'the renewal is refunded' );
same( Store::find_by_charge_id( "ch_r1_$ref" )['status'], 'paid', 'other payments stay paid' );
same( again( $d )['status'], 'paid', 'the first payment stays paid' );

// A refund for a renewal we never heard of brings the renewal with it.
gift_routes( $d, array(), array( "GET /v1/payments/ch_r9_$ref" => later_payment( $d, "ch_r9_$ref", "inv_9_$ref", array( 'status' => 'refunded' ) ) ) );
webhook( 'refund.paid', array( 'refund_id' => "re9_$ref", 'charge_id' => "ch_r9_$ref", 'refunded_amount' => '25.00' ) );
$row = Store::find_by_charge_id( "ch_r9_$ref" );
same( $row ? $row['status'] : '', 'refunded', 'an unknown renewal is recorded as refunded' );
mails();

// Bachs is down: ask for the event again.
$d = start_gift();
routes( array( 'GET /v1/subscriptions/sub_' . $d['reference'] => 'timeout' ) );
same( webhook( 'invoice.paid', invoice( $d, 'inv_down_' . $d['id'] ) ), 500, 'sent again when Bachs cannot be reached' );
gift_routes( $d );
same( webhook( 'invoice.paid', invoice( $d, 'inv_down_' . $d['id'] ) ), 200, 'the second delivery works' );
check( (bool) gift( $d ), 'an unknown gift is found from its metadata' );

// Other subscriptions on the same Bachs account.
routes( array( 'GET /v1/subscriptions/sub_shop' => array( 200, array( 'subscription_id' => 'sub_shop', 'status' => 'active', 'amount' => '9.00', 'metadata' => array( 'donation_id' => '1' ) ) ) ) );
$shop = array( 'subscription_id' => 'sub_shop', 'status' => 'active', 'metadata' => array() );
delete_transient( 'bachs_donations_other_' . md5( 'sub_shop' ) );
same( webhook( 'customer.subscription.updated', $shop ), 200, 'another product is acknowledged' );
same( webhook( 'invoice.paid', array( 'invoice_id' => 'inv_shop', 'subscription' => array( 'subscription_id' => 'sub_shop' ), 'amount_paid' => '9.00', 'currency' => 'USD' ) ), 200, 'and its invoice too' );
check( ! MonthlyStore::find_by_subscription( 'sub_shop' ) && ! Store::find_by_reference( 'don-inv_shop' ), 'but never recorded' );
$once = make_donation();
webhook( 'customer.subscription.created', gift_state( $once ) );
check( ! gift( $once ), 'a one-time gift cannot become monthly' );

// Failure and ending.
mails();
$d = active_gift();
gift_routes( $d, array( 'status' => 'past_due' ) );
webhook( 'invoice.payment_failed', invoice( $d, 'inv_f', array( 'status' => 'open', 'amount_paid' => '0.00' ) ) );
same( gift( $d )['status'], 'past_due', 'a failed payment shows' );
same( payments_of( $d ), 1, 'and records no gift' );
gift_routes( $d, array( 'status' => 'canceled' ) );
webhook( 'customer.subscription.deleted', gift_state( $d, array( 'status' => 'canceled' ) ) );
webhook( 'customer.subscription.deleted', gift_state( $d, array( 'status' => 'canceled' ) ) );
same( gift( $d )['status'], 'canceled', 'ended' );
same( count( mails() ), 2, 'donor and staff hear about it once' );
gift_routes( $d );
webhook( 'customer.subscription.updated', gift_state( $d ) );
same( gift( $d )['status'], 'canceled', 'late news cannot restart it' );

// The donor stops it.
$d     = active_gift();
$token = gift( $d )['token'];
$path  = 'DELETE /v1/subscriptions/sub_' . $d['reference'];
$visit = static function ( $token, $post = array() ) {
	$_GET  = array( MonthlyPage::ARGUMENT => $token );
	$_POST = $post;
	$_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
	return outcome( array( MonthlyPage::class, 'route' ) );
};
gift_routes( $d, array(), array( $path => 'timeout' ) );
contains( $visit( $token, array( 'stop' => '1' ) ), 'failed=1', 'a failed stop is not called a success' );
same( gift( $d )['status'], 'active', 'and the gift still shows as running' );
gift_routes( $d, array( 'status' => 'canceled' ), array( $path => array( 200, array() ) ) );
contains( $visit( $token, array( 'stop' => '1' ) ), 'stopped=1', 'the donor can stop it' );
same( requests( $path )[0]['body']['cancel_at_period_end'], false, 'it stops at once' );
same( gift( $d )['status'], 'canceled', 'and is recorded' );
routes();
$visit( $token, array( 'stop' => '1' ) );
same( count( requests() ), 0, 'stopping again does nothing' );
check( ! MonthlyStore::find_by_token( substr( $token, 0, 63 ) ) && ! MonthlyStore::find_by_token( '' ) && ! MonthlyStore::find_by_token( array() ), 'bad tokens find nothing' );

// Asking for a link.
$d = active_gift( '25.00', 'links@example.test' );
$a = $visit( 'find', array( 'email' => 'links@example.test' ) );
$mail = mails();
same( count( $mail ), 1, 'the link is emailed' );
contains( $mail ? $mail[0]['message'] : '', gift( $d )['token'], 'with the token' );
$b = $visit( 'find', array( 'email' => 'nobody@example.test' ) );
same( $a, $b, 'the answer is the same for strangers' );
same( count( mails() ), 0, 'strangers get no email' );

// Staff.
$d  = active_gift();
$id = (int) gift( $d )['id'];
wp_set_current_user( make_user( 'editor' ) );
$_POST = array( 'plan_id' => (string) $id );
contains( outcome( array( MonthlyAdmin::class, 'stop' ) ), 'stopped:', 'editors cannot stop gifts' );
wp_set_current_user( make_user( 'administrator' ) );
$_POST = array( 'plan_id' => (string) $id );
$_REQUEST = array();
contains( outcome( array( MonthlyAdmin::class, 'stop' ) ), 'stopped:', 'a forged request is refused' );
same( gift( $d )['status'], 'active', 'still running' );
gift_routes( $d, array( 'status' => 'canceled' ), array( 'DELETE /v1/subscriptions/sub_' . $d['reference'] => array( 200, array() ) ) );
$_POST = array( 'plan_id' => (string) $id );
sign( 'bachs_donations_stop_monthly_' . $id );
outcome( array( MonthlyAdmin::class, 'stop' ) );
same( gift( $d )['status'], 'canceled', 'administrators can stop gifts' );
$d = active_gift( '33.00', 'listed@example.test' );
$_GET = array( 's' => 'listed@example.test' );
$page = html( array( MonthlyAdmin::class, 'render_page' ) );
contains( $page, '$33', 'listed with its amount' );
lacks( $page, gift( $d )['token'], 'without the private token' );
$_GET = array();

// Events that never arrived.
global $wpdb;
$d     = active_gift( '25.00', 'lost@example.test' );
$ref   = $d['id'];
$plans = $wpdb->prefix . 'bachs_donation_plans';
$wpdb->query( "UPDATE $plans SET checked_at = UTC_TIMESTAMP()" ); // phpcs:ignore WordPress.DB
$wpdb->update( $plans, array( 'next_billed_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ), 'checked_at' => null ), array( 'id' => gift( $d )['id'] ) );
gift_routes( $d, array(), array(
	'GET /v1/payments' => array( 200, array( 'items' => array( array( 'id' => "ch_lost_$ref", 'customer_email' => 'lost@example.test', 'transaction_date' => gmdate( 'c' ) ), array( 'id' => 'ch_someone', 'customer_email' => 'x@example.test', 'transaction_date' => gmdate( 'c' ) ) ) ) ),
	"GET /v1/payments/ch_lost_$ref" => later_payment( $d, "ch_lost_$ref", "inv_lost_$ref" ),
) );
Monthly::recover();
same( payments_of( $d ), 2, 'a missed renewal is found' );
same( count( requests( 'GET /v1/payments/ch_someone' ) ), 0, 'other payments are left alone' );
webhook( 'invoice.paid', invoice( $d, "inv_lost_$ref" ) );
same( payments_of( $d ), 2, 'and the late event does not repeat it' );

// Reports leave renewals out of checkout attempts.
$start = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
$end   = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
check( array_sum( wp_list_pluck( Store::report_summary( $start, $end, 'USD' ), 'renewal_count' ) ) > 0, 'reports know renewals' );

// Privacy.
$d = active_gift( '25.00', 'erase@example.test' );
contains( wp_json_encode( Privacy::export_personal_data( 'erase@example.test' ) ), 'sub_' . $d['reference'], 'exported' );
$answer = Privacy::erase_personal_data( 'erase@example.test' );
check( $answer['items_retained'] && '' !== again( $d )['donor_email'], 'a running gift is not erased' );
gift_routes( $d, array( 'status' => 'canceled' ) );
webhook( 'customer.subscription.deleted', gift_state( $d, array( 'status' => 'canceled' ) ) );
$token = gift( $d )['token'];
Privacy::erase_personal_data( 'erase@example.test' );
same( gift( $d )['donor_email'], '', 'an ended gift is erased' );
check( ! MonthlyStore::find_by_token( $token ), 'and its link stops working' );

finish( 'monthly' );
