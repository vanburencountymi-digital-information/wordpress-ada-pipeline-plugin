<?php
/**
 * The `wp ada-remediation reconcile` command.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * Picks the files and prints what Reconciler did with them.
 */
class Reconcile_Command {

	/**
	 * Fetch finished results for files that are still waiting on them, or marked failed. Starts no
	 * new jobs.
	 *
	 * With no --ids, it checks every PDF on the site whose badge is queued, retrying, pending or
	 * error, from the lowest ID up.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : Check at most this many files.
	 *
	 * [--after-id=<id>]
	 * : Only files above this ID. Use the last ID of the run before to carry on.
	 *
	 * [--ids=<ids>]
	 * : Comma-separated attachment IDs, instead of every waiting file.
	 *
	 * [--dry-run]
	 * : List the files that would be checked, without contacting the pipeline.
	 *
	 * [--sleep=<seconds>]
	 * : Wait this long between files that are checked. Default 1.
	 *
	 * [--max-failures=<number>]
	 * : Stop after this many failures in a row. Default 5.
	 *
	 * ## EXAMPLES
	 *
	 *     wp ada-remediation reconcile --dry-run
	 *     wp ada-remediation reconcile --limit=20
	 *     wp ada-remediation reconcile --ids=12,15,40
	 *
	 * @param string[] $args       The positional arguments.
	 * @param array    $assoc_args The --flags.
	 * @return void
	 */
	public static function run( array $args, array $assoc_args ): void {
		Command_Console::require_configured();

		try {
			$options = self::parse_options( $args, $assoc_args );
			$ids     = $options['ids'] ?? Submission_State_Service::unfinished_ids( $options['limit'], $options['after_id'] );

			\WP_CLI::log( sprintf( 'Selected %d files.%s', count( $ids ), $options['dry_run'] ? ' Dry run: the pipeline will not be contacted.' : '' ) );

			if ( ! $options['dry_run'] && array() !== $ids ) {
				Command_Console::require_awake_pipeline();
			}

			$report = ( new Reconciler() )->run(
				$ids,
				$options['dry_run'],
				$options['sleep'],
				$options['max_failures'],
				array( Command_Console::class, 'progress' )
			);
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}

		Command_Console::finish( $report );
	}

	/**
	 * Reads and checks the arguments.
	 *
	 * @param string[] $args       The positional arguments.
	 * @param array    $assoc_args The --flags.
	 * @return array{ids: ?int[], limit: ?int, after_id: int, dry_run: bool, sleep: int, max_failures: int}
	 * @throws \InvalidArgumentException If the arguments don't make sense together, with the reason.
	 */
	public static function parse_options( array $args, array $assoc_args ): array {
		$has_ids = array_key_exists( 'ids', $assoc_args );

		if ( array() !== $args ) {
			Command_Arguments::refuse( 'reconcile takes no source: it checks every waiting file, or the ones in --ids.' );
		}

		if ( $has_ids && ( array_key_exists( 'limit', $assoc_args ) || array_key_exists( 'after-id', $assoc_args ) ) ) {
			Command_Arguments::refuse( '--ids picks the files itself, so it cannot be combined with --limit or --after-id.' );
		}

		return array(
			'ids'          => $has_ids ? Command_Arguments::ids( $assoc_args['ids'] ) : null,
			'limit'        => Command_Arguments::optional_number( $assoc_args, 'limit', null, false ),
			'after_id'     => Command_Arguments::optional_number( $assoc_args, 'after-id', 0, true ),
			'dry_run'      => ! empty( $assoc_args['dry-run'] ),
			'sleep'        => Command_Arguments::optional_number( $assoc_args, 'sleep', Reconciler::DEFAULT_SLEEP_SECONDS, true ),
			'max_failures' => Command_Arguments::optional_number( $assoc_args, 'max-failures', Bulk_Loop::DEFAULT_MAX_FAILURES, false ),
		);
	}
}
