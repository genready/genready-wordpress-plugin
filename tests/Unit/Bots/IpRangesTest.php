<?php
namespace GenReady\Tests\Unit\Bots;

use GenReady\Bots\IpRanges;
use PHPUnit\Framework\TestCase;

class IpRangesTest extends TestCase {
	public function test_contains(): void {
		$this->assertTrue( IpRanges::contains( array( '66.249.64.0/19' ), '66.249.66.1' ) );
		$this->assertFalse( IpRanges::contains( array( '66.249.64.0/19' ), '66.249.96.1' ) );
		$this->assertTrue( IpRanges::contains( array( '192.0.2.7' ), '192.0.2.7' ), 'No length: one address.' );
		$this->assertFalse( IpRanges::contains( array( '192.0.2.7' ), '192.0.2.8' ) );
		$this->assertTrue( IpRanges::contains( array( '192.0.2.0/24' ), '::ffff:192.0.2.9' ) );
		$this->assertTrue( IpRanges::contains( array( '192.0.2.0/24' ), '::ffff:c000:209' ) );
		$this->assertTrue( IpRanges::contains( array( '2001:db8::/32' ), '2001:db8::1' ) );
		$this->assertFalse( IpRanges::contains( array( '2001:db8::/32' ), '2001:db9::1' ) );
		$this->assertTrue( IpRanges::contains( array( '2001:db8::/33' ), '2001:db8:7fff::1' ) );
		$this->assertFalse( IpRanges::contains( array( '2001:db8::/33' ), '2001:db8:8000::1' ) );
		$this->assertTrue( IpRanges::contains( array( '10.0.0.0/10' ), '10.63.255.255' ) );
		$this->assertFalse( IpRanges::contains( array( '10.0.0.0/10' ), '10.64.0.0' ) );
		$this->assertTrue( IpRanges::contains( array( '8.8.8.8/8' ), '8.255.0.1' ), 'Host bits in the prefix do not count.' );
		$this->assertTrue( IpRanges::contains( array( '1.1.1.0/24', ' 66.249.64.0/19 ' ), ' 66.249.66.1 ' ) );
		$this->assertFalse( IpRanges::contains( array( '192.0.2.0/24' ), '2001:db8::1' ), 'Other family.' );
		$this->assertFalse( IpRanges::contains( array(), '192.0.2.1' ) );
	}

	public function test_a_bad_address_is_in_no_range(): void {
		foreach ( array( 'abc', '', '192.0.2', '192.0.2.256', '192.0.2.1/24', '01.2.3.4', 'fe80::1%eth0', "192.0.2.1\n<x>" ) as $ip ) {
			$this->assertFalse( IpRanges::contains( array( '192.0.2.0/24', '0.0.0.0/8', '2001:db8::/32' ), $ip ), $ip );
		}
	}

	public function test_bad_prefixes(): void {
		foreach ( array( '0.0.0.0/0', '10.0.0.0/7', '::/0', '2001::/15', '::ffff:0:0/96', '192.0.2.0/33', 'x', '', '192.0.2.0/', '192.0.2.0/-1', '192.0.2.0/24/1', '192.0.2.0/ 24', '192.0.2.0/2e1', '2001:db8::/129', '::1/128', '::ffff:192.0.2.0/120' ) as $bad ) {
			$this->assertFalse( IpRanges::valid( $bad ), $bad );
			$this->assertFalse( IpRanges::contains( array( $bad ), '192.0.2.1' ), $bad );
		}
		$this->assertFalse( IpRanges::contains( array( '::ffff:0:0/96' ), '192.0.2.1' ) );
		$this->assertFalse( IpRanges::contains( array( '::/16' ), '::1' ) );
	}

	public function test_good_prefixes(): void {
		foreach ( array( '10.0.0.0/8', '66.249.64.0/19', '192.0.2.7', '192.0.2.7/32', '2001::/16', '2001:db8::/32', '2001:db8::1', '2001:db8::1/128', ' 66.249.64.0/19 ' ) as $good ) {
			$this->assertTrue( IpRanges::valid( $good ), $good );
		}
	}

	public function test_a_value_that_is_no_prefix_is_skipped(): void {
		$this->assertFalse( IpRanges::contains( array( null, 5, array( '192.0.2.0/24' ), false ), '192.0.2.1' ) );
		$this->assertTrue( IpRanges::contains( array( null, '192.0.2.0/24' ), '192.0.2.1' ) );
	}

	public function test_binary_and_canonical(): void {
		$this->assertSame( "\xC0\x00\x02\x01", IpRanges::binary( '192.0.2.1' ) );
		$this->assertSame( "\xC0\x00\x02\x01", IpRanges::binary( '::ffff:192.0.2.1' ) );
		$this->assertSame( 16, strlen( IpRanges::binary( '2001:db8::1' ) ) );
		$this->assertSame( '', IpRanges::binary( 'nope' ) );
		$this->assertSame( '192.0.2.1', IpRanges::canonical( '::FFFF:192.0.2.1' ) );
		$this->assertSame( '2001:db8::1', IpRanges::canonical( '2001:0DB8:0:0:0:0:0:1' ) );
		$this->assertSame( '', IpRanges::canonical( 'nope' ) );
	}
}
