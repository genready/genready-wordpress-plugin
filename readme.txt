=== GenReady – Get Cited by ChatGPT & AI Search: Scan and Optimize Your Site ===
Contributors: genready
Tags: ai seo, ai search, aeo, generative engine optimization, llms.txt
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Scan your pages for AI readiness, see what keeps ChatGPT and Perplexity from citing them, and fix it in WordPress. Free scan, no account needed.

== Description ==

People ask ChatGPT, Claude, Gemini and Perplexity, and the answers cite web pages. [GenReady](https://genready.ai/) checks if your pages are ready to be one of them, and helps you fix what is not.

1. **Scan.** Pick any public page. You get an AI readiness score in WordPress.
2. **See what is wrong.** Each check says pass, warning or fail, and why. Most content and crawlability problems also say how to fix them.
3. **Fix it.** Change the content yourself, or let GenReady write the robots.txt, llms.txt and structured data (paid plan).

No tool can promise a citation. GenReady shows the problems that make one less likely, and helps you fix them.

You may know this work as generative engine optimization (GEO), answer engine optimization (AEO) or AI SEO. GenReady does the part that happens on your own site: the content, the access for AI crawlers and the structured data.

= What the scan checks =

* **Content**: headings, facts, sources, lists, structured data, repetition and filler words.
* **Crawlability**: if AI crawlers can reach and load the page.
* **Agents**: the standards that AI agents use.
* **How AI sees this page**: a screenshot next to the text AI crawlers read.

You can also scan from the editor. The GenReady panel scans the public version of the page you edit, and shows its score, its problems and how to fix them.

The scan loads your page from the internet, as an AI crawler does. It can find a firewall that blocks AI crawlers, which a check inside WordPress can miss.

= Free =

* Without an account: 3 scans a day for each site.
* With a free account: 100 scans a month, and your site and results are saved.

= Fixes with GenReady Pro and Agency =

Every fix has a preview, an Apply button and an Undo button. A fix changes nothing until you click Apply.

* **robots.txt**: rules for AI crawlers. GenReady refuses a change that alters access for any other crawler.
* **llms.txt**: a summary of your site and your best pages for AI agents.
* **JSON-LD**: the structured data (schema markup) that a post, a page or your home page misses. It never overwrites your theme or SEO plugin.

With these plans you can scan your whole site once a week, on genready.ai. The "Site issues" tab then shows what the scan found, the worst problem first, with links to edit the pages.

It works next to Yoast SEO, Rank Math and All in One SEO, and clears the common page caches after each change. Agencies connect all client sites to one account.

= Also included: see which AI bots visit =

The free "AI bots" tab counts the visits of 17 known AI and search bots in the last 30 days. It also shows which ones a security plugin or server rule refuses, and what to change. The check is off until an administrator turns it on.

Limits: it does not work on multisite. It cannot see visits that a page cache, your host or Cloudflare answers, so the numbers can be too low. Google and Bing have no list of pages. Visits from Meta and ByteDance show as "Not confirmed".

== External services ==

The plugin needs the GenReady service at [genready.ai](https://genready.ai/) to scan pages and write fixes. It sends nothing until an administrator clicks a button on the GenReady page or in the editor. It never sends data about your visitors, and adds no JavaScript, cookies or GenReady requests to your public pages.

What it sends, and when:

* **Scans, accounts and fixes**: your site address, the plugin version and the WordPress version, plus the items below.
* **A scan**, also from the editor: the page address. GenReady then loads that page. When you open an earlier result, the plugin asks GenReady for it. Your browser loads the screenshot from GenReady, which receives your IP address.
* **"Create my free account"**: the email address you enter, the keys of your earlier results and a one-time code. GenReady asks your site for that code at `/wp-json/genready/v1/proof/`. An account without a password is deleted after 30 days.
* **"Connect to GenReady"**: your admin email address, only if you tick that box. With "Use an API key", the key.
* **The "Site issues" tab**: when an administrator opens it, the plugin asks GenReady for the last site scan, with the key of your site. It sends no page content.
* **Fix previews**: your current robots.txt or llms.txt. For llms.txt also your site title, tagline, and the titles, addresses and types of your public content. For JSON-LD the report ID and the title, author name and dates of the page, or your site title.
* **"Check the live file"**: the path and a hash of the file.
* **Disconnect or delete**: a request to end the connection.

After you create an account, connect or verify, the plugin adds a verification meta tag to your home page. GenReady checks it about every 7 days. You can remove it in the Account tab, and the site then loses its verified status.

= The "AI bots" check =

* It is off until an administrator turns it on. It compares IP addresses with public lists in memory and does not store the IP address.
* It keeps daily counts, and the pages that confirmed AI bots opened, in one table in your database. It deletes counts older than 30 days. "Turn off" deletes all.
* It adds `0-genready-bots.php` to `wp-content/mu-plugins`, and removes it when you turn off the check or deactivate the plugin.
* When an administrator opens the tab, it can read the logs of Wordfence and All-In-One Security (AIOS). It stores nothing from them.
* It downloads the public address lists from GenReady soon after "Turn on", after an activation while the check is on, after an update of the plugin, and then once a week. GenReady receives the IP address of your server and the plugin version. It does not receive your site address or your counts.

Keys and tokens are stored encrypted. Full list, button by button: [genready.ai/wordpress](https://genready.ai/wordpress#privacy). [Terms](https://genready.ai/terms) and [privacy policy](https://genready.ai/privacy).

== Installation ==

1. Install and activate the plugin.
2. Go to Settings > GenReady and click "Check AI readiness". Your site must be open to the internet.
3. To save your results, click "Create my free account", or connect an account you have.

== Frequently Asked Questions ==

= Do I need a GenReady account? =

No. You can scan 3 times a day without one. The fixes need [GenReady Pro or Agency](https://genready.ai/pricing).

= Does it replace my SEO plugin? =

No. Keep it. GenReady checks what AI search needs, and adds only what is missing.

= Does it work on a local or staging site? =

Only when the site is open to the internet. GenReady cannot scan localhost or a site behind a password.

= Where is GenReady in the editor? =

In the block editor, open the page settings on the right and click "GenReady". In the classic editor, it is a box next to the text. Only administrators see it.

= Does it change what Google may crawl? =

No. GenReady checks every robots.txt change with two parsers, and refuses one that alters access for a crawler that is not an AI crawler.

= GenReady cannot confirm that the site is mine. What can I do? =

A security plugin that blocks the REST API, or WordPress in a subfolder, can stop the check. Click "Connect to GenReady", or use an API key from genready.ai.

= Which security plugins does the "AI bots" check know? =

We tested Wordfence, All-In-One Security (AIOS) and Kadence Security. For others it shows general steps.

= What happens if I deactivate or delete the plugin? =

Deactivate: fixes that the plugin serves, the verification tag and the "AI bots" check stop. Your settings, results, scores, counts and any robots.txt or llms.txt file stay. Delete: the plugin removes its data, the scores it keeps with your pages, the table and its file in `mu-plugins`, and restores your original files if nobody edited them.

= What happens if my plan ends? =

Applied fixes stay and stop updating. Undo still works.

= Where is the source code? =

On [GitHub](https://github.com/genready/genready-wordpress-plugin). It includes Parsedown 1.8.0 (MIT).

== Screenshots ==

1. The AI readiness score of a page, with its Content, Crawlability and Agents results.
2. Each check, failures first, with the reason.
3. The "Site issues" tab: the problems of your whole site, the worst first (paid plans).
4. The robots.txt fix: preview the change, then click Apply.
5. Start without an account: enter any public page on your site.
6. The "AI bots" tab: which AI bots visited your site.
7. The "AI bots" tab: which AI bot your site refuses, and how to fix it.
8. The GenReady panel in the editor: the score of the page, its problems and how to fix them.

== Changelog ==

= 1.6.0 =
* Scan from the editor: the new GenReady panel shows the score of the open page, its problems and how to fix them. It works in the block editor and the classic editor.
* The newest score of a page stays with the page, also when the scan is no longer in the list of recent scans.
* The "Site issues" tab shows the address of a page such as `/?lang=de`, and no longer calls it "Home page".

Older versions: [changelog.txt](https://plugins.svn.wordpress.org/genready/trunk/changelog.txt).
