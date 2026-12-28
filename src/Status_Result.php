<?php
/**
 * What the pipeline's status lookup said.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * Turns the status endpoint's HTTP response into one of a few answers, so callers need not know
 * how it is spelled on the wire.
 */
class Status_Result {

	public const FINISHED     = 'finished';
	public const WORKING      = 'working';
	public const NOT_FOUND    = 'not_found';
	public const RATE_LIMITED = 'rate_limited';
	public const FAILED       = 'failed';

	/**
	 * One of the constants above.
	 *
	 * @var string
	 */
	private string $state;

	/**
	 * The finished job, or an empty array.
	 *
	 * @var array
	 */
	private array $job;

	/**
	 * Use from_response().
	 *
	 * @param string $state One of the constants above.
	 * @param array  $job   The finished job, or an empty array.
	 */
	private function __construct( string $state, array $job = array() ) {
		$this->state = $state;
		$this->job   = $job;
	}

	/**
	 * Reads a response from the status endpoint.
	 *
	 * @param array|\WP_Error $response What wp_remote_get() returned.
	 * @return self
	 */
	public static function from_response( $response ): self {
		if ( is_wp_error( $response ) ) {
			return new self( self::FAILED );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( Client::HTTP_NOT_FOUND === $code ) {
			return new self( self::NOT_FOUND );
		}

		if ( Client::HTTP_TOO_MANY_REQUESTS === $code ) {
			return new self( self::RATE_LIMITED );
		}

		$job = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! Client::is_success_status( $code ) || ! is_array( $job ) || empty( $job['id'] ) ) {
			return new self( self::FAILED );
		}

		$status = $job['status'] ?? '';

		if ( in_array( $status, Job_Status::UNFINISHED, true ) ) {
			return new self( self::WORKING );
		}

		if ( ! in_array( $status, Job_Status::FINISHED, true ) ) {
			return new self( self::FAILED );
		}

		// The endpoint calls the job's id "id"; everything that applies a result knows it as the
		// webhook spells it.
		$job['remediation_id'] = (string) $job['id'];
		unset( $job['id'] );

		return new self( self::FINISHED, $job );
	}

	/**
	 * Which answer this is.
	 *
	 * @return string One of the constants above.
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * The finished job, shaped like a webhook's payload.
	 *
	 * @return array Empty unless the state is FINISHED.
	 */
	public function job(): array {
		return $this->job;
	}
}
