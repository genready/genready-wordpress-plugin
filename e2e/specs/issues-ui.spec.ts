import { test, expect as baseExpect, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import path from 'node:path';

// Runs without WordPress: the page holds the markup of the tab "Site issues", admin.js and issues.js, and
// wp.apiFetch is a stub. The markup of the real view is tested in tests/Unit/ViewsTest.php.
// Run: cd e2e && npx playwright test specs/issues-ui.spec.ts

const expect = baseExpect.configure({ timeout: 5_000 });
const asset = (name: string) => readFileSync(path.resolve(__dirname, '../../assets', name), 'utf8');
const URL = 'http://genready.test/wp-admin/options-general.php?page=genready&tab=issues';
const EDIT = 'http://genready.test/wp-admin/post.php?post=5&action=edit';

const TAB = `<section id="genready-issues">
	<button type="button" data-genready-issues="refresh">Refresh</button>
	<div class="genready-result" data-genready-field="result" role="status" aria-live="polite" tabindex="-1"></div>
	<details><summary>How to fix</summary><p>Use one h1.</p></details>
	<details data-genready-issue="issue-heading-structure"><summary>Pages</summary><div data-genready-field="pages" role="status"></div></details>
</section>`;
const PAGES = {
	value: {
		pages: [
			{ name: '/pricing/', url: 'http://genready.test/pricing/', edit: EDIT },
			{ name: '/category/news/', url: 'http://genready.test/category/news/', edit: '' },
			{ name: 'https://other.example/a', url: '', edit: '' },
		],
		note: 'You see 3 of about 12 pages.',
	},
};
const FAILED = { error: { message: 'GenReady did not answer. Try again.', data: { status: 400 } } };

type Answer = { value?: unknown; error?: unknown };

async function open(page: Page, answer: Answer | (() => Promise<Answer>)) {
	const seen = { loads: 0, calls: [] as Array<{ path: string; method: string }> };
	await page.exposeFunction('genreadyCall', (call: { path: string; method: string }) => {
		seen.calls.push(call);
		return typeof answer === 'function' ? answer() : answer;
	});
	await page.route('http://genready.test/**', (route) => {
		seen.loads += 1;
		return route.fulfill({
			contentType: 'text/html; charset=utf-8',
			body: `<!doctype html><html lang="en"><body><div class="genready-admin">${TAB}</div>
				<script>
					window.genreadyAdmin = { ns: 'genready/v1' };
					window.wp = { apiFetch: function (options) {
						return window.genreadyCall({ path: options.path, method: options.method }).then(function (answer) {
							if (answer.error) { throw answer.error; }
							return answer.value;
						});
					} };
				</script>
				<script>${asset('admin.js')}</script><script>${asset('issues.js')}</script></body></html>`,
		});
	});
	await page.goto(URL);
	return seen;
}

const pages = (page: Page) => page.locator('[data-genready-field="pages"]');

test('a screen reader hears that the pages load and how many there are', async ({ page }) => {
	let release = () => {};
	await open(page, () => new Promise((resolve) => (release = () => resolve(PAGES))));
	await page.getByText('Pages', { exact: true }).click();
	const box = page.locator('details').getByRole('status');
	await expect(box).toHaveText('Loading…');
	release();
	await expect(box).toContainText('You see 3 of about 12 pages.');
});

test('"Pages" loads the pages once, with a link to edit each page that has one', async ({ page }) => {
	const seen = await open(page, PAGES);
	await page.getByText('How to fix').click();
	expect(seen.calls).toEqual([]);
	await page.getByText('Pages', { exact: true }).click();
	await expect(pages(page).getByRole('listitem')).toHaveCount(3);
	await expect(pages(page).getByRole('link', { name: 'Edit /pricing/' })).toHaveAttribute('href', EDIT);
	await expect(pages(page).getByRole('link')).toHaveCount(3); // Two pages and one "Edit".
	await expect(pages(page).getByText('https://other.example/a')).toBeVisible();
	await expect(pages(page)).toContainText('You see 3 of about 12 pages.');
	await page.getByText('Pages', { exact: true }).click();
	await page.getByText('Pages', { exact: true }).click();
	await expect(pages(page).getByRole('listitem')).toHaveCount(3);
	expect(seen.calls).toEqual([{ path: '/genready/v1/issues/pages?issue=issue-heading-structure', method: 'GET' }]);
});

test('the name of a page is text', async ({ page }) => {
	const name = '/<img src=x onerror="window.hacked=1">';
	await open(page, { value: { pages: [{ name, url: '', edit: EDIT }], note: '' } });
	await page.getByText('Pages', { exact: true }).click();
	await expect(pages(page).getByText(name).first()).toBeVisible();
	await expect(pages(page).locator('img')).toHaveCount(0);
	expect(await page.evaluate(() => (window as any).hacked)).toBeUndefined();
});

test('a failed request shows its text at the problem, and the next open tries again', async ({ page }) => {
	let tries = 0;
	const seen = await open(page, async () => (++tries === 1 ? FAILED : PAGES));
	await page.getByText('Pages', { exact: true }).click();
	await expect(pages(page)).toHaveText('GenReady did not answer. Try again.');
	await page.getByText('Pages', { exact: true }).click();
	await page.getByText('Pages', { exact: true }).click();
	await expect(pages(page).getByRole('listitem')).toHaveCount(3);
	expect(seen.calls).toHaveLength(2);
});

test('"Refresh" forgets the list and loads the page again one time', async ({ page }) => {
	const seen = await open(page, { value: { ok: true } });
	await page.getByRole('button', { name: 'Refresh' }).click();
	await expect.poll(() => seen.loads).toBe(2);
	await expect(page.getByRole('button', { name: 'Refresh' })).toBeEnabled();
	expect(seen.calls).toEqual([{ path: '/genready/v1/issues/refresh', method: 'POST' }]);
});

test('a failed "Refresh" stays on the page', async ({ page }) => {
	const seen = await open(page, FAILED);
	await page.getByRole('button', { name: 'Refresh' }).click();
	await expect(page.getByRole('status')).toHaveText('GenReady did not answer. Try again.');
	await expect(page.getByRole('button', { name: 'Refresh' })).toBeEnabled();
	expect(seen.loads).toBe(1);
});
