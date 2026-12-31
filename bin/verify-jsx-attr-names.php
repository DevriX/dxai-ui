<?php
/**
 * An attribute is written only under a name that is one, and never as an event handler (Jsx_Compiler::html_attrs()).
 *
 *   wp eval-file bin/verify-jsx-attr-names.php
 *
 * A key spread onto an element (`<section {...extra}>`) was written as the attribute's name as it was: `"x onmouseover=alert(1)
 * y"` became three attributes, one a script, and `'"><img src=x onerror=…>'` closed the tag and added an element. An `on…`
 * written as a string — `onError="…"`, or spread — was written as an inline script, which React never renders. Pasted AI
 * components reach this path.
 *
 * Compiles small sources in memory; writes nothing to the site. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Jsx_Compiler;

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

/** The first section's markup and the notes of what was not read, as `kind:source`. */
$compile = static function ( string $consts, string $band ): array {
	Jsx_Compiler::reset_unevaluated();
	$sections = ( new Jsx_Compiler() )->compile_file( "$consts\nexport default function Page() {\n  return (\n    <main>\n      $band\n      <section><h2>About us</h2></section>\n    </main>\n  );\n}\n" );

	return array(
		'html'  => (string) ( $sections[0]['html'] ?? '' ),
		'count' => count( $sections ),
		'notes' => array_map( static fn( $n ) => (string) ( $n['kind'] ?? '' ) . ':' . (string) ( $n['source'] ?? '' ), Jsx_Compiler::all_unevaluated() ),
	);
};
$scripted = static fn( string $html ): bool => 1 === preg_match( '/<[^>]*\son[a-z]+\s*=/i', $html );

echo "A spread key that is no attribute name\n";
$r = $compile( 'const extra = { "x onmouseover=alert(1) y": "1" };', '<section {...extra}><h1>Hi</h1></section>' );
$expect( 'a key with spaces and "=" is left out: no handler, the band as drawn', $r['html'] === '<section><h1>Hi</h1></section>' && ! $scripted( $r['html'] ), $r['html'] );
$expect( '…and said (attribute-name)', in_array( 'attribute-name:x onmouseover=alert(1) y', $r['notes'], true ), wp_json_encode( $r['notes'] ) );
$r = $compile( "const extra = { '\"><img src=x onerror=alert(1)>': \"1\" };", '<section {...extra}><h1>Hi</h1></section>' );
$expect( 'a key that would close the tag adds no element', $r['html'] === '<section><h1>Hi</h1></section>' && ! str_contains( $r['html'], '<img' ), $r['html'] );
$expect( '…and is said', in_array( 'attribute-name:"><img src=x onerror=alert(1)>', $r['notes'], true ), wp_json_encode( $r['notes'] ) );
$r = $compile( 'const extra = { "a/b": "1", "1st": "1", "": "1" };', '<section {...extra}><h1>Hi</h1></section>' );
$expect( 'a key with a slash, one starting with a digit, an empty one: all left out', $r['html'] === '<section><h1>Hi</h1></section>', $r['html'] );

echo "\nAn event handler written as a string\n";
$r = $compile( 'const extra = { onMouseOver: "alert(1)", onerror: "alert(2)" };', '<section {...extra}><h1>Hi</h1></section>' );
$expect( 'spread onto the element: not written', $r['html'] === '<section><h1>Hi</h1></section>', $r['html'] );
$r = $compile( '', '<section><img src="/a.png" alt="A" onError="this.src=\'/b.png\'" onLoad="x()" /><h1>Hi</h1></section>' );
$expect( 'written on the element: not written, the image kept', str_contains( $r['html'], '<img src="/a.png" alt="A">' ) && ! $scripted( $r['html'] ), $r['html'] );
$r = $compile( 'const go = () => {};', '<section><button onClick={go} onMouseEnter={() => go()}>Go</button><h1>Hi</h1></section>' );
$expect( 'a function, as before: no attribute, the button kept', str_contains( $r['html'], '<button type="button">Go</button>' ) && ! $scripted( $r['html'] ), $r['html'] );

echo "\nAttributes that are attributes stay\n";
$r = $compile(
	'const extra = { "data-x": 1, "aria-hidden": true, id: "a", "xml:lang": "en", "data-on-click": "y" };',
	'<section {...extra}><details open><summary>More</summary><p>Text</p></details><label htmlFor="e" className="lbl">Email</label><svg viewBox="0 0 1 1" strokeWidth={2} xlinkHref="#a"><path d="M0 0" /></svg><h1 data-testid="t" aria-label="L" tabIndex={0}>Hi</h1></section>'
);
foreach ( array( 'data-x="1"', 'aria-hidden="true"', 'id="a"', 'xml:lang="en"', 'data-on-click="y"', '<details open', 'for="e"', 'class="lbl"', 'viewBox="0 0 1 1"', 'stroke-width="2"', 'xlink:href="#a"', 'data-testid="t"', 'aria-label="L"', 'tabindex="0"' ) as $attr ) {
	$expect( "$attr", str_contains( $r['html'], $attr ), $r['html'] );
}
$expect( '…with nothing said', $r['notes'] === array(), wp_json_encode( $r['notes'] ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
