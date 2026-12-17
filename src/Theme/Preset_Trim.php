<?php
/**
 * A design's page carries the preset classes it uses, not every one the site has.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Theme;

/**
 * The canvas gives a design's page the theme's tokens (Blank_Template::enqueue_canvas(): the `--wp--preset--*` variables and the
 * `.has-{slug}-color` / `-background-color` / `-border-color` / `-gradient-background` / `-font-size` / `-font-family` classes). The
 * classes are three rules a colour, and a site whose designs added their colours to its palette has many: on Twenty Twenty-Five
 * with a few designs, 58 colours made 17 KB of rules on every page, of which a page used a handful.
 *
 * When WordPress hands over the whole page (6.9+: `wp_template_enhancement_output_buffer`), a rule of a preset class is left out when
 * the class is nowhere in the page but in its style sheets: not in an element's class, nor in an attribute or a script that may add it
 * later (a state's classes, `data-dxui-on`, `data-wp-class--…`). The variables, any other rule and any rule a selector of which is not
 * one preset class stay as they are. On an older WordPress, or with `dx_ui_trim_presets` off, the page keeps every rule.
 */
final class Preset_Trim {

	/** The style the canvas prints the tokens in (Blank_Template::enqueue_canvas()). */
	public const STYLE_ID = 'dx-ui-tokens-inline-css';

	public function register(): void {
		add_action( 'template_redirect', array( self::class, 'watch' ) );
	}

	/**
	 * On a page the canvas draws, the page is handed over when it is done.
	 */
	public static function watch(): void {
		if ( ! is_singular() || ! Blank_Template::is_canvas( (int) get_queried_object_id() ) ) {
			return;
		}
		/**
		 * Whether a design's page leaves out the rules of the preset classes (`.has-{slug}-color` and the like) it does not use.
		 *
		 * @param bool $trim    Leave them out (default true).
		 * @param int  $post_id The page.
		 */
		if ( ! (bool) apply_filters( 'dx_ui_trim_presets', true, (int) get_queried_object_id() ) ) {
			return;
		}
		add_filter( 'wp_template_enhancement_output_buffer', array( self::class, 'document' ) );
	}

	/**
	 * The whole page, its tokens without the preset rules it does not use.
	 *
	 * @param string|mixed $html
	 * @return string|mixed
	 */
	public static function document( $html ) {
		return is_string( $html ) ? self::trim( $html ) : $html;
	}

	/**
	 * A page with the rules of the preset classes it does not use left out of its tokens' style; the page as it was when it has no such
	 * style, or nothing in it to leave out.
	 */
	public static function trim( string $html ): string {
		if ( ! str_contains( $html, self::STYLE_ID ) ) {
			return $html;
		}

		// The page's style sheets, and the tokens among them.
		$tags   = new \WP_HTML_Tag_Processor( $html );
		$sheets = '';
		$tokens = null;
		while ( $tags->next_tag( array( 'tag_name' => 'STYLE' ) ) ) {
			$text    = $tags->get_modifiable_text();
			$sheets .= $text . "\n";
			if ( $tokens === null && $tags->get_attribute( 'id' ) === self::STYLE_ID ) {
				$tokens = $text;
			}
		}
		if ( $tokens === null || $tokens === '' ) {
			return $html;
		}

		// A preset class is used when the page names it more often than its style sheets do.
		$in_page   = self::count_presets( $html );
		$in_sheets = self::count_presets( $sheets );
		$used      = static fn( string $name ): bool => ( $in_page[ $name ] ?? 0 ) > ( $in_sheets[ $name ] ?? 0 );

		$kept = self::rules_kept( $tokens, $used );
		if ( $kept === $tokens ) {
			return $html;
		}

		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_name' => 'STYLE' ) ) ) {
			if ( $tags->get_attribute( 'id' ) === self::STYLE_ID ) {
				return $tags->set_modifiable_text( $kept ) ? $tags->get_updated_html() : $html;
			}
		}

		return $html;
	}

	/**
	 * The tokens without each rule whose selectors are all preset classes the page does not use; the rest byte for byte.
	 *
	 * @param callable(string): bool $used
	 */
	public static function rules_kept( string $css, callable $used ): string {
		// A rule with no block inside it, after the start, a `{` or a `}`: its selector, then its declarations.
		$out = preg_replace_callback(
			'/(?:(?<=[{}])|^)([^{}]*)\{[^{}]*\}/',
			static function ( array $m ) use ( $used ): string {
				$selectors = array_map( 'trim', explode( ',', $m[1] ) );
				foreach ( $selectors as $selector ) {
					if ( preg_match( '/^\.(has-[A-Za-z0-9_-]+)$/', $selector, $class ) !== 1 || $used( $class[1] ) ) {
						return $m[0];
					}
				}

				return '';
			},
			$css
		);

		return is_string( $out ) ? $out : $css;
	}

	/**
	 * How many times each word that may be a preset class (`has-…`) is in a text, also at the end of a longer one
	 * (`data-wp-class--has-x-color`). The page and its sheets are counted alike, so a word read too many times keeps a rule, never drops one.
	 *
	 * @return array<string, int>
	 */
	private static function count_presets( string $text ): array {
		preg_match_all( '/has-[A-Za-z0-9_-]+/', $text, $m );

		return array_count_values( $m[0] );
	}
}
