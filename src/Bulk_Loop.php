<?php
/**
 * The loop both bulk commands run.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * Goes through attachments one by one: pacing, progress and when to give up. What to do with a
 * file is passed in (see Batch_Runner and Reconciler).
 */
class Bulk_Loop {

	/**
	 * Failures in a row that stop a run, when no other number is asked for.
	 */
	public const DEFAULT_MAX_FAILURES = 5;

	/**
	 * Handles each file in turn.
	 *
	 * Stops at once on a rate limit (a retry belongs to a later run), and after $max_failures files
	 * in a row fail (so a pipeline that is down is not hammered).
	 *
	 * @param int[]         $ids             The attachments, in the order to handle them.
	 * @param callable      $without_request Takes an ID, returns the outcome if no request should be
	 *                                       made for it, or null.
	 * @param callable      $request         Takes an ID, makes the request and returns the outcome.
	 * @param callable      $sleep           Takes a number of seconds.
	 * @param int           $sleep_seconds   Seconds to wait between requests. 0 for none.
	 * @param int           $max_failures    Stop after this many failures in a row.
	 * @param callable|null $progress        Called with the ID and outcome after each file.
	 * @return Batch_Report
	 */
	public static function run( array $ids, callable $without_request, callable $request, callable $sleep, int $sleep_seconds, int $max_failures, ?callable $progress = null ): Batch_Report {
		$report    = new Batch_Report();
		$failures  = 0;
		$requested = false;

		foreach ( $ids as $attachment_id ) {
			$outcome = $without_request( $attachment_id );
			$sent    = null === $outcome;

			if ( $sent ) {
				if ( $requested && $sleep_seconds > 0 ) {
					$sleep( $sleep_seconds );
				}

				$outcome   = $request( $attachment_id );
				$requested = true;
			}

			$report->add( $attachment_id, $outcome );
			if ( null !== $progress ) {
				$progress( $attachment_id, $outcome );
			}

			if ( Batch_Report::RATE_LIMITED === $outcome ) {
				$report->stop( Batch_Report::STOP_RATE_LIMITED );
				break;
			}

			// Only files that were sent count: one that was passed over says nothing about the pipeline.
			if ( $sent ) {
				$failures = Batch_Report::FAILED === $outcome ? $failures + 1 : 0;
			}

			if ( $failures >= $max_failures ) {
				$report->stop( Batch_Report::STOP_TOO_MANY_FAILURES );
				break;
			}
		}

		return $report;
	}
}
