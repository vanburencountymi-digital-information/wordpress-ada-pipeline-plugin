<?php
/**
 * Reads what the Advanced Media Offloader plugin records about a file it moved to a bucket.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * The one place this plugin knows how that offloader stores things. It only reads postmeta, so it
 * works (and finds nothing) on a site without the offloader.
 */
class Media_Offloader_Adapter {

	private const META_OFFLOADED = 'advmo_offloaded';

	/**
	 * The file's folder in the bucket, with a trailing slash, or empty for the top of the bucket.
	 */
	private const META_PATH = 'advmo_path';

	private const META_ATTACHED_FILE = '_wp_attached_file';

	/**
	 * Where an attachment's file sits in the bucket.
	 *
	 * Built the way the offloader builds it when it uploads: the recorded folder, then the file's
	 * name unchanged. (Its delete code lowercases the folder; that is not the key it uploaded to.)
	 *
	 * @param int $attachment_id The attachment.
	 * @return string|null The key, or null if the file is not in a bucket or has no file recorded.
	 */
	public static function bucket_key( int $attachment_id ): ?string {
		if ( ! get_post_meta( $attachment_id, self::META_OFFLOADED, true ) ) {
			return null;
		}

		$file = (string) get_post_meta( $attachment_id, self::META_ATTACHED_FILE, true );
		if ( '' === $file ) {
			return null;
		}

		$folder = (string) get_post_meta( $attachment_id, self::META_PATH, true );

		return ltrim( $folder . wp_basename( $file ), '/' );
	}
}
