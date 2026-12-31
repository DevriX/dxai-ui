<?php
/**
 * Turn a design's list of article cards into a Query Loop drawn like its cards.
 *
 * A design shows its blog as a few hard-coded cards. When the blog is set to
 * be dynamic, the list becomes a core/query of the site's latest posts whose
 * post template is built from the design's first card: its image becomes the
 * featured image, its heading the title, the line above the heading the date
 * or the category, the text below it the excerpt and its call to action a
 * "read more" link with the card's own words, each with the classes the
 * design gave it. The elements around the list become groups of the same
 * tag, class and id, and what sits beside it stays raw HTML as the design
 * wrote it, each piece whole, so the editor reads every block of it.
 *
 * Nothing is written to the site. This used to publish a post for every
 * card (its body the card's "5 min read" line), make a category for them and
 * download each card's picture, on the Convert step, before anything was
 * imported, and a wizard left there left them all. The loop lists the posts
 * the site has; a site with none shows "No posts yet." where the cards were.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Compiler;

final class Blog_Hydrator {

	/**
	 * Headings that name a list of articles, for a section that is not a blog
	 * already (Source_Compiler::hydrate_blog_structures()).
	 *
	 * @var array<int, string>
	 */
	public const HEADINGS = array( 'Related articles', 'Keep Reading', 'from our legal team', 'Latest from the blog' );

	private const VOID = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );

	/** Elements whose text is not markup. */
	private const RAW_TEXT = array( 'script', 'style', 'textarea', 'title' );

	/** Elements that make a piece of a card a box of its own rather than one line of text. */
	private const BOXES = array( 'div', 'section', 'article', 'header', 'footer', 'aside', 'main', 'nav', 'ul', 'ol', 'li', 'figure', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'img', 'picture', 'video', 'blockquote', 'table' );

	/** The tags core/group can be written as. */
	private const GROUP_TAGS = array( 'div', 'header', 'main', 'section', 'article', 'aside', 'footer' );

	/** An arrow that marks a card's call to action. */
	private const ARROW = '/[→›»↗⟶➜➔]/u';

	/** @var array<int, array{tag:string, start:int, open_end:int, close_start:int, end:int, attrs:string, parent:int, children:array<int, int>}> */
	private array $nodes = array();

	private string $html = '';

	/**
	 * The markup with its first list of article cards drawn by a Query Loop,
	 * or the markup unchanged when it has none.
	 *
	 * @param bool $whole The markup is a blog section already, so its first
	 *                    list of cards is the one; otherwise only a list after
	 *                    one of HEADINGS is.
	 */
	public function hydrate( string $markup, bool $whole = false ): string {
		/*
		 * Raw islands: the island that holds the cards becomes the loop and the
		 * blocks around it; every other island and block stays byte for byte.
		 */
		if ( preg_match_all( Design_Html::raw_block_pattern(), $markup, $blocks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $blocks as $block ) {
				$hydrated = $this->hydrate_html( trim( (string) $block[1][0] ), $whole );
				if ( null !== $hydrated ) {
					return substr_replace( $markup, $hydrated, (int) $block[0][1], strlen( (string) $block[0][0] ) );
				}
			}

			return $markup;
		}

		/*
		 * A native block tree is flattened to raw HTML around the Query Loop.
		 * A self-closing block has no HTML to flatten — a site header, a form,
		 * a navigation — and would vanish, so such a tree is left alone.
		 */
		if ( preg_match( '/<!--\s*wp:[^>]*?\/-->/', $markup ) ) {
			return $markup;
		}
		$hydrated = $this->hydrate_html( $this->plain_html( $markup ), $whole );

		return $hydrated ?? $markup;
	}

	/**
	 * The blocks for one piece of design HTML with its card list swapped for a
	 * Query Loop; null when it has no list to swap.
	 */
	private function hydrate_html( string $html, bool $whole ): ?string {
		if ( ! $this->parse( $html ) ) {
			return null;
		}
		$after = 0;
		$scope = 0;
		if ( ! $whole ) {
			$at = $this->heading_at();
			if ( $at < 0 ) {
				return null;
			}
			$scope = $this->scope_of( $at );
			$after = $at;
		}
		$list = $this->card_list( $scope, $after );
		// The list's class is drawn on the loop; anything else on it (an id, a style, data) the loop cannot carry.
		if ( null === $list || array_diff( $this->attr_names( $list['node'] ), array( 'class' ) ) !== array() ) {
			return null;
		}
		$query = $this->query_block( $list['node'], $list['cards'] );
		if ( '' === $query ) {
			return null;
		}
		$path = array();
		for ( $p = $this->nodes[ $list['node'] ]['parent']; $p > 0; $p = $this->nodes[ $p ]['parent'] ) {
			array_unshift( $path, $p );
		}
		foreach ( $path as $p ) {
			if ( ! in_array( $this->nodes[ $p ]['tag'], self::GROUP_TAGS, true ) || array_diff( $this->attr_names( $p ), array( 'class', 'id' ) ) !== array() ) {
				/*
				 * An element around the list that a group cannot be written as
				 * without losing something: the HTML is cut at the loop instead,
				 * which draws the same but opens in the editor as two pieces of
				 * HTML it cannot check.
				 */
				$node = $this->nodes[ $list['node'] ];

				return $this->split_html_block( substr_replace( $html, $query, $node['start'], $node['end'] - $node['start'] ) );
			}
		}

		return $this->blocks_in( 0, $path, $list['node'], $query );
	}

	/**
	 * The blocks for what $parent holds: the elements before and after the one
	 * on the way to the list as they are, that one as a group of the same,
	 * and the list as the loop. Every piece of HTML is whole, so the editor
	 * reads each as the design wrote it.
	 *
	 * @param array<int, int> $path The elements from $parent's child down to the list's parent.
	 */
	private function blocks_in( int $parent, array $path, int $list, string $query ): string {
		$child = $path === array() ? $list : $path[0];
		$c     = $this->nodes[ $child ];
		$p     = $this->nodes[ $parent ];
		$out   = array();
		$head  = trim( substr( $this->html, $p['open_end'], $c['start'] - $p['open_end'] ) );
		$tail  = trim( substr( $this->html, $c['end'], $p['close_start'] - $c['end'] ) );
		if ( '' !== $head ) {
			$out[] = Design_Html::document( array( $head ) );
		}
		$out[] = $path === array()
			? $query
			: $this->group( $c['tag'], $this->class_of( $child ), $this->blocks_in( $child, array_slice( $path, 1 ), $list, $query ), (string) $this->attr( $child, 'id' ) );
		if ( '' !== $tail ) {
			$out[] = Design_Html::document( array( $tail ) );
		}

		return implode( "\n\n", $out );
	}

	/**
	 * Read the elements of $html with where each starts and ends in it, so a
	 * list can be swapped without touching a byte around it. False when the
	 * HTML cannot be read that way (a script or style left open).
	 */
	private function parse( string $html ): bool {
		$this->html  = $html;
		$this->nodes = array(
			array(
				'tag'         => '#root',
				'start'       => 0,
				'open_end'    => 0,
				'close_start' => strlen( $html ),
				'end'         => strlen( $html ),
				'attrs'       => '',
				'parent'      => -1,
				'children'    => array(),
			),
		);
		$stack = array( 0 );
		$pos   = 0;
		while ( preg_match( '#<!--.*?-->|<(/?)([a-zA-Z][\w:-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>#s', $html, $m, PREG_OFFSET_CAPTURE, $pos ) === 1 ) {
			$at    = (int) $m[0][1];
			$after = $at + strlen( $m[0][0] );
			$pos   = $after;
			if ( str_starts_with( $m[0][0], '<!--' ) || ! isset( $m[2], $m[3] ) ) {
				// A comment.
				continue;
			}
			$name = strtolower( $m[2][0] );
			if ( '/' === $m[1][0] ) {
				// The nearest open element of that name; a stray end tag is skipped.
				$open = array_keys( array_map( fn( int $i ): string => $this->nodes[ $i ]['tag'], $stack ), $name, true );
				$open = $open === array() ? 0 : (int) max( $open );
				if ( 0 === $open ) {
					continue;
				}
				// The elements opened inside it and never closed end where it does.
				while ( count( $stack ) > $open + 1 ) {
					$i                                = (int) array_pop( $stack );
					$this->nodes[ $i ]['close_start'] = $at;
					$this->nodes[ $i ]['end']         = $at;
				}
				$i                                = (int) array_pop( $stack );
				$this->nodes[ $i ]['close_start'] = $at;
				$this->nodes[ $i ]['end']         = $after;
				continue;
			}
			$parent          = (int) end( $stack );
			$index           = count( $this->nodes );
			$this->nodes[]   = array(
				'tag'         => $name,
				'start'       => $at,
				'open_end'    => $after,
				'close_start' => $after,
				'end'         => $after,
				'attrs'       => (string) $m[3][0],
				'parent'      => $parent,
				'children'    => array(),
			);
			$this->nodes[ $parent ]['children'][] = $index;
			if ( in_array( $name, self::VOID, true ) || str_ends_with( rtrim( (string) $m[3][0] ), '/' ) ) {
				continue;
			}
			if ( in_array( $name, self::RAW_TEXT, true ) ) {
				$close = stripos( $html, '</' . $name, $after );
				$gt    = false === $close ? false : strpos( $html, '>', $close );
				if ( false === $close || false === $gt ) {
					return false;
				}
				$this->nodes[ $index ]['close_start'] = $close;
				$this->nodes[ $index ]['end']         = $gt + 1;
				$pos                                  = $gt + 1;
				continue;
			}
			$stack[] = $index;
		}
		// Elements never closed run to the end.
		foreach ( array_slice( $stack, 1 ) as $i ) {
			$this->nodes[ $i ]['close_start'] = strlen( $html );
			$this->nodes[ $i ]['end']         = strlen( $html );
		}

		return true;
	}

	/** Where the first of HEADINGS is in the text, or -1. */
	private function heading_at(): int {
		$text = preg_replace_callback( '/<[^>]*>/', static fn( array $m ): string => str_repeat( ' ', strlen( $m[0] ) ), $this->html ) ?? '';
		$best = -1;
		foreach ( self::HEADINGS as $needle ) {
			$at = stripos( $text, $needle );
			if ( false !== $at && ( $best < 0 || $at < $best ) ) {
				$best = $at;
			}
		}

		return $best;
	}

	/** The section the heading at $at is in: its nearest <section>, else the outermost element around it. */
	private function scope_of( int $at ): int {
		$outer = 0;
		foreach ( $this->nodes as $i => $node ) {
			if ( $i === 0 || $node['start'] > $at || $node['end'] <= $at ) {
				continue;
			}
			if ( 0 === $outer ) {
				$outer = $i;
			}
		}
		// The nodes are in document order, so the last section around $at is the nearest.
		$section = 0;
		foreach ( $this->nodes as $i => $node ) {
			if ( 'section' === $node['tag'] && $node['start'] <= $at && $node['end'] > $at ) {
				$section = $i;
			}
		}

		return $section > 0 ? $section : $outer;
	}

	/**
	 * The first element under $scope, starting after $after, whose children
	 * are all article cards of one kind, two or more of them.
	 *
	 * @return array{node:int, cards:array<int, int>}|null
	 */
	private function card_list( int $scope, int $after ): ?array {
		$todo = array( $scope );
		while ( $todo !== array() ) {
			$i        = (int) array_shift( $todo );
			$children = $this->nodes[ $i ]['children'];
			if ( $i !== 0 && $this->nodes[ $i ]['start'] >= $after && count( $children ) >= 2 ) {
				$tags = array_unique( array_map( fn( int $c ): string => $this->nodes[ $c ]['tag'], $children ) );
				if ( count( $tags ) === 1 && array_filter( $children, fn( int $c ): bool => ! $this->is_card( $c ) ) === array() ) {
					return array(
						'node'  => $i,
						'cards' => $children,
					);
				}
			}
			// Depth first, in document order.
			$todo = array_merge( $children, $todo );
		}

		return null;
	}

	/** An article card: one heading, a link, and nothing that is a list of its own. */
	private function is_card( int $i ): bool {
		$tag = $this->nodes[ $i ]['tag'];
		if ( ! in_array( $tag, array( 'a', 'article', 'li', 'div' ), true ) ) {
			return false;
		}
		$headings = 0;
		$link     = 'a' === $tag && $this->attr( $i, 'href' ) !== null;
		foreach ( $this->descendants( $i ) as $d ) {
			$name = $this->nodes[ $d ]['tag'];
			if ( preg_match( '/^h[1-6]$/', $name ) ) {
				++$headings;
			}
			if ( 'a' === $name && $this->attr( $d, 'href' ) !== null ) {
				$link = true;
			}
		}

		return 1 === $headings && $link;
	}

	/**
	 * The Query Loop for a list, its post template built from the first card.
	 *
	 * @param array<int, int> $cards
	 */
	private function query_block( int $list, array $cards ): string {
		$state = array(
			'title'   => false,
			'image'   => false,
			'excerpt' => false,
			'more'    => false,
			'leaves'  => $this->leaves( $cards[0] ),
		);
		$inner = $this->children_blocks( $cards[0], $state );
		if ( ! $state['title'] ) {
			return '';
		}
		$card = $this->group( 'article', $this->class_of( $cards[0] ), $inner );

		$list_node = $this->nodes[ $list ];
		$query     = wp_json_encode(
			array(
				// One number per list, the same on every compile of it: two loops on a page page apart.
				'queryId' => 1 + (int) ( crc32( substr( $this->html, $list_node['start'], $list_node['end'] - $list_node['start'] ) ) % 9999 ),
				'query'   => array(
					'perPage'  => count( $cards ),
					'pages'    => 0,
					'offset'   => 0,
					'postType' => 'post',
					'order'    => 'desc',
					'orderBy'  => 'date',
					'author'   => '',
					'search'   => '',
					'exclude'  => array(),
					'sticky'   => '',
					'inherit'  => false,
				),
			)
		);
		$template = array( 'layout' => array( 'type' => 'default' ) );
		$class    = $this->class_of( $list );
		if ( '' !== $class ) {
			// The list's own class on the element that holds the posts, so its grid lays them out as it did the cards.
			$template = array( 'className' => $class ) + $template;
		}

		return '<!-- wp:query ' . $query . " -->\n<div class=\"wp-block-query\">\n"
			. '<!-- wp:post-template ' . serialize_block_attributes( $template ) . " -->\n" . $card . "\n<!-- /wp:post-template -->\n"
			. "<!-- wp:query-no-results -->\n<!-- wp:paragraph -->\n<p>" . esc_html__( 'No posts yet.', 'dx-ui' ) . "</p>\n<!-- /wp:paragraph -->\n<!-- /wp:query-no-results -->\n"
			. "</div>\n<!-- /wp:query -->";
	}

	/**
	 * The blocks for the children of $i, in order.
	 *
	 * @param array{title:bool, image:bool, excerpt:bool, more:bool, leaves:array<int, int>} $state
	 */
	private function children_blocks( int $i, array &$state ): string {
		$out = array();
		foreach ( $this->nodes[ $i ]['children'] as $c ) {
			$block = $this->block_for( $c, $state );
			if ( '' !== $block ) {
				$out[] = $block;
			}
		}

		return implode( "\n", $out );
	}

	/**
	 * The block one piece of the card becomes; '' when it becomes none.
	 *
	 * @param array{title:bool, image:bool, excerpt:bool, more:bool, leaves:array<int, int>} $state
	 */
	private function block_for( int $i, array &$state ): string {
		$tag   = $this->nodes[ $i ]['tag'];
		$class = $this->class_of( $i );
		if ( preg_match( '/^h([1-6])$/', $tag, $m ) ) {
			if ( $state['title'] ) {
				return '';
			}
			$state['title'] = true;

			return $this->dynamic( 'post-title', array( 'level' => (int) $m[1], 'isLink' => true ) + $this->with_class( $class ) );
		}
		if ( 'img' === $tag ) {
			return $this->featured( $i, '', $state );
		}
		$text   = $this->text( $i );
		$images = array_values( array_filter( $this->descendants( $i ), fn( int $d ): bool => 'img' === $this->nodes[ $d ]['tag'] ) );
		if ( $images !== array() && '' === $text ) {
			return $this->featured( $images[0], $class, $state );
		}
		if ( ! in_array( $i, $state['leaves'], true ) ) {
			// A box: drawn as a group of what it holds.
			$inner = $this->children_blocks( $i, $state );

			return '' === $inner ? '' : $this->group( in_array( $tag, self::GROUP_TAGS, true ) ? $tag : 'div', $class, $inner );
		}
		if ( '' === $text ) {
			// An icon or a rule: the same on every card, and not the post's.
			return '';
		}
		if ( ! $state['title'] ) {
			// The line above the heading: a date or a reading time has a number in it, a label does not.
			return preg_match( '/\d/', $text )
				? $this->dynamic( 'post-date', $this->with_class( $class ) )
				: $this->dynamic( 'post-terms', array( 'term' => 'category' ) + $this->with_class( $class ) );
		}
		$last = end( $state['leaves'] ) === $i;
		$cta  = mb_strlen( $text ) <= 40 && ( preg_match( self::ARROW, $text ) || in_array( $tag, array( 'a', 'button' ), true ) || $last );
		if ( $cta && ! $state['more'] ) {
			$state['more'] = true;

			return $this->dynamic( 'read-more', array( 'content' => $text ) + $this->with_class( $class ) );
		}
		if ( ! $state['excerpt'] && ! $cta ) {
			$state['excerpt'] = true;

			return $this->dynamic( 'post-excerpt', $this->with_class( $class ) );
		}

		// More of the card's own words: they belong to that one article.
		return '';
	}

	/**
	 * The post's featured image, drawn in the box the card's picture had.
	 *
	 * @param array{title:bool, image:bool, excerpt:bool, more:bool, leaves:array<int, int>} $state
	 */
	private function featured( int $img, string $box_class, array &$state ): string {
		if ( $state['image'] ) {
			return '';
		}
		$state['image'] = true;
		$attrs          = array( 'isLink' => true );
		$img_class      = ' ' . $this->class_of( $img ) . ' ';
		if ( str_contains( $img_class, ' h-full ' ) ) {
			$attrs['height'] = '100%';
		}
		if ( str_contains( $img_class, ' object-cover ' ) ) {
			$attrs['scale'] = 'cover';
		} elseif ( str_contains( $img_class, ' object-contain ' ) ) {
			$attrs['scale'] = 'contain';
		}

		return $this->dynamic( 'post-featured-image', $attrs + $this->with_class( $box_class ) );
	}

	/**
	 * The pieces of a card that are one line of text: no box inside them.
	 *
	 * @return array<int, int>
	 */
	private function leaves( int $card ): array {
		$leaves = array();
		$titled = array();
		foreach ( $this->descendants( $card ) as $d ) {
			if ( preg_match( '/^(?:h[1-6]|svg)$/', $this->nodes[ $d ]['tag'] ) ) {
				// The heading is the title whatever is inside it, and an icon has no words.
				array_push( $titled, $d, ...$this->descendants( $d ) );
			}
		}
		foreach ( $this->descendants( $card ) as $d ) {
			if ( in_array( $d, $titled, true ) || in_array( $this->nodes[ $d ]['tag'], array( 'img', 'svg' ), true ) ) {
				continue;
			}
			$box = false;
			foreach ( $this->descendants( $d ) as $e ) {
				if ( in_array( $this->nodes[ $e ]['tag'], self::BOXES, true ) ) {
					$box = true;
					break;
				}
			}
			if ( ! $box && ! $this->inside_leaf( $d, $leaves ) ) {
				$leaves[] = $d;
			}
		}

		return $leaves;
	}

	/**
	 * @param array<int, int> $leaves
	 */
	private function inside_leaf( int $i, array $leaves ): bool {
		for ( $p = $this->nodes[ $i ]['parent']; $p > 0; $p = $this->nodes[ $p ]['parent'] ) {
			if ( in_array( $p, $leaves, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Every element under $i, in document order.
	 *
	 * @return array<int, int>
	 */
	private function descendants( int $i ): array {
		$out = array();
		foreach ( $this->nodes[ $i ]['children'] as $c ) {
			$out[] = $c;
			array_push( $out, ...$this->descendants( $c ) );
		}

		return $out;
	}

	/** The words of an element, as a reader sees them. */
	private function text( int $i ): string {
		$node  = $this->nodes[ $i ];
		$inner = substr( $this->html, $node['open_end'], max( 0, $node['close_start'] - $node['open_end'] ) );
		$inner = preg_replace( '#<(script|style|svg)\b[\s\S]*?</\1>#i', '', $inner ) ?? $inner;

		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $inner ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	private function class_of( int $i ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', (string) $this->attr( $i, 'class' ) ) );
	}

	private function attr( int $i, string $name ): ?string {
		if ( preg_match( '/(?:^|\s)' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $this->nodes[ $i ]['attrs'], $m ) !== 1 ) {
			return null;
		}

		return html_entity_decode( $m[1] . ( $m[2] ?? '' ) . ( $m[3] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * @return array<string, string>
	 */
	private function with_class( string $class ): array {
		return '' === $class ? array() : array( 'className' => $class );
	}

	/**
	 * @param array<string, mixed> $attrs
	 */
	private function dynamic( string $name, array $attrs ): string {
		return '<!-- wp:' . $name . ( $attrs === array() ? '' : ' ' . serialize_block_attributes( $attrs ) ) . ' /-->';
	}

	private function group( string $tag, string $class, string $inner, string $id = '' ): string {
		$attrs = array();
		if ( 'div' !== $tag ) {
			$attrs['tagName'] = $tag;
		}
		if ( '' !== $id ) {
			// core/group writes an anchor as the element's id.
			$attrs['anchor'] = $id;
		}
		$attrs += $this->with_class( $class );

		return '<!-- wp:group' . ( $attrs === array() ? '' : ' ' . serialize_block_attributes( $attrs ) ) . " -->\n"
			. '<' . $tag . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ' class="' . esc_attr( trim( 'wp-block-group ' . $class ) ) . "\">\n" . $inner . "\n</" . $tag . ">\n<!-- /wp:group -->";
	}

	/**
	 * The names of an element's attributes, in lower case.
	 *
	 * @return array<int, string>
	 */
	private function attr_names( int $i ): array {
		preg_match_all( '/([^\s=\/"\'>]+)(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?/', $this->nodes[ $i ]['attrs'], $m );

		return array_values( array_unique( array_map( 'strtolower', $m[1] ) ) );
	}

	/**
	 * Strip Gutenberg comments so the cards are read in the rendered HTML tree.
	 */
	private function plain_html( string $markup ): string {
		$plain = preg_replace( '/<!--\s*\/?wp:[\s\S]*?-->/', '', $markup ) ?? $markup;

		return trim( $plain );
	}

	/**
	 * Splice a Query Loop between two raw HTML blocks so it is a real Gutenberg
	 * sibling — a nested `<!-- wp:query -->` inside a raw block would not
	 * execute. Only for an element around the list that a group cannot be
	 * written as: each half is HTML left open, which the editor cannot check. The raw blocks are this plugin's own (Design_Html::RAW_BLOCK),
	 * so the editor never offers to "convert" them and strip their classes.
	 */
	private function split_html_block( string $replaced_html ): string {
		$pos = strpos( $replaced_html, '<!-- wp:query' );
		if ( $pos === false ) {
			return Design_Html::document( array( $replaced_html ) );
		}
		$end = strpos( $replaced_html, '<!-- /wp:query -->', $pos );
		if ( $end === false ) {
			return Design_Html::document( array( $replaced_html ) );
		}
		$end      += strlen( '<!-- /wp:query -->' );
		$before    = trim( substr( $replaced_html, 0, $pos ) );
		$after     = trim( substr( $replaced_html, $end ) );
		$query_bit = trim( substr( $replaced_html, $pos, $end - $pos ) );

		$parts = array();
		if ( $before !== '' ) {
			$parts[] = Design_Html::document( array( $before ) );
		}
		$parts[] = $query_bit;
		if ( $after !== '' ) {
			$parts[] = Design_Html::document( array( $after ) );
		}

		return implode( "\n\n", $parts );
	}
}
