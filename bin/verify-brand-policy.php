<?php
/**
 * Which design is the site's brand after an import (Design_Theme_Json::claim()).
 *
 *   wp eval-file bin/verify-brand-policy.php
 *
 * A design takes the brand when the site has none (none recorded, or its page is gone or in the trash), when it is the brand
 * already (a re-import updates its presets), or when the import installs the site's header and footer from it. A page imported
 * with the site's header and footer kept leaves another design's brand as it is. The import screen and Transfer say which
 * design is the brand afterwards, and link a design that left it to another to its page, where "Apply as the site's style"
 * makes it the brand after all. Every import used to take the brand, whatever was kept, and the result screen did not say:
 * one page added to a site with its own design turned that site's palette into the page's.
 *
 * The rule on its own first, with stand-in pages; then through the importer (Zip_Router, Source_Compiler,
 * Structure_Repository::save()) with the header and footer installed and kept, and the save's answer the import screen reads;
 * then a Transfer package of the same page. Imports into the site and removes what it made (bin/verify-cleanup.php), and puts
 * back the brand, header, footer and widgets, however it ends. SKIP without PHP's zip extension.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Source_Compiler;
use DX_UI\Connectors\Zip_Router;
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
// What an import that installs its header and footer rewrites, and bin/verify-cleanup.php does not put back; and the brand.
$kept_options = array();
foreach ( array( 'dx_ui_site_footer', 'sidebars_widgets', 'widget_block', 'dx_ui_site_header', Design_Theme_Json::OPTION, DX_UI\Design\Style_Variation::OPTION ) as $option ) {
	$kept_options[ $option ] = get_option( $option, null );
}
// No design's footer in the widget areas to begin with (see bin/verify-reimport-chrome.php).
delete_option( 'dx_ui_site_footer' );
$scoped = array();
$dir    = trailingslashit( get_temp_dir() ) . 'dx-ui-verify-brand-' . wp_generate_password( 8, false, false );
wp_mkdir_p( $dir );
// The brand is the design's wherever the theme lets a design bring its palette; here it always may, so the rule is what decides.
$adopt_any = static fn(): bool => true;
add_filter( 'dx_ui_adopt_brand', $adopt_any );
register_shutdown_function(
	static function () use ( $dxui_snapshot, $dir, &$kept_options, &$scoped, $adopt_any ): void {
		remove_filter( 'dx_ui_adopt_brand', $adopt_any );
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
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? '  ok    ' : '  FAIL  ' ) . $what . ( ! $ok && $detail !== '' ? '  — ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) : '' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
};
$holder = static function (): int {
	$o = get_option( Design_Theme_Json::OPTION );

	return is_array( $o ) ? (int) ( $o['page_id'] ?? 0 ) : 0;
};
$brand_of = static function ( int $page, string $source = '' ): void {
	update_option(
		Design_Theme_Json::OPTION,
		array(
			'tokens'  => array( 'brand' => '#123456' ),
			'page_id' => $page,
			'source'  => $source,
		),
		false
	);
};
// Unless claim() is there to ask, every case below fails: the import took the brand whatever it kept.
$claim = static function ( int $page, string $source, bool $takes_site ): array {
	return method_exists( Design_Theme_Json::class, 'claim' ) ? Design_Theme_Json::claim( $page, $source, $takes_site ) : array( 'action' => 'missing' );
};

echo "The rule\n";
$stand_in = static function ( string $title, string $status, string $color ): int {
	$id = (int) wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => $status,
			'post_title'  => $title,
		)
	);
	update_post_meta( $id, DX_UI\Compiler\Design_Tokens::META, array( 'brand' => $color ) );

	return $id;
};
$a     = $stand_in( 'Brand rule A', 'publish', '#a11111' );
$b     = $stand_in( 'Brand rule B', 'publish', '#b22222' );
$draft = $stand_in( 'Brand rule draft', 'draft', '#c33333' );
$gone  = $stand_in( 'Brand rule gone', 'publish', '#d44444' );
wp_trash_post( $gone );

delete_option( Design_Theme_Json::OPTION );
$r = $claim( $a, 'a.zip', false );
$expect( 'a site with no brand: the design takes it, though its header and footer were kept', 'adopted' === ( $r['action'] ?? '' ) && $holder() === $a, $r );
$expect( '…and the answer names it', $a === ( $r['page_id'] ?? 0 ) && 'Brand rule A' === ( $r['title'] ?? '' ) && 'a.zip' === ( $r['source'] ?? '' ), $r );

$r = $claim( $a, 'a.zip', false );
$expect( 'the design that is the brand, imported again with the header kept: its presets are updated', 'updated' === ( $r['action'] ?? '' ) && $holder() === $a, $r );

$r = $claim( $b, 'b.zip', false );
$expect( 'another design with the site\'s header and footer kept: the brand stays the first design\'s', 'unchanged' === ( $r['action'] ?? '' ) && $holder() === $a, $r );
$expect( '…and the answer names the design that keeps it', $a === ( $r['page_id'] ?? 0 ) && 'Brand rule A' === ( $r['title'] ?? '' ) && 'a.zip' === ( $r['source'] ?? '' ), $r );
$expect( '…whose tokens are as they were', '#A11111' === strtoupper( (string) ( get_option( Design_Theme_Json::OPTION )['tokens']['brand'] ?? '' ) ), get_option( Design_Theme_Json::OPTION ) );

$r = $claim( $b, 'b.zip', true );
$expect( 'another design that installs the site\'s header and footer: it takes the brand', 'replaced' === ( $r['action'] ?? '' ) && $holder() === $b && '#B22222' === strtoupper( (string) ( get_option( Design_Theme_Json::OPTION )['tokens']['brand'] ?? '' ) ), $r );
$expect( '…and the answer names the design it was before', $a === ( $r['previous']['page_id'] ?? 0 ) && 'Brand rule A' === ( $r['previous']['title'] ?? '' ) && $b === ( $r['page_id'] ?? 0 ), $r );

$r = $claim( $b, 'b.zip', true );
$expect( 'the brand, imported again with the header installed: updated, not replaced by itself', 'updated' === ( $r['action'] ?? '' ) && ! isset( $r['previous'] ), $r );

$brand_of( $gone, 'gone.zip' );
$r = $claim( $a, 'a.zip', false );
$expect( 'a brand whose page is in the trash is none: the design takes it', 'adopted' === ( $r['action'] ?? '' ) && $holder() === $a, $r );

$brand_of( PHP_INT_MAX >> 33, 'deleted.zip' );
$r = $claim( $a, 'a.zip', false );
$expect( 'a brand whose page no longer exists is none: the design takes it', 'adopted' === ( $r['action'] ?? '' ) && $holder() === $a, $r );

$brand_of( $draft, 'draft.zip' );
$r = $claim( $a, 'a.zip', false );
$expect( 'a brand whose page is a draft still holds it: its presets are the ones in use', 'unchanged' === ( $r['action'] ?? '' ) && $holder() === $draft && $draft === ( $r['page_id'] ?? 0 ), $r );

remove_filter( 'dx_ui_adopt_brand', $adopt_any );
add_filter( 'dx_ui_adopt_brand', '__return_false' );
$brand_of( $draft, 'draft.zip' );
$r = $claim( $a, 'a.zip', true );
$expect( 'a theme that keeps its own palette: nothing is adopted, and the answer says so', 'theme' === ( $r['action'] ?? '' ) && $holder() === $draft, $r );
delete_option( Design_Theme_Json::OPTION );
$r = $claim( $a, 'a.zip', false );
$expect( '…on a site with no brand as well', 'theme' === ( $r['action'] ?? '' ) && 0 === ( $r['page_id'] ?? -1 ) && false === get_option( Design_Theme_Json::OPTION ), $r );
remove_filter( 'dx_ui_adopt_brand', '__return_false' );
add_filter( 'dx_ui_adopt_brand', $adopt_any );

// A Claude Design archive: a Home that imports its header and its footer, in the design's own colours.
$designs = array();
$archive = static function ( string $name, string $color ) use ( $dir ): string {
	$dc    = static fn( string $body ): string => '<!DOCTYPE html><html><head><meta charset="utf-8"><script src="./support.js"></script><style>.cta{background:' . $color . ';color:#fff;padding:12px 20px}h1{color:' . $color . '}</style></head><body><x-dc><helmet></helmet>' . $body . '</x-dc></body></html>';
	$files = array(
		$name . ' Home.dc.html'   => $dc( '<div><dc-import name="' . $name . ' Nav"></dc-import><div style="padding:80px"><h1>Home of ' . $name . '</h1><p>Body.</p><a class="cta" href="#contact">Contact</a></div><dc-import name="' . $name . ' Footer"></dc-import></div>' ),
		$name . ' Nav.dc.html'    => $dc( '<header style="background:#fff"><a href="#">' . $name . '</a><nav><a href="#about">About</a><a href="#contact">Contact</a></nav></header>' ),
		$name . ' Footer.dc.html' => $dc( '<footer style="background:#222;color:#eee">© 2026 ' . $name . '</footer>' ),
		'support.js'              => '/* runtime */',
	);
	$path  = $dir . '/' . sanitize_file_name( $name ) . '.zip';
	$zip   = new ZipArchive();
	$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	foreach ( $files as $file => $contents ) {
		$zip->addFromString( $file, $contents );
	}
	$zip->close();

	return $path;
};
// Imported as the import screen does it, with the header and footer installed or kept.
$import = static function ( string $name, string $color, string $chrome ) use ( $archive, &$scoped ) {
	$doc = Zip_Router::import(
		array(
			'tmp_name' => $archive( $name, $color ),
			'name'     => $name . '.zip',
		)
	);
	if ( ! $doc instanceof DX_UI\Connectors\Source_Document ) {
		return is_wp_error( $doc ) ? $doc : new WP_Error( 'not_read', 'the archive was not read' );
	}
	$result                         = ( new Source_Compiler() )->compile( $doc );
	$result['create_missing_pages'] = false;
	$result['chrome']               = $chrome;
	$result['source_name']          = $name . '.zip';
	$saved                          = ( new Structure_Repository() )->save( json_decode( (string) wp_json_encode( $result ), true ) );
	if ( is_array( $saved ) && (int) ( $saved['page_id'] ?? 0 ) > 0 ) {
		$scoped[] = DX_UI\Chrome\Header_Template::SCOPE_OPTION . (int) $saved['page_id'];
	}

	return $saved;
};
// The save's answer as the import screen gets it (Converter_Controller::saved(), with no pattern to write).
$answer = static function ( array $created ): array {
	$saved = new ReflectionMethod( DX_UI\API\Converter_Controller::class, 'saved' );
	$saved->setAccessible( true );
	$res = $saved->invoke(
		new DX_UI\API\Converter_Controller(),
		array(
			'block_title'      => '',
			'gutenberg_markup' => '',
			'custom_css'       => '',
			'scope'            => 'site',
		),
		$created,
		true
	);

	return $res instanceof WP_REST_Response ? (array) $res->get_data() : array();
};
// The design's page the result screen links a design that left the brand to: its style variation, there to apply, or the REST error.
$variation = static function ( int $page, string $action = '' ): array {
	$request = new WP_REST_Request( $action === '' ? 'GET' : 'POST', '/' . DX_UI_REST_NAMESPACE . '/design/' . $page . '/variation' );
	if ( $action !== '' ) {
		$request->set_param( 'action', $action );
	}
	$response = rest_do_request( $request );

	return array( 'status' => $response->get_status() ) + (array) $response->get_data();
};
// What the design's page reads, as the screen asks for it: the page (/next), the design among the report's, its report with the
// document the style variation is shown with, and the variation. Each answer's status; '' and the error when one is refused.
$page_offers = static function ( int $page ): array {
	$out = array();
	foreach ( array( 'next' => '/design/' . $page . '/next', 'list' => '/design', 'report' => '/design/' . $page, 'variation' => '/design/' . $page . '/variation' ) as $name => $route ) {
		$response = rest_do_request( new WP_REST_Request( 'GET', '/' . DX_UI_REST_NAMESPACE . $route ) );
		$data     = (array) $response->get_data();
		$ok       = 200 === $response->get_status();
		if ( 'list' === $name ) {
			$ok = $ok && in_array( $page, array_map( 'intval', array_column( (array) ( $data['designs'] ?? array() ), 'id' ) ), true );
		} elseif ( 'report' === $name ) {
			$ok = $ok && ! empty( $data['document'] ) && ! empty( $data['summary'] );
		} elseif ( 'variation' === $name ) {
			$ok = $ok && empty( $data['applied'] ) && is_string( $data['json'] ?? null );
		}
		$out[ $name ] = $ok ? 'ok' : ( $response->get_status() . ' ' . (string) ( $data['code'] ?? '' ) );
	}

	return $out;
};
$offers_apply = static fn( array $seen ): bool => array( 'ok' ) === array_values( array_unique( $seen ) );
$tag  = strtolower( wp_generate_password( 4, false, false ) );
$one  = 'Brand One ' . $tag;
$two  = 'Brand Two ' . $tag;
$stop = static function () use ( &$pass, &$fail ): void {
	echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
	exit( 1 );
};

echo "\nThrough the importer\n";
delete_option( Design_Theme_Json::OPTION );
$first = $import( $one, '#0b6e4f', 'install' );
if ( ! is_array( $first ) ) {
	$expect( 'the first design saves', false, is_wp_error( $first ) ? $first->get_error_message() : '' );
	$stop();
}
$page_one = (int) $first['page_id'];
$expect( 'the first design, on a site with no brand, with its header and footer installed: it is the brand', $holder() === $page_one && 'adopted' === ( $first['brand']['action'] ?? '' ), $first['brand'] ?? null );
$expect( '…with its own colours as the presets', ! empty( get_option( Design_Theme_Json::OPTION )['tokens'] ), get_option( Design_Theme_Json::OPTION ) );
$res = $answer( $first );
$expect( 'the answer the import screen reads says so', 'adopted' === ( $res['brand']['action'] ?? '' ) && $page_one === ( $res['brand']['page_id'] ?? 0 ), $res['brand'] ?? null );

$tokens_one = get_option( Design_Theme_Json::OPTION )['tokens'] ?? array();
$second     = $import( $two, '#8a1c7c', 'keep' );
if ( ! is_array( $second ) ) {
	$expect( 'the second design saves', false, is_wp_error( $second ) ? $second->get_error_message() : '' );
	$stop();
}
$page_two = (int) $second['page_id'];
$expect( 'a second design with the site\'s header and footer kept: the brand stays the first design\'s', $page_two !== $page_one && $holder() === $page_one && 'unchanged' === ( $second['brand']['action'] ?? '' ), $second['brand'] ?? null );
$expect( '…its presets untouched', ( get_option( Design_Theme_Json::OPTION )['tokens'] ?? null ) === $tokens_one );
$res = $answer( $second );
$expect( '…and the import screen is told which design keeps it', 'unchanged' === ( $res['brand']['action'] ?? '' ) && $page_one === ( $res['brand']['page_id'] ?? 0 ) && get_the_title( $page_one ) === ( $res['brand']['title'] ?? '' ), $res['brand'] ?? null );
$seen = $page_offers( $page_two );
$expect( '…and the design\'s page it links to opens, with its report, and offers to apply it as the site\'s style', $offers_apply( $seen ), $seen );

$third = $import( $two, '#8a1c7c', 'install' );
if ( ! is_array( $third ) ) {
	$expect( 'the second design saves again', false, is_wp_error( $third ) ? $third->get_error_message() : '' );
	$stop();
}
$expect( 'the second design again, now installing the site\'s header and footer: it takes the brand', (int) $third['page_id'] === $page_two && $holder() === $page_two && 'replaced' === ( $third['brand']['action'] ?? '' ), $third['brand'] ?? null );
$expect( '…the answer naming the first design as the one before', $page_one === ( $third['brand']['previous']['page_id'] ?? 0 ) && get_the_title( $page_one ) === ( $third['brand']['previous']['title'] ?? '' ), $third['brand'] ?? null );
$expect( '…and its own colours are the presets now', ( get_option( Design_Theme_Json::OPTION )['tokens'] ?? null ) !== $tokens_one );

$fourth = $import( $two, '#8a1c7c', 'keep' );
$expect( 'the brand imported again with the header kept: its presets are updated', is_array( $fourth ) && $holder() === $page_two && 'updated' === ( $fourth['brand']['action'] ?? '' ), is_array( $fourth ) ? ( $fourth['brand'] ?? null ) : '' );

echo "\nThrough Transfer\n";
$package = ( new DX_UI\Transfer\Page_Export() )->build( $page_one );
if ( is_wp_error( $package ) ) {
	$expect( 'the first design\'s page exports', false, $package->get_error_message() );
	$stop();
}
copy( $package['path'], $dir . '/' . $package['filename'] );
DX_UI\Transfer\Package::remove_dir( $package['dir'] );
$transfer = static fn( string $chrome ) => ( new DX_UI\Transfer\Page_Import() )->run( $dir . '/' . $package['filename'], $package['filename'], array( 'chrome' => $chrome ) );

$kept = $transfer( 'keep' );
if ( ! is_array( $kept ) ) {
	$expect( 'the package imports', false, is_wp_error( $kept ) ? $kept->get_error_message() : '' );
	$stop();
}
$expect( 'a package of another design with the site\'s header and footer kept: the brand stays where it is, and is named', $holder() === $page_two && 'unchanged' === ( $kept['brand']['action'] ?? '' ) && $page_two === ( $kept['brand']['page_id'] ?? 0 ) && get_the_title( $page_two ) === ( $kept['brand']['title'] ?? '' ), $kept['brand'] ?? null );
$seen = $page_offers( (int) ( $kept['page']['id'] ?? 0 ) );
$expect( '…and the page of the design it brought opens, with its report, and offers to apply it as the site\'s style', $offers_apply( $seen ), $seen );
$moved = $transfer( 'install' );
$expect( 'the same package installing the site\'s header and footer: its design takes the brand', is_array( $moved ) && $holder() === (int) ( $moved['page']['id'] ?? 0 ) && 'replaced' === ( $moved['brand']['action'] ?? '' ) && $page_two === ( $moved['brand']['previous']['page_id'] ?? 0 ), is_array( $moved ) ? ( $moved['brand'] ?? null ) : ( is_wp_error( $moved ) ? $moved->get_error_message() : '' ) );

echo "\nThe way the result screen links to\n";
$v = $variation( $page_two, 'apply' );
$expect( 'a design that left the brand to another, applied as the site\'s style on its page: it is the brand', 200 === $v['status'] && $holder() === $page_two && ! empty( $v['applied'] ), array_intersect_key( $v, array_flip( array( 'status', 'applied', 'code', 'message' ) ) ) );

echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
if ( $fail > 0 ) {
	exit( 1 );
}
