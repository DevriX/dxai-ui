<?php
/**
 * What the import checks find can be acted on, and is shown after the import: on the design's Pages tab, in what to do next, on
 * the command line, and for every page of a whole site's import, not its Home alone.
 *
 *   wp eval-file bin/verify-import-checks.php
 *
 * A finding was {check, detail}: "2 image(s) have no source", with no word of where on the page, which image or what to do. The
 * checks were kept on each page they checked (Import_Audit::META) and nothing read them after the save's answer; a whole site's
 * import answered with its Home's alone, and the pages a crawl of the old site built were checked and never shown.
 *
 * Now a finding says where it is (`where`: the page's content, its header or its footer, each read apart), what to do (`fix`)
 * and, for an image with no source, which one (`snippet`); the design's status counts the pages with something to fix
 * (Design_Status::of(), checks()), what to do next names them first (next()), the Pages tab lists them with where each is fixed
 * and checks them again on request (POST /design/{id}/checks, Design_Status::check_again(): only the pages an import wrote); and
 * the save's answer and a crawl's carry the other pages' (`audits`, Converter_Controller::page_audits()).
 *
 * Fixture parts and pages; then two imports into the site, one that builds a page from an old site this suite answers
 * (pre_http_request: nothing is fetched), its crawl run as the wizard runs it (Crawl_Job). Everything made is removed, and the
 * options a save writes put back, however the suite ends (bin/verify-cleanup.php). SKIP without PHP's zip extension.
 *
 * @package DX_UI
 */

use DX_UI\Chrome\Page_Chrome;
use DX_UI\Compiler\Source_Compiler;
use DX_UI\Connectors\Zip_Router;
use DX_UI\Design\Design_Status;
use DX_UI\Structures\Crawl_Job;
use DX_UI\Structures\Page_Scope;
use DX_UI\Structures\Structure_Repository;
use DX_UI\Theme\Design_Theme_Json;
use DX_UI\Verification\Import_Audit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( ZipArchive::class ) ) {
	echo "SKIP: needs PHP's zip extension\n";
	exit( 77 );
}

require DX_UI_DIR . 'bin/verify-cleanup.php';
$dxui_snapshot = dxui_verify_snapshot();
// What a save rewrites that bin/verify-cleanup.php does not put back (see bin/verify-brand-policy.php).
$kept_options = array();
foreach ( array( 'dx_ui_site_footer', 'sidebars_widgets', 'widget_block', 'dx_ui_site_header', Design_Theme_Json::OPTION, DX_UI\Design\Style_Variation::OPTION ) as $option ) {
	$kept_options[ $option ] = get_option( $option, null );
}
$scoped = array();
$jobs   = array();
$dir    = trailingslashit( get_temp_dir() ) . 'dx-ui-verify-checks-' . wp_generate_password( 8, false, false );
wp_mkdir_p( $dir );
register_shutdown_function(
	static function () use ( $dxui_snapshot, $dir, &$kept_options, &$scoped, &$jobs ): void {
		foreach ( $jobs as $job ) {
			Crawl_Job::delete( $job );
		}
		dxui_verify_cleanup( $dxui_snapshot );
		foreach ( $kept_options as $option => $value ) {
			null === $value ? delete_option( $option ) : update_option( $option, $value, false );
		}
		Design_Theme_Json::flush();
		foreach ( $scoped as $option ) {
			delete_option( $option );
		}
		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			wp_delete_file( (string) $file );
		}
		if ( is_dir( $dir ) ) {
			rmdir( $dir );
		}
	}
);
$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
$admin  = (int) ( $admins[0] ?? 1 );
wp_set_current_user( $admin );

$fail   = 0;
$pass   = 0;
$expect = static function ( string $what, bool $ok, $detail = '' ) use ( &$fail, &$pass ): void {
	if ( $ok ) {
		++$pass;
		echo "  ok    $what\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
		return;
	}
	++$fail;
	echo "  FAIL  $what" . ( $detail !== '' && $detail !== array() ? '  — ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) : '' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
};
$of = static fn( array $findings, string $check ): array => array_values( array_filter( $findings, static fn( $f ) => ( $f['check'] ?? '' ) === $check ) );

echo "A finding says where it is, which one, and what to do\n";
$key  = 'verify-import-checks-' . strtolower( wp_generate_password( 6, false, false ) );
$part = static function ( string $area, string $content ) use ( $key ): int {
	$id = (int) wp_insert_post(
		array(
			'post_type'    => 'wp_template_part',
			'post_status'  => 'publish',
			'post_name'    => \DX_UI\Structures\Template_Part_Factory::slug( $area, $key ),
			'post_title'   => 'Import checks fixture ' . $area,
			'post_content' => $content,
		)
	);
	wp_set_post_terms( $id, get_stylesheet(), 'wp_theme' );

	return $id;
};
// Blocks a page of a design holds, and a stylesheet it has: what is checked here is the pictures alone.
$img    = static fn( string $src, string $alt, string $class = '' ): string => '<!-- wp:image --><figure class="wp-block-image"><img' . ( $src !== '' ? ' src="' . $src . '"' : '' ) . ( $class !== '' ? ' class="' . $class . '"' : '' ) . ' alt="' . $alt . '"/></figure><!-- /wp:image -->';
$link   = '<!-- wp:paragraph --><p><a href="/">Home</a></p><!-- /wp:paragraph -->';
$header = $part( 'header', $link . $img( '', 'Fixture logo' ) );
$sheet  = trailingslashit( wp_upload_dir()['basedir'] ) . $key . '.css';
file_put_contents( $sheet, '.hero-picture{width:100%}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a fixture file, removed below.
register_shutdown_function( static fn() => is_file( $sheet ) && wp_delete_file( $sheet ) );
$part( 'footer', '<!-- wp:paragraph --><p>© Fixture</p><!-- /wp:paragraph -->' );
$body    = static fn( string $src ): string => '<!-- wp:paragraph --><p>Body of the page.</p><!-- /wp:paragraph -->' . $img( $src, 'Fixture hero', 'hero-picture' );
$page_id = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Import checks fixture',
		'post_content' => $body( '' ),
		'meta_input'   => array(
			'_wp_page_template'        => \DX_UI\Theme\Blank_Template::TEMPLATE,
			'_dx_ui_generated_page'    => '1',
			Page_Chrome::PART_KEY_META => $key,
			'_dx_ui_css_url'           => trailingslashit( wp_upload_dir()['baseurl'] ) . $key . '.css',
		),
	)
);
// A page of the same design made on this site (as "Make the pages" makes one): never an import's to check.
$made = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Import checks fixture, made here',
		'post_content' => $body( '' ),
		'meta_input'   => array( Page_Scope::META => (string) $page_id ),
	)
);

$audit  = ( new Import_Audit() )->page( $page_id );
$images = $of( $audit['findings'], 'image-sources' );
$where  = array_column( $images, 'where' );
sort( $where );
$expect( 'an image with no source in the page and one in its header are two findings, each saying where', array( 'header', 'page' ) === $where, $images );
$expect( '…and nothing else is found on the fixture', 2 === count( $audit['findings'] ), $audit['findings'] );
$by = array_column( $images, null, 'where' );
$expect( '…each with how many', str_starts_with( (string) ( $by['page']['detail'] ?? '' ), '1 ' ) && str_starts_with( (string) ( $by['header']['detail'] ?? '' ), '1 ' ), $images );
$expect( '…and the first such tag, so it can be found', str_contains( (string) ( $by['page']['snippet'] ?? '' ), 'Fixture hero' ) && str_contains( (string) ( $by['page']['snippet'] ?? '' ), 'hero-picture' ) && str_contains( (string) ( $by['header']['snippet'] ?? '' ), 'Fixture logo' ), $images );
$expect( '…and what to do, where it is done', Import_Audit::fix( 'image-sources', 'page' ) === ( $by['page']['fix'] ?? '' ) && Import_Audit::fix( 'image-sources', 'header' ) === ( $by['header']['fix'] ?? '' ) && ( $by['page']['fix'] ?? '' ) !== ( $by['header']['fix'] ?? '' ) && '' !== ( $by['header']['fix'] ?? '' ), $images );
$expect( 'every finding says where and what to do', array() === array_filter( $audit['findings'], static fn( $f ) => ! in_array( $f['where'] ?? '', Import_Audit::WHERE, true ) || '' === (string) ( $f['fix'] ?? '' ) ), $audit['findings'] );
$expect( 'the checks say when they checked', false !== strtotime( (string) ( $audit['checked_at'] ?? '' ) ) && abs( time() - (int) strtotime( (string) $audit['checked_at'] ) ) < 120, $audit['checked_at'] ?? 'missing' );
$fixes = array();
foreach ( array( 'page', 'not-empty', 'blocks-registered', 'blocks-parse', 'template-parts', 'image-sources', 'remote-media', 'no-leaked-source', 'stylesheet', 'stylesheet-at-rules', 'fonts-once', 'editability' ) as $check ) {
	if ( '' === Import_Audit::fix( $check ) ) {
		$fixes[] = $check;
	}
}
$expect( 'each check has something to do about it', array() === $fixes, $fixes );
// The page and its header as as_read() reads them together: the same text, read apart.
$together = Page_Chrome::as_read( $page_id, (string) get_post_field( 'post_content', $page_id ) );
$areas    = Page_Chrome::areas_read( $page_id, (string) get_post_field( 'post_content', $page_id ) );
$apart    = array(
	Page_Chrome::readable( array( 'header' => $areas['header'] ), $page_id ),
	Page_Chrome::readable( array( 'footer' => $areas['footer'] ), $page_id ),
);
$expect( 'the header and the footer read apart are what is read together', $together['markup'] === $apart[0]['markup'] . $apart[1]['markup'] && $together['rendered'] === $apart[0]['rendered'] . $apart[1]['rendered'] );

echo "\nWhat the checks found is kept, and read back\n";
update_post_meta( $page_id, Import_Audit::META, $audit );
$stored = Import_Audit::stored( $page_id );
$expect( 'kept on the page, as they found it', is_array( $stored ) && $stored['findings'] === $audit['findings'] && $stored['checked_at'] === $audit['checked_at'] && false === $stored['ok'], $stored );
$expect( 'a page they never checked has none', null === Import_Audit::stored( $made ) );
$old_shape = array(
	'ok'       => false,
	'checked'  => 8,
	'findings' => array(
		array(
			'check'  => 'stylesheet',
			'detail' => 'No stylesheet was written for this page.',
		),
	),
	'notices'  => array(),
	'note'     => '',
);
update_post_meta( $made, Import_Audit::META, $old_shape );
$read = Import_Audit::stored( $made );
$expect( 'a check kept before findings said where is read as one on the page, with what to do', is_array( $read ) && 'page' === ( $read['findings'][0]['where'] ?? '' ) && Import_Audit::fix( 'stylesheet' ) === ( $read['findings'][0]['fix'] ?? '' ) && '' === $read['checked_at'], $read );
update_post_meta( $made, Import_Audit::META, 'not an audit' );
$expect( '…and something else kept there is no check', null === Import_Audit::stored( $made ) );
delete_post_meta( $made, Import_Audit::META );

echo "\nThe design's status, its Pages tab and what to do next\n";
$checks = Design_Status::checks( $page_id, true );
$expect( 'a page says how many problems the checks found on it, when, and that it did not change since', is_array( $checks ) && 2 === $checks['found'] && $checks['checked_at'] === $audit['checked_at'] && false === $checks['changed'], $checks );
$links = array_column( (array) ( $checks['findings'] ?? array() ), 'link', 'where' );
$expect( '…each problem with where it is fixed: the page in the editor', ( $links['page'] ?? '' ) === (string) get_edit_post_link( $page_id, 'raw' ) && '' !== ( $links['page'] ?? '' ), $links );
$expect( '…and the header where its template part is edited', ( $links['header'] ?? '' ) === \DX_UI\Admin\Part_Shortcuts::edit_url( get_post( $header ) ) && '' !== ( $links['header'] ?? '' ), $links );
$expect( 'without its problems where only the count is asked for', is_array( Design_Status::checks( $page_id ) ) && ! isset( Design_Status::checks( $page_id )['findings'] ) );
$expect( 'a page the checks never checked says so (none)', null === Design_Status::checks( $made ) );
$rows = array_column( Design_Status::pages( $page_id, true ), 'checks', 'id' );
$expect( 'the pages of the design carry them, the page made here none', 2 === ( $rows[ $page_id ]['found'] ?? null ) && array_key_exists( $made, $rows ) && null === $rows[ $made ], $rows );
$status = Design_Status::of( $page_id );
$expect( 'the status counts the pages checked, those with something to fix, and the problems', 1 === $status['checked_pages'] && 1 === $status['check_pages'] && 2 === $status['check_findings'], array_intersect_key( $status, array_flip( array( 'checked_pages', 'check_pages', 'check_findings' ) ) ) );
$expect( '…and has every key it says it has', array() === array_diff( Design_Status::KEYS, array_keys( $status ) ), array_diff( Design_Status::KEYS, array_keys( $status ) ) );
$next = Design_Status::next( $page_id );
$expect( 'what to do next starts with fixing what the checks found, on the Pages tab', 'checks' === ( $next[0]['key'] ?? '' ) && 'pages' === ( $next[0]['tab'] ?? '' ) && str_contains( (string) ( $next[0]['why'] ?? '' ), '1 page' ), $next[0] ?? $next );
$expect( '…a suggestion next() says it makes', array() === array_diff( array_column( $next, 'key' ), Design_Status::NEXT ) );
$kept = $audit;
$kept['checked_at'] = '2000-01-01T00:00:00+00:00';
update_post_meta( $page_id, Import_Audit::META, $kept );
$expect( 'a page saved after it was checked says so', true === ( Design_Status::checks( $page_id )['changed'] ?? null ) );

echo "\nChecked again\n";
// Pictures chosen in the editor: the media library's (a picture of another site is a finding of its own, remote-media).
wp_update_post(
	array(
		'ID'           => $header,
		'post_content' => $link . $img( trailingslashit( wp_upload_dir()['baseurl'] ) . 'logo.png', 'Fixture logo' ),
	)
);
wp_update_post(
	array(
		'ID'           => $page_id,
		'post_content' => $body( trailingslashit( wp_upload_dir()['baseurl'] ) . 'hero.png' ),
	)
);
$again = Design_Status::check_again( $page_id );
$expect( 'the pages the checks checked are checked again, and none other', array( $page_id ) === $again, $again );
$now = Design_Status::checks( $page_id );
$expect( '…what they find now is kept: nothing, as the header and the page have their pictures', is_array( $now ) && 0 === $now['found'] && false === $now['changed'], $now );
$expect( '…a page made here is still not theirs', null === Import_Audit::stored( $made ) );
$expect( '…and what to do next no longer names them', ! in_array( 'checks', array_column( Design_Status::next( $page_id ), 'key' ), true ) );
$expect( 'the status counts no page to fix', 0 === Design_Status::of( $page_id )['check_pages'] );

// ---------------------------------------------------------------------------------------------------------------------------------
echo "\nA whole site's import says what the checks found on each page\n";
$tag     = strtolower( wp_generate_password( 4, false, false ) );
$dc      = static fn( string $body ): string => '<!DOCTYPE html><html><head><meta charset="utf-8"><script src="./support.js"></script></head><body><x-dc><helmet></helmet>' . $body . '</x-dc></body></html>';
$archive = static function ( string $name, array $files ) use ( $dir ): string {
	$path = $dir . '/' . sanitize_file_name( $name ) . '.zip';
	$zip  = new ZipArchive();
	$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	foreach ( $files + array( 'support.js' => '/* runtime */' ) as $file => $contents ) {
		$zip->addFromString( $file, $contents );
	}
	$zip->close();

	return $path;
};
$compile = static function ( string $path, string $name ): array {
	$doc = Zip_Router::import(
		array(
			'tmp_name' => $path,
			'name'     => $name . '.zip',
		)
	);

	return $doc instanceof DX_UI\Connectors\Source_Document ? ( new Source_Compiler() )->compile( $doc ) : array();
};
$save = static function ( string $path, string $name, array $over = array() ) use ( $compile, &$scoped ) {
	$result                         = $compile( $path, $name );
	$result['create_missing_pages'] = false;
	$result['chrome']               = 'keep';
	$result['source_name']          = $name . '.zip';
	$saved                          = ( new Structure_Repository() )->save( json_decode( (string) wp_json_encode( array_merge( $result, $over ) ), true ) );
	if ( is_array( $saved ) && (int) ( $saved['page_id'] ?? 0 ) > 0 ) {
		$scoped[] = DX_UI\Chrome\Header_Template::SCOPE_OPTION . (int) $saved['page_id'];
	}

	return $saved;
};
// The save's answer as the import screen gets it (Converter_Controller::saved(), with no pattern to write).
$answer = static function ( array $created ): array {
	$saved = new ReflectionMethod( DX_UI\API\Converter_Controller::class, 'saved' );
	$saved->setAccessible( true );
	$res = $saved->invoke(
		new DX_UI\API\Converter_Controller(),
		array(
			'block_title'      => '',
			'gutenberg_markup' => '',
			'custom_css'       => '',
			'scope'            => 'site',
		),
		$created,
		true
	);

	return $res instanceof WP_REST_Response ? (array) $res->get_data() : array();
};
$frame = static fn( string $main ): string => '<div><header><a href="#">Acme</a><nav><a href="Acme About.dc.html">About</a></nav></header><main>' . $main . '</main><footer><p>© 2026 Acme</p></footer></div>';
// The About page shows a line of code as its copy, as a page whose component did not compile does.
$site  = $archive(
	'site-' . $tag,
	array(
		'Acme Home.dc.html'  => $dc( $frame( '<section><h1>Water damage, handled today</h1><p>One call and the crew is on the way.</p></section>' ) ),
		'Acme About.dc.html' => $dc( $frame( '<section><h1>About the crew</h1><p>const crew = useState(0) shows here.</p></section>' ) ),
	)
);
$first = $save( $site, 'Import Checks ' . $tag );
$home  = is_array( $first ) ? (int) ( $first['page_id'] ?? 0 ) : 0;
$about = is_array( $first ) ? (int) ( $first['extra_page_ids'][0] ?? 0 ) : 0;
$expect( 'the import makes the Home and its About page', $home > 0 && $about > 0, is_wp_error( $first ) ? $first->get_error_message() : $first );
$found = Import_Audit::stored( $about );
$expect( 'the checks find the code on the About page, in its content', is_array( $found ) && 1 === count( $of( $found['findings'], 'no-leaked-source' ) ) && 'page' === ( $of( $found['findings'], 'no-leaked-source' )[0]['where'] ?? '' ), $found['findings'] ?? $found );
$expect( 'the save names the other pages they found something on: the About page', is_array( $first ) && array( $about ) === array_map( 'intval', (array) ( $first['checked_pages'] ?? array() ) ), $first['checked_pages'] ?? 'missing' );
$sent   = is_array( $first ) ? $answer( $first ) : array();
$audits = (array) ( $sent['audits'] ?? array() );
$expect( 'the save\'s answer carries the About page\'s checks, a page each', 1 === count( $audits ) && $about === (int) ( $audits[0]['id'] ?? 0 ) && get_the_title( $about ) === ( $audits[0]['title'] ?? '' ) && '' !== ( $audits[0]['title'] ?? '' ), $audits );
$row = (array) ( $audits[0]['checks']['findings'][0] ?? array() );
$expect( '…what they found, where, what to do and where it is done', 'no-leaked-source' === ( $row['check'] ?? '' ) && 'page' === ( $row['where'] ?? '' ) && Import_Audit::fix( 'no-leaked-source' ) === ( $row['fix'] ?? '' ) && ( $row['link'] ?? '' ) === (string) get_edit_post_link( $about, 'raw' ), $row );
$expect( '…with the page\'s own links', ( $audits[0]['edit'] ?? '' ) === (string) get_edit_post_link( $about, 'raw' ) && ( $audits[0]['view'] ?? '' ) === (string) get_permalink( $about ) );
$expect( '…and the Home\'s own as before (`audit`), not again among them', is_array( $sent['audit'] ?? null ) && array() === array_filter( $audits, static fn( $a ) => (int) ( $a['id'] ?? 0 ) === $home ) );
$expect( 'a page they found nothing on, or one that is gone, is left out', array() === DX_UI\API\Converter_Controller::page_audits( array( $home, 0, PHP_INT_MAX ) ) );

echo "\nThe design's page, through REST\n";
// Each page of an import's routes is a design of its own (its own scope, Structure_Repository::save_page()): the About page's
// checks are on its own design's page.
$expect( 'the About page is a design of its own', DX_UI\Design\Document_Store::home_of( $about ) === $about );
$post = static function ( int $id ) {
	$request = new WP_REST_Request( 'POST', '/dx-ui/v1/design/' . $id . '/checks' );

	return rest_do_request( $request );
};
$next = rest_do_request( new WP_REST_Request( 'GET', '/dx-ui/v1/design/' . $about . '/next' ) );
$data = (array) $next->get_data();
$expect( 'what to do next names the checks first', 200 === $next->get_status() && 'checks' === ( $data['next'][0]['key'] ?? '' ), $data['next'] ?? $data );
$items = array_column( (array) ( $data['status']['items'] ?? array() ), 'checks', 'id' );
$expect( '…and the Pages tab gets its pages\' checks, the problem listed', 1 === ( $items[ $about ]['found'] ?? null ) && 'no-leaked-source' === ( $items[ $about ]['findings'][0]['check'] ?? '' ), $items );
$home_next = (array) rest_do_request( new WP_REST_Request( 'GET', '/dx-ui/v1/design/' . $home . '/next' ) )->get_data();
$expect( 'the Home\'s design, with nothing found on it, has nothing of the checks to do', ! in_array( 'checks', array_column( (array) ( $home_next['next'] ?? array() ), 'key' ), true ) && 0 === ( array_column( (array) ( $home_next['status']['items'] ?? array() ), 'checks', 'id' )[ $home ]['found'] ?? null ), $home_next['next'] ?? $home_next );
wp_update_post(
	array(
		'ID'           => $about,
		'post_content' => str_replace( 'const crew = useState(0) shows here.', 'Twenty years of drying out homes.', (string) get_post_field( 'post_content', $about ) ),
	)
);
wp_set_current_user( 0 );
$denied = $post( $about );
$expect( 'checking again asks for someone who may import', in_array( $denied->get_status(), array( 401, 403 ), true ), $denied->get_status() );
wp_set_current_user( $admin );
$res     = $post( $about );
$data    = (array) $res->get_data();
$checked = array_map( 'intval', (array) ( $data['checked'] ?? array() ) );
$expect( 'checked again, the About page', 200 === $res->get_status() && array( $about ) === $checked, $data['checked'] ?? $data );
$items = array_column( (array) ( $data['status']['items'] ?? array() ), 'checks', 'id' );
$expect( '…the answer is the design\'s page again: the code is gone from the About page, and from what to do next', 0 === ( $items[ $about ]['found'] ?? null ) && ! in_array( 'checks', array_column( (array) ( $data['next'] ?? array() ), 'key' ), true ), array( 'items' => $items, 'next' => $data['next'] ?? null ) );
$missing = $post( PHP_INT_MAX );
$expect( 'a page that is no design\'s is a 404', 404 === $missing->get_status(), $missing->get_status() );

// ---------------------------------------------------------------------------------------------------------------------------------
echo "\nThe pages a crawl of the old site builds\n";
// The old site is another site, at a public address: on CI this site is http://wordpress, which is no old site's address
// (Site_Origin), and the fetcher refuses a host that does not resolve (Url_Guard). Every request to it is answered here.
$old     = 'https://example.com/dxui-verify-checks-old-' . $tag . '/';
$fetched = 0;
$serve   = static function ( $pre, $args, $url ) use ( $old, &$fetched ) {
	$url = (string) $url;
	if ( str_ends_with( $url, '/robots.txt' ) ) {
		return array(
			'headers'  => array( 'content-type' => 'text/plain' ),
			'body'     => '',
			'response' => array(
				'code'    => 404,
				'message' => 'Not Found',
			),
			'cookies'  => array(),
		);
	}
	if ( ! str_starts_with( $url, $old ) ) {
		// Nothing leaves the test: not the old site's other pages, and not the AI engine a crawl rebuilds pages with when the
		// site has a key (it builds them from the design then, as on a site without one).
		return new WP_Error( 'dxui_verify_offline', 'Not answered by the test.' );
	}
	++$fetched;

	return array(
		'headers'  => array( 'content-type' => 'text/html; charset=utf-8' ),
		'body'     => '<!DOCTYPE html><html><head><title>Team</title></head><body><header><nav><a href="/">Home</a></nav></header><main><h1>Our team</h1><p>Our first tool: const crew = useState(0) as it was written.</p></main></body></html>',
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
	);
};
add_filter( 'pre_http_request', $serve, 10, 3 );
$crawl_site = $archive(
	'crawl-' . $tag,
	array( 'Crawl Home.dc.html' => $dc( '<div><header><a href="#">Acme</a><nav><a href="' . esc_url( $old . 'team/' ) . '">Team</a></nav></header><main><section style="padding:64px 24px"><h1>Water damage, handled today</h1><p>One call and the crew is on the way.</p></section><section id="services"><h2>Our services</h2><p>Drying, repairs and mould removal.</p></section></main><footer><p>© 2026 Acme</p></footer></div>' ) )
);
$started = $save(
	$crawl_site,
	'Crawl Checks ' . $tag,
	array(
		'create_missing_pages' => true,
		'pages_origin'         => $old,
		'defer_crawl'          => true,
	)
);
$job = is_array( $started ) ? (string) ( $started['crawl_job'] ?? '' ) : '';
if ( '' !== $job ) {
	$jobs[] = $job;
}
$expect( 'the import leaves its crawl to a job, as the wizard asks', '' !== $job, is_wp_error( $started ) ? $started->get_error_message() : array_keys( (array) $started ) );
$state = null;
for ( $round = 0; '' !== $job && $round < 40; $round++ ) {
	Crawl_Job::advance( $job, 10.0 );
	$state = Crawl_Job::load( $job );
	if ( null === $state || ! empty( $state['done'] ) ) {
		break;
	}
}
remove_filter( 'pre_http_request', $serve, 10 );
$result = is_array( $state ) ? (array) ( $state['result'] ?? array() ) : array();
$built  = (int) ( $result['pages_created'][0]['id'] ?? 0 );
$expect( 'the job builds the old site\'s page and finishes', $fetched > 0 && $built > 0 && ! empty( $state['done'] ), array( 'fetched' => $fetched, 'result' => array_keys( $result ), 'errors' => $result['crawl_errors'] ?? null ) );
$expect( '…the checks find the code on it, and its finishing pass names it', array( $built ) === array_map( 'intval', (array) ( $result['checked_pages'] ?? array() ) ) && 1 === count( $of( (array) ( Import_Audit::stored( $built )['findings'] ?? array() ), 'no-leaked-source' ) ), array( 'checked' => $result['checked_pages'] ?? 'missing', 'stored' => Import_Audit::stored( $built ) ) );
$client = new ReflectionMethod( DX_UI\API\Converter_Controller::class, 'client_progress' );
$client->setAccessible( true );
$progress = (array) $client->invoke( null, Crawl_Job::progress( (array) $state ) );
$audits   = (array) ( $progress['result']['audits'] ?? array() );
$expect( 'the crawl\'s answer to the wizard carries that page\'s checks', 1 === count( $audits ) && $built === (int) ( $audits[0]['id'] ?? 0 ) && 'no-leaked-source' === ( $audits[0]['checks']['findings'][0]['check'] ?? '' ), $audits );
$crawl_home = is_array( $started ) ? (int) ( $started['page_id'] ?? 0 ) : 0;
$rows       = array_column( Design_Status::pages( $crawl_home, true ), 'checks', 'id' );
$expect( '…and the design\'s Pages tab lists it with them', 1 === ( $rows[ $built ]['found'] ?? null ), $rows );

echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
exit( $fail > 0 ? 1 : 0 );
