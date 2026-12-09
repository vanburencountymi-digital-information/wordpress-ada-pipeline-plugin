<?php
/**
 * The named lists of attachments that a bulk command can work through.
 *
 * @package AdaRemediationClient
 */

namespace AdaRemediationClient;

/**
 * Other plugins register a source, for example "documents", and a bulk command picks one by name.
 * This plugin has no source of its own, so with none registered a bulk command selects nothing.
 *
 * A source is a callable that takes an array of arguments and returns attachment IDs:
 *
 *     add_filter( 'ada_remediation_bulk_sources', function ( array $sources ): array {
 *         $sources['documents'] = function ( array $args ): array {
 *             // Return at most $args['limit'] IDs when it is set.
 *             return my_document_attachment_ids( $args );
 *         };
 *         return $sources;
 *     } );
 *
 * Work comes in batches: pass ARG_LIMIT to ask for at most that many. The source gets the limit so
 * it can ask its database for just that many, and this class also cuts the list to it, so a source
 * that ignores it still can't hand back more than was asked for.
 */
class Bulk_Sources {

	/**
	 * The filter other plugins use to register sources: name => callable.
	 */
	public const FILTER = 'ada_remediation_bulk_sources';

	/**
	 * The argument that caps how many IDs come back, as a positive whole number.
	 */
	public const ARG_LIMIT = 'limit';

	/**
	 * The names of the registered sources.
	 *
	 * @return string[] Empty when none is registered.
	 * @throws \InvalidArgumentException If something registered a source badly.
	 */
	public static function names(): array {
		return array_keys( self::registered_sources() );
	}

	/**
	 * The attachment IDs from one source.
	 *
	 * Not a cursor: asking twice with the same arguments gets the same IDs unless the source leaves
	 * out the ones already handled. A source should, and the command that uses this skips a file
	 * that already has a result.
	 *
	 * @param string $name The source's name.
	 * @param array  $args The arguments for the source. ARG_LIMIT caps how many come back; the source
	 *                     gets it as a whole number, and the other arguments as they were given.
	 * @return int[] Positive whole numbers, in the source's order, each once.
	 * @throws \UnexpectedValueException If the source returns something other than a list of
	 *                                   positive whole numbers. It throws \InvalidArgumentException
	 *                                   if the source is not registered or the limit is not a
	 *                                   positive whole number.
	 */
	public static function attachment_ids( string $name, array $args = array() ): array {
		$source = self::source_named( $name );
		$limit  = self::limit_from( $args );

		if ( null !== $limit ) {
			$args[ self::ARG_LIMIT ] = $limit;
		}

		$returned = $source( $args );
		if ( ! is_array( $returned ) ) {
			throw new \UnexpectedValueException( esc_html( sprintf( 'The bulk source "%s" did not return a list.', $name ) ) );
		}

		return self::clean_ids( $name, $returned, $limit );
	}

	/**
	 * One registered source.
	 *
	 * @param string $name The source's name.
	 * @return callable
	 * @throws \InvalidArgumentException If it is not registered.
	 */
	private static function source_named( string $name ): callable {
		$sources = self::registered_sources();

		if ( isset( $sources[ $name ] ) ) {
			return $sources[ $name ];
		}

		$message = array() === $sources
			? sprintf( 'No bulk source is registered, so there is no "%s".', $name )
			: sprintf( 'There is no bulk source "%s". The ones registered are: %s.', $name, implode( ', ', array_keys( $sources ) ) );

		// Escaped for WordPress's output-escaping lint; the text only has names in it.
		throw new \InvalidArgumentException( esc_html( $message ) );
	}

	/**
	 * What a source returned, checked, without repeats, and cut to the limit.
	 *
	 * @param string   $name     The source's name, for the error message.
	 * @param array    $returned What the source returned.
	 * @param int|null $limit    The most to keep, or null for all.
	 * @return int[]
	 * @throws \UnexpectedValueException If anything in it is not a positive whole number.
	 */
	private static function clean_ids( string $name, array $returned, ?int $limit ): array {
		$ids = array();

		foreach ( $returned as $value ) {
			$id = Whole_Number::positive_from( $value );
			if ( null === $id ) {
				throw new \UnexpectedValueException( esc_html( sprintf( 'The bulk source "%s" returned something that is not an attachment ID.', $name ) ) );
			}

			// Keyed by ID so a repeat neither appears twice nor counts toward the limit.
			$ids[ $id ] = $id;
			if ( null !== $limit && count( $ids ) >= $limit ) {
				break;
			}
		}

		return array_values( $ids );
	}

	/**
	 * The registered sources, checked.
	 *
	 * @return array<string, callable>
	 * @throws \InvalidArgumentException If the filter returns something that is not a map of names
	 *                                   to callables.
	 */
	private static function registered_sources(): array {
		$sources = apply_filters( self::FILTER, array() );

		if ( ! is_array( $sources ) ) {
			throw new \InvalidArgumentException( esc_html( sprintf( 'The %s filter must return an array.', self::FILTER ) ) );
		}

		foreach ( $sources as $name => $source ) {
			if ( ! is_string( $name ) || '' === $name || ! is_callable( $source ) ) {
				throw new \InvalidArgumentException( esc_html( sprintf( 'Each bulk source must be a callable under a non-empty name (see %s).', self::FILTER ) ) );
			}
		}

		return $sources;
	}

	/**
	 * The limit asked for.
	 *
	 * @param array $args The arguments.
	 * @return int|null Null when none was asked for.
	 * @throws \InvalidArgumentException If it is not a positive whole number.
	 */
	private static function limit_from( array $args ): ?int {
		if ( ! array_key_exists( self::ARG_LIMIT, $args ) ) {
			return null;
		}

		$limit = Whole_Number::positive_from( $args[ self::ARG_LIMIT ] );
		if ( null === $limit ) {
			throw new \InvalidArgumentException( 'The limit must be a whole number of 1 or more.' );
		}

		return $limit;
	}
}
