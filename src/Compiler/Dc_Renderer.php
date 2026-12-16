<?php
/**
 * Render a Claude Design template to static, responsive, interactive HTML.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Compiler;

/**
 * The runtime renders the template once per state and re-renders on every
 * change: a `matchMedia()` result, a click, a scroll. A page has no React to
 * re-render with, so every state the component can reach is rendered HERE,
 * and the differences between them are written into the markup as things
 * CSS and the front-end runtime can switch:
 *
 *   - viewport state (`isMobile`) → both branches in the markup, one hidden
 *     by a media query at the design's own breakpoint; a style declaration
 *     that differs between the two lives in a class with a media override
 *     instead of inline, because inline would win over the override;
 *   - handler state (`menuOpen`, `dropdown`, `openFaq`, `formStep`…) →
 *     Motion_Runtime's state machine: triggers carry `dxui-toggle-<state>`,
 *     gated blocks `dxui-on-<state>[--value]`, and an element whose style or
 *     text depends on the state carries a class projection
 *     (`dxui-cls-<state>` + the classes to add per value) or a text map,
 *     and one whose ARIA or label attributes do an attribute map;
 *   - scroll state and click-outside dismissal → declared on the root for
 *     the runtime, since no template attribute says so.
 *
 * Everything is derived by evaluating `renderVals()` under each state and
 * comparing the results, never by pattern-matching the template: the same
 * mechanism handles a style string, a spliced value, a list item's
 * per-index fields and a text label alike.
 */
final class Dc_Renderer {

	/** Tags whose text content must stay plain text — no interpolation span. */
	private const TEXT_ONLY = array( 'textarea', 'option', 'title', 'script', 'style' );

	private const VOID = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );

	/**
	 * Attributes React DOM treats as boolean: a bare `required` reaches the
	 * runtime as the empty string, which React reads as false and removes,
	 * so the rendered design does not carry them. Dropped here to match.
	 */
	private const BOOLEAN_ATTRS = array( 'required', 'multiple', 'disabled', 'checked', 'selected', 'readonly', 'autofocus', 'hidden', 'open', 'muted', 'loop', 'controls', 'autoplay', 'playsinline', 'novalidate', 'reversed', 'default', 'allowfullscreen' );

	/**
	 * The attributes that follow a state on the page (`data-dxui-attr-<state>`): what assistive technology reads of an element, and
	 * its label. A progress bar's aria-valuenow, an option's aria-checked, a menu button's "Open menu" / "Close menu". Nothing that
	 * holds a URL or a script: the runtimes set what the map says, and a map is not read by kses. The runtimes keep to the same list.
	 */
	public const STATE_ATTRS = '/^(?:aria-[a-z]+|role|title|alt|placeholder|tabindex)$/';

	private Dc_Script $script;

	/** @var array<int, array{state: array<string, mixed>, mobile: bool, key: ?string, value: mixed, kind: string}> */
	private array $variants = array();

	/** @var array<int, array<string, mixed>> vals per variant */
	private array $vals = array();

	/** @var array<string, array{query: string, max: int}> media key → breakpoint */
	private array $media = array();

	/** @var array<string, string> state key → 'bool' | 'enum' */
	private array $key_kind = array();

	/** @var array<string, mixed> */
	private array $base_state = array();

	/** @var array<string, int> */
	private array $scroll = array();

	/** @var array<int, string> */
	private array $outside = array();

	/** @var array<string, array{ref: string, size: string, round: string}> State keys that hold a size the page measures (Dc_Script::mount_effects()). */
	private array $measure = array();

	/** @var array<string, array<string, mixed>> The values a variant renders with when a measured size is one of the probes, by "variant:key:probe". */
	private array $probe_vals = array();

	/**
	 * The sizes a measured state is given to see what follows it: a property that changes with them, in pixels on one straight
	 * line through all of them, is one the runtime can work out from the size the browser measures. Small ones too, and odd: a
	 * floor (`Math.max(hh, 150)`) or a fallback (`hh || 130`) bends the line where a real size falls, and probes above it all
	 * would see a line.
	 */
	private const PROBES = array( 1, 37, 211, 509, 1499 );

	private int $seq = 0;
	private string $css = '';
	private int $breakpoint = 0;

	/** @var array<int, string> */
	private array $notes = array();

	/** @var array<string, bool> state keys that got a data-dxui-init already */
	private array $init_done = array();

	/** @var array<int, array{selector: string, attr: string, done: bool}> Attributes componentDidMount sets on the first match. */
	private array $mount_attrs = array();

	/** @var array<string, array{template:string, script:string, props:array<string, mixed>}> The parts a template imports, by name. */
	private array $components = array();

	/** @var array<int, string> The imports being drawn, outermost first: a part that imports itself is not drawn again. */
	private array $importing = array();

	public function __construct( Dc_Script $script ) {
		$this->script = $script;
	}

	/**
	 * The parts this template may import with `<dc-import name="…">` (Dc_Site: a site's header, its footer…).
	 *
	 * @param array<string, array{template:string, script:string, props:array<string, mixed>}> $components
	 * @param array<int, string>                                                                $importing The imports around this one.
	 */
	public function with_components( array $components, array $importing = array() ): self {
		$this->components = $components;
		$this->importing  = $importing;

		return $this;
	}

	/**
	 * Number classes on from another renderer of the same design: an imported part's and every page's classes land in one
	 * stylesheet, and `dxui-sh-1` of the header and `dxui-sh-1` of the page were two rules for one class.
	 */
	public function continue_from( int $seq ): self {
		$this->seq = max( $this->seq, $seq );

		return $this;
	}

	/** The last number this renderer gave a class. */
	public function sequence(): int {
		return $this->seq;
	}

	/** @return array<int, string> */
	public function notes(): array {
		return array_values( array_unique( array_merge( $this->notes, $this->script->unevaluated() ) ) );
	}

	/** The pixel breakpoint the design switches layout at, 0 when it has none. */
	public function breakpoint(): int {
		return $this->breakpoint;
	}

	/**
	 * @param string $template The markup between `<x-dc>` and `</x-dc>`, helmet removed.
	 * @return array{html: string, css: string, root_attrs: array<string, string>}
	 */
	public function render( string $template ): array {
		$this->plan_variants();

		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $this->prepare( $template ) . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		$body = $dom->getElementsByTagName( 'body' )->item( 0 );
		if ( ! $body instanceof \DOMElement ) {
			return array( 'html' => '', 'css' => '', 'root_attrs' => array() );
		}

		$html = $this->render_children( $body, array(), 0, array() );

		$root_attrs = array();
		if ( $this->outside !== array() ) {
			$root_attrs['data-dxui-outside'] = implode( ' ', $this->outside );
		}
		foreach ( $this->scroll as $key => $threshold ) {
			$root_attrs['data-dxui-scroll'] = trim( ( $root_attrs['data-dxui-scroll'] ?? '' ) . ' ' . $key . ':' . $threshold );
		}
		if ( $this->breakpoint > 0 ) {
			$this->css .= '@media (max-width: ' . $this->breakpoint . "px) { .dxui-dc-desktop { display: none !important; } }\n";
			$this->css .= '@media (min-width: ' . ( $this->breakpoint + 1 ) . "px) { .dxui-dc-mobile { display: none !important; } }\n";
		}

		return array(
			'html'       => $html,
			'css'        => $this->css,
			'root_attrs' => $root_attrs,
		);
	}

	/* --------------------------------------------------------- planning */

	/**
	 * Every state worth rendering: the initial one, its mobile twin, and for
	 * each key a handler can change, each value it can be given — in both
	 * viewport states, since a mobile-only branch has handlers of its own.
	 */
	private function plan_variants(): void {
		$state   = $this->script->initial_state();
		$effects = $this->script->mount_effects();
		$this->base_state = $state;
		$this->scroll     = $effects['scroll'];
		$this->outside    = $effects['outside'];
		$this->measure    = $effects['measure'];
		foreach ( $effects['open'] as $open ) {
			$this->mount_attrs[] = array( 'selector' => (string) $open['selector'], 'attr' => (string) $open['attr'], 'done' => false );
		}
		foreach ( $effects['media'] as $key => $query ) {
			if ( preg_match( '/max-width:\s*(\d+)/', $query, $m ) === 1 ) {
				$this->media[ $key ] = array( 'query' => $query, 'max' => (int) $m[1] );
				$at                  = (int) $m[1];
			} elseif ( preg_match( '/min-width:\s*(\d+)/', $query, $m ) === 1 ) {
				// `matches` is true on the WIDE side: the key is "isDesktop"-like.
				$this->media[ $key ] = array( 'query' => $query, 'max' => (int) $m[1] - 1, 'inverted' => true );
				$at                  = (int) $m[1] - 1;
			} else {
				continue;
			}
			// The layout switches at the first query's breakpoint (the mobile one). A second query — Five Star's "wide" one, at
			// 1120px — is a state of its own, worked out at the width a variant stands for (media_matches()), not a second switch.
			if ( 0 === $this->breakpoint ) {
				$this->breakpoint = $at;
			}
		}

		$base_vals = $this->script->render_vals( $state );
		$domains   = $this->domains( $base_vals );
		foreach ( $this->scroll as $key => $threshold ) {
			$domains[ $key ] = array( true, false );
		}

		$mobile_states = array( false );
		if ( $this->media !== array() ) {
			$mobile_states[] = true;
		}
		foreach ( $mobile_states as $mobile ) {
			$s = $state;
			foreach ( $this->media as $key => $bp ) {
				// Each key at the width its variant stands for: the mobile twin at the breakpoint, the primary one wider than any.
				$s[ $key ] = self::media_matches( (string) $bp['query'], $mobile ? $this->breakpoint : self::DESKTOP_WIDTH );
			}
			$this->variants[] = array( 'state' => $s, 'mobile' => $mobile, 'key' => null, 'value' => null, 'kind' => $mobile ? 'media' : 'base' );
			foreach ( $domains as $key => $values ) {
				foreach ( $values as $value ) {
					if ( $this->same( $value, $state[ $key ] ?? null ) ) {
						continue;
					}
					$v = $s;
					$v[ $key ] = $value;
					$this->variants[] = array( 'state' => $v, 'mobile' => $mobile, 'key' => $key, 'value' => $value, 'kind' => 'state' );
				}
			}
		}
		foreach ( $this->variants as $i => $variant ) {
			$this->vals[ $i ] = $i === 0 ? $base_vals : $this->script->render_vals( $variant['state'] );
		}
	}

	/** A width wider than any breakpoint: the viewport the primary variant stands for. */
	private const DESKTOP_WIDTH = 100000;

	/** Whether a media query's width conditions hold for a viewport this wide. */
	private static function media_matches( string $query, int $width ): bool {
		$ok = true;
		if ( preg_match( '/max-width:\s*(\d+)/', $query, $m ) === 1 ) {
			$ok = $ok && $width <= (int) $m[1];
		}
		if ( preg_match( '/min-width:\s*(\d+)/', $query, $m ) === 1 ) {
			$ok = $ok && $width >= (int) $m[1];
		}

		return $ok;
	}

	/**
	 * For every state key a handler patches, the values it can take.
	 *
	 * @param array<string, mixed> $vals
	 * @return array<string, array<int, mixed>>
	 */
	private function domains( array $vals ): array {
		$state   = $this->script->initial_state();
		$domains = array();
		$fns     = array();
		foreach ( $vals as $value ) {
			if ( $value instanceof Dc_Js_Fn ) {
				$fns[] = $value;
			} elseif ( is_array( $value ) && array_is_list( $value ) ) {
				foreach ( $value as $item ) {
					if ( is_array( $item ) ) {
						foreach ( $item as $field ) {
							if ( $field instanceof Dc_Js_Fn ) {
								$fns[] = $field;
							}
						}
					}
				}
			}
		}
		foreach ( $fns as $fn ) {
			foreach ( $this->script->patches( $fn ) as $key => $descriptors ) {
				if ( ! array_key_exists( $key, $state ) || is_array( $state[ $key ] ) ) {
					continue;
				}
				$set = $domains[ $key ] ?? array( $state[ $key ] );
				foreach ( $descriptors as $d ) {
					if ( isset( $d['flip'] ) ) {
						$set[] = true;
						$set[] = false;
					} elseif ( array_key_exists( 'set', $d ) ) {
						$set[] = $this->normalise( $key, $d['set'] );
					} elseif ( isset( $d['step'] ) ) {
						$from  = (int) Dc_Js::to_number( $state[ $key ] );
						$bound = isset( $d['bound'] ) && is_numeric( $d['bound'] ) ? (int) $d['bound'] : $from + $d['step'] * 3;
						for ( $n = min( $from, $bound ); $n <= max( $from, $bound ); $n++ ) {
							$set[] = $n;
						}
					}
				}
				$domains[ $key ] = $set;
			}
		}
		foreach ( $domains as $key => $set ) {
			$unique = array();
			foreach ( $set as $v ) {
				$dup = false;
				foreach ( $unique as $u ) {
					if ( $this->same( $u, $v ) ) {
						$dup = true;
						break;
					}
				}
				if ( ! $dup ) {
					$unique[] = $v;
				}
			}
			$domains[ $key ] = $unique;
			$bools = array_filter( $unique, static fn( $v ) => ! is_bool( $v ) && $v !== null );
			$this->key_kind[ $key ] = $bools === array() ? 'bool' : 'enum';
		}
		foreach ( $this->scroll as $key => $t ) {
			$this->key_kind[ $key ] = 'bool';
		}
		foreach ( $this->media as $key => $m ) {
			$this->key_kind[ $key ] = 'media';
		}

		return $domains;
	}

	/**
	 * `-1` on an index-like state means "none", which the runtime's machine
	 * spells `null`; the same for `false` on a state that otherwise holds values.
	 */
	private function normalise( string $key, mixed $value ): mixed {
		if ( is_int( $value ) && $value < 0 ) {
			return null;
		}

		return $value;
	}

	private function same( mixed $a, mixed $b ): bool {
		if ( ( is_int( $a ) || is_float( $a ) ) && ( is_int( $b ) || is_float( $b ) ) ) {
			return (float) $a === (float) $b;
		}

		return $a === $b;
	}

	/* -------------------------------------------------------- rendering */

	private function prepare( string $template ): string {
		$template = preg_replace( '/<helmet\b[^>]*>[\s\S]*?<\/helmet>/i', '', $template ) ?? $template;
		$template = preg_replace( '/<!--\s*BUILD-MARKER\s*-->/', '', $template ) ?? $template;
		// `<x-import …/>` self-closing custom elements would swallow siblings.
		$template = preg_replace( '/<(x-import|dc-import)(' . self::ATTRS . ')\/>/i', '<$1$2></$1>', $template ) ?? $template;

		return $template;
	}

	/** A tag's attributes, quoted values and all: a `>` in a value does not end the tag. */
	private const ATTRS = '(?:[^>"\']|"[^"]*"|\'[^\']*\')*';

	/**
	 * How the runtime marks an attribute name it has to keep in camelCase. The browser has lowercased the names of a page it
	 * opens by then, as the parser here does — `inkColor` reaches the part as `inkcolor` — so only a name written this way is one.
	 */
	private const CAMEL_ATTR = 'sc-camel-';

	/** What of an import's `style` the runtime keeps, on the element it draws the part in: where the part stands, and its size. */
	private const HOST_STYLE = array( 'position', 'left', 'right', 'top', 'bottom', 'inset', 'width', 'height', 'z-index', 'transform' );

	/**
	 * @param array<int, array<string, mixed>> $loop  Loop variables per variant: [variant][name] => value.
	 * @param array<string, mixed>             $gate  {mobile: ?bool} — the media branch this subtree lives in.
	 */
	private function render_children( \DOMNode $parent, array $loop, int $primary, array $gate ): string {
		$out = '';
		foreach ( iterator_to_array( $parent->childNodes ) as $child ) {
			$out .= $this->render_node( $child, $loop, $primary, $gate );
		}

		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $loop
	 * @param array<string, mixed>             $gate
	 */
	private function render_node( \DOMNode $node, array $loop, int $primary, array $gate ): string {
		if ( $node instanceof \DOMText ) {
			return $this->render_text( $node, $loop, $primary, $gate );
		}
		if ( $node instanceof \DOMComment ) {
			return '';
		}
		if ( ! $node instanceof \DOMElement ) {
			return '';
		}
		$tag = strtolower( $node->tagName );
		switch ( $tag ) {
			case 'sc-if':
				return $this->render_if( $node, $loop, $primary, $gate );
			case 'sc-for':
				return $this->render_for( $node, $loop, $primary, $gate );
			case 'sc-helmet':
			case 'helmet':
				return '';
			case 'x-import':
			case 'dc-import':
				return $this->render_import( $node, $tag, $loop, $primary, $gate );
		}

		return $this->render_element( $node, $tag, $loop, $primary, $gate );
	}

	/**
	 * An imported part, drawn where the import stands: its own template under its own logic (a part's state is its own), its
	 * classes added to the page's, and the page-level states it declares (click outside, scroll) carried to the page's root.
	 *
	 * The part gets what the import gives it, as the runtime does: its attributes as props, worked out against the page — a
	 * divider placed three times, each with its own colours — and its `style`'s place and size on the element it is drawn in.
	 * What the import gives that differs on a phone is drawn twice, each copy on its own side of the breakpoint; what changes
	 * with any other state is drawn as it first shows, and reported.
	 *
	 * In a branch a state shows, the part is drawn as it shows there, and the classes that show and hide the branch stand on
	 * the element it is drawn in: a part has no element of its own to carry them.
	 *
	 * The page's first and last imports are its header and its footer — that is how a Claude Design site shares them — so
	 * the part is drawn as that landmark, and the import makes the site's header and footer like a page that writes its own.
	 * An import of a part the export does not hold is not drawn, and is reported, as before.
	 *
	 * @param array<int, array<string, mixed>> $loop
	 * @param array<string, mixed>             $gate
	 * @param array<int, string>               $marks Classes from an enclosing gated branch.
	 */
	private function render_import( \DOMElement $node, string $tag, array $loop, int $primary, array $gate, array $marks = array() ): string {
		foreach ( $this->pending_marks as $pending ) {
			$marks = array_merge( $marks, $pending );
		}
		$name = trim( (string) $node->getAttribute( 'name' ) );
		if ( $name === '' ) {
			$name = trim( (string) $node->getAttribute( 'component' ) );
		}
		$part = $this->components[ $name ] ?? null;
		if ( ! is_array( $part ) || in_array( $name, $this->importing, true ) || count( $this->importing ) >= 8 ) {
			$this->notes[] = 'unsupported <' . $tag . '>';

			return '';
		}

		$given = $this->import_props( $node, $tag, $loop );
		$sides = array( 0 => array(), 1 => array() );
		foreach ( $given as $i => $props ) {
			if ( ! isset( $gate['mobile'] ) || $this->variants[ $i ]['mobile'] === $gate['mobile'] ) {
				$sides[ $this->variants[ $i ]['mobile'] ? 1 : 0 ][ $i ] = (string) wp_json_encode( self::fingerprint( $props ) );
			}
		}
		$all = array_unique( array_merge( $sides[0], $sides[1] ) );
		if ( count( $all ) > 1 && ! isset( $gate['mobile'] ) && count( array_unique( $sides[0] ) ) === 1 && count( array_unique( $sides[1] ) ) === 1 ) {
			$html = $this->draw_part( $name, $part, $given[ (int) array_key_first( $sides[0] ) ], array_merge( $marks, array( 'dxui-dc-desktop' ) ) )
				. $this->draw_part( $name, $part, $given[ (int) array_key_first( $sides[1] ) ], array_merge( $marks, array( 'dxui-dc-mobile' ) ) );
		} else {
			if ( count( $all ) > 1 ) {
				$this->notes[] = '<' . $tag . ' name="' . $name . '"> props that change with state are drawn as they first show';
			}
			$html = $this->draw_part( $name, $part, $given[ $primary ], $marks );
		}

		return self::as_landmark( $html, self::landmark_of( $node ) );
	}

	/**
	 * One drawing of a part, with these props, in the element the runtime draws it in when it has to stand somewhere or show
	 * only on one side of the breakpoint or in one state.
	 *
	 * @param array{template?: string, script?: string, props?: mixed} $part
	 * @param array{props: array<string, mixed>, style: string}       $given
	 * @param array<int, string>                                       $classes
	 */
	private function draw_part( string $name, array $part, array $given, array $classes ): string {
		$script = new Dc_Script( (string) ( $part['script'] ?? '' ), is_array( $part['props'] ?? null ) ? $part['props'] : array() );
		$sub    = ( new self( $script->with_props( $given['props'] ) ) )
			->with_components( $this->components, array_merge( $this->importing, array( $name ) ) )
			->continue_from( $this->seq );
		$out       = $sub->render( (string) ( $part['template'] ?? '' ) );
		$this->seq = max( $this->seq, $sub->sequence() );
		$this->css .= $out['css'];
		foreach ( $sub->notes() as $note ) {
			$this->notes[] = $note;
		}
		foreach ( preg_split( '/\s+/', (string) ( $out['root_attrs']['data-dxui-outside'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $key ) {
			if ( ! in_array( $key, $this->outside, true ) ) {
				$this->outside[] = $key;
			}
		}
		foreach ( preg_split( '/\s+/', (string) ( $out['root_attrs']['data-dxui-scroll'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $pair ) {
			$at = strrpos( $pair, ':' );
			if ( $at !== false ) {
				$this->scroll[ substr( $pair, 0, $at ) ] = (int) substr( $pair, $at + 1 );
			}
		}
		$classes = array_values( array_unique( array_filter( array_map( 'trim', $classes ) ) ) );
		if ( $given['style'] === '' && $classes === array() ) {
			return $out['html'];
		}

		return '<div' . ( $classes !== array() ? ' class="' . esc_attr( implode( ' ', $classes ) ) . '"' : '' ) . ( $given['style'] !== '' ? ' style="' . esc_attr( $given['style'] ) . '"' : '' ) . '>' . $out['html'] . '</div>';
	}

	/**
	 * What an import gives its part under every variant, as the runtime reads it: every attribute but the part's name, its
	 * `style` and the editor's hints, as a prop — its lowercased name, kebab case to camelCase, `{{ }}` worked out against the
	 * page — the props of a `dc-props` object spread among them, and of `style` the place and size only. An `<x-import>` keeps
	 * `aria-` and `data-` names as they are.
	 *
	 * @param array<int, array<string, mixed>> $loop
	 * @return array<int, array{props: array<string, mixed>, style: string}>
	 */
	private function import_props( \DOMElement $node, string $tag, array $loop ): array {
		$out = array();
		foreach ( array_keys( $this->vals ) as $i ) {
			$out[ $i ] = array( 'props' => array(), 'style' => '' );
		}
		foreach ( iterator_to_array( $node->attributes ) as $attr ) {
			$key = strtolower( $attr->name );
			if ( in_array( $key, array( 'name', 'component', 'sc-name', 'data-dc-tpl', 'hint-size' ), true ) || str_starts_with( $key, 'style-' ) ) {
				continue;
			}
			$raw    = (string) $attr->value;
			$values = str_contains( $raw, '{{' ) ? $this->attribute_values( $raw, $loop ) : array_fill_keys( array_keys( $out ), $raw );
			if ( $key === 'style' ) {
				foreach ( $values as $i => $v ) {
					$css               = is_array( $v ) ? Dc_Js_Element::style_object( $v ) : Dc_Js::to_string( $v ?? '' );
					$keep              = array_intersect_key( self::declarations( $css ), array_flip( self::HOST_STYLE ) );
					$out[ $i ]['style'] = self::join_declarations( $keep );
				}
				continue;
			}
			if ( str_starts_with( $key, self::CAMEL_ATTR ) ) {
				$key = substr( $key, strlen( self::CAMEL_ATTR ) );
			}
			if ( ! ( $tag === 'x-import' && ( str_starts_with( $key, 'aria-' ) || str_starts_with( $key, 'data-' ) ) ) ) {
				$key = (string) preg_replace_callback( '/-([a-z])/', static fn( array $m ): string => strtoupper( $m[1] ), $key );
			}
			foreach ( $values as $i => $v ) {
				if ( $key === 'dcProps' ) {
					if ( is_array( $v ) ) {
						$out[ $i ]['props'] = array_merge( $out[ $i ]['props'], $v );
					}
					continue;
				}
				$out[ $i ]['props'][ $key ] = $v;
			}
		}

		return $out;
	}

	/** A value to compare props by: a function, an element or any other object by its kind, as it cannot be compared further. */
	private static function fingerprint( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'fingerprint' ), $value );
		}

		return is_object( $value ) ? get_class( $value ) : $value;
	}

	/**
	 * `header` for the first element of the page, `footer` for the last, '' anywhere else (or when it is the page's only one).
	 * The page is the template's top level, or the one element it is wrapped in.
	 */
	private static function landmark_of( \DOMElement $node ): string {
		$parent = $node->parentNode;
		if ( ! $parent instanceof \DOMElement ) {
			return '';
		}
		$is_body = static fn( $n ): bool => $n instanceof \DOMElement && strtolower( $n->tagName ) === 'body';
		$elements = static fn( \DOMNode $n ): array => array_values( array_filter( iterator_to_array( $n->childNodes ), static fn( $c ) => $c instanceof \DOMElement ) );
		if ( ! $is_body( $parent ) && ! ( $is_body( $parent->parentNode ) && count( $elements( $parent->parentNode ) ) === 1 ) ) {
			return '';
		}
		$siblings = $elements( $parent );
		if ( count( $siblings ) < 2 ) {
			return '';
		}
		if ( $siblings[0]->isSameNode( $node ) ) {
			return 'header';
		}

		return $siblings[ count( $siblings ) - 1 ]->isSameNode( $node ) ? 'footer' : '';
	}

	/**
	 * A drawn part as the landmark it is: its own root `<div>` renamed, a root that already is one kept, anything else wrapped.
	 */
	private static function as_landmark( string $html, string $tag ): string {
		if ( $tag === '' || trim( $html ) === '' ) {
			return $html;
		}
		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		$body  = $dom->getElementsByTagName( 'body' )->item( 0 );
		$roots = $body instanceof \DOMElement ? array_values( array_filter( iterator_to_array( $body->childNodes ), static fn( $c ) => $c instanceof \DOMElement || ( $c instanceof \DOMText && trim( $c->textContent ) !== '' ) ) ) : array();
		if ( count( $roots ) === 1 && $roots[0] instanceof \DOMElement ) {
			$root = strtolower( $roots[0]->tagName );
			if ( in_array( $root, array( 'header', 'footer', 'nav' ), true ) ) {
				return $html;
			}
			if ( $root === 'div' && preg_match( '/^\s*<div\b/i', $html ) === 1 && preg_match( '/<\/div>\s*$/i', $html ) === 1 ) {
				$html = (string) preg_replace( '/^(\s*)<div\b/i', '$1<' . $tag, $html, 1 );

				return (string) preg_replace( '/<\/div>(\s*)$/i', '</' . $tag . '>$1', $html, 1 );
			}
		}

		return '<' . $tag . '>' . $html . '</' . $tag . '>';
	}

	/**
	 * Evaluate a `{{ }}` binding under every variant.
	 *
	 * @param array<int, array<string, mixed>> $loop
	 * @return array<int, mixed> value per variant
	 */
	private function evaluate_all( string $expr, array $loop ): array {
		$out = array();
		foreach ( $this->vals as $i => $vals ) {
			$out[ $i ] = $this->resolve( $expr, $vals, $loop[ $i ] ?? array() );
		}

		return $out;
	}

	/**
	 * The template's expression language: paths, equality, negation, literals.
	 *
	 * @param array<string, mixed> $vals
	 * @param array<string, mixed> $loop
	 */
	private function resolve( string $expr, array $vals, array $loop ): mixed {
		$expr = trim( $expr );
		if ( $expr === '' ) {
			return null;
		}
		if ( $expr[0] === '(' && $expr[ strlen( $expr ) - 1 ] === ')' && self::parens_wrap( $expr ) ) {
			return $this->resolve( substr( $expr, 1, -1 ), $vals, $loop );
		}
		$eq = self::top_level_equality( $expr );
		if ( $eq !== null ) {
			$l = $this->resolve( substr( $expr, 0, $eq[0] ), $vals, $loop );
			$r = $this->resolve( substr( $expr, $eq[0] + strlen( $eq[1] ) ), $vals, $loop );
			return match ( $eq[1] ) {
				'===' => $l === $r,
				'!==' => $l !== $r,
				'=='  => $l == $r, // phpcs:ignore Universal.Operators.StrictComparisons
				default => $l != $r, // phpcs:ignore Universal.Operators.StrictComparisons
			};
		}
		if ( $expr[0] === '!' ) {
			return ! Dc_Js::truthy( $this->resolve( substr( $expr, 1 ), $vals, $loop ) );
		}
		if ( $expr === 'true' ) {
			return true;
		}
		if ( $expr === 'false' ) {
			return false;
		}
		if ( $expr === 'null' || $expr === 'undefined' ) {
			return null;
		}
		if ( preg_match( '/^-?\d+(\.\d+)?$/', $expr ) === 1 ) {
			return str_contains( $expr, '.' ) ? (float) $expr : (int) $expr;
		}
		if ( strlen( $expr ) >= 2 && ( $expr[0] === '"' || $expr[0] === "'" ) && $expr[ strlen( $expr ) - 1 ] === $expr[0] ) {
			return substr( $expr, 1, -1 );
		}

		return $this->resolve_path( $expr, $vals, $loop );
	}

	/**
	 * @param array<string, mixed> $vals
	 * @param array<string, mixed> $loop
	 */
	private function resolve_path( string $expr, array $vals, array $loop ): mixed {
		if ( preg_match( '/^[A-Za-z_$][A-Za-z0-9_$]*/', $expr, $m ) !== 1 ) {
			return null;
		}
		$head = $m[0];
		$rest = substr( $expr, strlen( $head ) );
		$cur  = array_key_exists( $head, $loop ) ? $loop[ $head ] : ( $vals[ $head ] ?? null );
		while ( $rest !== '' && $cur !== null ) {
			if ( $rest[0] === '.' ) {
				if ( preg_match( '/^\.([A-Za-z0-9_$]+)/', $rest, $mm ) !== 1 ) {
					break;
				}
				$cur  = $this->member( $cur, $mm[1] );
				$rest = substr( $rest, strlen( $mm[0] ) );
				continue;
			}
			if ( $rest[0] === '[' ) {
				$depth = 0;
				$end   = -1;
				for ( $i = 0, $n = strlen( $rest ); $i < $n; $i++ ) {
					if ( $rest[ $i ] === '[' ) {
						++$depth;
					} elseif ( $rest[ $i ] === ']' ) {
						--$depth;
						if ( $depth === 0 ) {
							$end = $i;
							break;
						}
					}
				}
				if ( $end < 0 ) {
					break;
				}
				$key  = $this->resolve( substr( $rest, 1, $end - 1 ), $vals, $loop );
				$cur  = $this->member( $cur, Dc_Js::to_string( $key ) );
				$rest = substr( $rest, $end + 1 );
				continue;
			}
			break;
		}

		return $rest === '' ? $cur : null;
	}

	private function member( mixed $obj, string $prop ): mixed {
		if ( is_array( $obj ) ) {
			if ( $prop === 'length' && array_is_list( $obj ) ) {
				return count( $obj );
			}
			if ( array_key_exists( $prop, $obj ) ) {
				return $obj[ $prop ];
			}
			if ( is_numeric( $prop ) && array_key_exists( (int) $prop, $obj ) ) {
				return $obj[ (int) $prop ];
			}
			return null;
		}
		if ( is_string( $obj ) && $prop === 'length' ) {
			return mb_strlen( $obj );
		}
		if ( $obj instanceof Dc_Js_Element && $prop === 'props' ) {
			return $obj->props;
		}

		return null;
	}

	private static function parens_wrap( string $expr ): bool {
		$depth = 0;
		$n     = strlen( $expr );
		for ( $i = 0; $i < $n; $i++ ) {
			if ( $expr[ $i ] === '(' ) {
				++$depth;
			} elseif ( $expr[ $i ] === ')' ) {
				--$depth;
				if ( $depth === 0 && $i < $n - 1 ) {
					return false;
				}
			}
		}

		return true;
	}

	/** @return array{0: int, 1: string}|null offset and operator */
	private static function top_level_equality( string $expr ): ?array {
		$depth = 0;
		$n     = strlen( $expr );
		for ( $i = 0; $i < $n; $i++ ) {
			$ch = $expr[ $i ];
			if ( $ch === '(' || $ch === '[' ) {
				++$depth;
			} elseif ( $ch === ')' || $ch === ']' ) {
				--$depth;
			} elseif ( $depth === 0 && ( $ch === '=' || $ch === '!' ) ) {
				foreach ( array( '===', '!==', '==', '!=' ) as $op ) {
					if ( substr( $expr, $i, strlen( $op ) ) === $op ) {
						return array( $i, $op );
					}
				}
			}
		}

		return null;
	}

	/**
	 * Which variants a condition is truthy in, and how that relates to the
	 * primary variant.
	 *
	 * @param array<int, mixed> $values
	 * @return array{same: bool, media: bool, keys: array<string, array<int, mixed>>, on_primary: bool}
	 *         `keys`: state key → the values under which the condition is truthy
	 *         (differing from the primary), `media`: differs with the viewport.
	 */
	private function classify( array $values, int $primary ): array {
		$base = Dc_Js::truthy( $values[ $primary ] );
		$out  = array( 'same' => true, 'media' => false, 'keys' => array(), 'on_primary' => $base );
		$pm   = $this->variants[ $primary ]['mobile'];
		foreach ( $values as $i => $v ) {
			$t = Dc_Js::truthy( $v );
			if ( $t === $base ) {
				continue;
			}
			$variant = $this->variants[ $i ];
			if ( $variant['key'] === null ) {
				// The other viewport's base.
				if ( $variant['mobile'] !== $pm ) {
					$out['media'] = true;
					$out['same']  = false;
				}
				continue;
			}
			if ( $variant['mobile'] !== $pm ) {
				continue; // A state variant of the other viewport; the media flag covers it.
			}
			$out['same'] = false;
			$out['keys'][ $variant['key'] ][] = $variant['value'];
		}

		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $loop
	 * @param array<string, mixed>             $gate
	 */
	private function render_if( \DOMElement $el, array $loop, int $primary, array $gate ): string {
		$expr   = self::mustache( (string) $el->getAttribute( 'value' ) );
		$values = $this->evaluate_all( $expr, $loop );
		$class  = $this->classify( $values, $primary );

		if ( $class['same'] ) {
			return $class['on_primary'] ? $this->render_children( $el, $loop, $primary, $gate ) : '';
		}

		$marks = array();
		$sub_primary = $primary;
		$sub_gate    = $gate;

		if ( $class['media'] && ! isset( $gate['mobile'] ) ) {
			// Truthy on one side of the breakpoint only.
			$mobile_side = ! $class['on_primary'];
			$marks[]     = $mobile_side ? 'dxui-dc-mobile' : 'dxui-dc-desktop';
			$sub_gate['mobile'] = $mobile_side;
			if ( $mobile_side ) {
				$sub_primary = $this->variant_index( true, null, null );
			}
		}

		$hidden = false;
		foreach ( $class['keys'] as $key => $on_values ) {
			$kind = $this->key_kind[ $key ] ?? 'enum';
			if ( $class['on_primary'] ) {
				// Shown now, hidden for these values → the block is "off" for them.
				if ( $kind === 'bool' ) {
					$marks[] = $this->base_state_bool( $key, $sub_primary ) ? 'dxui-on-' . $key : 'dxui-off-' . $key;
				} elseif ( null === $this->variants[ $sub_primary ]['key'] && count( $on_values ) < $this->other_values( $key, $sub_primary ) && array_filter( $on_values, static fn( $v ): bool => $v === null || is_bool( $v ) ) === array() ) {
					// Shown at the primary value and at others too, hidden for these values only: off for each of them, so it stays
					// for every other value — `showNext: step < 4` is on steps 1, 2 and 3, not on step 1 alone.
					foreach ( $on_values as $v ) {
						$marks[] = 'dxui-off-' . $key . '--' . self::slug( $v );
					}
				} else {
					// Shown at the primary value, so gate on it.
					$pv      = $this->variants[ $sub_primary ]['state'][ $key ] ?? null;
					$marks[] = $pv === null || $pv === false ? 'dxui-off-' . $key : 'dxui-on-' . $key . '--' . self::slug( $pv );
				}
			} else {
				$hidden = true;
				if ( $kind === 'bool' ) {
					$marks[] = in_array( true, $on_values, true ) ? 'dxui-on-' . $key : 'dxui-off-' . $key;
				} else {
					foreach ( $on_values as $v ) {
						$marks[] = $v === null || $v === false ? 'dxui-off-' . $key : 'dxui-on-' . $key . '--' . self::slug( $v );
					}
				}
				// Render the branch as it looks when it IS shown.
				$first = $on_values[0] ?? null;
				$idx   = $this->variant_index( $this->variants[ $sub_primary ]['mobile'], $key, $first );
				if ( $idx !== null ) {
					$sub_primary = $idx;
				}
			}
		}
		if ( $hidden ) {
			$marks[] = 'hidden';
		}

		return $this->render_children_marked( $el, $loop, $sub_primary, $sub_gate, $marks );
	}

	/** How many values other than the primary one a state takes in the variants of the primary's viewport. */
	private function other_values( string $key, int $primary ): int {
		$mobile = $this->variants[ $primary ]['mobile'];
		$count  = 0;
		foreach ( $this->variants as $variant ) {
			if ( $variant['key'] === $key && $variant['mobile'] === $mobile ) {
				++$count;
			}
		}

		return $count;
	}

	private function base_state_bool( string $key, int $primary ): bool {
		return Dc_Js::truthy( $this->variants[ $primary ]['state'][ $key ] ?? null );
	}

	/** The variant with this viewport and state override, if planned. */
	private function variant_index( bool $mobile, ?string $key, mixed $value ): ?int {
		foreach ( $this->variants as $i => $v ) {
			if ( $v['mobile'] !== $mobile ) {
				continue;
			}
			if ( $key === null && $v['key'] === null ) {
				return $i;
			}
			if ( $key !== null && $v['key'] === $key && $this->same( $v['value'], $value ) ) {
				return $i;
			}
		}

		return null;
	}

	/**
	 * Render children, adding classes to each element child.
	 *
	 * @param array<int, array<string, mixed>> $loop
	 * @param array<string, mixed>             $gate
	 * @param array<int, string>               $marks
	 */
	private function render_children_marked( \DOMElement $el, array $loop, int $primary, array $gate, array $marks ): string {
		$out = '';
		foreach ( iterator_to_array( $el->childNodes ) as $child ) {
			if ( $child instanceof \DOMElement ) {
				$tag = strtolower( $child->tagName );
				if ( $tag === 'sc-if' || $tag === 'sc-for' ) {
					// Marks fall through a nested directive onto ITS element children.
					$out .= $this->with_pending_marks( $marks, fn() => $this->render_node( $child, $loop, $primary, $gate ) );
					continue;
				}
				if ( $tag === 'dc-import' || $tag === 'x-import' ) {
					$out .= $this->render_import( $child, $tag, $loop, $primary, $gate, $marks );
					continue;
				}
				$out .= $this->render_element( $child, $tag, $loop, $primary, $gate, $marks );
				continue;
			}
			if ( $child instanceof \DOMText && trim( $child->nodeValue ?? '' ) !== '' ) {
				// Bare text in a gated branch has nothing to carry a class; wrap it.
				$text = $this->render_text( $child, $loop, $primary, $gate );
				$out .= '<span class="' . esc_attr( implode( ' ', $marks ) ) . '">' . $text . '</span>';
				continue;
			}
			$out .= $this->render_node( $child, $loop, $primary, $gate );
		}

		return $out;
	}

	/** @var array<int, array<int, string>> */
	private array $pending_marks = array();

	/** @param array<int, string> $marks */
	private function with_pending_marks( array $marks, callable $render ): string {
		$this->pending_marks[] = $marks;
		$out = $render();
		array_pop( $this->pending_marks );

		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $loop
	 * @param array<string, mixed>             $gate
	 */
	private function render_for( \DOMElement $el, array $loop, int $primary, array $gate ): string {
		$expr = self::mustache( (string) $el->getAttribute( 'list' ) );
		$as   = $el->getAttribute( 'as' ) !== '' ? (string) $el->getAttribute( 'as' ) : 'item';
		$lists = $this->evaluate_all( $expr, $loop );
		$base  = $lists[ $primary ];
		if ( ! is_array( $base ) ) {
			if ( $base !== null ) {
				$this->notes[] = 'sc-for list is not an array: ' . $expr;
			}
			return '';
		}
		$base = array_values( $base );
		$out  = '';
		foreach ( $base as $i => $item ) {
			$sub = $loop;
			foreach ( $this->vals as $vi => $vals ) {
				$list = $lists[ $vi ];
				$list = is_array( $list ) ? array_values( $list ) : array();
				$sub[ $vi ]          = $loop[ $vi ] ?? array();
				$sub[ $vi ][ $as ]    = array_key_exists( $i, $list ) ? $list[ $i ] : $item;
				$sub[ $vi ]['$index'] = $i;
			}
			$out .= $this->render_children( $el, $sub, $primary, $gate );
		}

		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $loop
	 * @param array<string, mixed>             $gate
	 * @param array<int, string>               $marks Extra classes from an enclosing gated branch.
	 */
	private function render_element( \DOMElement $el, string $tag, array $loop, int $primary, array $gate, array $marks = array() ): string {
		foreach ( $this->pending_marks as $pending ) {
			$marks = array_merge( $marks, $pending );
		}
		$this->pending_marks_consumed();

		$classes    = $marks;
		$attrs      = array();
		$data       = array();
		$this_id    = 0;
		$style_base = '';
		$css_vars   = array();
		$followed   = array();

		foreach ( iterator_to_array( $el->attributes ) as $attr ) {
			if ( ! $attr instanceof \DOMAttr ) {
				continue;
			}
			$name  = strtolower( $attr->name );
			$value = (string) $attr->value;

			if ( $name === 'sc-name' || $name === 'data-dc-tpl' || str_starts_with( $name, 'hint-' ) ) {
				continue;
			}
			if ( str_starts_with( $name, 'style-' ) ) {
				$classes[] = $this->pseudo_class( substr( $name, 6 ), $value );
				continue;
			}
			if ( str_starts_with( $name, 'on' ) && strlen( $name ) > 2 ) {
				$this->wire_handler( $name, $value, $loop, $primary, $classes, $data, $attrs );
				continue;
			}
			// A ref is React's handle on the element, never an attribute of it. The element of a ref a size is measured of says so,
			// for the runtime: `data-dxui-measured="hh:offsetHeight"`.
			if ( $name === 'ref' ) {
				$measured = $this->measured_of( $value, $loop, $primary );
				if ( $measured !== '' ) {
					$data['data-dxui-measured'] = trim( ( $data['data-dxui-measured'] ?? '' ) . ' ' . $measured );
				}
				continue;
			}
			if ( ! str_contains( $value, '{{' ) ) {
				if ( in_array( $name, self::BOOLEAN_ATTRS, true ) && $value === '' ) {
					continue;
				}
				if ( $name === 'style' ) {
					$style_base = $value;
					continue;
				}
				if ( $name === 'class' ) {
					$classes = array_merge( $classes, preg_split( '/\s+/', trim( $value ) ) ?: array() );
					continue;
				}
				$attrs[ $name ] = $value;
				continue;
			}

			$values = $this->attribute_values( $value, $loop );
			if ( $name === 'style' ) {
				$this_id = $this_id ?: ++$this->seq;
				$style_base = $this->project_style( $values, $primary, $this_id, $gate, $classes, $data );
				$follows    = $this->measure !== array() ? $this->follows_measure( $value, $loop, $primary ) : '';
				if ( $follows !== '' ) {
					$data['data-dxui-measure'] = $follows;
				}
				continue;
			}
			if ( $name === 'class' ) {
				$classes = array_merge( $classes, preg_split( '/\s+/', trim( Dc_Js::to_string( $values[ $primary ] ) ) ) ?: array() );
				continue;
			}
			if ( preg_match( self::STATE_ATTRS, $name ) === 1 ) {
				$followed[ $name ] = $values;
			}
			$v = $values[ $primary ];
			if ( ( $name === 'value' || $name === 'checked' ) && $v === null ) {
				$v = $name === 'checked' ? false : '';
			}
			if ( $v === null || $v === false ) {
				continue;
			}
			if ( $v === true ) {
				$attrs[ $name ] = '';
				continue;
			}
			$attrs[ $name ] = Dc_Js::to_string( $v );
		}

		// Static inline style, plus whatever project_style() left inline.
		if ( $style_base !== '' ) {
			$attrs['style'] = $style_base;
		}

		// What componentDidMount() sets on the first element matching a
		// selector — `first.open = true` on the first FAQ.
		foreach ( $this->mount_attrs as $i => $mount ) {
			if ( $mount['done'] || ! self::matches( $tag, $attrs, $classes, $mount['selector'] ) ) {
				continue;
			}
			$this->mount_attrs[ $i ]['done'] = true;
			$attrs[ strtolower( $mount['attr'] ) ] = '';
		}

		$classes = array_values( array_unique( array_filter( array_map( 'trim', $classes ) ) ) );
		// A trigger's aria-expanded and aria-selected are the runtime's: it sets them from the trigger's own mark.
		if ( self::has_prefix( $classes, 'dxui-toggle-' ) ) {
			unset( $followed['aria-expanded'], $followed['aria-selected'] );
		}
		foreach ( $this->attr_maps( $followed, $primary ) as $key => $map ) {
			$data[ 'data-dxui-attr-' . $key ] = (string) wp_json_encode( $map );
		}
		$html = '<' . $tag;
		if ( $classes !== array() ) {
			$html .= ' class="' . esc_attr( implode( ' ', $classes ) ) . '"';
		}
		foreach ( $attrs as $name => $value ) {
			if ( $name === 'class' ) {
				continue;
			}
			$html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		foreach ( $data as $name => $value ) {
			$html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		$html .= '>';
		if ( in_array( $tag, self::VOID, true ) ) {
			return $html;
		}
		$html .= $this->render_children( $el, $loop, $primary, $gate );

		return $html . '</' . $tag . '>';
	}

	/**
	 * The sizes measured of the element a `ref` attribute names, as `key:size` pairs: `hh:offsetHeight` for the header whose
	 * height `hh` holds, `hh:rectHeight:ceil` for one the design rounds up. '' for a ref nothing is measured of.
	 *
	 * @param array<int, array<string, mixed>> $loop
	 */
	private function measured_of( string $raw, array $loop, int $primary ): string {
		if ( $this->measure === array() || ! str_contains( $raw, '{{' ) ) {
			return '';
		}
		$ref  = $this->attribute_values( $raw, $loop )[ $primary ] ?? null;
		$name = is_array( $ref ) ? (string) ( $ref[ Dc_Script::REF ] ?? '' ) : '';
		$out  = array();
		foreach ( $this->measure as $key => $m ) {
			if ( $name !== '' && $m['ref'] === $name ) {
				$out[] = $key . ':' . $m['size'] . ( $m['round'] !== '' ? ':' . $m['round'] : '' );
			}
		}

		return implode( ' ', $out );
	}

	/**
	 * The properties of a style that follow a size the page measures, for the runtime to work out from the size it measures:
	 * `height:hh:1:0` is a height of 1 × hh + 0 pixels, the spacer under a fixed header (`height: {{ headerH }}`, headerH
	 * `(hh || 130) + 'px'`). The style is rendered with the measured key at each of the probes; a property that changes with
	 * it in pixels on a straight line follows it. One that changes any other way cannot be followed, is drawn as it first
	 * renders, and is noted.
	 *
	 * @param array<int, array<string, mixed>> $loop
	 */
	private function follows_measure( string $raw, array $loop, int $primary ): string {
		$tokens = array();
		foreach ( $this->measure as $key => $m ) {
			$decls = array();
			foreach ( self::PROBES as $probe ) {
				$vals = $this->probe_vals( $primary, $key, $probe );
				$v    = preg_match( '/^\s*\{\{([\s\S]+?)\}\}\s*$/', $raw, $whole ) === 1
					? $this->resolve( $whole[1], $vals, $loop[ $primary ] ?? array() )
					: $this->joined( $raw, $vals, $loop[ $primary ] ?? array() );
				$decls[ $probe ] = self::declarations( is_array( $v ) ? Dc_Js_Element::style_object( $v ) : Dc_Js::to_string( $v ?? '' ) );
			}
			$props = array_unique( array_merge( ...array_values( array_map( 'array_keys', $decls ) ) ) );
			foreach ( $props as $prop ) {
				$px = array();
				foreach ( self::PROBES as $probe ) {
					$px[ $probe ] = $decls[ $probe ][ $prop ] ?? null;
				}
				if ( count( array_unique( array_map( 'strval', $px ) ) ) === 1 ) {
					continue;
				}
				foreach ( $px as $probe => $text ) {
					if ( ! is_string( $text ) || preg_match( '/^(-?(?:\d+\.?\d*|\.\d+))px$/', trim( $text ), $num ) !== 1 ) {
						$px = null;
						break;
					}
					$px[ $probe ] = (float) $num[1];
				}
				$lo = self::PROBES[0];
				$hi = self::PROBES[ count( self::PROBES ) - 1 ];
				$a  = is_array( $px ) ? ( $px[ $hi ] - $px[ $lo ] ) / ( $hi - $lo ) : 0.0;
				$b  = is_array( $px ) ? $px[ $lo ] - $a * $lo : 0.0;
				$on = is_array( $px ) && array_filter( $px, static fn( float $v, int $probe ): bool => abs( $a * $probe + $b - $v ) > 0.01, ARRAY_FILTER_USE_BOTH ) === array();
				if ( ! $on ) {
					$this->notes[] = 'style ' . $prop . ' follows a size the page measures (' . $key . ') in a way the page cannot follow: drawn as it first renders';
					continue;
				}
				$tokens[] = $prop . ':' . $key . ':' . self::number( $a ) . ':' . self::number( $b );
			}
		}

		return implode( ' ', $tokens );
	}

	/**
	 * What a variant renders with when the measured key holds a probe.
	 *
	 * @return array<string, mixed>
	 */
	private function probe_vals( int $variant, string $key, int $probe ): array {
		$id = $variant . ':' . $key . ':' . $probe;
		if ( ! isset( $this->probe_vals[ $id ] ) ) {
			$state                   = $this->variants[ $variant ]['state'] ?? $this->base_state;
			$state[ $key ]           = $probe;
			$this->probe_vals[ $id ] = $this->script->render_vals( $state );
		}

		return $this->probe_vals[ $id ];
	}

	/**
	 * A mixed attribute (`height:{{ headerH }}`) as one string, for one set of values.
	 *
	 * @param array<string, mixed> $vals
	 * @param array<string, mixed> $loop
	 */
	private function joined( string $raw, array $vals, array $loop ): string {
		$s = '';
		foreach ( preg_split( '/\{\{([\s\S]+?)\}\}/', $raw, -1, PREG_SPLIT_DELIM_CAPTURE ) ?: array( $raw ) as $k => $part ) {
			if ( $k % 2 === 1 ) {
				$v  = $this->resolve( $part, $vals, $loop );
				$s .= $v === null ? '' : Dc_Js::to_string( $v );
			} else {
				$s .= $part;
			}
		}

		return $s;
	}

	/** A number as short as it is exact: 1, 0.5, -12. */
	private static function number( float $n ): string {
		$r = round( $n, 4 );

		return (string) ( floor( $r ) === $r ? (int) $r : $r );
	}

	/**
	 * A simple selector — `details[data-faq-first]`, `#id`, `.class`,
	 * `tag[attr="v"]` — against an element being emitted.
	 *
	 * @param array<string, string> $attrs
	 * @param array<int, string>    $classes
	 */
	private static function matches( string $tag, array $attrs, array $classes, string $selector ): bool {
		$selector = trim( $selector );
		if ( preg_match( '/^([a-z][a-z0-9-]*)?((?:[#.\[][^#.\[\]]*\]?)*)$/i', $selector, $m ) !== 1 ) {
			return false;
		}
		if ( $m[1] !== '' && strtolower( $m[1] ) !== $tag ) {
			return false;
		}
		if ( preg_match_all( '/#([\w-]+)|\.([\w-]+)|\[([\w-]+)(?:=["\']?([^"\'\]]*)["\']?)?\]/', (string) $m[2], $parts, PREG_SET_ORDER ) ) {
			foreach ( $parts as $part ) {
				if ( isset( $part[1] ) && $part[1] !== '' ) {
					if ( ( $attrs['id'] ?? '' ) !== $part[1] ) {
						return false;
					}
				} elseif ( isset( $part[2] ) && $part[2] !== '' ) {
					if ( ! in_array( $part[2], $classes, true ) ) {
						return false;
					}
				} elseif ( isset( $part[3] ) ) {
					if ( ! array_key_exists( strtolower( $part[3] ), $attrs ) ) {
						return false;
					}
					if ( isset( $part[4] ) && $part[4] !== '' && $attrs[ strtolower( $part[3] ) ] !== $part[4] ) {
						return false;
					}
				}
			}
		}

		return true;
	}

	private function pending_marks_consumed(): void {
		// Marks carried through a nested directive apply to every element it
		// renders; they are popped by with_pending_marks(), not here.
	}

	/**
	 * A `{{ }}`-bearing attribute under every variant: the raw value for a
	 * whole-attribute binding, a joined string for a mixed one.
	 *
	 * @param array<int, array<string, mixed>> $loop
	 * @return array<int, mixed>
	 */
	private function attribute_values( string $raw, array $loop ): array {
		if ( preg_match( '/^\s*\{\{([\s\S]+?)\}\}\s*$/', $raw, $m ) === 1 ) {
			return $this->evaluate_all( $m[1], $loop );
		}
		$parts = preg_split( '/\{\{([\s\S]+?)\}\}/', $raw, -1, PREG_SPLIT_DELIM_CAPTURE ) ?: array( $raw );
		$out   = array();
		foreach ( $this->vals as $i => $vals ) {
			$s = '';
			foreach ( $parts as $k => $part ) {
				if ( $k % 2 === 1 ) {
					$v  = $this->resolve( $part, $vals, $loop[ $i ] ?? array() );
					$s .= $v === null ? '' : Dc_Js::to_string( $v );
				} else {
					$s .= $part;
				}
			}
			$out[ $i ] = $s;
		}

		return $out;
	}

	private static function mustache( string $raw ): string {
		return preg_match( '/^\s*\{\{([\s\S]+?)\}\}\s*$/', $raw, $m ) === 1 ? trim( $m[1] ) : trim( $raw );
	}

	/**
	 * Split a CSS text into declarations, first-colon, keeping order.
	 *
	 * @return array<string, string>
	 */
	private static function declarations( string $css ): array {
		$out = array();
		foreach ( self::split_declarations( $css ) as $decl ) {
			$i = strpos( $decl, ':' );
			if ( $i === false ) {
				continue;
			}
			$prop = strtolower( trim( substr( $decl, 0, $i ) ) );
			if ( $prop === '' ) {
				continue;
			}
			$out[ $prop ] = trim( substr( $decl, $i + 1 ) );
		}

		return $out;
	}

	/** Split on `;` outside parentheses and quotes. */
	private static function split_declarations( string $css ): array {
		$out   = array();
		$depth = 0;
		$quote = '';
		$cur   = '';
		for ( $i = 0, $n = strlen( $css ); $i < $n; $i++ ) {
			$ch = $css[ $i ];
			if ( $quote !== '' ) {
				$cur .= $ch;
				if ( $ch === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( $ch === '"' || $ch === "'" ) {
				$quote = $ch;
			} elseif ( $ch === '(' ) {
				++$depth;
			} elseif ( $ch === ')' ) {
				--$depth;
			} elseif ( $ch === ';' && $depth === 0 ) {
				$out[] = $cur;
				$cur   = '';
				continue;
			}
			$cur .= $ch;
		}
		if ( trim( $cur ) !== '' ) {
			$out[] = $cur;
		}

		return $out;
	}

	/**
	 * Static declarations stay inline; the ones that change with state move
	 * into classes the runtime (or a media query) switches.
	 *
	 * @param array<int, mixed>    $values Style text per variant.
	 * @param array<string, mixed> $gate
	 * @param array<int, string>   $classes
	 * @param array<string, string> $data
	 * @return string The inline style to keep.
	 */
	private function project_style( array $values, int $primary, int $id, array $gate, array &$classes, array &$data ): string {
		$decls = array();
		foreach ( $values as $i => $v ) {
			// `style="{{ svgStyle }}"` with an object, as React takes it.
			$decls[ $i ] = self::declarations( is_array( $v ) ? Dc_Js_Element::style_object( $v ) : Dc_Js::to_string( $v ?? '' ) );
		}
		$base = $decls[ $primary ];
		$pm   = $this->variants[ $primary ]['mobile'];

		// Which properties vary, and with what.
		$media_diff = array();
		$key_diff   = array(); // key → value-slug → decls
		foreach ( $decls as $i => $d ) {
			if ( $i === $primary ) {
				continue;
			}
			$variant = $this->variants[ $i ];
			$changed = array();
			foreach ( array_unique( array_merge( array_keys( $base ), array_keys( $d ) ) ) as $prop ) {
				if ( ( $base[ $prop ] ?? null ) !== ( $d[ $prop ] ?? null ) ) {
					$changed[ $prop ] = $d[ $prop ] ?? 'initial';
				}
			}
			if ( $changed === array() ) {
				continue;
			}
			if ( $variant['key'] === null ) {
				if ( $variant['mobile'] !== $pm && ! isset( $gate['mobile'] ) ) {
					$media_diff = $changed;
				}
				continue;
			}
			if ( $variant['mobile'] !== $pm ) {
				continue;
			}
			$key_diff[ $variant['key'] ][ self::slug( $variant['value'] ) ] = array( 'value' => $variant['value'], 'decls' => $changed );
		}
		if ( $media_diff === array() && $key_diff === array() ) {
			return self::join_declarations( $base );
		}

		$variable = array_keys( $media_diff );
		foreach ( $key_diff as $per_value ) {
			foreach ( $per_value as $entry ) {
				$variable = array_merge( $variable, array_keys( $entry['decls'] ) );
			}
		}
		$variable = array_unique( $variable );

		$inline = array();
		$moved  = array();
		foreach ( $base as $prop => $val ) {
			if ( in_array( $prop, $variable, true ) ) {
				$moved[ $prop ] = $val;
			} else {
				$inline[ $prop ] = $val;
			}
		}
		$cls = 'dxui-dc-' . $id;
		$classes[] = $cls;
		if ( $moved !== array() ) {
			$this->css .= '.' . $cls . ' { ' . self::join_declarations( $moved ) . " }\n";
		}
		if ( $media_diff !== array() && $this->breakpoint > 0 ) {
			$query = $pm ? '(min-width: ' . ( $this->breakpoint + 1 ) . 'px)' : '(max-width: ' . $this->breakpoint . 'px)';
			$this->css .= '@media ' . $query . ' { .' . $cls . ' { ' . self::join_declarations( $media_diff ) . " } }\n";
		}
		foreach ( $key_diff as $key => $per_value ) {
			$kind = $this->key_kind[ $key ] ?? 'enum';
			if ( $kind === 'bool' ) {
				// One class, added while the state is on (or off).
				$on_now = $this->base_state_bool( $key, $primary );
				$entry  = reset( $per_value );
				$vc     = $cls . '--' . $key . '-' . ( $on_now ? 'off' : 'on' );
				$this->css .= '.' . $vc . ' { ' . self::join_declarations( $entry['decls'] ) . " }\n";
				$classes[]  = 'dxui-cls-' . $key;
				$data[ 'data-dxui-' . ( $on_now ? 'off' : 'on' ) . '-' . $key ] = $vc;
				continue;
			}
			foreach ( $per_value as $slug => $entry ) {
				$vc = $cls . '--' . $key . '-' . $slug;
				$this->css .= '.' . $vc . ' { ' . self::join_declarations( $entry['decls'] ) . " }\n";
				if ( $entry['value'] === null || $entry['value'] === false ) {
					// The "none" value: applied while no valued projection holds.
					$classes[] = 'dxui-cls-' . $key;
					$data[ 'data-dxui-off-' . $key ] = $vc;
					continue;
				}
				$classes[] = 'dxui-cls-' . $key . '--' . $slug;
				$data[ 'data-dxui-on-' . $key . '-' . $slug ] = $vc;
			}
		}

		return self::join_declarations( $inline );
	}

	/** @param array<string, string> $decls */
	private static function join_declarations( array $decls ): string {
		$out = array();
		foreach ( $decls as $prop => $val ) {
			$out[] = $prop . ':' . $val;
		}

		return implode( ';', $out );
	}

	/** `style-hover="…"` → `.dxui-sh-N:hover { … !important }`, as the runtime does. */
	private function pseudo_class( string $pseudo, string $decls ): string {
		$class = 'dxui-sh-' . ( ++$this->seq );
		$parts = array();
		foreach ( self::declarations( $decls ) as $prop => $val ) {
			$parts[] = $prop . ':' . $val . ( in_array( $pseudo, array( 'before', 'after' ), true ) ? '' : ' !important' );
		}
		$colon = in_array( $pseudo, array( 'before', 'after', 'placeholder', 'marker', 'selection' ), true ) ? '::' : ':';
		$this->css .= '.' . $class . $colon . $pseudo . ' { ' . implode( ';', $parts ) . " }\n";

		return $class;
	}

	/**
	 * `onClick="{{ handler }}"` → the runtime markers that reproduce it.
	 *
	 * @param array<int, array<string, mixed>> $loop
	 * @param array<int, string>               $classes
	 * @param array<string, string>            $data
	 * @param array<string, string>            $attrs
	 */
	private function wire_handler( string $event, string $raw, array $loop, int $primary, array &$classes, array &$data, array &$attrs ): void {
		$expr = self::mustache( $raw );
		$fn   = $this->resolve( $expr, $this->vals[ $primary ], $loop[ $primary ] ?? array() );
		if ( ! $fn instanceof Dc_Js_Fn ) {
			return;
		}
		$hover = in_array( $event, array( 'onmouseenter', 'onmouseover', 'onpointerenter', 'onfocus' ), true ) ? 'enter'
			: ( in_array( $event, array( 'onmouseleave', 'onmouseout', 'onpointerleave', 'onblur' ), true ) ? 'leave' : '' );
		if ( $event === 'onsubmit' ) {
			$this->wire_submit( $fn, $data );
			return;
		}
		if ( $event !== 'onclick' && $hover === '' ) {
			return; // onChange / onInput: form state, no layout.
		}
		$this->wire_patches( $fn, $hover, $classes, $data, $attrs );
	}

	/**
	 * `<form onSubmit="{{ onSubmit }}">` whose handler stops the browser's own submit and moves the state — a form in steps, its
	 * Continue a submit button: `(e) => { e.preventDefault(); this.setState({ step: Math.min(4, step + 1) }) }`. Without this the
	 * button sent the form, the page reloaded, and the second step was never seen. The form is marked as a click trigger would be,
	 * under names of its own (data-dxui-submit holds the trigger's classes, data-dxui-submit-step its data-dxui-step, …): a
	 * `dxui-toggle-` class on the form would make every click inside it a trigger. The runtime moves the state when the form is
	 * submitted, and stops the submit. A handler that lets the browser submit is left to it.
	 *
	 * @param array<string, string> $data
	 */
	private function wire_submit( Dc_Js_Fn $fn, array &$data ): void {
		if ( ! $this->script->prevents_default( $fn ) ) {
			return;
		}
		// The state's starting value is told by a trigger in the form (or by the step shown), not by the form.
		$seeded  = $this->init_done;
		$classes = array();
		$marks   = array();
		$attrs   = array();
		$this->wire_patches( $fn, '', $classes, $marks, $attrs );
		$this->init_done = $seeded;
		$toggles         = array_values( array_filter( $classes, static fn( string $c ): bool => str_starts_with( $c, 'dxui-toggle-' ) ) );
		if ( $toggles === array() ) {
			return;
		}
		$data['data-dxui-submit'] = implode( ' ', $toggles );
		foreach ( array( 'step', 'clamp', 'set', 'mode' ) as $name ) {
			if ( isset( $marks[ 'data-dxui-' . $name ] ) ) {
				$data[ 'data-dxui-submit-' . $name ] = $marks[ 'data-dxui-' . $name ];
			}
		}
	}

	/**
	 * The markers a handler's state changes ask for, on the element that runs it.
	 *
	 * @param array<int, string>    $classes
	 * @param array<string, string> $data
	 * @param array<string, string> $attrs
	 */
	private function wire_patches( Dc_Js_Fn $fn, string $hover, array &$classes, array &$data, array &$attrs ): void {
		$patches = $this->script->patches( $fn );
		foreach ( $patches as $key => $descriptors ) {
			if ( ! array_key_exists( $key, $this->base_state ) || is_array( $this->base_state[ $key ] ) ) {
				continue;
			}
			$sets = array();
			$flip = false;
			$step = null;
			foreach ( $descriptors as $d ) {
				if ( isset( $d['flip'] ) ) {
					$flip = true;
				} elseif ( array_key_exists( 'set', $d ) ) {
					$sets[] = $this->normalise( $key, $d['set'] );
				} elseif ( isset( $d['step'] ) ) {
					$step = $d;
				}
			}
			if ( $hover === 'leave' ) {
				// Leaving closes: the wrap's mouseleave handles a hover-opened
				// value; a leave handler on the trigger itself is marked so.
				$data['data-dxui-hover-self'] = '1';
				if ( ! in_array( 'dxui-toggle-' . $key, $classes, true ) && ! self::has_prefix( $classes, 'dxui-toggle-' . $key . '--' ) ) {
					$classes[] = 'dxui-toggle-' . $key;
					$data['data-dxui-set'] = 'null';
					$data['data-dxui-hover'] = 'leave';
				}
				continue;
			}
			if ( $step !== null ) {
				$classes[]              = 'dxui-toggle-' . $key;
				$data['data-dxui-step'] = (string) $step['step'];
				if ( isset( $step['clamp'] ) ) {
					$data['data-dxui-clamp'] = '1';
				}
				$this->init_marker( $key, $data );
			} elseif ( $flip ) {
				$classes[] = 'dxui-toggle-' . $key;
				$attrs['aria-expanded'] = Dc_Js::truthy( $this->base_state[ $key ] ) ? 'true' : 'false';
			} else {
				$nulls  = array_filter( $sets, static fn( $v ) => $v === null || $v === false );
				$values = array_values( array_filter( $sets, static fn( $v ) => $v !== null && $v !== false ) );
				if ( $values === array() ) {
					$classes[]             = 'dxui-toggle-' . $key;
					$data['data-dxui-set'] = 'null';
				} elseif ( count( $values ) === 1 && $values[0] === true ) {
					$classes[]             = 'dxui-toggle-' . $key;
					$data['data-dxui-set'] = 'true';
				} else {
					$classes[] = 'dxui-toggle-' . $key . '--' . self::slug( $values[0] );
					if ( $nulls !== array() ) {
						$data['data-dxui-mode'] = 'toggle';
					}
					$attrs['aria-expanded'] = $this->same( $this->base_state[ $key ], $values[0] ) ? 'true' : 'false';
					$this->init_marker( $key, $data );
				}
			}
			if ( $hover === 'enter' ) {
				$data['data-dxui-hover'] = 'enter';
			}
		}
	}

	/** @param array<int, string> $classes */
	private static function has_prefix( array $classes, string $prefix ): bool {
		foreach ( $classes as $c ) {
			if ( str_starts_with( $c, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * An enum state starting at a real value (openFaq: 0, formStep: 1) has
	 * to tell the machine so, once, or a relative step has no origin.
	 *
	 * @param array<string, string> $data
	 */
	private function init_marker( string $key, array &$data ): void {
		if ( isset( $this->init_done[ $key ] ) ) {
			return;
		}
		$v = $this->base_state[ $key ] ?? null;
		if ( $v === null || is_bool( $v ) ) {
			return;
		}
		$this->init_done[ $key ]  = true;
		$data['data-dxui-init']   = Dc_Js::to_string( $v );
	}

	/** A state value as a class-safe token. */
	private static function slug( mixed $value ): string {
		$s = sanitize_html_class( Dc_Js::to_string( $value ) );

		return $s === '' ? '0' : $s;
	}

	/**
	 * @param array<int, array<string, mixed>> $loop
	 * @param array<string, mixed>             $gate
	 */
	private function render_text( \DOMText $node, array $loop, int $primary, array $gate ): string {
		$text = $node->nodeValue ?? '';
		$parent = $node->parentNode instanceof \DOMElement ? strtolower( $node->parentNode->tagName ) : '';
		$plain  = in_array( $parent, self::TEXT_ONLY, true );
		/*
		 * A <style> or <script> is read by the browser as written, entities
		 * and all: escaped, `.a > .b` became `.a &gt; .b`, which matches
		 * nothing, and a JSON-LD script stopped being JSON. Its text and the
		 * values put in it are written as they are (Jsx_Compiler::raw_text()).
		 */
		if ( $parent === 'style' || $parent === 'script' ) {
			$raw = preg_replace_callback(
				'/\{\{([\s\S]+?)\}\}/',
				function ( array $m ) use ( $loop, $primary ): string {
					$v = $this->evaluate_all( $m[1], $loop )[ $primary ];

					return $v === null || is_bool( $v ) || $v instanceof Dc_Js_Element || is_array( $v ) ? '' : Dc_Js::to_string( $v );
				},
				$text
			);

			return Jsx_Compiler::raw_text( (string) $raw );
		}
		if ( ! str_contains( $text, '{{' ) ) {
			// The runtime drops whitespace-only text that has no space character.
			if ( trim( $text ) === '' && ! str_contains( $text, ' ' ) ) {
				return '';
			}
			return $plain ? esc_html( $text ) : esc_html( $text );
		}
		$parts = preg_split( '/\{\{([\s\S]+?)\}\}/', $text, -1, PREG_SPLIT_DELIM_CAPTURE ) ?: array( $text );
		$out   = '';
		foreach ( $parts as $k => $part ) {
			if ( $k % 2 === 0 ) {
				$out .= esc_html( $part );
				continue;
			}
			$values = $this->evaluate_all( $part, $loop );
			$v      = $values[ $primary ];
			if ( $v instanceof Dc_Js_Element || ( is_array( $v ) && array_is_list( $v ) ) ) {
				$out .= Dc_Js_Element::child_html( $v );
				continue;
			}
			if ( $v === null || is_bool( $v ) ) {
				continue;
			}
			$string = Dc_Js::to_string( $v );
			if ( $plain ) {
				$out .= esc_html( $string );
				continue;
			}
			$out .= $this->text_span( $string, $values, $primary );
		}

		return $out;
	}

	/**
	 * `<span class="sc-interp">` as the runtime renders it — with a text map
	 * when the words change with state ("+ 8 more cities" / "− Show fewer").
	 *
	 * @param array<int, mixed> $values
	 */
	private function text_span( string $text, array $values, int $primary ): string {
		// Every reading of a state whose words change, those equal to the first too: "Continue" at step 2 is what step 3's "Send
		// my request" goes back to.
		$maps    = array();
		$changes = array();
		$pm      = $this->variants[ $primary ]['mobile'];
		foreach ( $values as $i => $v ) {
			$variant = $this->variants[ $i ];
			if ( $variant['key'] === null || $variant['mobile'] !== $pm ) {
				continue;
			}
			$s = $v === null || is_bool( $v ) ? '' : Dc_Js::to_string( $v );
			$maps[ $variant['key'] ][ self::machine_key( $variant['value'] ) ] = $s;
			if ( $s !== $text ) {
				$changes[ $variant['key'] ] = true;
			}
		}
		$maps  = array_intersect_key( $maps, $changes );
		$attrs = '';
		foreach ( $maps as $key => $map ) {
			$map[ self::machine_key( $this->base_state[ $key ] ?? null ) ] = $text;
			$attrs .= ' data-dxui-text-' . $key . '="' . esc_attr( (string) wp_json_encode( $map ) ) . '"';
		}

		return '<span class="sc-interp"' . $attrs . '>' . esc_html( $text ) . '</span>';
	}

	/**
	 * The attributes of an element that change with a state, by state: `{"aria-valuenow": {"1": "23", "2": "56"}}`, every reading
	 * keyed by the value as the machine spells it, as a text map is (text_span()). An attribute the design leaves out at a value
	 * (null, false) is null there; one it sets bare (true) is ''. Only a state that changes some attribute of the element has one.
	 *
	 * @param array<string, array<int, mixed>> $followed attribute name → its value in each variant
	 * @return array<string, array<string, array<string, ?string>>>
	 */
	private function attr_maps( array $followed, int $primary ): array {
		$spell = static function ( mixed $v ): ?string {
			if ( $v === null || $v === false ) {
				return null;
			}

			return $v === true ? '' : Dc_Js::to_string( $v );
		};
		$pm    = $this->variants[ $primary ]['mobile'];
		$maps  = array();
		foreach ( $followed as $name => $values ) {
			$now     = $spell( $values[ $primary ] ?? null );
			$by      = array();
			$changes = array();
			foreach ( $values as $i => $v ) {
				$variant = $this->variants[ $i ];
				if ( $variant['key'] === null || $variant['mobile'] !== $pm ) {
					continue;
				}
				$s = $spell( $v );
				$by[ $variant['key'] ][ self::machine_key( $variant['value'] ) ] = $s;
				if ( $s !== $now ) {
					$changes[ $variant['key'] ] = true;
				}
			}
			foreach ( array_intersect_key( $by, $changes ) as $key => $map ) {
				$map[ self::machine_key( $this->base_state[ $key ] ?? null ) ] = $now;
				$maps[ $key ][ $name ] = $map;
			}
		}

		return $maps;
	}

	/**
	 * How the runtime's machine spells a state value as a map key. A word it takes from the trigger's class, as slug() wrote it
	 * there: "Water damage" is `help--Waterdamage`, so the machine holds "Waterdamage".
	 */
	private static function machine_key( mixed $value ): string {
		if ( $value === null || ( is_int( $value ) && $value < 0 ) ) {
			return 'null';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		return is_string( $value ) ? self::slug( $value ) : Dc_Js::to_string( $value );
	}
}
