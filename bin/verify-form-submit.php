<?php
/**
 * The public form route stores what a form sends, and no more; it counts each visitor behind a trusted proxy as themselves
 * (Form_Controller).
 *
 *   wp eval-file bin/verify-form-submit.php
 *
 * POST /dx-ui/v1/forms/submit needs no login. It stored any number of fields of any size as an entry and mailed it to the
 * site's admin; it stored any page_id it was given; and behind a proxy listed as trusted it took the left end of
 * X-Forwarded-For — what the client wrote — as the visitor's address, so a bot could name a fresh one per request and never
 * reach the limit.
 *
 * Sends requests through the REST server as a visitor would. Mail is stopped (pre_wp_mail); the entries made here, and the
 * counts kept for the test addresses, are removed at the end. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Content\Content_Types;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$fail   = 0;
$pass   = 0;
$expect = static function ( string $what, bool $ok, string $detail = '' ) use ( &$fail, &$pass ): void {
	if ( $ok ) {
		++$pass;
		echo "  ok    $what\n";
	} else {
		++$fail;
		echo "  FAIL  $what" . ( $detail !== '' ? "  — $detail" : '' ) . "\n";
	}
};

$user   = get_current_user_id();
$remote = $_SERVER['REMOTE_ADDR'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
$mails  = 0;
$stop   = static function () use ( &$mails ): bool {
	++$mails;

	return true;
};
add_filter( 'pre_wp_mail', $stop );
wp_set_current_user( 0 );

$entries = static fn(): array => get_posts(
	array(
		'post_type'   => Content_Types::FORM_ENTRY,
		'post_status' => 'any',
		'numberposts' => -1,
		'fields'      => 'ids',
	)
);
$before = $entries();
$seen   = array();
// Addresses from the documentation ranges (RFC 5737 / 3849), so no real visitor's count is touched.
$send = static function ( array $body, string $ip = '192.0.2.10', string $forwarded = '' ) use ( &$seen ): WP_REST_Response {
	$_SERVER['REMOTE_ADDR'] = $ip;
	$request                = new WP_REST_Request( 'POST', '/' . DX_UI_REST_NAMESPACE . '/forms/submit' );
	$request->set_header( 'content-type', 'application/json' );
	if ( $forwarded !== '' ) {
		$request->set_header( 'x-forwarded-for', $forwarded );
	}
	$request->set_body( (string) wp_json_encode( $body ) );
	$seen[ $ip ] = true;

	return rest_ensure_response( rest_do_request( $request ) );
};
/** The count the route keeps for an address (its rate limit). */
$counted = static fn( string $ip ): int => (int) get_transient( 'dx_ui_form_' . md5( $ip ) );
$clear   = static function ( string $ip ): void {
	delete_transient( 'dx_ui_form_' . md5( $ip ) );
};
$stored = static function ( WP_REST_Response $r ): array {
	$id = (int) ( $r->get_data()['id'] ?? 0 );

	return $id > 0 ? (array) json_decode( (string) get_post_field( 'post_content', $id ), true ) : array();
};

$page = get_posts(
	array(
		'post_type'   => 'page',
		'post_status' => 'publish',
		'numberposts' => 1,
		'fields'      => 'ids',
	)
);
$made = array();
if ( $page === array() ) {
	$made[] = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Form check page' ) );
	$page   = array( end( $made ) );
}
$page  = (int) $page[0];
$draft = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Form check draft' ) );
$made[] = $draft;

echo "What a form sends is stored\n";
$clear( '192.0.2.10' );
$r = $send( array( 'name' => 'Ana', 'email' => 'ana@example.com', 'message' => "Hi,\nplease call.", 'page_id' => $page, 'nonce' => 'x', '_dxui_hp' => '' ) );
$e = $stored( $r );
$expect( 'a form\'s fields: stored, and mailed once', $r->get_status() === 200 && ( $e['name'] ?? '' ) === 'Ana' && ( $e['message'] ?? '' ) === "Hi,\nplease call." && $mails === 1, wp_json_encode( array( $r->get_status(), $e, $mails ) ) );
$expect( '…with the page it was sent from', (int) ( $e['page_id'] ?? 0 ) === $page && (int) get_post_meta( (int) ( $r->get_data()['id'] ?? 0 ), '_dx_ui_page_id', true ) === $page, wp_json_encode( $e ) );
$r = $send( array( 'name' => 'Ana', 'interests' => array( 'roofing', 'siding' ), 'page_id' => $page ) );
$expect( 'a field holding a list keeps the list', ( $stored( $r )['interests'] ?? null ) === array( 'roofing', 'siding' ), wp_json_encode( $stored( $r ) ) );
$fields = array();
for ( $i = 1; $i <= 30; $i++ ) {
	$fields[ "field_$i" ] = str_repeat( 'a', 900 );
}
$r = $send( $fields + array( 'page_id' => $page ) );
$expect( 'thirty fields of 900 characters: stored', $r->get_status() === 200 && count( $stored( $r ) ) === 31, (string) $r->get_status() );

echo "\nMore than a form sends is refused, and nothing stored or mailed\n";
$clear( '192.0.2.10' );
$count = count( $entries() );
$mail  = $mails;
$fields['field_31'] = 'one too many';
foreach ( array(
	'31 fields'                          => $fields,
	'a value of 10,001 characters'       => array( 'message' => str_repeat( 'a', 10001 ) ),
	'four values of 9,000 characters'    => array( 'a' => str_repeat( 'a', 9000 ), 'b' => str_repeat( 'b', 9000 ), 'c' => str_repeat( 'c', 9000 ), 'd' => str_repeat( 'd', 9000 ) ),
	'a field holding a field'            => array( 'name' => array( 'first' => array( 'deep' => 'x' ) ) ),
	'a name of 65 characters'            => array( str_repeat( 'n', 65 ) => 'x' ),
	'a name with nothing a name can hold' => array( '<>' => 'x' ),
) as $what => $body ) {
	$clear( '192.0.2.10' );
	$r = $send( $body + array( 'page_id' => $page ) );
	$expect( "$what: refused (413)", $r->get_status() === 413, $r->get_status() . ' ' . wp_json_encode( $r->get_data() ) );
}
$expect( '…none of them stored or mailed', count( $entries() ) === $count && $mails === $mail, ( count( $entries() ) - $count ) . ' stored, ' . ( $mails - $mail ) . ' mailed' );
$clear( '192.0.2.10' );
$limits = static fn(): array => array( 'value' => 20000, 'total' => 40000 );
add_filter( 'dx_ui_form_limits', $limits );
$r = $send( array( 'message' => str_repeat( 'a', 15000 ), 'page_id' => $page ) );
remove_filter( 'dx_ui_form_limits', $limits );
$expect( 'a site can raise the limits (dx_ui_form_limits)', $r->get_status() === 200, (string) $r->get_status() );

echo "\nThe page an entry names is one a visitor can see\n";
$clear( '192.0.2.10' );
foreach ( array( 'a draft' => $draft, 'no page' => 999999999, 'none' => 0 ) as $what => $id ) {
	$r = $send( array( 'name' => 'Ana', 'page_id' => $id ) );
	$expect( "$what: the entry is stored with no page", $r->get_status() === 200 && (int) ( $stored( $r )['page_id'] ?? -1 ) === 0, wp_json_encode( $stored( $r ) ) );
}

echo "\nEach visitor is counted as themselves\n";
foreach ( array( '192.0.2.20', '198.51.100.7', '203.0.113.9', '203.0.113.50', '2001:db8::5', '2001:db8:1::9' ) as $ip ) {
	$clear( $ip );
}
$send( array( 'name' => 'A' ), '192.0.2.20', '203.0.113.9' );
$expect( 'without a trusted proxy, X-Forwarded-For is not believed', $counted( '192.0.2.20' ) === 1 && $counted( '203.0.113.9' ) === 0 );
$trust = static fn(): array => array( '192.0.2.20', '198.51.100.0/24', '2001:db8::/48' );
add_filter( 'dx_ui_trusted_proxies', $trust );
$send( array( 'name' => 'A' ), '192.0.2.20', '203.0.113.50, 203.0.113.9' );
$expect( 'behind a trusted proxy: the address the proxy saw (the right end), not what the client wrote', $counted( '203.0.113.9' ) === 1 && $counted( '203.0.113.50' ) === 0 );
$send( array( 'name' => 'A' ), '192.0.2.20', '203.0.113.50, 198.51.100.7' );
$expect( 'through two trusted proxies (a listed range): the address the first one saw', $counted( '203.0.113.50' ) === 1 && $counted( '198.51.100.7' ) === 0 );
$send( array( 'name' => 'A' ), '2001:db8::5', '2001:db8:1::9' );
$expect( 'an IPv6 range too', $counted( '2001:db8:1::9' ) === 1 );
$send( array( 'name' => 'A' ), '192.0.2.20', 'not-an-address' );
$expect( 'a hop that is no address: the proxy\'s own', $counted( '192.0.2.20' ) === 2 );
remove_filter( 'dx_ui_trusted_proxies', $trust );
$clear( '203.0.113.9' );
for ( $i = 0; $i < 8; $i++ ) {
	$send( array( 'name' => 'A' ), '203.0.113.9' );
}
$r = $send( array( 'name' => 'A' ), '203.0.113.9' );
$o = $send( array( 'name' => 'A' ), '203.0.113.50' );
$expect( 'the ninth in ten minutes from one address is refused (429); another address is not', $r->get_status() === 429 && $o->get_status() === 200, $r->get_status() . ' / ' . $o->get_status() );

// What this check made: its entries, its pages, the counts of its addresses, the visitor it acted as.
foreach ( array_diff( $entries(), $before ) as $id ) {
	wp_delete_post( (int) $id, true );
}
foreach ( $made as $id ) {
	wp_delete_post( (int) $id, true );
}
foreach ( array_keys( $seen ) + array() as $ip ) {
	$clear( (string) $ip );
}
foreach ( array( '203.0.113.9', '203.0.113.50', '198.51.100.7', '2001:db8:1::9' ) as $ip ) {
	$clear( $ip );
}
remove_filter( 'pre_wp_mail', $stop );
if ( null === $remote ) {
	unset( $_SERVER['REMOTE_ADDR'] );
} else {
	$_SERVER['REMOTE_ADDR'] = $remote;
}
wp_set_current_user( $user );
$expect( 'the entries made here are gone', $entries() === $before );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
