<?php
/**
 * What the plugin does for a design's page speed, and the controls for it.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Support;

use DX_UI\Compiler\Page_Css_Trim;
use DX_UI\Media\Font_Host;
use DX_UI\Theme\Theme_Fonts;
use DX_UI\Theme\Theme_Trim;

/**
 * Two things cost a design's pages their first paint, both measured on the Semper Dry pages (mobile 83, with both
 * done 92-99):
 *
 *  - the fonts. A design's stylesheet asked Google for them, so the page waited for its stylesheet, which waited
 *    for Google's, which waited for the font host. Font_Host copies them here and puts the rules in the stylesheet.
 *  - the theme's stylesheet. A DevriX theme prints all of it (1.1 MB) inline in every page, and a page with a
 *    design on it uses about 2% of that. Theme_Trim prints only the part the page can use.
 *
 * The fonts are done when a design is imported and by cron for one that still asks Google; this is the account of
 * it for the Library and the command line, with a way to do it at once and to undo it. The trimming needs no
 * action: it follows each visitor's page, and the setting turns it off.
 */
final class Speed {

	/**
	 * One design's fonts.
	 *
	 * @return array{state:string, families:array<int, string>, files:int, bytes:int, page:array{files:int, bytes:int}, managed:bool, follows:bool, theme:array<string, string>}
	 */
	public static function fonts( int $home ): array {
		$sheet  = Upload_Paths::for_meta( $home, '_dx_ui_css_url' );
		$listed = get_post_meta( $home, '_dx_ui_font_urls', true );
		$listed = is_array( $listed ) ? array_map( 'strval', $listed ) : array();
		$state  = Font_Host::state( $sheet['path'], $listed );
		$names  = array();
		foreach ( $listed as $url ) {
			$query = (string) wp_parse_url( Font_Host::normal( $url ), PHP_URL_QUERY );
			if ( preg_match_all( '/(?:^|&)family=([^:&]+)/', $query, $m ) ) {
				foreach ( $m[1] as $family ) {
					$names[] = str_replace( '+', ' ', rawurldecode( $family ) );
				}
			}
		}
		$files = array();
		$bytes = 0;
		$css   = $state !== 'none' && $sheet['path'] !== '' && is_readable( $sheet['path'] ) ? (string) file_get_contents( $sheet['path'] ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( $css !== '' && preg_match_all( '#url\(fonts/([0-9a-f]{20}\.[a-z0-9]+)\)#', $css, $m ) ) {
			foreach ( array_unique( $m[1] ) as $file ) {
				$path = Upload_Paths::path( Upload_Paths::DIR . '/fonts/' . $file );
				if ( $path !== '' && is_file( $path ) ) {
					$files[ $file ] = (int) filesize( $path );
					$bytes         += $files[ $file ];
				}
			}
		}
		/*
		 * Google declares a family once per subset (cyrillic, greek, vietnamese, latin-ext, latin), and a browser downloads
		 * the file of a subset only when the page shows a character of its unicode-range: of a design's files, those its
		 * Home's characters ask for (at most: a weight the page never draws is not downloaded either).
		 */
		$page = array();
		if ( $files !== array() && preg_match_all( '/@font-face\s*\{([^}]*)\}/i', $css, $faces ) ) {
			$chars = Page_Css_Trim::tokens( get_the_title( $home ) . "\n" . (string) get_post_field( 'post_content', $home ) )['chars'];
			foreach ( $faces[1] as $body ) {
				if ( preg_match( '#url\(fonts/([0-9a-f]{20}\.[a-z0-9]+)\)#', $body, $u ) === 1 && isset( $files[ $u[1] ] ) && Page_Css_Trim::face_needed( $body, $chars ) ) {
					$page[ $u[1] ] = $files[ $u[1] ];
				}
			}
		}

		$theme = Theme_Fonts::current();

		return array(
			'state'    => $state,
			'families' => array_values( array_unique( $names ) ),
			'files'    => count( $files ),
			'bytes'    => $bytes,
			// Of those, the files the Home's characters ask for (Google's subsets): what a visitor downloads at most.
			'page'     => array(
				'files' => count( $page ),
				'bytes' => array_sum( $page ),
			),
			// The theme lets the site choose its fonts: whether this design is drawn in them, and which they are.
			'managed'  => $theme !== null,
			'follows'  => $theme !== null && Theme_Fonts::follows( $home ),
			'theme'    => $theme === null ? array() : array(
				'heading' => ucwords( Theme_Fonts::first_named( $theme['heading'] ) ),
				'body'    => ucwords( Theme_Fonts::first_named( $theme['body'] ) ),
			),
		);
	}

	/** Copy a design's fonts here now. */
	public static function apply_fonts( int $home ): array {
		return Font_Host::localize_design( $home, 20 );
	}

	/** Put a design's stylesheet back the way it was imported (its fonts from Google again). */
	public static function revert_fonts( int $home ): bool {
		$sheet = Upload_Paths::for_meta( $home, '_dx_ui_css_url' );
		if ( $sheet['path'] === '' ) {
			return false;
		}
		// Kept off for a day, so the page does not copy them again the moment it is viewed.
		set_transient( 'dx_ui_fonts_wait_' . $home, 1, DAY_IN_SECONDS );
		// Put back as imported means its own fonts, even where the theme would draw it in its own (Theme_Fonts).
		if ( Theme_Fonts::managed() ) {
			update_post_meta( $home, Theme_Fonts::MODE_META, 'keep' );
			Theme_Fonts::reset();
		}

		return Font_Host::revert( $sheet['path'] );
	}

	/**
	 * The design keeps its own fonts (copied here from Google, as before) where the theme would draw it in its own.
	 *
	 * @return array{changed:bool, complete:bool, urls:array<int, string>, note:string}
	 */
	public static function own_fonts( int $home ): array {
		update_post_meta( $home, Theme_Fonts::MODE_META, 'keep' );
		Theme_Fonts::reset();
		delete_transient( 'dx_ui_fonts_wait_' . $home );

		return Font_Host::localize_design( $home, 20 );
	}

	/**
	 * The design is drawn in the theme's fonts: its own leave the stylesheet, and the files nothing names go.
	 *
	 * @return array{changed:bool, complete:bool, urls:array<int, string>, note:string}
	 */
	public static function theme_fonts( int $home ): array {
		delete_post_meta( $home, Theme_Fonts::MODE_META );
		Theme_Fonts::reset();

		return Font_Host::localize_design( $home, 20 );
	}

	/**
	 * The theme's stylesheet as it is printed: whether it is trimmed, and what the last pages came to.
	 *
	 * @return array{enabled:bool, reaches:bool, pages:array<int, array{id:int, title:string, before:int, after:int, at:int}>}
	 */
	public static function trim(): array {
		$stats = get_option( Theme_Trim::STATS, array() );
		$pages = array();
		foreach ( is_array( $stats ) ? $stats : array() as $id => $row ) {
			if ( ! is_array( $row ) || ! in_array( get_post_status( (int) $id ), array( 'publish', 'private', 'draft' ), true ) ) {
				continue;
			}
			$pages[] = array(
				'id'     => (int) $id,
				'title'  => html_entity_decode( get_the_title( (int) $id ), ENT_QUOTES, 'UTF-8' ),
				'before' => (int) ( $row['before'] ?? 0 ),
				'after'  => (int) ( $row['after'] ?? 0 ),
				'at'     => (int) ( $row['at'] ?? 0 ),
			);
		}
		usort( $pages, static fn( $a, $b ) => $b['at'] <=> $a['at'] );

		return array(
			'enabled' => Theme_Trim::enabled(),
			// Whether a page that shows a design is drawn by the theme: on the DX templates the theme's sheet is not printed at all.
			'reaches' => Theme_Trim::reaches(),
			'pages'   => array_slice( $pages, 0, 8 ),
		);
	}

	public static function set_trim( bool $on ): void {
		update_option( Theme_Trim::OPTION, $on ? '1' : '0', false );
	}
}
