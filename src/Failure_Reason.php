<?php
/**
 * Why a submit failed, in words for the log.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * The fixed reasons never carry the API token or anything from the file or the response body. A
 * transport error's text is passed on as WordPress gave it.
 */
class Failure_Reason {

	public const UNREADABLE_FILE = 'Could not read the file.';

	public const NO_JOB_ID = "The pipeline's reply had no job ID.";

	public const STILL_BUSY = 'The pipeline was still busy after the last retry.';

	public const RETRY_NOT_SCHEDULED = 'Could not schedule the next try.';

	public const UPLOAD_NOT_SCHEDULED = 'Could not schedule the upload to be sent.';

	/**
	 * The request got no answer.
	 *
	 * @param \WP_Error $error What WordPress said went wrong.
	 * @return string
	 */
	public static function unreachable( \WP_Error $error ): string {
		return 'Could not reach the pipeline: ' . $error->get_error_message();
	}

	/**
	 * The pipeline answered with a status that is not a success.
	 *
	 * @param int $status_code The HTTP status code.
	 * @return string
	 */
	public static function http_status( int $status_code ): string {
		return sprintf( 'The pipeline answered HTTP %d.', $status_code );
	}
}
