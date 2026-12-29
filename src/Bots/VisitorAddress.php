<?php
/**
 * The address of the visitor behind a proxy.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * A visitor can write any header, so a header counts only when the request comes
 * from a proxy of the site: a private or local address, or an address of Cloudflare.
 * Plain PHP only: the recorder runs before WordPress has loaded its functions.
 * The address exists in memory during the check only.
 *
 * Limit: when the direct address is private, the proxy in front must write X-Forwarded-For
 * itself. If it passes on a header that the visitor wrote, the visitor can choose the address
 * that this class returns. Behind an unknown public proxy the answer is the address of that
 * proxy, which is on no list of a bot.
 */
final class VisitorAddress {
	/** Private, local, shared (carrier grade NAT) and link local IPv4 ranges. Multicast and above (224.0.0.0 and up) is checked by the first byte, because IpRanges refuses a prefix shorter than /8. */
	const PRIVATE_V4 = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.168.0.0/16',
	);

	/**
	 * The address that Cloudflare gives to every program on Cloudflare Workers that visits a site of another owner
	 * (developers.cloudflare.com/fundamentals/reference/http-headers). It is in the ranges of Cloudflare, but in a log it
	 * is a visitor: many monitors and scanners run there. A site that is itself behind a Worker of another zone has this
	 * address for all its visitors. No log can tell the two cases apart, and the second one is rare.
	 */
	const WORKERS = '2a06:98c0:3600::103';

	/**
	 * The address of the visitor.
	 *
	 * 1. REMOTE_ADDR is the start.
	 * 2. A private or local address is a proxy: take the last public address of X-Forwarded-For.
	 * 3. An address of Cloudflare is a proxy too: take CF-Connecting-IP.
	 * Any other header is ignored. See the limit in the comment of the class.
	 *
	 * @param array $server     The values of $_SERVER.
	 * @param array $cloudflare The published ranges of Cloudflare.
	 * @return string The address, or '' when it is unknown.
	 */
	public static function find( array $server, array $cloudflare ): string {
		$address = IpRanges::canonical( self::text( $server, 'REMOTE_ADDR' ) );
		if ( self::is_private( $address ) ) {
			$address = self::last_public( self::text( $server, 'HTTP_X_FORWARDED_FOR' ) );
		}
		if ( '' !== $address && IpRanges::contains( $cloudflare, $address ) ) {
			$address = IpRanges::canonical( self::text( $server, 'HTTP_CF_CONNECTING_IP' ) );
			if ( self::is_proxy( $address, $cloudflare ) ) {
				return '';
			}
		}
		return $address;
	}

	/**
	 * Whether an address is no visitor but a proxy: private, local or Cloudflare.
	 *
	 * @param string $ip         Address.
	 * @param array  $cloudflare The published ranges of Cloudflare.
	 */
	public static function is_proxy( string $ip, array $cloudflare ): bool {
		return self::is_private( $ip ) || IpRanges::contains( $cloudflare, $ip );
	}

	/**
	 * Whether an address is private, local, shared, link local, multicast or not an address
	 * that a visitor has (IPv6 ::/16 holds ::1 and ::). Not an address at all gives false.
	 *
	 * @param string $ip Address.
	 */
	private static function is_private( string $ip ): bool {
		$bytes = IpRanges::binary( $ip );
		if ( 4 === strlen( $bytes ) ) {
			return ord( $bytes[0] ) >= 224 || IpRanges::contains( self::PRIVATE_V4, $ip ); // 224.0.0.0/3: multicast, reserved, broadcast.
		}
		if ( 16 !== strlen( $bytes ) ) {
			return false;
		}
		$first  = ord( $bytes[0] );
		$second = ord( $bytes[1] );
		return ( 0 === $first && 0 === $second )   // ::/16.
			|| ( 0xFC === ( $first & 0xFE ) )      // fc00::/7, unique local.
			|| ( 0xFE === $first && 0 !== ( $second & 0x80 ) ) // fe80::/9, link local and site local.
			|| 0xFF === $first;                    // ff00::/8, multicast.
	}

	/**
	 * The last address of a X-Forwarded-For value that is not private. A proxy adds the
	 * address that it saw at the end, so the end is the part that the visitor cannot write.
	 *
	 * @param string $header Header value.
	 * @return string Address, or ''.
	 */
	private static function last_public( string $header ): string {
		$items = array_reverse( explode( ',', $header ) );
		foreach ( $items as $item ) {
			$ip = IpRanges::canonical( self::without_port( trim( $item ) ) );
			if ( '' !== $ip && ! self::is_private( $ip ) ) {
				return $ip;
			}
		}
		return '';
	}

	/**
	 * Remove a port: "1.2.3.4:80", "[::1]:80" and "[::1]". A bare IPv6 address has no port.
	 *
	 * @param string $item Address with or without a port.
	 */
	private static function without_port( string $item ): string {
		if ( 0 === strpos( $item, '[' ) ) {
			$end = strpos( $item, ']' );
			return false === $end ? $item : substr( $item, 1, $end - 1 );
		}
		if ( 1 === substr_count( $item, ':' ) ) {
			return explode( ':', $item, 2 )[0];
		}
		return $item;
	}

	/**
	 * A value of the server array, as text.
	 *
	 * @param array  $server Values.
	 * @param string $key    Key.
	 * @return string The value, or '' when it is missing or no string.
	 */
	private static function text( array $server, string $key ): string {
		return isset( $server[ $key ] ) && is_string( $server[ $key ] ) ? $server[ $key ] : '';
	}
}
