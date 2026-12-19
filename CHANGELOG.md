# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.0] - 2026-12-19

### Security

- The Gemini API key is now sent in the `x-goog-api-key` request header instead of the URL query string, so it no longer appears in server, proxy, or error logs.
- API keys and scan/checklist results are stored with autoload disabled, so secrets are no longer loaded into memory on every request. Existing installs are migrated automatically on the next admin page load.
- The connection-test cache key is now a salted HMAC (`wp_salt()`) instead of a bare MD5 of the API key.
- `drishti_geo_save_scan_results` only accepts the five known engine IDs and caps each transcript at 20,000 characters.
- Saved per-provider model IDs are validated against that provider's model list.
- Provider responses and error bodies are type-checked and sanitized before use (a non-string `error.message` or `content` previously caused a `TypeError`).
- `/ai.txt` now sends `X-Content-Type-Options: nosniff`; saving settings without the `manage_options` capability now ends with a 403 `wp_die()` instead of silently returning.

### Fixed

- The daily WP-Cron scan now runs for sites that reuse an existing WordPress AI Client connection (it previously required a stored API key and silently skipped them).

- The virtual `/ai.txt` is now served with HTTP 200 instead of WordPress's default 404 status.

### Changed

- Removed the Google Fonts `@import` from the admin stylesheet in favour of the system font stack, so the dashboard makes no third-party requests. The matching "External services" entry was removed from `readme.txt`.
- Tested up to WordPress 7.2.
- Provider and engine allowlists are now defined once as `Drishti_GEO_Scanner::PROVIDER_IDS` / `ENGINE_IDS`.

### Internationalization

- Removed string concatenation (`'Scan failed: ' . $msg`), emoji, and inline HTML from translatable strings; the "Configuration Tab" link is now built from a `%s` placeholder.
- Used `esc_attr__()`/`esc_attr_e()` for attribute values and made the keyword placeholder translatable.
- "Last Scan" and post-freshness dates now use the site's date/time format.
- Added an accessible, translatable label to the transcript modal close button.
- Regenerated `languages/drishti-geo.pot`.

### Documentation

- Added `@since`, `@return`, and descriptive docblocks to every function, method, class, and constant, plus explanatory inline comments for the non-obvious logic.

## [1.0.1] - 2026-10-03

### Security

- Completed a manual security review of the admin controller, scanner, and virtual `/ai.txt` responder; no vulnerabilities found (nonces, capability checks, input sanitization, and output escaping were already correctly applied throughout).
- Ran the official WordPress Plugin Check (PCP) tool, including experimental and low-severity checks, against the plugin: zero errors or warnings.

### Added

- Development tooling: `composer.json` (PHPCS, WPCS, PHPCompatibilityWP, PHPStan, PHPUnit), `phpcs.xml.dist`, `phpstan.neon` + bootstrap, `phpunit.xml.dist`, and an initial `VersionConsistencyTest`.
- CI/CD: PHPCS (WordPress Coding Standards), PHPStan static analysis, PHPUnit, PHPCompatibilityWP (PHP 7.4+), Composer Audit, the official WordPress Plugin Check GitHub Action, CodeQL, and an automated WordPress.org release workflow.
- LICENSE, CONTRIBUTING.md, CODE_OF_CONDUCT.md, SECURITY.md, issue templates, PR template, CODEOWNERS, and dependabot configuration.
- `.editorconfig`, `.gitattributes`, `.gitignore`, `.distignore`.

### Changed

- Verified and documented compatibility with WordPress 7.1.2 (the plugin's live test target), Elementor 4.3.3, and WooCommerce 11.1.2 — no plugin code changes were required since Drishti GEO has no hooks into either plugin.
- Corrected the readme license identifier to the SPDX form `GPL-2.0-or-later`.
- Added full docblock coverage where missing, to satisfy `WordPress-Docs`.

## [1.0.0] - 2026-07-15

### Added

- Initial release.
- Multi-provider API support (OpenRouter, OpenAI, Gemini, Perplexity, Anthropic).
- Granular model selection per provider.
- Native robots.txt AI-bot blocker detection and one-click auto-fix.
- 9-Point GEO Deep Dive checklist for SEO optimization.
- Automated ai.txt generator.
