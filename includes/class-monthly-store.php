<?php
/**
 * Database access for monthly gifts. Each payment is a row in the donations table.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MonthlyStore {
	/** Statuses in which Bachs may still charge the card. */
	const RUNNING = array( 'active', 'trialing', 'past_due', 'unpaid', 'paused' );

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			subscription_id varchar(128) NOT NULL,
			environment varchar(10) NOT NULL DEFAULT '',
			token char(64) NOT NULL,
			donation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_id varchar(128) NOT NULL DEFAULT '',
			campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
			campaign_title varchar(191) NOT NULL DEFAULT '',
			donor_name varchar(191) NOT NULL DEFAULT '',
			donor_email varchar(191) NOT NULL DEFAULT '',
			currency varchar(10) NOT NULL,
			amount decimal(18,6) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'active',
			ends_at_period_end tinyint(1) NOT NULL DEFAULT 0,
			next_billed_at datetime NULL,
			checked_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY subscription_id (subscription_id),
			UNIQUE KEY token (token),
			KEY customer_id (customer_id),
			KEY donor_email (donor_email),
			KEY environment_status (environment,status),
			KEY next_billed_at (next_billed_at)
		) {$collate};"
		);
	}

	/**
	 * Create or update a monthly gift from the state Bachs reports.
	 *
	 * @param string $subscription_id Bachs subscription ID.
	 * @param array  $donation The donation that started it.
	 * @param array  $state customer_id, currency, amount, status, ends_at_period_end, next_billed_at.
	 * @return bool False when the database could not be updated.
	 */
	public static function save( $subscription_id, $donation, $state ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$new = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . self::table() . ' (subscription_id, environment, token, donation_id, customer_id, campaign_id, campaign_title, donor_name, donor_email, currency, amount, status, created_at, updated_at) VALUES (%s, %s, %s, %d, %s, %d, %s, %s, %s, %s, %s, %s, %s, %s)',
				$subscription_id,
				$donation['environment'],
				bin2hex( random_bytes( 32 ) ),
				$donation['id'],
				$state['customer_id'],
				$donation['campaign_id'],
				$donation['campaign_title'],
				$donation['donor_name'],
				$donation['donor_email'],
				$state['currency'],
				$state['amount'],
				$state['status'],
				$donation['created_at'],
				$now
			)
		);
		if ( false === $new ) {
			return false;
		}
		// "canceled" is final in Bachs, so late news about an earlier state is ignored.
		return false !== $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET customer_id = %s, amount = %s, ends_at_period_end = %d, next_billed_at = NULLIF(%s, ''), checked_at = %s, updated_at = %s, status = %s WHERE subscription_id = %s AND (status <> 'canceled' OR %s = 'canceled')",
				$state['customer_id'],
				$state['amount'],
				$state['ends_at_period_end'],
				'canceled' === $state['status'] ? '' : $state['next_billed_at'],
				$now,
				$now,
				$state['status'],
				$subscription_id,
				$state['status']
			)
		);
	}

	public static function find( $id ) {
		return self::find_by( 'id = %d', absint( $id ) );
	}

	public static function find_by_subscription( $subscription_id ) {
		return '' === $subscription_id ? null : self::find_by( 'subscription_id = %s', $subscription_id );
	}

	public static function find_by_token( $token ) {
		return is_string( $token ) && preg_match( '/^[a-f0-9]{64}$/', $token ) ? self::find_by( 'token = %s', $token ) : null;
	}

	private static function find_by( $where, $value ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE ' . $where, $value ), ARRAY_A );
	}

	/** Whether a Bachs customer has a monthly gift here. */
	public static function has_customer( $customer_id, $environment ) {
		global $wpdb;
		return '' !== $customer_id && (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE customer_id = %s AND environment = %s LIMIT 1', $customer_id, $environment ) );
	}

	/** Return a donor's monthly gifts that can still be charged. */
	public static function running_by_email( $email, $environment = '' ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE donor_email = %s AND donor_email <> '' AND status <> 'canceled' AND environment LIKE %s ORDER BY id", $email, $environment ? $environment : '%' ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/** Return every monthly gift of a donor, ended ones included. */
	public static function all_by_email( $email ) {
		global $wpdb;
		$rows = '' === $email ? array() : $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE donor_email = %s ORDER BY id', $email ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/** Return gifts whose payment date passed without news, least recently checked first. */
	public static function overdue( $limit ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status <> 'canceled' AND next_billed_at < %s AND (checked_at IS NULL OR checked_at < %s) ORDER BY checked_at LIMIT %d", gmdate( 'Y-m-d H:i:s', time() - 3 * HOUR_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', time() - 12 * HOUR_IN_SECONDS ), $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	public static function touch( $id ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'checked_at' => current_time( 'mysql', true ) ), array( 'id' => absint( $id ) ) );
	}

	/** Return one page of monthly gifts for the admin list. */
	public static function search( $status, $search, $page, $per_page = 50 ) {
		global $wpdb;
		$where = ' WHERE environment = %s';
		$args  = array( Settings::environment() );
		if ( '' !== $status ) {
			$where .= ' AND status = %s';
			$args[] = $status;
		}
		if ( '' !== $search ) {
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$where .= ' AND (donor_name LIKE %s OR donor_email LIKE %s OR subscription_id LIKE %s)';
			array_push( $args, $like, $like, $like );
		}
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . $where, $args ) );
		array_push( $args, $per_page, ( max( 1, $page ) - 1 ) * $per_page );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . $where . ' ORDER BY id DESC LIMIT %d OFFSET %d', $args ), ARRAY_A );
		return array( 'rows' => is_array( $rows ) ? $rows : array(), 'total' => $total );
	}

	/** Return the number of active monthly gifts and what they bring in each month. */
	public static function summary() {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS gifts, COALESCE(SUM(amount), 0) AS total FROM ' . self::table() . " WHERE environment = %s AND status = 'active' AND ends_at_period_end = 0", Settings::environment() ), ARRAY_A );
		return array( 'gifts' => (int) $row['gifts'], 'total' => (float) $row['total'] );
	}

	/** Remove donor details from monthly gifts that have ended. */
	public static function anonymize_by_email( $email ) {
		global $wpdb;
		return $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET donor_name = '', donor_email = '', token = SHA2(CONCAT(token, %s), 256) WHERE donor_email = %s AND status = 'canceled'", wp_generate_password( 32 ), $email ) );
	}

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'bachs_donation_plans';
	}
}
