<?php
/**
 * Admin list of monthly gifts.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MonthlyAdmin {
	const PAGE = 'bachs-donations-monthly';

	public static function register_hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ), 11 );
		add_action( 'admin_post_bachs_donations_stop_monthly', array( __CLASS__, 'stop' ) );
	}

	public static function register_page() {
		add_submenu_page( 'bachs-donations', __( 'Monthly gifts', 'bachs-donations' ), __( 'Monthly gifts', 'bachs-donations' ), 'manage_options', self::PAGE, array( __CLASS__, 'render_page' ) );
	}

	private static function statuses() {
		return array(
			'active'   => __( 'Active', 'bachs-donations' ),
			'past_due' => __( 'Payment failed', 'bachs-donations' ),
			'unpaid'   => __( 'Unpaid', 'bachs-donations' ),
			'paused'   => __( 'Paused', 'bachs-donations' ),
			'canceled' => __( 'Ended', 'bachs-donations' ),
		);
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to view donations.', 'bachs-donations' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification
		$status = isset( $_GET['status'] ) && is_string( $_GET['status'] ) && isset( self::statuses()[ $_GET['status'] ] ) ? sanitize_key( $_GET['status'] ) : '';
		$search = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$page   = isset( $_GET['paged'] ) && is_scalar( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$result = MonthlyStore::search( $status, $search, $page );
		echo '<div class="wrap bachs-fundraising"><h1>' . esc_html__( 'Monthly gifts', 'bachs-donations' ) . ' ' . Admin::mode_badge() . '</h1>'; // phpcs:ignore WordPress.Security.EscapeOutput
		Settings::render_notice();
		if ( ! $result['total'] && '' === $status && '' === $search ) {
			echo '<section class="bachs-card bachs-empty">';
			if ( Monthly::is_ready() ) {
				echo '<p>' . esc_html__( 'No monthly gifts yet. Edit a donation form and switch on "Offer monthly gifts".', 'bachs-donations' ) . '</p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=bachs-donations-forms' ) ) . '">' . esc_html__( 'Donation Forms', 'bachs-donations' ) . '</a>';
			} else {
				echo '<p>' . esc_html__( 'Let donors give every month. Set up monthly giving first.', 'bachs-donations' ) . '</p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=bachs-donations-settings' ) ) . '">' . esc_html__( 'Open Payment Setup', 'bachs-donations' ) . '</a>';
			}
			echo '</section></div>';
			return;
		}
		echo '<form method="get" class="bachs-filters"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><label><span class="screen-reader-text">' . esc_html__( 'Search monthly gifts', 'bachs-donations' ) . '</span><input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Name or email', 'bachs-donations' ) . '"></label><label><span class="screen-reader-text">' . esc_html__( 'Status', 'bachs-donations' ) . '</span><select name="status"><option value="">' . esc_html__( 'Any status', 'bachs-donations' ) . '</option>';
		foreach ( self::statuses() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $status, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label><button class="button">' . esc_html__( 'Filter', 'bachs-donations' ) . '</button></form>';
		if ( ! $result['rows'] ) {
			echo '<section class="bachs-card bachs-empty"><p>' . esc_html__( 'No monthly gifts match these filters.', 'bachs-donations' ) . '</p></section></div>';
			return;
		}
		echo '<table class="widefat striped bachs-ledger"><thead><tr><th>' . esc_html__( 'Donor', 'bachs-donations' ) . '</th><th>' . esc_html__( 'Each month', 'bachs-donations' ) . '</th><th>' . esc_html__( 'Status', 'bachs-donations' ) . '</th><th>' . esc_html__( 'Form', 'bachs-donations' ) . '</th><th>' . esc_html__( 'Started', 'bachs-donations' ) . '</th><th>' . esc_html__( 'Next payment', 'bachs-donations' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'bachs-donations' ) . '</span></th></tr></thead><tbody>';
		foreach ( $result['rows'] as $plan ) {
			self::render_row( $plan );
		}
		echo '</tbody></table>';
		$pages = paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $page, 'total' => (int) ceil( $result['total'] / 50 ) ) );
		echo '<div class="bachs-pages"><span>' . esc_html( sprintf( _n( '%s monthly gift', '%s monthly gifts', $result['total'], 'bachs-donations' ), number_format_i18n( $result['total'] ) ) ) . '</span> ' . wp_kses_post( (string) $pages ) . '</div></div>';
	}

	private static function render_row( $plan ) {
		$running = 'canceled' !== $plan['status'];
		$labels  = self::statuses();
		$colors  = array( 'active' => 'paid', 'past_due' => 'failed', 'unpaid' => 'failed' );
		$date    = static function ( $utc ) {
			return $utc ? get_date_from_gmt( $utc, get_option( 'date_format' ) ) : '—';
		};
		echo '<tr><td><strong>' . esc_html( '' !== $plan['donor_name'] ? $plan['donor_name'] : ( '' !== $plan['donor_email'] ? $plan['donor_email'] : __( 'Anonymous', 'bachs-donations' ) ) ) . '</strong>';
		if ( '' !== $plan['donor_name'] && '' !== $plan['donor_email'] ) {
			echo '<br><a href="' . esc_url( 'mailto:' . $plan['donor_email'] ) . '">' . esc_html( $plan['donor_email'] ) . '</a>';
		}
		echo '</td><td><strong>' . esc_html( Money::format( $plan['amount'], $plan['currency'] ) ) . '</strong></td><td><span class="bachs-badge bachs-badge--' . esc_attr( isset( $colors[ $plan['status'] ] ) ? $colors[ $plan['status'] ] : 'ended' ) . '">' . esc_html( isset( $labels[ $plan['status'] ] ) ? $labels[ $plan['status'] ] : $plan['status'] ) . '</span></td><td>' . esc_html( '' !== $plan['campaign_title'] ? $plan['campaign_title'] : __( 'General donation form', 'bachs-donations' ) ) . '</td><td>' . esc_html( $date( $plan['created_at'] ) ) . '</td><td>';
		echo esc_html( $running ? $date( $plan['next_billed_at'] ) : '—' );
		if ( $running && $plan['ends_at_period_end'] ) {
			echo '<br><small>' . esc_html__( 'Ends on this date', 'bachs-donations' ) . '</small>';
		}
		echo '</td><td class="bachs-row-actions"><a class="button button-small" href="' . esc_url( admin_url( 'admin.php?page=bachs-donations-ledger&plan=' . (int) $plan['id'] ) ) . '">' . esc_html__( 'Payments', 'bachs-donations' ) . '</a>';
		if ( $running ) {
			echo ' <form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-bachs-confirm="' . esc_attr__( 'Stop this monthly gift? The card will not be charged again, and only the donor can start a new one.', 'bachs-donations' ) . '"><input type="hidden" name="action" value="bachs_donations_stop_monthly"><input type="hidden" name="plan_id" value="' . esc_attr( (string) $plan['id'] ) . '">';
			wp_nonce_field( 'bachs_donations_stop_monthly_' . (int) $plan['id'] );
			echo '<button class="button button-small button-link-delete">' . esc_html__( 'Stop', 'bachs-donations' ) . '</button></form>';
		}
		echo '</td></tr>';
	}

	public static function stop() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to stop monthly gifts.', 'bachs-donations' ) );
		}
		$id = isset( $_POST['plan_id'] ) ? absint( wp_unslash( $_POST['plan_id'] ) ) : 0;
		check_admin_referer( 'bachs_donations_stop_monthly_' . $id );
		$plan = MonthlyStore::find( $id );
		if ( $plan && Monthly::stop( $plan, 'Stopped by the organization' ) ) {
			Settings::notice( __( 'The monthly gift has ended. The donor will get an email about it.', 'bachs-donations' ) );
		} else {
			Settings::notice( __( 'Bachs did not confirm that the gift ended, so it may still be running. Try again, or cancel the subscription in the Bachs dashboard.', 'bachs-donations' ), 'error' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}
}
