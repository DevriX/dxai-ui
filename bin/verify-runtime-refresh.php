<?php
/**
 * The refresh of stored page scripts is done only when every script holds the current runtime.
 *
 *   wp eval-file bin/verify-runtime-refresh.php
 *
 * Motion_Runtime brings each stored page script (uploads/dx-ui/pattern-*.js) up to the current runtime, a batch per admin
 * page load, and marks the runtime version done when it has been through them all. It marked it done also when a script
 * could not be written — a file WP-CLI wrote as another user than the web server — so that page kept its old runtime, and
 * the fixes in the new one, and nothing tried again. `wp dx-ui refresh-runtime` did the same and reported success. A pass
 * with a script not read or not written now starts over an hour later, keeps its count across batches, and the command
 * fails.
 *
 * Works in a temporary folder of its own (the site's uploads are not touched) and puts the refresh's option back as it was.
 * Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Motion_Runtime;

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

if ( ! current_user_can( 'manage_options' ) ) {
	$admins = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
}

$base = untrailingslashit( get_temp_dir() ) . '/dxui-runtime-' . wp_generate_password( 8, false );
$dir  = $base . '/' . \DX_UI\Support\Upload_Paths::DIR;
wp_mkdir_p( $dir );
$to_temp = static function ( array $uploads ) use ( $base ): array {
	$uploads['basedir'] = $base;
	$uploads['error']   = false;

	return $uploads;
};
add_filter( 'upload_dir', $to_temp );

$saved = get_option( Motion_Runtime::REFRESH_OPTION, null );

$stale   = "window.pageCode = 1;\n/*! dx-ui motion runtime 000000000000 */\nold();\n/*! /dx-ui motion runtime */\nwindow.after = 2;\n";
$current = Motion_Runtime::refresh( $stale );
$expect( 'the test\'s old script is one refresh() changes', $current !== $stale && str_contains( $current, Motion_Runtime::version() ) );

$clear = static function () use ( $dir ): void {
	foreach ( (array) glob( $dir . '/*' ) as $path ) {
		if ( is_string( $path ) ) {
			@chmod( $path, 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}
};
$put = static function ( string $name, string $js ) use ( $dir ): void {
	file_put_contents( $dir . '/' . $name, $js ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
};
$read = static function ( string $name ) use ( $dir ): string {
	clearstatcache();

	return (string) @file_get_contents( $dir . '/' . $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
};
// A script the refresh cannot read: a link to a file that is not there. Unlike a file's mode, it holds when this runs as root.
$unreadable = static function ( string $name ) use ( $dir, $base ): void {
	symlink( $base . '/gone.js', $dir . '/' . $name );
};
$state = static fn() => get_option( Motion_Runtime::REFRESH_OPTION );

echo "A pass with a script it cannot read\n";
$clear();
$put( 'pattern-1.js', $stale );
$unreadable( 'pattern-2.js' );
$put( 'pattern-3.js', $current );
delete_option( Motion_Runtime::REFRESH_OPTION );
$before = time();
Motion_Runtime::maybe_refresh_stored();
$s = $state();
$expect( 'the script it can write is refreshed', $read( 'pattern-1.js' ) === $current );
$expect( 'the version is not marked done', is_array( $s ) && ( $s['version'] ?? '' ) === Motion_Runtime::version() && empty( $s['done'] ), (string) wp_json_encode( $s ) );
$expect( 'the script not refreshed is counted', is_array( $s ) && ( $s['failed'] ?? null ) === 1, (string) wp_json_encode( $s ) );
$expect( 'it starts over in an hour, from the first script', is_array( $s ) && ( $s['after'] ?? null ) === '' && ( $s['retry_at'] ?? 0 ) >= $before + 3600 && ( $s['retry_at'] ?? 0 ) <= time() + 3600, (string) wp_json_encode( $s ) );

echo "\nWithin the hour\n";
$put( 'pattern-4.js', $stale );
Motion_Runtime::maybe_refresh_stored();
$expect( 'nothing is looked at again', $read( 'pattern-4.js' ) === $stale && $state() === $s, (string) wp_json_encode( $state() ) );

echo "\nAfter the hour, with the script readable again\n";
unlink( $dir . '/pattern-2.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
$put( 'pattern-2.js', $stale );
update_option( Motion_Runtime::REFRESH_OPTION, array_merge( $s, array( 'retry_at' => time() - 1 ) ), false );
Motion_Runtime::maybe_refresh_stored();
$s = $state();
$expect( 'every script is refreshed', $read( 'pattern-2.js' ) === $current && $read( 'pattern-4.js' ) === $current && $read( 'pattern-1.js' ) === $current );
$expect( 'and the version is done, with nothing failed', is_array( $s ) && ! empty( $s['done'] ) && ( $s['failed'] ?? null ) === 0 && ! isset( $s['retry_at'] ), (string) wp_json_encode( $s ) );
Motion_Runtime::maybe_refresh_stored();
$expect( 'a done version is left alone', $state() === $s );

echo "\nA pass longer than one batch\n";
$clear();
for ( $i = 1000; $i < 1030; $i++ ) {
	$put( 'pattern-' . $i . '.js', $stale );
}
unlink( $dir . '/pattern-1003.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
$unreadable( 'pattern-1003.js' );
delete_option( Motion_Runtime::REFRESH_OPTION );
Motion_Runtime::maybe_refresh_stored();
$s = $state();
$expect( 'the first batch: not through, its failure kept', is_array( $s ) && empty( $s['done'] ) && ( $s['failed'] ?? null ) === 1 && ( $s['after'] ?? '' ) === 'pattern-1024.js' && ! isset( $s['retry_at'] ), (string) wp_json_encode( $s ) );
Motion_Runtime::maybe_refresh_stored();
$s = $state();
$expect( 'the last batch: the failure of the first is still counted, so it is not done', is_array( $s ) && empty( $s['done'] ) && ( $s['failed'] ?? null ) === 1 && isset( $s['retry_at'] ), (string) wp_json_encode( $s ) );
$expect( '…and every script it could write is refreshed', $read( 'pattern-1000.js' ) === $current && $read( 'pattern-1029.js' ) === $current );

echo "\nA new runtime version\n";
update_option(
	Motion_Runtime::REFRESH_OPTION,
	array(
		'version'  => 'an-older-one',
		'after'    => 'pattern-1010.js',
		'done'     => false,
		'failed'   => 4,
		'retry_at' => time() + 3000,
	),
	false
);
unlink( $dir . '/pattern-1003.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
$put( 'pattern-1003.js', $stale );
Motion_Runtime::maybe_refresh_stored();
$s = $state();
$expect( 'starts from the first script, with no wait and no count of the old one', is_array( $s ) && ( $s['version'] ?? '' ) === Motion_Runtime::version() && ( $s['failed'] ?? null ) === 0 && $read( 'pattern-1003.js' ) === $current, (string) wp_json_encode( $s ) );

echo "\nA script it cannot write\n";
$clear();
$put( 'pattern-7.js', $stale );
chmod( $dir . '/pattern-7.js', 0444 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
clearstatcache();
if ( is_writable( $dir . '/pattern-7.js' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
	echo "  skip  a read-only file is writable for this user (root): the unreadable script above covers the same state\n";
} else {
	delete_option( Motion_Runtime::REFRESH_OPTION );
	Motion_Runtime::maybe_refresh_stored();
	$s = $state();
	$expect( 'it is counted, and the version is not done', is_array( $s ) && empty( $s['done'] ) && ( $s['failed'] ?? null ) === 1 && $read( 'pattern-7.js' ) === $stale, (string) wp_json_encode( $s ) );
}

echo "\nwp dx-ui refresh-runtime\n";
if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
	$clear();
	$put( 'pattern-1.js', $stale );
	$unreadable( 'pattern-2.js' );
	delete_option( Motion_Runtime::REFRESH_OPTION );
	$run = WP_CLI::runcommand(
		'dx-ui refresh-runtime',
		array(
			'launch'     => false,
			'exit_error' => false,
			'return'     => 'all',
		)
	);
	$s   = $state();
	$expect( 'with a script it cannot read: it fails, and says so', is_object( $run ) && 1 === $run->return_code && str_contains( (string) $run->stderr, '1 could not be read or written' ), wp_json_encode( $run ) );
	$expect( '…and the version is not marked done', is_array( $s ) && empty( $s['done'] ) && ( $s['failed'] ?? null ) === 1 && isset( $s['retry_at'] ), (string) wp_json_encode( $s ) );
	$expect( '…but what it could write is refreshed', $read( 'pattern-1.js' ) === $current );
	unlink( $dir . '/pattern-2.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	$put( 'pattern-2.js', $stale );
	$run = WP_CLI::runcommand(
		'dx-ui refresh-runtime',
		array(
			'launch'     => false,
			'exit_error' => false,
			'return'     => 'all',
		)
	);
	$s   = $state();
	$expect( 'with every script written: success, and done', is_object( $run ) && 0 === $run->return_code && is_array( $s ) && ! empty( $s['done'] ) && ( $s['failed'] ?? null ) === 0 && $read( 'pattern-2.js' ) === $current, wp_json_encode( $run ) . ' ' . wp_json_encode( $s ) );
}

// Put everything back.
$clear();
@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
@rmdir( $base ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
remove_filter( 'upload_dir', $to_temp );
if ( null === $saved ) {
	delete_option( Motion_Runtime::REFRESH_OPTION );
} else {
	update_option( Motion_Runtime::REFRESH_OPTION, $saved, false );
}
$expect( 'the refresh\'s option is as it was', get_option( Motion_Runtime::REFRESH_OPTION, null ) === $saved );
$expect( 'the temporary folder is gone', ! file_exists( $base ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
