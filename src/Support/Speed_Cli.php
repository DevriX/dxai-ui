<?php
/**
 * WP-CLI: wp dx-ui speed.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Support;

use DX_UI\Structures\Design_Attach;

/**
 * The Library's "Speed" panel from the command line, for a network of sites: run it per site with the standard
 * `--url=<site>`, or over the whole network with `wp site list --field=url | xargs -I% wp --url=% ...`.
 *
 *   wp dx-ui speed status
 *   wp dx-ui speed apply  [--design=<home-id>]   copy the design's fonts here
 *   wp dx-ui speed revert [--design=<home-id>]   put its stylesheet back the way it was imported
 *   wp dx-ui speed own    [--design=<home-id>]   the design keeps its own fonts, where the theme would draw it in its own
 *   wp dx-ui speed theme  [--design=<home-id>]   the design is drawn in the theme's fonts; its own leave the stylesheet
 *   wp dx-ui speed clean  [--dry-run]            remove the font files no stylesheet names (a theme that sets the fonts)
 *   wp dx-ui speed trim-on | trim-off            print the theme's stylesheet trimmed to each page, or whole
 *
 * Without --design it works on every imported design of the site.
 */
final class Speed_Cli {

	public static function register(): void {
		\WP_CLI::add_command(
			'dx-ui speed',
			array( self::class, 'run' ),
			array(
				'shortdesc' => 'The fonts of the designs from this site, and the theme\'s stylesheet trimmed to the page (status, apply, revert, trim-on, trim-off).',
				'synopsis'  => array(
					array(
						'type'        => 'flag',
						'name'        => 'dry-run',
						'optional'    => true,
						'description' => 'With clean: list the files, remove nothing.',
					),
					array(
						'type'     => 'positional',
						'name'     => 'action',
						'options'  => array( 'status', 'apply', 'revert', 'own', 'theme', 'clean', 'trim-on', 'trim-off' ),
						'optional' => false,
					),
					array(
						'type'        => 'assoc',
						'name'        => 'design',
						'optional'    => true,
						'description' => 'The design\'s Home page id (default: every imported design of the site).',
					),
				),
			)
		);
	}

	/**
	 * @param array<int, string>    $args
	 * @param array<string, string> $assoc
	 */
	public static function run( array $args, array $assoc ): void {
		$action = (string) ( $args[0] ?? 'status' );
		if ( str_starts_with( $action, 'trim-' ) ) {
			Speed::set_trim( $action === 'trim-on' );
			\WP_CLI::success( $action === 'trim-on' ? 'The theme\'s stylesheet is printed trimmed to the page.' : 'The theme\'s stylesheet is printed whole.' );

			return;
		}
		if ( $action === 'clean' ) {
			$dry  = ! empty( $assoc['dry-run'] );
			$done = \DX_UI\Media\Font_Host::clean_files( $dry );
			\WP_CLI::success( sprintf( '%s %d font files (%d KB); %d kept.%s', $dry ? 'Would remove' : 'Removed', $done['removed'], (int) round( $done['bytes'] / 1024 ), $done['kept'], $done['note'] !== '' ? ' ' . $done['note'] . '.' : '' ) );
			if ( $dry ) {
				foreach ( $done['names'] as $name ) {
					\WP_CLI::line( '  ' . $name );
				}
			}

			return;
		}
		$homes = isset( $assoc['design'] ) ? array( (int) $assoc['design'] ) : array_map( static fn( $page ) => (int) $page->ID, Design_Attach::designs() );
		foreach ( $homes as $home ) {
			if ( ! Design_Attach::is_design( $home ) ) {
				\WP_CLI::warning( sprintf( '%d is not an imported design.', $home ) );
				continue;
			}
			$title = get_the_title( $home );
			if ( $action === 'apply' ) {
				$done = Speed::apply_fonts( $home );
				\WP_CLI::line( sprintf( '%d "%s": %s%s.', $home, $title, $done['changed'] ? 'fonts copied here' : 'nothing to change', $done['note'] !== '' ? ' (' . $done['note'] . ')' : ( $done['complete'] ? '' : ', some files still from Google' ) ) );
			} elseif ( $action === 'own' || $action === 'theme' ) {
				$done = $action === 'own' ? Speed::own_fonts( $home ) : Speed::theme_fonts( $home );
				\WP_CLI::line( sprintf( '%d "%s": %s.', $home, $title, $action === 'own' ? 'keeps its own fonts' : 'is drawn in the theme\'s fonts' ) . ( $done['note'] !== '' ? ' (' . $done['note'] . ')' : '' ) );
			} elseif ( $action === 'revert' ) {
				\WP_CLI::line( sprintf( '%d "%s": %s.', $home, $title, Speed::revert_fonts( $home ) ? 'stylesheet put back' : 'nothing to put back' ) );
			}
			$fonts = Speed::fonts( $home );
			if ( $action === 'status' || $action === 'apply' ) {
				\WP_CLI::line( sprintf( '%d "%s": fonts %s (%s), %d files, %d KB; %d files, %d KB for the characters its Home shows.', $home, $title, $fonts['state'], implode( ', ', $fonts['families'] ), $fonts['files'], (int) round( $fonts['bytes'] / 1024 ), $fonts['page']['files'], (int) round( $fonts['page']['bytes'] / 1024 ) ) );
			}
		}
		$trim = Speed::trim();
		if ( $action === 'status' ) {
			\WP_CLI::line(
				$trim['reaches']
					? 'The theme\'s stylesheet is printed ' . ( $trim['enabled'] ? 'trimmed to the page.' : 'whole.' )
					: 'The theme\'s stylesheet is in no page that shows a design: DX UI\'s templates draw them all, without it.'
			);
			foreach ( $trim['pages'] as $page ) {
				\WP_CLI::line( sprintf( '  %d "%s": %d KB -> %d KB', $page['id'], $page['title'], (int) round( $page['before'] / 1024 ), (int) round( $page['after'] / 1024 ) ) );
			}
		}
		\WP_CLI::success( 'Done.' );
	}
}
