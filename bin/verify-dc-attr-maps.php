<?php
/**
 * The attributes of a Claude Design page that change with a state follow it on the page.
 *
 *   bash bin/wp-php.sh bin/verify-dc-attr-maps.php        (or: wp eval-file bin/verify-dc-attr-maps.php --user=1)
 *
 * A form in steps shows its progress in a role=progressbar whose aria-valuenow comes from the step, and its choices are role=radio
 * buttons whose aria-checked says which one is picked. The compiler wrote each attribute at the value it has on the first render
 * only: the bar's width and the words followed the step (data-dxui-text-*), the attribute stayed at 23, and every choice stayed
 * aria-checked="false" after it was picked. A screen reader heard the same progress on every step and no choice made.
 *
 * Now an attribute assistive technology reads, or a label (Dc_Renderer::STATE_ATTRS), that changes with a state is written with an
 * attribute map, `data-dxui-attr-<state>`, every reading keyed by the value as the machine spells it, as words are; the runtimes set
 * it (bin/verify-dc-attr-maps.cjs). A trigger's aria-expanded stays the runtime's own, and nothing that holds a URL or a script is
 * mapped: a map is not read by kses. A word value is keyed as the trigger's class spells it ("Water damage" is `Waterdamage`), the
 * words' maps too.
 *
 * Pure: nothing is written. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

require __DIR__ . '/wp-boot.php';

use DX_UI\Blocks\Interactivity;
use DX_UI\Compiler\Dc_Renderer;
use DX_UI\Compiler\Dc_Script;
use DX_UI\Design\Behaviour_Reader;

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

$component = 'class Component extends DCLogic {
	state = { step: 1, help: null, open: false };
	renderVals() {
		const s = this.state, step = s.step;
		return {
			pct: [23, 57, 90, 100][step - 1],
			stepLabel: step >= 4 ? \'Done\' : \'Step \' + step + \' of 3\',
			next: () => this.setState({ step: Math.min(4, step + 1) }),
			options: [\'Water damage\', \'Mold\'].map((o) => ({ label: o, checked: s.help === o ? \'true\' : \'false\', pick: () => this.setState({ help: o }) })),
			helpWord: s.help === null ? \'Pick one\' : \'You picked \' + s.help,
			open: s.open,
			toggle: () => this.setState({ open: !s.open }),
			menuLabel: s.open ? \'Close menu\' : \'Open menu\',
			menuLink: s.open ? \'#close\' : \'#open\',
			menuData: s.open ? \'on\' : \'off\',
			hideWhenOpen: s.open ? true : null,
		};
	}
}';
$template = '<section>'
	. '<div id="bar" role="progressbar" aria-label="Form progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ pct }}"></div>'
	. '<p id="label">{{ stepLabel }}</p>'
	. '<button id="next" type="button" onClick="{{ next }}">Continue</button>'
	. '<div role="radiogroup"><sc-for list="{{ options }}" as="o"><button type="button" role="radio" aria-checked="{{ o.checked }}" onClick="{{ o.pick }}">{{ o.label }}</button></sc-for></div>'
	. '<p id="picked">{{ helpWord }}</p>'
	. '<button id="menu" type="button" onClick="{{ toggle }}" aria-expanded="{{ open }}" aria-label="{{ menuLabel }}" title="{{ menuLabel }}">Menu</button>'
	. '<a id="link" href="{{ menuLink }}" data-state="{{ menuData }}" aria-hidden="{{ hideWhenOpen }}">Where</a>'
	. '</section>';

$logic = new Dc_Script( $component, array() );
$html  = ( new Dc_Renderer( $logic ) )->render( $template )['html'];
$tag   = static function ( string $id ) use ( &$html ): string {
	return preg_match( '/<[a-z]+\b[^>]*\bid="' . preg_quote( $id, '/' ) . '"[^>]*>/i', $html, $m ) === 1 ? $m[0] : '';
};
$attr  = static fn( string $tag, string $name ): ?string => preg_match( '/\s' . preg_quote( $name, '/' ) . '=(?:"([^"]*)"|\'([^\']*)\')/', $tag, $m ) === 1 ? html_entity_decode( ( $m[2] ?? '' ) !== '' ? $m[2] : $m[1], ENT_QUOTES ) : null;
$map   = static function ( string $tag, string $state ) use ( $attr ): ?array {
	$raw = $attr( $tag, 'data-dxui-attr-' . $state );
	$map = $raw === null ? null : json_decode( $raw, true );

	return is_array( $map ) ? $map : null;
};

echo "A progress bar that follows the step\n";
$bar = $map( $tag( 'bar' ), 'step' );
$expect( 'the bar is drawn at the first step, aria-valuenow 23', '23' === $attr( $tag( 'bar' ), 'aria-valuenow' ), $tag( 'bar' ) );
$expect( '…and has every step\'s value: 23, 57, 90, 100', array( 'aria-valuenow' => array( '2' => '57', '3' => '90', '4' => '100', '1' => '23' ) ) === $bar, wp_json_encode( $bar ) );
$expect( 'its other attributes, which no state changes, have no map', ! str_contains( (string) wp_json_encode( $bar ), 'aria-valuemin' ) && ! str_contains( (string) wp_json_encode( $bar ), 'aria-label' ), wp_json_encode( $bar ) );
$expect( 'the words of the step have their map as before', null !== $attr( $html, 'data-dxui-text-step' ), $html );

echo "\nChoices that say which one is picked\n";
preg_match_all( '/<button\b[^>]*role="radio"[^>]*>/', $html, $radios );
$water = $map( $radios[0][0] ?? '', 'help' );
$mold  = $map( $radios[0][1] ?? '', 'help' );
$expect( 'two choices, both drawn not picked', 2 === count( $radios[0] ) && 'false' === $attr( $radios[0][0], 'aria-checked' ) && 'false' === $attr( $radios[0][1], 'aria-checked' ), wp_json_encode( $radios[0] ) );
$expect( 'each is checked at its own value only, keyed as its trigger\'s class spells it ("Water damage": Waterdamage)', array( 'aria-checked' => array( 'Waterdamage' => 'true', 'Mold' => 'false', 'null' => 'false' ) ) === $water && array( 'aria-checked' => array( 'Waterdamage' => 'false', 'Mold' => 'true', 'null' => 'false' ) ) === $mold, wp_json_encode( array( $water, $mold ) ) );
$expect( '…the spelling the trigger carries', str_contains( (string) ( $radios[0][0] ?? '' ), 'dxui-toggle-help--Waterdamage' ), (string) ( $radios[0][0] ?? '' ) );
$words = json_decode( (string) $attr( $html, 'data-dxui-text-help' ), true );
$expect( 'and a word map keyed by such a value is spelled the same way (it held "Water damage", which the machine never holds)', is_array( $words ) && 'You picked Water damage' === ( $words['Waterdamage'] ?? '' ) && 'Pick one' === ( $words['null'] ?? '' ), wp_json_encode( $words ) );

echo "\nA menu button\n";
$menu = $map( $tag( 'menu' ), 'open' );
$expect( 'its label and title follow the state: "Open menu", then "Close menu"', 'Open menu' === $attr( $tag( 'menu' ), 'aria-label' ) && is_array( $menu ) && array( 'true' => 'Close menu', 'false' => 'Open menu' ) === ( $menu['aria-label'] ?? null ) && array( 'true' => 'Close menu', 'false' => 'Open menu' ) === ( $menu['title'] ?? null ), wp_json_encode( $menu ) );
$expect( 'its aria-expanded is the runtime\'s, from its own trigger: not in the map', str_contains( $tag( 'menu' ), 'dxui-toggle-open' ) && ! isset( $menu['aria-expanded'] ), $tag( 'menu' ) );

echo "\nWhat is not mapped\n";
$link = $map( $tag( 'link' ), 'open' );
$expect( 'an attribute that holds a URL is drawn as it is and not mapped (kses does not read a map)', '#open' === $attr( $tag( 'link' ), 'href' ) && ! isset( $link['href'] ), $tag( 'link' ) );
$expect( 'nor a data attribute (scripts read those)', ! isset( $link['data-state'] ), $tag( 'link' ) );
$expect( 'an attribute the design leaves out at a value is null there, and one it sets bare is ""', is_array( $link ) && array( 'true' => '', 'false' => null ) === ( $link['aria-hidden'] ?? null ) && null === $attr( $tag( 'link' ), 'aria-hidden' ), wp_json_encode( $link ) );
$allowed = defined( Dc_Renderer::class . '::STATE_ATTRS' ) ? (string) constant( Dc_Renderer::class . '::STATE_ATTRS' ) : '';
$expect( 'the list of attributes a state may set', '' !== $allowed && 1 === preg_match( $allowed, 'aria-valuenow' ) && 1 === preg_match( $allowed, 'title' ) && 0 === preg_match( $allowed, 'href' ) && 0 === preg_match( $allowed, 'onclick' ) && 0 === preg_match( $allowed, 'style' ) && 0 === preg_match( $allowed, 'src' ) );

echo "\nThe rest of the plugin knows a map\n";
$expect( 'markup with only an attribute map has states (the Interactivity API store is asked for)', Interactivity::has_states( '<div role="progressbar" data-dxui-attr-step="{}"></div>' ) && ! Interactivity::has_states( '<div role="progressbar" aria-valuenow="23"></div>' ) );
$read  = Behaviour_Reader::from_markup( $html );
$steps = null;
foreach ( $read['states'] as $s ) {
	if ( is_array( $s ) && 'step' === ( $s['name'] ?? '' ) ) {
		$steps = $s;
	}
}
$expect( 'the design document counts what the step changes, its attributes too', is_array( $steps ) && 1 === ( $steps['projections']['attrs'] ?? null ) && str_contains( (string) ( $steps['note'] ?? '' ), '1 attrs' ), wp_json_encode( $steps ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
