<?php
namespace GenReady\Tests\Unit;

/** A site scan as GET /api/v1/domains/:id/fix-plan returns it, the worst problem first, with hostile text. */
function fix_plan_fixture( array $extra = array() ): array {
	return array_merge(
		array(
			'domainId'       => 'd1',
			'siteAnalysisId' => '99999999-2222-3333-4444-555555555555',
			'blockedRun'     => null,
			'analyzedAt'     => '2026-12-28T10:00:00.000Z',
			'completedPages' => 42,
			'failedPages'    => 1,
			'generatedAt'    => '2026-12-28T10:00:05.000Z',
			'actions'        => array(
				array(
					'id'                => 'check-ai-access',
					'source'            => 'site_check',
					'title'             => 'Unblock AI search bots in robots.txt (3 pages)',
					'metric'            => 'AI Access Rules',
					'severity'          => 'critical',
					'impactTier'        => 'high',
					'category'          => 'crawlability',
					'affectedPageCount' => 3,
					'confidence'        => 'exact',
					'problem'           => 'robots.txt blocks OAI-SearchBot from parts of the site.',
					'fix'               => 'Remove or narrow the Disallow rules.',
					'verifyUrls'        => array(),
				),
				array(
					'id'                => 'issue-heading-structure',
					'source'            => 'issue',
					'title'             => 'Fix Heading Structure (~12 pages)',
					'metric'            => 'Heading Structure',
					'severity'          => 'high',
					'impactTier'        => 'medium',
					'category'          => 'content',
					'affectedPageCount' => 12,
					'confidence'        => 'medium',
					'problem'           => 'Headings skip a level <script>alert(1)</script>.',
					'fix'               => 'Use one <h1> <script>alert(1)</script>.',
					'verifyUrls'        => array( 'https://example.com/pricing/', 'https://example.com/category/news/' ),
				),
				array(
					'id'                => 'check-llms-txt-missing',
					'source'            => 'site_check',
					'title'             => 'Add an llms.txt file',
					'metric'            => 'LLMs.txt',
					'severity'          => 'medium',
					'impactTier'        => 'low',
					'category'          => 'discovery',
					'affectedPageCount' => 0,
					'confidence'        => 'exact',
					'problem'           => 'No llms.txt file.',
					'fix'               => 'Add a file.',
					'verifyUrls'        => array( 'https://example.com/llms.txt' ),
				),
			),
			'findings'       => array(),
		),
		$extra
	);
}
