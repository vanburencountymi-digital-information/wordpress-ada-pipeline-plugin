<?php
/**
 * Makes the list of files that the local backfill processes.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * The manifest the pipeline's remediate_manifest_pdfs_local command reads (its ADR 0046): a CSV with no header and
 * the columns sequence, key, external_id, content_hash.
 *
 * The pipeline rejects the whole file over one bad or repeated key, so such a file is left out
 * here, with the reason.
 */
class Manifest_Builder {

	/**
	 * The longest file name the pipeline stores.
	 */
	private const MAX_FILENAME_LENGTH = 255;

	/**
	 * The longest key the pipeline stores.
	 */
	private const MAX_KEY_LENGTH = 500;

	/**
	 * Returns an attachment's bucket key, or null if it is not in a bucket.
	 *
	 * @var callable
	 */
	private $key_of;

	/**
	 * Returns the hash of an attachment's file, or null if it cannot be read.
	 *
	 * @var callable
	 */
	private $hash_of;

	/**
	 * Says whether an attachment is a PDF.
	 *
	 * @var callable
	 */
	private $is_pdf;

	/**
	 * Each argument takes an attachment ID and defaults to the real thing.
	 *
	 * @param callable|null $key_of  Returns the bucket key, or null.
	 * @param callable|null $hash_of Returns the file's SHA-256, or null.
	 * @param callable|null $is_pdf  Returns whether it is a PDF.
	 */
	public function __construct( ?callable $key_of = null, ?callable $hash_of = null, ?callable $is_pdf = null ) {
		$this->key_of  = $key_of ?? array( Media_Offloader_Adapter::class, 'bucket_key' );
		$this->hash_of = $hash_of ?? array( Client::class, 'content_hash' );
		$this->is_pdf  = $is_pdf ?? array( Plugin::class, 'is_pdf' );
	}

	/**
	 * The rows for these attachments, numbered from the lowest ID.
	 *
	 * A list too long for one request is built in batches: pass each batch the keys the earlier ones
	 * listed, and numbering carries on and a repeated key is still left out.
	 *
	 * @param int[]         $ids      The attachments.
	 * @param callable|null $progress Called with each ID and why it was left out (null if listed).
	 * @param array         $listed   Keys listed by earlier batches, each with the attachment that has it.
	 * @return array{rows: array<int, array{int, string, int, string}>, left_out: array<int, string>}
	 */
	public function build( array $ids, ?callable $progress = null, array $listed = array() ): array {
		sort( $ids );

		$rows     = array();
		$left_out = array();
		$id_of    = $listed; // Listed key => the attachment that has it.

		foreach ( $ids as $attachment_id ) {
			$file   = $this->check( $attachment_id, $id_of );
			$reason = $file['reason'] ?? null;

			if ( null === $reason ) {
				$id_of[ $file['key'] ] = $attachment_id;
				$rows[]                = array( count( $listed ) + count( $rows ) + 1, $file['key'], $attachment_id, $file['hash'] );
			} else {
				$left_out[ $attachment_id ] = $reason;
			}

			if ( null !== $progress ) {
				$progress( $attachment_id, $reason );
			}
		}

		return array(
			'rows'     => $rows,
			'left_out' => $left_out,
		);
	}

	/**
	 * What one file needs for its row, or why it cannot have one.
	 *
	 * @param int                $attachment_id The attachment.
	 * @param array<string, int> $id_of         The keys already listed, and which attachment has each.
	 * @return array{key: string, hash: string}|array{reason: string}
	 */
	private function check( int $attachment_id, array $id_of ): array {
		if ( ! ( $this->is_pdf )( $attachment_id ) ) {
			return array( 'reason' => 'not a PDF' );
		}

		$key = ( $this->key_of )( $attachment_id );
		if ( null === $key ) {
			return array( 'reason' => 'not in a bucket' );
		}
		if ( ! self::is_usable_key( $key ) ) {
			return array( 'reason' => 'its bucket key is one remediate_manifest_pdfs_local would refuse' );
		}
		if ( isset( $id_of[ $key ] ) ) {
			return array( 'reason' => sprintf( 'same bucket key as attachment %d', $id_of[ $key ] ) );
		}

		// Last, because it may mean downloading the file.
		$hash = ( $this->hash_of )( $attachment_id );
		if ( null === $hash ) {
			return array( 'reason' => 'could not be read' );
		}
		if ( hash( 'sha256', '' ) === $hash ) {
			return array( 'reason' => 'the file is empty' );
		}

		return array(
			'key'  => $key,
			'hash' => $hash,
		);
	}

	/**
	 * The rows with their parts named, for a caller that collects them a batch at a time.
	 *
	 * @param array $rows From build().
	 * @return array<int, array{key: string, id: int, line: string}> Each row's key, attachment and CSV line.
	 */
	public static function entries( array $rows ): array {
		return array_map(
			static fn ( array $row ): array => array(
				'key'  => $row[1],
				'id'   => $row[2],
				'line' => self::csv_line( $row ),
			),
			$rows
		);
	}

	/**
	 * Writes the rows as CSV.
	 *
	 * Not WP-CLI's CSV writer: that one may change a value to make it safe for a spreadsheet, and a
	 * key must arrive exactly as it is.
	 *
	 * @param resource $stream Where to write.
	 * @param array    $rows   From build().
	 * @return bool False if a row could not be written, so the manifest is incomplete.
	 */
	public static function write_csv( $stream, array $rows ): bool {
		foreach ( $rows as $row ) {
			$line = self::csv_line( $row );

			// A full disk can take part of a row and report how much, which is not a failure to
			// fwrite(). A row cut before its hash would be processed unchecked, so count the bytes.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- writes to the terminal, not to a file.
			if ( strlen( $line ) !== fwrite( $stream, $line ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * One row as a line of CSV.
	 *
	 * @param array $row The row's values.
	 * @return string The line, with its line break.
	 */
	private static function csv_line( array $row ): string {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- a buffer in memory, not a file.
		$buffer = fopen( 'php://memory', 'w+' );
		// No escape character, so a backslash is an ordinary character, as CSV readers expect.
		fputcsv( $buffer, $row, ',', '"', '' );
		rewind( $buffer );
		$line = (string) stream_get_contents( $buffer );
		fclose( $buffer );
		// phpcs:enable

		return $line;
	}

	/**
	 * Whether the pipeline accepts a key. Mirrors its rules (a safe relative path ending in .pdf,
	 * short enough to store); nothing links the two copies, so change both. The pipeline's are in
	 * backfill/serializers/manifest_row_serializer.py and backfill/adapters/base.py.
	 *
	 * @param string $key The bucket key.
	 * @return bool
	 */
	private static function is_usable_key( string $key ): bool {
		if ( mb_strlen( $key, 'UTF-8' ) > self::MAX_KEY_LENGTH ) {
			return false;
		}

		// preg_match() returns false, not 0, for text that is not UTF-8, so that is refused too.
		if ( 0 !== preg_match( '/[\p{Cc}\p{Zl}\p{Zp}\\\\]/u', $key ) ) {
			return false;
		}

		$parts = explode( '/', $key );
		if ( array() !== array_intersect( $parts, array( '', '.', '..' ) ) ) {
			return false;
		}

		$filename = (string) end( $parts );

		return '.pdf' === strtolower( substr( $filename, -4 ) ) && mb_strlen( $filename, 'UTF-8' ) <= self::MAX_FILENAME_LENGTH;
	}
}
