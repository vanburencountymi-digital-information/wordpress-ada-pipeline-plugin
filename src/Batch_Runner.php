<?php
/**
 * Works through a list of attachments, asking the pipeline for the finished result of each.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * The sync: for each attachment, submit it with dedupe_only so the pipeline returns a finished
 * result if it has one and never starts a job.
 *
 * It does not choose the files (see Bulk_Sources) and does not talk to a terminal (see
 * Batch_Command). What it depends on is passed in, so a test needs no WordPress.
 */
class Batch_Runner {

	/**
	 * Seconds to wait between files that are sent, when none is asked for.
	 */
	public const DEFAULT_SLEEP_SECONDS = 0;

	/**
	 * Failures in a row that stop a run, when no other number is asked for.
	 */
	public const DEFAULT_MAX_FAILURES = 5;

	/**
	 * Sends one attachment and returns a Submit_Result. Called with the ID and a "still wanted"
	 * callback to run once the file's claim is held.
	 *
	 * @var callable
	 */
	private $submit;

	/**
	 * Returns an attachment's current badge.
	 *
	 * @var callable
	 */
	private $badge_of;

	/**
	 * Waits for a number of seconds.
	 *
	 * @var callable
	 */
	private $sleep;

	/**
	 * Says whether another submit is already working on an attachment.
	 *
	 * @var callable
	 */
	private $in_flight;

	/**
	 * Says whether an attachment is a PDF.
	 *
	 * @var callable
	 */
	private $is_pdf;

	/**
	 * Each argument defaults to the real thing.
	 *
	 * @param callable|null $submit    Takes an attachment ID and a "still wanted" callback, returns a
	 *                                 Submit_Result.
	 * @param callable|null $badge_of  Takes an attachment ID, returns its badge ('' for none).
	 * @param callable|null $sleep     Takes a number of seconds.
	 * @param callable|null $in_flight Takes an attachment ID, returns true if a submit is under way.
	 * @param callable|null $is_pdf    Takes an attachment ID, returns true if it is a PDF.
	 */
	public function __construct( ?callable $submit = null, ?callable $badge_of = null, ?callable $sleep = null, ?callable $in_flight = null, ?callable $is_pdf = null ) {
		$this->submit    = $submit ?? static function ( int $attachment_id, callable $still_wanted ): Submit_Result {
			return Client::submit_with_result( $attachment_id, array( Client::CONTEXT_DEDUPE_ONLY => true ), $still_wanted );
		};
		$this->badge_of  = $badge_of ?? array( Submission_State_Service::class, 'current_badge' );
		$this->sleep     = $sleep ?? static function ( int $seconds ): void {
			sleep( $seconds );
		};
		$this->in_flight = $in_flight ?? array( Submission_State_Service::class, 'is_in_flight' );
		$this->is_pdf    = $is_pdf ?? array( Plugin::class, 'is_pdf' );
	}

	/**
	 * Handles each file in turn.
	 *
	 * Stops at once on a rate limit (a retry belongs to a later run), and after $max_failures files
	 * in a row fail (so a pipeline that is down is not hammered).
	 *
	 * @param int[]         $ids           The attachments, in the order to handle them.
	 * @param bool          $dry_run       Say what would happen without sending anything.
	 * @param int           $sleep_seconds Seconds to wait between files that are sent. 0 for none.
	 * @param int           $max_failures  Stop after this many failures in a row.
	 * @param callable|null $progress      Called with the ID and outcome after each file.
	 * @return Batch_Report
	 */
	public function run( array $ids, bool $dry_run = false, int $sleep_seconds = self::DEFAULT_SLEEP_SECONDS, int $max_failures = self::DEFAULT_MAX_FAILURES, ?callable $progress = null ): Batch_Report {
		$report   = new Batch_Report();
		$failures = 0;
		$sent_one = false;

		foreach ( $ids as $attachment_id ) {
			$outcome = $this->outcome_without_sending( $attachment_id );
			$sent    = false;

			if ( null === $outcome && $dry_run ) {
				$outcome = Batch_Report::WOULD_IMPORT;
			}

			if ( null === $outcome ) {
				if ( $sent_one && $sleep_seconds > 0 ) {
					( $this->sleep )( $sleep_seconds );
				}

				$outcome  = self::outcome_of( ( $this->submit )( $attachment_id, $this->still_wanted( $attachment_id ) ) );
				$sent     = true;
				$sent_one = true;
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

	/**
	 * What to say about a file that should not be sent.
	 *
	 * This is a cheap look before the file is claimed. The check that counts is the one run inside
	 * the claim (see still_wanted()), because the file can change in between.
	 *
	 * @param int $attachment_id The attachment.
	 * @return string|null An outcome, or null if the file should be sent.
	 */
	private function outcome_without_sending( int $attachment_id ): ?string {
		if ( Submission_State_Service::is_result_badge( (string) ( $this->badge_of )( $attachment_id ) ) ) {
			return Batch_Report::ALREADY_IMPORTED;
		}

		if ( ( $this->in_flight )( $attachment_id ) ) {
			return Batch_Report::IN_PROGRESS;
		}

		// A submit refuses these. Said here too, so a dry run does not count one as importable.
		if ( ! ( $this->is_pdf )( $attachment_id ) ) {
			return Batch_Report::SKIPPED;
		}

		return null;
	}

	/**
	 * The check to run once the file's claim is held: has it got a result since it was looked at?
	 *
	 * It looks at the result badge only. It must not ask whether a submit is under way, because the
	 * caller's own claim is held by then and would always say yes. The claim itself already refuses
	 * a file with a pending job.
	 *
	 * @param int $attachment_id The attachment.
	 * @return callable Takes no arguments, returns false if the file should not be sent after all.
	 */
	private function still_wanted( int $attachment_id ): callable {
		return function () use ( $attachment_id ): bool {
			return ! Submission_State_Service::is_result_badge( (string) ( $this->badge_of )( $attachment_id ) );
		};
	}

	/**
	 * The report outcome for what the pipeline said.
	 *
	 * @param Submit_Result $result The result of sending one file.
	 * @return string An outcome constant.
	 */
	private static function outcome_of( Submit_Result $result ): string {
		if ( $result->is_submitted() ) {
			return Batch_Report::IMPORTED;
		}

		if ( $result->is_not_imported() ) {
			return Batch_Report::NOT_IMPORTED;
		}

		if ( $result->is_refused() ) {
			return Batch_Report::SKIPPED;
		}

		if ( $result->is_rate_limited() ) {
			return Batch_Report::RATE_LIMITED;
		}

		return Batch_Report::FAILED;
	}
}
