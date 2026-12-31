import { test, expect as baseExpect, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import path from 'node:path';

// Runs without WordPress: the page holds the buttons of the tab "AI bots", admin.js and bots.js, and
// wp.apiFetch is a stub. It has an address of its own, because bots.js loads the page again and keeps
// the message in sessionStorage. The markup of the real views is tested in tests/Unit/BotsViewTest.php.
// Run: cd e2e && npx playwright test specs/bots-ui.spec.ts

const expect = baseExpect.configure({ timeout: 5_000 });
const asset = (name: string) => readFileSync(path.resolve(__dirname, '../../assets', name), 'utf8');
const URL = 'http://genready.test/wp-admin/options-general.php?page=genready&tab=bots';

const ON = `
	<details><summary>How to fix</summary><ol><li>Open the settings.</li></ol></details>
	<button type="button" data-genready-bots="purpose" data-genready-key="Googlebot:later" data-genready-on="1" data-genready-done="Googlebot is now in the list.">I block Googlebot on purpose</button>
	<button type="button" data-genready-bots="purpose" data-genready-key="bingbot" data-genready-on="0" data-genready-done="Bingbot is no longer in the list.">Undo</button>
	<button type="button" data-genready-bots="ask" aria-expanded="false" aria-controls="genready-bots-confirm">Turn off</button>
	<div id="genready-bots-confirm" role="group" tabindex="-1" hidden>
		<button type="button" data-genready-bots="off" data-genready-done="The check is off.">Turn off and delete the counts</button>
		<button type="button" data-genready-bots="cancel">Cancel</button>
	</div>`;
const OFF = '<button type="button" data-genready-bots="on" data-genready-done="The check is on.">Turn on</button>';

type Answer = { value?: unknown; error?: unknown };
type Call = { path: string; method: string; data?: unknown };

/** Open the tab. Every call gets the same answer. `loads` counts how often the browser loaded the page. */
async function open(page: Page, buttons: string, answer: Answer | (() => Promise<Answer>) = { value: { ok: true } }) {
	const seen = { loads: 0, calls: [] as Call[] };
	await page.exposeFunction('genreadyCall', (call: Call) => {
		seen.calls.push(call);
		return typeof answer === 'function' ? answer() : answer;
	});
	await page.route('http://genready.test/**', (route) => {
		seen.loads += 1;
		return route.fulfill({
			contentType: 'text/html; charset=utf-8',
			body: `<!doctype html><html lang="en"><body><div class="genready-admin"><div id="genready-bots">
				<div class="genready-result" data-genready-field="result" role="status" aria-live="polite" tabindex="-1"></div>${buttons}</div></div>
				<script>
					window.genreadyAdmin = { ns: 'genready/v1' };
					window.wp = { apiFetch: function (options) {
						return window.genreadyCall({ path: options.path, method: options.method, data: options.data }).then(function (answer) {
							if (answer.error) { throw answer.error; }
							return answer.value;
						});
					} };
				</script>
				<script>${asset('admin.js')}</script><script>${asset('bots.js')}</script></body></html>`,
		});
	});
	await page.goto(URL);
	return seen;
}

const result = (page: Page) => page.getByRole('status');

test('Turn on calls the route, loads the page again and says the result', async ({ page }) => {
	const seen = await open(page, OFF);
	await expect(result(page)).toBeEmpty();
	await page.getByRole('button', { name: 'Turn on' }).click();
	await expect(result(page)).toHaveText('The check is on.');
	await expect(result(page)).toBeFocused();
	await expect(result(page)).toHaveClass(/genready-result--success/);
	expect(seen.calls).toEqual([{ path: '/genready/v1/bots/on', method: 'POST' }]);
	expect(seen.loads).toBe(2);
	await page.reload();
	await expect(result(page)).toBeEmpty();
});

test('an error stays on the page and gives the buttons back', async ({ page }) => {
	const seen = await open(page, ON, { error: { message: 'Not saved.', data: { status: 400 } } });
	await page.getByRole('button', { name: 'Undo' }).click();
	await expect(result(page)).toHaveText('Not saved.');
	await expect(result(page)).toBeFocused();
	await expect(result(page)).toHaveClass(/genready-result--error/);
	await expect(page.getByRole('button', { name: 'Undo' })).toBeEnabled();
	expect(seen.loads).toBe(1);
});

test('a refused Try again loads the page again, because the check is off then', async ({ page }) => {
	const seen = await open(page, OFF.replace('Turn on', 'Try again'), { error: { message: 'No table.', data: { status: 400 } } });
	await page.getByRole('button', { name: 'Try again' }).click();
	await expect(result(page)).toHaveText('No table.');
	await expect(result(page)).toBeFocused();
	await expect(result(page)).toHaveClass(/genready-result--error/);
	expect(seen.loads).toBe(2);
});

test('without an answer of the site the page stays', async ({ page }) => {
	const seen = await open(page, OFF, { error: { code: 'fetch_error', message: 'You are probably offline.' } });
	await page.getByRole('button', { name: 'Turn on' }).click();
	await expect(result(page)).toHaveText('You are probably offline.');
	await expect(page.getByRole('button', { name: 'Turn on' })).toBeEnabled();
	expect(seen.loads).toBe(1);
});

test('the choice "on purpose" sends its key, and Undo sends off', async ({ page }) => {
	const seen = await open(page, ON);
	await page.getByRole('button', { name: 'I block Googlebot on purpose' }).click();
	await expect(result(page)).toHaveText('Googlebot is now in the list.');
	await page.getByRole('button', { name: 'Undo' }).click();
	await expect(result(page)).toHaveText('Bingbot is no longer in the list.');
	expect(seen.calls).toEqual([
		{ path: '/genready/v1/bots/purpose', method: 'POST', data: { key: 'Googlebot:later', on: true } },
		{ path: '/genready/v1/bots/purpose', method: 'POST', data: { key: 'bingbot', on: false } },
	]);
});

test('Turn off asks first, and the keyboard can cancel', async ({ page }) => {
	const seen = await open(page, ON);
	const ask = page.getByRole('button', { name: 'Turn off', exact: true });
	const box = page.locator('#genready-bots-confirm');
	await ask.press('Enter');
	await expect(box).toBeVisible();
	await expect(box).toBeFocused();
	await expect(ask).toHaveAttribute('aria-expanded', 'true');
	await page.keyboard.press('Escape');
	await expect(box).toBeHidden();
	await expect(ask).toBeFocused();
	await expect(ask).toHaveAttribute('aria-expanded', 'false');
	await ask.press('Enter');
	await page.getByRole('button', { name: 'Cancel' }).click();
	await expect(box).toBeHidden();
	expect(seen.calls).toEqual([]);
	await ask.click();
	await page.getByRole('button', { name: 'Turn off and delete the counts' }).click();
	await expect(result(page)).toHaveText('The check is off.');
	expect(seen.calls).toEqual([{ path: '/genready/v1/bots/off', method: 'POST' }]);
});

test('a file that stays is a warning after the page loads again', async ({ page }) => {
	await open(page, ON, { value: { ok: true, notice: 'Our file stays.' } });
	await page.getByRole('button', { name: 'Turn off', exact: true }).click();
	await page.getByRole('button', { name: 'Turn off and delete the counts' }).click();
	await expect(result(page)).toHaveText('Our file stays.');
	await expect(result(page)).toHaveClass(/genready-result--warning/);
});

test('one call at a time: all buttons wait for the answer', async ({ page }) => {
	let release = () => {};
	const wait = new Promise<void>((resolve) => {
		release = resolve;
	});
	const seen = await open(page, ON, () => wait.then(() => ({ value: { ok: true } })));
	await page.getByRole('button', { name: 'Undo' }).click();
	for (const button of await page.locator('[data-genready-bots]').all()) {
		await expect(button).toBeDisabled();
	}
	expect(seen.loads).toBe(1);
	release();
	await expect(result(page)).toHaveText('Bingbot is no longer in the list.');
	expect(seen.calls).toHaveLength(1);
});

test('a browser that blocks the storage still shows the result', async ({ page }) => {
	await page.addInitScript(() => {
		Object.defineProperty(window, 'sessionStorage', {
			get() {
				throw new Error('blocked');
			},
		});
	});
	const seen = await open(page, OFF);
	await page.getByRole('button', { name: 'Turn on' }).click();
	await expect(result(page)).toContainText('The check is on.');
	await expect(result(page).getByRole('link')).toHaveAttribute('href', URL);
	expect(seen.loads).toBe(1);
});

const BOT = `<details data-genready-pages="GPTBot"><summary>Pages</summary><div data-genready-field="pages" aria-live="polite"></div></details>`;
const PAGE = { page: '/pricing/', last: 'Last visit: 2 hours ago', seen: '3 visits seen', answer: 'the page does not exist (error 404: not found)' };
const PAGES = { value: { pages: [PAGE], note: '4 more visits: we did not store the page.' } };
const summary = (page: Page) => page.locator('summary');
const list = (page: Page) => page.locator('[data-genready-field="pages"]');

test('opening a bot loads its pages once', async ({ page }) => {
	const seen = await open(page, BOT, PAGES);
	expect(seen.calls).toEqual([]);
	await summary(page).click();
	for (const text of ['/pricing/', 'Last visit: 2 hours ago', '3 visits seen', PAGE.answer, '4 more visits: we did not store the page.']) {
		await expect(list(page).getByText(text)).toBeVisible();
	}
	await summary(page).click();
	await expect(list(page)).toBeHidden();
	await summary(page).click();
	await expect(list(page).getByText('/pricing/')).toHaveCount(1);
	expect(seen.calls).toEqual([{ path: '/genready/v1/bots/pages?bot=GPTBot', method: 'GET' }]);
	expect(seen.loads).toBe(1);
});

test('a page of a stranger is text', async ({ page }) => {
	const bad = '/<img src=x onerror="window.hacked=1">';
	await open(page, BOT, { value: { pages: [{ ...PAGE, page: bad }], note: '' } });
	await summary(page).click();
	await expect(list(page).getByText(bad)).toBeVisible();
	await expect(list(page).locator('img, a')).toHaveCount(0);
	expect(await page.evaluate(() => (window as unknown as { hacked?: number }).hacked)).toBeUndefined();
});

test('a failed request for pages can be tried again', async ({ page }) => {
	let tries = 0;
	const seen = await open(page, BOT, async () => (++tries === 1 ? { error: { message: 'We could not read the pages of this bot. Try again.', data: { status: 400 } } } : PAGES));
	await summary(page).click();
	await expect(list(page)).toHaveText('We could not read the pages of this bot. Try again.');
	await expect(result(page).first()).toBeEmpty();
	await summary(page).click();
	await summary(page).click();
	await expect(list(page).getByText('/pricing/')).toHaveCount(1);
	await expect(list(page)).not.toContainText('could not read');
	expect(seen.calls).toHaveLength(2);
});

test('close and open while the pages load: one call and one list', async ({ page }) => {
	let release = () => {};
	const wait = new Promise<void>((resolve) => {
		release = resolve;
	});
	const seen = await open(page, BOT, () => wait.then(() => PAGES));
	await summary(page).click();
	await expect(list(page)).toHaveText('Loading…');
	await summary(page).click();
	await expect(list(page)).toBeHidden();
	await summary(page).click();
	await expect(list(page)).toHaveText('Loading…');
	release();
	await expect(list(page).getByText('/pricing/')).toHaveCount(1);
	await expect(list(page)).not.toContainText('Loading');
	expect(seen.calls).toHaveLength(1);
});

test('a bot without a page says so', async ({ page }) => {
	await open(page, BOT, { value: { pages: [], note: '' } });
	await summary(page).click();
	await expect(list(page)).toHaveText('We have no page of this bot.');
});

test('the keyboard opens the pages of a bot and keeps its place', async ({ page }) => {
	await open(page, BOT, PAGES);
	await summary(page).press('Enter');
	await expect(list(page).getByText('/pricing/')).toBeVisible();
	await expect(summary(page)).toBeFocused();
});
