<?php
/**
 * The pages of a design are made one request at a time, and a page that does not come out as valid blocks is not made
 * (Team_Pages::build(), Team_Run::hold(), POST /team-pages), against a Home made for the purpose:
 *
 *   wp eval-file bin/verify-team-pages-guard.php --user=1
 *
 * A page is made to fail by a block parser that reads one page back without its last block (block_parser_class): only the page
 * whose hero says "Mold Removal". Made fresh, that page is not made (no empty page is left, published or not), the page that lists
 * the services does not list it, and the run can be given back. Made before, it is left as it was. While one request holds the
 * design, another that makes or gives back its pages is answered 409 and makes nothing; a plan is still answered; the lock is let
 * go when the request ends, an error too; a lock left by a request that died is taken over after Team_Run::LOCK_TTL. No AI is
 * asked and nothing is fetched. Makes a Home and its pages and removes them again, by their ids. Exit code 1 when a check fails.
 *
 * @package DX_UI
 */

use DX_UI\Structures\Page_Scope;
use DX_UI\Pages\Team_Pages;
use DX_UI\Pages\Team_Run;

require DX_UI_DIR . 'bin/verify-cleanup.php';
$dxui_snapshot = dxui_verify_snapshot();

$fail   = 0;
$pass   = 0;
$expect = static function ( string $what, bool $ok, $detail = '' ) use ( &$fail, &$pass ): void {
	if ( $ok ) {
		++$pass;
		echo "  ok    $what\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
		return;
	}
	++$fail;
	echo "  FAIL  $what" . ( '' !== $detail ? '  — ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) : '' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
};

// Nothing leaves the test.
$http = 0;
add_filter(
	'pre_http_request',
	static function () use ( &$http ) {
		++$http;
		return new WP_Error( 'dxui_verify_offline', 'Not answered by the test.' );
	},
	1
);
add_filter( 'dx_ui_team_library', static fn() => 'fill' );

// The page that reads back without its last block (a block with a name): the one whose hero says $GLOBALS['dxui_verify_break'] (none when '').
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.Classes.OpeningBraceSameLine.ContentAfterBrace
class Dxui_Verify_Breaking_Parser extends WP_Block_Parser {
	/**
	 * @param string $document
	 * @return array<int, array<string, mixed>>
	 */
	public function parse( $document ) {
		$blocks = parent::parse( $document );
		$mark   = (string) ( $GLOBALS['dxui_verify_break'] ?? '' );
		if ( '' === $mark || ! str_contains( (string) $document, '>' . $mark . '</h1>' ) ) {
			return $blocks;
		}
		// The last block with a name: the text between blocks is read back as blocks without one, and those are not compared.
		for ( $i = count( $blocks ) - 1; $i >= 0; --$i ) {
			if ( ! empty( $blocks[ $i ]['blockName'] ) ) {
				array_splice( $blocks, $i, 1 );
				break;
			}
		}
		return $blocks;
	}
}
add_filter( 'block_parser_class', static fn() => 'Dxui_Verify_Breaking_Parser' );
$GLOBALS['dxui_verify_break'] = '';

$heading = static fn( string $t, int $l = 2 ): string => '<!-- wp:heading {"level":' . $l . '} --><h' . $l . ' class="wp-block-heading">' . $t . '</h' . $l . '><!-- /wp:heading -->';
$para    = static fn( string $t ): string => '<!-- wp:paragraph --><p>' . $t . '</p><!-- /wp:paragraph -->';
$button  = static fn( string $t, string $url ): string => '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . $url . '">' . $t . '</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';
$section = static fn( string $name, string $class, string $inner ): string => '<!-- wp:group {"metadata":{"name":"' . $name . '"},"className":"' . $class . '","tagName":"section"} --><section class="wp-block-group ' . $class . '">' . $inner . '</section><!-- /wp:group -->';
$card    = static fn( string $t, string $d ): string => '<!-- wp:column {"className":"svc-card"} --><div class="wp-block-column svc-card">' . $heading( $t, 3 ) . $para( $d ) . $button( 'Learn more', '#' ) . '</div><!-- /wp:column -->';
$home    = '<!-- wp:group {"tagName":"header","className":"site-bar"} --><header class="wp-block-group site-bar"><!-- wp:paragraph --><p>Call (555) 010-0101</p><!-- /wp:paragraph --></header><!-- /wp:group -->'
	. $section( 'Hero Section', 'hero-x', '<!-- wp:group {"className":"inner"} --><div class="wp-block-group inner">' . $heading( 'Restoration in Tyler', 1 ) . $para( 'Family run since 1983.' ) . $button( 'Call now', 'tel:5550100101' ) . '</div><!-- /wp:group -->' )
	. $section( 'Services grid', 'svc-x', '<!-- wp:group {"className":"inner"} --><div class="wp-block-group inner">' . $heading( 'Restoration Services We Provide' ) . '<!-- wp:columns --><div class="wp-block-columns">' . $card( 'Water Damage', 'Extraction and drying.' ) . $card( 'Fire Damage', 'Soot and smoke.' ) . $card( 'Mold Removal', 'Containment.' ) . '</div><!-- /wp:columns --></div><!-- /wp:group -->' )
	. $section( 'CTA Banner', 'cta-x', '<!-- wp:group {"className":"inner"} --><div class="wp-block-group inner">' . $heading( 'Water where it should not be?' ) . $button( 'Call (555) 010-0101', 'tel:5550100101' ) . '</div><!-- /wp:group -->' )
	. '<!-- wp:group {"tagName":"footer","className":"site-foot"} --><footer class="wp-block-group site-foot"><!-- wp:paragraph --><p>© Fixture Co.</p><!-- /wp:paragraph --></footer><!-- /wp:group -->';

$home_id = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Fixture Guard Home',
		'post_content' => $home,
	)
);
if ( $home_id < 1 ) {
	echo "  FAIL  a Home to test on\n";
	exit( 1 );
}

// The Home's pages, by their ids: any status, the trash too.
$pages = static fn(): array => array_map(
	'intval',
	get_posts(
		array(
			'post_type'      => 'page',
			'post_status'    => 'any,trash',
			'fields'         => 'ids',
			'posts_per_page' => 100,
			'post__not_in'   => array( $home_id ),
			'meta_query'     => array( array( 'key' => Page_Scope::META, 'value' => (string) $home_id ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		)
	)
);
$key_of = static fn( int $id ): string => (string) get_post_meta( $id, Team_Pages::META, true );
$finish = static function () use ( $home_id, $pages, $dxui_snapshot ): void {
	foreach ( $pages() as $id ) {
		wp_delete_post( $id, true );
	}
	wp_delete_post( $home_id, true );
	delete_option( Team_Run::LOCK . $home_id );
	dxui_verify_cleanup( $dxui_snapshot );
};
register_shutdown_function( $finish );
update_post_meta( $home_id, Page_Scope::META, $home_id );
update_post_meta( $home_id, '_dx_ui_generated_page', '1' );
update_post_meta( $home_id, '_dx_ui_css_url', 'dx-ui/fixture-guard-home.css' );

$wanted = array(
	array( 'type' => 'services', 'title' => '' ),
	array( 'type' => 'service', 'title' => 'Water Damage' ),
	array( 'type' => 'service', 'title' => 'Fire Damage' ),
	array( 'type' => 'service', 'title' => 'Mold Removal' ),
);

echo "A page that does not come out as valid blocks, made fresh\n";
$GLOBALS['dxui_verify_break'] = 'Mold Removal';
$out                          = Team_Pages::build( $home_id, $wanted );
$GLOBALS['dxui_verify_break'] = '';
$made                         = is_wp_error( $out ) ? array() : array_column( $out['pages'], 'title' );
$expect( 'the other pages are made', ! is_wp_error( $out ) && 3 === count( $out['pages'] ) && ! in_array( 'Mold Removal', $made, true ), is_wp_error( $out ) ? $out->get_error_message() : $made );
$failed = is_wp_error( $out ) ? array() : array_values( array_filter( $out['kept'], static fn( $k ) => 'failed' === ( $k['why'] ?? '' ) ) );
$expect( 'and it is named as not made, with no page', 1 === count( $failed ) && 'Mold Removal' === $failed[0]['title'] && 0 === (int) $failed[0]['id'], is_wp_error( $out ) ? '' : $out['kept'] );
$mold = array_values( array_filter( $pages(), static fn( $id ) => 'service|mold-removal' === $key_of( $id ) ) );
$expect( 'no page is left for it, published or not, in the trash or not', array() === $mold, $mold );
$empty = array_values( array_filter( $pages(), static fn( $id ) => '' === trim( (string) get_post_field( 'post_content', $id ) ) ) );
$expect( 'no page of the design is empty', array() === $empty, array_map( static fn( $id ) => array( $id, get_post_status( $id ), $key_of( $id ) ), $empty ) );
$list = array_values( array_filter( $pages(), static fn( $id ) => 'services|services' === $key_of( $id ) ) );
$lp   = isset( $list[0] ) ? (string) get_post_field( 'post_content', $list[0] ) : '';
$by   = array();
foreach ( $pages() as $id ) {
	$by[ $key_of( $id ) ] = $id;
}
$expect( 'the page that lists the services lists the two made, and not it', '' !== $lp && str_contains( $lp, (string) get_permalink( $by['service|water-damage'] ?? 0 ) ) && str_contains( $lp, (string) get_permalink( $by['service|fire-damage'] ?? 0 ) ) && ! str_contains( $lp, 'mold-removal' ), wp_strip_all_tags( $lp ) );
$expect( 'the log says why', ! is_wp_error( $out ) && array() !== array_filter( $out['log'], static fn( $l ) => str_starts_with( $l, 'Mold Removal: ' ) && str_contains( $l, 'not made' ) ), is_wp_error( $out ) ? '' : $out['log'] );
$run   = json_decode( (string) get_post_meta( $home_id, Team_Run::META, true ), true );
$ran   = array_map( 'intval', array_keys( (array) ( $run['posts'] ?? array() ) ) );
$gone  = array_values( array_filter( $ran, static fn( $id ) => ! get_post( $id ) ) );
$expect( 'the run keeps only pages that are there', array() !== $ran && array() === $gone, array( $ran, $gone ) );
$back = Team_Run::undo( $home_id );
$live = array_values( array_filter( $pages(), static fn( $id ) => 'publish' === get_post_status( $id ) ) );
$expect( 'and it is given back whole', ! is_wp_error( $back ) && array() === $live, is_wp_error( $back ) ? $back->get_error_message() : $live );
foreach ( $pages() as $id ) {
	wp_delete_post( $id, true );
}
delete_post_meta( $home_id, Team_Run::META );

echo "\nThe same page, made before\n";
$first = Team_Pages::build( $home_id, $wanted );
$by    = array();
foreach ( $pages() as $id ) {
	$by[ $key_of( $id ) ] = $id;
}
$mold_id = (int) ( $by['service|mold-removal'] ?? 0 );
$was     = (string) get_post_field( 'post_content', $mold_id );
$expect( 'made whole first', ! is_wp_error( $first ) && 4 === count( $first['pages'] ) && $mold_id > 0 && '' !== $was );
$GLOBALS['dxui_verify_break'] = 'Mold Removal';
$again                        = Team_Pages::build( $home_id, $wanted, true );
$GLOBALS['dxui_verify_break'] = '';
$failed = is_wp_error( $again ) ? array() : array_values( array_filter( $again['kept'], static fn( $k ) => 'failed' === ( $k['why'] ?? '' ) ) );
$expect( 'made again, it is named as not made, with its page', 1 === count( $failed ) && $mold_id === (int) $failed[0]['id'], is_wp_error( $again ) ? $again->get_error_message() : $again['kept'] );
$expect( 'and the page is left as it was, published', $was === (string) get_post_field( 'post_content', $mold_id ) && 'publish' === get_post_status( $mold_id ) );
$lp = (string) get_post_field( 'post_content', (int) ( $by['services|services'] ?? 0 ) );
$expect( 'the page that lists the services still lists it: it is there', str_contains( $lp, (string) get_permalink( $mold_id ) ) );
foreach ( $pages() as $id ) {
	wp_delete_post( $id, true );
}
delete_post_meta( $home_id, Team_Run::META );

echo "\nOne request at a time a design\n";
$holds = method_exists( Team_Run::class, 'hold' );
$route = static function ( string $action ) use ( $home_id, $wanted ): WP_REST_Response {
	$req = new WP_REST_Request( 'POST', '/' . DX_UI_REST_NAMESPACE . '/team-pages' );
	$req->set_body_params(
		array(
			'action' => $action,
			'design' => $home_id,
			'wanted' => $wanted,
		)
	);
	return rest_do_request( $req );
};
$held = $holds && Team_Run::hold( $home_id );
$expect( 'a request holds the design, and a second cannot', $held && ! Team_Run::hold( $home_id ) );
$busy = $route( 'build' );
$expect( 'meanwhile, making the pages is answered 409, and nothing is made', 409 === $busy->get_status() && 'dx_ui_team_busy' === ( $busy->get_data()['code'] ?? '' ) && array() === $pages(), array( $busy->get_status(), $busy->get_data()['code'] ?? '', count( $pages() ) ) );
$expect( '…giving them back too', 409 === $route( 'undo' )->get_status() && 409 === $route( 'put_back' )->get_status() );
$expect( '…and a plan, which writes nothing, is answered', 200 === $route( 'plan' )->get_status() );
if ( $holds ) {
	Team_Run::release( $home_id );
}
$built = $route( 'build' );
$expect( 'let go, the pages are made', 200 === $built->get_status() && 4 === count( $built->get_data()['pages'] ?? array() ), array( $built->get_status(), $built->get_data()['code'] ?? '' ) );
$expect( 'and the request lets the design go when it ends', $holds && Team_Run::hold( $home_id ) );
if ( $holds ) {
	Team_Run::release( $home_id );
}
$req = new WP_REST_Request( 'POST', '/' . DX_UI_REST_NAMESPACE . '/team-pages' );
$req->set_body_params(
	array(
		'action' => 'build',
		'design' => $home_id,
		'wanted' => array(),
	)
);
$error = rest_do_request( $req );
$expect( 'a request that ends in an error lets it go too', 400 === $error->get_status() && $holds && Team_Run::hold( $home_id ), $error->get_status() );
if ( $holds ) {
	update_option( Team_Run::LOCK . $home_id, (string) ( time() - Team_Run::LOCK_TTL - 5 ), false );
}
$expect( 'a lock left by a request that died is taken over when it is old', $holds && Team_Run::hold( $home_id ) && (int) get_option( Team_Run::LOCK . $home_id ) >= time() - 5 );
if ( $holds ) {
	update_option( Team_Run::LOCK . $home_id, (string) ( time() - 60 ), false );
}
$expect( '…and not while it is young', $holds && ! Team_Run::hold( $home_id ) );
$expect( 'no AI was asked and nothing fetched', 0 === $http, (string) $http );

echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
exit( $fail > 0 ? 1 : 0 );
