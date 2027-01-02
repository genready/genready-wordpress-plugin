import { test, expect as baseExpect, type Page } from '@playwright/test';
import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';

// Runs without WordPress: the page holds the box of the classic editor, a field to write in, and editor.js.
// wp.apiFetch is a stub whose calls stay open until the test answers them.
// Run: cd e2e && npx playwright test specs/editor-ui.spec.ts

const expect = baseExpect.configure({ timeout: 5_000 });
const asset = (name: string) => readFileSync(path.resolve(__dirname, '../../assets', name), 'utf8');
const ID = '11111111-2222-3333-4444-555555555555';
const NEW_ID = '66666666-7777-4888-9999-000000000000';
const AT = 1_798_452_000;
const LAST = { score: 72, band: 'Fair', bandClass: 'genready-band--fair', problems: 2, at: AT, when: '28 December 2026', scan: ID };
const COMPLETE = {
	state: 'complete',
	last: { score: 81, band: 'Pass', bandClass: 'genready-band--pass', problems: 2, at: AT + 86_400, when: '29 December 2026' },
	problems: [
		{ name: 'Heading Structure', verdict: 'fail', label: 'Fail', reason: 'The page has two h1 headings.', how: 'Use one <h1>.' },
		{ name: 'AI Access Rules', verdict: 'warn', label: 'Warning', reason: 'robots.txt has no rule for AI bots.', how: '' },
	],
	link: `https://genready.ai/report/${NEW_ID}`,
};

type Call = { path: string; method?: string; data?: unknown };

/** Open the page. Returns a function that gives all calls so far. */
async function open(page: Page, data: object = {}, autosave = false): Promise<() => Promise<Call[]>> {
	await page.clock.install();
	await page.setContent(`<!doctype html><html lang="en"><head><style>${existsSync(path.resolve(__dirname, '../../assets/editor.css')) ? asset('editor.css') : ''}</style></head><body>
		<form id="post" onsubmit="window.submitted = true; return false;"><textarea id="content"></textarea><div id="genready-editor-box"></div></form></body></html>`);
	await page.evaluate(
		({ first, saves }) => {
			const w = window as any;
			w.calls = [];
			w.waiting = [];
			w.dirty = false;
			w.genreadyEditor = { ns: 'genready/v1', post: 5, connected: true, open: true, statuses: ['publish'], modified: 0, last: null, waiting: null, ...first };
			w.wp = {
				apiFetch: (options: Call) => {
					w.calls.push(JSON.parse(JSON.stringify(options)));
					return new Promise((resolve, reject) => w.waiting.push({ resolve, reject }));
				},
			};
			if (saves) {
				w.wp.autosave = { server: { postChanged: () => w.dirty } };
			}
		},
		{ first: data, saves: autosave },
	);
	await page.addScriptTag({ path: path.resolve(__dirname, '../../assets/editor.js') });
	return () => page.evaluate(() => (window as any).calls);
}

/** Answer the oldest open call. */
async function answer(page: Page, value: unknown, failed = false): Promise<void> {
	await expect.poll(() => page.evaluate(() => (window as any).waiting.length)).toBeGreaterThan(0);
	await page.evaluate(({ v, f }) => (window as any).waiting.shift()[f ? 'reject' : 'resolve'](v), { v: value, f: failed });
}

/** The server takes the scan, and its first answer is the result. */
async function finish(page: Page, value: unknown): Promise<void> {
	await answer(page, { scan: NEW_ID });
	await page.evaluate(() => null); // Lets the script start its timer.
	await page.clock.runFor(5_000);
	await answer(page, value);
}

const box = (page: Page) => page.locator('#genready-editor-box');
const scan = (page: Page) => box(page).getByRole('button', { name: 'Scan this page' });
const ui = (page: Page, name: 'mount' | 'unmount') => page.evaluate((n) => (window as any).genreadyEditor.ui[n](document.querySelector('#genready-editor-box')), name);
const update = (page: Page, facts: object) => page.evaluate((f) => (window as any).genreadyEditor.ui.update(f), facts);

test('opening the editor asks for nothing and shows the stored score', async ({ page }) => {
	const calls = await open(page, { last: LAST });
	await expect(box(page)).toContainText('72');
	await expect(box(page)).toContainText('Fair');
	await expect(box(page)).toContainText('Scanned on 28 December 2026');
	await expect(box(page).getByText('2 problems')).toBeVisible();
	await expect(box(page)).toContainText('Uses 1 API credit');
	await page.clock.runFor(60_000);
	expect(await calls()).toEqual([]);
});

const PROGRESS = {
	text: '9 points higher than in the scan before (72)',
	tone: 'up',
	note: '',
	lists: [
		{ label: '2 problems solved', names: ['Meta Freshness', '<img src=x onerror=alert(1)>'] },
		{ label: '1 new problem', names: ['LLM File'] },
	],
};

test('a second scan shows what changed', async ({ page }) => {
	await open(page, { last: LAST });
	await expect(box(page).locator('.genready-editor__progress')).toBeHidden(); // The first scan.
	await scan(page).click();
	await finish(page, { ...COMPLETE, last: { ...COMPLETE.last, progress: PROGRESS } });
	await expect(box(page).locator('.genready-editor__moved')).toHaveText(PROGRESS.text);
	await expect(box(page).getByRole('status').locator('.screen-reader-text')).toHaveText(PROGRESS.text); // Only a screen reader needs it there.
	await expect(box(page).getByText('Meta Freshness')).toBeHidden();
	await box(page).getByText('2 problems solved').click();
	await expect(box(page).getByText('Meta Freshness')).toBeVisible();
	await expect(box(page).getByText('<img src=x onerror=alert(1)>')).toBeVisible();
	await expect(box(page).locator('img')).toHaveCount(0);
	await expect(box(page).getByText('LLM File')).toBeHidden();
	await ui(page, 'unmount'); // The person clicks into the text, and back.
	await ui(page, 'mount');
	await expect(box(page).getByText('Meta Freshness')).toBeVisible();
	await expect(box(page).getByText('LLM File')).toBeHidden();
});

test('the list of solved problems stays open when the list of problems loads', async ({ page }) => {
	await open(page, { last: { ...LAST, progress: PROGRESS } });
	await box(page).getByText('2 problems solved').click();
	await box(page).getByText('2 problems', { exact: true }).click();
	await answer(page, { ...COMPLETE, last: { ...LAST, progress: PROGRESS } });
	await expect(box(page).getByText('Heading Structure')).toBeVisible();
	await expect(box(page).getByText('Meta Freshness')).toBeVisible();
});

const again = (name: string, text: string) => ({ ...PROGRESS, text, lists: [{ label: '1 problem solved', names: [name] }] });

test('the focus stays in the panel when a new scan changes the lists', async ({ page }) => {
	await open(page, { last: { ...LAST, progress: again('First', '5 points higher') } });
	await scan(page).click();
	await box(page).getByText('1 problem solved').focus();
	await finish(page, { ...COMPLETE, last: { ...COMPLETE.last, progress: again('Second', '9 points higher') } });
	await expect(box(page).locator('.genready-editor__moved')).toHaveText('9 points higher');
	await expect(box(page).getByText('1 problem solved')).toBeFocused();
	await scan(page).click();
	await box(page).getByText('1 problem solved').focus();
	await finish(page, { ...COMPLETE, last: { ...COMPLETE.last, progress: { ...PROGRESS, lists: [] } } });
	await expect(scan(page)).toBeFocused();
});

test('the lists of a new scan start closed', async ({ page }) => {
	await open(page, { last: { ...LAST, progress: again('First', '5 points higher') } });
	await box(page).getByText('1 problem solved').click();
	await ui(page, 'unmount');
	await ui(page, 'mount');
	await expect(box(page).getByRole('listitem').filter({ hasText: 'First' })).toBeVisible();
	await scan(page).click();
	await finish(page, { ...COMPLETE, last: { ...COMPLETE.last, progress: again('Second', '9 points higher') } });
	await expect(box(page).locator('.genready-editor__moved')).toHaveText('9 points higher');
	await expect(box(page).getByText('Second', { exact: true })).toBeHidden();
});

test('a small move without a changed check has a note', async ({ page }) => {
	await open(page, { last: { ...LAST, progress: { text: '2 points higher than in the scan before (70)', tone: 'up', note: 'No check changed its result.', lists: [] } } });
	await expect(box(page).getByText('No check changed its result.')).toBeVisible();
	await expect(box(page).locator('.genready-editor__progress details')).toHaveCount(0);
	await update(page, { last: LAST });
	await expect(box(page).locator('.genready-editor__progress')).toBeHidden();
});

test('a page without a scan says so, and without an account the free scans', async ({ page }) => {
	await open(page, { connected: false });
	await expect(box(page)).toContainText('GenReady has not scanned this page yet.');
	await expect(box(page)).toContainText('Uses 1 of your 3 free scans a day');
	await expect(box(page).getByText(/problem/)).toBeHidden();
});

test('a scan shows its score and problems, and never takes the focus', async ({ page }) => {
	const calls = await open(page);
	await scan(page).click();
	await page.locator('#content').focus();
	await expect(box(page).getByRole('status')).toContainText('Analyzing the page');
	await finish(page, COMPLETE);
	await expect(box(page)).toContainText('81');
	await expect(box(page).getByText('2 problems')).toBeVisible();
	await expect(page.locator('#content')).toBeFocused();
	expect(await calls()).toEqual([
		{ path: '/genready/v1/editor/scan', method: 'POST', data: { post: 5 } },
		{ path: `/genready/v1/editor/report?post=5&scan=${NEW_ID}`, method: 'GET' },
	]);
	expect(await page.evaluate(() => (window as any).submitted)).toBeUndefined();
	await box(page).getByText('2 problems').click(); // They came with the result: no new call.
	await expect(box(page).getByText('Heading Structure')).toBeVisible();
	expect(await calls()).toHaveLength(2);
});

test('the scan button keeps the focus while the scan runs', async ({ page }) => {
	await open(page);
	await scan(page).focus();
	await page.keyboard.press('Enter');
	await expect(scan(page)).toBeDisabled();
	await expect(scan(page)).toBeFocused();
	await finish(page, COMPLETE);
	await expect(scan(page)).toBeEnabled();
	await expect(scan(page)).toBeFocused();
});

test('two quick clicks start one scan', async ({ page }) => {
	const calls = await open(page);
	await scan(page).evaluate((button: HTMLButtonElement) => {
		button.click();
		button.click();
	});
	expect(await calls()).toHaveLength(1);
});

// Review Focus 1: the block editor removes a closed panel from the page.
test('a closed panel does not stop the scan', async ({ page }) => {
	await open(page);
	await scan(page).click();
	await ui(page, 'unmount');
	await expect(box(page)).toBeEmpty();
	await ui(page, 'mount');
	await expect(box(page).getByRole('status')).toContainText('Analyzing the page');
	await ui(page, 'unmount');
	await finish(page, COMPLETE);
	await ui(page, 'mount');
	await expect(box(page)).toContainText('81');
});

// Review Focus 1: a person loaded the editor again while the scan ran.
test('after a reload the result of the paid scan is one click away', async ({ page }) => {
	const calls = await open(page, { last: LAST, waiting: { scan: NEW_ID, when: '1 January 2027' } });
	await expect(box(page)).toContainText('You started a scan on 1 January 2027.');
	await expect(box(page)).toContainText('72');
	expect(await calls()).toEqual([]);
	await box(page).getByRole('button', { name: 'Show the result' }).click();
	await expect(scan(page), 'the focus moves on, because its button goes away').toBeFocused();
	await answer(page, COMPLETE);
	await expect(box(page)).toContainText('81');
	await expect(box(page).getByRole('button', { name: 'Show the result' })).toBeHidden();
	expect((await calls()).map((call) => call.method)).toEqual(['GET']);
});

test('the problems load once, when the list opens', async ({ page }) => {
	const calls = await open(page, { last: LAST });
	await box(page).getByText('2 problems').click();
	await expect(box(page).getByText('Loading…')).toBeVisible();
	await answer(page, { ...COMPLETE, last: LAST });
	await expect(box(page).getByText('The page has two h1 headings.')).toBeVisible();
	await expect(box(page).getByText('Fail', { exact: true })).toBeVisible();
	await expect(box(page).getByText('Warning', { exact: true })).toBeVisible();
	const link = box(page).getByRole('link', { name: 'Open the full report' });
	await expect(link).toHaveAttribute('href', COMPLETE.link);
	await expect(link).toHaveAttribute('target', '_blank');
	await box(page).getByText('2 problems').click();
	await box(page).getByText('2 problems').click();
	expect(await calls()).toEqual([{ path: `/genready/v1/editor/report?post=5&scan=${ID}`, method: 'GET' }]);
});

test('a fix text is text, and a problem without one has no line', async ({ page }) => {
	await open(page, { last: LAST });
	await box(page).getByText('2 problems').click();
	await answer(page, COMPLETE);
	await expect(box(page).getByText('How to fix')).toHaveCount(1);
	await box(page).getByText('How to fix').click();
	await expect(box(page).getByText('Use one <h1>.')).toBeVisible();
});

test('the number of problems has its own words for one, none and not known', async ({ page }) => {
	for (const [problems, words] of [[1, '1 problem'], [0, 'No problems'], [null, 'Problems']] as const) {
		await open(page, { last: { ...LAST, problems } });
		await expect(box(page).locator('summary').first()).toHaveText(words);
	}
});

test('an error in the list leaves a second try', async ({ page }) => {
	const calls = await open(page, { last: LAST });
	await box(page).getByText('2 problems').click();
	await answer(page, { message: 'GenReady did not answer. Try again.', data: { status: 400 } }, true);
	await expect(box(page).getByText('GenReady did not answer. Try again.')).toBeVisible();
	await box(page).getByText('2 problems').click();
	await box(page).getByText('2 problems').click();
	await answer(page, COMPLETE);
	await expect(box(page).getByText('Heading Structure')).toBeVisible();
	expect(await calls()).toHaveLength(2);
});

test('an old scan without its problems keeps the score', async ({ page }) => {
	await open(page, { last: LAST, connected: false });
	await box(page).getByText('2 problems').click();
	await answer(page, { state: 'gone', message: 'The problems of this scan are no longer available. Scan the page again to see them.' });
	await expect(box(page).getByText('Scan the page again to see them.')).toBeVisible();
	await expect(box(page)).toContainText('72');
});

test('a page that is not public cannot be scanned', async ({ page }) => {
	await open(page, { open: false });
	await expect(scan(page)).toBeDisabled();
	await expect(box(page)).toContainText('Publish this page first. GenReady can scan only public pages.');
	await expect(box(page).getByText('Uses 1 API credit')).toBeHidden();
	await update(page, { open: true });
	await expect(scan(page)).toBeEnabled();
	await expect(box(page).getByText('Publish this page first.')).toBeHidden();
});

test('a change after the scan shows, one before it does not', async ({ page }) => {
	await open(page, { last: LAST, modified: AT - 60 });
	const changed = box(page).getByText('You changed this page after the scan.');
	await expect(changed).toBeHidden();
	await update(page, { modified: AT + 60 });
	await expect(changed).toBeVisible();
});

test('the classic editor tells about unsaved changes', async ({ page }) => {
	await open(page, {}, true);
	const unsaved = box(page).getByText('The scan reads the public page. Your unsaved changes are not in it.');
	await expect(unsaved).toBeHidden();
	await page.evaluate(() => ((window as any).dirty = true));
	await page.clock.runFor(3_000);
	await expect(unsaved).toBeVisible();
	await page.evaluate(() => ((window as any).dirty = false));
	await page.clock.runFor(3_000);
	await expect(unsaved).toBeHidden();
});

test('a refused scan keeps the old result and shows the plans', async ({ page }) => {
	await open(page, { last: LAST });
	await scan(page).click();
	await answer(page, { message: 'Your GenReady plan has no scans left for now.', data: { status: 402, genready_code: 'CREDITS_EXHAUSTED' } }, true);
	await expect(box(page).getByRole('status')).toContainText('Your GenReady plan has no scans left for now.');
	await expect(box(page).getByRole('link', { name: 'See plans' })).toHaveAttribute('href', 'https://genready.ai/pricing');
	await expect(box(page)).toContainText('72');
	await expect(scan(page)).toBeEnabled();
});

test('the daily limit has a link to the free account, but not for a connected site', async ({ page }) => {
	const limit = { message: "You used today's free scans. Create a free account for 100 scans a month.", data: { status: 429, genready_code: 'RATE_LIMITED' } };
	const account = 'http://site.test/wp-admin/options-general.php?page=genready#genready-account';
	await open(page, { connected: false, account });
	await scan(page).click();
	await answer(page, limit, true);
	const link = box(page).getByRole('link', { name: 'Create a free account' });
	await expect(link).toHaveAttribute('href', account);
	await expect(link).toHaveAttribute('target', '_blank');
	await open(page, { account });
	await scan(page).click();
	await answer(page, { ...limit, message: 'GenReady is busy.' }, true);
	await expect(box(page).getByText('GenReady is busy.')).toBeVisible();
	await expect(box(page).getByRole('link')).toHaveCount(0);
});

test('a failed scan says why and keeps the old result', async ({ page }) => {
	await open(page, { last: LAST });
	await scan(page).click();
	await finish(page, { state: 'failed', message: 'The page did not load.' });
	await expect(box(page).getByRole('status')).toContainText('The page did not load.');
	await expect(box(page)).toContainText('72');
	await expect(box(page).getByRole('button', { name: 'Show the result' })).toBeHidden();
});

test('a slow scan stops asking after 180 seconds and leaves a button', async ({ page }) => {
	const calls = await open(page);
	await scan(page).click();
	await answer(page, { scan: NEW_ID });
	for (let i = 0; i < 40; i++) {
		await page.evaluate(() => null);
		await page.clock.runFor(5_000);
		if (await page.evaluate(() => (window as any).waiting.length)) {
			await answer(page, { state: 'pending' });
		}
	}
	await expect(box(page).getByRole('status')).toContainText('The scan is taking longer than usual.');
	const asked = (await calls()).length;
	expect(asked).toBeLessThanOrEqual(38);
	await page.clock.runFor(60_000);
	expect(await calls()).toHaveLength(asked);
	await box(page).getByRole('button', { name: 'Show the result' }).click();
	await answer(page, COMPLETE);
	await expect(box(page)).toContainText('81');
});

test('a lost connection during a scan leaves the result one click away', async ({ page }) => {
	await open(page);
	await scan(page).click();
	await answer(page, { scan: NEW_ID });
	await page.evaluate(() => null);
	await page.clock.runFor(5_000);
	await answer(page, { message: 'You are probably offline.' }, true);
	await expect(box(page).getByRole('status')).toContainText('You are probably offline.');
	await expect(box(page).getByRole('button', { name: 'Show the result' })).toBeVisible();
});

test('an open list stays open when the editor changes something', async ({ page }) => {
	await open(page, { last: LAST });
	await box(page).getByText('2 problems').click();
	await answer(page, { ...COMPLETE, last: LAST });
	await box(page).getByText('How to fix').click();
	await update(page, { dirty: true, modified: AT + 60 });
	await expect(box(page).getByText('Use one <h1>.')).toBeVisible();
});

// The block editor removes the panel each time a person clicks into the text, for example to do what "How to fix" says.
test('the open list and the open steps are still open when the person comes back from the text', async ({ page }) => {
	const calls = await open(page, { last: LAST });
	await box(page).getByText('2 problems').click();
	await answer(page, { ...COMPLETE, last: LAST });
	await box(page).getByText('How to fix').click();
	await ui(page, 'unmount');
	await ui(page, 'mount');
	await expect(box(page).getByText('Use one <h1>.')).toBeVisible();
	expect(await calls()).toHaveLength(1);
	await box(page).getByText('How to fix').click();
	await ui(page, 'unmount');
	await ui(page, 'mount');
	await expect(box(page).getByText('The page has two h1 headings.')).toBeVisible();
	await expect(box(page).getByText('Use one <h1>.')).toBeHidden();
});

test('a new scan keeps the list open and closes the old steps', async ({ page }) => {
	await open(page, { last: LAST });
	await box(page).getByText('2 problems').click();
	await answer(page, { ...COMPLETE, last: LAST });
	await box(page).getByText('How to fix').click();
	await scan(page).click();
	await finish(page, COMPLETE);
	await expect(box(page)).toContainText('81');
	await expect(box(page).getByText('The page has two h1 headings.')).toBeVisible();
	await expect(box(page).getByText('Use one <h1>.')).toBeHidden();
});

test('the panel fits in a narrow sidebar', async ({ page }) => {
	await open(page, { last: LAST, modified: AT + 60, waiting: { scan: NEW_ID, when: '29 December 2026' } });
	await update(page, { dirty: true });
	await box(page).getByText('2 problems').click();
	await answer(page, { ...COMPLETE, last: LAST, problems: [{ ...COMPLETE.problems[0], reason: `https://example.com/${'a'.repeat(90)}` }] });
	for (const width of [254, 280]) {
		await box(page).evaluate((node, w) => ((node as HTMLElement).style.width = `${w}px`), width);
		expect(await box(page).evaluate((node) => node.scrollWidth - node.clientWidth)).toBe(0);
	}
});
