<?php
/**
 * Uninstall DX-UI.
 *
 * Removes the plugin's OWN state only — its settings (API keys included),
 * caches, transients, crawl jobs and temporary import folders — and never the
 * site's content. It used to force-delete every converted page, pattern,
 * template part, navigation post, conversion record and form submission, and
 * the uploads/dx-ui folder holding the pages' stylesheets and scripts. That
 * is what "Delete" in Plugins runs, and deleting the plugin is how many
 * people replace it with a newer ZIP: a site lost its pages for good that
 * way (2026-09-25). Converted pages are the site's content like any other;
 * they stay, and a reinstall brings their styles back. The header/footer
 * specs and the adopted design tokens stay for the same reason: the pages
 * render from them.
 *
 * The plugin is not loaded here (WordPress only deletes an inactive plugin),
 * so nothing from src/ is available: every name below is spelled out, and
 * each one is the value of the constant that owns it - Options::OPTION_KEY,
 * Part_Theme_Binding::OPTION, Style_Rules' site generation counter, Crawl_Job::PREFIX,
 * Crawl_Job::LOCK_PREFIX and Crawl_Job::CRON_HOOK, Team_Run::LOCK, Converter_Controller's
 * `dx_ui_round_lock_` and Site_Address's lock, Logger::TRANSIENT,
 * Sideloader's `dx_ui_fetch_` keys, Form_Controller's `dx_ui_form_`
 * rate-limit keys, Github_Updater::CACHE and Import_Job's `dx-ui-job-` folders.
 *
 * @package DX_UI
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/*
 * A development checkout is never uninstalled from wp-admin. On a dev site the
 * plugin folder is often a symlink to the source tree, and WordPress deletes a
 * plugin's folder recursively after this file runs — through the link, that is
 * the whole repository. Stopping here stops the deletion as well.
 */
$dx_ui_folder = WP_PLUGIN_DIR . '/' . dirname( (string) WP_UNINSTALL_PLUGIN );
if ( is_link( $dx_ui_folder ) || is_dir( __DIR__ . '/node_modules' ) || is_dir( __DIR__ . '/.verify' ) || file_exists( __DIR__ . '/bin/verify-import.cjs' ) ) {
	wp_die(
		esc_html__( 'This DX UI folder is a development checkout (a link to, or a copy of, the source tree), so it was not deleted. Remove it from disk yourself if you really mean to.', 'dx-ui' ),
		esc_html__( 'DX UI was not deleted', 'dx-ui' ),
		array( 'back_link' => true )
	);
}

/*
 * Every site of a network, not just the one the uninstall was started from:
 * the plugin's files serve all of them, so once they are gone every site's
 * rows are orphans. A single site runs the same function once.
 */
$dx_ui_pages = false;
if ( is_multisite() ) {
	$dx_ui_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $dx_ui_sites as $dx_ui_site ) {
		switch_to_blog( (int) $dx_ui_site );
		$dx_ui_pages = dx_ui_uninstall_site() || $dx_ui_pages;
		restore_current_blog();
	}
} else {
	$dx_ui_pages = dx_ui_uninstall_site();
}

dx_ui_remove_work_dirs();
// The releases GitHub answered, kept for the network (a site transient), once.
delete_site_transient( 'dx_ui_github_releases' );
dx_ui_keep_runtime( $dx_ui_pages );

/**
 * Keep converted pages rendering after the plugin is gone.
 *
 * WordPress deletes this folder right after this file returns, and with it
 * the code that draws every converted page — their styles are written at
 * render time, not stored in the blocks. So when any site has converted
 * pages, the plugin's rendering code is copied to
 * mu-plugins/dx-ui-runtime/, where the must-use loader
 * (mu-plugins/dx-ui-runtime.php, runtime/dx-ui-runtime.php here) boots it
 * render-only: no screens, no imports, only the pages, their header, footer
 * and forms. The Plugins screen then offers "Remove runtime", and a reinstalled
 * DX-UI takes over and removes the copy (Support\Runtime::ensure()). With no
 * converted pages anywhere, the loader is removed instead.
 */
function dx_ui_keep_runtime( bool $has_pages ): void {
	$loader = wp_normalize_path( WPMU_PLUGIN_DIR ) . '/dx-ui-runtime.php';
	$bundle = wp_normalize_path( WPMU_PLUGIN_DIR ) . '/dx-ui-runtime';
	$ours   = static fn( string $file ): bool => is_readable( $file ) && preg_match( '/Plugin Name:\s+(?:DX UI|DX-UI)\b/', (string) file_get_contents( $file, false, null, 0, 2048 ) ) === 1; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

	if ( ! $has_pages ) {
		if ( $ours( $loader ) ) {
			wp_delete_file( $loader );
		}
		if ( is_dir( $bundle ) && ! is_link( $bundle ) && $ours( $bundle . '/dx-ui.php' ) ) {
			dx_ui_rrmdir( $bundle );
		}
		return;
	}

	if ( ! is_dir( WPMU_PLUGIN_DIR ) && ! wp_mkdir_p( WPMU_PLUGIN_DIR ) ) {
		return;
	}
	// Copied whole into a new folder first, then swapped in, so the loader
	// never boots half a copy.
	$fresh = $bundle . '-new-' . wp_generate_password( 6, false );
	if ( ! dx_ui_copy_tree( wp_normalize_path( __DIR__ ), $fresh ) || ! is_readable( $fresh . '/dx-ui.php' ) ) {
		dx_ui_rrmdir( $fresh );
		return;
	}
	if ( is_dir( $bundle ) && ! is_link( $bundle ) && $ours( $bundle . '/dx-ui.php' ) ) {
		dx_ui_rrmdir( $bundle );
	}
	if ( ! @rename( $fresh, $bundle ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
		dx_ui_rrmdir( $fresh );
		return;
	}
	// The loader, written from this version whether or not one is there: an
	// older loader cannot boot the copy. Never over a file that is not ours.
	if ( $ours( $loader ) || ! file_exists( $loader ) ) {
		$code = is_readable( __DIR__ . '/runtime/dx-ui-runtime.php' ) ? (string) file_get_contents( __DIR__ . '/runtime/dx-ui-runtime.php' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		preg_match( "/define\( 'DX_UI_VERSION', '([^']+)' \)/", (string) file_get_contents( __DIR__ . '/dx-ui.php' ), $m ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( $code !== '' ) {
			@file_put_contents( $loader, str_replace( '{{DX_UI_VERSION}}', $m[1] ?? '', $code ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}
}

/**
 * Copy the plugin's files for the runtime: everything but this file (the copy
 * must never uninstall anything) and the loader's template.
 */
function dx_ui_copy_tree( string $from, string $to ): bool {
	if ( ! wp_mkdir_p( $to ) ) {
		return false;
	}
	$names = scandir( $from );
	if ( ! is_array( $names ) ) {
		return false;
	}
	foreach ( $names as $name ) {
		if ( '.' === $name || '..' === $name || ( $from === wp_normalize_path( __DIR__ ) && in_array( $name, array( 'uninstall.php', 'runtime' ), true ) ) ) {
			continue;
		}
		$src = $from . '/' . $name;
		$dst = $to . '/' . $name;
		if ( is_link( $src ) ) {
			continue;
		}
		if ( is_dir( $src ) ) {
			if ( ! dx_ui_copy_tree( $src, $dst ) ) {
				return false;
			}
		} elseif ( ! @copy( $src, $dst ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return false;
		}
	}

	return true;
}

/**
 * Remove the plugin's own state for the current site. Content — pages,
 * patterns, template parts, navigation, conversion records, form entries, the
 * uploads/dx-ui assets, the header/footer specs (`dx_ui_site_header*`,
 * `dx_ui_site_footer`, `dx_ui_footer_widgets`) and the adopted design
 * (`dx_ui_site_design`) — is left exactly as it is, and so is the runtime's
 * record (`dx_ui_runtime`).
 *
 * Style_Repair's progress (`dx_ui_style_repair`, `dx_ui_style_normalize`)
 * stays as well. It records that a one-time pass over the converted pages is
 * finished. Deleting it made a reinstall run the pass again, and by then the
 * pass mostly meets deliberate edits: a multisite site admin's unlinked word
 * or removed image, which it put back from an older revision
 * (Style_Repair::VERSION says why). Only a new VERSION starts it again.
 *
 * @return bool Whether this site has converted pages.
 */
function dx_ui_uninstall_site(): bool {
	foreach ( array( 'dx_ui_settings', 'dx_ui_settings_encrypted', 'dx_ui_parts_theme', 'dx_ui_rules_site_generation', 'dx_ui_runtime_error' ) as $option ) {
		delete_option( $option );
	}
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed existence check.
	$has_pages = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1", '_dx_ui_generated_page' ) );
	if ( $has_pages ) {
		/*
		 * The plugin's own file is kept in the record. Once WordPress removes
		 * the folder, the loader cannot read that file and boots the copy in
		 * mu-plugins/dx-ui-runtime/. After a reinstall it boots the new
		 * plugin from its folder again, as for any deactivated install. With
		 * the file blanked, it kept booting the old copy: a reinstalled plugin
		 * was then activated on top of it (its activation hook never ran),
		 * and on a network every other site stopped at nothing once one
		 * site's activation removed the copy.
		 */
		update_option(
			'dx_ui_runtime',
			array(
				'file'   => (string) WP_UNINSTALL_PLUGIN,
				'pages'  => true,
				'bundle' => true,
			),
			true
		);
	} else {
		delete_option( 'dx_ui_runtime' );
	}
	dx_ui_delete_crawl_jobs();
	dx_ui_delete_transients();

	// Import work folders Zip_Extractor falls back to inside uploads/dx-ui
	// (`tmp-` plus 8-32 letters or digits), and the folders of imports in
	// steps (Import_Job: `dx-ui-job-` plus 32 hex digits, the uploaded ZIP in
	// it), are temporary; the rest of that folder is the pages' assets and stays.
	$upload = wp_upload_dir( null, false );
	if ( ! empty( $upload['basedir'] ) && ! is_link( trailingslashit( $upload['basedir'] ) . 'dx-ui' ) ) {
		dx_ui_remove_matching_dirs( trailingslashit( $upload['basedir'] ) . 'dx-ui', array( '/^tmp-[A-Za-z0-9]{8,32}$/', '/^dx-ui-job-[a-f0-9]{32}$/' ) );
	}

	return $has_pages;
}

/**
 * Remove the current site's site-from-menu crawl jobs, their locks and their
 * cron fallback, and the locks a request left when it was ended before it let
 * them go: a design's team pages (Team_Run::hold()), a round of an import in
 * rounds (`dx_ui_round_lock_` plus its token) and the site's address
 * (Site_Address).
 *
 * A job is one non-autoloaded option named `dx_ui_crawl_job_` plus an id,
 * its lock `dx_ui_crawl_lock_` plus the same id, so they are found by
 * prefix. They are few (Crawl_Job drops a job two days after it was last
 * advanced), so each is removed through delete_option(), which also clears
 * a persistent object cache's copy - a raw DELETE would leave that behind.
 * The cron events carry the job id as their argument, so they are cleared
 * by hook name, whatever the argument.
 */
function dx_ui_delete_crawl_jobs(): void {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall: a prefix lookup no API offers.
	$names = (array) $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name = %s",
			$wpdb->esc_like( 'dx_ui_crawl_job_' ) . '%',
			$wpdb->esc_like( 'dx_ui_crawl_lock_' ) . '%',
			$wpdb->esc_like( 'dx_ui_team_lock_' ) . '%',
			$wpdb->esc_like( 'dx_ui_round_lock_' ) . '%',
			'dx_ui_site_address_lock'
		)
	);
	foreach ( $names as $name ) {
		delete_option( (string) $name );
	}

	wp_unschedule_hook( 'dx_ui_crawl_tick' );
}

/**
 * Remove the current site's `dx_ui_*` transients.
 *
 * The rate-limit keys are `dx_ui_form_` plus a hash of the visitor's IP, so
 * they cannot be named one by one; in the options table they are matched by
 * prefix. With a persistent object cache they never reach that table - there
 * they expire on their own, within ten minutes for the rate limits and an
 * hour for the log, and the log is deleted by name as well.
 */
function dx_ui_delete_transients(): void {
	global $wpdb;

	delete_transient( 'dx_ui_last_log' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall: a one-off prefix delete no API offers.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_dx_ui_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_dx_ui_' ) . '%'
		)
	);
}

/**
 * Remove import work folders left in the temp directory by a request that
 * was killed before it could clean up (Zip_Extractor makes them there as
 * `dx-ui-tmp-` plus 16 hex digits), and the folders of imports in steps that
 * were left there (Import_Job, when uploads/dx-ui could not hold them:
 * `dx-ui-job-` plus 32 hex digits). The ones in uploads/dx-ui are removed per
 * site above. Only these exact patterns, and only folders PHP may write, so
 * another account's on a shared /tmp is left alone.
 */
function dx_ui_remove_work_dirs(): void {
	dx_ui_remove_matching_dirs( (string) apply_filters( 'dx_ui_zip_work_root', get_temp_dir() ), array( '/^dx-ui-tmp-[a-f0-9]{16}$/' ) );
	dx_ui_remove_matching_dirs( get_temp_dir(), array( '/^dx-ui-job-[a-f0-9]{32}$/' ) );
}

/**
 * Remove the folders right in $root whose name matches one of $patterns: a
 * folder, never a link, and one PHP may write.
 *
 * @param array<int, string> $patterns
 */
function dx_ui_remove_matching_dirs( string $root, array $patterns ): void {
	$root = untrailingslashit( $root );
	if ( '' === $root || ! is_dir( $root ) ) {
		return;
	}
	$names = scandir( $root );
	if ( ! is_array( $names ) ) {
		return;
	}
	foreach ( $names as $name ) {
		$path = $root . '/' . $name;
		$ours = array_filter( $patterns, static fn( string $pattern ): bool => preg_match( $pattern, $name ) === 1 );
		if ( $ours !== array() && ! is_link( $path ) && is_dir( $path ) && wp_is_writable( $path ) ) {
			dx_ui_rrmdir( $path );
		}
	}
}

/**
 * Recursively remove a directory, never following a symlink out of it: a
 * link inside is removed as a link, and what it points to is left alone.
 */
function dx_ui_rrmdir( string $dir ): void {
	if ( $dir === '' || is_link( $dir ) || ! is_dir( $dir ) ) {
		return;
	}

	$items = scandir( $dir );
	if ( ! is_array( $items ) ) {
		return;
	}

	foreach ( $items as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}
		$path = $dir . DIRECTORY_SEPARATOR . $item;
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			dx_ui_rrmdir( $path );
			continue;
		}
		wp_delete_file( $path );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	@rmdir( $dir );
}
