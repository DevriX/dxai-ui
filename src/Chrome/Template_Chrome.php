<?php
/**
 * What the DX template draws around a page: the design's header, its footer.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Chrome;

use DX_UI\Pages\Section_Library;
use DX_UI\Structures\Design_Attach;
use DX_UI\Structures\Page_Scope;
use DX_UI\Theme\Blank_Template;

/**
 * The DX template (`templates/dxui-template.php`) draws the page as a template does: the header, then the page's content, then the footer.
 * The header is the design's own, filled from Appearance > Menus (Site_Header_Block); the footer is the design's frame around the
 * widgets of Appearance > Widgets (Site_Footer_Block). A page stores its body only — nothing of the chrome is in its content, so nothing
 * of it can be edited, moved or deleted by editing the page.
 *
 * It is the same markup, in the same element, as DX Blank's. DX Blank puts the chrome into the content as it renders (Page_Chrome),
 * where the page's scope element (Page_Scope) wraps it with the rest; here the template opens that element, draws the chrome and the
 * content inside it, and closes it, so every rule scoped to the design, and the design's state machine, which reads one scope element,
 * see the same page. The two cases of a page:
 *
 *  - a design's page (its Home, or a page made from it): one scope element around the skip link, the header, the content and the
 *    footer. What the page lacks of them is what it is drawn with (Page_Chrome::added()); a page that carries its own header or footer
 *    in its content (the shape a Home has on a classic theme) keeps it, and nothing is drawn twice.
 *  - any other page given the template, and every page a theme draws with the site's header and footer (DX Base's header.php and
 *    footer.php call site_header() and site_footer()): the site's header and footer, each in the scope element of the design they were
 *    installed from, around the content as it is. A fixed header leaves its place to a box the page does not carry, so the skip link
 *    and the box the design kept (site_lead()) are drawn before the header, with their rules.
 *
 * The skip link and the box that holds the place of a fixed header open a design's Home, before its header. They travel with it, so the
 * template draws them first; when a page's content has lost them (the box is an empty block, and an editor deletes it) the import's
 * copy (LEAD_META, on the design's page) takes their place, so the content never starts under a fixed header.
 */
final class Template_Chrome {

	/** On the design's page: the skip link and the header spacer as the import found them at the top of its Home. */
	public const LEAD_META = '_dx_ui_chrome_lead';

	/** The page being drawn, 0 outside open() … close(). */
	private static int $post = 0;

	/** Whether the template opened the scope element, so Page_Scope leaves the content alone. */
	private static bool $wrapped = false;

	/** The page's content as stored, and what remains of it once the opening blocks are drawn before the header. */
	private static string $raw  = '';
	private static string $body = '';

	/** The footer's markup, drawn at close(), and the design scope it belongs to (site chrome only). */
	private static string $footer       = '';
	private static int $footer_scope    = 0;

	/** Whether open() opened the page's <main>, for close() to end. */
	private static bool $main = false;

	/**
	 * The folders of WordPress's and the plugin's code (own_roots()), once a request.
	 *
	 * @var array<int, string>|null
	 */
	private static ?array $own_roots = null;

	public function register(): void {
		// The content the template asks for is the page's, less the blocks open() has drawn before the header. Before do_blocks (9).
		add_filter( 'the_content', array( self::class, 'body' ), 7 );
		// The skip link a page lost and the template draws from the import's copy needs its rule like any other block.
		add_filter( 'dx_ui_style_rules_markup', array( self::class, 'rules_markup' ), 10, 2 );
	}

	/**
	 * Whether the template draws this page, and so opened the scope element around it: Page_Scope leaves its content alone then.
	 */
	public static function wraps( int $post_id ): bool {
		return self::$wrapped && self::$post === $post_id;
	}

	/**
	 * Draw what comes before the page's content: the scope element, the skip link, the header.
	 */
	public static function open( int $post_id ): void {
		self::reset();
		if ( ! Blank_Template::is_canvas( $post_id ) ) {
			return;
		}
		self::$post = $post_id;
		self::$raw  = (string) get_post_field( 'post_content', $post_id );
		$scope      = Design_Attach::scope_for( $post_id );
		$design     = $scope > 0 && ! Design_Attach::attached( $post_id );

		if ( Page_Chrome::composes( $post_id ) ) {
			$added = Page_Chrome::added( $post_id, self::$raw );
			$home  = $scope;
		} else {
			$added = self::site_chrome();
			$home  = 0;
		}
		self::$wrapped = $design;
		self::$body    = self::$raw;
		$lead          = '';
		if ( $added['header'] !== '' ) {
			// The skip link and the header spacer stay where the design had them: before the header.
			list( $lead, self::$body ) = Section_Library::split_lead( self::$raw );
			$lead                      = self::with_kept( $lead, $home > 0 ? self::kept_lead( $post_id ) : self::site_lead() );
			if ( $home < 1 ) {
				self::rules_for( $lead, self::header_scope( 0 ) );
			}
		}
		self::$footer = $added['footer'];

		if ( $design ) {
			echo Page_Scope::open( $post_id, $scope ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built.
		}
		$top = trim( $lead . "\n" . $added['header'] );
		if ( $top !== '' ) {
			echo self::drawn( $top, $design ? 0 : self::header_scope( $home ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the design's own block markup, rendered.
		}
		self::$footer_scope = $design ? 0 : self::footer_scope( $home );
		// The page's own content is its <main>: the header above it and the footer below are the page's banner and its footer, not part
		// of it (inside <main> they were neither, for a screen reader; Taylored Restoration's pages on the team's network, 2026-10-16).
		echo self::main_open( self::$raw ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed tag.
		self::$main = true;
	}

	/**
	 * Draw what comes after the page's content: the footer, and the end of the scope element.
	 */
	public static function close( int $post_id ): void {
		if ( self::$post < 1 || self::$post !== $post_id ) {
			return;
		}
		if ( self::$main ) {
			echo '</main>';
			self::$main = false;
		}
		if ( self::$footer !== '' ) {
			echo \DX_UI\Media\Image_Loading::below( self::drawn( self::$footer, self::$footer_scope ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the design's own block markup, rendered.
		}
		if ( self::$wrapped ) {
			echo '</div>';
		}
		self::reset();
	}

	/**
	 * The page's <main>: with the id a skip link goes to (`#main`) when nothing on the page has it — a page made from the Home's sections
	 * may not carry the Home's first section, which had it — and without one when something does (an id is the page's once).
	 */
	public static function main_open( string $content ): string {
		$has = str_contains( $content, 'id="main"' ) || str_contains( $content, '"anchor":"main"' );

		// dxui-main: the design's rules for its root's children reach the content through it (Css_Scoper::CONTENT).
		return $has ? '<main class="dxui-main">' : '<main id="main" class="dxui-main">';
	}

	/**
	 * DX Blank's page as it is drawn: the header and footer Page_Chrome added around the content stand outside its <main> (Page_Chrome::inject()
	 * marks where the content is); content that was given none, or carries a <main> of its own, is drawn as it is, in <main> when it has none.
	 */
	public static function in_main( int $post_id, string $html ): string {
		if ( str_contains( $html, Page_Chrome::MAIN_OPEN ) ) {
			$main = self::main_open( (string) get_post_field( 'post_content', $post_id ) );

			return str_replace( array( Page_Chrome::MAIN_OPEN, Page_Chrome::MAIN_CLOSE ), array( $main, '</main>' ), $html );
		}

		return preg_match( '/<main\b/i', $html ) === 1 ? $html : self::main_open( (string) get_post_field( 'post_content', $post_id ) ) . $html . '</main>';
	}

	/**
	 * The page's content for `the_content`, less the blocks that open it when they were drawn before the header.
	 *
	 * @param string|mixed $content
	 * @return string|mixed
	 */
	public static function body( $content ) {
		if ( self::$post < 1 || ! is_string( $content ) || $content !== self::$raw || self::$body === self::$raw ) {
			return $content;
		}

		return self::$body;
	}

	/**
	 * Style_Rules' extra markup for a page of the DX template whose opening blocks are not in its content any more: the import's copy
	 * is drawn instead, and its rules are written with the page's.
	 *
	 * @param array<int, string>|mixed $markups
	 * @param int|mixed                $post_id
	 * @return array<int, string>|mixed
	 */
	public static function rules_markup( $markups, $post_id = 0 ) {
		$post_id = (int) $post_id;
		if ( ! is_array( $markups ) || $post_id < 1 || ! Blank_Template::is_canvas( $post_id ) || ! Page_Chrome::composes( $post_id ) ) {
			return $markups;
		}
		$raw = (string) get_post_field( 'post_content', $post_id );
		if ( Page_Chrome::added( $post_id, $raw )['header'] === '' ) {
			return $markups;
		}
		list( $lead ) = Section_Library::split_lead( $raw );
		$whole        = self::with_kept( $lead, self::kept_lead( $post_id ) );
		if ( $whole !== $lead ) {
			$markups[] = $whole;
		}

		return $markups;
	}

	/**
	 * The site's header as a theme's header.php draws it (DX Base): the one installed from Appearance > Menus, in the scope element of
	 * the design it came from, as the content filters make it. '' when the site has none installed.
	 */
	public static function site_header(): string {
		$markup = self::site_chrome()['header'];
		if ( $markup === '' ) {
			return '';
		}
		// A fixed header leaves its place to a box in the page, which a page of no design does not carry: the design's copy of it, and of the
		// skip link, goes first.
		$lead = self::site_lead();
		self::rules_for( $lead, self::header_scope( 0 ) );

		return self::drawn( trim( $lead . "\n" . $markup ), self::header_scope( 0 ) );
	}

	/**
	 * The site's footer as a theme's footer.php draws it: the design's frame around the widgets of Appearance > Widgets, in the scope
	 * element of the design it came from. '' when the site has none installed.
	 */
	public static function site_footer(): string {
		$markup = self::site_chrome()['footer'];

		return $markup === '' ? '' : \DX_UI\Media\Image_Loading::below( self::drawn( $markup, self::footer_scope( 0 ) ) );
	}

	/**
	 * Keep the skip link and the header spacer a design's Home opens with, as the import found them, so a Home that loses them — the
	 * spacer is an empty block, and deleting it is a click — is drawn with them still. Called by the import, after the chrome is written.
	 */
	public static function remember_lead( int $home ): void {
		if ( $home < 1 ) {
			return;
		}
		list( $lead ) = Section_Library::split_lead( (string) get_post_field( 'post_content', $home ) );
		if ( $lead !== '' ) {
			update_post_meta( $home, self::LEAD_META, wp_slash( $lead ) );
		}
	}

	/**
	 * The page's opening blocks with the ones it lost put back: the import's copy supplies the skip link, or the header spacer, that the
	 * page no longer has, in the order the design had them, and the blocks the page has are its own.
	 */
	private static function with_kept( string $lead, string $kept ): string {
		if ( $kept === '' ) {
			return $lead;
		}
		$own  = Section_Library::lead_blocks( $lead );
		$have = array_column( $own, 'kind' );
		$out  = array();
		// Islands the page has come first; the skip link and the spacer follow in the order of the import's copy.
		foreach ( $own as $block ) {
			if ( $block['kind'] === 'other' ) {
				$out[] = $block['markup'];
			}
		}
		foreach ( Section_Library::lead_blocks( $kept ) as $block ) {
			if ( $block['kind'] === 'other' ) {
				continue;
			}
			$mine = null;
			foreach ( $own as $candidate ) {
				if ( $candidate['kind'] === $block['kind'] ) {
					$mine = $candidate['markup'];
					break;
				}
			}
			$out[] = in_array( $block['kind'], $have, true ) && null !== $mine ? $mine : $block['markup'];
		}
		// A skip link or a spacer the page has and the copy lacks stays, after the others.
		$kept_kinds = array_column( Section_Library::lead_blocks( $kept ), 'kind' );
		foreach ( $own as $block ) {
			if ( $block['kind'] !== 'other' && ! in_array( $block['kind'], $kept_kinds, true ) ) {
				$out[] = $block['markup'];
			}
		}

		return trim( implode( "\n\n", $out ) );
	}

	/** The opening blocks of the design the site's header came from, for a page of no design: its skip link and its header spacer. */
	private static function site_lead(): string {
		$scope = self::header_scope( 0 );

		return $scope > 0 ? (string) get_post_meta( $scope, self::LEAD_META, true ) : '';
	}

	/** The rules of blocks the template draws that no page's content carries: written with the page's styles, in the design's scope. */
	private static function rules_for( string $markup, int $scope ): void {
		if ( $markup !== '' && ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			\DX_UI\Blocks\Style_Rules::attach_markup( $markup, $scope );
		}
	}

	/** The copy the import kept of the blocks that open a design's Home, '' when it kept none. */
	private static function kept_lead( int $post_id ): string {
		return (string) get_post_meta( Page_Chrome::scope_of( $post_id ), self::LEAD_META, true );
	}

	/**
	 * The site's own header and footer, for a page of no design: the ones installed from Appearance > Menus and Appearance > Widgets.
	 *
	 * @return array{header: string, footer: string}
	 */
	private static function site_chrome(): array {
		return array(
			'header' => null !== Header_Template::stored() ? Site_Header_Block::MARKUP : '',
			'footer' => Footer_Template::get() !== array() ? Site_Footer_Block::MARKUP : '',
		);
	}

	/** The design the site's header was installed from: its scope page. */
	private static function header_scope( int $home ): int {
		if ( $home > 0 ) {
			return 0;
		}
		$spec = Header_Template::stored();

		return null === $spec ? 0 : Header_Template::scope_of( $spec );
	}

	/** The design the site's footer was installed from: its scope page. */
	private static function footer_scope( int $home ): int {
		if ( $home > 0 ) {
			return 0;
		}

		return Site_Footer_Block::scope( Footer_Template::get() );
	}

	/**
	 * Markup as the content filters make it, in its own scope element when it is not drawn inside the page's: the same filters that
	 * made the header and the footer part of the content under DX Blank (wptexturize, the image attributes), in the same order.
	 */
	private static function drawn( string $markup, int $scope ): string {
		// A page of the design's site drawn with its Home's header and footer: in the page's own numbers for their interactive elements.
		$html = Page_Chrome::own_ids( self::$post, self::as_content( $markup ) );
		if ( $scope < 1 ) {
			return $html;
		}

		return Page_Scope::open( $scope, $scope ) . $html . '</div>';
	}

	/**
	 * Markup through `the_content` with the callbacks of WordPress and of the plugin only, at their priorities.
	 *
	 * The header and the footer are not the page's content, but they are made of blocks and words as it is, and the plugin's own
	 * filters read `the_content` (the pictures, the rules, the links, the scope). Every callback on it ran on them too, so a plugin that
	 * adds to a post's content (share buttons, an ad, related posts, a reading time) added it to the header and to the footer, and
	 * each ran three times a view. While they are drawn, the filter holds the callbacks defined in WordPress (wp-includes) and in the
	 * plugin (src/) that the site has on it, and nothing else; then it is the site's again, as it was. A callback a site took off stays
	 * off, and `dx_ui_chrome_content_callback` keeps another.
	 */
	private static function as_content( string $markup ): string {
		global $wp_filter;
		$hook = $wp_filter['the_content'] ?? null;
		if ( ! $hook instanceof \WP_Hook ) {
			return (string) apply_filters( 'the_content', $markup );
		}
		$own = new \WP_Hook();
		foreach ( $hook->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$keep = self::is_own( $callback['function'] );

				/**
				 * Whether a callback of `the_content` runs on the header and the footer the DX template draws.
				 *
				 * @param bool     $keep     Whether it is WordPress's or the plugin's.
				 * @param callable $callback The callback.
				 * @param int      $priority Its priority.
				 */
				if ( (bool) apply_filters( 'dx_ui_chrome_content_callback', $keep, $callback['function'], (int) $priority ) ) {
					$own->add_filter( 'the_content', $callback['function'], (int) $priority, (int) $callback['accepted_args'] );
				}
			}
		}
		$wp_filter['the_content'] = $own; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back below.
		try {
			$html = (string) apply_filters( 'the_content', $markup );
		} finally {
			$wp_filter['the_content'] = $hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the site's own, as it was.
		}

		return $html;
	}

	/**
	 * Whether a callback is defined in WordPress (wp-includes) or in the plugin's code (src/).
	 *
	 * A callback's file is where PHP found it, with every link in its path followed; ABSPATH and DX_UI_DIR are as wp-config.php and
	 * the plugin spell them. Where wp-includes is a link (a shared copy of WordPress, a deploy that links its release), the two did
	 * not agree: every callback of WordPress was taken for another plugin's, and the header and the footer were drawn without
	 * their blocks. Each folder is compared both ways (own_roots()).
	 *
	 * @param mixed                  $callback
	 * @param array<int, string>|null $roots The folders, ending in a slash; own_roots() when null.
	 */
	private static function is_own( $callback, ?array $roots = null ): bool {
		try {
			if ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && ( is_object( $callback[0] ) || is_string( $callback[0] ) ) ) {
				$reflection = new \ReflectionMethod( $callback[0], (string) $callback[1] );
			} elseif ( is_string( $callback ) || $callback instanceof \Closure ) {
				$reflection = new \ReflectionFunction( $callback );
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$reflection = new \ReflectionMethod( $callback, '__invoke' );
			} else {
				return false;
			}
		} catch ( \ReflectionException $e ) {
			return false;
		}
		$file = $reflection->getFileName();
		if ( false === $file ) {
			return false;
		}
		$file = wp_normalize_path( $file );
		foreach ( $roots ?? self::own_roots() as $root ) {
			if ( str_starts_with( $file, $root ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The folders a callback of WordPress or of the plugin is defined in: wp-includes and the plugin's src/, as written and as PHP
	 * reads a file in them (roots()), and the folders PHP loaded `add_filter()` and this class from, which are spelled the way a
	 * callback's file is, whatever the links, even where realpath() may not look (open_basedir).
	 *
	 * @return array<int, string>
	 */
	private static function own_roots(): array {
		if ( self::$own_roots === null ) {
			$core            = ( new \ReflectionFunction( 'add_filter' ) )->getFileName();
			$found           = array( dirname( __DIR__ ) );
			$found[]         = false === $core ? '' : dirname( $core );
			self::$own_roots = array_values(
				array_unique(
					array_merge(
						self::roots( ABSPATH . 'wp-includes', DX_UI_DIR . 'src' ),
						array_map( static fn( string $dir ): string => trailingslashit( wp_normalize_path( $dir ) ), array_filter( $found ) )
					)
				)
			);
		}

		return self::$own_roots;
	}

	/**
	 * Folders as written and as their links lead (realpath()), each ending in a slash, for is_own().
	 *
	 * @return array<int, string>
	 */
	public static function roots( string ...$dirs ): array {
		$roots = array();
		foreach ( $dirs as $dir ) {
			foreach ( array( $dir, (string) realpath( $dir ) ) as $path ) {
				if ( '' !== $path ) {
					$roots[] = trailingslashit( wp_normalize_path( $path ) );
				}
			}
		}

		return array_values( array_unique( $roots ) );
	}

	private static function reset(): void {
		self::$post         = 0;
		self::$wrapped      = false;
		self::$raw          = '';
		self::$body         = '';
		self::$footer       = '';
		self::$footer_scope = 0;
		self::$main         = false;
	}
}
