<?php
/**
 * A design's picture gets the width and height it is drawn at, so WordPress offers a file of that size and gives the page's
 * high priority to its real first picture, not to a logo or an icon.
 *
 *   wp eval-file bin/verify-image-drawn-size.php
 *
 * Media\Image_Sizes names a design's pictures after their attachment, and WordPress then writes a tag with no size the file's
 * own: a logo drawn 96 px high from a 1440 × 1000 file was width="1440" height="1000", sizes "(max-width: 1440px) 100vw, 1440px"
 * (a phone asked for a file a screen wide) and, as the first big picture of the page by those numbers, fetchpriority="high",
 * which the page's real first picture then did not get. An icon drawn 30 px was the same. The design says how big it draws a
 * picture, in its style or its utility classes; that size is written now, in the file's proportions.
 *
 * Writes a picture (and its sizes) and three pages, and removes them (bin/verify-cleanup.php).
 *
 * @package DX_UI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! function_exists( 'imagecreatetruecolor' ) ) {
	echo "SKIP: needs PHP's GD extension\n";
	exit( 77 );
}

require DX_UI_DIR . 'bin/verify-cleanup.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
$dxui_snapshot = dxui_verify_snapshot();
register_shutdown_function(
	static function () use ( $dxui_snapshot ): void {
		dxui_verify_cleanup( $dxui_snapshot );
	}
);

$fail   = 0;
$pass   = 0;
$expect = static function ( string $what, bool $ok, $detail = '' ) use ( &$fail, &$pass ): void {
	if ( $ok ) {
		++$pass;
		echo "  ok    $what\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
		return;
	}
	++$fail;
	echo "  FAIL  $what" . ( '' !== $detail && null !== $detail ? '  — ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) : '' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
};

// A 1440 × 1000 picture with the sizes WordPress makes of it.
$uploads = wp_upload_dir();
$file    = trailingslashit( $uploads['path'] ) . 'dxui-verify-drawn-' . wp_generate_password( 6, false, false ) . '.jpg';
$im      = imagecreatetruecolor( 1440, 1000 );
imagefill( $im, 0, 0, (int) imagecolorallocate( $im, 30, 90, 160 ) );
imagejpeg( $im, $file, 70 );
$id = wp_insert_attachment(
	array(
		'post_mime_type' => 'image/jpeg',
		'post_title'     => 'Drawn size check',
		'post_status'    => 'inherit',
	),
	$file
);
wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
$url    = (string) wp_get_attachment_url( $id );
$medium = (string) ( wp_get_attachment_image_src( $id, 'medium' )[0] ?? '' );

$raw   = static fn( string $html ): string => "<!-- wp:dx-ui/html -->\n{$html}\n<!-- /wp:dx-ui/html -->";
$group = static fn( string $tag, string $inner ): string => '<!-- wp:group {"tagName":"' . $tag . '"} --><' . $tag . ' class="wp-block-group">' . $inner . '</' . $tag . '><!-- /wp:group -->';
$img   = static fn( string $alt, string $attrs, string $src = '' ): string => '<img src="' . esc_url( '' !== $src ? $src : $url ) . '" alt="' . $alt . '" ' . $attrs . '>';
$cases = array(
	'logo'      => 'style="height:96px;width:auto;display:block"',
	'written'   => 'style="height:96px;width:auto" width="1440" height="1000"',
	'icon'      => 'style="width:30px;height:30px"',
	'utility'   => 'class="h-8 w-auto"',
	'breakpts'  => 'class="h-8 md:h-12 hover:h-40"',
	'square'    => 'class="size-10"',
	'arbitrary' => 'class="w-[200px]"',
	'clamp'     => 'style="height:clamp(34px,4.5vw,58px);width:auto"',
	'maxonly'   => 'style="width:auto;max-width:180px"',
	'fluidmax'  => 'class="w-full max-w-[180px]"',
	'rem'       => 'style="height:2.5rem"',
	'bigger'    => 'style="width:3000px"',
	'stylewins' => 'class="w-8" style="width:100%"',
	'cover'     => 'class="w-full h-8 object-cover"',
	'full'      => 'style="width:100%;display:block"',
	'nothing'   => '',
	'percent'   => 'style="height:50%"',
);
$body = $group( 'header', $raw( '<a href="/">' . $img( 'logo', $cases['logo'] ) . '</a>' ) )
	. $group( 'section', $raw( '<h1>Dry in a day</h1>' . $img( 'hero', 'class="w-full hero"' ) . implode( '', array_map( static fn( $k ) => $img( $k, $cases[ $k ] ), array_diff( array_keys( $cases ), array( 'logo' ) ) ) ) . $img( 'sized', 'style="height:30px"', $medium ) ) );
$scope  = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Drawn size check Home', 'post_content' => 'x' ) );
$design = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Drawn size check', 'post_content' => $body ) );
$plain  = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Drawn size check (no design)', 'post_content' => $body ) );
update_post_meta( (int) $design, '_dx_ui_scope_id', (string) $scope );

// The page as its front end draws it: the main query, in the loop, from its first picture.
$render = static function ( int $page ): string {
	$GLOBALS['wp_query']              = new WP_Query( array( 'page_id' => $page ) );
	$GLOBALS['wp_the_query']          = $GLOBALS['wp_query'];
	$GLOBALS['wp_query']->in_the_loop = true;
	$GLOBALS['post']                  = get_post( $page );
	setup_postdata( $GLOBALS['post'] );
	wp_increase_content_media_count( -wp_increase_content_media_count( 0 ) );
	wp_high_priority_element_flag( true );

	return (string) apply_filters( 'the_content', (string) get_post_field( 'post_content', $page ) );
};
$tag  = static fn( string $html, string $alt ): string => preg_match( '/<img\b[^>]*\balt="' . preg_quote( $alt, '/' ) . '"[^>]*>/', $html, $m ) ? $m[0] : '';
$attr = static fn( string $tag, string $name ): ?string => preg_match( '/\s' . $name . '="([^"]*)"/', $tag, $m ) ? $m[1] : null;
$wh   = static fn( string $tag ) => array( $attr( $tag, 'width' ), $attr( $tag, 'height' ) );
$html = $render( (int) $design );

echo "A picture gets the size its design draws it at, in the file's proportions\n";
$size_is = static function ( string $alt, string $w, string $h, string $why ) use ( $html, $tag, $attr, $wh, $expect ): void {
	$t = $tag( $html, $alt );
	$expect( $why . " → {$w} × {$h}, and sizes of {$w}px", array( $w, $h ) === $wh( $t ) && str_contains( (string) $attr( $t, 'sizes' ), "(max-width: {$w}px) 100vw, {$w}px" ), $t );
};
$size_is( 'logo', '139', '96', 'height:96px;width:auto (a logo)' );
$size_is( 'written', '139', '96', 'the same with the file\'s width and height written by the design' );
$size_is( 'icon', '44', '30', 'width:30px;height:30px (an icon): the least in the file\'s proportions that covers the box' );
$size_is( 'utility', '47', '32', 'h-8 w-auto' );
$size_is( 'breakpts', '70', '48', 'h-8 md:h-12 (the largest of its breakpoints; hover:h-40 is a state, not a size)' );
$size_is( 'square', '58', '40', 'size-10' );
$size_is( 'arbitrary', '200', '139', 'w-[200px]' );
$size_is( 'clamp', '84', '58', 'height:clamp(34px,4.5vw,58px): the most the clamp allows' );
$size_is( 'maxonly', '180', '125', 'width:auto;max-width:180px' );
$size_is( 'fluidmax', '180', '125', 'w-full max-w-[180px]' );
$size_is( 'rem', '58', '40', 'height:2.5rem' );
$size_is( 'bigger', '1440', '1000', 'width:3000px: never more than the file' );
$size_is( 'sized', '44', '30', 'one of the attachment\'s sizes (the 300 px file) at height:30px, in its own proportions' );
$t = $tag( $html, 'icon' );
$expect( 'its srcset offers the scaled files only (a cropped square thumbnail has other proportions)', str_contains( (string) $attr( $t, 'srcset' ), '300w' ) && ! preg_match( '/-150x150\./', (string) $attr( $t, 'srcset' ) ), $attr( $t, 'srcset' ) );
$expect( 'its own style is left as the design wrote it', str_contains( $t, 'style="width:30px;height:30px"' ), $t );

echo "\nA picture whose size is the space it is in keeps what WordPress writes\n";
foreach ( array(
	'full'      => 'width:100%',
	'cover'     => 'w-full h-8 (as wide as its space, 32 px high)',
	'stylewins' => 'class w-8 under style width:100% (the style is what is drawn)',
	'nothing'   => 'no size at all',
	'percent'   => 'height:50%',
) as $alt => $why ) {
	$t = $tag( $html, $alt );
	$expect( $why . ': the file\'s 1440 × 1000', array( '1440', '1000' ) === $wh( $t ), $t );
}

echo "\nThe page's high priority goes to its real first picture\n";
$logo = $tag( $html, 'logo' );
$hero = $tag( $html, 'hero' );
$expect( 'not to the logo in its header', '' !== $logo && ! str_contains( $logo, 'fetchpriority="high"' ), $logo );
$expect( 'which still loads at once, as the first screen\'s', ! str_contains( $logo, 'loading="lazy"' ), $logo );
$expect( 'to the first big picture of the section it opens on', str_contains( $hero, 'fetchpriority="high"' ), $hero );
$high = preg_match_all( '/fetchpriority="high"/', $html );
$expect( 'and to that one only', 1 === $high, $high );

echo "\nWhere it does not apply\n";
$other = $render( (int) $plain );
$expect( 'on a page that is no design\'s, nothing is changed', ! str_contains( $tag( $other, 'icon' ), 'wp-image-' ) && ! str_contains( $tag( $other, 'icon' ), 'width="44"' ), $tag( $other, 'icon' ) );
add_filter( 'dx_ui_image_sizes', '__return_false' );
$off = $render( (int) $design );
remove_filter( 'dx_ui_image_sizes', '__return_false' );
$expect( 'nor when dx_ui_image_sizes says no', ! str_contains( $tag( $off, 'icon' ), 'width="44"' ) && ! str_contains( $tag( $off, 'icon' ), 'wp-image-' ), $tag( $off, 'icon' ) );
$away = $render( (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Drawn size check (elsewhere)', 'post_content' => $raw( '<img src="https://example.test/logo.jpg" alt="away" style="height:96px">' ), 'meta_input' => array( '_dx_ui_scope_id' => (string) $scope ) ) ) );
$t    = $tag( $away, 'away' );
$expect( 'a picture from another site is left as it is', '' !== $t && null === $attr( $t, 'width' ) && ! str_contains( $t, 'wp-image-' ), $t );

echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
exit( $fail > 0 ? 1 : 0 );
