<?php
/**
 * A counter keeps its number, and says it as the design wrote it (Jsx_Compiler::builtin_countup()).
 *
 *   wp eval-file bin/verify-countup.php
 *
 * The compiler stands in for any counter that animates — react-countup's, or a design's own that keeps its number in state — and
 * read only `value`: `<CountUp end={500} suffix="+" />` came out as "0+", and so did a design's own counter that takes `end`.
 * `prefix`, `decimals` and `separator` were dropped. A count with nothing to count in it ("24/7") was written to be counted to 0.
 * The runtime's side (the count as it plays, in a browser) is bin/verify-countup-runtime.cjs.
 *
 * Compiles small sources in memory; writes nothing to the site. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Html_To_Blocks;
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

/** The counter $tag compiles to, in a page that imports react-countup or declares $own as its CountUp. */
$counter = static function ( string $tag, string $own = '' ): string {
	$head = $own !== '' ? $own : "import CountUp from 'react-countup';";
	$html = (string) ( ( new Jsx_Compiler() )->compile_file( "$head\nexport default function Page() {\n  return (\n    <main>\n      <section><h2>Our numbers</h2><div className=\"stat\">$tag</div></section>\n      <section><h2>About us</h2></section>\n    </main>\n  );\n}\n" )[0]['html'] ?? '' );

	return preg_match( '#<div class="stat">(.*)</div>#s', $html, $m ) ? $m[1] : $html;
};
$own = 'function CountUp({ value, end, suffix }) { const [n, setN] = useState(0); return <span>{n}{suffix}</span>; }';

echo "react-countup\n";
$got = $counter( '<CountUp end={500} suffix="+" />' );
$expect( 'end={500} suffix="+": 500+, counted to 500', $got === '<span class="rv-num" data-countup="500" data-suffix="+">500+<span class="sr-only">500+</span></span>', $got );
$got = $counter( '<CountUp start={0} end={4.9} decimals={1} suffix="/5" />' );
$expect( 'end={4.9} decimals={1}: 4.9/5, the digits data-countup carries', $got === '<span class="rv-num" data-countup="4.9" data-suffix="/5">4.9/5<span class="sr-only">4.9/5</span></span>', $got );
$got = $counter( '<CountUp end={5} decimals={1} />' );
$expect( 'end={5} decimals={1}: 5.0, and data-decimals says so', $got === '<span class="rv-num" data-countup="5" data-suffix="" data-decimals="1">5.0<span class="sr-only">5.0</span></span>', $got );
$got = $counter( '<CountUp end={2} prefix="$" suffix="M" />' );
$expect( 'prefix="$": $2M, and data-prefix', $got === '<span class="rv-num" data-countup="2" data-suffix="M" data-prefix="$">$2M<span class="sr-only">$2M</span></span>', $got );
$got = $counter( '<CountUp end={12500} separator="," />' );
$expect( 'separator=",": 12,500, and data-separator', $got === '<span class="rv-num" data-countup="12500" data-suffix="" data-separator=",">12,500<span class="sr-only">12,500</span></span>', $got );
$got = $counter( '<CountUp end={12500} />' );
$expect( 'no separator: written as the number is', $got === '<span class="rv-num" data-countup="12500" data-suffix="">12500<span class="sr-only">12500</span></span>', $got );

echo "\nA design's own counter\n";
$got = $counter( '<CountUp value={62} suffix="%" />', $own );
$expect( 'value={62}: as before, byte for byte', $got === '<span class="rv-num" data-countup="62" data-suffix="%">62%<span class="sr-only">62%</span></span>', $got );
$got = $counter( '<CountUp end={62} suffix="%" />', $own );
$expect( 'end={62}: 62%, not 0%', $got === '<span class="rv-num" data-countup="62" data-suffix="%">62%<span class="sr-only">62%</span></span>', $got );
$got = $counter( '<CountUp value={4.5} />', $own );
$expect( 'value={4.5}: 4.5, the runtime keeps its digit', $got === '<span class="rv-num" data-countup="4.5" data-suffix="">4.5<span class="sr-only">4.5</span></span>', $got );
$got = $counter( '<CountUp value="24/7" />', $own );
$expect( 'value="24/7": nothing to count, the text as written and nothing for the runtime', $got === '<span class="rv-num">24/7</span>', $got );
$got = $counter( '<CountUp value="62" end={9} />', $own );
$expect( 'value before end', str_contains( $got, 'data-countup="62"' ), $got );

echo "\nThe class the design gave it\n";
$styled = static fn( string $root ): string => "function CountUp({ value, suffix = '', className }) { const [n, setN] = useState(0); return (\n    $root\n      {n}{suffix}\n    </span>\n  ); }";
$got    = $counter( '<CountUp value={62} suffix="%" />', $styled( '<span className="text-5xl font-bold tabular-nums text-primary">' ) );
$expect( 'its own element\'s class, not rv-num', $got === '<span class="text-5xl font-bold tabular-nums text-primary" data-countup="62" data-suffix="%">62%<span class="sr-only">62%</span></span>', $got );
$got = $counter( '<CountUp value={62} suffix="%" />', "function CountUp({ value, suffix = '' }) {\n  const { ref, visible } = useReveal(0.4);\n  const [n, setN] = useState(0);\n  return (\n    <span ref={ref} className=\"rv-num\">\n      {n.toLocaleString()}\n      {suffix}\n      <span className=\"sr-only\">\n        {value}\n        {suffix}\n      </span>\n    </span>\n  );\n}" );
$expect( 'a counter written rv-num, with its own copy for screen readers: as before, byte for byte', $got === '<span class="rv-num" data-countup="62" data-suffix="%">62%<span class="sr-only">62%</span></span>', $got );
$got = $counter( '<CountUp value={62} />', $styled( '<span className={"text-4xl font-semibold"}>' ) );
$expect( 'a quoted literal in braces', str_starts_with( $got, '<span class="text-4xl font-semibold" data-countup="62"' ), $got );
$got = $counter( '<CountUp value={62} />', $styled( "<span className={`text-4xl\n        font-semibold`}>" ) );
$expect( 'a template literal with nothing in it, on one line', str_starts_with( $got, '<span class="text-4xl font-semibold" data-countup="62"' ), $got );
$got = $counter( '<CountUp value={62} className="text-3xl text-emerald-600" />', $styled( '<span className={className}>' ) );
$expect( 'className={className}: the class it was handed', str_starts_with( $got, '<span class="text-3xl text-emerald-600" data-countup="62"' ), $got );
$got = $counter( '<CountUp value={62} />', $styled( '<span className={className}>' ) );
$expect( 'className={className} and none handed: rv-num', str_starts_with( $got, '<span class="rv-num" data-countup="62"' ), $got );
$got = $counter( '<CountUp value={62} className="text-3xl" />', $styled( '<span className="text-5xl">' ) );
$expect( 'a className its own element does not take is not used', str_starts_with( $got, '<span class="text-5xl" data-countup="62"' ), $got );
$got = $counter( '<CountUp value={62} className="text-3xl" />', $styled( '<span className="text-5xl" {...rest}>' ) );
$expect( 'a spread after the class passes on the className handed', str_starts_with( $got, '<span class="text-3xl" data-countup="62"' ), $got );
$got = $counter( '<CountUp value={62} />', $styled( '<span data-on={n > 0 ? "y" : "n"} title="a > b" className="text-6xl">' ) );
$expect( 'a > in an expression or a quoted value before the class does not end the tag', str_starts_with( $got, '<span class="text-6xl" data-countup="62"' ), $got );
$got = $counter( '<CountUp value={62} />', $styled( '<span data-class="x" className={cn("text-5xl", big && "md:text-7xl")}>' ) );
$expect( 'a class only a render could tell: rv-num, as before (and data-class is not class)', str_starts_with( $got, '<span class="rv-num" data-countup="62"' ), $got );
$got = $counter( '<CountUp value={62} />', "function CountUp({ value }) { const [n, setN] = useState(0); return (\n    <div>\n      <span className=\"text-5xl\">{n}</span>\n    </div>\n  ); }" );
$expect( 'a class on an element inside, not the one returned: rv-num', str_starts_with( $got, '<span class="rv-num" data-countup="62"' ), $got );
$got = $counter( '<CountUp value="24/7" />', $styled( '<span className="text-5xl font-bold">' ) );
$expect( 'nothing to count: the text as written, in its class', $got === '<span class="text-5xl font-bold">24/7</span>', $got );
$got = $counter( '<CountUp end={98} suffix="%" className="text-4xl font-extrabold text-emerald-600" />' );
$expect( 'react-countup: its className', $got === '<span class="text-4xl font-extrabold text-emerald-600" data-countup="98" data-suffix="%">98%<span class="sr-only">98%</span></span>', $got );
$got = $counter( '<CountUp end={98} className={"a\" onmouseover=\"x"} />' );
$doc = new DOMDocument();
libxml_use_internal_errors( true );
$doc->loadHTML( '<?xml encoding="utf-8"?><div>' . $got . '</div>' );
libxml_clear_errors();
$span = $doc->getElementsByTagName( 'span' )->item( 0 );
$expect( 'react-countup: a class with a quote stays inside the attribute', $span instanceof DOMElement && ! $span->hasAttribute( 'onmouseover' ) && $span->getAttribute( 'class' ) === 'a" onmouseover="x', $got );

echo "\nAs a block\n";
$blocks = static function ( string $span ): array {
	$out  = array();
	$walk = static function ( array $list ) use ( &$walk, &$out ): void {
		foreach ( $list as $b ) {
			if ( ! empty( $b['blockName'] ) ) {
				$out[] = (string) $b['blockName'];
			}
			$walk( (array) ( $b['innerBlocks'] ?? array() ) );
		}
	};
	$html = ( new Html_To_Blocks() )->convert( '<div class="stat">' . $span . '</div>' );
	$walk( parse_blocks( $html ) );

	return array( $out, $html );
};
list( $names ) = $blocks( $counter( '<CountUp end={500} suffix="+" />' ) );
$expect( 'a plain counter is still dx-ui/countup', in_array( 'dx-ui/countup', $names, true ), implode( ',', $names ) );
list( $names, $html ) = $blocks( $counter( '<CountUp end={2} prefix="$" suffix="M" />' ) );
$expect( 'one with a prefix the block cannot hold keeps its markup, prefix and all', ! in_array( 'dx-ui/countup', $names, true ) && str_contains( $html, 'data-prefix="$"' ) && str_contains( $html, '$2M' ), $html );
list( $names, $html ) = $blocks( $counter( '<CountUp end={98} suffix="%" className="text-4xl font-extrabold" />' ) );
$parsed               = parse_blocks( $html );
$found                = null;
$find                 = static function ( array $list ) use ( &$find, &$found ): void {
	foreach ( $list as $b ) {
		if ( ( $b['blockName'] ?? '' ) === 'dx-ui/countup' ) {
			$found = $b;
		}
		$find( (array) ( $b['innerBlocks'] ?? array() ) );
	}
};
$find( $parsed );
$expect(
	'one in the design\'s class is dx-ui/countup, holding that class, and saves to the same bytes',
	is_array( $found ) && ( $found['attrs']['className'] ?? '' ) === 'text-4xl font-extrabold'
		&& trim( (string) $found['innerHTML'] ) === Html_To_Blocks::countup_html( $found['attrs'] ),
	$html
);

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
