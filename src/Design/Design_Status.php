<?php
/**
 * Where a design is, in one record: the facts the Designs list and a design's page show as chips, and what to do next.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Design;

use DX_UI\Blocks\Interactivity;
use DX_UI\Blocks\Native\Native_Blocks;
use DX_UI\Content\Content_Types;
use DX_UI\Pages\Menu_Pages;
use DX_UI\Pages\Team_Pages;
use DX_UI\Structures\Page_Scope;
use DX_UI\Structures\Structure_Repository;
use DX_UI\Theme\Theme_Binding;
use DX_UI\Theme\Theme_Fonts;
use DX_UI\Theme\Theme_Palette;
use DX_UI\Transfer\Transfer_Admin;
use DX_UI\Verification\Import_Audit;

/**
 * The status is read, never stored: each fact comes from the record that owns it (the native pass, the theme binding, the
 * theme fonts, the design's document, the pages of the design, the Interactivity setting), so a panel that changes one of
 * them changes the status with it. The one record of its own is the time a design's package was last downloaded
 * (EXPORTED_META on its Home), written where the file leaves (the admin download, the REST export, the CLI).
 *
 * The vocabulary is the panel's one glossary (docs/PLAN-ADMIN-UX.md, section 7): imported (when, by which version),
 * native (applied or not), colours (follow or keep), fonts (theme or own), interactivity (the site's setting and the
 * design's states), exported (when). next() turns the same facts into at most three things to do, each naming the tab
 * where it is done.
 */
final class Design_Status {

	/** On a design's Home: when its package was last downloaded (a Unix time). */
	public const EXPORTED_META = '_dx_ui_exported_at';

	/** The keys of()'s answer always has, so a screen can rely on them. */
	public const KEYS = array( 'document', 'source', 'archive', 'imported_at', 'built_with', 'sections', 'native', 'colours', 'palette', 'fonts', 'fonts_managed', 'states', 'interactivity', 'exported_at', 'pages', 'team_pages', 'site_pages', 'checked_pages', 'check_pages', 'check_findings', 'home', 'edit', 'export' );

	/** The suggestions next() can make, in the order they are made. */
	public const NEXT = array( 'checks', 'document', 'native', 'colours', 'fonts', 'menu-pages', 'export' );

	/**
	 * Where a design is.
	 *
	 * @param int  $home  The design's Home page id.
	 * @param bool $items With the pages of the design listed (the design's page), or their counts alone (the list of designs).
	 * @return array<string, mixed>
	 */
	public static function of( int $home, bool $items = false ): array {
		$doc    = Document_Store::load( $home );
		$pages  = self::pages( $home, $items );
		$source = $doc !== null && is_array( $doc->get( 'source' ) ) ? $doc->get( 'source' ) : array();
		$built  = $doc !== null && is_array( $doc->get( 'built' ) ) ? $doc->get( 'built' ) : array();
		$states = 0;
		foreach ( $doc !== null && is_array( $doc->get( 'behaviours' ) ) ? $doc->get( 'behaviours' ) : array() as $b ) {
			if ( is_array( $b ) && ( $b['kind'] ?? '' ) === 'state' ) {
				++$states;
			}
		}
		$exported = (int) get_post_meta( $home, self::EXPORTED_META, true );
		$checked  = array_values( array_filter( array_map( static fn( array $p ) => $p['checks'], $pages ) ) );
		$out      = array(
			'document'      => $doc !== null,
			'source'        => (string) ( $source['kind'] ?? '' ),
			'archive'       => (string) get_post_meta( $home, '_dx_ui_source_zip', true ),
			'imported_at'   => self::imported_at( $home ),
			'built_with'    => (string) ( $built['plugin'] ?? '' ),
			'sections'      => $doc !== null ? (int) ( $doc->summary()['sections'] ?? 0 ) : 0,
			'native'        => Native_Blocks::applied( $home ),
			'colours'       => Theme_Binding::follows( $home ) ? 'follow' : 'keep',
			'palette'       => (bool) Theme_Palette::current()['has_palette'],
			'fonts'         => Theme_Fonts::managed() ? ( Theme_Fonts::follows( $home ) ? 'theme' : 'own' ) : 'none',
			'fonts_managed' => Theme_Fonts::managed(),
			'states'        => $states,
			'interactivity' => Interactivity::enabled(),
			'exported_at'   => $exported > 0 ? gmdate( 'c', $exported ) : '',
			'pages'         => count( $pages ),
			'team_pages'    => count( array_filter( $pages, static fn( array $p ): bool => $p['kind'] === 'team' ) ),
			'site_pages'    => count( array_filter( $pages, static fn( array $p ): bool => $p['kind'] === 'site' ) ),
			// What the import checks found (checks()): the pages they checked, those with something to fix, and how many problems.
			'checked_pages' => count( $checked ),
			'check_pages'   => count( array_filter( $checked, static fn( array $c ): bool => $c['found'] > 0 ) ),
			'check_findings' => array_sum( array_column( $checked, 'found' ) ),
			'home'          => (string) get_permalink( $home ),
			'edit'          => (string) get_edit_post_link( $home, 'raw' ),
			'export'        => Transfer_Admin::allowed() ? Transfer_Admin::export_url( $home ) : '',
		);
		if ( $items ) {
			$out['items']       = $pages;
			$out['conversions']    = self::conversions( $home );
			$out['snapshots_kept'] = Structure_Repository::snapshots_kept( $home );
		}

		return $out;
	}

	/**
	 * The conversion snapshots of a design's Home, newest first: every import keeps one, and the newest
	 * Structure_Repository::SNAPSHOTS_KEPT are kept (Structure_Repository::save_conversion()). A restore keeps one too, and
	 * `restored_from` names the snapshot it wrote the Home from (0 for an import), with that one's date while it is still kept.
	 *
	 * @return array<int, array{id:int, title:string, date:string, restored_from:int, restored_date:string}>
	 */
	public static function conversions( int $home ): array {
		$out = array();
		foreach ( get_posts(
			array(
				'post_type'      => Content_Types::CONVERSION,
				'post_status'    => 'any',
				'posts_per_page' => 50,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'meta_key'       => '_dx_ui_page_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => (string) $home, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		) as $post ) {
			$date   = get_post_time( 'c', true, $post );
			$from   = (int) get_post_meta( $post->ID, '_dx_ui_restored_from', true );
			$source = $from > 0 ? get_post( $from ) : null;
			$when   = $source instanceof \WP_Post && $source->post_type === Content_Types::CONVERSION ? get_post_time( 'c', true, $source ) : '';
			$out[]  = array(
				'id'            => (int) $post->ID,
				'title'         => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
				'date'          => is_string( $date ) ? $date : '',
				'restored_from' => $from,
				'restored_date' => is_string( $when ) ? $when : '',
			);
		}

		return $out;
	}

	/**
	 * What to do next with a design, at most three things, each saying where: nothing when the design is where it can be.
	 *
	 * The rules, in order: what the import checks found on a page is fixed (checks()); a design with no document gets one (the
	 * report and the pages from the menu read it); blocks the theme has its own for become them; a theme with a palette gives the
	 * design its colours; a theme that manages the fonts gives the design its fonts; a header that names pages gets them made;
	 * and a design that is ready goes to the live site.
	 * A suggestion is made only where the thing is not done and can be done here (a theme without a palette is never asked
	 * to give its colours).
	 *
	 * @return array<int, array{key:string, title:string, why:string, tab:string}>
	 */
	public static function next( int $home ): array {
		$status = self::of( $home );
		$out    = array();
		if ( $status['check_pages'] > 0 ) {
			$out[] = array(
				'key'   => 'checks',
				'title' => __( 'Fix what the import checks found', 'dx-ui' ),
				'why'   => sprintf(
					/* translators: %d: number of pages. */
					_n( 'They found something to fix on %d page of the design. The Pages tab says what, and where it is fixed.', 'They found something to fix on %d pages of the design. The Pages tab says what, and where each is fixed.', (int) $status['check_pages'], 'dx-ui' ),
					(int) $status['check_pages']
				),
				'tab'   => 'pages',
			);
		}
		if ( ! $status['document'] ) {
			$out[] = array(
				'key'   => 'document',
				'title' => __( 'Build the design’s document', 'dx-ui' ),
				'why'   => __( 'The design was imported before documents were kept. The report, the pages from its menu and the style variation read it.', 'dx-ui' ),
				'tab'   => 'overview',
			);
		}
		if ( ! $status['native'] ) {
			$summary = Native_Blocks::summary( $home );
			if ( (int) ( $summary['blocks'] ?? 0 ) > 0 ) {
				$out[] = array(
					'key'   => 'native',
					'title' => __( 'Apply native blocks', 'dx-ui' ),
					'why'   => sprintf(
						/* translators: %d: number of blocks. */
						_n( '%d block of the design can be the theme’s own block, editable with the theme’s settings.', '%d blocks of the design can be the theme’s own blocks, editable with the theme’s settings.', (int) $summary['blocks'], 'dx-ui' ),
						(int) $summary['blocks']
					),
					'tab'   => 'blocks',
				);
			}
		}
		if ( $status['palette'] && $status['colours'] === 'keep' ) {
			$out[] = array(
				'key'   => 'colours',
				'title' => __( 'Follow the theme’s colours', 'dx-ui' ),
				'why'   => __( 'The theme has a palette; the design keeps its own colours until it is bound to it.', 'dx-ui' ),
				'tab'   => 'look',
			);
		}
		if ( $status['fonts'] === 'own' ) {
			$out[] = array(
				'key'   => 'fonts',
				'title' => __( 'Use the theme’s fonts', 'dx-ui' ),
				'why'   => __( 'The theme manages the site’s fonts; the design loads its own.', 'dx-ui' ),
				'tab'   => 'speed',
			);
		}
		if ( $status['document'] && $status['team_pages'] === 0 && self::menu_names_pages( $home ) ) {
			$out[] = array(
				'key'   => 'menu-pages',
				'title' => __( 'Make the pages the menu names', 'dx-ui' ),
				'why'   => __( 'The design’s header links to pages that are not there yet. They are made in the Home’s look, at the menu’s own addresses.', 'dx-ui' ),
				'tab'   => 'pages',
			);
		}
		if ( $status['exported_at'] === '' && $status['export'] !== '' ) {
			$out[] = array(
				'key'   => 'export',
				'title' => __( 'Export for the live site', 'dx-ui' ),
				'why'   => __( 'Nothing of this design has been packaged yet. A package carries the page with its styles, pictures, header and footer; the live site’s DX imports it in one step.', 'dx-ui' ),
				'tab'   => 'transfer',
			);
		}

		return array_slice( $out, 0, 3 );
	}

	/** Note that a design's package left the site, so the list says when. By a page of the design or its Home. */
	public static function exported( int $page_id ): void {
		$home = Document_Store::home_of( $page_id );
		if ( $home > 0 ) {
			update_post_meta( $home, self::EXPORTED_META, time() );
		}
	}

	/**
	 * The pages of a design: its Home and every page made for it (in its scope), with what each one is and what the import checks
	 * found on it (checks(); with what they found, item by item, when $findings).
	 *
	 * @return array<int, array{id:int, title:string, kind:string, status:string, url:string, edit:string, checks:array<string, mixed>|null}>
	 */
	public static function pages( int $home, bool $findings = false ): array {
		$ids = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'title',
				'order'          => 'ASC',
				'meta_key'       => Page_Scope::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => (string) $home, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		$ids = array_values( array_unique( array_merge( array( $home ), array_map( 'intval', is_array( $ids ) ? $ids : array() ) ) ) );
		$out = array();
		foreach ( $ids as $id ) {
			if ( get_post_status( $id ) === false ) {
				continue;
			}
			$kind = 'own';
			if ( $id === $home ) {
				$kind = 'home';
			} elseif ( get_post_meta( $id, '_dx_ui_from_live_menu', true ) ) {
				$kind = 'site';
			} elseif ( (string) get_post_meta( $id, Team_Pages::META, true ) !== '' ) {
				$kind = 'team';
			}
			$out[] = array(
				'id'     => $id,
				'title'  => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
				'kind'   => $kind,
				'status' => (string) get_post_status( $id ),
				'url'    => (string) get_permalink( $id ),
				'edit'   => (string) get_edit_post_link( $id, 'raw' ),
				'checks' => self::checks( $id, $findings ),
			);
		}

		return $out;
	}

	/**
	 * What the import checks found on a page when they last checked it (Import_Audit::stored()), or null for a page they never
	 * checked (one made on this site, not by an import). `found` is how many problems, `checked_at` when (empty for a check kept
	 * before the time was), and `changed` whether the page was saved since, so what they found may be fixed already. With
	 * $findings, the problems too, each with where it is fixed: the page's editor, the header's or the footer's (a template part,
	 * or Appearance › Widgets for the footer the site's widgets hold), or a tab of the design (`tab`).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function checks( int $page_id, bool $findings = false ): ?array {
		$audit = Import_Audit::stored( $page_id );
		if ( null === $audit ) {
			return null;
		}
		$at       = (string) $audit['checked_at'];
		$modified = (string) get_post_field( 'post_modified_gmt', $page_id );
		$out      = array(
			'found'      => count( $audit['findings'] ),
			'checked_at' => $at,
			'changed'    => '' !== $at && '' !== $modified && strtotime( $modified . ' UTC' ) > strtotime( $at ),
		);
		if ( ! $findings ) {
			return $out;
		}
		$areas           = null;
		$out['findings'] = array();
		foreach ( $audit['findings'] as $finding ) {
			$link = '';
			$tab  = 'editability' === $finding['check'] ? 'blocks' : '';
			if ( 'page' === $finding['where'] && '' === $tab && 'page' !== $finding['check'] ) {
				$link = (string) get_edit_post_link( $page_id, 'raw' );
			} elseif ( 'page' !== $finding['where'] ) {
				$areas ??= \DX_UI\Admin\Part_Shortcuts::edit_links( $page_id );
				$link    = (string) ( $areas[ $finding['where'] ]['url'] ?? '' );
				// The site's header block takes its links from Menus and its logo from the Site Logo: Menus is not where a picture or a text of it is fixed.
				if ( str_contains( $link, 'nav-menus.php' ) ) {
					$link = '';
				}
			}
			$out['findings'][] = array_merge(
				$finding,
				array(
					'link' => $link,
					'tab'  => $tab,
				)
			);
		}

		return $out;
	}

	/**
	 * Check a design's pages again (Import_Audit::page()), each page the import checks checked before, and keep what they find:
	 * a page made on this site was never theirs to check. The page ids checked.
	 *
	 * @return array<int, int>
	 */
	public static function check_again( int $home ): array {
		$done    = array();
		$auditor = new Import_Audit();
		foreach ( self::pages( $home ) as $page ) {
			if ( null === $page['checks'] ) {
				continue;
			}
			update_post_meta( $page['id'], Import_Audit::META, $auditor->page( $page['id'] ) );
			$done[] = $page['id'];
		}

		return $done;
	}

	/** When the design was last imported (the newest conversion snapshot of its Home, else the Home itself), as ISO 8601 in UTC. */
	private static function imported_at( int $home ): string {
		$snapshots = get_posts(
			array(
				'post_type'      => Content_Types::CONVERSION,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'fields'         => 'ids',
				'meta_key'       => '_dx_ui_page_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => (string) $home, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		$post      = is_array( $snapshots ) && isset( $snapshots[0] ) ? (int) $snapshots[0] : $home;
		$time      = get_post_time( 'c', true, $post );

		return is_string( $time ) ? $time : '';
	}

	/** Whether the design's header names pages that are not there yet (Menu_Pages reads the header and what exists at its addresses). */
	private static function menu_names_pages( int $home ): bool {
		try {
			$menu = Menu_Pages::for_design( $home );
		} catch ( \Throwable $e ) {
			return false;
		}
		foreach ( array_merge( (array) ( $menu['pages'] ?? array() ), (array) ( $menu['lists'] ?? array() ) ) as $row ) {
			if ( is_array( $row ) && empty( $row['exists'] ) ) {
				return true;
			}
		}

		return false;
	}
}
