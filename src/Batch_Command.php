<?php
/**
 * The `wp ada-remediation sync-results` command.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * Picks the files, then prints what Batch_Runner did or writes the manifest of what it would do.
 * The rules for the arguments are in static methods that do not touch WP-CLI, so they can be
 * tested without it.
 */
class Batch_Command {

	private const FORMAT_CSV = 'csv';

	/**
	 * Fetch finished results from the pipeline for a batch of attachments, without starting any
	 * new jobs.
	 *
	 * Every file is sent with dedupe_only: the pipeline answers with a finished result if it has
	 * one, and otherwise says so and does nothing. A file that already has a result here is counted
	 * and left alone.
	 *
	 * Files come from a registered source (see the ada_remediation_bulk_sources filter) in
	 * ascending ID order, so the same arguments pick the same files. To repeat an exact batch,
	 * pass its IDs with --ids.
	 *
	 * ## OPTIONS
	 *
	 * [<source>]
	 * : The name of a registered source. Give this or --ids.
	 *
	 * [--limit=<number>]
	 * : How many files to take, from the lowest ID up. A source needs this or --all.
	 *
	 * [--all]
	 * : Take every file the source returns.
	 *
	 * [--after-id=<id>]
	 * : Only files above this ID. Use the last ID of the batch before to carry on.
	 *
	 * [--ids=<ids>]
	 * : Comma-separated attachment IDs, instead of a source.
	 *
	 * [--dry-run]
	 * : Say what would happen without sending anything.
	 *
	 * [--format=<format>]
	 * : With --dry-run: csv prints the manifest the local backfill reads, lowest attachment ID first.
	 *
	 * [--sleep=<seconds>]
	 * : Wait this long between files that are sent. Default 0.
	 *
	 * [--max-failures=<number>]
	 * : Stop after this many failures in a row. Default 5.
	 *
	 * ## EXAMPLES
	 *
	 *     wp ada-remediation sync-results documents --limit=10 --dry-run
	 *     wp ada-remediation sync-results documents --limit=10
	 *     wp ada-remediation sync-results documents --limit=10 --after-id=1234
	 *     wp ada-remediation sync-results --ids=12,15,40
	 *     wp ada-remediation sync-results documents --all --dry-run --format=csv > ~/manifest-2026-12-23.csv
	 *
	 * @param string[] $args       The positional arguments.
	 * @param array    $assoc_args The --flags.
	 * @return void
	 */
	public static function run( array $args, array $assoc_args ): void {
		Command_Console::require_configured();

		try {
			$options = self::parse_options( $args, $assoc_args );
			$ids     = self::selected_ids( $options );

			if ( self::FORMAT_CSV === $options['format'] ) {
				// Everything but the CSV goes to the error stream, so it can be redirected to a file.
				$say = static function ( string $line ): void {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the terminal, not a file.
					fwrite( STDERR, $line . "\n" );
				};

				\WP_CLI::halt( self::write_manifest( $ids, STDOUT, $say ) );
			}

			\WP_CLI::log( sprintf( 'Selected %d files.%s', count( $ids ), $options['dry_run'] ? ' Dry run: nothing will be sent.' : '' ) );

			if ( ! $options['dry_run'] && array() !== $ids ) {
				Command_Console::require_awake_pipeline();
			}

			$report = ( new Batch_Runner() )->run(
				$ids,
				$options['dry_run'],
				$options['sleep'],
				$options['max_failures'],
				static function ( int $attachment_id, string $outcome ): void {
					Command_Console::progress( $attachment_id, self::outcome_text( $attachment_id, $outcome ) );
				}
			);
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}

		Command_Console::finish( $report );
	}

	/**
	 * What to print for one file: its outcome, with the reason if it failed.
	 *
	 * Only for the sync, whose failures are all logged submits.
	 *
	 * @param int    $attachment_id The attachment.
	 * @param string $outcome       A Batch_Report outcome.
	 * @return string
	 */
	public static function outcome_text( int $attachment_id, string $outcome ): string {
		$reason = Batch_Report::FAILED === $outcome ? Remediation_Log::latest_failure_reason( $attachment_id ) : null;

		return null === $reason ? $outcome : sprintf( '%s (%s)', $outcome, $reason );
	}

	/**
	 * Writes the manifest of the files a run would import.
	 *
	 * The dry run picks them, so the manifest skips what the sync skips.
	 *
	 * @param int[]                 $ids     The selected attachments.
	 * @param resource              $stream  Where the CSV goes.
	 * @param callable              $say     Takes a line for the person running it.
	 * @param Batch_Runner|null     $runner  Defaults to the real one.
	 * @param Manifest_Builder|null $builder Defaults to the real one.
	 * @return int The exit code: 1 if a file the sync would send was left out, or writing failed.
	 */
	public static function write_manifest( array $ids, $stream, callable $say, ?Batch_Runner $runner = null, ?Manifest_Builder $builder = null ): int {
		$manifest = self::build_manifest(
			$ids,
			array(),
			static function ( Batch_Report $report ) use ( $say ): void {
				foreach ( $report->summary_lines() as $line ) {
					$say( $line );
				}
			},
			static function ( int $attachment_id, ?string $reason ) use ( $say ): void {
				$say( sprintf( '%d: %s', $attachment_id, null === $reason ? 'listed' : 'LEFT OUT, ' . $reason ) );
			},
			$runner,
			$builder
		);

		if ( ! Manifest_Builder::write_csv( $stream, $manifest['rows'] ) ) {
			$say( 'The manifest is incomplete: writing it failed. Do not use it.' );

			return 1;
		}

		$say( sprintf( 'Listed: %d. Left out: %d.', count( $manifest['rows'] ), count( $manifest['left_out'] ) ) );

		return array() === $manifest['left_out'] ? 0 : 1;
	}

	/**
	 * The manifest of the files a sync would send. Everything that decides what is in one is here and
	 * in Manifest_Builder, so the command and anything else that makes one agree.
	 *
	 * @param int[]                 $ids       The selected attachments.
	 * @param array<string, int>    $listed    Keys listed by earlier batches, each with its attachment.
	 * @param callable|null         $on_report Takes the dry run's report, before any file is read.
	 * @param callable|null         $progress  Called with each ID and why it was left out.
	 * @param Batch_Runner|null     $runner    Defaults to the real one.
	 * @param Manifest_Builder|null $builder   Defaults to the real one.
	 * @return array{rows: array, entries: array<int, array{key: string, id: int, line: string}>, left_out: array<int, string>}
	 */
	public static function build_manifest( array $ids, array $listed = array(), ?callable $on_report = null, ?callable $progress = null, ?Batch_Runner $runner = null, ?Manifest_Builder $builder = null ): array {
		// A dry run: without the `true`, listing the files would send them.
		$report = ( $runner ?? new Batch_Runner() )->run( $ids, true );
		if ( null !== $on_report ) {
			$on_report( $report );
		}

		$wanted   = array_keys( $report->outcomes(), Batch_Report::WOULD_IMPORT, true );
		$manifest = ( $builder ?? new Manifest_Builder() )->build( $wanted, $progress, $listed );

		return $manifest + array( 'entries' => Manifest_Builder::entries( $manifest['rows'] ) );
	}

	/**
	 * Reads and checks the arguments.
	 *
	 * @param string[] $args       The positional arguments.
	 * @param array    $assoc_args The --flags.
	 * @return array{source: ?string, ids: ?int[], limit: ?int, after_id: ?int, dry_run: bool, format: ?string, sleep: int, max_failures: int}
	 * @throws \InvalidArgumentException If the arguments don't make sense together, with the reason.
	 */
	public static function parse_options( array $args, array $assoc_args ): array {
		$source   = isset( $args[0] ) && '' !== $args[0] ? (string) $args[0] : null;
		$has_ids  = array_key_exists( 'ids', $assoc_args );
		$has_all  = ! empty( $assoc_args['all'] );
		$has_page = array_key_exists( 'limit', $assoc_args ) || array_key_exists( 'after-id', $assoc_args );

		if ( null !== $source && $has_ids ) {
			Command_Arguments::refuse( 'Give a source or --ids, not both.' );
		}

		if ( null === $source && ! $has_ids ) {
			Command_Arguments::refuse( 'Give a source or --ids.' );
		}

		if ( $has_ids && ( $has_page || $has_all ) ) {
			Command_Arguments::refuse( '--ids picks the files itself, so it cannot be combined with --limit, --after-id or --all.' );
		}

		if ( ! $has_ids && $has_all && array_key_exists( 'limit', $assoc_args ) ) {
			Command_Arguments::refuse( 'Use --limit or --all, not both.' );
		}

		if ( ! $has_ids && ! $has_all && ! array_key_exists( 'limit', $assoc_args ) ) {
			Command_Arguments::refuse( 'Say how many files with --limit=<number>, or use --all for the whole list.' );
		}

		$format = array_key_exists( 'format', $assoc_args ) ? $assoc_args['format'] : null;

		if ( null !== $format && self::FORMAT_CSV !== $format ) {
			Command_Arguments::refuse( '--format can only be csv.' );
		}

		if ( null !== $format && empty( $assoc_args['dry-run'] ) ) {
			Command_Arguments::refuse( '--format=csv only lists files, so it needs --dry-run.' );
		}

		return array(
			'source'       => $source,
			'ids'          => $has_ids ? Command_Arguments::ids( $assoc_args['ids'] ) : null,
			'limit'        => Command_Arguments::optional_number( $assoc_args, 'limit', null, false ),
			'after_id'     => Command_Arguments::optional_number( $assoc_args, 'after-id', null, true ),
			'dry_run'      => ! empty( $assoc_args['dry-run'] ),
			'format'       => $format,
			'sleep'        => Command_Arguments::optional_number( $assoc_args, 'sleep', Batch_Runner::DEFAULT_SLEEP_SECONDS, true ),
			'max_failures' => Command_Arguments::optional_number( $assoc_args, 'max-failures', Bulk_Loop::DEFAULT_MAX_FAILURES, false ),
		);
	}

	/**
	 * The attachments to work on.
	 *
	 * @param array $options From parse_options().
	 * @return int[]
	 * @throws \InvalidArgumentException If the source is not registered.
	 * @throws \UnexpectedValueException If the source breaks its rules (see Bulk_Sources).
	 * @throws \RuntimeException If the source cannot read its list.
	 */
	public static function selected_ids( array $options ): array {
		if ( null !== $options['ids'] ) {
			return $options['ids'];
		}

		$args = array();
		if ( null !== $options['limit'] ) {
			$args[ Bulk_Sources::ARG_LIMIT ] = $options['limit'];
		}
		if ( null !== $options['after_id'] ) {
			$args[ Bulk_Sources::ARG_AFTER_ID ] = $options['after_id'];
		}

		return Bulk_Sources::attachment_ids( (string) $options['source'], $args );
	}
}
