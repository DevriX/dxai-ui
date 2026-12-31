<?php
/**
 * A pseudo-element stays outside `:where()`, and `@apply` closes a block without its ";".
 *
 *   wp eval-file bin/verify-css-where.php
 *
 * `:where()` takes no pseudo-element: a browser reads `:where(.btn::before)` as an empty `:where()`, which matches nothing.
 * A Tailwind v4 layer flattened into the design's CSS (Design_Css) wrote its `.btn::before` that way, so the component's arrow or
 * overlay was not drawn; preflight (Tailwind\Preflight) wrote `*, ::before, ::after { box-sizing: border-box; border: 0 solid }`
 * that way too, so the reset never reached a pseudo-element — `before:border` drew no border — and `::placeholder` kept the
 * browser's colour. Css_Scoper::where() puts the pseudo-element after the `:where()`. And Tailwind_Purger matched `@apply` only up
 * to a ";", so `.btn { @apply px-4 py-2 font-bold }`, valid Tailwind, was left in the sheet for a browser to drop.
 *
 * Builds its CSS in memory; writes nothing to the site. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Css_Scoper;
use DX_UI\Compiler\Design_Css;
use DX_UI\Compiler\Tailwind\Preflight;
use DX_UI\Compiler\Tailwind_Purger;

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

/** A pseudo-element inside a `:where(…)` anywhere in $css: what a browser reads as an empty `:where()`. */
$inside = static fn( string $css ): bool => 1 === preg_match( '/:where\((?:[^()]|\([^()]*\))*?(?<!\\\\):(?::|before\b|after\b|first-line\b|first-letter\b)/i', $css );

echo "A selector, weakened\n";
$cases = array(
	'.btn::before'                       => ':where(.btn)::before',
	'.tag:after'                         => ':where(.tag):after',
	'.card:hover::after'                 => ':where(.card:hover)::after',
	'::selection'                        => ':where(*)::selection',
	'.a ::before'                        => ':where(.a *)::before',
	'.list > ::marker'                   => ':where(.list > *)::marker',
	'.a:is(.b, .c)::before'              => ':where(.a:is(.b, .c))::before',
	'input::placeholder'                 => ':where(input)::placeholder',
	'.x::-webkit-scrollbar-thumb:hover'  => ':where(.x)::-webkit-scrollbar-thumb:hover',
	'.after\\:block::after'              => ':where(.after\\:block)::after',
	'.before\\:x'                        => ':where(.before\\:x)',
	'[data-sep="::"]::before'            => ':where([data-sep="::"])::before',
	'.btn'                               => ':where(.btn)',
	'.a:not(.b) > .c'                    => ':where(.a:not(.b) > .c)',
);
foreach ( $cases as $in => $want ) {
	$got = Css_Scoper::where( $in );
	$expect( "$in → $want", $got === $want, $got );
}

echo "\nA Tailwind v4 layer flattened into the design's CSS\n";
$prepared = Design_Css::prepare( "@import \"tailwindcss\";\n@layer components {\n  .btn::before { content: \"→\"; }\n  .tag:after { content: \"*\" }\n  .btn, .card::after { color: red }\n  .plain { color: blue }\n}\n" );
$expect( 'no pseudo-element is left inside a :where()', ! $inside( $prepared ), $prepared );
$expect( '.btn::before is :where(.btn)::before', str_contains( $prepared, ':where(.btn)::before{' ), $prepared );
$expect( 'in a list each selector is weakened on its own, one without a pseudo-element as before', str_contains( $prepared, ':where(.btn),:where(.card)::after{' ) && str_contains( $prepared, ':where(.plain){' ), $prepared );

echo "\nPreflight\n";
$preflight = Preflight::css( '.dx-ui.dx-ui--1', '' );
$expect( 'no pseudo-element is left inside a :where()', ! $inside( $preflight ), (string) preg_replace( '/\{[^}]*\}/', '{…}', $preflight ) );
$expect( 'the reset reaches ::before and ::after, as Tailwind\'s own does', str_contains( $preflight, '.dx-ui.dx-ui--1 :where(*)::before, .dx-ui.dx-ui--1 :where(*)::after' ) );
$expect( '…and ::placeholder', 1 === preg_match( '/\.dx-ui\.dx-ui--1 :where\(\*\)::placeholder \{[^}]*color/', $preflight ) );
$expect( 'elements keep theirs: :where(*), :where(button)', str_contains( $preflight, '.dx-ui.dx-ui--1 :where(*),' ) && str_contains( $preflight, '.dx-ui.dx-ui--1 :where(button)' ) );

echo "\n@apply\n";
$purged = static function ( string $css ): string {
	$p = new Tailwind_Purger();
	$p->without_preflight();

	return $p->compile( '<div class="btn plain link card">x</div>', Design_Css::prepare( $css ), 1, '', $css );
};
$out = $purged( "@tailwind base;\n@tailwind utilities;\n.btn { @apply px-4 py-2 font-bold }\n.link { @apply underline; }\n.card { color: red; @apply mt-4 }\n.plain {\n  @apply mb-2\n}\n" );
$expect( 'none is left in the sheet', ! str_contains( $out, '@apply' ), $out );
$expect( 'the last in a block, without ";": expanded', 1 === preg_match( '/\.btn[^{]*\{[^}]*padding-inline: 1rem;[^}]*font-weight: 700;/', $out ), $out );
$expect( 'with ";": as before', 1 === preg_match( '/\.link[^{]*\{[^}]*text-decoration-line: underline;/', $out ), $out );
$expect( 'after a declaration of the block\'s own', 1 === preg_match( '/\.card[^{]*\{[^}]*color: red;[^}]*margin-top: 1rem;/', $out ), $out );
$expect( 'on a line of its own before "}"', 1 === preg_match( '/\.plain[^{]*\{[^}]*margin-bottom: 0\.5rem;/', $out ), $out );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
