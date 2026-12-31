<?php
/**
 * Conversion REST controller.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\API;

use DX_UI\Compiler\Chunked_Generator;
use DX_UI\Compiler\Css_Scoper;
use DX_UI\Compiler\Design_Html;
use DX_UI\Compiler\Fidelity_Confidence;
use DX_UI\Compiler\Fidelity_Gate;
use DX_UI\Compiler\Fidelity_Refiner;
use DX_UI\Compiler\Gutenberg_Mapper;
use DX_UI\Compiler\Rewrite_Policy;
use DX_UI\Compiler\Source_Compiler;
use DX_UI\Compiler\Style_Hoister;
use DX_UI\Compiler\Tailwind_Purger;
use DX_UI\Connectors\Figma_Connector;
use DX_UI\Connectors\Lovable_Connector;
use DX_UI\Connectors\Site_Origin;
use DX_UI\Connectors\Source_Document;
use DX_UI\Connectors\Zip_Extractor;
use DX_UI\Connectors\Zip_Router;
use DX_UI\Engines\Engine_Factory;
use DX_UI\Media\Asset_Harvester;
use DX_UI\Media\Harvest_Paused;
use DX_UI\Media\Pending_Sizes;
use DX_UI\Pages\Section_Library;
use DX_UI\Patterns\Pattern_Repository;
use DX_UI\Settings\Options;
use DX_UI\Structures\Crawl_Job;
use DX_UI\Structures\Live_Page_Restyler;
use DX_UI\Structures\Structure_Repository;
use DX_UI\Support\Logger;
use DX_UI\Transfer\Import_Job;
use DX_UI\Verification\Import_Audit;
use WP_REST_Request;
use WP_REST_Response;

final class Converter_Controller extends \WP_REST_Controller {

	/** The source types that read an uploaded archive, which an import in rounds keeps on the server between its requests. */
	private const ARCHIVE_MODES = array( 'auto-zip', 'lovable-zip', 'generated-zip', 'claude-zip', 'dc-zip', 'figma-zip' );

	/**
	 * The archive this request reads when it was uploaded once and kept on the server (staged()), as $_FILES would give it.
	 *
	 * @var array{name:string, tmp_name:string, error:int, size:int}|null
	 */
	private ?array $staged = null;

	public function __construct() {
		$this->namespace = DX_UI_REST_NAMESPACE;
		$this->rest_base = 'process-source';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/process-source',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'process_source' ),
				'permission_callback' => array( $this, 'publish_permissions' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/generate-block',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'generate_block' ),
				'permission_callback' => array( $this, 'publish_permissions' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/save-pattern',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save_pattern' ),
				'permission_callback' => array( $this, 'publish_permissions' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/preview',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => array( $this, 'publish_permissions' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/restore',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'restore' ),
				'permission_callback' => array( $this, 'publish_permissions' ),
				'args'                => array(
					'conversion_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'scope'         => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/refine-structure',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'refine_structure' ),
				'permission_callback' => array( $this, 'permissions' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/patterns',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_patterns' ),
				'permission_callback' => array( $this, 'permissions' ),
			)
		);

		/*
		 * The site-from-menu crawl, one small step per request — see
		 * Crawl_Job for why it no longer runs inside save-pattern.
		 */
		register_rest_route(
			$this->namespace,
			'/crawl-step',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'crawl_step' ),
				'permission_callback' => array( $this, 'publish_permissions' ),
				'args'                => array(
					'job' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/crawl-status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'crawl_status' ),
				'permission_callback' => array( $this, 'publish_permissions' ),
				'args'                => array(
					'job' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		/*
		 * How a save the browser lost track of ended — see save_pattern(). A
		 * proxy that stops waiting after 60–100 s answers 504 while WordPress
		 * carries on, so the wizard asks here before it offers to save again
		 * (a second save of a whole-site import starts a second crawl and
		 * spends the API credit twice). Read-only.
		 */
		register_rest_route(
			$this->namespace,
			'/save-status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'save_status' ),
				'permission_callback' => array( $this, 'publish_permissions' ),
				'args'                => array(
					'token' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		/*
		 * What the import screen needs to describe an import before it runs
		 * it: the engine the menu crawl would use, the upload limit, and the
		 * admin screens a finished import links to. Read-only.
		 */
		/*
		 * The smaller sizes of the pictures an import in rounds added without them (Media\Pending_Sizes), as many as fit in a round;
		 * the import screen asks after the save until none is left. Cron makes them otherwise.
		 */
		// An archive sent in pieces, one per request, for an import in rounds (upload_chunk()).
		register_rest_route(
			$this->namespace,
			'/upload-chunk',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'upload_chunk' ),
				'permission_callback' => array( $this, 'publish_permissions' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/media-sizes',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'media_sizes' ),
				'permission_callback' => array( $this, 'permissions' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/import-info',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'import_info' ),
				'permission_callback' => array( $this, 'permissions' ),
				'args'                => array(
					// The archive about to be imported and its scope, so the
					// automatic header and footer choice is this import's.
					'archive' => array(
						'type'     => 'string',
						'required' => false,
					),
					'scope'   => array(
						'type'     => 'string',
						'required' => false,
						'enum'     => array( 'site', 'page' ),
					),
				),
			)
		);
	}

	public function import_info( ?WP_REST_Request $request = null ): WP_REST_Response {
		$archive = null !== $request ? wp_strip_all_tags( wp_basename( (string) $request->get_param( 'archive' ) ) ) : '';
		$scope   = null !== $request ? (string) $request->get_param( 'scope' ) : '';

		return rest_ensure_response( self::import_info_payload( $archive, $scope !== '' ? $scope : 'site' ) );
	}

	/**
	 * The import screen's facts about this site, also printed into the page
	 * by Dashboard::assets() so the first render needs no request.
	 *
	 * The header and footer choice the import asks about (Chrome_Choice):
	 * `chrome_default` is what an automatic save would do — for this archive
	 * and scope when they are given, else for a whole-site import of a design
	 * that is not the site's header and footer yet — with its reason and a
	 * sentence to show (`chrome_default_reason`, `chrome_default_message`);
	 * `theme_chrome` is whether the active theme draws its own header and
	 * footer from the menus and widget areas an install writes (a classic
	 * theme: installing changes every page of the site), `theme_name` names
	 * it; `chrome_owner` says whose header and footer the site shows now
	 * (title, archive, page_id, view and edit links, live), [] for none;
	 * `dx_theme` whether the theme is a DX theme and `base_theme` what the
	 * plugin can offer a theme that is not (DX Base: available or installed).
	 *
	 * @param string $archive The archive about to be imported ('' when not known yet).
	 * @param string $scope   'site' or 'page'.
	 * @return array<string, mixed>
	 */
	public static function import_info_payload( string $archive = '', string $scope = 'site' ): array {
		$can_import = current_user_can( 'unfiltered_html' );
		$choice     = \DX_UI\Chrome\Chrome_Choice::info( $archive, $scope );

		return array(
			'engine'         => self::crawl_engine(),
			// The web server's own limit — the CLI's php.ini is a different file.
			'max_upload'     => (int) wp_max_upload_size(),
			// The largest piece of an archive one request may carry (upload_chunk()): PHP's own limits, not the network's media limit.
			'chunk_bytes'    => self::chunk_bytes(),
			'max_pages'      => Site_Origin::MAX_PAGES,
			/*
			 * Whether this user may import at all. The import routes need
			 * unfiltered_html (publish_permissions()), which a multisite site
			 * admin and every account under DISALLOW_UNFILTERED_HTML lack —
			 * and without this they walked the whole wizard and uploaded the
			 * archive before process-source said no.
			 */
			'can_import'     => $can_import,
			'import_refusal' => $can_import ? '' : self::unfiltered_html_message(),
			// Where this server's save can put the header and footer — see chrome_built().
			'chrome'         => self::chrome_built(),
			// Install or keep the site's header and footer (see above): what
			// an automatic save does, why, the theme, and whose they are now.
			'chrome_default'         => $choice['chrome_default'],
			'chrome_default_reason'  => $choice['chrome_default_reason'],
			'chrome_default_message' => $choice['chrome_default_message'],
			'theme_chrome'           => $choice['theme_chrome'],
			'theme_name'             => $choice['theme_name'],
			'chrome_owner'           => self::chrome_owner( $choice['chrome_owner'] ),
			// A theme that is not a DX theme is offered DX Base (Base_Theme::offer(): '', available, installed).
			'dx_theme'               => \DX_UI\Theme\Capabilities::is_dx(),
			'base_theme'             => \DX_UI\Theme\Base_Theme::offer(),
			// The server's clock, so the screen can say how long ago a save started.
			'now'            => time(),
			'links'          => array(
				// Only screens WordPress will actually open on this theme; the
				// save response names them itself once it creates menus/widgets.
				'menus'    => current_theme_supports( 'menus' ) ? admin_url( 'nav-menus.php' ) : '',
				'widgets'  => current_theme_supports( 'widgets' ) ? admin_url( 'widgets.php' ) : '',
				'designs'  => \DX_UI\Admin\Dashboard::url( 'designs' ),
				'settings' => admin_url( 'admin.php?page=dx-ui-settings' ),
			),
		);
	}

	/**
	 * Whether this server's save builds the header in Appearance > Menus and
	 * the footer in Appearance > Widgets, or still writes both as template
	 * parts.
	 *
	 * The wizard used to say "the header is built in Appearance > Menus" while
	 * Structure_Repository::save() still wrote template parts: a sentence
	 * about the import that was not true of it. What the save does is a fact
	 * about the save, so the save's own class declares it — a BUILDS_CHROME
	 * constant, array( 'menus' => true, 'widgets' => true ), added in the same
	 * change that makes save() call Header_Menus::install() and
	 * Footer_Widgets::install(). Until then both are false and the screen
	 * describes the template parts it is really going to write. A save that
	 * reports chrome without declaring it is still shown (the wizard reads
	 * the report); this only decides what the screen promises beforehand.
	 *
	 * @return array{menus:bool, widgets:bool}
	 */
	public static function chrome_built(): array {
		$constant = Structure_Repository::class . '::BUILDS_CHROME';
		$declared = defined( $constant ) ? constant( $constant ) : array();
		$declared = is_array( $declared ) ? $declared : array();

		return array(
			'menus'   => ! empty( $declared['menus'] ),
			'widgets' => ! empty( $declared['widgets'] ),
		);
	}

	/**
	 * The engine the site-from-menu crawl rebuilds pages with, and whether it
	 * can — never the key itself.
	 *
	 * Asked of Live_Page_Restyler::engine() rather than read from the
	 * active-engine setting, because the two can still differ. The restyler
	 * uses the engine chosen in Settings (or the one `dx_ui_restyle_engine`
	 * names) whenever it has an API key. Only when it has none does the
	 * restyler fall back to DeepSeek, and only if a DeepSeek key is saved;
	 * otherwise no engine runs. The screen has to name the engine that will
	 * actually spend the credit, so it asks the code that will choose it.
	 *
	 * With no engine able to run, the answer is the active engine marked not
	 * ready, so the screen can say whose key is missing rather than that no
	 * engine exists.
	 *
	 * @return array<string, mixed>
	 */
	public static function crawl_engine(): array {
		$settings = Options::get_public();
		$active   = (string) ( $settings['active_engine'] ?? '' );
		$engine   = ( new Live_Page_Restyler() )->engine();
		$id       = is_wp_error( $engine ) ? $active : $engine->get_id();

		$crawl = self::describe_engine( $id, $settings );
		if ( is_wp_error( $engine ) ) {
			// Whatever Options says about its key, the restyler cannot run it.
			$crawl['ready'] = false;
		}
		// The same switch Site_From_Menu::prepare() asks; with no key the
		// restyle fails and every page falls back to the deterministic pass.
		$crawl['ai']        = $crawl['ready'] && (bool) apply_filters( 'dx_ui_crawl_use_ai', true, 0 );
		$crawl['preferred'] = $id !== '' && $active !== '' && $id !== $active;
		$crawl['active']    = self::describe_engine( $active, $settings );
		// How the menu pages are built on this site ('design' unless a filter asks for 'ai').
		$crawl['pages']     = \DX_UI\Structures\Site_From_Menu::engine( array(), 0 );

		return $crawl;
	}

	/**
	 * @param array<string, mixed> $settings Options::get_public() — secrets masked.
	 * @return array{id:string, name:string, model:string, model_label:string, ready:bool}
	 */
	private static function describe_engine( string $id, array $settings ): array {
		$map = array(
			'claude'   => array( 'Claude', 'anthropic_api_key', 'anthropic_model' ),
			'openai'   => array( 'OpenAI', 'openai_api_key', 'openai_model' ),
			'grok'     => array( 'Grok', 'xai_api_key', 'grok_model' ),
			'deepseek' => array( 'DeepSeek', 'deepseek_api_key', 'deepseek_model' ),
		);
		if ( ! isset( $map[ $id ] ) ) {
			return array(
				'id'          => '',
				'name'        => '',
				'model'       => '',
				'model_label' => '',
				'ready'       => false,
			);
		}
		list( $name, $key_field, $model_field ) = $map[ $id ];

		$model = Engine_Factory::resolve_model( (string) ( $settings[ $model_field ] ?? '' ) );
		$label = $model;
		foreach ( Engine_Factory::catalog() as $provider ) {
			if ( ( $provider['id'] ?? '' ) !== $id ) {
				continue;
			}
			foreach ( (array) ( $provider['models'] ?? array() ) as $row ) {
				if ( is_array( $row ) && ( $row['id'] ?? '' ) === $model ) {
					// "Claude Sonnet 5 (recommended)" names the model; the
					// parenthesis is advice for the Settings picker.
					$label = trim( (string) preg_replace( '/\s*\([^)]*\)\s*$/', '', (string) ( $row['label'] ?? $model ) ) );
				}
			}
		}

		return array(
			'id'          => $id,
			'name'        => $name,
			'model'       => $model,
			'model_label' => $label !== '' ? $label : $model,
			'ready'       => ! empty( $settings[ $key_field . '_configured' ] ),
		);
	}

	public function crawl_step( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		$progress = Crawl_Job::advance( (string) $request->get_param( 'job' ), Crawl_Job::REQUEST_BUDGET );
		if ( ( $progress['error'] ?? '' ) === 'missing' ) {
			return new \WP_Error( 'dx_ui_crawl_job', __( 'This crawl is no longer available. Start the import again.', 'dx-ui' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response( self::client_progress( $progress ) );
	}

	public function crawl_status( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		$state = Crawl_Job::load( (string) $request->get_param( 'job' ) );
		if ( $state === null ) {
			return new \WP_Error( 'dx_ui_crawl_job', __( 'This crawl is no longer available. Start the import again.', 'dx-ui' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response( self::client_progress( Crawl_Job::progress( $state ) ) );
	}

	/**
	 * A crawl's progress as the wizard reads it: once the job is done, its
	 * result carries the same page links and header/footer report a save
	 * answers with, because the finishing pass is what rebuilds the header's
	 * menus with the new pages.
	 *
	 * @param array<string, mixed> $progress Crawl_Job::progress().
	 * @return array<string, mixed>
	 */
	private static function client_progress( array $progress ): array {
		if ( ! is_array( $progress['result'] ?? null ) ) {
			return $progress;
		}
		$result = $progress['result'];
		if ( is_array( $result['pages_created'] ?? null ) ) {
			$result['pages_created'] = self::page_links( $result['pages_created'] );
		}
		if ( is_array( $result['chrome'] ?? null ) ) {
			$result['chrome'] = self::chrome_report( $result['chrome'], is_array( $result['chrome_mode'] ?? null ) ? $result['chrome_mode'] : array() );
		}
		if ( is_array( $result['checked_pages'] ?? null ) ) {
			$result['audits'] = self::page_audits( $result['checked_pages'] );
		}
		$progress['result'] = $result;

		return $progress;
	}

	/**
	 * What the import checks found on pages of an import other than its Home, a page each: its title, its links and the checks
	 * as the design's Pages tab shows them (Design_Status::checks()). A page they found nothing on, or one that is gone, is left
	 * out.
	 *
	 * @param array<int, mixed> $ids
	 * @return array<int, array<string, mixed>>
	 */
	public static function page_audits( array $ids ): array {
		$out = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$checks = $id > 0 && get_post( $id ) !== null ? \DX_UI\Design\Design_Status::checks( $id, true ) : null;
			if ( null === $checks || $checks['found'] < 1 ) {
				continue;
			}
			$out[] = array(
				'id'     => $id,
				'title'  => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
				'edit'   => (string) get_edit_post_link( $id, 'raw' ),
				'view'   => (string) get_permalink( $id ),
				'checks' => $checks,
			);
		}

		return $out;
	}

	/**
	 * Edit and view links for the pages a crawl created, so the summary links
	 * to each one without guessing the admin or permalink structure.
	 *
	 * @param array<int, mixed> $pages Rows of id, label, path.
	 * @return array<int, mixed>
	 */
	private static function page_links( array $pages ): array {
		foreach ( $pages as $i => $row ) {
			$id = is_array( $row ) ? (int) ( $row['id'] ?? 0 ) : 0;
			if ( $id < 1 || get_post( $id ) === null ) {
				continue;
			}
			$pages[ $i ]['edit'] = (string) get_edit_post_link( $id, 'raw' );
			$pages[ $i ]['view'] = (string) get_permalink( $id );
		}

		return $pages;
	}

	/**
	 * What an import did with the site's header and footer, in the one shape
	 * the wizard's "header menus" and "footer widgets" phases read.
	 *
	 * The header is built in Appearance > Menus (Header_Menus::install()) and
	 * the footer in Appearance > Widgets (Footer_Widgets::install()), and each
	 * answers in its own terms: menus as location => term id, areas as
	 * area id => widget ids. Read raw, a term id would show as an item count.
	 * So the save passes both answers here under `header` and `footer`, and
	 * this names each menu, counts its items, names each area as the Widgets
	 * screen does, and says how many of someone's widgets were moved to
	 * Inactive Widgets (they are never deleted).
	 *
	 * A part that is absent was not reported and the wizard says so; an empty
	 * list means the design had none to create. A report already in this
	 * shape (the crawl's finishing pass may hand one back) passes through.
	 *
	 * What changed for other designs is said too, in `notices` (one sentence
	 * each) and in fields of its own: the design whose header was the site's
	 * until now (`header_replaced`), a location that keeps a person's own
	 * menu, which the header then draws instead of the design's
	 * (`locations_kept`, and the menu row's location label says it), a
	 * one-page import that left the site's header as it was (`site_kept`),
	 * and the design whose footer stood in the widget areas until now and
	 * whose pages keep it as a template part (`footer_replaced`).
	 *
	 * The header and footer choice (Chrome_Choice) comes with it when given:
	 * `mode` (install or keep), `mode_reason` and `mode_message`. A kept
	 * header or footer is no error — the part stays, and Menus or Widgets
	 * were not touched: `menus_kept` / `widgets_kept` hold the sentence, and
	 * there is no `menus` / `widgets` list, since none was written.
	 *
	 * @param array<string, mixed> $raw  header => Header_Menus::install(), footer => Footer_Widgets::install(),
	 *                                   either a \WP_Error or an array with `error`, or absent.
	 * @param array<string, mixed> $mode Chrome_Choice::resolve() (save()'s chrome_mode), or [].
	 * @return array<string, mixed>
	 */
	public static function chrome_report( array $raw, array $mode = array() ): array {
		if ( array_key_exists( 'menus', $raw ) || array_key_exists( 'widgets', $raw ) ) {
			return $raw;
		}
		$out     = array(
			'menus_url'   => admin_url( 'nav-menus.php' ),
			'widgets_url' => admin_url( 'widgets.php' ),
		);
		if ( '' !== (string) ( $mode['mode'] ?? '' ) ) {
			$out['mode']         = (string) $mode['mode'];
			$out['mode_reason']  = (string) ( $mode['reason'] ?? '' );
			$out['mode_message'] = (string) ( $mode['message'] ?? '' );
		}
		$notices = array();
		$name_of = static function ( array $source ): string {
			$title = trim( (string) ( $source['title'] ?? '' ) );

			return $title !== '' ? $title : (string) preg_replace( '/\.zip$/i', '', (string) ( $source['source'] ?? $source['archive'] ?? '' ) );
		};

		if ( array_key_exists( 'header', $raw ) ) {
			$header = $raw['header'];
			if ( is_wp_error( $header ) ) {
				$out['menus_error'] = $header->get_error_message();
			} elseif ( is_array( $header ) && 'kept' === ( $header['error'] ?? '' ) ) {
				$out['menus_kept'] = (string) ( $header['message'] ?? '' );
			} elseif ( is_array( $header ) && is_string( $header['error'] ?? null ) && $header['error'] !== '' && $header['error'] !== 'no_header' ) {
				$out['menus_error'] = (string) ( $header['message'] ?? $header['error'] );
			} else {
				$out['menus'] = array();
				$labels       = get_registered_nav_menus();
				$kept         = is_array( $header ) ? array_map( 'intval', (array) ( $header['locations_kept'] ?? array() ) ) : array();
				$site_kept    = is_array( $header ) ? (array) ( $header['site_kept'] ?? array() ) : array();
				foreach ( is_array( $header ) ? (array) ( $header['menus'] ?? array() ) : array() as $location => $menu_id ) {
					$term = wp_get_nav_menu_object( (int) $menu_id );
					if ( ! $term instanceof \WP_Term ) {
						continue;
					}
					// The items themselves rather than the term's count, which a
					// write earlier in this request may have left stale in cache.
					$items = wp_get_nav_menu_items( $term->term_id, array( 'update_post_term_cache' => false ) );
					$label = (string) ( $labels[ $location ] ?? $location );
					$row   = array(
						'id'             => (int) $term->term_id,
						// Term names are stored entity-escaped ("A &amp; B").
						'name'           => wp_specialchars_decode( $term->name, ENT_QUOTES ),
						'location'       => (string) $location,
						'location_label' => $label,
						'items'          => is_array( $items ) ? count( $items ) : 0,
						'edit_url'       => admin_url( 'nav-menus.php?action=edit&menu=' . (int) $term->term_id ),
					);
					$theirs = isset( $kept[ $location ] ) ? wp_get_nav_menu_object( (int) $kept[ $location ] ) : false;
					if ( $theirs instanceof \WP_Term ) {
						// The location keeps a person's own menu, and the site's
						// header draws it: this design's page no longer shows
						// the design's items until the location is given this menu.
						$their_name            = wp_specialchars_decode( $theirs->name, ENT_QUOTES );
						$row['renders']        = $their_name;
						$row['location_label'] = sprintf(
							/* translators: 1: menu location name, 2: the menu assigned to it. */
							__( 'not in %1$s, which keeps “%2$s”', 'dx-ui' ),
							$label,
							$their_name
						);
						$out['locations_kept'][] = array(
							'location'       => (string) $location,
							'location_label' => $label,
							'menu'           => $their_name,
							'menu_id'        => (int) $theirs->term_id,
						);
						$notices[] = sprintf(
							/* translators: 1: menu location name, 2: the person's menu, 3: the design's menu. */
							__( '%1$s keeps your menu “%2$s”, so the header shows it instead of the design\'s “%3$s”. Assign “%3$s” to %1$s in Appearance › Menus › Manage Locations to show the design\'s items.', 'dx-ui' ),
							$label,
							$their_name,
							$row['name']
						);
					} elseif ( $site_kept !== array() ) {
						$row['location_label'] = __( 'this page\'s header', 'dx-ui' );
					}
					$out['menus'][] = $row;
				}
				if ( is_array( $header ) && ! empty( $header['logo']['set'] ) ) {
					$out['logo_set'] = true;
				}
				foreach ( is_array( $header ) ? (array) ( $header['locations_released'] ?? array() ) : array() as $location => $menu_id ) {
					$term = wp_get_nav_menu_object( (int) $menu_id );
					$name = $term instanceof \WP_Term ? wp_specialchars_decode( $term->name, ENT_QUOTES ) : '#' . (int) $menu_id;
					$out['locations_released'][] = array(
						'location'       => (string) $location,
						'location_label' => (string) ( $labels[ $location ] ?? $location ),
						'menu'           => $name,
						'menu_id'        => (int) $menu_id,
					);
					$notices[] = sprintf(
						/* translators: 1: menu location name, 2: the menu that was assigned to it. */
						__( '%1$s no longer shows “%2$s”, the menu of the header installed before: this design has nothing there. The menu itself is kept in Appearance › Menus.', 'dx-ui' ),
						(string) ( $labels[ $location ] ?? $location ),
						$name
					);
				}
				if ( is_array( $header ) && ! empty( $header['replaced'] ) && is_array( $header['replaced'] ) ) {
					$out['header_replaced'] = array(
						'title'   => $name_of( $header['replaced'] ),
						'page_id' => (int) ( $header['replaced']['page_id'] ?? 0 ),
					);
					$notices[] = sprintf(
						/* translators: %s: title of the design whose header was the site's. */
						__( 'The theme\'s menu locations showed the header menus of “%1$s” until now; they show this design\'s now. The pages of “%1$s” keep their own header.', 'dx-ui' ),
						$out['header_replaced']['title']
					);
				}
				if ( $site_kept !== array() ) {
					$out['site_kept'] = array(
						'title'   => $name_of( $site_kept ),
						'page_id' => (int) ( $site_kept['page_id'] ?? 0 ),
					);
					$notices[] = sprintf(
						/* translators: %s: title of the design whose header is the site's. */
						__( 'This page\'s header menus were created for this page only; the site\'s header stays that of “%s”.', 'dx-ui' ),
						$out['site_kept']['title']
					);
				}
			}
		}

		if ( array_key_exists( 'footer', $raw ) ) {
			global $wp_registered_sidebars;

			$footer = $raw['footer'];
			if ( is_wp_error( $footer ) ) {
				$out['widgets_error'] = $footer->get_error_message();
			} elseif ( is_array( $footer ) && 'kept' === ( $footer['error'] ?? '' ) ) {
				$out['widgets_kept'] = (string) ( $footer['message'] ?? '' );
			} elseif ( is_array( $footer ) && is_string( $footer['error'] ?? null ) && $footer['error'] !== '' && $footer['error'] !== 'no_footer' ) {
				$out['widgets_error'] = (string) ( $footer['message'] ?? $footer['error'] );
			} else {
				// `no_footer`: the design's footer had nothing to put in an area.
				$out['widgets'] = array();
				foreach ( is_array( $footer ) ? (array) ( $footer['areas'] ?? array() ) : array() as $area => $ids ) {
					$area             = (string) $area;
					$out['widgets'][] = array(
						'area'    => $area,
						'name'    => (string) ( $wp_registered_sidebars[ $area ]['name'] ?? $area ),
						'widgets' => count( (array) $ids ),
					);
				}
				if ( is_array( $footer ) ) {
					$out['widgets_moved'] = count( (array) ( $footer['inactive'] ?? array() ) );
				}
				if ( is_array( $footer ) && ! empty( $footer['replaced'] ) && is_array( $footer['replaced'] ) ) {
					$handed                 = is_array( $footer['handed_back'] ?? null ) ? $footer['handed_back'] : array();
					$out['footer_replaced'] = array(
						'title'       => $name_of( $footer['replaced'] ),
						'page_id'     => (int) ( $footer['replaced']['page_id'] ?? 0 ),
						// Its pages that keep its footer as a template part.
						'pages'       => array_map( 'intval', (array) ( $handed['pages'] ?? array() ) ),
						'part_id'     => (int) ( $handed['part_id'] ?? 0 ),
					);
					$notices[] = $out['footer_replaced']['pages'] !== array()
						? sprintf(
							/* translators: 1: title of the design whose footer stood in the widget areas, 2: number of its pages. */
							_n(
								'The widget areas held the footer of “%1$s” until now; its %2$d page keeps that footer as a template part (Appearance › Editor › Patterns).',
								'The widget areas held the footer of “%1$s” until now; its %2$d pages keep that footer as a template part (Appearance › Editor › Patterns).',
								count( $out['footer_replaced']['pages'] ),
								'dx-ui'
							),
							$out['footer_replaced']['title'],
							count( $out['footer_replaced']['pages'] )
						)
						: sprintf(
							/* translators: %s: title of the design whose footer stood in the widget areas. */
							__( 'The widget areas held the footer of “%s” until now; no page shows it any more.', 'dx-ui' ),
							$out['footer_replaced']['title']
						);
				}
			}
		}

		if ( $notices !== array() ) {
			$out['notices'] = $notices;
		}

		return $out;
	}

	/**
	 * Whose header and footer the site shows now, for the import screen to
	 * say before a save what it will change: the design installed last as
	 * the site's header (its menus hold the theme locations), and the design
	 * whose footer the widget areas hold — each with its title, archive,
	 * page_id, owner key, whether its page is still there (`live`) and the
	 * page's view and edit links (Chrome_Choice::owners()); the footer also
	 * with whether any of its pages shows it as the site footer block
	 * (`held`: installing another design's footer gives those pages theirs
	 * back as a template part). [] for an area no import installed.
	 *
	 * @param array{header:array<string, mixed>, footer:array<string, mixed>}|null $owners Chrome_Choice::owners(); null reads them.
	 * @return array{header:array<string, mixed>, footer:array<string, mixed>}
	 */
	public static function chrome_owner( ?array $owners = null ): array {
		$owners = $owners ?? \DX_UI\Chrome\Chrome_Choice::owners();
		$out    = array(
			'header' => (array) ( $owners['header'] ?? array() ),
			'footer' => (array) ( $owners['footer'] ?? array() ),
		);
		if ( $out['footer'] !== array() ) {
			$out['footer']['held'] = \DX_UI\Chrome\Footer_Widgets::holders( null, 1 ) !== array();
		}

		return $out;
	}

	public function permissions(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * For the routes that import: they publish the design's HTML, CSS and
	 * JavaScript, so they need what WordPress itself requires for that —
	 * unfiltered_html, on top of manage_options.
	 *
	 * Without it, an import on a real site went wrong two ways at once. KSES
	 * runs on every post the import writes for a user who lacks the
	 * capability (a site admin on multisite, any site with
	 * DISALLOW_UNFILTERED_HTML), and removed the design's SVG, inputs,
	 * selects, iframes and a third of its CSS — measured, 21 of 21 pages
	 * changed. And the design's CSS and JavaScript FILES are not posts, so
	 * KSES never saw them: a user WordPress trusts with neither could publish
	 * script to every visitor. The error says which of the two is missing.
	 *
	 * @return true|\WP_Error
	 */
	public function publish_permissions(): bool|\WP_Error {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			return new \WP_Error(
				'dx_ui_unfiltered_html',
				self::unfiltered_html_message(),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * Why this user may not import, in the words the import routes refuse
	 * with — the import screen shows the same sentence before anything is
	 * uploaded (import_info_payload()).
	 */
	public static function unfiltered_html_message(): string {
		return is_multisite()
			? __( 'Importing a design publishes its HTML, CSS and JavaScript, which on a multisite network only a Super Admin may do. Ask a Super Admin to run the import.', 'dx-ui' )
			: __( 'Importing a design publishes its HTML, CSS and JavaScript, and this site does not allow your account to publish unfiltered HTML (DISALLOW_UNFILTERED_HTML may be set in wp-config.php).', 'dx-ui' );
	}

	public function process_source( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		self::admin_memory();
		if ( ! self::in_rounds( $request ) ) {
			$source = $this->resolve_source( $request );

			return is_wp_error( $source ) ? $source : $this->source_response( $source, '' );
		}
		/*
		 * In rounds. Reading an archive adds every picture and font it names to the media library, and WordPress cuts each
		 * picture into every size the site registers: Charter Construction's 413 pictures took 20 minutes in this one request,
		 * and WP Engine ends a request after 60 seconds. So the import screen uploads the archive once — it waits on the server
		 * (staged()) — and asks again with its token while the answer says `continue`: each round adds files for
		 * round_budget() seconds (Asset_Harvester::in_round()), without their sizes (Pending_Sizes, made after the save), and
		 * the round that finds them all reads the design as before. generate-block and save-pattern read the same archive by
		 * the same token instead of a second upload.
		 */
		$job = $this->staged( $request );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		if ( ! self::round_lock( (string) $job['token'] ) ) {
			return self::round_busy( (string) $job['token'] );
		}
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- disabled on some hosts.
		}
		// The round is counted from the request's start (WordPress's own timer): copying and unpacking the archive come out of it too.
		Asset_Harvester::in_round( self::round_budget(), microtime( true ) - timer_float() );
		// The files earlier rounds added are not looked for again (Asset_Harvester::carry()).
		Asset_Harvester::carry( is_array( $job['state']['harvested'] ?? null ) ? $job['state']['harvested'] : array() );
		try {
			$source = Pending_Sizes::defer( fn() => $this->resolve_source( $request ) );
		} catch ( Harvest_Paused $paused ) {
			self::keep_harvested( $job );

			return rest_ensure_response(
				array(
					'state'   => 'continue',
					'stage'   => (string) $job['token'],
					'harvest' => array(
						'done'  => $paused->done,
						'total' => $paused->total,
					),
				)
			);
		} finally {
			Asset_Harvester::in_round( 0 );
			self::round_unlock( (string) $job['token'] );
		}
		self::keep_harvested( $job );
		Asset_Harvester::carry( null );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		self::keep_source( $job, $source );

		return $this->source_response( $source, (string) $job['token'] );
	}

	/**
	 * What the read made of the archive, kept beside it for the compile (kept_source()): as an array, never an object, so the
	 * file can only ever be read back as data.
	 *
	 * @param array<string, mixed> $job The import's folder.
	 */
	private static function keep_source( array $job, Source_Document $source ): void {
		// Serialized, not JSON: the design's files are any bytes. Read back as data only (kept_source()).
		file_put_contents( (string) $job['dir'] . '/' . Import_Job::SOURCE, serialize( $source->to_array() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * The read's answer an import in rounds kept (keep_source()), or null.
	 *
	 * @param array<string, mixed> $job The import's folder.
	 */
	private static function kept_source( array $job ): ?Source_Document {
		$file = (string) $job['dir'] . '/' . Import_Job::SOURCE;
		if ( ! is_readable( $file ) ) {
			return null;
		}
		// This import's own file, and no object may come out of it.
		$data = unserialize( (string) file_get_contents( $file ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $data ) || ! isset( $data['kind'], $data['payload'] ) || ! is_array( $data['payload'] ) ) {
			return null;
		}

		return new Source_Document(
			(string) $data['kind'],
			(string) ( $data['title'] ?? '' ),
			$data['payload'],
			is_array( $data['assets'] ?? null ) ? $data['assets'] : array(),
			is_array( $data['logs'] ?? null ) ? $data['logs'] : array()
		);
	}

	/**
	 * The files of the archive added so far, kept with the import for its next round and its compile (Asset_Harvester::carried()).
	 *
	 * @param array<string, mixed> $job The import's folder.
	 */
	private static function keep_harvested( array $job ): void {
		$job['state']              = is_array( $job['state'] ?? null ) ? $job['state'] : array();
		$job['state']['harvested'] = Asset_Harvester::carried();
		Import_Job::save( $job );
	}

	/** The read's answer: the source as the screen needs it, its log lines, and the token of the archive kept on the server. */
	private function source_response( Source_Document $source, string $stage ): WP_REST_Response {
		$logs = array_map(
			static fn( string $message ) => Logger::entry( 'info', $message ),
			$source->logs
		);
		Logger::store( $logs );

		return rest_ensure_response(
			array_filter(
				array(
					'source' => $this->client_source( $source ),
					'logs'   => $logs,
					'state'  => 'done',
					'stage'  => $stage,
				),
				static fn( $value ): bool => $value !== ''
			)
		);
	}

	/** The largest piece an archive is sent in: small enough for any host's request, few enough for a 70 MB archive. */
	private const CHUNK_MAX = 8388608;

	/** The largest archive sent in pieces: what Zip_Extractor would unpack of it anyway is less. */
	private const ARCHIVE_MAX = 1073741824;

	/**
	 * The piece size for upload_chunk(): at most CHUNK_MAX, and four fifths of what PHP takes in one request (upload_max_filesize,
	 * post_max_size) — not wp_max_upload_size(), which a network's media limit (1 MB on WP Engine) lowers for the media library.
	 */
	public static function chunk_bytes(): int {
		$php = array_filter(
			array(
				(int) wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) ),
				(int) wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ),
			)
		);

		return (int) max( 262144, min( self::CHUNK_MAX, $php === array() ? self::CHUNK_MAX : (int) ( min( $php ) * 0.8 ) ) );
	}

	/**
	 * /upload-chunk: an archive sent in pieces, one per request, appended in the import's folder (Transfer\Import_Job) — the first
	 * piece starts it and answers its token (`stage`), the next ones name it. A host takes no request over its upload limit (WP
	 * Engine: 50 MB, Charter Construction's archive is 68), and a 70 MB body alone took a third of a round to arrive and unpack.
	 * Once all the pieces are there the read goes on by the token (process_source()). A piece sent again after its answer was lost
	 * is not appended twice.
	 */
	public function upload_chunk( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		self::admin_memory();
		$files = $request->get_file_params();
		$part  = $files['chunk'] ?? null;
		if ( ! is_array( $part ) ) {
			return Zip_Extractor::upload_error( null ) ?? new \WP_Error( 'dx_ui_chunk', __( 'No piece of the archive came with the request.', 'dx-ui' ), array( 'status' => 400 ) );
		}
		$refused = Zip_Extractor::upload_error( $part );
		if ( null !== $refused ) {
			return $refused;
		}
		$index = absint( $request->get_param( 'index' ) );
		$total = absint( $request->get_param( 'total' ) );
		$size  = absint( $request->get_param( 'size' ) );
		$name  = wp_strip_all_tags( wp_basename( (string) $request->get_param( 'name' ) ) );
		if ( $total < 1 || $index >= $total || $size < 1 || $size > self::ARCHIVE_MAX || ! str_ends_with( strtolower( $name ), '.zip' ) ) {
			return new \WP_Error( 'dx_ui_chunk', __( 'This piece does not belong to a .zip archive that can be sent in pieces.', 'dx-ui' ), array( 'status' => 400 ) );
		}
		$token = strtolower( trim( (string) $request->get_param( 'stage' ) ) );
		if ( $token === '' ) {
			if ( 0 !== $index ) {
				return new \WP_Error( 'dx_ui_chunk', __( 'The archive\'s first piece is missing.', 'dx-ui' ), array( 'status' => 409 ) );
			}
			$job = Import_Job::create(
				(string) $part['tmp_name'],
				$name,
				array( 'design' => true ),
				array(
					'chunks' => array(
						'received' => 1,
						'total'    => $total,
						'size'     => $size,
					),
				)
			);
			if ( is_wp_error( $job ) ) {
				return $job;
			}
		} else {
			$job = Import_Job::open( $token );
			if ( is_wp_error( $job ) ) {
				return $job;
			}
			if ( ! self::round_lock( (string) $job['token'] ) ) {
				return self::round_busy( (string) $job['token'] );
			}
			try {
				$chunks   = is_array( $job['state']['chunks'] ?? null ) ? $job['state']['chunks'] : array();
				$received = (int) ( $chunks['received'] ?? 0 );
				if ( $chunks === array() || (int) ( $chunks['total'] ?? 0 ) !== $total || (int) ( $chunks['size'] ?? 0 ) !== $size || $index > $received ) {
					return new \WP_Error( 'dx_ui_chunk', __( 'A piece of the archive is missing. Send the archive again.', 'dx-ui' ), array( 'status' => 409 ) );
				}
				if ( $index === $received ) {
					if ( ! Import_Job::append( $job, (string) $part['tmp_name'] ) ) {
						return new \WP_Error( 'dx_ui_chunk', __( 'The piece could not be added to the archive on the server.', 'dx-ui' ), array( 'status' => 500 ) );
					}
					$job['state']['chunks']['received'] = $received + 1;
					Import_Job::save( $job );
				}
			} finally {
				self::round_unlock( (string) $job['token'] );
			}
		}
		$received = (int) $job['state']['chunks']['received'];
		$complete = $received >= $total;
		clearstatcache( true, (string) $job['zip'] );
		if ( $complete && (int) filesize( (string) $job['zip'] ) !== $size ) {
			Import_Job::close( $job );

			return new \WP_Error( 'dx_ui_chunk', __( 'The archive arrived with a different size than it has. Send it again.', 'dx-ui' ), array( 'status' => 422 ) );
		}

		return rest_ensure_response(
			array(
				'stage'    => (string) $job['token'],
				'received' => $received,
				'total'    => $total,
				'complete' => $complete,
			)
		);
	}

	/** Seconds a round's lock holds: longer than a round runs, so an older lock belongs to a request the host ended. */
	private const ROUND_LOCK_TTL = 180;

	/**
	 * One request at a time on the rounds of one import: a screen that gave up waiting for a round's answer asks for the next while
	 * the first may still run, and two rounds at once would add the same files twice or write the same pages over each other.
	 * False while another request holds it; a lock older than ROUND_LOCK_TTL is taken over.
	 */
	private static function round_lock( string $token ): bool {
		$key = 'dx_ui_round_lock_' . $token;
		if ( add_option( $key, time(), '', false ) ) {
			return true;
		}
		if ( (int) get_option( $key, 0 ) > time() - self::ROUND_LOCK_TTL ) {
			return false;
		}
		update_option( $key, time(), false );

		return true;
	}

	private static function round_unlock( string $token ): void {
		delete_option( 'dx_ui_round_lock_' . $token );
	}

	/** The answer while another request is on a round of this import: go on after it. */
	private static function round_busy( string $token ): WP_REST_Response {
		return rest_ensure_response(
			array(
				'state' => 'continue',
				'stage' => $token,
				'busy'  => true,
			)
		);
	}

	/**
	 * /media-sizes: a round of the smaller sizes of the pictures an import in rounds added without them (Pending_Sizes).
	 */
	public function media_sizes(): WP_REST_Response {
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- disabled on some hosts.
		}

		return rest_ensure_response( Pending_Sizes::run( self::round_budget() ) );
	}

	/** Whether the screen asked for an import in rounds (`rounds`), for a source type that reads an archive. */
	private static function in_rounds( WP_REST_Request $request ): bool {
		return rest_sanitize_boolean( $request->get_param( 'rounds' ) )
			&& in_array( sanitize_key( (string) $request->get_param( 'source_type' ) ), self::ARCHIVE_MODES, true );
	}

	/**
	 * Seconds one round of an import in rounds adds files for: 20, a third of WP Engine's 60-second limit, like the steps of a
	 * page package's import (Transfer\Page_Import::step_budget()). Filterable: `dx_ui_import_round_seconds`.
	 */
	public static function round_budget(): float {
		return max( 0.01, (float) apply_filters( 'dx_ui_import_round_seconds', 20.0 ) );
	}

	/**
	 * The archive of an import in rounds, kept on the server between its requests (Transfer\Import_Job: a folder of its own under
	 * uploads/dx-ui, behind deny rules, named by a random token, this user's only, removed after a day): the one this request
	 * uploads, or the one its `stage` token names. Read from there by resolve_source().
	 *
	 * @return array<string, mixed>|\WP_Error The job.
	 */
	private function staged( WP_REST_Request $request ): array|\WP_Error {
		$token = strtolower( trim( (string) $request->get_param( 'stage' ) ) );
		if ( $token !== '' ) {
			$job = Import_Job::open( $token );
			// Sent in pieces (upload_chunk()): read only once the last one is there.
			$chunks = is_array( $job ) && is_array( $job['state']['chunks'] ?? null ) ? $job['state']['chunks'] : array();
			if ( $chunks !== array() && (int) ( $chunks['received'] ?? 0 ) < (int) ( $chunks['total'] ?? 0 ) ) {
				return new \WP_Error( 'dx_ui_chunk', __( 'Not all of the archive has arrived yet.', 'dx-ui' ), array( 'status' => 409 ) );
			}
		} else {
			$files = $request->get_file_params();
			$zip   = $files['file'] ?? $files['zip'] ?? null;
			if ( ! is_array( $zip ) ) {
				return Zip_Extractor::upload_error( null ) ?? new \WP_Error( 'dx_ui_zip', __( 'Upload a design archive (.zip).', 'dx-ui' ), array( 'status' => 400 ) );
			}
			$refused = Zip_Extractor::upload_error( $zip );
			if ( null !== $refused ) {
				return $refused;
			}
			// The name as uploaded, not sanitize_file_name()'d: it is half of each page's identity (Structure_Repository::$source_archive).
			$job = Import_Job::create( (string) $zip['tmp_name'], wp_strip_all_tags( wp_basename( (string) $zip['name'] ) ), array( 'design' => true ), array() );
		}
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		$this->staged = array(
			'name'     => (string) $job['name'],
			'tmp_name' => (string) $job['zip'],
			'error'    => UPLOAD_ERR_OK,
			'size'     => (int) filesize( (string) $job['zip'] ),
		);

		return $job;
	}

	public function generate_block( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		self::admin_memory();
		// An import in rounds compiles the archive its read kept on the server (process_source()), not a second upload of it.
		if ( (string) $request->get_param( 'stage' ) !== '' ) {
			$job = $this->staged( $request );
			if ( is_wp_error( $job ) ) {
				return $job;
			}
		}
		// What the read's last round made of the archive, kept beside it (keep_source()): reading it all again took 33 of the
		// compile's 51 seconds on Charter Construction.
		$source = isset( $job ) ? self::kept_source( $job ) : null;
		if ( null === $source ) {
			if ( isset( $job ) ) {
				// The read's files as its rounds added them: the compile reads the archive again without looking each one up.
				Asset_Harvester::carry( is_array( $job['state']['harvested'] ?? null ) ? $job['state']['harvested'] : array() );
			}
			try {
				$source = null !== $this->staged ? Pending_Sizes::defer( fn() => $this->resolve_source( $request ) ) : $this->resolve_source( $request );
			} finally {
				Asset_Harvester::carry( null );
			}
		}
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}

		$logs    = array();
		$chunk   = $request->get_param( 'chunk' );
		$index   = null;
		if ( $chunk !== null && $chunk !== '' ) {
			$index = absint( $chunk );
		}

		$compiler = new Source_Compiler();
		$native   = array();
		$fidelity = Fidelity_Gate::normalize_mode( (string) $request->get_param( 'fidelity' ) );
		if ( $index === null && $compiler->can_compile( $source ) ) {
			$native = $compiler->compile( $source );
			if ( ! empty( $native['structures'] ) ) {
				$logs[] = Logger::entry(
					'info',
					sprintf(
						'Compiled the ZIP to Gutenberg from source (%d sections).',
						count( $native['structures'] )
					)
				);
				$native = $this->maybe_refine_pass( $native, $fidelity, $logs );
			} else {
				return new \WP_Error(
					'dx_ui_source_compile',
					__( 'This ZIP compiled to no Gutenberg blocks. Use a Lovable/Vite source archive with src/pages or src/routes — a dist-only export cannot be split into editable blocks.', 'dx-ui' ),
					array( 'status' => 422 )
				);
			}
		}

		$result = $native;
		if ( empty( $result['structures'] ) ) {
			$engine = Engine_Factory::make();
			if ( is_wp_error( $engine ) ) {
				return $engine;
			}
			$logs[] = Logger::entry( 'info', 'Routing to ' . $engine->get_label() );
			$result = ( new Chunked_Generator( $engine ) )->generate(
				$source,
				(string) $request->get_param( 'notes' ),
				$index
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			// LLM-only path: still attach a confidence assessment for the UI.
			$result['fidelity_score'] = Fidelity_Confidence::assess( $result, $fidelity );
			$result['fidelity_mode']  = $fidelity;
		}

		$mapper   = new Gutenberg_Mapper();
		$combined = (string) ( $result['gutenberg_markup'] ?? '' );
		if ( $combined === '' || ! str_contains( $combined, '<!-- wp:' ) ) {
			foreach ( is_array( $result['structures'] ?? null ) ? $result['structures'] : array() as $structure ) {
				if ( is_array( $structure ) ) {
					$combined .= "\n" . (string) ( $structure['gutenberg_markup'] ?? '' );
				}
			}
		}
		$markup = $mapper->validate( $combined );
		if ( is_wp_error( $markup ) ) {
			return $markup;
		}
		// A YouTube player an engine wrote is made the team's way (a facade, not a live player): Video_Facade.
		$markup = \DX_UI\Compiler\Video_Facade::rewrite( $markup );

		if ( str_contains( (string) ( $result['gutenberg_markup'] ?? '' ), '<!-- wp:' ) ) {
			$result['gutenberg_markup'] = $markup;
		}

		$harvest  = is_array( $source->payload['harvest'] ?? null ) ? $source->payload['harvest'] : array();
		$is_final = empty( $result['chunk'] )
			|| (int) ( $result['chunk']['index'] ?? 0 ) === ( (int) ( $result['chunk']['total'] ?? 1 ) - 1 );
		if ( $is_final && ( $result['compiler'] ?? '' ) !== 'source' ) {
			$design = (string) ( $source->payload['design_css'] ?? '' );
			$sheet  = trim( $design . "\n" . (string) ( $harvest['css'] ?? '' ) );
			if ( $sheet !== '' ) {
				$result['custom_css'] = trim( $sheet . "\n" . (string) ( $result['custom_css'] ?? '' ) );
			}
		}
		$result['design_assets'] = $harvest;
		if ( ( $result['compiler'] ?? '' ) === 'source' && Tailwind_Purger::engine_available() ) {
			$raw_theme = (string) ( $result['design_css_raw'] ?? '' );
			$unresolved = ( new Tailwind_Purger() )->unresolved(
				$markup . ' ' . (string) ( $result['wrapper_class'] ?? '' ),
				$raw_theme
			);
			$result['unresolved_utilities'] = array_slice( $unresolved, 0, 80 );
			if ( $unresolved !== array() ) {
				$logs[] = Logger::entry(
					'warning',
					sprintf(
						'%d Tailwind utilities could not be compiled (first: %s).',
						count( $unresolved ),
						(string) $unresolved[0]
					)
				);
			}
		}
		// The skip link and the box under a fixed header open the page: the screen lists them with no piece of their own, and the save
		// makes no pattern of them (Section_Library::opening_pieces()). Only the page's first pieces can be them, not a later chunk's.
		if ( (int) ( $result['chunk']['index'] ?? 0 ) === 0 && is_array( $result['structures'] ?? null ) ) {
			foreach ( array_keys( Section_Library::opening_pieces( $result['structures'] ) ) as $key ) {
				$result['structures'][ $key ]['opens_page'] = true;
			}
		}
		$logs[] = Logger::entry(
			'info',
			isset( $result['chunk'] )
				? sprintf( 'Generated chunk %d/%d (%s)', (int) $result['chunk']['index'] + 1, (int) $result['chunk']['total'], (string) $result['chunk']['title'] )
				: 'Generated ' . $result['block_title']
		);
		Logger::store( $logs );
		if ( isset( $job ) ) {
			$result = self::keep_pages( $job, $result );
		}

		return rest_ensure_response(
			array(
				'result' => $result,
				'source' => $this->client_source( $source ),
				'logs'   => $logs,
			)
		);
	}

	/**
	 * An import in rounds keeps the design's other pages beside its archive (Import_Job::COMPILED_PAGES) and sends the screen their
	 * names only: it shows none of them, and the save takes them from there (save_round_locked()). Charter Construction's 95 pages
	 * are 44 of the compile's 49 MB, which went to the browser and back in the save's request — a body over the 50 MB a host
	 * accepts by default, and a 49 MB JSON for PHP to decode.
	 *
	 * @param array<string, mixed> $job    The import's folder.
	 * @param array<string, mixed> $result The compile result.
	 * @return array<string, mixed> The result the screen gets.
	 */
	private static function keep_pages( array $job, array $result ): array {
		$pages = is_array( $result['pages'] ?? null ) ? $result['pages'] : array();
		$file  = (string) $job['dir'] . '/' . Import_Job::COMPILED_PAGES;
		$json  = $pages !== array() ? wp_json_encode( $pages ) : false;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( ! is_string( $json ) || false === file_put_contents( $file, $json ) ) {
			return $result;
		}
		$result['pages']      = array_map(
			static fn( $page ): array => is_array( $page ) ? array_intersect_key( $page, array_flip( array( 'slug', 'block_title', 'route', 'name' ) ) ) : array(),
			array_values( $pages )
		);
		$result['pages_kept'] = count( $pages );

		return $result;
	}

	/** A save's status record lives this long — long enough for any save to end and be asked about. */
	private const SAVE_STATUS_TTL = HOUR_IN_SECONDS;

	/**
	 * Save an import, keeping a record of how the save is going.
	 *
	 * The save is one request, and on shared hosting it can outlive the proxy
	 * in front of PHP: nginx, Cloudflare (100 s) or LiteSpeed answers 502/504
	 * and the browser never hears the real answer, while PHP carries on and
	 * finishes. The wizard used to offer "Try again" at that point — and for a
	 * whole-site import the second save planned a second crawl of the same
	 * menu, which WP-Cron then ran next to the first: every menu page fetched,
	 * rebuilt with AI and saved twice. Observed on this site: two saves 4 s
	 * apart left two jobs for one page, and both ran to the end.
	 *
	 * So the wizard sends a random `import_token` with the save, and this
	 * keeps a per-user status record under it — running, then done with the
	 * whole answer, or failed with the error — that /save-status reads. A lost
	 * answer is then fetched instead of repeated, and the crawl the save
	 * planned is the one the wizard drives. The record is a transient, which
	 * every host has (the options table, or the object cache when there is
	 * one). A save without a token (the command line, an older screen) is
	 * saved exactly as before.
	 */
	public function save_pattern( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		self::admin_memory();
		$token = self::save_token( (string) $request->get_param( 'import_token' ) );
		if ( $token === '' ) {
			return $this->save_step( $request );
		}
		$user = get_current_user_id();
		self::put_save_status(
			$token,
			$user,
			array(
				'state'   => 'running',
				'started' => time(),
			)
		);
		/*
		 * A proxy giving up closes the connection; PHP must not stop half-way
		 * through the writes when it notices, or the page would be saved and
		 * its crawl never planned. The same rule Crawl_Job::advance() follows.
		 */
		ignore_user_abort( true );
		/*
		 * A whole site is one save (13 pages of a Claude Design package: 85 s on a
		 * local machine), longer than the 30 s many hosts give PHP. Lifted where
		 * the host allows it, as generate_block() does. A host that ends the
		 * request anyway is what the record and the wizard's wait are for.
		 */
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- disabled on some hosts.
		}
		// A fatal error (memory, max_execution_time) ends the request without
		// reaching the lines below; the record must still say it stopped.
		register_shutdown_function( array( self::class, 'save_interrupted' ), $token, $user );

		$response = $this->save_step( $request );
		if ( is_wp_error( $response ) ) {
			$data = $response->get_error_data();
			self::put_save_status(
				$token,
				$user,
				array(
					'state'    => 'failed',
					'finished' => time(),
					'code'     => (string) $response->get_error_code(),
					'message'  => $response->get_error_message(),
					'status'   => is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0,
				)
			);

			return $response;
		}
		$answer = $response->get_data();
		if ( is_array( $answer ) && 'continue' === ( $answer['state'] ?? '' ) ) {
			// A round of a save in rounds: the next one goes on from here, and a screen that lost this answer is told so.
			self::put_save_status(
				$token,
				$user,
				array(
					'state'    => 'continue',
					'finished' => time(),
					'payload'  => $answer,
				)
			);

			return $response;
		}
		self::put_save_status(
			$token,
			$user,
			array(
				'state'    => 'done',
				'finished' => time(),
				// The whole answer, so a wizard that lost it carries on as if
				// it had arrived: page links, audit, chrome report, crawl job.
				'payload'  => $answer,
			)
		);

		return $response;
	}

	/** The save as the screen asked for it: in rounds (save_in_rounds()), or at once (save_now()). */
	private function save_step( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		return rest_sanitize_boolean( $request->get_param( 'rounds' ) ) && (string) $request->get_param( 'stage' ) !== ''
			? $this->save_in_rounds( $request )
			: $this->save_now( $request );
	}

	/**
	 * One round of an import's save in rounds (Structure_Repository::save_round()). The first round's request carries the compile
	 * result, as a save at once does; what save() is given (save_input()) is kept beside the archive (SAVE_INPUT in the import's
	 * folder, Transfer\Import_Job), and each following round — `save_round: continue` and the same `stage` — reads it there with
	 * the state the round before left. The answer is `state: continue` with the pages written so far, until the last round answers
	 * as a save at once does (saved()); the import's folder goes then.
	 */
	private function save_in_rounds( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		$job = $this->staged( $request );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		$token = (string) $job['token'];
		if ( ! self::round_lock( $token ) ) {
			return self::round_busy( $token );
		}
		try {
			return $this->save_round_locked( $request, $job );
		} finally {
			self::round_unlock( $token );
		}
	}

	/**
	 * save_in_rounds() with the import's lock held.
	 *
	 * @param array<string, mixed> $job The import's folder (Transfer\Import_Job).
	 */
	private function save_round_locked( WP_REST_Request $request, array $job ): WP_REST_Response|\WP_Error {
		$kept  = (string) $job['dir'] . '/' . Import_Job::SAVE_INPUT;
		$state = is_array( $job['state'] ?? null ) ? $job['state'] : array();
		if ( 'continue' === (string) $request->get_param( 'save_round' ) ) {
			$input = is_readable( $kept ) ? json_decode( (string) file_get_contents( $kept ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( ! is_array( $input ) || ! is_array( $state['save'] ?? null ) ) {
				return new \WP_Error( 'dx_ui_save_rounds', __( 'The save was not found on the server to go on with. Save again: the pages written so far are updated in place.', 'dx-ui' ), array( 'status' => 409 ) );
			}
		} else {
			$input = $this->save_input( $request );
			if ( $input['structures'] === array() ) {
				return $this->save_now( $request );
			}
			// The design's other pages as the compile left them on the server (keep_pages()), not the names the screen got.
			$compiled = (string) $job['dir'] . '/' . Import_Job::COMPILED_PAGES;
			if ( is_readable( $compiled ) ) {
				$pages          = json_decode( (string) file_get_contents( $compiled ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$input['pages'] = is_array( $pages ) ? $pages : $input['pages'];
			}
			$encoded = wp_json_encode( $input );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( ! is_string( $encoded ) || false === file_put_contents( $kept, $encoded ) ) {
				return new \WP_Error( 'dx_ui_save_rounds', __( 'The save could not be kept on the server between its steps (wp-content/uploads is not writable).', 'dx-ui' ), array( 'status' => 500 ) );
			}
			$state = array_merge(
				$state,
				array(
					'save'   => array(),
					'synced' => filter_var( $request->get_param( 'synced' ), FILTER_VALIDATE_BOOLEAN ),
				)
			);
		}
		$round = ( new Structure_Repository() )->save_round( $input, (array) $state['save'], self::round_budget() );
		if ( is_wp_error( $round ) ) {
			return $round;
		}
		if ( empty( $round['done'] ) ) {
			$state['save'] = $round;
			$job['state']  = $state;
			Import_Job::save( $job );

			return rest_ensure_response(
				array(
					'state' => 'continue',
					'stage' => (string) $job['token'],
					'pages' => is_array( $round['pages'] ?? null ) ? $round['pages'] : array(),
					// Which of the finishing steps comes next, once every page is written (the screen's progress).
					'tail'  => is_array( $round['tail'] ?? null ) ? $round['tail'] : null,
				)
			);
		}
		Import_Job::close( $job );

		return $this->saved( $input, (array) $round['created'], (bool) ( $state['synced'] ?? true ) );
	}

	/**
	 * /save-status: how the save with this token is going, for this user.
	 * `unknown` means WordPress has no record of it — the request never
	 * reached PHP (a proxy refused it, the connection dropped on the way) or
	 * came from someone else — so nothing was written under it.
	 */
	public function save_status( WP_REST_Request $request ): WP_REST_Response {
		$token  = self::save_token( (string) $request->get_param( 'token' ) );
		$record = $token === '' ? false : get_transient( self::save_status_key( $token, get_current_user_id() ) );
		if ( ! is_array( $record ) ) {
			return rest_ensure_response(
				array(
					'state' => 'unknown',
					'now'   => time(),
				)
			);
		}

		return rest_ensure_response( $record + array( 'now' => time() ) );
	}

	/**
	 * The shutdown half of save_pattern(): a record still `running` when the
	 * request ends belongs to a save PHP stopped — a fatal error, usually the
	 * memory or time limit — and says so, with PHP's own message.
	 */
	public static function save_interrupted( string $token, int $user ): void {
		$record = get_transient( self::save_status_key( $token, $user ) );
		if ( ! is_array( $record ) || ( $record['state'] ?? '' ) !== 'running' ) {
			return;
		}
		$last  = error_get_last();
		$fatal = is_array( $last ) && in_array( (int) $last['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true );
		// The message names a file; relative to the site root is enough to find it.
		$message = $fatal ? str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( (string) $last['message'] ) ) : '';
		self::put_save_status(
			$token,
			$user,
			array(
				'state'    => 'failed',
				'finished' => time(),
				'code'     => $fatal ? 'dx_ui_save_fatal' : 'dx_ui_save_stopped',
				'message'  => $fatal
					/* translators: %s: PHP's error message */
					? sprintf( __( 'PHP stopped the save: %s', 'dx-ui' ), $message )
					: __( 'The save stopped before it finished, without an error message.', 'dx-ui' ),
				'status'   => 500,
			)
		);
	}

	/**
	 * The admin's memory for the import's heavy requests (reading the archive, compiling it, saving it).
	 *
	 * They are made from the dashboard, but as REST requests they get WP_MEMORY_LIMIT, what every
	 * front-end request gets, not the WP_MAX_MEMORY_LIMIT core gives wp-admin and admin-ajax.php
	 * (WP Engine: 256 MB for all requests, 512 MB for wp-admin's). Measured on a 13-page Claude Design
	 * package (Gemini Restoration): reading 124 MB, compiling 206 MB, saving 305 MB, so the save stopped
	 * on a site's 256 MB with "There has been a critical error". Raised the way core raises it, never
	 * lowered, and only where the host lets PHP change it.
	 */
	private static function admin_memory(): void {
		wp_raise_memory_limit( 'admin' );
	}

	/** A token is 32 hex characters, made by the browser for one save attempt. */
	private static function save_token( string $token ): string {
		$token = strtolower( trim( $token ) );

		return preg_match( '/^[a-f0-9]{32}$/', $token ) ? $token : '';
	}

	/** Per user: nobody can read, or wait on, someone else's save. */
	private static function save_status_key( string $token, int $user ): string {
		return 'dx_ui_save_' . md5( $user . ':' . $token );
	}

	/**
	 * @param array<string, mixed> $patch
	 */
	private static function put_save_status( string $token, int $user, array $patch ): void {
		$key    = self::save_status_key( $token, $user );
		$record = get_transient( $key );
		$record = is_array( $record ) ? $record : array();
		set_transient( $key, array_merge( $record, $patch ), self::SAVE_STATUS_TTL );
	}

	private function save_now( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		$input   = $this->save_input( $request );
		$created = null;
		if ( $input['structures'] !== array() ) {
			$created = ( new Structure_Repository() )->save( $input );
			if ( is_wp_error( $created ) ) {
				return $created;
			}
		}

		return $this->saved( $input, $created, filter_var( $request->get_param( 'synced' ), FILTER_VALIDATE_BOOLEAN ) );
	}

	/**
	 * What an import's save is given (Structure_Repository::save()): the compile result the screen posts, read field by field.
	 *
	 * @return array<string, mixed>
	 */
	private function save_input( WP_REST_Request $request ): array {
		$title  = sanitize_text_field( (string) $request->get_param( 'block_title' ) );
		$markup = (string) $request->get_param( 'gutenberg_markup' );
		$css    = (string) $request->get_param( 'custom_css' );
		$js     = (string) $request->get_param( 'custom_js' );
		$raw    = $request->get_param( 'structures' );
		$structures = is_array( $raw ) ? $raw : array();
		$scope  = sanitize_key( (string) $request->get_param( 'scope' ) );
		$scope  = in_array( $scope, array( 'page', 'site' ), true ) ? $scope : 'site';
		$compiled = (string) $request->get_param( 'compiled_css' );

		if ( $title === '' ) {
			$title = __( 'DX UI Pattern', 'dx-ui' );
		}

		return array(
			'block_title'      => $title,
			'gutenberg_markup' => $markup,
			'compiler'         => sanitize_key( (string) $request->get_param( 'compiler' ) ),
			'custom_css'       => $css,
			'custom_js'        => $js,
			'compiled_css'     => $compiled,
			'scope'            => $scope,
			'structures'       => $structures,
			'design_assets'    => is_array( $request->get_param( 'design_assets' ) ) ? $request->get_param( 'design_assets' ) : array(),
			'pages'            => is_array( $request->get_param( 'pages' ) ) ? $request->get_param( 'pages' ) : array(),
			'wrapper_class'    => (string) $request->get_param( 'wrapper_class' ),
			'design_css_raw'   => (string) $request->get_param( 'design_css_raw' ),
			'slug'             => (string) $request->get_param( 'slug' ),
			/*
			 * Three fields Structure_Repository::save() reads that this
			 * endpoint used to drop, which is why the same ZIP imported
			 * through the admin came out different from the same ZIP
			 * imported on the command line.
			 *
			 * `static_html` is the Claude Design flag: without it the
			 * page takes Tailwind's Preflight and frontend-isolate.css,
			 * neither of which the design ever ran under, so its
			 * paragraph margins and box-sizing change.
			 * `tailwind_config` is a v3 design's whole theme — the
			 * Lovable template keeps its colours, radii, fonts and
			 * keyframes there, and the engine has none of them without
			 * it. `wrapper_style` is the inline style on the page root.
			 *
			 * The wizard already posts the compile result whole, so all
			 * three were arriving in the request and being ignored here.
			 */
			'static_html'      => filter_var( $request->get_param( 'static_html' ), FILTER_VALIDATE_BOOLEAN ),
			'tailwind_config'  => (string) $request->get_param( 'tailwind_config' ),
			'wrapper_style'    => (string) $request->get_param( 'wrapper_style' ),
			'source_html'      => (string) $request->get_param( 'source_html' ),
			/*
			 * What the conversion could not do, kept with the conversion.
			 *
			 * All four are computed during the compile, travel in the
			 * generate-block response, get rendered once by the wizard
			 * and were then dropped here — so a saved page carried no
			 * record of its own fidelity and the only way to ask was to
			 * convert the ZIP again. `unevaluated` is every expression
			 * the compiler gave up on, `islands` is the markup that
			 * stayed raw HTML by element, `unresolved_utilities` are
			 * Tailwind classes with no rule, and `fidelity_score` is the
			 * per-structure score. The command-line path already passes
			 * the whole compile result, so it stored them and the admin
			 * path did not: the same import produced two different
			 * records depending on where it was started.
			 */
			'unevaluated'      => is_array( $request->get_param( 'unevaluated' ) ) ? $request->get_param( 'unevaluated' ) : array(),
			'islands'          => is_array( $request->get_param( 'islands' ) ) ? $request->get_param( 'islands' ) : array(),
			'unresolved_utilities' => is_array( $request->get_param( 'unresolved_utilities' ) ) ? $request->get_param( 'unresolved_utilities' ) : array(),
			'fidelity_score'   => is_array( $request->get_param( 'fidelity_score' ) ) ? $request->get_param( 'fidelity_score' ) : null,
			/*
			 * And the counts only the design's own code could give.
			 *
			 * Design_Coverage reads `source_signals` to count lucide
			 * icons, JSX handlers, framer-motion elements, Radix
			 * components and scroll-driven state against what reached
			 * the page — and the archive is long gone by the time this
			 * request arrives, so the compiler counted them and put
			 * them in its result. Dropped here, five coverage rows read
			 * "unknown" on every admin import while the same ZIP on the
			 * command line reported them: the fifth field of exactly
			 * the same kind as the four above.
			 */
			'source_signals'   => is_array( $request->get_param( 'source_signals' ) ) ? $request->get_param( 'source_signals' ) : array(),
			// What only the source could say, for the design's document (Design\Document_Builder): see Source_Compiler::compile().
			'source_kind'      => sanitize_key( (string) $request->get_param( 'source_kind' ) ),
			'source_stack'     => sanitize_text_field( (string) $request->get_param( 'source_stack' ) ),
			'source_hash'      => preg_match( '/^[0-9a-f]{40}$/', (string) $request->get_param( 'source_hash' ) ) === 1 ? (string) $request->get_param( 'source_hash' ) : '',
			'dc_breakpoint'    => (int) $request->get_param( 'dc_breakpoint' ),
			// Per-request override of the copy/dynamic choice; absent,
			// the saved setting applies.
			'structure_mode'   => is_array( $request->get_param( 'structure_mode' ) )
				? Rewrite_Policy::sanitize( $request->get_param( 'structure_mode' ) )
				: null,
			'create_missing_pages' => filter_var( $request->get_param( 'create_missing_pages' ), FILTER_VALIDATE_BOOLEAN ),
			// The wizard drives the crawl through /crawl-step; an older
			// caller that does not ask gets the synchronous crawl.
			'defer_crawl'      => filter_var( $request->get_param( 'defer_crawl' ), FILTER_VALIDATE_BOOLEAN ),
			// How the menu pages are built: 'design' (the Home's own sections
			// with each old page's text and pictures, no AI) unless 'ai' is
			// asked for; and which of them, when the person chose (paths).
			'pages_engine'     => 'ai' === $request->get_param( 'pages_engine' ) ? 'ai' : 'design',
			'pages_only'       => array_values( array_filter( array_map( static fn( $p ) => \DX_UI\Connectors\Site_Origin::path_of( rawurldecode( (string) $p ) ), array_filter( (array) ( $request->get_param( 'pages_only' ) ?? array() ), 'is_scalar' ) ), static fn( $p ) => $p !== '' && $p !== '/' ) ),
			// The old site's address, when the person typed it (the design's links did not show it).
			'pages_origin'     => \DX_UI\Connectors\Site_Origin::normalize( (string) $request->get_param( 'pages_origin' ) ),
			/*
			 * Two more fields save() reads that this endpoint dropped.
			 *
			 * `source_name` is the uploaded archive's file name, and it is
			 * half of every page's identity (archive#slug) and the key of
			 * the design's header and footer. Without it an admin import —
			 * the only kind a real site has — fell back to identifying
			 * pages by slug and parts by title, so three designs with a
			 * `jobs.$slug` route overwrote one page, and seven designs
			 * titled "DevriX" shared one header. `seo_title` is the
			 * design's full <title>: without it the home page was named
			 * and titled differently than the same ZIP imported on the
			 * command line. Both arrive in the request already; the
			 * wizard posts the compile result whole.
			 */
			// wp_basename(), not basename(): it splits on "\" on every OS and
			// does not depend on the locale for a multibyte file name.
			'source_name'      => wp_strip_all_tags( wp_basename( (string) $request->get_param( 'source_name' ) ) ),
			'seo_title'        => sanitize_text_field( (string) $request->get_param( 'seo_title' ) ),
			/*
			 * The header and footer choice the import screen asks:
			 * `install` (Appearance > Menus and Widgets become this
			 * design's), `keep` (the site's stay untouched; the
			 * design's are template parts), or '' — automatic
			 * (Chrome_Choice::resolve()). Anything else is automatic.
			 */
					'chrome'           => \DX_UI\Chrome\Chrome_Choice::normalize( $request->get_param( 'chrome' ) ),
		);
	}

	/**
	 * The save's answer: what save() made (null when the screen sent no structures), and the whole page as a pattern.
	 *
	 * @param array<string, mixed>      $input   save_input()'s.
	 * @param array<string, mixed>|null $created Structure_Repository::save()'s answer.
	 */
	private function saved( array $input, ?array $created, bool $synced ): WP_REST_Response|\WP_Error {
		$title   = (string) $input['block_title'];
		$markup  = (string) $input['gutenberg_markup'];
		$css     = (string) $input['custom_css'];
		$scope   = (string) $input['scope'];
		$payload = array();

		if ( null !== $created ) {
			$payload['structures'] = $created;
			$payload['scope']      = $scope;
			$payload['pages_created'] = is_array( $created['pages_created'] ?? null ) ? self::page_links( $created['pages_created'] ) : array();
			$payload['pages_skipped'] = is_array( $created['pages_skipped'] ?? null ) ? $created['pages_skipped'] : array();
			$payload['crawl_errors']  = is_array( $created['crawl_errors'] ?? null ) ? $created['crawl_errors'] : array();
			$payload['pages_restyled'] = (int) ( $created['pages_restyled'] ?? 0 );
			$payload['restyle_engine'] = (string) ( $created['restyle_engine'] ?? '' );
			// Set when the crawl was deferred: the wizard advances it through
			// /crawl-step until it reports done.
			$payload['crawl_job']      = (string) ( $created['crawl_job'] ?? '' );
			// The design's document (Design IR), in numbers: what the import read and made of the design (Library > Design report).
			$payload['document']       = is_array( $created['document'] ?? null ) ? $created['document'] : null;
			// What the import did with the header (Appearance > Menus) and the
			// footer (Appearance > Widgets), for the wizard's two phases —
			// save() reports the two install() answers as chrome.header and
			// chrome.footer. Absent, the wizard says it was not reported.
			// Which header and footer choice ran and why: mode (install or
			// keep), requested, reason, message, and whose they were before.
			$chrome_mode = is_array( $created['chrome_mode'] ?? null ) ? $created['chrome_mode'] : array();
			if ( $chrome_mode !== array() ) {
				$payload['chrome_mode'] = $chrome_mode;
			}
			if ( is_array( $created['chrome'] ?? null ) ) {
				$payload['chrome'] = self::chrome_report( $created['chrome'], $chrome_mode );
			}
			// Which design is the site's brand after this import, and whether this one took it (Design_Theme_Json::claim()).
			if ( is_array( $created['brand'] ?? null ) ) {
				$payload['brand'] = $created['brand'];
			}
			if ( ! empty( $created['page_id'] ) ) {
				$page_id         = (int) $created['page_id'];
				$payload['page'] = array(
					'id'          => $page_id,
					'edit'        => get_edit_post_link( $page_id, 'raw' ),
					'view'        => get_permalink( $page_id ),
					// Where this page's header and footer are edited: Appearance >
					// Menus and Widgets for the site header and footer blocks the
					// import put in the page, the template part for an area that
					// kept one (Part_Shortcuts::edit_links()).
					'edit_header' => \DX_UI\Admin\Part_Shortcuts::edit_url_for_page( $page_id, 'header', (int) ( $created['header_id'] ?? 0 ) ),
					'edit_footer' => \DX_UI\Admin\Part_Shortcuts::edit_url_for_page( $page_id, 'footer', (int) ( $created['footer_id'] ?? 0 ) ),
				);

				/*
				 * What the import checks found, and what the coverage report
				 * measured, so the response can say both. An import that
				 * "succeeded" used to mean only that the posts saved: an empty
				 * page, images with no source and raw component code rendered
				 * as copy all reported success and were found days later.
				 * These are the checks that fit in a request — the
				 * browser-dependent ones live in bin/verify-import.cjs, and the
				 * note says so.
				 *
				 * Structure_Repository::save() runs both now, for every page an
				 * import writes and on the command line as well as here, so
				 * this reads the results rather than measuring the page again.
				 * The fallback covers a save that produced a page without
				 * reporting one.
				 */
				$payload['audit'] = is_array( $created['audit'] ?? null )
					? $created['audit']
					: ( new Import_Audit() )->page( $page_id );
				// And on the import's other pages, a page each, so a whole site's import does not say only what was found on its Home.
				$payload['audits'] = self::page_audits( (array) ( $created['checked_pages'] ?? array() ) );
				if ( is_array( $created['coverage'] ?? null ) ) {
					$payload['coverage'] = $created['coverage'];
				}
			}
			if ( ! empty( $created['conversion_id'] ) ) {
				$payload['conversion'] = array(
					'id'   => (int) $created['conversion_id'],
					'edit' => get_edit_post_link( (int) $created['conversion_id'], 'raw' ),
				);
			}
		}

		if ( str_contains( $markup, '<!-- wp:' ) ) {
			/*
			 * Keyed by the page it came with, so importing the same design
			 * again updates this pattern instead of adding another copy of
			 * the whole page to the library each time.
			 */
			$page_key = isset( $payload['page']['id'] ) ? (string) get_post_meta( (int) $payload['page']['id'], '_dx_ui_page_key', true ) : '';
			$saved    = ( new Pattern_Repository() )->save( $title, $markup, $css, $synced !== false, '', '', Pattern_Repository::key( $page_key, 'page', 1 ), ! empty( $input['static_html'] ) );
			if ( is_wp_error( $saved ) ) {
				if ( $payload === array() ) {
					return $saved;
				}
			} else {
				// No style="" in stored markup, as for everything an import
				// writes (Structure_Repository hoists its own posts).
				if ( ! empty( $saved['id'] ) ) {
					Style_Hoister::hoist_import( array( (int) $saved['id'] ) );
				}
				$payload['pattern'] = $saved;
			}
		}

		if ( $payload === array() ) {
			return new \WP_Error( 'dx_ui_save', __( 'Nothing to save: provide Gutenberg markup or structures.', 'dx-ui' ), array( 'status' => 400 ) );
		}

		return rest_ensure_response( $payload );
	}

	public function preview( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		$markup     = (string) $request->get_param( 'gutenberg_markup' );
		$css        = (string) $request->get_param( 'custom_css' );
		$compiled   = (string) $request->get_param( 'compiled_css' );
		$raw_css    = (string) $request->get_param( 'design_css_raw' );
		$wrapper    = $this->class_list( (string) $request->get_param( 'wrapper_class' ) );
		$structures = $request->get_param( 'structures' );

		if ( is_array( $structures ) ) {
			$chunks = array();
			foreach ( $structures as $structure ) {
				if ( ! is_array( $structure ) ) {
					continue;
				}
				if ( array_key_exists( 'included', $structure ) && false === $structure['included'] ) {
					continue;
				}
				$chunk = (string) ( $structure['gutenberg_markup'] ?? '' );
				if ( $chunk !== '' ) {
					$chunks[] = $chunk;
				}
			}
			if ( $chunks !== array() ) {
				$markup = implode( "\n", $chunks );
			}
		}

		if ( $markup === '' || ! str_contains( $markup, '<!-- wp:' ) ) {
			return new \WP_Error( 'dx_ui_preview', __( 'No Gutenberg markup to preview.', 'dx-ui' ), array( 'status' => 400 ) );
		}

		$html = do_blocks( $markup );
		$html = Design_Html::kses( $html );

		$isolate = '';
		$isolate_file = DX_UI_DIR . 'assets/css/frontend-isolate.css';
		if ( is_readable( $isolate_file ) ) {
			$isolate = (string) file_get_contents( $isolate_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}

		Css_Scoper::set_root_classes( $wrapper );
		$compile_src = '<div class="dx-ui dx-ui--0 ' . esc_attr( $wrapper ) . '">' . $html . '</div>';
		$sheet       = ( new Tailwind_Purger() )->compile( $compile_src, $css, 0, $compiled, $raw_css );
		$js          = (string) $request->get_param( 'custom_js' );
		if ( $js === '' && is_array( $request->get_param( 'result' ) ) ) {
			$js = (string) ( $request->get_param( 'result' )['custom_js'] ?? '' );
		}

		return rest_ensure_response(
			array(
				'html'          => $html,
				'css'           => $isolate . "\n" . $sheet,
				'js'            => $js,
				'wrapper_class' => $wrapper,
			)
		);
	}

	public function restore( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		$id    = absint( $request->get_param( 'conversion_id' ) );
		$scope = sanitize_key( (string) $request->get_param( 'scope' ) );
		$saved = ( new Structure_Repository() )->restore( $id, $scope );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$payload = array(
			'structures' => $saved,
		);
		if ( ! empty( $saved['page_id'] ) ) {
			$page_id         = (int) $saved['page_id'];
			$payload['page'] = array(
				'id'   => $page_id,
				'edit' => get_edit_post_link( $page_id, 'raw' ),
				'view' => get_permalink( $page_id ),
			);
		}

		return rest_ensure_response( $payload );
	}

	public function list_patterns(): WP_REST_Response {
		$library = ( new Structure_Repository() )->library();
		$library['patterns'] = $library['patterns'] ?? ( new Pattern_Repository() )->list();

		return rest_ensure_response( $library );
	}

	/**
	 * Post-import / preview: refine one structure with the active LLM.
	 */
	public function refine_structure( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		$structure = $request->get_param( 'structure' );
		if ( ! is_array( $structure ) ) {
			return new \WP_Error( 'dx_ui_refine', __( 'Provide a structure object to refine.', 'dx-ui' ), array( 'status' => 400 ) );
		}
		$issues = $request->get_param( 'issues' );
		$issues = is_array( $issues ) ? array_map( 'sanitize_key', $issues ) : array();
		$mode   = Fidelity_Gate::normalize_mode( (string) $request->get_param( 'fidelity' ) );
		if ( $issues === array() ) {
			$scored = Fidelity_Confidence::score_structure( $structure, 0 );
			$issues = $scored['issues'];
		}

		$engine = Engine_Factory::make();
		if ( is_wp_error( $engine ) ) {
			return $engine;
		}

		$refined = ( new Fidelity_Refiner( $engine ) )->refine_one( $structure, $issues, $mode );
		if ( is_wp_error( $refined ) ) {
			return $refined;
		}

		return rest_ensure_response(
			array(
				'structure' => $refined,
				'score'     => Fidelity_Confidence::score_structure( $refined, 0 ),
				'engine'    => $engine->get_id(),
			)
		);
	}

	/**
	 * Pass-2 fidelity refine after deterministic compile when the gate says so.
	 *
	 * @param array<string, mixed>      $native
	 * @param array<int, array<string, mixed>> $logs
	 * @return array<string, mixed>
	 */
	private function maybe_refine_pass( array $native, string $fidelity, array &$logs ): array {
		$assessment                 = Fidelity_Confidence::assess( $native, $fidelity );
		$native['fidelity_score']   = $assessment;
		$native['fidelity_mode']    = $fidelity;
		$logs[]                     = Logger::entry(
			'info',
			sprintf(
				'Fidelity score %d/100 (%d structure(s) flagged).',
				(int) $assessment['score'],
				count( $assessment['needs_refine'] )
			)
		);

		if ( ! Fidelity_Gate::should_refine( $assessment, $fidelity ) ) {
			return $native;
		}

		$engine = Engine_Factory::make();
		if ( is_wp_error( $engine ) ) {
			$logs[] = Logger::entry(
				'warning',
				$fidelity === 'strict'
					? __( 'Strict fidelity requested but no LLM key is configured — keeping Pass 1.', 'dx-ui' )
					: __( 'Fidelity refine skipped (no LLM key).', 'dx-ui' )
			);

			return $native;
		}

		$logs[] = Logger::entry(
			'info',
			sprintf(
				'Pass 2: refining %d structure(s) with %s (%s).',
				min( count( $assessment['needs_refine'] ), Fidelity_Gate::max_structures( $fidelity ) ),
				$engine->get_label(),
				$fidelity
			)
		);

		return ( new Fidelity_Refiner( $engine ) )->refine( $native, $assessment, $fidelity );
	}

	/**
	 * Strip large source blobs from the admin REST payload.
	 *
	 * @return array<string, mixed>
	 */
	private function client_source( Source_Document $source ): array {
		$arr = $source->to_array();
		$payload = is_array( $arr['payload'] ?? null ) ? $arr['payload'] : array();

		if ( isset( $payload['chunks'] ) && is_array( $payload['chunks'] ) ) {
			$slim = array();
			foreach ( $payload['chunks'] as $chunk ) {
				if ( ! is_array( $chunk ) ) {
					continue;
				}
				$slim[] = array(
					'id'    => (string) ( $chunk['id'] ?? '' ),
					'title' => (string) ( $chunk['title'] ?? '' ),
					'type'  => (string) ( $chunk['type'] ?? 'section' ),
					'page'  => is_array( $chunk['page'] ?? null ) ? $chunk['page'] : array(),
					'chars' => strlen( (string) ( $chunk['code'] ?? '' ) ),
				);
			}
			$payload['chunks'] = $slim;
		}

		if ( isset( $payload['components'] ) && is_array( $payload['components'] ) ) {
			$payload['components'] = array_map(
				static fn( $body ): int => is_string( $body ) ? strlen( $body ) : 0,
				$payload['components']
			);
		}

		if ( isset( $payload['styles'] ) && is_array( $payload['styles'] ) ) {
			$payload['styles'] = array_map(
				static fn( $body ): int => is_string( $body ) ? strlen( $body ) : 0,
				$payload['styles']
			);
		}

		unset( $payload['design_css'], $payload['design_css_raw'], $payload['sources'] );
		$arr['payload'] = $payload;

		return $arr;
	}

	private function resolve_source( WP_REST_Request $request ): Source_Document|\WP_Error {
		/*
		 * A body over post_max_size: PHP drops $_FILES and $_POST alike, so
		 * `source_type` is gone too and the request would read as a code
		 * paste with no code. Say what happened instead.
		 */
		if ( null === $this->staged && array() === $request->get_file_params() ) {
			$too_big = Zip_Extractor::upload_error( null );
			if ( null !== $too_big ) {
				return $too_big;
			}
		}

		$mode = sanitize_key( (string) $request->get_param( 'source_type' ) );
		if ( $mode === '' ) {
			$mode = 'lovable-code';
		}

		$files = $request->get_file_params();
		$zip   = $this->staged ?? $files['file'] ?? $files['zip'] ?? null;

		return match ( $mode ) {
			'figma-api'     => ( new Figma_Connector() )->fetch_from_api(
				(string) $request->get_param( 'figma_url' ),
				sanitize_text_field( (string) $request->get_param( 'file_key' ) ),
				sanitize_text_field( (string) $request->get_param( 'node_id' ) )
			),
			'figma-zip'     => is_array( $zip )
				? ( new Figma_Connector() )->import_zip( $zip )
				: new \WP_Error( 'dx_ui_zip', __( 'Upload a Figma ZIP archive.', 'dx-ui' ), array( 'status' => 400 ) ),
			'lovable-api'   => ( new Lovable_Connector() )->from_api(),
			/*
			 * Every archive route reads the archive.
			 *
			 * These modes used to pick a connector from the card the person
			 * clicked, so a React source export dropped on "Generated ZIP"
			 * compiled through the HTML connector and came out a different page
			 * than the same file on the command line. Zip_Router asks the file
			 * list instead, which is the one answer both paths can agree on.
			 * `auto-zip` is what the wizard sends now: no card, no
			 * classification asked of the person.
			 */
			'auto-zip', 'lovable-zip' => is_array( $zip )
				? Zip_Router::import( $zip )
				: new \WP_Error( 'dx_ui_zip', __( 'Upload a design archive (.zip).', 'dx-ui' ), array( 'status' => 400 ) ),
			'lovable-code'  => ( new Lovable_Connector() )->from_code(
				(string) $request->get_param( 'code' ),
				(string) $request->get_param( 'css' ),
				(string) $request->get_param( 'title' )
			),
			'generated-zip', 'claude-zip', 'dc-zip' => is_array( $zip )
				? Zip_Router::import( $zip )
				: new \WP_Error( 'dx_ui_zip', __( 'Upload a generated design ZIP (HTML/CSS/JS, Vue, React, Next.js, or a Claude Design .dc.html export).', 'dx-ui' ), array( 'status' => 400 ) ),
			default         => new \WP_Error( 'dx_ui_source', __( 'Unknown source type.', 'dx-ui' ), array( 'status' => 400 ) ),
		};
	}

	/**
	 * Tailwind class lists keep `%`, `[]` and `/` — `sanitize_text_field` strips them.
	 */
	private function class_list( string $classes ): string {
		$classes = wp_strip_all_tags( $classes );
		$classes = html_entity_decode( $classes, ENT_QUOTES );

		return trim( (string) preg_replace( '/\s+/', ' ', $classes ) );
	}
}
