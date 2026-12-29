<?php
/** Builder, list of donations, settings, reports, and privacy. */

use BachsDonations\{DonationsStore as Store, DonationForms, DonationFormBuilder as Builder, Admin, Settings, Reports, Privacy};

require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

$admin  = make_user( 'administrator' );
$editor = make_user( 'editor' );
$writer = make_user( 'contributor' );

// Editing keeps the author, date and address.
wp_set_current_user( $admin );
$form = make_form( array(), array( 'post_date' => '2026-01-05 10:00:00' ) );
$was  = get_post( $form );
$url  = get_permalink( $form );
wp_set_current_user( $editor );
sign( 'bachs_donations_save_form' );
$_POST = array( 'form_id' => (string) $form, 'form_title' => 'New title', 'form_excerpt' => 'Intro', 'form_content' => 'Story', 'form_status' => 'publish', 'bachs_form' => array( 'currencies' => array( 'USD' ), 'amounts' => array( 'USD' => '0.20,10' ), 'custom_amount' => 1 ) );
$to    = outcome( array( Builder::class, 'save' ) );
clean_post_cache( $form );
$now = get_post( $form );
same( $now->post_title, 'New title', 'title saved (' . $to . ')' );
same( array( $now->post_author, $now->post_date, get_permalink( $form ) ), array( $was->post_author, $was->post_date, $url ), 'author, date and address kept' );
same( DonationForms::settings( $form )['amounts']['USD'], array( '10.00' ), 'amounts below the Bachs minimum are dropped' );

// Duplicate, trash, undo.
$act = static function ( $do, $id ) {
	sign( 'bachs_donations_form_' . $do . $id );
	$_GET = array( 'do' => $do, 'form_id' => (string) $id );
	return outcome( array( Builder::class, 'form_action' ) );
};
$act( 'duplicate', $form );
$copies = get_posts( array( 'post_type' => DonationForms::POST_TYPE, 'post_status' => 'draft', 'author' => $editor, 'posts_per_page' => 5 ) );
same( count( $copies ), 1, 'copy made as a draft' );
same( DonationForms::settings( $copies[0]->ID )['currencies'], DonationForms::settings( $form )['currencies'], 'copy has the same settings' );
$act( 'trash', $form );
same( get_post_status( $form ), 'trash', 'trashed' );
$act( 'restore', $form );
same( get_post_status( $form ), 'publish', 'undo publishes it again' );
same( get_permalink( $form ), $url, 'undo keeps the address' );
wp_set_current_user( $writer );
contains( $act( 'trash', $form ), 'stopped:', 'others cannot trash it' );
same( get_post_status( $form ), 'publish', 'still published' );

// Money screens are for administrators.
wp_set_current_user( $editor );
foreach ( array( array( Admin::class, 'render_ledger' ), array( Admin::class, 'reconcile' ), array( Settings::class, 'render_page' ), array( Settings::class, 'save' ), array( Reports::class, 'render_page' ), array( BachsDonations\Connection::class, 'handle' ) ) as $callback ) {
	contains( outcome( static function () use ( $callback ) { html( $callback ); } ), 'stopped:', $callback[1] . ' refused to editors' );
	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}
}
$html = html( array( Admin::class, 'render_dashboard' ) );
lacks( $html, 'Latest gifts', 'editors do not see donors' );

// Every menu item opens a page.
wp_set_current_user( $admin );
$GLOBALS['pagenow'] = 'admin.php'; // phpcs:ignore
do_action( 'admin_menu' );
same( wp_list_pluck( $GLOBALS['submenu']['bachs-donations'], 0 ), array( 'Overview', 'Donation Forms', 'Donations', 'Monthly gifts', 'Reports', 'Payment Setup' ), 'menu order' );
foreach ( $GLOBALS['submenu']['bachs-donations'] as $item ) {
	check( (bool) has_action( get_plugin_page_hookname( $item[2], 'bachs-donations' ) ), "menu item {$item[0]} opens" );
}

// List of donations.
wp_set_current_user( $admin );
$mark = 'find-' . strtolower( wp_generate_password( 8, false ) ) . '@example.test';
$a    = make_donation( '25.00', 'USD', $form, $mark );
$b    = make_donation( '5000.00', 'NGN', 0, $mark );
webhook( 'collection.succeeded', payment( $a ) );
$list = static function ( $query ) {
	$_GET = $query;
	$html = html( array( Admin::class, 'render_ledger' ) );
	$_GET = array();
	return $html;
};
$html = $list( array( 's' => $mark ) );
contains( $html, '2 donations', 'search by email' );
contains( $html, '₦5,000', 'amount with symbol' );
contains( $html, 'Check with Bachs', 'unfinished gifts can be checked' );
$html = $list( array( 's' => $mark, 'status' => 'paid' ) );
contains( $html, '1 donation<', 'filter by status' );
contains( $list( array( 's' => $mark, 'form' => (string) $form ) ), '1 donation<', 'filter by form' );
contains( $list( array( 's' => $mark, 'mode' => 'live' ) ), 'No donations match', 'Live is separate' );
contains( $list( array( 's' => "%' OR 1=1 -- " ) ), 'No donations match', 'search is safe' );
contains( $list( array( 's' => '"><script>x' ) ), 'value="&quot;&gt;x"', 'search is escaped' );
routes( array( 'GET /v1/checkout-sessions/' . $b['checkout_id'] => paid_session( $b ) ) );
sign( 'bachs_donations_reconcile_' . $b['id'] );
$_POST = array( 'donation_id' => (string) $b['id'] );
outcome( array( Admin::class, 'reconcile' ) );
same( again( $b )['status'], 'paid', 'checking by hand confirms' );
contains( html( array( Settings::class, 'render_notice' ) ), 'confirmed the payment', 'and says so' );
contains( html( array( Admin::class, 'render_dashboard' ) ), 'Latest gifts', 'dashboard' );

// Settings.
$save = static function ( $values ) {
	sign( 'bachs_donations_save_settings' );
	$_POST = array( 'settings' => array_merge( array( 'environment' => 'sandbox', 'currencies' => array( 'USD' ), 'default_currency' => 'NGN' ), $values ) );
	outcome( array( Settings::class, 'save' ) );
	return html( array( Settings::class, 'render_notice' ) );
};
contains( $save( array( 'sandbox_secret_key' => 'sk_live_wrong1234' ) ), 'not saved', 'a Live key in the Sandbox field' );
same( Settings::api_key(), 'sk_sandbox_test1234', 'the old key stays' );
contains( $save( array( 'sandbox_secret_key' => 'sk_sandbox_newkey123', 'donor_email' => '1' ) ), 'Settings saved', 'saved' );
same( Settings::api_key(), 'sk_sandbox_newkey123', 'new key' );
same( Settings::default_currency(), 'USD', 'the first currency is one that is accepted' );
$save( array( 'remove' => array( 'live_secret_key', 'environment' ) ) );
same( Settings::api_key( 'live' ), '', 'key removed' );
same( Settings::environment(), 'sandbox', 'only secrets can be removed' );
$html = html( array( Settings::class, 'render_page' ) );
lacks( $html, 'sk_sandbox_newkey123', 'keys are never shown' );
lacks( $html, 'whsec_test', 'secrets are never shown' );

// Reports take refunds off.
$html = html( array( Reports::class, 'render_page' ) );
contains( $html, 'Fundraising Reports', 'reports' );
$before = Store::campaign_summary( $form )['totals']['USD'];
Store::apply_refund( $a['id'], 5.0, false );
same( (float) $before - (float) Store::campaign_summary( $form )['totals']['USD'], 5.0, 'totals are after refunds' );

// Privacy.
$export = wp_json_encode( Privacy::export_personal_data( $mark, 1 ) );
contains( $export, 'Partly refunded', 'export is readable' );
Privacy::erase_personal_data( $mark, 1 );
same( again( $a )['donor_email'], '', 'email erased' );
same( again( $a )['status'], 'partially_refunded', 'money records stay' );

finish( 'admin' );
