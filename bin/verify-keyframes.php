<?php
/**
 * A design's sheet carries the @keyframes something animates with, once.
 *
 *   bash bin/wp-php.sh bin/verify-keyframes.php        (or: wp eval-file bin/verify-keyframes.php)
 *
 * The Tailwind engine wrote Tailwind's default spin, ping, pulse and bounce into every design's sheet, used or not, and each
 * @keyframes of the design's own CSS a second time, before the design's CSS that holds it again: of two @keyframes of one
 * name a browser uses the last, so that copy was never used. Tailwind_Purger::compile() now keeps a default one where its
 * name is anywhere in the page but in a @keyframes, and leaves out the engine's copy of one the design's CSS holds at its top
 * level. Any other @keyframes stays (a script of the design's may run it).
 *
 * Compiles small designs the test writes, the way a page's sheet is compiled. Writes nothing. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Tailwind\Theme;
use DX_UI\Compiler\Tailwind_Purger;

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

// The sheet of a page with this markup and this design CSS, as Structure_Repository compiles one.
$sheet = static function ( string $markup, string $css = '', string $config = '', string $browser_css = '' ): string {
	return ( new Tailwind_Purger() )->compile( '<div class="dx-ui dx-ui--7">' . $markup . '</div>', $css, 7, $browser_css, $css, '', $config );
};
// The @keyframes a sheet holds, by name, in order.
$frames = static function ( string $css ): array {
	preg_match_all( '/@keyframes\s+([\w-]+)/', $css, $m );
	return $m[1];
};
// The part of a sheet the engine wrote, and the design's CSS after it.
$parts = static function ( string $css ): array {
	$at = strpos( $css, '/* design CSS (scoped) */' );
	return false === $at ? array( $css, '' ) : array( substr( $css, 0, $at ), substr( $css, $at ) );
};
$defaults = Theme::default_keyframes();
$show     = static fn( string $css ): string => implode( ',', $frames( $css ) );

echo "Tailwind's default @keyframes\n";
$expect( 'the defaults are spin, ping, pulse and bounce', array( 'spin', 'ping', 'pulse', 'bounce' ) === array_keys( $defaults ) );
$plain = $sheet( '<p class="p-4 text-red-500">Hello</p>' );
$expect( 'a page that animates with nothing has no @keyframes', array() === $frames( $plain ), $show( $plain ) );
$spin = $sheet( '<span class="animate-spin">.</span>' );
$expect( 'animate-spin: spin, as Tailwind writes it, and no other', array( 'spin' ) === $frames( $spin ) && str_contains( $spin, $defaults['spin'] ), $show( $spin ) );
$ping = $sheet( '<span class="animate-[ping_1s_linear_infinite]">.</span>' );
$expect( 'an arbitrary animate-[ping_1s_linear_infinite]: ping', array( 'ping' ) === $frames( $ping ), $show( $ping ) );
$rule = $sheet( '<span class="dot">.</span>', '.dot{animation:pulse 2s infinite}' );
$expect( 'a rule of the design that animates with pulse: pulse', array( 'pulse' ) === $frames( $rule ), $show( $rule ) );
$named = $sheet( '<span class="dot">.</span>', '.dot{animation-name:bounce;animation-duration:1s}' );
$expect( '…and one that names it in animation-name: bounce', array( 'bounce' ) === $frames( $named ), $show( $named ) );
$inline = $sheet( '<span style="animation: bounce 1s infinite">.</span>' );
$expect( 'a style attribute that animates with bounce: bounce', array( 'bounce' ) === $frames( $inline ), $show( $inline ) );
$token = $sheet( '<span class="s">.</span>', '@theme{--animate-spin: spin 1s linear infinite;}.s{animation:var(--animate-spin)}' );
$expect( 'a variable that holds spin (--animate-spin), used through var(): spin', array( 'spin' ) === $frames( $token ), $show( $token ) );
$runtime = $sheet( '<button data-dxui-on="animate-ping">Send</button>' );
$expect( 'a class the page\'s runtime adds (animate-ping in data-dxui-on): its rule, and ping', array( 'ping' ) === $frames( $runtime ) && str_contains( $runtime, 'animation:' ), $show( $runtime ) );
$word = $sheet( '<span class="spinner pulse-dot">.</span>', '.spinner{--spin-speed:2s}.pulse-dot{color:red}' );
$expect( 'a name only inside another word (spinner, --spin-speed, pulse-dot) is no use of it', array() === $frames( $word ), $show( $word ) );
$text = $sheet( '<p>Bounce rate</p><p>bounce</p>' );
$expect( 'the word on its own anywhere in the page keeps it (bounce in the text)', array( 'bounce' ) === $frames( $text ), $show( $text ) );

echo "\nThe design's own @keyframes\n";
$fade = $sheet( '<h1 class="hero">Hi</h1>', '@keyframes fadeUp{from{opacity:0}to{opacity:1}}.hero{animation:fadeUp 1s}' );
list( $engine, $design ) = $parts( $fade );
$expect( 'one it uses is in the sheet once: the design\'s, after the engine\'s rules', array( 'fadeUp' ) === $frames( $fade ) && array() === $frames( $engine ) && array( 'fadeUp' ) === $frames( $design ), $show( $fade ) );
$glow = $sheet( '<p>.</p>', '@keyframes glow{from{opacity:0}to{opacity:1}}' );
$expect( 'one nothing in the sheet uses stays, once (a script may run it)', array( 'glow' ) === $frames( $glow ) && array( 'glow' ) === $frames( $parts( $glow )[1] ), $show( $glow ) );
$own = $sheet( '<p>.</p>', '@keyframes spin{to{transform:rotate(-360deg)}}' );
$expect( 'a design\'s own spin stays, once: its own, not Tailwind\'s', array( 'spin' ) === $frames( $own ) && str_contains( $own, 'rotate(-360deg)' ) && ! str_contains( $own, $defaults['spin'] ), $show( $own ) );
$media = $sheet( '<p class="w">.</p>', '@media (min-width:1px){@keyframes wob{to{top:1px}}}.w{animation:wob 1s}' );
$expect( 'the engine\'s copy stays where the design holds it only inside an @media (it may not apply)', array( 'wob', 'wob' ) === $frames( $media ) && array( 'wob' ) === $frames( $parts( $media )[0] ), $show( $media ) );
$brace = $sheet( '<p class="q">.</p>', '@keyframes tick{from{content:"}"}to{content:"{"}}.q{animation:tick 1s}' );
$expect( 'a brace in a string of one does not end it: the sheet stays whole', array( 'tick' ) === $frames( $brace ) && substr_count( $brace, '{' ) - substr_count( $brace, '"{"' ) === substr_count( $brace, '}' ) - substr_count( $brace, '"}"' ), $show( $brace ) );

echo "\nA Tailwind v3 config's @keyframes\n";
$config = "module.exports = { theme: { extend: { keyframes: { 'rise-in': { from: { opacity: '0' }, to: { opacity: '1' } } }, animation: { 'rise-in': 'rise-in .5s both' } } } }";
$rise   = $sheet( '<p class="animate-rise-in">.</p>', '', $config );
$expect( 'one a class uses is written, once', array( 'rise-in' ) === $frames( $rise ), $show( $rise ) );
$unused = $sheet( '<p>.</p>', '', $config );
$expect( 'one nothing uses stays (the engine writes it as the design\'s)', array( 'rise-in' ) === $frames( $unused ), $show( $unused ) );
$noted = $sheet( '<p class="animate-rise-in">.</p>', "/* @keyframes rise-in { } */\n.a{color:red}", $config );
$expect( 'a @keyframes in a comment of the design\'s CSS is none: the engine\'s stays', array( 'rise-in' ) === $frames( $parts( $noted )[0] ), $show( $noted ) );
$quoted = $sheet( '<p class="animate-rise-in">.</p>', '.q::after{content:"@keyframes rise-in {"}', $config );
$expect( '…nor is one in a string of it', array( 'rise-in' ) === $frames( $parts( $quoted )[0] ), $show( $quoted ) );

echo "\nA sheet the design's own build wrote\n";
$built = $sheet( '<p>.</p>', '', '', '.x{color:red}@keyframes spin{to{transform:rotate(360deg)}}' );
$expect( 'is left as it is: its @keyframes are not the engine\'s', in_array( 'spin', $frames( $built ), true ), $show( $built ) );

echo "\nThe rest of the sheet\n";
$same = $sheet( '<span class="animate-spin p-2">.</span>', '.dot{color:red}' );
$cut  = (string) preg_replace( '/@keyframes\s+[\w-]+\s*\{(?:[^{}]|\{[^{}]*\})*\}\n?/', '', $same );
$expect( 'only @keyframes are taken out: the rules are the engine\'s', str_contains( $cut, 'animation:spin 1s linear infinite' ) && str_contains( $cut, '.p-2 { padding:0.5rem; }' ) && str_contains( $cut, '.dot' ), $cut );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
