<?php
/**
 * A look-up table for many lists of address prefixes.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * Gives the same answer as a scan of the lists in their order with IpRanges::contains(), and needs
 * one hash look-up for each prefix length that exists (about 20), not one comparison for each
 * prefix (about 1,900). Only the tab of the owner uses it. The recorder does not: it asks one
 * list with IpRanges::contains(), and this file is loaded by the autoloader, never by start.php.
 */
final class IpIndex {
	/**
	 * Build the table. Do it once.
	 *
	 * @param array[] $lists List id => prefixes. The order of the ids is the order of the answers.
	 *                       A prefix that is not valid is skipped, as contains() does.
	 * @return array The table.
	 */
	public static function build( array $lists ): array {
		$ids    = array_keys( $lists );
		$tables = array();
		foreach ( $ids as $order => $id ) {
			foreach ( is_array( $lists[ $id ] ) ? $lists[ $id ] : array() as $prefix ) {
				$parts = IpRanges::parts( $prefix );
				if ( null === $parts ) {
					continue;
				}
				$key = self::masked( $parts['address'], $parts['length'] );
				$at  = &$tables[ strlen( $parts['address'] ) ][ $parts['length'] ];
				if ( ! isset( $at[ $key ] ) ) {
					$at[ $key ] = $order; // The lists come in order: the first one stays.
				}
				unset( $at );
			}
		}
		return array(
			'ids'    => $ids,
			'tables' => $tables,
		);
	}

	/**
	 * The first list that holds the address.
	 *
	 * @param array  $table Result of build().
	 * @param string $ip    Address. IPv4 written as IPv6 counts as IPv4.
	 * @return string|int|null The id of the list, or null when no list holds it or it is no address.
	 */
	public static function find( array $table, string $ip ) {
		$address = IpRanges::binary( $ip );
		$best    = null;
		foreach ( '' === $address ? array() : ( $table['tables'][ strlen( $address ) ] ?? array() ) as $length => $keys ) {
			$order = $keys[ self::masked( $address, $length ) ] ?? null;
			if ( null !== $order && ( null === $best || $order < $best ) ) {
				$best = $order;
			}
		}
		return null === $best ? null : $table['ids'][ $best ];
	}

	/**
	 * The first bits of an address as bytes: the whole bytes, and the next byte with the other bits cleared.
	 *
	 * @param string $address Address bytes.
	 * @param int    $length  Number of bits.
	 */
	private static function masked( string $address, int $length ): string {
		$whole = $length >> 3;
		$rest  = $length & 7;
		$bytes = substr( $address, 0, $whole );
		return 0 === $rest ? $bytes : $bytes . chr( ord( $address[ $whole ] ) & ( ( 0xFF << ( 8 - $rest ) ) & 0xFF ) );
	}
}
