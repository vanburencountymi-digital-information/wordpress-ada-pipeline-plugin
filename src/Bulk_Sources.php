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
 * Work comes in batches, in a fixed order. A source must return IDs from lowest to highest, each
 * once, and only IDs above `$args['after_id']` when that is set. It must put them in order before it
 * applies `$args['limit']`, so "the first ten" is the same ten every time. The next batch is then
 * `after_id` = the last ID of this one. This class checks the order and throws if a source breaks
 * it, and cuts the list to the limit even if a source ignores it.
 *
 * A source that cannot read its list must throw \RuntimeException with a message, not return an
 * empty list. A bulk command prints the message and stops.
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
	 * The argument that starts a batch after an ID: the source returns only IDs above it. It is how
	 * the next batch picks up where the last one ended, and how a later run can name the same batch
	 * again.
	 */
	public const ARG_AFTER_ID = 'after_id';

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
	 * The same arguments give the same IDs, in ascending order, for as long as the underlying list
	 * does not change. A batch is named by ARG_AFTER_ID and ARG_LIMIT, so it can be asked for again.
	 *
	 * @param string $name The source's name.
	 * @param array  $args The arguments for the source. ARG_LIMIT caps how many come back and
	 *                     ARG_AFTER_ID starts after an ID; the source gets both as whole numbers,
	 *                     and the other arguments as they were given.
	 * @return int[] Positive whole numbers, ascending, each once, all above ARG_AFTER_ID.
	 * @throws \UnexpectedValueException If the source returns something other than a list of
	 *                                   ascending positive whole numbers above ARG_AFTER_ID. It
	 *                                   throws \InvalidArgumentException if the source is not
	 *                                   registered, the limit is not a whole number of 1 or more, or
	 *                                   after_id is not a whole number of 0 or more. A source that
	 *                                   cannot read its list throws \RuntimeException, which passes
	 *                                   through.
	 */
	public static function attachment_ids( string $name, array $args = array() ): array {
		$source = self::source_named( $name );
		$limit  = self::limit_from( $args );
		$after  = self::after_id_from( $args );

		if ( null !== $limit ) {
			$args[ self::ARG_LIMIT ] = $limit;
		}
		if ( null !== $after ) {
			$args[ self::ARG_AFTER_ID ] = $after;
		}

		$returned = $source( $args );
		if ( ! is_array( $returned ) ) {
			throw new \UnexpectedValueException( esc_html( sprintf( 'The bulk source "%s" did not return a list.', $name ) ) );
		}

		return self::validated_ids( $name, $returned, $limit, $after );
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
	 * What a source returned, checked against the rules above and cut to the limit.
	 *
	 * @param string   $name     The source's name, for the error message.
	 * @param array    $returned What the source returned.
	 * @param int|null $limit    The most to keep, or null for all.
	 * @param int|null $after    Every ID must be above this, or null for no floor.
	 * @return int[]
	 * @throws \UnexpectedValueException If anything in it is not a positive whole number, is not
	 *                                   above $after, or is not above the one before it.
	 */
	private static function validated_ids( string $name, array $returned, ?int $limit, ?int $after ): array {
		$ids      = array();
		$previous = null;

		foreach ( $returned as $value ) {
			$id = Whole_Number::positive_from( $value );
			if ( null === $id ) {
				throw new \UnexpectedValueException( esc_html( sprintf( 'The bulk source "%s" returned something that is not an attachment ID.', $name ) ) );
			}
			if ( null !== $after && $id <= $after ) {
				throw new \UnexpectedValueException( esc_html( sprintf( 'The bulk source "%s" returned ID %d, which is not after the after_id.', $name, $id ) ) );
			}
			// Strictly above the last one, so a repeat is refused too, and so the same batch comes
			// back each time.
			if ( null !== $previous && $id <= $previous ) {
				throw new \UnexpectedValueException( esc_html( sprintf( 'The bulk source "%s" must return IDs in ascending order, each once (ID %d came after %d).', $name, $id, $previous ) ) );
			}

			$ids[]    = $id;
			$previous = $id;
			// Stops here on purpose: only the batch that is returned is checked. Don't "fix" this by
			// checking the whole list, which could be every attachment on the site.
			if ( null !== $limit && count( $ids ) >= $limit ) {
				break;
			}
		}

		return $ids;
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
	 * The ID to start after.
	 *
	 * @param array $args The arguments.
	 * @return int|null Null when none was asked for. 0 means from the start.
	 * @throws \InvalidArgumentException If it is not a whole number of 0 or more.
	 */
	private static function after_id_from( array $args ): ?int {
		if ( ! array_key_exists( self::ARG_AFTER_ID, $args ) ) {
			return null;
		}

		$after = Whole_Number::from( $args[ self::ARG_AFTER_ID ] );
		if ( null === $after ) {
			throw new \InvalidArgumentException( 'The after_id must be a whole number of 0 or more.' );
		}

		return $after;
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
