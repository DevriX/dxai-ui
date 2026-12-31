<?php
/**
 * A design whose footer the widget areas held keeps its footer when another design installs its own (Footer_Widgets::holders(),
 * Structure_Repository::hand_back_footer()).
 *
 *   wp eval-file bin/verify-footer-hand-back.php --user=1
 *
 * One footer is the site's: the one in Appearance > Widgets, which the last import that installed its footer put there. The design it
 * replaces was to get its footer back as a template part on its pages. Those pages were found by the footer block in their content, and
 * a design's pages keep their body only, so none was found: the second design took the areas, the first design's part was in the trash
 * since its own install, and every page of the first design was drawn with no footer at all. The import screen said nothing either
 * (`held` false).
 *
 * Makes two designs' pages and installs each one's footer for real, then puts the widget areas, the footer record and the theme's widget
 * memory back as they were and deletes what it made, however it ends; it can be run again. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\API\Converter_Controller;
use DX_UI\Chrome\Footer_Template;
use DX_UI\Chrome\Footer_Widgets;
use DX_UI\Chrome\Page_Chrome;
use DX_UI\Chrome\Site_Footer_Block;
use DX_UI\Structures\Page_Scope;
use DX_UI\Structures\Structure_Repository;
use DX_UI\Structures\Template_Part_Factory;
use DX_UI\Theme\Blank_Template;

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

// What installing a footer writes, as it is now, to be put back.
$missing  = new stdClass();
$options  = array( 'sidebars_widgets', 'widget_block', Footer_Template::OPTION, Footer_Widgets::OWNED, 'theme_mods_' . get_option( 'stylesheet' ) );
$snapshot = array();
foreach ( $options as $name ) {
	$snapshot[ $name ] = get_option( $name, $missing );
}
$run  = substr( md5( microtime( true ) . wp_rand() ), 0, 8 );
$keys = array(
	'a' => 'hand-back-alpha-' . $run,
	'b' => 'hand-back-beta-' . $run,
	'c' => 'hand-back-gamma-' . $run,
);
$made = array();
$fin  = static function () use ( &$made, &$snapshot, $missing, $keys ): void {
	foreach ( $made as $id ) {
		wp_delete_post( (int) $id, true );
	}
	$made = array();
	// The parts under this run's keys, wherever they ended (published, or in the trash under their slug's `__trashed` name).
	foreach ( $keys as $key ) {
		$slug = Template_Part_Factory::slug( 'footer', $key );
		foreach ( get_posts( array( 'post_type' => 'wp_template_part', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 'name' => $slug ) ) as $id ) {
			wp_delete_post( (int) $id, true );
		}
		foreach ( get_posts( array( 'post_type' => 'wp_template_part', 'post_status' => 'trash', 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => '_wp_desired_post_slug', 'meta_value' => $slug ) ) as $id ) { // phpcs:ignore WordPress.DB.SlowDBQuery
			wp_delete_post( (int) $id, true );
		}
	}
	foreach ( $snapshot as $name => $value ) {
		if ( $value === $missing ) {
			delete_option( $name );
		} else {
			update_option( $name, $value );
		}
	}
	$snapshot = array();
	wp_cache_flush();
};
register_shutdown_function( $fin );
// No design's footer in the widget areas to begin with: the site's own (some design imported here) would be handed back to its pages
// when A installs, and that is a part and pages of the site's, which this must not write. The record comes back at the end.
delete_option( Footer_Template::OPTION );

$col   = static fn( string $words ): string => '<!-- wp:group {"className":"col"} --><div class="wp-block-group col"><!-- wp:heading {"level":4} --><h4 class="wp-block-heading">' . $words . '</h4><!-- /wp:heading --><!-- wp:paragraph --><p>' . $words . ' text</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$footer = static fn( string $name ): string => '<!-- wp:group {"tagName":"footer","className":"site-foot"} --><footer class="wp-block-group site-foot"><!-- wp:group {"className":"grid grid-cols-3"} --><div class="wp-block-group grid grid-cols-3">' . $col( $name . ' about' ) . $col( $name . ' links' ) . $col( $name . ' contact' ) . '</div><!-- /wp:group --><!-- wp:paragraph {"className":"copy"} --><p class="copy">© 2026 ' . $name . '</p><!-- /wp:paragraph --></footer><!-- /wp:group -->';
$body   = static fn( string $words ): string => '<!-- wp:group {"tagName":"section"} --><section class="wp-block-group"><!-- wp:paragraph --><p>' . $words . '</p><!-- /wp:paragraph --></section><!-- /wp:group -->';
// A design's page as an import leaves it: on the plugin's canvas, in a scope, its chrome mode and its part's key recorded.
$page = static function ( string $title, string $content, int $scope = 0, array $meta = array() ) use ( &$made ): int {
	$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => wp_slash( $content ) ), true );
	if ( is_wp_error( $id ) ) {
		echo '  FAIL  a fixture page could not be made: ' . esc_html( $id->get_error_message() ) . "\n";
		exit( 1 );
	}
	$made[] = (int) $id;
	update_post_meta( $id, '_wp_page_template', Blank_Template::default_slug() );
	update_post_meta( $id, '_dx_ui_generated_page', '1' );
	update_post_meta( $id, Page_Scope::META, $scope > 0 ? $scope : $id );
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, $k, $v );
	}

	return (int) $id;
};
$own = static fn( string $key ): array => array(
	Page_Chrome::MODE_META     => 'install',
	Page_Chrome::PART_KEY_META => $key,
);

// Design A, as an import makes a design's pages now (their body only): its Home, a crawled page in its scope, a page of its site drawn
// with its Home's footer (adopted), and a page of its scope that draws a footer of its own. Design B: its Home. Design C: its Home and a
// page saved before pages kept their body only, the footer block in its content.
$a_home    = $page( 'Hand-back Alpha Home ' . $run, $body( 'Alpha home body' ), 0, $own( $keys['a'] ) );
$a_crawled = $page( 'Hand-back Alpha crawled ' . $run, $body( 'Alpha crawled body' ), $a_home );
$a_route   = $page( 'Hand-back Alpha route ' . $run, $body( 'Alpha route body' ), 0, $own( $keys['a'] ) + array( Page_Chrome::SITE_CHROME_META => array( 'home' => $a_home, 'footer' => array() ) ) );
$a_mine    = $page( 'Hand-back Alpha own footer ' . $run, $body( 'Alpha own body' ) . $footer( 'Mine' ), $a_home );
$b_home    = $page( 'Hand-back Beta Home ' . $run, $body( 'Beta home body' ), 0, $own( $keys['b'] ) );
$c_home    = $page( 'Hand-back Gamma Home ' . $run, $body( 'Gamma home body' ), 0, $own( $keys['c'] ) );
$c_legacy  = $page( 'Hand-back Gamma legacy ' . $run, $body( 'Gamma legacy body' ) . "\n\n" . Site_Footer_Block::MARKUP, $c_home );
$bodies    = array();
foreach ( array( $a_home, $a_crawled, $a_route ) as $id ) {
	$bodies[ $id ] = (string) get_post_field( 'post_content', $id );
}

// A's import saved its footer as a part, installed it into the widget areas and moved the part, which no page referenced, to the trash.
$parts  = new Template_Part_Factory();
$a_part = $parts->save( 'footer', 'Hand-back Alpha Footer', $footer( 'Alpha' ), $keys['a'], array( '_dx_ui_part_key' => $keys['a'] ) );
$made[] = $a_part;
wp_trash_post( $a_part );
$install = static fn( int $home, string $name, string $key ): array => Structure_Repository::install_site_footer(
	$footer( $name ),
	array(
		'page_id'  => $home,
		'title'    => 'Hand-back ' . $name,
		'source'   => 'hand-back-' . strtolower( $name ) . '.zip',
		'owner'    => 'hand-back-' . strtolower( $name ) . '.zip#home',
		'part_key' => $key,
	)
);

echo "Design A installs its footer\n";
$a = $install( $a_home, 'Alpha', $keys['a'] );
$expect( 'the widget areas hold A\'s footer, and nothing was handed back (no design\'s footer was there)', ( $a['block_markup'] ?? '' ) === Site_Footer_Block::MARKUP && Site_Footer_Block::scope( Footer_Template::get() ) === $a_home && ! isset( $a['handed_back'] ), wp_json_encode( $a ) );
$drawn = static fn( array $ids ): array => array_map( static fn( int $id ): string => Page_Chrome::footer_markup( $id ), $ids );
$expect( 'its Home, its crawled page and its adopted page are drawn with the site footer', $drawn( array( $a_home, $a_crawled, $a_route ) ) === array_fill( 0, 3, Site_Footer_Block::MARKUP ), wp_json_encode( $drawn( array( $a_home, $a_crawled, $a_route ) ) ) );
$holders = Footer_Widgets::holders();
$expect( 'they are its holders, though none holds the footer block; the page with a footer of its own is not', $holders === array( $a_home, $a_crawled, $a_route ), wp_json_encode( array( $holders, array( $a_home, $a_crawled, $a_route ) ) ) );
$expect( '…the first of them is enough to say the footer is held (the import screen asks)', Footer_Widgets::holders( null, 1 ) === array( $a_home ) && ! empty( Converter_Controller::chrome_owner()['footer']['held'] ) );

echo "\nDesign B installs its footer\n";
$b      = $install( $b_home, 'Beta', $keys['b'] );
$handed = (array) ( $b['handed_back'] ?? array() );
$expect( 'the widget areas hold B\'s footer, and say whose they replaced', ( $b['block_markup'] ?? '' ) === Site_Footer_Block::MARKUP && Site_Footer_Block::scope( Footer_Template::get() ) === $b_home && (int) ( $b['replaced']['page_id'] ?? 0 ) === $a_home, wp_json_encode( $b ) );
$expect( 'A\'s footer is handed back to its three pages', array_map( 'intval', (array) ( $handed['pages'] ?? array() ) ) === array( $a_home, $a_crawled, $a_route ), wp_json_encode( $handed ) );
$expect( '…as A\'s own part, brought back from the trash, holding A\'s footer as the widget areas had it', (int) ( $handed['part_id'] ?? 0 ) === $a_part && get_post_status( $a_part ) === 'publish' && str_contains( (string) get_post_field( 'post_content', $a_part ), 'Alpha about' ) && ! str_contains( (string) get_post_field( 'post_content', $a_part ), 'Beta' ), wp_json_encode( array( $handed['part_id'] ?? null, $a_part, get_post_status( $a_part ) ) ) );
$reference = $parts->reference_markup( 'footer', $keys['a'] );
$expect( 'A\'s Home, crawled page and adopted page are drawn with that part now', $drawn( array( $a_home, $a_crawled, $a_route ) ) === array_fill( 0, 3, $reference ), wp_json_encode( $drawn( array( $a_home, $a_crawled, $a_route ) ) ) );
$same = true;
foreach ( $bodies as $id => $content ) {
	$same = $same && (string) get_post_field( 'post_content', $id ) === $content;
}
$expect( '…their content untouched: they keep their body only', $same );
$expect( 'the page with a footer of its own is left as it was, and draws none added', str_contains( (string) get_post_field( 'post_content', $a_mine ), 'Mine about' ) && Page_Chrome::added( $a_mine, (string) get_post_field( 'post_content', $a_mine ) )['footer'] === '' );
$expect( 'B\'s Home is drawn with the site footer, which A\'s pages no longer hold', Page_Chrome::footer_markup( $b_home ) === Site_Footer_Block::MARKUP && Footer_Widgets::holders() === array( $b_home ) );
$html = do_blocks( $reference );
$expect( 'A\'s part renders A\'s footer', str_contains( $html, 'Alpha about' ) && str_contains( $html, '© 2026 Alpha' ) && ! str_contains( $html, 'Beta' ), substr( wp_strip_all_tags( $html ), 0, 200 ) );

echo "\nA design with a page that holds the footer block\n";
$c = $install( $c_home, 'Gamma', $keys['c'] );
$expect( 'C installs its footer; B\'s Home gets B\'s back', ( $c['block_markup'] ?? '' ) === Site_Footer_Block::MARKUP && array_map( 'intval', (array) ( $c['handed_back']['pages'] ?? array() ) ) === array( $b_home ) && Page_Chrome::footer_markup( $b_home ) === $parts->reference_markup( 'footer', $keys['b'] ), wp_json_encode( $c['handed_back'] ?? null ) );
$expect( 'C\'s holders: its Home, and the page whose content holds the block', Footer_Widgets::holders() === array( $c_home, $c_legacy ), wp_json_encode( Footer_Widgets::holders() ) );
$b2 = $install( $b_home, 'Beta', $keys['b'] );
$expect( 'B installs its footer again: C\'s is handed back to both', array_map( 'intval', (array) ( $b2['handed_back']['pages'] ?? array() ) ) === array( $c_home, $c_legacy ), wp_json_encode( $b2['handed_back'] ?? null ) );
$c_reference = $parts->reference_markup( 'footer', $keys['c'] );
$legacy      = (string) get_post_field( 'post_content', $c_legacy );
$expect( '…the page that held the block holds C\'s part instead, the rest of it as it was', str_contains( $legacy, $c_reference ) && ! str_contains( $legacy, Site_Footer_Block::MARKUP ) && str_contains( $legacy, 'Gamma legacy body' ) );
$expect( '…C\'s Home is drawn with C\'s part, and A\'s pages still with A\'s', Page_Chrome::footer_markup( $c_home ) === $c_reference && $drawn( array( $a_home, $a_crawled, $a_route ) ) === array_fill( 0, 3, $reference ) );

$fin();
echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
