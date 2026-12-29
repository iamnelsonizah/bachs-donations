<?php
/**
 * Remove credentials on uninstall while retaining donation records for audit.
 *
 * @package BachsDonations
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'bachs_donations_settings' );
delete_option( 'bachs_donations_db_version' );
delete_option( 'bachs_donations_connection' );
delete_option( 'bachs_donations_products' );
delete_option( 'bachs_donations_webhook_status' );
delete_option( 'bachs_donations_flush_rules' );
delete_transient( 'bachs_donations_checkout_error' );
wp_clear_scheduled_hook( 'bachs_donations_check' );
