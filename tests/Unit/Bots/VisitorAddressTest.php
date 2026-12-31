<?php
namespace GenReady\Tests\Unit\Bots;

use GenReady\Bots\VisitorAddress;
use PHPUnit\Framework\TestCase;

class VisitorAddressTest extends TestCase {
	const CLOUDFLARE = array( '173.245.48.0/20', '2400:cb00::/32' );

	/**
	 * @dataProvider cases
	 */
	public function test_find( array $server, string $expected ): void {
		$this->assertSame( $expected, VisitorAddress::find( $server, self::CLOUDFLARE ) );
	}

	public function cases(): array {
		return array(
			'direct visitor ignores a header'      => array( array( 'REMOTE_ADDR' => '66.249.66.1', 'HTTP_X_FORWARDED_FOR' => '8.8.8.8' ), '66.249.66.1' ),
			'local proxy, last public address'     => array( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1, 66.249.66.1, 10.0.0.2' ), '66.249.66.1' ),
			'Cloudflare directly'                  => array( array( 'REMOTE_ADDR' => '173.245.48.5', 'HTTP_CF_CONNECTING_IP' => '66.249.66.1' ), '66.249.66.1' ),
			'local proxy behind Cloudflare'        => array( array( 'REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '173.245.48.5', 'HTTP_CF_CONNECTING_IP' => '66.249.66.1' ), '66.249.66.1' ),
			'a false header'                       => array( array( 'REMOTE_ADDR' => '8.8.8.8', 'HTTP_CF_CONNECTING_IP' => '66.249.66.1' ), '8.8.8.8' ),
			'a port'                               => array( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '66.249.66.1:4711' ), '66.249.66.1' ),
			'garbage'                              => array( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => 'unknown, <script>' ), '' ),
			'nothing'                              => array( array(), '' ),
			'local proxy without header'           => array( array( 'REMOTE_ADDR' => '127.0.0.1' ), '' ),
			'bad direct address'                   => array( array( 'REMOTE_ADDR' => 'nope', 'HTTP_X_FORWARDED_FOR' => '66.249.66.1' ), '' ),
			'Cloudflare without its header'        => array( array( 'REMOTE_ADDR' => '173.245.48.5' ), '' ),
			'Cloudflare with a private header'     => array( array( 'REMOTE_ADDR' => '173.245.48.5', 'HTTP_CF_CONNECTING_IP' => '10.0.0.9' ), '' ),
			'Cloudflare with its own address'      => array( array( 'REMOTE_ADDR' => '173.245.48.5', 'HTTP_CF_CONNECTING_IP' => '173.245.48.6' ), '' ),
			'Cloudflare IPv6, visitor IPv6'        => array( array( 'REMOTE_ADDR' => '2400:cb00::1', 'HTTP_CF_CONNECTING_IP' => '2001:4860:4801:10::1' ), '2001:4860:4801:10::1' ),
			'the other proxy header is ignored'    => array( array( 'REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_REAL_IP' => '66.249.66.1', 'HTTP_CLIENT_IP' => '66.249.66.1' ), '' ),
			'Cloudflare header, public unknown proxy' => array( array( 'REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '8.8.8.8', 'HTTP_CF_CONNECTING_IP' => '66.249.66.1' ), '8.8.8.8' ),
			'IPv6 port in brackets'                => array( array( 'REMOTE_ADDR' => '::1', 'HTTP_X_FORWARDED_FOR' => '[2001:4860:4801:10::1]:443' ), '2001:4860:4801:10::1' ),
			'IPv6 in brackets, no port'            => array( array( 'REMOTE_ADDR' => '::1', 'HTTP_X_FORWARDED_FOR' => '[2001:4860:4801:10::1]' ), '2001:4860:4801:10::1' ),
			'IPv6 without port'                    => array( array( 'REMOTE_ADDR' => 'fd00::5', 'HTTP_X_FORWARDED_FOR' => '2001:4860:4801:10::1' ), '2001:4860:4801:10::1' ),
			'IPv4 written as IPv6, direct'         => array( array( 'REMOTE_ADDR' => '::ffff:66.249.66.1' ), '66.249.66.1' ),
			'IPv4 written as IPv6, local proxy'    => array( array( 'REMOTE_ADDR' => '::ffff:127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '66.249.66.1' ), '66.249.66.1' ),
			'IPv4 written as IPv6, in the header'  => array( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '::ffff:66.249.66.1' ), '66.249.66.1' ),
			'IPv4 written as IPv6, private header' => array( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '66.249.66.1, ::ffff:10.0.0.3' ), '66.249.66.1' ),
			'shared space is a proxy'              => array( array( 'REMOTE_ADDR' => '100.64.0.7', 'HTTP_X_FORWARDED_FOR' => '66.249.66.1' ), '66.249.66.1' ),
			'unique local is a proxy'              => array( array( 'REMOTE_ADDR' => 'fc00::1', 'HTTP_X_FORWARDED_FOR' => '66.249.66.1' ), '66.249.66.1' ),
			'link local is a proxy'                => array( array( 'REMOTE_ADDR' => 'fe80::1', 'HTTP_X_FORWARDED_FOR' => '66.249.66.1' ), '66.249.66.1' ),
			'multicast is no visitor'              => array( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '66.249.66.1, 239.1.1.1' ), '66.249.66.1' ),
			'broadcast is no visitor'              => array( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '66.249.66.1, 255.255.255.255' ), '66.249.66.1' ),
			'a value that is no string'            => array( array( 'REMOTE_ADDR' => array( '66.249.66.1' ) ), '' ),
			'a header that is no string'           => array( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => array( '66.249.66.1' ) ), '' ),
			'null values'                          => array( array( 'REMOTE_ADDR' => null, 'HTTP_X_FORWARDED_FOR' => null ), '' ),
			'integer value'                        => array( array( 'REMOTE_ADDR' => 5 ), '' ),
		);
	}

	public function test_a_cloudflare_list_with_bad_entries_does_not_fail(): void {
		$server = array( 'REMOTE_ADDR' => '66.249.66.1' );
		$this->assertSame( '66.249.66.1', VisitorAddress::find( $server, array( null, 'x', '0.0.0.0/0', array() ) ) );
	}

	/**
	 * @dataProvider proxies
	 */
	public function test_is_proxy( string $ip, bool $expected ): void {
		$this->assertSame( $expected, VisitorAddress::is_proxy( $ip, self::CLOUDFLARE ), $ip );
	}

	public function proxies(): array {
		return array(
			array( '10.1.2.3', true ),
			array( '172.16.0.1', true ),
			array( '172.31.255.255', true ),
			array( '172.15.255.255', false ),
			array( '172.32.0.1', false ),
			array( '192.168.1.1', true ),
			array( '127.0.0.1', true ),
			array( '169.254.1.1', true ),
			array( '0.0.0.0', true ),
			array( '100.64.0.0', true ),
			array( '100.127.255.255', true ),
			array( '100.63.255.255', false ),
			array( '100.128.0.0', false ),
			array( '::1', true ),
			array( '::', true ),
			array( 'fc00::1', true ),
			array( 'fdff::1', true ),
			array( 'fe00::1', false ),
			array( 'fe80::1', true ),
			array( 'febf::1', true ),
			array( '::ffff:10.0.0.1', true ),
			array( '::ffff:127.0.0.1', true ),
			array( '::ffff:8.8.8.8', false ),
			array( '223.255.255.255', false ),
			array( '224.0.0.1', true ),
			array( '239.1.1.1', true ),
			array( '240.0.0.1', true ),
			array( '255.255.255.255', true ),
			array( '::ffff:239.1.1.1', true ),
			array( '173.245.48.5', true ),
			array( '2400:cb00::7', true ),
			array( '8.8.8.8', false ),
			array( '66.249.66.1', false ),
			array( '2001:4860:4801:10::1', false ),
			array( 'nope', false ),
			array( '', false ),
		);
	}
}
