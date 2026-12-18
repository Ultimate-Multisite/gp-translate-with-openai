<?php
/**
 * CLI class file.
 *
 * @package Meloniq\GpOpenaiTranslate
 */

namespace Meloniq\GpOpenaiTranslate;

use GP;
use WP_CLI;
use WP_CLI\Utils;

/**
 * CLI commands for GP Translate with OpenAI.
 */
class CLI {

	/**
	 * Enable debug output on the Translate class.
	 *
	 * @return void
	 */
	protected function enable_debug(): void {
		Translate::set_debug( true, function( string $label, $data ) {
			WP_CLI::log( '' );
			WP_CLI::log( WP_CLI::colorize( '%M[DEBUG] ' . $label . ':%n' ) );

			if ( is_string( $data ) ) {
				WP_CLI::log( '  ' . $data );
				return;
			}

			if ( is_array( $data ) || is_object( $data ) ) {
				$json = json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				// Indent each line.
				$lines = explode( "\n", $json );
				foreach ( $lines as $line ) {
					WP_CLI::log( '  ' . $line );
				}
				return;
			}

			WP_CLI::log( '  ' . var_export( $data, true ) );
		} );
	}

	/**
	 * Test translation quality by comparing AI translations with human translations from WordPress.org.
	 *
	 * ## OPTIONS
	 *
	 * <locale>
	 * : The locale to test (e.g., de, fr, es).
	 *
	 * [--count=<number>]
	 * : Number of strings to test.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--model=<model>]
	 * : The model to use for translation. Defaults to configured model.
	 *
	 * [--prompt=<prompt>]
	 * : Custom prompt to use. Defaults to configured prompt.
	 *
	 * [--base-url=<url>]
	 * : Base URL for the API (e.g., http://localhost:11434 for Ollama).
	 *
	 * [--api-key=<key>]
	 * : API key to use. Defaults to configured key.
	 *
	 * [--no-glossary]
	 * : Disable glossary context.
	 *
	 * [--debug-requests]
	 * : Output the full API request and response for each translation.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Test 20 German translations
	 *     $ wp gpoai quality_test de
	 *
	 *     # Test with debug output
	 *     $ wp gpoai quality_test de --count=3 --debug-requests
	 *
	 *     # Test with Ollama and debug
	 *     $ wp gpoai quality_test de --base-url=http://localhost:11434 --model=llama3.2 --api-key=ollama --debug-requests
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function quality_test( $args, $assoc_args ) {
		$locale          = $args[0];
		$count           = (int) Utils\get_flag_value( $assoc_args, 'count', 20 );
		$model           = Utils\get_flag_value( $assoc_args, 'model', '' );
		$prompt          = Utils\get_flag_value( $assoc_args, 'prompt', '' );
		$base_url        = Utils\get_flag_value( $assoc_args, 'base-url', '' );
		$api_key         = Utils\get_flag_value( $assoc_args, 'api-key', '' );
		$no_glossary     = Utils\get_flag_value( $assoc_args, 'no-glossary', false );
		$debug_requests  = Utils\get_flag_value( $assoc_args, 'debug-requests', false );
		$format          = Utils\get_flag_value( $assoc_args, 'format', 'table' );

		if ( $debug_requests ) {
			$this->enable_debug();
		}

		// Validate locale.
		if ( ! Locales::is_supported( $locale ) ) {
			WP_CLI::error( sprintf( 'Locale "%s" is not supported.', $locale ) );
		}

		$count = max( 1, min( 500, $count ) );

		// Apply runtime overrides (bypasses object cache).
		if ( ! empty( $model ) ) {
			Config::set_override( 'gpoai_model', $model );
		}
		if ( ! empty( $prompt ) ) {
			Config::set_override( 'gpoai_custom_prompt', $prompt );
		}
		if ( ! empty( $base_url ) ) {
			Config::set_override( 'gpoai_base_url', $base_url );
		}
		if ( ! empty( $api_key ) ) {
			Config::set_override( 'gpoai_api_key', $api_key );
		}
		if ( $no_glossary ) {
			Config::set_override( 'gpoai_use_glossary', false );
		}

		// Show configuration.
		WP_CLI::log( '' );
		WP_CLI::log( WP_CLI::colorize( '%BConfiguration:%n' ) );
		WP_CLI::log( sprintf( '  Locale:    %s', $locale ) );
		WP_CLI::log( sprintf( '  Model:     %s', Config::get_model() ) );
		WP_CLI::log( sprintf( '  Base URL:  %s', Config::get_base_url() ?: '(default OpenAI)' ) );
		WP_CLI::log( sprintf( '  Glossary:  %s', Config::get_use_glossary() ? 'enabled' : 'disabled' ) );
		WP_CLI::log( sprintf( '  Count:     %d', $count ) );
		WP_CLI::log( '' );

		// Fetch test strings.
		WP_CLI::log( 'Fetching test strings from WordPress.org...' );
		$quality_test = new Quality_Test();
		$strings      = $this->fetch_test_strings( $locale, $count );

		if ( empty( $strings ) ) {
			$this->restore_config();
			WP_CLI::error( 'Could not fetch test strings from WordPress.org.' );
		}

		WP_CLI::log( sprintf( 'Fetched %d strings. Starting translation test...', count( $strings ) ) );
		WP_CLI::log( '' );

		// Process translations using batched API requests.
		$translate    = Translate::instance();
		$source_texts = array_column( $strings, 'source' );

		WP_CLI::log( sprintf( 'Translating %d strings in batched API requests...', count( $source_texts ) ) );

		$ai_translations = $translate->translate_batch( $locale, $source_texts );

		if ( is_wp_error( $ai_translations ) ) {
			$this->restore_config();
			WP_CLI::error( $ai_translations->get_error_message() );
		}

		$results = array();
		foreach ( $strings as $index => $string ) {
			$ai_translation = $ai_translations[ $index ] ?? '';
			$similarity     = $this->calculate_similarity( $string['translation'], $ai_translation );

			$results[] = array(
				'#'          => $index + 1,
				'source'     => $this->truncate( $string['source'], 40 ),
				'human'      => $this->truncate( $string['translation'], 40 ),
				'ai'         => $this->truncate( $ai_translation, 40 ),
				'similarity' => $similarity . '%',
				'match'      => trim( $string['translation'] ) === trim( $ai_translation ) ? 'YES' : 'no',
				// Full values for JSON output.
				'_source'    => $string['source'],
				'_human'     => $string['translation'],
				'_ai'        => $ai_translation,
			);
		}

		WP_CLI::log( 'Translation complete.' );

		// Restore original config.
		$this->restore_config();

		// Calculate summary.
		$exact_matches   = count( array_filter( $results, fn( $r ) => $r['match'] === 'YES' ) );
		$avg_similarity  = array_sum( array_map( fn( $r ) => (int) $r['similarity'], $results ) ) / count( $results );
		$high_similarity = count( array_filter( $results, fn( $r ) => (int) $r['similarity'] >= 90 ) );
		$med_similarity  = count( array_filter( $results, fn( $r ) => (int) $r['similarity'] >= 70 && (int) $r['similarity'] < 90 ) );
		$low_similarity  = count( array_filter( $results, fn( $r ) => (int) $r['similarity'] < 70 ) );

		// Output results.
		WP_CLI::log( '' );

		if ( 'json' === $format ) {
			$json_results = array_map( function( $r ) {
				return array(
					'source'     => $r['_source'],
					'human'      => $r['_human'],
					'ai'         => $r['_ai'],
					'similarity' => (int) $r['similarity'],
					'match'      => $r['match'] === 'YES',
				);
			}, $results );

			WP_CLI::log( json_encode( array(
				'summary' => array(
					'total'           => count( $results ),
					'exact_matches'   => $exact_matches,
					'avg_similarity'  => round( $avg_similarity, 1 ),
					'high_similarity' => $high_similarity,
					'med_similarity'  => $med_similarity,
					'low_similarity'  => $low_similarity,
				),
				'results' => $json_results,
			), JSON_PRETTY_PRINT ) );
		} else {
			// Table or CSV format.
			$table_results = array_map( function( $r ) {
				unset( $r['_source'], $r['_human'], $r['_ai'] );
				return $r;
			}, $results );

			Utils\format_items( $format, $table_results, array( '#', 'source', 'human', 'ai', 'similarity', 'match' ) );

			// Summary.
			WP_CLI::log( '' );
			WP_CLI::log( WP_CLI::colorize( '%BSummary:%n' ) );
			WP_CLI::log( sprintf( '  Strings tested:         %d', count( $results ) ) );
			WP_CLI::log( sprintf( '  Exact matches:          %d (%d%%)', $exact_matches, round( $exact_matches / count( $results ) * 100 ) ) );
			WP_CLI::log( sprintf( '  Average similarity:     %.1f%%', $avg_similarity ) );
			WP_CLI::log( WP_CLI::colorize( sprintf( '  High similarity (≥90%%): %%G%d%%n', $high_similarity ) ) );
			WP_CLI::log( WP_CLI::colorize( sprintf( '  Medium (70-89%%):        %%Y%d%%n', $med_similarity ) ) );
			WP_CLI::log( WP_CLI::colorize( sprintf( '  Low (<70%%):             %%R%d%%n', $low_similarity ) ) );
			WP_CLI::log( '' );
		}

		if ( $avg_similarity >= 80 ) {
			WP_CLI::success( sprintf( 'Quality test complete. Average similarity: %.1f%%', $avg_similarity ) );
		} else {
			WP_CLI::warning( sprintf( 'Quality test complete. Average similarity: %.1f%% (below 80%% threshold)', $avg_similarity ) );
		}
	}

	/**
	 * List available models from the configured API.
	 *
	 * ## OPTIONS
	 *
	 * [--base-url=<url>]
	 * : Base URL for the API.
	 *
	 * [--api-key=<key>]
	 * : API key to use.
	 *
	 * [--debug-requests]
	 * : Output the full API request and response.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - list
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # List models from configured API
	 *     $ wp gpoai models
	 *
	 *     # List models from Ollama
	 *     $ wp gpoai models --base-url=http://localhost:11434 --api-key=ollama
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function models( $args, $assoc_args ) {
		$base_url        = Utils\get_flag_value( $assoc_args, 'base-url', '' );
		$api_key         = Utils\get_flag_value( $assoc_args, 'api-key', '' );
		$debug_requests  = Utils\get_flag_value( $assoc_args, 'debug-requests', false );
		$format          = Utils\get_flag_value( $assoc_args, 'format', 'table' );

		if ( $debug_requests ) {
			$this->enable_debug();
		}

		// Apply runtime overrides (bypasses object cache).
		if ( ! empty( $base_url ) ) {
			Config::set_override( 'gpoai_base_url', $base_url );
		}
		if ( ! empty( $api_key ) ) {
			Config::set_override( 'gpoai_api_key', $api_key );
		}

		// Clear cache and fetch models.
		Api::clear_models_cache();
		$models = Api::get_available_models( true );

		// Restore config.
		$this->restore_config();

		if ( is_wp_error( $models ) ) {
			WP_CLI::error( 'Could not fetch models: ' . $models->get_error_message() );
		}

		if ( 'list' === $format ) {
			foreach ( $models as $model ) {
				WP_CLI::log( $model );
			}
		} else {
			$items = array_map( fn( $m ) => array( 'model' => $m ), $models );
			Utils\format_items( $format, $items, array( 'model' ) );
		}

		WP_CLI::success( sprintf( 'Found %d models.', count( $models ) ) );
	}

	/**
	 * Translate a single string.
	 *
	 * ## OPTIONS
	 *
	 * <text>
	 * : The text to translate.
	 *
	 * <locale>
	 * : The target locale.
	 *
	 * [--model=<model>]
	 * : The model to use.
	 *
	 * [--base-url=<url>]
	 * : Base URL for the API.
	 *
	 * [--api-key=<key>]
	 * : API key to use.
	 *
	 * [--debug-requests]
	 * : Output the full API request and response.
	 *
	 * ## EXAMPLES
	 *
	 *     # Translate to German
	 *     $ wp gpoai translate "Hello, world!" de
	 *
	 *     # Translate with Ollama and debug output
	 *     $ wp gpoai translate "Hello" de --base-url=http://localhost:11434 --model=llama3.2 --debug-requests
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function translate( $args, $assoc_args ) {
		$text            = $args[0];
		$locale          = $args[1];
		$model           = Utils\get_flag_value( $assoc_args, 'model', '' );
		$base_url        = Utils\get_flag_value( $assoc_args, 'base-url', '' );
		$api_key         = Utils\get_flag_value( $assoc_args, 'api-key', '' );
		$debug_requests  = Utils\get_flag_value( $assoc_args, 'debug-requests', false );

		if ( $debug_requests ) {
			$this->enable_debug();
		}

		// Apply runtime overrides (bypasses object cache).
		if ( ! empty( $model ) ) {
			Config::set_override( 'gpoai_model', $model );
		}
		if ( ! empty( $base_url ) ) {
			Config::set_override( 'gpoai_base_url', $base_url );
		}
		if ( ! empty( $api_key ) ) {
			Config::set_override( 'gpoai_api_key', $api_key );
		}

		$translator  = Translate::instance();
		$translation = $translator->translate( $text, $locale );

		// Restore config.
		$this->restore_config();

		WP_CLI::log( $translation );
	}

	/**
	 * Fetch test strings from WordPress.org.
	 *
	 * @param string $locale The locale.
	 * @param int    $count  Number of strings.
	 *
	 * @return array
	 */
	protected function fetch_test_strings( string $locale, int $count ): array {
		$wporg_locale = $this->convert_locale_to_wporg( $locale );

		$po_url = sprintf(
			'https://translate.wordpress.org/projects/wp/dev/%s/default/export-translations/?format=po',
			$wporg_locale
		);

		$response = wp_remote_get( $po_url, array( 'timeout' => 60 ) );

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}

		$po_content = wp_remote_retrieve_body( $response );
		$strings    = $this->parse_po_file( $po_content );

		shuffle( $strings );

		return array_slice( $strings, 0, $count );
	}

	/**
	 * Parse PO file content.
	 *
	 * @param string $content PO file content.
	 *
	 * @return array
	 */
	protected function parse_po_file( string $content ): array {
		$strings = array();
		$blocks  = preg_split( '/\n\s*\n/', $content );

		foreach ( $blocks as $block ) {
			$block = trim( $block );
			if ( empty( $block ) || strpos( $block, 'Project-Id-Version' ) !== false ) {
				continue;
			}

			$msgid  = $this->extract_po_string( $block, 'msgid' );
			$msgstr = $this->extract_po_string( $block, 'msgstr' );

			if ( empty( $msgid ) || empty( $msgstr ) || strlen( $msgid ) < 3 ) {
				continue;
			}

			if ( strpos( $block, 'msgid_plural' ) !== false ) {
				continue;
			}

			$strings[] = array(
				'source'      => $msgid,
				'translation' => $msgstr,
			);
		}

		return $strings;
	}

	/**
	 * Extract a string from PO block.
	 *
	 * @param string $block The PO block.
	 * @param string $key   The key (msgid or msgstr).
	 *
	 * @return string
	 */
	protected function extract_po_string( string $block, string $key ): string {
		$lines      = explode( "\n", $block );
		$in_key     = false;
		$full_value = '';

		foreach ( $lines as $line ) {
			$line = trim( $line );

			if ( preg_match( '/^' . preg_quote( $key, '/' ) . '\s+"(.*)"$/', $line, $m ) ) {
				$in_key      = true;
				$full_value .= $m[1];
			} elseif ( $in_key && preg_match( '/^"(.*)"$/', $line, $m ) ) {
				$full_value .= $m[1];
			} elseif ( $in_key && preg_match( '/^(msgid|msgstr|msgctxt)/', $line ) ) {
				break;
			}
		}

		return str_replace( array( '\\n', '\\t', '\\"', '\\\\' ), array( "\n", "\t", '"', '\\' ), $full_value );
	}

	/**
	 * Calculate similarity between two strings.
	 *
	 * @param string $str1 First string.
	 * @param string $str2 Second string.
	 *
	 * @return int Similarity percentage.
	 */
	protected function calculate_similarity( string $str1, string $str2 ): int {
		$str1 = trim( $str1 );
		$str2 = trim( $str2 );

		if ( $str1 === $str2 ) {
			return 100;
		}

		if ( empty( $str1 ) || empty( $str2 ) ) {
			return 0;
		}

		similar_text( $str1, $str2, $percent );

		return (int) round( $percent );
	}

	/**
	 * Convert locale to WordPress.org format.
	 *
	 * @param string $locale The locale.
	 *
	 * @return string
	 */
	protected function convert_locale_to_wporg( string $locale ): string {
		$mappings = array(
			'de' => 'de',
			'fr' => 'fr',
			'es' => 'es',
			'pt' => 'pt-br',
			'zh' => 'zh-cn',
			'no' => 'nb',
		);

		return $mappings[ $locale ] ?? $locale;
	}

	/**
	 * Truncate a string.
	 *
	 * @param string $str    The string.
	 * @param int    $length Max length.
	 *
	 * @return string
	 */
	protected function truncate( string $str, int $length ): string {
		$str = str_replace( array( "\n", "\r", "\t" ), ' ', $str );
		if ( mb_strlen( $str ) <= $length ) {
			return $str;
		}
		return mb_substr( $str, 0, $length - 3 ) . '...';
	}

	/**
	 * Import glossary entries from WordPress.org for a locale.
	 *
	 * ## OPTIONS
	 *
	 * [<locale>]
	 * : The locale to import glossary for (e.g., de, fr, es).
	 *
	 * [--all]
	 * : Import glossaries for all supported locales.
	 *
	 * ## EXAMPLES
	 *
	 *     # Import German glossary
	 *     $ wp gpoai glossary_import de
	 *
	 *     # Import glossaries for all supported locales
	 *     $ wp gpoai glossary_import --all
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function glossary_import( $args, $assoc_args ) {
		$import_all = Utils\get_flag_value( $assoc_args, 'all', false );

		if ( $import_all ) {
			$locales = array_keys( Locales::get_supported_locales() );
		} else {
			if ( empty( $args[0] ) ) {
				WP_CLI::error( 'Please provide a locale or use --all.' );
			}
			$locale = $args[0];
			if ( ! Locales::is_supported( $locale ) ) {
				WP_CLI::error( sprintf( 'Locale "%s" is not supported.', $locale ) );
			}
			$locales = array( $locale );
		}

		$total_imported = 0;
		$total_skipped  = 0;

		foreach ( $locales as $locale ) {
			$locale_name = Locales::get_supported_locales()[ $locale ] ?? $locale;
			WP_CLI::log( sprintf( 'Importing glossary for %s (%s)...', $locale_name, $locale ) );

			$result = Glossary::import_from_wporg( $locale );

			if ( -2 === $result ) {
				WP_CLI::log( sprintf( '  Skipped %s — locale slug not in GlotPress locale database.', $locale ) );
				++$total_skipped;
			} elseif ( -1 === $result ) {
				WP_CLI::warning( sprintf( 'Failed to import glossary for %s. GlotPress glossary classes not available.', $locale ) );
			} elseif ( 0 === $result ) {
				WP_CLI::log( sprintf( '  No entries found for %s on WordPress.org.', $locale ) );
			} else {
				WP_CLI::success( sprintf( 'Imported %d entries for %s.', $result, $locale ) );
				$total_imported += $result;
			}
		}

		if ( $import_all ) {
			WP_CLI::log( sprintf( "\nTotal: %d entries imported, %d locales skipped.", $total_imported, $total_skipped ) );
		}
	}

	/**
	 * Translate all untranslated strings across all projects.
	 *
	 * By default, schedules batch translation jobs via Action Scheduler.
	 * Use --sync to translate synchronously in the current process.
	 *
	 * ## OPTIONS
	 *
	 * [--locale=<locale>]
	 * : Translate only this locale. Can be specified multiple times.
	 *
	 * [--project=<project_id>]
	 * : Translate only this project ID. Can be specified multiple times.
	 *
	 * [--all-locales]
	 * : Translate every translation set found, not just configured automation locales.
	 *
	 * [--sync]
	 * : Translate synchronously instead of scheduling via Action Scheduler.
	 *
	 * [--dry-run]
	 * : Show what would be translated without actually translating.
	 *
	 * [--debug-requests]
	 * : Output the full API request and response for each translation.
	 *
	 * ## EXAMPLES
	 *
	 *     # Schedule translation for all projects and configured locales
	 *     $ wp gpoai translate_all
	 *
	 *     # Translate only German, synchronously
	 *     $ wp gpoai translate_all --locale=de --sync
	 *
	 *     # Dry run to see what would be translated
	 *     $ wp gpoai translate_all --dry-run
	 *
	 *     # Translate all locales for a specific project
	 *     $ wp gpoai translate_all --project=1 --all-locales
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function translate_all( $args, $assoc_args ) {
		$locale_filter   = Utils\get_flag_value( $assoc_args, 'locale', '' );
		$project_filter  = Utils\get_flag_value( $assoc_args, 'project', '' );
		$all_locales     = Utils\get_flag_value( $assoc_args, 'all-locales', false );
		$sync            = Utils\get_flag_value( $assoc_args, 'sync', false );
		$dry_run         = Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$debug_requests  = Utils\get_flag_value( $assoc_args, 'debug-requests', false );

		if ( $debug_requests ) {
			$this->enable_debug();
		}

		// Get all projects.
		$projects = Automation::get_projects();
		if ( empty( $projects ) ) {
			WP_CLI::error( 'No GlotPress projects found.' );
		}

		// Filter projects if requested.
		if ( ! empty( $project_filter ) ) {
			$project_ids = array_map( 'intval', (array) $project_filter );
			$projects    = array_filter( $projects, function( $p ) use ( $project_ids ) {
				return in_array( (int) $p->id, $project_ids, true );
			} );
			if ( empty( $projects ) ) {
				WP_CLI::error( 'No matching projects found.' );
			}
		}

		// Determine target locales.
		$target_locales = array();
		if ( ! empty( $locale_filter ) ) {
			$target_locales = (array) $locale_filter;
		} elseif ( ! $all_locales ) {
			$target_locales = Config::get_automation_locales();
			if ( empty( $target_locales ) ) {
				WP_CLI::error( 'No automation locales configured. Use --locale=<locale> or --all-locales, or configure automation locales in settings.' );
			}
		}

		$automation    = new Automation();
		$total_strings = 0;
		$total_pairs   = 0;

		foreach ( $projects as $project ) {
			// Get translation sets for this project.
			$translation_sets = GP::$translation_set->by_project_id( $project->id );
			if ( ! $translation_sets ) {
				continue;
			}

			// If using specific locales, filter or create translation sets.
			if ( ! empty( $target_locales ) && ! $all_locales ) {
				$existing_locale_slugs = wp_list_pluck( $translation_sets, 'locale' );
				// Only process sets matching target locales.
				$translation_sets = array_filter( $translation_sets, function( $ts ) use ( $target_locales ) {
					return in_array( $ts->locale, $target_locales, true );
				} );
			}

			foreach ( $translation_sets as $ts ) {
				if ( ! empty( $target_locales ) && ! in_array( $ts->locale, $target_locales, true ) ) {
					continue;
				}

				// Get untranslated count.
				$untranslated = $this->count_untranslated( $project->id, $ts->id );
				if ( $untranslated <= 0 ) {
					continue;
				}

				$total_strings += $untranslated;
				++$total_pairs;

				WP_CLI::log( sprintf(
					'  %s / %s: %d untranslated strings',
					$project->name,
					$ts->locale,
					$untranslated
				) );

				if ( $dry_run ) {
					continue;
				}

				if ( $sync ) {
					$this->translate_project_sync( $project->id, $ts, $debug_requests );
				} else {
					$automation->schedule_project_translation( $project->id, $ts->locale );
				}
			}
		}

		WP_CLI::log( '' );

		if ( $dry_run ) {
			WP_CLI::success( sprintf(
				'Dry run complete. Found %d untranslated strings across %d project/locale pairs.',
				$total_strings,
				$total_pairs
			) );
			return;
		}

		if ( 0 === $total_pairs ) {
			WP_CLI::success( 'Nothing to translate. All strings are already translated.' );
			return;
		}

		if ( $sync ) {
			WP_CLI::success( sprintf(
				'Translated %d strings across %d project/locale pairs.',
				$total_strings,
				$total_pairs
			) );
		} else {
			WP_CLI::success( sprintf(
				'Scheduled translation for %d strings across %d project/locale pairs. Run Action Scheduler to process.',
				$total_strings,
				$total_pairs
			) );
		}
	}

	/**
	 * Count untranslated originals for a project and translation set.
	 *
	 * @param int $project_id         The project ID.
	 * @param int $translation_set_id The translation set ID.
	 *
	 * @return int
	 */
	protected function count_untranslated( int $project_id, int $translation_set_id ): int {
		global $wpdb;

		$originals_table    = GP::$original->table;
		$translations_table = GP::$translation->table;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$originals_table} o
				LEFT JOIN {$translations_table} t ON o.id = t.original_id
					AND t.translation_set_id = %d
					AND t.status IN ('current', 'waiting', 'fuzzy')
				WHERE o.project_id = %d
					AND o.status = '+active'
					AND t.id IS NULL",
				$translation_set_id,
				$project_id
			)
		);
	}

	/**
	 * Translate a project/translation set synchronously with progress output.
	 *
	 * @param int    $project_id The project ID.
	 * @param object $translation_set The translation set object.
	 * @param bool   $debug Whether debug is enabled.
	 *
	 * @return void
	 */
	protected function translate_project_sync( int $project_id, $translation_set, bool $debug = false ): void {
		$automation = new Automation();
		$reflection = new \ReflectionMethod( $automation, 'get_untranslated_original_ids' );
		$reflection->setAccessible( true );
		$original_ids = $reflection->invoke( $automation, $project_id, $translation_set->id );

		if ( empty( $original_ids ) ) {
			return;
		}

		$batches  = array_chunk( $original_ids, Automation::BATCH_SIZE );
		$progress = Utils\make_progress_bar(
			sprintf( 'Translating %s/%s', $project_id, $translation_set->locale ),
			count( $original_ids )
		);

		foreach ( $batches as $batch ) {
			$automation->process_translation_batch( $project_id, $translation_set->id, $batch );
			for ( $i = 0; $i < count( $batch ); $i++ ) {
				$progress->tick();
			}
		}

		$progress->finish();
	}

	/**
	 * Sync human translations from wordpress.org for existing GlotPress projects.
	 *
	 * Downloads official translations and either imports new ones or replaces
	 * AI-generated translations (user_id = 0) with human translations when
	 * they become available. Human translations are always preferred over AI.
	 *
	 * ## OPTIONS
	 *
	 * [--locale=<locale>]
	 * : Only sync this WordPress locale (e.g., ro_RO, fr_FR). Syncs all locales if omitted.
	 *
	 * [--dry-run]
	 * : Show what would be synced without making changes.
	 *
	 * ## EXAMPLES
	 *
	 *     # Sync human translations for all projects and locales
	 *     $ wp gpoai sync_human
	 *
	 *     # Sync only Romanian translations
	 *     $ wp gpoai sync_human --locale=ro_RO
	 *
	 *     # Dry run to see what would be synced
	 *     $ wp gpoai sync_human --dry-run
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function sync_human( $args, $assoc_args ) {
		$locale  = Utils\get_flag_value( $assoc_args, 'locale', '' );
		$dry_run = Utils\get_flag_value( $assoc_args, 'dry-run', false );

		$projects = Automation::get_projects();
		if ( empty( $projects ) ) {
			WP_CLI::error( 'No GlotPress projects found.' );
		}

		$total_imported = 0;
		$total_replaced = 0;
		$sets_checked   = 0;

		foreach ( $projects as $project ) {
			// Only process plugin projects (path starts with 'plugins/').
			if ( strpos( $project->path, 'plugins/' ) !== 0 ) {
				continue;
			}

			$textdomain = $project->slug;
			$translation_sets = GP::$translation_set->by_project_id( $project->id );

			if ( empty( $translation_sets ) ) {
				continue;
			}

			foreach ( $translation_sets as $ts ) {
				$locale_obj = \GP_Locales::by_slug( $ts->locale );
				if ( ! $locale_obj || empty( $locale_obj->wp_locale ) ) {
					continue;
				}

				$wp_locale = $locale_obj->wp_locale;

				// If limiting to a specific locale, skip others.
				if ( ! empty( $locale ) && $wp_locale !== $locale ) {
					continue;
				}

				++$sets_checked;

				if ( $dry_run ) {
					// Count how many AI translations exist.
					$ai_count = $this->count_ai_translations( $project->id, $ts->id );
					WP_CLI::log( sprintf(
						'  %s / %s (%s): %d AI-translated strings to check',
						$project->name,
						$ts->locale,
						$wp_locale,
						$ai_count
					) );
					continue;
				}

				WP_CLI::log( sprintf( 'Syncing %s / %s (%s)...', $project->name, $ts->locale, $wp_locale ) );

				$replaced = Automation::replace_ai_with_human( $project, $ts, $textdomain, $wp_locale );
				$imported = Automation::import_wporg_translations( $project, $ts, $textdomain, $wp_locale );

				$total_replaced += $replaced;
				$total_imported += $imported;

				if ( $replaced > 0 || $imported > 0 ) {
					WP_CLI::log( sprintf( '  Replaced: %d, New imports: %d', $replaced, $imported ) );

					// Regenerate the Traduttore zip package if translations changed.
					if ( class_exists( '\Required\Traduttore\ZipProvider' ) ) {
						$zip_provider = new \Required\Traduttore\ZipProvider( $ts );
						$zip_provider->generate_zip_file();
						WP_CLI::log( '  Regenerated translation package.' );
					}
				} else {
					WP_CLI::log( '  Already up to date.' );
				}
			}
		}

		WP_CLI::log( '' );

		if ( $dry_run ) {
			WP_CLI::success( sprintf(
				'Dry run complete. Checked %d translation sets. Use without --dry-run to sync.',
				$sets_checked
			) );
		} else {
			WP_CLI::success( sprintf(
				'Sync complete. Checked %d sets. Replaced %d AI translations with human ones, imported %d new human translations.',
				$sets_checked,
				$total_replaced,
				$total_imported
			) );
		}
	}

	/**
	 * Prune stale failed Action Scheduler rows created by the automation queue.
	 *
	 * This is intended for old failure backlogs after the underlying issue has
	 * been fixed. It deletes matching Action Scheduler logs before deleting the
	 * failed actions so the dashboard count reflects only current failures.
	 *
	 * ## OPTIONS
	 *
	 * [--hook=<hook>]
	 * : Action Scheduler hook to prune.
	 * ---
	 * default: gpoai_translate_batch
	 * ---
	 *
	 * [--before=<relative-or-date>]
	 * : Delete failed actions scheduled before this time. Accepts strtotime()
	 *   values such as "7 days ago" or an absolute date.
	 * ---
	 * default: 7 days ago
	 * ---
	 *
	 * [--dry-run]
	 * : Show the count without deleting rows.
	 *
	 * [--yes]
	 * : Required to delete rows when --dry-run is not set.
	 *
	 * ## EXAMPLES
	 *
	 *     # Show stale failed translation batch rows older than a week.
	 *     $ wp gpoai prune_failed_actions --dry-run
	 *
	 *     # Delete stale failed translation batch rows older than a week.
	 *     $ wp gpoai prune_failed_actions --yes
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function prune_failed_actions( $args, $assoc_args ): void {
		global $wpdb;

		$hook       = (string) Utils\get_flag_value( $assoc_args, 'hook', Automation::HOOK_TRANSLATE_BATCH );
		$before_arg = (string) Utils\get_flag_value( $assoc_args, 'before', '7 days ago' );
		$dry_run    = Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$yes        = Utils\get_flag_value( $assoc_args, 'yes', false );
		$before_ts  = strtotime( $before_arg );

		if ( false === $before_ts ) {
			WP_CLI::error( sprintf( 'Invalid --before value: %s', $before_arg ) );
		}

		if ( ! $dry_run && ! $yes ) {
			WP_CLI::error( 'Refusing to delete rows without --yes. Use --dry-run to preview.' );
		}

		$before = gmdate( 'Y-m-d H:i:s', $before_ts );
		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$logs_table    = $wpdb->prefix . 'actionscheduler_logs';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$actions_table} WHERE hook = %s AND status = 'failed' AND scheduled_date_gmt < %s",
				$hook,
				$before
			)
		);

		if ( $dry_run || 0 === $count ) {
			WP_CLI::success( sprintf(
				'Found %d failed %s actions scheduled before %s.',
				$count,
				$hook,
				$before
			) );
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE l FROM {$logs_table} l INNER JOIN {$actions_table} a ON a.action_id = l.action_id WHERE a.hook = %s AND a.status = 'failed' AND a.scheduled_date_gmt < %s",
				$hook,
				$before
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$actions_table} WHERE hook = %s AND status = 'failed' AND scheduled_date_gmt < %s",
				$hook,
				$before
			)
		);

		WP_CLI::success( sprintf(
			'Deleted %d failed %s actions scheduled before %s.',
			$deleted,
			$hook,
			$before
		) );
	}

	/**
	 * Count AI-translated strings (user_id = 0) for a project/translation set.
	 *
	 * @param int $project_id         The project ID.
	 * @param int $translation_set_id The translation set ID.
	 *
	 * @return int
	 */
	protected function count_ai_translations( int $project_id, int $translation_set_id ): int {
		global $wpdb;

		$originals_table    = GP::$original->table;
		$translations_table = GP::$translation->table;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$translations_table} t
				INNER JOIN {$originals_table} o ON o.id = t.original_id
				WHERE o.project_id = %d
					AND t.translation_set_id = %d
					AND t.status = 'current'
					AND t.user_id = 0",
				$project_id,
				$translation_set_id
			)
		);
	}

	/**
	 * Restore original config.
	 *
	 * @param array $config Original config values.
	 *
	 * @return void
	 */
	protected function restore_config(): void {
		Config::clear_overrides();
	}

	/**
	 * Apply the automatic approval policy to translations waiting for review.
	 *
	 * Machine translations (user_id 0) that keep every placeholder, HTML tag
	 * and URL and only raise soft GlotPress warnings are approved. Edge
	 * whitespace is matched to the original first. A machine translation is
	 * rejected when the string already has a current translation, or (with
	 * --reject-invalid) when it fails the structural checks, so the
	 * automation can translate it again.
	 *
	 * ## OPTIONS
	 *
	 * [--project=<path>]
	 * : Only projects whose path starts with this value, e.g. "ultimatemultisite/".
	 *
	 * [--include-human]
	 * : Also approve waiting translations submitted by users (never rejects them).
	 *
	 * [--reject-invalid]
	 * : Reject machine translations that fail the structural checks so they are retranslated.
	 *
	 * [--dry-run]
	 * : Report what would change without saving.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp gpoai approve_waiting --project=ultimatemultisite/ --dry-run
	 *     $ wp gpoai approve_waiting --project=ultimatemultisite/ --include-human --reject-invalid
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function approve_waiting( $args, $assoc_args ): void {
		global $wpdb;

		$prefix         = (string) Utils\get_flag_value( $assoc_args, 'project', '' );
		$include_human  = (bool) Utils\get_flag_value( $assoc_args, 'include-human', false );
		$reject_invalid = (bool) Utils\get_flag_value( $assoc_args, 'reject-invalid', false );
		$dry_run        = (bool) Utils\get_flag_value( $assoc_args, 'dry-run', false );

		$where = '';
		$vars  = array();
		if ( '' !== $prefix ) {
			$where  = ' AND p.path LIKE %s';
			$vars[] = $wpdb->esc_like( $prefix ) . '%';
		}

		$sql = "SELECT t.id FROM {$wpdb->gp_translations} t
			INNER JOIN {$wpdb->gp_translation_sets} ts ON ts.id = t.translation_set_id
			INNER JOIN {$wpdb->gp_projects} p ON p.id = ts.project_id
			INNER JOIN {$wpdb->gp_originals} o ON o.id = t.original_id
			WHERE t.status = 'waiting' AND o.status = '+active' AND p.active = 1{$where}
			ORDER BY t.id";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$ids = $wpdb->get_col( $vars ? $wpdb->prepare( $sql, $vars ) : $sql );

		// This is an operator command; approval permission is implied.
		$allow = static function () {
			return true;
		};
		add_filter( 'gp_pre_can_set_translation_status', $allow );

		$counts  = array(
			'approved'           => 0,
			'rejected_duplicate' => 0,
			'rejected_invalid'   => 0,
			'kept_waiting'       => 0,
			'skipped_human'      => 0,
			'retired'            => 0,
		);
		$sets     = array();
		$locales  = array();
		$approved = array();

		foreach ( $ids as $id ) {
			$translation = GP::$translation->get( (int) $id );
			if ( ! $translation ) {
				continue;
			}

			// Approving a string retires its other waiting rows as 'old'
			// (GP_Translation::set_as_current()); dry-run simulates that.
			$key = $translation->translation_set_id . ':' . $translation->original_id;
			if ( 'waiting' !== $translation->status || isset( $approved[ $key ] ) ) {
				if ( isset( $approved[ $key ] ) ) {
					$counts['retired']++;
				}
				continue;
			}

			// Imported human rows (wporg/mixed provenance) are stored with user_id 0 too.
			$source = gp_get_meta( 'translation', (int) $translation->id, 'gratis_ai_ts_source' );
			$is_ai  = 0 === (int) $translation->user_id && ! in_array( $source, array( 'wporg', 'mixed' ), true );
			if ( ! $is_ai && ! $include_human ) {
				$counts['skipped_human']++;
				continue;
			}

			$current = GP::$translation->find_one(
				array(
					'original_id'        => $translation->original_id,
					'translation_set_id' => $translation->translation_set_id,
					'status'             => 'current',
				)
			);
			if ( $current ) {
				if ( $is_ai ) {
					$counts['rejected_duplicate']++;
					if ( ! $dry_run ) {
						$translation->set_status( 'rejected' );
					}
				} else {
					$counts['kept_waiting']++;
				}
				continue;
			}

			$original = GP::$original->get( $translation->original_id );
			if ( ! isset( $sets[ $translation->translation_set_id ] ) ) {
				$sets[ $translation->translation_set_id ] = GP::$translation_set->get( $translation->translation_set_id );
			}
			$set = $sets[ $translation->translation_set_id ];
			if ( ! $original || ! $set ) {
				continue;
			}
			if ( ! isset( $locales[ $set->locale ] ) ) {
				$locales[ $set->locale ] = \GP_Locales::by_slug( $set->locale );
			}
			$locale   = $locales[ $set->locale ];
			$nplurals = $original->plural && $locale ? (int) $locale->nplurals : 1;

			$forms   = array();
			$changes = array();
			for ( $i = 0; $i < $nplurals; $i++ ) {
				$field = 'translation_' . $i;
				$form  = (string) $translation->$field;
				$fixed = Automation::match_edge_whitespace( 0 === $i ? $original->singular : (string) $original->plural, $form );
				if ( $fixed !== $form ) {
					$changes[ $field ] = $fixed;
				}
				$forms[] = $fixed;
			}

			$warnings = GP::$translation_warnings->check( $original->singular, $original->plural ? $original->plural : null, $forms, $locale );
			$status   = Automation::resolve_status( $original->singular, $original->plural ? $original->plural : null, $forms, $warnings );

			if ( 'current' === $status ) {
				$counts['approved']++;
				$approved[ $key ] = true;
				if ( ! $dry_run ) {
					$changes['warnings'] = $warnings ? $warnings : null;
					$translation->save( $changes );
					$translation->set_status( 'current' );
				}
				continue;
			}

			if ( $is_ai && $reject_invalid ) {
				$counts['rejected_invalid']++;
				if ( ! $dry_run ) {
					$translation->set_status( 'rejected' );
				}
				continue;
			}

			$counts['kept_waiting']++;
		}

		remove_filter( 'gp_pre_can_set_translation_status', $allow );

		foreach ( array_keys( $sets ) as $set_id ) {
			gp_clean_translation_set_cache( (int) $set_id );
		}

		$summary = array();
		foreach ( $counts as $key => $value ) {
			$summary[] = $key . '=' . $value;
		}
		WP_CLI::success( sprintf( '%s%d waiting translations checked: %s', $dry_run ? '[dry-run] ' : '', count( $ids ), implode( ', ', $summary ) ) );
	}
}
