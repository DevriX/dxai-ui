<?php
/**
 * A saved key that can no longer be read is told apart and kept, and a saved key can be removed.
 *
 *   wp eval-file bin/verify-secret-keys.php
 *
 * The keys are sealed with the site's AUTH_KEY and SECURE_AUTH_KEY (or DX_UI_SECRETS_KEY). When those changed, a saved key came
 * back as nothing: Settings showed the field as never filled in, and the next save of any setting wrote the empty text over it, so
 * it was gone even if the old security keys came back. And an empty field never removes a key (it means "leave it"), with nothing
 * else that did, so a saved key could not be taken away.
 *
 * A key sealed under other keys is made here the way a change of them leaves it: sealed with a key the site does not have. The
 * settings the suite reads are its own (pre_option), and what a save would write is caught and not written (pre_update_option), so
 * the site's settings and keys are never touched; the last check says they are as they were. Nothing leaves the machine.
 *
 * @package DX_UI
 */

use DX_UI\Security\Secret_Store;
use DX_UI\Settings\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$fail   = 0;
$pass   = 0;
$expect = static function ( string $what, bool $ok, $detail = '' ) use ( &$fail, &$pass ): void {
	if ( $ok ) {
		++$pass;
		echo "  ok    $what\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
		return;
	}
	++$fail;
	echo "  FAIL  $what" . ( $detail !== '' && $detail !== array() ? '  — ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) : '' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
};

$raw_option = static function (): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Options::OPTION_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
};
$before = $raw_option();

// A payload sealed under a key the site does not have: what a change of AUTH_KEY / SECURE_AUTH_KEY leaves behind.
$foreign = static function ( string $plain ): string {
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
};
$has_open = method_exists( Secret_Store::class, 'open' );
$open     = static fn( string $payload ) => $has_open ? Secret_Store::open( $payload ) : 'no Secret_Store::open()';

$lost_key  = 'sk-lost-' . bin2hex( random_bytes( 10 ) );
$good_key  = 'sk-good-' . bin2hex( random_bytes( 10 ) );
$figma_key = 'figd-' . bin2hex( random_bytes( 10 ) );
$lost      = $foreign( $lost_key );
$good      = Secret_Store::encrypt( $good_key );
$figma     = Secret_Store::encrypt( $figma_key );

echo "1. A key sealed under other keys is told apart from no key\n";
$expect( 'a key sealed here opens', $open( $good ) === $good_key );
$expect( 'an empty payload holds an empty text', $open( '' ) === '' );
$expect( 'a key sealed under other keys does not open: null, not an empty text', $open( $lost ) === null, (string) wp_json_encode( $open( $lost ) ) );
$expect( 'nor does text that is no payload', $open( 'not a sealed key!' ) === null && $open( base64_encode( 'short' ) ) === null ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
$expect( 'decrypt() still gives an empty text for it, as its callers expect', Secret_Store::decrypt( $lost ) === '' );

// The settings this suite reads, and what a save would write.
$fake    = array_merge(
	Options::defaults(),
	array(
		'anthropic_api_key' => $lost,
		'openai_api_key'    => $good,
		'figma_api_token'   => $figma,
	)
);
$written = null;
$read    = static function () use ( &$fake ) {
	return $fake;
};
// The write is caught and not made; what it would have written is what is read from then on, as after a real write.
$catch   = static function ( $value, $old ) use ( &$written, &$fake ) {
	$written = $value;
	if ( is_array( $value ) ) {
		$fake = $value;
	}
	return $old;
};
add_filter( 'pre_option_' . Options::OPTION_KEY, $read );
add_filter( 'pre_update_option_' . Options::OPTION_KEY, $catch, 10, 2 );

wp_set_current_user( 1 );
$call = static function ( string $method, array $body = array() ): array {
	$request = new WP_REST_Request( $method, '/' . DX_UI_REST_NAMESPACE . '/settings' );
	if ( $body !== array() ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
	}
	$response = rest_do_request( $request );
	$data     = $response->get_data();
	return array( $response->get_status(), is_array( $data ) && is_array( $data['settings'] ?? null ) ? $data['settings'] : array(), (string) wp_json_encode( $data ) );
};
// A save, as the screen sends it.
$save = static function ( array $body ) use ( $call, &$written ): array {
	$written = null;
	return $call( 'POST', $body );
};

echo "\n2. Settings says which saved key can't be read\n";
list( $status, $settings, $json ) = $call( 'GET' );
$expect( 'GET settings answers', 200 === $status, (string) $status );
$expect( 'the key that can\'t be read is not "configured"', false === ( $settings['anthropic_api_key_configured'] ?? null ) );
$expect( 'and is said to be saved but unreadable', true === ( $settings['anthropic_api_key_unreadable'] ?? null ), (string) wp_json_encode( $settings['anthropic_api_key_unreadable'] ?? null ) );
$expect( 'a key that opens is configured, not unreadable', true === ( $settings['openai_api_key_configured'] ?? null ) && false === ( $settings['openai_api_key_unreadable'] ?? null ) );
$expect( 'a field never filled in is neither', false === ( $settings['xai_api_key_configured'] ?? null ) && false === ( $settings['xai_api_key_unreadable'] ?? null ) );
$expect( 'the answer carries no key and no sealed payload', ! str_contains( $json, $good_key ) && ! str_contains( $json, $lost_key ) && ! str_contains( $json, $lost ) && ! str_contains( $json, $good ) );
$expect( 'an engine key that opens still counts', true === ( $settings['has_llm'] ?? null ) );

echo "\n3. Saving the other settings keeps the key that can't be read\n";
$screen                    = $settings;
$screen['anthropic_model'] = 'claude-verify-model';
$screen['test_provider']   = '';
list( $status, $settings ) = $save( $screen );
$expect( 'the save answers', 200 === $status, (string) $status );
$expect( 'the setting changed is written', is_array( $written ) && 'claude-verify-model' === ( $written['anthropic_model'] ?? '' ) );
$expect( 'the key that can\'t be read is written back as it was stored, not emptied', is_array( $written ) && ( $written['anthropic_api_key'] ?? null ) === $lost, is_array( $written ) ? (string) wp_json_encode( strlen( (string) ( $written['anthropic_api_key'] ?? '' ) ) ) : 'nothing written' );
$expect( 'so the screen still says it is there', true === ( $settings['anthropic_api_key_unreadable'] ?? null ) );
$expect( 'the keys that open still open, to the same text', is_array( $written ) && Secret_Store::decrypt( (string) ( $written['openai_api_key'] ?? '' ) ) === $good_key && Secret_Store::decrypt( (string) ( $written['figma_api_token'] ?? '' ) ) === $figma_key );

echo "\n4. An empty field leaves a key; Remove takes it away\n";
list( , $settings ) = $save( array( 'openai_api_key' => '', 'anthropic_api_key' => '' ) );
$expect( 'empty fields leave both keys as they were', is_array( $written ) && ( $written['anthropic_api_key'] ?? null ) === $lost && Secret_Store::decrypt( (string) ( $written['openai_api_key'] ?? '' ) ) === $good_key );
list( $status, $settings ) = $save( array( 'remove_secrets' => array( 'anthropic_api_key' ) ) );
$expect( 'removing the key that can\'t be read empties it', 200 === $status && is_array( $written ) && ( $written['anthropic_api_key'] ?? null ) === '', (string) $status );
$expect( 'and the screen no longer says one is saved', false === ( $settings['anthropic_api_key_unreadable'] ?? null ) && false === ( $settings['anthropic_api_key_configured'] ?? null ) );
$expect( 'the other keys stay', Secret_Store::decrypt( (string) ( $written['openai_api_key'] ?? '' ) ) === $good_key && Secret_Store::decrypt( (string) ( $written['figma_api_token'] ?? '' ) ) === $figma_key );
$expect( 'and so does the rest', 'claude-verify-model' === ( $written['anthropic_model'] ?? '' ) );
list( , $settings ) = $save( array( 'remove_secrets' => array( 'openai_api_key' ) ) );
$expect( 'a key that opens is removed too, and with it the last engine key', ( $written['openai_api_key'] ?? null ) === '' && false === ( $settings['openai_api_key_configured'] ?? null ) && false === ( $settings['has_llm'] ?? null ) );
list( , $settings ) = $save( array( 'remove_secrets' => array( 'figma_api_token' ), 'figma_api_token' => 'figd-new' ) );
$expect( 'a new key given with its removal is the one kept', Secret_Store::decrypt( (string) ( $written['figma_api_token'] ?? '' ) ) === 'figd-new' );
$kept = $fake;
$save( array( 'remove_secrets' => array( 'active_engine', 'not_a_field', 5, array( 'figma_api_token' ) ) ) );
$expect( 'what is not a key field is not removed, and nothing else changes', $written === $kept );
$save( array( 'remove_secrets' => 'figma_api_token' ) );
$expect( 'nor does a name that is not in a list', $written === $kept );

remove_filter( 'pre_option_' . Options::OPTION_KEY, $read );
remove_filter( 'pre_update_option_' . Options::OPTION_KEY, $catch, 10 );

echo "\n5. The screen\n";
$screen_js = (string) file_get_contents( DX_UI_DIR . 'assets/src/admin/screens/SettingsScreen.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$expect( 'Settings shows a key that can\'t be read, with why', str_contains( $screen_js, "'_unreadable'" ) && str_contains( $screen_js, 'AUTH_KEY and SECURE_AUTH_KEY' ) );
$expect( 'and removes a saved key by its own request, after asking', str_contains( $screen_js, 'remove_secrets: [ id ]' ) && str_contains( $screen_js, 'setSure( true )' ) );

echo "\n";
$after = $raw_option();
$expect( 'the site\'s own settings and keys are as they were', $after === $before );
if ( $after !== $before ) {
	// Never expected (every write above is caught), but if it was not, the site gets its settings back as they were.
	global $wpdb;
	$wpdb->update( $wpdb->options, array( 'option_value' => $before ), array( 'option_name' => Options::OPTION_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	wp_cache_delete( Options::OPTION_KEY, 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
}

printf( "\n%d passed, %d failed\n", $pass, $fail ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
if ( $fail > 0 ) {
	exit( 1 );
}
