<?php
/**
 * A part placed with `<dc-import>` gets what the import gives it: its attributes as props, and its `style`'s place and size.
 *
 *   wp eval-file bin/verify-dc-import-props.php
 *
 * A Claude Design page can place one part several times, each with values of its own: a divider with `top` and `bottom`
 * colours and `flip`, `style="position:absolute;bottom:-1px"` to sit on the edge of a band. Dc_Renderer::render_import() read
 * the part's name and nothing else, and drew it with its `data-props` defaults, in the flow of the page: three identical
 * dividers of the default colours, each a band of its own. The runtime (support.js, walkComponent()) gives a part the
 * import's attributes as props, and nothing else, and keeps of its `style` the position and the size, on the element it
 * draws the part in. That is what is checked here, against what the runtime does with the same markup:
 *
 *   - a literal attribute is a string, `{{ }}` is worked out against the page (and a loop's item), a bare one is "";
 *   - the browser has lowercased the names by then (`inkColor` is `inkcolor`), kebab case is camelCase (`ink-color`), and the
 *     props of a `dc-props` object are spread among the others;
 *   - a prop the import does not give is not there: `data-props`' defaults are the page's, not a part's;
 *   - a `style` object (`style="{{ svgStyle }}"`) is the declarations React writes for it;
 *   - what differs on a phone is drawn twice, one copy on each side of the breakpoint; what changes with another state is
 *     drawn as it first shows, and reported;
 *   - in a branch a state shows (`<sc-if value="{{ open }}">`), the part is drawn, and the classes that show and hide the
 *     branch stand on the element it is drawn in: the import was written as a `<dc-import>` element and its part never
 *     drawn, or, under a nested `<sc-if>` or an `<sc-for>`, drawn and never hidden.
 *
 * Builds its archive in a temporary folder and removes it; writes nothing to the site. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Dc_Renderer;
use DX_UI\Compiler\Dc_Script;
use DX_UI\Compiler\Source_Compiler;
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

// A divider drawn from its props, as the designs write one: the colours fall back when a prop is not given, and flip mirrors it.
$divider = array(
	'template' => '<div aria-hidden="true" style="display:block;width:100%;height:60px;line-height:0"><svg viewBox="0 0 100 10" preserveAspectRatio="none" style="{{ svgStyle }}">'
		. '<rect x="0" y="0" width="60" height="10" fill="{{ top }}"></rect><rect x="60" y="0" width="40" height="10" fill="{{ bottom }}"></rect></svg></div>',
	'script'   => 'class Component extends DCLogic {
  renderVals() {
    const p = this.props || {};
    return {
      svgStyle: { display: "block", width: "100%", height: "100%", transform: p.flip ? "scaleX(-1)" : "none" },
      top: p.top || "transparent",
      bottom: p.bottom || "transparent"
    };
  }
}',
	'props'    => array(
		'top'    => array( 'editor' => 'color', 'default' => '#06006B' ),
		'bottom' => array( 'editor' => 'color', 'default' => '#ffffff' ),
		'flip'   => array( 'editor' => 'boolean', 'default' => false ),
	),
);
$badge   = array(
	'template' => '<span class="badge" data-tone="{{ dataTone }}" style="{{ badgeStyle }}" style-hover="opacity:.8">{{ label }}</span>',
	'script'   => 'class Component extends DCLogic {
  renderVals() {
    const p = this.props || {};
    return { badgeStyle: { display: "inline-block", color: p.inkColor || "#000000", padding: 4, fontWeight: 700 } };
  }
}',
	'props'    => array( 'label' => array( 'editor' => 'text', 'default' => 'DEFAULT' ) ),
);
$parts   = array(
	'Divider' => $divider,
	'Badge'   => $badge,
);
$page    = 'class Component extends DCLogic {
  state = { mobile: false, open: false };
  componentDidMount() {
    this.mq = window.matchMedia(\'(max-width: 760px)\');
    this.onMq = () => this.setState({ mobile: this.mq.matches });
    this.onMq(); this.mq.addEventListener(\'change\', this.onMq);
  }
  renderVals() {
    const s = this.state;
    return {
      isMobile: s.mobile,
      open: s.open,
      items: [ { name: "Alpha", tone: "warm" }, { name: "Beta", tone: "cool" } ],
      sizeLabel: s.mobile ? "Phone" : "Wide",
      openLabel: s.open ? "Open" : "Shut",
      extra: { label: "Spread" },
      toggle: () => this.setState({ open: !s.open })
    };
  }
}';
$notes   = array();
$render  = static function ( string $template ) use ( $page, $parts, &$notes ): array {
	$renderer = ( new Dc_Renderer( new Dc_Script( $page, array() ) ) )->with_components( $parts );
	$out      = $renderer->render( $template );
	$notes    = $renderer->notes();

	return $out;
};
// The sections of a page, by id, as the markup they were drawn to.
$sections = static function ( string $html ): array {
	$out = array();
	if ( preg_match_all( '/<section id="([a-z0-9]+)"[^>]*>(.*?)<\/section>/s', $html, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $s ) {
			$out[ $s[1] ] = $s[2];
		}
	}

	return $out;
};
$fills    = static fn( string $html ): array => preg_match_all( '/<rect [^>]*fill="([^"]*)"/', $html, $m ) ? $m[1] : array();
$texts    = static fn( string $html ): array => preg_match_all( '/<span class="badge[^"]*"[^>]*>(?:<span[^>]*>)?([^<]*)/', $html, $m ) ? $m[1] : array();

echo "A divider placed three times\n";
$out = $render(
	'<div style="width:100%">'
	. '<section id="hero" style="position:relative;background:#06006B;height:300px"><dc-import name="Divider" top="transparent" bottom="#ffffff" style="position:absolute;left:0;right:0;bottom:-1px;color:red;padding:9px" hint-size="100%,72px"></dc-import></section>'
	. '<section id="mid" style="background:#ffffff"><dc-import name="Divider" top="#ffffff" bottom="#F4F4F8" flip="{{ true }}"/></section>'
	. '<section id="bare"><dc-import name="Divider" top="#00ff00" flip></dc-import></section>'
	. '</div>'
);
$s   = $sections( $out['html'] );
$expect( 'each is drawn with the colours its import gave it', $fills( $s['hero'] ?? '' ) === array( 'transparent', '#ffffff' ) && $fills( $s['mid'] ?? '' ) === array( '#ffffff', '#F4F4F8' ), wp_json_encode( array( $fills( $s['hero'] ?? '' ), $fills( $s['mid'] ?? '' ) ) ) );
$expect( 'a colour the import does not give is the part\'s own fallback, not the data-props default', $fills( $s['bare'] ?? '' ) === array( '#00ff00', 'transparent' ), wp_json_encode( $fills( $s['bare'] ?? '' ) ) );
$expect( '`flip="{{ true }}"` mirrors it, through the style object its part writes', str_contains( $s['mid'] ?? '', 'style="display:block;width:100%;height:100%;transform:scaleX(-1)"' ), substr( $s['mid'] ?? '', 0, 300 ) );
$expect( 'a bare `flip` is "", which is false: not mirrored', str_contains( $s['bare'] ?? '', 'transform:none' ) && ! str_contains( $s['bare'] ?? '', 'scaleX(-1)' ) );
$expect( 'the import\'s position stands on an element around the part, as the runtime draws it', str_starts_with( $s['hero'] ?? '', '<div style="position:absolute;left:0;right:0;bottom:-1px"><div aria-hidden="true"' ), substr( $s['hero'] ?? '', 0, 160 ) );
$expect( '…and only the position and the size: the import\'s colour and padding are not the part\'s', ! str_contains( $s['hero'] ?? '', 'color:red' ) && ! str_contains( $s['hero'] ?? '', 'padding:9px' ) );
$expect( 'an import with no style is drawn as before, its part\'s root in place', str_starts_with( $s['mid'] ?? '', '<div aria-hidden="true"' ) && str_starts_with( $s['bare'] ?? '', '<div aria-hidden="true"' ), substr( $s['mid'] ?? '', 0, 80 ) );
$expect( 'a self-closing import does not swallow what follows it', str_contains( $out['html'], '<section id="bare">' ) && count( $s ) === 3, wp_json_encode( array_keys( $s ) ) );

echo "\nNames and values\n";
$out = $render(
	'<div>'
	. '<section id="list"><sc-for list="{{ items }}" as="item"><dc-import name="Badge" label="{{ item.name }}" inkColor="#cc0000" data-tone="{{ item.tone }}"></dc-import></sc-for></section>'
	. '<section id="none"><dc-import name="Badge"></dc-import></section>'
	. '<section id="spread"><dc-import name="Badge" dcProps="{{ extra }}" label="Before"></dc-import></section>'
	. '<section id="spread2"><dc-import name="Badge" label="Before" dc-props="{{ extra }}" ink-color="#0000cc"></dc-import></section>'
	. '<section id="gt"><dc-import name="Badge" label="a>b"/><b>after</b></section>'
	. '</div>'
);
$s   = $sections( $out['html'] );
$expect( 'in a loop, each copy gets its own item', $texts( $s['list'] ?? '' ) === array( 'Alpha', 'Beta' ), wp_json_encode( $texts( $s['list'] ?? '' ) ) );
$expect( 'a kebab-case name is a camelCase prop: data-tone is dataTone', substr_count( $s['list'] ?? '', 'data-tone="warm"' ) === 1 && substr_count( $s['list'] ?? '', 'data-tone="cool"' ) === 1 );
$expect( 'a camelCase name reaches the part lowercased, as the browser leaves it: inkColor is not the part\'s inkColor', ! str_contains( $s['list'] ?? '', '#cc0000' ) && str_contains( $s['list'] ?? '', 'color:#000000' ) );
$expect( 'ink-color is inkColor', str_contains( $s['spread2'] ?? '', 'color:#0000cc' ), substr( $s['spread2'] ?? '', 0, 200 ) );
$expect( 'a prop the import does not give is empty: data-props\' default is not the part\'s', $texts( $s['none'] ?? '' ) === array( '' ) && ! str_contains( $out['html'], 'DEFAULT' ), wp_json_encode( $texts( $s['none'] ?? '' ) ) );
$expect( 'the props of dc-props are spread among the others, in order: a later one wins', $texts( $s['spread2'] ?? '' ) === array( 'Spread' ), wp_json_encode( $texts( $s['spread2'] ?? '' ) ) );
$expect( '…and dcProps, lowercased, is a prop like any other: not spread', $texts( $s['spread'] ?? '' ) === array( 'Before' ), wp_json_encode( $texts( $s['spread'] ?? '' ) ) );
$expect( 'a style object keeps React\'s units: padding 4 is 4px, fontWeight 700 has none', str_contains( $s['none'] ?? '', 'padding:4px;font-weight:700' ), substr( $s['none'] ?? '', 0, 200 ) );
$expect( 'a > in a quoted value does not end a self-closing import', $texts( $s['gt'] ?? '' ) === array( 'a&gt;b' ) && str_contains( $s['gt'] ?? '', '<b>after</b>' ), substr( $s['gt'] ?? '', 0, 200 ) );
preg_match_all( '/\b(dxui-sh-\d+)\b/', $out['html'], $ids );
preg_match_all( '/\.(dxui-sh-\d+):hover/', $out['css'], $rules );
$expect( 'the copies\' classes are numbered as one: each copy its own class, each class one rule', count( $ids[1] ) === 6 && count( array_unique( $ids[1] ) ) === 6 && count( $rules[1] ) === 6 && array_diff( $ids[1], $rules[1] ) === array(), wp_json_encode( array( $ids[1], $rules[1] ) ) );

echo "\nA prop that changes with state\n";
$out = $render( '<div><section id="resp"><dc-import name="Badge" label="{{ sizeLabel }}"></dc-import></section><button onClick="{{ toggle }}">t</button></div>' );
$s   = $sections( $out['html'] );
$expect( 'one that differs on a phone is drawn twice, each copy on its side of the breakpoint', str_contains( $s['resp'] ?? '', '<div class="dxui-dc-desktop"><span class="badge ' ) && str_contains( $s['resp'] ?? '', '<div class="dxui-dc-mobile"><span class="badge ' ) && $texts( $s['resp'] ?? '' ) === array( 'Wide', 'Phone' ), substr( $s['resp'] ?? '', 0, 300 ) );
$expect( '…with the page\'s breakpoint hiding the other', str_contains( $out['css'], '@media (max-width: 760px) { .dxui-dc-desktop { display: none !important; } }' ) && str_contains( $out['css'], '@media (min-width: 761px) { .dxui-dc-mobile { display: none !important; } }' ) );
$expect( '…and nothing reported', $notes === array(), wp_json_encode( $notes ) );
$out = $render( '<div><section id="open"><dc-import name="Badge" label="{{ openLabel }}"></dc-import></section><button onClick="{{ toggle }}">t</button></div>' );
$s   = $sections( $out['html'] );
$expect( 'one that changes with another state is drawn as it first shows', $texts( $s['open'] ?? '' ) === array( 'Shut' ) && ! str_contains( $s['open'] ?? '', 'dxui-dc-' ), substr( $s['open'] ?? '', 0, 200 ) );
$expect( '…and reported', in_array( '<dc-import name="Badge"> props that change with state are drawn as they first show', $notes, true ), wp_json_encode( $notes ) );
$out = $render( '<div><dc-import name="Missing"></dc-import><p>x</p></div>' );
$expect( 'an import of a part the export does not hold is still not drawn, and reported', ! str_contains( $out['html'], 'dc-import' ) && in_array( 'unsupported <dc-import>', $notes, true ), wp_json_encode( $notes ) );

echo "\nIn a branch a state shows\n";
$out = $render(
	'<div>'
	. '<section id="direct"><sc-if value="{{ open }}"><dc-import name="Badge" label="Direct"></dc-import><p>after</p></sc-if></section>'
	. '<section id="nested"><sc-if value="{{ open }}"><sc-if value="{{ true }}"><dc-import name="Badge" label="Nested"></dc-import></sc-if></sc-if></section>'
	. '<section id="loop"><sc-if value="{{ open }}"><sc-for list="{{ items }}" as="item"><dc-import name="Badge" label="{{ item.name }}"></dc-import></sc-for></sc-if></section>'
	. '<section id="shut"><sc-if value="{{ !open }}"><dc-import name="Badge" label="Shut"></dc-import></sc-if></section>'
	. '<section id="phone"><sc-if value="{{ isMobile }}"><dc-import name="Badge" label="{{ sizeLabel }}"></dc-import></sc-if></section>'
	. '<section id="placed" style="position:relative"><sc-if value="{{ open }}"><dc-import name="Badge" label="Placed" style="position:absolute;top:0"></dc-import></sc-if></section>'
	. '<button onClick="{{ toggle }}">t</button></div>'
);
$s   = $sections( $out['html'] );
$expect( 'no import is left in the page as a <dc-import> element', ! str_contains( $out['html'], '<dc-import' ), substr( $out['html'], 0, 200 ) );
$expect( 'a part in a branch shown when a state is on is drawn, hidden until then, on the element it is drawn in', str_starts_with( $s['direct'] ?? '', '<div class="dxui-on-open hidden"><span class="badge ' ) && $texts( $s['direct'] ?? '' ) === array( 'Direct' ), substr( $s['direct'] ?? '', 0, 160 ) );
$expect( '…and what follows it in the branch still carries the branch\'s classes', str_contains( $s['direct'] ?? '', '<p class="dxui-on-open hidden">after</p>' ) );
$expect( 'under a nested <sc-if> too: hidden until the state is on, where it was always shown', str_starts_with( $s['nested'] ?? '', '<div class="dxui-on-open hidden"><span class="badge ' ), substr( $s['nested'] ?? '', 0, 160 ) );
$expect( 'and each copy of a loop in the branch', substr_count( $s['loop'] ?? '', '<div class="dxui-on-open hidden"><span class="badge ' ) === 2 && $texts( $s['loop'] ?? '' ) === array( 'Alpha', 'Beta' ), substr( $s['loop'] ?? '', 0, 200 ) );
$expect( 'a part shown until the state is on is shown, and hidden while it is', str_starts_with( $s['shut'] ?? '', '<div class="dxui-off-open"><span class="badge ' ), substr( $s['shut'] ?? '', 0, 160 ) );
$expect( 'a part in a phone\'s branch shows on phones only, drawn with the phone\'s props, once', str_starts_with( $s['phone'] ?? '', '<div class="dxui-dc-mobile"><span class="badge ' ) && $texts( $s['phone'] ?? '' ) === array( 'Phone' ), substr( $s['phone'] ?? '', 0, 160 ) );
$expect( 'a part placed with a style in a branch: one element, with the branch\'s classes and the place', str_starts_with( $s['placed'] ?? '', '<div class="dxui-on-open hidden" style="position:absolute;top:0"><span class="badge ' ), substr( $s['placed'] ?? '', 0, 160 ) );

echo "\nThrough the converter\n";
$dir = trailingslashit( get_temp_dir() ) . 'dx-ui-verify-dc-import-props-' . wp_generate_password( 8, false, false );
wp_mkdir_p( $dir );
$zip_path = $dir . '/acme.zip';
register_shutdown_function(
	static function () use ( $dir, $zip_path ): void {
		if ( is_file( $zip_path ) ) {
			wp_delete_file( $zip_path );
		}
		if ( is_dir( $dir ) ) {
			rmdir( $dir );
		}
	}
);
$dc  = static fn( string $body, string $script = '', array $props = array() ): string => '<!DOCTYPE html><html><head><meta charset="utf-8"><script src="./support.js"></script></head><body><x-dc><helmet><title>Acme</title></helmet>' . $body . '</x-dc>'
	. ( $script !== '' ? '<script type="text/x-dc" data-dc-script' . ( $props !== array() ? ' data-props="' . esc_attr( (string) wp_json_encode( $props ) ) . '"' : '' ) . '>' . $script . '</script>' : '' ) . '</body></html>';
$zip = new ZipArchive();
$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( 'Acme Home.dc.html', $dc( '<div style="width:100%"><section style="position:relative;background:#06006B;height:300px"><h1>Acme</h1><dc-import name="Divider" top="transparent" bottom="#ffffff" style="position:absolute;left:0;right:0;bottom:-1px"></dc-import></section><section style="padding:40px"><p>Since 1990.</p><dc-import name="Divider" top="#ffffff" bottom="#F4F4F8" flip="{{ true }}"></dc-import></section></div>' ) );
$zip->addFromString( 'Divider.dc.html', $dc( $divider['template'], $divider['script'], $divider['props'] ) );
$zip->addFromString( 'support.js', '/* runtime */' );
$zip->close();
$doc    = Zip_Router::import( array( 'tmp_name' => $zip_path, 'name' => 'acme.zip' ) );
$result = is_wp_error( $doc ) ? array() : ( new Source_Compiler() )->compile( $doc );
$markup = (string) ( $result['gutenberg_markup'] ?? '' );
$expect( 'the export is read and converted', $markup !== '', is_wp_error( $doc ) ? $doc->get_error_message() : '' );
$expect( 'the page keeps each divider\'s colours', str_contains( $markup, 'fill="transparent"' ) && str_contains( $markup, 'fill="#F4F4F8"' ) && ! str_contains( $markup, 'fill="#06006B"' ) );
$expect( '…its place on the edge of the band', str_contains( $markup, 'position:absolute;left:0;right:0;bottom:-1px' ) );
$expect( '…and the mirrored one mirrored', str_contains( $markup, 'transform:scaleX(-1)' ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
