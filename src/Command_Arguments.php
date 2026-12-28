<?php
/**
 * Reads the flags the bulk commands share.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * Checks raw WP-CLI flag values without touching WP-CLI.
 */
class Command_Arguments {

	/**
	 * A whole number from a flag.
	 *
	 * @param mixed  $value      The raw value.
	 * @param string $flag       The flag's name, for the message.
	 * @param bool   $allow_zero Whether 0 is a valid value.
	 * @return int
	 * @throws \InvalidArgumentException If it is not a whole number, or is 0 and 0 is not allowed.
	 */
	public static function number( $value, string $flag, bool $allow_zero ): int {
		$number = $allow_zero ? Whole_Number::from( $value ) : Whole_Number::positive_from( $value );

		if ( null === $number ) {
			self::refuse( sprintf( '%s must be a whole number of %d or more.', $flag, $allow_zero ? 0 : 1 ) );
		}

		return $number;
	}

	/**
	 * A whole-number flag that may be left out.
	 *
	 * @param array    $assoc_args The --flags.
	 * @param string   $name       The flag's name, without the dashes.
	 * @param int|null $fallback   What to return when it is not given.
	 * @param bool     $allow_zero Whether 0 is a valid value.
	 * @return int|null
	 * @throws \InvalidArgumentException If it is given and is not a valid number.
	 */
	public static function optional_number( array $assoc_args, string $name, ?int $fallback, bool $allow_zero ): ?int {
		return array_key_exists( $name, $assoc_args ) ? self::number( $assoc_args[ $name ], '--' . $name, $allow_zero ) : $fallback;
	}

	/**
	 * The IDs from a comma-separated list, in the order given, each once.
	 *
	 * @param mixed $value The raw value.
	 * @return int[]
	 * @throws \InvalidArgumentException If it is empty or has anything that is not an attachment ID.
	 */
	public static function ids( $value ): array {
		$ids = array();

		foreach ( explode( ',', is_string( $value ) ? $value : '' ) as $part ) {
			$id = Whole_Number::positive_from( trim( $part ) );
			if ( null === $id ) {
				self::refuse( '--ids must be a comma-separated list of attachment IDs, each a whole number of 1 or more.' );
			}

			$ids[ $id ] = $id;
		}

		return array_values( $ids );
	}

	/**
	 * Throws with a message that is safe to print.
	 *
	 * @param string $message What is wrong.
	 * @return void
	 * @throws \InvalidArgumentException Always.
	 */
	public static function refuse( string $message ): void {
		// Escaped for WordPress's output-escaping lint; the text is only ever printed to a terminal.
		throw new \InvalidArgumentException( esc_html( $message ) );
	}
}
