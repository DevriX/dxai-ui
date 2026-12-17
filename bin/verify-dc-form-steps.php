<?php
/**
 * A Claude Design form in steps moves on when it is submitted, through every step, and back.
 *
 *   bash bin/wp-php.sh bin/verify-dc-form-steps.php        (or: wp eval-file bin/verify-dc-form-steps.php --user=1)
 *
 * A lead form in three steps and a "received" one: `step` in the component's state, a pane per step (`<sc-if value="{{ isStep2 }}">`),
 * Back an onClick, Continue the form's submit button — `<form onSubmit="{{ onSubmit }}">` with `(e) => { e.preventDefault();
 * this.setState({ step: Math.min(4, step + 1) }) }`, `step` a copy the render made (`const s = this.state, step = s.step`).
 *
 * The page stopped at the first step. The compiler read `Math.min(4, step + 1)` as the number it gives at step 1 — the copy read as a
 * constant — so steps 3 and 4 were never drawn, and onSubmit was not wired at all: Continue sent the form and the page reloaded. Now a
 * copy of the state reads the state (Dc_Js), a form whose handler stops the submit is marked to move the state when submitted
 * (Dc_Renderer::wire_submit(), the runtime's submit listener, bin/verify-dc-form-steps.cjs), a block shown on all steps but the last is
 * off on the last one rather than on the first one only, and words that change with the step hold every step's reading.
 *
 * Pure: nothing is written. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

require __DIR__ . '/wp-boot.php';

use DX_UI\Compiler\Dc_Js_Fn;
use DX_UI\Compiler\Dc_Renderer;
use DX_UI\Compiler\Dc_Script;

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

// The component, with the line that makes `step` and the submit handler as given.
$component = static fn( string $copy, string $submit, string $more = '' ): string => 'class Component extends DCLogic {
	state = { step: 1 };
	renderVals() {
		' . $copy . '
		return {
			stepLabel: step >= 4 ? \'Done\' : \'Step \' + step + \' of 3\',
			isStep1: step === 1, isStep2: step === 2, isStep3: step === 3, isDone: step >= 4,
			canGoBack: step > 1 && step < 4, showNext: step < 4,
			nextLabel: step === 3 ? \'Send my request\' : \'Continue\',
			prevStep: () => this.setState({ step: Math.max(1, step - 1) }),
			onSubmit: ' . $submit . ',
			' . $more . '
		};
	}
}';
$stops    = '(e) => { e.preventDefault(); this.setState({ step: Math.min(4, step + 1) }); }';
$template = '<section><form id="steps" onSubmit="{{ onSubmit }}">'
	. '<p id="label">{{ stepLabel }}</p>'
	. '<sc-if value="{{ isStep1 }}"><div id="pane1">What do you need help with?</div></sc-if>'
	. '<sc-if value="{{ isStep2 }}"><div id="pane2">Where should we call you?</div></sc-if>'
	. '<sc-if value="{{ isStep3 }}"><div id="pane3">Anything else?</div></sc-if>'
	. '<sc-if value="{{ isDone }}"><div id="done" role="status">Request received</div></sc-if>'
	. '<div><sc-if value="{{ canGoBack }}"><button id="back" type="button" onClick="{{ prevStep }}">Back</button></sc-if>'
	. '<sc-if value="{{ showNext }}"><button id="next" type="submit">{{ nextLabel }}</button></sc-if></div>'
	. '</form></section>';

/** What a handler of the component's first render does to the state, as the compiler reads it. */
$patches = static function ( Dc_Script $logic, string $name ): array {
	$fn = $logic->render_vals( $logic->initial_state() )[ $name ] ?? null;

	return $fn instanceof Dc_Js_Fn ? $logic->patches( $fn ) : array( 'not a function' => array() );
};
$moves = static fn( array $p, int $step, int $bound ): bool => array( array( 'step' => $step, 'bound' => $bound, 'clamp' => $step > 0 ? 'max' : 'min' ) ) === ( $p['step'] ?? null );

echo "A copy of the state in the render reads the state\n";
$copy = new Dc_Script( $component( 'const s = this.state, step = s.step;', $stops ), array() );
$expect( '`const step = s.step`: the submit is a step forward to 4, not the number it gives at step 1', $moves( $patches( $copy, 'onSubmit' ), 1, 4 ), wp_json_encode( $patches( $copy, 'onSubmit' ) ) );
$expect( '…and Back a step back to 1', $moves( $patches( $copy, 'prevStep' ), -1, 1 ), wp_json_encode( $patches( $copy, 'prevStep' ) ) );
$whole = new Dc_Script( $component( 'const { step } = this.state;', $stops ), array() );
$expect( '`const { step } = this.state` too', $moves( $patches( $whole, 'onSubmit' ), 1, 4 ), wp_json_encode( $patches( $whole, 'onSubmit' ) ) );
$twice = new Dc_Script( $component( 'const s = this.state, at = s.step, step = at;', $stops ), array() );
$expect( 'a copy of a copy too', $moves( $patches( $twice, 'onSubmit' ), 1, 4 ), wp_json_encode( $patches( $twice, 'onSubmit' ) ) );
$direct = new Dc_Script( $component( 'const s = this.state, step = s.step;', '(e) => { e.preventDefault(); this.setState({ step: Math.min(4, s.step + 1) }); }' ), array() );
$expect( 'as `s.step` itself always was', $moves( $patches( $direct, 'onSubmit' ), 1, 4 ), wp_json_encode( $patches( $direct, 'onSubmit' ) ) );
$other = new Dc_Script(
	$component(
		'const s = this.state, step = s.step; let n = s.step; n = 2;',
		$stops,
		'jump: (step) => this.setState({ step: step + 1 }), go: () => this.setState({ step: n + 1 }), same: () => this.setState({ step: step }),'
	),
	array()
);
$expect( 'a parameter of the same name is the handler\'s own, no copy', ! isset( $patches( $other, 'jump' )['step'][0]['step'] ), wp_json_encode( $patches( $other, 'jump' ) ) );
$expect( 'a copy given another value is no copy any more', ! isset( $patches( $other, 'go' )['step'][0]['step'] ), wp_json_encode( $patches( $other, 'go' ) ) );
$expect( 'a copy set back as it is keeps the state', array( array( 'keep' => true ) ) === ( $patches( $other, 'same' )['step'] ?? null ), wp_json_encode( $patches( $other, 'same' ) ) );

echo "\nThe form as the compiler writes it\n";
$html = ( new Dc_Renderer( $copy ) )->render( $template )['html'];
$tag  = static function ( string $id ) use ( &$html ): string {
	return preg_match( '/<[a-z]+\b[^>]*\bid="' . preg_quote( $id, '/' ) . '"[^>]*>/i', $html, $m ) === 1 ? $m[0] : '';
};
$cls  = static fn( string $id ): array => preg_match( '/\bclass="([^"]*)"/', $tag( $id ), $m ) === 1 ? ( preg_split( '/\s+/', $m[1] ) ?: array() ) : array();
$attr = static fn( string $id, string $name ): ?string => preg_match( '/\s' . preg_quote( $name, '/' ) . '="([^"]*)"/', $tag( $id ), $m ) === 1 ? html_entity_decode( $m[1], ENT_QUOTES ) : null;
$expect( 'the form moves the step when submitted: its trigger\'s classes and a clamped step of 1, under names of its own', 'dxui-toggle-step' === $attr( 'steps', 'data-dxui-submit' ) && '1' === $attr( 'steps', 'data-dxui-submit-step' ) && null !== $attr( 'steps', 'data-dxui-submit-clamp' ), $tag( 'steps' ) );
$expect( '…and is no click trigger itself (a click anywhere in it would move the step)', ! str_contains( implode( ' ', $cls( 'steps' ) ), 'dxui-toggle-' ) && null === $attr( 'steps', 'data-dxui-step' ), $tag( 'steps' ) );
$expect( 'every step is drawn: the first shown, the second, the third and the received one hidden until their step', in_array( 'dxui-on-step--1', $cls( 'pane1' ), true ) && ! in_array( 'hidden', $cls( 'pane1' ), true ) && array( 'dxui-on-step--2', 'hidden' ) === $cls( 'pane2' ) && array( 'dxui-on-step--3', 'hidden' ) === $cls( 'pane3' ) && array( 'dxui-on-step--4', 'hidden' ) === $cls( 'done' ), wp_json_encode( array( $cls( 'pane1' ), $cls( 'pane2' ), $cls( 'pane3' ), $cls( 'done' ) ) ) );
$expect( 'Continue is there on every step but the last (off on step 4), not on the first one only', in_array( 'dxui-off-step--4', $cls( 'next' ), true ) && ! in_array( 'dxui-on-step--1', $cls( 'next' ), true ) && ! in_array( 'hidden', $cls( 'next' ), true ), $tag( 'next' ) );
$words = preg_match( '/<button[^>]*id="next"[^>]*>\s*<span[^>]*data-dxui-text-step="([^"]*)"/', $html, $w ) === 1 ? json_decode( html_entity_decode( $w[1], ENT_QUOTES ), true ) : null;
$expect( '…and its words hold every step\'s: step 2 says Continue again after step 3\'s "Send my request"', is_array( $words ) && 'Continue' === ( $words['1'] ?? '' ) && 'Continue' === ( $words['2'] ?? '' ) && 'Send my request' === ( $words['3'] ?? '' ), wp_json_encode( $words ) );
$label = preg_match( '/data-dxui-text-step="([^"]*)"[^>]*>Step 1 of 3/', $html, $l ) === 1 ? json_decode( html_entity_decode( $l[1], ENT_QUOTES ), true ) : null;
$keys  = is_array( $label ) ? array_map( 'strval', array_keys( $label ) ) : array();
sort( $keys );
$expect( 'the step\'s label has a reading for each step', array( '1', '2', '3', '4' ) === $keys && 'Step 2 of 3' === ( $label['2'] ?? '' ) && 'Done' === ( $label['4'] ?? '' ), wp_json_encode( $label ) );
$expect( 'Back is shown on steps 2 and 3, steps back and clamps, and still tells where the step starts (the form did not take that)', in_array( 'dxui-on-step--2', $cls( 'back' ), true ) && in_array( 'dxui-on-step--3', $cls( 'back' ), true ) && in_array( 'dxui-toggle-step', $cls( 'back' ), true ) && '-1' === $attr( 'back', 'data-dxui-step' ) && '1' === $attr( 'back', 'data-dxui-init' ), $tag( 'back' ) );

echo "\nA form that sends itself\n";
$sends = ( new Dc_Renderer( new Dc_Script( $component( 'const s = this.state, step = s.step;', '() => this.setState({ step: Math.min(4, step + 1) })' ), array() ) ) )->render( $template )['html'];
$expect( 'a submit handler that lets the browser send the form leaves it to the browser: the form is not marked', preg_match( '/<form\b[^>]*>/', $sends, $f ) === 1 && ! str_contains( $f[0], 'data-dxui-submit' ), $f[0] ?? '' );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
