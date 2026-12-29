<?php
/**
 * Durable donation and webhook event storage.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DonationsStore {
	/** Donations the organization holds money for. */
	const RECEIVED = "status IN ('paid','partially_refunded')";

	/** Install the donation tables without changing existing site tables. */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate = $wpdb->get_charset_collate();
		$donations = self::donations_table();
		$events = self::events_table();
		$sql_donations = "CREATE TABLE {$donations} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			public_token char(64) NOT NULL,
			reference varchar(128) NOT NULL,
			checkout_id varchar(128) NOT NULL DEFAULT '',
			charge_id varchar(128) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'pending',
			currency varchar(10) NOT NULL,
			amount decimal(18,6) NOT NULL,
			environment varchar(10) NOT NULL DEFAULT '',
			refunded_amount decimal(18,6) NOT NULL DEFAULT 0,
			dispute varchar(10) NOT NULL DEFAULT '',
			paid_at datetime NULL,
			next_check_at datetime NULL,
			check_count smallint(5) unsigned NOT NULL DEFAULT 0,
			frequency varchar(10) NOT NULL DEFAULT 'once',
			plan_id bigint(20) unsigned NOT NULL DEFAULT 0,
			receipt_number bigint(20) unsigned NOT NULL DEFAULT 0,
			campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
			campaign_title varchar(191) NOT NULL DEFAULT '',
			donor_name varchar(191) NOT NULL DEFAULT '',
			donor_email varchar(191) NOT NULL DEFAULT '',
			donor_phone varchar(32) NOT NULL DEFAULT '',
			donor_fields longtext NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY public_token (public_token),
			UNIQUE KEY reference (reference),
			KEY checkout_id (checkout_id),
			KEY charge_id (charge_id),
			KEY donor_email (donor_email),
			KEY next_check_at (next_check_at),
			KEY frequency_plan (frequency,plan_id),
			KEY environment_receipt (environment,receipt_number),
			KEY status_created (status,created_at),
			KEY campaign_status_currency (campaign_id,status,currency)
		) {$collate};";
		$sql_events = "CREATE TABLE {$events} (
			event_id varchar(128) NOT NULL,
			processed_at datetime NOT NULL,
			PRIMARY KEY  (event_id)
		) {$collate};";
		dbDelta( $sql_donations );
		dbDelta( $sql_events );
	}

	/**
	 * Prepare donations made before 0.5.0.
	 *
	 * Older versions could not confirm a payment, so every unfinished donation
	 * that reached Bachs is checked again.
	 */
	public static function upgrade_old_donations() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::donations_table() . " SET environment = %s WHERE environment = ''", Settings::environment() ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::donations_table() . " SET next_check_at = %s WHERE status IN ('pending','failed','expired') AND checkout_id <> '' AND next_check_at IS NULL", gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/** Whether the organization holds money for this donation. */
	public static function is_received( $status ) {
		return in_array( $status, array( 'paid', 'partially_refunded' ), true );
	}

	public static function create( $currency, $amount, $name, $email, $campaign_id = 0, $campaign_title = '', $phone = '', $custom_fields = array(), $frequency = 'once' ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$token = bin2hex( random_bytes( 32 ) );
		$reference = 'don-' . strtolower( wp_generate_uuid4() );
		$result = $wpdb->insert(
			self::donations_table(),
			array(
				'public_token' => $token,
				'reference'    => $reference,
				'status'       => 'pending',
				'currency'     => $currency,
				'amount'       => $amount,
				'environment'  => Settings::environment(),
				'frequency'    => 'month' === $frequency ? 'month' : 'once',
				'campaign_id'  => absint( $campaign_id ),
				'campaign_title' => sanitize_text_field( $campaign_title ),
				'donor_name'   => $name,
				'donor_email'  => $email,
				'donor_phone'  => sanitize_text_field( $phone ),
				'donor_fields' => wp_json_encode( is_array( $custom_fields ) ? $custom_fields : array() ),
				'created_at'   => $now,
				'updated_at'   => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( false === $result ) {
			throw new \RuntimeException( 'Donation record could not be created.' );
		}
		return array( 'id' => (int) $wpdb->insert_id, 'token' => $token, 'reference' => $reference );
	}

	/**
	 * Add a later payment of a monthly gift. The reference is unique per invoice.
	 *
	 * @return int|false New donation ID, 0 when it was already there, false on failure.
	 */
	public static function add_renewal( $plan, $reference, $amount, $charge_id, $paid_at ) {
		global $wpdb;
		$date  = gmdate( 'Y-m-d H:i:s', $paid_at );
		$added = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . self::donations_table() . " (public_token, reference, charge_id, status, currency, amount, environment, frequency, plan_id, campaign_id, campaign_title, donor_name, donor_email, donor_fields, paid_at, created_at, updated_at) VALUES (%s, %s, %s, 'paid', %s, %s, %s, 'renewal', %d, %d, %s, %s, %s, '[]', %s, %s, %s)",
				bin2hex( random_bytes( 32 ) ),
				$reference,
				$charge_id,
				$plan['currency'],
				$amount,
				$plan['environment'],
				$plan['id'],
				$plan['campaign_id'],
				$plan['campaign_title'],
				$plan['donor_name'],
				$plan['donor_email'],
				$date,
				$date,
				$date
			)
		);
		if ( false === $added ) {
			return false;
		}
		if ( $added ) {
			return (int) $wpdb->insert_id;
		}
		if ( '' !== $charge_id ) {
			// The invoice arrived before the payment that carries this ID.
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::donations_table() . " SET charge_id = %s WHERE reference = %s AND charge_id = ''", $charge_id, $reference ) );
		}
		return self::find_by_reference( $reference ) ? 0 : false;
	}

	public static function set_plan( $id, $plan_id ) {
		global $wpdb;
		return $wpdb->update( self::donations_table(), array( 'plan_id' => absint( $plan_id ) ), array( 'id' => absint( $id ) ) );
	}

	/** Return recent first payments that are not connected to their monthly gift yet. */
	public static function unlinked_monthly( $limit ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::donations_table() . " WHERE frequency = 'month' AND plan_id = 0 AND charge_id <> '' AND paid_at > %s ORDER BY id DESC LIMIT %d", gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ), $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/** Return every payment of one monthly gift, newest first. */
	public static function by_plan( $plan_id, $limit = 24 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::donations_table() . ' WHERE plan_id = %d AND ' . self::RECEIVED . ' ORDER BY created_at DESC LIMIT %d', absint( $plan_id ), $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/** Return everything one donor gave in one mode, newest first. */
	public static function received_from( $email, $environment ) {
		global $wpdb;
		$email = sanitize_email( $email );
		if ( '' === $email ) {
			return array(); // Erased donors have no address and must not be mixed up.
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::donations_table() . ' WHERE donor_email = %s AND environment = %s AND ' . self::RECEIVED . ' ORDER BY COALESCE(paid_at, created_at) DESC, id DESC', $email, $environment ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Return the receipt number of a donation, and give it the next one if needed.
	 *
	 * The lock keeps two receipts made at the same moment from sharing a number.
	 *
	 * @return int 0 when no number could be given.
	 */
	public static function receipt_number( $donation ) {
		if ( ! empty( $donation['receipt_number'] ) ) {
			return (int) $donation['receipt_number'];
		}
		global $wpdb;
		$table = self::donations_table();
		$lock  = 'bachs_receipt_' . md5( DB_NAME . $table );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
			return 0;
		}
		$next = 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(receipt_number) FROM {$table} WHERE environment = %s", $donation['environment'] ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET receipt_number = %d WHERE id = %d AND receipt_number = 0", $next, absint( $donation['id'] ) ) );
		$number = (int) $wpdb->get_var( $wpdb->prepare( "SELECT receipt_number FROM {$table} WHERE id = %d", absint( $donation['id'] ) ) );
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		return $number;
	}

	public static function set_checkout( $id, $checkout_id ) {
		global $wpdb;
		return $wpdb->update(
			self::donations_table(),
			array( 'checkout_id' => sanitize_text_field( $checkout_id ), 'updated_at' => current_time( 'mysql', true ), 'next_check_at' => gmdate( 'Y-m-d H:i:s', time() + Reconciler::SCHEDULE[0] * MINUTE_IN_SECONDS ) ),
			array( 'id' => absint( $id ), 'status' => 'pending' ),
			array( '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
	}

	public static function set_status( $id, $status ) {
		if ( ! in_array( $status, array( 'pending', 'session_error', 'failed', 'expired' ), true ) ) {
			return;
		}
		global $wpdb;
		return $wpdb->update(
			self::donations_table(),
			array( 'status' => $status, 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => absint( $id ), 'status' => 'pending' ),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);
	}

	/** Mark a donation paid only once, after external amount and currency checks. */
	public static function mark_paid( $id, $charge_id, $received = false ) {
		global $wpdb;
		return $wpdb->query(
			$wpdb->prepare(
				"UPDATE " . self::donations_table() . " SET status = 'paid', charge_id = %s, amount = COALESCE(NULLIF(%s, ''), amount), paid_at = %s, updated_at = %s, next_check_at = NULL WHERE id = %d AND status NOT IN ('paid','partially_refunded','refunded')",
				sanitize_text_field( $charge_id ),
				$received ? $received : '',
				current_time( 'mysql', true ),
				current_time( 'mysql', true ),
				absint( $id )
			)
		);
	}

	/**
	 * Take a refund off a received donation.
	 *
	 * @param int        $id Donation ID.
	 * @param float|null $amount Refunded amount, or null when it is not known.
	 * @param bool       $full Whether everything went back to the donor.
	 * @return int|false
	 */
	public static function apply_refund( $id, $amount, $full ) {
		global $wpdb;
		$total = $full ? 'amount' : $wpdb->prepare( 'LEAST(amount, refunded_amount + %f)', (float) $amount );
		// MySQL sets columns from left to right, so the status sees the new total.
		return $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::donations_table() . " SET refunded_amount = {$total}, status = IF(refunded_amount >= amount, 'refunded', 'partially_refunded'), updated_at = %s WHERE id = %d AND status IN ('paid','partially_refunded')",
				current_time( 'mysql', true ),
				absint( $id )
			)
		);
	}

	/** Record a dispute. A lost dispute means the money went back to the donor. */
	public static function set_dispute( $id, $state ) {
		global $wpdb;
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::donations_table() . " SET dispute = %s, updated_at = %s WHERE id = %d AND NOT (%s = 'open' AND dispute IN ('won','lost'))", $state, current_time( 'mysql', true ), absint( $id ), $state ) );
		return false !== $updated && 'lost' === $state ? self::apply_refund( $id, null, true ) : $updated;
	}

	/** Return unfinished donations whose next check is due. */
	public static function due_for_check( $limit ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::donations_table() . " WHERE next_check_at <= %s AND status IN ('pending','failed','expired') ORDER BY next_check_at LIMIT %d", gmdate( 'Y-m-d H:i:s' ), $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	public static function schedule_check( $id, $next, $count ) {
		global $wpdb;
		return $wpdb->update( self::donations_table(), array( 'next_check_at' => $next, 'check_count' => $count ), array( 'id' => absint( $id ) ) );
	}

	public static function find_by_id( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::donations_table() . ' WHERE id = %d', absint( $id ) ), ARRAY_A );
	}

	public static function find_by_token( $token ) {
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return null;
		}
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::donations_table() . ' WHERE public_token = %s', $token ), ARRAY_A );
	}

	public static function find_by_reference( $reference ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::donations_table() . ' WHERE reference = %s', sanitize_text_field( $reference ) ), ARRAY_A );
	}

	public static function find_by_checkout_id( $checkout_id ) {
		if ( ! is_string( $checkout_id ) || '' === $checkout_id || strlen( $checkout_id ) > 128 ) {
			return null;
		}
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::donations_table() . ' WHERE checkout_id = %s', $checkout_id ), ARRAY_A );
	}

	public static function find_by_charge_id( $charge_id ) {
		if ( '' === $charge_id || strlen( $charge_id ) > 128 ) {
			return null;
		}
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::donations_table() . ' WHERE charge_id = %s', $charge_id ), ARRAY_A );
	}

	/** Let work that did not finish be claimed again. */
	public static function forget_event( $event_id ) {
		global $wpdb;
		$wpdb->delete( self::events_table(), array( 'event_id' => $event_id ) );
	}

	/** Drop old claims. Bachs stops resending an event long before this. */
	public static function prune_events() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::events_table() . ' WHERE processed_at < %s', gmdate( 'Y-m-d H:i:s', time() - 180 * DAY_IN_SECONDS ) ) );
	}

	/** Claim a piece of work, such as one refund or one email. True only the first time. */
	public static function record_event_once( $event_id ) {
		if ( ! is_string( $event_id ) || '' === $event_id || strlen( $event_id ) > 128 ) {
			return false;
		}
		global $wpdb;
		$result = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . self::events_table() . ' (event_id, processed_at) VALUES (%s, %s)',
			$event_id,
				current_time( 'mysql', true )
			)
		);
		return 1 === (int) $result;
	}

	/**
	 * Return one page of the ledger and the number of matches.
	 *
	 * @param array $filters Environment, status, form, search, page, and per_page.
	 * @return array
	 */
	public static function search( $filters = array() ) {
		global $wpdb;
		$filters = array_merge( array( 'environment' => Settings::environment(), 'status' => '', 'form' => 0, 'search' => '', 'page' => 1, 'per_page' => 50 ), $filters );
		$where   = ' WHERE environment = %s';
		$args    = array( $filters['environment'] );
		if ( 'disputed' === $filters['status'] ) {
			$where .= " AND dispute <> ''";
		} elseif ( 'refunded' === $filters['status'] ) {
			$where .= " AND status IN ('refunded','partially_refunded')";
		} elseif ( '' !== $filters['status'] ) {
			$where .= ' AND status = %s';
			$args[] = $filters['status'];
		}
		if ( ! empty( $filters['plan'] ) ) {
			$where .= ' AND plan_id = %d';
			$args[] = absint( $filters['plan'] );
		}
		if ( $filters['form'] ) {
			$where .= ' AND campaign_id = %d';
			$args[] = absint( $filters['form'] );
		}
		if ( '' !== $filters['search'] ) {
			$like   = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$where .= ' AND (donor_name LIKE %s OR donor_email LIKE %s OR reference LIKE %s OR charge_id LIKE %s)';
			array_push( $args, $like, $like, $like, $like );
		}
		$total    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::donations_table() . $where, $args ) );
		$per_page = max( 1, absint( $filters['per_page'] ) );
		array_push( $args, $per_page, ( max( 1, absint( $filters['page'] ) ) - 1 ) * $per_page );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::donations_table() . $where . ' ORDER BY id DESC LIMIT %d OFFSET %d', $args ), ARRAY_A );
		return array( 'rows' => is_array( $rows ) ? $rows : array(), 'total' => $total );
	}

	/** Return money kept per currency, and the number of gifts, for this environment. */
	public static function totals() {
		global $wpdb;
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT currency, COUNT(*) AS gifts, SUM(amount - refunded_amount) AS total FROM ' . self::donations_table() . " WHERE environment = %s AND status IN ('paid','partially_refunded') GROUP BY currency", Settings::environment() ), ARRAY_A );
		$totals = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$totals[ $row['currency'] ] = array( 'gifts' => (int) $row['gifts'], 'total' => (float) $row['total'] );
		}
		return $totals;
	}

	/** Return a confirmed total without combining different charge currencies. */
	public static function campaign_total( $campaign_id, $currency ) {
		global $wpdb;
		return (float) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(amount - refunded_amount), 0) FROM ' . self::donations_table() . " WHERE campaign_id = %d AND currency = %s AND environment = %s AND status IN ('paid','partially_refunded')",
				absint( $campaign_id ),
				strtoupper( sanitize_text_field( $currency ) ),
				Settings::environment()
			)
		);
	}

	/** Return confirmed gift count and per-currency totals for one form. */
	public static function campaign_summary( $campaign_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT currency, COUNT(*) AS gift_count, COALESCE(SUM(amount - refunded_amount), 0) AS total FROM ' . self::donations_table() . " WHERE campaign_id = %d AND environment = %s AND status IN ('paid','partially_refunded') GROUP BY currency",
				absint( $campaign_id ),
				Settings::environment()
			),
			ARRAY_A
		);
		$summary = array( 'count' => 0, 'totals' => array() );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$currency = isset( $row['currency'] ) ? strtoupper( sanitize_text_field( $row['currency'] ) ) : '';
			if ( '' === $currency ) {
				continue;
			}
			$summary['count'] += absint( $row['gift_count'] );
			$summary['totals'][ $currency ] = (float) $row['total'];
		}
		return $summary;
	}

	/** Return simple ledger totals for the Fundraising dashboard. */
	public static function summary() {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS donation_count, COALESCE(SUM(CASE WHEN ' . self::RECEIVED . ' THEN 1 ELSE 0 END), 0) AS paid_count FROM ' . self::donations_table() . " WHERE environment = %s AND frequency <> 'renewal'",
				Settings::environment()
			),
			ARRAY_A
		);
		return is_array( $row ) ? array_map( 'absint', $row ) : array( 'donation_count' => 0, 'paid_count' => 0 );
	}

	/** Summarize attempts by currency and status for a date range. */
	public static function report_summary( $start_utc, $end_utc, $currency = '' ) {
		global $wpdb;
		list( $where, $args ) = self::report_where( $start_utc, $end_utc, $currency );
		$sql = 'SELECT currency, status, COUNT(*) AS donation_count, SUM(frequency = \'renewal\') AS renewal_count, COALESCE(SUM(CASE WHEN ' . self::RECEIVED . ' THEN amount - refunded_amount ELSE 0 END), 0) AS paid_total FROM ' . self::donations_table() . $where . ' GROUP BY currency, status';
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
	}

	/** Return confirmed daily totals grouped by UTC date and currency. */
	public static function report_daily( $start_utc, $end_utc, $currency = '' ) {
		global $wpdb;
		list( $where, $args ) = self::report_where( $start_utc, $end_utc, $currency );
		$sql = 'SELECT DATE(created_at) AS donation_day, currency, COUNT(*) AS gift_count, COALESCE(SUM(amount - refunded_amount), 0) AS total FROM ' . self::donations_table() . $where . ' AND ' . self::RECEIVED . ' GROUP BY DATE(created_at), currency ORDER BY donation_day DESC';
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
	}

	/** Return the highest-grossing forms per currency in a date range. */
	public static function report_forms( $start_utc, $end_utc, $currency = '' ) {
		global $wpdb;
		list( $where, $args ) = self::report_where( $start_utc, $end_utc, $currency );
		$sql = 'SELECT campaign_id, campaign_title, currency, COUNT(*) AS gift_count, COALESCE(SUM(amount - refunded_amount), 0) AS total FROM ' . self::donations_table() . $where . ' AND ' . self::RECEIVED . ' GROUP BY campaign_id, campaign_title, currency ORDER BY total DESC LIMIT 20';
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
	}

	/** Read one export page, keeping large CSV downloads bounded in memory. */
	public static function report_export_rows( $start_utc, $end_utc, $currency = '', $limit = 500, $offset = 0 ) {
		global $wpdb;
		list( $where, $args ) = self::report_where( $start_utc, $end_utc, $currency );
		$sql = 'SELECT created_at, campaign_title, reference, currency, amount, refunded_amount, frequency, status, donor_name, donor_email, donor_phone, donor_fields, receipt_number, environment FROM ' . self::donations_table() . $where . ' ORDER BY id ASC LIMIT %d OFFSET %d';
		$args[] = min( 1000, max( 1, absint( $limit ) ) );
		$args[] = max( 0, absint( $offset ) );
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
	}

	/** Build prepared date and optional-currency conditions for report queries. */
	private static function report_where( $start_utc, $end_utc, $currency ) {
		$where = ' WHERE created_at >= %s AND created_at < %s AND environment = %s';
		$args = array( $start_utc, $end_utc, Settings::environment() );
		$currency = strtoupper( sanitize_text_field( $currency ) );
		if ( in_array( $currency, array( 'USD', 'NGN' ), true ) ) {
			$where .= ' AND currency = %s';
			$args[] = $currency;
		}
		return array( $where, $args );
	}

	/** Return page of personal donation data for the WordPress privacy exporter. */
	public static function by_email( $email, $limit = 100, $offset = 0 ) {
		global $wpdb;
		$limit  = min( 500, max( 1, absint( $limit ) ) );
		$offset = max( 0, absint( $offset ) );
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, reference, receipt_number, environment, currency, amount, status, campaign_title, donor_name, donor_email, donor_phone, donor_fields, created_at FROM ' . self::donations_table() . ' WHERE donor_email = %s ORDER BY id ASC LIMIT %d OFFSET %d',
				sanitize_email( $email ),
				$limit,
				$offset
			),
			ARRAY_A
		);
	}

	/** Remove donor identifiers while retaining transaction history for accounting. */
	public static function anonymize_by_email( $email ) {
		global $wpdb;
		$email = sanitize_email( $email );
		$ids   = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::donations_table() . ' WHERE donor_email = %s', $email ) );
		if ( ! is_array( $ids ) ) {
			return false;
		}
		$affected = 0;
		foreach ( $ids as $id ) {
			try {
				$replacement_token = bin2hex( random_bytes( 32 ) );
			} catch ( \Throwable $exception ) {
				return false;
			}
			$result = $wpdb->update(
				self::donations_table(),
				array(
					'donor_name'   => '',
					'donor_email'  => '',
					'donor_phone'  => '',
					'donor_fields' => '{}',
					'public_token' => $replacement_token,
					'updated_at'   => current_time( 'mysql', true ),
				),
				array( 'id' => absint( $id ), 'donor_email' => $email ),
				array( '%s', '%s', '%s', '%s', '%s', '%s' ),
				array( '%d', '%s' )
			);
			if ( false === $result ) {
				return false;
			}
			$affected += (int) $result;
		}
		return $affected;
	}

	private static function donations_table() {
		global $wpdb;
		return $wpdb->prefix . 'bachs_donations';
	}

	private static function events_table() {
		global $wpdb;
		return $wpdb->prefix . 'bachs_donation_events';
	}
}
