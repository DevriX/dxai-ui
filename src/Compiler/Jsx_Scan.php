<?php
/**
 * Where a bracket closes in JSX source, with JSX text read as text.
 *
 * @package DX_UI\Compiler
 */

declare(strict_types=1);

namespace DX_UI\Compiler;

/**
 * The bracket matcher of Jsx_Compiler::match_pair() and Tsx_Section_Splitter::matching_end().
 *
 * Both read every quote as the start of a string, an apostrophe between two letters aside (`don't`). In JSX text a quote is
 * only a character: `customers' homes`, `the '90s`, `5' tall`, `a 27" monitor`. Read as a string, it never closed, so the
 * component's `return (…)` was never found and the page rendered nothing, with nothing reported.
 *
 * So an element that starts where an expression can start (`return (`, `? `, `&& `, `=> `, `[`, `,` …) is read as JSX: its
 * attributes' quoted values are strings (without escapes, as in JSX), `{…}` is code, and its children are text, elements and
 * `{…}`. A `<` that cannot start an element there (`a < b`, `items<T>`) is the operator it was.
 */
final class Jsx_Scan {

	/** Characters after which a `<` starts an expression: JSX, not a comparison or a type argument. */
	private const EXPRESSION_START = '(,=?:&|{[>!;';

	/** Words after which a `<` starts an expression. */
	private const EXPRESSION_WORDS = array( 'return', 'yield', 'await', 'case', 'default' );

	/**
	 * The offset of the bracket that closes the one at $open, or -1.
	 *
	 * @param bool $comments Skip `//` and `/* *\/` comments in code (Tsx_Section_Splitter reads them; Jsx_Compiler does not).
	 */
	public static function close( string $src, int $open, bool $comments = false ): int {
		$pairs = array(
			'(' => ')',
			'[' => ']',
			'{' => '}',
		);
		$open_ch = $src[ $open ] ?? '';
		if ( ! isset( $pairs[ $open_ch ] ) ) {
			return -1;
		}
		$stack  = array( $pairs[ $open_ch ] );
		$length = strlen( $src );
		$quote  = '';
		$escape = false;
		$prev   = $open_ch;
		$word   = '';
		for ( $i = $open + 1; $i < $length; $i++ ) {
			$char = $src[ $i ];
			$next = $i + 1 < $length ? $src[ $i + 1 ] : '';
			if ( $quote !== '' ) {
				if ( $escape ) {
					$escape = false;
					continue;
				}
				if ( $char === '\\' && $quote !== '`' ) {
					$escape = true;
					continue;
				}
				if ( $char === $quote ) {
					$quote = '';
					$prev  = '"';
					$word  = '';
				}
				continue;
			}
			if ( $comments && $char === '/' && ( $next === '/' || $next === '*' ) ) {
				$stop = $next === '/' ? strpos( $src, "\n", $i ) : strpos( $src, '*/', $i + 2 );
				if ( $stop === false ) {
					return -1;
				}
				$i = $next === '/' ? $stop : $stop + 1;
				continue;
			}
			if ( $char === '"' || $char === '`' ) {
				$quote = $char;
				continue;
			}
			if ( $char === "'" ) {
				$before = $i > 0 ? $src[ $i - 1 ] : '';
				if ( ctype_alpha( $before ) && ctype_alpha( $next ) ) {
					continue;
				}
				$quote = "'";
				continue;
			}
			if ( $char === '<' && self::opens_element( $src, $i, $prev, $word ) ) {
				$end = self::element_end( $src, $i, $comments );
				if ( $end > $i ) {
					$i    = $end - 1;
					$prev = '>';
					$word = '';
					continue;
				}
				// Not an element after all (`<T,>(x) => …`): the character it was.
			}
			if ( isset( $pairs[ $char ] ) ) {
				$stack[] = $pairs[ $char ];
				$prev    = $char;
				$word    = '';
				continue;
			}
			if ( $char === $stack[ count( $stack ) - 1 ] ) {
				array_pop( $stack );
				if ( $stack === array() ) {
					return $i;
				}
				$prev = $char;
				$word = '';
				continue;
			}
			if ( ctype_space( $char ) ) {
				continue;
			}
			if ( ctype_alnum( $char ) || $char === '_' || $char === '$' ) {
				$word = $prev === 'a' ? $word . $char : $char;
				$prev = 'a';
				continue;
			}
			$prev = $char;
			$word = '';
		}

		return -1;
	}

	/**
	 * Just past the JSX element whose `<` is at $at, or -1 when no element starts there.
	 *
	 * For a scanner that keeps no state of its own about the code before the `<` (Tsx_Section_Splitter::assignment_end()):
	 * the code before it is read back, past spaces, to see whether an expression can start there.
	 */
	public static function element_at( string $src, int $at ): int {
		$k = $at - 1;
		while ( $k >= 0 && ctype_space( $src[ $k ] ) ) {
			--$k;
		}
		$prev = $k >= 0 ? $src[ $k ] : '';
		$word = '';
		if ( $prev !== '' && ( ctype_alnum( $prev ) || $prev === '_' || $prev === '$' ) ) {
			$from = $k;
			while ( $from > 0 && ( ctype_alnum( $src[ $from - 1 ] ) || $src[ $from - 1 ] === '_' || $src[ $from - 1 ] === '$' ) ) {
				--$from;
			}
			$word = substr( $src, $from, $k - $from + 1 );
			$prev = 'a';
		}
		if ( ! self::opens_element( $src, $at, $prev, $word ) ) {
			return -1;
		}

		return self::element_end( $src, $at, true );
	}

	/**
	 * Whether the `<` at $i starts a JSX element: a tag name or `>` (a fragment) follows, and an expression can start here.
	 *
	 * @param string $prev The last character of code before it ('a' for a word, '"' for a string), or the opening bracket.
	 * @param string $word The word before it, when $prev is 'a'.
	 */
	private static function opens_element( string $src, int $i, string $prev, string $word ): bool {
		$next = $src[ $i + 1 ] ?? '';
		if ( ! ( ctype_alpha( $next ) || $next === '_' || $next === '>' ) ) {
			return false;
		}
		if ( $prev === 'a' ) {
			return in_array( $word, self::EXPRESSION_WORDS, true );
		}

		return $prev === '' || str_contains( self::EXPRESSION_START, $prev );
	}

	/**
	 * Just past the element that starts at $at (its `/>` or its closing tag), or -1 when it does not close.
	 */
	private static function element_end( string $src, int $at, bool $comments ): int {
		$length = strlen( $src );
		$j      = $at + 1;
		// Its name (`div`, `Card.Header`, `svg:path`), or '' for a fragment: the closing tag has to name it the same.
		$name = preg_match( '/\G[A-Za-z_$][\w$.:-]*/', $src, $m, 0, $j ) === 1 ? $m[0] : '';
		if ( ( $src[ $j ] ?? '' ) === '>' ) {
			++$j;
		} else {
			// The tag: its name, then attributes up to `>` or `/>`.
			while ( $j < $length ) {
				$c = $src[ $j ];
				if ( $c === '"' || $c === "'" ) {
					$stop = strpos( $src, $c, $j + 1 );
					if ( $stop === false ) {
						return -1;
					}
					$j = $stop + 1;
					continue;
				}
				if ( $c === '{' ) {
					$stop = self::comment_end( $src, $j );
					$stop = $stop >= 0 ? $stop : self::close( $src, $j, $comments );
					if ( $stop < 0 ) {
						return -1;
					}
					$j = $stop + 1;
					continue;
				}
				if ( $c === '/' && ( $src[ $j + 1 ] ?? '' ) === '>' ) {
					return $j + 2;
				}
				if ( $c === '>' ) {
					++$j;
					break;
				}
				if ( $c === '<' ) {
					// A tag that never ended (`<T,>(…)` read as one): not an element.
					return -1;
				}
				++$j;
			}
		}
		// The children: text, `{…}`, elements, up to the closing tag.
		while ( $j < $length ) {
			$c = $src[ $j ];
			if ( $c === '{' ) {
				$stop = self::comment_end( $src, $j );
				$stop = $stop >= 0 ? $stop : self::close( $src, $j, $comments );
				if ( $stop < 0 ) {
					return -1;
				}
				$j = $stop + 1;
				continue;
			}
			if ( $c === '<' ) {
				$next = $src[ $j + 1 ] ?? '';
				if ( $next === '/' ) {
					$stop = strpos( $src, '>', $j + 2 );
					// Another element's closing tag: this was no element (`<T,>(x: T) => …</div>`).
					if ( $stop === false || trim( substr( $src, $j + 2, $stop - $j - 2 ) ) !== $name ) {
						return -1;
					}

					return $stop + 1;
				}
				if ( ctype_alpha( $next ) || $next === '_' || $next === '>' ) {
					$stop = self::element_end( $src, $j, $comments );
					if ( $stop < 0 ) {
						return -1;
					}
					$j = $stop;
					continue;
				}
			}
			++$j;
		}

		return -1;
	}

	/**
	 * The `}` of a JSX comment (`{/* the owners' note *\/}`, `{// …}`) whose `{` is at $at, or -1 when it holds code. The comment
	 * is skipped whole: a quote in it is no string.
	 */
	private static function comment_end( string $src, int $at ): int {
		if ( preg_match( '#\G\{\s*(?:/\*.*?\*/|//[^\n]*\n)\s*\}#s', $src, $m, 0, $at ) !== 1 ) {
			return -1;
		}

		return $at + strlen( $m[0] ) - 1;
	}
}
