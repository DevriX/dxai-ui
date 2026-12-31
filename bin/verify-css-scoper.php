<?php
/**
 * A design's stylesheet under its page's scope (Compiler\Css_Scoper): the document's own elements — `html`, `body` — stand for the
 * scope wrapper, alone or before what is inside them, at the top of the sheet and inside @media and @supports. And a design that
 * never ran under Tailwind gets no utility for a class name its own stylesheets never style (Compiler\Tailwind_Purger).
 * Run: wp eval-file bin/verify-css-scoper.php
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Css_Scoper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$fail   = 0;
$pass   = 0;
$expect = static function ( string $what, bool $ok, string $detail = '' ) use ( &$fail, &$pass ): void {
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? '  ok    ' : '  FAIL  ' ) . $what . ( ! $ok && $detail !== '' ? '  — ' . $detail : '' ) . "\n";
};
$scope = '.dx-ui.dx-ui--7';
Css_Scoper::set_root_classes( '' );
$css = static fn( string $sheet ): string => preg_replace( '/\s+/', ' ', Css_Scoper::apply( $scope, $sheet ) );

$cases = array(
	'body alone is the scope'                          => array( 'body { color: red; }', '.dx-ui.dx-ui--7 { color: red; }' ),
	'html alone is the scope'                          => array( 'html { font-size: 16px; }', '.dx-ui.dx-ui--7 { font-size: 16px; }' ),
	'a class inside body: under the scope'             => array( 'body .card { margin-left: 20px; }', '.dx-ui.dx-ui--7 .card, .dx-ui.dx-ui--7.card { margin-left: 20px; }' ),
	'inside html and body'                             => array( 'html body .card { margin: 0; }', '.dx-ui.dx-ui--7 .card, .dx-ui.dx-ui--7.card { margin: 0; }' ),
	'a child of body: a child of the scope'            => array( 'body > .card { margin: 0; }', '.dx-ui.dx-ui--7 > .card { margin: 0; }' ),
	'a tag inside body'                                => array( 'body h2 { line-height: 1.2; }', '.dx-ui.dx-ui--7 h2 { line-height: 1.2; }' ),
	'in a media query, as at the top'                  => array( '@media screen and (max-width: 768px) { body .border_gray { margin-left: 20px; } }', '@media screen and (max-width: 768px){.dx-ui.dx-ui--7 .border_gray, .dx-ui.dx-ui--7.border_gray { margin-left: 20px; }}' ),
	'in @supports, as at the top'                      => array( '@supports (display: grid) { body .grid { display: grid; } }', '@supports (display: grid){.dx-ui.dx-ui--7 .grid, .dx-ui.dx-ui--7.grid { display: grid; }}' ),
	'a list mixing body and a class'                   => array( 'body .a, .b { color: blue; }', '.dx-ui.dx-ui--7 .a, .dx-ui.dx-ui--7.a, .dx-ui.dx-ui--7 .b, .dx-ui.dx-ui--7.b { color: blue; }' ),
	'a class that only starts with body is a class'    => array( '.bodytext span { margin: 0; }', '.dx-ui.dx-ui--7 .bodytext span, .dx-ui.dx-ui--7.bodytext span { margin: 0; }' ),
	'a tag that only starts with body is not body'     => array( 'bodyx .y { margin: 0; }', '.dx-ui.dx-ui--7 bodyx .y { margin: 0; }' ),
);
foreach ( $cases as $what => list( $in, $want ) ) {
	$got = trim( (string) $css( $in ) );
	$expect( $what, $got === $want, 'got ' . $got );
}
// What scoped `body .x` used to be: a selector no element of the page can match.
$expect( 'no scoped rule names body after the scope', ! str_contains( (string) $css( "body .a { x: 1 } @media (min-width: 1px) { html body > .b { x: 2 } body ~ .c { x: 3 } }" ), $scope . ' body' ) );

// A design that never ran under Tailwind (Tailwind_Purger::without_preflight(): a Claude Design package, a static HTML site) gets no
// utility for a class name its own stylesheets never style: in its author's browser the name did nothing. Charter Construction:
// Bootstrap's `collapse in` on an open accordion panel (visibility: collapse hid it), a pasted ChatGPT answer's `text-base pb-10`, and
// WordPress's `size-full` on pictures (height: 100%).
echo "\nA design that never ran under Tailwind\n";
$markup   = '<div class="panel-collapse collapse in"><div class="text-base pb-10 own-card md:flex">x</div><img class="size-full flex" alt=""></div>';
$own_css  = '.own-card { color: red; } .flex { display: flex; } @media (min-width: 768px) { .md\\:flex { gap: 1px; } }';
$utility  = static fn( string $sheet, string $name, string $body ): bool => str_contains( $sheet, '.dx-ui.dx-ui--7 .' . $name . ' { ' . $body . ' }' );
$static   = new DX_UI\Compiler\Tailwind_Purger();
$static->without_preflight();
$sheet    = $static->compile( $markup, $own_css, 7 );
$expect( 'no utility for a name its stylesheets never style: collapse, size-full, text-base, pb-10', ! $utility( $sheet, 'collapse', 'visibility:collapse;' ) && ! $utility( $sheet, 'size-full', 'width:100%;height:100%;' ) && ! str_contains( $sheet, '.text-base {' ) && ! str_contains( $sheet, '.pb-10 {' ), $sheet );
$expect( 'a name its stylesheets style keeps its utility, escaped or not (flex, md:flex)', $utility( $sheet, 'flex', 'display:flex;' ) && $utility( $sheet, 'md\\:flex', 'display:flex;' ) );
$tailwind = ( new DX_UI\Compiler\Tailwind_Purger() )->compile( $markup, $own_css, 7 );
$expect( 'a design that ran under Tailwind still gets every utility in its markup', $utility( $tailwind, 'collapse', 'visibility:collapse;' ) && $utility( $tailwind, 'pb-10', 'padding-bottom:2.5rem;' ) && $utility( $tailwind, 'size-full', 'width:100%;height:100%;' ) );

// A value written in a class (`bg-[…]`) is one declaration of the design's scoped rule, and nothing more (Tailwind\Engine): markup a
// person or an AI wrote declared `background-color:red;}html{opacity:0`, a rule of its own for the whole page.
echo "\nA value written in a class stays in its rule\n";
$purger  = new DX_UI\Compiler\Tailwind_Purger();
$hostile = array( 'bg-[red;}html{opacity:0]', 'w-[10px}body{display:none]', 'text-[red;color:blue]', 'hover:bg-[red;}html{opacity:0]', 'm-[0]}html{opacity:0' );
$sheet   = $purger->compile( '<div class="' . esc_attr( implode( ' ', array_merge( $hostile, array( 'text-[red</style><b>]', 'p-[1px<!--]', 'max-w-[(100%]' ) ) ) ) . '">x</div>', '', 7 );
$expect( 'a value that would end the rule or the <style> makes no rule: nothing outside the scope, no html or body rule, no </style>', ! preg_match( '/\}\s*(?:html|body)\s*\{|<\/style|<!--|color:blue/i', $sheet ) && ! str_contains( $sheet, 'opacity:0' ) && ! str_contains( $sheet, 'display:none' ), (string) preg_replace( '/@keyframes.*$/s', '', $sheet ) );
$expect( '…and each is reported as a class the engine could not resolve', array_diff( array( 'bg-[red;}html{opacity:0]', 'w-[10px}body{display:none]', 'text-[red;color:blue]' ), $purger->unresolved( '<div class="bg-[red;}html{opacity:0] w-[10px}body{display:none] text-[red;color:blue]">x</div>', '' ) ) === array() );
$kept  = array(
	"bg-[url('/a;b.png')]"                      => "background-image:url('/a;b.png');",
	'bg-[url(data:image/svg+xml;utf8,<svg></svg>)]' => 'background-image:url(data:image/svg+xml;utf8,<svg></svg>);',
	"before:content-['a;b}']"                   => "content:'a;b}';",
	'grid-cols-[repeat(auto-fill,minmax(200px,1fr))]' => 'grid-template-columns:repeat(auto-fill,minmax(200px,1fr));',
	'w-[calc(100%-2rem)]'                       => 'width:calc(100% - 2rem);',
	'shadow-[0_2px_4px_rgba(0,0,0,.2)]'         => 'rgba(0,0,0,.2)',
);
$sheet = $purger->compile( '<div class="' . esc_attr( implode( ' ', array_keys( $kept ) ) ) . '">x</div>', '', 7 );
$lost  = array_keys( array_filter( $kept, static fn( string $body ): bool => ! str_contains( $sheet, $body ) ) );
$expect( 'a value with a ; or } inside quotes or brackets keeps its rule: a URL, a data: picture, content, repeat(), calc(), a shadow', $lost === array(), implode( ', ', $lost ) );

// What the engine cannot follow, the browser must not read either (Tailwind\Engine::safe_text()): a comment hides from the browser
// what the engine still counts, one left open hides every rule after it, and an address in url() written without quotes takes
// quotes and braces into itself. Each such class is refused on its own, so no two of them can make a comment together, and the
// class written after them keeps its rule.
$broken = array( 'bg-[red/*]', 'text-[red*/]', "bg-[url(a'b'.png)]", 'bg-[url(a(b).png)]', 'bg-[url(a_b.png)]', 'w-[1px\\]', 'w-[1px\\,]', "before:content-['a/*b']" );
$markup = '<div class="' . esc_attr( implode( ' ', $broken ) ) . ' pt-[7px]">x</div>';
$plain  = $purger->compile( '<div class="pt-[7px]">x</div>', '', 7 );
$no_new = static fn( string $sheet ): bool => substr_count( $sheet, '/*' ) === substr_count( $plain, '/*' ) && substr_count( $sheet, '*/' ) === substr_count( $plain, '*/' );
$sheet  = $purger->compile( $markup, '', 7 );
$expect( 'a value with a comment, a broken url() or a backslash outside quotes makes no rule', ! preg_match( '/red\/\*|red\*\/|url\(a[\'(\s]|1px\\\\|a\/\*b/', $sheet ), (string) preg_replace( '/@keyframes.*$/s', '', $sheet ) );
$expect( '…and each is reported as a class the engine could not resolve', array_diff( $broken, $purger->unresolved( $markup, '' ) ) === array(), wp_json_encode( array_values( array_diff( $broken, $purger->unresolved( $markup, '' ) ) ) ) );
$expect( '…and they leave no comment in the sheet, so the class written after them keeps its rule', $no_new( $sheet ) && str_contains( $sheet, 'padding-top:7px;' ), substr_count( $sheet, '/*' ) . ' comments' );

// A variant writes its brackets' text into the rule's at-rule or selector (Tailwind\Variants): `min-[…]:`, `@min-[…]:`, `supports-[…]:`,
// `[@…]:`, `[&…]:`, `group-[…]:` and `has-[…]:` closed the design's rule with it and opened one for the whole page.
echo "\nA variant written in a class stays in its rule\n";
$variants = array( 'min-[1px){}html{opacity:0]:flex', '@min-[1px){}html{opacity:0]:flex', 'supports-[x:y){}html{opacity:0]:flex', '[@media_print{}html{opacity:0}]:flex', '[&:hover{}html{opacity:0}]:flex', 'group-[:hover{}html{opacity:0}]:flex', 'has-[a{}html{opacity:0}]:flex', '[@media_print;]:flex', '[@media_print/*]:flex' );
$markup   = '<div class="' . esc_attr( implode( ' ', $variants ) ) . ' pt-[7px]">x</div>';
$sheet    = $purger->compile( $markup, '', 7 );
$expect( 'a variant that would end the rule makes no rule: no html rule, no ; or comment in an at-rule', ! preg_match( '/opacity:0|\}\s*html\s*\{|@media print[;\/]/i', $sheet ), (string) preg_replace( '/@keyframes.*$/s', '', $sheet ) );
$expect( '…and each is reported as a class the engine could not resolve', array_diff( $variants, $purger->unresolved( $markup, '' ) ) === array(), wp_json_encode( array_values( array_diff( $variants, $purger->unresolved( $markup, '' ) ) ) ) );
$expect( '…and they leave no comment in the sheet, so the class written after them keeps its rule', $no_new( $sheet ) && str_contains( $sheet, 'padding-top:7px;' ), substr_count( $sheet, '/*' ) . ' comments' );
$kept  = array(
	'min-[900px]:flex'                => '@media (min-width: 900px)',
	'@min-[30rem]:grid'               => '@container (min-width: 30rem)',
	'supports-[display:grid]:grid'    => '@supports (display:grid)',
	'[@media(hover:hover)]:underline' => '@media(hover:hover)',
	'[&>li]:p-2'                      => ' > li',
	"[&[data-open='1']]:block"        => "block[data-open='1']",
	'group-[.is-open]:block'          => '.group.is-open ',
	'data-[state=open]:block'         => '[data-state="open"]',
	"before:content-['\\201C']"       => "content:'\\201C';",
	'bg-[url(/img/a.png)]'            => 'background-image:url(/img/a.png);',
	"bg-[url('/img/a_b.png')]"        => "background-image:url('/img/a b.png');",
	'bg-[url(_/img/a.png_)]'          => 'background-image:url( /img/a.png );',
);
$sheet = $purger->compile( '<div class="' . esc_attr( implode( ' ', array_keys( $kept ) ) ) . '">x</div>', '', 7 );
$lost  = array_keys( array_filter( $kept, static fn( string $body ): bool => ! str_contains( $sheet, $body ) ) );
$expect( 'the variants and values a design draws with keep their rules: a width, a container, supports, an at-rule, a child, an attribute, a group, data, an escape in quotes, url() with and without quotes', $lost === array(), implode( ', ', $lost ) );

// The design's root class is on the scope element, but the templates draw the content in a <main> inside it (Template_Chrome::main_open())
// and the editor in its root container: a rule for the root's children is written for theirs too, at the weight the design gave it, and
// not where the child is picked by its place (bin/verify-root-children.cjs checks it in a browser).
echo "\nA rule for the root's children reaches them in the page's <main>\n";
Css_Scoper::set_root_classes( 'rv-root' );
$inner = '.dx-ui.dx-ui--7.rv-root > ' . Css_Scoper::CONTENT . ' > ';
$roots = array(
	'a child of the root: the scope\'s and the content\'s'  => array( '.rv-root > section { position: relative; }', '.dx-ui.dx-ui--7.rv-root > section, ' . $inner . 'section { position: relative; }' ),
	'written without spaces'                                => array( '.rv-root>section { margin: 0; }', '.dx-ui.dx-ui--7.rv-root>section, ' . $inner . 'section { margin: 0; }' ),
	'the next sections'                                     => array( '.rv-root > section + section { margin-top: 0; }', '.dx-ui.dx-ui--7.rv-root > section + section, ' . $inner . 'section + section { margin-top: 0; }' ),
	'a state of the root'                                   => array( '.rv-root:hover > a { color: red; }', '.dx-ui.dx-ui--7.rv-root:hover > a, .dx-ui.dx-ui--7.rv-root:hover > ' . Css_Scoper::CONTENT . ' > a { color: red; }' ),
	'a child picked by its place: the scope\'s only'         => array( '.rv-root > :first-child { margin: 0; }', '.dx-ui.dx-ui--7.rv-root > :first-child { margin: 0; }' ),
	'…by nth-child, or not the last'                        => array( '.rv-root > section:nth-child(2), .rv-root > section:not(:last-child) { margin: 0; }', '.dx-ui.dx-ui--7.rv-root > section:nth-child(2), .dx-ui.dx-ui--7.rv-root > section:not(:last-child) { margin: 0; }' ),
	'…or later in the run of siblings it picks'             => array( '.rv-root > section ~ section:last-child { margin: 0; }', '.dx-ui.dx-ui--7.rv-root > section ~ section:last-child { margin: 0; }' ),
	'a place inside the child is the child\'s: both'         => array( '.rv-root > section li:first-child { margin: 0; }', '.dx-ui.dx-ui--7.rv-root > section li:first-child, ' . $inner . 'section li:first-child { margin: 0; }' ),
	'a descendant: as before'                               => array( '.rv-root section { margin: 0; }', '.dx-ui.dx-ui--7.rv-root section { margin: 0; }' ),
);
foreach ( $roots as $what => list( $in, $want ) ) {
	$got = $css( $in );
	$expect( $what, $got === $want, $got );
}
$expect( 'the content element weighs nothing, and names the template\'s <main> and the editor\'s root container', str_starts_with( Css_Scoper::CONTENT, ':where(' ) && str_contains( Css_Scoper::CONTENT, 'main.dxui-main' ) && str_contains( Css_Scoper::CONTENT, '.is-root-container' ) && str_contains( DX_UI\Chrome\Template_Chrome::main_open( '<p>Body</p>' ), 'class="dxui-main"' ) );
Css_Scoper::set_root_classes( '' );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
