<?php
/**
 * The import checks, the coverage report and the design's document read the header and footer a page is drawn with, not only its
 * content, and the document reads what a design does from the pages as saved.
 *
 *   wp eval-file bin/verify-audit-chrome.php
 *
 * A design's page stores its body sections; the DX template draws its header and footer around them (Page_Chrome::added()).
 * Import_Audit and Design_Coverage read the content and the template parts it referenced, so a header logo with no picture
 * passed the checks, and a logo that was there was reported missing ("images 0 / 2"). Here: a page of a design whose header
 * logo has no src is reported; with its src it passes; on a re-import that installs its header and footer, while Menus and
 * Widgets still hold the previous import's, the checks read the parts this import saved; the coverage report counts the header and footer's pictures; the
 * document built again from a snapshot (whose markup lacks the marks saving writes) reads the states of the saved page and of its
 * footer, once each, and a route the import made no page of as the compiler made it; a site
 * header or footer block is drawn for the page instead of read as markup; a part that is only a file of the theme is not
 * reported missing, and one that is nowhere still is. Fixture pages and parts are removed when the suite ends, however it ends.
 *
 * @package DX_UI
 */

use DX_UI\Chrome\Page_Chrome;
use DX_UI\Verification\Design_Coverage;
use DX_UI\Verification\Import_Audit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$fail   = 0;
$pass   = 0;
$expect = static function ( string $what, bool $ok, $detail = '' ) use ( &$fail, &$pass ): void {
	if ( $ok ) {
		++$pass;
		echo '  ok    ' . $what . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
	} else {
		++$fail;
		echo '  FAIL  ' . $what . ( $detail !== '' ? '  — ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) : '' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
	}
};

$posts = array();
// The theme a fixture part is left from: a term of wp_theme this suite makes, removed with the parts unless it was there.
$old_theme_was = (bool) term_exists( 'a-previous-theme', 'wp_theme' );
register_shutdown_function(
	static function () use ( &$posts, $old_theme_was ): void {
		foreach ( $posts as $id ) {
			wp_delete_post( $id, true );
		}
		$term = get_term_by( 'name', 'a-previous-theme', 'wp_theme' );
		if ( ! $old_theme_was && $term instanceof WP_Term ) {
			wp_delete_term( $term->term_id, 'wp_theme' );
		}
	}
);

$key  = 'verify-audit-chrome-' . strtolower( wp_generate_password( 6, false, false ) );
// A part as Template_Part_Factory saves one: published, for the active theme (core draws no other).
$part = static function ( string $area, string $content, string $slug = '', string $status = 'publish', string $theme = '' ) use ( &$posts, $key ): int {
	$id      = (int) wp_insert_post(
		array(
			'post_type'    => 'wp_template_part',
			'post_status'  => $status,
			'post_name'    => $slug !== '' ? $slug : \DX_UI\Structures\Template_Part_Factory::slug( $area, $key ),
			'post_title'   => 'Audit chrome fixture ' . $area,
			'post_content' => $content,
		)
	);
	wp_set_post_terms( $id, $theme !== '' ? $theme : get_stylesheet(), 'wp_theme' );
	$posts[] = $id;

	return $id;
};
$logo   = static fn( string $src ): string => '<!-- wp:html --><a href="/"><img' . ( $src !== '' ? ' src="' . $src . '"' : '' ) . ' alt="Logo"/></a><!-- /wp:html -->';
// A state as saving writes it (Behaviour_Reader reads it back): a trigger and the panel it opens.
$state  = static fn( string $name ): string => '<!-- wp:html --><button class="dxui-toggle-' . $name . '" aria-expanded="false">Open</button><div class="dxui-on-' . $name . '">Panel</div><!-- /wp:html -->';
$header = $part( 'header', $logo( '' ) );
$part( 'footer', $logo( 'https://example.test/footer-logo.png' ) . $state( 'menuOpen' ) );

// A design's page as an import makes it: on the DX template, its body only, its parts named by its key.
$body    = '<!-- wp:paragraph --><p>Body of the page.</p><!-- /wp:paragraph -->' . $state( 'faqOpen' );
$page_id = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Audit chrome fixture',
		'post_content' => $body,
		'meta_input'   => array(
			'_wp_page_template'          => \DX_UI\Theme\Blank_Template::TEMPLATE,
			'_dx_ui_generated_page'      => '1',
			Page_Chrome::PART_KEY_META => $key,
		),
	)
);
$posts[] = $page_id;

echo "The header and footer a page is drawn with\n";
$around = Page_Chrome::as_read( $page_id, $body );
$expect( 'are its own template parts, read as markup', str_contains( $around['markup'], 'dxui-header-' . $key ) && str_contains( $around['markup'], 'dxui-footer-' . $key ), $around );
$expect( '…and none of it is in the page\'s content', ! str_contains( $body, '<img' ) );
// An import saves its pages, then installs their header and footer into Menus and Widgets, then checks and documents them, in
// one request: what a page is drawn with is read again, not taken from what the request cached before.
Page_Chrome::added( $page_id, $body );
update_post_meta( $page_id, Page_Chrome::PART_KEY_META, $key . '-elsewhere' );
$expect( '…read afresh when it changed earlier in the same request', Page_Chrome::as_read( $page_id, $body ) === array( 'markup' => '', 'rendered' => '' ), Page_Chrome::as_read( $page_id, $body ) );
update_post_meta( $page_id, Page_Chrome::PART_KEY_META, $key );
$expect( '…and again when it changes back', str_contains( Page_Chrome::as_read( $page_id, $body )['markup'], 'dxui-header-' . $key ) );

echo "\nThe import checks\n";
$audit  = ( new Import_Audit() )->page( $page_id );
$images = array_values( array_filter( $audit['findings'], static fn( $f ) => $f['check'] === 'image-sources' ) );
$expect( 'report the header logo with no picture', count( $images ) === 1 && str_starts_with( $images[0]['detail'], '1 ' ), $audit['findings'] );
wp_update_post(
	array(
		'ID'           => $header,
		'post_content' => $logo( 'https://example.test/header-logo.png' ),
	)
);
$audit = ( new Import_Audit() )->page( $page_id );
// The fixture is no real conversion (one paragraph, no stylesheet): only the image check is this suite's.
$expect( '…and not once it has one', array_filter( $audit['findings'], static fn( $f ) => $f['check'] === 'image-sources' ) === array(), $audit['findings'] );

echo "\nA re-import that installs its header and footer\n";
// Its pages are checked before its header and footer go into Menus and Widgets, which still hold the previous import's: the checks
// read the parts this import saved. Here: the page's design has a header and footer installed, and a new import's header logo has
// no picture.
$scoped_option = \DX_UI\Chrome\Header_Template::SCOPE_OPTION . $page_id;
$footer_before = get_option( \DX_UI\Chrome\Footer_Template::OPTION, null );
$put_back      = static function () use ( $scoped_option, $footer_before ): void {
	delete_option( $scoped_option );
	null === $footer_before ? delete_option( \DX_UI\Chrome\Footer_Template::OPTION ) : update_option( \DX_UI\Chrome\Footer_Template::OPTION, $footer_before );
};
register_shutdown_function( $put_back );
$footer_part = (int) ( get_posts(
	array(
		'post_type'   => 'wp_template_part',
		'name'        => \DX_UI\Structures\Template_Part_Factory::slug( 'footer', $key ),
		'post_status' => 'any',
		'fields'      => 'ids',
	)
)[0] ?? 0 );
update_post_meta( $page_id, Page_Chrome::MODE_META, \DX_UI\Chrome\Chrome_Choice::INSTALL );
update_option(
	$scoped_option,
	array(
		'markup'  => '<header><a href="/"><img src="https://example.test/previous-logo.png" alt="Previous logo"/></a></header>',
		'version' => \DX_UI\Chrome\Header_Template::VERSION,
		'source'  => array( 'scope_id' => $page_id ),
	)
);
update_option(
	\DX_UI\Chrome\Footer_Template::OPTION,
	array(
		'template' => '<footer>Previous footer</footer>',
		'slots'    => array(),
		'scope'    => $page_id,
		'page_id'  => $page_id,
	)
);
wp_update_post(
	array(
		'ID'           => $header,
		'post_content' => $logo( '' ),
	)
);
// New content: what the page is drawn with is not taken from what this request cached for the old one.
$again = $body . '<!-- wp:paragraph --><p>Imported again.</p><!-- /wp:paragraph -->';
wp_update_post(
	array(
		'ID'           => $page_id,
		'post_content' => $again,
	)
);
$drawn = Page_Chrome::added( $page_id, $again );
$expect( 'the page is drawn with the installed header and footer (as on a re-import)', $drawn['header'] === \DX_UI\Chrome\Site_Header_Block::MARKUP && $drawn['footer'] === \DX_UI\Chrome\Site_Footer_Block::MARKUP, $drawn );
$parts   = array(
	'header' => $header,
	'footer' => $footer_part,
);
$pending = method_exists( Page_Chrome::class, 'with_parts' );
$read    = $pending ? Page_Chrome::with_parts( $parts, static fn() => Page_Chrome::as_read( $page_id, $again ) ) : Page_Chrome::as_read( $page_id, $again );
$expect( 'the checks read the header and footer this import saved', str_contains( $read['markup'], 'dxui-header-' . $key ) && str_contains( $read['markup'], 'dxui-footer-' . $key ), $read['markup'] );
$audit  = $pending ? Page_Chrome::with_parts( $parts, static fn() => ( new Import_Audit() )->page( $page_id ) ) : ( new Import_Audit() )->page( $page_id );
$images = array_values( array_filter( $audit['findings'], static fn( $f ) => $f['check'] === 'image-sources' ) );
$expect( '…so the audit reports this import\'s header logo with no picture', count( $images ) === 1, $audit['findings'] );
$expect( '…and nothing else reads them: the page is still drawn with the installed ones', ! str_contains( Page_Chrome::as_read( $page_id, $again )['markup'], 'dxui-header-' . $key ) );
$expect( 'an import that made no header leaves the installed one to be read', ! $pending || ! str_contains( Page_Chrome::with_parts( array( 'footer' => $footer_part ), static fn() => Page_Chrome::as_read( $page_id, $again ) )['markup'], 'dxui-header-' . $key ) );

// The design's document reads the header and footer each page is drawn with: pages that share them are drawn once (a crawl of a
// hundred pages drew its site header and footer a hundred times). Three pages of the design, and its Home, in another scope.
$routes = array();
$extra  = array();
foreach ( array( 'a', 'b', 'c' ) as $n ) {
	$slug     = 'audit-chrome-' . $key . '-' . $n;
	$extra[]  = (int) wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Audit chrome route ' . $n,
			'post_name'    => $slug,
			'post_content' => $body,
			'meta_input'   => array(
				'_wp_page_template'                    => \DX_UI\Theme\Blank_Template::TEMPLATE,
				'_dx_ui_generated_page'                => '1',
				\DX_UI\Structures\Page_Scope::META => $page_id,
				Page_Chrome::PART_KEY_META             => $key,
			),
		)
	);
	$posts[]  = end( $extra );
	$routes[] = array(
		'slug'             => '/' . $slug,
		'title'            => 'Route ' . $n,
		'gutenberg_markup' => $body,
	);
}
$draws  = array(
	'header' => 0,
	'footer' => 0,
);
$count  = static function ( string $area ) use ( &$draws ): callable {
	return static function ( $html ) use ( $area, &$draws ) {
		++$draws[ $area ];
		return $html;
	};
};
$header_count = $count( 'header' );
$footer_count = $count( 'footer' );
add_filter( 'render_block_dx-ui/site-header', $header_count );
add_filter( 'render_block_dx-ui/site-footer', $footer_count );
DX_UI\Design\Document_Builder::from_result(
	array(
		'slug'             => '/',
		'block_title'      => 'Audit chrome fixture',
		'gutenberg_markup' => $body,
		'pages'            => $routes,
	),
	array(
		'page_id'        => $page_id,
		'extra_page_ids' => $extra,
	)
);
remove_filter( 'render_block_dx-ui/site-header', $header_count );
remove_filter( 'render_block_dx-ui/site-footer', $footer_count );
// Three each: once for the three pages that share them, once for the Home (another scope), once for the Home's coverage report.
$expect( 'the document draws the site header and footer once for the three pages that share them (3 each, not 5)', $draws === array( 'header' => 3, 'footer' => 3 ), $draws );
$put_back();
delete_post_meta( $page_id, Page_Chrome::MODE_META );
wp_update_post(
	array(
		'ID'           => $header,
		'post_content' => $logo( 'https://example.test/header-logo.png' ),
	)
);

echo "\nThe coverage report\n";
$coverage = ( new Design_Coverage() )->measure( array( 'source_html' => '<header><img src="a.png"></header><main><p>Body</p></main><footer><img src="b.png"></footer>' ), $page_id );
$row      = array_values( array_filter( $coverage['rows'], static fn( $r ) => $r['dimension'] === 'images' ) )[0] ?? array();
$expect( 'counts the pictures of the header and footer: none short', ( $row['page'] ?? null ) === 2 && ( $row['source'] ?? null ) === 2 && empty( $row['short'] ), $row );

echo "\nThe design's document, built again from its snapshot\n";
// What a conversion snapshot keeps: the compiler's markup, without the marks saving writes; and a route the import made no page of.
$result = array(
	'slug'             => '/',
	'block_title'      => 'Audit chrome fixture',
	'gutenberg_markup' => '<!-- wp:paragraph --><p>Body of the page.</p><!-- /wp:paragraph -->',
	'pages'            => array(
		array(
			'slug'             => '/elsewhere',
			'title'            => 'Elsewhere',
			'gutenberg_markup' => '<!-- wp:html --><div class="dxui-reveal">Fades in</div><!-- /wp:html -->',
		),
	),
);
$doc    = DX_UI\Design\Document_Builder::from_result( $result, array( 'page_id' => $page_id ) )->to_array();
$states = array_column( array_filter( $doc['behaviours'], static fn( $b ) => $b['kind'] === 'state' ), 'name' );
$reveal = array_values( array_filter( $doc['behaviours'], static fn( $b ) => $b['kind'] === 'reveal' ) );
$expect( 'reads a state from the saved page, not from the compiler\'s markup', in_array( 'faqOpen', $states, true ), $doc['behaviours'] );
$expect( '…and one from the footer the page is drawn with', in_array( 'menuOpen', $states, true ), $states );
$expect( '…each once', count( $states ) === count( array_unique( $states ) ) && count( $states ) === 2, $states );
$expect( 'a route the import made no page of is read as the compiler made it', ( $reveal[0]['count'] ?? 0 ) === 1, $reveal );

echo "\nAreas as a check reads them\n";
$read = Page_Chrome::readable(
	array(
		'header' => \DX_UI\Chrome\Site_Header_Block::MARKUP,
		'footer' => '<!-- wp:template-part {"slug":"dxui-footer-' . $key . '"} /-->',
	),
	$page_id
);
$expect( 'a site header block is drawn for the page, not read as markup', ! str_contains( $read['markup'], 'dx-ui/site-header' ), $read['markup'] );
$expect( '…and a part reference stays markup for the reader to resolve', str_contains( $read['markup'], 'dxui-footer-' . $key ) );
$expect( 'a page that is not a design\'s is drawn with nothing of the plugin\'s', Page_Chrome::as_read( 0, $body ) === array( 'markup' => '', 'rendered' => '' ) );

echo "\nParts the page references\n";
$file_slug = '';
foreach ( get_block_templates( array(), 'wp_template_part' ) as $template ) {
	if ( $template->source === 'theme' ) {
		$file_slug = $template->slug;
		break;
	}
}
$with_part = static function ( string $slug, string $theme = '' ) use ( $page_id, $body ): array {
	wp_update_post(
		array(
			'ID'           => $page_id,
			'post_content' => $body . '<!-- wp:template-part ' . wp_json_encode( array_filter( array( 'slug' => $slug, 'theme' => $theme ) ) ) . ' /-->',
		)
	);

	return array_values( array_filter( ( new Import_Audit() )->page( $page_id )['findings'], static fn( $f ) => $f['check'] === 'template-parts' ) );
};
if ( $file_slug === '' ) {
	echo "  skip  the active theme has no part of its own as a file\n";
} else {
	$expect( "a part that is a file of the theme (\"$file_slug\") is not reported missing", $with_part( $file_slug ) === array() );
}
$expect( 'a part that is nowhere is', count( $with_part( 'dxui-header-' . $key . '-gone' ) ) === 1 );
// As core draws a reference (wp-includes/blocks/template-part.php): only the active theme's published part, or its file.
$expect( 'a published part of the active theme is read', $with_part( 'dxui-header-' . $key ) === array() );
$part( 'header', $logo( '' ), 'dxui-header-' . $key . '-draft', 'draft' );
$expect( 'a draft of that name is not: core draws nothing for it', count( $with_part( 'dxui-header-' . $key . '-draft' ) ) === 1 );
$part( 'header', $logo( '' ), 'dxui-header-' . $key . '-old-theme', 'publish', 'a-previous-theme' );
$expect( 'nor a part left from a previous theme', count( $with_part( 'dxui-header-' . $key . '-old-theme' ) ) === 1 );
$expect( 'nor a reference that names another theme, though the active one has the part', count( $with_part( 'dxui-header-' . $key, 'a-previous-theme' ) ) === 1 );
wp_update_post(
	array(
		'ID'           => $page_id,
		'post_content' => $body,
	)
);

echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
if ( $fail > 0 ) {
	exit( 1 );
}
