<?php
/**
 * The header and the footer the DX template draws go through what WordPress and the plugin do to a page's content, not through
 * what other plugins and the theme add to it.
 *
 *   wp eval-file bin/verify-chrome-content-filters.php --user=1
 *
 * The DX template draws the design's header and footer itself, around the page (Template_Chrome), and made them what the page's
 * content filters make of markup: `the_content`, once for the header and once for the footer. Every callback on that filter ran
 * three times a view, and a plugin that adds to a post's content (share buttons, an ad, related posts, a reading time) added it to
 * the header and to the footer too. They go through the callbacks of WordPress and of the plugin now, at the same priorities and
 * still as `the_content` (the plugin's own read that), and the page's content through all of them, as before.
 *
 * Makes a Home and a page and removes them. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Chrome\Template_Chrome;
use DX_UI\Theme\Blank_Template;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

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

$made = array();
register_shutdown_function(
	static function () use ( &$made ): void {
		foreach ( $made as $id ) {
			wp_delete_post( (int) $id, true );
		}
	}
);

$group  = static fn( string $tag, string $class, string $inner ): string => '<!-- wp:group {"tagName":"' . $tag . '","className":"' . $class . '"} --><' . $tag . ' class="wp-block-group ' . $class . '">' . $inner . '</' . $tag . '><!-- /wp:group -->';
$para   = static fn( string $words ): string => '<!-- wp:paragraph --><p>' . $words . '</p><!-- /wp:paragraph -->';
$header = $group( 'header', 'cf-head', $para( "We're open [dxui_cf_year]" ) );
$footer = $group( 'footer', 'cf-foot', $para( "It's ours [dxui_cf_year]" ) );
$body   = $group( 'section', 'cf-body', $para( "The page's words" ) );
$page   = static function ( string $title, string $content, int $scope ) use ( &$made ): int {
	$id     = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => wp_slash( $content ) ) );
	$made[] = $id;
	update_post_meta( $id, '_wp_page_template', Blank_Template::TEMPLATE );
	update_post_meta( $id, '_dx_ui_scope_id', $scope > 0 ? $scope : $id );
	update_post_meta( $id, '_dx_ui_generated_page', '1' );
	update_post_meta( $id, '_dx_ui_css_url', 'https://example.test/chrome-content-fixture.css' );
	\DX_UI\Structures\Design_Attach::forget( $id );

	return $id;
};
$home = $page( 'Chrome content fixture Home', $header . "\n\n" . $body . "\n\n" . $footer, 0 );
$sub  = $page( 'Chrome content fixture page', $body, $home );

// The page as the DX template draws it: the header, the content, the footer.
$drawn = static function ( int $id ): string {
	$GLOBALS['post'] = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	setup_postdata( $GLOBALS['post'] );
	ob_start();
	Template_Chrome::open( $id );
	the_content();
	Template_Chrome::close( $id );
	$out = (string) ob_get_clean();
	wp_reset_postdata();

	return $out;
};
$callbacks = static function (): array {
	$out = array();
	foreach ( $GLOBALS['wp_filter']['the_content']->callbacks ?? array() as $priority => $list ) {
		foreach ( array_keys( $list ) as $key ) {
			$out[] = $priority . ':' . $key;
		}
	}
	// (Core's do_blocks() takes wpautop off and puts it back, last of its priority: the order within a priority is not compared.)
	sort( $out );

	return $out;
};

// What a site's own code does: a shortcode in the header's words, and a plugin that adds share buttons after a post's content.
add_shortcode( 'dxui_cf_year', static fn() => 'since 1999' );
$share = '<div class="cf-share">Share this</div>';
$calls = 0;
$adds  = static function ( $content ) use ( $share, &$calls ) {
	++$calls;

	return $content . $share;
};

echo "Without other plugins: what the template draws\n";
$before_hooks = $callbacks();
$plain        = $drawn( $sub );
$head_at      = strpos( $plain, 'cf-head' );
$body_at      = strpos( $plain, 'cf-body' );
$foot_at      = strpos( $plain, 'cf-foot' );
$expect( 'the header, the content and the footer, in that order', false !== $head_at && false !== $body_at && false !== $foot_at && $head_at < $body_at && $body_at < $foot_at, array( $head_at, $body_at, $foot_at ) );
$expect( 'the header\'s and the footer\'s blocks rendered, their shortcodes run and their quotes made typographic (WordPress\'s content filters)', ! str_contains( $plain, '<!-- wp:' ) && 2 === substr_count( $plain, 'since 1999' ) && str_contains( $plain, 'We&#8217;re open' ) && str_contains( $plain, 'It&#8217;s ours' ), $plain );
$expect( 'in the page\'s scope element (the plugin\'s own filters)', 1 === substr_count( $plain, 'dx-ui--' . $home . ' ' ) || 1 === substr_count( $plain, 'dx-ui--' . $home . '"' ), substr( $plain, 0, 200 ) );
$expect( 'the content filter is left as it was', $before_hooks === $callbacks(), array( $before_hooks, $callbacks() ) );

echo "\nA plugin that adds to a post's content\n";
add_filter( 'the_content', $adds, 99 );
$calls = 0;
$with  = $drawn( $sub );
$expect( 'adds to the page\'s content, once', 1 === substr_count( $with, 'cf-share' ), (string) substr_count( $with, 'cf-share' ) );
$expect( '…after the content, before the footer: not in the header or the footer', strpos( $with, 'cf-body' ) < strpos( $with, 'cf-share' ) && strpos( $with, 'cf-share' ) < strpos( $with, '</main>' ) && strpos( $with, '</main>' ) < strpos( $with, 'cf-foot' ) );
$expect( 'and runs once for the view, not three times', 1 === $calls, (string) $calls );
$expect( 'the page is otherwise the same, byte for byte', str_replace( $share, '', $with ) === $plain );
$expect( 'its callback is still on the content filter', false !== has_filter( 'the_content', $adds ) );

echo "\nA site that wants one in the header and the footer\n";
$keep = static fn( $keep, $callback ) => $callback === $adds ? true : $keep;
add_filter( 'dx_ui_chrome_content_callback', $keep, 10, 2 );
$calls = 0;
$kept  = $drawn( $sub );
remove_filter( 'dx_ui_chrome_content_callback', $keep, 10 );
$expect( 'dx_ui_chrome_content_callback keeps it there', 3 === substr_count( $kept, 'cf-share' ) && 3 === $calls, array( substr_count( $kept, 'cf-share' ), $calls ) );
remove_filter( 'the_content', $adds, 99 );

echo "\nWhat a site took off WordPress's filters stays off\n";
$priority = has_filter( 'the_content', 'wptexturize' );
remove_filter( 'the_content', 'wptexturize', (int) $priority );
$raw_quotes = $drawn( $sub );
add_filter( 'the_content', 'wptexturize', (int) $priority );
$expect( 'without wptexturize the header\'s quotes stay as written', str_contains( $raw_quotes, "We're open" ) || str_contains( $raw_quotes, 'We&#039;re open' ), $raw_quotes );

echo "\nThe content filter after the template\n";
$drawn( $sub );
$after = (string) apply_filters( 'the_content', "One line\n\nAnother" );
$expect( 'a post\'s content of no blocks still gets its paragraphs (wpautop is where it was)', str_contains( $after, '<p>One line</p>' ) && str_contains( $after, '<p>Another</p>' ), $after );
$expect( 'every callback is where it was', $before_hooks === $callbacks() );
$expect( 'and nothing is left running', ! doing_filter( 'the_content' ) );

echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
exit( $fail > 0 ? 1 : 0 );
