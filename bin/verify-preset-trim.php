<?php
/**
 * A design's page carries the preset classes it uses, not every one the site has.
 *
 *   bash bin/wp-php.sh bin/verify-preset-trim.php        (or: wp eval-file bin/verify-preset-trim.php --user=1)
 *
 * The canvas prints the theme's tokens on a design's page: the `--wp--preset--*` variables and a rule for each preset class
 * (`.has-{slug}-color`, `-background-color`, `-border-color`, `-gradient-background`, `-font-size`, `-font-family`). On a site whose
 * palette grew with its designs these were 17 KB of every page, of which a page used a handful. Preset_Trim leaves out, when
 * WordPress hands over the whole page (6.9+), the rule of a preset class the page does not name outside its style sheets.
 *
 * First the rule, on documents the test writes; then a page on the DX template through WordPress's own printing and its output
 * buffer's filter. Makes two pages and deletes them by their IDs, also when a check dies half-way. Nothing is fetched. Exit code 1 when a
 * check fails.
 *
 * @package DX_UI
 */

use DX_UI\Theme\Blank_Template;
use DX_UI\Theme\Preset_Trim;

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

/** The text of the tokens' style in a document, null when it has none. */
$tokens_of = static function ( string $html ): ?string {
	$tags = new WP_HTML_Tag_Processor( $html );
	while ( $tags->next_tag( array( 'tag_name' => 'STYLE' ) ) ) {
		if ( $tags->get_attribute( 'id' ) === Preset_Trim::STYLE_ID ) {
			return $tags->get_modifiable_text();
		}
	}

	return null;
};

echo "The rule\n";
$root    = ':root{--wp--preset--color--a: #111;--wp--preset--color--b: #222;}';
$button  = '.wp-block-button{--wp--preset--dimension--50: 50%;}';
$presets = '.has-a-color{color: var(--wp--preset--color--a) !important;}'
	. '.has-b-background-color{background-color: var(--wp--preset--color--b) !important;}'
	. '.has-c-border-color{border-color: var(--wp--preset--color--c) !important;}'
	. '.has-d-gradient-background{background: var(--wp--preset--gradient--d) !important;}'
	. '.has-e-font-size{font-size: var(--wp--preset--font-size--e) !important;}'
	. '.has-f-font-family{font-family: var(--wp--preset--font-family--f) !important;}'
	. '.has-g-color{color: var(--wp--preset--color--g) !important;}'
	. '.has-i-color{color: var(--wp--preset--color--i) !important;}'
	. '.has-z-color, .dxui-preset-other{color: var(--wp--preset--color--z) !important;}'
	. '@media (min-width: 1px){.has-h-color{color: red !important;}}';
$sheet   = "\n" . $root . $button . $presets . "\n";
$doc     = '<!DOCTYPE html><html><head>'
	. '<style id="wp-block-library-inline-css">.has-c-border-color{border-style:solid}.wp-block .has-e-font-size{line-height:1}</style>'
	. '<style id="' . Preset_Trim::STYLE_ID . '">' . $sheet . '</style>'
	. '</head><body>'
	. '<p class="has-a-color has-text-color">A colour of the palette.</p>'
	. '<div class="dxui-preset-state" data-dxui-on="has-b-background-color" data-dxui-off="">Takes a background when a state is on.</div>'
	. '<div data-wp-class--has-f-font-family="state.on">The store adds a family.</div>'
	. '<span class="has-i-color-dark">A longer class that starts as a preset does.</span>'
	. '<script>document.body.classList.add( "has-g-color" );</script>'
	. '</body></html>';
$out     = Preset_Trim::trim( $doc );
$kept    = (string) $tokens_of( $out );

$expect( 'a preset class an element carries keeps its rule', str_contains( $kept, '.has-a-color{' ) );
$expect( '…and one a state adds (data-dxui-on), the store adds (data-wp-class--…) or a script adds', str_contains( $kept, '.has-b-background-color{' ) && str_contains( $kept, '.has-f-font-family{' ) && str_contains( $kept, '.has-g-color{' ) );
$expect( 'a preset class named only in another style sheet loses its rule', ! str_contains( $kept, '.has-c-border-color{' ) && ! str_contains( $kept, '.has-e-font-size{' ), $kept );
$expect( '…and one named nowhere', ! str_contains( $kept, '.has-d-gradient-background{' ) );
$expect( 'a longer class that starts with a preset\'s name does not keep the preset\'s rule', ! str_contains( $kept, '.has-i-color{' ) );
$expect( 'a rule whose selectors are not all preset classes stays', str_contains( $kept, '.has-z-color, .dxui-preset-other{' ) );
$expect( 'an unused preset rule inside an at-rule goes, and the at-rule stays whole', str_contains( $kept, '@media (min-width: 1px){}' ) && substr_count( $kept, '{' ) === substr_count( $kept, '}' ), $kept );
$expect( 'the variables and the block\'s own variables stay byte for byte, in their place', str_starts_with( $kept, "\n" . $root . $button ) );
$expect( 'what stays is the sheet with the left-out rules taken away, nothing else changed', $kept === "\n" . $root . $button
	. '.has-a-color{color: var(--wp--preset--color--a) !important;}'
	. '.has-b-background-color{background-color: var(--wp--preset--color--b) !important;}'
	. '.has-f-font-family{font-family: var(--wp--preset--font-family--f) !important;}'
	. '.has-g-color{color: var(--wp--preset--color--g) !important;}'
	. '.has-z-color, .dxui-preset-other{color: var(--wp--preset--color--z) !important;}'
	. "@media (min-width: 1px){}\n", $kept );
$expect( 'the rest of the page is byte for byte as it was', str_replace( $kept, '', $out ) === str_replace( $sheet, '', $doc ) );
$expect( 'trimmed again, the page does not change', Preset_Trim::trim( $out ) === $out );

$all_used = str_replace( '</body>', '<i class="has-c-border-color has-d-gradient-background has-e-font-size has-i-color has-z-color has-h-color"></i></body>', $doc );
$expect( 'a page that uses every preset is returned as it was', Preset_Trim::trim( $all_used ) === $all_used );
$no_tokens = '<!DOCTYPE html><html><head><style id="other-inline-css">' . $presets . '</style></head><body><p>No tokens.</p></body></html>';
$expect( 'a page without the tokens\' style is returned as it was', Preset_Trim::trim( $no_tokens ) === $no_tokens );
$expect( 'anything but a page is handed back as it came', Preset_Trim::document( null ) === null && Preset_Trim::document( array( 1 ) ) === array( 1 ) );

echo "\nOn a page\n";
$made  = array();
$clean = static function () use ( &$made ): void {
	foreach ( $made as $id ) {
		wp_delete_post( (int) $id, true );
	}
	$made = array();
};
register_shutdown_function( $clean );

// Two preset colours of this site, from the rules the tokens hold; the page uses the first.
$tokens = wp_get_global_stylesheet( array( 'variables', 'presets' ) );
preg_match_all( '/\.has-([a-z0-9-]+)-color\{/', $tokens, $slugs );
$slugs = array_values( array_unique( $slugs[1] ) );
if ( count( $slugs ) < 2 ) {
	echo "  (this site's tokens hold fewer than two preset colours: not checked)\n";
	echo "\n$pass passed, $fail failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
list( $used, $unused ) = $slugs;

$page = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Preset trim fixture',
		'post_content' => '<!-- wp:paragraph {"textColor":"' . $used . '"} --><p class="has-' . $used . '-color has-text-color">A preset colour.</p><!-- /wp:paragraph -->',
	),
	true
);
if ( is_wp_error( $page ) || ! $page ) {
	echo "SKIP: could not make the fixture page\n";
	exit( 77 );
}
$made[] = (int) $page;
update_post_meta( (int) $page, '_wp_page_template', Blank_Template::TEMPLATE );
// …and a page of the theme, with the same content.
$theme_page = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Preset trim fixture (theme page)',
		'post_content' => (string) get_post_field( 'post_content', (int) $page ),
	),
	true
);
if ( is_wp_error( $theme_page ) || ! $theme_page ) {
	echo "SKIP: could not make the fixture pages\n";
	exit( 77 );
}
$made[] = (int) $theme_page;

/** Whether the page is handed over to Preset_Trim when the query is a page's; the filter as it was put back. */
$watched = static function ( int $id ): bool {
	$GLOBALS['wp_query']     = new WP_Query( array( 'page_id' => $id ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	remove_filter( 'wp_template_enhancement_output_buffer', array( Preset_Trim::class, 'document' ) );
	Preset_Trim::watch();
	$on = false !== has_filter( 'wp_template_enhancement_output_buffer', array( Preset_Trim::class, 'document' ) );
	remove_filter( 'wp_template_enhancement_output_buffer', array( Preset_Trim::class, 'document' ) );
	wp_reset_query();

	return $on;
};
$expect( 'a page on the DX template is handed over when it is done', $watched( (int) $page ) );
$off = static fn(): bool => false;
add_filter( 'dx_ui_trim_presets', $off );
$expect( '…not with dx_ui_trim_presets off', ! $watched( (int) $page ) );
remove_filter( 'dx_ui_trim_presets', $off );
$expect( 'a page the theme draws is not', ! Blank_Template::is_canvas( (int) $theme_page ) && ! $watched( (int) $theme_page ) );

if ( ! function_exists( 'wp_finalize_template_enhancement_output_buffer' ) ) {
	echo "  (WordPress before 6.9 hands over no page: the rest is not checked)\n";
} else {
	// The page as WordPress prints it: the head's styles and the content, through the output buffer's filters.
	$GLOBALS['wp_query']     = new WP_Query( array( 'page_id' => (int) $page ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$GLOBALS['wp_styles']    = new WP_Styles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$GLOBALS['wp_scripts']   = new WP_Scripts(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	do_action( 'wp_enqueue_scripts' );
	ob_start();
	wp_print_styles();
	$head = (string) ob_get_clean();
	$GLOBALS['post'] = get_post( (int) $page ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	setup_postdata( $GLOBALS['post'] );
	$body = (string) apply_filters( 'the_content', (string) get_post_field( 'post_content', (int) $page ) );
	wp_reset_postdata();
	$printed = '<!DOCTYPE html><html><head>' . $head . '</head><body>' . $body . '</body></html>';

	// Only Preset_Trim on the buffer, as watch() puts it there.
	$saved = $GLOBALS['wp_filter']['wp_template_enhancement_output_buffer'] ?? null;
	remove_all_filters( 'wp_template_enhancement_output_buffer' );
	Preset_Trim::watch();
	$served = wp_finalize_template_enhancement_output_buffer( $printed, PHP_OUTPUT_HANDLER_FINAL );
	remove_all_filters( 'wp_template_enhancement_output_buffer' );
	if ( $saved !== null ) {
		$GLOBALS['wp_filter']['wp_template_enhancement_output_buffer'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}
	wp_reset_query();

	$before = (string) $tokens_of( $printed );
	$after  = (string) $tokens_of( $served );
	$expect( 'the canvas prints the tokens with the rules of every preset colour (the checks below can fail)', str_contains( $before, '.has-' . $used . '-color{' ) && str_contains( $before, '.has-' . $unused . '-color{' ) );
	$expect( 'served, the page keeps the rule of the colour it uses', str_contains( $after, '.has-' . $used . '-color{' ) );
	$expect( '…and not that of one it does not use', ! str_contains( $after, '.has-' . $unused . '-color{' ), $after );
	$expect( '…and keeps every variable', substr_count( $after, '--wp--preset--' ) > 0 && preg_replace( '/\}.*/s', '}', $after ) === preg_replace( '/\}.*/s', '}', $before ) );
	$expect( 'the rest of the page is byte for byte as WordPress printed it', str_replace( $after, '', $served ) === str_replace( $before, '', $printed ) );
	printf( "  (the tokens: %s bytes printed, %s served)\n", number_format( strlen( $before ) ), number_format( strlen( $after ) ) );
}

$clean();
echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
