<?php
/**
 * The plugin's canvas templates, so generated designs are not wrapped in theme chrome.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Theme;

use DX_UI\Structures\Page_Scope;

/**
 * How a design's page is drawn. On the plugin's two canvas templates the theme draws nothing around the page (`body.dx-ui-blank`) and the
 * design's own header and footer are drawn around it:
 *
 *  - `dxui-template.php`, the DX template: what a design's pages are given at import. The template draws the design's header, filled from
 *    Appearance > Menus, and its footer, around Appearance > Widgets (Template_Chrome).
 *  - `dxui-blank.php`, DX Blank: the header and the footer are put into the page's content as it renders (Page_Chrome). Every site
 *    imported before the DX template has pages on it, and they render exactly as they did.
 *
 * On a template of the theme's own — its Default template — the theme draws the page: its header and footer, the team's on its other
 * sites, from the same Menus and Widgets, and the design's sections between them, kept off the theme's CSS (Theme_Fence) so they look as
 * on the canvas. 0.4.0-beta.45 drew a design's page on the Default template as the DX template does; that took the theme's header and
 * footer off pages the team had moved to the Default template for them, and it is off again unless a site asks for it
 * (`dx_ui_default_template_draws_design`).
 */
final class Blank_Template {

	/** DX Blank: the chrome is added to the content as it renders (Page_Chrome). Kept for the pages of every earlier import. */
	public const SLUG = 'dxui-blank.php';

	/** The DX template: the chrome is drawn by the template (Template_Chrome). */
	public const TEMPLATE = 'dxui-template.php';

	/** The theme's Default template, as `_wp_page_template` stores it. A design's page on it is drawn as on the DX template. */
	public const DEFAULT = 'default';

	/** The theme's styles a canvas page goes without: theme.json's, and core's defaults for a classic theme. */
	private const THEME_SHEETS = array( 'global-styles', 'classic-theme-styles' );

	/**
	 * The two canvas template files.
	 *
	 * @return array<int, string>
	 */
	public static function slugs(): array {
		return array( self::SLUG, self::TEMPLATE );
	}

	/** Whether a template slug is one of the canvas template files. */
	public static function is_canvas_slug( string $slug ): bool {
		return in_array( $slug, self::slugs(), true );
	}

	/** Whether a page renders on a canvas: one of the canvas templates, or a design's page on the Default template. */
	public static function is_canvas( int $post_id ): bool {
		return $post_id > 0 && ( self::is_canvas_slug( (string) get_page_template_slug( $post_id ) ) || self::draws_default( $post_id ) );
	}

	/**
	 * Whether a page is a design's own: a page the import made (its Home or a page of the design's site), or one made from it later. A
	 * theme page that holds blocks copied from a design is not: it is the theme's, and the theme draws it (Design_Attach).
	 */
	public static function is_design_page( int $post_id ): bool {
		return $post_id > 0
			&& ( (int) get_post_meta( $post_id, Page_Scope::META, true ) > 0 || (string) get_post_meta( $post_id, '_dx_ui_generated_page', true ) === '1' );
	}

	/**
	 * Whether a page on the theme's Default template is drawn as the DX template draws it: a design's page.
	 */
	public static function draws_default( int $post_id ): bool {
		if ( $post_id < 1 || 'page' !== get_post_type( $post_id ) || (string) get_page_template_slug( $post_id ) !== '' || ! self::is_design_page( $post_id ) ) {
			return false;
		}

		return self::default_draws( $post_id );
	}

	/**
	 * Whether the Default template draws a design's page with the design's header and footer, or leaves it to the theme (the default).
	 */
	private static function default_draws( int $post_id ): bool {
		/**
		 * Whether a design's page on the theme's Default template is drawn as the DX template draws it — the design's header from
		 * Appearance > Menus, its footer around Appearance > Widgets, the theme's own header and footer and its style sheets left out —
		 * or by the theme, as any page of its own (the default: the theme's header and footer, the design's sections kept off its CSS).
		 *
		 * @param bool $draws   Draw it as the design (default false).
		 * @param int  $post_id The page, 0 when the import asks which template to give a new page.
		 */
		return (bool) apply_filters( 'dx_ui_default_template_draws_design', false, $post_id );
	}

	/**
	 * The template values that draw a page as the design: the canvas templates, and the Default template ('' and 'default', as the editor
	 * and the meta name it) for a design's page. The editor's canvas follows the template picked in the inspector with it.
	 *
	 * @return array<int, string>
	 */
	public static function drawn_slugs( int $post_id ): array {
		$slugs = self::slugs();
		if ( 'page' === get_post_type( $post_id ) && self::is_design_page( $post_id ) && self::default_draws( $post_id ) ) {
			$slugs[] = '';
			$slugs[] = self::DEFAULT;
		}

		return $slugs;
	}

	/**
	 * The template a design's pages are given when they are made: the DX template. `dx_ui_default_template` can name DX Blank, or the
	 * theme's Default template ('default') for a site whose pages show the theme's header and footer.
	 */
	public static function default_slug(): string {
		/**
		 * The template a design's pages are given when they are made.
		 *
		 * @param string $slug 'dxui-template.php' (the default), 'dxui-blank.php', or 'default' (the theme's Default template: the theme's
		 *                     header and footer, the design's sections kept off its CSS).
		 */
		$slug = apply_filters( 'dx_ui_default_template', self::TEMPLATE );

		// Whatever a filter returns: only one of the three is taken.
		return in_array( $slug, array( self::DEFAULT, self::SLUG, self::TEMPLATE ), true ) ? $slug : self::TEMPLATE;
	}

	public function register(): void {
		add_filter( 'theme_page_templates', array( $this, 'register_template' ) );
		add_filter( 'template_include', array( $this, 'include_template' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_canvas' ), 100 );
		// Just before <head>'s styles print, and before the late ones in the footer.
		add_action( 'wp_print_styles', array( $this, 'empty_theme_sheets' ), PHP_INT_MAX );
		add_action( 'wp_print_footer_scripts', array( $this, 'empty_theme_sheets' ), 9 );
	}

	/**
	 * @param array<string, string> $templates
	 * @return array<string, string>
	 */
	public function register_template( array $templates ): array {
		$templates[ self::TEMPLATE ] = __( 'DX Template (header from Menus, footer from Widgets)', 'dx-ui' );
		$templates[ self::SLUG ]     = __( 'DX Blank (earlier imports)', 'dx-ui' );

		return $templates;
	}

	public function include_template( string $template ): string {
		if ( ! is_singular() ) {
			return $template;
		}

		$post_id = (int) get_queried_object_id();
		$slug    = (string) get_page_template_slug( $post_id );
		if ( ! self::is_canvas_slug( $slug ) ) {
			if ( ! self::draws_default( $post_id ) ) {
				return $template;
			}
			// A design's page on the Default template: the DX template draws it.
			$slug = self::TEMPLATE;
		}

		$path = DX_UI_DIR . 'templates/' . $slug;

		return is_readable( $path ) ? $path : $template;
	}

	public function enqueue_canvas(): void {
		if ( ! is_singular() || ! self::is_canvas( (int) get_queried_object_id() ) ) {
			return;
		}

		wp_enqueue_style(
			'dx-ui-blank-canvas',
			DX_UI_URL . 'assets/css/blank-canvas.css',
			array(),
			DX_UI_VERSION
		);

		foreach ( self::THEME_SHEETS as $handle ) {
			wp_dequeue_style( $handle );
		}

		/*
		 * …and give back the one part of global styles a converted page needs:
		 * the TOKENS, without the theme's styling.
		 *
		 * Dropping 'global-styles' is what keeps Twenty Twenty-Five off these
		 * pages, and it has to stay: re-enabling that sheet measured +1,103px at
		 * 1280 and +2,055px at 390 on H2O Away, 1,026px of it from the theme's
		 * 1.2rem block gap alone, with the rest in body typography and heading
		 * line-height. But the same dequeue also took away every
		 * `--wp--preset--*` custom property and every `.has-*-color` class —
		 * which meant no design token set in theme.json or in Styles could ever
		 * reach a converted page, and changing a brand colour once was
		 * impossible by construction.
		 *
		 * 'variables' is exactly those custom properties (all `--wp--preset--*`
		 * — colour, font size, spacing, shadow, gradient, font family — and no
		 * `--wp--style--*`, so no block gap rides along), and 'presets' is the
		 * `.has-{slug}-color` / `-background-color` / `-font-size` classes. Both
		 * are inert until something uses them: a variable does nothing unless
		 * read, and a preset class matches nothing until a block carries it. So
		 * this is pixel-neutral for every page that exists today, and it is the
		 * channel every token-driven block will use. The page as it is served
		 * keeps only the preset classes it uses (Preset_Trim, WordPress 6.9+).
		 */
		$tokens = wp_get_global_stylesheet( array( 'variables', 'presets' ) );
		if ( $tokens !== '' ) {
			wp_register_style( 'dx-ui-tokens', false, array(), DX_UI_VERSION );
			wp_enqueue_style( 'dx-ui-tokens' );
			wp_add_inline_style( 'dx-ui-tokens', $tokens );
		}
	}

	/**
	 * The theme's sheets stay off a canvas page also when another style asks for them. Dequeued, a handle still prints when a
	 * style that prints names it as a dependency, and core's block custom CSS (a block's "Additional CSS", WordPress 7.0) is
	 * registered with `global-styles` as one: a block with CSS of its own — the plugin's YouTube facade has some, and anyone can
	 * type some in the editor — brought the whole theme.json sheet back at the end of the page, Twenty Twenty-Five's 1.2rem
	 * block gap with it (a design's header moved 19px down from the top). Each handle stays registered, so what depends on it
	 * still prints, and has nothing left to print itself.
	 */
	public function empty_theme_sheets(): void {
		if ( ! is_singular() || ! self::is_canvas( (int) get_queried_object_id() ) ) {
			return;
		}
		$styles = wp_styles();
		foreach ( self::THEME_SHEETS as $handle ) {
			if ( isset( $styles->registered[ $handle ] ) && ! in_array( $handle, $styles->done, true ) ) {
				wp_deregister_style( $handle );
				wp_register_style( $handle, false, array(), DX_UI_VERSION );
			}
		}
	}
}
