<?php
/**
 * The AI bots that the plugin knows, and the rules that read a visit.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * The same bots, order and rules as shared/aiBots.ts of GenReady, written again
 * in PHP. A shared file of cases (tests/fixtures/ai-bot-cases.json) proves that
 * both give the same result. It uses plain PHP only: the recorder runs before
 * WordPress has loaded its functions.
 */
final class Catalog {
	/**
	 * Id (the user agent token) => label, group and the id of the published address
	 * list that proves the bot (null: the operator publishes none). No token is a
	 * part of another one. A user agent with two tokens is the bot that comes first.
	 */
	const BOTS = array(
		'ChatGPT-User'       => array(
			'label' => 'ChatGPT',
			'group' => 'answers',
			'list'  => 'chatgpt-user',
		),
		'Claude-User'        => array(
			'label' => 'Claude',
			'group' => 'answers',
			'list'  => 'anthropic',
		),
		'Perplexity-User'    => array(
			'label' => 'Perplexity',
			'group' => 'answers',
			'list'  => 'perplexity-user',
		),
		'DuckAssistBot'      => array(
			'label' => 'DuckAssist',
			'group' => 'answers',
			'list'  => 'duckassistbot',
		),
		'MistralAI-User'     => array(
			'label' => 'Mistral',
			'group' => 'answers',
			'list'  => 'mistralai-user',
		),
		'OAI-SearchBot'      => array(
			'label' => 'OpenAI',
			'group' => 'search',
			'list'  => 'oai-searchbot',
		),
		'Claude-SearchBot'   => array(
			'label' => 'Claude',
			'group' => 'search',
			'list'  => 'anthropic',
		),
		'PerplexityBot'      => array(
			'label' => 'Perplexity',
			'group' => 'search',
			'list'  => 'perplexitybot',
		),
		'Applebot'           => array(
			'label' => 'Apple',
			'group' => 'search',
			'list'  => 'applebot',
		),
		'GPTBot'             => array(
			'label' => 'GPTBot',
			'group' => 'training',
			'list'  => 'gptbot',
		),
		'ClaudeBot'          => array(
			'label' => 'ClaudeBot',
			'group' => 'training',
			'list'  => 'anthropic',
		),
		'CCBot'              => array(
			'label' => 'Common Crawl',
			'group' => 'training',
			'list'  => 'ccbot',
		),
		'meta-externalagent' => array(
			'label' => 'Meta',
			'group' => 'training',
			'list'  => null,
		),
		'Amazonbot'          => array(
			'label' => 'Amazon',
			'group' => 'training',
			'list'  => 'amazonbot',
		),
		'Bytespider'         => array(
			'label' => 'ByteDance',
			'group' => 'training',
			'list'  => null,
		),
		'Googlebot'          => array(
			'label' => 'Googlebot',
			'group' => 'engines',
			'list'  => 'googlebot',
		),
		'bingbot'            => array(
			'label' => 'Bingbot',
			'group' => 'engines',
			'list'  => 'bingbot',
		),
	);

	/**
	 * Id => the real user agent text of the bot (the same texts as userAgents in
	 * tests/fixtures/ai-bot-cases.json). The .htaccess check tests the patterns of
	 * the server rules against them. A test proves both are equal.
	 */
	const USER_AGENTS = array(
		'ChatGPT-User'       => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot',
		'Claude-User'        => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Claude-User/1.0; +claude-user@anthropic.com)',
		'Perplexity-User'    => 'Mozilla/5.0 (compatible; Perplexity-User/1.0; +https://perplexity.ai/perplexity-user)',
		'DuckAssistBot'      => 'DuckAssistBot/1.2; (+http://duckduckgo.com/duckassistbot.html)',
		'MistralAI-User'     => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; MistralAI-User/1.0; +https://docs.mistral.ai/robots)',
		'OAI-SearchBot'      => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36; compatible; OAI-SearchBot/1.4; +https://openai.com/searchbot',
		'Claude-SearchBot'   => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Claude-SearchBot/1.0; +searchbot@anthropic.com)',
		'PerplexityBot'      => 'Mozilla/5.0 (compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)',
		'Applebot'           => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15 (Applebot/0.1; +http://www.apple.com/go/applebot)',
		'GPTBot'             => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.4; +https://openai.com/gptbot',
		'ClaudeBot'          => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)',
		'CCBot'              => 'CCBot/2.0 (https://commoncrawl.org/faq/)',
		'meta-externalagent' => 'meta-externalagent/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)',
		'Amazonbot'          => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Amazonbot/0.1) Chrome/W.X.Y.Z Safari/537.36',
		'Bytespider'         => 'Mozilla/5.0 (compatible; Bytespider; spider-feedback@bytedance.com) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/70.0.0.0 Safari/537.36',
		'Googlebot'          => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
		'bingbot'            => 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
	);

	/** Content kinds that stand for a page. 'empty' is the word of Cloudflare for no body. */
	const PAGE_KINDS = array( 'html', 'txt', 'empty', '' );

	/** A path that ends like this is no page. */
	const MEDIA_PATH = '/\.(?:png|jpe?g|gif|webp|avif|svg|ico|bmp|css|js|mjs|woff2?|ttf|otf|eot|mp3|wav|ogg|mp4|webm|mov|map|zip|gz|tar|rar|7z)$/D';

	/** Statuses that mean the site refused the bot. */
	const REFUSED_STATUSES = array( 401, 403, 429, 451 );

	/**
	 * The bot whose token is in the user agent.
	 *
	 * @param string $user_agent User agent.
	 * @return string Bot id, or '' when it is no known bot.
	 */
	public static function match_bot( string $user_agent ): string {
		foreach ( array_keys( self::BOTS ) as $id ) {
			if ( false !== stripos( $user_agent, $id ) ) {
				return $id;
			}
		}
		return '';
	}

	/**
	 * The kind of a Content-Type header value: the part before the first ';'.
	 *
	 * @param string $content_type Header value.
	 * @return string 'html', 'txt', 'other', or '' when the value is empty.
	 */
	public static function kind( string $content_type ): string {
		$type = strtolower( trim( explode( ';', $content_type, 2 )[0] ) );
		if ( '' === $type ) {
			return '';
		}
		if ( 'text/html' === $type ) {
			return 'html';
		}
		return 'text/plain' === $type ? 'txt' : 'other';
	}

	/**
	 * What a request of a bot means for the site owner.
	 *
	 * @param int    $status HTTP status of the answer.
	 * @param string $kind   Result of kind().
	 * @param string $path   Path of the request, with or without a query.
	 * @return string 'read', 'refused', 'not_found', 'server_error', or '' when the
	 *                request is no visit to a page (media, scripts, redirects,
	 *                Cloudflare paths, a robots.txt that is not refused).
	 */
	public static function outcome( int $status, string $kind, string $path ): string {
		$path = strtolower( preg_split( '/[?#]/', $path, 2 )[0] );
		if ( 0 === strpos( $path, '/cdn-cgi/' ) || 1 === preg_match( self::MEDIA_PATH, $path ) ) {
			return '';
		}
		if ( ! in_array( $kind, self::PAGE_KINDS, true ) ) {
			return '';
		}
		$refused = in_array( $status, self::REFUSED_STATUSES, true );
		if ( '/robots.txt' === $path ) {
			return $refused ? 'refused' : '';
		}
		if ( 200 === $status ) {
			return 'html' === $kind ? 'read' : '';
		}
		if ( 304 === $status ) {
			return 'read';
		}
		if ( $refused ) {
			return 'refused';
		}
		if ( 404 === $status || 410 === $status ) {
			return 'not_found';
		}
		return $status >= 500 && $status <= 599 ? 'server_error' : '';
	}

	/**
	 * The bots that one address list proves.
	 *
	 * @param string $list_id List id.
	 * @return string[] Bot ids, in catalog order.
	 */
	public static function bots_of_list( string $list_id ): array {
		if ( '' === $list_id ) {
			return array();
		}
		$ids = array();
		foreach ( self::BOTS as $id => $bot ) {
			if ( $list_id === $bot['list'] ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}
}
