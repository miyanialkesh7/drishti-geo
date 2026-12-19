<?php
/**
 * Plugin Name: Drishti GEO - AI Visibility Tracking and Analytics
 * Plugin URI: https://wordpress.org/plugins/drishti-geo/
 * Description: Tracks website and brand visibility across major AI engines (ChatGPT, Gemini, Perplexity, Claude, Siri) using your choice of API provider (OpenRouter, OpenAI, Gemini, Perplexity, Anthropic), featuring a native robots.txt blocker alert and an automated ai.txt generator.
 * Version: 1.1.0
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Techeshta
 * Author URI: https://www.techeshta.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: drishti-geo
 * Domain Path: /languages
 *
 * @package Drishti_GEO
 */

declare(strict_types=1);

// Restrict direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


// Define Constants.
define( 'DRISHTI_GEO_VERSION', '1.1.0' );
define( 'DRISHTI_GEO_PATH', plugin_dir_path( __FILE__ ) );
define( 'DRISHTI_GEO_URL', plugin_dir_url( __FILE__ ) );
define( 'DRISHTI_GEO_BASENAME', plugin_basename( __FILE__ ) );

// Load classes.
require_once DRISHTI_GEO_PATH . 'includes/class-drishti-geo-scanner.php';
require_once DRISHTI_GEO_PATH . 'includes/class-drishti-geo-admin.php';

/**
 * Activation logic
 *
 * @since 1.0.0
 */
function drishti_geo_activate(): void {
	// Set default options if not already set.
	add_option( 'drishti_geo_brand_name', '' );
	add_option( 'drishti_geo_keywords', '' );

	// API provider selection: one of openrouter, openai, gemini, perplexity, or anthropic.
	add_option( 'drishti_geo_api_provider', 'openrouter' );

	// Per-provider API keys (secrets: autoload disabled so they are not loaded on every request).
	add_option( 'drishti_geo_openrouter_key', '', '', false );
	add_option( 'drishti_geo_openai_key', '', '', false );
	add_option( 'drishti_geo_gemini_key', '', '', false );
	add_option( 'drishti_geo_perplexity_key', '', '', false );
	add_option( 'drishti_geo_anthropic_key', '', '', false );

	// Per-provider selected models.
	add_option( 'drishti_geo_openrouter_model', 'default' );
	add_option( 'drishti_geo_openai_model', 'gpt-6-luna' );
	add_option( 'drishti_geo_gemini_model', 'gemini-3.5-flash-lite' );
	add_option( 'drishti_geo_perplexity_model', 'sonar' );
	add_option( 'drishti_geo_anthropic_model', 'claude-opus-5' );

	add_option( 'drishti_geo_daily_scan', '0' );
	add_option( 'drishti_geo_scan_results', array(), '', false );
	add_option( 'drishti_geo_checklist_results', array(), '', false );
	add_option( 'drishti_geo_version', DRISHTI_GEO_VERSION, '', false );
	add_option( 'drishti_geo_last_scan_time', '' );

	// Always register the daily cron event; the handler itself checks the "Daily Auto-Scan" setting
	// at run time, so toggling the option never needs the event to be re-scheduled.
	if ( ! wp_next_scheduled( 'drishti_geo_daily_scan_cron' ) ) {
		wp_schedule_event( time(), 'daily', 'drishti_geo_daily_scan_cron' );
	}
}
register_activation_hook( __FILE__, 'drishti_geo_activate' );

/**
 * Deactivation logic
 *
 * @since 1.0.0
 */
function drishti_geo_deactivate(): void {
	// Clear the cron job.
	$timestamp = wp_next_scheduled( 'drishti_geo_daily_scan_cron' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'drishti_geo_daily_scan_cron' );
	}
}
register_deactivation_hook( __FILE__, 'drishti_geo_deactivate' );

/**
 * Handle cron daily scan
 *
 * @since 1.0.0
 */
function drishti_geo_handle_cron_scan(): void {
	// Check if daily scan toggle is enabled.
	$enabled = get_option( 'drishti_geo_daily_scan', '0' );
	if ( '1' !== $enabled ) {
		return;
	}

	// Prevent PHP timeout during sequential API calls (5 engines × 45s max each).
	// No WP core alternative exists for extending execution time during this long-running cron task.
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
	}

	$scanner = new Drishti_GEO_Scanner();

	// Brand, keywords and either an API key or a reusable AI Client connection are required.
	if ( ! $scanner->is_configured() ) {
		return; // Settings are missing, cannot scan.
	}

	$engines = Drishti_GEO_Scanner::ENGINE_IDS;
	$results = array();

	// Run scans sequentially: each engine is one provider request, and a failed engine is recorded
	// as "not mentioned" with the error as its transcript so one outage does not abort the whole run.
	foreach ( $engines as $engine_id ) {
		$scan_res = $scanner->run_scan_for_engine( $engine_id );
		if ( ! is_wp_error( $scan_res ) ) {
			$results[ $engine_id ] = $scan_res;
		} else {
			$results[ $engine_id ] = array(
				'mentioned'  => false,
				/* translators: %s: error message returned by the failed scan. */
				'transcript' => sprintf( __( 'Scan failed: %s', 'drishti-geo' ), $scan_res->get_error_message() ),
			);
		}
	}

	// Save scan results.
	update_option( 'drishti_geo_scan_results', $results, false );
	update_option( 'drishti_geo_last_scan_time', current_time( 'mysql' ) );

	// Calculate and save the 9-point checklist.
	$checklist = $scanner->calculate_9_point_checklist( $results );
	update_option( 'drishti_geo_checklist_results', $checklist, false );
}
add_action( 'drishti_geo_daily_scan_cron', 'drishti_geo_handle_cron_scan' );

/**
 * Run one-off data migrations when the plugin is updated.
 *
 * 1.1.0: API keys and scan data were previously stored with autoload enabled, so they were
 * loaded into memory on every request. They are only needed on the admin screen, cron and
 * AJAX, so autoload is switched off for existing installs.
 *
 * @since 1.1.0
 */
function drishti_geo_maybe_upgrade(): void {
	if ( DRISHTI_GEO_VERSION === get_option( 'drishti_geo_version' ) ) {
		return;
	}

	$no_autoload = array(
		'drishti_geo_openrouter_key',
		'drishti_geo_openai_key',
		'drishti_geo_gemini_key',
		'drishti_geo_perplexity_key',
		'drishti_geo_anthropic_key',
		'drishti_geo_scan_results',
		'drishti_geo_checklist_results',
	);

	foreach ( $no_autoload as $option_name ) {
		$value = get_option( $option_name, null );
		if ( null === $value ) {
			continue; // Never saved on this site.
		}
		// Re-create the option with autoload off (wp_set_option_autoload() only exists on WP 6.4+).
		delete_option( $option_name );
		add_option( $option_name, $value, '', false );
	}

	update_option( 'drishti_geo_version', DRISHTI_GEO_VERSION, false );
}

/**
 * Initialize components
 *
 * @since 1.0.0
 */
function drishti_geo_init(): void {
	if ( is_admin() ) {
		drishti_geo_maybe_upgrade();
		new Drishti_GEO_Admin();
	}
}
add_action( 'plugins_loaded', 'drishti_geo_init' );

/**
 * Serve the generated ai.txt content virtually at /ai.txt, the same way WordPress
 * core serves a virtual robots.txt. This avoids writing a physical file into
 * ABSPATH, which is not always the public web root.
 *
 * @since 1.0.0
 */
function drishti_geo_maybe_serve_aitxt(): void {
	$content = get_option( 'drishti_geo_aitxt_content', '' );
	if ( ! is_string( $content ) || '' === $content ) {
		return;
	}

	// Compare against the site's own path so /ai.txt also works when WordPress lives in a subdirectory.
	$home_path    = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
	$request_uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	$request_path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );

	if ( rtrim( $home_path, '/' ) . '/ai.txt' !== $request_path ) {
		return;
	}

	// WordPress has already flagged this request as a 404 (no post matches /ai.txt), so reset the status.
	status_header( 200 );
	header( 'Content-Type: text/plain; charset=utf-8' );
	// Stop browsers from MIME-sniffing this plain-text response as HTML.
	header( 'X-Content-Type-Options: nosniff' );
	echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text response generated entirely by this plugin, not HTML.
	exit;
}
add_action( 'template_redirect', 'drishti_geo_maybe_serve_aitxt', 0 );
