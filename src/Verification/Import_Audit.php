<?php
/**
 * Check a converted page for the defects that conversion actually produces.
 *
 * Every rule here stands for something that shipped silently at least once: an
 * empty `<ol>`, an `<img>` with no src, raw TSX rendered as body copy, a
 * stylesheet with `@utility` left unexpanded, one font family linked twice. All
 * of them rendered a page that looked plausible, which is why none was noticed
 * until a design was measured against its own source.
 *
 * Pure PHP on purpose: this runs inside the request that finishes an import,
 * where there is no browser. Geometry against the design, block validity as the
 * editor computes it, and behaviour on a live page need
 * `bin/verify-import.cjs`; `report()` says so rather than implying the page is
 * fully verified.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Verification;

final class Import_Audit {

	public const META = '_dx_ui_audit';

	/** Source-code shapes that must never reach rendered copy. */
	private const LEAKED_SOURCE = '/(?:const\s+\w+\s*[:=]|=>\s*\{|\breturn\s*\(\s*<|\bimport\s+\w+\s+from\b|useState\(|className=\{)/';

	/** The files a picture, a video or a sound is: what an import copies to the media library from another site (Asset_Harvester). */
	private const MEDIA = 'png|jpe?g|webp|gif|svg|avif|ico|bmp|mp4|webm|ogv|mov|m4v|mp3|wav|ogg|m4a';

	/** Where on a page a finding is: its own content, or the header or the footer it is drawn with. */
	public const WHERE = array( 'page', 'header', 'footer' );

	/**
	 * Audit one generated page and everything it pulls in.
	 *
	 * A finding says what is wrong (`check`, a stable code, and `detail`), where (`where`: the page's own content, or the header or
	 * the footer it is drawn with) and what to do about it (`fix`, fix()); an image with no source also shows the first such tag
	 * (`snippet`). `checked_at` is when the page was checked.
	 *
	 * @return array{ok:bool, checked:int, findings:array<int, array<string, string>>, notices:array<int, array<string, string>>, note:string, checked_at:string}
	 */
	public function page( int $page_id ): array {
		$post = get_post( $page_id );
		if ( ! $post instanceof \WP_Post ) {
			return $this->result( array( array( 'check' => 'page', 'detail' => 'page ' . $page_id . ' does not exist' ) ), 0 );
		}

		$markup = (string) $post->post_content;
		/*
		 * The page's content holds its body sections; the header and footer it is drawn with are read too, each on its own, so a
		 * finding can say which of them it is in: Page_Chrome::as_read() is these two read together. A template part is read
		 * once, with the first of them that names it.
		 */
		$areas   = \DX_UI\Chrome\Page_Chrome::areas_read( $page_id, $markup );
		$regions = array(
			'page' => array(
				'markup'   => $markup,
				'rendered' => '',
			),
		);
		foreach ( array( 'header', 'footer' ) as $area ) {
			$regions[ $area ] = \DX_UI\Chrome\Page_Chrome::readable( array( $area => $areas[ $area ] ), $page_id );
		}
		$parts = array();
		$named = array();
		$read  = array();
		$whole = '';
		foreach ( $regions as $where => $region ) {
			$text = (string) $region['markup'];
			foreach ( $this->template_parts( (string) $region['markup'] ) as $slug => $content ) {
				if ( array_key_exists( $slug, $parts ) ) {
					continue;
				}
				$parts[ $slug ] = $content;
				$named[ $slug ] = $where;
				if ( null !== $content ) {
					$text .= "\n" . $content;
				}
			}
			$whole          .= $text;
			$read[ $where ] = $text . (string) $region['rendered'];
		}

		$findings = array_merge(
			$this->check_not_empty( $markup ),
			$this->check_blocks( $whole ),
			$this->check_parts( $parts, $named ),
			$this->in_each( $read, array( $this, 'check_images' ) ),
			$this->in_each( $read, array( $this, 'check_leaked_source' ) ),
			// The page's stylesheet is the page's: a background it names is drawn on it.
			$this->in_each( array( 'page' => $read['page'] . "\n" . $this->sheet_text( $page_id ) ) + $read, array( $this, 'check_remote_media' ) ),
			$this->check_stylesheet( $page_id ),
			$this->check_fonts( $page_id )
		);

		/*
		 * Editability: a soft fail when more than 30% of named blocks are raw
		 * HTML islands — enough to flag a conversion that is mostly uneditable,
		 * without failing every page that still has a few opaque chips.
		 * Controls and inline-style notes stay notices only (known gaps).
		 */
		$editability = $this->editability_pressure( $whole );
		$notices     = array_merge(
			$editability['notice'] !== null ? array( $editability['notice'] ) : array(),
			$this->note_controls( $whole ),
			$this->note_inline_styles( $whole )
		);
		if ( $editability['finding'] !== null ) {
			$findings[] = $editability['finding'];
		}

		$out = $this->result( $findings, 9, $notices );
		// Tag histogram from the compile, when the page still carries it.
		$islands = get_post_meta( $page_id, '_dx_ui_islands', true );
		if ( is_array( $islands ) && $islands !== array() ) {
			$out['islands'] = $islands;
		}

		return $out;
	}

	/**
	 * @param array<int, array<string, string>> $findings
	 * @param array<int, array<string, string>> $notices
	 * @return array{ok:bool, checked:int, findings:array<int, array<string, string>>, notices:array<int, array<string, string>>, note:string, checked_at:string}
	 */
	private function result( array $findings, int $checked, array $notices = array() ): array {
		$explained = array();
		foreach ( $findings as $finding ) {
			$where       = in_array( $finding['where'] ?? '', self::WHERE, true ) ? (string) $finding['where'] : 'page';
			$explained[] = array_merge(
				$finding,
				array(
					'where' => $where,
					'fix'   => self::fix( (string) $finding['check'], $where ),
				)
			);
		}

		return array(
			'ok'         => $findings === array(),
			'checked'    => $checked,
			'findings'   => $explained,
			'notices'    => array_values( $notices ),
			'note'       => __( 'Geometry, editor block validity and page behaviour are not covered here: open the page on the site and in the editor to see those.', 'dx-ui' ),
			'checked_at' => gmdate( 'c' ),
		);
	}

	/**
	 * What to do about a finding, in a sentence a person can act on: where it is fixed, and how.
	 *
	 * @param string $check A finding's `check`.
	 * @param string $where Where it is: 'page', 'header' or 'footer'.
	 */
	public static function fix( string $check, string $where = 'page' ): string {
		$header = 'header' === $where;
		$footer = 'footer' === $where;
		switch ( $check ) {
			case 'page':
				return __( 'The page is gone: nothing to fix on it.', 'dx-ui' );
			case 'not-empty':
				return __( 'Nothing of the design reached this page. Import the design again, or build the page in the editor.', 'dx-ui' );
			case 'blocks-registered':
				return __( 'Turn on the plugin those blocks come from, or replace them in the editor.', 'dx-ui' );
			case 'blocks-parse':
				return __( 'Open the page in the editor and look at what it shows as Classic or invalid blocks, or import the design again.', 'dx-ui' );
			case 'template-parts':
				if ( $header ) {
					return __( 'The header the page names is not there for this theme. Import the design again with its header, or choose another header for the page.', 'dx-ui' );
				}
				if ( $footer ) {
					return __( 'The footer the page names is not there for this theme. Import the design again with its footer, or choose another footer for the page.', 'dx-ui' );
				}

				return __( 'A template part the page names is not there for this theme. Import the design again, or remove it from the page in the editor.', 'dx-ui' );
			case 'image-sources':
				if ( $header ) {
					return __( 'Edit the header and choose a picture for the image that has none.', 'dx-ui' );
				}
				if ( $footer ) {
					return __( 'Edit the footer and choose a picture for the image that has none.', 'dx-ui' );
				}

				return __( 'Open the page in the editor and choose a picture for the image that has none.', 'dx-ui' );
			case 'remote-media':
				if ( $header ) {
					return __( 'Import the design again: the import copies such a file when the other site answers. If it stays, upload the file to the media library and use it in its place in the header.', 'dx-ui' );
				}
				if ( $footer ) {
					return __( 'Import the design again: the import copies such a file when the other site answers. If it stays, upload the file to the media library and use it in its place in the footer.', 'dx-ui' );
				}

				return __( 'Import the design again: the import copies such a file when the other site answers. If it stays, upload the file to the media library and use it in its place in the editor.', 'dx-ui' );
			case 'no-leaked-source':
				if ( $header ) {
					return __( 'Edit the header and delete the code it shows as text.', 'dx-ui' );
				}
				if ( $footer ) {
					return __( 'Edit the footer and delete the code it shows as text.', 'dx-ui' );
				}

				return __( 'Open the page in the editor and delete the code it shows as text.', 'dx-ui' );
			case 'stylesheet':
				return __( 'Import the design again: the page’s styles were not written, so it shows without them.', 'dx-ui' );
			case 'stylesheet-at-rules':
				return __( 'Import the design again with this version of the plugin; until then those rules of the design do nothing.', 'dx-ui' );
			case 'fonts-once':
				return __( 'Import the design again; if it stays, the design names that font in two places.', 'dx-ui' );
			case 'editability':
				return __( 'Apply native blocks on the design’s Blocks tab, or rebuild those sections with blocks in the editor.', 'dx-ui' );
		}

		return '';
	}

	/**
	 * What the import checks found on a page when they last checked it (META), as page() answers, or null when they never did: a
	 * page an import did not write, or one written before the checks were kept. A finding kept before findings said where they
	 * are, and what to do, is read as one on the page itself, with what to do about it.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function stored( int $page_id ): ?array {
		$audit = get_post_meta( $page_id, self::META, true );
		if ( ! is_array( $audit ) || ! is_array( $audit['findings'] ?? null ) ) {
			return null;
		}
		$findings = array();
		foreach ( $audit['findings'] as $finding ) {
			if ( ! is_array( $finding ) || ! is_string( $finding['check'] ?? null ) ) {
				continue;
			}
			$where      = in_array( $finding['where'] ?? '', self::WHERE, true ) ? (string) $finding['where'] : 'page';
			$findings[] = array_merge(
				array_map( 'strval', array_filter( $finding, 'is_scalar' ) ),
				array(
					'where' => $where,
					'fix'   => self::fix( (string) $finding['check'], $where ),
				)
			);
		}
		$audit['findings']   = $findings;
		$audit['notices']    = is_array( $audit['notices'] ?? null ) ? array_values( $audit['notices'] ) : array();
		$audit['ok']         = $findings === array();
		$audit['checked_at'] = is_string( $audit['checked_at'] ?? null ) ? $audit['checked_at'] : '';

		return $audit;
	}

	/**
	 * A check run on the page's content, its header and its footer apart, each finding saying which of them it is in.
	 *
	 * @param array<string, string> $read  'page' / 'header' / 'footer' => what is read there.
	 * @param callable             $check A check_*() that takes the text it reads.
	 * @return array<int, array<string, string>>
	 */
	private function in_each( array $read, callable $check ): array {
		$out = array();
		foreach ( $read as $where => $text ) {
			if ( '' === trim( $text ) ) {
				continue;
			}
			foreach ( $check( $text ) as $finding ) {
				$out[] = array_merge( $finding, array( 'where' => $where ) );
			}
		}

		return $out;
	}

	/**
	 * How much of the page a person can actually edit.
	 *
	 * A `dx-ui/html` block is a box of markup: no controls, no child blocks,
	 * nothing editable but the HTML itself. Above 30% opaque blocks the audit
	 * soft-fails so the import summary surfaces the gap; below that it stays a
	 * notice (every design still has some islands we have not closed).
	 *
	 * @return array{finding:array{check:string, detail:string}|null, notice:array{check:string, detail:string}|null}
	 */
	private function editability_pressure( string $markup ): array {
		$blocks = $this->flatten( parse_blocks( $markup ) );
		$total  = 0;
		$opaque = 0;

		foreach ( $blocks as $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			if ( $name === '' ) {
				continue;
			}
			++$total;
			if ( $name === 'dx-ui/html' || $name === 'core/html' ) {
				++$opaque;
			}
		}

		if ( $total === 0 || $opaque === 0 ) {
			return array( 'finding' => null, 'notice' => null );
		}

		$pct    = (int) round( $opaque / $total * 100 );
		$row    = array(
			'check'  => 'editability',
			'detail' => sprintf(
				/* translators: 1: opaque block count, 2: total blocks, 3: percentage. */
				__( '%1$d of %2$d blocks (%3$d%%) are raw-HTML blocks, which cannot be edited in the editor beyond their markup.', 'dx-ui' ),
				$opaque,
				$total,
				$pct
			),
		);

		if ( $pct > 30 ) {
			return array( 'finding' => $row, 'notice' => null );
		}

		return array( 'finding' => null, 'notice' => $row );
	}

	/**
	 * @deprecated 0.4.0 Use editability_pressure(); kept for callers that expect notice-only.
	 *
	 * @return array<int, array{check:string, detail:string}>
	 */
	private function note_editability( string $markup ): array {
		$pressure = $this->editability_pressure( $markup );
		$row      = $pressure['finding'] ?? $pressure['notice'];

		return $row !== null ? array( $row ) : array();
	}

	/**
	 * Controls that can be clicked against elements that can change.
	 *
	 * The runtime binds a click to a `dxui-toggle-*` marker and changes a
	 * `dxui-on-*` / `dxui-off-*` target. A trigger with no target is a control
	 * that responds to nothing — measured across the corpus at 390 triggers to
	 * 22 targets, which the browser probe reported as 38 of 158 controls inert.
	 *
	 * `aria-expanded` is counted separately and on purpose: it is right for
	 * assistive technology, and not one of the designs' stylesheets selects on
	 * it, so it must never be mistaken for the visual mechanism.
	 *
	 * @return array<int, array{check:string, detail:string}>
	 */
	private function note_controls( string $markup ): array {
		$triggers = (int) preg_match_all( '/dxui-toggle-[a-z0-9_-]+/i', $markup );
		if ( $triggers === 0 ) {
			return array();
		}

		$targets = (int) preg_match_all( '/dxui-(?:on|off)-[a-z0-9_-]+/i', $markup );
		if ( $targets >= $triggers ) {
			return array();
		}

		return array(
			array(
				'check'  => 'controls',
				'detail' => sprintf(
					/* translators: 1: "5 clickable controls", with its number, 2: "2 elements", with its number. */
					__( '%1$s but only %2$s the runtime can change, so some controls will do nothing.', 'dx-ui' ),
					/* translators: %d: number of clickable controls. */
					sprintf( _n( '%d clickable control', '%d clickable controls', $triggers, 'dx-ui' ), $triggers ),
					/* translators: %d: number of elements the page's runtime can change. */
					sprintf( _n( '%d element', '%d elements', $targets, 'dx-ui' ), $targets )
				),
			),
		);
	}

	/**
	 * Inline styles that would not survive a save by a restricted user.
	 *
	 * The import runs as an administrator, who has `unfiltered_html`, so kses
	 * never sees this markup. A contributor opening the page and pressing
	 * Update is a different matter: `safecss_filter_attr()` drops any property
	 * outside core's allow-list — `transition-delay`, `filter`, `animation` —
	 * and any value it will not parse, which includes our `oklch()` and
	 * `color-mix()` colours. Measured over the corpus: 376 of 978 attributes
	 * lose at least one declaration.
	 *
	 * @return array<int, array{check:string, detail:string}>
	 */
	private function note_inline_styles( string $markup ): array {
		if ( ! function_exists( 'safecss_filter_attr' ) ) {
			require_once ABSPATH . WPINC . '/kses.php';
		}

		preg_match_all( '/\sstyle="([^"]*)"/i', $markup, $matches );
		$styles = $matches[1] ?? array();
		if ( $styles === array() ) {
			return array();
		}

		$total = 0;
		$lossy = 0;
		foreach ( $styles as $style ) {
			$raw = html_entity_decode( (string) $style, ENT_QUOTES );
			if ( trim( $raw ) === '' ) {
				continue;
			}
			++$total;
			// Compare the property sets: a reformatted value is fine, a
			// dropped declaration is not.
			if ( self::properties( $raw ) !== self::properties( safecss_filter_attr( $raw ) ) ) {
				++$lossy;
			}
		}

		if ( $total === 0 || $lossy === 0 ) {
			return array();
		}

		return array(
			array(
				'check'  => 'inline-styles',
				'detail' => sprintf(
					/* translators: 1: lossy count, 2: total count. */
					__( '%1$d of %2$d inline styles would lose a declaration if a user without unfiltered_html saved this page.', 'dx-ui' ),
					$lossy,
					$total
				),
			),
		);
	}

	/**
	 * The property names in a style attribute, for comparing before and after.
	 *
	 * @return array<int, string>
	 */
	private static function properties( string $style ): array {
		$out = array();
		foreach ( explode( ';', $style ) as $declaration ) {
			$parts = explode( ':', $declaration, 2 );
			if ( count( $parts ) !== 2 ) {
				continue;
			}
			$name = strtolower( trim( $parts[0] ) );
			if ( $name !== '' ) {
				$out[] = $name;
			}
		}
		sort( $out );

		return $out;
	}

	/**
	 * @return array<int, array{check:string, detail:string}>
	 */
	private function check_not_empty( string $markup ): array {
		$blocks = $this->flatten( parse_blocks( $markup ) );
		if ( count( $blocks ) > 1 ) {
			return array();
		}

		/*
		 * One design imported as a wrapper group and nothing else, because its
		 * `/` route was a redirect stub and the real page lived a directory
		 * down. The page saved, the import reported success, and the result was
		 * 158 bytes.
		 */
		return array(
			array(
				'check'  => 'not-empty',
				'detail' => sprintf(
					/* translators: %d: number of blocks found. */
					_n( 'The page holds %d block — the conversion produced nothing to show.', 'The page holds %d blocks — the conversion produced nothing to show.', count( $blocks ), 'dx-ui' ),
					count( $blocks )
				),
			),
		);
	}

	/**
	 * @return array<int, array{check:string, detail:string}>
	 */
	private function check_blocks( string $markup ): array {
		$registry = \WP_Block_Type_Registry::get_instance();
		$unknown  = array();
		$orphans  = 0;

		foreach ( $this->flatten( parse_blocks( $markup ) ) as $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			if ( $name === '' ) {
				// A nameless block carrying real markup is a parse failure, not
				// the whitespace between two blocks.
				if ( trim( wp_strip_all_tags( (string) ( $block['innerHTML'] ?? '' ) ) ) !== '' ) {
					++$orphans;
				}
				continue;
			}
			if ( ! $registry->is_registered( $name ) ) {
				$unknown[ $name ] = true;
			}
		}

		$findings = array();
		if ( $unknown !== array() ) {
			$findings[] = array(
				'check'  => 'blocks-registered',
				'detail' => sprintf(
					/* translators: %s: comma-separated block names. */
					_n( 'Unregistered block: %s. It renders as nothing and cannot be edited.', 'Unregistered blocks: %s. They render as nothing and cannot be edited.', count( $unknown ), 'dx-ui' ),
					implode( ', ', array_keys( $unknown ) )
				),
			);
		}
		if ( $orphans > 0 ) {
			$findings[] = array(
				'check'  => 'blocks-parse',
				'detail' => sprintf(
					/* translators: %d: number of fragments. */
					_n( '%d markup fragment sits outside any block — the serialized output is malformed.', '%d markup fragments sit outside any block — the serialized output is malformed.', $orphans, 'dx-ui' ),
					$orphans
				),
			);
		}

		return $findings;
	}

	/**
	 * @param array<string, string|null> $parts
	 * @param array<string, string>      $named Each part's slug => where the page names it ('page', 'header', 'footer').
	 * @return array<int, array<string, string>>
	 */
	private function check_parts( array $parts, array $named = array() ): array {
		$missing = array();
		$where   = array();
		foreach ( $parts as $slug => $content ) {
			if ( null === $content ) {
				$missing[] = $slug;
				$where[ (string) ( $named[ $slug ] ?? 'page' ) ] = true;
			}
		}
		if ( $missing === array() ) {
			return array();
		}

		return array(
			array(
				'check'  => 'template-parts',
				'detail' => sprintf(
					/* translators: %s: comma-separated template part slugs. */
					_n( 'The page references a template part that does not exist: %s.', 'The page references template parts that do not exist: %s.', count( $missing ), 'dx-ui' ),
					implode( ', ', $missing )
				),
				// The header or the footer when that is the only place the missing parts are named, else the page.
				'where'  => count( $where ) === 1 ? (string) array_key_first( $where ) : 'page',
			),
		);
	}

	/**
	 * @return array<int, array{check:string, detail:string}>
	 */
	private function check_images( string $markup ): array {
		if ( ! preg_match_all( '/<img\b[^>]*>/i', $markup, $matches ) ) {
			return array();
		}

		$empty = 0;
		$first = '';
		foreach ( $matches[0] as $tag ) {
			if ( ! preg_match( '/\bsrc\s*=\s*("|\')(.*?)\1/i', $tag, $src ) || trim( $src[2] ) === '' ) {
				++$empty;
				$first = '' === $first ? $tag : $first;
			}
		}
		if ( $empty === 0 ) {
			return array();
		}

		/*
		 * An asset import that failed to bind leaves `src={hero}` resolving to
		 * nothing. The element still occupies its CSS box in some layouts and
		 * collapses in others, so the page looks merely wrong rather than
		 * broken.
		 */
		return array(
			array(
				'check'  => 'image-sources',
				'detail' => sprintf(
					/* translators: %d: number of images. */
					_n( '%d image has no source — an asset import did not resolve.', '%d images have no source — an asset import did not resolve.', $empty, 'dx-ui' ),
					$empty
				),
				// The first of them as it is written, so it can be found: its alt text and classes say which one it is.
				'snippet' => mb_substr( (string) preg_replace( '/\s+/', ' ', $first ), 0, 200 ),
			),
		);
	}

	/**
	 * Pictures, videos and sounds the page still loads from another site: an import copies each to the media library, and one it
	 * did not — the other site did not answer, or the design names more than an import asks of other sites — was left where it
	 * was without a word. Only a file an import would copy (a link to one, a font and an address without a file type are not).
	 *
	 * @return array<int, array{check:string, detail:string, snippet:string}>
	 */
	private function check_remote_media( string $text ): array {
		$urls = array();
		if ( preg_match_all( '/\b(?:src|poster)\s*=\s*("|\')(.*?)\1/i', $text, $m ) ) {
			$urls = array_merge( $urls, $m[2] );
		}
		if ( preg_match_all( '/\bsrcset\s*=\s*("|\')(.*?)\1/i', $text, $m ) ) {
			foreach ( $m[2] as $set ) {
				foreach ( explode( ',', $set ) as $candidate ) {
					$urls[] = (string) preg_replace( '/\s+\S+$/', '', trim( $candidate ) );
				}
			}
		}
		if ( preg_match_all( '/url\(\s*(["\']?)([^"\')]+)\1\s*\)/i', $text, $m ) ) {
			$urls = array_merge( $urls, $m[2] );
		}
		$left = array();
		foreach ( $urls as $url ) {
			$url = html_entity_decode( trim( (string) $url ), ENT_QUOTES | ENT_HTML5 );
			if ( self::remote_media( $url ) ) {
				$left[ $url ] = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			}
		}
		if ( $left === array() ) {
			return array();
		}
		$hosts = array_values( array_unique( $left ) );

		return array(
			array(
				'check'   => 'remote-media',
				'detail'  => sprintf(
					/* translators: 1: number of files, 2: the sites they are on, e.g. "images.example.com, cdn.example.net". */
					_n(
						'%1$d picture, video or sound file is loaded from %2$s, not from this site: the import could not copy it to the media library.',
						'%1$d pictures, videos or sound files are loaded from %2$s, not from this site: the import could not copy them to the media library.',
						count( $left ),
						'dx-ui'
					),
					count( $left ),
					implode( ', ', array_slice( $hosts, 0, 3 ) ) . ( count( $hosts ) > 3 ? ' …' : '' )
				),
				// The first of them, so it can be found.
				'snippet' => mb_substr( (string) array_key_first( $left ), 0, 200 ),
			),
		);
	}

	/** Whether $url is a picture, a video or a sound on another site: not this site's, nor a file of its uploads under another address. */
	private static function remote_media( string $url ): bool {
		if ( ! preg_match( '#^https?://#i', $url ) || ! preg_match( '/\.(?:' . self::MEDIA . ')$/i', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
			return false;
		}
		$ours = array_filter(
			array_map(
				static fn( string $u ): string => strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ),
				array( home_url(), site_url(), (string) wp_upload_dir( null, false )['baseurl'] )
			)
		);
		if ( in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ), $ours, true ) ) {
			return false;
		}
		$local = \DX_UI\Support\Upload_Paths::path( $url );

		return $local === '' || ! is_file( $local );
	}

	/** The page's stylesheet (`_dx_ui_css_url`) as it is on disk; '' without one. */
	private function sheet_text( int $page_id ): string {
		$url  = (string) get_post_meta( $page_id, '_dx_ui_css_url', true );
		$path = $url === '' ? '' : \DX_UI\Support\Upload_Paths::path( $url );

		return $path !== '' && is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * @return array<int, array{check:string, detail:string}>
	 */
	private function check_leaked_source( string $markup ): array {
		// Only the text a visitor reads: a `dx-ui/html` island legitimately
		// contains markup, and block comments legitimately contain JSON.
		$text = wp_strip_all_tags( (string) preg_replace( '/<!--.*?-->/s', '', $markup ) );
		if ( ! preg_match( self::LEAKED_SOURCE, $text, $hit ) ) {
			return array();
		}

		return array(
			array(
				'check'  => 'no-leaked-source',
				'detail' => sprintf(
					/* translators: %s: the offending snippet. */
					__( 'Component source is being rendered as page copy, near: %s', 'dx-ui' ),
					trim( substr( $text, max( 0, (int) strpos( $text, $hit[0] ) - 20 ), 90 ) )
				),
			),
		);
	}

	/**
	 * @return array<int, array{check:string, detail:string}>
	 */
	private function check_stylesheet( int $page_id ): array {
		$url = (string) get_post_meta( $page_id, '_dx_ui_css_url', true );
		if ( $url === '' ) {
			return array(
				array(
					'check'  => 'stylesheet',
					'detail' => __( 'No stylesheet was written for this page.', 'dx-ui' ),
				),
			);
		}

		// Either stored form — see Upload_Paths. The old str_replace() left a
		// URL from the site's previous address untouched and reported a sheet
		// that was on disk all along as missing.
		$path = \DX_UI\Support\Upload_Paths::path( $url );
		if ( $path === '' || ! is_readable( $path ) ) {
			return array(
				array(
					'check'  => 'stylesheet',
					'detail' => sprintf(
						/* translators: %s: stylesheet URL. */
						__( 'The stylesheet is missing from disk: %s', 'dx-ui' ),
						$url
					),
				),
			);
		}

		$css      = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$findings = array();

		/*
		 * A browser ignores an at-rule it does not know, so `@utility` or a
		 * surviving `@layer` means a design's own component classes silently do
		 * nothing at all.
		 */
		foreach ( array( '@utility' => 'utility', '@layer' => 'layer' ) as $at => $label ) {
			if ( str_contains( $css, $at ) ) {
				$findings[] = array(
					'check'  => 'stylesheet-at-rules',
					'detail' => sprintf(
						/* translators: %s: the at-rule, e.g. @utility. */
						__( '%s survived into the page stylesheet; a browser ignores it, so those rules never apply.', 'dx-ui' ),
						$at
					),
				);
			}
		}

		return $findings;
	}

	/**
	 * @return array<int, array{check:string, detail:string}>
	 */
	private function check_fonts( int $page_id ): array {
		$urls = get_post_meta( $page_id, '_dx_ui_font_urls', true );
		if ( ! is_array( $urls ) ) {
			return array();
		}

		$seen = array();
		foreach ( $urls as $url ) {
			if ( ! preg_match_all( '/family=([^:&]+)/', (string) $url, $matches ) ) {
				continue;
			}
			foreach ( $matches[1] as $family ) {
				$key = strtolower( urldecode( str_replace( '+', ' ', $family ) ) );
				$seen[ $key ] = ( $seen[ $key ] ?? 0 ) + 1;
			}
		}

		$twice = array_keys( array_filter( $seen, static fn( int $n ): bool => $n > 1 ) );
		if ( $twice === array() ) {
			return array();
		}

		/*
		 * Two faces of one family let the browser synthesise a weight instead
		 * of using the variable face — about 7% wider glyphs, which moves every
		 * line break on the page.
		 */
		return array(
			array(
				'check'  => 'fonts-once',
				'detail' => sprintf(
					/* translators: %s: comma-separated font families. */
					__( 'Font famil(ies) requested more than once: %s. The browser may synthesise weights instead of using the real face.', 'dx-ui' ),
					implode( ', ', $twice )
				),
			),
		);
	}

	/**
	 * The template parts a page references, mapped to their content — or null
	 * where core draws nothing for the reference: no published post of the
	 * active theme and no file of it, or a reference to another theme
	 * (Page_Chrome::part_content()).
	 *
	 * @return array<string, string|null>
	 */
	private function template_parts( string $markup ): array {
		if ( ! preg_match_all( '/wp:template-part\s*(\{[^}]*"slug"\s*:\s*"[^"]+"[^}]*\})/', $markup, $matches ) ) {
			return array();
		}

		$out = array();
		foreach ( $matches[1] as $json ) {
			$attrs = json_decode( $json, true );
			$slug  = is_array( $attrs ) && is_string( $attrs['slug'] ?? null ) ? $attrs['slug'] : '';
			if ( $slug === '' || array_key_exists( $slug, $out ) ) {
				continue;
			}
			// The theme the reference names: a part of another theme is drawn as nothing.
			$out[ $slug ] = \DX_UI\Chrome\Page_Chrome::part_content( $slug, is_string( $attrs['theme'] ?? null ) ? $attrs['theme'] : '' );
		}

		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $blocks
	 * @return array<int, array<string, mixed>>
	 */
	private function flatten( array $blocks ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$out[] = $block;
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$out = array_merge( $out, $this->flatten( $block['innerBlocks'] ) );
			}
		}

		return $out;
	}
}
