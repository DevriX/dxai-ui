<?php
/**
 * A canvas page goes without the theme's sheets, also when another style names one as a dependency.
 *
 *   bash bin/wp-php.sh bin/verify-canvas-theme-sheets.php        (or: wp eval-file bin/verify-canvas-theme-sheets.php --user=1)
 *
 * The canvas dequeues theme.json's `global-styles` and core's `classic-theme-styles` (Blank_Template). A dequeued handle still prints
 * when a style that prints depends on it, and WordPress 7.0 registers a block's own CSS ("Additional CSS", `style.css`) with
 * `global-styles` as a dependency: one block with CSS of its own — the YouTube facade the plugin writes has some — brought the whole
 * theme.json sheet back at the end of the page, and with it Twenty Twenty-Five's 1.2rem block gap above every block of the page.
 *
 * Renders a page on the DX template and a page of the theme each with such a block, and a style of its own that names both sheets,
 * in <head> and at the end of the page, through WordPress's own printing. Marks both sheets, so it does not depend on the theme.
 *
 * Makes two pages and deletes them, also when a check dies half-way. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Theme\Blank_Template;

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

$made  = array();
$clean = static function () use ( &$made ): void {
	foreach ( $made as $id ) {
		wp_delete_post( (int) $id, true );
	}
	$made = array();
};
register_shutdown_function( $clean );

// A block with CSS of its own, as the YouTube facade writes one (Video_Facade).
$content = '<!-- wp:group {"className":"dxui-sheets-own-css","style":{"css":"overflow: hidden;"},"layout":{"type":"constrained"}} --><div class="wp-block-group dxui-sheets-own-css"><!-- wp:paragraph --><p>A block with CSS of its own.</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$page    = static function ( string $title, string $template ) use ( $content, &$made ): int {
	$id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => $title,
			'post_content' => $content,
		),
		true
	);
	if ( is_wp_error( $id ) || ! $id ) {
		return 0;
	}
	$made[] = (int) $id;
	if ( $template !== '' ) {
		update_post_meta( (int) $id, '_wp_page_template', $template );
	}

	return (int) $id;
};
$canvas = $page( 'Canvas theme sheets fixture (DX template)', Blank_Template::TEMPLATE );
$theme  = $page( 'Canvas theme sheets fixture (theme page)', '' );
if ( ! $canvas || ! $theme ) {
	echo "SKIP: could not make the fixture pages\n";
	exit( 77 );
}

const DXUI_SHEETS_THEME   = '.dxui-sheets-theme-json{margin-block-start:1.2rem}';
const DXUI_SHEETS_CLASSIC = '.dxui-sheets-classic{margin-block-start:1.2rem}';
const DXUI_SHEETS_HEAD    = '.dxui-sheets-head-dependent{color:red}';
const DXUI_SHEETS_FOOT    = '.dxui-sheets-foot-dependent{color:blue}';

// Whether the page has the styles below that name the theme's sheets, or the block's own CSS alone.
$dependents = true;
// Both theme sheets marked (registered as the theme would have them, when this theme has not), and a style that names them,
// printed in <head>.
$mark = static function () use ( &$dependents ): void {
	foreach ( array(
		'global-styles'        => DXUI_SHEETS_THEME,
		'classic-theme-styles' => DXUI_SHEETS_CLASSIC,
	) as $handle => $css ) {
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			wp_register_style( $handle, false, array(), '1' );
		}
		wp_add_inline_style( $handle, $css );
		wp_enqueue_style( $handle );
	}
	if ( ! $dependents ) {
		return;
	}
	wp_register_style( 'dxui-sheets-head-dependent', false, array( 'global-styles', 'classic-theme-styles' ), '1' );
	wp_add_inline_style( 'dxui-sheets-head-dependent', DXUI_SHEETS_HEAD );
	wp_enqueue_style( 'dxui-sheets-head-dependent' );
};
// …and one enqueued while the page renders, printed at its end (as the block's own CSS is).
$late = static function ( string $html ) use ( &$dependents ): string {
	if ( ! $dependents ) {
		return $html;
	}
	wp_register_style( 'dxui-sheets-foot-dependent', false, array( 'global-styles', 'classic-theme-styles' ), '1' );
	wp_add_inline_style( 'dxui-sheets-foot-dependent', DXUI_SHEETS_FOOT );
	wp_enqueue_style( 'dxui-sheets-foot-dependent' );

	return $html;
};

/** The page's <head> styles, its content and the end of the page, as WordPress prints them; with the styles that name the sheets, or with the block alone. */
$render = static function ( int $id, bool $with ) use ( $mark, $late, &$dependents ): array {
	$dependents              = $with;
	$GLOBALS['wp_query']     = new WP_Query( array( 'page_id' => $id ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$GLOBALS['wp_styles']    = new WP_Styles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$GLOBALS['wp_scripts']   = new WP_Scripts(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	add_action( 'wp_enqueue_scripts', $mark, 50 );
	do_action( 'wp_enqueue_scripts' );
	remove_action( 'wp_enqueue_scripts', $mark, 50 );
	ob_start();
	wp_print_styles();
	$head = (string) ob_get_clean();

	$GLOBALS['post'] = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	setup_postdata( $GLOBALS['post'] );
	add_filter( 'the_content', $late, PHP_INT_MAX );
	$body = (string) apply_filters( 'the_content', (string) get_post_field( 'post_content', $id ) );
	remove_filter( 'the_content', $late, PHP_INT_MAX );
	wp_reset_postdata();

	ob_start();
	do_action( 'wp_print_footer_scripts' );
	$foot = (string) ob_get_clean();
	$own  = wp_styles()->registered['wp-block-custom-css'] ?? null;
	wp_reset_query();

	return array(
		'head'     => $head,
		'body'     => $body,
		'foot'     => $foot,
		'own_deps' => $own instanceof _WP_Dependency ? $own->deps : null,
	);
};
// The class WordPress gave the block for its own CSS, and the rule it printed for it.
$own_rule = static function ( array $page ): bool {
	return preg_match( '/\bwp-custom-css-[a-z0-9]+\b/', $page['body'], $m ) === 1
		&& str_contains( $page['head'] . $page['foot'], $m[0] ) && str_contains( $page['head'] . $page['foot'], 'overflow: hidden' );
};

$on    = $render( $canvas, true );
$off   = $render( $theme, true );
$alone = $render( $canvas, false );
$plain = $render( $theme, false );
$all   = static fn( array $p ): string => $p['head'] . $p['foot'];
$core  = is_array( $alone['own_deps'] ) && in_array( 'global-styles', $alone['own_deps'], true );

echo "A page of the theme (nothing changes there)\n";
$expect( 'a style that names the theme\'s sheets prints them first, in <head> (the check below can fail)', str_contains( $off['head'], DXUI_SHEETS_THEME ) && str_contains( $off['head'], DXUI_SHEETS_CLASSIC ) && strpos( $off['head'], DXUI_SHEETS_THEME ) < strpos( $off['head'], DXUI_SHEETS_HEAD ), $off['head'] );
$expect( '…and its other styles print', str_contains( $all( $off ), DXUI_SHEETS_HEAD ) && str_contains( $off['foot'], DXUI_SHEETS_FOOT ) );

echo "\nA page on the DX template\n";
$expect( 'the theme.json sheet is printed nowhere, though a style in <head> and one at the end name it', ! str_contains( $all( $on ), DXUI_SHEETS_THEME ), $all( $on ) );
$expect( '…nor core\'s sheet for classic themes', ! str_contains( $all( $on ), DXUI_SHEETS_CLASSIC ) && ! str_contains( $all( $on ), 'classic-themes' ) );
$expect( 'the style in <head> that names them still prints, in <head>', str_contains( $on['head'], DXUI_SHEETS_HEAD ) );
$expect( 'the one enqueued as the page rendered still prints at the end of the page', str_contains( $on['foot'], DXUI_SHEETS_FOOT ) );
$expect( 'the canvas sheet and the theme\'s tokens still print', str_contains( $on['head'], 'dx-ui-blank-canvas' ) && ( wp_get_global_stylesheet( array( 'variables' ) ) === '' || str_contains( $on['head'], '--wp--preset--' ) ) );

echo "\nA block's own CSS (core's block custom CSS, WordPress 7.0)\n";
if ( ! $core ) {
	echo "  (this WordPress does not make a block's own CSS depend on the theme.json sheet: not checked)\n";
} else {
	$expect( 'on the DX template, the block alone: its rule prints at the end of the page, and the theme.json sheet it names does not', $own_rule( $alone ) && ! str_contains( $all( $alone ), DXUI_SHEETS_THEME ), $alone['foot'] );
	$expect( 'on a page of the theme its rule prints too', $own_rule( $plain ) );
}

$clean();
echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
