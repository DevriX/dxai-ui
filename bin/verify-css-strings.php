<?php
/**
 * A brace in a string or comment is no brace, and a `<style media>` keeps its media.
 *
 *   wp eval-file bin/verify-css-strings.php
 *
 * Css_Scoper counted every `{` and `}` in the design's CSS. `.a::after { content: "}" }` ended its rule inside the string,
 * so the rest of the rule became a selector; a `{` in a string, a comment or an attribute selector left the rule open to the
 * end of the sheet, and every rule after it was written out unscoped — the design's rules on every page of the site. The end
 * of an at-rule was looked for the same way: `@import url("a;b.css")` was cut in its string, and `@layer a, b;` was read as
 * the head of the next rule's block, which left that rule unscoped too. Css_Scoper::matching_brace() now skips comments,
 * quoted values and unquoted `url()` as a browser tokenizes them, and Design_Css uses the same.
 *
 * A `<style media="(max-width: 600px)">` was taken into the design's stylesheet without its media, so its rules applied at
 * every width. Each reader of a design's `<style>` elements (Html_To_Blocks, Source_Compiler, Generated_Design_Connector,
 * Dc_Connector, Design_Tokens) puts them under their media (Css_Scoper::under_media()).
 *
 * Builds its CSS in memory; the end-to-end case imports a small ZIP from a temporary file that it deletes, and writes
 * nothing to the site. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Css_Scoper;
use DX_UI\Compiler\Design_Css;
use DX_UI\Compiler\Design_Tokens;
use DX_UI\Compiler\Html_To_Blocks;
use DX_UI\Compiler\Source_Compiler;
use DX_UI\Compiler\Tailwind_Purger;
use DX_UI\Connectors\Dc_Connector;
use DX_UI\Connectors\Zip_Router;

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

$scope = '.dx-ui.dx-ui--1';

/**
 * The top-level rules of a scoped sheet, as [prelude, body], read with Css_Scoper::matching_brace().
 *
 * @return array<int, array{0:string, 1:string}>
 */
$rules = static function ( string $css ): array {
	$out = array();
	$i   = 0;
	$len = strlen( $css );
	while ( $i < $len ) {
		// The prelude's own `{`, past a quoted value in it (`[data-x="{"]`).
		if ( 1 !== preg_match( '/\G(?:[^{"\']++|"[^"]*+"|\'[^\']*+\')*+\{/', $css, $m, 0, $i ) ) {
			break;
		}
		$open = $i + strlen( $m[0] ) - 1;
		$end = Css_Scoper::matching_brace( $css, $open );
		if ( $end === -1 ) {
			$out[] = array( trim( substr( $css, $i, $open - $i ) ), '(never closed)' );
			break;
		}
		$out[] = array( trim( substr( $css, $i, $open - $i ) ), substr( $css, $open + 1, $end - $open - 1 ) );
		$i     = $end + 1;
	}

	return $out;
};

echo "A brace in a value, a comment or a selector\n";
$cases = array(
	'"}" in content'                   => array( '.a::after{content:"}"} .b{color:red}', '.a::after', 'content:"}"' ),
	"'{' in content"                   => array( ".a::after{content:'{'} .b{color:red}", '.a::after', "content:'{'" ),
	'an escaped quote before "}"'      => array( '.a::after{content:"x\\"}"} .b{color:red}', '.a::after', 'content:"x\\"}"' ),
	'"}" in a comment'                 => array( '.a{color:blue /* } */} .b{color:red}', '.a', 'color:blue /* } */' ),
	'"{" in a comment'                 => array( '.a{color:blue /* { */} .b{color:red}', '.a', 'color:blue /* { */' ),
	'"{" in an attribute selector'     => array( '[data-x="{"] .a{color:blue} .b{color:red}', '[data-x="{"] .a', 'color:blue' ),
	'"}" in an unquoted url()'         => array( '.a{background:url(x}y.png)} .b{color:red}', '.a', 'background:url(x}y.png)' ),
	'a string left open at a newline'  => array( ".a{content:\"x\n;color:blue} .b{color:red}", '.a', "content:\"x\n;color:blue" ),
	'"{" in a string inside @media'    => array( '@media (min-width:600px){.a::after{content:"{"} .c{color:green}} .b{color:red}', '@media (min-width:600px)', '' ),
);
foreach ( $cases as $what => [ $in, $first, $body ] ) {
	$out   = Css_Scoper::apply( $scope, $in );
	$found = $rules( $out );
	$last  = end( $found );
	$ok    = count( $found ) === 2
		&& str_starts_with( $found[0][0], str_starts_with( $first, '@' ) ? $first : $scope . ' ' . $first )
		&& ( $body === '' || $found[0][1] === $body )
		&& is_array( $last ) && $last[0] === $scope . ' .b, ' . $scope . '.b' && $last[1] === 'color:red';
	$expect( $what . ': the rule keeps its value, the next is scoped', $ok, $out );
}
$media = Css_Scoper::apply( $scope, '@media (min-width:600px){.a::after{content:"{"} .c{color:green}} .b{color:red}' );
$expect( '…and inside @media the rule after it is scoped too', str_contains( $media, $scope . ' .c, ' . $scope . '.c {color:green}' ), $media );

echo "\nWhere an at-rule ends\n";
$out = Css_Scoper::apply( $scope, '@layer a, b; .x{color:red} .y{color:blue}' );
$expect( '`@layer a, b;` is a statement; the rule after it is scoped', str_starts_with( $out, '@layer a, b;' ) && str_contains( $out, $scope . ' .x, ' . $scope . '.x {color:red}' ), $out );
$out = Css_Scoper::apply( $scope, '@import url("a;b.css"); .x{color:red}' );
$expect( '`@import url("a;b.css");` is kept whole', str_starts_with( $out, '@import url("a;b.css");' ) && str_contains( $out, $scope . ' .x, ' . $scope . '.x {color:red}' ), $out );
$out = Css_Scoper::apply( $scope, '@media (min-width:600px){.x{color:red}} .y{color:blue}' );
$expect( 'a block at-rule as before', $out === '@media (min-width:600px){' . $scope . ' .x, ' . $scope . '.x {color:red}} ' . $scope . ' .y, ' . $scope . '.y {color:blue}', $out );
$out = Css_Scoper::apply( $scope, '@font-face{font-family:"A}B";src:url(a.woff2)} .y{color:blue}' );
$expect( '"}" in an @font-face value', str_starts_with( $out, '@font-face{font-family:"A}B";src:url(a.woff2)}' ) && str_contains( $out, $scope . ' .y, ' . $scope . '.y {color:blue}' ), $out );

echo "\nThe brace counter\n";
$mb = array(
	'.a{b:c}'                        => 6,
	'.a{b:"}"}'                      => 8,
	".a{b:'}'}"                      => 8,
	'.a{b:"\\"}"}'                   => 10,
	'.a{/* } */b:c}'                 => 13,
	'.a{b:url(})}'                   => 11,
	'.a{b:url( "}" )}'               => 15,
	'.a{b:c'                         => -1,
	'.a{/* } '                       => -1,
	".a{b:\"x\n}"                    => 8,
	".a{b:\"x\\\n}\"}"               => 11,
	'.a{.b{c:d}}'                    => 10,
);
foreach ( $mb as $in => $want ) {
	$got = Css_Scoper::matching_brace( $in, 2 );
	$expect( (string) wp_json_encode( $in, JSON_UNESCAPED_SLASHES ) . " → $want", $got === $want, "got $got" );
}

echo "\nDesign_Css reads a layer the same way\n";
$p = new Tailwind_Purger();
$p->without_preflight();
$raw = "@layer components {\n  .btn::after { content: \"{\"; }\n  .card { padding: 1rem; }\n}\n.after { color: red; }\n";
$css = $p->compile( '<div class="btn card after">x</div>', Design_Css::prepare( $raw ), 1, '', $raw );
$expect( 'the rule after "{" in a layer is kept', 1 === preg_match( '/' . preg_quote( $scope, '/' ) . ' :where\(\.card\)[^{]*\{[^}]*padding: 1rem/', $css ), $css );
$expect( 'no rule of the design is left unscoped', 1 !== preg_match( '/(?:^|\})\s*\.(?:after|card|btn)\b/m', $css ), $css );
$raw = "@layer components {\n  .btn { background: url(a}b.png); }\n  .card { padding: 1rem; }\n}\n";
$css = $p->compile( '<div class="btn card">x</div>', Design_Css::prepare( $raw ), 1, '', $raw );
$expect( '…and the rule after "}" in an unquoted url()', 1 === preg_match( '/' . preg_quote( $scope, '/' ) . ' :where\(\.card\)[^{]*\{[^}]*padding: 1rem/', $css ) && str_contains( $css, 'url(a}b.png)' ), $css );

echo "\n<style media>\n";
$u = array(
	array( '(max-width: 600px)', '.z{display:none}', "@media (max-width: 600px) {\n.z{display:none}\n}" ),
	array( "screen and\n  (min-width: 40em)", '.z{x:y}', "@media screen and (min-width: 40em) {\n.z{x:y}\n}" ),
	array( '', '.z{x:y}', '.z{x:y}' ),
	array( 'all', '.z{x:y}', '.z{x:y}' ),
	array( ' ALL ', '.z{x:y}', '.z{x:y}' ),
	array( 'print', '', '' ),
	array( 'screen{', '.z{x:y}', '' ),
	array( 'screen}', '.z{x:y}', '' ),
	array( 'screen;', '.z{x:y}', '' ),
	array( 'screen /*', '.z{x:y}', '' ),
	array( 'screen "x"', '.z{x:y}', '' ),
	array( '(min-aspect-ratio: 16/9)', '.z{x:y}', "@media (min-aspect-ratio: 16/9) {\n.z{x:y}\n}" ),
);
foreach ( $u as [ $m, $in, $want ] ) {
	$got = Css_Scoper::under_media( $m, $in );
	$expect( 'media=' . wp_json_encode( $m, JSON_UNESCAPED_SLASHES ), $got === $want, var_export( $got, true ) );
}

$els = Css_Scoper::style_elements( '<style>.a{x:y}</style><style media="print">.b{x:y}</style><style media=\'(max-width:600px)\'>.c{x:y}</style><style media=screen>.d{x:y}</style><style media="(min-width:&#54;00px)">.e{x:y}</style><STYLE type="text/css" MEDIA="all">.f{x:y}</STYLE>' );
$expect(
	'style_elements(): each element under its own media, quoted or not, entities decoded',
	$els === array( '.a{x:y}', "@media print {\n.b{x:y}\n}", "@media (max-width:600px) {\n.c{x:y}\n}", "@media screen {\n.d{x:y}\n}", "@media (min-width:600px) {\n.e{x:y}\n}", '.f{x:y}' ),
	var_export( $els, true )
);
$els = Css_Scoper::style_elements( '<style data-media="print">.a{x:y}</style>' );
$expect( '…a data-media attribute is not media', $els === array( '.a{x:y}' ), var_export( $els, true ) );

$conv = new Html_To_Blocks();
$conv->convert( '<div><style media="(max-width:600px)">.z{display:none}</style><style>.z{display:none}</style><style media="(max-width:600px)">.z{display:none}</style><p>Hi</p></div>' );
$hoisted = $conv->drain_hover_css();
$expect( 'Html_To_Blocks: a hoisted <style media> keeps its media', str_contains( $hoisted, "@media (max-width:600px) {\n.z{display:none}\n}" ), $hoisted );
$expect( '…the same rules with and without media are both kept, each once', substr_count( $hoisted, '.z{display:none}' ) === 2 && substr_count( $hoisted, '@media' ) === 1, $hoisted );

$split = Dc_Connector::split( '<html><body><x-dc><helmet><style>.a{x:y}</style><style media="print">.b{x:y}</style></helmet><p>x</p></x-dc></body></html>' );
$expect( 'Dc_Connector: a helmet <style media> keeps its media', str_contains( (string) ( $split['style'] ?? '' ), "@media print {\n.b{x:y}\n}" ) && str_contains( (string) ( $split['style'] ?? '' ), '.a{x:y}' ), var_export( $split['style'] ?? null, true ) );

$tokens = Design_Tokens::resolve( '', '<style>:root{--primary:#ff0000}</style><style media="(prefers-color-scheme: dark)">:root{--primary:#00ff00}</style><div class="x">x</div>' );
$expect( 'Design_Tokens: a dark-scheme <style media> is not the page\'s brand', strtoupper( $tokens['brand'] ) === '#FF0000', $tokens['brand'] );

echo "\nEnd to end: a static HTML design\n";
$zip_path = wp_tempnam( 'dxui-css-strings.zip' );
$zip      = new ZipArchive();
$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString(
	'index.html',
	'<!DOCTYPE html><html><head><title>Strings</title>'
	. '<style>.quote::before{content:"{";} .card{padding:24px;}</style>'
	. '<style media="(max-width: 600px)">.wide-only{display:none;}</style>'
	. '</head><body><section class="card"><p class="quote">Quoted</p><p class="wide-only">Only on wide screens</p></section></body></html>'
);
$zip->close();
$doc = Zip_Router::import(
	array(
		'name'     => 'css-strings.zip',
		'tmp_name' => $zip_path,
		'error'    => 0,
		'size'     => filesize( $zip_path ),
	)
);
wp_delete_file( $zip_path );
if ( is_wp_error( $doc ) ) {
	$expect( 'the ZIP imports', false, $doc->get_error_message() );
} else {
	$r = ( new Source_Compiler() )->compile( $doc );
	$p = new Tailwind_Purger();
	if ( ! empty( $r['static_html'] ) ) {
		$p->without_preflight();
	}
	$css = $p->compile( (string) ( $r['gutenberg_markup'] ?? '' ), (string) ( $r['custom_css'] ?? '' ), 7, '', (string) ( $r['design_css_raw'] ?? '' ), (string) ( $r['wrapper_style'] ?? '' ), (string) ( $r['tailwind_config'] ?? '' ) );
	$expect( 'the rule after content:"{" is scoped', str_contains( $css, '.dx-ui.dx-ui--7 .card' ) && 1 !== preg_match( '/(?:^|[};])\s*\.card\b/m', $css ), $css );
	$expect( 'the narrow-screen rule is under its media', 1 === preg_match( '/@media \(max-width: 600px\)\s*\{[^{}]*\.wide-only[^{}]*\{\s*display:\s*none/', $css ), $css );
	$expect( '…and nowhere outside it', 1 === preg_match_all( '/\.wide-only[^{]*\{\s*display:\s*none/', $css ), $css );
}

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
