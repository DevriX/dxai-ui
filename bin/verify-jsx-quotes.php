<?php
/**
 * A quote in JSX text is a character, not a string: the page around it is read whole (Jsx_Scan).
 *
 *   wp eval-file bin/verify-jsx-quotes.php
 *
 * The JSX readers took every quote for the start of a string, an apostrophe between two letters aside (`don't`). So
 * `customers' homes`, `the '90s`, `5' tall` or `a 27" monitor` in a heading opened a string that never closed: the page's
 * `return (…)` was never found and the page compiled to nothing, with nothing reported. A component written as
 * `const Team = () => <section>…'90s…</section>;` swallowed the rest of the file the same way.
 *
 * Compiles small sources in memory; writes nothing to the site. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Jsx_Compiler;
use DX_UI\Compiler\Tsx_Section_Splitter;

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

/**
 * The sections a source compiles to, their markup as one string, its text and the kinds of what could not be evaluated.
 *
 * @return array{count:int, html:string, text:string, notes:array<int, string>}
 */
$compile = static function ( string $src ): array {
	Jsx_Compiler::reset_unevaluated();
	$sections = ( new Jsx_Compiler() )->compile_file( $src );
	$html     = implode( "\n", array_map( static fn( $s ) => (string) ( $s['html'] ?? '' ), $sections ) );

	return array(
		'count' => count( $sections ),
		'html'  => $html,
		'text'  => (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
		'notes' => array_values( array_unique( array_map( static fn( $n ) => (string) ( $n['kind'] ?? '' ), Jsx_Compiler::all_unevaluated() ) ) ),
	);
};
$has = static fn( string $text, string $part ): bool => str_contains( $text, $part );

echo "A quote in a heading\n";
$page = static fn( string $h1 ): string => "export default function Page() {\n  return (\n    <main>\n      <section className=\"hero\"><h1>$h1</h1></section>\n      <section className=\"about\"><h2>About us</h2></section>\n    </main>\n  );\n}\n";
foreach ( array( "We fix customers' homes", "Since the '90s", "Crews 5' tall", 'A 27" monitor', 'Press the ` key', "We don't wait" ) as $h1 ) {
	$r = $compile( $page( $h1 ) );
	$expect( "`$h1`: both sections, the heading as written, nothing unread", $r['count'] === 2 && $has( $r['text'], $h1 ) && $has( $r['text'], 'About us' ) && $r['notes'] === array(), wp_json_encode( $r ) );
}

echo "\nQuotes all through a page\n";
$r = $compile(
	<<<'TSX'
import { Star } from "lucide-react";
import { useState } from "react";
const features = [
  { title: "Owner's pick", icon: <Star className="h-4 w-4" /> },
  { title: "A 6' ladder", icon: <Star className="h-4 w-4" /> },
];
const tagline = <em>Since the '90s</em>;
const Team = () => <section className="team"><h2>Crew's corner</h2></section>;
const Quote = ({ who }: { who: string }) => (
  <blockquote>"Great," said {who}'s mom</blockquote>
);
function Badge({ label }: { label: string }) {
  return <span className="badge">{label}'s pick</span>;
}
export default function Index() {
  const [open, setOpen] = useState<boolean>(false);
  const show = true;
  return (
    <main>
      {/* the owners' page */}
      <section className="hero">
        <h1>We fix customers' homes</h1>
        {tagline}
        <p>A 27" monitor, crews 5' tall. Step 1) then {"} done"} and {'it\'s'}.</p>
        <img src="/van.png" alt="the owners' van" />
        <Badge label="Pat" />
      </section>
      <section className="features">
        {features.map((f) => <div key={f.title}>{f.icon}<span>{f.title}</span></div>)}
        <ul>{["Roofs", "Siding"].map((it) => (<li key={it}>{it}' n "more"</li>))}</ul>
        <>Fragment's text</>
      </section>
      {show && <section className="cta"><h2>Don't wait</h2><button onClick={() => setOpen(!open)}>Toggle</button>{open ? <p>Open's here</p> : <p>Closed' sign</p>}</section>}
      <Team />
      <section className="quote"><Quote who="Pat" /></section>
      <section className="last">
        {// the crews' note
        }
        <h2>The end's here</h2>
      </section>
    </main>
  );
}
TSX
);
$expect( 'every section is there, the last one too', $r['count'] === 6 && $has( $r['text'], "The end's here" ), wp_json_encode( array( $r['count'], $r['text'] ) ) );
$expect( '…the heading and a paragraph of quotes, `{"} done"}` and `{\'it\\\'s\'}` as text', $has( $r['text'], "We fix customers' homes" ) && $has( $r['text'], 'A 27" monitor, crews 5\' tall. Step 1) then } done and it\'s.' ), $r['text'] );
$expect( '…an attribute with an apostrophe', $has( $r['html'], 'alt="the owners&#039; van"' ) || $has( $r['html'], 'alt="the owners\' van"' ), $r['html'] );
$expect( '…a component, a const and a list of objects with JSX in them', $has( $r['text'], "Pat's pick" ) && $has( $r['text'], "Since the '90s" ) && $has( $r['text'], "Owner's pick" ) && $has( $r['text'], "A 6' ladder" ), $r['text'] );
$expect( '…a list, a fragment, `&&` and a ternary', $has( $r['text'], 'Roofs\' n "more"' ) && $has( $r['text'], 'Siding\' n "more"' ) && $has( $r['text'], "Fragment's text" ) && $has( $r['text'], "Don't wait" ) && $has( $r['text'], "Open's here" ) && $has( $r['text'], "Closed' sign" ), $r['text'] );
$expect( '…a component written as an arrow with no brackets, and one in brackets', $has( $r['text'], "Crew's corner" ) && $has( $r['text'], "\"Great,\" said Pat's mom" ), $r['text'] );
$expect( '…the comments are not text, and nothing is left unread', ! $has( $r['text'], 'owners\' page' ) && ! $has( $r['text'], 'crews\' note' ) && $r['notes'] === array(), wp_json_encode( array( $r['text'], $r['notes'] ) ) );

echo "\nA `<` that is no element\n";
$r = $compile( "const pick = <T,>(list: T[]): T => list[0];\nconst first = <T extends unknown>(xs: T[]) => xs[0];\ntype F = <T>(x: T) => T;\nexport default function Page() {\n  const n = 2;\n  const small = n <3;\n  return (\n    <main>\n      <section><h1>We fix customers' homes</h1></section>\n      <section><h2>{small ? \"Small\" : \"Big\"}</h2></section>\n    </main>\n  );\n}\n" );
$expect( 'type parameters and a comparison: the page is still read whole', $r['count'] === 2 && $has( $r['text'], "We fix customers' homes" ) && $has( $r['text'], 'Small' ), wp_json_encode( $r ) );

echo "\nThe section splitter\n";
$src  = "const About = () => {\n  return <section><h2>We fix customers' homes</h2></section>;\n};\nconst Team = () => <section><h2>Since the '90s</h2></section>;\nexport default function Index() {\n  return (\n    <main>\n      <About />\n      <Team />\n    </main>\n  );\n}\n";
$code = array();
foreach ( Tsx_Section_Splitter::extract_components_public( $src ) as $component ) {
	$code[ (string) $component['name'] ] = (string) $component['code'];
}
$expect( 'a component ends at its own closing brace', ( $code['About'] ?? '' ) === "const About = () => {\n  return <section><h2>We fix customers' homes</h2></section>;\n}", wp_json_encode( $code['About'] ?? null ) );
$expect( 'an arrow with no brackets ends at its own semicolon, not further down the file', ( $code['Team'] ?? '' ) === "const Team = () => <section><h2>Since the '90s</h2></section>;", wp_json_encode( $code['Team'] ?? null ) );
$expect( 'the page is its own component', str_starts_with( $code['Index'] ?? '', 'export default function Index()' ), wp_json_encode( array_keys( $code ) ) );

echo "\nJSX that cannot be read is said\n";
$r = $compile( "export default function Page() {\n  return (\n    <main>\n      <section><h1>Open {\"x\"</h1></section>\n    </main>\n  );\n}\n" );
$expect( 'a page whose JSX never closes renders nothing and says so (jsx-not-read)', $r['count'] === 0 && in_array( 'jsx-not-read', $r['notes'], true ), wp_json_encode( $r ) );
$r = $compile( $page( 'All good' ) );
$expect( '…and a page that reads well says nothing', $r['count'] === 2 && $r['notes'] === array(), wp_json_encode( $r['notes'] ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
