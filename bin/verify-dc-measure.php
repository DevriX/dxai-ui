<?php
/**
 * A size a Claude Design page measures of one of its elements is followed on the page, not frozen at the value it starts with.
 *
 *   wp eval-file bin/verify-dc-measure.php
 *
 * A design with a fixed header puts a box under it so the page starts below the header: the box is as high as the header,
 * which the page measures (`headerRef = React.createRef()`, `<header ref="{{ headerRef }}">`, a ResizeObserver in
 * componentDidMount() that sets `hh` to `this.headerRef.current.offsetHeight`, and `height: (hh || 130) + 'px'` on the box).
 * The compiler runs the script once, with no browser, so `hh` was never set: the box was drawn 130px high at every width, under
 * a header 156px high on a computer (the top of the page under the header) and 102px on a phone (a gap above it). And the ref
 * was written into the markup as `ref="[object Object]"`, which turned the header into a block of raw HTML nobody can edit.
 *
 * What is checked here (bin/verify-dc-measure.cjs runs what the page does with it, in a browser):
 *
 *   - componentDidMount() is read for the state keys that hold a size of an element: offsetHeight and the other sizes of an
 *     element, `getBoundingClientRect().height` / `.width`, written in place or through locals, rounded with Math.round / ceil /
 *     floor or not, with `?.` or not; a value worked out from the size (`el.offsetHeight + 10`) is not one;
 *   - a `ref` is never an attribute; the element of a ref a size is measured of says so (`data-dxui-measured="hh:offsetHeight"`);
 *   - a style property that changes with the size in pixels on a straight line says how (`data-dxui-measure="height:hh:1:0"`,
 *     `scroll-margin-top:hh:1:16`), in a style object or a style string, and is drawn as it first renders;
 *   - one that changes with it any other way (`Math.max(hh, 150)`) is drawn as it first renders, and reported; one that does not
 *     change with it says nothing;
 *   - the page gets the runtime for it.
 *
 * Writes nothing to the site. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Dc_Renderer;
use DX_UI\Compiler\Dc_Script;
use DX_UI\Compiler\Motion_Runtime;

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

// A page whose mount measures with what is given here, and whose values follow `hh` as the designs write it.
$page = static function ( string $measure ): string {
	return 'class Component extends DCLogic {
  state = { open: false };
  headerRef = React.createRef();
  trackRef = React.createRef();
  componentDidMount() {
    this.ro = new ResizeObserver(() => { ' . $measure . ' });
    if (this.headerRef.current) this.ro.observe(this.headerRef.current);
  }
  renderVals() {
    const s = this.state;
    return {
      headerRef: this.headerRef,
      trackRef: this.trackRef,
      headerH: (s.hh || 130) + "px",
      anchorStyle: { scrollMarginTop: ((s.hh || 130) + 16) + "px", paddingTop: 10 },
      capStyle: { minHeight: Math.max(s.hh || 130, 150) + "px" },
      plainStyle: { paddingTop: 12, color: "#111111" },
      open: s.open,
      toggle: () => this.setState({ open: !s.open })
    };
  }
}';
};
$template = '<div><header ref="{{ headerRef }}" style="position:fixed;top:0;left:0;right:0"><button onClick="{{ toggle }}">Menu</button></header>'
	. '<div id="spacer" aria-hidden="true" style="height:{{ headerH }}"></div>'
	. '<section id="anchor" style="{{ anchorStyle }}">Anchored</section>'
	. '<section id="cap" style="{{ capStyle }}">Capped</section>'
	. '<section id="plain" style="{{ plainStyle }}">Plain</section>'
	. '<div id="track" ref="{{ trackRef }}" style="display:flex">Track</div></div>';
$notes  = array();
$render = static function ( string $measure, string $markup = '' ) use ( $page, $template, &$notes ): string {
	$renderer = new Dc_Renderer( new Dc_Script( $page( $measure ), array() ) );
	$out      = $renderer->render( $markup !== '' ? $markup : $template );
	$notes    = $renderer->notes();

	return $out['html'];
};
// The opening tag of the element with this id (or of the first <header>).
$tag     = static function ( string $html, string $id ): string {
	$re = $id === 'header' ? '/<header\b[^>]*>/' : '/<[a-z]+\b[^>]*\bid="' . preg_quote( $id, '/' ) . '"[^>]*>/';

	return preg_match( $re, $html, $m ) === 1 ? $m[0] : '';
};
$attr    = static fn( string $open, string $name ): ?string => preg_match( '/\s' . preg_quote( $name, '/' ) . '="([^"]*)"/', $open, $m ) === 1 ? html_entity_decode( $m[1] ) : null;
$measure = static fn( string $script ): array => ( new Dc_Script( $page( $script ), array() ) )->mount_effects()['measure'] ?? array();

echo "What componentDidMount() measures\n";
$cases = array(
	'const el = this.headerRef.current; if (el) { const hh = el.offsetHeight; if (hh !== this.state.hh) this.setState({ hh }); }' => array( 'offsetHeight', '' ),
	'this.setState({ hh: this.headerRef.current.offsetHeight });'                                                                   => array( 'offsetHeight', '' ),
	'this.setState({ hh: this.headerRef.current?.clientHeight });'                                                                  => array( 'clientHeight', '' ),
	'const r = this.headerRef.current.getBoundingClientRect(); this.setState({ hh: r.height });'                                    => array( 'rectHeight', '' ),
	'const el = this.headerRef.current; this.setState({ hh: Math.ceil(el.getBoundingClientRect().height) });'                       => array( 'rectHeight', 'ceil' ),
	'const el = this.headerRef.current; const h = Math.round(el.offsetHeight); this.setState({ hh: h });'                           => array( 'offsetHeight', 'round' ),
);
foreach ( $cases as $script => $want ) {
	$got = $measure( $script );
	$expect(
		'`' . $script . '` is hh, the ' . $want[0] . ' of headerRef' . ( $want[1] !== '' ? ', ' . $want[1] . 'ed' : '' ),
		$got === array( 'hh' => array( 'ref' => 'headerRef', 'size' => $want[0], 'round' => $want[1] ) ),
		wp_json_encode( $got )
	);
}
foreach ( array(
	'const el = this.headerRef.current; this.setState({ hh: el.offsetHeight + 10 });',
	'this.setState({ hh: window.innerHeight });',
	'const el = document.querySelector("header"); this.setState({ hh: el.offsetHeight });',
	'this.setState({ hh: this.headerRef.current.getBoundingClientRect().top });',
) as $script ) {
	$expect( '`' . $script . '` is not a size the page can follow', $measure( $script ) === array(), wp_json_encode( $measure( $script ) ) );
}

echo "\nThe header and the box under it\n";
$html = $render( 'const el = this.headerRef.current; if (el) { const hh = el.offsetHeight; if (hh !== this.state.hh) this.setState({ hh }); }' );
$expect( 'no ref is written into the page (it was `ref="[object Object]"`)', ! str_contains( $html, ' ref=' ) && ! str_contains( $html, '[object Object]' ), substr( $html, 0, 200 ) );
$expect( 'the header says its height is hh', $attr( $tag( $html, 'header' ), 'data-dxui-measured' ) === 'hh:offsetHeight', $tag( $html, 'header' ) );
$expect( 'an element of a ref nothing is measured of says nothing', $attr( $tag( $html, 'track' ), 'data-dxui-measured' ) === null && $attr( $tag( $html, 'track' ), 'data-dxui-measure' ) === null, $tag( $html, 'track' ) );
$expect( 'the box under it is as high as hh, from a style string', $attr( $tag( $html, 'spacer' ), 'data-dxui-measure' ) === 'height:hh:1:0', $tag( $html, 'spacer' ) );
$expect( '…and drawn as the design first renders it, 130px', str_contains( $tag( $html, 'spacer' ), 'height:130px' ), $tag( $html, 'spacer' ) );
$expect( 'a scroll margin of hh + 16, from a style object; its padding, which does not follow hh, is not in it', $attr( $tag( $html, 'anchor' ), 'data-dxui-measure' ) === 'scroll-margin-top:hh:1:16', $tag( $html, 'anchor' ) );
$expect( '…drawn as it first renders, 146px, padding and all', str_contains( $tag( $html, 'anchor' ), 'scroll-margin-top:146px' ) && str_contains( $tag( $html, 'anchor' ), 'padding-top:10px' ), $tag( $html, 'anchor' ) );
$expect( 'a min-height of Math.max(hh, 150) is not a line: drawn as it first renders, 150px', $attr( $tag( $html, 'cap' ), 'data-dxui-measure' ) === null && str_contains( $tag( $html, 'cap' ), 'min-height:150px' ), $tag( $html, 'cap' ) );
$expect( '…and reported', in_array( 'style min-height follows a size the page measures (hh) in a way the page cannot follow: drawn as it first renders', $notes, true ), wp_json_encode( $notes ) );
$expect( 'a style that does not follow hh says nothing', $attr( $tag( $html, 'plain' ), 'data-dxui-measure' ) === null, $tag( $html, 'plain' ) );
$expect(
	'a page with nothing else for the runtime to do gets it for this',
	Motion_Runtime::should_attach( '<div><div aria-hidden="true" data-dxui-measure="height:hh:1:0"></div></div>', '' ) !== ''
		&& Motion_Runtime::should_attach( '<div><div aria-hidden="true"></div></div>', '' ) === ''
		&& str_contains( Motion_Runtime::javascript(), '[data-dxui-measured]' )
);

$html = $render( 'const el = this.headerRef.current; this.setState({ hh: Math.ceil(el.getBoundingClientRect().height) });' );
$expect( 'a header measured with getBoundingClientRect() and rounded up says so', $attr( $tag( $html, 'header' ), 'data-dxui-measured' ) === 'hh:rectHeight:ceil', $tag( $html, 'header' ) );

echo "\nA page that measures nothing\n";
$html = $render( 'const el = this.headerRef.current; this.setState({ hh: el.offsetHeight + 10 });' );
$expect( 'is drawn as before: no ref, and nothing follows hh', ! str_contains( $html, ' ref=' ) && ! str_contains( $html, 'data-dxui-measure' ) && str_contains( $tag( $html, 'spacer' ), 'height:130px' ), $tag( $html, 'spacer' ) );
$expect( '…and nothing is reported about it', array_filter( $notes, static fn( string $n ): bool => str_contains( $n, 'measures' ) ) === array(), wp_json_encode( $notes ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
