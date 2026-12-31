<?php
/**
 * IP address ranges (CIDR prefixes), IPv4 and IPv6.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * The same limits as splitPrefix() in ipLists.ts of GenReady: a prefix is not
 * wider than /8 (IPv4) or /16 (IPv6), and IPv4 written as IPv6 is no prefix.
 * One wrong entry such as 0.0.0.0/0 would confirm every visitor who names a bot.
 * One difference, on purpose: PHP also refuses an IPv6 prefix that starts with 0000 (all of
 * ::/16, for example ::1/128), while the TypeScript code accepts a few of them. No bot list
 * holds such a prefix, and the strict rule keeps IPv4 written as IPv6 out for good.
 * Plain PHP only: the recorder runs before WordPress has loaded its functions.
 * The address of a visitor lives in memory during the check only.
 */
final class IpRanges {
	/** The first 12 bytes of an IPv4 address written as IPv6 (::ffff:a.b.c.d). */
	const MAPPED = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

	/** Shortest prefix length that is believed, by address length in bytes. */
	const MIN_LENGTH = array(
		4  => 8,
		16 => 16,
	);

	/**
	 * Shortest length in a list that was downloaded. The widest ranges of December 2026 are /16 (a bot) and /13
	 * (Cloudflare) for IPv4, and /56 (a bot) and /29 (Cloudflare) for IPv6. The limits leave some room above them.
	 */
	const MIN_DOWNLOAD_LENGTH = array(
		4  => 12,
		16 => 24,
	);

	/**
	 * Whether a prefix of a download is wider than we believe. Looks at the text only, because each prefix of a
	 * stored copy comes here: "0.0.0.0/0" is too wide, and a text that is no prefix is a case for valid().
	 *
	 * @param mixed $prefix Prefix.
	 */
	public static function is_too_wide( $prefix ): bool {
		return is_string( $prefix ) && 1 === preg_match( '~/(\d{1,3})$~D', trim( $prefix ), $found )
			&& self::MIN_DOWNLOAD_LENGTH[ false === strpos( $prefix, ':' ) ? 4 : 16 ] > (int) $found[1];
	}

	/**
	 * Whether a prefix is good: "address/length" or one address. A length is 1 to 3
	 * digits, not above 32 (IPv4) or 128 (IPv6) and not below the limit above.
	 *
	 * @param mixed $prefix Prefix.
	 */
	public static function valid( $prefix ): bool {
		return null !== self::parse_prefix( $prefix );
	}

	/**
	 * The parts of a prefix, for IpIndex.
	 *
	 * @param mixed $prefix Prefix.
	 * @return array|null address (bytes) and length (bits), or null for a prefix that is not valid().
	 */
	public static function parts( $prefix ): ?array {
		return self::parse_prefix( $prefix );
	}

	/**
	 * Whether the address is in one of the prefixes. A bad prefix is skipped. An IPv4
	 * address written as IPv6 counts as the IPv4 address.
	 *
	 * @param array  $prefixes Prefixes.
	 * @param string $ip       Address.
	 */
	public static function contains( array $prefixes, string $ip ): bool {
		$address = self::binary( $ip );
		if ( '' === $address ) {
			return false;
		}
		foreach ( $prefixes as $prefix ) {
			$parsed = self::parse_prefix( $prefix );
			if ( null !== $parsed && strlen( $parsed['address'] ) === strlen( $address ) && self::matches( $parsed, $address ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The address as bytes.
	 *
	 * @param mixed $ip Address text.
	 * @return string 4 bytes (IPv4, also when written as IPv6), 16 bytes (IPv6), or '' when it is no address.
	 */
	public static function binary( $ip ): string {
		$raw = self::raw( is_string( $ip ) ? trim( $ip, " \t\r\n" ) : '' );
		if ( 16 === strlen( $raw ) && 0 === strncmp( $raw, self::MAPPED, 12 ) ) {
			return substr( $raw, 12 );
		}
		return $raw;
	}

	/**
	 * The address in its short form.
	 *
	 * @param mixed $ip Address text.
	 * @return string Address, IPv4 for an IPv4 address written as IPv6, or '' when it is no address.
	 */
	public static function canonical( $ip ): string {
		$binary = self::binary( $ip );
		return '' === $binary ? '' : (string) inet_ntop( $binary );
	}

	/**
	 * The bytes of an address, with no change. filter_var() checks the text first,
	 * because inet_pton() warns about a bad one.
	 *
	 * @param string $ip Address text.
	 * @return string 4 or 16 bytes, or ''.
	 */
	private static function raw( string $ip ): string {
		if ( '' === $ip || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		$bytes = inet_pton( $ip );
		return false === $bytes ? '' : $bytes;
	}

	/**
	 * The parts of a prefix.
	 *
	 * @param mixed $prefix Prefix text.
	 * @return array|null address (bytes) and length (bits), or null for a prefix that is bad, too wide or IPv4 written as IPv6.
	 */
	private static function parse_prefix( $prefix ): ?array {
		if ( ! is_string( $prefix ) ) {
			return null;
		}
		$parts   = explode( '/', trim( $prefix ), 3 );
		$address = self::raw( $parts[0] );
		if ( count( $parts ) > 2 || '' === $address ) {
			return null;
		}
		$max = 8 * strlen( $address );
		if ( 1 === count( $parts ) ) {
			$length = $max;
		} elseif ( 1 === preg_match( '/^\d{1,3}$/D', $parts[1] ) ) {
			$length = (int) $parts[1];
		} else {
			return null;
		}
		if ( $length > $max || $length < self::MIN_LENGTH[ strlen( $address ) ] ) {
			return null;
		}
		if ( 16 === strlen( $address ) && 0 === strncmp( $address, "\0\0", 2 ) ) {
			return null;
		}
		return array(
			'address' => $address,
			'length'  => $length,
		);
	}

	/**
	 * Whether the first bits of the address equal the prefix.
	 *
	 * @param array  $prefix  Result of parse_prefix().
	 * @param string $address Address bytes of the same length.
	 */
	private static function matches( array $prefix, string $address ): bool {
		$whole = $prefix['length'] >> 3;
		$rest  = $prefix['length'] & 7;
		if ( 0 !== strncmp( $prefix['address'], $address, $whole ) ) {
			return false;
		}
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
		return ( ord( $prefix['address'][ $whole ] ) & $mask ) === ( ord( $address[ $whole ] ) & $mask );
	}
}
