<?php
/**
 * A link or image from the old site keeps only a scheme WordPress allows (Content_Extractor::absolute()).
 *
 *   wp eval-file bin/verify-old-site-links.php
 *
 * Only a lower-case `javascript:` link and a lower-case `data:` URL were refused. `JavaScript:alert(1)`, `vbscript:…` and
 * `DATA:text/html,…` were written into the new page as they were, and the page's content is saved without kses. A scheme is
 * now read as a browser reads it (case ignored, tabs and line breaks left out, entities decoded) and kept only when it is
 * one of wp_allowed_protocols(), or the URL has none. A link that is dropped keeps its words.
 *
 * Reads small pages in memory; writes nothing to the site. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Pages\Content_Extractor;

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

$base = 'https://old.example.test/page/';

/** The first band of a two-band page read from $band: its blocks, and the images registered. */
$read = static function ( string $band, string $attrs = '' ) use ( $base ): array {
	$r = ( new Content_Extractor() )->extract( "<html><body><main><section$attrs><h2>Links</h2>$band</section><section><h2>Two</h2><p>Second band words here.</p></section></main></body></html>", $base );

	return array(
		'blocks' => (array) ( $r['sections'][0]['blocks'] ?? array() ),
		'bg'     => (string) ( $r['sections'][0]['background'] ?? '' ),
		'images' => array_map( static fn( $i ) => (string) ( $i['src'] ?? '' ), (array) ( $r['images'] ?? array() ) ),
	);
};

/** A paragraph's link: the href it was written with ('' when none), and its text. */
$link = static function ( string $href ) use ( $read ): array {
	$r    = $read( '<p>Please read <a href="' . $href . '">the terms</a> before you call us today.</p>' );
	$html = '';
	foreach ( $r['blocks'] as $b ) {
		if ( ( $b['type'] ?? '' ) === 'paragraph' ) {
			$html = (string) ( $b['html'] ?? '' );
		}
	}

	return array(
		'href' => preg_match( '/<a href="([^"]*)"/', $html, $m ) ? html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '',
		'text' => trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ) ),
		'html' => $html,
	);
};

echo "A link to a script or a document in the URL\n";
$refused = array(
	'JavaScript:alert(1)'                                  => 'mixed case',
	'JAVASCRIPT:alert(1)'                                  => 'upper case',
	' javascript:alert(1)'                                 => 'a leading space',
	'java&#x09;script:alert(1)'                            => 'a tab inside the word (as an entity)',
	"java\nscript:alert(1)"                                => 'a line break inside the word',
	'&amp;#106;avascript:alert(1)'                         => 'a letter written as an entity twice',
	'DATA:text/html,&lt;script&gt;alert(1)&lt;/script&gt;' => 'DATA: in upper case',
	'data:text/html,x'                                     => 'data: in lower case',
	'vbscript:msgbox(1)'                                   => 'vbscript:',
	'VBScript:msgbox(1)'                                   => 'VBScript:',
	'javascript:alert(1)'                                  => 'javascript: in lower case (refused before too)',
);
foreach ( $refused as $href => $what ) {
	$l = $link( $href );
	$expect( "$what: no link, its words kept", $l['href'] === '' && ! str_contains( $l['html'], '<a' ) && $l['text'] === 'Please read the terms before you call us today.', $l['html'] );
}

echo "\nA scheme WordPress does not allow in a post's links\n";
foreach ( array( 'whatsapp://send?text=hi', 'foo:bar' ) as $href ) {
	$l = $link( $href );
	$expect( "$href: no link, as kses would leave it", $l['href'] === '' && $l['text'] === 'Please read the terms before you call us today.', $l['html'] );
}
$l = $link( 'page:2' );
$expect( 'page:2 reads as a scheme to a browser too: no link', $l['href'] === '', $l['html'] );

echo "\nThe links a page has\n";
$kept = array(
	'https://ok.example/a'     => 'https://ok.example/a',
	'HTTPS://Ok.example/b'     => 'HTTPS://Ok.example/b',
	'http://ok.example/c'      => 'http://ok.example/c',
	'//cdn.example/d'          => 'https://cdn.example/d',
	'/about'                   => 'https://old.example.test/about',
	'about-us'                 => 'https://old.example.test/page/about-us',
	'?q=1&amp;p=2'             => 'https://old.example.test/page/?q=1&p=2',
	'#top'                     => '#top',
	'tel:+15550100'            => 'tel:+15550100',
	'TEL:+15550100'            => 'TEL:+15550100',
	'mailto:hello@example.com' => 'mailto:hello@example.com',
	'sms:+15550100'            => 'sms:+15550100',
	'ftp://files.example/x'    => 'ftp://files.example/x',
	'/a:b'                     => 'https://old.example.test/a:b',
);
foreach ( $kept as $href => $want ) {
	$l = $link( $href );
	$expect( "$href → $want", $l['href'] === $want, $l['html'] );
}

echo "\nA button\n";
$r       = $read( '<div class="wp-block-buttons"><div class="wp-block-button"><a class="wp-block-button__link" href="JavaScript:alert(1)">Call now</a></div><div class="wp-block-button"><a class="wp-block-button__link" href="/contact">Write to us</a></div></div>' );
$buttons = array();
foreach ( $r['blocks'] as $b ) {
	if ( ( $b['type'] ?? '' ) === 'button' ) {
		$buttons[ (string) $b['label'] ] = (string) $b['href'];
	}
}
$expect( 'to JavaScript: keeps its label and has no link', array_key_exists( 'Call now', $buttons ) && $buttons['Call now'] === '', wp_json_encode( $buttons ) );
$expect( 'to /contact links there', ( $buttons['Write to us'] ?? null ) === 'https://old.example.test/contact', wp_json_encode( $buttons ) );

echo "\nAn image\n";
$r = $read( '<p>Some words about the pictures below.</p><img src="DATA:image/png;base64,AAAA" alt="a" width="400"><img src="JavaScript:alert(1)" alt="b" width="400"><img src="/wp-content/uploads/photo.jpg" alt="c" width="400">' );
$expect( 'DATA: and JavaScript: sources are not taken; the photo is', $r['images'] === array( 'https://old.example.test/wp-content/uploads/photo.jpg' ), wp_json_encode( $r['images'] ) );
$r = $read( '<p>Some words over a background here.</p>', ' style="background-image:url(\'JavaScript:alert(1)\')"' );
$expect( 'a band background in JavaScript: is not taken', $r['bg'] === '' && $r['images'] === array(), wp_json_encode( $r ) );
$r = $read( '<p>Some words over a background here.</p>', ' style="background-image:url(/wp-content/uploads/bg.jpg)"' );
$expect( 'a band background on the site is', $r['images'] === array( 'https://old.example.test/wp-content/uploads/bg.jpg' ) && $r['bg'] !== '', wp_json_encode( $r ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
