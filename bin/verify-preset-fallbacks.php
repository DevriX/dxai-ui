<?php
/**
 * A design that is no longer the brand keeps its background colours, and a theme colour stays the theme's.
 *
 *   wp eval-file bin/verify-preset-fallbacks.php
 *
 * A block's colour preset (`has-sky-74-background-color`, `has-sky-74-color`) names the site's palette, which is the brand's:
 * the last design imported. For the pages and the footer of a design that is not the brand, the preset text colours were
 * pointed back at the design's own tokens, and nothing else: a background preset (written by Background_Color, Button and
 * Library_Style where the site's palette had the design's colour) had no rule once the new brand's palette lacked the colour,
 * so the band lost its background — light text on white. And the footer wrote a rule for every text preset, a theme colour
 * a block was given (Theme_Class_Swap) too, which pointed it at `var(--dxui-contrast)`: defined nowhere, so with
 * `!important` the text lost its colour. Style_Rules::preset_fallback_css() writes both kinds, for the design's own colours
 * only, for a page's content and for the footer (Site_Footer_Block::preset_fallbacks()).
 *
 * Makes draft pages titled "Fixture preset fallbacks" and deletes them; the brand is decided with a filter, the site's
 * option is not written. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Blocks\Style_Rules;
use DX_UI\Chrome\Site_Footer_Block;
use DX_UI\Compiler\Token_Styles;
use DX_UI\Theme\Design_Theme_Json;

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

$made = array();
$page = static function ( string $content, string $zip, array $palette ) use ( &$made ): int {
	$id = (int) wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_title'   => 'Fixture preset fallbacks',
			'post_content' => wp_slash( $content ),
		)
	);
	$made[] = $id;
	update_post_meta( $id, '_dx_ui_source_zip', $zip );
	if ( $palette !== array() ) {
		$rows = array();
		foreach ( $palette as $slug => $value ) {
			$rows[ $value ] = array(
				'slug'   => $slug,
				'name'   => $slug,
				'value'  => $value,
				'uses'   => 1,
				'preset' => true,
			);
		}
		update_post_meta( $id, Token_Styles::META, array( 'colors' => $rows ) );
	}

	return $id;
};

// The brand is the design this filter names, whatever the site's option says.
$brand_zip = 'fixture-preset-fallbacks-brand.zip';
$as_brand  = static fn() => array( 'source' => $brand_zip );
add_filter( 'pre_option_' . Design_Theme_Json::OPTION, $as_brand );

$markup = '<!-- wp:group {"backgroundColor":"sky-74"} --><div class="wp-block-group has-sky-74-background-color has-background">'
	. '<!-- wp:paragraph {"textColor":"sky-74"} --><p class="has-sky-74-color has-text-color">Own colour</p><!-- /wp:paragraph -->'
	. '<!-- wp:paragraph {"textColor":"contrast"} --><p class="has-contrast-color has-text-color">Theme colour</p><!-- /wp:paragraph -->'
	. '<!-- wp:group {"backgroundColor":"neutral-96"} --><div class="wp-block-group has-neutral-96-background-color has-background"><!-- wp:paragraph --><p>Inner</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
	. '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button {"backgroundColor":"accent","textColor":"base"} --><div class="wp-block-button"><a class="wp-block-button__link has-base-color has-accent-background-color has-text-color has-background wp-element-button">Go</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
	. '</div><!-- /wp:group -->';
$palette = array(
	'sky-74'     => '#123456',
	'neutral-96' => '#f4f4f4',
	'accent'     => '#ff6600',
	'base'       => '#ffffff',
);

$text = static fn( int $s, string $slug, string $prefix = '' ): string => $prefix . '.dx-ui.dx-ui--' . $s . ' .has-' . $slug . '-color{color:var(--dxui-' . $slug . '--fg,var(--dxui-' . $slug . ')) !important}';
$fill = static fn( int $s, string $slug, string $prefix = '' ): string => $prefix . '.dx-ui.dx-ui--' . $s . ' .has-' . $slug . '-background-color{background-color:var(--dxui-' . $slug . ') !important}';

try {
	echo "A page of a design that is not the brand\n";
	$id  = $page( $markup, 'fixture-preset-fallbacks-a.zip', $palette );
	$css = Style_Rules::css_for_post( $id );
	$expect( 'its own background colour points at its token', str_contains( $css, $fill( $id, 'sky-74' ) ), $css );
	$expect( '…in a block inside another', str_contains( $css, $fill( $id, 'neutral-96' ) ), $css );
	$expect( '…and a button\'s fill', str_contains( $css, $fill( $id, 'accent' ) ), $css );
	$expect( 'its own text colours as before, byte for byte', str_contains( $css, $text( $id, 'sky-74' ) ) && str_contains( $css, $text( $id, 'base' ) ), $css );
	$expect( 'a theme colour (not in the design\'s palette) gets no rule', ! str_contains( $css, 'has-contrast-color{' ), $css );

	echo "\nA page of the brand\n";
	$brand = $page( $markup, $brand_zip, $palette );
	$css   = Style_Rules::css_for_post( $brand );
	$expect( 'no fallback: the site\'s palette is its own', Token_Styles::is_brand( $brand ) && ! str_contains( $css, '-background-color{' ) && ! str_contains( $css, 'has-sky-74-color{' ), $css );

	echo "\nA design with no palette stored\n";
	$bare = $page( $markup, 'fixture-preset-fallbacks-b.zip', array() );
	$css  = Style_Rules::css_for_post( $bare );
	$expect( 'every preset is pointed at a token, as before', str_contains( $css, $fill( $bare, 'sky-74' ) ) && str_contains( $css, $text( $bare, 'contrast' ) ), $css );

	echo "\nThe footer of a design that is not the brand\n";
	$css = Site_Footer_Block::preset_fallbacks( $markup, $id, $id );
	$expect( 'its background colours point at its tokens', str_contains( $css, $fill( $id, 'sky-74' ) ) && str_contains( $css, $fill( $id, 'neutral-96' ) ) && str_contains( $css, $fill( $id, 'accent' ) ), $css );
	$expect( 'its own text colours too, on the text channel as on a page', str_contains( $css, $text( $id, 'sky-74' ) ) && str_contains( $css, $text( $id, 'base' ) ), $css );
	$expect( 'a theme colour keeps the theme\'s rule (no var(--dxui-contrast))', ! str_contains( $css, 'contrast' ), $css );
	$css = Site_Footer_Block::preset_fallbacks( $markup, $id, $id, 'body ' );
	$expect( 'the Widgets screen\'s prefix is on each rule', str_contains( $css, $fill( $id, 'sky-74', 'body ' ) ) && str_contains( $css, $text( $id, 'sky-74', 'body ' ) ) && substr_count( $css, '}' ) === substr_count( $css, 'body .dx-ui' ), $css );
	$expect( 'written for the design\'s scope when the page is another', str_contains( Site_Footer_Block::preset_fallbacks( $markup, $id, 4242 ), $fill( 4242, 'sky-74' ) ) );
	$expect( 'the brand\'s footer gets none', Site_Footer_Block::preset_fallbacks( $markup, $brand, $brand ) === '' );
	$expect( 'a footer with no preset gets none', Site_Footer_Block::preset_fallbacks( '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->', $id, $id ) === '' );
} finally {
	remove_filter( 'pre_option_' . Design_Theme_Json::OPTION, $as_brand );
	foreach ( $made as $made_id ) {
		wp_delete_post( $made_id, true );
	}
}
$left = get_posts(
	array(
		'post_type'   => 'page',
		'post_status' => 'any',
		'title'       => 'Fixture preset fallbacks',
		'fields'      => 'ids',
	)
);
$expect( 'the fixture pages are gone', $left === array() );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
