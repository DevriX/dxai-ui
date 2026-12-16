<?php
/**
 * WP-CLI: wp dx-ui design.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Support;

use DX_UI\Design\Design_Status;
use DX_UI\Design\Document;
use DX_UI\Design\Document_Store;
use DX_UI\Structures\Design_Attach;

/**
 * A design's document from the command line:
 *
 *   wp dx-ui design <id>                   the summary: what the design is, in numbers
 *   wp dx-ui design <id> --format=json     the whole document
 *   wp dx-ui design list                   every design on the site and whether it has a document
 *   wp dx-ui design rebuild <id>|all       build the document of a design imported before documents were kept, from its
 *                                            conversion snapshot (every save keeps one); `all` does every design that has none
 *   wp dx-ui design variation <id>         the design's theme.json style variation, as the file it would be
 *   wp dx-ui design variation <id> --apply | --clear | --write
 *                                            make it the site's style / the theme's own again / write it into the theme's styles folder
 *   wp dx-ui design checks <id> [--again] [--format=json]
 *                                            what the import checks found on each page of the design, where, and what to do about it;
 *                                            --again checks the pages again first (Design_Status::check_again())
 *
 * list, the summary, the variation and the checks read only; rebuild writes the document on the design's Home, --apply an option,
 * --write a file in the plugin's own theme, checks --again what the checks find on the pages they check, and nothing else.
 */
final class Design_Cli {

	public static function register(): void {
		\WP_CLI::add_command(
			'dx-ui design',
			array( self::class, 'run' ),
			array(
				'shortdesc' => 'The document of a design (the Design IR): its pages, sections, header, tokens, breakpoints, behaviours and report.',
				'synopsis'  => array(
					array(
						'type'     => 'positional',
						'name'     => 'id',
						'optional' => false,
					),
					array(
						'type'     => 'positional',
						'name'     => 'target',
						'optional' => true,
					),
					array(
						'type'     => 'assoc',
						'name'     => 'format',
						'options'  => array( 'summary', 'json' ),
						'optional' => true,
					),
					array(
						'type'     => 'flag',
						'name'     => 'force',
						'optional' => true,
					),
					array(
						'type'     => 'flag',
						'name'     => 'apply',
						'optional' => true,
					),
					array(
						'type'     => 'flag',
						'name'     => 'clear',
						'optional' => true,
					),
					array(
						'type'     => 'flag',
						'name'     => 'write',
						'optional' => true,
					),
					array(
						'type'     => 'flag',
						'name'     => 'again',
						'optional' => true,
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
		$what = (string) ( $args[0] ?? '' );
		if ( 'variation' === $what ) {
			$id   = (int) ( $args[1] ?? 0 );
			$home = Document_Store::home_of( $id );
			if ( $home < 1 ) {
				\WP_CLI::error( 'No design has a page with this id.' );
			}
			if ( ! empty( $assoc['apply'] ) ) {
				$done = \DX_UI\Design\Style_Variation::apply( $home );
				if ( is_wp_error( $done ) ) {
					\WP_CLI::error( $done->get_error_message() );
				}
				\WP_CLI::success( sprintf( 'The site\'s style is now the design\'s (#%d).', $home ) );

				return;
			}
			if ( ! empty( $assoc['clear'] ) ) {
				\WP_CLI::success( \DX_UI\Design\Style_Variation::clear() ? 'The site\'s style is the theme\'s own again.' : 'No design\'s style was applied.' );

				return;
			}
			if ( ! empty( $assoc['write'] ) ) {
				$done = \DX_UI\Design\Style_Variation::write( $home );
				if ( is_wp_error( $done ) ) {
					\WP_CLI::error( $done->get_error_message() );
				}
				\WP_CLI::success( sprintf( 'Written: %s (%d bytes).', $done['path'], $done['bytes'] ) );

				return;
			}
			$json = \DX_UI\Design\Style_Variation::json( $home );
			if ( is_wp_error( $json ) ) {
				\WP_CLI::error( $json->get_error_message() );
			}
			\WP_CLI::line( rtrim( $json ) );

			return;
		}
		if ( 'checks' === $what ) {
			$home = Document_Store::home_of( (int) ( $args[1] ?? 0 ) );
			if ( $home < 1 ) {
				\WP_CLI::error( 'No design has a page with this id.' );
			}
			if ( ! empty( $assoc['again'] ) ) {
				\WP_CLI::log( sprintf( 'Checked again: %d page(s).', count( Design_Status::check_again( $home ) ) ) );
			}
			$pages = Design_Status::pages( $home, true );
			if ( 'json' === ( $assoc['format'] ?? '' ) ) {
				\WP_CLI::line( (string) wp_json_encode( $pages, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

				return;
			}
			foreach ( $pages as $page ) {
				$checks = $page['checks'];
				if ( null === $checks ) {
					\WP_CLI::line( sprintf( '#%d %s — not checked (not made by an import)', $page['id'], $page['title'] ) );
					continue;
				}
				\WP_CLI::line( sprintf( '#%d %s — %s%s', $page['id'], $page['title'], $checks['found'] > 0 ? $checks['found'] . ' to fix' : 'nothing found', $checks['changed'] ? ' (the page changed since it was checked)' : '' ) );
				foreach ( (array) ( $checks['findings'] ?? array() ) as $finding ) {
					\WP_CLI::line( sprintf( '    %s, %s: %s %s', $finding['check'], $finding['where'], (string) preg_replace( '/\s+/', ' ', (string) $finding['detail'] ), $finding['fix'] ) );
					if ( '' !== (string) ( $finding['snippet'] ?? '' ) ) {
						\WP_CLI::line( '      ' . $finding['snippet'] );
					}
				}
			}

			return;
		}
		if ( 'rebuild' === $what ) {
			$target = (string) ( $args[1] ?? '' );
			$ids    = 'all' === $target
				? array_map( static fn( \WP_Post $p ): int => (int) $p->ID, Design_Attach::designs() )
				: array( (int) $target );
			$done   = 0;
			foreach ( $ids as $id ) {
				if ( 'all' === $target && empty( $assoc['force'] ) && null !== Document_Store::load( $id ) ) {
					continue; // it has one; --force builds it again
				}
				$doc = Document_Store::rebuild( $id );
				if ( is_wp_error( $doc ) ) {
					\WP_CLI::warning( sprintf( '#%d: %s', $id, $doc->get_error_message() ) );
					continue;
				}
				++$done;
				$s = $doc->summary();
				\WP_CLI::line( sprintf( '#%d %s — %d page(s), %d section(s), header %s, tokens %s', $id, $s['title'], $s['pages'], $s['sections'], $s['header'], $s['tokens'] !== '' ? $s['tokens'] : 'none' ) );
			}
			\WP_CLI::success( sprintf( '%d document(s) built.', $done ) );

			return;
		}
		if ( 'list' === $what ) {
			foreach ( Design_Attach::designs() as $post ) {
				$doc = Document_Store::load( (int) $post->ID );
				\WP_CLI::line( sprintf( '#%d %s — %s', (int) $post->ID, $post->post_title, $doc ? 'document: ' . $doc->get( 'source' )['kind'] . ', ' . count( $doc->pages() ) . ' page(s)' : 'no document' ) );
			}

			return;
		}
		$id   = (int) $what;
		$home = Document_Store::home_of( $id );
		if ( $home < 1 ) {
			\WP_CLI::error( 'No design has a page with this id.' );
		}
		$doc = Document_Store::load( $home );
		if ( $doc === null ) {
			$why = Document_Store::error( $home );
			\WP_CLI::error( $why !== '' ? 'The design has no document: ' . $why : 'The design has no document yet: it was imported before documents were kept. Importing it again writes one.' );
		}
		\WP_CLI::line( self::render( $doc, (string) ( $assoc['format'] ?? 'summary' ) ) );
	}

	/** The document as the command prints it. */
	public static function render( Document $doc, string $format ): string {
		if ( 'json' === $format ) {
			$json = wp_json_encode( $doc->to_array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

			return is_string( $json ) ? $json : '{}';
		}
		$s     = $doc->summary();
		$lines = array(
			sprintf( '%s (%s)', $s['title'], $s['source'] ),
			sprintf( 'pages %d, sections %d, navigation items %d', $s['pages'], $s['sections'], $s['nav_items'] ),
			sprintf( 'header: %s, footer: %s', $s['header'], $s['footer'] ),
			sprintf( 'tokens: %s, fonts %d, breakpoints %s', $s['tokens'] !== '' ? $s['tokens'] : 'none', $s['fonts'], $s['breakpoints'] !== array() ? implode( ', ', array_map( static fn( $px ) => $px . 'px', $s['breakpoints'] ) ) : 'none' ),
			sprintf( 'images %d, behaviours %d (%d not carried), unevaluated %d', $s['images'], $s['behaviours'], $s['behaviours_left'], $s['unevaluated'] ),
			'fingerprint ' . $s['fingerprint'],
		);
		foreach ( $doc->pages() as $page ) {
			$roles   = array_map( static fn( array $sec ): string => (string) $sec['role'], is_array( $page['sections'] ?? null ) ? $page['sections'] : array() );
			$lines[] = sprintf( '  %s  %s%s — %s', str_pad( (string) $page['slug'], 32 ), (string) $page['title'], (int) ( $page['id'] ?? 0 ) > 0 ? ' (#' . (int) $page['id'] . ')' : '', $roles !== array() ? implode( ' › ', $roles ) : 'no sections' );
		}

		return implode( "\n", $lines );
	}
}
