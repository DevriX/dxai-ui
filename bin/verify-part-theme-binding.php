<?php
/**
 * A design that keeps its header and footer as template parts keeps them when the theme changes (Part_Theme_Binding).
 *
 *   wp eval-file bin/verify-part-theme-binding.php --user=1
 *
 * Core draws a `core/template-part` reference only when the theme it names is the active one and the part is a published post tagged
 * with that theme (wp-includes/blocks/template-part.php). An import stamps both with the theme active then, so after a theme change
 * every page that draws one of the plugin's parts would draw nothing. Part_Theme_Binding asks for the active theme in each reference to
 * one of the plugin's parts as it renders, and on the first request after the change tags the plugin's parts with the new theme and
 * rewrites the references stored in content to name it. Checked here: without that a reference draws nothing; with it the part is drawn
 * again, from a stored reference and from the one a page is given as it renders; a theme's own part and a reference to it are left as
 * they are; nothing is moved while a theme is only previewed; and changing back puts everything back as it was.
 *
 * The change of theme is a filter on get_stylesheet(): the site's theme is not switched. Binding moves every part and reference of the
 * plugin on the site, so their themes and the content holding them are taken as they are first and put back byte for byte at the end,
 * however it ends; the posts it makes are deleted, and so is the theme term the filter's name made. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Chrome\Page_Chrome;
use DX_UI\Structures\Page_Scope;
use DX_UI\Structures\Template_Part_Factory;
use DX_UI\Theme\Blank_Template;
use DX_UI\Theme\Part_Theme_Binding;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wpdb;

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

$active = (string) get_option( 'stylesheet' );
$run    = substr( md5( microtime( true ) . wp_rand() ), 0, 8 );
$other  = 'dxui-verify-theme-' . $run;

// What binding moves, as it is now: each generated part's themes, the content of each post that references one of the plugin's parts,
// and the theme they were last bound to.
$terms = array();
foreach ( get_posts( array( 'post_type' => 'wp_template_part', 'post_status' => array( 'publish', 'draft', 'private' ), 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => '_dx_ui_generated', 'meta_value' => '1' ) ) as $id ) { // phpcs:ignore WordPress.DB.SlowDBQuery
	$terms[ (int) $id ] = wp_get_object_terms( (int) $id, 'wp_theme', array( 'fields' => 'names' ) );
}
$contents = array();
foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_type <> 'revision' AND post_status <> 'trash'", '%' . $wpdb->esc_like( '"slug":"dxui-' ) . '%' ), ARRAY_A ) as $row ) {
	$contents[ (int) $row['ID'] ] = (string) $row['post_content'];
}
$bound = get_option( Part_Theme_Binding::OPTION, null );
$made  = array();
$theme = static fn( $value ) => $value;
$fin   = static function () use ( &$made, &$terms, &$contents, $bound, $other, &$theme ): void {
	global $wpdb;
	remove_filter( 'stylesheet', $theme );
	unset( $_GET['wp_theme_preview'] );
	foreach ( $made as $id ) {
		wp_delete_post( (int) $id, true );
	}
	$made = array();
	foreach ( $terms as $id => $names ) {
		if ( get_post( $id ) instanceof WP_Post ) {
			wp_set_object_terms( $id, $names, 'wp_theme' );
		}
	}
	$terms = array();
	foreach ( $contents as $id => $content ) {
		if ( (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) ) !== $content ) {
			$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
	}
	$contents = array();
	null === $bound ? delete_option( Part_Theme_Binding::OPTION ) : update_option( Part_Theme_Binding::OPTION, $bound, true );
	$term = get_term_by( 'name', $other, 'wp_theme' );
	if ( $term instanceof WP_Term ) {
		wp_delete_term( $term->term_id, 'wp_theme' );
	}
};
register_shutdown_function( $fin );

if ( ! taxonomy_exists( 'wp_theme' ) ) {
	echo "SKIP: no wp_theme taxonomy\n";
	exit( 77 );
}
update_option( Part_Theme_Binding::OPTION, $active, true );

// A design's footer part, as an import saves it, and two pages: one whose content holds the reference to it (as pages saved before pages
// kept their body only do), one that keeps its body only and is given the reference as it renders (Page_Chrome). Beside them, a part of
// the theme's own and a page that references it.
$parts  = new Template_Part_Factory();
$key    = 'theme-binding-' . $run;
$part   = $parts->save( 'footer', 'Theme binding fixture Footer', '<!-- wp:paragraph --><p>Binding fixture footer words</p><!-- /wp:paragraph -->', $key, array( '_dx_ui_part_key' => $key ) );
$made[] = $part;
$own    = (int) wp_insert_post( array( 'post_type' => 'wp_template_part', 'post_status' => 'publish', 'post_name' => 'fixture-own-footer-' . $run, 'post_title' => 'Theme binding fixture: the theme\'s own part', 'post_content' => '<!-- wp:paragraph --><p>Own part words</p><!-- /wp:paragraph -->' ) );
$made[] = $own;
wp_set_object_terms( $own, $active, 'wp_theme' );
$reference = $parts->reference_markup( 'footer', $key );
$own_ref   = '<!-- wp:template-part {"slug":"fixture-own-footer-' . $run . '","theme":"' . $active . '"} /-->';
$page      = static function ( string $title, string $content, array $meta = array() ) use ( &$made ): int {
	$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => wp_slash( $content ) ), true );
	if ( is_wp_error( $id ) ) {
		echo '  FAIL  a fixture page could not be made: ' . esc_html( $id->get_error_message() ) . "\n";
		exit( 1 );
	}
	$made[] = (int) $id;
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, $k, $v );
	}

	return (int) $id;
};
$stored = $page( 'Theme binding fixture: a stored reference ' . $run, "<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->\n\n" . $reference . "\n\n" . $own_ref );
$kept   = $page(
	'Theme binding fixture: body only ' . $run,
	'<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->',
	array(
		'_wp_page_template'        => Blank_Template::default_slug(),
		'_dx_ui_generated_page'    => '1',
		Page_Chrome::MODE_META     => 'keep',
		Page_Chrome::PART_KEY_META => $key,
	)
);
update_post_meta( $kept, Page_Scope::META, $kept );
$before   = (string) get_post_field( 'post_content', $stored );
$draws    = static fn( string $markup ): bool => str_contains( do_blocks( $markup ), 'Binding fixture footer words' );
$terms_of = static fn( int $id ): array => wp_get_object_terms( $id, 'wp_theme', array( 'fields' => 'names' ) );

echo "Under the theme the design was imported with\n";
$expect( 'the stored reference draws the part', $draws( $before ) );
$expect( 'the body-only page is given the reference, and it draws the part', Page_Chrome::footer_markup( $kept ) === $reference && $draws( Page_Chrome::footer_markup( $kept ) ), Page_Chrome::footer_markup( $kept ) );

echo "\nAnother theme, before the parts are bound to it\n";
$theme = static fn( $value ) => $other;
add_filter( 'stylesheet', $theme );
$expect( 'the part, still tagged with the old theme, is drawn as nothing (the reference asks for the active theme)', ! $draws( $before ) );

echo "\nWhile the other theme is only previewed\n";
$_GET['wp_theme_preview'] = $other;
( new Part_Theme_Binding() )->maybe_rebind();
$expect( 'nothing is bound to it: the parts keep their theme, the references theirs', get_option( Part_Theme_Binding::OPTION ) === $active && $terms_of( $part ) === array( $active ) && (string) get_post_field( 'post_content', $stored ) === $before );
unset( $_GET['wp_theme_preview'] );

echo "\nThe first request under the other theme\n";
( new Part_Theme_Binding() )->maybe_rebind();
clean_post_cache( $stored );
$after = (string) get_post_field( 'post_content', $stored );
$expect( 'the plugin\'s parts are tagged with it, and it is recorded as the theme they are bound to', $terms_of( $part ) === array( $other ) && get_option( Part_Theme_Binding::OPTION ) === $other, wp_json_encode( $terms_of( $part ) ) );
$expect( 'the stored reference names it, and nothing else in the page changed', $after === str_replace( $reference, str_replace( '"theme":"' . $active . '"', '"theme":"' . $other . '"', $reference ), $before ) && $after !== $before && str_contains( $after, $own_ref ), $after );
$expect( '…and draws the part again', $draws( $after ) );
$expect( 'the body-only page is given a reference that draws it too', $draws( Page_Chrome::footer_markup( $kept ) ), Page_Chrome::footer_markup( $kept ) );
$expect( 'a reference that still names the old theme, in markup that is no post (a theme\'s file, a pattern), draws it as well', $draws( $reference ) );
$expect( 'a theme\'s own part keeps its theme, and the reference to it its own', $terms_of( $own ) === array( $active ) && str_contains( $after, $own_ref ), wp_json_encode( $terms_of( $own ) ) );
$expect( 'a second request changes nothing more', ( static function () use ( $stored, $after ): bool {
	( new Part_Theme_Binding() )->maybe_rebind();
	clean_post_cache( $stored );

	return (string) get_post_field( 'post_content', $stored ) === $after;
} )() );

echo "\nBack to the first theme\n";
remove_filter( 'stylesheet', $theme );
( new Part_Theme_Binding() )->maybe_rebind();
clean_post_cache( $stored );
$expect( 'the parts, the references and the record are as they were', $terms_of( $part ) === array( $active ) && (string) get_post_field( 'post_content', $stored ) === $before && get_option( Part_Theme_Binding::OPTION ) === $active );
$expect( '…and the part is drawn from both pages', $draws( $before ) && $draws( Page_Chrome::footer_markup( $kept ) ) );

$fin();
echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
