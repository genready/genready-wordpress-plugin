<?php
namespace GenReady\Tests\Unit\Bots;

use GenReady\Bots\Catalog;
use GenReady\Bots\Tally;
use PHPUnit\Framework\TestCase;

class CatalogTest extends TestCase {
	private function cases(): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/ai-bot-cases.json' ), true );
	}

	public function test_the_bots_equal_the_shipped_list_file(): void {
		$file     = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/data/bot-lists.json' ), true );
		$expected = array();
		foreach ( $file['bots'] as $bot ) {
			$expected[ $bot['id'] ] = array(
				'label' => $bot['label'],
				'group' => $bot['group'],
				'list'  => $bot['list'],
			);
		}
		$this->assertSame( $expected, Catalog::BOTS );
		$this->assertSame( array_keys( $expected ), array_keys( Catalog::BOTS ), 'The order matters.' );
		$this->assertCount( 17, Catalog::BOTS );
	}

	public function test_the_user_agent_texts_equal_the_cases_of_typescript(): void {
		$this->assertSame( $this->cases()['userAgents'], Catalog::USER_AGENTS );
		$this->assertSame( array_keys( Catalog::BOTS ), array_keys( Catalog::USER_AGENTS ), 'The order matters.' );
	}

	public function test_match_bot_gives_the_result_of_typescript_for_every_user_agent_case(): void {
		$cases = $this->cases();
		foreach ( $cases['userAgents'] as $id => $user_agent ) {
			$this->assertSame( $id, Catalog::match_bot( $user_agent ), $id );
		}
		foreach ( $cases['bots'] as $case ) {
			$this->assertSame( $case[1] ?? '', Catalog::match_bot( $case[0] ), $case[0] );
		}
	}

	public function test_match_bot_gives_the_first_bot_of_the_catalog_for_two_tokens(): void {
		$this->assertSame( 'ChatGPT-User', Catalog::match_bot( 'GPTBot ChatGPT-User' ) );
		$this->assertSame( '', Catalog::match_bot( '' ) );
	}

	public function test_outcome_gives_the_result_of_typescript_for_every_case(): void {
		foreach ( $this->cases()['outcomes'] as $case ) {
			$this->assertSame( $case[3] ?? '', Catalog::outcome( $case[0], $case[1], $case[2] ), (string) json_encode( $case ) );
		}
	}

	/**
	 * @dataProvider kinds
	 */
	public function test_kind( string $content_type, string $expected ): void {
		$this->assertSame( $expected, Catalog::kind( $content_type ) );
	}

	public function kinds(): array {
		return array(
			array( 'text/html; charset=UTF-8', 'html' ),
			array( 'TEXT/HTML', 'html' ),
			array( ' text/plain ;charset=utf-8', 'txt' ),
			array( 'application/json', 'other' ),
			array( 'text/css', 'other' ),
			array( 'image/png', 'other' ),
			array( '', '' ),
			array( '; charset=utf-8', '' ),
		);
	}

	public function test_outcome_for_the_kinds_of_a_page(): void {
		$this->assertSame( 'read', Catalog::outcome( 200, 'html', '/' ) );
		$this->assertSame( '', Catalog::outcome( 200, 'other', '/' ) );
		$this->assertSame( 'refused', Catalog::outcome( 403, 'txt', '/guide' ) );
		$this->assertSame( '', Catalog::outcome( 403, 'other', '/guide' ) );
		$this->assertSame( 'refused', Catalog::outcome( 429, '', '/guide' ) );
	}

	public function test_the_bots_that_an_address_on_a_list_can_be(): void {
		$this->assertSame( array( 'Claude-User', 'Claude-SearchBot', 'ClaudeBot' ), Tally::bots_of( 'anthropic' ) );
		$this->assertSame( array( 'GPTBot' ), Tally::bots_of( 'gptbot' ) );
		$this->assertSame( array( 'OAI-SearchBot', 'GPTBot' ), Tally::bots_of( 'oai-searchbot+gptbot' ) );
		foreach ( array( 'nope', '', '+', 'gptbot+oai-searchbot', 'gptbot+gptbot', 'gptbot+nope' ) as $lists ) {
			$this->assertSame( array(), Tally::bots_of( $lists ), $lists );
		}
	}
}
