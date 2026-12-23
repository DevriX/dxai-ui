<?php
/**
 * The words of a page, rewritten from the copy prompt.
 *
 * @package DX_UI\Pages
 */

declare(strict_types=1);

namespace DX_UI\Pages;

use DX_UI\Compiler\Json_Repair;
use DX_UI\Engines\LLM_Provider_Interface;
use DX_UI\Structures\Live_Page_Restyler;
use DX_UI\Theme\Capabilities;

/**
 * The team's prompt (Copy_Prompt) asks an AI to go through a page's visible text and give back new copy block by
 * block. A person can paste that prompt into any assistant. This does the same through the engine chosen in Settings,
 * and puts the answer back on the page:
 *
 *  - the page's words are listed as numbered blocks (a heading, a paragraph, a list item, a button, a label), each with
 *    the section it sits in — nothing else about the page is sent or changed;
 *  - the AI answers with the new words for each id and a list of what did not fit (a wrong city, a placeholder review);
 *  - nothing is saved until a person applies it, block by block if they want;
 *  - the page keeps its content from before, and reverting puts it back, unless the page was edited since.
 *
 * Only the words change: the blocks, their classes and their styles stay as they are. A section the site says the same
 * way on its other pages (the reviews, the form, the call to action — KEEP, set by Network\Page_Copies) is not listed.
 */
final class Copy_Writer {

	/** On a page: its content before the copy was applied. */
	public const BEFORE = '_dx_ui_before_copy';

	/** On a page: the hash of the content the copy wrote (a later edit is not undone). */
	public const HASH = '_dx_ui_copy_hash';

	/** On a page: the sections whose words stay as they are, by the hash of their words (section_hash()). */
	public const KEEP = '_dx_ui_copy_keep';

	/** @var array<string, bool> The KEEP of the page being walked. */
	private static array $keep = array();

	/**
	 * The size of a part, sent in a request of its own: about this many blocks, or this many characters of their words, so its
	 * answer comes back well within the minute a host gives a request. A part ends between two sections, or inside one twice
	 * that size.
	 */
	private const PER_CALL   = 40;
	private const PART_CHARS = 3000;

	/** Leaf blocks whose text is one element: name => kind. */
	private const LEAF = array(
		'core/heading'   => 'heading',
		'core/paragraph' => 'paragraph',
		'core/list-item' => 'list item',
		'dx-ui/text'   => 'text',
		'core/button'    => 'button',
		'dx-ui/link'   => 'link',
	);

	/**
	 * LEAF, with the theme's own label block (its Span) as a label.
	 *
	 * @return array<string, string>
	 */
	private static function leaves(): array {
		return self::LEAF + array_fill_keys( Capabilities::blocks( 'span' ), 'label' );
	}

	/**
	 * The words of a page, in reading order.
	 *
	 * @return array<int, array{id:string, section:string, kind:string, html:string, text:string}>
	 */
	public static function inventory( int $page_id ): array {
		$blocks = parse_blocks( (string) get_post_field( 'post_content', $page_id ) );
		$items  = array();
		$n      = 0;
		self::$keep = self::keep_of( $page_id );
		self::walk(
			$blocks,
			static function ( array &$b, string $section, ?\stdClass $lock = null ) use ( &$items, &$n ): void {
				$leaf = self::leaf( $b );
				if ( $leaf === null || self::locked( $leaf['kind'], $lock ) ) {
					return;
				}
				++$n;
				$items[] = array(
					'id'      => 't' . $n,
					'section' => $section,
					'kind'    => $leaf['kind'],
					'html'    => $leaf['inner'],
					'text'    => trim( html_entity_decode( wp_strip_all_tags( $leaf['inner'] ), ENT_QUOTES, 'UTF-8' ) ),
				);
			}
		);

		return $items;
	}

	/** A fingerprint of the words the page has now: a proposal made for other words is not applied. */
	public static function fingerprint( array $items ): string {
		return md5( (string) wp_json_encode( array_map( static fn( $i ) => array( $i['id'], $i['html'] ), $items ) ) );
	}

	/**
	 * The request for the AI: the team's prompt, then the page's words as numbered blocks and how to answer.
	 *
	 * @param array<int, array{id:string, section:string, kind:string, html:string, text:string}> $items
	 * @param array{topic?:string, reference?:string, notes?:string, reference_text?:string}|null      $override
	 * @return array{system:string, user:string}
	 */
	public static function request( int $page_id, array $items, ?array $override = null, bool $facts = false, int $part = 1, int $parts = 1 ): array {
		$rows = array_map(
			static fn( $i ) => array(
				'id'      => $i['id'],
				'section' => $i['section'],
				'kind'    => $i['kind'],
				'text'    => $i['html'],
			),
			$items
		);
		// What the caller knows besides the prompt: how the team's sites write a page of this kind (Network\Page_Copies), and
		// the words of the production page, which an AI answering here cannot open by itself.
		$notes = trim( (string) ( $override['notes'] ?? '' ) );
		$words = trim( (string) ( $override['reference_text'] ?? '' ) );
		$user  = Copy_Prompt::prompt( $page_id, $override, $facts )
			. ( $notes !== '' ? "\n\n" . $notes : '' )
			. ( $words !== '' ? "\n\nThe production page's visible text, as read from it (take its facts and its content from here):\n" . $words : '' )
			. "\n\n---\n"
			. "You cannot open the page from here, so its visible text is listed below as numbered blocks: an id, the section it sits in, what kind of block it is, and its current text (the inline tags <strong>, <em> and <br> may appear in it).\n"
			. "The cards that list this site's other pages, and the ways to reach the company, are facts of the site and are not listed here.\n"
			. "Rewrite every block that does not fit the topic; return it unchanged when it already fits. Keep headings, labels and buttons about as long as they are. Do not add, remove or reorder blocks, and do not change the ids.\n"
			. "Answer with one JSON object and nothing else: {\"blocks\":[{\"id\":\"t1\",\"text\":\"...\"}],\"flags\":[\"one short note for each mismatch you noticed\"]}\n"
			. ( $parts > 1 ? sprintf( "This is part %d of %d of the page; the other parts are sent separately.\n", $part, $parts ) : '' )
			. "\nBLOCKS:\n" . wp_json_encode( $rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		return array(
			'system' => 'You are a careful website copywriter for local service companies. You follow the brief exactly and answer with valid JSON only.',
			'user'   => $user,
		);
	}

	/**
	 * Ask the engine and return what it proposes, without saving anything.
	 *
	 * The page's words are asked for in parts (chunks()). Without $part every part is asked for here, one after the other; with
	 * it only that part (from 0), and the answer has that part's blocks: the screen asks for the parts one request at a time, so
	 * no request waits for more than one answer. The fingerprint is the whole page's either way.
	 *
	 * @param array{topic?:string, reference?:string, notes?:string, reference_text?:string}|null $override
	 * @return array{engine:string, fingerprint:string, blocks:array<int, array<string, mixed>>, flags:array<int, string>, changed:int, part:int|null, parts:int}|\WP_Error
	 */
	public static function propose( int $page_id, ?array $override = null, bool $facts = false, ?int $part = null ): array|\WP_Error {
		$items = self::inventory( $page_id );
		if ( $items === array() ) {
			return new \WP_Error( 'dx_ui_copy_empty', __( 'This page has no text blocks to rewrite.', 'dx-ui' ), array( 'status' => 400 ) );
		}
		$chunks = self::chunks( $items );
		if ( $part !== null && ! isset( $chunks[ $part ] ) ) {
			return new \WP_Error( 'dx_ui_copy_part', __( 'The page has no such part any more. Write its words again.', 'dx-ui' ), array( 'status' => 409 ) );
		}
		$engine = self::engine();
		if ( is_wp_error( $engine ) ) {
			return $engine;
		}
		$got   = array();
		$flags = array();
		foreach ( $part === null ? $chunks : array( $part => $chunks[ $part ] ) as $i => $chunk ) {
			$req  = self::request( $page_id, $chunk, $override, $facts, $i + 1, count( $chunks ) );
			$text = $engine->complete( $req['system'], $req['user'], array( 'max_tokens' => 16000 ) );
			if ( is_wp_error( $text ) ) {
				return $text;
			}
			$parsed = self::parse( (string) $text );
			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}
			$got   += $parsed['blocks'];
			$flags  = array_merge( $flags, $parsed['flags'] );
		}
		$out     = array();
		$changed = 0;
		foreach ( $part === null ? $items : $chunks[ $part ] as $item ) {
			$after = isset( $got[ $item['id'] ] ) ? self::clean( $got[ $item['id'] ] ) : $item['html'];
			$diff  = $after !== $item['html'] && trim( wp_strip_all_tags( $after ) ) !== '';
			$changed += $diff ? 1 : 0;
			$out[]   = array(
				'id'      => $item['id'],
				'section' => $item['section'],
				'kind'    => $item['kind'],
				'before'  => $item['html'],
				'after'   => $diff ? $after : $item['html'],
				'changed' => $diff,
			);
		}

		return array(
			'engine'      => $engine->get_id(),
			'fingerprint' => self::fingerprint( $items ),
			'blocks'      => $out,
			'flags'       => array_values( array_unique( array_map( 'sanitize_text_field', $flags ) ) ),
			'changed'     => $changed,
			'part'        => $part,
			'parts'       => count( $chunks ),
		);
	}

	/**
	 * Put new words on the page.
	 *
	 * @param array<string, string> $changes     id => the new words.
	 * @param string                $fingerprint What self::fingerprint() said when the proposal was made.
	 * @return array{applied:int}|\WP_Error
	 */
	public static function apply( int $page_id, array $changes, string $fingerprint ): array|\WP_Error {
		$content = (string) get_post_field( 'post_content', $page_id );
		$items   = self::inventory( $page_id );
		if ( $fingerprint === '' || self::fingerprint( $items ) !== $fingerprint ) {
			return new \WP_Error( 'dx_ui_copy_stale', __( 'The page changed since these words were written. Generate them again.', 'dx-ui' ), array( 'status' => 409 ) );
		}
		$blocks  = parse_blocks( $content );
		$n       = 0;
		$applied = 0;
		self::$keep = self::keep_of( $page_id );
		self::walk(
			$blocks,
			static function ( array &$b, string $section, ?\stdClass $lock = null ) use ( &$n, &$applied, $changes ): void {
				$leaf = self::leaf( $b );
				if ( $leaf === null || self::locked( $leaf['kind'], $lock ) ) {
					return;
				}
				++$n;
				$id = 't' . $n;
				if ( ! isset( $changes[ $id ] ) ) {
					return;
				}
				$new = self::clean( (string) $changes[ $id ] );
				if ( trim( wp_strip_all_tags( $new ) ) === '' ) {
					return;
				}
				if ( self::replace( $b, $new ) ) {
					++$applied;
				}
			}
		);
		if ( $applied === 0 ) {
			return array( 'applied' => 0 );
		}
		$new_content = serialize_blocks( $blocks );
		if ( get_post_meta( $page_id, self::BEFORE, true ) === '' ) {
			update_post_meta( $page_id, self::BEFORE, wp_slash( $content ) );
		}
		// The design's own content is written as it is: wp_update_post() would run KSES for someone without unfiltered HTML.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => $new_content ), array( 'ID' => $page_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		clean_post_cache( $page_id );
		// Written straight to the row: the rules cached for the page are for the content it had.
		\DX_UI\Blocks\Style_Rules::forget( $page_id );
		update_post_meta( $page_id, self::HASH, md5( $new_content ) );

		return array( 'applied' => $applied );
	}

	/** Whether the page has copy applied that can be put back. */
	public static function can_revert( int $page_id ): bool {
		$before = get_post_meta( $page_id, self::BEFORE, true );

		return is_string( $before ) && $before !== '';
	}

	/** Put the page's words back. False when there is nothing to put back, or the page was edited since. */
	public static function revert( int $page_id ): bool {
		$before = get_post_meta( $page_id, self::BEFORE, true );
		if ( ! is_string( $before ) || $before === '' ) {
			return false;
		}
		$now = (string) get_post_field( 'post_content', $page_id );
		if ( md5( $now ) !== (string) get_post_meta( $page_id, self::HASH, true ) ) {
			return false;
		}
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => $before ), array( 'ID' => $page_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		clean_post_cache( $page_id );
		// Written straight to the row: the rules cached for the page are for the content it had.
		\DX_UI\Blocks\Style_Rules::forget( $page_id );
		delete_post_meta( $page_id, self::BEFORE );
		delete_post_meta( $page_id, self::HASH );

		return true;
	}

	/**
	 * The engine that answers: the one chosen in Settings (or the fallback the page restyler uses). A filter can give
	 * another, which is how this is tested without asking a provider.
	 */
	public static function engine(): LLM_Provider_Interface|\WP_Error {
		$given = apply_filters( 'dx_ui_copy_engine', null );
		if ( $given instanceof LLM_Provider_Interface ) {
			return $given;
		}
		$engine = ( new Live_Page_Restyler() )->engine();
		if ( is_wp_error( $engine ) ) {
			return $engine;
		}
		if ( ! method_exists( $engine, 'complete' ) ) {
			return new \WP_Error( 'dx_ui_copy_engine', __( 'The AI engine chosen in Settings cannot answer in plain text.', 'dx-ui' ), array( 'status' => 501 ) );
		}

		return $engine;
	}

	/**
	 * The AI's answer as id => words and the notes.
	 *
	 * @return array{blocks:array<string, string>, flags:array<int, string>}|\WP_Error
	 */
	public static function parse( string $text ): array|\WP_Error {
		$data = Json_Repair::decode( $text );
		if ( ! is_array( $data ) || ! isset( $data['blocks'] ) || ! is_array( $data['blocks'] ) ) {
			return new \WP_Error( 'dx_ui_copy_parse', __( 'The AI did not answer in the shape that was asked for, so nothing was changed.', 'dx-ui' ), array( 'status' => 502 ) );
		}
		$blocks = array();
		foreach ( $data['blocks'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'], $row['text'] ) && is_string( $row['id'] ) && is_string( $row['text'] ) && preg_match( '/^t\d+$/', $row['id'] ) === 1 ) {
				$blocks[ $row['id'] ] = $row['text'];
			}
		}
		$flags = array();
		foreach ( is_array( $data['flags'] ?? null ) ? $data['flags'] : array() as $flag ) {
			if ( is_string( $flag ) && trim( $flag ) !== '' ) {
				$flags[] = trim( $flag );
			}
		}

		return array(
			'blocks' => $blocks,
			'flags'  => $flags,
		);
	}

	/**
	 * Only the tags a line of copy has: emphasis, a break, a link, a span (a mark in front of a line, hidden from readers
	 * of the page), and the paragraph and heading a list item can be made of (a step: its number, its title, its line).
	 */
	public static function clean( string $html ): string {
		$html = trim( $html );
		$html = wp_kses(
			$html,
			array(
				'strong' => array(),
				'b'      => array(),
				'em'     => array(),
				'i'      => array(),
				'u'      => array(),
				'br'     => array(),
				'span'   => array(
					'class'       => true,
					'aria-hidden' => true,
				),
				'p'      => array( 'class' => true ),
				'h1'     => array( 'class' => true ),
				'h2'     => array( 'class' => true ),
				'h3'     => array( 'class' => true ),
				'h4'     => array( 'class' => true ),
				'a'      => array(
					'href'   => true,
					'target' => true,
					'rel'    => true,
					'class'  => true,
				),
			)
		);

		return trim( $html );
	}

	/**
	 * The items in parts of about PER_CALL blocks or PART_CHARS characters, cut between sections; a section twice that size is
	 * cut where it reaches it.
	 *
	 * @param array<int, array{id:string, section:string, kind:string, html:string, text:string}> $items
	 * @return array<int, array<int, array{id:string, section:string, kind:string, html:string, text:string}>>
	 */
	public static function chunks( array $items ): array {
		$out   = array();
		$cur   = array();
		$chars = 0;
		$last  = null;
		foreach ( $items as $item ) {
			$len  = strlen( $item['html'] );
			$full = count( $cur ) >= self::PER_CALL || $chars + $len > self::PART_CHARS;
			$over = count( $cur ) >= 2 * self::PER_CALL || $chars + $len > 2 * self::PART_CHARS;
			if ( $cur !== array() && ( ( $full && $item['section'] !== $last ) || $over ) ) {
				$out[] = $cur;
				$cur   = array();
				$chars = 0;
			}
			$cur[]  = $item;
			$chars += $len;
			$last   = $item['section'];
		}
		if ( $cur !== array() ) {
			$out[] = $cur;
		}

		return $out;
	}

	/**
	 * Every block in reading order, with the name of the section it is in. A page written as one group around its
	 * sections (a Claude Design export) has them one level down; the name is then the inner group's.
	 *
	 * @param array<int, array<string, mixed>> $blocks
	 */
	private static function walk( array &$blocks, callable $fn, int $depth = 0, string $section = '', int $at = -1, ?bool $wrapped = null, ?\stdClass $lock = null ): void {
		if ( $wrapped === null ) {
			$real    = array_values( array_filter( $blocks, static fn( $b ) => ! empty( $b['blockName'] ) ) );
			$wrapped = count( $real ) === 1 && count( array_filter( (array) ( $real[0]['innerBlocks'] ?? array() ), static fn( $c ) => ! empty( $c['blockName'] ) ) ) >= 3 && empty( $real[0]['attrs']['metadata']['name'] );
			$at      = $wrapped ? 1 : 0;
		}
		$first = true;
		// The page's header and footer are the site's; their words are not the page's copy.
		$chrome = $depth === 0 ? array_merge( ...array_values( Section_Library::chrome_blocks( $blocks ) ) ) : array();
		foreach ( $blocks as $idx => &$b ) {
			if ( empty( $b['blockName'] ) || ( $depth === 0 && in_array( $idx, $chrome, true ) ) ) {
				continue;
			}
			$sec = $section;
			if ( $depth === $at && self::$keep !== array() && isset( self::$keep[ self::section_hash( $b ) ] ) ) {
				// A section the site keeps word for word on its other pages.
				$first = false;
				continue;
			}
			if ( $depth === $at ) {
				$name  = (string) ( $b['attrs']['metadata']['name'] ?? '' );
				$sec   = $name !== '' ? $name : ucfirst( Section_Roles::of( $b, $first ) );
				$first = false;
			}
			// What a section the site made from its own facts (the pages it links, the ways to reach it) says is not for the copy to
			// change but its title: a card's title is the page it links to, and a phone number is the company's.
			$in = $lock;
			if ( $in === null && self::lock_name( $b ) ) {
				$in         = new \stdClass();
				$in->titled = false;
			}
			$fn( $b, $sec, $in );
			if ( ! empty( $b['innerBlocks'] ) ) {
				self::walk( $b['innerBlocks'], $fn, $depth + 1, $sec, $at, $wrapped, $in );
			}
		}
		unset( $b );
	}

	/**
	 * A section's words as one hash: its markup without tags and block comments, the spaces made one, lowered.
	 *
	 * @param array<string, mixed> $b
	 */
	public static function section_hash( array $b ): string {
		$text = html_entity_decode( wp_strip_all_tags( serialize_block( $b ) ), ENT_QUOTES, 'UTF-8' );

		return md5( mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $text ) ) ) );
	}

	/**
	 * The sections of a page whose words stay as they are.
	 *
	 * @return array<string, bool>
	 */
	private static function keep_of( int $page_id ): array {
		$keep = get_post_meta( $page_id, self::KEEP, true );

		return is_array( $keep ) ? array_fill_keys( array_map( 'strval', $keep ), true ) : array();
	}

	/**
	 * Whether a block is the section a blueprint made from the site's own facts (Section_Blueprints): its name says so.
	 *
	 * @param array<string, mixed> $b
	 */
	private static function lock_name( array $b ): bool {
		$name = (string) ( $b['attrs']['metadata']['name'] ?? '' );

		return $name !== '' && in_array( $name, self::locked_names(), true );
	}

	/**
	 * The names the made sections carry in the editor (in the language of the site and in English).
	 *
	 * @return array<int, string>
	 */
	public static function locked_names(): array {
		return array_values( array_unique( array( __( 'Related pages', 'dx-ui' ), __( 'List of pages', 'dx-ui' ), __( 'Contact details', 'dx-ui' ), 'Related pages', 'List of pages', 'Contact details' ) ) );
	}

	/**
	 * Whether a block's words are left alone: in a made section only its first heading (the title of the section) is for the copy.
	 */
	private static function locked( string $kind, ?\stdClass $lock ): bool {
		if ( $lock === null ) {
			return false;
		}
		if ( $kind === 'heading' && ! $lock->titled ) {
			$lock->titled = true;

			return false;
		}

		return true;
	}

	/**
	 * The words of a block, when it is one the copy can be written into.
	 *
	 * @param array<string, mixed> $b
	 * @return array{kind:string, open:string, inner:string, close:string}|null
	 */
	private static function leaf( array $b ): ?array {
		$name = (string) ( $b['blockName'] ?? '' );
		// A question of a FAQ: the details' summary (its answer is the blocks inside it).
		if ( $name === 'core/details' && is_string( $b['innerContent'][0] ?? null ) && preg_match( '/^(.*?<summary\b[^>]*>)(.*?)(<\/summary>.*)$/s', (string) $b['innerContent'][0], $m ) === 1 ) {
			return preg_match( '/\p{L}{2}/u', wp_strip_all_tags( $m[2] ) ) === 1 && preg_match( '/<(?:svg|img|script|style|iframe)\b/i', $m[2] ) !== 1
				? array(
					'kind'  => 'question',
					'open'  => $m[1],
					'inner' => $m[2],
					'close' => $m[3],
				)
				: null;
		}
		if ( ! isset( self::leaves()[ $name ] ) || ! empty( $b['innerBlocks'] ) ) {
			return null;
		}
		$content = is_array( $b['innerContent'] ?? null ) ? $b['innerContent'] : array();
		if ( count( $content ) !== 1 || ! is_string( $content[0] ) ) {
			return null;
		}
		$html = $content[0];
		if ( $name === 'core/button' || $name === 'dx-ui/link' ) {
			if ( preg_match( '/^(.*?<a\b[^>]*>)(.*?)(<\/a>.*)$/s', $html, $m ) !== 1 ) {
				return null;
			}
		} elseif ( preg_match( '/^(\s*<(p|h[1-6]|li|span)\b[^>]*>)(.*)(<\/\2>\s*)$/s', $html, $m ) === 1 ) {
			$m = array( $m[0], $m[1], $m[3], $m[4] );
		} else {
			return null;
		}
		$inner = $m[2];
		// Icons and pictures are not words.
		if ( preg_match( '/<(?:svg|img|script|style|iframe)\b|data-lucide/i', $inner ) === 1 ) {
			return null;
		}
		if ( preg_match( '/\p{L}{2}/u', wp_strip_all_tags( $inner ) ) !== 1 ) {
			return null;
		}

		return array(
			'kind'  => self::leaves()[ $name ],
			'open'  => $m[1],
			'inner' => $inner,
			'close' => $m[3],
		);
	}

	/**
	 * Write new words into a leaf block: its markup and, for a link, the text attribute that repeats them.
	 *
	 * @param array<string, mixed> $b
	 */
	private static function replace( array &$b, string $new ): bool {
		$leaf = self::leaf( $b );
		if ( $leaf === null ) {
			return false;
		}
		$html                  = $leaf['open'] . $new . $leaf['close'];
		if ( ( $b['blockName'] ?? '' ) === 'core/details' ) {
			// Its summary is in the opening part of its markup; the rest is its answer's blocks.
			$was                  = (string) $b['innerContent'][0];
			$b['innerContent'][0] = $html;
			$b['innerHTML']       = str_replace( $was, $html, (string) ( $b['innerHTML'] ?? '' ) );
			if ( isset( $b['attrs']['summary'] ) ) {
				$b['attrs']['summary'] = $new;
			}

			return true;
		}
		$b['innerContent'][0]  = $html;
		$b['innerHTML']        = $html;
		if ( ( $b['blockName'] ?? '' ) === 'dx-ui/link' && isset( $b['attrs']['text'] ) ) {
			$b['attrs']['text'] = trim( html_entity_decode( wp_strip_all_tags( $new ), ENT_QUOTES, 'UTF-8' ) );
		}

		return true;
	}
}
