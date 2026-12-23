<?php
/**
 * What the Speed tab says of a design's pages: the font files a page downloads, whether the theme's stylesheet can be cut
 * down on any page, and under which page a cut is counted.
 *
 *   bash bin/wp-php.sh bin/verify-speed-tab.php        (or: wp eval-file bin/verify-speed-tab.php --user=1)
 *
 *  - Speed::fonts() added up every font file a design's sheet names. Google declares a family once per subset (cyrillic,
 *    greek, vietnamese, latin-ext, latin) and a browser downloads a subset's file only for a character of its
 *    unicode-range the page shows, so an English page was said to weigh several times what it downloads. It now also
 *    gives the files the Home's characters ask for (`page`).
 *  - The tab offered to cut down the theme's stylesheet, and said a phone waits for all of it, where every page that
 *    shows a design is drawn on a canvas (the DX template, DX Blank) that prints none of it. Theme_Trim::draws() is the
 *    rule the trim follows, and Speed::trim() says whether any published page meets it (`reaches`).
 *  - Theme_Trim counted a cut under the queried object read as the request ends, in the output callback; it is read as
 *    the request starts, and a cut that is no visitor's page (a test calling the callback) is counted under none: the
 *    suite that does so had left a row for page 0 in the account on every run.
 *
 * Makes its pages, sheet and font files with names of its own and removes them; the trim's account and its cache are put
 * back as they were. Google is answered by a stand-in. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Media\Font_Host;
use DX_UI\Support\Speed;
use DX_UI\Support\Upload_Paths;
use DX_UI\Theme\Blank_Template;
use DX_UI\Theme\Theme_Trim;

$fail   = 0;
$pass   = 0;
$expect = static function ( string $what, bool $ok, string $detail = '' ) use ( &$fail, &$pass ): void {
	if ( $ok ) {
		++$pass;
		echo '  ok    ' . $what . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	} else {
		++$fail;
		echo '  FAIL  ' . $what . ( $detail !== '' ? '  — ' . $detail : '' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
};

$made  = array();
$files = array();
$stats = get_option( Theme_Trim::STATS, null );
$clean = static function () use ( &$made, &$files, $stats ): void {
	foreach ( $made as $id ) {
		delete_transient( 'dx_ui_trim_seen_' . $id );
		wp_delete_post( (int) $id, true );
	}
	$made = array();
	foreach ( $files as $f ) {
		if ( is_string( $f ) && is_file( $f ) ) {
			wp_delete_file( $f );
		}
	}
	$files = array();
	if ( $stats === null ) {
		delete_option( Theme_Trim::STATS );
	} else {
		update_option( Theme_Trim::STATS, $stats, false );
	}
};
register_shutdown_function( $clean );

// --- The fonts a page downloads ------------------------------------------------------------------------------------
echo "The font files a design's Home downloads\n";
$google = 'https://fonts.googleapis.com/css2?family=Vtx+Tab:wght@400&display=swap';
// One weight in three subsets, as Google writes them; each file a size of its own.
$subsets = array(
	'cyrillic' => array( 'U+0301, U+0400-045F, U+0490-0491, U+04B0-04B1, U+2116', 200 ),
	'greek'    => array( 'U+0370-0377, U+037A-037F, U+0384-038A, U+038C, U+038E-03A1, U+03A3-03FF', 100 ),
	'latin'    => array( 'U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+2000-206F', 300 ),
);
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( $subsets ) {
		$ok = static fn( string $body ): array => array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
		if ( str_starts_with( $url, 'https://fonts.googleapis.com/' ) ) {
			$css = '';
			foreach ( $subsets as $name => $s ) {
				$css .= "/* $name */\n@font-face {\n  font-family: 'Vtx Tab';\n  font-style: normal;\n  font-weight: 400;\n  font-display: swap;\n  src: url(https://fonts.gstatic.com/s/vtxtab/v1/$name.woff2) format('woff2');\n  unicode-range: {$s[0]};\n}\n";
			}

			return $ok( $css );
		}
		if ( preg_match( '#^https://fonts\.gstatic\.com/s/vtxtab/v1/(\w+)\.woff2$#', $url, $m ) && isset( $subsets[ $m[1] ] ) ) {
			return $ok( 'wOF2' . str_repeat( 'x', $subsets[ $m[1] ][1] - 4 ) );
		}

		return $pre;
	},
	10,
	3
);
$path = Upload_Paths::path( Upload_Paths::DIR . '/pattern-vtx-speed-tab.css' );
wp_mkdir_p( dirname( $path ) );
file_put_contents( $path, "@import url(\"$google\");\n.x{font-family:'Vtx Tab'}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
$files[] = $path;
$files[] = Upload_Paths::path( Upload_Paths::DIR . '/fonts/' . Font_Host::key( $google ) . '.css' );
foreach ( array_keys( $subsets ) as $name ) {
	$files[] = Upload_Paths::path( Upload_Paths::DIR . '/fonts/' . substr( sha1( "https://fonts.gstatic.com/s/vtxtab/v1/$name.woff2" ), 0, 20 ) . '.woff2' );
}
$copied = Font_Host::localize_sheet( $path );
$home   = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'vtx speed tab',
		'post_content' => '<!-- wp:paragraph --><p>Leak repair in every room, 24/7 — call today.</p><!-- /wp:paragraph -->',
	)
);
$made[] = $home;
update_post_meta( $home, '_dx_ui_css_url', Upload_Paths::for_storage( Upload_Paths::url( Upload_Paths::DIR . '/pattern-vtx-speed-tab.css' ) ) );
$fonts = Speed::fonts( $home );
$page  = $fonts['page'] ?? array( 'files' => $fonts['files'], 'bytes' => $fonts['bytes'] );
$expect( 'the design\'s sheet is copied here: three files, one a subset', $copied['complete'] && $fonts['state'] === 'local' && $fonts['files'] === 3 && $fonts['bytes'] === 600, wp_json_encode( $fonts ) );
$expect( 'an English Home downloads the latin file only: 1 file, 300 bytes', $page['files'] === 1 && $page['bytes'] === 300, wp_json_encode( $page ) );
wp_update_post( array( 'ID' => $home, 'post_content' => '<!-- wp:paragraph --><p>Leak repair — Ремонт на течове.</p><!-- /wp:paragraph -->' ) );
$page = Speed::fonts( $home )['page'] ?? array();
$expect( 'a Home with Cyrillic words downloads the cyrillic file too: 2 files, 500 bytes', ( $page['files'] ?? 0 ) === 2 && ( $page['bytes'] ?? 0 ) === 500, wp_json_encode( $page ) );
wp_update_post( array( 'ID' => $home, 'post_title' => 'Αρχική', 'post_content' => '<!-- wp:paragraph --><p>Leak repair.</p><!-- /wp:paragraph -->' ) );
$page = Speed::fonts( $home )['page'] ?? array();
$expect( 'the Home\'s title counts: a Greek one asks for the greek file', ( $page['files'] ?? 0 ) === 2 && ( $page['bytes'] ?? 0 ) === 400, wp_json_encode( $page ) );

// --- Where the theme's stylesheet is printed -----------------------------------------------------------------------
echo "\nWhether the theme's stylesheet is on a page that shows a design\n";
$draws = static fn( int $id ): ?bool => method_exists( Theme_Trim::class, 'draws' ) ? Theme_Trim::draws( $id ) : null;
$expect( 'a design\'s page on the theme\'s own template is drawn by the theme, with its stylesheet', $draws( $home ) === true );
update_post_meta( $home, '_wp_page_template', Blank_Template::TEMPLATE );
$expect( '… on the DX template it is not', $draws( $home ) === false );
update_post_meta( $home, '_wp_page_template', Blank_Template::SLUG );
$expect( '… nor on DX Blank', $draws( $home ) === false );
delete_post_meta( $home, '_wp_page_template' );
update_post_meta( $home, \DX_UI\Structures\Page_Scope::META, $home );
add_filter( 'dx_ui_default_template_draws_design', '__return_true' );
$expect( '… nor on the Default template where that draws a design\'s page as the DX template does', $draws( $home ) === false );
remove_filter( 'dx_ui_default_template_draws_design', '__return_true' );
delete_post_meta( $home, \DX_UI\Structures\Page_Scope::META );
$plain  = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'vtx speed tab plain', 'post_content' => '<!-- wp:paragraph --><p>No design.</p><!-- /wp:paragraph -->' ) );
$made[] = $plain;
$expect( 'a page that shows no design is not the trim\'s', $draws( $plain ) === false );
wp_update_post( array( 'ID' => $home, 'post_status' => 'publish' ) );
$trim = Speed::trim();
$expect( 'with a published page the theme draws a design on, the tab offers the trim (reaches)', ( $trim['reaches'] ?? null ) === true, wp_json_encode( array_diff_key( $trim, array( 'pages' => 1 ) ) ) );

// --- Under which page a cut is counted -----------------------------------------------------------------------------
echo "\nUnder which page a cut is counted\n";
add_filter( 'dx_ui_trim_min_bytes', static fn() => 16384 );
$sheet = '';
for ( $i = 0; $i < 1500; $i++ ) {
	$sheet .= ".vtt-c{$i}{color:#" . str_pad( dechex( $i ), 6, '0', STR_PAD_LEFT ) . ";padding:{$i}px}";
}
$doc   = static fn( string $classes ): string => '<!doctype html><html><head><title>t</title><style id="theme_style-inline-css">' . $sheet . '</style></head><body><div class="' . $classes . '">x</div></body></html>';
$whole = PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_FINAL;
$dir   = Upload_Paths::path( Upload_Paths::DIR . '/trim/' . substr( md5( $sheet ), 0, 12 ) );
$prop  = property_exists( Theme_Trim::class, 'page' ) ? new ReflectionProperty( Theme_Trim::class, 'page' ) : null;
$set   = static function ( int $id ) use ( $prop ): void {
	if ( $prop !== null ) {
		$prop->setValue( null, $id );
	}
};
$read  = static fn(): array => (array) get_option( Theme_Trim::STATS, array() );
// The request started on the page; as it ends the queried object is none (here, no query at all).
$set( $home );
$before = $read();
$out    = (string) Theme_Trim::filter( $doc( 'vtt-c7' ), $whole );
$after  = $read();
$expect( 'the page is cut down', str_contains( $out, '.vtt-c7{' ) && ! str_contains( $out, '.vtt-c8{' ) );
$expect( 'the cut is counted under the page the request started on', isset( $after[ $home ] ) && (int) ( $after[ $home ]['before'] ?? 0 ) > (int) ( $after[ $home ]['after'] ?? 0 ), wp_json_encode( array_keys( $after ) ) );
$expect( '… not under the queried object as the request ends (0 here)', ( $after[0] ?? null ) === ( $before[0] ?? null ), wp_json_encode( $after[0] ?? null ) );
// The callback called with no visitor's page: it still cuts, and counts nothing.
$set( 0 );
$before = $read();
$out    = (string) Theme_Trim::filter( $doc( 'vtt-c9' ), $whole );
$expect( 'a cut that is no page\'s is made and counted under none', str_contains( $out, '.vtt-c9{' ) && $read() === $before, wp_json_encode( array_keys( $read() ) ) );
$set( 0 );
delete_transient( 'dx_ui_trim_seen_0' );
foreach ( (array) glob( $dir . '/*' ) as $f ) {
	if ( is_string( $f ) && is_file( $f ) ) {
		wp_delete_file( $f );
	}
}
@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

$clean();
$left = get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'title' => 'vtx speed tab', 'fields' => 'ids' ) );
$expect( 'its pages, sheet and files are gone, the trim\'s account as it was', $left === array() && ! is_file( $path ) && get_option( Theme_Trim::STATS, null ) === $stats );

echo "\n" . $pass . ' passed, ' . $fail . " failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
exit( $fail > 0 ? 1 : 0 );
