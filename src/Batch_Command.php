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
		if ( ! Plugin::is_configured() ) {
			\WP_CLI::error( implode( ' ', Plugin::configuration_problems() ) );
		}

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

			$report = ( new Batch_Runner() )->run(
				$ids,
				$options['dry_run'],
				$options['sleep'],
				$options['max_failures'],
				static function ( int $attachment_id, string $outcome ): void {
					\WP_CLI::log( sprintf( '%d: %s', $attachment_id, $outcome ) );
				}
			);
		} catch ( \InvalidArgumentException | \UnexpectedValueException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}

		foreach ( $report->summary_lines() as $line ) {
			\WP_CLI::log( $line );
		}

		if ( $report->exit_code() > 0 ) {
			\WP_CLI::halt( $report->exit_code() );
		}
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
		$report = ( $runner ?? new Batch_Runner() )->run( $ids, true );
		$wanted = array_keys( $report->outcomes(), Batch_Report::WOULD_IMPORT, true );

		foreach ( $report->summary_lines() as $line ) {
			$say( $line );
		}

		$manifest = ( $builder ?? new Manifest_Builder() )->build(
			$wanted,
			static function ( int $attachment_id, ?string $reason ) use ( $say ): void {
				$say( sprintf( '%d: %s', $attachment_id, null === $reason ? 'listed' : 'LEFT OUT, ' . $reason ) );
			}
		);

		if ( ! Manifest_Builder::write_csv( $stream, $manifest['rows'] ) ) {
			$say( 'The manifest is incomplete: writing it failed. Do not use it.' );

			return 1;
		}

		$say( sprintf( 'Listed: %d. Left out: %d.', count( $manifest['rows'] ), count( $manifest['left_out'] ) ) );

		return array() === $manifest['left_out'] ? 0 : 1;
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
			throw self::argument_error( 'Give a source or --ids, not both.' );
		}

		if ( null === $source && ! $has_ids ) {
			throw self::argument_error( 'Give a source or --ids.' );
		}

		if ( $has_ids && ( $has_page || $has_all ) ) {
			throw self::argument_error( '--ids picks the files itself, so it cannot be combined with --limit, --after-id or --all.' );
		}

		if ( ! $has_ids && $has_all && array_key_exists( 'limit', $assoc_args ) ) {
			throw self::argument_error( 'Use --limit or --all, not both.' );
		}

		if ( ! $has_ids && ! $has_all && ! array_key_exists( 'limit', $assoc_args ) ) {
			throw self::argument_error( 'Say how many files with --limit=<number>, or use --all for the whole list.' );
		}

		$format = array_key_exists( 'format', $assoc_args ) ? $assoc_args['format'] : null;

		if ( null !== $format && self::FORMAT_CSV !== $format ) {
			throw self::argument_error( '--format can only be csv.' );
		}

		if ( null !== $format && empty( $assoc_args['dry-run'] ) ) {
			throw self::argument_error( '--format=csv only lists files, so it needs --dry-run.' );
		}

		return array(
			'source'       => $source,
			'ids'          => $has_ids ? self::ids_from( $assoc_args['ids'] ) : null,
			'limit'        => array_key_exists( 'limit', $assoc_args ) ? self::number_from( $assoc_args['limit'], '--limit', false ) : null,
			'after_id'     => array_key_exists( 'after-id', $assoc_args ) ? self::number_from( $assoc_args['after-id'], '--after-id', true ) : null,
			'dry_run'      => ! empty( $assoc_args['dry-run'] ),
			'format'       => $format,
			'sleep'        => array_key_exists( 'sleep', $assoc_args ) ? self::number_from( $assoc_args['sleep'], '--sleep', true ) : Batch_Runner::DEFAULT_SLEEP_SECONDS,
			'max_failures' => array_key_exists( 'max-failures', $assoc_args ) ? self::number_from( $assoc_args['max-failures'], '--max-failures', false ) : Batch_Runner::DEFAULT_MAX_FAILURES,
		);
	}

	/**
	 * The attachments to work on.
	 *
	 * @param array $options From parse_options().
	 * @return int[]
	 * @throws \InvalidArgumentException If the source is not registered.
	 * @throws \UnexpectedValueException If the source breaks its rules (see Bulk_Sources).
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

	/**
	 * A whole number from a flag.
	 *
	 * @param mixed  $value      The raw value.
	 * @param string $flag       The flag's name, for the message.
	 * @param bool   $allow_zero Whether 0 is a valid value.
	 * @return int
	 * @throws \InvalidArgumentException If it is not a whole number, or is 0 and 0 is not allowed.
	 */
	private static function number_from( $value, string $flag, bool $allow_zero ): int {
		$number = $allow_zero ? Whole_Number::from( $value ) : Whole_Number::positive_from( $value );

		if ( null === $number ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- argument_error() escapes it; the lint can't see through the call.
			throw self::argument_error( sprintf( '%s must be a whole number of %d or more.', $flag, $allow_zero ? 0 : 1 ) );
		}

		return $number;
	}

	/**
	 * The IDs from a comma-separated list, in the order given, each once.
	 *
	 * @param mixed $value The raw value.
	 * @return int[]
	 * @throws \InvalidArgumentException If it is empty or has anything that is not an attachment ID.
	 */
	private static function ids_from( $value ): array {
		$ids = array();

		foreach ( explode( ',', is_string( $value ) ? $value : '' ) as $part ) {
			$id = Whole_Number::positive_from( trim( $part ) );
			if ( null === $id ) {
				throw self::argument_error( '--ids must be a comma-separated list of attachment IDs, each a whole number of 1 or more.' );
			}

			$ids[ $id ] = $id;
		}

		return array_values( $ids );
	}

	/**
	 * An exception with a message that is safe to print.
	 *
	 * @param string $message What is wrong.
	 * @return \InvalidArgumentException
	 */
	private static function argument_error( string $message ): \InvalidArgumentException {
		// Escaped for WordPress's output-escaping lint; the text is only ever printed to a terminal.
		return new \InvalidArgumentException( esc_html( $message ) );
	}
}
