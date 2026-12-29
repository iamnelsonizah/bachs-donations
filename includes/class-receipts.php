<?php
/**
 * PDF receipts for gifts, and yearly summaries for donors.
 *
 * Receipts are drawn when someone asks for them, from the donation record. A
 * refund made later is therefore always on the next copy.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Receipts {
	const GIFT = 'bachs_receipt';
	const PAGE = 'bachs_receipts';

	/** How long an emailed link to a donor's receipts works. */
	const LINK_DAYS = 7;

	public static function register_hooks() {
		add_action( 'template_redirect', array( __CLASS__, 'route' ), 1 );
		add_action( 'admin_post_bachs_donations_receipt', array( __CLASS__, 'admin_download' ) );
	}

	/* ---------- Which gifts get a receipt ---------- */

	public static function enabled() {
		return (bool) Settings::receipt( 'receipts' );
	}

	/**
	 * Whether the amount of a gift is settled enough to put on paper.
	 *
	 * A disputed gift can still go back to the donor. And Bachs cannot always
	 * tell how much was refunded in the gift's own currency.
	 */
	public static function available( $donation ) {
		return self::enabled() && is_array( $donation ) && DonationsStore::is_received( $donation['status'] ) && 'open' !== $donation['dispute'] && ! ( 'partially_refunded' === $donation['status'] && (float) $donation['refunded_amount'] <= 0 );
	}

	/** Return the printed number. Each mode counts up from 1. */
	public static function number( $donation ) {
		$number = self::format_number( DonationsStore::receipt_number( $donation ), $donation['environment'] );
		return '' !== $number ? $number : $donation['reference'];
	}

	/** Return a stored number as it is printed, or nothing when none was issued. */
	public static function format_number( $number, $environment ) {
		return $number ? ( 'sandbox' === $environment ? 'TEST-' : '' ) . str_pad( (string) $number, 6, '0', STR_PAD_LEFT ) : '';
	}

	/* ---------- Addresses ---------- */

	public static function gift_url( $donation ) {
		return add_query_arg( self::GIFT, $donation['public_token'], home_url( '/' ) );
	}

	public static function page_url( $token = 'find', $year = 0 ) {
		return add_query_arg( array_filter( array( self::PAGE => $token, 'giving_year' => $year ) ), home_url( '/' ) );
	}

	public static function admin_url( $donation, $year = 0 ) {
		return wp_nonce_url( add_query_arg( array_filter( array( 'action' => 'bachs_donations_receipt', 'donation' => (int) $donation['id'], 'giving_year' => $year ) ), admin_url( 'admin-post.php' ) ), 'bachs_donations_receipt' );
	}

	/** Make a private link to everything one donor gave. Only its hash is stored. */
	public static function make_link( $email ) {
		$token = bin2hex( random_bytes( 32 ) );
		set_transient( self::link_key( $token ), array( $email, Settings::environment() ), self::LINK_DAYS * DAY_IN_SECONDS );
		return self::page_url( $token );
	}

	/** @return array|null Email and mode, or null when the link is wrong or too old. */
	private static function read_link( $token ) {
		$link = preg_match( '/^[a-f0-9]{64}$/', $token ) ? get_transient( self::link_key( $token ) ) : false;
		return is_array( $link ) ? $link : null;
	}

	private static function link_key( $token ) {
		return 'bachs_donations_giving_' . substr( hash( 'sha256', $token ), 0, 40 );
	}

	/* ---------- Visitors ---------- */

	public static function route() {
		// phpcs:disable WordPress.Security.NonceVerification -- the token in the address is the proof.
		$get = static function ( $key ) {
			return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( $_GET[ $key ] ) : '';
		};
		if ( '' === $get( self::GIFT ) && '' === $get( self::PAGE ) ) {
			return;
		}
		if ( ! self::enabled() ) {
			MonthlyPage::page( __( 'Receipts are not available', 'bachs-donations' ), '<p>' . esc_html__( 'Please contact us for a receipt.', 'bachs-donations' ) . '</p>', 404 );
		}
		if ( 'find' === $get( self::PAGE ) ) {
			if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
				MonthlyPage::request_link( isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '', Emails::RECEIPTS_HOOK, self::page_url() );
			}
			MonthlyPage::page( __( 'Find your receipts', 'bachs-donations' ), self::find_html( isset( $_GET['sent'] ), isset( $_GET['limited'] ) ) );
		}
		$file = self::requested_file( $get( self::GIFT ), $get( self::PAGE ), absint( $get( 'giving_year' ) ) );
		if ( $file ) {
			self::download( $file );
		}
		$link = self::read_link( $get( self::PAGE ) );
		if ( $link ) {
			MonthlyPage::page( __( 'Your receipts', 'bachs-donations' ), self::list_html( $link[0], $link[1], $get( self::PAGE ) ) );
		}
		// phpcs:enable
		MonthlyPage::page( __( 'We could not open this receipt', 'bachs-donations' ), '<p>' . esc_html__( 'The link may be incomplete or too old, or the gift was refunded or is being disputed. You can ask for a new link.', 'bachs-donations' ) . '</p><p><a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Send me a new link', 'bachs-donations' ) . '</a></p>', 404 );
	}

	/** Return the file a visitor's link gives access to, as name and contents. */
	public static function requested_file( $gift_token, $page_token, $year ) {
		if ( '' !== $gift_token ) {
			$donation = DonationsStore::find_by_token( $gift_token );
			return self::available( $donation ) ? self::gift_file( $donation ) : null;
		}
		$link = $year ? self::read_link( $page_token ) : null;
		return $link ? self::year_file( $link[0], $link[1], $year ) : null;
	}

	private static function find_html( $sent, $limited ) {
		if ( $sent ) {
			return '<p role="status">' . esc_html__( 'If you gave with that address, a link is on its way. It can take a few minutes. Check your spam folder too.', 'bachs-donations' ) . '</p>';
		}
		return MonthlyPage::email_form( self::page_url(), __( 'Enter the email address you gave with. We will send you a private link to your receipts and yearly summaries.', 'bachs-donations' ), $limited );
	}

	private static function list_html( $email, $environment, $token ) {
		$gifts = DonationsStore::received_from( $email, $environment );
		if ( ! $gifts ) {
			return '<p>' . esc_html__( 'There are no gifts to show.', 'bachs-donations' ) . '</p>';
		}
		$years = array();
		foreach ( $gifts as $gift ) {
			$years[ self::year( $gift ) ][] = $gift;
		}
		$html = '<p>' . esc_html( sprintf( __( 'Gifts from %s', 'bachs-donations' ), $email ) ) . '</p>';
		foreach ( $years as $year => $rows ) {
			$html .= '<h2>' . esc_html( (string) $year ) . '</h2>';
			if ( array_filter( $rows, array( __CLASS__, 'available' ) ) ) {
				$html .= '<p><a href="' . esc_url( self::page_url( $token, $year ) ) . '">' . esc_html( sprintf( __( 'Download your %s summary (PDF)', 'bachs-donations' ), $year ) ) . '</a></p>';
			}
			$html .= '<ul class="bachs-monthly-payments">';
			foreach ( $rows as $gift ) {
				$html .= '<li><span>' . esc_html( self::date( $gift ) ) . '</span><span>' . esc_html( Money::format( (float) $gift['amount'] - (float) $gift['refunded_amount'], $gift['currency'] ) ) . ' · ';
				$html .= self::available( $gift ) ? '<a href="' . esc_url( self::gift_url( $gift ) ) . '" aria-label="' . esc_attr( sprintf( __( 'Receipt for %s', 'bachs-donations' ), self::date( $gift ) ) ) . '">' . esc_html__( 'Receipt', 'bachs-donations' ) . '</a>' : esc_html__( 'Ask us', 'bachs-donations' );
				$html .= '</span></li>';
			}
			$html .= '</ul>';
		}
		return $html;
	}

	/* ---------- Staff ---------- */

	public static function admin_download() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to download receipts.', 'bachs-donations' ) );
		}
		check_admin_referer( 'bachs_donations_receipt' );
		$id   = isset( $_GET['donation'] ) ? absint( $_GET['donation'] ) : 0;
		$year = isset( $_GET['giving_year'] ) ? absint( $_GET['giving_year'] ) : 0;
		if ( ! $id ) {
			self::download( self::sample_file() );
		}
		$donation = DonationsStore::find_by_id( $id );
		$file     = null;
		if ( $donation && $year && '' !== $donation['donor_email'] ) {
			$file = self::year_file( $donation['donor_email'], $donation['environment'], $year );
		} elseif ( $donation && ! $year && self::available( $donation ) ) {
			$file = self::gift_file( $donation );
		}
		if ( ! $file ) {
			wp_die( esc_html__( 'There is no receipt for this gift. It may have been refunded or disputed.', 'bachs-donations' ) );
		}
		self::download( $file );
	}

	private static function download( $file ) {
		defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true );
		// Anything another plugin printed would damage the file.
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $file[0] . '"' );
		header( 'Content-Length: ' . strlen( $file[1] ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Referrer-Policy: no-referrer' );
		echo $file[1]; // phpcs:ignore WordPress.Security.EscapeOutput -- a PDF file.
		exit;
	}

	/* ---------- Documents ---------- */

	/** Draw the receipt for one gift. */
	public static function gift_file( $donation ) {
		$number = self::number( $donation );
		return self::draw_gift( $donation, $number, 'receipt-' . sanitize_file_name( strtolower( $number ) ) . '.pdf' );
	}

	/** Draw a receipt with made-up details, so staff can check their settings. */
	public static function sample_file() {
		$now = current_time( 'mysql', true );
		return self::draw_gift(
			array( 'environment' => 'sandbox', 'currency' => Settings::default_currency(), 'amount' => 'NGN' === Settings::default_currency() ? '25000' : '50', 'refunded_amount' => '0', 'donor_name' => 'Adébọ̀wálé Ọlájídé', 'donor_email' => 'donor@example.org', 'campaign_title' => __( 'Your cause name', 'bachs-donations' ), 'frequency' => 'once', 'reference' => 'don-example', 'paid_at' => $now, 'created_at' => $now ),
			'TEST-000001',
			'sample-receipt.pdf'
		);
	}

	private static function draw_gift( $donation, $number, $name ) {
		$title  = __( 'Donation receipt', 'bachs-donations' );
		$pdf    = new Pdf( $title . ' ' . $number );
		$y      = self::head( $pdf, $title, 'sandbox' === $donation['environment'] );
		$net    = (float) $donation['amount'] - (float) $donation['refunded_amount'];
		$amount = Money::format( $net, $donation['currency'] ) . ' ' . $donation['currency'];
		$pdf->box( 50, $y, 495, 66, '#eef4f1' );
		$pdf->text( __( 'Amount received', 'bachs-donations' ), 68, $y + 24, 9, '#55635c' );
		$pdf->text( $amount, 68, $y + 50, 22, '#1b2622', 'bold' );
		$y   += 100;
		$rows = array(
			array( __( 'Receipt number', 'bachs-donations' ), $number ),
			array( __( 'Date of gift', 'bachs-donations' ), self::date( $donation ) ),
			array( __( 'Received from', 'bachs-donations' ), self::donor( $donation ) ),
			array( __( 'For', 'bachs-donations' ), $donation['campaign_title'] ),
			array( __( 'Type', 'bachs-donations' ), 'once' === $donation['frequency'] ? __( 'One-time gift', 'bachs-donations' ) : __( 'Monthly gift', 'bachs-donations' ) ),
		);
		if ( (float) $donation['refunded_amount'] > 0 ) {
			$rows[] = array( __( 'Original gift', 'bachs-donations' ), Money::format( $donation['amount'], $donation['currency'] ) );
			$rows[] = array( __( 'Refunded', 'bachs-donations' ), Money::format( $donation['refunded_amount'], $donation['currency'] ) );
		}
		$rows[] = array( __( 'Reference', 'bachs-donations' ), $donation['reference'] );
		foreach ( $rows as $row ) {
			if ( '' !== $row[1] ) {
				$pdf->text( $row[0], 50, $y, 10, '#55635c' );
				$y = $pdf->paragraph( $row[1], 190, $y, 355, 10 ) + 7;
			}
		}
		self::foot( $pdf, $y );
		return array( $name, $pdf->output() );
	}

	/**
	 * Draw everything a donor gave in one calendar year.
	 *
	 * @return array|null Null when there is nothing to put on it.
	 */
	public static function year_file( $email, $environment, $year ) {
		if ( ! self::enabled() ) {
			return null;
		}
		$gifts = array();
		$left  = 0;
		foreach ( DonationsStore::received_from( $email, $environment ) as $gift ) {
			if ( self::year( $gift ) === (int) $year ) {
				self::available( $gift ) ? $gifts[] = $gift : $left++;
			}
		}
		if ( ! $gifts ) {
			return null;
		}
		$donor  = $gifts[0]; // The newest gift has the donor's latest name.
		$gifts  = array_reverse( $gifts );
		$totals = array();
		foreach ( $gifts as $gift ) {
			$sum                         = isset( $totals[ $gift['currency'] ] ) ? $totals[ $gift['currency'] ] : 0;
			$totals[ $gift['currency'] ] = $sum + (float) $gift['amount'] - (float) $gift['refunded_amount'];
		}
		$title = sprintf( __( 'Giving summary %s', 'bachs-donations' ), $year );
		$pdf   = new Pdf( $title );
		$y     = self::head( $pdf, $title, 'sandbox' === $environment );
		$pdf->text( __( 'Received from', 'bachs-donations' ), 50, $y, 10, '#55635c' );
		$y = $pdf->paragraph( self::donor( $donor ), 190, $y, 355, 10 ) + 4;
		$pdf->text( __( 'Period', 'bachs-donations' ), 50, $y, 10, '#55635c' );
		$pdf->text( (int) wp_date( 'Y' ) === (int) $year ? sprintf( __( '%1$s, up to %2$s', 'bachs-donations' ), $year, wp_date( get_option( 'date_format' ) ) ) : (string) $year, 190, $y );
		$y += 24;
		$pdf->box( 50, $y, 495, 34 + 26 * count( $totals ), '#eef4f1' );
		$pdf->text( __( 'Total received', 'bachs-donations' ), 68, $y + 22, 9, '#55635c' );
		foreach ( $totals as $currency => $total ) {
			$y += 26;
			$pdf->text( Money::format( $total, $currency ) . ' ' . $currency, 68, $y + 20, 18, '#1b2622', 'bold' );
		}
		$y += 66;
		$y  = self::table_head( $pdf, $y );
		foreach ( $gifts as $gift ) {
			$cause = $pdf->wrap( '' !== $gift['campaign_title'] ? $gift['campaign_title'] : __( 'General donation', 'bachs-donations' ), 200, 9 );
			if ( $y + 14 * count( $cause ) > 780 ) {
				$pdf->add_page();
				$y = self::table_head( $pdf, 60 );
			}
			$pdf->text( self::date( $gift ), 50, $y, 9 );
			$pdf->text( self::number( $gift ), 165, $y, 9 );
			$pdf->text( Money::format( (float) $gift['amount'] - (float) $gift['refunded_amount'], $gift['currency'] ), 545, $y, 9, '#1b2622', 'regular', 'right' );
			foreach ( $cause as $line ) {
				$pdf->text( $line, 260, $y, 9 );
				$y += 14;
			}
			$pdf->line( 50, $y - 6, 495, '#e7ecea' );
			$y += 8;
		}
		if ( $left ) {
			$y = $pdf->paragraph( __( 'Gifts that are disputed, or were partly refunded in another currency, are not included. Please contact us about them.', 'bachs-donations' ), 50, $y + 10, 495, 9, '#55635c' );
		}
		self::foot( $pdf, $y );
		$pdf->number_pages( $title . ' · ' . mb_substr( self::donor( $donor ), 0, 60 ) );
		return array( 'giving-summary-' . (int) $year . '.pdf', $pdf->output() );
	}

	private static function table_head( $pdf, $y ) {
		$pdf->text( __( 'Date', 'bachs-donations' ), 50, $y, 9, '#55635c', 'bold' );
		$pdf->text( __( 'Receipt', 'bachs-donations' ), 165, $y, 9, '#55635c', 'bold' );
		$pdf->text( __( 'For', 'bachs-donations' ), 260, $y, 9, '#55635c', 'bold' );
		$pdf->text( __( 'Amount', 'bachs-donations' ), 545, $y, 9, '#55635c', 'bold', 'right' );
		$pdf->line( 50, $y + 7, 495, '#9aa8a1' );
		return $y + 24;
	}

	/** Write the organization's details and the title. Returns where to go on. */
	private static function head( $pdf, $title, $test ) {
		$pdf->box( 0, 0, Pdf::WIDTH, 8, '#176b52' );
		$y = $pdf->paragraph( Settings::receipt( 'receipt_name' ), 50, 58, 495, 15, '#1b2622', 'bold' );
		if ( '' !== Settings::receipt( 'receipt_address' ) ) {
			$y = $pdf->paragraph( Settings::receipt( 'receipt_address' ), 50, $y, 495, 9, '#55635c' );
		}
		if ( '' !== Settings::receipt( 'receipt_registration' ) ) {
			$y = $pdf->paragraph( sprintf( __( 'Registration number: %s', 'bachs-donations' ), Settings::receipt( 'receipt_registration' ) ), 50, $y, 495, 9, '#55635c' );
		}
		$pdf->line( 50, $y + 6, 495 );
		$y += 44;
		$pdf->text( $title, 50, $y, 20, '#176b52', 'bold' );
		if ( $test ) {
			$y += 22;
			$pdf->text( __( 'TEST ONLY. No real money was received.', 'bachs-donations' ), 50, $y, 10, '#a12622', 'bold' );
		}
		return $y + 28;
	}

	private static function foot( $pdf, $y ) {
		$note   = Settings::receipt( 'receipt_note' );
		$issued = sprintf( __( 'Issued on %s', 'bachs-donations' ), wp_date( get_option( 'date_format' ) ) );
		$height = '' !== $note ? 13.5 * count( $pdf->wrap( $note, 495, 9 ) ) : 0;
		if ( $y + $height + 50 > 800 ) {
			$pdf->add_page();
			$y = 50;
		}
		$pdf->line( 50, $y + 10, 495 );
		$y += 32;
		if ( '' !== $note ) {
			$y = $pdf->paragraph( $note, 50, $y, 495, 9 ) + 6;
		}
		$pdf->text( $issued, 50, $y, 8, '#55635c' );
	}

	private static function donor( $donation ) {
		return '' !== $donation['donor_name'] ? $donation['donor_name'] : ( '' !== $donation['donor_email'] ? $donation['donor_email'] : __( 'Anonymous donor', 'bachs-donations' ) );
	}

	private static function date( $donation ) {
		return get_date_from_gmt( self::paid_at( $donation ), get_option( 'date_format' ) );
	}

	/** The calendar year of a gift, in the site's own time zone. */
	public static function year( $donation ) {
		return (int) get_date_from_gmt( self::paid_at( $donation ), 'Y' );
	}

	private static function paid_at( $donation ) {
		return $donation['paid_at'] ? $donation['paid_at'] : $donation['created_at'];
	}
}
