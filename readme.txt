=== GenReady – AI Bot Tracker & AI Search Readiness ===
Contributors: genready
Tags: ai bots, ai crawlers, ai search, ai visibility, llms.txt
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See which AI bots visit your site, which ones your security plugin blocks, and what AI crawlers can read. Free, no account needed.

== Description ==

ChatGPT, Claude and Perplexity send bots to read websites. A security plugin can block those bots without telling you.

[GenReady](https://genready.ai/) shows you:

* **Who visited.** The AI bots of the last 30 days, how often they came and which pages they opened.
* **Who was blocked.** The bots that a security plugin or a server rule refused, and what you can change.
* **What they can read.** A score for any public page, and the text AI crawlers get, next to a screenshot.

All of this is free and works without an account. The bot check stays off until you turn it on.

= Which AI bots visit your site, and which ones does it refuse? =

The "AI bots" tab shows which AI bots came to your site in the last 30 days, how often, and when each one came last. Open a bot to see its pages. The tab also finds bots that a security plugin or a rule on your server refuses without telling you, and says what you can change. This is free and works without an account.

The check is off until an administrator turns it on. It then counts the visits of 17 known AI and search bots on your own site.

It has limits:

* It does not work on a multisite network.
* A page cache can answer a visit before WordPress starts. The check does not see that visit. The numbers can be too low on a site with a page cache.
* A refusal by your host or by Cloudflare never reaches WordPress, so the check cannot see it.
* Google and Bing have no list of pages. Meta and ByteDance do not publish the addresses of their bots, so the tab shows their visits as "Not confirmed".

= Free, no account needed =

The scan runs on GenReady's servers and loads your page from the internet, as an AI crawler does. It can find problems that a check inside WordPress can miss, such as a firewall that blocks AI crawlers. The plugin shows the result inside WordPress.

* The score of any public page on your site, with the Content, Crawlability and Agents scores.
* "How AI sees this page": a screenshot next to the text AI crawlers read.
* A list of findings that tells you what to fix, and why.
* 3 scans a day for each site.

= Free with a GenReady account =

* One click in the plugin makes the account and saves your site and your results.
* 25 scans a month of any page, 1 API credit each.

= With GenReady Pro and Agency =

The GenReady service generates the fixes. The plugin previews, applies, serves and undoes them. Every fix has a preview, an Apply button and an Undo button. A fix changes nothing on your site until you click Apply.

* **robots.txt**: rules for AI crawlers and a Content-Signal line. GenReady checks each change with two robots.txt parsers. It refuses a change that alters access for a crawler that is not an AI crawler.
* **JSON-LD**: structured data for one post, one page or your home page. GenReady adds only the missing properties. It never overwrites a value from your theme or SEO plugin.
* **llms.txt**: a summary of your site and your best pages for AI agents, built from your WordPress pages and posts.

= For agencies =

One GenReady account covers all your client sites. The Agency plan includes 10 sites. Each site has its own connection, so a problem on one site does not reach your other sites.

= Works with =

* Yoast SEO, Rank Math and All in One SEO. The plugin detects them and avoids duplicate llms.txt files and duplicate structured data.
* The common cache plugins. The plugin clears their page cache after each change.

= The verification tag =

One change to your pages happens without Apply: the plugin adds a verification meta tag to your home page. GenReady uses the tag to confirm that the site is yours. Visitors do not see it.

The plugin adds the tag when you create an account, connect, or click "Verify now" or "Add the verification tag".

* While connected, the Account tab can remove the tag and add it back.
* Without the tag, the site loses its verified status at the next weekly check.
* After you disconnect, the tag stays until you deactivate or delete the plugin.

== External services ==

This plugin uses the GenReady service at [genready.ai](https://genready.ai/). GenReady scans your pages and generates the fixes. The plugin needs this service to work.

The plugin sends nothing until an administrator clicks a button on the GenReady page. After that, it contacts GenReady when an administrator opens or uses the GenReady page, or deletes the plugin. While the "AI bots" check is on, it also downloads public address lists from GenReady, about once a week. It never sends data about your visitors. It adds no JavaScript, no cookies and no requests to GenReady to your public pages.

The lists below show what the plugin sends, and when.

= Scans and your account =

* **"Check AI readiness" and "Scan again" without an account**: your site address, the address of the page, the plugin version and the WordPress version. GenReady then loads that public page from the internet, like a crawler, and keeps the result. The plugin keeps a random key for each result, so it can show the result to you. Without an account, the plugin can show a result for 30 days.
* **"Create my free account"**: the email address in the field, your site address, the keys of your earlier results, a random one-time code, the plugin version and the WordPress version. GenReady then asks your site for that code at `/wp-json/genready/v1/proof/` to confirm that the site is yours. The plugin answers each code once, within 2 minutes. GenReady creates a free account for the email and adds your site. It moves your earlier results into the account and emails a link to set a password. If nobody sets the password within 30 days, GenReady deletes the account.
* **"Connect to GenReady", and every request after you connect**: your site address, and for a scan the address of the page. The plugin version and the WordPress version go in the User-Agent header.
* **The Connect click, with "Send my admin email to fill in the sign-in form" ticked**: your admin email address. The plugin sends it only in this case. GenReady uses it to fill in the sign-in form.
* **"Use an API key"**: the API key you paste, when you use it instead of Connect.
* **"How AI sees this page"**: when the GenReady page shows a screenshot, your browser loads the image from GenReady, so GenReady receives your IP address.

= Fix previews and checks =

* **Preview the robots.txt fix**: the text of your current robots.txt.
* **Preview the llms.txt fix**: the text of your current llms.txt, your site title and tagline, and the titles, addresses and types of your public pages and posts.
* **Preview the JSON-LD fix for a post or page**: the title, the author display name and the dates of that post or page, and the ID of your GenReady report. For the home page, the plugin sends your site title.
* **"Check the live file"**: the path and a hash of a file you applied. GenReady then fetches that public file from your site.

= The "AI bots" check =

This check is off until an administrator turns it on. An update of the plugin never turns it on.

* **What it does on your site**: it counts the visits of known AI and search bots. To confirm that a bot is real, it compares the IP address with public lists, in memory. It does not store the IP address.
* **What it stores**: for each day, the bot, if it was confirmed, the answer it got, the plugin that refused it, the number of visits and the time of the last one. For a confirmed AI bot it also stores the page, without the text after the "?". For Google and Bing it stores no page. The counts are in one table in your WordPress database. The plugin deletes counts that are older than 30 days at the first bot visit of each day, or when you open the tab. "Turn off" deletes all counts.
* **The file it adds**: `0-genready-bots.php` in `wp-content/mu-plugins`. With this file, the check starts before your other plugins. The file goes away when you turn off the check, deactivate the plugin or delete it. If WordPress cannot delete the file, it stays and does nothing. If WordPress cannot write the file, the check works without it, but it can miss refusals.
* **Logs it reads**: when an administrator opens the tab, the plugin can read the logs of Wordfence and All-In-One Security (AIOS) in your database, also while the check is off. It compares the IP addresses in them with the public lists. It stores nothing from these logs.
* **What it downloads from GenReady**: the public address lists of the bots, soon after "Turn on", after an activation while the check is on, after an update of the plugin, and then once a week. The plugin keeps the newest lists in your database. GenReady receives the IP address of your server and the plugin version. It does not receive your site address, your counts or any data about your visitors.

= Requests from GenReady to your site =

* When you verify the site or start a scan, GenReady fetches your public pages and robots.txt from the internet.
* While your site is verified in a GenReady account, GenReady loads your home page about once every 7 days. It checks the verification tag.

= Your data =

The plugin stores your keys and tokens encrypted in your WordPress database. When you disconnect an OAuth connection, the plugin sends a revoke request to GenReady and deletes the tokens. It does the same when you delete the plugin with an OAuth connection.

Read the GenReady [terms of service](https://genready.ai/terms) and [privacy policy](https://genready.ai/privacy).

== Installation ==

1. Install the plugin from Plugins > Add New, or upload the folder to `/wp-content/plugins/`.
2. Activate it.
3. Go to Settings > GenReady and click "Check AI readiness". The site must be open to the public internet, because GenReady loads the page from outside.
4. To save your site and track your score, click "Create my free account". The plugin then adds a verification tag to your home page.

Agencies and existing users click "Already have a GenReady account? Connect". The plugin then adds the same tag.

If GenReady cannot confirm that the site is yours, use "Use an API key". Create a key for one site on [genready.ai](https://genready.ai/) and paste it.

== Frequently Asked Questions ==

= Do I need a GenReady account? =

No. "Check AI readiness" shows the score of any public page on your site, 3 times a day. A free account saves your site and your results. The fixes need [GenReady Pro or Agency](https://genready.ai/pricing).

= Does it work on a local or staging site? =

Only when the site is open to the internet. GenReady loads your pages from its servers, so it cannot scan localhost, WordPress Playground or a staging site behind a password. On a site in maintenance mode, it scans the maintenance page.

= What happens when I create an account in the plugin? =

GenReady creates a free account for the email, adds this site and connects the plugin. The plugin then adds a GenReady verification tag to your home page.

GenReady emails you a link to set your password. You need the password, or Google sign-in with the same address, to sign in on genready.ai, for example to upgrade.

= Why could GenReady not confirm that the site is mine? =

GenReady reads a one-time code from your site's REST API. These stop it:

* A security plugin that blocks the REST API.
* A WordPress install in a subfolder.
* A server that answers one request at a time.

Click "Connect to GenReady" instead. If a security plugin blocks the REST API, Connect fails too. Then use an API key.

= Does it change what Google may crawl? =

No. GenReady checks every robots.txt change with two parsers. It refuses the change when it alters access for a crawler that is not an AI crawler.

= Which security plugins does the "AI bots" check know? =

We tested it with Wordfence, All-In-One Security (AIOS) and Kadence Security. For these three, the tab shows which setting to change. For other plugins it shows general steps, and the name of the plugin when it can tell.

= What happens if I deactivate the plugin? =

Your settings, results and bot counts stay.

* Fixes that the plugin serves stop.
* The verification tag stops too, so the site loses its verified status at the next weekly check.
* A robots.txt or llms.txt file that the plugin wrote to your site root stays. The file holds your own rules plus the AI rules that GenReady checked. Delete the plugin to restore your original files.
* The "AI bots" check stops. The plugin removes its file from `mu-plugins` and ends the weekly download. If the check was on, it starts again when you activate the plugin.

= What happens if I delete the plugin? =

* The plugin removes its options, post meta and transients.
* It removes the table with the bot counts and its file in `mu-plugins`. An empty `mu-plugins` folder can stay.
* It restores your original robots.txt or llms.txt only when nobody edited the file after the plugin wrote it. If you edited the file, the plugin leaves it as it is.
* If you connected with OAuth, it also revokes the connection at GenReady.

= What happens if my plan ends? =

Fixes you applied stay, and the plugin keeps serving them. They stop updating. Undo still works without a connection.

= Do I need to clear the Kinsta cache? =

Yes. Clear the Kinsta cache in MyKinsta after you apply a fix. Kinsta has no public purge API, so the plugin cannot do it for you.

= Where is the source code? =

The source code is on [GitHub](https://github.com/genready/genready-wordpress-plugin).

The plugin includes Parsedown 1.8.0 (MIT license) to format text.

== Screenshots ==

1. The AI readiness score, the Content and Crawlability scores, the agent standards found, and a screenshot of the page.
2. The result of each check, failures first, with the reason for each.
3. The robots.txt fix: preview the change, then click Apply.
4. Start without an account: enter any public page on your site and check its AI readiness.
5. The "AI bots" tab: which AI bot your site refuses, what refuses it, and how to fix it.
6. The "AI bots" tab: which AI bots visited your site, with a bar for each day.

== Changelog ==

= 1.4.1 =
* New name and new description: the plugin page starts with the AI bots now. The features do not change.

= 1.4.0 =
* The "AI bots" tab now shows which AI bots visited your site in the last 30 days, and the pages they opened. The check stores nothing new.

= 1.3.1 =
* New screenshot of the "AI bots" tab, and the new address of the source code. The features do not change.

= 1.3.0 =
* New "AI bots" tab: see which AI and search bots your site refuses, what refuses them, and what you can change.
* The check is off until you turn it on. While it is on, the plugin keeps daily counts in your database, adds one file to `mu-plugins`, and downloads public address lists from GenReady once a week.
* Tested with WordPress 7.2.

= 1.2.3 =
* Readme: links to GenReady, shorter sections and a new FAQ entry about local and staging sites.
