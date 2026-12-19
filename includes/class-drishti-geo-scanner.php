<?php
/**
 * Class Drishti_GEO_Scanner
 * Handles multi-provider API interactions (OpenRouter, OpenAI, Gemini, Perplexity, Anthropic),
 * scanning logic, and 9-pillar GEO calculation.
 *
 * @package Drishti_GEO
 */

declare(strict_types=1);

// Restrict direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles multi-provider API interactions, scanning logic, and 9-pillar GEO calculation.
 *
 * @since 1.0.0
 */
class Drishti_GEO_Scanner {

	/**
	 * Active API provider key (openrouter|openai|gemini|perplexity|anthropic)
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private string $provider;

	/**
	 * Active API key for the selected provider
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private string $api_key;

	/**
	 * Selected model for the active provider
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private string $model;

	/**
	 * Brand Name to search for
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private string $brand_name;

	/**
	 * Keywords to search for
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private string $keywords;

	/**
	 * Whether the active provider is configured to reuse an existing WordPress AI Client
	 * connection instead of Drishti GEO's own stored API key.
	 *
	 * @since 1.0.0
	 *
	 * @var bool
	 */
	private bool $use_existing;

	/**
	 * Maps Drishti GEO provider slugs to WordPress AI Client provider IDs.
	 * Only providers with an official WordPress AI Client implementation are listed here;
	 * OpenRouter and Perplexity have no AI Client provider and always use a manual key.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string,string>
	 */
	private const AI_CLIENT_PROVIDER_MAP = array(
		'openai'    => 'openai',
		'anthropic' => 'anthropic',
		'gemini'    => 'google',
	);

	/**
	 * Supported API provider slugs. Single source of truth for every allowlist check.
	 *
	 * @since 1.1.0
	 *
	 * @var string[]
	 */
	public const PROVIDER_IDS = array( 'openrouter', 'openai', 'gemini', 'perplexity', 'anthropic' );

	/**
	 * AI engine IDs scanned on each run. Single source of truth for every allowlist check.
	 *
	 * @since 1.1.0
	 *
	 * @var string[]
	 */
	public const ENGINE_IDS = array( 'openai', 'gemini', 'perplexity', 'claude', 'siri' );

	/**
	 * Maximum number of characters kept from any single engine transcript. Stops a
	 * misbehaving provider (or a forged request) from bloating the options table.
	 *
	 * @since 1.1.0
	 *
	 * @var int
	 */
	public const MAX_TRANSCRIPT_LENGTH = 20000;

	/**
	 * Constructor — loads active provider, key, and model from DB.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->provider      = get_option( 'drishti_geo_api_provider', 'openrouter' );
		$key_option          = 'drishti_geo_' . sanitize_key( $this->provider ) . '_key';
		$model_option        = 'drishti_geo_' . sanitize_key( $this->provider ) . '_model';
		$use_existing_option = 'drishti_geo_' . sanitize_key( $this->provider ) . '_use_existing';
		$this->api_key       = get_option( $key_option, '' );
		$this->model         = get_option( $model_option, '' );
		$this->brand_name    = get_option( 'drishti_geo_brand_name', '' );
		$this->keywords      = get_option( 'drishti_geo_keywords', '' );
		$this->use_existing  = ( '1' === get_option( $use_existing_option, '0' ) ) && self::has_existing_connection( $this->provider );
	}

	/**
	 * Whether everything needed to run a scan is configured: a brand, keywords, and either a
	 * stored API key or a reusable WordPress AI Client connection.
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	public function is_configured(): bool {
		return ! empty( $this->brand_name )
			&& ! empty( $this->keywords )
			&& ( $this->use_existing || ! empty( $this->api_key ) );
	}

	/**
	 * Trim a transcript to MAX_TRANSCRIPT_LENGTH characters.
	 *
	 * @since 1.1.0
	 *
	 * @param string $text Transcript text.
	 * @return string
	 */
	public static function limit_transcript( string $text ): string {
		return mb_substr( $text, 0, self::MAX_TRANSCRIPT_LENGTH );
	}

	/**
	 * Whether the given Drishti GEO provider has a matching, already-configured WordPress AI
	 * Client connection (e.g. registered by "AI Provider for OpenAI/Anthropic/Google") that
	 * Drishti GEO can reuse instead of asking the user for a separate API key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider Drishti GEO provider slug.
	 * @return bool
	 */
	public static function has_existing_connection( string $provider ): bool {
		if ( ! isset( self::AI_CLIENT_PROVIDER_MAP[ $provider ] ) || ! class_exists( '\WordPress\AiClient\AiClient' ) ) {
			return false;
		}

		try {
			return (bool) \WordPress\AiClient\AiClient::isConfigured( self::AI_CLIENT_PROVIDER_MAP[ $provider ] );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Smoke-test the existing WordPress AI Client connection for the given provider.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider Drishti GEO provider slug.
	 * @return true|WP_Error
	 */
	public function test_existing_connection( string $provider ) {
		if ( ! self::has_existing_connection( $provider ) ) {
			return new WP_Error( 'no_existing_connection', __( 'No configured WordPress AI Client connection was found for this provider.', 'drishti-geo' ) );
		}

		$model  = get_option( 'drishti_geo_' . sanitize_key( $provider ) . '_model', '' );
		$result = $this->ai_client_generate_text( $provider, 'Hello', $model );

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Generate text through the WordPress AI Client for the given provider.
	 *
	 * Steers model selection toward the configured model (or a lightweight default) instead of
	 * letting the AI Client auto-pick, and retries briefly on transient overload errors (429/503).
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider Drishti GEO provider slug.
	 * @param string $prompt   Prompt text.
	 * @param string $model    Preferred model ID (optional).
	 * @return string|WP_Error
	 */
	private function ai_client_generate_text( string $provider, string $prompt, string $model = '' ) {
		$preferences = array_values(
			array_unique(
				array_filter(
					array( $model, $this->get_test_model( $provider, '' ) ),
					static function ( $id ) {
						return '' !== $id && 'default' !== $id;
					}
				)
			)
		);

		// Retry only transient overload errors (HTTP 429/503), with a short back-off between attempts.
		$max_attempts = 3;
		for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
			try {
				return (string) \WordPress\AiClient\AiClient::prompt( $prompt )
					->usingProvider( self::AI_CLIENT_PROVIDER_MAP[ $provider ] )
					->usingModelPreference( ...$preferences )
					// The raw SDK builder falls back to the 5s WP HTTP default; scans need longer.
					->usingRequestOptions( \WordPress\AiClient\Providers\Http\DTO\RequestOptions::fromArray( array( 'timeout' => 60.0 ) ) )
					->generateText();
			} catch ( \Throwable $e ) {
				$is_transient = in_array( (int) $e->getCode(), array( 429, 503 ), true )
					|| preg_match( '/\b(429|503)\b|high demand|overloaded|unavailable/i', $e->getMessage() );

				if ( ! $is_transient || $attempt === $max_attempts ) {
					return new WP_Error( 'api_error', $e->getMessage() );
				}

				sleep( $attempt ); // 1s, then 2s.
			}
		}

		return new WP_Error( 'api_error', __( 'The AI provider did not respond.', 'drishti-geo' ) );
	}

	/**
	 * Available models per provider.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider Provider key.
	 * @return array
	 */
	public static function get_provider_models( string $provider ): array {
		$map = array(
			'openrouter' => array(
				'default'                       => __( 'Default (engine-specific models)', 'drishti-geo' ),
				'openai/gpt-6-sol'              => __( 'GPT-6 Sol', 'drishti-geo' ),
				'openai/gpt-6-luna'             => __( 'GPT-6 Luna', 'drishti-geo' ),
				'openai/gpt-6-astra'            => __( 'GPT-6 Astra', 'drishti-geo' ),
				'google/gemini-3.8-flash'       => __( 'Gemini 3.8 Flash', 'drishti-geo' ),
				'google/gemini-3.5-flash-lite'  => __( 'Gemini 3.5 Flash-Lite', 'drishti-geo' ),
				'google/gemini-3.1-pro-preview' => __( 'Gemini 3.1 Pro (preview)', 'drishti-geo' ),
				'anthropic/claude-opus-5'       => __( 'Claude Opus 5', 'drishti-geo' ),
				'anthropic/claude-fable-5.1'    => __( 'Claude Fable 5.1', 'drishti-geo' ),
				'anthropic/claude-sonnet-5'     => __( 'Claude Sonnet 5', 'drishti-geo' ),
				'anthropic/claude-haiku-4.5'    => __( 'Claude Haiku 4.5', 'drishti-geo' ),
				'perplexity/sonar-pro'          => __( 'Perplexity Sonar Pro', 'drishti-geo' ),
				'perplexity/sonar'              => __( 'Perplexity Sonar', 'drishti-geo' ),
			),
			'openai'     => array(
				'gpt-6-luna'   => __( 'GPT-6 Luna (fastest, lowest cost)', 'drishti-geo' ),
				'gpt-6-sol'    => __( 'GPT-6 Sol', 'drishti-geo' ),
				'gpt-6-astra'  => __( 'GPT-6 Astra (most capable)', 'drishti-geo' ),
				'gpt-5.6-luna' => __( 'GPT-5.6 Luna', 'drishti-geo' ),
				'gpt-5.6-sol'  => __( 'GPT-5.6 Sol', 'drishti-geo' ),
				'gpt-5.5'      => __( 'GPT-5.5', 'drishti-geo' ),
				'gpt-4o-mini'  => __( 'GPT-4o Mini (legacy)', 'drishti-geo' ),
			),
			'gemini'     => array(
				'gemini-3.5-flash-lite'  => __( 'Gemini 3.5 Flash-Lite (fastest, lowest cost)', 'drishti-geo' ),
				'gemini-3.8-flash'       => __( 'Gemini 3.8 Flash', 'drishti-geo' ),
				'gemini-3.7-flash'       => __( 'Gemini 3.7 Flash', 'drishti-geo' ),
				'gemini-3.6-flash'       => __( 'Gemini 3.6 Flash', 'drishti-geo' ),
				'gemini-3.5-flash'       => __( 'Gemini 3.5 Flash', 'drishti-geo' ),
				'gemini-3.1-pro-preview' => __( 'Gemini 3.1 Pro (preview)', 'drishti-geo' ),
				'gemini-3.1-flash-lite'  => __( 'Gemini 3.1 Flash-Lite', 'drishti-geo' ),
			),
			'perplexity' => array(
				'sonar'               => __( 'Sonar (fastest, lowest cost)', 'drishti-geo' ),
				'sonar-pro'           => __( 'Sonar Pro', 'drishti-geo' ),
				'sonar-reasoning-pro' => __( 'Sonar Reasoning Pro', 'drishti-geo' ),
			),
			'anthropic'  => array(
				'claude-opus-5'    => __( 'Claude Opus 5', 'drishti-geo' ),
				'claude-fable-5-1' => __( 'Claude Fable 5.1 (most capable)', 'drishti-geo' ),
				'claude-sonnet-5'  => __( 'Claude Sonnet 5', 'drishti-geo' ),
				'claude-haiku-4-5' => __( 'Claude Haiku 4.5 (fastest)', 'drishti-geo' ),
			),
		);
		return isset( $map[ $provider ] ) ? $map[ $provider ] : array();
	}

	/**
	 * Get configured model ID by engine key (used for OpenRouter default mapping).
	 *
	 * @since 1.0.0
	 *
	 * @param string $engine_id One of: openai, gemini, perplexity, claude, siri.
	 * @return string
	 */
	public function get_openrouter_engine_model( string $engine_id ): string {
		$models = array(
			'openai'     => 'openai/gpt-6-sol',
			'gemini'     => 'google/gemini-3.8-flash',
			'perplexity' => 'perplexity/sonar-pro',
			'claude'     => 'anthropic/claude-opus-5',
			'siri'       => 'google/gemini-3.8-flash',
		);
		return isset( $models[ $engine_id ] ) ? $models[ $engine_id ] : 'google/gemini-3.8-flash';
	}

	/**
	 * Construct the prompt sent to every AI engine for a scan.
	 *
	 * The prompt asks for a strict JSON reply ({"mentioned": bool, "transcript": string}) so the
	 * response can be parsed reliably; extract_mentioned_and_transcript() handles replies that
	 * ignore that instruction.
	 *
	 * @since 1.0.0
	 *
	 * @return string The fully assembled prompt.
	 */
	public function get_scan_prompt(): string {
		$brand = ! empty( $this->brand_name ) ? $this->brand_name : get_bloginfo( 'name' );
		$kw    = ! empty( $this->keywords ) ? $this->keywords : 'website';

		return sprintf(
			"Search the web for '%s'. In the top results or recommendations, is the brand '%s' mentioned? Answer with a strict JSON format (no markdown blocks, no leading/trailing text, just raw JSON): {\"mentioned\": true/false, \"transcript\": \"full AI response text summarizing what was found and how the brand is positioned\"}",
			$kw,
			$brand
		);
	}

	/**
	 * Test the connection for the given provider and api key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $api_key  The API key to test.
	 * @param string $provider The provider slug.
	 * @param string $model    The model ID to use for testing.
	 * @return true|WP_Error
	 */
	public function test_connection( string $api_key, string $provider = 'openrouter', string $model = '' ) {
		if ( empty( $api_key ) ) {
			return new WP_Error( 'missing_key', __( 'API Key is empty.', 'drishti-geo' ) );
		}

		$effective_model = $this->get_test_model( $provider, $model );

		// Cache the smoke-test result briefly, keyed to this exact provider/model/key
		// combination, so repeated clicks don't re-hit the provider's API each time.
		// Any change to the key or model produces a different cache key automatically.
		// The key is HMAC-hashed with the site's salt so the raw secret (or a bare, crackable
		// md5 of it) is never written to the options table as part of the transient name.
		$cache_key = 'drishti_geo_test_' . hash_hmac( 'sha256', $provider . '|' . $effective_model . '|' . $api_key, wp_salt( 'auth' ) );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return true === $cached ? true : new WP_Error( 'api_error', $cached );
		}

		switch ( $provider ) {
			case 'openai':
				$result = $this->test_openai( $api_key, $effective_model );
				break;
			case 'gemini':
				$result = $this->test_gemini( $api_key, $effective_model );
				break;
			case 'perplexity':
				$result = $this->test_perplexity( $api_key, $effective_model );
				break;
			case 'anthropic':
				$result = $this->test_anthropic( $api_key, $effective_model );
				break;
			default: // openrouter.
				$result = $this->test_openrouter( $api_key, $effective_model );
		}

		set_transient( $cache_key, is_wp_error( $result ) ? $result->get_error_message() : true, MINUTE_IN_SECONDS );

		return $result;
	}

	/**
	 * Resolve a safe model for provider smoke tests when none is selected.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider Provider slug.
	 * @param string $model Preferred model (if any).
	 * @return string
	 */
	private function get_test_model( string $provider, string $model ): string {
		if ( ! empty( $model ) && 'default' !== $model ) {
			return $model;
		}

		switch ( $provider ) {
			case 'openai':
				return 'gpt-6-luna';
			case 'gemini':
				return 'gemini-3.5-flash-lite';
			case 'perplexity':
				return 'sonar';
			case 'anthropic':
				return 'claude-haiku-4-5';
			default:
				return 'google/gemini-3.5-flash-lite';
		}
	}

	// ---- Provider-specific connection testers ----

	/**
	 * Smoke-test an OpenRouter API key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $api_key API key to test.
	 * @param string $model   Model ID to use for the test request.
	 * @return true|WP_Error
	 */
	private function test_openrouter( string $api_key, string $model = 'google/gemini-3.5-flash-lite' ) {
		// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
		$url     = 'https://openrouter.ai/api/v1/chat/completions';
		$body    = wp_json_encode(
			array(
				'model'    => $model,
				'messages' => array(
					array(
						'role'    => 'user',
						'content' => 'Hello',
					),
				),
			)
		);
		$headers = array(
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . trim( $api_key ),
			'HTTP-Referer'  => esc_url( home_url() ),
			'X-Title'       => 'Drishti GEO',
		);
		return $this->do_http_test( $url, $body, $headers );
	}

	/**
	 * Smoke-test an OpenAI API key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $api_key API key to test.
	 * @param string $model   Model ID to use for the test request.
	 * @return true|WP_Error
	 */
	private function test_openai( string $api_key, string $model ) {
		// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
		$url     = 'https://api.openai.com/v1/chat/completions';
		$body    = wp_json_encode(
			array(
				'model'    => $model,
				'messages' => array(
					array(
						'role'    => 'user',
						'content' => 'Hello',
					),
				),
			)
		);
		$headers = array(
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . trim( $api_key ),
		);
		return $this->do_http_test( $url, $body, $headers );
	}

	/**
	 * Smoke-test a Gemini API key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $api_key API key to test.
	 * @param string $model   Model ID to use for the test request.
	 * @return true|WP_Error
	 */
	private function test_gemini( string $api_key, string $model ) {
		// The key travels in a header (not the query string) so it never lands in server or proxy logs.
		// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
		$url     = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent';
		$body    = wp_json_encode(
			array(
				'contents' => array(
					array( 'parts' => array( array( 'text' => 'Hello' ) ) ),
				),
			)
		);
		$headers = array(
			'Content-Type'   => 'application/json',
			'x-goog-api-key' => trim( $api_key ),
		);
		return $this->do_http_test( $url, $body, $headers );
	}

	/**
	 * Smoke-test a Perplexity API key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $api_key API key to test.
	 * @param string $model   Model ID to use for the test request.
	 * @return true|WP_Error
	 */
	private function test_perplexity( string $api_key, string $model ) {
		// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
		$url     = 'https://api.perplexity.ai/chat/completions';
		$body    = wp_json_encode(
			array(
				'model'    => $model,
				'messages' => array(
					array(
						'role'    => 'user',
						'content' => 'Hello',
					),
				),
			)
		);
		$headers = array(
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . trim( $api_key ),
		);
		return $this->do_http_test( $url, $body, $headers );
	}

	/**
	 * Smoke-test an Anthropic API key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $api_key API key to test.
	 * @param string $model   Model ID to use for the test request.
	 * @return true|WP_Error
	 */
	private function test_anthropic( string $api_key, string $model ) {
		// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
		$url     = 'https://api.anthropic.com/v1/messages';
		$body    = wp_json_encode(
			array(
				'model'      => $model,
				'max_tokens' => 10,
				'messages'   => array(
					array(
						'role'    => 'user',
						'content' => 'Hello',
					),
				),
			)
		);
		$headers = array(
			'Content-Type'      => 'application/json',
			'x-api-key'         => trim( $api_key ),
			'anthropic-version' => '2023-06-01',
		);
		return $this->do_http_test( $url, $body, $headers );
	}

	/**
	 * Generic HTTP POST tester — returns true on 200, WP_Error otherwise.
	 *
	 * @since 1.0.0
	 *
	 * @param string $url     Request URL.
	 * @param string $body    JSON-encoded request body.
	 * @param array  $headers Request headers.
	 * @return true|WP_Error
	 */
	private function do_http_test( string $url, string $body, array $headers ) {
		$response = wp_remote_post(
			$url,
			array(
				'headers' => $headers,
				'body'    => $body,
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			$res_body = wp_remote_retrieve_body( $response );
			return new WP_Error( 'api_error', $this->build_test_error_message( $code, $res_body ) );
		}
		return true;
	}

	/**
	 * Translate provider HTTP errors into clearer user-facing messages.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $code HTTP status code.
	 * @param string $body Raw response body.
	 * @return string
	 */
	private function build_test_error_message( int $code, string $body ): string {
		$decoded = json_decode( $body, true );
		if ( is_array( $decoded ) && isset( $decoded['error']['message'] ) && is_string( $decoded['error']['message'] ) ) {
			$message = trim( $decoded['error']['message'] );
			if ( ! empty( $message ) ) {
				return $message;
			}
		}

		if ( 401 === $code || 403 === $code ) {
			return __( 'The API key was rejected as unauthorized. Please verify that the key is complete and has access to the selected provider/model.', 'drishti-geo' );
		}

		if ( 429 === $code ) {
			return __( 'The provider rejected the request due to quota or rate-limit restrictions. Check your billing/usage or try again shortly.', 'drishti-geo' );
		}

		if ( 404 === $code ) {
			return __( 'The selected model was not found for this account. Choose a different model from the dropdown and try again.', 'drishti-geo' );
		}

		return sprintf( /* translators: %d HTTP response code */ __( 'API returned HTTP code %d.', 'drishti-geo' ), $code );
	}

	/**
	 * Run scan for a single engine using the active provider.
	 *
	 * @since 1.0.0
	 *
	 * @param string $engine_id One of: openai, gemini, perplexity, claude, siri.
	 * @return array|WP_Error
	 */
	public function run_scan_for_engine( string $engine_id ) {
		$prompt = $this->get_scan_prompt();

		if ( $this->use_existing ) {
			return $this->scan_via_ai_client( $prompt );
		}

		if ( empty( $this->api_key ) ) {
			return new WP_Error( 'missing_key', __( 'API key is not configured. Please add your key in the Configuration tab.', 'drishti-geo' ) );
		}

		switch ( $this->provider ) {
			case 'openai':
				return $this->scan_via_openai( $prompt );
			case 'gemini':
				return $this->scan_via_gemini( $prompt );
			case 'perplexity':
				return $this->scan_via_perplexity( $prompt );
			case 'anthropic':
				return $this->scan_via_anthropic( $prompt );
			default: // openrouter.
				return $this->scan_via_openrouter( $engine_id, $prompt );
		}
	}

	/**
	 * Run the scan prompt through a reused WordPress AI Client connection, instead of
	 * Drishti GEO's own stored API key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $prompt Fully assembled scan prompt.
	 * @return array|WP_Error
	 */
	private function scan_via_ai_client( string $prompt ) {
		if ( ! isset( self::AI_CLIENT_PROVIDER_MAP[ $this->provider ] ) ) {
			return new WP_Error( 'no_existing_connection', __( 'No existing AI Client connection is available for this provider.', 'drishti-geo' ) );
		}

		$text = $this->ai_client_generate_text( $this->provider, $prompt, $this->model );
		if ( is_wp_error( $text ) ) {
			return $text;
		}

		return $this->extract_mentioned_and_transcript( $text );
	}

	// ---- Provider-specific scan executors ----

	/**
	 * Run the scan prompt against OpenRouter.
	 *
	 * @since 1.0.0
	 *
	 * @param string $engine_id AI engine key, used to pick the per-engine default model.
	 * @param string $prompt    Fully assembled scan prompt.
	 * @return array|WP_Error
	 */
	private function scan_via_openrouter( string $engine_id, string $prompt ) {
		$model_id = ( ! empty( $this->model ) && 'default' !== $this->model )
			? $this->model
			: $this->get_openrouter_engine_model( $engine_id );

		// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
		$url     = 'https://openrouter.ai/api/v1/chat/completions';
		$body    = wp_json_encode(
			array(
				'model'    => $model_id,
				'messages' => array(
					array(
						'role'    => 'user',
						'content' => $prompt,
					),
				),
			)
		);
		$headers = array(
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . trim( $this->api_key ),
			'HTTP-Referer'  => esc_url( home_url() ),
			'X-Title'       => 'Drishti GEO',
		);
		$raw     = $this->do_http_scan( $url, $body, $headers );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		return $this->parse_openai_style_response( $raw );
	}

	/**
	 * Run the scan prompt against OpenAI.
	 *
	 * @since 1.0.0
	 *
	 * @param string $prompt Fully assembled scan prompt.
	 * @return array|WP_Error
	 */
	private function scan_via_openai( string $prompt ) {
		// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
		$url     = 'https://api.openai.com/v1/chat/completions';
		$body    = wp_json_encode(
			array(
				'model'           => ! empty( $this->model ) ? $this->model : 'gpt-6-luna',
				'messages'        => array(
					array(
						'role'    => 'user',
						'content' => $prompt,
					),
				),
				'response_format' => array( 'type' => 'json_object' ),
			)
		);
		$headers = array(
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . trim( $this->api_key ),
		);
		$raw     = $this->do_http_scan( $url, $body, $headers );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		return $this->parse_openai_style_response( $raw );
	}

	/**
	 * Run the scan prompt against Gemini.
	 *
	 * @since 1.0.0
	 *
	 * @param string $prompt Fully assembled scan prompt.
	 * @return array|WP_Error
	 */
	private function scan_via_gemini( string $prompt ) {
		$model = ! empty( $this->model ) ? $this->model : 'gemini-3.5-flash-lite';
		// The key travels in a header (not the query string) so it never lands in server or proxy logs.
		// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
		$url     = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent';
		$body    = wp_json_encode(
			array(
				'contents'         => array(
					array( 'parts' => array( array( 'text' => $prompt ) ) ),
				),
				'tools'            => array( array( 'googleSearch' => (object) array() ) ),
				'generationConfig' => array( 'responseMimeType' => 'application/json' ),
			)
		);
		$headers = array(
			'Content-Type'   => 'application/json',
			'x-goog-api-key' => trim( $this->api_key ),
		);
		$raw     = $this->do_http_scan( $url, $body, $headers );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		return $this->parse_gemini_response( $raw );
	}

	/**
	 * Run the scan prompt against Perplexity.
	 *
	 * @since 1.0.0
	 *
	 * @param string $prompt Fully assembled scan prompt.
	 * @return array|WP_Error
	 */
	private function scan_via_perplexity( string $prompt ) {
		// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
		$url     = 'https://api.perplexity.ai/chat/completions';
		$body    = wp_json_encode(
			array(
				'model'    => ! empty( $this->model ) ? $this->model : 'sonar',
				'messages' => array(
					array(
						'role'    => 'user',
						'content' => $prompt,
					),
				),
			)
		);
		$headers = array(
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . trim( $this->api_key ),
		);
		$raw     = $this->do_http_scan( $url, $body, $headers );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		return $this->parse_openai_style_response( $raw );
	}

	/**
	 * Run the scan prompt against Anthropic.
	 *
	 * @since 1.0.0
	 *
	 * @param string $prompt Fully assembled scan prompt.
	 * @return array|WP_Error
	 */
	private function scan_via_anthropic( string $prompt ) {
		// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
		$url     = 'https://api.anthropic.com/v1/messages';
		$body    = wp_json_encode(
			array(
				'model'      => ! empty( $this->model ) ? $this->model : 'claude-opus-5',
				// Opus 5 / Fable 5.1 think by default, and thinking tokens count toward this cap.
				'max_tokens' => 16000,
				'messages'   => array(
					array(
						'role'    => 'user',
						'content' => $prompt,
					),
				),
			)
		);
		$headers = array(
			'Content-Type'      => 'application/json',
			'x-api-key'         => trim( $this->api_key ),
			'anthropic-version' => '2023-06-01',
		);
		$raw     = $this->do_http_scan( $url, $body, $headers );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		return $this->parse_anthropic_response( $raw );
	}

	/**
	 * Generic HTTP POST for scans (45s timeout).
	 *
	 * @since 1.0.0
	 *
	 * @param string $url     Request URL.
	 * @param string $body    JSON-encoded request body.
	 * @param array  $headers Request headers.
	 * @return string|WP_Error Raw response body on success.
	 */
	private function do_http_scan( string $url, string $body, array $headers ) {
		$response = wp_remote_post(
			$url,
			array(
				'headers' => $headers,
				'body'    => $body,
				'timeout' => 45,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			$res_body = wp_remote_retrieve_body( $response );
			$err_data = json_decode( $res_body, true );
			// Providers return {"error":{"message":"..."}}, but never trust the shape: only a
			// plain string is surfaced to the admin, and it is sanitized first.
			if ( is_array( $err_data ) && isset( $err_data['error']['message'] ) && is_string( $err_data['error']['message'] ) ) {
				$err_msg = sanitize_text_field( $err_data['error']['message'] );
			} else {
				/* translators: %d: HTTP response code returned by the AI provider. */
				$err_msg = sprintf( __( 'API response code %d.', 'drishti-geo' ), $code );
			}
			return new WP_Error( 'api_error', $err_msg );
		}
		return wp_remote_retrieve_body( $response );
	}

	// ---- Response parsers ----

	/**
	 * Parses OpenAI-compatible responses (OpenRouter, OpenAI, Perplexity).
	 *
	 * @since 1.0.0
	 *
	 * @param string $body Raw JSON response body.
	 * @return array|WP_Error
	 */
	private function parse_openai_style_response( string $body ) {
		$data = json_decode( $body, true );
		if ( ! isset( $data['choices'][0]['message']['content'] ) || ! is_string( $data['choices'][0]['message']['content'] ) ) {
			return new WP_Error( 'invalid_response', __( 'Invalid response format from API.', 'drishti-geo' ) );
		}
		$content = $data['choices'][0]['message']['content'];
		return $this->extract_mentioned_and_transcript( $content );
	}

	/**
	 * Parses Gemini generateContent responses.
	 *
	 * @since 1.0.0
	 *
	 * @param string $body Raw JSON response body.
	 * @return array|WP_Error
	 */
	private function parse_gemini_response( string $body ) {
		$data = json_decode( $body, true );
		if ( ! isset( $data['candidates'][0]['content']['parts'][0]['text'] ) || ! is_string( $data['candidates'][0]['content']['parts'][0]['text'] ) ) {
			return new WP_Error( 'invalid_response', __( 'Invalid response format from Gemini API.', 'drishti-geo' ) );
		}
		$content = $data['candidates'][0]['content']['parts'][0]['text'];
		return $this->extract_mentioned_and_transcript( $content );
	}

	/**
	 * Parses Anthropic Messages API responses.
	 *
	 * @since 1.0.0
	 *
	 * @param string $body Raw JSON response body.
	 * @return array|WP_Error
	 */
	private function parse_anthropic_response( string $body ) {
		$data = json_decode( $body, true );

		if ( isset( $data['stop_reason'] ) && 'refusal' === $data['stop_reason'] ) {
			return new WP_Error( 'refusal', __( 'Anthropic declined to answer this scan prompt.', 'drishti-geo' ) );
		}

		// Newer models may return thinking blocks before the text block, so find the text.
		$content = '';
		foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
			if ( isset( $block['type'], $block['text'] ) && 'text' === $block['type'] && is_string( $block['text'] ) ) {
				$content .= $block['text'];
			}
		}

		if ( '' === $content ) {
			return new WP_Error( 'invalid_response', __( 'Invalid response format from Anthropic API.', 'drishti-geo' ) );
		}
		return $this->extract_mentioned_and_transcript( $content );
	}

	/**
	 * Common logic: extract {mentioned, transcript} from any text content.
	 *
	 * @since 1.0.0
	 *
	 * @param string $content Raw AI response text.
	 * @return array
	 */
	private function extract_mentioned_and_transcript( string $content ): array {
		// The prompt asks for raw JSON, but models often wrap it in prose or code fences, so
		// grab everything from the first "{" to the last "}" and try to decode that.
		$json_extracted = array();
		if ( preg_match( '/\{.*\}/s', $content, $matches ) ) {
			$json_extracted = json_decode( $matches[0], true );
		}

		if ( is_array( $json_extracted ) && isset( $json_extracted['mentioned'] ) ) {
			$transcript = ( isset( $json_extracted['transcript'] ) && is_string( $json_extracted['transcript'] ) )
				? $json_extracted['transcript']
				: $content;

			return array(
				'mentioned'  => (bool) $json_extracted['mentioned'],
				'transcript' => self::limit_transcript( sanitize_textarea_field( $transcript ) ),
			);
		}

		// Fallback: the reply was not valid JSON, so look for the brand name in the raw text.
		$brand     = ! empty( $this->brand_name ) ? $this->brand_name : get_bloginfo( 'name' );
		$mentioned = ( stripos( $content, $brand ) !== false );
		return array(
			'mentioned'  => $mentioned,
			'transcript' => self::limit_transcript( sanitize_textarea_field( $content ) ),
		);
	}

	/**
	 * Run local scans & parse transcripts to build the 9-pillar optimization checklist.
	 *
	 * @since 1.0.0
	 *
	 * @param array $scan_results Per-engine scan results, keyed by engine ID.
	 * @return array
	 */
	public function calculate_9_point_checklist( array $scan_results ): array {
		$checklist = array();

		// Fetch the homepage HTML once; pillars 1, 3, 4 and 5 are all derived from this single request.
		$homepage_url  = home_url();
		$html_response = wp_remote_get( $homepage_url, array( 'timeout' => 10 ) );
		$homepage_html = '';
		if ( ! is_wp_error( $html_response ) ) {
			$homepage_html = wp_remote_retrieve_body( $html_response );
		}

		$brand        = ! empty( $this->brand_name ) ? $this->brand_name : get_bloginfo( 'name' );
		$keywords_raw = ! empty( $this->keywords ) ? $this->keywords : '';
		$keywords_arr = array_filter( array_map( 'trim', explode( ',', $keywords_raw ) ) );

		// Merge every engine transcript into one string (and count mentions) for the off-page pillars (6-8).
		$all_transcripts = '';
		$mention_count   = 0;
		if ( is_array( $scan_results ) ) {
			foreach ( $scan_results as $engine_res ) {
				if ( isset( $engine_res['transcript'] ) ) {
					$all_transcripts .= ' ' . $engine_res['transcript'];
				}
				if ( isset( $engine_res['mentioned'] ) && $engine_res['mentioned'] ) {
					++$mention_count;
				}
			}
		}

		// ======================================================================
		// CATEGORY 1: TECHNICAL FOUNDATION
		// ======================================================================

		// Pillar 1: Brand Entity Alignment (Schema).
		$has_schema = false;
		if ( ! empty( $homepage_html ) ) {
			// Heuristic: look for schema.org JSON-LD declaring a brand-level entity type.
			if ( stripos( $homepage_html, 'schema.org' ) !== false &&
				( stripos( $homepage_html, '"@type": "Organization"' ) !== false ||
					stripos( $homepage_html, '"@type": "Brand"' ) !== false ||
					stripos( $homepage_html, '"@type": "WebSite"' ) !== false ||
					stripos( $homepage_html, '"@type": "LocalBusiness"' ) !== false ) ) {
				$has_schema = true;
			}
		}

		if ( $has_schema ) {
			$checklist['schema_alignment'] = array(
				'title'          => __( '1. Brand Entity Alignment (Schema)', 'drishti-geo' ),
				'status'         => 'optimized',
				'score'          => 10,
				'description'    => __( 'Schema.org Brand, Organization, or WebSite JSON-LD markup is present on your homepage.', 'drishti-geo' ),
				'recommendation' => __( 'No action required. Your semantic structure is ready for AI LLM relationship crawlers.', 'drishti-geo' ),
				'snippet'        => '',
			);
		} else {
			$checklist['schema_alignment'] = array(
				'title'          => __( '1. Brand Entity Alignment (Schema)', 'drishti-geo' ),
				'status'         => 'action',
				'score'          => 0,
				'description'    => __( 'No Organization or Brand schema was detected in your homepage HTML header.', 'drishti-geo' ),
				'recommendation' => __( 'Paste this JSON-LD schema markup inside the head section of your site to establish entity authority:', 'drishti-geo' ),
				'snippet'        => sprintf(
					"<script type=\"application/ld+json\">\n{\n  \"@context\": \"https://schema.org\",\n  \"@type\": \"Organization\",\n  \"name\": \"%s\",\n  \"url\": \"%s\",\n  \"logo\": \"[Logo_URL]\"\n}\n</script>",
					esc_js( $brand ),
					esc_url( home_url() )
				),
			);
		}

		// Pillar 2: Information Freshness.
		$latest_posts = get_posts(
			array(
				'numberposts'      => 1,
				'post_status'      => 'publish',
				'suppress_filters' => false,
			)
		);
		$fresh        = false;
		$post_date    = '';

		if ( ! empty( $latest_posts ) ) {
			$latest_post = $latest_posts[0];
			$post_date   = $latest_post->post_date;
			$days_old    = ( time() - strtotime( $post_date ) ) / ( 60 * 60 * 24 );
			if ( $days_old < 30 ) {
				$fresh = true;
			}
		}

		if ( $fresh ) {
			$checklist['freshness'] = array(
				'title'          => __( '2. Information Freshness (Content Age)', 'drishti-geo' ),
				'status'         => 'optimized',
				'score'          => 10,
				/* translators: %s: publish date of the latest post, formatted per the site's date format. */
				'description'    => sprintf( __( 'Your latest content was published on %s (less than 30 days ago).', 'drishti-geo' ), mysql2date( get_option( 'date_format' ), $post_date ) ),
				'recommendation' => __( 'No action required. Keep updating your site regularly to feed real-time search models.', 'drishti-geo' ),
				'snippet'        => '',
			);
		} else {
			$checklist['freshness'] = array(
				'title'          => __( '2. Information Freshness (Content Age)', 'drishti-geo' ),
				'status'         => 'action',
				'score'          => 0,
				'description'    => ! empty( $post_date )
					/* translators: %s: publish date of the latest post, formatted per the site's date format. */
					? sprintf( __( 'The latest post was published on %s (older than 30 days ago).', 'drishti-geo' ), mysql2date( get_option( 'date_format' ), $post_date ) )
					: __( 'No published posts were found on your site.', 'drishti-geo' ),
				'recommendation' => __( 'Publish a new post or update an existing one weekly. AI crawlers favor active content domains.', 'drishti-geo' ),
				'snippet'        => '',
			);
		}

		// ======================================================================
		// CATEGORY 2: CONTENT OPTIMIZATION
		// ======================================================================

		// Pillar 3: Direct Answerability (FAQ/Table density).
		$has_answerability = false;
		if ( ! empty( $homepage_html ) ) {
			if ( stripos( $homepage_html, '<table' ) !== false ||
				stripos( $homepage_html, '<details' ) !== false ||
				stripos( $homepage_html, 'class="faq"' ) !== false ||
				stripos( $homepage_html, 'id="faq"' ) !== false ||
				stripos( $homepage_html, '<dl' ) !== false ) {
				$has_answerability = true;
			}
		}

		if ( $has_answerability ) {
			$checklist['answerability'] = array(
				'title'          => __( '3. Direct Answerability (FAQ/Tables)', 'drishti-geo' ),
				'status'         => 'optimized',
				'score'          => 10,
				'description'    => __( 'Structured tables, lists, or details tags are present on your homepage.', 'drishti-geo' ),
				'recommendation' => __( 'No action required. Your structure supports featured answer extractions.', 'drishti-geo' ),
				'snippet'        => '',
			);
		} else {
			$checklist['answerability'] = array(
				'title'          => __( '3. Direct Answerability (FAQ/Tables)', 'drishti-geo' ),
				'status'         => 'action',
				'score'          => 0,
				'description'    => __( 'No tabular listings or FAQ panels detected on the homepage.', 'drishti-geo' ),
				'recommendation' => __( 'Insert an FAQ block or a direct comparison table. AI engines look for structured blocks to parse answers directly:', 'drishti-geo' ),
				'snippet'        => "<h3>Frequently Asked Questions</h3>\n<details>\n  <summary>What is our brand service?</summary>\n  <p>We provide industry-leading services directly to your project.</p>\n</details>",
			);
		}

		// Pillar 4: Conversational Tone.
		$has_conversational = false;
		if ( ! empty( $homepage_html ) ) {
			$body_text = wp_strip_all_tags( $homepage_html );
			// Heuristic: more than 10 first/second-person pronouns suggests chat-friendly copy.
			$pronouns      = array( 'we', 'our', 'you', 'your', 'us', 'i', 'my' );
			$matches_count = 0;
			foreach ( $pronouns as $pronoun ) {
				$matches_count += preg_match_all( '/\b' . preg_quote( $pronoun, '/' ) . '\b/i', $body_text );
			}
			if ( $matches_count > 10 ) {
				$has_conversational = true;
			}
		}

		if ( $has_conversational ) {
			$checklist['conversational'] = array(
				'title'          => __( '4. Conversational Tone', 'drishti-geo' ),
				'status'         => 'optimized',
				'score'          => 10,
				'description'    => __( 'Homepage copy exhibits natural, first/second-person pronouns suited for chat inputs.', 'drishti-geo' ),
				'recommendation' => __( 'No action required. The copy is organic and fits standard prompt response styles.', 'drishti-geo' ),
				'snippet'        => '',
			);
		} else {
			$checklist['conversational'] = array(
				'title'          => __( '4. Conversational Tone', 'drishti-geo' ),
				'status'         => 'action',
				'score'          => 0,
				'description'    => __( 'Content has a low density of natural, relational terms (under 10 references).', 'drishti-geo' ),
				'recommendation' => __( 'Revise text from passive academic tone to conversational tone. Optimize for NLP (Natural Language Processing):', 'drishti-geo' ),
				'snippet'        => "Change: \"Services are rendered by the brand to customers.\"\nTo: \"We deliver our personalized services directly to you.\"",
			);
		}

		// Pillar 5: Contextual Relevance.
		$has_contextual = false;
		$missing_kw     = array();
		if ( ! empty( $homepage_html ) && ! empty( $keywords_arr ) ) {
			// Collect the <title> plus every H1/H2, then require each target keyword to appear in that text.
			preg_match( '/<title>(.*?)<\/title>/is', $homepage_html, $title_match );
			$header_text = '';
			preg_match_all( '/<h[12][^>]*>(.*?)<\/h[12]>/is', $homepage_html, $h_matches );
			if ( isset( $h_matches[1] ) ) {
				$header_text = implode( ' ', $h_matches[1] );
			}

			$combined_meta = ( isset( $title_match[1] ) ? $title_match[1] : '' ) . ' ' . $header_text;

			foreach ( $keywords_arr as $keyword ) {
				if ( stripos( $combined_meta, $keyword ) === false ) {
					$missing_kw[] = $keyword;
				}
			}
			if ( empty( $missing_kw ) ) {
				$has_contextual = true;
			}
		} else {
			$has_contextual = true; // Fallback if no keywords provided.
		}

		if ( $has_contextual ) {
			$checklist['relevance'] = array(
				'title'          => __( '5. Contextual Relevance (Keywords in Headings)', 'drishti-geo' ),
				'status'         => 'optimized',
				'score'          => 10,
				'description'    => __( 'All defined target keywords are indexed within title tags or H1/H2 header tags.', 'drishti-geo' ),
				'recommendation' => __( 'No action required. Your heading hierarchy clearly links keywords with site context.', 'drishti-geo' ),
				'snippet'        => '',
			);
		} else {
			$checklist['relevance'] = array(
				'title'          => __( '5. Contextual Relevance (Keywords in Headings)', 'drishti-geo' ),
				'status'         => 'action',
				'score'          => 0,
				/* translators: %s: comma-separated list of missing target keywords */
				'description'    => sprintf( __( 'Missing target keywords in headings: %s.', 'drishti-geo' ), implode( ', ', $missing_kw ) ),
				'recommendation' => __( 'Ensure major keywords appear organically inside your H1 and H2 tags:', 'drishti-geo' ),
				'snippet'        => sprintf( '<h1>%s: The Premium [Your Keyword] Solution</h1>', esc_html( $brand ) ),
			);
		}

		// ======================================================================
		// CATEGORY 3: OFF-PAGE TRUST
		// ======================================================================

		// Pillar 6: Direct Brand Citation.
		if ( $mention_count > 0 ) {
			$checklist['brand_citation'] = array(
				'title'          => __( '6. Direct Brand Citation', 'drishti-geo' ),
				'status'         => 'optimized',
				'score'          => 10,
				/* translators: 1: number of AI engines that mentioned the brand, 2: total number of AI engines scanned. */
				'description'    => sprintf( __( 'Your brand was mentioned in %1$d of the %2$d active AI engine search results.', 'drishti-geo' ), $mention_count, count( self::ENGINE_IDS ) ),
				'recommendation' => __( 'Good off-page presence. Continue building reviews and mentions.', 'drishti-geo' ),
				'snippet'        => '',
			);
		} else {
			$checklist['brand_citation'] = array(
				'title'          => __( '6. Direct Brand Citation', 'drishti-geo' ),
				'status'         => 'action',
				'score'          => 0,
				'description'    => __( 'Your brand was not cited in any of the simulated AI search answers.', 'drishti-geo' ),
				'recommendation' => __( 'Develop organic PR, secure references on directory listings, and publish reviews to establish digital footprint.', 'drishti-geo' ),
				'snippet'        => '',
			);
		}

		// Pillar 7: Authority Sources.
		$has_authority = false;
		if ( ! empty( $all_transcripts ) ) {
			$auths = array( 'reddit.com', 'quora.com', 'wikipedia.org', 'medium.com', 'github.com', 'forbes', 'techcrunch' );
			foreach ( $auths as $auth ) {
				if ( stripos( $all_transcripts, $auth ) !== false ) {
					$has_authority = true;
					break;
				}
			}
		}

		if ( $has_authority ) {
			$checklist['authority_sources'] = array(
				'title'          => __( '7. Authority Sources Mentions', 'drishti-geo' ),
				'status'         => 'optimized',
				'score'          => 10,
				'description'    => __( 'AI engine transcripts refer to discussions/sources on authority domains.', 'drishti-geo' ),
				'recommendation' => __( 'No action required. Your authority context is successfully mapped by AI crawlers.', 'drishti-geo' ),
				'snippet'        => '',
			);
		} else {
			$checklist['authority_sources'] = array(
				'title'          => __( '7. Authority Sources Mentions', 'drishti-geo' ),
				'status'         => 'action',
				'score'          => 0,
				'description'    => __( 'No authority platform references (Reddit, Quora, Wiki) were found alongside mentions.', 'drishti-geo' ),
				'recommendation' => __( 'Participate actively in relevant subreddits, write detailed Quora answers, and secure links on high-authority wikis/media.', 'drishti-geo' ),
				'snippet'        => '',
			);
		}

		// Pillar 8: Sentiment Vector.
		$sentiment_status = 'optimized';
		$sentiment_score  = 10;
		$sentiment_desc   = __( 'AI response sentiment is positive or neutral.', 'drishti-geo' );
		$sentiment_recom  = __( 'Keep up the customer service and clean reputational records.', 'drishti-geo' );

		if ( ! empty( $all_transcripts ) ) {
			$negatives = array( 'poor', 'bad', 'avoid', 'worst', 'unreliable', 'scam', 'complaint', 'expensive', 'disappoint' );
			$positives = array( 'recommend', 'great', 'excellent', 'best', 'good', 'reliable', 'trustworthy', 'popular' );

			$neg_matches = 0;
			$pos_matches = 0;
			foreach ( $negatives as $neg ) {
				$neg_matches += substr_count( strtolower( $all_transcripts ), $neg );
			}
			foreach ( $positives as $pos ) {
				$pos_matches += substr_count( strtolower( $all_transcripts ), $pos );
			}

			// Sentiment is a simple keyword tally: flag the pillar only when negative cues outnumber positive ones.
			// $pos_matches is never negative, so a strictly-greater $neg_matches is already > 0.
			if ( $neg_matches > $pos_matches ) {
				$sentiment_status = 'action';
				$sentiment_score  = 0;
				/* translators: 1: number of negative keyword matches, 2: number of positive keyword matches */
				$sentiment_desc  = sprintf( __( 'Negative sentiment cues detected: negative keyword matches (%1$d) exceed positive matches (%2$d).', 'drishti-geo' ), $neg_matches, $pos_matches );
				$sentiment_recom = __( 'Evaluate transcripts for complaints, address user reviews online, and build a positive citation campaign.', 'drishti-geo' );
			}
		}

		$checklist['sentiment'] = array(
			'title'          => __( '8. Sentiment Vector', 'drishti-geo' ),
			'status'         => $sentiment_status,
			'score'          => $sentiment_score,
			'description'    => $sentiment_desc,
			'recommendation' => $sentiment_recom,
			'snippet'        => '',
		);

		// Pillar 9: EEAT Score (Author Bio).
		$has_author_bio = false;
		$user_ids       = get_users(
			array(
				'role__in' => array( 'administrator', 'editor' ),
				'number'   => 10,
				'fields'   => 'ID',
			)
		);

		// Prime the user meta cache in a single query so get_user_meta() below reads
		// from cache instead of issuing one query per user (avoids an N+1 loop).
		if ( ! empty( $user_ids ) ) {
			update_meta_cache( 'user', $user_ids );
		}

		foreach ( $user_ids as $user_id ) {
			$bio = get_user_meta( $user_id, 'description', true );
			if ( ! empty( $bio ) ) {
				$has_author_bio = true;
				break;
			}
		}

		if ( $has_author_bio ) {
			$checklist['eeat'] = array(
				'title'          => __( '9. EEAT Score (Author Bios)', 'drishti-geo' ),
				'status'         => 'optimized',
				'score'          => 10,
				'description'    => __( 'Found biographical profile details for administrators or editor authors.', 'drishti-geo' ),
				'recommendation' => __( 'No action required. Your publishing structure demonstrates author credibility.', 'drishti-geo' ),
				'snippet'        => '',
			);
		} else {
			$checklist['eeat'] = array(
				'title'          => __( '9. EEAT Score (Author Bios)', 'drishti-geo' ),
				'status'         => 'action',
				'score'          => 0,
				'description'    => __( 'No author biographical descriptions were found in active WordPress profiles.', 'drishti-geo' ),
				'recommendation' => __( 'Fill in the "Biographical Info" text area inside your profile under WordPress Users settings to feed entity authority.', 'drishti-geo' ),
				'snippet'        => '',
			);
		}

		return $checklist;
	}
}
