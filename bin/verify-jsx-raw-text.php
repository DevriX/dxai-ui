<?php
/**
 * A <style> or <script> keeps its text as written, and dangerouslySetInnerHTML is its element's content (Jsx_Compiler,
 * Dc_Renderer).
 *
 *   wp eval-file bin/verify-jsx-raw-text.php
 *
 * The text of a <style> was HTML-escaped, so `.hero > .title` became `.hero &gt; .title`, a selector that matches nothing,
 * and a JSON-LD <script> stopped being JSON; Claude Design templates the same. dangerouslySetInnerHTML was written as an
 * attribute holding its content's words, so `<div dangerouslySetInnerHTML={{ __html: "<strong>Bold</strong>" }} />` lost its
 * markup. A <style> beside the page's bands, not in one, was dropped with its rules, and one written before a wrapper kept the
 * wrapper's bands from being read as sections.
 *
 * Compiles small sources in memory; writes nothing to the site. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Dc_Renderer;
use DX_UI\Compiler\Dc_Script;
use DX_UI\Compiler\Jsx_Compiler;
use DX_UI\Compiler\Source_Compiler;
use DX_UI\Connectors\Lovable_Connector;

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

/** The sections a source compiles to: their count and their markup as one string. */
$compile = static function ( string $src ): array {
	Jsx_Compiler::reset_unevaluated();
	$sections = ( new Jsx_Compiler() )->compile_file( $src );

	return array(
		'count' => count( $sections ),
		'html'  => implode( "\n", array_map( static fn( $s ) => (string) ( $s['html'] ?? '' ), $sections ) ),
	);
};
$page = static fn( string $band, string $more = '' ): string => "export default function Page() {\n  return (\n    <main>\n      $band\n      <section><h2>About us</h2></section>$more\n    </main>\n  );\n}\n";
$has  = static fn( array $r, string $part ): bool => str_contains( $r['html'], $part );

echo "A <style> keeps its rules as written\n";
$r = $compile( $page( '<section className="hero"><style>{`.hero > .title { color: red; } .a[data-x="1"]::after { content: "&"; }`}</style><h1 className="title">Hi</h1></section>' ) );
$expect( 'a template literal: `>`, `&` and quotes as written', $has( $r, '<style>.hero > .title { color: red; } .a[data-x="1"]::after { content: "&"; }</style>' ) && $r['count'] === 2, $r['html'] );
$r = $compile( $page( '<section className="hero"><style>{".hero > .title { color: red; }"}</style><h1 className="title">Hi</h1></section>' ) );
$expect( 'a string', $has( $r, '<style>.hero > .title { color: red; }</style>' ), $r['html'] );
$r = $compile( $page( '<section className="hero"><style dangerouslySetInnerHTML={{ __html: ".hero > .title { color: red; }" }} /><h1 className="title">Hi</h1></section>' ) );
$expect( 'given as dangerouslySetInnerHTML', $has( $r, '<style>.hero > .title { color: red; }</style>' ) && ! $has( $r, 'dangerously' ), $r['html'] );
$r = $compile( $page( '<section className="hero"><style>{`.a::after { content: "</style><b>x</b>"; }`}</style><h1>Kept</h1></section>' ) );
$expect( 'an end tag inside its text cannot end it early: written <\/…, the band after it whole', $has( $r, '<style>.a::after { content: "<\/style><b>x<\/b>"; }</style><h1>Kept</h1>' ) && $r['count'] === 2, $r['html'] );
$r = $compile( $page( '<section><script type="application/ld+json">{\'{"name":"A & B","url":"/a?b=1&c=2"}\'}</script><h1>Hi</h1></section>' ) );
$expect( 'a JSON-LD <script> stays JSON', $has( $r, '<script type="application/ld+json">{"name":"A & B","url":"/a?b=1&c=2"}</script>' ), $r['html'] );
$r = $compile( $page( '<section><p>{"5 > 3 & 2"}</p><p>Tom &amp; Jerry</p></section>' ) );
$expect( 'the text of any other element is escaped as before', $has( $r, '<p>5 &gt; 3 &amp; 2</p>' ) && $has( $r, '<p>Tom &amp; Jerry</p>' ), $r['html'] );

echo "\ndangerouslySetInnerHTML is the element's content\n";
$r = $compile( $page( '<section><div dangerouslySetInnerHTML={{ __html: "<strong>Bold</strong> more" }} /></section>' ) );
$expect( 'its HTML inside the element, no attribute of that name', $has( $r, '<div><strong>Bold</strong> more</div>' ) && stripos( $r['html'], 'dangerously' ) === false, $r['html'] );
$r = $compile( "const body = \"<p>One &amp; <em>two</em></p>\";\n" . $page( '<section><article className="prose" dangerouslySetInnerHTML={{ __html: body }} /></section>' ) );
$expect( 'from a const', $has( $r, '<article class="prose"><p>One &amp; <em>two</em></p></article>' ), $r['html'] );
$r = $compile( "const Rich = ({ html }) => <div className=\"rich\" dangerouslySetInnerHTML={{ __html: html }} />;\n" . $page( '<section><Rich html="<b>Hi</b> there" /></section>' ) );
$expect( 'from a component\'s prop', $has( $r, '<div class="rich"><b>Hi</b> there</div>' ), $r['html'] );

echo "\nA <style> beside the page's bands\n";
$r = $compile( "export default function Page() {\n  return (\n    <main>\n      <style>{`.hero > .title { color: red; }`}</style>\n      <section className=\"hero\"><h1 className=\"title\">Hi</h1></section>\n      <section><h2>Two</h2></section>\n    </main>\n  );\n}\n" );
$expect( 'goes into the first band, not lost', $r['count'] === 2 && $has( $r, '<section class="hero"><style>.hero > .title { color: red; }</style><h1 class="title">Hi</h1></section>' ), $r['html'] );
$r = $compile( "export default function Page() {\n  return (\n    <div>\n      <style>{`.x { color: red; }`}</style>\n      <div className=\"wrap\">\n        <section><h1>One</h1></section>\n        <section><h2>Two</h2></section>\n      </div>\n    </div>\n  );\n}\n" );
$expect( 'before a wrapper: the wrapper\'s bands are still two sections', $r['count'] === 2 && $has( $r, '<style>.x { color: red; }</style><h1>One</h1>' ), wp_json_encode( $r ) );

echo "\nThrough the compiler, into the design's CSS\n";
global $wpdb;
$posts  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
$source = ( new Lovable_Connector() )->from_code( "export default function Page() {\n  return (\n    <main>\n      <style>{`.zz-page > p { color: red; }`}</style>\n      <section className=\"hero\"><style>{`.hero > .title::after { content: \"&\"; }`}</style><h1 className=\"title\">Hi</h1></section>\n      <section><h2>Two</h2></section>\n    </main>\n  );\n}\n", '', 'Raw text check' );
$css    = is_wp_error( $source ) ? '' : (string) ( ( new Source_Compiler() )->compile( $source )['custom_css'] ?? '' );
$expect( 'a band\'s <style> and the page\'s are in custom_css as written', str_contains( $css, '.hero > .title::after { content: "&"; }' ) && str_contains( $css, '.zz-page > p { color: red; }' ), $css );
$expect( 'nothing was written to the site', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) === $posts );

echo "\nClaude Design templates\n";
$logic  = new Dc_Script( 'class Component extends DCLogic { state = { c: "red" }; renderVals() { return { color: this.state.c, name: "A & B" }; } }', array() );
$render = static fn( string $template ): string => (string) ( ( new Dc_Renderer( $logic ) )->render( $template )['html'] ?? '' );
$html   = $render( '<section><style>.a > .b { content: "&"; color: {{ color }}; }</style><p class="b">Hi</p></section>' );
$expect( 'a <style>, a value put in it included, as written', str_contains( $html, '<style>.a > .b { content: "&"; color: red; }</style>' ), $html );
$html = $render( '<section><script type="application/ld+json">{"name":"{{ name }}","url":"/a?b=1&c=2"}</script><p>Hi</p></section>' );
$expect( 'a JSON-LD <script> stays JSON', str_contains( $html, '<script type="application/ld+json">{"name":"A & B","url":"/a?b=1&c=2"}</script>' ), $html );
$html = $render( '<section><p>5 > 3 &amp; "q"</p></section>' );
$expect( 'other text is escaped as before', str_contains( $html, '<p>5 &gt; 3 &amp; &quot;q&quot;</p>' ), $html );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
