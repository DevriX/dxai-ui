<?php
/**
 * What the plugin adds to a converted page's download: one shared motion runtime, and minified scripts.
 *
 *   wp eval-file bin/verify-shared-runtime.php
 *
 * Every imported page carried the motion runtime in its own uploads/dx-ui/pattern-{id}.js — a byte-identical
 * 67 KB file per page, downloaded again on every page of the site. A page whose script is the current runtime and nothing else now
 * loads the plugin's shared, minified copy (assets/js/motion-runtime.min.js, deferred in the head); a script that also holds
 * the design's own code, or an older runtime, is served whole as before. And each script of assets/js is served as the
 * minified copy the build made beside it (Support\Script_Files), never one older than its source.
 *
 * Where the build has not run (a checkout, the suites' site) there is no shared copy: then the check is that every page keeps
 * its own script. Fixtures (two pages and their scripts) are removed when the suite ends, however it ends.
 *
 * @package DX_UI
 */

use DX_UI\Blocks\Assets;
use DX_UI\Compiler\Motion_Runtime;
use DX_UI\Support\Script_Files;
use DX_UI\Support\Upload_Paths;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$fail   = 0;
$pass   = 0;
$expect = static function ( string $what, bool $ok, $detail = '' ) use ( &$fail, &$pass ): void {
	if ( $ok ) {
		++$pass;
		echo "  ok    $what\n";
	} else {
		++$fail;
		echo "  FAIL  $what" . ( $detail !== '' ? '  — ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) : '' ) . "\n";
	}
};

$posts = array();
$files = array();
register_shutdown_function(
	static function () use ( &$posts, &$files ): void {
		foreach ( $posts as $id ) {
			wp_delete_post( $id, true );
		}
		foreach ( $files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}
);

$runtime = Motion_Runtime::javascript();
wp_mkdir_p( Upload_Paths::path( Upload_Paths::DIR ) );
$script = static function ( string $code ) use ( &$files ): string {
	$path = Upload_Paths::path( Upload_Paths::DIR . '/verify-shared-runtime-' . count( $files ) . '-' . wp_generate_password( 6, false ) . '.js' );
	file_put_contents( $path, $code ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$files[] = $path;

	return $path;
};
$page = static function ( string $title, string $path ) use ( &$posts ): int {
	$id = (int) wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => $title,
			'post_content' => '<!-- wp:paragraph --><p>Page speed fixture</p><!-- /wp:paragraph -->',
		)
	);
	$posts[] = $id;
	update_post_meta( $id, '_dx_ui_js_url', Upload_Paths::for_storage( Upload_Paths::url( Upload_Paths::DIR . '/' . basename( $path ) ) ) );

	return $id;
};
$visit = static function ( int $id ) use ( &$posts ): void {
	foreach ( array_merge( array( Assets::MOTION ), array_map( static fn( int $p ): string => 'dx-ui-page-' . $p, $posts ) ) as $handle ) {
		wp_dequeue_script( $handle );
	}
	$GLOBALS['wp_query']     = new WP_Query( array( 'page_id' => $id ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$GLOBALS['post']         = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	( new Assets() )->maybe_enqueue_page_assets();
};

echo "A stored page script is the runtime alone only when it is the current runtime byte for byte\n";
$only  = $script( $runtime );
$extra = $script( $runtime . "\n" . 'document.documentElement.dataset.design = "own code";' );
$older = $script( str_replace( Motion_Runtime::version(), '000000000000', $runtime ) );
$expect( 'the current runtime and nothing else: yes', Motion_Runtime::is_runtime_only( $only ) );
$expect( 'the runtime and the design\'s own code: no (served whole)', ! Motion_Runtime::is_runtime_only( $extra ) );
$expect( 'an older runtime the refresh has not reached: no (served whole)', ! Motion_Runtime::is_runtime_only( $older ) );
$expect( 'no file, or no path: no', ! Motion_Runtime::is_runtime_only( $only . '.missing' ) && ! Motion_Runtime::is_runtime_only( '' ) );

echo "\nThe shared runtime\n";
$shared_file = DX_UI_DIR . Motion_Runtime::SHARED_FILE;
$built       = is_readable( $shared_file ) && str_starts_with( (string) file_get_contents( $shared_file, false, null, 0, 64 ), '/*! dx-ui motion runtime ' . Motion_Runtime::version() . ' */' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$debug       = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG;
$registered  = wp_scripts()->query( Assets::MOTION, 'registered' );
if ( $built && ! $debug ) {
	$expect( 'the build made it from this runtime: it is served', Motion_Runtime::shared_src() === DX_UI_URL . Motion_Runtime::SHARED_FILE, Motion_Runtime::shared_src() );
	$expect( '…registered deferred, in the head (it downloads with the page and runs once the document is parsed)', $registered instanceof _WP_Dependency && wp_scripts()->get_data( Assets::MOTION, 'strategy' ) === 'defer' && (int) wp_scripts()->get_data( Assets::MOTION, 'group' ) === 0 );
	$expect( '…and versioned by the runtime, so a new runtime is a new URL for every cache', $registered instanceof _WP_Dependency && $registered->ver === Motion_Runtime::version() );
} else {
	echo $debug ? "  (SCRIPT_DEBUG is on: the pages keep their own readable copy)\n" : "  (no build here, or one of another runtime: npm run build makes assets/js/motion-runtime.min.js)\n";
	$expect( 'without a current build nothing is served in its place', Motion_Runtime::shared_src() === '' && ! $registered );
}

$a = $page( 'Page speed fixture: runtime only', $only );
$b = $page( 'Page speed fixture: runtime and own code', $extra );
$c = $page( 'Page speed fixture: older runtime', $older );

echo "\nA page whose script is the runtime alone\n";
$visit( $a );
if ( $registered ) {
	$expect( 'it loads the shared copy', wp_script_is( Assets::MOTION, 'enqueued' ) );
	$expect( '…and not its own file', ! wp_script_is( 'dx-ui-page-' . $a, 'enqueued' ) && ! wp_script_is( 'dx-ui-page-' . $a, 'registered' ) );
	$before = implode( '', (array) wp_scripts()->get_data( Assets::MOTION, 'before' ) );
	$expect( '…with the icon runtime\'s address set ahead of it (the runtime loads icons it meets later from there)', str_contains( $before, 'window.dxuiLucideUrl' ) && str_contains( $before, 'assets\/vendor\/lucide.min.js' ), $before );
	$expect( '…and no dependency that would pull a footer script into the head', array() === wp_scripts()->registered[ Assets::MOTION ]->deps );
} else {
	$expect( 'with no shared copy it loads its own file, as before', wp_script_is( 'dx-ui-page-' . $a, 'enqueued' ) && str_contains( (string) wp_scripts()->registered[ 'dx-ui-page-' . $a ]->src, basename( $only ) ) );
}

echo "\nA page whose script carries more than the runtime\n";
$visit( $b );
$expect( 'it loads its own file, whole', wp_script_is( 'dx-ui-page-' . $b, 'enqueued' ) && str_contains( (string) wp_scripts()->registered[ 'dx-ui-page-' . $b ]->src, basename( $extra ) ) );
$expect( '…and not the shared copy as well (the runtime would run twice)', ! wp_script_is( Assets::MOTION, 'enqueued' ) );
$visit( $c );
$expect( 'a page on an older runtime loads its own file too', wp_script_is( 'dx-ui-page-' . $c, 'enqueued' ) && ! wp_script_is( Assets::MOTION, 'enqueued' ) );

echo "\nThe scripts of assets/js are served minified where the build made a current copy\n";
foreach ( array( 'interactivity.js', 'rail.js', 'form-view.js', 'blocks-editor.js' ) as $name ) {
	$source = DX_UI_DIR . 'assets/js/' . $name;
	$min    = DX_UI_DIR . 'assets/js/' . str_replace( '.js', '.min.js', $name );
	$want   = ! $debug && is_readable( $min ) && filemtime( $min ) >= filemtime( $source ) ? basename( $min ) : $name;
	$picked = Script_Files::pick( $name );
	$expect( "$name: $want", $picked['url'] === DX_UI_URL . 'assets/js/' . $want, $picked['url'] );
}
$handles = array(
	'dx-ui-rail'          => 'rail.js',
	'dx-ui-form-view'     => 'form-view.js',
	'dx-ui-slider-view'   => 'slider-view.js',
	'dx-ui-blocks-editor' => 'blocks-editor.js',
);
$wrong   = array();
foreach ( $handles as $handle => $name ) {
	$src = (string) ( wp_scripts()->registered[ $handle ]->src ?? '' );
	if ( $src !== Script_Files::pick( $name )['url'] ) {
		$wrong[ $handle ] = $src;
	}
}
$expect( 'the plugin registers each of them as that copy', array() === $wrong, $wrong );

// The age rule, with a script of its own in assets/js, where the plugin's folder can be written (not a read-only mount).
$dir = DX_UI_DIR . 'assets/js/';
if ( wp_is_writable( $dir ) ) {
	$name     = 'verify-shared-runtime-' . wp_generate_password( 6, false, false ) . '.js';
	$files[]  = $dir . $name;
	$files[]  = $dir . str_replace( '.js', '.min.js', $name );
	file_put_contents( $dir . $name, "/* readable */\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	file_put_contents( $dir . str_replace( '.js', '.min.js', $name ), '/**/' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	touch( $dir . $name, time() - 100 );
	touch( $dir . str_replace( '.js', '.min.js', $name ), time() - 50 );
	clearstatcache();
	$expect( 'a minified copy built after its source is served', $debug || str_ends_with( Script_Files::pick( $name )['url'], '.min.js' ), Script_Files::pick( $name )['url'] );
	touch( $dir . $name, time() );
	clearstatcache();
	$expect( '…and one older than an edit of its source is not (it would be the code from before the edit)', str_ends_with( Script_Files::pick( $name )['url'], '/' . $name ), Script_Files::pick( $name )['url'] );
	unlink( $dir . str_replace( '.js', '.min.js', $name ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	clearstatcache();
	$expect( '…nor one that is not there', str_ends_with( Script_Files::pick( $name )['url'], '/' . $name ) );
} else {
	echo "  (assets/js cannot be written here: the age rule is not checked)\n";
}

echo "\n$pass passed, $fail failed\n";
if ( $fail > 0 ) {
	exit( 1 );
}
