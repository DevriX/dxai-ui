<?php
/**
 * An import says which pages it created and which it updated, and a copy of a page in a Claude Design export is no page of its own.
 *
 *   wp eval-file bin/verify-page-updates.php
 *
 * A re-import updates the pages an earlier import made, in place. The save did not say so, and the result screen counted every
 * page as created ("1 page created" for a page it only updated). The save now names the pages it updated (updated_page_ids, for
 * the design's page and its routes), and the crawl marks the rows of the pages it updated (`updated`) and counts them in its
 * progress (Crawl_Job::progress()); the screen counts them apart (bin/verify-import-summary.mjs).
 *
 * And an export that holds its page twice, as `Acme Home` and as `acme-standalone-src` (the source of its standalone bundle, a
 * style here and there apart), made the second a page of its own. A file with a copy's word anywhere in its name that shows the
 * words of another page is left out (Dc_Site::read()); one with such a word that is a page of its own stays.
 *
 * Imports into the site and removes what it made (bin/verify-cleanup.php), and puts back the options a save writes, however it
 * ends. The crawl reads pages "on the old site" from this site's own address, answered here (pre_http_request): nothing is fetched.
 * SKIP without PHP's zip extension.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Source_Compiler;
use DX_UI\Connectors\Dc_Site;
use DX_UI\Connectors\Zip_Router;
use DX_UI\Structures\Crawl_Job;
use DX_UI\Structures\Structure_Repository;
use DX_UI\Theme\Design_Theme_Json;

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
$dir    = trailingslashit( get_temp_dir() ) . 'dx-ui-verify-updates-' . wp_generate_password( 8, false, false );
wp_mkdir_p( $dir );
register_shutdown_function(
	static function () use ( $dxui_snapshot, $dir, &$kept_options, &$scoped ): void {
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
wp_set_current_user( (int) ( $admins[0] ?? 1 ) );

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

// A Claude Design file: the body inside the runtime's page.
$dc  = static fn( string $body, string $head = '' ): string => '<!DOCTYPE html><html><head><meta charset="utf-8"><script src="./support.js"></script>' . $head . '</head><body><x-dc><helmet></helmet>' . $body . '</x-dc></body></html>';
$tag = strtolower( wp_generate_password( 4, false, false ) );
// A Home, and the same Home as its bundle's source keeps it: a style and the bundler's picture apart, the same words.
$home = static fn( string $padding = '64px' ): string => '<div><header><a href="#">Acme</a><nav><a href="#services">Services</a></nav></header><main><section style="padding:' . $padding . ' 24px"><h1>Water damage, handled today</h1><p>One call and the crew is on the way.</p></section><section id="services"><h2>Our services</h2><p>Drying, repairs and mould removal.</p></section></main><footer><p>© 2026 Acme</p></footer></div>';
$copy = '<template id="__bundler_thumbnail"><svg viewBox="0 0 10 10"><rect width="10" height="10"></rect></svg></template>' . $home( '72px' );
$about = '<div><header><a href="#">Acme</a></header><main><section><h1>About the crew</h1><p>Twenty years of drying out homes.</p></section></main><footer><p>© 2026 Acme</p></footer></div>';
$pages = static fn( array $files ): array => array_column( Dc_Site::read( $files )['pages'], 'name' );

echo "A copy of a page in a Claude Design export\n";
$cases = array(
	'a copy named so anywhere in its name, with the words of the Home, is no page'    => array(
		array(
			'Acme Home.dc.html'              => $dc( $home() ),
			'acme-standalone-src.dc.html'    => $dc( $copy ),
		),
		array( 'Acme Home' ),
	),
	'…whatever its copy\'s word: export, backup, old, draft'                           => array(
		array(
			'Acme Home.dc.html'      => $dc( $home() ),
			'export_acme.dc.html'    => $dc( $home( '80px' ) ),
			'acme.backup.v2.dc.html' => $dc( $home() ),
			'old-acme.dc.html'       => $dc( $home() ),
			'acme draft.dc.html'     => $dc( $home() ),
		),
		array( 'Acme Home' ),
	),
	'a page with such a word in its name and words of its own stays a page'           => array(
		array(
			'Acme Home.dc.html'        => $dc( $home() ),
			'Old Town Service.dc.html' => $dc( $about ),
		),
		array( 'Acme Home', 'Old Town Service' ),
	),
	'a page with the Home\'s words and no copy\'s word in its name stays a page'      => array(
		array(
			'Acme Home.dc.html'   => $dc( $home() ),
			'Acme Landing.dc.html' => $dc( $home() ),
		),
		array( 'Acme Home', 'Acme Landing' ),
	),
	'a word that only holds one (\"exported\", \"copyright\") is no copy\'s word'      => array(
		array(
			'Acme Home.dc.html'     => $dc( $home() ),
			'acme-exported.dc.html' => $dc( $home() ),
			'copyright.dc.html'     => $dc( $home() ),
		),
		array( 'Acme Home', 'acme-exported', 'copyright' ),
	),
	'as before: "Acme Home (copy)" beside "Acme Home"'                                 => array(
		array(
			'Acme Home.dc.html'        => $dc( $home() ),
			'Acme Home (copy).dc.html' => $dc( $about ),
		),
		array( 'Acme Home' ),
	),
	'two copies with the same words: one of them is the page'                         => array(
		array(
			'acme-export.dc.html' => $dc( $home() ),
			'acme-backup.dc.html' => $dc( $home() ),
		),
		array( 'acme-export' ),
	),
	'a lone page named as a copy is the page'                                          => array(
		array( 'acme-standalone-src.dc.html' => $dc( $home() ) ),
		array( 'acme-standalone-src' ),
	),
);
foreach ( $cases as $what => list( $files, $want ) ) {
	$got = $pages( $files );
	sort( $got );
	sort( $want );
	$expect( $what, $got === $want, array( 'got' => $got, 'want' => $want ) );
}
$read = Dc_Site::read(
	array(
		'Acme Home.dc.html'           => $dc( $home() ),
		'acme-standalone-src.dc.html' => $dc( $copy ),
	)
);
$expect( 'the copy is named among the files left out', array( 'acme-standalone-src' ) === $read['skipped'], $read['skipped'] );

// An archive of files, written here.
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
$with_copy = $compile( $archive( 'copy-' . $tag, array( 'Acme Home.dc.html' => $dc( $home() ), 'acme-standalone-src.dc.html' => $dc( $copy ) ) ), 'copy-' . $tag );
$expect( 'compiled, the export with a copy of its Home is the Home alone: no route page', array() === (array) ( $with_copy['pages'] ?? array() ) && ! empty( $with_copy['structures'] ), array_column( (array) ( $with_copy['pages'] ?? array() ), 'slug' ) );

echo "\nThe save says which pages it updated\n";
$name  = 'Page Updates ' . $tag;
$site  = $archive(
	'site-' . $tag,
	array(
		'Acme Home.dc.html'  => $dc( str_replace( '<a href="#services">Services</a>', '<a href="#services">Services</a><a href="Acme About.dc.html">About</a>', $home() ) ),
		'Acme About.dc.html' => $dc( $about ),
	)
);
$save  = static function ( array $over = array() ) use ( $site, $name, $compile, &$scoped ) {
	$result                         = $compile( $site, $name );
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
$first = $save();
$home_id  = is_array( $first ) ? (int) ( $first['page_id'] ?? 0 ) : 0;
$routes   = is_array( $first ) ? array_map( 'intval', (array) ( $first['extra_page_ids'] ?? array() ) ) : array();
$expect( 'the first import makes the design\'s page and its route page', $home_id > 0 && 1 === count( $routes ), is_wp_error( $first ) ? $first->get_error_message() : array( 'home' => $home_id, 'routes' => $routes ) );
$expect( '…and says it updated none', is_array( $first ) && array() === ( $first['updated_page_ids'] ?? null ), is_array( $first ) ? ( $first['updated_page_ids'] ?? 'missing' ) : '' );
$again = $save();
$expect( 'imported again, the same pages', is_array( $again ) && (int) ( $again['page_id'] ?? 0 ) === $home_id && array_map( 'intval', (array) ( $again['extra_page_ids'] ?? array() ) ) === $routes, is_array( $again ) ? array( 'home' => $again['page_id'] ?? 0, 'routes' => $again['extra_page_ids'] ?? array() ) : '' );
$updated = is_array( $again ) ? array_map( 'intval', (array) ( $again['updated_page_ids'] ?? array() ) ) : array();
sort( $updated );
$both = array_merge( array( $home_id ), $routes );
sort( $both );
$expect( '…and it says it updated both: the design\'s page and its route page', $both === $updated, array( 'updated' => $updated, 'want' => $both ) );
$sent = is_array( $again ) ? $answer( $again ) : array();
$expect( 'the import screen gets them in the save\'s answer', array_map( 'intval', (array) ( $sent['structures']['updated_page_ids'] ?? array() ) ) == $updated, $sent['structures']['updated_page_ids'] ?? 'missing' ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- the same ids, in any order.
$renamed = $save( array( 'slug' => '/page-updates-elsewhere-' . $tag . '/' ) );
$expect( 'a design page saved at another address is a new page: created, not updated, beside the route page it updates', is_array( $renamed ) && (int) ( $renamed['page_id'] ?? 0 ) !== $home_id && array_map( 'intval', (array) ( $renamed['updated_page_ids'] ?? array() ) ) === $routes, is_array( $renamed ) ? array( 'page' => $renamed['page_id'] ?? 0, 'updated' => $renamed['updated_page_ids'] ?? array() ) : '' );

echo "\nThe crawl says which pages it updated\n";
// The old site is another site, at a public address: on CI this site is http://wordpress, which is no old site's address
// (Site_Origin), and the fetcher refuses a host that does not resolve (Url_Guard). Every request to it is answered here.
$old   = 'https://example.com/dxui-verify-old-site-' . $tag . '/';
$about_url = $old . 'about-us/';
$crawl_site = $archive(
	'crawl-' . $tag,
	array( 'Crawl Home.dc.html' => $dc( str_replace( '<a href="#services">Services</a>', '<a href="' . esc_url( $about_url ) . '">About us</a>', $home() ) ) )
);
$fetched = 0;
$answer_old_site = static function ( $pre, $args, $url ) use ( $old, &$fetched ) {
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
		'body'     => '<!DOCTYPE html><html><head><title>About us</title></head><body><header><nav><a href="/">Home</a></nav></header><main><h1>About our team</h1><p>We have dried out homes for twenty years.</p></main></body></html>',
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
	);
};
add_filter( 'pre_http_request', $answer_old_site, 10, 3 );
$crawl_save = static function () use ( $crawl_site, $compile, $tag, $old, &$scoped ) {
	$result                         = $compile( $crawl_site, 'Crawl ' . $tag );
	$result['create_missing_pages'] = true;
	$result['pages_origin']         = $old;
	$result['chrome']               = 'keep';
	$result['source_name']          = 'Crawl ' . $tag . '.zip';
	$saved                          = ( new Structure_Repository() )->save( json_decode( (string) wp_json_encode( $result ), true ) );
	if ( is_array( $saved ) && (int) ( $saved['page_id'] ?? 0 ) > 0 ) {
		$scoped[] = DX_UI\Chrome\Header_Template::SCOPE_OPTION . (int) $saved['page_id'];
	}

	return $saved;
};
$c1   = $crawl_save();
$row1 = is_array( $c1 ) ? (array) ( $c1['pages_created'][0] ?? array() ) : array();
$expect( 'the first import builds the old site\'s page from the menu', $fetched > 0 && (int) ( $row1['id'] ?? 0 ) > 0 && array() === (array) ( $c1['crawl_errors'] ?? array() ), is_array( $c1 ) ? array( 'rows' => $c1['pages_created'] ?? array(), 'errors' => $c1['crawl_errors'] ?? array() ) : '' );
$expect( '…and does not mark it updated', array() !== $row1 && ! isset( $row1['updated'] ), $row1 );
$c2   = $crawl_save();
$row2 = is_array( $c2 ) ? (array) ( $c2['pages_created'][0] ?? array() ) : array();
$expect( 'imported again, the same page, marked updated', (int) ( $row2['id'] ?? 0 ) === (int) ( $row1['id'] ?? -1 ) && true === ( $row2['updated'] ?? null ), $row2 );
remove_filter( 'pre_http_request', $answer_old_site, 10 );

// The crawl's progress as the import screen reads it, from a run's summary.
$progress = Crawl_Job::progress(
	array(
		'done'  => true,
		'crawl' => array(
			'candidates' => array(
				array(
					'label' => 'About',
					'path'  => '/about',
				),
				array(
					'label' => 'Contact',
					'path'  => '/contact',
				),
			),
			'index'      => 2,
			'summary'    => array(
				'pages_created' => array(
					array(
						'id'      => 11,
						'label'   => 'About',
						'path'    => '/about',
						'updated' => true,
					),
					array(
						'id'    => 12,
						'label' => 'Contact',
						'path'  => '/contact',
					),
				),
			),
		),
	)
);
$states = array_column( (array) ( $progress['queue'] ?? array() ), 'state', 'path' );
$expect( 'the crawl\'s progress counts the pages it saved and, of them, those it updated', 2 === ( $progress['created'] ?? null ) && 1 === ( $progress['pages_updated'] ?? null ), array( 'created' => $progress['created'] ?? null, 'pages_updated' => $progress['pages_updated'] ?? null ) );
$expect( '…and each page in its queue says which it was', array( '/about' => 'updated', '/contact' => 'created' ) === $states, $states );

echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
exit( $fail > 0 ? 1 : 0 );
