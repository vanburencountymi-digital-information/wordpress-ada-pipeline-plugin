<?php
/**
 * The pipeline's job statuses.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * One definition of the values the pipeline sends as a job's status.
 *
 * Copies JobStatus in dice-document-pipeline-api (remediation/models.py); change them together.
 */
class Job_Status {

	public const QUEUED       = 'queued';
	public const RUNNING      = 'running';
	public const COMPLIANT    = 'compliant';
	public const NONCOMPLIANT = 'noncompliant';
	public const ERROR        = 'error';
	public const SKIPPED      = 'skipped';

	public const UNFINISHED = array( self::QUEUED, self::RUNNING );

	public const FINISHED = array( self::COMPLIANT, self::NONCOMPLIANT, self::ERROR, self::SKIPPED );
}
