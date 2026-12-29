<?php
/** PDF receipts, yearly summaries, private links, and numbering. */

use BachsDonations\{Admin, DonationShortcode, DonationsStore as Store, Emails, Pdf, Privacy, Receipts, Settings};

require __DIR__ . '/bootstrap.php';

/** Read the text of a PDF back, one line per piece of text, and check its structure. */
function pdf_text( $file ) {
	check( 0 === strpos( $file, '%PDF-1.4' ) && '%%EOF' === substr( trim( $file ), -5 ), 'the file starts and ends like a PDF' );
	preg_match( '/startxref\n(\d+)/', $file, $start );
	check( 'xref' === substr( $file, (int) $start[1], 4 ), 'the index is where the file says' );
	preg_match_all( '/^(\d{10}) 00000 n $/m', substr( $file, (int) $start[1] ), $offsets );
	$objects = array();
	foreach ( $offsets[1] as $i => $offset ) {
		$head = ( $i + 1 ) . " 0 obj\n";
		if ( substr( $file, (int) $offset, strlen( $head ) ) !== $head ) {
			check( false, 'object ' . ( $i + 1 ) . ' is where the index says' );
		}
		$end               = strpos( $file, "\nendobj\n", (int) $offset );
		$body              = substr( $file, (int) $offset + strlen( $head ), $end - (int) $offset - strlen( $head ) );
		$objects[ $i + 1 ] = $body;
		if ( preg_match( '/^<< \/Length (\d+).*?>>\nstream\n/s', $body, $match ) ) {
			$objects[ $i + 1 ] = gzuncompress( substr( $body, strlen( $match[0] ), (int) $match[1] ) );
		}
	}
	$maps = array();
	foreach ( array( 'F1' => 8, 'F2' => 13 ) as $font => $number ) {
		preg_match_all( '/<(....)> <(....)>\n/', $objects[ $number ], $pairs );
		$maps[ $font ] = array_combine( $pairs[1], $pairs[2] );
	}
	$text = '';
	for ( $i = 15; isset( $objects[ $i ] ); $i += 2 ) {
		preg_match_all( '/\/(F[12]) \S+ Tf .*? <([0-9A-F]*)> Tj/', $objects[ $i ], $pieces, PREG_SET_ORDER );
		foreach ( $pieces as $piece ) {
			foreach ( '' === $piece[2] ? array() : str_split( $piece[2], 4 ) as $glyph ) {
				$text .= mb_convert_encoding( hex2bin( $maps[ $piece[1] ][ $glyph ] ), 'UTF-8', 'UTF-16BE' );
			}
			$text .= "\n";
		}
		$text .= "\f";
	}
	return $text;
}

/** Make a paid gift on a given day. */
function paid_gift( $changes = array(), $email = 'ada@example.test', $currency = 'USD' ) {
	global $wpdb;
	$gift = make_donation( 'USD' === $currency ? '25.00' : '5000.00', $currency, 0, $email );
	$wpdb->update( $wpdb->prefix . 'bachs_donations', array_merge( array( 'status' => 'paid', 'paid_at' => gmdate( 'Y-m-d H:i:s' ) ), $changes ), array( 'id' => $gift['id'] ) );
	return again( $gift );
}

$person = static function () {
	return 'donor-' . strtolower( wp_generate_password( 10, false ) ) . '@example.test';
};

// Switched off.
$gift = paid_gift();
check( ! Receipts::available( $gift ), 'receipts start switched off' );
same( Receipts::requested_file( $gift['public_token'], '', 0 ), null, 'no file while receipts are off' );
Emails::send_receipts( 'ada@example.test' );
same( mails(), array(), 'no links while receipts are off' );
lacks( html( static function () { echo DonationShortcode::render( array() ); } ), 'bachs_receipts=find', 'no link under the form while off' ); // phpcs:ignore
settings( array( 'receipts' => true, 'receipt_name' => 'Ìrètí Children’s Trust', 'receipt_address' => "12 Marina Road\nLagos", 'receipt_registration' => 'CAC/IT/12345', 'receipt_note' => 'Write to help@example.test' ) );

// One gift.
$gift = paid_gift( array( 'donor_name' => 'Adébọ́lá Ọṣun Ƙwarai', 'campaign_title' => 'Clean water' ), $person(), 'NGN' );
$file = Receipts::requested_file( $gift['public_token'], '', 0 );
$text = pdf_text( $file[1] );
foreach ( array( 'Ìrètí Children’s Trust', '12 Marina Road', 'Lagos', 'CAC/IT/12345', '₦5,000 NGN', 'Adébọ́lá Ọṣun Ƙwarai', 'Clean water', $gift['reference'], 'Write to help@example.test', 'TEST ONLY' ) as $expected ) {
	contains( $text, $expected, 'on the receipt' );
}
lacks( $text, 'tax', 'the plugin makes no tax claim itself' );
check( strlen( $file[1] ) < 120000, 'only the used letters are included: ' . strlen( $file[1] ) . ' bytes' );
check( (bool) preg_match( '/^receipt-test-\d{6}\.pdf$/', $file[0] ), 'file name ' . $file[0] );
$gift = again( $gift );
same( Receipts::number( $gift ), Receipts::number( $gift ), 'the number never changes' );
contains( pdf_text( Receipts::gift_file( $gift )[1] ), Receipts::number( $gift ), 'a second copy has the same number' );
same( Receipts::requested_file( str_repeat( 'a', 64 ), '', 0 ), null, 'an unknown token gives nothing' );
same( Receipts::requested_file( (string) $gift['id'], '', 0 ), null, 'an ID gives nothing' );

// Numbers.
$first  = paid_gift( array( 'environment' => 'live' ) );
$second = paid_gift( array( 'environment' => 'live' ) );
same( Store::receipt_number( $second ) - Store::receipt_number( $first ), -1, 'numbers follow the order they are issued in' );
same( Store::receipt_number( $first ), Store::receipt_number( again( $first ) ), 'an old copy of the record gets the same number' );
lacks( pdf_text( Receipts::gift_file( $first )[1] ), 'TEST', 'a live receipt is not marked as a test' );
check( (bool) preg_match( '/^\d{6}$/', Receipts::number( $first ) ), 'live numbers have no prefix' );

// Gifts whose amount is not settled.
foreach ( array( 'pending' => array( 'status' => 'pending' ), 'refunded' => array( 'status' => 'refunded', 'refunded_amount' => '25.00' ), 'disputed' => array( 'dispute' => 'open' ), 'refund of unknown size' => array( 'status' => 'partially_refunded' ) ) as $case => $changes ) {
	same( Receipts::requested_file( paid_gift( $changes )['public_token'], '', 0 ), null, "no receipt: $case" );
}
check( Receipts::available( paid_gift( array( 'dispute' => 'won' ) ) ), 'a won dispute has a receipt' );
$text = pdf_text( Receipts::gift_file( paid_gift( array( 'status' => 'partially_refunded', 'refunded_amount' => '10.00' ) ) )[1] );
contains( $text, '$15 USD', 'the refund is taken off' );
contains( $text, "Refunded\n\$10", 'the refund is shown' );

// Yearly summary.
$email = $person();
$zone  = static function () { return 'Africa/Lagos'; };
add_filter( 'pre_option_timezone_string', $zone );
paid_gift( array( 'paid_at' => '2024-12-31 23:30:00', 'campaign_title' => 'New year in Lagos' ), $email );
paid_gift( array( 'paid_at' => '2024-12-31 22:30:00', 'campaign_title' => 'Old year in Lagos' ), $email );
paid_gift( array( 'paid_at' => '2025-05-01 10:00:00', 'status' => 'partially_refunded', 'refunded_amount' => '5.00' ), $email );
paid_gift( array( 'paid_at' => '2025-06-01 10:00:00', 'donor_name' => 'Ada Newname' ), $email, 'NGN' );
paid_gift( array( 'paid_at' => '2025-07-01 10:00:00', 'status' => 'refunded', 'refunded_amount' => '25.00', 'campaign_title' => 'Returned' ), $email );
paid_gift( array( 'paid_at' => '2025-08-01 10:00:00', 'environment' => 'live', 'campaign_title' => 'Real money' ), $email );
paid_gift( array( 'paid_at' => '2025-09-01 10:00:00', 'campaign_title' => 'Someone else' ), $person() );
$text = pdf_text( Receipts::year_file( $email, 'sandbox', 2025 )[1] );
contains( $text, '$45 USD', 'dollars are added up, less refunds' );
contains( $text, '₦5,000 NGN', 'naira have their own total' );
contains( $text, 'New year in Lagos', 'the year follows the site’s time zone' );
contains( $text, 'Ada Newname', 'the latest name is used' );
foreach ( array( 'Old year in Lagos', 'Returned', 'Real money', 'Someone else', 'not included' ) as $wrong ) {
	lacks( $text, $wrong, 'left out of the summary' );
}
contains( pdf_text( Receipts::year_file( $email, 'live', 2025 )[1] ), 'Real money', 'live has its own summary' );
same( Receipts::year_file( $email, 'sandbox', 2019 ), null, 'no summary for a year without gifts' );
paid_gift( array( 'paid_at' => '2025-10-01 10:00:00', 'dispute' => 'open' ), $email );
$text = pdf_text( Receipts::year_file( $email, 'sandbox', 2025 )[1] );
contains( $text, '$45 USD', 'a disputed gift is not counted' );
contains( $text, 'are not included', 'the summary says that something is missing' );
remove_filter( 'pre_option_timezone_string', $zone );

$many = $person();
for ( $i = 0; $i < 60; $i++ ) {
	paid_gift( array( 'paid_at' => sprintf( '2023-%02d-10 10:00:00', 1 + $i % 12 ), 'campaign_title' => str_repeat( 'Long cause name ', 6 ) ), $many );
}
$text = pdf_text( Receipts::year_file( $many, 'sandbox', 2023 )[1] );
check( substr_count( $text, "\f" ) > 2, 'a long list goes on over more pages' );
same( substr_count( $text, "\$25\n" ), 60, 'every gift is listed once' );
contains( $text, '$1,500 USD', 'the total covers every page' );
contains( $text, 'Page 2 of ', 'pages are numbered' );

// Text that is hard to print.
$pdf = new Pdf( 'x' );
foreach ( $pdf->wrap( str_repeat( 'x', 400 ) . ' end', 200, 10 ) as $line ) {
	check( $pdf->width( $line, 10 ) <= 200, 'long words are cut to fit' );
}
$text = pdf_text( Receipts::gift_file( paid_gift( array( 'donor_name' => 'Zoë 😀 (a) \\ <b>' ) ) )[1] );
contains( $text, 'Zoë ? (a) \\ <b>', 'letters the font lacks become a question mark' );
contains( pdf_text( Receipts::sample_file()[1] ), 'TEST-000001', 'the sample works' );

// Links by email.
mails();
$ask = static function ( $email ) {
	$_GET                      = array( 'bachs_receipts' => 'find' );
	$_POST                     = array( 'email' => $email );
	$_SERVER['REQUEST_METHOD'] = 'POST';
	return outcome( array( Receipts::class, 'route' ) );
};
$known = $ask( strtoupper( $email ) );
$mail  = mails();
same( count( $mail ), 1, 'a donor gets one email' );
same( $ask( $person() ), $known, 'the answer is the same for a stranger' );
same( mails(), array(), 'a stranger gets no email' );
$_SERVER['REQUEST_METHOD'] = 'GET';
preg_match( '/bachs_receipts=([a-f0-9]{64})/', $mail[0]['message'], $link );
check( ! empty( $link[1] ), 'the email holds a private link' );
contains( pdf_text( Receipts::requested_file( '', $link[1], 2025 )[1] ), 'Ada Newname', 'the link opens the summary' );
same( Receipts::requested_file( '', str_repeat( 'b', 64 ), 2025 ), null, 'a wrong link opens nothing' );
same( Receipts::requested_file( '', 'find', 2025 ), null, 'the word "find" opens nothing' );
global $wpdb;
same( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->options WHERE option_name LIKE %s OR option_value LIKE %s", '%' . $link[1] . '%', '%' . $link[1] . '%' ) ), 0, 'the link itself is not stored' ); // phpcs:ignore

// Thank-you page and email.
settings( array( 'donor_email' => true ) );
$form = make_form();
$gift = make_donation( '25.00', 'USD', $form, $person() );
webhook( 'collection.succeeded', payment( $gift ) );
$gift = again( $gift );
contains( mails()[0]['message'], Receipts::gift_url( $gift ), 'the thank-you email links to the receipt' );
$_GET = array( 'bachs_donation' => $gift['public_token'] );
contains( DonationShortcode::render( array( 'id' => $form ) ), $gift['public_token'] . '" rel="nofollow">Download your receipt', 'the thank-you page links to the receipt' );
$_GET = array();
contains( DonationShortcode::render( array( 'id' => $form ) ), 'bachs_receipts=find', 'the form links to the receipts page' );

// Staff.
$download = static function ( $user, $id, $year = 0 ) {
	wp_set_current_user( $user );
	sign( 'bachs_donations_receipt' );
	$_GET = array( 'donation' => (string) $id, 'giving_year' => (string) $year );
	return outcome( array( Receipts::class, 'admin_download' ) );
};
$admin = make_user( 'administrator' );
contains( $download( make_user( 'editor' ), $gift['id'] ), 'not allowed', 'editors cannot download receipts' );
contains( $download( $admin, paid_gift( array( 'dispute' => 'open' ) )['id'] ), 'no receipt', 'staff cannot download a receipt that is not settled' );
contains( $download( $admin, $gift['id'], 1999 ), 'no receipt', 'an empty year is explained' );
$_REQUEST['_wpnonce'] = 'wrong';
$_GET                 = array( 'donation' => (string) $gift['id'] );
contains( outcome( array( Receipts::class, 'admin_download' ) ), 'stopped', 'a wrong nonce is refused' );
$_GET = array( 's' => $gift['reference'] );
$html = html( array( Admin::class, 'render_ledger' ) );
contains( $html, 'action=bachs_donations_receipt&#038;donation=' . $gift['id'], 'the list has a receipt button' );
contains( $html, 'giving_year=' . gmdate( 'Y' ), 'the list has the yearly summary' );
$_GET = array();

// Settings.
sign( 'bachs_donations_save_settings' );
$_POST = array( 'settings' => array( 'currencies' => array( 'USD' ), 'receipts' => '1', 'receipt_name' => ' <b>New</b> name ', 'receipt_address' => "One\nTwo", 'receipt_note' => str_repeat( 'ọ', 1200 ) ) );
outcome( array( Settings::class, 'save' ) );
same( Settings::receipt( 'receipt_name' ), 'New name', 'the name is cleaned' );
same( Settings::receipt( 'receipt_address' ), "One\nTwo", 'the address keeps its lines' );
same( Settings::receipt( 'receipt_note' ), str_repeat( 'ọ', 1000 ), 'a long note is cut between letters' );
settings( array( 'receipt_name' => '' ) );
same( Settings::receipt( 'receipt_name' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 'the site name is used when empty' );

// Erased donors.
$token  = $gift['public_token'];
$number = Receipts::number( $gift );
contains( wp_json_encode( Privacy::export_personal_data( $gift['donor_email'] ) ), $number, 'the export has the receipt number' );
Privacy::erase_personal_data( $gift['donor_email'] );
same( Receipts::requested_file( $token, '', 0 ), null, 'the old link stops working after erasure' );
$text = pdf_text( Receipts::gift_file( again( $gift ) )[1] );
contains( $text, 'Anonymous donor', 'an erased donor is not named' );
contains( $text, $number, 'the number is kept for the accounts' );
same( Store::received_from( '', 'sandbox' ), array(), 'erased donors are not one donor' );

finish( 'receipts' );
