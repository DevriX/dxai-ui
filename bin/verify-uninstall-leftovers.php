<?php
/**
 * Uninstall removes what an import or a request left behind: the folders of imports in steps, the locks of requests that were
 * ended before they let them go, and the releases GitHub answered.
 *
 *   wp eval-file bin/verify-uninstall-leftovers.php
 *
 * It left the `dx-ui-job-…` folders (an import in steps keeps the uploaded ZIP there: Import_Job), the `dx_ui_round_lock_…` and
 * `dx_ui_site_address_lock` options a request held when the host ended it, and the releases cache, a site transient
 * (`_site_transient_dx_ui_github_releases`) its delete of `_transient_dx_ui_%` does not reach.
 *
 * uninstall.php is never run here: it removes the site's settings and copies the plugin to mu-plugins. The functions checked are
 * read out of it (they are defined there and nowhere else, as the plugin is not loaded when it runs) and run on what this suite
 * makes: folders under a folder of its own, its own options and the releases cache, put back as it was. The locks are checked only
 * on a site that has none of its own (SKIP of that part otherwise), since the function removes every one.
 *
 * @package DX_UI
 */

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

// The functions of uninstall.php this suite runs, read out of it by their tokens.
$wanted = array( 'dx_ui_remove_matching_dirs', 'dx_ui_rrmdir', 'dx_ui_delete_crawl_jobs' );
$tokens = token_get_all( (string) file_get_contents( DX_UI_DIR . 'uninstall.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$code   = '';
$count  = count( $tokens );
for ( $i = 0; $i < $count; $i++ ) {
	if ( ! is_array( $tokens[ $i ] ) || T_FUNCTION !== $tokens[ $i ][0] ) {
		continue;
	}
	$j = $i + 1;
	while ( is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
		++$j;
	}
	if ( ! is_array( $tokens[ $j ] ) || T_STRING !== $tokens[ $j ][0] || ! in_array( $tokens[ $j ][1], $wanted, true ) ) {
		continue;
	}
	$depth = 0;
	$text  = '';
	for ( $k = $i; $k < $count; $k++ ) {
		$piece = is_array( $tokens[ $k ] ) ? $tokens[ $k ][1] : $tokens[ $k ];
		$text .= $piece;
		if ( '{' === $piece || ( is_array( $tokens[ $k ] ) && in_array( $tokens[ $k ][0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
			++$depth;
		} elseif ( '}' === $piece ) {
			--$depth;
			if ( 0 === $depth ) {
				break;
			}
		}
	}
	$code .= $text . "\n";
	$i     = $k;
}
foreach ( $wanted as $name ) {
	if ( function_exists( $name ) ) {
		echo "SKIP: {$name}() is defined already in this request\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
		exit( 77 );
	}
}
eval( $code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- the functions of uninstall.php, which cannot be included: it removes the site's settings.
$found = array_values( array_filter( $wanted, 'function_exists' ) );
$expect( 'the functions are read out of uninstall.php', $wanted === $found, $found );

echo "\nThe folders an import leaves are removed, and nothing else\n";
if ( ! function_exists( 'dx_ui_remove_matching_dirs' ) || ! function_exists( 'dx_ui_rrmdir' ) ) {
	$expect( 'uninstall.php has a way to remove them', false );
} else {
	$root  = trailingslashit( get_temp_dir() ) . 'dx-ui-verify-uninstall-' . strtolower( wp_generate_password( 8, false, false ) );
	$apart = $root . '-apart';
	$job   = 'dx-ui-job-' . bin2hex( random_bytes( 16 ) );
	$link  = 'dx-ui-job-' . bin2hex( random_bytes( 16 ) );
	$make  = static function ( string $dir, string $file = 'x.txt' ): void {
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/' . $file, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a fixture file, removed below.
	};
	register_shutdown_function(
		static function () use ( $root, $apart ): void {
			foreach ( array( $root, $apart ) as $dir ) {
				if ( is_dir( $dir ) ) {
					dx_ui_rrmdir( $dir );
				}
			}
		}
	);
	$make( $root . '/' . $job, 'package.zip' );
	$make( $root . '/' . $job . '/nested' );
	$make( $root . '/dx-ui-job-short' );
	$make( $root . '/tmp-abcdefgh12' );
	$make( $root . '/dx-ui-tmp-0123456789abcdef' );
	$make( $root . '/assets' );
	$make( $apart );
	symlink( $apart, $root . '/' . $link ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_symlink -- a fixture link, removed below.
	dx_ui_remove_matching_dirs( $root, array( '/^tmp-[A-Za-z0-9]{8,32}$/', '/^dx-ui-job-[a-f0-9]{32}$/' ) );
	$left = array_values( array_diff( (array) scandir( $root ), array( '.', '..' ) ) );
	sort( $left );
	$expect( 'an import\'s folder (dx-ui-job- and 32 hex digits) goes, with what is in it', ! file_exists( $root . '/' . $job ) );
	$expect( 'and a work folder of the patterns given', ! file_exists( $root . '/tmp-abcdefgh12' ) );
	$expect( 'a folder of another name stays', in_array( 'dx-ui-job-short', $left, true ) && in_array( 'assets', $left, true ) && in_array( 'dx-ui-tmp-0123456789abcdef', $left, true ), $left );
	$expect( 'a link of that name is not followed: what it leads to stays', is_link( $root . '/' . $link ) && is_file( $apart . '/x.txt' ), $left );
}

echo "\nThe locks requests left go with the crawl jobs\n";
global $wpdb;
$theirs = (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- what the site has of its own, before.
	$wpdb->prepare(
		"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name = %s",
		$wpdb->esc_like( 'dx_ui_crawl_job_' ) . '%',
		$wpdb->esc_like( 'dx_ui_crawl_lock_' ) . '%',
		$wpdb->esc_like( 'dx_ui_team_lock_' ) . '%',
		$wpdb->esc_like( 'dx_ui_round_lock_' ) . '%',
		'dx_ui_site_address_lock'
	)
);
if ( ! function_exists( 'dx_ui_delete_crawl_jobs' ) ) {
	$expect( 'uninstall.php removes crawl jobs', false );
} elseif ( array() !== $theirs || false !== wp_next_scheduled( 'dx_ui_crawl_tick' ) || array() !== array_filter( _get_cron_array(), static fn( $hooks ) => isset( $hooks['dx_ui_crawl_tick'] ) ) ) {
	echo "  SKIP  the site has crawl jobs or locks of its own; they are not touched\n";
} else {
	$token = bin2hex( random_bytes( 16 ) );
	$mine  = array( 'dx_ui_round_lock_' . $token, 'dx_ui_site_address_lock', 'dx_ui_team_lock_999999991', 'dx_ui_crawl_lock_verify' . $token );
	foreach ( $mine as $name ) {
		add_option( $name, (string) time(), '', false );
	}
	add_option( 'dx_ui_crawl_job_verify' . $token, array( 'verify' => true ), '', false );
	add_option( 'dx_ui_round_locked_verify', 'not a lock', '', false );
	dx_ui_delete_crawl_jobs();
	$kept = array_values( array_filter( array_merge( $mine, array( 'dx_ui_crawl_job_verify' . $token ) ), static fn( $name ) => false !== get_option( $name, false ) ) );
	$expect( 'a round\'s lock, the site address\'s, a design\'s and a crawl\'s, and the crawl job, are gone', array() === $kept, $kept );
	$expect( 'an option whose name only begins the same stays', 'not a lock' === get_option( 'dx_ui_round_locked_verify' ) );
	foreach ( array_merge( $mine, array( 'dx_ui_crawl_job_verify' . $token, 'dx_ui_round_locked_verify' ) ) as $name ) {
		delete_option( $name );
	}
}

echo "\nThe releases cache goes\n";
$source = (string) file_get_contents( DX_UI_DIR . 'uninstall.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
// A statement of the file itself (not indented): run once, after the loop over the sites, as a site transient is the network's.
$expect( 'uninstall.php deletes the releases GitHub answered, a site transient, by the name Github_Updater keeps it under, once', 'dx_ui_github_releases' === \DX_UI\Update\Github_Updater::CACHE && 1 === preg_match_all( "/^delete_site_transient\\( 'dx_ui_github_releases' \\);$/m", $source ) );

printf( "\n%d passed, %d failed\n", $pass, $fail ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
if ( $fail > 0 ) {
	exit( 1 );
}
