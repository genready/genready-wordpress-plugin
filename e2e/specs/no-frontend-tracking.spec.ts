import { test, expect } from '@playwright/test';
import { API_BASE, HAS_SERVER, SITE, account, card, connectWithKey, helper, login, openGenReady, turnBotsOn, visitAs } from '../lib/helpers';

test('visitors get no cookie, script, style or GenReady call from the plugin', async ({ page, browser }) => {
	// Connect, apply the robots.txt and llms.txt fixes and turn the check for refused bots on, so every
	// front-end hook of the plugin is active.
	await login(page);
	if (HAS_SERVER) {
		await connectWithKey(page, account('pro').apiKey);
		await openGenReady(page, 'fixes');
		const robots = card(page, 'robots');
		await robots.button('preview').click();
		await expect(robots.button('apply')).toBeVisible();
		await robots.button('apply').click();
		await expect(robots.state).toHaveText('Applied');
		const llms = card(page, 'llms');
		await llms.root.locator('[data-genready-input="tagline"]').fill('A small WordPress site that GenReady uses in its browser tests.');
		await llms.button('preview').click();
		await expect(llms.button('apply')).toBeVisible();
		await llms.button('apply').click();
		await expect(llms.state).toHaveText('Applied');
	}

	const tools = await helper(page);
	await turnBotsOn(page);
	// The weekly download of the address lists is due now. Let it run first: it is no part of a visit. It also
	// shows that the log sees a call to GenReady. (WordPress locks its cron for 60 s, so this can take a try more.)
	await expect
		.poll(
			async () => {
				await page.request.get('/wp-cron.php');
				return (await tools.httpLog()).some((entry) => entry.url === `${API_BASE}/api/bot-lists.json`);
			},
			{ timeout: 120_000, intervals: [2_000] },
		)
		.toBe(true);
	await tools.resetHttpLog();

	// A visitor with no cookies.
	const visitor = await browser.newContext();
	const requests: string[] = [];
	const visitorPage = await visitor.newPage();
	visitorPage.on('request', (request) => requests.push(request.url()));
	let html = '';
	for (const path of ['/', '/sample-page/', '/hello-world/']) {
		const response = await visitorPage.goto(`${SITE}${path}`);
		expect(response?.status(), path).toBe(200);
		html += await visitorPage.content();
	}
	for (const path of HAS_SERVER ? ['/robots.txt', '/llms.txt'] : ['/robots.txt']) {
		const response = await visitor.request.get(`${SITE}${path}`, { maxRedirects: 0 });
		expect(response.status(), path).toBe(200);
		expect(response.headers()['set-cookie'], `${path} sets a cookie`).toBeUndefined();
	}

	expect(await visitor.cookies()).toEqual([]);
	expect(requests.filter((url) => url.startsWith(API_BASE) || /genready\.ai/i.test(url))).toEqual([]);
	expect(requests.filter((url) => /genready/i.test(url))).toEqual([]);
	expect(html).not.toMatch(/<(script|link)[^>]+genready/i);
	// The verification meta tag is the only GenReady markup a visitor may get (home page only).
	expect(html.replace(/<meta name="genready-site-verification"[^>]*>/g, '')).not.toMatch(/genready/i);

	// A bot is counted, and gets no cookie and nothing of ours in the page either.
	const bot = await visitAs('Googlebot', '/sample-page/');
	expect(bot.status).toBe(200);
	expect(bot.cookie).toBeUndefined();
	expect(bot.body).not.toMatch(/genready/i);
	const counted = await tools.bots();
	expect(counted.file).toBe(true);
	expect(counted.rows.map((row) => `${row.bot} ${row.visits}`)).toEqual(['Googlebot 1']);

	// The server side made no call either: the helper logs every outbound request.
	const log = await tools.httpLog();
	expect(log.filter((entry) => entry.url.startsWith(API_BASE) || /genready\.ai/i.test(entry.url))).toEqual([]);
	await visitor.close();
});
