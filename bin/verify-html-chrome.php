<?php
/**
 * An HTML page's site header is read as the header, whatever opens the page before it.
 *
 *   bash bin/wp-php.sh bin/verify-html-chrome.php        (or: wp eval-file bin/verify-html-chrome.php --user=1)
 *
 * Source_Compiler reads an HTML page's top-level bands: a <header> (or a wrapper around exactly one, Semper Dry's sticky div) is the
 * site's header, but a <header> or <nav> after the page's content has begun is the page's own (an in-page table of contents, a
 * section's heading band). Taylored Restoration opens with a skip link ("Skip to content", a link to #main), and that counted as
 * content: its sticky wrapper with the top bar and the <header> became a section of the page — no header part, nothing installed as
 * Menus. A skip link (a link to a place on the page) and an empty band (a fixed header's spacer) only open the page.
 *
 * Compiles small pages through the compiler's own method; writes nothing. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Source_Compiler;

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

$compiler = new Source_Compiler();
$method   = new ReflectionMethod( $compiler, 'compile_html_document' );
$method->setAccessible( true );
// The types of a page's structures, in order.
$types = static function ( string $body ) use ( $compiler, $method ): array {
	$row = (array) $method->invoke( $compiler, '<!DOCTYPE html><html><head><title>T</title></head><body>' . $body . '</body></html>', array(), 'T', '/' );

	return array_map( static fn( $s ) => (string) $s['type'], (array) ( $row['structures'] ?? array() ) );
};
$header = '<header><a href="/"><img src="logo.png" alt="Logo"></a><nav aria-label="Primary"><a href="/services/">Services</a><a href="/about/">About</a></nav></header>';
$sticky = '<div data-sticky style="position:sticky;top:0"><div><p>25,000+ Homes Restored</p></div>' . $header . '</div>';
$skip   = '<a href="#main" style="position:absolute;left:-9999px">Skip to content</a>';
$main   = '<main id="main"><section><h1>Water damage</h1><p>Here fast.</p></section><section><h2>Services</h2><p>Every kind.</p></section></main>';
$footer = '<footer><p>© Taylored Restoration</p></footer>';
$show   = static fn( array $t ): string => implode( ', ', $t );

echo "What opens the page\n";
$t = $types( $skip . $sticky . $main . $footer );
$expect( 'a skip link, then a sticky wrapper with a top bar and the <header>: the wrapper is the header (Taylored Restoration)', 'header' === ( $t[1] ?? '' ) && 'footer' === end( $t ), $show( $t ) );
$t = $types( $skip . $header . $main . $footer );
$expect( 'a skip link, then the <header>: the header', 'header' === ( $t[1] ?? '' ), $show( $t ) );
$t = $types( '<div style="height:104px"></div>' . $header . $main . $footer );
$expect( 'an empty band (a fixed header\'s spacer), then the <header>: the header', 'header' === ( $t[1] ?? '' ), $show( $t ) );
$t = $types( $sticky . $main . $footer );
$expect( 'the sticky wrapper first: the header (Semper Dry)', 'header' === ( $t[0] ?? '' ), $show( $t ) );

echo "\nWhat is the page's own\n";
$t = $types( '<section><h2>Intro</h2><p>Words.</p></section>' . $header . $main );
$expect( 'a <header> after the page\'s content has begun: a section (a section\'s heading band)', 'section' === ( $t[1] ?? '' ), $show( $t ) );
$t = $types( '<a href="/coupons/">Save $100 on any job</a>' . $sticky . $main );
$expect( 'a link that leads away is the page\'s content (a promotion band): the header after it is the page\'s', 'header' !== ( $t[1] ?? '' ), $show( $t ) );
$t = $types( '<div><img src="banner.jpg" alt="Banner"></div>' . $header . $main );
$expect( 'a band with a picture and no words is content too', 'header' !== ( $t[1] ?? '' ), $show( $t ) );
$t = $types( $skip . '<main id="main"><header><h2>Our story</h2></header><section><h1>About</h1></section></main>' );
$expect( 'a <header> inside <main> stays the page\'s (after a skip link too)', ! in_array( 'header', $t, true ), $show( $t ) );

// Where the body is (Source_Compiler::body_of()): a document without a <body> tag starts its body where its head ends, and a
// `</body>` or `</div>` in a script or a comment does not end the page.
echo "\nWhere the page's body is\n";
$doc  = static function ( string $html ) use ( $compiler, $method ): array {
	return (array) $method->invoke( $compiler, $html, array(), 'T', '/' );
};
$row_types = static fn( array $row ): array => array_map( static fn( $s ) => (string) $s['type'], (array) ( $row['structures'] ?? array() ) );
$bands     = '<section><h1>First band</h1></section><section><h2>Second band</h2></section>' . $footer;
$whole     = static fn( array $row ): bool => str_contains( (string) $row['gutenberg_markup'], 'Second band' ) && 'footer' === ( $row_types( $row )[3] ?? '' );
$r         = $doc( '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Acme Plumbing | Home</title><style>.x{color:red}</style></head>' . $header . $bands . '</html>' );
$expect( 'no <body> tag: the title is not a band, the <header> is the header with its menu', 'header' === ( $row_types( $r )[0] ?? '' ) && count( (array) ( $r['structures'][0]['menu_items'] ?? array() ) ) === 2 && ! str_contains( (string) $r['gutenberg_markup'], 'Acme Plumbing' ), $show( $row_types( $r ) ) );
$r = $doc( '<!DOCTYPE html><title>Acme | Home</title><base href="/"><link rel="stylesheet" href="a.css">' . $header . $bands );
$expect( 'no <head> or <body> tag: the title and base open the head, the header is the header', 'header' === ( $row_types( $r )[0] ?? '' ) && $whole( $r ), $show( $row_types( $r ) ) );
$r = $doc( '<!DOCTYPE html><html><head><title>T</title></head><body>' . $header . $bands );
$expect( 'a <body> never closed: the header is the header', 'header' === ( $row_types( $r )[0] ?? '' ) && $whole( $r ), $show( $row_types( $r ) ) );
$r = $doc( '<!DOCTYPE html><html><head><!-- <body class="old"> --><title>T</title></head><body>' . $header . $bands . '</body></html>' );
$expect( 'a <body> in a comment of the head does not start the body', 'header' === ( $row_types( $r )[0] ?? '' ) && $whole( $r ), $show( $row_types( $r ) ) );
$r = $doc( '<!DOCTYPE html><html><head><title>T</title></head><body>' . $header . '<!-- old </body> --><section><h1>First band</h1></section><script>document.write("</body>")</script><section><h2>Second band</h2></section>' . $footer . '</body></html>' );
$expect( 'a </body> in a comment or a script does not end the page', $whole( $r ), $show( $row_types( $r ) ) );
$script = 'var t = "<div>x</div>"; el.innerHTML = `<p>${t}</p>`;';
$r      = $doc( '<!DOCTYPE html><html><head><title>T</title></head><body>' . $header . '<section><h1>First band</h1></section><script>' . $script . '</script><section><h2>Second band</h2></section>' . $footer . '</body></html>' );
$expect( 'other end tags in a script string: every band kept, and the page script is kept as written',$whole( $r ) && str_contains( (string) $r['custom_js'], $script ), $show( $row_types( $r ) ) );
$r = $doc( '<!DOCTYPE html><html><head><title>T</title></head><body>' . $header . '<section><h1>First band</h1><script>var s = "</span>";</script></section><style>.q::after{content:"</b>"}</style><section><h2>Second band</h2></section>' . $footer . '</body></html>' );
$expect( 'an end tag in the text of a script or a style is kept (as <\/x>), not dropped', str_contains( (string) $r['hover_css'], 'content:"<\/b>"' ) && str_contains( (string) ( $r['structures'][1]['source_html'] ?? '' ), 'var s = "<\/span>"' ), wp_json_encode( array( $r['hover_css'], $r['structures'][1]['source_html'] ?? '' ) ) );
$big = str_repeat( 'var x = "</div>" + 1; // </body>' . "\n", 40000 );
$r   = $doc( '<!DOCTYPE html><html><head><title>T</title><script>' . $big . '</script></head><body>' . $header . '<section><h1>First band</h1></section><script>' . $big . '</script><section><h2>Second band</h2></section>' . $footer . '</body></html>' );
$expect( 'a page with megabytes of inline script: every band kept', 'header' === ( $row_types( $r )[0] ?? '' ) && $whole( $r ), $show( $row_types( $r ) ) );
$r = $doc( '<style>.z{top:0}</style>' . $header . $bands );
$expect( 'markup that is not a whole document is read as it is (its <style> is the page\'s)', 'header' === ( $row_types( $r )[0] ?? '' ) && $whole( $r ) && str_contains( (string) $r['hover_css'], '.z{top:0}' ), $show( $row_types( $r ) ) );

echo "\n{$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	exit( 1 );
}
