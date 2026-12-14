<?php
/**
 * A design's Lucide icons drawn into the page's HTML, exactly as Lucide draws them in the browser.
 *
 *   wp eval-file bin/verify-lucide-icons.php
 *
 * A page with icons loaded the whole of Lucide (373 KB) and drew them after the page had loaded. Blocks\Lucide_Icons draws
 * each `<i data-lucide>` it knows as the block renders. Here: every case of fixtures/lucide-parity.json — what the bundled
 * Lucide makes of it in a browser (bin/verify-lucide-parity.cjs checks that) — comes out of the server with the same
 * attributes in the same order and the same shapes, and a name Lucide lacks is left for the browser; the icon data is the
 * bundled Lucide's; a page whose icons are all drawn does not load Lucide, one with an icon the server cannot draw does; the
 * editor and the REST API get the markup as saved; a page that shows no design is not drawn on (it loads Lucide); and when PCRE
 * gives up, the markup is left as it was. Fixture pages are removed when the suite ends, however it ends.
 *
 * @package DX_UI
 */

use DX_UI\Blocks\Assets;
use DX_UI\Blocks\Lucide_Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$fail   = 0;
$pass   = 0;
$expect = static function ( string $what, bool $ok, $detail = '' ) use ( &$fail, &$pass ): void {
	if ( $ok ) {
		++$pass;
		echo '  ok    ' . $what . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
	} else {
		++$fail;
		echo '  FAIL  ' . $what . ( $detail !== '' ? '  — ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) : '' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
	}
};

$posts = array();
register_shutdown_function(
	static function () use ( &$posts ): void {
		foreach ( $posts as $id ) {
			wp_delete_post( $id, true );
		}
	}
);

$file    = DX_UI_DIR . 'fixtures/lucide-parity.json';
$parity  = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$bundle  = (string) file_get_contents( DX_UI_DIR . 'assets/vendor/lucide.min.js', false, null, 0, 200 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$data    = require DX_UI_DIR . 'assets/vendor/lucide-icons.php';
$version = preg_match( '/lucide v(\d+\.\d+\.\d+)/', $bundle, $m ) === 1 ? $m[1] : '';

echo "The icon data\n";
$expect( "it is the bundled Lucide's ($version)", $version !== '' && ( $data['version'] ?? '' ) === $version, (string) ( $data['version'] ?? '' ) );
$expect( '…every icon of it, aliases included (1,800+)', count( (array) ( $data['icons'] ?? array() ) ) > 1800 );
$expect( 'the parity cases were recorded from that Lucide', is_array( $parity ) && ( $parity['lucide'] ?? '' ) === $version, is_array( $parity ) ? (string) ( $parity['lucide'] ?? '' ) : 'no fixtures/lucide-parity.json' );

echo "\nEach case comes out as Lucide draws it\n";
// The opening tag's attributes in order, as written (the server always writes name="value").
$attrs = static function ( string $svg ): array {
	$open = (string) strstr( $svg, '>', true );
	preg_match_all( '/\s([^\s="]+)="([^"]*)"/', $open, $all, PREG_SET_ORDER );

	return array_map( static fn( array $a ): array => array( $a[1], html_entity_decode( $a[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), $all );
};
foreach ( (array) ( $parity['cases'] ?? array() ) as $case ) {
	$input = (string) $case['input'];
	$out   = Lucide_Icons::draw( $input );
	if ( null === $case['svg'] ) {
		$expect( 'left for the browser: ' . $input, $out === $input, $out );
		continue;
	}
	$inner = preg_match( '#^<svg\b[^>]*>(.*)</svg>$#s', $out, $mm ) === 1 ? $mm[1] : null;
	$ok    = $attrs( $out ) === $case['svg']['attrs'] && $inner === $case['svg']['inner'];
	$expect( $input, $ok, $ok ? '' : array( 'server' => $attrs( $out ), 'lucide' => $case['svg']['attrs'] ) );
}
$expect( 'an icon among other markup is drawn in place, the rest left byte for byte', Lucide_Icons::draw( '<a class="btn">Go <i data-lucide="arrow-right" class="h-4 w-4"></i></a>' ) === '<a class="btn">Go ' . Lucide_Icons::draw( '<i data-lucide="arrow-right" class="h-4 w-4"></i>' ) . '</a>' );
$expect( '…and an <svg> already drawn is not drawn again', Lucide_Icons::draw( Lucide_Icons::draw( '<i data-lucide="mail"></i>' ) ) === Lucide_Icons::draw( '<i data-lucide="mail"></i>' ) );
$expect( '…nor an <i> with content (Lucide would replace it; it is not what the compiler writes)', Lucide_Icons::draw( '<i data-lucide="mail">x</i>' ) === '<i data-lucide="mail">x</i>' );

echo "\nWhether a page still needs Lucide in the browser\n";
$expect( 'not for markup with no icon', ! Lucide_Icons::needs_script( '<p>Hello</p>' ) );
$expect( 'not when every icon is one the server draws', ! Lucide_Icons::needs_script( '<i data-lucide="mail"></i><span><i class="h-4" data-lucide="arrow-right"></i></span>' ) );
$expect( 'not for icons already drawn', ! Lucide_Icons::needs_script( Lucide_Icons::draw( '<i data-lucide="mail"></i>' ) ) );
$expect( 'yes for a name this Lucide lacks', Lucide_Icons::needs_script( '<i data-lucide="mail"></i><i data-lucide="not-an-icon-xyz"></i>' ) );
$expect( 'yes for `data-lucide` on another element (Lucide draws it; the server does not)', Lucide_Icons::needs_script( '<span data-lucide="mail"></span>' ) );

echo "\nWhen the pattern cannot run\n";
// PCRE gives up (here: its backtrack limit at 1): the markup is left as it was, never emptied.
$limit = ini_get( 'pcre.backtrack_limit' );
ini_set( 'pcre.backtrack_limit', '1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- put back below.
$given = '<a class="btn">Go <i data-lucide="arrow-right" class="h-4 w-4"></i></a>';
$kept  = Lucide_Icons::draw( $given );
ini_set( 'pcre.backtrack_limit', (string) $limit ); // phpcs:ignore WordPress.PHP.IniSet.Risky
$expect( 'the block keeps its markup, its icon for the browser to draw', $kept === $given, $kept );

$page  = static function ( string $content, bool $design = true ) use ( &$posts ): int {
	$id      = (int) wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Lucide icons fixture',
			'post_content' => $content,
			// A design's page, as an import makes it; or an ordinary page of the site.
			'meta_input'   => $design ? array( '_dx_ui_generated_page' => '1' ) : array(),
		)
	);
	$posts[] = $id;

	return $id;
};
$visit = static function ( int $id ): void {
	wp_dequeue_script( 'dx-ui-lucide' );
	$GLOBALS['wp_query']     = new WP_Query( array( 'page_id' => $id ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$GLOBALS['post']         = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	( new Assets() )->maybe_enqueue_page_assets();
};

echo "\nAs a page renders\n";
$block    = '<!-- wp:html --><p><i data-lucide="mail" class="h-4 w-4"></i> Mail us</p><!-- /wp:html -->';
$design   = $page( $block );
$ordinary = $page( $block, false );
$visit( $design );
$front = do_blocks( $block );
$expect( 'a design\'s page gets the <svg>', str_contains( $front, '<svg ' ) && str_contains( $front, 'lucide lucide-mail h-4 w-4' ) && ! str_contains( $front, '<i ' ), $front );
$expect( '…and does not load Lucide (373 KB) for it', ! wp_script_is( 'dx-ui-lucide', 'enqueued' ) );
set_current_screen( 'dashboard' );
$admin = do_blocks( $block );
$GLOBALS['current_screen'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$expect( 'the admin (the editor\'s previews) gets the markup as saved', str_contains( $admin, '<i data-lucide="mail"' ) && ! str_contains( $admin, '<svg' ), $admin );
$visit( $ordinary );
$plain = do_blocks( $block );
$expect( 'a page that shows no design gets its markup as saved: the server draws nothing there', str_contains( $plain, '<i data-lucide="mail"' ) && ! str_contains( $plain, '<svg' ), $plain );
$expect( '…and loads Lucide, which draws the icon in the browser', wp_script_is( 'dx-ui-lucide', 'enqueued' ) );

$known   = $page( '<!-- wp:html --><p><i data-lucide="mail"></i><i data-lucide="arrow-right" class="h-4 w-4"></i></p><!-- /wp:html -->' );
$unknown = $page( '<!-- wp:html --><p><i data-lucide="mail"></i><i data-lucide="not-an-icon-xyz"></i></p><!-- /wp:html -->' );
$visit( $known );
$expect( 'a design\'s page whose icons are all known does not load Lucide', ! wp_script_is( 'dx-ui-lucide', 'enqueued' ) );
$visit( $unknown );
$expect( 'a page with an icon the server cannot draw loads it, as before', wp_script_is( 'dx-ui-lucide', 'enqueued' ) );
wp_dequeue_script( 'dx-ui-lucide' );

echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
if ( $fail > 0 ) {
	exit( 1 );
}
