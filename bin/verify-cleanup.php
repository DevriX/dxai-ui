<?php
/**
 * Leave the site as the verify script found it.
 *
 * A check that seeds content and walks away is a check you cannot run twice
 * without reading past its own leavings. Four of these scripts between them
 * left 47 posts and 8 uploads behind on every run — a smoke page, its template
 * parts and navigations, eleven patterns, and the media three of them sideload
 * — so a clean import was only clean until the suite ran next.
 *
 * Include it, snapshot before the script does anything, clean up at the end:
 *
 *     require DX_UI_DIR . 'bin/verify-cleanup.php';
 *     $snapshot = dxui_verify_snapshot();
 *     … the check …
 *     dxui_verify_cleanup( $snapshot );
 *
 * The snapshot is every post id that existed, so cleanup removes exactly what
 * appeared in between whatever the script chose to create — no name matching to
 * keep in step with the fixtures.
 *
 * @package DX_UI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'dxui_verify_upload_files' ) ) {
	/**
	 * Every file under uploads, keyed by path.
	 *
	 * @return array<string, true>
	 */
	function dxui_verify_upload_files(): array {
		$base = trailingslashit( wp_upload_dir()['basedir'] );
		$out  = array();
		foreach ( array( $base . '*', $base . '*/*', $base . '*/*/*' ) as $pattern ) {
			foreach ( glob( $pattern ) ?: array() as $path ) {
				if ( is_file( $path ) ) {
					$out[ $path ] = true;
				}
			}
		}

		return $out;
	}
}

if ( ! function_exists( 'dxui_verify_snapshot' ) ) {
	/**
	 * What exists right now: every post id, and every file under uploads.
	 *
	 * The file list is there because Media\Sideloader has a fallback that
	 * writes an asset straight to disk when `media_handle_sideload()` refuses
	 * it — a `.css`, a `.woff2`, an `.svg` — and those have no attachment to
	 * delete. Four files leaked per suite run until the snapshot covered them.
	 *
	 * And the menu each theme location shows, so a location an import released
	 * during the run (Chrome\Header_Menus) is given its menu back; and the menus
	 * there are, so one an import made (Structures\Navigation_Factory) goes
	 * again. A menu is a term, not a post: its items went with the posts, and
	 * the menu itself stayed, empty, on the location the import gave it. The
	 * next suite then found the site's menus moved (verify-base-theme, in CI).
	 *
	 * @return array{posts: array<int, true>, files: array<string, true>, locations: array<string, int>, menus: array<int, true>}
	 */
	function dxui_verify_snapshot(): array {
		global $wpdb;

		return array(
			'posts'     => array_fill_keys(
				array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts}" ) ),
				true
			),
			'files'     => dxui_verify_upload_files(),
			'locations' => array_map( 'intval', (array) get_theme_mod( 'nav_menu_locations', array() ) ),
			'menus'     => array_fill_keys( array_map( 'intval', (array) get_terms( array( 'taxonomy' => 'nav_menu', 'hide_empty' => false, 'fields' => 'ids' ) ) ), true ),
		);
	}
}

if ( ! function_exists( 'dxui_verify_cleanup' ) ) {
	/**
	 * Delete every post created since the snapshot, and any upload orphaned by
	 * doing so.
	 *
	 * @param array{posts: array<int, true>, files: array<string, true>, locations?: array<string, int>, menus?: array<int, true>} $snapshot
	 * @param bool                                                                                                                $report Print a one-line summary.
	 */
	function dxui_verify_cleanup( array $snapshot, bool $report = true ): int {
		global $wpdb;

		$known_posts = is_array( $snapshot['posts'] ?? null ) ? $snapshot['posts'] : array();
		$known_files = is_array( $snapshot['files'] ?? null ) ? $snapshot['files'] : array();

		$removed = 0;
		// Newest first: a revision or menu item goes before its parent, so
		// deleting the parent does not strand it.
		foreach ( (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} ORDER BY ID DESC" ) as $id ) {
			$id = (int) $id;
			if ( isset( $known_posts[ $id ] ) ) {
				continue;
			}
			if ( wp_delete_post( $id, true ) ) {
				++$removed;
			}
		}

		// The menus made since: gone (a snapshot taken before menus were in it leaves every menu alone).
		if ( is_array( $snapshot['menus'] ?? null ) ) {
			foreach ( (array) get_terms( array( 'taxonomy' => 'nav_menu', 'hide_empty' => false, 'fields' => 'ids' ) ) as $menu_id ) {
				if ( ! isset( $snapshot['menus'][ (int) $menu_id ] ) && ! is_wp_error( wp_delete_nav_menu( (int) $menu_id ) ) ) {
					++$removed;
				}
			}
		}

		/*
		 * Theme locations as they were before the run. A location still naming a
		 * menu the checks made and deleted is cleared: a stale id there makes the
		 * next run's menu lookups behave oddly. One the run released (an import
		 * takes the site's header locations from menus that are not its own) gets
		 * its menu back, when that menu is still there.
		 *
		 * A location holds a menu's TERM id. This compared it with the post ids
		 * before the run and cleared every location whose menu id happened not to
		 * be a post's: on a site whose primary menu was term 5 and post 5 had been
		 * deleted, each run left the site without its main navigation.
		 */
		$locations = (array) get_theme_mod( 'nav_menu_locations', array() );
		$was       = $locations;
		foreach ( $locations as $location => $menu_id ) {
			if ( (int) $menu_id > 0 && ! is_nav_menu( (int) $menu_id ) ) {
				unset( $locations[ $location ] );
			} elseif ( (int) $menu_id === 0 && isset( $snapshot['locations'] ) && ! array_key_exists( $location, (array) $snapshot['locations'] ) ) {
				// Deleting a menu leaves its location at 0: one the site did not have before the run goes again.
				unset( $locations[ $location ] );
			}
		}
		foreach ( (array) ( $snapshot['locations'] ?? array() ) as $location => $menu_id ) {
			if ( empty( $locations[ $location ] ) && (int) $menu_id > 0 && is_nav_menu( (int) $menu_id ) ) {
				$locations[ $location ] = (int) $menu_id;
			}
		}
		if ( $locations !== $was ) {
			set_theme_mod( 'nav_menu_locations', $locations );
		}

		/*
		 * Files that appeared during the run and that no surviving attachment
		 * owns: the raw-persisted assets above, and any generated size whose
		 * original was deleted before its metadata could be read. Scoped to
		 * what appeared, so a check can never remove media it did not create.
		 */
		$owned = array();
		foreach (
			get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => -1,
				)
			) as $attachment
		) {
			$file = get_attached_file( (int) $attachment->ID );
			if ( $file ) {
				$owned[ basename( $file ) ] = true;
			}
			$meta = wp_get_attachment_metadata( (int) $attachment->ID );
			foreach ( is_array( $meta ) && ! empty( $meta['sizes'] ) ? $meta['sizes'] : array() as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$owned[ (string) $size['file'] ] = true;
				}
			}
		}

		$files = 0;
		foreach ( array_keys( dxui_verify_upload_files() ) as $path ) {
			if ( isset( $known_files[ $path ] ) || isset( $owned[ basename( $path ) ] ) ) {
				continue;
			}
			wp_delete_file( $path );
			++$files;
		}

		if ( $report ) {
			echo 'cleanup_removed=' . $removed . ' files=' . $files . PHP_EOL;
		}

		return $removed;
	}
}

/*
 * Deliberately no orphaned-upload sweep here. `wp_delete_post( $id, true )`
 * already removes an attachment's file and its generated sizes, which is all
 * "leave the site as you found it" requires — and a sweep over the whole
 * uploads tree would let a check delete media it never created. A first draft
 * did exactly that: one script reported 197 files removed, none of them its
 * own. Wiping media that predates the run is the purge script's job, where
 * that is the stated intent.
 */
