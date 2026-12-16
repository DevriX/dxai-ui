<?php
/**
 * The skip link and the box under a fixed header open the page: they are not sections (Section_Library::opening_pieces()).
 *
 *   wp eval-file bin/verify-opening-pieces.php
 *
 * A design that opens with a skip link, and with an empty box that holds the place of its fixed header, compiles each of them to
 * a piece of its own. The import saved each as a synced pattern titled "Section" (one holding only the link, one holding only
 * the empty box), and the import screen listed and counted them among the design's sections. They stay in the page, first, where
 * the header is drawn after them (Section_Library::split_lead()); they are no pattern and no piece of their own. The sections
 * after them keep the identity an earlier import gave them, so a re-import updates the same patterns.
 *
 * The rule on its own first, on pieces written here; then a Claude Design archive through the import screen's compile
 * (generate-block) and the save (Structure_Repository::save()), twice. Imports into the site and removes what it made
 * (bin/verify-cleanup.php), and puts back the options a save writes, however it ends. SKIP without PHP's zip extension.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Source_Compiler;
use DX_UI\Connectors\Zip_Router;
use DX_UI\Pages\Section_Library;
use DX_UI\Structures\Structure_Repository;
use DX_UI\Theme\Design_Theme_Json;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( ZipArchive::class ) ) {
	echo "SKIP: needs PHP's zip extension\n";
	exit( 77 );
}

require DX_UI_DIR . 'bin/verify-cleanup.php';
$dxui_snapshot = dxui_verify_snapshot();
// What a save rewrites that bin/verify-cleanup.php does not put back (see bin/verify-brand-policy.php).
$kept_options = array();
foreach ( array( 'dx_ui_site_footer', 'sidebars_widgets', 'widget_block', 'dx_ui_site_header', Design_Theme_Json::OPTION, DX_UI\Design\Style_Variation::OPTION ) as $option ) {
	$kept_options[ $option ] = get_option( $option, null );
}
$scoped = array();
$dir    = trailingslashit( get_temp_dir() ) . 'dx-ui-verify-opening-' . wp_generate_password( 8, false, false );
wp_mkdir_p( $dir );
register_shutdown_function(
	static function () use ( $dxui_snapshot, $dir, &$kept_options, &$scoped ): void {
		dxui_verify_cleanup( $dxui_snapshot );
		foreach ( $kept_options as $option => $value ) {
			null === $value ? delete_option( $option ) : update_option( $option, $value, false );
		}
		Design_Theme_Json::flush();
		foreach ( $scoped as $option ) {
			delete_option( $option );
		}
		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			wp_delete_file( (string) $file );
		}
		if ( is_dir( $dir ) ) {
			rmdir( $dir );
		}
	}
);
$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) ( $admins[0] ?? 1 ) );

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

echo "The rule, on pieces written here\n";
$skip    = '<!-- wp:dx-ui/link {"className":"skip","url":"#main","text":"Skip to content"} --><a class="wp-block-dx-ui-link skip" href="#main">Skip to content</a><!-- /wp:dx-ui/link -->';
$spacer  = '<!-- wp:dx-ui/box {"ariaHidden":"true","dxuiStyle":"height:96px"} --><div aria-hidden="true" style="height:96px"></div><!-- /wp:dx-ui/box -->';
$island  = '<!-- wp:dx-ui/html --><style>.x{color:red}</style><!-- /wp:dx-ui/html -->';
$header  = '<!-- wp:group {"tagName":"header"} --><header class="wp-block-group"><!-- wp:paragraph --><p>Brand</p><!-- /wp:paragraph --></header><!-- /wp:group -->';
$section = static fn( string $words ): string => '<!-- wp:group {"tagName":"section"} --><section class="wp-block-group"><!-- wp:paragraph --><p>' . $words . '</p><!-- /wp:paragraph --></section><!-- /wp:group -->';
$anchor  = '<!-- wp:dx-ui/box {"tagName":"span","anchor":"top"} --><span id="top"></span><!-- /wp:dx-ui/box -->';
$bar     = '<!-- wp:dx-ui/box {"dxuiStyle":"position:fixed;bottom:0"} --><div style="position:fixed;bottom:0"><!-- wp:dx-ui/link {"url":"tel:1","text":"Call"} --><a class="wp-block-dx-ui-link" href="tel:1">Call</a><!-- /wp:dx-ui/link --></div><!-- /wp:dx-ui/box -->';
$piece   = static fn( string $type, string $markup ): array => array(
	'type'             => $type,
	'gutenberg_markup' => $markup,
);
$opening = static fn( array $pieces ): array => array_keys( Section_Library::opening_pieces( $pieces ) );
$cases   = array(
	'a skip link and a fixed header\'s box before the header'      => array( array( $piece( 'section', $skip ), $piece( 'section', $spacer ), $piece( 'header', $header ), $piece( 'hero', $section( 'Hero' ) ) ), array( 0, 1 ) ),
	'the box after the header, with its navigation between'        => array( array( $piece( 'section', $skip ), $piece( 'header', $header ), $piece( 'navigation', $header ), $piece( 'section', $spacer ), $piece( 'hero', $section( 'Hero' ) ) ), array( 0, 3 ) ),
	'markup that shows nothing, in one piece with the skip link'   => array( array( $piece( 'section', $island . "\n\n" . $skip ), $piece( 'header', $header ), $piece( 'hero', $section( 'Hero' ) ) ), array( 0 ) ),
	'not a box after the content has begun'                         => array( array( $piece( 'header', $header ), $piece( 'hero', $section( 'Hero' ) ), $piece( 'section', $spacer ), $piece( 'section', $section( 'More' ) ) ), array() ),
	'not past a call bar that shows something'                      => array( array( $piece( 'section', $skip ), $piece( 'section', $bar ), $piece( 'header', $header ), $piece( 'section', $spacer ) ), array( 0 ) ),
	'not a skip link in one piece with content'                     => array( array( $piece( 'section', $skip . "\n\n" . $section( 'Hero' ) ), $piece( 'header', $header ) ), array() ),
	'not an empty anchor target (it is no skip link, and not hidden)' => array( array( $piece( 'section', $anchor ), $piece( 'hero', $section( 'Hero' ) ) ), array() ),
	'not words outside a block'                                     => array( array( $piece( 'section', $skip . "\nSome words" ), $piece( 'hero', $section( 'Hero' ) ) ), array() ),
	'not a piece with no markup, nor anything after it'             => array( array( $piece( 'section', '' ), $piece( 'section', $skip ) ), array() ),
	'not after the footer'                                          => array( array( $piece( 'footer', $section( 'Footer' ) ), $piece( 'section', $skip ) ), array() ),
);
foreach ( $cases as $what => list( $pieces, $want ) ) {
	$got = $opening( $pieces );
	$expect( $what, $got === $want, array( 'got' => $got, 'want' => $want ) );
}

echo "\nA design that opens with a skip link and a fixed header's box, through the import screen's compile\n";
$name  = 'Opening Pieces ' . strtolower( wp_generate_password( 4, false, false ) );
$dc    = static fn( string $body ): string => '<!DOCTYPE html><html><head><meta charset="utf-8"><script src="./support.js"></script><style>.skip{position:absolute;left:-9999px}.skip:focus{left:8px}</style></head><body><x-dc><helmet></helmet>' . $body . '</x-dc></body></html>';
$files = array(
	$name . ' Home.dc.html'   => $dc( '<div><a class="skip" href="#main">Skip to content</a><div aria-hidden="true" style="height:96px"></div><dc-import name="' . $name . ' Nav"></dc-import><main id="main"><section style="padding:80px"><h1>Home of the test</h1><p>Body.</p></section><div aria-hidden="true" style="height:40px"></div><section><h2>Services</h2><p>We fix things.</p></section></main><dc-import name="' . $name . ' Footer"></dc-import></div>' ),
	$name . ' Nav.dc.html'    => $dc( '<header style="position:fixed;top:0;left:0;right:0;background:#fff"><a href="#">Test</a><nav><a href="#about">About</a><a href="#contact">Contact</a></nav></header>' ),
	$name . ' Footer.dc.html' => $dc( '<footer style="background:#222;color:#eee">© 2026 Test</footer>' ),
	'support.js'              => '/* runtime */',
);
$zip_path = $dir . '/' . sanitize_file_name( $name ) . '.zip';
$zip      = new ZipArchive();
$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
foreach ( $files as $file => $contents ) {
	$zip->addFromString( $file, $contents );
}
$zip->close();

$request = new WP_REST_Request( 'POST', '/' . DX_UI_REST_NAMESPACE . '/generate-block' );
$request->set_param( 'source_type', 'auto-zip' );
$request->set_param( 'fidelity', 'off' );
$request->set_file_params(
	array(
		'file' => array(
			'name'     => $name . '.zip',
			'type'     => 'application/zip',
			'tmp_name' => $zip_path,
			'error'    => 0,
			'size'     => (int) filesize( $zip_path ),
		),
	)
);
$response = rest_do_request( $request );
$data     = (array) $response->get_data();
$pieces   = is_array( $data['result']['structures'] ?? null ) ? array_values( $data['result']['structures'] ) : array();
$expect( 'generate-block answers 200', 200 === $response->get_status(), $response->get_status() . ' ' . (string) ( $data['code'] ?? '' ) );
$marked  = array_keys( array_filter( $pieces, static fn( $p ): bool => ! empty( $p['opens_page'] ) ) );
$summary = array_map( static fn( $p ): string => (string) ( $p['type'] ?? '?' ) . ( empty( $p['opens_page'] ) ? '' : '*' ), $pieces );
$expect( 'the skip link and the box under the header are marked as opening the page, first', array( 0, 1 ) === $marked, $summary );
$expect( '…and they are what they are: the link to #main, the empty box', str_contains( (string) ( $pieces[0]['gutenberg_markup'] ?? '' ), 'href="#main"' ) && str_contains( (string) ( $pieces[1]['gutenberg_markup'] ?? '' ), 'aria-hidden="true"' ), $summary );
$expect( 'the empty box between two sections is a section all the same', 1 === count( array_filter( $pieces, static fn( $p ): bool => empty( $p['opens_page'] ) && str_contains( (string) ( $p['gutenberg_markup'] ?? '' ), 'height:40px' ) ) ), $summary );
$expect( 'the header, the sections and the footer are pieces', in_array( 'header', $summary, true ) && in_array( 'footer', $summary, true ) && count( $pieces ) - 2 === count( array_filter( $pieces, static fn( $p ): bool => empty( $p['opens_page'] ) ) ), $summary );

echo "\nThe save\n";
$source_name = $name . '.zip';
$save        = static function () use ( $zip_path, $source_name, $name, &$scoped ) {
	$doc = Zip_Router::import(
		array(
			'tmp_name' => $zip_path,
			'name'     => $source_name,
		)
	);
	if ( ! $doc instanceof DX_UI\Connectors\Source_Document ) {
		return is_wp_error( $doc ) ? $doc : new WP_Error( 'not_read', 'the archive was not read' );
	}
	$result                         = ( new Source_Compiler() )->compile( $doc );
	$result['create_missing_pages'] = false;
	$result['chrome']               = 'keep';
	$result['source_name']          = $source_name;
	$result['block_title']          = $name;
	$saved                          = ( new Structure_Repository() )->save( json_decode( (string) wp_json_encode( $result ), true ) );
	if ( is_array( $saved ) && (int) ( $saved['page_id'] ?? 0 ) > 0 ) {
		$scoped[] = DX_UI\Chrome\Header_Template::SCOPE_OPTION . (int) $saved['page_id'];
	}

	return $saved;
};
// The patterns the save made for this design: their position in the design (the end of their identity) => id, and their markup.
$patterns_of = static function () use ( $source_name ): array {
	$ids = get_posts(
		array(
			'post_type'      => 'wp_block',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- a check, on the patterns of one import.
				array(
					'key'     => '_dx_ui_pattern_key',
					'value'   => $source_name . '#',
					'compare' => 'LIKE',
				),
			),
		)
	);
	$out = array();
	foreach ( $ids as $id ) {
		$key         = (string) get_post_meta( (int) $id, '_dx_ui_pattern_key', true );
		$slot        = substr( $key, (int) strrpos( $key, '|' ) + 1 );
		$out[ $slot ] = array(
			'id'     => (int) $id,
			'markup' => (string) get_post_field( 'post_content', (int) $id ),
		);
	}

	return $out;
};
$saved = $save();
$page  = is_array( $saved ) ? (int) ( $saved['page_id'] ?? 0 ) : 0;
$expect( 'the design is saved as a page', $page > 0, is_wp_error( $saved ) ? $saved->get_error_message() : '' );
$first = $patterns_of();
$slots = array_keys( $first );
sort( $slots );
// The design has one link to #main (the skip link) and one 96px box (the one under its header). A pattern wraps a section in the
// design's scope group, and the save hoists an inline height to a class.
$expect( 'no pattern holds the skip link or the box under the header', array() === array_filter( $first, static fn( $p ): bool => str_contains( $p['markup'], 'href="#main"' ) || (bool) preg_match( '#aria-hidden="true"[^>]*(height:96px|h-96px)#', $p['markup'] ) ), array_map( static fn( $p ): string => substr( $p['markup'], 0, 160 ), $first ) );
$expect( 'the sections after them keep their places in the design: section-3 and section-4, not section-1 and section-2', array( 'footer-1', 'header-1', 'hero-1', 'section-3', 'section-4' ) === $slots, $slots );
// Its height is the design's: inline (height:40px), or a class once the save hoisted it (h-40px).
$expect( '…and the empty box between two sections is still one of them', (bool) preg_match( '#aria-hidden="true"[^>]*(height:40px|h-40px)#', (string) ( $first['section-3']['markup'] ?? '' ) ), (string) ( $first['section-3']['markup'] ?? '' ) );
$content = $page > 0 ? (string) get_post_field( 'post_content', $page ) : '';
list( $lead, $rest ) = Section_Library::split_lead( $content );
$expect( 'the page still opens with them, the skip link first', array( 'skip', 'spacer' ) === array_column( Section_Library::lead_blocks( $lead ), 'kind' ), array_column( Section_Library::lead_blocks( $lead ), 'kind' ) );
$expect( '…and the page\'s content follows them', str_contains( $rest, 'Home of the test' ) && str_contains( $rest, 'We fix things.' ), substr( $rest, 0, 120 ) );
if ( $page > 0 ) {
	// The page as the DX template draws it (templates/dxui-template.php): open, the content, close.
	$GLOBALS['post'] = get_post( $page ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	setup_postdata( $GLOBALS['post'] );
	ob_start();
	DX_UI\Chrome\Template_Chrome::open( $page );
	the_content();
	DX_UI\Chrome\Template_Chrome::close( $page );
	$drawn = (string) ob_get_clean();
	wp_reset_postdata();
	$first_link = preg_match( '#<a\b[^>]*>#', $drawn, $m ) ? $m[0] : '';
	$at         = static fn( string $needle ) => strpos( $drawn, $needle );
	$expect( 'drawn, the skip link is the first link on the page, before the header and the content it leads to', str_contains( $first_link, 'href="#main"' ) && false !== $at( '<header' ) && $at( 'href="#main"' ) < $at( '<header' ) && false !== $at( 'id="main"' ) && $at( '<header' ) < $at( 'id="main"' ), array( 'first link' => $first_link, 'skip' => $at( 'href="#main"' ), 'header' => $at( '<header' ), 'main' => $at( 'id="main"' ) ) );
	$expect( '…once', 1 === substr_count( $drawn, 'href="#main"' ), substr_count( $drawn, 'href="#main"' ) );
}

echo "\nThe same design imported again\n";
$again  = $save();
$second = $patterns_of();
$expect( 'the same page', is_array( $again ) && (int) ( $again['page_id'] ?? 0 ) === $page, is_array( $again ) ? (int) ( $again['page_id'] ?? 0 ) : 'error' );
$expect( 'the same patterns, updated where they are: none added, none left over', array_map( static fn( $p ): int => $p['id'], $first ) === array_map( static fn( $p ): int => $p['id'], $second ), array( 'first' => array_map( static fn( $p ): int => $p['id'], $first ), 'again' => array_map( static fn( $p ): int => $p['id'], $second ) ) );
$expect( 'the page still opens with the skip link', array( 'skip', 'spacer' ) === array_column( Section_Library::lead_blocks( Section_Library::split_lead( (string) get_post_field( 'post_content', $page ) )[0] ), 'kind' ) );

echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
exit( $fail > 0 ? 1 : 0 );
