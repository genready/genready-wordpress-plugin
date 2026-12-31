import { test, expect, type Page } from '@playwright/test';
import { CHATGPT, helper, login, openGenReady, turnBotsOn, visitAs } from '../lib/helpers';

// The tab "AI bots" on a real WordPress (blueprints/bots.json). The plugin "E2E Refuser" answers 403 to each
// visit with the name Googlebot. The tests build on each other, so they run in this order on one site.
test.describe.configure({ mode: 'serial' });

const COUNT = '2 of 2 visits: refused (error 403: access forbidden)';
const COLUMNS = ['day', 'bot', 'confirmed', 'outcome', 'status', 'blocked_by', 'path_hash', 'path', 'visits', 'last_at'];
const NOTHING = { file: false, table: false, columns: [], rows: [], event: false };

const tab = (page: Page) => page.locator('#genready-bots');
const refused = (page: Page) => page.locator('.genready-bots__line', { has: page.getByRole('heading', { name: 'Your site refuses Googlebot' }) });
const result = (page: Page) => tab(page).getByRole('status');

async function turnOff(page: Page): Promise<void> {
	await openGenReady(page, 'bots');
	await page.getByRole('button', { name: 'Turn off', exact: true }).click();
	await page.getByRole('button', { name: 'Turn off and delete the counts' }).click();
	await expect(result(page)).toHaveText('The check is off and the counts are deleted.');
}

test('Turn on makes the file, the table and the weekly event, and the tab says that no visit came yet', async ({ page }) => {
	await login(page);
	const tools = await helper(page);
	expect(await tools.bots()).toEqual(NOTHING);
	await turnBotsOn(page);
	await expect(page.getByRole('heading', { name: 'No visit yet' })).toBeVisible();
	expect(await tools.bots()).toEqual({ file: true, table: true, columns: COLUMNS, rows: [], event: true });
});

test('a refused Googlebot: the tab shows the count, the error and the name of the plugin', async ({ page }) => {
	expect((await visitAs('Googlebot')).status).toBe(403);
	expect((await visitAs('Googlebot', '/sample-page/')).status).toBe(403);
	expect((await visitAs('browser')).status).toBe(200);
	await login(page);
	await openGenReady(page, 'bots');
	await expect(refused(page).locator('.genready-bots__count')).toHaveText(COUNT);
	await expect(refused(page)).toContainText('We saw no visit where Googlebot got a page.');
	await expect(refused(page).getByText(/^Refused by:/)).toHaveText('Refused by: E2E Refuser');
	await expect(page.getByRole('heading', { name: 'No visit yet' })).toHaveCount(0);
	const { rows } = await (await helper(page)).bots();
	expect(rows.reduce((sum, row) => sum + Number(row.visits), 0)).toBe(2);
	expect(rows[0]).toMatchObject({ bot: 'Googlebot', confirmed: '1', outcome: 'refused', status: '403', blocked_by: 'e2e-refuser.php', path: '' });
	expect(JSON.stringify(rows)).not.toContain('66.249');
});

test('the same name from another address: only the line "could not confirm" grows', async ({ page }) => {
	const unconfirmed = (count: string) => tab(page).getByText(`${count} used the name of a bot, but we could not confirm`);
	await login(page);
	await openGenReady(page, 'bots');
	await expect(tab(page).getByText('used the name of a bot')).toHaveCount(0);
	expect((await visitAs('Googlebot', '/', '203.0.113.9')).status).toBe(403);
	await openGenReady(page, 'bots');
	await expect(unconfirmed('1 visit')).toBeVisible();
	expect((await visitAs('Googlebot', '/', '203.0.113.9')).status).toBe(403);
	await openGenReady(page, 'bots');
	await expect(unconfirmed('2 visits')).toBeVisible();
	await expect(refused(page).locator('.genready-bots__count')).toHaveText(COUNT);
});

test('"I block this on purpose" takes the warning away, and "Undo" brings it back', async ({ page }) => {
	const group = tab(page).locator('.genready-bots__facts > div', { hasText: 'You block these on purpose' });
	await login(page);
	await openGenReady(page, 'bots');
	await refused(page).getByRole('button', { name: 'I block Googlebot on purpose' }).click();
	await expect(result(page)).toHaveText('Googlebot is now in the list "You block these on purpose".');
	await expect(refused(page)).toHaveCount(0);
	await expect(group).toContainText(`Googlebot, ${COUNT}, by E2E Refuser`);
	await group.getByRole('button', { name: /^Undo/ }).click();
	await expect(result(page)).toHaveText('Googlebot is no longer in the list "You block these on purpose".');
	await expect(refused(page).locator('.genready-bots__count')).toHaveText(COUNT);
	await expect(group).toHaveCount(0);
});

test('the plugin folder is gone and the must-use file stays: the site works without a PHP warning', async ({ page }) => {
	await login(page);
	const tools = await helper(page);
	await tools.movePlugin(true);
	try {
		for (const visitor of ['browser', 'bingbot'] as const) {
			const answer = await visitAs(visitor);
			expect(answer.status, visitor).toBe(200);
			expect(answer.body, visitor).not.toMatch(/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>/);
		}
		const state = await tools.bots();
		expect(state.file).toBe(true);
		expect(state.rows.some((row) => row.bot === 'bingbot')).toBe(false); // So the recorder was really away.
	} finally {
		await tools.movePlugin(false);
	}
	// The log is of all tests until now. The line of the test shows that WordPress writes it.
	const log = await tools.debugLog('e2e: the log works');
	expect(log).toContain('e2e: the log works');
	expect(log.split('\n').filter((line) => /genready/i.test(line) && !/genready-e2e-helper/.test(line))).toEqual([]);
	expect((await visitAs('bingbot')).status).toBe(200);
	expect((await tools.bots()).rows.some((row) => row.bot === 'bingbot')).toBe(true);
});

test('a visit of ChatGPT: the list shows the bot, and its pages after a click', async ({ page }) => {
	const bot = page.locator('.genready-bots__visitor', { hasText: 'ChatGPT-User' });
	expect((await visitAs('ChatGPT-User', '/sample-page/', CHATGPT)).status).toBe(200);
	await login(page);
	await openGenReady(page, 'bots');
	await expect(page.getByRole('heading', { name: 'AI bots that visited your site' })).toBeVisible();
	await expect(bot).toContainText('1 visit seen');
	await expect(bot).not.toContainText('/sample-page/');
	await bot.locator('summary').click();
	await expect(bot.locator('code', { hasText: '/sample-page/' })).toBeVisible();
	await expect(page.locator('.genready-bots__visitor', { hasText: 'Googlebot' }).locator('summary')).toHaveCount(0);
	const { rows } = await (await helper(page)).bots();
	expect(rows.find((row) => row.bot === 'ChatGPT-User')).toMatchObject({ confirmed: '1', outcome: 'read', status: '200', path: '/sample-page/', visits: '1' });
	expect(JSON.stringify(rows)).not.toContain('104.208');
});

test('Turn off deletes the file, the table and the event', async ({ page }) => {
	await login(page);
	await turnOff(page);
	await expect(page.getByRole('heading', { name: 'Which AI bots visit your site, and which ones does it refuse?' })).toBeVisible();
	expect(await (await helper(page)).bots()).toEqual(NOTHING);
});

// WordPress cannot write files here, as on a host with FTP. A folder that is really read-only is in tests/integration.
test('without the must-use file the check works, and the tab says that it can miss refusals', async ({ page }) => {
	await login(page);
	const tools = await helper(page);
	await tools.lockFiles(true);
	await turnBotsOn(page);
	expect(await tools.bots()).toMatchObject({ file: false, table: true, rows: [] });
	await expect(tab(page).getByText('Our small file is not in wp-content/mu-plugins')).toBeVisible();
	await expect(tab(page).getByText('A plugin that starts earlier can refuse a bot without a count.')).toBeVisible();
	expect((await visitAs('Googlebot')).status).toBe(403);
	expect((await visitAs('Googlebot')).status).toBe(403);
	await openGenReady(page, 'bots');
	await expect(refused(page).locator('.genready-bots__count')).toHaveText(COUNT);
	await turnOff(page);
	expect(await tools.bots()).toEqual(NOTHING);
	await tools.lockFiles(false);
});
