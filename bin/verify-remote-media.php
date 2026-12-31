<?php
/**
 * A picture an import could not copy from another site is named by the import checks, and an archive's own files no longer
 * keep its pictures on other sites.
 *
 *   wp eval-file bin/verify-remote-media.php
 *
 * The harvester copies each picture, video and sound a design names on another site to the media library (Asset_Harvester,
 * Sideloader::from_url()). It stopped once the read had 120 files, counting the archive's own, so in an archive of more than 120
 * every picture of another site stayed there; and one the other site did not answer was skipped. Neither was said anywhere.
 *
 * Now only the files asked of other sites count, at most 120 a read, and the import checks name what a page still loads from
 * another site (Import_Audit, `remote-media`): where it is (the page with its stylesheet, the header, the footer), how many, from
 * where, the first of them, and what to do.
 *
 * Every request is answered here (pre_http_request): the pictures of other sites by this suite, anything else refused, so nothing
 * leaves the machine. Everything made is removed however the suite ends (bin/verify-cleanup.php).
 *
 * @package DX_UI
 */

use DX_UI\Chrome\Page_Chrome;
use DX_UI\Media\Asset_Harvester;
use DX_UI\Verification\Import_Audit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require DX_UI_DIR . 'bin/verify-cleanup.php';
$dxui_snapshot = dxui_verify_snapshot();
$tag           = strtolower( wp_generate_password( 8, false, false ) );
$base          = 'https://example.com/dxui-verify-remote-' . $tag . '/';
$dir           = trailingslashit( get_temp_dir() ) . 'dx-ui-verify-remote-' . $tag;
$uploads       = wp_upload_dir();
$own           = trailingslashit( $uploads['basedir'] ) . 'dxui-verify-remote-' . $tag . '-own.png';
$sheet         = trailingslashit( $uploads['basedir'] ) . 'dxui-verify-remote-' . $tag . '.css';
$asked         = array();
$refused       = array();
register_shutdown_function(
	static function () use ( $dxui_snapshot, $dir, $own, $sheet, &$asked ): void {
		dxui_verify_cleanup( $dxui_snapshot );
		// What the Sideloader keeps of a file it fetched (its address → the attachment), for 15 minutes.
		foreach ( array_keys( $asked ) as $url ) {
			delete_transient( 'dx_ui_fetch_' . md5( $url ) );
		}
		foreach ( array( $own, $sheet ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		foreach ( array_merge( (array) glob( $dir . '/*/*' ), (array) glob( $dir . '/*.*' ) ) as $file ) {
			wp_delete_file( (string) $file );
		}
		foreach ( array_merge( (array) glob( $dir . '/*', GLOB_ONLYDIR ), array( $dir ) ) as $folder ) {
			if ( is_dir( (string) $folder ) ) {
				rmdir( (string) $folder );
			}
		}
	}
);
wp_set_current_user( 1 );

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

// A picture of one pixel; every file of another site is this one, unless its name says it is gone.
$png = (string) base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a fixture picture.
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( $base, $png, &$asked, &$refused ) {
		if ( ! str_starts_with( (string) $url, $base ) ) {
			$refused[] = (string) $url;

			return new WP_Error( 'dxui_verify_offline', 'Not answered by the test.' );
		}
		$asked[ (string) $url ] = ( $asked[ (string) $url ] ?? 0 ) + 1;
		if ( str_contains( (string) $url, 'gone' ) ) {
			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 404,
					'message' => 'Not Found',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			file_put_contents( (string) $args['filename'], $png ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- download_url()'s own temp file.
		}

		return array(
			'headers'  => array( 'content-type' => 'image/png' ),
			'body'     => $png,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => $args['filename'] ?? null,
		);
	},
	10,
	3
);
$on_site = static fn( string $url ): bool => str_starts_with( $url, (string) $uploads['baseurl'] );

echo "A picture of another site is copied; one the site does not answer is left\n";
$code    = '<img src="' . $base . 'hero.png" alt="Hero"><img src="' . $base . 'gone.png" alt="Gone"><img src="' . $base . 'photo-1?w=800" alt="No file type">';
$harvest = ( new Asset_Harvester() )->from_text( $code );
$text    = (string) ( $harvest['texts']['pasted.tsx'] ?? '' );
$expect( 'the picture the site answers is copied, and the page names the copy', $on_site( (string) ( $harvest['rewrites'][ $base . 'hero.png' ] ?? '' ) ) && ! str_contains( $text, $base . 'hero.png' ), $harvest['rewrites'] ?? array() );
$expect( 'the one it does not answer is asked for once and left where it is', 1 === ( $asked[ $base . 'gone.png' ] ?? 0 ) && ! isset( $harvest['rewrites'][ $base . 'gone.png' ] ) && str_contains( $text, $base . 'gone.png' ), $asked );
$expect( 'an address without a file type is not asked for (as before)', ! isset( $asked[ $base . 'photo-1?w=800' ] ), array_keys( $asked ) );

echo "\nAn archive's own files do not count against what is asked of other sites\n";
wp_mkdir_p( $dir . '/img' );
$files = array();
$html  = '';
for ( $i = 1; $i <= 125; $i++ ) {
	$name = sprintf( 'img/p%03d.png', $i );
	file_put_contents( $dir . '/' . $name, $png ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a fixture archive, removed below.
	$files[] = $name;
	$html   .= '<img src="' . $name . '" alt="">';
}
$html .= '<img src="' . $base . 'remote.png" alt="Remote">';
file_put_contents( $dir . '/index.html', '<!doctype html><html><body>' . $html . '</body></html>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a fixture archive, removed below.
$files[] = 'index.html';
$harvest = ( new Asset_Harvester() )->from_zip( $dir, $files );
$local   = array_filter( (array) ( $harvest['rewrites'] ?? array() ), static fn( $to, $from ) => str_starts_with( (string) $from, 'img/' ) && $on_site( (string) $to ), ARRAY_FILTER_USE_BOTH );
$expect( 'an archive of 125 pictures has them all copied', 125 === count( $local ), count( $local ) );
$expect( '…and its picture of another site too', $on_site( (string) ( $harvest['rewrites'][ $base . 'remote.png' ] ?? '' ) ) && ! str_contains( (string) ( $harvest['texts']['index.html'] ?? '' ), $base . 'remote.png' ), array( 'asked' => $asked[ $base . 'remote.png' ] ?? 0 ) );

echo "\nAt most 120 files are asked of other sites in one read\n";
$before = count( $asked );
$code   = '';
for ( $i = 1; $i <= 125; $i++ ) {
	$code .= '<img src="' . $base . sprintf( 'many-%03d.png', $i ) . '" alt="">';
}
$harvest = ( new Asset_Harvester() )->from_text( $code );
$text    = (string) ( $harvest['texts']['pasted.tsx'] ?? '' );
$left    = array();
for ( $i = 1; $i <= 125; $i++ ) {
	if ( str_contains( $text, $base . sprintf( 'many-%03d.png', $i ) ) ) {
		$left[] = $i;
	}
}
$expect( '120 are asked for, each once', 120 === count( $asked ) - $before && array( 1 ) === array_values( array_unique( array_slice( $asked, $before ) ) ), count( $asked ) - $before );
$expect( '…and the 5 after them are left where they are', array( 121, 122, 123, 124, 125 ) === $left, $left );
$expect( 'a read starts its count again', $on_site( (string) ( ( new Asset_Harvester() )->from_text( '<img src="' . $base . 'next.png">' )['rewrites'][ $base . 'next.png' ] ?? '' ) ) );
$expect( 'nothing is asked of any other address', array() === $refused, $refused );

echo "\nThe import checks name what a page still loads from another site\n";
$key  = 'verify-remote-media-' . $tag;
$part = static function ( string $key, string $area, string $content ): int {
	$id = (int) wp_insert_post(
		array(
			'post_type'    => 'wp_template_part',
			'post_status'  => 'publish',
			'post_name'    => \DX_UI\Structures\Template_Part_Factory::slug( $area, $key ),
			'post_title'   => 'Remote media fixture ' . $area,
			'post_content' => $content,
		)
	);
	wp_set_post_terms( $id, get_stylesheet(), 'wp_theme' );

	return $id;
};
$img = static fn( string $src, string $extra = '' ): string => '<!-- wp:image --><figure class="wp-block-image"><img src="' . $src . '"' . $extra . ' alt=""/></figure><!-- /wp:image -->';
file_put_contents( $own, $png ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a fixture file, removed below.
file_put_contents( $sheet, '.hero{background:url("https://cdn.example.net/dxui-verify/bg.webp")}@font-face{font-family:F;src:url(https://fonts.example.com/f.woff2)}.own{background:url(' . trailingslashit( $uploads['baseurl'] ) . basename( $own ) . ')}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a fixture file, removed below.
$part( $key, 'header', '<!-- wp:paragraph --><p><a href="/">Home</a></p><!-- /wp:paragraph -->' . $img( 'https://cdn.example.net/dxui-verify/logo.svg' ) );
$part( $key, 'footer', '<!-- wp:paragraph --><p>© Fixture</p><!-- /wp:paragraph -->' . $img( trailingslashit( $uploads['baseurl'] ) . basename( $own ) ) );
$page = static fn( string $key, string $content, string $css ) => (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Remote media fixture',
		'post_content' => $content,
		'meta_input'   => array(
			'_wp_page_template'        => \DX_UI\Theme\Blank_Template::TEMPLATE,
			'_dx_ui_generated_page'    => '1',
			Page_Chrome::PART_KEY_META => $key,
			'_dx_ui_css_url'           => $css,
		),
	)
);
$old_address = 'https://old-address.example.com' . (string) wp_parse_url( trailingslashit( $uploads['baseurl'] ) . basename( $own ), PHP_URL_PATH );
$content     = $img( 'https://images.example.org/a/hero.jpg', ' srcset="https://images.example.org/a/hero.jpg 1x, https://images.example.org/a/hero-2x.jpg 2x"' )
	. $img( trailingslashit( $uploads['baseurl'] ) . basename( $own ) )
	. $img( $old_address )
	. $img( 'https://images.unsplash.com/photo-1?w=800' )
	. '<!-- wp:paragraph --><p><a href="https://example.com/brochure.jpg">Brochure</a></p><!-- /wp:paragraph -->'
	. '<!-- wp:html --><iframe src="https://www.youtube.com/embed/x" title="Video"></iframe><!-- /wp:html -->';
$page_id = $page( $key, $content, trailingslashit( $uploads['baseurl'] ) . basename( $sheet ) );
$audit   = ( new Import_Audit() )->page( $page_id );
$remote  = array_values( array_filter( $audit['findings'], static fn( $f ) => 'remote-media' === ( $f['check'] ?? '' ) ) );
$by      = array_column( $remote, null, 'where' );
$expect( 'one finding on the page, one in the header, none in the footer', array( 'page', 'header' ) === array_keys( $by ) && 2 === count( $remote ), $remote );
$expect( 'on the page: its two pictures and the background its stylesheet names, from their two sites', str_starts_with( (string) ( $by['page']['detail'] ?? '' ), '3 ' ) && str_contains( (string) ( $by['page']['detail'] ?? '' ), 'images.example.org' ) && str_contains( (string) ( $by['page']['detail'] ?? '' ), 'cdn.example.net' ), $by['page'] ?? array() );
$expect( '…and the first of them, so it can be found', 'https://images.example.org/a/hero.jpg' === ( $by['page']['snippet'] ?? '' ), $by['page']['snippet'] ?? '' );
$expect( 'not this site\'s pictures (under its address or an earlier one), a link, a font, an address without a file type or a frame', ! str_contains( wp_json_encode( $remote ), 'old-address' ) && ! str_contains( wp_json_encode( $remote ), 'unsplash' ) && ! str_contains( wp_json_encode( $remote ), 'youtube' ) && ! str_contains( wp_json_encode( $remote ), 'fonts.example.com' ) && ! str_contains( wp_json_encode( $remote ), 'brochure' ) );
$expect( 'in the header: its logo', str_starts_with( (string) ( $by['header']['detail'] ?? '' ), '1 ' ) && 'https://cdn.example.net/dxui-verify/logo.svg' === ( $by['header']['snippet'] ?? '' ), $by['header'] ?? array() );
$expect( 'each says what to do, where it is done', Import_Audit::fix( 'remote-media', 'page' ) === ( $by['page']['fix'] ?? '' ) && Import_Audit::fix( 'remote-media', 'header' ) === ( $by['header']['fix'] ?? '' ) && '' !== ( $by['page']['fix'] ?? '' ) && ( $by['page']['fix'] ?? '' ) !== ( $by['header']['fix'] ?? '' ) );
$expect( 'the page is not called fine, and the checks count this one', false === $audit['ok'] && 9 === $audit['checked'], array( $audit['ok'], $audit['checked'] ) );
// A page with this site's pictures alone, and a header and footer of its own.
$clean_key = 'verify-remote-media-clean-' . $tag;
$part( $clean_key, 'header', '<!-- wp:paragraph --><p><a href="/">Home</a></p><!-- /wp:paragraph -->' );
$part( $clean_key, 'footer', '<!-- wp:paragraph --><p>© Fixture</p><!-- /wp:paragraph -->' );
$clean = $page( $clean_key, $img( trailingslashit( $uploads['baseurl'] ) . basename( $own ) ) . $img( $old_address ), '' );
$found = array_values( array_filter( ( new Import_Audit() )->page( $clean )['findings'], static fn( $f ) => 'remote-media' === ( $f['check'] ?? '' ) ) );
$expect( 'a page with this site\'s pictures alone has nothing of the kind', array() === $found, $found );

printf( "\n%d passed, %d failed\n", $pass, $fail ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
if ( $fail > 0 ) {
	exit( 1 );
}
