<?php
/**
 * Focused regression checks for production bugs.
 *
 * @package Meloniq\GpOpenaiTranslate
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/class-automation.php';

use Meloniq\GpOpenaiTranslate\Automation;

/** Minimal GlotPress translation object used by the save regression. */
final class Regression_Translation {
	/** @var array<string, mixed> Values received by save(). */
	public array $saved = array();

	/**
	 * Simulate a successful GlotPress object save.
	 *
	 * @param array<string, mixed> $values Translation values.
	 * @return bool
	 */
	public function save( array $values ): bool {
		$this->saved = $values;
		return true;
	}
}

/** Exposes the focused save helper without widening the production API. */
final class Regression_Automation extends Automation {
	/**
	 * Invoke the protected production helper.
	 *
	 * @param object      $existing Existing translation.
	 * @param string      $singular Singular translation.
	 * @param string|null $plural   Plural translation.
	 * @return bool
	 */
	public static function save_human( object $existing, string $singular, ?string $plural ): bool {
		return parent::save_human_translation( $existing, $singular, $plural );
	}
}

$translation = new Regression_Translation();
$saved       = Regression_Automation::save_human( $translation, 'Human singular', null );

if ( ! $saved ) {
	throw new RuntimeException( 'Expected the existing translation object to be saved.' );
}

$expected = array(
	'translation_0' => 'Human singular',
	'user_id'       => 0,
);

if ( $expected !== $translation->saved ) {
	throw new RuntimeException( 'Unexpected values passed to the translation object save method.' );
}

/*
 * Scheduled human sync: single chain, persistent cursor, stale step retirement.
 *
 * In-memory WordPress options, filters and Action Scheduler stand-ins. The
 * continuation steps and the daily recurring action share one hook; only the
 * recurring action has empty arguments.
 */
ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Silences the sync's progress log line.

// The redirect above also hides uncaught errors, so report failures explicitly.
set_exception_handler(
	static function ( Throwable $failure ): void {
		fwrite( STDERR, 'FAIL: ' . $failure->getMessage() . "\n" );
		exit( 1 );
	}
);

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

/** In-memory options, filters and Action Scheduler rows. */
final class Regression_State {
	/** @var array<string, mixed> */
	public static array $options = array();
	/** @var array<int, array{hook: string, group: string, status: string, args: array<int, mixed>}> */
	public static array $actions = array();
	/** @var int */
	public static int $next_id = 1;
	/** @var int|null Filtered batch size; null leaves the default. */
	public static ?int $batch_filter = null;
	/** @var array<int, array{int, int}> Sync calls as offset/limit pairs. */
	public static array $sync_calls = array();

	/** Reset all state between scenarios. */
	public static function reset(): void {
		self::$options      = array();
		self::$actions      = array();
		self::$next_id      = 1;
		self::$batch_filter = null;
		self::$sync_calls   = array();
	}

	/**
	 * Add an action row.
	 *
	 * @param string            $status Action status.
	 * @param array<int, mixed> $args   Action arguments.
	 */
	public static function add( string $status, array $args ): void {
		self::$actions[ self::$next_id++ ] = array(
			'hook'   => 'gpoai_sync_human_translations',
			'group'  => 'gpoai_automation',
			'status' => $status,
			'args'   => $args,
		);
	}

	/**
	 * Arguments of every action with the given status.
	 *
	 * @param string $status Action status.
	 * @return array<int, array<int, mixed>>
	 */
	public static function args_with_status( string $status ): array {
		$found = array();
		foreach ( self::$actions as $action ) {
			if ( $action['status'] === $status ) {
				$found[] = $action['args'];
			}
		}
		return $found;
	}
}

/** Action object exposing the argument getter used by the production code. */
final class Regression_Action {
	/** @var array<int, mixed> */
	private array $args;

	/** @param array<int, mixed> $args Action arguments. */
	public function __construct( array $args ) {
		$this->args = $args;
	}

	/** @return array<int, mixed> */
	public function get_args(): array {
		return $this->args;
	}
}

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals
function get_option( string $name, $default = false ) {
	return Regression_State::$options[ $name ] ?? $default;
}

function update_option( string $name, $value, $autoload = null ): bool {
	Regression_State::$options[ $name ] = $value;
	return true;
}

function delete_option( string $name ): bool {
	unset( Regression_State::$options[ $name ] );
	return true;
}

function apply_filters( string $hook, $value ) {
	if ( 'gpoai_human_sync_batch_size' === $hook && null !== Regression_State::$batch_filter ) {
		return Regression_State::$batch_filter;
	}
	return $value;
}

function as_get_scheduled_actions( array $query ): array {
	$found = array();
	foreach ( Regression_State::$actions as $id => $action ) {
		if ( $action['hook'] === $query['hook'] && $action['group'] === $query['group'] && $action['status'] === $query['status'] ) {
			$found[ $id ] = new Regression_Action( $action['args'] );
		}
	}
	return $found;
}

function as_next_scheduled_action( string $hook, array $args, string $group ) {
	foreach ( Regression_State::$actions as $action ) {
		if ( 'pending' === $action['status'] && $action['hook'] === $hook && $action['group'] === $group && $action['args'] === $args ) {
			return time() + 60;
		}
	}
	return false;
}

function as_schedule_single_action( int $when, string $hook, array $args, string $group ): int {
	Regression_State::add( 'pending', $args );
	return Regression_State::$next_id - 1;
}

function as_unschedule_action( string $hook, array $args, string $group ): void {
	foreach ( Regression_State::$actions as $id => $action ) {
		if ( 'pending' === $action['status'] && $action['hook'] === $hook && $action['group'] === $group && $action['args'] === $args ) {
			unset( Regression_State::$actions[ $id ] );
			return;
		}
	}
}
// phpcs:enable

/** Three eligible sets, one per step, without GlotPress. */
final class Regression_Sync_Automation extends Automation {
	/**
	 * Simulate the paged sync.
	 *
	 * @param string|null $limit_locale Unused.
	 * @param int         $offset       Sets to skip.
	 * @param int         $limit        Sets per step.
	 * @return array<string, mixed>
	 */
	public static function sync_human_translations( ?string $limit_locale = null, int $offset = 0, int $limit = 1 ): array {
		Regression_State::$sync_calls[] = array( $offset, $limit );
		$has_more                       = $offset + $limit < 3;
		return array(
			'projects'    => 1,
			'sets'        => 1,
			'imported'    => 0,
			'replaced'    => 0,
			'offset'      => $offset,
			'limit'       => $limit,
			'next_offset' => $has_more ? $offset + $limit : 0,
			'has_more'    => $has_more,
		);
	}
}

/**
 * Fail the regression with a message unless the condition holds.
 *
 * @param bool   $condition Condition to assert.
 * @param string $message   Failure message.
 */
function regression_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// 1. A daily start with no chain begins a pass, stores the cursor and chains one step.
Regression_State::reset();
Regression_Sync_Automation::run_scheduled_human_sync();
regression_assert( array( array( 0, 1 ) ) === Regression_State::$sync_calls, 'Daily start must sync from offset 0 with the default batch size.' );
regression_assert( 1 === Regression_State::$options['gpoai_human_sync_cursor'], 'A step with more work must store the next offset as the cursor.' );
regression_assert( array( array( 1 ) ) === Regression_State::args_with_status( 'pending' ), 'A step with more work must schedule exactly one continuation.' );

// 2. A daily start while a continuation is pending must not start another chain.
Regression_State::reset();
Regression_State::add( 'pending', array( 4 ) );
Regression_Sync_Automation::run_scheduled_human_sync();
regression_assert( array() === Regression_State::$sync_calls, 'A daily start must not sync while a continuation is pending.' );
regression_assert( array( array( 4 ) ) === Regression_State::args_with_status( 'pending' ), 'A skipped daily start must not schedule anything.' );

// 3. A step that is currently running also counts as an active chain.
Regression_State::reset();
Regression_State::add( 'in-progress', array( 2 ) );
Regression_Sync_Automation::run_scheduled_human_sync();
regression_assert( array() === Regression_State::$sync_calls, 'A daily start must not sync while a continuation is running.' );

// 4. The daily recurring action itself (empty arguments) is not a chain.
Regression_State::reset();
Regression_State::add( 'pending', array() );
Regression_State::add( 'in-progress', array() );
Regression_Sync_Automation::run_scheduled_human_sync();
regression_assert( 1 === count( Regression_State::$sync_calls ), 'The recurring action must not block its own daily start.' );

// 5. A daily start with no chain resumes from the stored cursor.
Regression_State::reset();
Regression_State::$options['gpoai_human_sync_cursor'] = 2;
Regression_Sync_Automation::run_scheduled_human_sync();
regression_assert( array( 2, 1 ) === Regression_State::$sync_calls[0], 'A daily start must resume from the stored cursor.' );
regression_assert( ! isset( Regression_State::$options['gpoai_human_sync_cursor'] ), 'Finishing the pass must clear the cursor.' );
regression_assert( array() === Regression_State::args_with_status( 'pending' ), 'The last step must not schedule a continuation.' );

// 6. A continuation step retires pending steps from other chains and keeps its own.
Regression_State::reset();
Regression_State::add( 'pending', array( 7 ) );
Regression_State::add( 'pending', array( 9 ) );
Regression_Sync_Automation::run_scheduled_human_sync( 1 );
regression_assert( array( array( 2 ) ) === Regression_State::args_with_status( 'pending' ), 'A continuation must leave only its own next step pending.' );
regression_assert( array( 1, 1 ) === Regression_State::$sync_calls[0], 'A continuation must sync at its own offset, not the cursor.' );

// 7. The batch size is filterable and never below one.
Regression_State::reset();
Regression_State::$batch_filter = 2;
Regression_Sync_Automation::run_scheduled_human_sync();
regression_assert( array( 0, 2 ) === Regression_State::$sync_calls[0], 'The batch size filter must set the sync limit.' );
Regression_State::reset();
Regression_State::$batch_filter = 0;
Regression_Sync_Automation::run_scheduled_human_sync();
regression_assert( array( 0, 1 ) === Regression_State::$sync_calls[0], 'The batch size must never drop below one.' );

fwrite( STDOUT, "Regression checks passed.\n" );
