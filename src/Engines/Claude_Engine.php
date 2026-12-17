<?php
/**
 * Anthropic Claude engine.
 *
 * @package DX_UI
 */

declare(strict_types=1);

namespace DX_UI\Engines;

use DX_UI\Compiler\Schema;
use DX_UI\Http\Remote_Client;

/**
 * Claude through the Messages API.
 *
 * Every request goes through send(): it asks again, a few seconds later, when the API is overloaded (529), rate-limited (429) or
 * briefly unavailable, as the API's own SDKs do; the system prompt is marked for the prompt cache, so the calls of one run that
 * share it (a design generated in parts) read it from there; and on the models that can, a request Claude declines is answered by
 * the model the API falls back to. What comes back is read by its stop_reason: an answer cut off at max_tokens and a declined
 * request are said for what they are, not taken for an answer in the wrong shape.
 */
final class Claude_Engine extends Abstract_Engine {

	/** The model a site gets until it picks one (Settings > AI). */
	public const DEFAULT_MODEL = 'claude-sonnet-5-5';

	private const API = 'https://api.anthropic.com/v1/messages';

	/** The models a declined request falls back from, on the API's own choice of model (`fallbacks: "default"`). */
	private const FALLBACK_MODELS = array( 'claude-sonnet-5-5', 'claude-opus-5-5', 'claude-opus-5', 'claude-fable-5-1', 'claude-fable-5-2' );

	private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

	/** Asked again at most this many times, waiting at most MAX_WAIT seconds each time and WAIT_BUDGET in all. */
	private const RETRIES     = 2;
	private const MAX_WAIT    = 20.0;
	private const WAIT_BUDGET = 30.0;

	/** The statuses worth asking again: timeout, conflict, rate limit, the server's errors, overloaded. */
	private const RETRY_CODES = array( 408, 409, 429, 500, 502, 503, 504, 529 );

	public function __construct(
		private readonly string $api_key,
		private readonly string $model = self::DEFAULT_MODEL,
	) {}

	public function get_id(): string {
		return 'claude';
	}

	public function get_label(): string {
		return 'Anthropic Claude';
	}

	public function test_connection(): bool|\WP_Error {
		if ( $this->api_key === '' ) {
			return new \WP_Error( 'dx_ui_missing_key', __( 'Anthropic API key is not configured.', 'dx-ui' ), array( 'status' => 400 ) );
		}

		$response = $this->send(
			array(
				'model'         => $this->model,
				'max_tokens'    => 64,
				'messages'      => array(
					array(
						'role'    => 'user',
						'content' => 'Reply with the single word pong.',
					),
				),
				'output_config' => array( 'effort' => 'low' ),
			),
			30
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( $response['code'] < 200 || $response['code'] >= 300 ) {
			return $this->http_error( $response['code'], $response['body'], __( 'Anthropic connection failed.', 'dx-ui' ) );
		}

		return true;
	}

	public function generate( string $system, string $user, array $args = array() ): array|\WP_Error {
		if ( $this->api_key === '' ) {
			return new \WP_Error( 'dx_ui_missing_key', __( 'Anthropic API key is not configured.', 'dx-ui' ), array( 'status' => 400 ) );
		}

		$payload                            = $this->payload( $system, $user, $args, 8192 );
		$payload['output_config']['format'] = array(
			'type'   => 'json_schema',
			'schema' => $this->schema(),
		);

		$text = $this->answer( $payload, __( 'Claude generation failed.', 'dx-ui' ) );

		return is_wp_error( $text ) ? $text : $this->parse_generation( $text );
	}

	public function complete( string $system, string $user, array $args = array() ): string|\WP_Error {
		if ( $this->api_key === '' ) {
			return new \WP_Error( 'dx_ui_missing_key', __( 'Anthropic API key is not configured.', 'dx-ui' ), array( 'status' => 400 ) );
		}

		return $this->answer( $this->payload( $system, $user, $args, 8192 ), __( 'Claude did not answer.', 'dx-ui' ) );
	}

	/**
	 * The request for one system prompt and one user message.
	 *
	 * @param array<string, mixed> $args max_tokens; effort (low, medium, high, xhigh, max), when the caller knows the task is small.
	 * @return array<string, mixed>
	 */
	private function payload( string $system, string $user, array $args, int $max_tokens ): array {
		$payload = array(
			'model'      => $this->model,
			'max_tokens' => isset( $args['max_tokens'] ) ? (int) $args['max_tokens'] : $max_tokens,
			// The system prompt is the same for every call of a kind: the calls of one run read it from the cache. A prompt shorter
			// than the model's least cacheable one is not cached, and costs nothing more.
			'system'     => array(
				array(
					'type'          => 'text',
					'text'          => $system,
					'cache_control' => array( 'type' => 'ephemeral' ),
				),
			),
			'messages'   => array(
				array(
					'role'    => 'user',
					'content' => $user,
				),
			),
		);
		$effort = isset( $args['effort'] ) && is_string( $args['effort'] ) ? $args['effort'] : '';
		if ( in_array( $effort, array( 'low', 'medium', 'high', 'xhigh', 'max' ), true ) ) {
			$payload['output_config'] = array( 'effort' => $effort );
		}
		if ( in_array( $this->model, self::FALLBACK_MODELS, true ) ) {
			$payload['fallbacks'] = 'default';
		}

		return $payload;
	}

	/**
	 * The text of Claude's answer, or why there is none.
	 *
	 * @param array<string, mixed> $payload
	 */
	private function answer( array $payload, string $failed ): string|\WP_Error {
		$response = $this->send( $payload );
		// A model or an account that does not take a part of the request: asked again without it, the server-side fallback first.
		foreach ( array( 'fallbacks', 'output_config' ) as $part ) {
			if ( is_wp_error( $response ) || $response['code'] !== 400 || ! isset( $payload[ $part ] ) ) {
				continue;
			}
			if ( str_contains( $response['body'], $part ) || ( 'fallbacks' === $part && str_contains( $response['body'], self::FALLBACK_BETA ) ) ) {
				unset( $payload[ $part ] );
				$response = $this->send( $payload );
			}
		}
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( $response['code'] < 200 || $response['code'] >= 300 ) {
			return $this->http_error( $response['code'], $response['body'], $failed );
		}

		$decoded = Remote_Client::decode_body( $response['body'] );
		if ( is_wp_error( $decoded ) ) {
			return $decoded;
		}

		$stop = (string) ( $decoded['stop_reason'] ?? '' );
		if ( 'refusal' === $stop ) {
			$category = is_array( $decoded['stop_details'] ?? null ) ? (string) ( $decoded['stop_details']['category'] ?? '' ) : '';

			return new \WP_Error(
				'dx_ui_engine_refusal',
				'' !== $category
					/* translators: %s: the category the API gave, e.g. cyber */
					? sprintf( __( 'Claude declined this request (%s). Nothing was changed.', 'dx-ui' ), sanitize_text_field( $category ) )
					: __( 'Claude declined this request. Nothing was changed.', 'dx-ui' ),
				array( 'status' => 422 )
			);
		}

		$text = '';
		foreach ( is_array( $decoded['content'] ?? null ) ? $decoded['content'] : array() as $block ) {
			// By type: an answer can open with thinking blocks, and a fallback leaves a block where the model changed.
			if ( is_array( $block ) && ( $block['type'] ?? '' ) === 'text' ) {
				$text .= (string) ( $block['text'] ?? '' );
			}
		}

		if ( 'max_tokens' === $stop ) {
			return new \WP_Error(
				'dx_ui_engine_truncated',
				sprintf(
					/* translators: %d: the most tokens the answer could have */
					__( 'Claude\'s answer was cut off at its limit of %d tokens, so it is not used. A smaller part asks for a shorter answer.', 'dx-ui' ),
					(int) $payload['max_tokens']
				),
				array(
					'status' => 502,
					'text'   => $text,
				)
			);
		}

		return $text;
	}

	/**
	 * The API's response, asked again a few seconds later when the API is busy or briefly failing (as its SDKs do, twice). The wait is
	 * the one the API asks for (retry-after) or a short growing one; a wait longer than MAX_WAIT is not waited for, and none past
	 * WAIT_BUDGET in all, so one call does not hold the request that made it.
	 *
	 * @param array<string, mixed> $payload
	 * @return array{code:int, body:string, headers:array<string, mixed>}|\WP_Error
	 */
	private function send( array $payload, int $timeout = Remote_Client::DEFAULT_TIMEOUT ): array|\WP_Error {
		$waited = 0.0;
		for ( $attempt = 0; ; ++$attempt ) {
			$response = Remote_Client::post_json( self::API, $this->headers( $payload ), $payload, $timeout );
			if ( is_wp_error( $response ) || $attempt >= self::RETRIES ) {
				return $response;
			}
			$wait = self::retry_wait( $response, $attempt );
			if ( null === $wait || $wait > self::MAX_WAIT || $waited + $wait > self::WAIT_BUDGET ) {
				return $response;
			}
			if ( $wait > 0 ) {
				usleep( (int) round( $wait * 1000000 ) );
			}
			$waited += $wait;
		}
	}

	/**
	 * How long to wait before asking again, or null when it is not worth asking again.
	 *
	 * @param array{code:int, body:string, headers:array<string, mixed>} $response
	 */
	private static function retry_wait( array $response, int $attempt ): ?float {
		// An answer is never asked for again, whatever its headers say.
		if ( $response['code'] < 400 ) {
			return null;
		}
		$headers = array_change_key_case( $response['headers'], CASE_LOWER );
		$header  = static function ( string $name ) use ( $headers ): string {
			$value = $headers[ $name ] ?? '';

			return trim( (string) ( is_array( $value ) ? reset( $value ) : $value ) );
		};
		// The API says itself whether asking again can help.
		$should = strtolower( $header( 'x-should-retry' ) );
		if ( 'false' === $should || ( 'true' !== $should && ! in_array( $response['code'], self::RETRY_CODES, true ) ) ) {
			return null;
		}
		$ms = $header( 'retry-after-ms' );
		if ( is_numeric( $ms ) ) {
			return max( 0.0, (float) $ms / 1000 );
		}
		$after = $header( 'retry-after' );
		if ( is_numeric( $after ) ) {
			return max( 0.0, (float) $after );
		}

		// 0.5 s, then 1 s, with a little jitter so callers that failed together do not come back together.
		return min( self::MAX_WAIT, 0.5 * ( 2 ** $attempt ) ) * ( 1 - 0.25 * ( wp_rand( 0, 100 ) / 100 ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function schema(): array {
		return Schema::generation();
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, string>
	 */
	private function headers( array $payload = array() ): array {
		$headers = array(
			'x-api-key'         => $this->api_key,
			'anthropic-version' => '2023-06-01',
		);
		if ( isset( $payload['fallbacks'] ) ) {
			$headers['anthropic-beta'] = self::FALLBACK_BETA;
		}

		return $headers;
	}
}
