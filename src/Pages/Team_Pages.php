<?php
/**
 * New pages of a design, made the way the team makes theirs, in the look of the design's Home.
 *
 * @package DX_UI\Pages
 */

declare(strict_types=1);

namespace DX_UI\Pages;

use DX_UI\Structures\Page_Scope;
use DX_UI\Theme\Blank_Template;

/**
 * The team builds the pages of a site (a service, a place, About, Contact, the questions, the reviews) by hand, from
 * the same handful of sections, in an order that belongs to the site (Page_Recipes). This does the same, without
 * the old site: for each page wanted, the order of its sections is worked out from what the team's sites do
 * (Page_Recipes::pick), and each section is the Home's own section of that kind — so the page is in the Home's look
 * by construction, not an imitation of it — with the page's title for its heading, and the other pages of the site
 * in the cards that list them.
 *
 * The words of those sections are the Home's until they are written for the page (Copy_Prompt / Copy_Writer); the
 * plan can be seen before anything is made, and a page made again (same kind, same title) is updated in place unless
 * a person edited it since.
 */
final class Team_Pages {

	/** On each page: "<kind>|<slug>" of the page it is. */
	public const META = '_dx_ui_team_page';

	/** On each page: the hash of the content this wrote (a later edit is not overwritten). */
	public const HASH = '_dx_ui_team_hash';

	/**
	 * On a page a run made and has not finished with: until the run ends the page is a draft, written and given its words out of
	 * sight, and then it becomes what a new page is (`dx_ui_new_page_status`, settle()). A run that stopped leaves it so; the next
	 * run finishes it (unfinished()).
	 */
	public const PENDING = '_dx_ui_team_pending';

	/**
	 * The key every page of an import has (archive#slug). A page made here has one too, "team#<home>#<kind>|<slug>", so that
	 * an import of another design with the same address (/contact-us) is told it is not free to take.
	 */
	public const KEY_META = '_dx_ui_page_key';

	/** On each page: how each of its sections was varied (Section_Variants), one list of names per section, in page order. */
	public const OPS_META = '_dx_ui_team_ops';

	/** On a page: how its plan was made (the usual one, or an AI's), and why an AI's was not used. */
	public const AI_META = '_dx_ui_team_ai';

	/** What a person shuffled and locked on a page: {shuffle, recipe, locks}. Kept so the page is made the same way again. */
	public const ARR_META = '_dx_ui_team_arr';

	/** How far a page is built from the Home: only its sections as they are; also the sections made in its cards and the team's own (Block_Library) where the Home has none; with an AI choosing the sections. */
	public const MODES = array( 'home', 'new', 'ai' );

	/**
	 * What the team's library (Block_Library) is for in a page: its sections only where the Home has none of the kind (or only a section of
	 * another kind to stand in for it), its sections instead of the Home's where it has one, or not used.
	 */
	public const LIBRARY = array( 'fill', 'prefer', 'off', 'team' );

	/** Whether the run in progress lays its pages out as the network's (network_wanted()). */
	private static bool $network = false;

	/** @var array<int, true> The drafts the run in progress made or finishes: they link as the pages they will be (draft_link()). */
	private static array $drafts = array();

	/** The roles a site says the same way on every page: their words stay the Home's when a page's own are written. */
	public const KEEP_ROLES = array( 'reviews', 'form', 'trust', 'cta' );

	/** Option: the version of the key stamping (upgrade()). */
	public const KEYS_DONE = 'dx_ui_team_keys_done';

	/**
	 * The kinds of page that can be made, with the model they follow and the title a general page gets.
	 *
	 * @var array<string, array{label:string, model:string, title:string}>
	 */
	public const KINDS = array(
		'service'      => array( 'label' => 'Service', 'model' => 'service', 'title' => '' ),
		'location'     => array( 'label' => 'Location', 'model' => 'location', 'title' => '' ),
		'about'        => array( 'label' => 'About', 'model' => 'about', 'title' => 'About Us' ),
		'contact'      => array( 'label' => 'Contact', 'model' => 'contact', 'title' => 'Contact Us' ),
		'faq'          => array( 'label' => 'FAQ', 'model' => 'faq', 'title' => 'Frequently Asked Questions' ),
		'testimonials' => array( 'label' => 'Reviews', 'model' => 'testimonials', 'title' => 'Testimonials' ),
		'services'     => array( 'label' => 'Services list', 'model' => '', 'title' => 'Services' ),
		'areas'        => array( 'label' => 'Areas list', 'model' => '', 'title' => 'Service Areas' ),
	);

	/**
	 * The kinds a site has one page of. A page of one of them that a menu names with its address (Menu_Pages) is that page, and the general
	 * page of the same kind asked for beside it is not made as a second one.
	 */
	public const ONCE = array( 'about', 'contact', 'faq', 'testimonials', 'services', 'areas' );

	/** The Home's section roles a recipe's role may be taken from when the Home has none of its own, in order. */
	private const FALLBACK = array(
		'process' => array( 'cards', 'two-col' ),
		'two-col' => array( 'text', 'content', 'cards' ),
		'cards'   => array( 'content', 'related', 'two-col', 'text' ),
		'related' => array( 'cards', 'content' ),
		'areas'   => array( 'cards', 'content', 'text' ),
		'content' => array( 'text', 'two-col', 'cards' ),
		'text'    => array( 'content', 'two-col', 'cards' ),
		'trust'   => array(),
		'reviews' => array(),
		'faq'     => array(),
		'cta'     => array(),
		'form'    => array(),
	);

	/**
	 * What a design can be asked for, before anything is chosen: the services its Home lists, and the general pages.
	 *
	 * @return array{services:array<int, string>, locations:array<int, string>, phrase:string, general:array<int, array{type:string, title:string}>}
	 */
	public static function suggestions( int $home ): array {
		$general = array();
		foreach ( array( 'about', 'contact', 'faq', 'testimonials', 'services', 'areas' ) as $type ) {
			$general[] = array(
				'type'  => $type,
				'title' => self::KINDS[ $type ]['title'],
			);
		}

		$services = self::services_of_home( $home );
		$places   = self::places_of_home( $home );
		$from     = array(
			'services' => $services !== array() ? 'home' : '',
			'places'   => $places !== array() ? 'home' : '',
		);
		// A Home whose services are not cards (Five Star lists them as steps) gives the detectors nothing; the design's document
		// (Design\Document) knows what each section's repeated items are called, and a section whose heading speaks of services or
		// of places names them.
		if ( $services === array() || $places === array() ) {
			$found = self::from_document( $home );
			if ( $services === array() && $found['services'] !== array() ) {
				$services         = $found['services'];
				$from['services'] = 'document';
			}
			if ( $places === array() && $found['places'] !== array() ) {
				$places         = $found['places'];
				$from['places'] = 'document';
			}
		}
		return array(
			'services'  => $services,
			'locations' => $places,
			'phrase'    => $services[0] ?? '',
			'general'   => $general,
			'from'      => $from,
		);
	}

	/**
	 * The services and the places a design's document names: the items of a section whose heading speaks of them (or, for
	 * places, items written as "City, ST" wherever they are).
	 *
	 * @return array{services:array<int, string>, places:array<int, string>}
	 */
	public static function from_document( int $home ): array {
		$out = array(
			'services' => array(),
			'places'   => array(),
		);
		$doc = \DX_UI\Design\Document_Store::load( $home );
		if ( $doc === null ) {
			return $out;
		}
		foreach ( $doc->pages() as $page ) {
			foreach ( is_array( $page['sections'] ?? null ) ? $page['sections'] : array() as $section ) {
				$items = array_values( array_filter( array_map( 'strval', is_array( $section['items'] ?? null ) ? $section['items'] : array() ), static fn( string $t ): bool => $t !== '' && mb_strlen( $t ) <= 60 ) );
				if ( count( $items ) < 2 ) {
					continue;
				}
				$heading = (string) ( $section['heading'] ?? '' );
				$placed  = array_values( array_filter( $items, array( self::class, 'is_place' ) ) );
				if ( count( $placed ) >= 2 ) {
					$out['places'] = array_merge( $out['places'], $placed );
					continue;
				}
				if ( $out['services'] === array() && count( $items ) >= 3 && Menu_Pages::looks_like_services( $heading ) ) {
					$out['services'] = $items;
				}
			}
		}
		$out['places'] = array_slice( array_values( array_unique( $out['places'] ) ), 0, 12 );

		return $out;
	}

	/**
	 * The sections each wanted page would get, in order, without making anything: each page is laid out the way `build()` would lay it
	 * out (the same function), so what is shown is what is made. A page that was made before is shown as it was arranged (shuffled, with
	 * its locked sections), unless the request says otherwise.
	 *
	 * @param array<int, array<string, mixed>> $wanted  type, title, and per page `shuffle`, `recipe` and `locks` (the arrangement, as this returned it).
	 * @param array{mode?:string, library?:string, recipe?:string} $options mode: `home` (only the Home's sections as they are), `new` (the usual: also sections made in its cards) or `ai` (the usual plan is shown: the AI's is made when the pages are); library: see LIBRARY; recipe: `network` (the order the network's pages have).
	 * @return array<int, array<string, mixed>>
	 */
	public static function plan( int $home, array $wanted, array $options = array() ): array {
		self::$network = self::network_wanted( $options );
		$mode    = self::mode( $options );
		$seed    = self::seed( $home );
		$library = Section_Library::for_page( $home );
		$roles   = self::home_roles( $library );
		$items   = array_map( static fn( $i ) => self::arranged( $home, $i ), self::clean_wanted( $wanted ) );
		$vary    = self::base_vary( $home, $library, $mode, self::policy( $options ) );
		if ( isset( $vary['lib'] ) ) {
			// A plan makes nothing: not the files of the drawings the library's sections have.
			$vary['lib']['dry'] = true;
		}
		$links   = array();
		foreach ( $items as $item ) {
			$id = self::existing( $home, $item['type'], $item['slug'], (string) ( $item['path'] ?? '' ) );
			$links[ $item['type'] . '|' . $item['slug'] ] = array(
				'title' => $item['title'],
				// A page that is not made yet is where its address says it will be.
				'url'   => $id > 0 ? (string) get_permalink( $id ) : ( isset( $item['path'] ) ? untrailingslashit( home_url() ) . $item['path'] : '' ),
				'type'  => $item['type'],
			);
		}
		$out = array();
		foreach ( $items as $item ) {
			$key   = $item['type'] . '|' . $item['slug'];
			$lay   = self::laid_out( $item, $key, $seed, $roles, $vary, $links, $mode );
			$built = self::compose( $library, $roles, $lay['recipe']['roles'], $item, $lay['siblings'], $lay['seed'], $lay['vary'] );
			$parts = array_map( static fn( $p ) => array( 'role' => $p['role'], 'source' => $p['source'] ), $built['places'] );
			$existing = self::existing( $home, $item['type'], $item['slug'], (string) ( $item['path'] ?? '' ) );
			$out[]    = array(
				'type'        => $item['type'],
				'title'       => $item['title'],
				'slug'        => $item['slug'],
				'path'        => (string) ( $item['path'] ?? '' ),
				// The address is a page this design did not make: it is kept as it is, and this page is not made.
				'conflict'    => $existing < 1 && isset( $item['path'] ) ? self::page_at( (string) $item['path'] ) : 0,
				'item'        => (int) ( $item['item'] ?? 0 ),
				'roles'       => $parts,
				'strip'       => $built['places'],
				'arrangement' => self::arrangement( $item, $built['places'] ),
				'left_out'    => array_values( array_map( static fn( $p ) => $p['role'], array_filter( $parts, static fn( $p ) => $p['source'] === '' ) ) ),
				'edits'       => $lay['recipe']['edits'],
				'nearest'     => $lay['recipe']['nearest'],
				'exists'      => $existing > 0 ? $existing : 0,
				'edited'      => $existing > 0 && self::edited( $existing ),
			);
		}

		return $out;
	}

	/** What the library is for in a run (LIBRARY): the usual is to fill what the Home has none of. */
	private static function policy( array $options ): string {
		$policy = (string) ( $options['library'] ?? '' );

		// The usual, where the library holds the team's layouts (bin/build-layouts.php): the pages laid out as the team lays out theirs.
		$policy = in_array( $policy, self::LIBRARY, true ) ? $policy : ( Block_Library::has_layouts() ? 'team' : 'fill' );

		/**
		 * What the library is for in a run of the pages made from a Home (LIBRARY).
		 *
		 * @param string $policy 'team' (the team's layouts), 'fill', 'prefer' or 'off'.
		 */
		$policy = (string) apply_filters( 'dx_ui_team_library', $policy );

		return in_array( $policy, self::LIBRARY, true ) ? $policy : 'fill';
	}

	/** The mode of a run: `home`, `new` or `ai`; the old `ai` flag means `ai`. */
	private static function mode( array $options ): string {
		$mode = (string) ( $options['mode'] ?? '' );
		if ( ! empty( $options['ai'] ) ) {
			return 'ai';
		}

		return in_array( $mode, self::MODES, true ) ? $mode : 'new';
	}

	/**
	 * What every section of a page can be varied and filled with: the Home's other pictures, the classes the design styles by place,
	 * and (unless only the Home's sections are wanted) the cards and facts the sections made in them are taken from.
	 *
	 * @param array<int, array<string, mixed>> $library
	 * @return array<string, mixed>
	 */
	private static function base_vary( int $home, array $library, string $mode, string $policy = 'fill' ): array {
		$vary = array(
			'pool'       => Section_Variants::pool( $library ),
			'positional' => Section_Variants::positional_classes( $home ),
		);
		if ( $mode !== 'home' ) {
			$vary['kit']   = Home_Kit::of( $library );
			$vary['facts'] = Home_Kit::facts( $home );
			// The team's own sections, for the places the Home has no section for (or instead of the Home's, as asked), on a site whose theme they are made for.
			if ( $policy !== 'off' && Block_Library::theme_ok() ) {
				$vary['lib'] = Block_Library::facts( $home, (array) $vary['facts'] ) + array(
					'places_home' => self::places_of_home( $home ),
					'contact_was' => self::page_url_of( $home, 'contact' ),
					'prefer'      => in_array( $policy, array( 'prefer', 'team' ), true ),
					// The team's layouts (Layouts): every section but the hero is one of theirs, filled with what the Home says.
					'team'        => $policy === 'team',
					'lists'       => $policy === 'team' ? Layouts::lists( $home, $library ) : array(),
				);
			}
		}

		return $vary;
	}

	/**
	 * One page, ready to be composed: its recipe (the site's order, and the page's own small changes, which a shuffle changes), what its
	 * sections are filled with, and the seed each place takes its changes from.
	 *
	 * @param array<string, mixed>                                     $item  arranged().
	 * @param array<string, array{title:string, url:string, type:string}> $links
	 * @return array{recipe:array<string, mixed>, vary:array<string, mixed>, siblings:array<int, array<string, string>>, seed:string}
	 */
	private static function laid_out( array $item, string $key, string $seed, array $roles, array $vary, array $links, string $mode ): array {
		$m         = (int) $item['recipe'];
		// What the team's library can make for this page: a role the Home has no section for may still be a place of the page.
		$lib_facts = isset( $vary['lib'] ) ? self::library_facts( (array) $vary['lib'], $item, $key, $links ) : null;
		$recipe    = self::recipe( $item['type'], $seed, $roles, $item['slug'] . ( $m > 0 ? '~' . $m : '' ), $lib_facts !== null ? Block_Library::roles( $lib_facts ) : array() );
		// A page a person arranged by hand (sections moved, taken out, added): its places are theirs, in their order.
		if ( ! empty( $item['roles'] ) ) {
			$recipe['roles'] = array_values( array_map( 'strval', (array) $item['roles'] ) );
		}
		$base    = $seed . '|' . $key;
		$seed_of = static fn( int $n ): string => $base . ( $n > 0 ? '~' . $n : '' );
		$pages   = $vary;
		$near    = array();
		if ( $mode !== 'home' ) {
			$near  = array_values( array_filter( $links, static fn( $l, $k ) => $k !== $key && $l['type'] === 'service', ARRAY_FILTER_USE_BOTH ) );
			$pages = array_merge( $vary, self::related_rows( $key, $links, (array) $vary['kit']['texts'] ) );
		}
		$pages['n']       = (int) $item['shuffle'];
		$pages['seed_of'] = $seed_of;
		$pages['locks']   = self::lock_map( (array) $item['locks'] );
		// (Arranged by hand: nothing is put in between the places a person gave — not the site's other pages, not the contact details.)
		$pages['by_hand'] = ! empty( $item['roles'] );
		if ( $lib_facts !== null ) {
			$pages['lib'] = $lib_facts;
		}

		return array(
			'recipe'   => $recipe,
			'vary'     => $pages,
			'siblings' => $near,
			'seed'     => $seed_of( (int) $item['shuffle'] ),
		);
	}

	/**
	 * What a page is arranged with, as a request can carry it back: the shuffle, the shuffle its order is from, and the sections that
	 * held as locked (a lock that no longer fits the page is not in it).
	 *
	 * @param array<string, mixed>             $item
	 * @param array<int, array<string, mixed>> $places compose()'s `places`.
	 * @return array{shuffle:int, recipe:int, locks:array<int, array<string, mixed>>, roles?:array<int, string>}
	 */
	private static function arrangement( array $item, array $places ): array {
		$locks = array();
		foreach ( $places as $p ) {
			if ( ! empty( $p['locked'] ) ) {
				$locks[] = array(
					'place'  => (int) $p['place'],
					'role'   => (string) $p['role'],
					'source' => (string) $p['source'],
					'home'   => (int) $p['home'],
					'n'      => (int) $p['n'],
					'ops'    => array_values( array_map( 'strval', (array) $p['ops'] ) ),
				);
			}
		}

		$out = array(
			'shuffle' => (int) $item['shuffle'],
			'recipe'  => (int) $item['recipe'],
			'locks'   => $locks,
		);
		// The places a person arranged by hand, in their order (a page in the usual order says nothing of them).
		if ( ! empty( $item['roles'] ) ) {
			$out['roles'] = array_values( array_map( 'strval', (array) $item['roles'] ) );
		}

		return $out;
	}

	/**
	 * A wanted page with its arrangement filled in: what the request says, else what the page was last made with, else the usual (no
	 * shuffle, nothing locked). Locking a section holds the order of the page (the recipe's shuffle stays where it is) so a shuffle changes
	 * only which Home sections and what variants the other places take.
	 *
	 * @param array<string, mixed> $item
	 * @return array{type:string, title:string, slug:string, shuffle:int, recipe:int, locks:array<int, array<string, mixed>>}
	 */
	private static function arranged( int $home, array $item ): array {
		$stored = array();
		if ( ! isset( $item['shuffle'], $item['recipe'], $item['locks'] ) ) {
			$id     = self::existing( $home, $item['type'], $item['slug'], (string) ( $item['path'] ?? '' ) );
			$raw    = $id > 0 ? json_decode( (string) get_post_meta( $id, self::ARR_META, true ), true ) : null;
			$stored = is_array( $raw ) ? $raw : array();
		}
		$locks   = isset( $item['locks'] ) ? (array) $item['locks'] : self::clean_locks( (array) ( $stored['locks'] ?? array() ) );
		$placed  = isset( $item['shuffle'], $item['recipe'], $item['locks'] ) ? (array) ( $item['roles'] ?? array() ) : self::clean_roles( (array) ( $stored['roles'] ?? array() ) );
		$shuffle = isset( $item['shuffle'] ) ? (int) $item['shuffle'] : (int) ( $stored['shuffle'] ?? 0 );
		if ( isset( $item['recipe'] ) ) {
			$recipe = (int) $item['recipe'];
		} elseif ( $locks === array() && isset( $item['shuffle'] ) ) {
			$recipe = $shuffle;
		} else {
			$recipe = (int) ( $stored['recipe'] ?? ( $locks === array() ? $shuffle : 0 ) );
		}

		$row = array(
			'type'    => (string) $item['type'],
			'title'   => (string) $item['title'],
			'slug'    => (string) $item['slug'],
			'name'    => (string) ( $item['name'] ?? $item['slug'] ),
			'shuffle' => $shuffle,
			'recipe'  => $recipe,
			'locks'   => $locks,
		);
		if ( $placed !== array() ) {
			$row['roles'] = $placed;
		}
		// Where the page sits, when the request says (the address a menu gave it), and the menu item it came from.
		foreach ( array( 'path', 'parent_path' ) as $k ) {
			if ( isset( $item[ $k ] ) ) {
				$row[ $k ] = (string) $item[ $k ];
			}
		}
		if ( ! empty( $item['item'] ) ) {
			$row['item'] = (int) $item['item'];
		}

		return $row;
	}

	/**
	 * The places a request carries for a page arranged by hand, made safe: role names only (a word of lower-case letters and dashes), in
	 * their order, two dozen at most.
	 *
	 * @param array<int|string, mixed> $roles
	 * @return array<int, string>
	 */
	private static function clean_roles( array $roles ): array {
		$out = array();
		foreach ( $roles as $r ) {
			if ( is_string( $r ) && preg_match( '/^[a-z][a-z-]{1,24}$/', $r ) === 1 && count( $out ) < 24 ) {
				$out[] = $r;
			}
		}

		return $out;
	}

	/**
	 * The locks a request carries, made safe: a place, a role, where the section is from, the Home section's number, the shuffle its
	 * variant is from, and what was done to it. Nothing else is kept.
	 *
	 * @param array<int|string, mixed> $locks
	 * @return array<int, array{place:int, role:string, source:string, home:int, n:int, ops:array<int, string>}>
	 */
	private static function clean_locks( array $locks ): array {
		$out = array();
		foreach ( $locks as $l ) {
			if ( ! is_array( $l ) || ! isset( $l['place'], $l['role'], $l['home'] ) ) {
				continue;
			}
			$role   = (string) $l['role'];
			$source = (string) ( $l['source'] ?? 'home' );
			$home   = (int) $l['home'];
			$place  = (int) $l['place'];
			// A library section is not one of the Home's: it has no number there (the section it is is in what was done to it, "lib:<id>").
			if ( preg_match( '/^[a-z][a-z-]{1,24}$/', $role ) !== 1 || ! in_array( $source, array( 'home', 'new', 'library' ), true ) || ( $home < 1 && $source !== 'library' ) || $place < 0 || $place > 40 ) {
				continue;
			}
			$out[ $place ] = array(
				'place'  => $place,
				'role'   => $role,
				'source' => $source,
				'home'   => $home,
				'n'      => max( 0, min( 999, (int) ( $l['n'] ?? 0 ) ) ),
				'ops'    => array_values( array_filter( array_map( 'strval', (array) ( $l['ops'] ?? array() ) ), static fn( $o ) => preg_match( '/^[a-z][a-z0-9:+\-]{0,60}$/', $o ) === 1 ) ),
			);
		}
		ksort( $out );

		return array_values( $out );
	}

	/**
	 * Locks as compose() takes them: by place, with the Home section's index and the picture the section showed (0: none).
	 *
	 * @param array<int, array<string, mixed>> $locks clean_locks().
	 * @return array<int, array{role:string, source:string, index:int, n:int, image:int, lib:string}>
	 */
	private static function lock_map( array $locks ): array {
		$out = array();
		foreach ( $locks as $l ) {
			$image = 0;
			$lib   = '';
			foreach ( (array) $l['ops'] as $op ) {
				if ( str_starts_with( (string) $op, 'image:' ) ) {
					$image = (int) substr( (string) $op, 6 );
				}
				if ( str_starts_with( (string) $op, 'lib:' ) ) {
					$lib = substr( (string) $op, 4 );
				}
			}
			$out[ (int) $l['place'] ] = array(
				'role'   => (string) $l['role'],
				'source' => (string) $l['source'],
				'index'  => (int) $l['home'] - 1,
				'n'      => (int) $l['n'],
				'image'  => $image,
				'lib'    => $lib,
			);
		}

		return $out;
	}

	/**
	 * Make the pages. A page that is there already is updated in place, unless a person edited it (then it is kept,
	 * and named in `kept`).
	 *
	 * @param array<int, array<string, mixed>>               $wanted  As plan() takes them: type, title, and the arrangement (shuffle, recipe, locks) of the pages a person arranged.
	 * @param array{ai?:bool, mode?:string, cap?:int, library?:string, recipe?:string, words?:string} $options library: see LIBRARY. mode: `home`, `new`, or `ai` (an AI plans the sections of each page: one request a page, within the ceiling, the usual plan when it cannot; `ai` is the same). recipe: `network` (the order the network's pages have). words: `write` (each page's own words written: Network\Page_Copies::write_own_words()).
	 * @return array{pages:array<int, array<string, mixed>>, kept:array<int, array<string, mixed>>, log:array<int, string>, menu:array{pages:int, links:int}, chrome:int, ai:array<string, mixed>, report:array<int, array<string, mixed>>, run:array<string, mixed>}|\WP_Error
	 */
	public static function build( int $home, array $wanted, bool $force = false, array $options = array() ) {
		self::$drafts = array();
		add_filter( 'page_link', array( self::class, 'draft_link' ), 10, 3 );
		try {
			return self::make( $home, $wanted, $force, $options );
		} finally {
			remove_filter( 'page_link', array( self::class, 'draft_link' ), 10 );
			self::$drafts = array();
		}
	}

	/**
	 * While a run holds its new pages as drafts, WordPress links a draft as `?page_id=N`: the cards that list the pages, the look-up of
	 * a page's old page by its address (Network\Page_Copies) and what an AI is told get the address the page will have once it is out
	 * (WordPress's own sample link; its slug was reserved when it was made, shell()).
	 */
	public static function draft_link( string $link, int $id, bool $sample = false ): string {
		if ( $sample || ! isset( self::$drafts[ $id ] ) ) {
			return $link;
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || $post->post_status !== 'draft' || $post->post_name === '' ) {
			return $link;
		}

		return get_page_link( $post, false, true );
	}

	/**
	 * build(), with the run's drafts linked as the pages they will be.
	 *
	 * @param array<int, array<string, mixed>> $wanted
	 * @param array{ai?:bool, mode?:string, cap?:int, library?:string, recipe?:string, words?:string} $options
	 * @return array{pages:array<int, array<string, mixed>>, kept:array<int, array<string, mixed>>, log:array<int, string>, menu:array{pages:int, links:int}, chrome:int, ai:array<string, mixed>, report:array<int, array<string, mixed>>, run:array<string, mixed>}|\WP_Error
	 */
	private static function make( int $home, array $wanted, bool $force, array $options ) {
		if ( $home < 1 || ! \DX_UI\Structures\Design_Attach::is_design( $home ) ) {
			return new \WP_Error( 'dx_ui_team_design', __( 'That is not an imported design.', 'dx-ui' ), array( 'status' => 404 ) );
		}
		self::$network = self::network_wanted( $options );
		$mode  = self::mode( $options );
		$items = array_map( static fn( $i ) => self::arranged( $home, $i ), self::clean_wanted( $wanted ) );
		// The pages that list others first, so the pages they list can sit under them; a page at an address after the page above it.
		usort( $items, static fn( $x, $y ) => self::rank( $x ) <=> self::rank( $y ) );
		if ( $items === array() ) {
			return new \WP_Error( 'dx_ui_team_none', __( 'Nothing was asked for.', 'dx-ui' ), array( 'status' => 400 ) );
		}
		$library = Section_Library::for_page( $home );
		if ( $library === array() ) {
			return new \WP_Error( 'dx_ui_team_library', __( 'The Home has no sections to build the pages from.', 'dx-ui' ), array( 'status' => 422 ) );
		}
		$seed  = self::seed( $home );
		$roles = self::home_roles( $library );
		$log   = array();
		// What a section can be varied with: the Home's other pictures, and the classes the design styles by place.
		$vary = self::base_vary( $home, $library, $mode, self::policy( $options ) );
		// What the posts this run may write were before it, to give them back (Team_Run).
		$before  = Team_Run::begin( $home );
		// The menu items the run may point at the pages it makes, as they are before it (Team_Run gives them back too).
		$menus   = Team_Menu::menu_urls( $home );
		$created = array();

		// First every page exists, so the pages can link to each other.
		$ids  = array();
		$kept = array();
		$pend = array();
		foreach ( $items as $item ) {
			$key = $item['type'] . '|' . $item['slug'];
			$id  = self::existing( $home, $item['type'], $item['slug'], (string) ( $item['path'] ?? '' ) );
			if ( $id > 0 && ! $force && self::edited( $id ) ) {
				$kept[]      = array(
					'id'    => $id,
					'title' => $item['title'],
					'why'   => 'edited',
				);
				$ids[ $key ] = $id;
				continue;
			}
			if ( $id > 0 && self::unfinished( $id ) ) {
				// A run made the page and stopped before it was done: this one finishes it, and gives it back as a page it made
				// (put back as it was, it would be an empty page).
				$created[] = $id;
				if ( get_post_status( $id ) === 'draft' ) {
					update_post_meta( $id, self::PENDING, '1' );
					self::$drafts[ $id ] = true;
				}
			}
			if ( $id < 1 && isset( $item['path'] ) ) {
				// The address is a page this design did not make (an import's, a person's): it stays as it is, and the cards that list pages open it.
				$other = self::page_at( (string) $item['path'] );
				if ( $other > 0 ) {
					$kept[]      = array(
						'id'    => $other,
						'title' => $item['title'],
						'why'   => 'address',
					);
					$ids[ $key ] = $other;
					continue;
				}
			}
			if ( $id < 1 ) {
				$id = self::shell( $home, $item, $items );
				if ( is_wp_error( $id ) ) {
					if ( $id->get_error_code() === 'dx_ui_team_parent' ) {
						// The page it sits under is not there (not asked for, or not made): this one waits, the others go on.
						$kept[] = array(
							'id'    => 0,
							'title' => $item['title'],
							'why'   => 'parent',
						);
						continue;
					}
					// The pages made so far stay: they are kept so the run can be given back.
					Team_Run::finish( $home, $before, $created );

					return $id;
				}
				$created[] = (int) $id;
			}
			$ids[ $key ] = (int) $id;
			$pend[]      = $item;
		}
		// The pages are there, out of sight: a run that stops from here on can be given back.
		Team_Run::finish( $home, $before, $created );
		// A page that was not made has no address to list: it is not in the cards of the others.
		$items = array_values( array_filter( $items, static fn( $i ) => isset( $ids[ $i['type'] . '|' . $i['slug'] ] ) ) );

		$links = array();
		foreach ( $items as $item ) {
			$links[ $item['type'] . '|' . $item['slug'] ] = array(
				'title' => $item['title'],
				'url'   => (string) get_permalink( $ids[ $item['type'] . '|' . $item['slug'] ] ),
				'type'  => $item['type'],
			);
		}

		// An AI plans the sections only when it was asked to, and only if there is an engine to ask.
		$ai = array(
			'asked'    => $mode === 'ai',
			'engine'   => null,
			'budget'   => null,
			'accepted' => 0,
			'rejected' => 0,
			'skipped'  => 0,
		);
		if ( $ai['asked'] ) {
			$engine = Copy_Writer::engine();
			if ( is_wp_error( $engine ) ) {
				$log[] = 'AI plan: ' . $engine->get_error_message() . ' — the usual plans are used';
			} else {
				$ai['engine'] = $engine;
				$ai['budget'] = new Ai_Budget( isset( $options['cap'] ) ? (int) $options['cap'] : null );
			}
		}

		// Every page is composed and checked before one is written. A page that would not parse back to the same blocks is not
		// made: the empty page made for it goes, a page made before is left as it was, and no other page lists it; the others are
		// composed again without it, each with the plan it had (an AI is asked once a page).
		$plans = array();
		$ready = array();
		for ( $tries = count( $pend ); $tries >= 0; --$tries ) {
			$ready  = array();
			$broken = array();
			foreach ( $pend as $item ) {
				// The run is alive: an AI may be asked next, and no other request takes the design over meanwhile.
				Team_Run::beat( $home );
				$key       = $item['type'] . '|' . $item['slug'];
				$id        = $ids[ $key ];
				$lay       = self::laid_out( $item, $key, $seed, $roles, $vary, $links, $mode );
				$recipe    = $lay['recipe'];
				$page_vary = $lay['vary'];
				if ( ! array_key_exists( $key, $plans ) ) {
					$plans[ $key ] = null;
					if ( $ai['engine'] !== null ) {
						$res = Page_Planner::run( $ai['engine'], self::planning_context( $library, $roles, $item, (array) $recipe['roles'], $page_vary ), $ai['budget'] );
						if ( $res['plan'] !== null ) {
							$plans[ $key ] = $res['plan'];
							++$ai['accepted'];
							$log[] = sprintf( '%s: the AI planned the sections%s', $item['title'], $plans[ $key ]['why'] !== '' ? ' (' . $plans[ $key ]['why'] . ')' : '' );
						} else {
							++$ai[ $res['requested'] ? 'rejected' : 'skipped' ];
							$log[] = sprintf( '%s: the AI plan was not used (%s) — the usual plan', $item['title'], $res['reason'] );
						}
						update_post_meta( $id, self::AI_META, wp_json_encode( array( 'plan' => $plans[ $key ] !== null ? 'ai' : 'usual', 'why' => $plans[ $key ]['why'] ?? '', 'reason' => $res['reason'] ) ) );
					} else {
						delete_post_meta( $id, self::AI_META );
					}
				}
				$plan = $plans[ $key ];
				if ( $plan !== null ) {
					$page_vary['plan'] = $plan;
				}
				$built  = self::compose( $library, $roles, $recipe['roles'], $item, $lay['siblings'], $lay['seed'], $page_vary );
				$markup = self::page_markup( $home, $built['sections'] );
				if ( is_wp_error( $markup ) ) {
					$broken[ $key ] = array(
						'item' => $item,
						'why'  => $markup->get_error_message(),
					);
					continue;
				}
				$ready[] = array(
					'item'   => $item,
					'id'     => $id,
					'recipe' => $recipe,
					'plan'   => $plan,
					'built'  => $built,
					'markup' => $markup,
				);
			}
			if ( $broken === array() ) {
				break;
			}
			foreach ( $broken as $key => $page ) {
				$id   = $ids[ $key ];
				$mine = in_array( $id, $created, true );
				$log[] = sprintf( '%s: the page did not parse back to the same blocks (%s) — %s', $page['item']['title'], $page['why'], $mine ? 'not made' : 'left as it was' );
				$kept[] = array(
					'id'    => $mine ? 0 : $id,
					'title' => $page['item']['title'],
					'why'   => 'failed',
				);
				if ( $mine ) {
					wp_delete_post( $id, true );
					$created = array_values( array_diff( $created, array( $id ) ) );
					unset( $links[ $key ] );
				}
			}
			$pend = array_values( array_filter( $pend, static fn( $i ) => ! isset( $broken[ $i['type'] . '|' . $i['slug'] ] ) ) );
		}

		$done = array();
		foreach ( $ready as $page ) {
			$item   = $page['item'];
			$id     = $page['id'];
			$recipe = $page['recipe'];
			$plan   = $page['plan'];
			$built  = $page['built'];
			self::write( $id, $home, $page['markup'] );
			update_post_meta( $id, self::OPS_META, wp_json_encode( $built['ops'] ) );
			// How the page was arranged, so that it is made the same way again; nothing is kept for the usual arrangement or an AI's plan.
			$arr = self::arrangement( $item, $built['places'] );
			if ( $plan === null && ( $arr['shuffle'] > 0 || $arr['recipe'] > 0 || $arr['locks'] !== array() || ! empty( $arr['roles'] ) ) ) {
				update_post_meta( $id, self::ARR_META, wp_slash( wp_json_encode( $arr, JSON_UNESCAPED_SLASHES ) ) );
			} else {
				delete_post_meta( $id, self::ARR_META );
			}
			$log   = array_merge( $log, array_map( static fn( $l ) => $item['title'] . ': ' . $l, $built['log'] ) );
			$done[] = array(
				'id'      => $id,
				'title'   => $item['title'],
				'type'    => $item['type'],
				'roles'   => $plan['roles'] ?? $recipe['roles'],
				'planned' => $plan !== null ? 'ai' : 'usual',
				'strip'   => $built['places'],
				'sections' => count( $built['sections'] ),
				'words'   => '',
				'places'  => 0,
				'edit'    => (string) get_edit_post_link( $id, 'raw' ),
				'view'    => (string) get_permalink( $id ),
			);
		}
		// Every page is written: a run that stops from here on gives them back as they are now.
		Team_Run::finish( $home, $before, $created );

		// Each page's own words, asked for (`words` => `write`), once every page is written (an AI is asked once a page, and writing
		// waits for none): no section says the Home's words on a page about something else.
		if ( ( $options['words'] ?? '' ) === 'write' ) {
			foreach ( $done as $n => $page ) {
				Team_Run::beat( $home );
				$wrote_words = \DX_UI\Network\Page_Copies::write_own_words( $page['id'], self::KEEP_ROLES );
				// The plugin wrote them: the page is not one a person edited.
				update_post_meta( $page['id'], self::HASH, md5( (string) get_post_field( 'post_content', $page['id'] ) ) );
				$done[ $n ]['words']  = $wrote_words['words'];
				$done[ $n ]['places'] = $wrote_words['places'];
				$log[] = $page['title'] . ': ' . ( $wrote_words['words'] === 'ai'
					? sprintf( 'words written by %s', $wrote_words['engine'] )
					: sprintf( '%d lines left to write (the Home\'s words are their hints)%s', $wrote_words['places'], $wrote_words['error'] !== '' ? ' — ' . $wrote_words['error'] : '' ) );
				// … and kept page by page, so a run that stops while an AI writes gives back what it wrote.
				Team_Run::finish( $home, $before, $created );
			}
		}

		// Every page is whole: the drafts become what a new page is, all at once, so no page is out with a card to one that is not.
		self::settle( $home );

		// The pages are in the design's menu: its header and footer links lead to them.
		$menu = Team_Menu::link( $home );
		// … and every page wears the Home's header and footer as the Home has them now, the menu included.
		$chrome = Team_Chrome::sync( $home );
		// What the run changed is kept so it can be given back, and what the pages look like against the rules is read.
		$run    = Team_Run::finish( $home, $before, $created, $menus );
		$report = $done === array() ? array() : Team_Quality::report( $home, array_map( static fn( $d ) => (int) $d['id'], $done ) );

		return array(
			'pages'  => $done,
			'kept'   => $kept,
			'log'    => $log,
			'menu'   => $menu,
			'chrome' => $chrome['pages'],
			'report' => $report,
			'run'    => $run,
			'ai'     => array(
				'asked'    => $ai['asked'],
				'accepted' => $ai['accepted'],
				'rejected' => $ai['rejected'],
				'skipped'  => $ai['skipped'],
				'spent'    => $ai['budget'] !== null ? $ai['budget']->spent() : null,
			),
		);
	}

	/**
	 * What an AI plan of these pages would cost, worked out from the requests that would be made and nothing sent.
	 *
	 * @param array<int, array{type:string, title:string}> $wanted
	 * @return array{requests:int, input:int, output:int, tokens:int, cost:float|null, cap:int, within:bool, pages:int, engine:string}|\WP_Error
	 */
	public static function estimate( int $home, array $wanted ) {
		if ( $home < 1 || ! \DX_UI\Structures\Design_Attach::is_design( $home ) ) {
			return new \WP_Error( 'dx_ui_team_design', __( 'That is not an imported design.', 'dx-ui' ), array( 'status' => 404 ) );
		}
		$items   = self::clean_wanted( $wanted );
		$library = Section_Library::for_page( $home );
		if ( $items === array() || $library === array() ) {
			return new \WP_Error( 'dx_ui_team_none', __( 'Nothing was asked for.', 'dx-ui' ), array( 'status' => 400 ) );
		}
		$seed  = self::seed( $home );
		$roles = self::home_roles( $library );
		$kit   = Home_Kit::of( $library );
		$vary  = array(
			'kit'   => $kit,
			'facts' => Home_Kit::facts( $home ),
		);
		$links = array();
		foreach ( $items as $item ) {
			$links[ $item['type'] . '|' . $item['slug'] ] = array(
				'title' => $item['title'],
				'url'   => '',
				'type'  => $item['type'],
			);
		}
		$calls = array();
		foreach ( $items as $item ) {
			$key    = $item['type'] . '|' . $item['slug'];
			$recipe = self::recipe( $item['type'], $seed, $roles, $item['slug'] );
			$req    = Page_Planner::request( self::planning_context( $library, $roles, $item, (array) $recipe['roles'], array_merge( $vary, self::related_rows( $key, $links, (array) $kit['texts'] ) ) ) );
			$calls[] = array(
				'in'  => Ai_Budget::tokens( $req['system'] . $req['user'] ),
				'out' => Ai_Budget::PLAN_OUT,
			);
		}
		$engine = Copy_Writer::engine();

		return Ai_Budget::estimate( $calls ) + array(
			'pages'  => count( $items ),
			'engine' => is_wp_error( $engine ) ? '' : $engine->get_label(),
		);
	}

	/**
	 * What a plan of one page is made and checked against: the Home's sections, the usual roles, and which of the sections the
	 * code makes there are the means to make for it.
	 *
	 * @param array<string, mixed> $vary What a page is made with (kit, facts, rows).
	 * @return array<string, mixed>
	 */
	private static function planning_context( array $library, array $roles, array $item, array $usual, array $vary ): array {
		$kit = (array) ( $vary['kit'] ?? array() );
		$can = ( $kit['exemplars'] ?? array() ) !== array();

		return Page_Planner::context(
			$library,
			$roles,
			$item,
			$usual,
			array(
				'related' => $can && count( (array) ( $vary['rows'] ?? array() ) ) >= 2,
				'contact' => $can && count( Section_Blueprints::contact_rows( (array) ( $vary['facts'] ?? array() ) ) ) >= 2,
			)
		);
	}

	/**
	 * The titles of the services the Home lists: the cards of the set whose section is headed like a list of services
	 * ("Restoration Services in …", "What we do"), else the largest set of cards that are not places.
	 *
	 * @return array<int, string>
	 */
	public static function services_of_home( int $home ): array {
		$best  = array();
		$score = -1.0;
		foreach ( Section_Library::for_page( $home ) as $component ) {
			$heading = '';
			foreach ( (array) $component['slots'] as $slot ) {
				if ( $slot['type'] === 'heading' ) {
					$heading = (string) $slot['text'];
					break;
				}
			}
			foreach ( (array) $component['repeats'] as $rep ) {
				if ( count( (array) $rep['items'] ) < 3 || ( $rep['kind'] ?? '' ) !== 'card' ) {
					continue;
				}
				$titles = array_values( array_unique( array_filter( self::item_titles( $component['block'], $rep ), static fn( $t ) => $t !== '' && mb_strlen( $t ) <= 60 ) ) );
				if ( count( $titles ) < 3 || count( array_filter( $titles, array( self::class, 'is_place' ) ) ) >= 2 ) {
					continue;
				}
				$s = ( preg_match( '/\bservices?\b|what we (?:do|offer|restore|treat)|solutions|treatments|specialt|capabilit|practice areas/i', $heading ) === 1 ? 10 : 0 ) + count( $titles ) / 10;
				if ( $s > $score ) {
					$score = $s;
					$best  = $titles;
				}
			}
		}

		return array_slice( $best, 0, 12 );
	}

	/**
	 * The places the Home names: the cards (or office entries) whose headings are "City, ST".
	 *
	 * @return array<int, string>
	 */
	public static function places_of_home( int $home ): array {
		$places = array();
		foreach ( Section_Library::for_page( $home ) as $component ) {
			foreach ( (array) $component['repeats'] as $rep ) {
				if ( count( (array) $rep['items'] ) < 2 || ! in_array( (string) ( $rep['kind'] ?? '' ), array( 'card', 'contact' ), true ) ) {
					continue;
				}
				$found = array_filter( self::item_titles( $component['block'], $rep ), array( self::class, 'is_place' ) );
				if ( count( $found ) >= 2 ) {
					$places = array_merge( $places, $found );
				}
			}
		}

		return array_slice( array_values( array_unique( $places ) ), 0, 12 );
	}

	/** Whether a heading is a place: "City, ST". */
	public static function is_place( string $title ): bool {
		return preg_match( '/^[A-Z][A-Za-z .\'\-]+,\s*[A-Z]{2}$/', trim( $title ) ) === 1;
	}


	/* ------------------------------------------------------------------ recipe */

	/**
	 * @return array{roles:array<int, string>, edits:array<int, string>, nearest:int}
	 */
	private static function recipe( string $type, string $seed, array $home_roles = array(), string $variant = '', array $also = array() ): array {
		$net = self::network_recipe( $type, $variant );
		if ( $net !== null ) {
			return array(
				'roles'   => self::must_have( $type, $net, $home_roles, $also ),
				'edits'   => array(),
				'nearest' => 0,
			);
		}
		$model = self::KINDS[ $type ]['model'] ?? '';
		if ( $model === '' ) {
			// A list of the pages under it: what the page opens with, the list, what people say, the call to action. The list of
			// service areas is the Home's own areas (its offices and the towns they serve) when it has them: cards of services are
			// not what that page is about.
			return array(
				'roles'   => $type === 'areas' && ( ! empty( $home_roles['areas'] ) || in_array( 'areas', $also, true ) ) ? array( 'hero', 'areas', 'reviews', 'cta' ) : array( 'hero', 'related', 'reviews', 'cta' ),
				'edits'   => array(),
				'nearest' => 0,
			);
		}
		$r = Page_Recipes::pick( $model, $seed, $variant );

		return array(
			'roles'   => self::must_have( $type, $r['roles'], $home_roles, $also ),
			'edits'   => $r['edits'],
			'nearest' => $r['nearest'],
		);
	}

	/**
	 * Whether a run lays its pages out the way the network's sites lay out theirs (Network\Network_Model::recipe()): asked for
	 * (`recipe` => `network`), or this site's network has been read (`wp dx-ui network learn`).
	 *
	 * @param array<string, mixed> $options
	 */
	private static function network_wanted( array $options ): bool {
		return ( $options['recipe'] ?? '' ) === 'network' || \DX_UI\Network\Network_Model::stored() !== null;
	}

	/**
	 * The order of a page's sections as the network's pages of its kind have it on the sites whose Home is a design: the
	 * same for every page of a kind (the team's pages of one kind are made from one page), so a shuffle (`~n`) is the usual
	 * recipe's. The list of the other services is the cards right before the questions, as the network's pages have it.
	 *
	 * @return array<int, string>|null
	 */
	private static function network_recipe( string $type, string $variant ): ?array {
		$kind = array(
			'service'      => 'service',
			'location'     => 'location',
			'about'        => 'about',
			'contact'      => 'contact',
			'faq'          => 'faq',
			'testimonials' => 'reviews',
		)[ $type ] ?? '';
		if ( ! self::$network || $kind === '' || str_contains( $variant, '~' ) ) {
			return null;
		}
		$r = \DX_UI\Network\Network_Model::recipe( $kind );
		if ( $r === null || count( $r['roles'] ) < 3 ) {
			return null;
		}
		$roles = $r['roles'];
		$faq   = array_search( 'faq', $roles, true );
		if ( in_array( $kind, array( 'service', 'location' ), true ) && ! in_array( 'related', $roles, true ) && is_int( $faq ) ) {
			for ( $i = $faq - 1; $i > 0; $i-- ) {
				if ( $roles[ $i ] === 'cards' ) {
					$roles[ $i ] = 'related';
					break;
				}
			}
		}

		// A real page's order, as it is: not put in the usual tail (the network's pages end with the form as often as with a call to action).
		return $roles;
	}

	/**
	 * A page that is not what its name says without one section has it, when the Home has one: the questions of the FAQ
	 * page (the team's own FAQ pages often hold them in the hero, which a Home's hero does not), the form of the contact
	 * page. The questions go before the closing call to action, the form right after the hero.
	 *
	 * @param array<int, string>             $roles
	 * @param array<string, array<int, int>> $home_roles
	 * @param array<int, string>             $also       The roles the team's library can make a section of, for this page (Block_Library::roles()).
	 * @return array<int, string>
	 */
	private static function must_have( string $type, array $roles, array $home_roles, array $also = array() ): array {
		$need = array( 'faq' => 'faq', 'contact' => 'form' )[ $type ] ?? '';
		if ( $need === '' || in_array( $need, $roles, true ) || ( empty( $home_roles[ $need ] ) && ! in_array( $need, $also, true ) ) ) {
			return $roles;
		}
		$roles = array_values( $roles );
		if ( $need === 'faq' ) {
			$at = array_search( 'cta', array_reverse( $roles, true ), true );
			array_splice( $roles, $at === false ? count( $roles ) : (int) $at, 0, array( 'faq' ) );

			return $roles;
		}
		$at = array_search( 'hero', $roles, true );
		array_splice( $roles, $at === false ? 0 : (int) $at + 1, 0, array( 'form' ) );

		return $roles;
	}

	/** What decides a design's recipes: the name of its Home, the same on every host. */
	private static function seed( int $home ): string {
		return trim( html_entity_decode( wp_strip_all_tags( get_the_title( $home ) ), ENT_QUOTES, 'UTF-8' ) );
	}

	/* ---------------------------------------------------------------- sections */

	/**
	 * The sections a person can add to a page (the panel's "Add a section"): the Home's, each with its number, its role and its title,
	 * and the team's library's that this site can make, each with its id, role and what it is. The hero is the page's own and is not
	 * offered.
	 *
	 * @return array{home:array<int, array{home:int, role:string, label:string}>, library:array<int, array{id:string, role:string, label:string}>}
	 */
	public static function choices( int $home ): array {
		$out = array(
			'home'    => array(),
			'library' => array(),
		);
		foreach ( array_values( Section_Library::for_page( $home ) ) as $i => $component ) {
			$block = (array) $component['block'];
			$role  = Section_Roles::of( $block, $i === 0 );
			if ( $role === 'hero' ) {
				continue;
			}
			$title = preg_match( '#<h[1-3][^>]*>(.*?)</h[1-3]>#is', serialize_block( $block ), $m ) === 1 ? trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) ) : '';
			$out['home'][] = array(
				'home'  => $i + 1,
				'role'  => $role,
				'label' => $title !== '' ? $title : ( (string) ( $block['attrs']['metadata']['name'] ?? '' ) !== '' ? (string) $block['attrs']['metadata']['name'] : wp_trim_words( wp_strip_all_tags( str_replace( '<', ' <', serialize_block( $block ) ) ), 8, '…' ) ),
			);
		}
		$out['library'] = array_values( array_filter( Block_Library::choices( $home ), static fn( array $c ): bool => $c['role'] !== 'hero' ) );

		return $out;
	}

	/**
	 * The Home's sections by the role they play, in order.
	 *
	 * @param array<int, array<string, mixed>> $library
	 * @return array<string, array<int, int>> role => indexes into $library
	 */
	public static function home_roles( array $library ): array {
		$by = array();
		foreach ( array_values( $library ) as $i => $component ) {
			$by[ Section_Roles::of( $component['block'], $i === 0 ) ][] = $i;
		}

		return $by;
	}

	/**
	 * The Home's sections a role may be taken from: its own, then those of the roles that stand in for it. Each is
	 * given a rank (0 its own, 1 a stand-in) so a page that asks for a role more often than the Home has it does
	 * not repeat the same section.
	 *
	 * @param array<string, array<int, int>> $roles
	 * @return array<int, int> Indexes into the library => rank, as a map.
	 */
	private static function candidates( array $roles, string $role ): array {
		$out = array();
		foreach ( $roles[ $role ] ?? array() as $i ) {
			$out[ $i ] = 0;
		}
		foreach ( self::FALLBACK[ $role ] ?? array() as $other ) {
			foreach ( $roles[ $other ] ?? array() as $i ) {
				if ( ! isset( $out[ $i ] ) ) {
					$out[ $i ] = 1;
				}
			}
		}

		return $out;
	}

	/**
	 * The Home's sections a role may be taken from (candidates()). For the hero, when the Home has none, its first section
	 * if that has a heading to carry the title: a page without a hero shows its title nowhere (a job page's Home is a
	 * route whose heading is the job's, and its header band is in the chrome).
	 *
	 * @param array<int, array<string, mixed>> $library
	 * @param array<string, array<int, int>>   $roles
	 * @return array<int, int> Indexes into the library => rank.
	 */
	public static function pool( array $library, array $roles, string $role ): array {
		$found = self::candidates( $roles, $role );
		if ( $found !== array() ) {
			return $found;
		}
		$library = array_values( $library );
		// A Home with no reviews of its own that says it is rated (a bar of badges with "4.9 from 1,240 reviews") has that to show.
		if ( $role === 'reviews' ) {
			foreach ( $roles['trust'] ?? array() as $i ) {
				if ( isset( $library[ $i ]['block'] ) && preg_match( '/\breviews?\b|\brated\b|\bratings?\b|\x{2605}|\bstars?\b/iu', wp_strip_all_tags( serialize_block( (array) $library[ $i ]['block'] ) ) ) === 1 ) {
					$found[ $i ] = 1;
				}
			}

			return $found;
		}
		if ( $role !== 'hero' ) {
			return $found;
		}

		return isset( $library[0]['block'] ) && is_array( $library[0]['block'] ) && self::has_title_slot( $library[0]['block'] ) ? array( 0 => 1 ) : array();
	}

	/** Whether a block holds the heading title_hero() writes the title in. */
	private static function has_title_slot( array $block ): bool {
		if ( ( $block['blockName'] ?? '' ) === 'core/heading' && (int) ( $block['attrs']['level'] ?? 2 ) <= 2 ) {
			return true;
		}
		foreach ( (array) ( $block['innerBlocks'] ?? array() ) as $child ) {
			if ( is_array( $child ) && self::has_title_slot( $child ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The sections of one page.
	 *
	 * @param array<int, array<string, mixed>>             $library
	 * @param array<string, array<int, int>>               $roles
	 * @param array<int, string>                           $recipe
	 * @param array{type:string, title:string, slug:string} $item
	 * @param array<int, array{title:string, url:string, type:string}> $siblings
	 * @param array{pool?:array<int, array<string, mixed>>, positional?:array<string, true>|null, kit?:array<string, mixed>, facts?:array<string, mixed>, rows?:array<int, array<string, string>>, heading?:string, list?:bool, plan?:array<string, mixed>|null, locks?:array<int, array<string, mixed>>, n?:int, seed_of?:callable, lib?:array<string, mixed>|null, by_hand?:bool} $vary What a section can be varied with (Section_Variants), the kit of the Home (Home_Kit), and the pages this one links (related_rows()).
	 * @return array{sections:array<int, array<string, mixed>>, log:array<int, string>, ops:array<int, array<int, string>>, places:array<int, array<string, mixed>>}
	 *         `places` is the page as laid out, one entry for each place of the recipe: the role, where its section is from (`home`: a Home section as it is; `new`: the Home's cards with
	 *         the pages of the site poured in; `library`: one of the team's own (Block_Library), with its `label`; empty: the Home has none, so it is left out), the number of the Home section (from 1),
	 *         the number of the shuffle its variant is from, and what was done to it.
	 */
	private static function compose( array $library, array $roles, array $recipe, array $item, array $siblings, string $seed, array $vary = array() ): array {
		// A page starts with none of the Home's pictures and none of its lists' rows shown (a plan and a build in one request are two pages).
		Layouts::begin( (string) ( $item['title'] ?? '' ), (string) ( $item['type'] ?? '' ) );
		$library  = array_values( $library );
		$used     = array();
		$sections = array();
		$log      = array();
		$ops      = array();
		$pictures = array();
		$places   = array();
		$topic    = self::topic( $item['title'] );
		// The team's own sections (Block_Library), for the places the Home has none for: made from what the Home says, and not on a site whose
		// theme they are not made for or in a run that is to use only the Home's sections.
		$lib      = is_array( $vary['lib'] ?? null ) ? $vary['lib'] : null;
		$lib_used = array();
		// In the team's arrangement: how many sections of each role the page has (a role is on a page once, a call to action twice), and
		// whether the Home's own call to action band is on it (the first of the two, when the Home has one).
		$made_roles    = array();
		$home_cta_used = false;
		$prev     = -1; // the Home section the page showed last
		// An AI's plan (Page_Planner, checked): the roles it chose, and for each place the Home's section that fills it.
		$plan  = is_array( $vary['plan'] ?? null ) ? $vary['plan'] : null;
		// Sections a person locked: they come back as they were (the same Home section, the same changes, the same picture) when the page is shuffled.
		$locks   = $plan === null ? (array) ( $vary['locks'] ?? array() ) : array();
		$seed_of = $vary['seed_of'] ?? static fn( int $n ): string => $seed;
		$shuffle = (int) ( $vary['n'] ?? 0 );
		$locked  = static function ( string $role, string $source ) use ( $locks ): ?array {
			foreach ( $locks as $l ) {
				if ( $l['role'] === $role && $l['source'] === $source ) {
					return $l;
				}
			}

			return null;
		};
		$kept_home = array_values( array_map( static fn( $l ) => (int) $l['index'], array_filter( $locks, static fn( $l ) => $l['source'] === 'home' ) ) );
		$picks = $plan !== null ? (array) $plan['picks'] : array();
		if ( $plan !== null ) {
			$recipe = (array) $plan['roles'];
		}
		// The other pages of the site as cards: the Home's cards with a card for each of them. Made before the other sections are
		// chosen, so the section it is poured into is not also shown as itself: the page lists the site's pages once.
		$recipe  = array_values( $recipe );
		// The ways to reach the company, as the Home states them, in the Home's cards: on the contact page, after its form (or its hero).
		$contact = null;
		$wanted  = array();
		foreach ( $recipe as $other ) {
			$wanted = array_merge( $wanted, array_keys( array_filter( self::candidates( $roles, (string) $other ), static fn( $rank ) => $rank === 0 ) ) );
		}
		$wanted = array_values( array_unique( array_merge( $wanted, $kept_home ) ) );
		if ( $plan !== null ) {
			// A plan names the Home's sections it shows; a made section is poured into another one when there is another.
			$wanted = array_values( array_filter( $picks, 'is_int' ) );
		}
		if ( ( $plan !== null ? in_array( 'contact', $recipe, true ) : in_array( $item['type'], array( 'contact', 'about' ), true ) ) && isset( $vary['kit'], $vary['facts'] ) ) {
			$rows = Section_Blueprints::contact_rows( (array) $vary['facts'] );
			if ( count( $rows ) >= 2 ) {
				$refused = array();
				$again   = $locked( 'contact', 'new' );
				$contact = Section_Blueprints::contact( (array) $vary['kit'], $library, $rows, __( 'Get in touch', 'dx-ui' ), ( $again !== null ? $seed_of( (int) $again['n'] ) : $seed ) . '|contact', $refused, $wanted, $again !== null ? (int) $again['index'] : null );
				foreach ( $refused as $why ) {
					$log[] = 'contact: not made from ' . $why;
				}
				if ( $contact !== null && $plan === null && empty( $vary['by_hand'] ) ) {
					$form = array_search( 'form', $recipe, true );
					$hero = array_search( 'hero', $recipe, true );
					array_splice( $recipe, $item['type'] === 'about' ? self::before_tail( $recipe ) : ( $form !== false ? (int) $form + 1 : ( $hero !== false ? (int) $hero + 1 : 0 ) ), 0, array( 'contact' ) );
				}
				// (A made section does not use up the Home's section it was poured into when a plan chose that section to be shown as itself.)
				if ( $contact !== null && $plan === null ) {
					$used[ $contact['index'] ] = ( $used[ $contact['index'] ] ?? 0 ) + 1;
				}
			}
		}
		$related = null;
		$at      = array_search( 'related', $recipe, true );
		$added   = false;
		if ( $at === false && $plan === null && empty( $vary['by_hand'] ) && isset( $vary['kit'], $vary['rows'] ) && count( (array) $vary['rows'] ) >= 2 ) {
			// The team's pages end with the site's other pages, then the questions, then the call to action: this page does not
			// have them, and the Home does not need a section of its own for it (the other pages are the Home's cards).
			$at    = self::before_tail( $recipe );
			$added = true;
			array_splice( $recipe, $at, 0, array( 'related' ) );
		}
		// (In the team's layouts the related pages are one of them, poured in the loop below; the Home's cards are not used for it.)
		if ( $at !== false && isset( $vary['kit'], $vary['rows'] ) && count( (array) $vary['rows'] ) >= 2 && empty( $lib['team'] ) ) {
			$refused = array();
			// The Home's sections the page's other sections are taken from are left alone while another one will do.
			$others = array();
			foreach ( $recipe as $other ) {
				if ( ! in_array( $other, array( 'related', 'contact' ), true ) ) {
					$others = array_merge( $others, array_keys( array_filter( self::candidates( $roles, (string) $other ), static fn( $rank ) => $rank === 0 ) ) );
				}
			}
			if ( $plan !== null ) {
				$others = array_values( array_filter( $picks, 'is_int' ) );
			}
			$again   = $locked( 'related', 'new' );
				$related = Section_Blueprints::related( (array) $vary['kit'], $library, (array) $vary['rows'], (string) $vary['heading'], ( $again !== null ? $seed_of( (int) $again['n'] ) : $seed ) . '|related', $refused, array_values( array_unique( array_merge( $others, $kept_home, $contact !== null ? array( $contact['index'] ) : array() ) ) ), ! empty( $vary['list'] ), $again !== null ? (int) $again['index'] : null );
			foreach ( $refused as $why ) {
				$log[] = 'related: not made from ' . $why;
			}
			if ( $related !== null ) {
				if ( $plan === null ) {
					$used[ $related['index'] ] = ( $used[ $related['index'] ] ?? 0 ) + 1;
				}
			} elseif ( $added ) {
				// It was not asked for, and cannot be made: the page is as its recipe says.
				array_splice( $recipe, (int) $at, 1 );
			}
		}
		// The Home sections that locked places show are not taken by the places that are not locked.
		$reserved = array();
		foreach ( $locks as $p => $l ) {
			if ( $l['source'] === 'home' && ( $recipe[ $p ] ?? '' ) === $l['role'] && isset( $library[ $l['index'] ] ) ) {
				$reserved[ (int) $l['index'] ] = true;
			}
		}
		foreach ( $recipe as $place => $role ) {
			$lock = $locks[ $place ] ?? null;
			if ( $contact !== null && $role === 'contact' ) {
				$again      = $locked( 'contact', 'new' );
				$ops[]      = array( $contact['op'] );
				$sections[] = $contact['block'];
				$places[]   = array( 'place' => $place, 'role' => $role, 'source' => 'new', 'home' => $contact['index'] + 1, 'n' => $again !== null ? (int) $again['n'] : $shuffle, 'ops' => array(), 'locked' => $again !== null );
				$log[]      = sprintf( 'contact ← the cards of Home section %d, with what the Home says about reaching it', $contact['index'] + 1 );
				$prev       = -1;
				continue;
			}
			if ( $related !== null && $place === $at ) {
				$again      = $locked( 'related', 'new' );
				$ops[]      = array( $related['op'] );
				$sections[] = $related['block'];
				$places[]   = array( 'place' => $place, 'role' => $role, 'source' => 'new', 'home' => $related['index'] + 1, 'n' => $again !== null ? (int) $again['n'] : $shuffle, 'ops' => array(), 'locked' => $again !== null );
				$log[]      = sprintf( 'related ← the cards of Home section %d, with the pages of the site', $related['index'] + 1 );
				$prev       = -1;
				continue;
			}
			// A locked place shows the Home section it showed, whatever else the page has taken…
			$forced = $lock !== null && $lock['source'] === 'home' && $lock['role'] === (string) $role && isset( $library[ $lock['index'] ] );
			// …or the library's section it showed.
			$held   = $lib !== null && $lock !== null && $lock['source'] === 'library' && $lock['role'] === (string) $role;
			$cand   = $forced ? array( (int) $lock['index'] => 0 ) : ( isset( $picks[ $place ] ) ? array( (int) $picks[ $place ] => 0 ) : array_diff_key( self::pool( $library, $roles, (string) $role ), $reserved ) );
			// A section with a control (a "show more" button) or a widget is not used twice: its script finds it by its id, which a second
			// copy does not have, so the copy would show less than the Home's does.
			foreach ( $forced ? array() : array_keys( $cand ) as $i ) {
				if ( ( $used[ $i ] ?? 0 ) > 0 && ( (array) $library[ $i ]['controls'] !== array() || (array) $library[ $i ]['widgets'] !== array() ) ) {
					unset( $cand[ $i ] );
				}
			}
			// A section whose words are a placeholder the design left to be filled in ("Paste a verbatim review here", "Reviewer Name") is
			// the Home's to fill, not copied onto every page.
			foreach ( $forced ? array() : array_keys( $cand ) as $i ) {
				if ( Layouts::placeholder( wp_strip_all_tags( serialize_block( (array) $library[ $i ]['block'] ) ) ) ) {
					unset( $cand[ $i ] );
				}
			}
			// A service's page does not call for another service: the Home's call to action that names one ("Water damage? We're on site…")
			// is the water damage page's; the fire damage page takes another (Layouts::names_other()).
			if ( $role === 'cta' && ! $forced && ! isset( $picks[ $place ] ) && $item['type'] === 'service' ) {
				$own    = array( (string) $item['title'], (string) ( $vary['kit']['texts'][ mb_strtolower( (string) $item['title'] ) ] ?? '' ) );
				$others = array_map( static fn( $r ) => array( (string) ( $r['title'] ?? '' ), (string) ( $r['text'] ?? '' ) ), (array) ( $vary['rows'] ?? array() ) );
				foreach ( array_keys( $cand ) as $i ) {
					if ( Layouts::names_other( wp_strip_all_tags( serialize_block( (array) $library[ $i ]['block'] ) ), $own, $others ) ) {
						unset( $cand[ $i ] );
					}
				}
			}
			$none = '';
			if ( $cand === array() ) {
				$none = 'the Home has none';
			} else {
				// A section the page has is not shown again (a call to action may be: it closes more than one stretch of a page).
				// …and never twice in a row.
				if ( ! $forced ) {
					$cand = array_filter( $cand, static fn( $i ) => ( $used[ $i ] ?? 0 ) < ( $role === 'cta' ? 2 : 1 ) && $i !== $prev, ARRAY_FILTER_USE_KEY );
				}
				if ( $cand === array() ) {
					$none = 'the Home has no other section for it';
				}
			}
			// The team's own section of the kind takes the place when the Home has none, or only a section of another kind to stand in for
			// it (a Home with no steps would show its cards as the steps), or when it was asked to take the Home's place too; a place locked
			// to one keeps it. A plan that chose a Home's section keeps it.
			// In the team's arrangement a role is on a page once (a call to action twice, each another section); a place whose role the page
			// already has is left out. The Home's own call to action band is the first of the two when the Home has one.
			// Two calls to action are not side by side (a place between them left out, a band and then a banner): the second is left out, and
			// the page's last place for one, which closes it, takes it.
			if ( $role === 'cta' && ! $forced && ! $held && ! isset( $picks[ $place ] ) && self::last_calls( $places ) ) {
				$log[]    = 'cta: right after another call to action — left out';
				$places[] = array( 'place' => $place, 'role' => $role, 'source' => '', 'home' => 0, 'n' => $shuffle, 'ops' => array(), 'locked' => false );
				continue;
			}
			$team     = $lib !== null && ! empty( $lib['team'] );
			$home_cta = $team && $role === 'cta' && ! $home_cta_used && $none === '' && min( $cand ) === 0;
			if ( $team && ! $forced && ! $held && ! isset( $picks[ $place ] ) && ( $made_roles[ $role ] ?? 0 ) >= ( $role === 'cta' ? 2 : 1 ) ) {
				$log[]    = sprintf( '%s: already on the page — left out', $role );
				$places[] = array( 'place' => $place, 'role' => $role, 'source' => '', 'home' => 0, 'n' => $shuffle, 'ops' => array(), 'locked' => false );
				continue;
			}
			if ( $lib !== null && ! $forced && ! isset( $picks[ $place ] ) && ! $home_cta && ( $held || $none !== '' || ! empty( $lib['prefer'] ) || min( $cand ) > 0 ) ) {
				$why    = '';
				$page_k = array( 'title' => $item['title'], 'home' => $lib['home'] ?? '', 'kind' => $item['type'] );
				$said   = Layouts::said_state( $page_k );
				$made   = Block_Library::section( (string) $role, ! empty( $lib['team'] ) ? Layouts::page_facts( $lib, $item, (string) $role, $seed . '|' . $place, $vary ) : $lib, ( $held ? $seed_of( (int) $lock['n'] ) : $seed ) . '|' . $place, array_keys( $lib_used ), $held ? (string) $lock['lib'] : '', $why );
				// (A section of the library that is a call — a band of phone links — is not put right after another call: two in a row read as one.)
				if ( $made !== null && ! $held && $role !== 'cta' && self::calls( (array) $made['block'] ) && self::last_calls( $places ) ) {
					$log[]    = sprintf( '%s: a call right after another — left out', $role );
					// (Its words are not said: the page's next section may say them.)
					Layouts::said_back( $page_k, $said );
					$places[] = array( 'place' => $place, 'role' => $role, 'source' => '', 'home' => 0, 'n' => $shuffle, 'ops' => array(), 'locked' => false );
					continue;
				}
				if ( $made !== null ) {
					$block = $made['block'];
					if ( isset( $block['attrs']['anchor'] ) && str_contains( implode( '', array_map( 'serialize_block', $sections ) ), 'id="' . esc_attr( (string) $block['attrs']['anchor'] ) . '"' ) ) {
						// An anchor the page has already is not taken twice.
						Block_Tree::strip_anchors( $block );
					}
					$lib_used[ $made['id'] ] = true;
					$made_roles[ $role ] = ( $made_roles[ $role ] ?? 0 ) + 1;
					$ops[]                   = array( 'lib:' . $made['id'] );
					$sections[]              = $block;
					$places[]                = array( 'place' => $place, 'role' => $role, 'source' => 'library', 'home' => 0, 'n' => $held ? (int) $lock['n'] : $shuffle, 'ops' => array( 'lib:' . $made['id'] ), 'label' => $made['label'], 'locked' => $held, 'calls' => $role === 'cta' || self::calls( $block ) );
					$log[]                   = sprintf( '%s ← the library: %s', $role, $made['id'] );
					$prev                    = -1;
					continue;
				}
				if ( $why !== '' && ( $held || $none !== '' || ! empty( $lib['team'] ) ) ) {
					$log[] = sprintf( '%s: the library has nothing for it (%s)', $role, $why );
				}
			}
			if ( $none !== '' ) {
				$log[]    = sprintf( '%s: %s — left out', $role, $none );
				$places[] = array( 'place' => $place, 'role' => $role, 'source' => '', 'home' => 0, 'n' => $shuffle, 'ops' => array(), 'locked' => false );
				continue;
			}
			// The one used least so far, a section of the role itself before a stand-in; among equals, a turn the seed decides.
			$cost = static fn( $i ) => ( $used[ $i ] ?? 0 ) * 10 + $cand[ $i ];
			$low  = min( array_map( $cost, array_keys( $cand ) ) );
			$least = array_values( array_filter( array_keys( $cand ), static fn( $i ) => $cost( $i ) === $low ) );
			// Of equals, the one that talks about what the page is about (a page for water damage takes the section that says water).
			if ( count( $least ) > 1 && $topic !== array() ) {
				$near = array_map( static fn( $i ) => self::affinity( $library[ $i ]['block'], $topic ), $least );
				$best = max( $near );
				if ( $best > 0 ) {
					$least = array_values( array_intersect_key( $least, array_filter( $near, static fn( $n ) => $n === $best ) ) );
				}
			}
			$pick  = $least[ (int) ( sprintf( '%u', crc32( $seed . '|' . $role . '|' . $place ) ) % count( $least ) ) ];
			$prev  = $pick;
			$component = $library[ $pick ];
			$block     = $component['block'];
			if ( ( $used[ $pick ] ?? 0 ) > 0 ) {
				// Two of the same section on a page: the second does not repeat the first one's anchor.
				Block_Tree::strip_anchors( $block );
			}
			$used[ $pick ] = ( $used[ $pick ] ?? 0 ) + 1;
			// The section, shown another way from what the Home's other pages have (the cards that list pages are filled below).
			$done = array();
			if ( $role !== 'related' && isset( $vary['pool'] ) ) {
				$ctx = array(
					'seed'       => ( $forced ? $seed_of( (int) $lock['n'] ) : $seed ) . '|' . $place . '|' . $pick,
					'positional' => $vary['positional'] ?? null,
					'pool'       => $vary['pool'],
					'used'       => $pictures,
					'index'      => $pick,
					'role'       => (string) $role,
				);
				if ( $forced && isset( $lock['image'] ) ) {
					$ctx['image'] = (int) $lock['image'];
				}
				$v        = Section_Variants::apply( array_merge( $component, array( 'block' => $block ) ), $ctx );
				$block    = $v['block'];
				$done     = $v['ops'];
				$pictures = array_merge( $pictures, $v['images'] );
			}
			if ( $role === 'hero' ) {
				self::title_hero( $block, $item['title'] );
				// A service page opens with what the Home says about that service (the words of its card), not with the Home's line about everything.
				if ( $item['type'] === 'service' && self::lead_hero( $block, (string) ( $vary['kit']['texts'][ mb_strtolower( $item['title'] ) ] ?? '' ) ) ) {
					$done[] = 'lead:service';
				}
			}
			$ops[] = $done;
			if ( $role === 'related' && $siblings !== array() ) {
				$block = self::fill_related( $block, $component, $siblings, $item['title'], (array) ( $vary['kit']['texts'] ?? array() ) );
			}
			$sections[] = $block;
			// What the Home's section says is said on the page: the library's sections after it do not say it again.
			if ( $lib !== null && ! empty( $lib['team'] ) ) {
				Layouts::hear( array( 'title' => (string) ( $item['title'] ?? '' ), 'home' => $lib['home'] ?? '', 'kind' => (string) ( $item['type'] ?? '' ) ), $block );
			}
			$places[]   = array( 'place' => $place, 'role' => $role, 'source' => 'home', 'home' => $pick + 1, 'n' => $forced ? (int) $lock['n'] : $shuffle, 'ops' => $done, 'locked' => $forced, 'calls' => $role === 'cta' || self::calls( $block ) );
			$made_roles[ $role ] = ( $made_roles[ $role ] ?? 0 ) + 1;
			if ( $home_cta ) {
				$home_cta_used = true;
			}
			$log[]      = sprintf( '%s ← Home section %d (%s)%s', $role, $pick + 1, $component['kind'], $done === array() ? '' : ' — ' . implode( ', ', $done ) );
		}

		return array(
			'sections' => $sections,
			'log'      => $log,
			'ops'      => $ops,
			'places'   => $places,
		);
	}

	/**
	 * Where the closing questions and call to action of a recipe begin: the place for the list of the site's other pages.
	 *
	 * @param array<int, string> $recipe
	 */
	private static function before_tail( array $recipe ): int {
		$at = count( $recipe );
		while ( $at > 1 && in_array( $recipe[ $at - 1 ], array( 'faq', 'cta' ), true ) ) {
			--$at;
		}

		return $at;
	}

	/**
	 * What the team's library sections are filled with for one page: the Home's facts, and the pages of the site this page may list or
	 * link — its places (the pages for them, else the places the Home names), its services, and the page to ask on.
	 *
	 * @param array<string, mixed>                                        $facts The run's (Block_Library::facts()).
	 * @param array<string, string>                                       $item  arranged().
	 * @param array<string, array{title:string, url:string, type:string}> $links All the pages made together, by key.
	 * @return array<string, mixed>
	 */
	private static function library_facts( array $facts, array $item, string $key, array $links ): array {
		$of = static function ( string $type ) use ( $links, $key ): array {
			$rows = array();
			foreach ( $links as $k => $l ) {
				if ( $k !== $key && $l['type'] === $type ) {
					$rows[] = array(
						'title' => (string) $l['title'],
						'url'   => (string) $l['url'],
					);
				}
			}

			return $rows;
		};
		$places = $of( 'location' );
		if ( $places === array() ) {
			// There is no page for a place: the places the Home names are listed, and are not links.
			$places = array_map( static fn( $t ) => array( 'title' => (string) $t, 'url' => '' ), (array) ( $facts['places_home'] ?? array() ) );
		}
		$contact = '';
		foreach ( $of( 'contact' ) as $row ) {
			$contact = $contact !== '' ? $contact : $row['url'];
		}

		return array_merge(
			$facts,
			array(
				'title'       => (string) $item['title'],
				'kind'        => (string) $item['type'],
				'places'      => $places,
				'services'    => $of( 'service' ),
				// The contact page of this run, else one an earlier run made; the contact page itself has none to ask on.
				'contact_url' => $item['type'] === 'contact' ? '' : ( $contact !== '' ? $contact : (string) ( $facts['contact_was'] ?? '' ) ),
			)
		);
	}

	/** The address of a page of a kind this made for the design before (the first one), or an empty string. */
	private static function page_url_of( int $home, string $type ): string {
		$found = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'     => self::META,
						'value'   => $type . '|',
						'compare' => 'LIKE',
					),
					array(
						'key'   => Page_Scope::META,
						'value' => (string) $home,
					),
				),
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);

		return $found !== array() ? (string) get_permalink( (int) $found[0] ) : '';
	}

	/**
	 * Whether the last place a page shows something in is a call: a call to action, or a section that is one (calls()).
	 *
	 * @param array<int, array<string, mixed>> $places
	 */
	private static function last_calls( array $places ): bool {
		for ( $i = count( $places ) - 1; $i >= 0; $i-- ) {
			if ( (string) ( $places[ $i ]['source'] ?? '' ) !== '' ) {
				return ! empty( $places[ $i ]['calls'] ) || (string) ( $places[ $i ]['role'] ?? '' ) === 'cta';
			}
		}

		return false;
	}

	/**
	 * Whether a section is a call: it rings the company (one or two `tel:` links) and says little else (fewer than 45 words) — a band of phone
	 * links and a line, whatever its role.
	 *
	 * @param array<string, mixed> $block
	 */
	private static function calls( array $block ): bool {
		$html = serialize_block( $block );

		// (A grid of cards that each lead to the phone is a list, not a call: a call has one or two of them.)
		$tel = substr_count( $html, 'href="tel:' );

		return $tel >= 1 && $tel <= 2 && str_word_count( wp_strip_all_tags( (string) preg_replace( '/<!--.*?-->/s', '', $html ) ) ) < 45 && preg_match( '/<h1\b/i', $html ) !== 1;
	}

	/**
	 * The pages a page links to as "related", and what the list is called: the other services (a short list is made up to a row with
	 * the page that lists the rest and the About page), the places for the page that lists them; each with the words the Home has
	 * for a card of that title.
	 *
	 * @param array<string, array{title:string, url:string, type:string}> $links All the pages made together, by key.
	 * @param array<string, string>                                       $texts The Home's card texts by title (Home_Kit).
	 * @return array{rows:array<int, array{title:string, text:string, url:string}>, heading:string}
	 */
	private static function related_rows( string $key, array $links, array $texts ): array {
		$type = (string) ( $links[ $key ]['type'] ?? '' );
		$of   = static fn( string $t ): array => array_values( array_filter( $links, static fn( $l, $k ) => $k !== $key && $l['type'] === $t, ARRAY_FILTER_USE_BOTH ) );
		if ( $type === 'areas' ) {
			$pages   = $of( 'location' );
			$heading = __( 'Where we work', 'dx-ui' );
		} else {
			$pages = $of( 'service' );
			if ( $type !== 'services' ) {
				foreach ( array( 'services', 'about' ) as $t ) {
					if ( count( $pages ) < 3 ) {
						$pages = array_merge( $pages, $of( $t ) );
					}
				}
			}
			$heading = $type === 'service' ? __( 'Our other services', 'dx-ui' ) : __( 'Our services', 'dx-ui' );
		}
		$rows = array();
		foreach ( $pages as $p ) {
			$rows[] = array(
				'title' => $p['title'],
				'text'  => (string) ( $texts[ mb_strtolower( $p['title'] ) ] ?? '' ),
				'url'   => $p['url'],
			);
		}

		return array(
			'rows'    => $rows,
			'heading' => $heading,
			// The page that lists the services, or the places, lists all of them.
			'list'    => in_array( $type, array( 'services', 'areas' ), true ),
		);
	}

	/**
	 * The words a page is about: the words of its title that name something (not "restoration", "services").
	 *
	 * @return array<int, string>
	 */
	private static function topic( string $title ): array {
		$skip = array( 'restoration', 'service', 'services', 'about', 'contact', 'frequently', 'asked', 'questions', 'testimonials', 'with', 'from', 'your', 'the', 'and' );
		$out  = array();
		foreach ( (array) preg_split( '/[^\p{L}]+/u', mb_strtolower( $title ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			if ( mb_strlen( (string) $w ) >= 4 && ! in_array( $w, $skip, true ) ) {
				$out[] = (string) $w;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * How much a section says about the topic: how many times its words are the topic's.
	 *
	 * @param array<string, mixed> $block
	 * @param array<int, string>   $topic
	 */
	private static function affinity( array $block, array $topic ): int {
		$text = mb_strtolower( wp_strip_all_tags( serialize_block( $block ) ) );
		$n    = 0;
		foreach ( $topic as $w ) {
			$n += substr_count( $text, $w );
		}

		return $n;
	}

	/**
	 * The words under the hero's heading (its lead) said by what the Home says about the service the page is for. Only a lead that is
	 * a sentence or more is replaced, and only by words of the Home's.
	 *
	 * @param array<string, mixed> $block
	 */
	private static function lead_hero( array &$block, string $words ): bool {
		if ( mb_strlen( $words ) < 24 ) {
			return false;
		}
		try {
			$now   = Section_Library::analyze( $block, 0 );
			$panel = $now['panels'][0] ?? null;
			if ( $panel === null || empty( $panel['texts'] ) ) {
				return false;
			}
			$path = array_map( 'intval', (array) $panel['texts'][0] );
			$lead = &Block_Tree::at( $block, $path );
			if ( mb_strlen( Block_Tree::own_text( $lead ) ) < 40 ) {
				return false;
			}
			Block_Tree::set_content( $lead, esc_html( $words ) );
		} catch ( \Throwable $e ) {
			return false;
		}

		return true;
	}

	/** The page's own title in the hero's heading. */
	private static function title_hero( array &$block, string $title ): void {
		$found = false;
		$walk  = static function ( array &$b ) use ( &$walk, &$found, $title ): void {
			if ( $found ) {
				return;
			}
			if ( ( $b['blockName'] ?? '' ) === 'core/heading' && (int) ( $b['attrs']['level'] ?? 2 ) <= 2 ) {
				Block_Tree::set_content( $b, esc_html( $title ) );
				$found = true;

				return;
			}
			foreach ( $b['innerBlocks'] as &$child ) {
				$walk( $child );
			}
		};
		$walk( $block );
	}

	/**
	 * The cards that list other pages, listing this site's services: each card's heading and link are a service's.
	 * A card without a service to show is taken out (two stay at least); the rest of the card is the Home's.
	 *
	 * @param array<string, mixed>                                  $block
	 * @param array<string, mixed>                                  $component
	 * @param array<int, array{title:string, url:string, type:string}> $siblings
	 * @return array<string, mixed>
	 */
	private static function fill_related( array $block, array $component, array $siblings, string $this_title, array $texts = array() ): array {
		$rep = null;
		foreach ( (array) $component['repeats'] as $r ) {
			if ( count( (array) $r['items'] ) >= 3 && ( $r['kind'] ?? '' ) === 'card' ) {
				$rep = $r;
				break;
			}
		}
		if ( $rep === null ) {
			return $block;
		}
		$siblings = array_values( array_filter( $siblings, static fn( $s ) => mb_strtolower( $s['title'] ) !== mb_strtolower( $this_title ) ) );
		if ( count( $siblings ) < 2 ) {
			return $block;
		}
		$items = array_values( (array) $rep['items'] );
		$keep  = min( count( $items ), count( $siblings ) );
		$slots = (array) ( $rep['shape']['slots'] ?? array() );
		$root_type = (string) ( $rep['shape']['root'] ?? '' );
		// A card with a picture of its own cannot be given another page's title and keep the picture: it is left as the Home has it
		// (the menu points a card at the page of its heading).
		foreach ( $slots as $slot ) {
			if ( $slot['type'] === 'image' && empty( $slot['decor'] ) ) {
				return $block;
			}
		}

		// Fill first, then take out the cards left over (the later ones, so the paths stay right).
		for ( $k = 0; $k < $keep; $k++ ) {
			$path = array_merge( (array) $rep['path'], array( (int) $items[ $k ] ) );
			$item = &Block_Tree::at( $block, $path );
			if ( in_array( $root_type, array( 'card', 'link' ), true ) ) {
				Block_Tree::set_link( $item, $siblings[ $k ]['url'] );
			}
			$titled = false;
			$texted = false;
			$gone   = array();
			foreach ( $slots as $slot ) {
				$target = &Block_Tree::at( $item, (array) $slot['path'] );
				if ( $slot['type'] === 'link' && ! in_array( $root_type, array( 'card' ), true ) ) {
					Block_Tree::set_link( $target, $siblings[ $k ]['url'] );
				}
				if ( $slot['type'] === 'heading' && ! $titled ) {
					Block_Tree::set_content( $target, esc_html( $siblings[ $k ]['title'] ) );
					$titled = true;
				}
				// The words under the title are the Home's for a card of that title; another card's words are not left under it.
				if ( $slot['type'] === 'text' && empty( $slot['decor'] ) && ! $texted ) {
					$words  = (string) ( $texts[ mb_strtolower( $siblings[ $k ]['title'] ) ] ?? '' );
					$texted = true;
					if ( $words !== '' ) {
						Block_Tree::set_content( $target, esc_html( $words ) );
					} else {
						$gone[] = array_map( 'intval', (array) $slot['path'] );
					}
				}
				unset( $target );
			}
			rsort( $gone );
			foreach ( $gone as $p ) {
				Block_Tree::remove( $item, $p );
			}
			unset( $item );
		}
		if ( $keep < count( $items ) ) {
			$parent = &Block_Tree::at( $block, (array) $rep['path'] );
			for ( $k = count( $items ) - 1; $k >= max( 2, $keep ); $k-- ) {
				Block_Tree::drop( $parent, (int) $items[ $k ] );
			}
			unset( $parent );
		}

		return $block;
	}

	/**
	 * The headings of the items of a repeated group.
	 *
	 * @param array<string, mixed> $block
	 * @param array<string, mixed> $rep
	 * @return array<int, string>
	 */
	public static function item_titles( array $block, array $rep ): array {
		$out   = array();
		$slots = (array) ( $rep['shape']['slots'] ?? array() );
		foreach ( (array) $rep['items'] as $index ) {
			$item = Block_Tree::at( $block, array_merge( (array) $rep['path'], array( (int) $index ) ) );
			foreach ( $slots as $slot ) {
				if ( $slot['type'] !== 'heading' ) {
					continue;
				}
				$target = Block_Tree::at( $item, (array) $slot['path'] );
				$out[]  = trim( html_entity_decode( wp_strip_all_tags( Block_Tree::own_text( $target ) ), ENT_QUOTES, 'UTF-8' ) );
				break;
			}
		}

		return $out;
	}

	/* ------------------------------------------------------------------- pages */

	/**
	 * @param array<int, array<string, mixed>> $wanted As a request carries them (not to be trusted): type, title, and what a person gave — the address, the menu item, the shuffle, the locks, the places.
	 * @return array<int, array{type:string, title:string, slug:string}>
	 */
	private static function clean_wanted( array $wanted ): array {
		$out  = array();
		$seen = array();
		foreach ( $wanted as $w ) {
			$type  = (string) ( $w['type'] ?? '' );
			$title = trim( sanitize_text_field( (string) ( $w['title'] ?? '' ) ) );
			if ( ! isset( self::KINDS[ $type ] ) ) {
				continue;
			}
			if ( $title === '' ) {
				$title = self::KINDS[ $type ]['title'];
			}
			// The address a menu gave the page: the page is made there, and its last word is what it is called in the address.
			$path = self::clean_path( (string) ( $w['path'] ?? '' ) );
			$name = $path !== '' ? (string) basename( trim( $path, '/' ) ) : sanitize_title( $title );
			$slug = $name;
			$key  = $type . '|' . $slug;
			if ( $title === '' || $slug === '' ) {
				continue;
			}
			if ( isset( $seen[ $key ] ) ) {
				// The same address twice is one page; two addresses that end the same way are two pages, told apart by the whole address.
				if ( $path === '' || $seen[ $key ] === $path ) {
					continue;
				}
				$slug = trim( (string) preg_replace( '#/+#', '-', trim( $path, '/' ) ), '-' );
				$key  = $type . '|' . $slug;
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
			}
			$seen[ $key ] = $path;
			$row          = array(
				'type'  => $type,
				'title' => $title,
				'slug'  => $slug,
				'name'  => $name,
			);
			if ( $path !== '' ) {
				$row['path']        = $path;
				$row['parent_path'] = Menu_Pages::parent_of( $path );
			}
			if ( ! empty( $w['item'] ) ) {
				$row['item'] = (int) $w['item'];
			}
			// What a person arranged (shuffled, locked) is carried only when the request has it.
			if ( isset( $w['shuffle'] ) ) {
				$row['shuffle'] = max( 0, min( 999, (int) $w['shuffle'] ) );
			}
			if ( isset( $w['recipe'] ) ) {
				$row['recipe'] = max( 0, min( 999, (int) $w['recipe'] ) );
			}
			if ( isset( $w['locks'] ) && is_array( $w['locks'] ) ) {
				$row['locks'] = self::clean_locks( $w['locks'] );
			}
			// The places in the order a person gave them (moved, taken out, added), when they arranged the page by hand.
			if ( isset( $w['roles'] ) && is_array( $w['roles'] ) ) {
				$row['roles'] = self::clean_roles( $w['roles'] );
			}
			$out[] = $row;
		}
		// A page of a kind a site has one of, at the address a menu gave it, is the page: the same kind asked for without an address is not a second one.
		$placed = array();
		foreach ( $out as $r ) {
			if ( isset( $r['path'] ) && in_array( $r['type'], self::ONCE, true ) ) {
				$placed[ $r['type'] ] = true;
			}
		}

		return array_values( array_filter( $out, static fn( $r ) => isset( $r['path'] ) || ! isset( $placed[ $r['type'] ] ) ) );
	}

	/**
	 * The address of a wanted page as it is kept: '/service/water-damage/', one word at a time, or '' when there is none (a page then sits where
	 * its kind says, and is called after its title).
	 */
	public static function clean_path( string $path ): string {
		$words = array();
		foreach ( explode( '/', (string) wp_parse_url( trim( $path ), PHP_URL_PATH ) ) as $word ) {
			$word = sanitize_title( $word );
			if ( $word !== '' ) {
				$words[] = $word;
			}
		}

		return $words === array() || count( $words ) > 4 ? '' : '/' . implode( '/', $words ) . '/';
	}

	/** The page at an address like /service/water-damage/ (any status but the trash), or 0. */
	public static function page_at( string $path ): int {
		$path = trim( $path, '/' );
		if ( $path === '' ) {
			return 0;
		}
		$page = get_page_by_path( $path, OBJECT, 'page' );

		return $page instanceof \WP_Post && $page->post_status !== 'trash' ? (int) $page->ID : 0;
	}

	/** The page at an address, when it is one this design's panel made. */
	public static function team_page_at( int $home, string $path ): int {
		$id = self::page_at( $path );
		if ( $id < 1 || (string) get_post_meta( $id, self::META, true ) === '' || (int) get_post_meta( $id, Page_Scope::META, true ) !== $home || self::taken( $id ) ) {
			return 0;
		}

		return $id;
	}

	/** Where a wanted page goes in the order pages are made in: the pages that list others, then each address after the one above it, then the rest. */
	private static function rank( array $item ): int {
		if ( isset( $item['path'] ) ) {
			return 10 + substr_count( trim( (string) $item['path'], '/' ), '/' );
		}

		return in_array( $item['type'], array( 'services', 'areas' ), true ) ? 0 : 20;
	}

	/** The page this design already has for a kind and slug — or, when the request gave an address, one this design made at it — or 0. */
	private static function existing( int $home, string $type, string $slug, string $path = '' ): int {
		$found = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => array( 'publish', 'draft', 'private', 'pending' ),
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'   => self::META,
						'value' => $type . '|' . $slug,
					),
					array(
						'key'   => Page_Scope::META,
						'value' => (string) $home,
					),
				),
				'fields'         => 'ids',
				'posts_per_page' => 5,
				'no_found_rows'  => true,
			)
		);
		foreach ( $found as $id ) {
			// A page an import has taken since (its key is not ours) is that design's now: not to be written over.
			if ( ! self::taken( (int) $id ) ) {
				return (int) $id;
			}
		}

		// Not by the key it was made with: a page this design's panel made sits at the address, so it is that page (the address is what it is).
		return $path !== '' ? self::team_page_at( $home, $path ) : 0;
	}

	/** The key of a page made here. */
	public static function page_key( int $home, string $type, string $slug ): string {
		return 'team#' . $home . '#' . $type . '|' . $slug;
	}

	/** Whether a page carries the key of an import (an archive's), not of a page made here. */
	public static function taken( int $id ): bool {
		$key = (string) get_post_meta( $id, self::KEY_META, true );

		return $key !== '' && ! str_starts_with( $key, 'team#' );
	}

	/**
	 * Put the key on the pages made before it existed, and take the team marker off a page an import took (it is that
	 * design's page, and its marker would let this write over it). Once per version; a few hundred pages at most.
	 */
	public static function upgrade(): void {
		if ( (string) get_option( self::KEYS_DONE, '' ) === '1' || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::claim();
		update_option( self::KEYS_DONE, '1', false );
	}

	/**
	 * @return array{keyed:int, released:int}
	 */
	public static function claim(): array {
		$out = array( 'keyed' => 0, 'released' => 0 );
		$ids = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => array( 'publish', 'draft', 'private', 'pending' ),
				'meta_key'       => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'fields'         => 'ids',
				'posts_per_page' => 2000,
				'no_found_rows'  => true,
			)
		);
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( self::taken( $id ) ) {
				delete_post_meta( $id, self::META );
				delete_post_meta( $id, self::HASH );
				++$out['released'];
				continue;
			}
			$home = (int) get_post_meta( $id, Page_Scope::META, true );
			if ( (string) get_post_meta( $id, self::KEY_META, true ) === '' && $home > 0 ) {
				[ $type, $slug ] = array_pad( explode( '|', (string) get_post_meta( $id, self::META, true ), 2 ), 2, '' );
				update_post_meta( $id, self::KEY_META, self::page_key( $home, $type, $slug ) );
				++$out['keyed'];
			}
		}

		return $out;
	}

	/** Whether a person edited the page after this wrote it. A page a run did not finish is not edited: it is finished (unfinished()). */
	private static function edited( int $id ): bool {
		if ( self::unfinished( $id ) ) {
			return false;
		}
		$hash = (string) get_post_meta( $id, self::HASH, true );

		return $hash === '' || md5( (string) get_post_field( 'post_content', $id ) ) !== $hash;
	}

	/**
	 * Whether a run made the page and stopped before it was done (its request was ended: a time limit, the server's): a page still
	 * empty that nothing was written to — as a run before this one left it, published — or a draft still waiting for its run, as
	 * written (PENDING). A page a person emptied or wrote in is not: what this wrote has its hash, and the person's page differs.
	 */
	private static function unfinished( int $id ): bool {
		$hash    = (string) get_post_meta( $id, self::HASH, true );
		$content = (string) get_post_field( 'post_content', $id );
		if ( $hash === '' ) {
			return $content === '';
		}

		return (string) get_post_meta( $id, self::PENDING, true ) !== '' && md5( $content ) === $hash;
	}

	/**
	 * The run is done with its pages: every draft it made, or finished, becomes what a new page is — published, or what
	 * `dx_ui_new_page_status` says (a draft while a person reviews the site, Network\Site_Review) — dated now, as WordPress dates a
	 * draft it publishes. Only the status changes: the content is the design's markup as written (wp_update_post() would run KSES),
	 * and no revision is kept of it, as none is of a page this writes.
	 */
	private static function settle( int $home ): void {
		global $wpdb;
		/** This filter is documented in src/Structures/Site_From_Menu.php */
		$status = (string) apply_filters( 'dx_ui_new_page_status', 'publish', $home );
		$revise = has_action( 'wp_after_insert_post', 'wp_save_post_revision_on_insert' );
		if ( false !== $revise ) {
			remove_action( 'wp_after_insert_post', 'wp_save_post_revision_on_insert', $revise );
		}
		try {
			foreach ( array_keys( self::$drafts ) as $id ) {
				$post = get_post( $id );
				if ( ! $post instanceof \WP_Post || $post->post_status !== 'draft' ) {
					continue;
				}
				if ( $status !== 'draft' ) {
					$now = current_time( 'mysql' );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the date only, past KSES (see above).
					$wpdb->update( $wpdb->posts, array( 'post_date' => $now, 'post_date_gmt' => get_gmt_from_date( $now ) ), array( 'ID' => $id ) );
					clean_post_cache( $id );
					if ( $status === 'publish' ) {
						wp_publish_post( $id );
					} else {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the status only, past KSES (see above).
						$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $id ) );
						clean_post_cache( $id );
						$post = get_post( $id );
						if ( $post instanceof \WP_Post ) {
							wp_transition_post_status( $status, 'draft', $post );
						}
					}
				}
				delete_post_meta( $id, self::PENDING );
			}
		} finally {
			if ( false !== $revise ) {
				add_action( 'wp_after_insert_post', 'wp_save_post_revision_on_insert', $revise, 3 );
			}
		}
	}

	/**
	 * A page with nothing in it yet, so its address exists.
	 *
	 * @param array{type:string, title:string, slug:string}         $item
	 * @param array<int, array{type:string, title:string, slug:string}> $all
	 * @return int|\WP_Error
	 */
	private static function shell( int $home, array $item, array $all ) {
		$parent = 0;
		// A service sits under the page that lists the services, a place under the page that lists the places.
		$list = array(
			'service'  => 'services',
			'location' => 'areas',
		)[ $item['type'] ] ?? '';
		if ( isset( $item['path'] ) ) {
			// An address says where the page sits: under the page at the address above it, or at the top.
			$list = '';
			if ( (string) ( $item['parent_path'] ?? '' ) !== '' ) {
				$parent = self::page_at( (string) $item['parent_path'] );
				if ( $parent < 1 ) {
					return new \WP_Error(
						'dx_ui_team_parent',
						/* translators: %s: the address of the page above. */
						sprintf( __( 'The page at %s, which this one sits under, is not there.', 'dx-ui' ), (string) $item['parent_path'] ),
						array( 'status' => 422 )
					);
				}
			}
		}
		if ( $list !== '' ) {
			foreach ( $all as $other ) {
				if ( $other['type'] === $list ) {
					$parent = self::existing( $home, $other['type'], $other['slug'], (string) ( $other['path'] ?? '' ) );
					break;
				}
			}
		}
		// A draft until the run is done (settle()): a run that stops leaves nothing empty out. WordPress gives a draft the slug it
		// asks for, taken or not, so it asks for the one it will have once it is out: the address its links carry is the one it gets.
		$name = (string) ( $item['name'] ?? $item['slug'] );
		$slug = sanitize_title( $name );
		$slug = $slug !== '' ? $slug : sanitize_title( (string) $item['title'] );
		$id   = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => wp_slash( $item['title'] ),
				'post_name'    => $slug !== '' ? wp_unique_post_slug( $slug, 0, 'publish', 'page', $parent ) : $name,
				'post_parent'  => $parent,
				'post_content' => '',
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_post_meta( (int) $id, self::META, $item['type'] . '|' . $item['slug'] );
		update_post_meta( (int) $id, self::KEY_META, self::page_key( $home, $item['type'], $item['slug'] ) );
		update_post_meta( (int) $id, Page_Scope::META, $home );
		update_post_meta( (int) $id, self::PENDING, '1' );
		self::$drafts[ (int) $id ] = true;

		return (int) $id;
	}

	/**
	 * The page's markup: its sections in the Home's frame (Page_Frame), the way a page the importer makes has them. An error when
	 * it does not parse back to the same blocks; then nothing is written (write() puts it on the page).
	 *
	 * @param array<int, array<string, mixed>> $sections
	 * @return string|\WP_Error
	 */
	private static function page_markup( int $home, array $sections ) {
		// The Home's header and footer when it keeps them in its own content (a page written as one group, a classic theme):
		// the page carries its own copy, as a page the importer makes does, so the rules for their blocks are written for it.
		// A template part or the site's header block is added around the page when it is shown.
		$chrome = Section_Library::chrome_markup( $home );
		$embed  = static fn( string $m ): bool => $m !== '' && ! str_contains( $m, '<!-- wp:template-part' ) && ! str_contains( $m, '<!-- wp:dx-ui/site-' );
		$blocks = static fn( string $m ): array => array_values( array_filter( parse_blocks( $m ), static fn( $b ) => ! empty( $b['blockName'] ) ) );
		// What the Home has fixed over the page (a call bar for phones) is on this page too, after its sections, as on the Home.
		$sections = array_merge( $sections, Section_Library::floating( $home ) );
		$markup = Block_Tree::serialize_checked( Page_Frame::build( $home, $embed( $chrome['header'] ) ? $blocks( $chrome['header'] ) : array(), $sections, $embed( $chrome['footer'] ) ? $blocks( $chrome['footer'] ) : array() ) );

		return is_wp_error( $markup ) ? $markup : trim( $markup );
	}

	/** Put the page's markup (page_markup()) on it, with the Home's scope, styles, scripts and fonts. */
	private static function write( int $id, int $home, string $markup ): void {
		global $wpdb;
		// The design's own markup is written as it is: wp_update_post() would run KSES for someone without unfiltered HTML.
		$wpdb->update( $wpdb->posts, array( 'post_content' => $markup ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		clean_post_cache( $id );
		// Written straight to the row: the rules cached for the page are for the content it had.
		\DX_UI\Blocks\Style_Rules::forget( $id );
		update_post_meta( $id, self::HASH, md5( $markup ) );
		update_post_meta( $id, '_wp_page_template', Blank_Template::default_slug() );
		update_post_meta( $id, '_dx_ui_generated_page', '1' );
		update_post_meta( $id, Page_Scope::META, $home );
		foreach ( array(
			'_dx_ui_css_url',
			'_dx_ui_js_url',
			'_dx_ui_font_urls',
			'_dx_ui_wrapper_class',
			'_dx_ui_static_html',
			\DX_UI\Compiler\Design_Tokens::META,
			\DX_UI\Chrome\Page_Chrome::PART_KEY_META,
			\DX_UI\Chrome\Page_Chrome::MODE_META,
		) as $key ) {
			$value = get_post_meta( $home, $key, true );
			if ( $value === '' || $value === array() || $value === false ) {
				delete_post_meta( $id, $key );
			} else {
				update_post_meta( $id, $key, $value );
			}
		}
	}
}
