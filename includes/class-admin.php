<?php
/**
 * Fundraising dashboard, donation ledger, and reconciliation action.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin {
	public static function register_hooks() {
		// The menu must exist before its pages, or WordPress cannot open them.
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ), 9 );
		add_action( 'admin_menu', array( __CLASS__, 'register_ledger' ), 11 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_bachs_donations_reconcile', array( __CLASS__, 'reconcile' ) );
	}

	/** Load fundraising admin styles only on plugin screens. */
	public static function enqueue_assets( $hook_suffix ) {
		if ( false !== strpos( (string) $hook_suffix, 'bachs-donations' ) ) {
			wp_enqueue_style( 'bachs-donations-admin', plugins_url( 'assets/css/admin.css', BACHS_DONATIONS_FILE ), array(), BACHS_DONATIONS_VERSION );
			wp_enqueue_script( 'bachs-donations-admin', plugins_url( 'assets/js/admin.js', BACHS_DONATIONS_FILE ), array(), BACHS_DONATIONS_VERSION, true );
		}
	}

	public static function register_page() {
		add_menu_page(
			__( 'Fundraising', 'bachs-donations' ),
			__( 'Fundraising', 'bachs-donations' ),
			'edit_posts',
			'bachs-donations',
			array( __CLASS__, 'render_dashboard' ),
			'dashicons-heart',
			56
		);
		add_submenu_page( 'bachs-donations', __( 'Fundraising', 'bachs-donations' ), __( 'Overview', 'bachs-donations' ), 'edit_posts', 'bachs-donations', array( __CLASS__, 'render_dashboard' ) );
	}

	public static function register_ledger() {
		add_submenu_page( 'bachs-donations', __( 'Donations', 'bachs-donations' ), __( 'Donations', 'bachs-donations' ), 'manage_options', 'bachs-donations-ledger', array( __CLASS__, 'render_ledger' ) );
	}

	/** Mark screens that show test data. */
	public static function mode_badge() {
		return 'sandbox' === Settings::environment() ? '<span class="bachs-badge bachs-badge--test">' . esc_html__( 'Sandbox', 'bachs-donations' ) . '</span>' : '';
	}

	public static function status_label( $status ) {
		$labels = self::status_labels();
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	private static function status_labels() {
		return array(
			'paid'               => __( 'Paid', 'bachs-donations' ),
			'pending'            => __( 'Waiting', 'bachs-donations' ),
			'expired'            => __( 'Not paid', 'bachs-donations' ),
			'failed'             => __( 'Failed', 'bachs-donations' ),
			'session_error'      => __( 'Could not start', 'bachs-donations' ),
			'refunded'           => __( 'Refunded', 'bachs-donations' ),
			'partially_refunded' => __( 'Partly refunded', 'bachs-donations' ),
		);
	}

	private static function status_badges( $donation ) {
		$html = '<span class="bachs-badge bachs-badge--' . esc_attr( $donation['status'] ) . '">' . esc_html( self::status_label( $donation['status'] ) ) . '</span>';
		if ( '' !== $donation['dispute'] ) {
			$labels = array( 'open' => __( 'Disputed', 'bachs-donations' ), 'won' => __( 'Dispute won', 'bachs-donations' ), 'lost' => __( 'Dispute lost', 'bachs-donations' ) );
			$html  .= ' <span class="bachs-badge bachs-badge--dispute-' . esc_attr( $donation['dispute'] ) . '">' . esc_html( $labels[ $donation['dispute'] ] ) . '</span>';
		}
		return $html;
	}

	/** Show what was raised, recent gifts, and what is left to set up. */
	public static function render_dashboard() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage fundraising.', 'bachs-donations' ) );
		}
		$manager = current_user_can( 'manage_options' );
		$counts  = wp_count_posts( DonationForms::POST_TYPE );
		$forms   = isset( $counts->publish ) ? (int) $counts->publish : 0;
		$ready   = PaymentGateways::active()->is_configured();
		echo '<div class="wrap bachs-fundraising"><div class="bachs-heading"><h1>' . esc_html__( 'Fundraising', 'bachs-donations' ) . ' ' . self::mode_badge() . '</h1><button type="button" class="button button-primary" data-bachs-open-modal>' . esc_html__( 'Create a donation form', 'bachs-donations' ) . '</button></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		$failure = $manager ? get_transient( 'bachs_donations_checkout_error' ) : '';
		if ( $failure ) {
			echo '<div class="notice notice-error inline"><p><strong>' . esc_html__( 'The last donor could not reach the payment page.', 'bachs-donations' ) . '</strong> ' . esc_html( $failure ) . '</p></div>';
		}
		if ( ! $ready || ! $forms ) {
			echo '<section class="bachs-card"><h2>' . esc_html__( 'Get started', 'bachs-donations' ) . '</h2><ol class="bachs-steps">';
			echo '<li class="' . ( $ready ? 'is-done' : '' ) . '"><span class="bachs-step-mark" aria-hidden="true"></span><div><strong>' . esc_html__( 'Connect Bachs', 'bachs-donations' ) . '</strong><p>' . esc_html( $ready ? __( 'Your API key and webhook secret are saved.', 'bachs-donations' ) : ( $manager ? __( 'Add an API key, then connect the webhook.', 'bachs-donations' ) : __( 'Ask an administrator to connect the payment account.', 'bachs-donations' ) ) ) . '</p></div>' . ( ! $ready && $manager ? '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=bachs-donations-settings' ) ) . '">' . esc_html__( 'Open Payment Setup', 'bachs-donations' ) . '</a>' : '' ) . '</li>';
			echo '<li class="' . ( $forms ? 'is-done' : '' ) . '"><span class="bachs-step-mark" aria-hidden="true"></span><div><strong>' . esc_html__( 'Publish a donation form', 'bachs-donations' ) . '</strong><p>' . esc_html__( 'Each form gets its own page. You can also add it anywhere with the Donation form block.', 'bachs-donations' ) . '</p></div></li></ol></section>';
		}

		$totals  = DonationsStore::totals();
		$summary = DonationsStore::summary();
		echo '<div class="bachs-fundraising-cards">';
		foreach ( Settings::enabled_currencies() as $currency ) {
			$total = isset( $totals[ $currency ] ) ? $totals[ $currency ] : array( 'gifts' => 0, 'total' => 0 );
			self::summary_card( sprintf( __( 'Raised in %s', 'bachs-donations' ), $currency ), Money::format( $total['total'], $currency ), sprintf( _n( '%s gift', '%s gifts', $total['gifts'], 'bachs-donations' ), number_format_i18n( $total['gifts'] ) ) );
		}
		$monthly = MonthlyStore::summary();
		if ( Monthly::is_ready() || $monthly['gifts'] ) {
			$detail = sprintf( _n( '%s monthly gift', '%s monthly gifts', $monthly['gifts'], 'bachs-donations' ), number_format_i18n( $monthly['gifts'] ) );
			self::summary_card( __( 'Coming in each month', 'bachs-donations' ), Money::format( $monthly['total'], 'USD' ), $manager ? '<a href="' . esc_url( admin_url( 'admin.php?page=' . MonthlyAdmin::PAGE ) ) . '">' . esc_html( $detail ) . '</a>' : esc_html( $detail ) );
		}
		self::summary_card( __( 'Donors who finished paying', 'bachs-donations' ), $summary['donation_count'] ? number_format_i18n( $summary['paid_count'] / $summary['donation_count'] * 100 ) . '%' : '—', sprintf( __( '%1$s of %2$s', 'bachs-donations' ), number_format_i18n( $summary['paid_count'] ), number_format_i18n( $summary['donation_count'] ) ) );
		self::summary_card( __( 'Published forms', 'bachs-donations' ), number_format_i18n( $forms ), '<a href="' . esc_url( admin_url( 'admin.php?page=bachs-donations-forms' ) ) . '">' . esc_html__( 'Manage forms', 'bachs-donations' ) . '</a>' );
		echo '</div>';

		if ( $manager ) {
			$recent = DonationsStore::search( array( 'status' => 'paid', 'per_page' => 5 ) );
			echo '<section class="bachs-card"><div class="bachs-heading"><h2>' . esc_html__( 'Latest gifts', 'bachs-donations' ) . '</h2><a href="' . esc_url( admin_url( 'admin.php?page=bachs-donations-ledger' ) ) . '">' . esc_html__( 'All donations', 'bachs-donations' ) . '</a></div>';
			if ( ! $recent['rows'] ) {
				echo '<p class="description">' . esc_html__( 'Confirmed gifts appear here.', 'bachs-donations' ) . '</p>';
			} else {
				echo '<ul class="bachs-recent">';
				foreach ( $recent['rows'] as $donation ) {
					echo '<li><strong>' . esc_html( Money::format( $donation['amount'], $donation['currency'] ) ) . '</strong><span>' . esc_html( self::donor_label( $donation ) ) . '</span><span>' . esc_html( self::form_label( $donation ) ) . '</span><time>' . esc_html( sprintf( __( '%s ago', 'bachs-donations' ), human_time_diff( strtotime( $donation['created_at'] . ' UTC' ) ) ) ) . '</time></li>';
				}
				echo '</ul>';
			}
			echo '</section>';
		}
		DonationFormBuilder::render_modal();
		echo '</div>';
	}

	private static function donor_label( $donation ) {
		return '' !== $donation['donor_name'] ? $donation['donor_name'] : ( '' !== $donation['donor_email'] ? $donation['donor_email'] : __( 'Anonymous', 'bachs-donations' ) );
	}

	private static function form_label( $donation ) {
		return '' !== $donation['campaign_title'] ? $donation['campaign_title'] : __( 'General donation form', 'bachs-donations' );
	}

	public static function render_ledger() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to view donations.', 'bachs-donations' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification
		$text    = static function ( $key ) {
			return isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ) : '';
		};
		// phpcs:enable
		$filters = array(
			'environment' => in_array( $text( 'mode' ), array( 'sandbox', 'live' ), true ) ? $text( 'mode' ) : Settings::environment(),
			'status'      => 'disputed' === $text( 'status' ) || isset( self::status_labels()[ $text( 'status' ) ] ) ? $text( 'status' ) : '',
			'form'        => absint( $text( 'form' ) ),
			'plan'        => absint( $text( 'plan' ) ),
			'search'      => $text( 's' ),
			'page'        => max( 1, absint( $text( 'paged' ) ) ),
			'per_page'    => 50,
		);
		$result = DonationsStore::search( $filters );
		echo '<div class="wrap bachs-fundraising"><h1>' . esc_html__( 'Donations', 'bachs-donations' ) . ' ' . ( 'sandbox' === $filters['environment'] ? '<span class="bachs-badge bachs-badge--test">' . esc_html__( 'Sandbox', 'bachs-donations' ) . '</span>' : '' ) . '</h1>';
		Settings::render_notice();

		echo '<form method="get" class="bachs-filters"><input type="hidden" name="page" value="bachs-donations-ledger"><label><span class="screen-reader-text">' . esc_html__( 'Search donations', 'bachs-donations' ) . '</span><input type="search" name="s" value="' . esc_attr( $filters['search'] ) . '" placeholder="' . esc_attr__( 'Name, email or reference', 'bachs-donations' ) . '"></label>';
		self::filter( 'status', __( 'Status', 'bachs-donations' ), array( '' => __( 'Any status', 'bachs-donations' ), 'paid' => __( 'Paid', 'bachs-donations' ), 'pending' => __( 'Waiting', 'bachs-donations' ), 'expired' => __( 'Not paid', 'bachs-donations' ), 'refunded' => __( 'Refunded', 'bachs-donations' ), 'disputed' => __( 'Disputed', 'bachs-donations' ) ), $filters['status'] );
		$forms = array( '' => __( 'All forms', 'bachs-donations' ) );
		foreach ( get_posts( array( 'post_type' => DonationForms::POST_TYPE, 'post_status' => array( 'publish', 'draft', 'private', 'trash' ), 'posts_per_page' => 100, 'orderby' => 'title', 'order' => 'ASC' ) ) as $form ) {
			$forms[ $form->ID ] = $form->post_title;
		}
		self::filter( 'form', __( 'Form', 'bachs-donations' ), $forms, $filters['form'] ? $filters['form'] : '' );
		self::filter( 'mode', __( 'Mode', 'bachs-donations' ), array( 'live' => __( 'Live', 'bachs-donations' ), 'sandbox' => __( 'Sandbox', 'bachs-donations' ) ), $filters['environment'] );
		echo '<button class="button">' . esc_html__( 'Filter', 'bachs-donations' ) . '</button></form>';

		if ( ! $result['rows'] ) {
			$filtered = '' !== $filters['search'] || '' !== $filters['status'] || $filters['form'] || $filters['plan'];
			echo '<section class="bachs-card bachs-empty"><p>' . esc_html( $filtered ? __( 'No donations match these filters.', 'bachs-donations' ) : __( 'No donations yet. They appear here as soon as someone starts to give.', 'bachs-donations' ) ) . '</p></section></div>';
			return;
		}
		echo '<table class="widefat striped bachs-ledger"><thead><tr><th>' . esc_html__( 'Donor', 'bachs-donations' ) . '</th><th>' . esc_html__( 'Gift', 'bachs-donations' ) . '</th><th>' . esc_html__( 'Status', 'bachs-donations' ) . '</th><th>' . esc_html__( 'Form', 'bachs-donations' ) . '</th><th>' . esc_html__( 'Date', 'bachs-donations' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'bachs-donations' ) . '</span></th></tr></thead><tbody>';
		foreach ( $result['rows'] as $donation ) {
			self::render_row( $donation );
		}
		echo '</tbody></table>';
		$pages = paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $filters['page'], 'total' => (int) ceil( $result['total'] / $filters['per_page'] ) ) );
		echo '<div class="bachs-pages"><span>' . esc_html( sprintf( _n( '%s donation', '%s donations', $result['total'], 'bachs-donations' ), number_format_i18n( $result['total'] ) ) ) . '</span> ' . wp_kses_post( (string) $pages ) . '</div></div>';
	}

	private static function filter( $name, $label, $options, $current ) {
		echo '<label><span class="screen-reader-text">' . esc_html( $label ) . '</span><select name="' . esc_attr( $name ) . '">';
		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( (string) $value ) . '" ' . selected( (string) $current, (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></label>';
	}

	private static function render_row( $donation ) {
		$heads = array( __( 'Donor', 'bachs-donations' ), __( 'Gift', 'bachs-donations' ), __( 'Status', 'bachs-donations' ), __( 'Form', 'bachs-donations' ), __( 'Date', 'bachs-donations' ) );
		echo '<tr><td data-label="' . esc_attr( $heads[0] ) . '"><strong>' . esc_html( self::donor_label( $donation ) ) . '</strong>';
		if ( '' !== $donation['donor_name'] && '' !== $donation['donor_email'] ) {
			echo '<br><a href="' . esc_url( 'mailto:' . $donation['donor_email'] ) . '">' . esc_html( $donation['donor_email'] ) . '</a>';
		}
		$answers = json_decode( (string) $donation['donor_fields'], true );
		echo '<details class="bachs-donation-extra-responses"><summary>' . esc_html__( 'Details', 'bachs-donations' ) . '</summary><dl>';
		if ( '' !== $donation['donor_phone'] ) {
			echo '<dt>' . esc_html__( 'Phone', 'bachs-donations' ) . '</dt><dd><a href="' . esc_url( 'tel:' . $donation['donor_phone'] ) . '">' . esc_html( $donation['donor_phone'] ) . '</a></dd>';
		}
		foreach ( is_array( $answers ) ? $answers : array() as $answer ) {
			if ( isset( $answer['label'], $answer['value'] ) && is_string( $answer['label'] ) && is_string( $answer['value'] ) ) {
				echo '<dt>' . esc_html( $answer['label'] ) . '</dt><dd>' . nl2br( esc_html( $answer['value'] ) ) . '</dd>';
			}
		}
		echo '<dt>' . esc_html__( 'Reference', 'bachs-donations' ) . '</dt><dd><code>' . esc_html( $donation['reference'] ) . '</code></dd>';
		if ( '' !== $donation['charge_id'] ) {
			echo '<dt>' . esc_html__( 'Bachs payment', 'bachs-donations' ) . '</dt><dd><code>' . esc_html( $donation['charge_id'] ) . '</code></dd>';
		}
		if ( (int) $donation['receipt_number'] ) {
			echo '<dt>' . esc_html__( 'Receipt number', 'bachs-donations' ) . '</dt><dd>' . esc_html( Receipts::format_number( $donation['receipt_number'], $donation['environment'] ) ) . '</dd>';
		}
		if ( Receipts::available( $donation ) && '' !== $donation['donor_email'] ) {
			$year = Receipts::year( $donation );
			echo '<dt>' . esc_html__( 'Yearly summary', 'bachs-donations' ) . '</dt><dd><a href="' . esc_url( Receipts::admin_url( $donation, $year ) ) . '">' . esc_html( sprintf( __( 'All gifts in %s (PDF)', 'bachs-donations' ), $year ) ) . '</a></dd>';
		}
		echo '</dl></details></td>';
		echo '<td data-label="' . esc_attr( $heads[1] ) . '"><strong>' . esc_html( Money::format( $donation['amount'], $donation['currency'] ) ) . '</strong>' . ( 'once' !== $donation['frequency'] ? ' <span class="bachs-badge">' . esc_html__( 'Monthly', 'bachs-donations' ) . '</span>' : '' );
		if ( (float) $donation['refunded_amount'] > 0 ) {
			echo '<br><small>' . esc_html( sprintf( __( '%s refunded', 'bachs-donations' ), Money::format( $donation['refunded_amount'], $donation['currency'] ) ) ) . '</small>';
		} elseif ( 'partially_refunded' === $donation['status'] ) {
			echo '<br><small>' . esc_html__( 'See Bachs for the refunded amount', 'bachs-donations' ) . '</small>';
		}
		echo '</td><td data-label="' . esc_attr( $heads[2] ) . '">' . self::status_badges( $donation ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<td data-label="' . esc_attr( $heads[3] ) . '">' . esc_html( self::form_label( $donation ) ) . '</td><td data-label="' . esc_attr( $heads[4] ) . '">' . esc_html( get_date_from_gmt( $donation['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . '</td><td>';
		if ( in_array( $donation['status'], array( 'pending', 'expired', 'failed' ), true ) && '' !== $donation['checkout_id'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="bachs_donations_reconcile"><input type="hidden" name="donation_id" value="' . esc_attr( (string) $donation['id'] ) . '">';
			wp_nonce_field( 'bachs_donations_reconcile_' . (int) $donation['id'] );
			echo '<button class="button button-small">' . esc_html__( 'Check with Bachs', 'bachs-donations' ) . '</button></form>';
		} elseif ( Receipts::available( $donation ) ) {
			echo '<a class="button button-small" href="' . esc_url( Receipts::admin_url( $donation ) ) . '">' . esc_html__( 'Receipt', 'bachs-donations' ) . '</a>';
		}
		echo '</td></tr>';
	}

	public static function reconcile() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to reconcile donations.', 'bachs-donations' ) );
		}
		$id = isset( $_POST['donation_id'] ) ? absint( wp_unslash( $_POST['donation_id'] ) ) : 0;
		check_admin_referer( 'bachs_donations_reconcile_' . $id );
		$donation = DonationsStore::find_by_id( $id );
		$result   = is_array( $donation ) ? Reconciler::refresh( $donation, true ) : 'error';
		$messages = array(
			'paid'        => __( 'Bachs confirmed the payment.', 'bachs-donations' ),
			'pending'     => __( 'Bachs has not received this payment.', 'bachs-donations' ),
			'expired'     => __( 'The donor did not pay before the payment page expired.', 'bachs-donations' ),
			'failed'      => __( 'The payment was cancelled or failed.', 'bachs-donations' ),
			'unreachable' => __( 'Bachs did not answer. Try again in a minute.', 'bachs-donations' ),
			'error'       => __( 'Bachs could not find this payment. Check that the API key belongs to the same account and mode.', 'bachs-donations' ),
		);
		Settings::notice( isset( $messages[ $result ] ) ? $messages[ $result ] : self::status_label( $result ), 'paid' === $result ? 'success' : ( in_array( $result, array( 'error', 'unreachable' ), true ) ? 'error' : 'info' ) );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=bachs-donations-ledger' ) );
		exit;
	}

	/** Output one figure. $detail is safe HTML. */
	private static function summary_card( $label, $value, $detail = '' ) {
		echo '<div class="bachs-fundraising-card"><p>' . esc_html( $label ) . '</p><strong>' . esc_html( $value ) . '</strong><small>' . wp_kses_post( $detail ) . '</small></div>';
	}
}
