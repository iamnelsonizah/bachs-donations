<?php
/**
 * Currency symbols, display, and the smallest gift Bachs accepts.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Money {
	public static function symbol( $currency ) {
		$symbols = array( 'USD' => '$', 'NGN' => '₦' );
		return isset( $symbols[ $currency ] ) ? $symbols[ $currency ] : $currency . ' ';
	}

	/** Format for people: $25, $25.50, ₦5,000. */
	public static function format( $amount, $currency ) {
		$amount = round( (float) $amount, 2 );
		return self::symbol( $currency ) . number_format_i18n( $amount, floor( $amount ) === $amount ? 0 : 2 );
	}

	/** Return the smallest gift for a currency. Bachs refuses less than $1 or ₦100. */
	public static function minimum( $currency ) {
		return (float) apply_filters( 'bachs_donations_minimum_amount', 'NGN' === $currency ? 100 : 1, $currency );
	}

	/**
	 * Return an amount as a plain decimal with two places, or false.
	 *
	 * The database keeps six decimal places, so trailing zeros are allowed.
	 */
	public static function normalize( $amount ) {
		if ( ! preg_match( '/^0*(\d{1,12})(?:\.(\d{1,2})0*)?$/', trim( (string) $amount ), $parts ) ) {
			return false;
		}
		$normalized = $parts[1] . '.' . str_pad( isset( $parts[2] ) ? $parts[2] : '', 2, '0' );
		return (float) $normalized > 0 ? $normalized : false;
	}

	public static function same( $left, $right ) {
		$left = self::normalize( $left );
		return false !== $left && $left === self::normalize( $right );
	}
}
