<?php
/**
 * A design imported again with its header and footer installed: the import's checks read the header and footer this import saved,
 * not the ones the import before it left in Menus and Widgets.
 *
 *   wp eval-file bin/verify-reimport-chrome.php
 *
 * The same Claude Design archive is imported twice through the importer itself (Zip_Router, Source_Compiler, Structure_Repository
 * ::save() with chrome `install`): first with a header logo that has its picture, then with one that has none. The audit and the
 * coverage report the second import stores are read back: the audit reports the logo with no picture (it read the parts this import
 * saved, which Menus and Widgets get only after the checks), and a visitor gets that logo with no picture, so the audit is right —
 * on a site with no logo: one that has a logo draws it in the header in place of the design's, and a visitor gets that.
 * bin/verify-audit-chrome.php checks the same with Page_Chrome::with_parts() called directly; this goes through the import.
 *
 * Imports into the site and removes what it made (bin/verify-cleanup.php), and puts back the site's header, footer, widgets and
 * brand, which an import that installs its header and footer rewrites, however it ends. SKIP without PHP's zip extension.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Source_Compiler;
use DX_UI\Connectors\Zip_Router;
use DX_UI\Structures\Structure_Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( ZipArchive::class ) ) {
	echo "SKIP: needs PHP's zip extension\n";
	exit( 77 );
}

require DX_UI_DIR . 'bin/verify-cleanup.php';
$dxui_snapshot = dxui_verify_snapshot();
// What an import that installs its header and footer rewrites, and bin/verify-cleanup.php does not put back.
$kept_options = array();
foreach ( array( 'dx_ui_site_footer', 'sidebars_widgets', 'widget_block', 'dx_ui_site_header', DX_UI\Theme\Design_Theme_Json::OPTION ) as $option ) {
	$kept_options[ $option ] = get_option( $option, null );
}
// No design's footer in the widget areas to begin with: the first import installs its own, and the site's (some design imported here)
// would be handed back to that design's pages as a template part (Structure_Repository::hand_back_footer()), a part and pages of the
// site's that this must not write. The record comes back at the end, with the rest.
delete_option( 'dx_ui_site_footer' );
$scoped = array();
$dir    = trailingslashit( get_temp_dir() ) . 'dx-ui-verify-reimport-' . wp_generate_password( 8, false, false );
wp_mkdir_p( $dir );
register_shutdown_function(
	static function () use ( $dxui_snapshot, $dir, &$kept_options, &$scoped ): void {
		dxui_verify_cleanup( $dxui_snapshot );
		foreach ( $kept_options as $option => $value ) {
			null === $value ? delete_option( $option ) : update_option( $option, $value );
		}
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

// A Claude Design archive: a Home that imports its header (a logo and a menu) and its footer.
$name    = 'Reimport Chrome ' . strtolower( wp_generate_password( 4, false, false ) );
$archive = static function ( bool $broken ) use ( $dir, $name ): string {
	$dc    = static fn( string $body ): string => '<!DOCTYPE html><html><head><meta charset="utf-8"><script src="./support.js"></script></head><body><x-dc><helmet></helmet>' . $body . '</x-dc></body></html>';
	$logo  = $broken ? '<img alt="Logo">' : '<img src="assets/logo.svg" alt="Logo">';
	$files = array(
		$name . ' Home.dc.html'   => $dc( '<div><dc-import name="' . $name . ' Nav"></dc-import><div style="padding:80px"><h1>Home of ' . $name . '</h1><p>Body.</p></div><dc-import name="' . $name . ' Footer"></dc-import></div>' ),
		$name . ' Nav.dc.html'    => $dc( '<header style="background:#fff"><a href="#">' . $logo . '</a><nav><a href="#about">About</a><a href="#services">Services</a><a href="#contact">Contact</a></nav></header>' ),
		$name . ' Footer.dc.html' => $dc( '<footer style="background:#222;color:#eee"><img src="assets/logo.svg" alt="Footer logo"> © 2026</footer>' ),
		'support.js'              => '/* runtime */',
		'assets/logo.svg'         => '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="#0b3d91"/></svg>',
	);
	$path  = $dir . '/' . sanitize_file_name( $name ) . ( $broken ? '-2' : '-1' ) . '.zip';
	$zip   = new ZipArchive();
	$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	foreach ( $files as $file => $contents ) {
		$zip->addFromString( $file, $contents );
	}
	$zip->close();

	return $path;
};
// Imported as the import screen does it, with "Install header and footer".
$import = static function ( bool $broken ) use ( $archive, $name ) {
	$doc = Zip_Router::import(
		array(
			'tmp_name' => $archive( $broken ),
			'name'     => $name . '.zip',
		)
	);
	if ( ! $doc instanceof DX_UI\Connectors\Source_Document ) {
		return is_wp_error( $doc ) ? $doc : new WP_Error( 'not_read', 'the archive was not read' );
	}
	$result                         = ( new Source_Compiler() )->compile( $doc );
	$result['create_missing_pages'] = false;
	$result['chrome']               = 'install';
	$result['source_name']          = $name . '.zip';

	return ( new Structure_Repository() )->save( json_decode( (string) wp_json_encode( $result ), true ) );
};
$no_source = static fn( int $page ): array => array_values(
	array_filter(
		(array) ( get_post_meta( $page, DX_UI\Verification\Import_Audit::META, true )['findings'] ?? array() ),
		static fn( $f ): bool => ( $f['check'] ?? '' ) === 'image-sources'
	)
);

echo "The first import: its header logo has its picture\n";
$first = $import( false );
if ( ! is_array( $first ) ) {
	$expect( 'the first import saves', false, is_wp_error( $first ) ? $first->get_error_message() : '' );
	echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
	exit( 1 );
}
$page     = (int) $first['page_id'];
$scoped[] = DX_UI\Chrome\Header_Template::SCOPE_OPTION . $page;
$expect( 'no picture is reported without a source', $no_source( $page ) === array(), $no_source( $page ) );
$expect( 'its header is installed for the design (Menus)', DX_UI\Chrome\Header_Template::scoped( $page ) !== null );
$drawn = DX_UI\Chrome\Page_Chrome::added( $page, (string) get_post_field( 'post_content', $page ) );
$expect( '…and its page is drawn with the installed header and footer', $drawn['header'] === DX_UI\Chrome\Site_Header_Block::MARKUP && $drawn['footer'] === DX_UI\Chrome\Site_Footer_Block::MARKUP, $drawn );

echo "\nThe same archive again: its header logo has no picture\n";
$second = $import( true );
if ( ! is_array( $second ) ) {
	$expect( 'the second import saves', false, is_wp_error( $second ) ? $second->get_error_message() : '' );
	echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
	exit( 1 );
}
$expect( 'it updates the same page', (int) $second['page_id'] === $page, (string) $second['page_id'] );
$expect( 'the audit it stored reports the header logo with no picture: it read this import\'s header, not the one installed before', count( $no_source( $page ) ) === 1, get_post_meta( $page, DX_UI\Verification\Import_Audit::META, true )['findings'] ?? null );
$row = array_values(
	array_filter(
		(array) ( get_post_meta( $page, DX_UI\Verification\Design_Coverage::META, true )['rows'] ?? array() ),
		static fn( $r ): bool => ( $r['dimension'] ?? '' ) === 'images'
	)
)[0] ?? array();
$expect( 'the coverage report it stored counts the header\'s and footer\'s pictures', (int) ( $row['page'] ?? 0 ) >= 2, $row );

// What a visitor gets, over HTTP, as the page is served; skipped where the site cannot be reached from here. Read in the page's
// elements only: a style sheet or a script may name an <img> (a comment of blank-canvas.css did, and this check passed on it). The
// header draws the site's logo in place of the design's when the site has one (Header_Menus::logo()), and the first import gave the
// site its logo when it had none; the design's logo, with no picture, only when the site has no logo.
$response = wp_remote_get( (string) get_permalink( $page ), array( 'timeout' => 30 ) );
if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
	echo "  skip  the page could not be fetched from here\n";
} else {
	$served    = (string) preg_replace( '#<(style|script)\b[^>]*>.*?</\1>#is', '', (string) wp_remote_retrieve_body( $response ) );
	$site_logo = DX_UI\Chrome\Header_Menus::logo();
	if ( $site_logo !== array() ) {
		$expect( 'the site has a logo: a visitor gets it in the header, in place of the design\'s with no picture', str_contains( $served, 'src="' . esc_url( (string) $site_logo['url'] ) . '"' ) && ! preg_match( '/<img(?![^>]*\bsrc=)[^>]*>/', $served ), (string) $site_logo['url'] );
	} else {
		$expect( 'a visitor gets that logo with no picture: the audit is right', (bool) preg_match( '/<img(?![^>]*\bsrc=)[^>]*>/', $served ) );
	}
}

echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
if ( $fail > 0 ) {
	exit( 1 );
}
