<?php
/**
 * A design's Lucide icons drawn on the server, as lucide.createIcons() draws them in the browser.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Blocks;

/**
 * An icon of a converted design is `<i data-lucide="arrow-right" class="h-4 w-4"></i>` in the page's markup, and the
 * browser drew it: the page loaded the whole of Lucide (assets/vendor/lucide.min.js, 373 KB, every one of its 1,861
 * icons) and createIcons() replaced each `<i>` with its <svg> once the script had run. Until then every icon was an
 * empty inline box, so a button's label moved when its arrow arrived, and the icons were the last thing on the page to
 * appear.
 *
 * The same <svg> is written into the HTML as the block renders, attribute for attribute: Lucide's defaults, then
 * `data-lucide`, the `stroke-width` the runtime asks for, the element's own attributes over them, and the class Lucide
 * composes (`lucide lucide-{name}` and the element's classes, each once). A page whose icons are all known then needs
 * no script for them (Assets::enqueue_lucide()). An icon it cannot draw — a name this Lucide does not have — is left as
 * it was, and the browser draws it as before: the runtime loads Lucide when an `<i data-lucide>` is still on the page.
 *
 * Only as the front end renders: the block editor keeps the `<i>`, which is what the blocks save.
 */
final class Lucide_Icons {

	/** The icons, generated from the bundled Lucide by bin/build-lucide-icons.cjs. */
	private const DATA = 'assets/vendor/lucide-icons.php';

	/** What lucide.createIcons() puts on every icon before the element's own attributes (lucide v0.544.0). */
	private const DEFAULTS = array(
		'xmlns'           => 'http://www.w3.org/2000/svg',
		'width'           => '24',
		'height'          => '24',
		'viewBox'         => '0 0 24 24',
		'fill'            => 'none',
		'stroke'          => 'currentColor',
		'stroke-width'    => '2',
		'stroke-linecap'  => 'round',
		'stroke-linejoin' => 'round',
	);

	/**
	 * An empty `<i>` element that carries `data-lucide`: its attributes in group 1. Quoted values may hold `>`.
	 */
	private const ELEMENT = '#<i\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*?\bdata-lucide\s*=(?:[^>"\']|"[^"]*"|\'[^\']*\')*)>\s*</i>#i';

	/** @var array<string, string>|null */
	private static ?array $icons = null;

	public function register(): void {
		add_filter( 'render_block', array( $this, 'render_block' ), 20 );
	}

	/**
	 * A block's output with its icons drawn, on the front end.
	 *
	 * Leaves first: a block's inner blocks are rendered (and drawn) before it, so a parent meets <svg>, not `<i>`, and
	 * nothing is drawn twice.
	 *
	 * @param mixed $content The block's HTML.
	 * @return mixed
	 */
	public function render_block( $content ) {
		if ( ! is_string( $content ) || false === stripos( $content, 'data-lucide' ) || is_admin() || self::is_rest() || ! self::draws_here() ) {
			return $content;
		}

		return self::draw( $content );
	}

	/**
	 * Whether the page being viewed shows a design, where the server draws its icons: a design's own page or a page on a canvas
	 * template, or an ordinary page holding blocks copied from a design (Design_Attach). Anywhere else an icon is left as it was
	 * saved, and Lucide draws it in the browser (Assets::enqueue_lucide()).
	 */
	public static function draws_here(): bool {
		if ( ! is_singular() ) {
			return false;
		}
		$id = (int) get_queried_object_id();

		return $id > 0 && ( \DX_UI\Theme\Blank_Template::is_design_page( $id ) || \DX_UI\Theme\Blank_Template::is_canvas( $id ) || \DX_UI\Structures\Design_Attach::source_for( $id ) > 0 );
	}

	/** $html with every `<i data-lucide>` whose icon is known replaced by its <svg>; as it was when the pattern cannot run. */
	public static function draw( string $html ): string {
		if ( false === stripos( $html, 'data-lucide' ) || self::icons() === array() ) {
			return $html;
		}

		return preg_replace_callback(
			self::ELEMENT,
			static function ( array $m ): string {
				return self::svg( (string) $m[1] ) ?? $m[0];
			},
			$html
		) ?? $html;
	}

	/**
	 * Whether $html holds an icon the server does not draw: one whose name this Lucide does not have, or any at all when
	 * the icon data is not there. The page then needs Lucide in the browser for it.
	 */
	public static function needs_script( string $html ): bool {
		if ( false === stripos( $html, 'data-lucide' ) ) {
			return false;
		}
		if ( self::icons() === array() ) {
			return true;
		}
		if ( preg_match_all( self::ELEMENT, $html, $all ) === false ) {
			return true;
		}
		foreach ( $all[1] as $attrs ) {
			if ( self::svg( (string) $attrs ) === null ) {
				return true;
			}
		}
		// A `data-lucide` on anything but an empty `<i>` or an <svg> already drawn: lucide would draw it, the server does not.
		$elements = (int) preg_match_all( '/<(?!svg\b)[a-z][a-z0-9-]*\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*?\bdata-lucide\s*=/i', $html );

		return $elements > count( $all[1] );
	}

	/**
	 * The <svg> lucide.createIcons() makes from an element with these attributes, or null when it is not an icon this
	 * Lucide has.
	 *
	 * Mirrors lucide v0.544.0's replaceElement(): `{ ...defaults, 'data-lucide': name, ...attrs, ...element }`, the
	 * element's attributes as the browser reads them (lower-cased names, the first of a repeated one), and `class` set to
	 * the joined, trimmed, de-duplicated `lucide`, `lucide-{name}` and the element's own classes, where `class` stood.
	 */
	private static function svg( string $attrs ): ?string {
		$tag = new \WP_HTML_Tag_Processor( '<i' . $attrs . '>' );
		if ( ! $tag->next_tag() ) {
			return null;
		}
		$name = $tag->get_attribute( 'data-lucide' );
		if ( ! is_string( $name ) ) {
			return null;
		}
		$inner = self::icons()[ self::key( $name ) ] ?? null;
		if ( null === $inner ) {
			return null;
		}

		$out                 = self::DEFAULTS;
		$out['data-lucide']  = $name;
		$out['stroke-width'] = '2'; // createIcons( { attrs: { 'stroke-width': 2 } } ), as the runtime and Assets call it.
		$own                 = array();
		foreach ( (array) $tag->get_attribute_names_with_prefix( '' ) as $attr ) {
			$value        = $tag->get_attribute( (string) $attr );
			$own[ $attr ] = true === $value ? '' : (string) $value;
		}
		foreach ( $own as $attr => $value ) {
			$out[ (string) $attr ] = $value;
		}
		$classes = array( 'lucide', 'lucide-' . $name );
		if ( isset( $own['class'] ) ) {
			$classes = array_merge( $classes, explode( ' ', $own['class'] ) );
		}
		$out['class'] = implode( ' ', array_values( array_unique( array_filter( array_map( 'trim', $classes ), static fn( string $c ): bool => $c !== '' ) ) ) );

		$html = '<svg';
		foreach ( $out as $attr => $value ) {
			// Encoded again in full, as the browser writes a value: esc_attr() leaves an entity in the value as it is.
			$html .= ' ' . $attr . '="' . htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ) . '"';
		}

		return $html . '>' . $inner . '</svg>';
	}

	/**
	 * Lucide's key for an icon name, as createIcons() finds it: each run of word characters capitalised, its separator
	 * dropped (`arrow-right` → `ArrowRight`, `bar-chart-2` → `BarChart2`).
	 */
	public static function key( string $name ): string {
		return (string) preg_replace_callback(
			'/(\w)(\w*)(_|-|\s*)/',
			static fn( array $m ): string => strtoupper( $m[1] ) . strtolower( $m[2] ),
			$name
		);
	}

	/** @return array<string, string> */
	private static function icons(): array {
		if ( null === self::$icons ) {
			$file        = DX_UI_DIR . self::DATA;
			$data        = is_readable( $file ) ? require $file : null;
			self::$icons = is_array( $data ) && is_array( $data['icons'] ?? null ) ? $data['icons'] : array();
		}

		return self::$icons;
	}

	private static function is_rest(): bool {
		return ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() );
	}
}
