<?php
/**
 * What a bulk run did, file by file.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * Collects the outcome for each file as a bulk run works through them, then says what happened.
 */
class Batch_Report {

	public const IMPORTED         = 'imported';
	public const NOT_IMPORTED     = 'not_imported';
	public const ALREADY_IMPORTED = 'already_imported';
	public const IN_PROGRESS      = 'in_progress';
	public const SKIPPED          = 'skipped';
	public const FAILED           = 'failed';
	public const RATE_LIMITED     = 'rate_limited';
	public const WOULD_IMPORT     = 'would_import';

	// What reconcile says about a file, alongside the ones above.
	public const APPLIED         = 'applied';
	public const ALREADY_APPLIED = 'already_applied';
	public const STILL_WORKING   = 'still_working';
	public const NOT_FOUND       = 'not_found';
	public const WOULD_CHECK     = 'would_check';
	public const NEVER_SENT      = 'never_sent';
	public const BADGE_RESTORED  = 'badge_restored';

	/**
	 * The same word as the per-file outcome on purpose: the run stops at the first rate-limited file,
	 * so the two always go together. Nothing depends on them being equal.
	 */
	public const STOP_RATE_LIMITED      = self::RATE_LIMITED;
	public const STOP_TOO_MANY_FAILURES = 'too_many_failures';

	/**
	 * What each outcome is called in the summary, in the order they are listed.
	 */
	private const LABELS = array(
		self::IMPORTED         => 'Imported (result found)',
		self::NOT_IMPORTED     => 'No finished result yet',
		self::ALREADY_IMPORTED => 'Already imported',
		self::IN_PROGRESS      => 'Already in progress',
		self::SKIPPED          => 'Skipped (not a PDF, in the trash, or handled elsewhere)',
		self::FAILED           => 'Failed',
		self::RATE_LIMITED     => 'Rate limited',
		self::WOULD_IMPORT     => 'Would import',
		self::APPLIED          => 'Result applied',
		self::ALREADY_APPLIED  => 'Already applied',
		self::STILL_WORKING    => 'Pipeline still working',
		self::NOT_FOUND        => 'Pipeline has no record of the file',
		self::WOULD_CHECK      => 'Would check',
		self::NEVER_SENT       => 'Never sent to the pipeline',
		self::BADGE_RESTORED   => 'Badge restored from an applied result',
	);

	/**
	 * What to say for each reason the run stopped early.
	 */
	private const STOP_MESSAGES = array(
		self::STOP_RATE_LIMITED      => 'Stopped early: the pipeline\'s rate limit was reached.',
		self::STOP_TOO_MANY_FAILURES => 'Stopped early: too many files failed in a row.',
	);

	/**
	 * The outcome for each file, keyed by attachment ID, in the order they were handled.
	 *
	 * @var array<int, string>
	 */
	private array $outcomes = array();

	/**
	 * Why the run stopped before the end of the list, or null if it did not.
	 *
	 * @var string|null
	 */
	private ?string $stopped_because = null;

	/**
	 * Records what happened to one file.
	 *
	 * @param int    $attachment_id The attachment.
	 * @param string $outcome       One of the outcome constants.
	 * @return void
	 */
	public function add( int $attachment_id, string $outcome ): void {
		$this->outcomes[ $attachment_id ] = $outcome;
	}

	/**
	 * Records that the run stopped before the end of the list.
	 *
	 * @param string $reason A STOP_ constant.
	 * @return void
	 */
	public function stop( string $reason ): void {
		$this->stopped_because = $reason;
	}

	/**
	 * What happened to each file.
	 *
	 * @return array<int, string> Outcomes keyed by attachment ID, in the order handled.
	 */
	public function outcomes(): array {
		return $this->outcomes;
	}

	/**
	 * How many files had an outcome.
	 *
	 * @param string $outcome One of the outcome constants.
	 * @return int
	 */
	public function count( string $outcome ): int {
		return count( array_keys( $this->outcomes, $outcome, true ) );
	}

	/**
	 * How many files were handled, whatever happened to them.
	 *
	 * @return int
	 */
	public function total(): int {
		return count( $this->outcomes );
	}

	/**
	 * Why the run stopped early.
	 *
	 * @return string|null A STOP_ constant, or null if it reached the end of the list.
	 */
	public function stopped_because(): ?string {
		return $this->stopped_because;
	}

	/**
	 * The ID to pass as after_id to carry on from where this run got to.
	 *
	 * A rate-limited file was not dealt with, so it does not count: the next run must start at it.
	 *
	 * @return int|null Null if no file was dealt with.
	 */
	public function resume_after_id(): ?int {
		$last = null;

		foreach ( $this->outcomes as $attachment_id => $outcome ) {
			if ( self::RATE_LIMITED === $outcome ) {
				break;
			}

			$last = $attachment_id;
		}

		return $last;
	}

	/**
	 * Zero for a clean run, one if any file failed or the run stopped early.
	 *
	 * @return int
	 */
	public function exit_code(): int {
		return $this->count( self::FAILED ) > 0 || null !== $this->stopped_because ? 1 : 0;
	}

	/**
	 * A short account of the run, one line each, for a person to read.
	 *
	 * @return string[]
	 */
	public function summary_lines(): array {
		$total = $this->total();
		$lines = array( sprintf( 'Looked at %d %s.', $total, 1 === $total ? 'file' : 'files' ) );

		foreach ( self::LABELS as $outcome => $label ) {
			$count = $this->count( $outcome );
			if ( $count > 0 ) {
				$lines[] = sprintf( '%s: %d', $label, $count );
			}
		}

		if ( null === $this->stopped_because ) {
			return $lines;
		}

		$lines[] = self::STOP_MESSAGES[ $this->stopped_because ] ?? sprintf( 'Stopped early (%s).', $this->stopped_because );

		$resume  = $this->resume_after_id();
		$lines[] = null === $resume
			? 'Nothing was dealt with before it stopped. Run it again with the same arguments.'
			: sprintf( 'To carry on, use --after-id=%d.', $resume );

		return $lines;
	}
}
