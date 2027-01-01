import { test, expect as baseExpect, type Page } from '@playwright/test';
import path from 'node:path';

// Runs without WordPress: a small stand-in for wp.element, wp.data and wp.plugins draws the panel again after each
// change of the store, and calls a ref as React does (the node, then null). editor.spec.ts has the real editor.
// Run: cd e2e && npx playwright test specs/editor-panel-ui.spec.ts

const expect = baseExpect.configure({ timeout: 5_000 });
const script = (name: string) => path.resolve(__dirname, '../../assets', name);
const AT = Date.parse('2027-01-01T10:00:00Z') / 1000;
const LAST = { score: 72, band: 'Fair', bandClass: 'genready-band--fair', problems: 2, at: AT, when: '1 January 2027', scan: '11111111-2222-3333-4444-555555555555' };
const POST = { id: 5, status: 'publish', password: '', modified_gmt: '2027-01-01T09:00:00', dirty: false };

async function open(page: Page, options: { post?: object; data?: object; places?: string[] } = {}): Promise<void> {
	await page.clock.install();
	await page.setContent('<!doctype html><html lang="en"><body><div id="sidebar"></div></body></html>');
	await page.evaluate(
		({ post, data, places }) => {
			const w = window as any;
			const sidebar = document.querySelector('#sidebar')!;
			let effects: Array<() => void> = [];
			let deps: unknown[] | null = null;
			let mounted: { node: HTMLElement; ref: (node: HTMLElement | null) => void } | null = null;
			w.store = post;
			w.panelOpen = true;
			w.calls = 0;
			w.genreadyEditor = data;
			const select = () => ({
				getCurrentPostId: () => w.store.id,
				getCurrentPostAttribute: (name: string) => w.store[name],
				isEditedPostDirty: () => w.store.dirty,
			});
			const place = (name: string) => ({ PluginDocumentSettingPanel: (props: any) => ({ from: name, title: props.title, name: props.name, child: props.children }) });
			w.draw = () => {
				effects = [];
				const tree = w.plugin.render();
				const panel = tree && tree.type ? tree.type({ ...tree.props, children: tree.children[0] }) : null;
				sidebar.setAttribute('data-from', panel ? panel.from : '');
				sidebar.setAttribute('data-title', panel ? `${panel.name}: ${panel.title}` : '');
				const child = panel && w.panelOpen ? panel.child : null;
				if (mounted && (!child || child.props.ref !== mounted.ref)) {
					mounted.ref(null);
					mounted.node.remove();
					mounted = null;
				}
				if (child && !mounted) {
					mounted = { node: sidebar.appendChild(document.createElement('div')), ref: child.props.ref };
					w.mounts = (w.mounts || 0) + 1;
					mounted.ref(mounted.node);
				}
				effects.forEach((run) => run());
			};
			w.wp = {
				apiFetch: () => {
					w.calls += 1;
					return new Promise((resolve) => (w.answer = resolve));
				},
				element: {
					createElement: (type: unknown, props: object, ...children: unknown[]) => ({ type, props: props || {}, children }),
					useEffect: (run: () => void, next: unknown[]) => {
						if (!deps || next.some((value, i) => value !== deps![i])) {
							effects.push(run);
						}
						deps = next;
					},
				},
				data: { useSelect: (read: (s: unknown) => unknown) => read(select) },
				plugins: {
					registerPlugin: (name: string, settings: object) => {
						w.plugin = { name, ...settings };
						w.draw();
					},
				},
			};
			places.forEach((name) => (w.wp[name] = place(name)));
		},
		{
			post: { ...POST, ...options.post },
			data: { ns: 'genready/v1', post: 5, connected: true, open: true, statuses: ['publish'], modified: AT - 3600, last: LAST, waiting: null, ...options.data },
			places: options.places ?? ['editor', 'editPost'],
		},
	);
	await page.addScriptTag({ path: script('editor.js') });
	await page.addScriptTag({ path: script('editor-panel.js') });
}

/** Change the store of the editor, as a save or another post does. */
const change = (page: Page, facts: object) =>
	page.evaluate((f) => {
		Object.assign((window as any).store, f);
		(window as any).draw();
	}, facts);
const panel = (page: Page, shown: boolean) =>
	page.evaluate((s) => {
		(window as any).panelOpen = s;
		(window as any).draw();
	}, shown);
const sidebar = (page: Page) => page.locator('#sidebar');
const scan = (page: Page) => sidebar(page).getByRole('button', { name: 'Scan this page' });

test('the panel uses wp.editor, and wp.editPost in WordPress 6.5', async ({ page }) => {
	await open(page);
	await expect(sidebar(page)).toHaveAttribute('data-from', 'editor');
	await expect(sidebar(page)).toHaveAttribute('data-title', 'genready: GenReady');
	await expect(sidebar(page)).toContainText('72');
	await open(page, { places: ['editPost'] });
	await expect(sidebar(page)).toHaveAttribute('data-from', 'editPost');
	await expect(sidebar(page)).toContainText('72');
	expect(await page.evaluate(() => (window as any).calls)).toBe(0);
});

test('without a place for a panel the script does nothing', async ({ page }) => {
	const errors: Error[] = [];
	page.on('pageerror', (error) => errors.push(error));
	await open(page, { places: [] });
	expect(errors).toEqual([]);
	expect(await page.evaluate(() => (window as any).plugin)).toBeUndefined();
});

// Review Focus 2: "Edit original" of a pattern opens another post without a page load.
test('another post in the same editor gets no panel', async ({ page }) => {
	await open(page);
	await change(page, { id: 77, modified_gmt: '2027-01-02T09:00:00', dirty: true });
	await expect(sidebar(page)).toBeEmpty();
	await change(page, { ...POST });
	await expect(sidebar(page)).toContainText('72');
	await expect(sidebar(page).getByText('You changed this page after the scan.')).toBeHidden();
	await expect(sidebar(page).getByText('Your unsaved changes are not in it.')).toBeHidden();
});

// Review Focus 5.
test('to publish turns the button on, and private or a password turns it off', async ({ page }) => {
	await open(page, { post: { status: 'draft' }, data: { open: false, last: null } });
	await expect(scan(page)).toBeDisabled();
	await change(page, { status: 'publish' });
	await expect(scan(page)).toBeEnabled();
	await change(page, { status: 'private' });
	await expect(scan(page)).toBeDisabled();
	await change(page, { status: 'publish', password: 'secret' });
	await expect(scan(page)).toBeDisabled();
	await change(page, { password: undefined });
	await expect(scan(page)).toBeEnabled();
});

test('an update after the scan shows the sentence without a reload', async ({ page }) => {
	await open(page);
	const changed = sidebar(page).getByText('You changed this page after the scan.');
	await expect(changed).toBeHidden();
	await change(page, { dirty: true });
	await expect(sidebar(page).getByText('Your unsaved changes are not in it.')).toBeVisible();
	await change(page, { dirty: false, modified_gmt: '2027-01-01T11:00:00' });
	await expect(changed).toBeVisible();
	await expect(sidebar(page).getByText('Your unsaved changes are not in it.')).toBeHidden();
	expect(await page.evaluate(() => (window as any).mounts), 'the panel is built once').toBe(1);
});

test('without the time of the post the first value stays', async ({ page }) => {
	await open(page, { post: { modified_gmt: undefined }, data: { modified: AT + 60 } });
	await expect(sidebar(page).getByText('You changed this page after the scan.')).toBeVisible();
});

// Review Focus 1.
test('a closed and opened panel still shows the running scan', async ({ page }) => {
	await open(page);
	await scan(page).click();
	await panel(page, false);
	await expect(sidebar(page)).toBeEmpty();
	await panel(page, true);
	await expect(sidebar(page).getByRole('status')).toContainText('Analyzing the page');
	expect(await page.evaluate(() => (window as any).calls)).toBe(1);
});
