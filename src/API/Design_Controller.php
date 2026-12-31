<?php
/**
 * REST: a design's document (the Design IR), where it is, and what to do next.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\API;

use DX_UI\Design\Design_Status;
use DX_UI\Design\Document_Store;
use DX_UI\Structures\Design_Attach;

/**
 * GET  /design                 every design on the site: its Home, its title, its document's summary (or that it has none, and why)
 *                              and where it is (Design_Status::of(): imported, native, colours, fonts, states, exported, pages).
 * GET  /design/{id}            the document of the design whose Home (or any page) has that id, with its summary and its status,
 *                              the pages of the design listed.
 * GET  /design/{id}?summary=1  the summary and the status alone.
 * GET  /design/{id}/next       what to do next with the design (Design_Status::next()), with its status.
 * POST /design/{id}            rebuild: build the document again from the design's conversion snapshot (Document_Store::rebuild()),
 *                              for a design imported before documents were kept or whose document was lost.
 * POST /design/{id}/checks     check the design's pages again (Design_Status::check_again()): each page the import checks checked,
 *                              with what they find kept on it; answers as /next does, and the ids of the pages checked.
 *
 * The reads are for someone who manages the site (manage_options): the document holds no markup, no CSS and no script of the
 * design, only its facts (docs/PLAN-ARCHITECTURE.md, section 4). The rebuild and the checks write the design's pages, so they ask
 * what the import routes ask (Converter_Controller::publish_permissions()). 404 for a page that is no design's or a design that has no document.
 */
final class Design_Controller {

	public function register_routes(): void {
		register_rest_route(
			DX_UI_REST_NAMESPACE,
			'/design',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'permissions' ),
				),
			)
		);
		register_rest_route(
			DX_UI_REST_NAMESPACE,
			'/design/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'permissions' ),
					'args'                => array(
						'id'      => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
						'summary' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'run' ),
					'permission_callback' => array( $this, 'write_permissions' ),
					'args'                => array(
						'id'     => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
						'action' => array(
							'type'     => 'string',
							'enum'     => array( 'rebuild' ),
							'required' => true,
						),
					),
				),
			)
		);
		// What to do next with the design (Design_Status::next()), for the design's page.
		register_rest_route(
			DX_UI_REST_NAMESPACE,
			'/design/(?P<id>\d+)/next',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'next' ),
					'permission_callback' => array( $this, 'permissions' ),
					'args'                => array(
						'id' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
					),
				),
			)
		);
		// Check the design's pages again (Design_Status::check_again()) and answer as /next does, with what the checks found now.
		register_rest_route(
			DX_UI_REST_NAMESPACE,
			'/design/(?P<id>\d+)/checks',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'check_again' ),
					'permission_callback' => array( $this, 'write_permissions' ),
					'args'                => array(
						'id' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
					),
				),
			)
		);
		// The design's style variation (Style_Variation): read it, apply it as the site's, take it off, write it into the theme.
		register_rest_route(
			DX_UI_REST_NAMESPACE,
			'/design/(?P<id>\d+)/variation',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'variation' ),
					'permission_callback' => array( $this, 'permissions' ),
					'args'                => array(
						'id' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'variation_run' ),
					'permission_callback' => array( $this, 'write_permissions' ),
					'args'                => array(
						'id'     => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
						'action' => array(
							'type'     => 'string',
							'enum'     => array( 'apply', 'clear', 'write' ),
							'required' => true,
						),
					),
				),
			)
		);
	}

	public function variation( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$home = Document_Store::home_of( (int) $request->get_param( 'id' ) );
		if ( $home < 1 ) {
			return new \WP_Error( 'dx_ui_no_design', __( 'No design has a page with this id.', 'dx-ui' ), array( 'status' => 404 ) );
		}
		$json = \DX_UI\Design\Style_Variation::json( $home );
		if ( is_wp_error( $json ) ) {
			$json->add_data( array( 'status' => 404 ) );

			return $json;
		}

		return new \WP_REST_Response( \DX_UI\Design\Style_Variation::status( $home ) + array( 'json' => $json, 'capabilities' => \DX_UI\Theme\Capabilities::report() ) );
	}

	public function variation_run( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$home = Document_Store::home_of( (int) $request->get_param( 'id' ) );
		if ( $home < 1 ) {
			return new \WP_Error( 'dx_ui_no_design', __( 'No design has a page with this id.', 'dx-ui' ), array( 'status' => 404 ) );
		}
		$action = (string) $request->get_param( 'action' );
		$done   = array();
		if ( 'apply' === $action ) {
			$done = \DX_UI\Design\Style_Variation::apply( $home );
		} elseif ( 'clear' === $action ) {
			\DX_UI\Design\Style_Variation::clear();
		} elseif ( 'write' === $action ) {
			$done = \DX_UI\Design\Style_Variation::write( $home );
		}
		if ( is_wp_error( $done ) ) {
			$done->add_data( array( 'status' => 'dx_ui_variation_not_ours' === $done->get_error_code() ? 409 : 422 ) );

			return $done;
		}

		return new \WP_REST_Response( \DX_UI\Design\Style_Variation::status( $home ) + array( 'done' => $action, 'result' => $done ) );
	}

	public function permissions(): bool|\WP_Error {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new \WP_Error( 'dx_ui_forbidden', __( 'You are not allowed to read designs on this site.', 'dx-ui' ), array( 'status' => rest_authorization_required_code() ) );
	}

	public function write_permissions(): bool|\WP_Error {
		return ( new Converter_Controller() )->publish_permissions();
	}

	public function index(): \WP_REST_Response {
		$out = array();
		foreach ( Design_Attach::designs() as $post ) {
			$id  = (int) $post->ID;
			$doc = Document_Store::load( $id );
			$out[] = array(
				'id'       => $id,
				'title'    => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
				'edit'     => get_edit_post_link( $id, 'raw' ),
				'document' => $doc !== null,
				'summary'  => $doc?->summary(),
				'error'    => $doc === null ? Document_Store::error( $id ) : '',
				'status'   => Design_Status::of( $id ),
			);
		}

		return new \WP_REST_Response( array( 'designs' => $out ) );
	}

	public function show( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id   = (int) $request->get_param( 'id' );
		$home = Document_Store::home_of( $id );
		if ( $home < 1 ) {
			return new \WP_Error( 'dx_ui_no_design', __( 'No design has a page with this id.', 'dx-ui' ), array( 'status' => 404 ) );
		}
		$doc = Document_Store::load( $home );
		if ( $doc === null ) {
			return $this->none( $home );
		}

		return new \WP_REST_Response( $this->answer( $home, $doc, ! filter_var( $request->get_param( 'summary' ), FILTER_VALIDATE_BOOLEAN ) ) );
	}

	public function next( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$home = Document_Store::home_of( (int) $request->get_param( 'id' ) );
		if ( $home < 1 ) {
			return new \WP_Error( 'dx_ui_no_design', __( 'No design has a page with this id.', 'dx-ui' ), array( 'status' => 404 ) );
		}

		return new \WP_REST_Response(
			array(
				'design' => $home,
				'title'  => html_entity_decode( get_the_title( $home ), ENT_QUOTES, 'UTF-8' ),
				'next'   => Design_Status::next( $home ),
				'status' => Design_Status::of( $home, true ),
			)
		);
	}

	public function check_again( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$home = Document_Store::home_of( (int) $request->get_param( 'id' ) );
		if ( $home < 1 ) {
			return new \WP_Error( 'dx_ui_no_design', __( 'No design has a page with this id.', 'dx-ui' ), array( 'status' => 404 ) );
		}
		$checked = Design_Status::check_again( $home );
		$answer  = $this->next( $request );
		if ( $answer instanceof \WP_REST_Response ) {
			$answer->set_data( (array) $answer->get_data() + array( 'checked' => $checked ) );
		}

		return $answer;
	}

	public function run( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id   = (int) $request->get_param( 'id' );
		$home = Document_Store::home_of( $id );
		if ( $home < 1 ) {
			return new \WP_Error( 'dx_ui_no_design', __( 'No design has a page with this id.', 'dx-ui' ), array( 'status' => 404 ) );
		}
		$doc = Document_Store::rebuild( $home );
		if ( is_wp_error( $doc ) ) {
			$doc->add_data( array( 'status' => 'dx_ui_no_snapshot' === $doc->get_error_code() ? 409 : 422 ) );

			return $doc;
		}

		return new \WP_REST_Response( $this->answer( $home, $doc, true ) + array( 'rebuilt' => true ) );
	}

	/** @return array<string, mixed> */
	private function answer( int $home, \DX_UI\Design\Document $doc, bool $whole ): array {
		$out = array(
			'design'  => $home,
			'title'   => html_entity_decode( get_the_title( $home ), ENT_QUOTES, 'UTF-8' ),
			'edit'    => get_edit_post_link( $home, 'raw' ),
			'summary' => $doc->summary(),
			'status'  => Design_Status::of( $home, true ),
		);
		if ( $whole ) {
			$out['document'] = $doc->to_array();
		}

		return $out;
	}

	private function none( int $home ): \WP_Error {
		$why = Document_Store::error( $home );

		return new \WP_Error(
			'dx_ui_no_document',
			$why !== ''
				/* translators: %s: what went wrong. */
				? sprintf( __( 'The design has no document: %s', 'dx-ui' ), $why )
				: __( 'The design has no document yet: it was imported before documents were kept. Importing it again writes one, or rebuild it from its conversion snapshot.', 'dx-ui' ),
			array( 'status' => 404 )
		);
	}
}
