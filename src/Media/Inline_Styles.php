<?php
/**
 * The plugin's small stylesheets written into the page, the way WordPress writes its own.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Media;

/**
 * A design's page linked four small stylesheets of the plugin in its head — the blank canvas's resets, the rules every converted page
 * shares, the page's own sheet and the theme's buttons, 10 KiB together — and each one was a request the first paint waited for: 350 ms
 * apiece in Lighthouse on H2O Away (docs/PLAN-PERFECT-PAGES.md, T5.3). WordPress writes small stylesheets into the page itself when
 * they say where their file is (`wp_maybe_inline_styles()`, smallest first, up to `styles_inline_size_limit`: 40 KB since 6.9); the
 * plugin's stylesheets now say so. Only the plugin's own (its folder, and its folder in uploads), never the theme's or another
 * plugin's; a large one stays a file the browser caches. `dx_ui_inline_styles` turns it off.
 *
 * The plugin's own sheets (assets/css) are written for people to read: blank-canvas.css was 4.7 KB on every design's page, two thirds
 * of it comments and spaces. Once WordPress has written one into the page it goes in without them (minify()); the file stays as it
 * is, and so does any sheet the imports wrote (they are written compact). With SCRIPT_DEBUG on they go in as written.
 */
final class Inline_Styles {

	public function register(): void {
		// After every stylesheet of the head is queued (wp_enqueue_scripts runs inside wp_head at priority 1) and before WordPress decides
		// (wp_maybe_inline_styles, added after it at the same priority); again for what was queued while the page rendered.
		add_action( 'wp_enqueue_scripts', array( self::class, 'mark' ), PHP_INT_MAX );
		add_action( 'wp_footer', array( self::class, 'mark' ), 0 );
		// Right after WordPress has written them into the page (wp_maybe_inline_styles, priority 1), before they print.
		add_action( 'wp_head', array( self::class, 'compact' ), 2 );
		add_action( 'wp_footer', array( self::class, 'compact' ), 2 );
	}

	/**
	 * The plugin's own sheets that WordPress wrote into the page, without their comments and spaces. Only the text WordPress read from
	 * the file (the first of what is printed after it), once, and only for a sheet of the plugin's assets/css folder.
	 */
	public static function compact(): void {
		if ( is_admin() || ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ) {
			return;
		}
		$styles = wp_styles();
		$own    = realpath( DX_UI_DIR . 'assets/css' );
		if ( $own === false ) {
			return;
		}
		$own = trailingslashit( wp_normalize_path( $own ) );
		foreach ( $styles->queue as $handle ) {
			$dep = $styles->registered[ $handle ] ?? null;
			if ( ! $dep instanceof \_WP_Dependency || $dep->src !== false || ! $styles->get_data( $handle, 'inlined_src' ) || $styles->get_data( $handle, 'dx_ui_compact' ) ) {
				continue;
			}
			$path = (string) $styles->get_data( $handle, 'path' );
			if ( $path === '' || ! str_starts_with( wp_normalize_path( $path ), $own ) || ! isset( $dep->extra['after'][0] ) || ! is_string( $dep->extra['after'][0] ) ) {
				continue;
			}
			$dep->extra['after'][0] = self::minify( $dep->extra['after'][0] );
			$styles->add_data( $handle, 'dx_ui_compact', true );
		}
	}

	/**
	 * A style sheet without its comments and the spaces nothing needs: a run of white space is one space, none is kept around { } ; and
	 * a comma, after a : or a (, before a ), nor a ; before a }. A quoted string and an escaped character (`\,` in a class name) are kept as they are and are never
	 * taken for one of those. A space that may mean something (a descendant selector, `a :hover`, `calc(1px + 2px)`) stays, and a
	 * comment right between two pieces stays as an empty one, so they are not read as one.
	 */
	public static function minify( string $css ): string {
		$out     = '';
		$last    = '';
		$space   = false;
		$comment = false;
		$n       = strlen( $css );
		// No space is needed after these, nor before those (one is before a : or a ( : `a :hover`, `and (min-width: …)`).
		$after  = array( '{', '}', ';', ',', ':', '(' );
		$before = array( '{', '}', ';', ',', ')' );
		$i       = 0;
		while ( $i < $n ) {
			$c = $css[ $i ];
			if ( $c === '/' && ( $css[ $i + 1 ] ?? '' ) === '*' ) {
				$end     = strpos( $css, '*/', $i + 2 );
				$i       = $end === false ? $n : $end + 2;
				$comment = true;
				continue;
			}
			if ( ctype_space( $c ) ) {
				$space = true;
				++$i;
				continue;
			}
			// The next piece, kept whole: a string, an escaped character, or one character.
			if ( $c === '"' || $c === "'" ) {
				$j = $i + 1;
				while ( $j < $n && $css[ $j ] !== $c && $css[ $j ] !== "\n" ) {
					$j += $css[ $j ] === '\\' ? 2 : 1;
				}
				$piece = substr( $css, $i, min( $j, $n - 1 ) - $i + 1 );
			} elseif ( $c === '\\' ) {
				$piece = substr( $css, $i, 2 );
			} else {
				$piece = $c;
			}
			if ( $piece === '}' && $last === ';' ) {
				$out = substr( $out, 0, -1 );
			}
			if ( $out !== '' && ! in_array( $last, $after, true ) && ! in_array( $piece, $before, true ) ) {
				if ( $space ) {
					$out .= ' ';
				} elseif ( $comment ) {
					$out .= '/**/';
				}
			}
			$space   = false;
			$comment = false;
			$out    .= $piece;
			$last    = $piece;
			$i      += strlen( $piece );
		}

		return $out;
	}

	/** Give each of the plugin's queued stylesheets, and those they need, the file WordPress may write into the page. */
	public static function mark(): void {
		if ( is_admin() ) {
			return;
		}
		/**
		 * Whether the plugin's small stylesheets are written into the page (WordPress decides which, by size).
		 *
		 * @param bool $on Default true.
		 */
		if ( ! (bool) apply_filters( 'dx_ui_inline_styles', true ) ) {
			return;
		}
		$styles = wp_styles();
		foreach ( array_values( $styles->queue ) as $handle ) {
			foreach ( self::with_deps( (string) $handle ) as $name ) {
				$path = self::path_of( $name );
				if ( $path === '' ) {
					continue;
				}
				$styles->add_data( $name, 'path', $path );
				// WordPress looks at the queue only: a sheet that is only another's dependency is queued too (it prints in the same place).
				if ( ! in_array( $name, $styles->queue, true ) && ! in_array( $name, $styles->done, true ) ) {
					wp_enqueue_style( $name );
				}
			}
		}
	}

	/**
	 * The local file of one of the plugin's stylesheets, '' for any other: under the plugin's folder or its folder in uploads, a .css
	 * file that exists.
	 */
	public static function path_of( string $handle ): string {
		$styles = wp_styles();
		$dep    = $styles->registered[ $handle ] ?? null;
		if ( ! $dep instanceof \_WP_Dependency || ! is_string( $dep->src ) || $dep->src === '' || $styles->get_data( $handle, 'path' ) ) {
			return '';
		}
		// A sheet for print or a narrow screen is not what the first paint waits for.
		if ( ! in_array( (string) ( $dep->args ?? 'all' ), array( '', 'all', 'screen' ), true ) || $styles->get_data( $handle, 'conditional' ) ) {
			return '';
		}
		$src     = (string) strtok( $dep->src, '?#' );
		$uploads = wp_upload_dir( null, false );
		$roots   = array(
			untrailingslashit( DX_UI_URL ) => untrailingslashit( DX_UI_DIR ),
			untrailingslashit( (string) $uploads['baseurl'] ) . '/dx-ui' => untrailingslashit( (string) $uploads['basedir'] ) . '/dx-ui',
		);
		foreach ( $roots as $url => $dir ) {
			$rest = self::under( $src, $url );
			if ( $rest === null || ! str_ends_with( strtolower( $rest ), '.css' ) || str_contains( $rest, '..' ) ) {
				continue;
			}
			$file = wp_normalize_path( $dir . $rest );
			$real = realpath( $file );
			$base = realpath( $dir );

			return $real !== false && $base !== false && str_starts_with( wp_normalize_path( $real ), trailingslashit( wp_normalize_path( $base ) ) ) && is_file( $real ) ? $real : '';
		}

		return '';
	}

	/**
	 * A handle with the handles it needs, the plugin's or not (path_of() decides), each once.
	 *
	 * @return array<int, string>
	 */
	private static function with_deps( string $handle, int $depth = 0 ): array {
		$dep = wp_styles()->registered[ $handle ] ?? null;
		if ( ! $dep instanceof \_WP_Dependency || $depth > 5 ) {
			return array();
		}
		$out = array( $handle );
		foreach ( (array) $dep->deps as $name ) {
			$out = array_merge( $out, self::with_deps( (string) $name, $depth + 1 ) );
		}

		return array_values( array_unique( $out ) );
	}

	/** The part of $src after $base (its scheme ignored: a site moved to https still holds the files), or null when it is not under it. */
	private static function under( string $src, string $base ): ?string {
		$strip = static fn( string $u ): string => (string) preg_replace( '#^(?:https?:)?//#i', '//', $u );
		$src   = $strip( $src );
		$base  = $strip( $base );

		return str_starts_with( $src, $base . '/' ) ? substr( $src, strlen( $base ) ) : null;
	}
}
