<?php
/**
 * Fetches the results of jobs that never reached WordPress.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * For each file still waiting (or marked failed), asks the pipeline where its latest job stands and
 * applies a finished result, the same way the webhook would. It starts no jobs.
 *
 * It does not choose the files and does not talk to a terminal (see Reconcile_Command).
 */
class Reconciler {

	/**
	 * Seconds between lookups when none is asked for. A lookup and its download are two requests,
	 * and the pipeline allows 120 a minute from one address.
	 */
	public const DEFAULT_SLEEP_SECONDS = 1;

	/**
	 * The outcome for each answer that leaves the file as it is.
	 */
	private const OUTCOMES = array(
		Status_Result::WORKING      => Batch_Report::STILL_WORKING,
		Status_Result::NOT_FOUND    => Batch_Report::NOT_FOUND,
		Status_Result::RATE_LIMITED => Batch_Report::RATE_LIMITED,
		Status_Result::FAILED       => Batch_Report::FAILED,
	);

	/**
	 * Takes a content hash, returns a Status_Result.
	 *
	 * @var callable
	 */
	private $lookup;

	/**
	 * Takes an attachment ID, returns the SHA-256 of its file or null.
	 *
	 * @var callable
	 */
	private $hash_of;

	/**
	 * Waits for a number of seconds.
	 *
	 * @var callable
	 */
	private $sleep;

	/**
	 * Fires the result hooks for an attachment.
	 *
	 * @var callable
	 */
	private $run_hooks;

	/**
	 * Each argument defaults to the real thing.
	 *
	 * @param callable|null $lookup    Takes a content hash, returns a Status_Result.
	 * @param callable|null $hash_of   Takes an attachment ID, returns its file's hash or null.
	 * @param callable|null $sleep     Takes a number of seconds.
	 * @param callable|null $run_hooks Takes an attachment ID and the result array.
	 */
	public function __construct( ?callable $lookup = null, ?callable $hash_of = null, ?callable $sleep = null, ?callable $run_hooks = null ) {
		$this->lookup  = $lookup ?? array( Client::class, 'document_status' );
		$this->hash_of = $hash_of ?? array( Client::class, 'content_hash' );
		$this->sleep   = $sleep ?? static function ( int $seconds ): void {
			sleep( $seconds );
		};
		// Now, not on WP-Cron: nobody is waiting on an HTTP answer, and the file is then really done
		// when it is reported.
		$this->run_hooks = $run_hooks ?? array( Webhook::class, 'run_result_hooks_now' );
	}

	/**
	 * Handles each file in turn.
	 *
	 * Stops at once on a rate limit, and after $max_failures lookups in a row fail.
	 *
	 * @param int[]         $ids           The attachments, in the order to handle them.
	 * @param bool          $dry_run       Say which files would be looked up, without doing it.
	 * @param int           $sleep_seconds Seconds to wait between lookups. 0 for none.
	 * @param int           $max_failures  Stop after this many failures in a row.
	 * @param callable|null $progress      Called with the ID and outcome after each file.
	 * @return Batch_Report
	 */
	public function run( array $ids, bool $dry_run = false, int $sleep_seconds = self::DEFAULT_SLEEP_SECONDS, int $max_failures = Bulk_Loop::DEFAULT_MAX_FAILURES, ?callable $progress = null ): Batch_Report {
		return Bulk_Loop::run(
			$ids,
			static function ( int $attachment_id ) use ( $dry_run ): ?string {
				$outcome = self::outcome_without_lookup( $attachment_id );

				if ( null === $outcome && $dry_run ) {
					return Batch_Report::WOULD_CHECK;
				}

				return $outcome;
			},
			function ( int $attachment_id ): string {
				return $this->reconcile( $attachment_id );
			},
			$this->sleep,
			$sleep_seconds,
			$max_failures,
			$progress
		);
	}

	/**
	 * What to say about a file there is no point, or no safety, in looking up.
	 *
	 * @param int $attachment_id The attachment.
	 * @return string|null An outcome, or null if the file should be looked up.
	 */
	private static function outcome_without_lookup( int $attachment_id ): ?string {
		// The list of waiting files leaves trashed ones out; --ids can still name one.
		if ( ! Plugin::is_pdf( $attachment_id ) || 'trash' === get_post_status( $attachment_id ) ) {
			return Batch_Report::SKIPPED;
		}

		$badge = Submission_State_Service::current_badge( $attachment_id );

		if ( Submission_State_Service::is_result_badge( $badge ) ) {
			return Batch_Report::ALREADY_APPLIED;
		}

		// Never sent, so there is nothing to fetch.
		if ( '' === $badge ) {
			return Batch_Report::NEVER_SENT;
		}

		// An adapter's own badge is its business.
		if ( ! in_array( $badge, Submission_State_Service::UNFINISHED_BADGES, true ) ) {
			return Batch_Report::SKIPPED;
		}

		if ( Submission_State_Service::is_claimed( $attachment_id ) ) {
			return Batch_Report::IN_PROGRESS;
		}

		// A queued or retrying file that is still due to be sent must be left to be sent: applying an
		// older result now would cancel that submit.
		if ( Submission_State_Service::is_waiting_to_send( $attachment_id ) ) {
			return Batch_Report::IN_PROGRESS;
		}

		return null;
	}

	/**
	 * Looks one file up and applies its result if there is a new one.
	 *
	 * @param int $attachment_id The attachment.
	 * @return string An outcome.
	 */
	private function reconcile( int $attachment_id ): string {
		// Taken before the file is hashed, which can mean downloading it: a submit that starts and
		// finishes during that must show as a change.
		$id_before    = Submission_State_Service::remediation_id( $attachment_id );
		$content_hash = $this->content_hash_to_look_up( $attachment_id );

		if ( null === $content_hash ) {
			return Batch_Report::FAILED;
		}

		$answer = ( $this->lookup )( $content_hash );

		if ( Status_Result::FINISHED !== $answer->state() ) {
			return self::OUTCOMES[ $answer->state() ];
		}

		// The lookup can take a while, and WordPress has cached the file's fields from before it.
		Submission_State_Service::forget_cached_state( $attachment_id );

		// Everything checked before the lookup is checked again: the file may since have got a result,
		// been queued to be sent, or been sent.
		$outcome = self::outcome_without_lookup( $attachment_id );

		if ( null !== $outcome ) {
			return $outcome;
		}

		// A submit that started and finished meanwhile shows only as a new job id.
		if ( Submission_State_Service::remediation_id( $attachment_id ) !== $id_before ) {
			return Batch_Report::IN_PROGRESS;
		}

		return $this->apply( $attachment_id, $content_hash, $answer->job() );
	}

	/**
	 * The hash to ask the pipeline about.
	 *
	 * A pending file has a job out for the contents that were sent, so the stored hash is the right
	 * one. Anything else may have been changed since, or never stored a hash, so the file is read.
	 *
	 * @param int $attachment_id The attachment.
	 * @return string|null Null if the file could not be read.
	 */
	private function content_hash_to_look_up( int $attachment_id ): ?string {
		if ( Submission_State_Service::BADGE_PENDING === Submission_State_Service::current_badge( $attachment_id ) ) {
			$stored = Submission_State_Service::stored_content_hash( $attachment_id );

			if ( '' !== $stored ) {
				return $stored;
			}
		}

		return ( $this->hash_of )( $attachment_id );
	}

	/**
	 * Applies a finished job to a file, unless it already was.
	 *
	 * @param int    $attachment_id The attachment.
	 * @param string $content_hash  The hash it was found by.
	 * @param array  $job           The status endpoint's answer.
	 * @return string An outcome.
	 */
	private function apply( int $attachment_id, string $content_hash, array $job ): string {
		$remediation_id = $job['remediation_id'];
		// The left side of the union wins: the file is recorded under the hash it was found by.
		$job_for_file = array( 'document_id' => $content_hash ) + $job;

		if ( Submission_State_Service::applied_remediation_id( $attachment_id ) === $remediation_id ) {
			// The result is in place, but a later submit may have written over its badge.
			return Webhook::restore_badge( $attachment_id, $job_for_file ) ? Batch_Report::BADGE_RESTORED : Batch_Report::ALREADY_APPLIED;
		}

		// The file may never have learned this job's id (its submit's answer was lost).
		Submission_State_Service::record_submission( $attachment_id, $remediation_id, $content_hash, (string) ( $job['pipeline_version'] ?? '' ) );

		$result = Webhook::apply_result( $attachment_id, $job_for_file );

		if ( null === $result ) {
			return Batch_Report::ALREADY_APPLIED;
		}

		( $this->run_hooks )( $attachment_id, $result );

		return Batch_Report::APPLIED;
	}
}
