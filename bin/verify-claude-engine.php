<?php
/**
 * The Claude engine asks the current models, says what it got back for what it is, asks again when the API is busy, and lets the
 * calls of one run share their system prompt in the prompt cache.
 *
 *   wp eval-file bin/verify-claude-engine.php
 *
 * The engine named a model of the line before (claude-sonnet-5) by default and in its list; it read only the text of an answer, so
 * one cut off at max_tokens (the critic asks for 1,200 tokens, the planner 1,500, and the model thinks within them) was "not in the
 * shape that was asked for", and a request Claude declined came back as no answer at all; a 429 or a 529 failed the step on the
 * spot; and the same system prompt was sent and paid for in full on every call of a run. Here every request is answered by a stub
 * (pre_http_request): nothing reaches the API and nothing is spent.
 *
 * Makes a draft page and removes it.
 *
 * @package DX_UI
 */

use DX_UI\Compiler\Chunked_Generator;
use DX_UI\Connectors\Source_Document;
use DX_UI\Engines\Abstract_Engine;
use DX_UI\Engines\Claude_Engine;
use DX_UI\Engines\Engine_Factory;
use DX_UI\Pages\Ai_Budget;
use DX_UI\Pages\Page_Critic;
use DX_UI\Pages\Page_Planner;
use DX_UI\Settings\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$fail   = 0;
$pass   = 0;
$expect = static function ( string $what, bool $ok, $detail = '' ) use ( &$fail, &$pass ): void {
	if ( $ok ) {
		++$pass;
		echo "  ok    $what\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
		return;
	}
	++$fail;
	echo "  FAIL  $what" . ( '' !== $detail && null !== $detail ? '  — ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) : '' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
};

// The API, stubbed: each request is kept, and answered by the next of the queued replies.
$sent  = array();
$queue = array();
$reply = static function ( int $code, array $body, array $headers = array() ): array {
	return array(
		'headers'  => $headers,
		'body'     => (string) wp_json_encode( $body ),
		'response' => array(
			'code'    => $code,
			'message' => '',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};
$message = static fn( array $content, string $stop = 'end_turn', array $extra = array() ): array => array_merge(
	array(
		'id'          => 'msg_stub',
		'type'        => 'message',
		'role'        => 'assistant',
		'model'       => 'claude-sonnet-5-5',
		'content'     => $content,
		'stop_reason' => $stop,
	),
	$extra
);
$text  = static fn( string $words ): array => array( 'type' => 'text', 'text' => $words );
$error = static fn( string $type, string $words ): array => array( 'type' => 'error', 'error' => array( 'type' => $type, 'message' => $words ) );
$stub  = static function ( $pre, $args, $url ) use ( &$sent, &$queue ) {
	if ( ! str_starts_with( (string) $url, 'https://api.anthropic.com/' ) ) {
		return $pre;
	}
	$sent[] = array(
		'headers' => (array) ( $args['headers'] ?? array() ),
		'body'    => json_decode( (string) ( $args['body'] ?? '' ), true ),
	);

	return array() !== $queue ? array_shift( $queue ) : new WP_Error( 'http_request_failed', 'No reply queued.' );
};
add_filter( 'pre_http_request', $stub, 10, 3 );
$run = static function ( array $replies, callable $call ) use ( &$sent, &$queue ) {
	$sent  = array();
	$queue = $replies;

	return $call();
};

echo "The models\n";
$expect( 'a site that has not picked one gets Claude Sonnet 5.5', 'claude-sonnet-5-5' === Options::defaults()['anthropic_model'] && 'claude-sonnet-5-5' === Claude_Engine::DEFAULT_MODEL );
$claude = array_values( array_filter( Engine_Factory::catalog(), static fn( $p ) => 'claude' === $p['id'] ) )[0]['models'] ?? array();
$ids    = array_column( $claude, 'id' );
$expect( 'Settings offers Sonnet 5.5 first, as the one to take, then Opus 5.5 and Haiku 5.5', array( 'claude-sonnet-5-5', 'claude-opus-5-5', 'claude-haiku-5-5' ) === array_slice( $ids, 0, 3 ) && str_contains( (string) $claude[0]['label'], 'recommended' ), $ids );
$expect( 'the old names that stand for "the current Sonnet" lead to Sonnet 5.5', 'claude-sonnet-5-5' === Engine_Factory::resolve_model( 'claude-3.7-sonnet' ) && 'claude-sonnet-5-5' === Engine_Factory::resolve_model( 'claude-3-5-sonnet' ) );
$expect( 'a model a site picked by name is the one it gets', 'claude-sonnet-5' === Engine_Factory::resolve_model( 'claude-sonnet-5' ) && 'claude-opus-5-5' === Engine_Factory::resolve_model( 'claude-opus-5-5' ) && in_array( 'claude-sonnet-5', $ids, true ) );

echo "\nWhat is asked\n";
$engine = new Claude_Engine( 'sk-test' );
$run( array( $reply( 200, $message( array( $text( 'Hello' ) ) ) ) ), static fn() => $engine->complete( 'You are a careful reviewer.', 'Review this.', array( 'max_tokens' => 1200 ) ) );
$body = $sent[0]['body'] ?? array();
$head = $sent[0]['headers'] ?? array();
$expect( 'the model, the limit and the user\'s words', 'claude-sonnet-5-5' === ( $body['model'] ?? '' ) && 1200 === ( $body['max_tokens'] ?? 0 ) && 'Review this.' === ( $body['messages'][0]['content'] ?? '' ), $body );
$expect( 'the system prompt marked for the prompt cache', 'You are a careful reviewer.' === ( $body['system'][0]['text'] ?? '' ) && array( 'type' => 'ephemeral' ) === ( $body['system'][0]['cache_control'] ?? null ), $body['system'] ?? null );
$expect( 'no effort unless the caller names one (the model\'s own)', ! isset( $body['output_config'] ) );
$expect( 'a declined request falls back to the model the API picks, with the header that turns it on', 'default' === ( $body['fallbacks'] ?? '' ) && 'server-side-fallback-2026-07-01' === ( $head['anthropic-beta'] ?? '' ), array( $body['fallbacks'] ?? null, $head ) );
$expect( 'the key and the API version in the headers', 'sk-test' === ( $head['x-api-key'] ?? '' ) && '2023-06-01' === ( $head['anthropic-version'] ?? '' ) );
$run( array( $reply( 200, $message( array( $text( '{}' ) ) ) ) ), static fn() => $engine->complete( 's', 'u', array( 'effort' => 'low' ) ) );
$expect( 'an effort the caller names is asked for', array( 'effort' => 'low' ) === ( $sent[0]['body']['output_config'] ?? null ) && 8192 === ( $sent[0]['body']['max_tokens'] ?? 0 ) );
$run( array( $reply( 200, $message( array( $text( '{}' ) ) ) ) ), static fn() => $engine->complete( 's', 'u', array( 'effort' => 'enormous' ) ) );
$expect( '…and one that is not an effort is not', ! isset( $sent[0]['body']['output_config'] ) );
$run( array( $reply( 200, $message( array( $text( '{}' ) ) ) ) ), static fn() => $engine->generate( 's', 'u', array( 'effort' => 'medium' ) ) );
$expect( 'a design is asked for in the schema it is read with, with the effort named', 'json_schema' === ( $sent[0]['body']['output_config']['format']['type'] ?? '' ) && 'medium' === ( $sent[0]['body']['output_config']['effort'] ?? '' ) );
foreach ( array( 'claude-haiku-5-5', 'claude-sonnet-5' ) as $model ) {
	$run( array( $reply( 200, $message( array( $text( 'x' ) ) ) ) ), static fn() => ( new Claude_Engine( 'sk-test', $model ) )->complete( 's', 'u' ) );
	$expect( "{$model}: no fallback, which the API has none of for it", ! isset( $sent[0]['body']['fallbacks'] ) && ! isset( $sent[0]['headers']['anthropic-beta'] ) );
}

echo "\nWhat comes back\n";
$got = $run(
	array( $reply( 200, $message( array( array( 'type' => 'thinking', 'thinking' => '', 'signature' => 'x' ), $text( 'One ' ), array( 'type' => 'fallback', 'from' => array( 'model' => 'a' ), 'to' => array( 'model' => 'b' ) ), $text( 'two' ) ) ) ) ),
	static fn() => $engine->complete( 's', 'u' )
);
$expect( 'the answer\'s text, read by block type (thinking and fallback blocks are not words)', 'One two' === $got, $got );
$got = $run( array( $reply( 200, $message( array( $text( '{"notes":[' ) ), 'max_tokens' ) ) ), static fn() => $engine->complete( 's', 'u', array( 'max_tokens' => 1200 ) ) );
$expect( 'an answer cut off at its limit is said to be, with the limit, not taken as an answer', is_wp_error( $got ) && 'dx_ui_engine_truncated' === $got->get_error_code() && str_contains( $got->get_error_message(), '1200' ), is_wp_error( $got ) ? $got->get_error_message() : $got );
$got = $run( array( $reply( 200, $message( array( $text( '{"block_title":"A","gutenberg_markup":"<!-- wp:para' ) ), 'max_tokens' ) ) ), static fn() => $engine->generate( 's', 'u' ) );
$expect( '…for a design too, before its JSON is read', is_wp_error( $got ) && 'dx_ui_engine_truncated' === $got->get_error_code() );
$got = $run( array( $reply( 200, $message( array(), 'refusal', array( 'stop_details' => array( 'type' => 'refusal', 'category' => 'cyber', 'explanation' => '' ) ) ) ) ), static fn() => $engine->complete( 's', 'u' ) );
$expect( 'a request Claude declined is said to be, with the reason the API gave', is_wp_error( $got ) && 'dx_ui_engine_refusal' === $got->get_error_code() && str_contains( $got->get_error_message(), 'cyber' ), is_wp_error( $got ) ? $got->get_error_message() : $got );
$got = $run( array( $reply( 200, $message( array(), 'refusal' ) ) ), static fn() => $engine->generate( 's', 'u' ) );
$expect( '…and without one', is_wp_error( $got ) && 'dx_ui_engine_refusal' === $got->get_error_code() );

echo "\nWhen the API is busy\n";
$busy = static fn( int $code, array $headers = array( 'retry-after' => '0' ) ) => $reply( $code, $error( 529 === $code ? 'overloaded_error' : 'rate_limit_error', 'Busy.' ), $headers );
$got  = $run( array( $busy( 529 ), $reply( 200, $message( array( $text( 'ok' ) ) ) ) ), static fn() => $engine->complete( 's', 'u' ) );
$expect( 'overloaded (529): asked again, and answered', 'ok' === $got && 2 === count( $sent ), array( $got, count( $sent ) ) );
$got = $run( array( $busy( 429 ), $busy( 429 ), $reply( 200, $message( array( $text( 'ok' ) ) ) ) ), static fn() => $engine->complete( 's', 'u' ) );
$expect( 'rate-limited (429) twice: asked a third time', 'ok' === $got && 3 === count( $sent ) );
$got = $run( array( $busy( 529 ), $busy( 529 ), $busy( 529 ), $reply( 200, $message( array( $text( 'never' ) ) ) ) ), static fn() => $engine->complete( 's', 'u' ) );
$expect( 'still busy after two more tries: the API\'s error, with its status', is_wp_error( $got ) && 3 === count( $sent ) && 529 === ( $got->get_error_data()['status'] ?? 0 ) && str_contains( $got->get_error_message(), 'Busy.' ), is_wp_error( $got ) ? $got->get_error_message() : $got );
$started = microtime( true );
$got     = $run( array( $busy( 529, array() ), $reply( 200, $message( array( $text( 'ok' ) ) ) ) ), static fn() => $engine->complete( 's', 'u' ) );
$took    = microtime( true ) - $started;
$expect( 'with no wait named, a short one (under a second)', 'ok' === $got && $took >= 0.3 && $took < 1.5, sprintf( '%.2f s', $took ) );
$got = $run( array( $busy( 429, array( 'retry-after' => '90' ) ), $reply( 200, $message( array( $text( 'ok' ) ) ) ) ), static fn() => $engine->complete( 's', 'u' ) );
$expect( 'a wait longer than a request can hold is not waited: the error at once', is_wp_error( $got ) && 1 === count( $sent ) );
$got = $run( array( $busy( 529, array( 'x-should-retry' => 'false' ) ), $reply( 200, $message( array( $text( 'ok' ) ) ) ) ), static fn() => $engine->complete( 's', 'u' ) );
$expect( 'the API saying not to ask again is heeded', is_wp_error( $got ) && 1 === count( $sent ) );
$got = $run( array( $reply( 400, $error( 'invalid_request_error', 'Try again.' ), array( 'x-should-retry' => 'true', 'retry-after' => '0' ) ), $reply( 200, $message( array( $text( 'ok' ) ) ) ) ), static fn() => $engine->complete( 's', 'u' ) );
$expect( '…and so is its saying to ask again, whatever the status', 'ok' === $got && 2 === count( $sent ) );
$got = $run( array( $reply( 200, $message( array( $text( 'first' ) ) ), array( 'x-should-retry' => 'true' ) ), $reply( 200, $message( array( $text( 'second' ) ) ) ) ), static fn() => $engine->complete( 's', 'u' ) );
$expect( 'an answer is taken, never asked for again', 'first' === $got && 1 === count( $sent ), array( $got, count( $sent ) ) );
$got = $run( array( $reply( 400, $error( 'invalid_request_error', 'messages: bad' ) ), $reply( 200, $message( array( $text( 'ok' ) ) ) ) ), static fn() => $engine->complete( 's', 'u' ) );
$expect( 'a request the API refuses as wrong (400) is not asked again', is_wp_error( $got ) && 1 === count( $sent ) && 400 === ( $got->get_error_data()['status'] ?? 0 ) );
$got = $run( array( $reply( 401, $error( 'authentication_error', 'invalid x-api-key' ) ) ), static fn() => $engine->complete( 's', 'u' ) );
$expect( '…nor a key it does not know (401)', is_wp_error( $got ) && 1 === count( $sent ) && str_contains( $got->get_error_message(), 'invalid x-api-key' ) );
$got = $run( array(), static fn() => $engine->complete( 's', 'u' ) );
$expect( 'a request that never reached the API is not asked again (it may have been sent)', is_wp_error( $got ) && 1 === count( $sent ) );

echo "\nWhat a model or an account does not take\n";
$got = $run( array( $reply( 400, $error( 'invalid_request_error', 'fallbacks: Extra inputs are not permitted' ) ), $reply( 200, $message( array( $text( 'ok' ) ) ) ) ), static fn() => $engine->complete( 's', 'u' ) );
$expect( 'no fallback for this account: asked again without it, and its header', 'ok' === $got && 2 === count( $sent ) && ! isset( $sent[1]['body']['fallbacks'] ) && ! isset( $sent[1]['headers']['anthropic-beta'] ) );
$got = $run( array( $reply( 400, $error( 'invalid_request_error', 'output_config.format: not supported' ) ), $reply( 200, $message( array( $text( '{"block_title":"A","gutenberg_markup":"<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->","custom_css":"","required_media":[]}' ) ) ) ) ), static fn() => $engine->generate( 's', 'u' ) );
$expect( 'no structured output for this model: asked again without it (as before)', ! is_wp_error( $got ) && 2 === count( $sent ) && ! isset( $sent[1]['body']['output_config'] ) && isset( $sent[1]['body']['fallbacks'] ), is_wp_error( $got ) ? $got->get_error_message() : '' );
$got = $run(
	array(
		$reply( 400, $error( 'invalid_request_error', 'fallbacks: not available' ) ),
		$reply( 400, $error( 'invalid_request_error', 'output_config.effort: not supported' ) ),
		$reply( 200, $message( array( $text( 'ok' ) ) ) ),
	),
	static fn() => $engine->complete( 's', 'u', array( 'effort' => 'low' ) )
);
$expect( '…both, one after the other', 'ok' === $got && 3 === count( $sent ) && ! isset( $sent[2]['body']['fallbacks'] ) && ! isset( $sent[2]['body']['output_config'] ) );

echo "\nThe callers\n";
// An engine that keeps what it is asked and answers as it is told.
$fake = new class() extends Abstract_Engine {
	/** @var array<int, array<string, mixed>> */
	public array $asked = array();
	/** @var array<int, mixed> */
	public array $answers = array();
	public function get_id(): string {
		return 'fake';
	}
	public function get_label(): string {
		return 'Fake';
	}
	public function test_connection(): bool|\WP_Error {
		return true;
	}
	public function generate( string $system, string $user, array $args = array() ): array|\WP_Error {
		$this->asked[] = array( 'user' => $user, 'args' => $args );
		$next          = array_shift( $this->answers );

		return is_wp_error( $next ) || is_array( $next ) ? $next : new \WP_Error( 'none', 'none' );
	}
	public function complete( string $system, string $user, array $args = array() ): string|\WP_Error {
		$this->asked[] = array( 'user' => $user, 'args' => $args );

		return new \WP_Error( 'stop', 'stop' );
	}
};
Page_Planner::run( $fake, Page_Planner::context( array(), array(), array( 'title' => 'About', 'type' => 'about' ), array( 'hero' ), array() ), new Ai_Budget( 100000 ) );
$expect( 'the planner asks for a short answer at low effort, so the model does not think past its limit', 'low' === ( $fake->asked[0]['args']['effort'] ?? '' ) && 1500 === ( $fake->asked[0]['args']['max_tokens'] ?? 0 ), $fake->asked[0]['args'] ?? null );
$page        = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Claude engine check', 'post_content' => '<!-- wp:paragraph --><p>Words</p><!-- /wp:paragraph -->' ) );
$fake->asked = array();
Page_Critic::ask( $fake, $page, array(), new Ai_Budget( 100000 ) );
wp_delete_post( $page, true );
$expect( '…and so does the critic', 'low' === ( $fake->asked[0]['args']['effort'] ?? '' ) && 1200 === ( $fake->asked[0]['args']['max_tokens'] ?? 0 ), $fake->asked[0]['args'] ?? null );
$fake->asked   = array();
$fake->answers = array(
	new WP_Error( 'dx_ui_engine_truncated', 'cut off' ),
	array( 'block_title' => 'A', 'gutenberg_markup' => '<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->', 'structures' => array(), 'custom_css' => '', 'custom_js' => '', 'required_media' => array() ),
);
$source = new Source_Document( 'html', 'Fixture', array( 'chunks' => array( array( 'title' => 'One', 'html' => '<section><p>A</p></section>' ) ) ) );
$part   = ( new Chunked_Generator( $fake ) )->generate( $source, '', 0 );
$expect( 'a part of a design cut off at its limit is asked again in the shorter prompt', 2 === count( $fake->asked ) && ! is_wp_error( $part ) && strlen( (string) $fake->asked[1]['user'] ) < strlen( (string) $fake->asked[0]['user'] ), array( count( $fake->asked ), is_wp_error( $part ) ? $part->get_error_message() : 'ok' ) );

remove_filter( 'pre_http_request', $stub, 10 );

echo "\n$pass passed, $fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI report.
exit( $fail > 0 ? 1 : 0 );
