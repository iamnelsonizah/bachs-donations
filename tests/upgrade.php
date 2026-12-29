<?php
/** Updating from 0.4.0 with old records. Uses its own tables. */

use BachsDonations\{DonationsStore as Store, Reconciler};

require __DIR__ . '/bootstrap.php';

global $wpdb;
$real         = $wpdb->prefix;
$wpdb->prefix = 'up' . wp_rand( 1000, 9999 ) . '_';
$table        = $wpdb->prefix . 'bachs_donations';
Store::install();
BachsDonations\MonthlyStore::install();
// Take the table back to 0.4.0.
foreach ( array( 'environment', 'refunded_amount', 'dispute', 'paid_at', 'next_check_at', 'check_count', 'frequency', 'plan_id', 'receipt_number' ) as $column ) {
	$wpdb->query( "ALTER TABLE $table DROP COLUMN $column" ); // phpcs:ignore WordPress.DB
}
$insert = static function ( $status, $checkout ) use ( $wpdb, $table ) {
	$now = gmdate( 'Y-m-d H:i:s' );
	$wpdb->insert( $table, array( 'reference' => 'don-' . wp_generate_uuid4(), 'public_token' => hash( 'sha256', wp_generate_uuid4() ), 'currency' => 'USD', 'amount' => '25.00', 'status' => $status, 'checkout_id' => $checkout, 'charge_id' => '', 'donor_name' => 'Ada', 'donor_email' => 'ada@example.test', 'created_at' => $now, 'updated_at' => $now ) );
	check( '' === $wpdb->last_error, 'old record added: ' . $wpdb->last_error );
	return $wpdb->insert_id;
};
$stuck = $insert( 'pending', 'chk_stuck' );
$never = $insert( 'pending', '' );
$paid  = $insert( 'paid', 'chk_paid' );

Store::install();
Store::upgrade_old_donations();
Store::upgrade_old_donations();
$row = Store::find_by_id( $stuck );
same( $row['environment'], 'sandbox', 'mode filled in' );
check( ! empty( $row['next_check_at'] ), 'stuck gifts are checked again' );
check( empty( Store::find_by_id( $never )['next_check_at'] ), 'gifts that never reached Bachs are left alone' );
same( Store::find_by_id( $paid )['status'], 'paid', 'paid gifts are untouched' );
same( Store::find_by_id( $paid )['frequency'], 'once', 'old gifts are one-time' );
$wpdb->query( "UPDATE $table SET next_check_at = '2020-01-01 00:00:00' WHERE id = $stuck" ); // phpcs:ignore WordPress.DB
routes( array( 'GET /v1/checkout-sessions/chk_stuck' => paid_session( $row ) ) );
Reconciler::run();
same( Store::find_by_id( $stuck )['status'], 'paid', 'a real gift stuck by the old bug is recovered' );

$wpdb->query( "DROP TABLE $table, {$wpdb->prefix}bachs_donation_events, {$wpdb->prefix}bachs_donation_plans" ); // phpcs:ignore WordPress.DB
$wpdb->prefix = $real;
finish( 'upgrade' );
