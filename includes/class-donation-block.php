<?php
/**
 * "Donation form" block, so editors can place a form without a shortcode.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DonationBlock {
	public static function register_hooks() {
		add_action( 'init', array( __CLASS__, 'register' ), 11 );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'add_forms' ) );
	}

	public static function register() {
		wp_register_script( 'bachs-donations-block', plugins_url( 'assets/js/block.js', BACHS_DONATIONS_FILE ), array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ), BACHS_DONATIONS_VERSION, true );
		register_block_type(
			'bachs-donations/form',
			array(
				'api_version'     => 2,
				'title'           => __( 'Donation form', 'bachs-donations' ),
				'description'     => __( 'Take donations with a form you made under Fundraising.', 'bachs-donations' ),
				'category'        => 'widgets',
				'icon'            => 'heart',
				'attributes'      => array( 'formId' => array( 'type' => 'integer', 'default' => 0 ) ),
				'editor_script'   => 'bachs-donations-block',
				'style'           => 'bachs-donations-form',
				'render_callback' => static function ( $attributes ) {
					return empty( $attributes['formId'] ) ? '' : DonationShortcode::render( array( 'id' => $attributes['formId'] ) );
				},
			)
		);
	}

	/** Give the block its list of published forms. */
	public static function add_forms() {
		$forms = array();
		foreach ( get_posts( array( 'post_type' => DonationForms::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => 100 ) ) as $form ) {
			$forms[] = array( 'value' => $form->ID, 'label' => html_entity_decode( get_the_title( $form ), ENT_QUOTES, 'UTF-8' ) );
		}
		wp_add_inline_script( 'bachs-donations-block', 'var BachsDonationForms = ' . wp_json_encode( $forms ) . ';', 'before' );
	}
}
