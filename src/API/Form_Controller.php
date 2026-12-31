<?php
/**
 * Public form submission endpoint.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\API;

use DX_UI\Content\Content_Types;
use DX_UI\Structures\Structure_Repository;
use WP_REST_Request;
use WP_REST_Response;

final class Form_Controller extends \WP_REST_Controller {

	public function __construct() {
		$this->namespace = DX_UI_REST_NAMESPACE;
		$this->rest_base = 'forms';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/forms/submit',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'submit' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'nonce'   => array(
						'type'     => 'string',
						'required' => false,
					),
					\DX_UI\Blocks\Form_Block::HONEYPOT => array(
						'type'     => 'string',
						'required' => false,
					),
					'page_id' => array(
						'type'     => 'integer',
						'required' => false,
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/forms/entries',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'entries' ),
				'permission_callback' => array( $this, 'permissions' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/forms/export',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'export' ),
				'permission_callback' => array( $this, 'permissions' ),
			)
		);
	}

	public function permissions(): bool {
		return current_user_can( 'manage_options' );
	}

	public function submit( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		/*
		 * The trap field (Form_Block::HONEYPOT). "website" is a real field now —
		 * as the trap it swallowed every lead whose form asked for a website.
		 * A form rendered before the rename (a page cache still serving it)
		 * sends no new trap, and there "website" is still the trap.
		 */
		$trap     = \DX_UI\Blocks\Form_Block::HONEYPOT;
		$legacy   = ! $request->has_param( $trap );
		$honeypot = trim( (string) $request->get_param( $legacy ? 'website' : $trap ) );
		if ( $honeypot !== '' ) {
			return rest_ensure_response( array( 'ok' => true ) );
		}

		$limited = $this->rate_limit( $request );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		/*
		 * No nonce check. A public contact form has no privileged action for a
		 * nonce to guard, and on a real site the nonce broke it: a page cache
		 * (LiteSpeed, Varnish, Cloudflare) serves the rendered form, token
		 * included, long after the token expires, and a logged-in visitor's
		 * token is minted for their user id while this route — called without
		 * the REST nonce header — runs as user 0. Both got 403 "Invalid form
		 * token". Spam is handled by the honeypot and the rate limit above.
		 */

		$params = $request->get_params();
		unset( $params['nonce'], $params[ $trap ] );
		if ( $legacy ) {
			unset( $params['website'] );
		}
		$page = absint( $params['page_id'] ?? 0 );
		unset( $params['page_id'] );

		$fields = self::fields( $params );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		/*
		 * The page the form was sent from, as the form wrote it: a published
		 * page anyone may see, or none. Any number was stored before, so an
		 * entry could name a private page or one that never held a form.
		 */
		$post = $page > 0 ? get_post( $page ) : null;
		$safe = array( 'page_id' => $post instanceof \WP_Post && 'publish' === $post->post_status && is_post_publicly_viewable( $post ) ? $page : 0 ) + $fields;

		$title = sprintf(
			/* translators: %s datetime */
			__( 'Form entry %s', 'dx-ui' ),
			gmdate( 'Y-m-d H:i:s' )
		);

		$id = wp_insert_post(
			array(
				'post_type'    => Content_Types::FORM_ENTRY,
				'post_status'  => 'publish',
				'post_title'   => $title,
				/*
				 * Slashed, because wp_insert_post() unslashes: unslashed JSON
				 * lost every backslash, so every non-ASCII character, newline
				 * and quote was destroyed and the entry never decoded again.
				 * The HEX flags leave nothing in it for KSES — which runs here,
				 * the visitor being user 0 — to treat as markup.
				 */
				'post_content' => wp_slash( wp_json_encode( $safe, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) ?: '' ),
				'meta_input'   => array(
					'_dx_ui_page_id' => $safe['page_id'],
				),
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$admin = get_option( 'admin_email' );
		if ( is_string( $admin ) && is_email( $admin ) ) {
			wp_mail(
				$admin,
				sprintf( '[DX UI] %s', $title ),
				wp_json_encode( $safe, JSON_PRETTY_PRINT ) ?: ''
			);
		}

		return rest_ensure_response( array( 'ok' => true, 'id' => (int) $id ) );
	}

	public function entries(): WP_REST_Response {
		$repo = new Structure_Repository();
		$lib  = $repo->library();

		return rest_ensure_response(
			array(
				'entries' => $lib['form_entries'] ?? array(),
			)
		);
	}

	public function export(): WP_REST_Response {
		$repo    = new Structure_Repository();
		$lib     = $repo->library();
		$entries = is_array( $lib['form_entries'] ?? null ) ? $lib['form_entries'] : array();

		$fh = fopen( 'php://temp', 'r+' );
		if ( false === $fh ) {
			return rest_ensure_response( array( 'csv' => '' ) );
		}

		// The separator, enclosure and escape are PHP's defaults, said out loud: PHP 8.4 deprecates leaving the escape out.
		fputcsv( $fh, array( 'id', 'date', 'page_id', 'email', 'message', 'fields' ), ',', '"', '\\' );
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			fputcsv(
				$fh,
				array(
					(string) ( $entry['id'] ?? '' ),
					(string) ( $entry['date'] ?? '' ),
					(string) ( $entry['page_id'] ?? '' ),
					(string) ( $entry['email'] ?? '' ),
					(string) ( $entry['message'] ?? '' ),
					wp_json_encode( $entry['fields'] ?? array() ) ?: '',
				),
				',',
				'"',
				'\\'
			);
		}
		rewind( $fh );
		$csv = stream_get_contents( $fh );
		fclose( $fh );

		return rest_ensure_response(
			array(
				'filename' => 'dxui-form-entries.csv',
				'csv'      => is_string( $csv ) ? $csv : '',
			)
		);
	}

	/**
	 * The fields of a submission, cleaned, or an error when it is more than
	 * a form sends.
	 *
	 * Any number of fields of any size used to be stored as an entry and
	 * mailed to the site's admin, from a route anyone can call. The form
	 * cannot be found from the request to compare against — it may sit in a
	 * template part, a pattern or a footer widget, and page_id names the page
	 * it was shown on — so a submission is held to what a form holds instead:
	 * a number of fields, a length for each, a length for all. Over any of
	 * them, nothing is stored and nothing sent (413).
	 *
	 * @param array<string, mixed> $params The request's fields, the form's own (nonce, trap, page_id) taken out.
	 * @return array<string, string|array<int, string>>|\WP_Error
	 */
	public static function fields( array $params ): array|\WP_Error {
		/*
		 * The most a submission may hold: `fields` fields, each of at most
		 * `value` characters (a list's items counted together), `total`
		 * characters in all. A form of the plugin has four fields by default.
		 */
		$limits = wp_parse_args(
			(array) apply_filters( 'dx_ui_form_limits', array() ),
			array(
				'fields' => 30,
				'value'  => 10000,
				'total'  => 30000,
			)
		);
		$too    = new \WP_Error( 'dx_ui_form_too_large', __( 'The form holds more than it can send.', 'dx-ui' ), array( 'status' => 413 ) );
		if ( count( $params ) > (int) $limits['fields'] ) {
			return $too;
		}
		$safe  = array();
		$total = 0;
		foreach ( $params as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( $key === '' || strlen( $key ) > 64 ) {
				return $too;
			}
			// A field is a value, or a list of values (`name[]`); nothing deeper.
			$list = is_array( $value ) ? array_values( $value ) : array( $value );
			if ( array_filter( $list, static fn( $v ): bool => ! is_scalar( $v ) && null !== $v ) !== array() ) {
				return $too;
			}
			$list = array_map( static fn( $v ): string => (string) $v, $list );
			$size = array_sum( array_map( 'mb_strlen', $list ) );
			$total += $size;
			if ( $size > (int) $limits['value'] || $total > (int) $limits['total'] ) {
				return $too;
			}
			$safe[ $key ] = is_array( $value ) ? array_map( 'sanitize_text_field', $list ) : sanitize_textarea_field( $list[0] );
		}

		return $safe;
	}

	/**
	 * The address a submission is counted under.
	 *
	 * The connecting address, unless it is a proxy: then the address that
	 * proxy saw. A proxy is one the site lists as trusted (the
	 * dx_ui_trusted_proxies filter: addresses, or ranges such as
	 * `173.245.48.0/20`). X-Forwarded-For is read from the right, where each
	 * trusted proxy wrote the address it saw: its left end is whatever the
	 * client sent, and reading it there let a bot name a fresh address per
	 * request behind a listed proxy and never reach the limit.
	 */
	public static function client_ip( string $remote, string $forwarded ): string {
		$remote = false !== filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '0.0.0.0';
		/*
		 * Proxies whose X-Forwarded-For is believed, as addresses or CIDR
		 * ranges. None by default: anyone can send the header. Behind one
		 * not listed (a CDN, a load balancer), every visitor is counted as
		 * the proxy's address, and they share one limit.
		 */
		$proxies = array_values( array_filter( array_map( 'strval', (array) apply_filters( 'dx_ui_trusted_proxies', array() ) ) ) );
		$address = $remote;
		$hops    = array_reverse( array_filter( array_map( 'trim', explode( ',', $forwarded ) ) ) );
		foreach ( $hops as $hop ) {
			if ( ! self::listed( $address, $proxies ) ) {
				break;
			}
			if ( false === filter_var( $hop, FILTER_VALIDATE_IP ) ) {
				break;
			}
			$address = $hop;
		}

		return $address;
	}

	/**
	 * Whether an address is one of the listed ones, or in a listed range.
	 *
	 * @param array<int, string> $list
	 */
	private static function listed( string $ip, array $list ): bool {
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an address that is none is simply not listed.
		if ( false === $bin ) {
			return false;
		}
		foreach ( $list as $entry ) {
			$parts = explode( '/', trim( $entry ), 2 );
			$net   = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $net || strlen( $net ) !== strlen( $bin ) ) {
				continue;
			}
			$bits = isset( $parts[1] ) && ctype_digit( $parts[1] ) ? (int) $parts[1] : strlen( $bin ) * 8;
			if ( $bits > strlen( $bin ) * 8 ) {
				continue;
			}
			$bytes = intdiv( $bits, 8 );
			$rest  = $bits % 8;
			if ( substr( $bin, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
				continue;
			}
			if ( 0 === $rest || ( ( ord( $bin[ $bytes ] ) ^ ord( $net[ $bytes ] ) ) & ( 0xFF << ( 8 - $rest ) ) & 0xFF ) === 0 ) {
				return true;
			}
		}

		return false;
	}

	private function rate_limit( WP_REST_Request $request ): true|\WP_Error {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip     = self::client_ip( $remote, (string) $request->get_header( 'x-forwarded-for' ) );

		$key   = 'dx_ui_form_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= 8 ) {
			return new \WP_Error(
				'dx_ui_form_rate',
				__( 'Too many form submissions. Please wait a few minutes.', 'dx-ui' ),
				array( 'status' => 429 )
			);
		}

		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );

		return true;
	}
}
