<?php
/**
 * Waits for the pipeline to start before a bulk command sends it anything.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * The pipeline switches off when idle, and starting it can take longer than one request is allowed
 * to. So a bulk command asks its ping page until it answers, rather than failing its first files.
 */
class Pipeline_Wake {

	public const NO_ANSWER_MESSAGE = 'The pipeline did not answer. Nothing was sent. Check ADA_REMEDIATION_API_BASE_URL, or try again in a few minutes.';

	// Both copy PingView in dice-document-pipeline-api (api/views.py); change them together.
	private const PING_PATH = '/ping/';

	private const PING_ANSWER = 'pong!';

	private const PING_TIMEOUT_SECONDS = 15;

	private const PAUSE_SECONDS = 5;

	private const GIVE_UP_AFTER_SECONDS = 120;

	/**
	 * Gets the ping page and returns the raw HTTP response.
	 *
	 * @var callable
	 */
	private $ping;

	/**
	 * Waits for a number of seconds.
	 *
	 * @var callable
	 */
	private $sleep;

	/**
	 * Returns the current Unix time.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Each argument defaults to the real thing.
	 *
	 * @param callable|null $ping  Takes nothing, returns the ping page's response.
	 * @param callable|null $sleep Takes a number of seconds.
	 * @param callable|null $clock Takes nothing, returns the Unix time.
	 */
	public function __construct( ?callable $ping = null, ?callable $sleep = null, ?callable $clock = null ) {
		$this->ping  = $ping ?? static function () {
			return Client::authenticated_get(
				Client::url( self::PING_PATH ),
				array( 'timeout' => self::PING_TIMEOUT_SECONDS )
			);
		};
		$this->sleep = $sleep ?? static function ( int $seconds ): void {
			sleep( $seconds );
		};
		$this->clock = $clock ?? 'time';
	}

	/**
	 * Pings until the pipeline answers or too long has passed.
	 *
	 * @return bool True once it has answered.
	 */
	public function wake(): bool {
		$give_up_at = ( $this->clock )() + self::GIVE_UP_AFTER_SECONDS;

		while ( true ) {
			$response = ( $this->ping )();

			// The body is checked too, so a wrong address that answers 200 does not count.
			if ( ! is_wp_error( $response ) && self::PING_ANSWER === trim( (string) wp_remote_retrieve_body( $response ) ) ) {
				return true;
			}

			if ( ( $this->clock )() >= $give_up_at ) {
				return false;
			}

			( $this->sleep )( self::PAUSE_SECONDS );
		}
	}
}
