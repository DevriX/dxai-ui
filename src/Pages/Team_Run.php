<?php
/**
 * What a run of Team_Pages changed, kept so that it can be given back.
 *
 * @package DX_UI\Pages
 */

declare(strict_types=1);

namespace DX_UI\Pages;

/**
 * Making the pages of a design writes more than the pages: it points the Home's menu at them and gives every page the Home's header
 * and footer as they are. Before a run starts, the content (and the records that tell a person's edit from the plugin's) of the posts it may
 * write is read; when it ends, the posts that did change are kept — the content as it was, compressed, with a hash of the content the run left —
 * on the Home (one run: the last).
 *
 * Giving the run back puts every post that is as the run left it back as it was; a page the run made is moved to the trash (never
 * deleted: where the trash is switched off it is only unpublished). A post that was changed since — a person edited the page, its words were
 * written — is left as it is and named: what was done after the run is not undone with it. A page that was there before can be given back by
 * itself; a page the run made cannot, because the Home's menu now opens it: it goes with the run.
 */
final class Team_Run {

	/** On the Home: {at, posts: {id: {created, after, content, meta}}}. */
	public const META = '_dx_ui_team_run';

	/** The records of a team page that a run writes, besides its content. */
	private const KEYS = array( Team_Pages::HASH, Copy_Writer::HASH, Team_Pages::OPS_META, Team_Pages::AI_META, Team_Pages::ARR_META, Team_Chrome::HASH );

	/** An option per design while one request makes its pages or gives them back: "<time>|<the request's token>", the time renewed as the run goes (beat()). */
	public const LOCK = 'dx_ui_team_lock_';

	/**
	 * A lock not renewed for this long is taken over: the request that held it died without letting it go. A run renews it between
	 * its steps (beat()); the longest step is one AI request, asked again twice (Claude_Engine: three of Remote_Client's 120 seconds,
	 * and the waits between them), well within this.
	 */
	public const LOCK_TTL = 15 * MINUTE_IN_SECONDS;

	/** @var array<int, string> The locks this request holds, by design: the value it wrote last. */
	private static array $held = array();

	/** @var array<int, true> The designs whose lock this request lets go of when it ends, however it ends. */
	private static array $watched = array();

	/** @var array<int, string> By design, the record of the run before this one (begin()): put back if this one ends having changed nothing. */
	private static array $last = array();

	/**
	 * Hold the design's pages for this request: false while another request makes them or gives them back. Two requests at once
	 * each made the pages (a second at the same addresses, -2), and the second's run replaced the first's, which could not be given
	 * back then.
	 */
	public static function hold( int $home ): bool {
		global $wpdb;
		$key  = self::LOCK . $home;
		$mine = time() . '|' . wp_generate_uuid4();
		// One insert decides between two requests at once: add_option() reads first and then writes over a row it did not see.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an atomic insert no API offers.
		$took = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $key, $mine ) );
		if ( $took !== 1 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read past the cache: another request wrote it.
			$was = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
			if ( (int) $was > time() - self::LOCK_TTL ) {
				return false;
			}
			// One request takes an old lock over: the one whose write still finds the value it read.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a compare-and-set no API offers.
			$took = (int) $wpdb->update( $wpdb->options, array( 'option_value' => $mine ), array( 'option_name' => $key, 'option_value' => $was ) );
		}
		self::forget( $key );
		if ( $took !== 1 ) {
			return false;
		}
		self::$held[ $home ] = $mine;
		if ( ! isset( self::$watched[ $home ] ) ) {
			// A request that dies of an error or of its time limit runs no `finally`, but it runs this.
			self::$watched[ $home ] = true;
			register_shutdown_function( array( self::class, 'release' ), $home );
		}

		return true;
	}

	/**
	 * The run that holds the design is alive: its lock is renewed, so no other request takes it over while this one waits on an AI.
	 * A run that was taken over (it went quiet for LOCK_TTL) holds nothing any more, and lets nothing go.
	 */
	public static function beat( int $home ): void {
		$mine = self::$held[ $home ] ?? null;
		if ( $mine === null ) {
			return;
		}
		$now = time() . substr( $mine, (int) strpos( $mine, '|' ) );
		if ( $now === $mine ) {
			return;
		}
		global $wpdb;
		$key = self::LOCK . $home;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a compare-and-set no API offers.
		if ( 1 === (int) $wpdb->update( $wpdb->options, array( 'option_value' => $now ), array( 'option_name' => $key, 'option_value' => $mine ) ) ) {
			self::$held[ $home ] = $now;
		} else {
			unset( self::$held[ $home ] );
		}
		self::forget( $key );
	}

	/** Let the design's pages go (hold()): only the lock this request holds, never one another request took over since. */
	public static function release( int $home ): void {
		$mine = self::$held[ $home ] ?? null;
		if ( $mine === null ) {
			return;
		}
		unset( self::$held[ $home ] );
		global $wpdb;
		$key = self::LOCK . $home;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a compare-and-delete no API offers.
		$wpdb->delete( $wpdb->options, array( 'option_name' => $key, 'option_value' => $mine ) );
		self::forget( $key );
	}

	/** The option was written past the options API: what this request cached of it goes. */
	private static function forget( string $key ): void {
		wp_cache_delete( $key, 'options' );
		$none = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $none ) && isset( $none[ $key ] ) ) {
			unset( $none[ $key ] );
			wp_cache_set( 'notoptions', $none, 'options' );
		}
	}

	/**
	 * The posts a run may write, as they are before it: the Home and the pages already made for it.
	 *
	 * @return array<int, array{content:string, meta:array<string, string|null>}>
	 */
	public static function begin( int $home ): array {
		self::$last[ $home ] = (string) get_post_meta( $home, self::META, true );
		$out = array();
		foreach ( array_merge( array( $home ), Team_Quality::page_ids( $home ) ) as $id ) {
			$id = (int) $id;
			$meta = array();
			foreach ( self::KEYS as $key ) {
				$meta[ $key ] = metadata_exists( 'post', $id, $key ) ? (string) get_post_meta( $id, $key, true ) : null;
			}
			$out[ $id ] = array(
				'content' => (string) get_post_field( 'post_content', $id ),
				'meta'    => $meta,
			);
		}

		return $out;
	}

	/**
	 * Keep what the run changed. A run keeps it on its way too (Team_Pages::build()): the pages it made, before they are written; the
	 * pages written; each page's words: a run that is stopped can be given back as far as it went.
	 *
	 * @param array<int, array{content:string, meta:array<string, string|null>}> $before begin().
	 * @param array<int, int>                                                    $made   The pages the run made.
	 * @param array<int, string>                                                 $menus  The menu items' addresses before the run (Team_Menu::menu_urls()): the ones it pointed at a page are kept too.
	 * @return array{at:int, posts:array<int, array<string, mixed>>}
	 */
	public static function finish( int $home, array $before, array $made, array $menus = array() ): array {
		$posts = array();
		foreach ( $before as $id => $was ) {
			$now = (string) get_post_field( 'post_content', (int) $id );
			if ( $now === $was['content'] ) {
				continue;
			}
			$posts[ (int) $id ] = array(
				'created' => false,
				'after'   => md5( $now ),
				'content' => self::pack( $was['content'] ),
				'meta'    => $was['meta'],
			);
		}
		foreach ( $made as $id ) {
			$posts[ (int) $id ] = array(
				'created' => true,
				'after'   => md5( (string) get_post_field( 'post_content', (int) $id ) ),
			);
		}
		// The items of the header's menus the run pointed at a page: the address they had, and the one the run left.
		$items = array();
		foreach ( $menus as $id => $url ) {
			$now = (string) get_post_meta( (int) $id, '_menu_item_url', true );
			if ( $now !== $url ) {
				$items[ (int) $id ] = array(
					'was'   => $url,
					'after' => $now,
				);
			}
		}
		if ( $posts === array() && $items === array() ) {
			// The run changed nothing: what the last one did is still the last thing that was done — a record this run kept on its
			// way (the pages it made, before it wrote them) goes, and the last run's is there again.
			$last = self::$last[ $home ] ?? null;
			if ( $last !== null && (string) get_post_meta( $home, self::META, true ) !== $last ) {
				if ( $last === '' ) {
					delete_post_meta( $home, self::META );
				} else {
					update_post_meta( $home, self::META, wp_slash( $last ) );
				}
			}

			return self::summary( $home );
		}
		update_post_meta( $home, self::META, wp_slash( (string) wp_json_encode( array( 'at' => time(), 'posts' => $posts, 'items' => $items ), JSON_UNESCAPED_SLASHES ) ) );

		return self::summary( $home );
	}

	/**
	 * The last run, for a person to see: when, the pages it made and changed, and which of them can still be given back.
	 *
	 * @return array{at:int, pages:array<int, array<string, mixed>>, menu:bool}
	 */
	public static function summary( int $home ): array {
		$run = self::load( $home );
		if ( $run === null ) {
			return array( 'at' => 0, 'pages' => array(), 'menu' => false );
		}
		$pages = array();
		foreach ( $run['posts'] as $id => $p ) {
			if ( (int) $id === $home ) {
				continue;
			}
			$pages[] = array(
				'id'      => (int) $id,
				'title'   => trim( html_entity_decode( wp_strip_all_tags( get_the_title( (int) $id ) ), ENT_QUOTES, 'UTF-8' ) ),
				'created' => ! empty( $p['created'] ),
				'changed' => self::changed( (int) $id, $p ),
			);
		}

		return array(
			'at'    => (int) $run['at'],
			'pages' => $pages,
			'menu'  => isset( $run['posts'][ $home ] ) || $run['items'] !== array(),
		);
	}

	/**
	 * Give the last run back: every post that is as the run left it is put back as it was; the pages it made are moved to the trash.
	 *
	 * @return array{restored:array<int, int>, removed:array<int, int>, skipped:array<int, array{id:int, title:string}>}|\WP_Error
	 */
	public static function undo( int $home ) {
		$run = self::load( $home );
		if ( $run === null ) {
			return new \WP_Error( 'dx_ui_team_run', __( 'There is nothing to give back: no pages were made here, or they were given back already.', 'dx-ui' ), array( 'status' => 404 ) );
		}
		$out = array(
			'restored' => array(),
			'removed'  => array(),
			'skipped'  => array(),
		);
		// What was there is put back first, then what the run made goes: a page that is gone takes nothing with it.
		uasort( $run['posts'], static fn( $a, $b ) => (int) ! empty( $a['created'] ) <=> (int) ! empty( $b['created'] ) );
		foreach ( $run['posts'] as $id => $p ) {
			$id = (int) $id;
			if ( ! self::give_back( $home, $id, $p, $out ) ) {
				$out['skipped'][] = array(
					'id'    => $id,
					'title' => trim( html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES, 'UTF-8' ) ),
				);
			}
		}
		// The menu items the run pointed at a page get their address back — unless somebody changed one since.
		foreach ( $run['items'] as $id => $p ) {
			if ( (string) get_post_meta( (int) $id, '_menu_item_url', true ) === (string) ( $p['after'] ?? '' ) ) {
				update_post_meta( (int) $id, '_menu_item_url', (string) ( $p['was'] ?? '' ) );
			}
		}
		delete_post_meta( $home, self::META );

		return $out;
	}

	/**
	 * Give one page back: a page that was there before the run is put back as it was.
	 *
	 * @return array{restored:array<int, int>, removed:array<int, int>, skipped:array<int, array{id:int, title:string}>}|\WP_Error
	 */
	public static function put_back( int $home, int $id ) {
		$run = self::load( $home );
		$p   = $run['posts'][ $id ] ?? null;
		if ( $run === null || $p === null || $id === $home ) {
			return new \WP_Error( 'dx_ui_team_run', __( 'That page was not changed by the last run, so there is nothing to put back.', 'dx-ui' ), array( 'status' => 404 ) );
		}
		if ( ! empty( $p['created'] ) ) {
			return new \WP_Error( 'dx_ui_team_run_new', __( 'The run made this page, and the Home\'s menu opens it: give the whole run back to take it away.', 'dx-ui' ), array( 'status' => 409 ) );
		}
		$out = array(
			'restored' => array(),
			'removed'  => array(),
			'skipped'  => array(),
		);
		if ( ! self::give_back( $home, $id, $p, $out ) ) {
			return new \WP_Error( 'dx_ui_team_run_changed', __( 'The page was changed after it was made (its words were written, or someone edited it), so it is left as it is.', 'dx-ui' ), array( 'status' => 409 ) );
		}
		unset( $run['posts'][ $id ] );
		if ( $run['posts'] === array() && $run['items'] === array() ) {
			delete_post_meta( $home, self::META );
		} else {
			update_post_meta( $home, self::META, wp_slash( (string) wp_json_encode( $run, JSON_UNESCAPED_SLASHES ) ) );
		}

		return $out;
	}

	/**
	 * @param array<string, mixed>                                                                                $p
	 * @param array{restored:array<int, int>, removed:array<int, int>, skipped:array<int, array<string, mixed>>} $out
	 */
	private static function give_back( int $home, int $id, array $p, array &$out ): bool {
		if ( get_post( $id ) === null || get_post_status( $id ) === 'trash' || self::changed( $id, $p ) ) {
			return false;
		}
		if ( ! empty( $p['created'] ) ) {
			// Never deleted: where the trash is off, the page is only unpublished. The page's content is the design's own markup:
			// it is not run through KSES on the way (wp_update_post does that for someone without unfiltered HTML).
			kses_remove_filters();
			if ( EMPTY_TRASH_DAYS > 0 ) {
				wp_trash_post( $id );
			} else {
				wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
			}
			kses_init();
			$out['removed'][] = $id;

			return true;
		}
		$was = self::unpack( (string) ( $p['content'] ?? '' ) );
		if ( $was === null ) {
			// What was kept cannot be read: the page is not written over with nothing.
			return false;
		}
		$now = (string) get_post_field( 'post_content', $id );
		Team_Menu::save( $id, $home, $now, $was );
		foreach ( (array) ( $p['meta'] ?? array() ) as $key => $value ) {
			if ( $value === null ) {
				delete_post_meta( $id, (string) $key );
			} else {
				update_post_meta( $id, (string) $key, wp_slash( (string) $value ) );
			}
		}
		$out['restored'][] = $id;

		return true;
	}

	/**
	 * Whether a post is no longer as the run left it. A page the run made and did not finish — it was stopped, and the page is a
	 * draft still waiting for it (Team_Pages::PENDING), shown to no one — is as the run left it, whatever the run had written in it.
	 */
	private static function changed( int $id, array $p ): bool {
		if ( get_post( $id ) === null ) {
			return true;
		}
		if ( ! empty( $p['created'] ) && get_post_status( $id ) === 'draft' && (string) get_post_meta( $id, Team_Pages::PENDING, true ) !== '' ) {
			return false;
		}

		return md5( (string) get_post_field( 'post_content', $id ) ) !== (string) $p['after'];
	}

	/** @return array{at:int, posts:array<int, array<string, mixed>>, items:array<int, array<string, mixed>>}|null */
	private static function load( int $home ): ?array {
		$raw = json_decode( (string) get_post_meta( $home, self::META, true ), true );
		if ( ! is_array( $raw ) || ! is_array( $raw['posts'] ?? null ) || ( $raw['posts'] === array() && empty( $raw['items'] ) ) ) {
			return null;
		}
		$posts = array();
		foreach ( $raw['posts'] as $id => $p ) {
			if ( is_array( $p ) ) {
				$posts[ (int) $id ] = $p;
			}
		}
		$items = array();
		foreach ( (array) ( $raw['items'] ?? array() ) as $id => $p ) {
			if ( is_array( $p ) ) {
				$items[ (int) $id ] = $p;
			}
		}

		return array(
			'at'    => (int) ( $raw['at'] ?? 0 ),
			'posts' => $posts,
			'items' => $items,
		);
	}

	private static function pack( string $text ): string {
		if ( function_exists( 'gzcompress' ) ) {
			$z = gzcompress( $text, 6 );
			if ( $z !== false ) {
				return 'z:' . base64_encode( $z ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			}
		}

		return 'r:' . base64_encode( $text ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/** What was kept, or null when it cannot be read. */
	private static function unpack( string $text ): ?string {
		$raw = base64_decode( substr( $text, 2 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( $raw === false || ! in_array( substr( $text, 0, 2 ), array( 'z:', 'r:' ), true ) ) {
			return null;
		}
		if ( str_starts_with( $text, 'z:' ) ) {
			$plain = function_exists( 'gzuncompress' ) ? gzuncompress( $raw ) : false;

			return $plain === false ? null : $plain;
		}

		return $raw;
	}
}
