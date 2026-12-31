<?php
/**
 * A design's list of article cards, with the blog set to dynamic, becomes a Query Loop drawn like its cards, and nothing is
 * written to the site.
 *
 *   wp eval-file bin/verify-blog-loop.php
 *
 * The Convert step (before anything is imported) published a post for every card, its body the card's "Article · 5 min read"
 * line, made a "DX Articles" category for them and downloaded each card's picture; a wizard left there left them all. The loop
 * it built was one design's: its classes (text-ara-green, bg-ara-tint…), "Read article →", queryId 21 and a grid class of its own,
 * whatever the cards looked like. Blog_Hydrator now writes nothing: the loop lists the site's latest posts, and its post template
 * is built from the design's first card, each piece with the classes the design gave it.
 *
 * Writes two posts (and an image record) to draw the loop with and removes them (bin/verify-cleanup.php); HTTP is answered here
 * (pre_http_request), so nothing is fetched.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Blog_Hydrator;
use DX_UI\Compiler\Dynamic_Rewriter;
use DX_UI\Compiler\Rewrite_Policy;
use DX_UI\Compiler\Source_Compiler;
use DX_UI\Connectors\Lovable_Connector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require DX_UI_DIR . 'bin/verify-cleanup.php';
$dxui_snapshot = dxui_verify_snapshot();
$terms_before  = get_terms(
	array(
		'taxonomy'   => 'category',
		'hide_empty' => false,
		'fields'     => 'ids',
	)
);
$terms_before  = is_array( $terms_before ) ? array_map( 'intval', $terms_before ) : array();
register_shutdown_function(
	static function () use ( $dxui_snapshot, $terms_before ): void {
		dxui_verify_cleanup( $dxui_snapshot );
		// A category the code under test made (the old code made one) goes too.
		$now = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		foreach ( is_array( $now ) ? array_diff( array_map( 'intval', $now ), $terms_before ) : array() as $term ) {
			wp_delete_term( (int) $term, 'category' );
		}
	}
);

$http = 0;
add_filter(
	'pre_http_request',
	static function () use ( &$http ) {
		++$http;
		return new WP_Error( 'dxui_verify_offline', 'No requests in this check.' );
	},
	1
);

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

// The hydrator as the rewriter and the compiler call it; the old one answered an array.
$hydrate = static function ( string $markup, bool $whole ): string {
	try {
		$out = ( new Blog_Hydrator() )->hydrate( $markup, $whole );
	} catch ( Throwable $e ) {
		return 'ERROR ' . $e->getMessage();
	}

	return is_array( $out ) ? (string) ( $out['markup'] ?? '' ) : (string) $out;
};
$island  = static fn( string $html ): string => "<!-- wp:html -->\n{$html}\n<!-- /wp:html -->";
$card    = static fn( string $title ): string => '<a href="/blog/' . sanitize_title( $title ) . '" class="group card rounded-xl"><div class="pic relative aspect-[16/10] overflow-hidden"><img src="https://example.test/' . sanitize_title( $title ) . '.jpg" alt="" class="h-full w-full object-cover"></div><div class="body p-5"><span class="meta text-xs">Article · 5 min read</span><h3 class="title font-bold"><span>' . $title . '</span></h3><p class="ex text-sm">A short summary of this article, long enough to read as its excerpt.</p><span class="cta font-semibold">Weiterlesen</span><svg class="arrow" viewBox="0 0 8 8"><path d="M0 0h8"/></svg></div></a>';
$grid    = static fn( int $n ): string => '<div class="grid md:grid-cols-3 gap-6">' . implode( '', array_map( $card, array_slice( array( 'Ten tips', 'Storm season', 'Insurance claims' ), 0, $n ) ) ) . '</div>';
$counts  = static function () use ( &$http ): array {
	global $wpdb;
	$terms = wp_count_terms(
		array(
			'taxonomy'   => 'category',
			'hide_empty' => false,
		)
	);

	return array(
		'posts' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		'terms' => is_numeric( $terms ) ? (int) $terms : -1,
		'http'  => $http,
	);
};
$find    = static function ( array $blocks, string $name ) use ( &$find ): ?array {
	foreach ( $blocks as $b ) {
		if ( $name === $b['blockName'] ) {
			return $b;
		}
		$in = $find( $b['innerBlocks'], $name );
		if ( null !== $in ) {
			return $in;
		}
	}
	return null;
};
$classes = static function ( string $markup ): array {
	preg_match_all( '/"className":"([^"]*)"/', $markup, $m );
	return array_values( array_unique( preg_split( '/\s+/', implode( ' ', array_map( static fn( string $c ): string => (string) json_decode( '"' . $c . '"' ), $m[1] ) ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() ) );
};

echo "A list of article cards becomes a Query Loop drawn like its first card\n";
$html   = '<section class="news"><h2 class="heading">From our team</h2>' . $grid( 3 ) . '<p class="after">All articles</p></section>';
$before = $counts();
$out    = $hydrate( $island( $html ), true );
$after  = $counts();
$blocks = parse_blocks( $out );
$top    = array_values( array_filter( $blocks, static fn( array $b ): bool => null !== $b['blockName'] ) );
$names  = array_values( array_filter( array_map( static fn( array $b ): ?string => $b['blockName'], $top[0]['innerBlocks'] ?? array() ) ) );
$expect( 'the element around the list is a group of its tag and class, holding the loop between the pieces beside the list', 1 === count( $top ) && 'core/group' === $top[0]['blockName'] && array( 'tagName' => 'section', 'className' => 'news' ) === $top[0]['attrs'] && array( 'dx-ui/html', 'core/query', 'dx-ui/html' ) === $names, array( $top[0]['attrs'] ?? null, $names ) );
$expect( 'it lists as many of the site\'s latest posts as the design had cards, in no category of its own', str_contains( $out, '"perPage":3' ) && str_contains( $out, '"orderBy":"date"' ) && ! str_contains( $out, 'taxQuery' ) && ! str_contains( $out, '"inherit":true' ), $out );
$expect( 'the posts are laid out by the list\'s own class', str_contains( $out, '<!-- wp:post-template {"className":"grid md:grid-cols-3 gap-6","layout":{"type":"default"}} -->' ), $out );
$expect( 'each post is an article with the card\'s class', str_contains( $out, '<!-- wp:group {"tagName":"article","className":"group card rounded-xl"} -->' . "\n" . '<article class="wp-block-group group card rounded-xl">' ), $out );
$expect( 'the card\'s picture is the featured image, in the box the picture had, filling it', str_contains( $out, '<!-- wp:post-featured-image {"isLink":true,"height":"100%","scale":"cover","className":"pic relative aspect-[16/10] overflow-hidden"} /-->' ), $out );
$expect( 'the line above the heading (a reading time) is the date, with its class', str_contains( $out, '<!-- wp:post-date {"className":"meta text-xs"} /-->' ), $out );
$expect( 'the heading is the title, at its level, with its class', str_contains( $out, '<!-- wp:post-title {"level":3,"isLink":true,"className":"title font-bold"} /-->' ), $out );
$expect( 'the text below it is the excerpt, with its class', str_contains( $out, '<!-- wp:post-excerpt {"className":"ex text-sm"} /-->' ), $out );
$expect( 'the call to action is a link to the post, in the card\'s own words and class', str_contains( $out, '<!-- wp:read-more {"content":"Weiterlesen","className":"cta font-semibold"} /-->' ), $out );
$expect( 'a site with no posts shows that, where the cards were', str_contains( $out, '<!-- wp:query-no-results -->' ) && str_contains( $out, 'No posts yet.' ), $out );
$foreign = array_values( array_filter( $classes( $out ), static fn( string $c ): bool => ! preg_match( '/(?:^|[\s"])' . preg_quote( $c, '/' ) . '(?=[\s"])/', $html ) ) );
$expect( 'every class it writes is one of the design\'s (none of another design: ara-*, mc-track)', array() === $foreign && ! str_contains( $out, 'ara-' ) && ! str_contains( $out, 'mc-track' ) && ! str_contains( $out, 'Read article' ), $foreign );
preg_match_all( DX_UI\Compiler\Design_Html::raw_block_pattern(), $out, $raw );
$expect( 'the pieces beside the list are as the design wrote them, byte for byte, and each is whole HTML (the editor checks each piece on its own)', array( '<h2 class="heading">From our team</h2>', '<p class="after">All articles</p>' ) === $raw[1] && str_contains( $out, '<section class="wp-block-group news">' ), $raw[1] );
$expect( 'the result reads back as the same blocks (serialize_blocks(parse_blocks()))', serialize_blocks( $blocks ) === $out );
$expect( 'nothing was written to the site and nothing fetched: no post, category or picture', $before === $after, array( $before, $after ) );

echo "\nThe pieces of a card\n";
$label = str_replace( 'Article · 5 min read', 'Water damage', $html );
$out   = $hydrate( $island( $label ), true );
$expect( 'a label above the heading (no number in it) is the post\'s category', str_contains( $out, '<!-- wp:post-terms {"term":"category","className":"meta text-xs"} /-->' ), $out );
$arrow = str_replace( '<span class="cta font-semibold">Weiterlesen</span><svg class="arrow" viewBox="0 0 8 8"><path d="M0 0h8"/></svg>', '<span class="cta">Read the story →</span><span class="tag">Featured</span>', $html );
$out   = $hydrate( $island( $arrow ), true );
$expect( 'an arrow marks the call to action even when it is not the last words of the card; a word after it is the article\'s own and is left out', str_contains( $out, '"content":"Read the story →"' ) && ! str_contains( $out, 'Featured' ), $out );
$quoted = str_replace( 'class="group card rounded-xl"', 'class="group card x--y [&amp;_img]:scale-105"', $html );
$out    = $hydrate( $island( $quoted ), true );
$query  = $find( parse_blocks( $out ), 'core/query' );
$expect( 'a class with "--" or "&" goes into the block comment encoded and reads back the same', str_contains( $out, '<article class="wp-block-group group card x--y [&amp;_img]:scale-105">' ) && serialize_blocks( parse_blocks( $out ) ) === $out && 'group card x--y [&_img]:scale-105' === ( $query['innerBlocks'][0]['innerBlocks'][0]['attrs']['className'] ?? '' ), $query['innerBlocks'][0]['innerBlocks'][0]['attrs'] ?? $out );

echo "\nThe elements around the list\n";
$out = $hydrate( $island( str_replace( '<section class="news">', '<section id="blog" class="news">', $html ) ), true );
$expect( 'an id on one is the group\'s anchor, written on the element', str_contains( $out, '<!-- wp:group {"tagName":"section","anchor":"blog","className":"news"} -->' . "\n" . '<section id="blog" class="wp-block-group news">' ) && serialize_blocks( parse_blocks( $out ) ) === $out, $out );
$styled = str_replace( '<section class="news">', '<section class="news" style="background:#eee" data-reveal="up">', $html );
$out    = $hydrate( $island( $styled ), true );
preg_match_all( DX_UI\Compiler\Design_Html::raw_block_pattern(), $out, $raw );
$expect( 'one a group cannot be written as without losing something (a style, data) is kept as written, the HTML cut at the loop', 2 === count( $raw[1] ) && str_starts_with( $raw[1][0], '<section class="news" style="background:#eee" data-reveal="up"><h2' ) && str_ends_with( $raw[1][1], '</section>' ) && null !== $find( parse_blocks( $out ), 'core/query' ), $out );
$keyed = str_replace( '<div class="grid md:grid-cols-3 gap-6">', '<div id="posts" class="grid md:grid-cols-3 gap-6">', $html );
$expect( 'a list with more on it than its class (an id the loop cannot carry) stays the design\'s cards', $island( $keyed ) === $hydrate( $island( $keyed ), true ) );

echo "\nThe same list, the same loop\n";
$one = $hydrate( $island( $html ), true );
$two = $hydrate( $island( $html ), true );
preg_match( '/"queryId":(\d+)/', $one, $a );
preg_match( '/"queryId":(\d+)/', $hydrate( $island( str_replace( 'Ten tips', 'Other tips', $html ) ), true ), $b );
$expect( 'compiled twice, it is the same markup, with the same queryId', $one === $two && isset( $a[1] ), $a[1] ?? '' );
$expect( 'another list has another queryId (two loops on one page page apart)', isset( $a[1], $b[1] ) && $a[1] !== $b[1], array( $a[1] ?? '', $b[1] ?? '' ) );

echo "\nWhat is left as the design wrote it\n";
$expect( 'one card is not a list', $island( '<section>' . $grid( 1 ) . '</section>' ) === $hydrate( $island( '<section>' . $grid( 1 ) . '</section>' ), true ) );
$mixed = '<section><div class="grid">' . $card( 'One' ) . $card( 'Two' ) . '<div class="promo"><p>Subscribe</p></div></div></section>';
$expect( 'a list with something else among its cards is left whole', $island( $mixed ) === $hydrate( $island( $mixed ), true ) );
$no_heading = '<section><div class="grid"><a href="/a" class="c"><p>One</p></a><a href="/b" class="c"><p>Two</p></a></div></section>';
$expect( 'links without a heading are not articles', $island( $no_heading ) === $hydrate( $island( $no_heading ), true ) );
$expect( 'a section that is not a blog and has no heading naming articles is left alone', $island( $html ) === $hydrate( $island( $html ), false ) );
$services = '<section class="services"><div class="grid">' . $card( 'Roofing' ) . $card( 'Siding' ) . '</div></section><section class="news"><h2>Latest from the blog</h2>' . $grid( 2 ) . '</section>';
$out      = $hydrate( $island( $services ), false );
$expect( 'under a heading naming articles, the list after it is the one, not a list of services before it', str_contains( $out, '"perPage":2' ) && str_contains( $out, 'Roofing' ) && str_contains( $out, 'Siding' ) && ! str_contains( $out, 'Ten tips' ), $out );
$tree = '<!-- wp:group {"className":"news"} --><div class="wp-block-group news">' . $grid( 2 ) . '<!-- wp:navigation /--></div><!-- /wp:group -->';
$expect( 'a block tree with a self-closing block in it (it has no HTML to keep) is left alone', $tree === $hydrate( $tree, true ) );

echo "\nThrough the rewriter and the compiler, with the blog set to dynamic\n";
$before    = $counts();
$structure = ( new Dynamic_Rewriter( Rewrite_Policy::dynamic() ) )->rewrite(
	array(
		'type'             => 'blog',
		'title'            => 'Blog',
		'gutenberg_markup' => $island( $html ),
	)
);
$markup    = (string) ( $structure['gutenberg_markup'] ?? '' );
$expect( 'a structure typed blog becomes the loop, whatever its heading says', str_contains( $markup, '<!-- wp:query' ) && str_contains( $markup, 'wp:post-title' ), $markup );
$again = ( new Dynamic_Rewriter( Rewrite_Policy::dynamic() ) )->rewrite( $structure );
$expect( 'the save rewrites it again and leaves it as it is', $markup === (string) ( $again['gutenberg_markup'] ?? '' ) );
$cards_jsx = implode(
	'',
	array_map(
		static fn( string $t ): string => '<a href="/blog/' . sanitize_title( $t ) . '" className="group card"><img src="https://example.test/' . sanitize_title( $t ) . '.jpg" alt="" className="h-full w-full object-cover" /><span className="meta">Article · 5 min read</span><h3 className="title">' . $t . '</h3><p className="ex">A short summary of this article, long enough to read as its excerpt.</p><span className="cta">Read →</span></a>',
		array( 'Ten tips', 'Storm season', 'Insurance claims' )
	)
);
$code      = "export default function Page() {\n  return (\n    <main>\n      <section className=\"hero\"><h1>Welcome</h1><p>We fix homes.</p></section>\n      <section className=\"news\"><h2>Latest from the blog</h2><div className=\"grid md:grid-cols-3 gap-6\">{$cards_jsx}</div></section>\n    </main>\n  );\n}\n";
$source    = ( new Lovable_Connector() )->from_code( $code, '', 'Blog loop check' );
$result    = is_wp_error( $source ) ? array() : ( new Source_Compiler( Rewrite_Policy::dynamic() ) )->compile( $source );
$blog      = array_values( array_filter( (array) ( $result['structures'] ?? array() ), static fn( $s ): bool => is_array( $s ) && str_contains( (string) ( $s['gutenberg_markup'] ?? '' ), '<!-- wp:query' ) ) );
$after     = $counts();
$expect( 'the compiler turns the cards under "Latest from the blog" into the loop', isset( $blog[0] ) && 'blog' === ( $blog[0]['type'] ?? '' ) && str_contains( (string) ( $result['gutenberg_markup'] ?? '' ), '<!-- wp:query' ) && str_contains( (string) $blog[0]['gutenberg_markup'], '"content":"Read →"' ), $blog[0]['gutenberg_markup'] ?? array_column( (array) ( $result['structures'] ?? array() ), 'type' ) );
$expect( 'its answer names no posts it made', ! array_key_exists( 'seeded_posts', $result ), array_keys( $result ) );
$expect( 'the rewriter and the compile wrote nothing to the site and fetched nothing', $before === $after, array( $before, $after ) );
$copy = is_wp_error( $source ) ? array() : ( new Source_Compiler( Rewrite_Policy::fidelity() ) )->compile( $source );
$expect( 'with the blog kept as the design (the default), the cards stay cards', array() !== $copy && ! str_contains( (string) ( $copy['gutenberg_markup'] ?? '' ), '<!-- wp:query' ) && str_contains( (string) ( $copy['gutenberg_markup'] ?? '' ), 'Storm season' ) );

echo "\nThe loop drawn\n";
$loop  = static function ( string $markup ): string {
	$at = strpos( $markup, '<!-- wp:query' );
	$to = strpos( $markup, '<!-- /wp:query -->' );
	return false === $at || false === $to ? '' : substr( $markup, $at, $to + strlen( '<!-- /wp:query -->' ) - $at );
};
$block = $loop( $hydrate( $island( '<section>' . $grid( 2 ) . '</section>' ), true ) );
$now   = time();
$ids   = array();
foreach ( array( 'Verify loop newer', 'Verify loop older' ) as $k => $title ) {
	$ids[] = (int) wp_insert_post(
		array(
			'post_title'   => $title,
			'post_status'  => 'publish',
			'post_excerpt' => 'Excerpt of ' . $title,
			'post_date'    => wp_date( 'Y-m-d H:i:s', $now - 60 * ( $k + 1 ) ),
		)
	);
}
$image = wp_insert_attachment(
	array(
		'post_title'     => 'Verify loop picture',
		'post_mime_type' => 'image/jpeg',
		'post_status'    => 'inherit',
	),
	'dxui-verify-loop.jpg',
	$ids[0]
);
if ( $image > 0 ) {
	set_post_thumbnail( $ids[0], $image );
}
// The loop lists the two posts made here, of all the site's: a fresh site's first post can be newer than they are (CI makes the
// site moments before the suites run), and which posts the site has is not what is checked. Newest first is.
$ours = static fn( array $vars ): array => array( 'post__in' => $ids ) + $vars;
add_filter( 'query_loop_block_query_vars', $ours );
$drawn = do_blocks( $block );
remove_filter( 'query_loop_block_query_vars', $ours );
// What is drawn is read by its tags and their classes, in any order: core orders a block's classes and attributes, and a
// release may order them otherwise. A failure shows it on one line, so CI's note on the run carries it.
$tagged = static function ( string $html, string $tag, array $classes, array $attrs = array() ): int {
	$count = 0;
	$tags  = new WP_HTML_Tag_Processor( $html );
	while ( $tags->next_tag( '' === $tag ? array() : array( 'tag_name' => $tag ) ) ) {
		$ok = true;
		foreach ( $classes as $class ) {
			$ok = $ok && true === $tags->has_class( $class );
		}
		foreach ( $attrs as $name => $value ) {
			$ok = $ok && $value === $tags->get_attribute( $name );
		}
		$count += $ok ? 1 : 0;
	}
	return $count;
};
$flat    = trim( (string) preg_replace( '/\s+/', ' ', $drawn ) );
$picture = false;
$tags    = new WP_HTML_Tag_Processor( $drawn );
while ( ! $picture && $tags->next_tag( 'figure' ) ) {
	if ( 5 === count( array_filter( array( 'pic', 'relative', 'aspect-[16/10]', 'overflow-hidden', 'wp-block-post-featured-image' ), array( $tags, 'has_class' ) ) ) && $tags->next_tag( 'img' ) ) {
		$style   = str_replace( ' ', '', (string) $tags->get_attribute( 'style' ) );
		$picture = str_contains( $style, 'height:100%' ) && str_contains( $style, 'object-fit:cover' );
	}
}
$link    = array(
	'href'   => get_permalink( $ids[0] ),
	'target' => '_self',
);
$expect( 'the two posts are listed, the newer first, each in an article with the card\'s class, in the list\'s grid', 1 === $tagged( $drawn, '', array( 'grid', 'md:grid-cols-3', 'gap-6', 'wp-block-post-template' ) ) && 2 === $tagged( $drawn, 'article', array( 'wp-block-group', 'group', 'card', 'rounded-xl' ) ) && false !== strpos( $drawn, 'Verify loop newer' ) && strpos( $drawn, 'Verify loop newer' ) < (int) strpos( $drawn, 'Verify loop older' ), $flat );
$expect( 'each with its excerpt and a link in the card\'s words to the post', str_contains( $drawn, 'Excerpt of Verify loop newer' ) && 1 === $tagged( $drawn, 'a', array( 'cta', 'font-semibold', 'wp-block-read-more' ), $link ) && str_contains( $drawn, '>Weiterlesen<' ), $flat );
$expect( 'a post\'s picture is drawn in the card\'s picture box', $picture, $flat );
$none = static fn( array $vars ): array => array( 'post__in' => array( PHP_INT_MAX ) ) + $vars;
add_filter( 'query_loop_block_query_vars', $none );
$empty = do_blocks( $block );
remove_filter( 'query_loop_block_query_vars', $none );
$expect( 'with no posts it says so', str_contains( $empty, 'No posts yet.' ) && ! str_contains( $empty, '<article' ), $empty );

echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
exit( $fail > 0 ? 1 : 0 );
