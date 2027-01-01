import { test, expect, type Page } from '@playwright/test';
import { helper, login, openGenReady } from '../lib/helpers';

// The tab "Site issues" on a real WordPress (blueprints/issues.json). The site has a static home page "Welcome" and
// a page "Pricing". mu-plugins/genready-e2e-site-issues.php answers for GenReady, so no server is needed.

const problem = (page: Page, name: string) => page.locator('#genready-issues .genready-check', { has: page.getByText(name, { exact: true }) });

async function openPages(page: Page): Promise<void> {
	await login(page);
	await openGenReady(page, 'issues');
	await problem(page, 'Heading Structure').getByText('Pages', { exact: true }).click();
	await expect(problem(page, 'Heading Structure').getByRole('listitem')).toHaveCount(3);
}

test('the tab shows the last site scan, the worst problem first', async ({ page }) => {
	await login(page);
	await openGenReady(page, 'issues');
	const tab = page.locator('#genready-issues');
	await expect(tab).toContainText('3 pages scanned.');
	await expect(tab.locator('.genready-verdict')).toHaveText(['Critical', 'High', 'Medium']);
	await problem(page, 'Heading Structure').getByText('How to fix').click();
	await expect(tab.getByText('Fix of Heading Structure')).toBeVisible();
	await expect(problem(page, 'LLMs.txt')).toContainText('Whole site');
});

test('a page opens in the editor, an archive has no edit link', async ({ page, context }) => {
	await openPages(page);
	const list = problem(page, 'Heading Structure');
	await expect(list.getByRole('link', { name: 'Edit Home page' })).toBeVisible();
	await expect(list.getByRole('link', { name: '/category/uncategorized/', exact: true })).toBeVisible();
	await expect(list.getByRole('link', { name: 'Edit /category/uncategorized/' })).toHaveCount(0);
	const [editor] = await Promise.all([context.waitForEvent('page'), list.getByRole('link', { name: 'Edit /pricing/' }).click()]);
	await expect(editor).toHaveURL(/\/wp-admin\/post\.php\?post=\d+&action=edit/);
	await expect(editor).toHaveTitle(/Pricing/);
});

test('"Refresh" keeps the tab, and "Fix with one click" opens the card in the Overview', async ({ page }) => {
	await login(page);
	await openGenReady(page, 'issues');
	await Promise.all([page.waitForEvent('load'), page.getByRole('button', { name: 'Refresh' }).click()]);
	await expect(problem(page, 'Heading Structure')).toBeVisible();
	await problem(page, 'LLMs.txt').getByRole('link', { name: 'Fix with one click' }).click();
	await expect(page).toHaveURL(/page=genready#genready-llms$/);
	await expect(page.locator('#genready-llms')).toBeInViewport();
	const log = await (await helper(page)).debugLog('e2e: the log works');
	expect(log).toContain('e2e: the log works');
	expect(log.split('\n').filter((line) => line.includes('plugins/genready/'))).toEqual([]);
});
