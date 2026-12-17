<?php
/**
 * Prefix design CSS under .dx-ui without breaking :root, @keyframes, or @media.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Compiler;

final class Css_Scoper {

	/**
	 * Classes that sit on the scoped wrapper itself rather than a descendant.
	 *
	 * @var array<int, string>
	 */
	private static array $root_classes = array( 'rv-root' );

	/**
	 * Declare the design's own root classes so their rules keep matching the
	 * wrapper element instead of being pushed onto a descendant.
	 *
	 * @param array<int, string>|string $classes
	 */
	public static function set_root_classes( array|string $classes ): void {
		$list = is_string( $classes ) ? preg_split( '/\s+/', $classes ) : $classes;
		$out  = array( 'rv-root' );
		foreach ( $list ?: array() as $class ) {
			$class = ltrim( trim( (string) $class ), '.' );
			// Utilities are emitted by the Tailwind engine, which already
			// targets the wrapper; only design-authored classes belong here.
			if ( $class !== '' && ! in_array( $class, $out, true ) && 1 === preg_match( '/^[a-z][a-z0-9_-]*$/i', $class ) ) {
				$out[] = $class;
			}
		}
		self::$root_classes = $out;
	}

	public static function apply( string $scope, string $css ): string {
		$css = trim( $css );
		if ( $css === '' ) {
			return '';
		}

		$out    = '';
		$length = strlen( $css );
		$i      = 0;
		while ( $i < $length ) {
			while ( $i < $length && ctype_space( $css[ $i ] ) ) {
				$out .= $css[ $i ];
				++$i;
			}
			if ( $i >= $length ) {
				break;
			}
			if ( $css[ $i ] === '/' && ( $i + 1 ) < $length && $css[ $i + 1 ] === '*' ) {
				$end = strpos( $css, '*/', $i + 2 );
				$end = false === $end ? $length : $end + 2;
				$out .= substr( $css, $i, $end - $i );
				$i    = $end;
				continue;
			}
			if ( $css[ $i ] === '@' ) {
				$chunk = self::at_rule( $css, $i, $scope );
				$out  .= $chunk['css'];
				$i     = $chunk['next'];
				continue;
			}
			$brace = self::find_outside( $css, '{', $i );
			if ( $brace === -1 ) {
				$out .= substr( $css, $i );
				break;
			}
			$selector = trim( substr( $css, $i, $brace - $i ) );
			$end      = self::matching_brace( $css, $brace );
			if ( $end === -1 ) {
				$out .= substr( $css, $i );
				break;
			}
			$body = substr( $css, $brace + 1, $end - $brace - 1 );
			$out .= self::prefix_selector( $scope, $selector ) . ' {' . $body . '}';
			$out .= self::document_scroll_rule( $scope, $selector, $body );
			$i    = $end + 1;
		}

		return $out;
	}

	/**
	 * Scroll declarations the design put on the document stay on the document.
	 *
	 * `html`, `:root` and `body` are rewritten to the scope wrapper above, and
	 * for colour, font and background that is right — the wrapper is the
	 * design's page. `scroll-behavior` and `scroll-padding-*` are not
	 * inherited and act only on the element that scrolls: on a <div> that
	 * does not scroll they do nothing, and Arcus's `html { scroll-behavior:
	 * smooth }` — every anchor link and its FAQ jumps glide in the design —
	 * arrived as `.dx-ui--N { scroll-behavior: smooth }` and jumped on the
	 * page. They are repeated on `html`, narrowed with :has() to the pages
	 * that carry this design so another page on the site never scrolls
	 * differently for it. Media queries around the rule are kept: this runs
	 * inside them too.
	 */
	private static function document_scroll_rule( string $scope, string $selector, string $body ): string {
		if ( preg_match( '/^(?:html|:root|body)(?:\s*,\s*(?:html|:root|body))*$/i', trim( $selector ) ) !== 1 ) {
			return '';
		}
		if ( preg_match_all( '/(?:^|;)\s*(scroll-(?:behavior|padding(?:-[a-z]+)?)\s*:[^;]+)/i', $body, $m ) === 0 ) {
			return '';
		}

		return "\nhtml:has(" . $scope . ') {' . implode( ';', array_map( 'trim', $m[1] ) ) . ';}';
	}

	/**
	 * @return array{css:string, next:int}
	 */
	private static function at_rule( string $css, int $start, string $scope ): array {
		$length = strlen( $css );
		$brace  = self::find_outside( $css, '{', $start );
		$semi   = self::find_outside( $css, ';', $start );
		$name   = strtolower( (string) preg_replace( '/^@([a-z-]+).*/is', '$1', substr( $css, $start, 40 ) ) );

		/*
		 * An at-rule ends at its `;` or its block, whichever comes first: `@layer
		 * a, b;` is a statement, and the rule after it is a rule of its own. Read
		 * as the head of that rule's block, `.x` was left unscoped.
		 */
		if ( in_array( $name, array( 'import', 'charset', 'namespace' ), true ) || ( $semi !== -1 && ( $brace === -1 || $semi < $brace ) ) ) {
			$stop = $semi !== -1 ? $semi + 1 : $length;
			return array(
				'css'  => substr( $css, $start, $stop - $start ),
				'next' => $stop,
			);
		}

		if ( $brace === -1 ) {
			return array(
				'css'  => substr( $css, $start ),
				'next' => $length,
			);
		}

		$end  = self::matching_brace( $css, $brace );
		$head = trim( substr( $css, $start, $brace - $start ) );
		$body = $end === -1 ? substr( $css, $brace + 1 ) : substr( $css, $brace + 1, $end - $brace - 1 );
		$next = $end === -1 ? $length : $end + 1;

		if ( in_array( $name, array( 'keyframes', '-webkit-keyframes', 'font-face', 'property' ), true ) ) {
			return array(
				'css'  => $head . '{' . $body . '}',
				'next' => $next,
			);
		}

		if ( in_array( $name, array( 'media', 'supports', 'layer', 'container' ), true ) ) {
			return array(
				'css'  => $head . '{' . self::apply( $scope, $body ) . '}',
				'next' => $next,
			);
		}

		return array(
			'css'  => $head . '{' . $body . '}',
			'next' => $next,
		);
	}

	/**
	 * A design's `p` type selectors must not reach paragraphs the design did
	 * not write as <p>.
	 *
	 * Html_To_Blocks turns a text-only <div> or <span> into a paragraph block,
	 * and a paragraph block is a <p>. The design's own rules then meet an
	 * element they never matched: Integration Hub's `.rv-root p { max-width:
	 * 68ch; color: var(--rf-mute) }` narrowed its `div.rv-eng-out-label` from
	 * 720px to 428px at 768 and recoloured ten eyebrows. The converter marks
	 * every such element `dxui-not-p`; here every bare `p` type selector in
	 * the design's CSS is narrowed to `p:where(:not(.dxui-not-p))` — :where()
	 * keeps the rule's specificity exactly as written, so nothing else in the
	 * cascade moves — which is the set of elements the selector matched in
	 * the design.
	 *
	 * The `p` has to stand alone as a type: not `.p`, `#p`, `:p…`, `[p`, a
	 * quoted attribute value, or a letter inside `pre`, `path`, `picture`,
	 * `progress`, `.rv-p`.
	 */
	private static function spare_converted_paragraphs( string $part ): string {
		return (string) preg_replace( '/(?<![\w\-#.:\[\\\\"\'=])p(?![\w\-])/', 'p:where(:not(.dxui-not-p))', $part );
	}

	/**
	 * A selector inside `:where()`, its pseudo-element after it.
	 *
	 * `:where()` takes no pseudo-element: a browser reads `:where(.btn::before)`
	 * (or the old `:after`) as an empty `:where()`, which matches nothing. A
	 * flattened layer's `.btn::before` lost the component's arrow, underline or
	 * overlay (Design_Css), and preflight's reset never reached a
	 * pseudo-element (Tailwind\Preflight). Nothing
	 * before the pseudo-element, or a combinator (`::selection`, `.a ::before`),
	 * stands for any element, as it does in the selector as written.
	 */
	public static function where( string $selector ): string {
		$at = self::pseudo_element_at( $selector );
		if ( $at === -1 ) {
			return ':where(' . $selector . ')';
		}
		$base = substr( $selector, 0, $at );
		if ( trim( $base ) === '' || preg_match( '/[\s>+~]$/', $base ) === 1 ) {
			$base .= '*';
		}

		return ':where(' . trim( $base ) . ')' . substr( $selector, $at );
	}

	/** Where a selector's pseudo-element starts (`::x`, or `:before` and its three old siblings), outside brackets and strings; -1 when it has none. */
	private static function pseudo_element_at( string $selector ): int {
		$depth  = 0;
		$quote  = '';
		$length = strlen( $selector );
		for ( $i = 0; $i < $length; $i++ ) {
			$c = $selector[ $i ];
			if ( $quote !== '' ) {
				if ( $c === '\\' ) {
					++$i;
				} elseif ( $c === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( $c === '\\' ) {
				++$i;
			} elseif ( $c === '"' || $c === "'" ) {
				$quote = $c;
			} elseif ( $c === '(' || $c === '[' ) {
				++$depth;
			} elseif ( $c === ')' || $c === ']' ) {
				$depth = max( 0, $depth - 1 );
			} elseif ( $c === ':' && $depth === 0 ) {
				if ( ( $selector[ $i + 1 ] ?? '' ) === ':' ) {
					return $i;
				}
				if ( preg_match( '/\G:(?:before|after|first-line|first-letter)(?![\w-])/i', $selector, $m, 0, $i ) === 1 ) {
					return $i;
				}
			}
		}

		return -1;
	}

	/**
	 * A selector list split at its own commas only — not those inside
	 * `:is()`, `:where()`, `:not()`, `:has()`, an attribute selector, a
	 * quoted value or a comment. A comment is skipped whole, so the
	 * apostrophe in a design's "Form controls don't inherit fonts" note above
	 * `button, input, …` is not read as a quote that hides every comma after
	 * it. Each selector is returned as written, untrimmed.
	 *
	 * Splitting on every comma cut `.rv-root .rv-footer :is(h2,h3,h4,strong)`
	 * into four pieces and scoped each: `:is(h2, .dx-ui… h3, …)`, whose
	 * scoped arguments lifted the rule to (0,2,0) above the rules that were
	 * meant to beat it (Integration Hub's primary objective cards), and a
	 * piece given the same-node copy as well left a `(` unclosed, which
	 * swallows every rule after it.
	 *
	 * @return array<int, string>
	 */
	public static function split_selectors( string $list ): array {
		$out   = array();
		$depth = 0;
		$quote = '';
		$start = 0;
		$len   = strlen( $list );
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $list[ $i ];
			if ( $ch === '\\' ) {
				++$i;
			} elseif ( $quote === '' && $ch === '/' && ( $list[ $i + 1 ] ?? '' ) === '*' ) {
				$end = strpos( $list, '*/', $i + 2 );
				$i   = false === $end ? $len : $end + 1;
			} elseif ( $quote !== '' ) {
				if ( $ch === $quote ) {
					$quote = '';
				}
			} elseif ( $ch === '"' || $ch === "'" ) {
				$quote = $ch;
			} elseif ( $ch === '(' || $ch === '[' ) {
				++$depth;
			} elseif ( $ch === ')' || $ch === ']' ) {
				$depth = max( 0, $depth - 1 );
			} elseif ( $ch === ',' && $depth === 0 ) {
				$out[] = substr( $list, $start, $i - $start );
				$start = $i + 1;
			}
		}
		$out[] = substr( $list, $start );

		return $out;
	}

	/**
	 * The element between the design's root and the root's children where the page is drawn: the DX templates' <main>
	 * (Template_Chrome::main_open()) and the block editor's root container. Zero specificity, so the rule weighs what the design wrote.
	 */
	public const CONTENT = ':where(main.dxui-main, .is-root-container)';

	/**
	 * A rule for the root's children, written for the children of the content element as well (what follows the root class, or '').
	 *
	 * The scope element carries the root class, but the templates draw the page's content in a <main> inside it, after the header, and the
	 * editor in its root container: `.rv-root > section` (a design's sections made relative and blocks) reached the <main>
	 * and no section, so a counter's absolute screen-reader copy widened a phone's page to 577 px and the hero's own `display:flex` won.
	 * Not where the child is picked by its place (:first-child, :nth-of-type…): the header and the footer are outside the content
	 * element, so its first child is not the root's. A design whose root holds a plain <main> has it unwrapped (Design_Html::is_plain_main()),
	 * so a `.rv-root > section` written for sections outside that <main> reaches the ones inside it too.
	 */
	private static function through_content( string $rest ): string {
		if ( preg_match( '/^([^\s>+~]*)\s*>\s*(\S.*)$/s', $rest, $m ) !== 1 || substr_count( $m[1], '(' ) !== substr_count( $m[1], ')' ) ) {
			return '';
		}
		// The root's children this picks: the compounds joined by + and ~ before the first descendant or child combinator.
		$chain = (string) preg_replace( '/\s*([+~])\s*/', '$1', $m[2] );
		$depth = 0;
		for ( $i = 0, $n = strlen( $chain ); $i < $n; $i++ ) {
			$ch    = $chain[ $i ];
			$depth += ( $ch === '(' || $ch === '[' ) ? 1 : ( ( $ch === ')' || $ch === ']' ) ? -1 : 0 );
			if ( $depth === 0 && ( $ch === '>' || ctype_space( $ch ) ) ) {
				$chain = substr( $chain, 0, $i );
				break;
			}
		}
		if ( preg_match( '/:(?:first|last|only|nth)-/i', $chain ) === 1 ) {
			return '';
		}

		return $m[1] . ' > ' . self::CONTENT . ' > ' . $m[2];
	}

	private static function prefix_selector( string $scope, string $selector ): string {
		$parts = array_map( 'trim', self::split_selectors( $selector ) );
		$out   = array();
		foreach ( $parts as $part ) {
			if ( $part === '' ) {
				continue;
			}
			$part = self::spare_converted_paragraphs( $part );
			/*
			 * `body .x`, `html body .x`, `body > .x`: the document's own elements stand for the scope wrapper, as `body` alone does,
			 * and what follows is inside it. Prefixed as it was, `.scope body .x` never matched — body is outside the scope — and
			 * Charter Construction's `@media (max-width: 768px) { body .border_gray { margin-left: 20px } }` was lost on 32 pages.
			 */
			if ( preg_match( '/^(?:html|body)[\s>+~]/i', $part ) === 1 && preg_match( '/^(?:html\s*>?\s*)?(?:html|body)\s*([>+~]?)\s*(?=[^\s>+~])/i', $part, $lead ) === 1 ) {
				$rest  = substr( $part, strlen( $lead[0] ) );
				$out[] = $scope . ( $lead[1] !== '' ? ' ' . $lead[1] . ' ' : ' ' ) . $rest;
				// The same-node form, as for any class selector below: the wrapper itself can carry the class.
				if ( $lead[1] === '' && preg_match( '/^(?:\.|\[|:where\(|:is\(|:not\()/', $rest ) === 1 ) {
					$out[] = $scope . $rest;
				}
				continue;
			}
			if ( str_starts_with( $part, $scope ) || str_starts_with( $part, ':root' ) || $part === 'html' || $part === 'body' ) {
				if ( $part === ':root' || $part === 'html' || $part === 'body' ) {
					$out[] = $scope;
					continue;
				}
				$out[] = $part;
				continue;
			}
			if ( str_starts_with( $part, '.dark' ) ) {
				$out[] = $scope . $part;
				continue;
			}
			// Same node as the scoped wrapper: keep the root class attached so
			// descendant specificity (.rv-root a vs .rv-cta) matches the ZIP.
			$matched = false;
			foreach ( self::$root_classes as $root ) {
				if ( preg_match( '/^\.' . preg_quote( $root, '/' ) . '(?=$|[\s>+~:\[,#.])/', $part ) ) {
					$rest    = (string) preg_replace( '/^\.' . preg_quote( $root, '/' ) . '/', '', $part );
					$out[]   = $scope . '.' . $root . $rest;
					$inner   = self::through_content( $rest );
					$matched = true;
					if ( $inner !== '' ) {
						$out[] = $scope . '.' . $root . $inner;
					}
					break;
				}
			}
			if ( $matched ) {
				continue;
			}
			$out[] = $scope . ' ' . $part;

			/*
			 * Also the same-node form, as the utility layer already emits for
			 * every class it generates. A class can land on the wrapper itself:
			 * Jsx_Compiler::section_level() carries a container's classes up to
			 * the page root when it descends past it, and a descendant-only
			 * selector then never matches. That silently dropped a design's
			 * `.edge { padding-inline: 2.5rem }` — 80px of page gutter — which
			 * changed where every heading below it wrapped.
			 *
			 * Only where it is syntactically valid: attaching the scope to a
			 * type selector would read as one word.
			 */
			if ( preg_match( '/^(?:\.|\[|:where\(|:is\(|:not\()/', $part ) === 1 ) {
				$out[] = $scope . $part;
			}
		}

		return implode( ', ', $out );
	}

	/**
	 * Index of the `}` closing the `{` at $open; -1 when the sheet ends first.
	 *
	 * A brace in a quoted value, a comment or an unquoted `url()` is no brace.
	 * Counted, `.a::after { content: "}" }` ended its rule inside the string,
	 * and a `{` there left the rule open to the end of the sheet, so every rule
	 * after it was written out unscoped, for the whole site.
	 */
	public static function matching_brace( string $css, int $open ): int {
		$depth  = 0;
		$length = strlen( $css );
		for ( $i = $open; $i < $length; $i++ ) {
			$i += strcspn( $css, '{}"\'/uU', $i );
			if ( $i >= $length ) {
				break;
			}
			$past = self::past_token( $css, $i );
			if ( $past !== $i ) {
				$i = $past - 1;
				continue;
			}
			if ( $css[ $i ] === '{' ) {
				++$depth;
			} elseif ( $css[ $i ] === '}' ) {
				--$depth;
				if ( $depth === 0 ) {
					return $i;
				}
			}
		}

		return -1;
	}

	/** The first of $chars at or after $from, outside comments, quoted values and unquoted `url()`; -1 when there is none. */
	private static function find_outside( string $css, string $chars, int $from ): int {
		$length = strlen( $css );
		for ( $i = $from; $i < $length; $i++ ) {
			$i += strcspn( $css, $chars . '"\'/uU', $i );
			if ( $i >= $length ) {
				break;
			}
			$past = self::past_token( $css, $i );
			if ( $past !== $i ) {
				$i = $past - 1;
				continue;
			}
			if ( str_contains( $chars, $css[ $i ] ) ) {
				return $i;
			}
		}

		return -1;
	}

	/**
	 * Where the comment, quoted value or unquoted `url()` that starts at $i
	 * ends (the index after it); $i when none starts there.
	 *
	 * As CSS tokenizes them: a comment runs to its `*\/` or the end of the
	 * sheet; a quoted value to its own quote, past `\` escapes (a `\` before a
	 * line break continues the line), and an unclosed one stops at the line
	 * break; an unquoted `url(` runs to its `)`.
	 */
	private static function past_token( string $css, int $i ): int {
		$length = strlen( $css );
		$ch     = $css[ $i ];
		if ( $ch === '/' && ( $css[ $i + 1 ] ?? '' ) === '*' ) {
			$close = strpos( $css, '*/', $i + 2 );

			return false === $close ? $length : $close + 2;
		}
		if ( $ch === '"' || $ch === "'" ) {
			for ( $j = $i + 1; $j < $length; $j++ ) {
				$c = $css[ $j ];
				if ( $c === '\\' ) {
					$j += ( $css[ $j + 1 ] ?? '' ) === "\r" && ( $css[ $j + 2 ] ?? '' ) === "\n" ? 2 : 1;
				} elseif ( $c === $ch ) {
					return $j + 1;
				} elseif ( $c === "\n" || $c === "\r" || $c === "\f" ) {
					return $j;
				}
			}

			return $length;
		}
		if ( ( $ch === 'u' || $ch === 'U' ) && preg_match( '/\Gurl\(\s*+[^"\'\s]/i', $css, $m, 0, $i ) === 1 && ( $i === 0 || preg_match( '/[\w\-\\\\\x80-\xff]/', $css[ $i - 1 ] ) !== 1 ) ) {
			for ( $j = $i + 4; $j < $length; $j++ ) {
				if ( $css[ $j ] === '\\' ) {
					++$j;
				} elseif ( $css[ $j ] === ')' ) {
					return $j + 1;
				}
			}

			return $length;
		}

		return $i;
	}

	/**
	 * A `<style>` element's CSS under its `media`, as the browser applies it.
	 *
	 * `<style media="(max-width: 600px)">` holds rules for narrow screens only.
	 * Taken into the design's stylesheet as written, they applied at every
	 * width: a phone-only `display: none` hid its element on the desktop too.
	 * No `media`, an empty one or `all` is every medium. A media list no
	 * browser could read (a brace, a quote, a comment in it) matches nothing,
	 * as a browser treats one it cannot parse; the rules are left out rather
	 * than let it open or close a block of the stylesheet.
	 */
	public static function under_media( string $media, string $css ): string {
		$media = trim( (string) preg_replace( '/\s+/', ' ', $media ) );
		if ( $media === '' || strtolower( $media ) === 'all' || trim( $css ) === '' ) {
			return $css;
		}
		if ( strpbrk( $media, '{};"\'\\' ) !== false || str_contains( $media, '/*' ) ) {
			return '';
		}

		return '@media ' . $media . " {\n" . $css . "\n}";
	}

	/**
	 * The CSS of each `<style>` element in $html, in order, as written but
	 * under its `media` (under_media()).
	 *
	 * @return array<int, string>
	 */
	public static function style_elements( string $html ): array {
		$out = array();
		if ( preg_match_all( '/<style\b([^>]*)>([\s\S]*?)<\/style>/i', $html, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $row ) {
				$media = preg_match( '/\smedia\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $row[1], $mm ) === 1 ? html_entity_decode( $mm[1] . ( $mm[2] ?? '' ) . ( $mm[3] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
				$out[] = self::under_media( $media, $row[2] );
			}
		}

		return $out;
	}
}
