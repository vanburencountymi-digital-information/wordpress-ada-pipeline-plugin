<?php
/**
 * What the bulk commands say and check around a run.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * The WP-CLI side shared by sync-results and reconcile.
 */
class Command_Console {

	/**
	 * Stops the command, with the reasons, if the plugin is not configured.
	 *
	 * @return void
	 */
	public static function require_configured(): void {
		if ( ! Plugin::is_configured() ) {
			\WP_CLI::error( implode( ' ', Plugin::configuration_problems() ) );
		}
	}

	/**
	 * Waits for the pipeline, and stops the command if it never answers.
	 *
	 * @return void
	 */
	public static function require_awake_pipeline(): void {
		if ( ! ( new Pipeline_Wake() )->wake() ) {
			\WP_CLI::error( Pipeline_Wake::NO_ANSWER_MESSAGE );
		}
	}

	/**
	 * Prints one file's outcome.
	 *
	 * @param int    $attachment_id The attachment.
	 * @param string $outcome       A Batch_Report outcome, with any detail to show after it.
	 * @return void
	 */
	public static function progress( int $attachment_id, string $outcome ): void {
		\WP_CLI::log( sprintf( '%d: %s', $attachment_id, $outcome ) );
	}

	/**
	 * Prints the summary and ends with the run's exit code.
	 *
	 * @param Batch_Report $report What the run did.
	 * @return void
	 */
	public static function finish( Batch_Report $report ): void {
		foreach ( $report->summary_lines() as $line ) {
			\WP_CLI::log( $line );
		}

		if ( $report->exit_code() > 0 ) {
			\WP_CLI::halt( $report->exit_code() );
		}
	}
}
