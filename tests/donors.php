<?php
/** What a donor sees and submits. */

use BachsDonations\{DonationsStore as Store, CheckoutController as Checkout, DonationShortcode as Shortcode, DonationForms};

require __DIR__ . '/bootstrap.php';

$form  = make_form( array( 'custom_fields' => array( array( 'key' => 'aaaaaaaaaaaa', 'label' => 'Why?', 'type' => 'text', 'required' => 1 ) ), 'donor_phone' => 1 ) );
$plain = make_form();
$page  = home_url( '/?p=1' );
$ip    = 0;
$give  = static function ( $changes = array(), $form_id = 0 ) use ( $plain, $page, &$ip ) {
	$_SERVER['REMOTE_ADDR'] = '10.' . wp_rand( 0, 255 ) . '.' . wp_rand( 0, 255 ) . '.' . ( ++$ip );
	$_POST = array_merge( array( 'campaign_id' => (string) ( $form_id ? $form_id : $plain ), 'currency' => 'USD', 'preset_amount' => 'USD:10.00', 'name' => 'Ada', 'email' => 'ada@example.test', 'return_to' => $page ), $changes );
	return outcome( array( Checkout::class, 'start' ) );
};
$session = static function () {
	routes( array( 'POST /v1/checkout-sessions' => array( 201, array( 'checkout_id' => 'chk_' . wp_generate_uuid4(), 'checkout_url' => 'https://sandbox-checkout.bachs.io/c/1' ) ) ) );
};

// A signed-out visitor on a cached page has no valid nonce.
wp_set_current_user( 0 );
$session();
same( $give(), 'https://sandbox-checkout.bachs.io/c/1', 'the donor reaches Bachs' );
$sent = requests( 'POST /v1/checkout-sessions' )[0]['body'];
same( $sent['pricing'], array( 'currency' => 'USD', 'amount' => '10.00' ), 'the chosen amount is sent' );
contains( $sent['success_url'], $page, 'the donor returns to the same page' );
$donation = Store::find_by_checkout_id( $GLOBALS['donation_test']['routes']['POST /v1/checkout-sessions'][1]['checkout_id'] );
same( $donation['environment'], 'sandbox', 'mode kept with the donation' );
same( $donation['campaign_title'], 'Clean water', 'form kept with the donation' );

$cases = array(
	'amount'      => array( 'preset_amount' => '' ),
	'minimum_usd' => array( 'custom_amount' => '0.50' ),
	'minimum_ngn' => array( 'currency' => 'NGN', 'preset_amount' => '', 'custom_amount' => '50' ),
	'email'       => array( 'email' => 'nope' ),
);
foreach ( $cases as $result => $changes ) {
	$to = $give( $changes );
	contains( $to, 'bachs_donation_result=' . $result, "result $result" );
	contains( $to, '#bachs-donation-' . $plain, "$result points at the form" );
}
contains( $give( array(), $form ), 'bachs_donation_result=question', 'missing answer' );
contains( $give( array( 'custom_fields' => array( 'aaaaaaaaaaaa' => 'x' ), 'phone' => '0801' ), $form ), 'bachs_donation_result=phone', 'bad phone' );
$session();
same( $give( array( 'custom_fields' => array( 'aaaaaaaaaaaa' => 'x' ), 'phone' => '+234 (801) 234-5678' ), $form ), 'https://sandbox-checkout.bachs.io/c/1', 'phone punctuation is fine' );
$session();
same( $give( array( 'preset_amount' => '', 'custom_amount' => '1,250.50' ) ), 'https://sandbox-checkout.bachs.io/c/1', 'thousands separator is fine' );
contains( wp_json_encode( requests( 'POST /v1/checkout-sessions' )[0]['body'] ), '1250.50', 'separator removed' );
contains( $give( array( 'preset_amount' => 'USD:3.00' ) ), 'bachs_donation_result=amount', 'an amount the form does not offer' );
$session();
$to = $give( array( 'website' => 'spam' ) );
same( array( $to, count( requests() ) ), array( $page, 0 ), 'bots go nowhere' );
lacks( $give( array( 'return_to' => 'https://evil.example/', 'email' => '' ) ), 'evil', 'other sites are never returned to' );
$to = $give( array( 'return_to' => add_query_arg( 'bachs_donation', 'old', $page ), 'email' => '' ) );
lacks( $to, 'bachs_donation=old', 'an old thank-you token is dropped' );

// WordPress reads some address arguments itself, and would answer "page not found".
wp_parse_str( (string) wp_parse_url( $give( array( 'email' => '' ) ), PHP_URL_QUERY ), $arguments );
global $wp;
same( array_values( array_diff( array_intersect( array_keys( $arguments ), $wp->public_query_vars ), array( 'p' ) ) ), array(), 'our address arguments are not WordPress ones' );

// Checkout address.
routes( array( 'POST /v1/checkout-sessions' => array( 201, array( 'checkout_id' => 'chk_' . wp_generate_uuid4(), 'checkout_url' => 'https://evil.example/c/1' ) ) ) );
contains( $give(), 'bachs_donation_result=unavailable', 'an unknown payment host is refused' );
check( Checkout::is_bachs_checkout_url( 'https://checkout.bachs.io/c/1' ), 'Sandbox accepts the main host' );
settings( array( 'environment' => 'live' ) );
check( Checkout::is_bachs_checkout_url( 'https://checkout.bachs.io/c/1' ), 'Live host' );
check( ! Checkout::is_bachs_checkout_url( 'https://sandbox-checkout.bachs.io/c/1' ), 'Live refuses the Sandbox host' );
settings( array( 'environment' => 'sandbox' ) );
routes( array( 'POST /v1/checkout-sessions' => 'timeout' ) );
contains( $give(), 'bachs_donation_result=unavailable', 'Bachs down' );

// Many people behind one address.
$_SERVER['REMOTE_ADDR'] = '10.9.' . wp_rand( 0, 255 ) . '.' . wp_rand( 0, 255 );
$limited = 0;
for ( $i = 0; $i < 42; $i++ ) {
	routes( array( 'POST /v1/checkout-sessions' => array( 201, array( 'checkout_id' => 'chk_' . wp_generate_uuid4(), 'checkout_url' => 'https://checkout.bachs.io/c/1' ) ) ) );
	$_POST = array( 'campaign_id' => (string) $plain, 'currency' => 'USD', 'preset_amount' => 'USD:10.00', 'name' => 'A', 'email' => 'a@example.test', 'return_to' => $page );
	$limited += false !== strpos( outcome( array( Checkout::class, 'start' ) ), 'rate_limited' ) ? 1 : 0;
}
same( $limited, 2, 'the limit starts after 40' );

// The form itself.
$view = static function ( $id, $query = array() ) {
	$_GET = $query;
	$html = Shortcode::render( array( 'id' => $id ) );
	$_GET = array();
	return $html;
};
$html = $view( $plain );
contains( $html, '$25', 'amounts have symbols' );
contains( $html, 'Test mode', 'Sandbox is marked' );
lacks( $html, '_wpnonce', 'no nonce to expire on cached pages' );
check( ! preg_match( '/name="preset_amount"[^>]*checked/', $html ), 'no amount is chosen for the donor' );
check( wp_style_is( 'bachs-donations-form', 'enqueued' ) && wp_script_is( 'bachs-donations-form', 'enqueued' ), 'styles load wherever the form is' );
$query = array( 'bachs_donation_result' => 'email', 'bachs_donation_on' => (string) $plain );
contains( $view( $plain, $query ), 'valid email', 'message on its own form' );
lacks( $view( $form, $query ), 'valid email', 'no message on other forms' );
$goal = make_form( array( 'goal_amount' => '100', 'goal_currency' => 'USD' ) );
$gift = make_donation( '25.00', 'USD', $goal );
webhook( 'collection.succeeded', payment( $gift ) );
$html = $view( $goal );
contains( $html, 'aria-valuenow="25"', 'goal percent' );
contains( $html, '1 gift<', 'gift count' );

// Coming back.
$gift = Store::create( 'USD', '25.00', 'Ada', 'ada@example.test', $plain, 'Clean water' );
$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->prefix . 'bachs_donations', array( 'campaign_title' => 'Clean <b>water' ), array( 'id' => $gift['id'] ) );
Store::set_checkout( $gift['id'], 'chk_back' . $gift['id'] );
$row  = again( $gift );
$back = array( 'bachs_donation' => $gift['token'] );
routes( array( 'GET /v1/checkout-sessions/chk_back' . $gift['id'] => array( 200, array( 'status' => 'open' ) ) ) );
contains( $view( $plain, $back ), 'data-bachs-pending', 'waiting message' );
lacks( $view( $form, $back ), 'data-bachs-pending', 'only on the form that was used' );
contains( $view( $plain, array( 'bachs_donation_cancel' => $gift['token'] ) ), 'nothing was taken', 'cancelled' );
webhook( 'collection.succeeded', payment( $row ) );
$html = $view( $plain, $back );
contains( $html, 'Thank you', 'thank-you panel' );
contains( $html, 'Clean &lt;b&gt;water', 'titles are escaped' );
lacks( $html, '<form', 'the form makes way' );
contains( $html, 'Give again', 'a way back' );

// The public page.
$campaign = make_form( array(), array( 'post_excerpt' => 'Short intro', 'post_content' => 'The story' ) );
$GLOBALS['wp_query'] = new WP_Query( array( 'p' => $campaign, 'post_type' => DonationForms::POST_TYPE ) );
$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
the_post();
$html = apply_filters( 'the_content', get_the_content() );
contains( $html, 'Short intro', 'introduction shown' );
same( substr_count( $html, '<form' ), 1, 'one form' );
lacks( $html, '<br />', 'no stray line breaks in the form' );
$html = apply_filters( 'the_content', '<!-- wp:bachs-donations/form {"formId":' . $plain . '} /-->' );
contains( $html, 'name="campaign_id" value="' . $plain . '"', 'block renders the form' );

finish( 'donors' );
