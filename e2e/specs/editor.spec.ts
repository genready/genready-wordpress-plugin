import { test, expect, type Page } from '@playwright/test';
import { API_BASE, helper, login, openGenReady, type Helper } from '../lib/helpers';

// The panel in both editors of a real WordPress (blueprints/editor.json). The site has the public pages "Pricing" and
// "Classic" and the draft "Ideas". mu-plugins/genready-e2e-editor.php answers for GenReady, so no server is needed.
// The tests run in this order on one site.

declare const wp: any;

let errors: string[] = [];

test.use({ viewport: { width: 1440, height: 900 } });

test.beforeEach(async ({ page }) => {
	errors = [];
	page.on('pageerror', (error) => {
		if (/plugins\/genready|genready-editor/.test(String(error.stack))) {
			errors.push(String(error));
		}
	});
	page.on('console', (message) => {
		if (message.type() === 'error' && /genready/i.test(message.text() + message.location().url)) {
			errors.push(message.text());
		}
	});
	await login(page);
});

test.afterEach(() => expect(errors, 'errors of our scripts in the browser').toEqual([]));

async function openEditor(page: Page, tools: Helper, name: 'pricing' | 'classic' | 'ideas'): Promise<void> {
	const id = (await tools.option('e2e_pages'))[name];
	await page.goto(`/wp-admin/post.php?post=${id}&action=edit`);
}

/** The panel of the block editor. WordPress keeps it closed until a person opens it, and then remembers it. */
async function openPanel(page: Page) {
	const title = page.getByRole('button', { name: 'GenReady', exact: true });
	await expect(title).toBeVisible();
	if ((await title.getAttribute('aria-expanded')) === 'false') {
		await title.click();
	}
	const panel = page.locator('.genready-editor');
	await expect(panel).toBeVisible();
	return panel;
}

/** Change the open post as its fields do, and save it. */
async function save(page: Page, change: object): Promise<void> {
	await page.evaluate(async (facts) => {
		wp.data.dispatch('core/editor').editPost(facts);
		await wp.data.dispatch('core/editor').savePost();
	}, change);
	await expect.poll(() => page.evaluate(() => wp.data.select('core/editor').didPostSaveRequestSucceed())).toBe(true);
}

/** The requests to GenReady since the last reset. */
const sent = async (tools: Helper) => (await tools.httpLog()).map((entry) => entry.url).filter((url) => url.startsWith(API_BASE));

test('the site runs the WordPress version of this job', async ({ page }) => {
	const version = process.env.GENREADY_E2E_WP || 'latest';
	test.skip(version === 'latest', 'every version is right');
	await page.goto('/wp-admin/index.php');
	await expect(page.locator('body')).toHaveClass(new RegExp(`\\bbranch-${version.replace('.', '-')}\\b`));
});

test('to open the editor sends nothing to GenReady', async ({ page }) => {
	const tools = await helper(page);
	await tools.resetHttpLog();
	await openEditor(page, tools, 'pricing');
	const panel = await openPanel(page);
	await expect(panel).toContainText('GenReady has not scanned this page yet.');
	await expect(panel).toContainText('Uses 1 API credit');
	expect(await sent(tools)).toEqual([]);
});

test('a scan in the block editor shows the score and how to fix a problem', async ({ page }) => {
	const tools = await helper(page);
	await openEditor(page, tools, 'pricing');
	const panel = await openPanel(page);
	await panel.getByRole('button', { name: 'Scan this page' }).click();
	// A click into the text shows the settings of the block, and WordPress removes the panel from the page.
	await page.evaluate(() => wp.data.dispatch('core/block-editor').selectBlock(wp.data.select('core/block-editor').getBlocks()[0].clientId));
	await expect(panel).toHaveCount(0);
	await page.evaluate(() => wp.data.dispatch('core/block-editor').clearSelectedBlock());
	await expect(panel.getByRole('status')).toContainText('The scan is done.');
	await expect(panel).toContainText('72');
	await panel.getByText('2 problems').click();
	await expect(panel.getByText('Hierarchy skip: H4 "Delivery".')).toBeVisible();
	await panel.getByText('How to fix').first().click();
	await expect(panel.getByText('Use one main heading (H1)')).toBeVisible();
	// For .wordpress-org/screenshot-8.png. GitHub keeps it for a day (bots-integration.yml).
	await page.screenshot({ path: 'test-results/editor.png' });
	await expect(panel.getByRole('link', { name: 'Open the full report' })).toHaveAttribute('href', new RegExp(`^${API_BASE}/report/11111111-`));

	await tools.resetHttpLog();
	await page.reload();
	await expect(await openPanel(page)).toContainText('72');
	await expect(panel.getByText('2 problems')).toBeVisible();
	await expect(panel.getByText('You changed this page after the scan.')).toBeHidden();
	expect(await sent(tools)).toEqual([]);
});

test('an update after the scan shows the sentence', async ({ page }) => {
	await openEditor(page, await helper(page), 'pricing');
	const panel = await openPanel(page);
	await expect(panel).toContainText('72');
	await page.evaluate(() => wp.data.dispatch('core/editor').editPost({ title: 'Prices' }));
	await expect(panel.getByText('Your unsaved changes are not in it.')).toBeVisible();
	await save(page, { title: 'Prices' });
	await expect(panel.getByText('You changed this page after the scan.')).toBeVisible();
	await expect(panel.getByText('Your unsaved changes are not in it.')).toBeHidden();
});

test('a second scan says what changed, in the editor and on the Overview', async ({ page }) => {
	const tools = await helper(page);
	await openEditor(page, tools, 'pricing');
	const panel = await openPanel(page);
	await expect(panel.getByText(/points? (higher|lower)/)).toHaveCount(0);
	await panel.getByRole('button', { name: 'Scan this page' }).click();
	await expect(panel.getByRole('status')).toContainText('The scan is done.');
	// The status line has the same text for a screen reader.
	await expect(panel.locator('.genready-editor__moved')).toHaveText(/^13 points higher than .*\(72\)$/);
	await panel.getByText('1 problem solved').click();
	await expect(panel.locator('.genready-editor__progress').getByText('Heading Structure')).toBeVisible();
	await page.screenshot({ path: 'test-results/editor-again.png' });

	await tools.resetHttpLog();
	await page.reload();
	await expect((await openPanel(page)).getByText(/^13 points higher/)).toBeVisible();
	expect(await sent(tools)).toEqual([]);

	await openGenReady(page);
	await expect(page.locator('.genready-progress')).toContainText('13 points higher');
	await page.screenshot({ path: 'test-results/overview-again.png', fullPage: true });
	const ended = page.waitForResponse((response) => response.url().includes('review/end') || response.url().includes('review%2Fend'));
	await page.getByRole('button', { name: 'No, thanks' }).click();
	await expect(page.locator('.genready-review')).toBeHidden();
	expect((await ended).status()).toBe(200);
	await openGenReady(page); // The second of the three visits.
	await expect(page.locator('.genready-progress')).toBeVisible();
	await expect(page.locator('.genready-review')).toHaveCount(0);
});

test('a draft has no scan, and the button goes on when the page is public', async ({ page }) => {
	await openEditor(page, await helper(page), 'ideas');
	const panel = await openPanel(page);
	const scan = panel.getByRole('button', { name: 'Scan this page' });
	await expect(scan).toBeDisabled();
	await expect(panel).toContainText('Publish this page first. GenReady can scan only public pages.');
	await save(page, { status: 'publish' });
	await expect(scan).toBeEnabled();
	await scan.click();
	await expect(panel.getByRole('status')).toContainText('The scan is done.');

	await openGenReady(page);
	await expect(page.locator('.genready-recent__row.is-current')).toContainText('/ideas/');
	await expect(page.locator('.genready-recent__row.is-current')).toContainText('72');
});

test('the classic editor has the same in a box', async ({ page }) => {
	const tools = await helper(page);
	await tools.setOption('e2e_classic', 1);
	try {
		await tools.resetHttpLog();
		await openEditor(page, tools, 'classic');
		const box = page.locator('#genready-editor-box');
		await expect(box).toContainText('GenReady has not scanned this page yet.');
		expect(await sent(tools)).toEqual([]);
		await box.getByRole('button', { name: 'Scan this page' }).click();
		await expect(box.getByRole('status')).toContainText('The scan is done.');
		await box.getByText('2 problems').click();
		await expect(box.getByText('Hierarchy skip: H4 "Delivery".')).toBeVisible();
		await expect(page).toHaveURL(/post\.php\?post=\d+&action=edit$/); // The buttons do not save the post.

		await page.fill('#title', 'Classic page');
		await expect(box.getByText('Your unsaved changes are not in it.')).toBeVisible();
		await Promise.all([page.waitForURL(/message=/), page.click('#publish')]);
		await expect(box).toContainText('72');
		await expect(box.getByText('You changed this page after the scan.')).toBeVisible();
	} finally {
		await tools.deleteOption('e2e_classic');
	}
});

test('the site editor has no panel and no script of GenReady', async ({ page }) => {
	await page.goto('/wp-admin/site-editor.php');
	await expect.poll(() => page.evaluate(() => typeof wp === 'object' && !!wp.plugins && !!wp.data)).toBe(true);
	await expect(page.locator('script[src*="plugins/genready/"]')).toHaveCount(0);
	expect(await page.evaluate(() => wp.plugins.getPlugin('genready') || null)).toBeNull();
});

test('PHP wrote no warning about the plugin', async ({ page }) => {
	const log = await (await helper(page)).debugLog('e2e: the log works');
	expect(log).toContain('e2e: the log works');
	expect(log.split('\n').filter((line) => line.includes('plugins/genready/'))).toEqual([]);
});
