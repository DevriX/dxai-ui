<?php
/**
 * Plugin options.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Settings;

use DX_UI\Compiler\Rewrite_Policy;
use DX_UI\Security\Secret_Store;

final class Options {

	public const OPTION_KEY = 'dx_ui_settings';

	private const SECRET_FIELDS = array(
		'anthropic_api_key',
		'openai_api_key',
		'xai_api_key',
		'deepseek_api_key',
		'figma_api_token',
		'lovable_api_key',
	);

	public function register(): void {
		add_filter( 'dx_ui_get_settings', array( $this, 'get' ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'active_engine'     => 'claude',
			'anthropic_model'   => \DX_UI\Engines\Claude_Engine::DEFAULT_MODEL,
			'openai_model'      => 'gpt-5.6',
			'grok_model'        => 'grok-4.6',
			'deepseek_model'    => 'deepseek-v4-pro',
			'anthropic_api_key' => '',
			'openai_api_key'    => '',
			'xai_api_key'       => '',
			'deepseek_api_key'  => '',
			'figma_api_token'   => '',
			'lovable_api_key'   => '',
			// A design's states driven by WordPress's Interactivity API instead of the page runtime (Blocks\Interactivity). On since
			// every design with states gave the same outcome either way, at rest and when touched (docs/PLAN-ARCHITECTURE.md, phase 3в);
			// the setting turns it off.
			'interactivity'     => true,
			// Per-structure handling: `copy` reproduces the design, `dynamic`
			// swaps in the WordPress-native block. Fidelity is the default so
			// an import looks like what the designer built.
			'structure_mode'    => array(
				'blog'       => Rewrite_Policy::COPY,
				'form'       => Rewrite_Policy::COPY,
				'slider'     => Rewrite_Policy::COPY,
				'navigation' => Rewrite_Policy::COPY,
			),
		);
	}

	public static function install_defaults(): void {
		if ( false === get_option( self::OPTION_KEY, false ) ) {
			add_option( self::OPTION_KEY, self::defaults(), '', false );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$settings = array_merge( self::defaults(), self::stored() );

		foreach ( self::SECRET_FIELDS as $field ) {
			if ( ! empty( $settings[ $field ] ) && is_string( $settings[ $field ] ) ) {
				$settings[ $field ] = Secret_Store::decrypt( $settings[ $field ] );
			}
		}

		return $settings;
	}

	/**
	 * The option as stored, the keys still sealed.
	 *
	 * @return array<string, mixed>
	 */
	private static function stored(): array {
		$stored = get_option( self::OPTION_KEY, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Public payload for the admin SPA (secrets masked). `<key>_unreadable` says a key is saved but cannot be read any more
	 * (Secret_Store::open()), so the screen can say why the field is empty instead of showing it as never filled in.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_public(): array {
		$settings = self::get();
		$stored   = self::stored();
		foreach ( self::SECRET_FIELDS as $field ) {
			$raw                                = (string) ( $settings[ $field ] ?? '' );
			$payload                            = is_string( $stored[ $field ] ?? null ) ? $stored[ $field ] : '';
			$settings[ $field ]                 = '';
			$settings[ $field . '_masked' ]     = Secret_Store::mask( $raw );
			$settings[ $field . '_configured' ] = $raw !== '';
			$settings[ $field . '_unreadable' ] = $raw === '' && $payload !== '' && Secret_Store::open( $payload ) === null;
		}

		$settings['has_llm']   = ! empty( $settings['anthropic_api_key_configured'] )
			|| ! empty( $settings['openai_api_key_configured'] )
			|| ! empty( $settings['xai_api_key_configured'] )
			|| ! empty( $settings['deepseek_api_key_configured'] );
		$settings['has_figma'] = ! empty( $settings['figma_api_token_configured'] );

		return $settings;
	}

	public static function get_secret( string $field ): string {
		if ( ! in_array( $field, self::SECRET_FIELDS, true ) ) {
			return '';
		}

		$settings = self::get();

		return is_string( $settings[ $field ] ?? null ) ? $settings[ $field ] : '';
	}

	/**
	 * Saves what the input names. A key is set by a new value; an empty field leaves the saved key as it is stored, a key that can
	 * no longer be read included, so saving the rest of the settings does not drop it; `remove_secrets`, a list of key fields,
	 * takes saved keys away (a new value given with it wins).
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public static function save( array $input ): array {
		$current = self::get();
		$stored  = self::stored();
		$next    = $current;
		$remove  = is_array( $input['remove_secrets'] ?? null ) ? $input['remove_secrets'] : array();

		$text_fields = array(
			'active_engine',
			'anthropic_model',
			'openai_model',
			'grok_model',
			'deepseek_model',
		);

		foreach ( $text_fields as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$next[ $field ] = sanitize_text_field( (string) $input[ $field ] );
			}
		}

		$allowed_engines = array( 'claude', 'openai', 'grok', 'deepseek' );
		if ( ! in_array( $next['active_engine'], $allowed_engines, true ) ) {
			$next['active_engine'] = 'claude';
		}

		if ( array_key_exists( 'interactivity', $input ) ) {
			$next['interactivity'] = filter_var( $input['interactivity'], FILTER_VALIDATE_BOOLEAN );
		}

		if ( array_key_exists( 'structure_mode', $input ) && is_array( $input['structure_mode'] ) ) {
			$defaults = self::defaults();
			$next['structure_mode'] = array_merge(
				is_array( $defaults['structure_mode'] ) ? $defaults['structure_mode'] : array(),
				Rewrite_Policy::sanitize( $input['structure_mode'] )
			);
		}

		$persisted = $next;
		foreach ( self::SECRET_FIELDS as $field ) {
			$value = array_key_exists( $field, $input ) && is_scalar( $input[ $field ] ) ? trim( (string) $input[ $field ] ) : '';
			if ( $value !== '' ) {
				$next[ $field ]      = $value;
				$persisted[ $field ] = Secret_Store::encrypt( $value );
			} elseif ( in_array( $field, $remove, true ) ) {
				$next[ $field ]      = '';
				$persisted[ $field ] = '';
			} else {
				$persisted[ $field ] = is_string( $stored[ $field ] ?? null ) ? $stored[ $field ] : '';
			}
		}

		update_option( self::OPTION_KEY, $persisted, false );

		return $next;
	}
}
