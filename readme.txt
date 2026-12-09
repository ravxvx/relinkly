=== Relinkly – Broken Link Checker & Fixer ===
Contributors: ravxvx
Tags: broken links, broken link checker, link checker, 404, seo
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lightweight broken link checker that runs on your own server. Find broken links, broken images and redirects, and fix them in one click. No account.

== Description ==

Relinkly finds broken links in your posts, pages, products and menus and helps you fix them without opening every post. It runs entirely on your own WordPress site: no account, no API key, no cloud service and no data sent to us. Made by SmartSite.ie.

**Light on your server.** Relinkly reads each post once and then only re-reads the posts you save. Links are checked in small background batches (a few seconds at a time, at most three requests per external site at a time), and nothing at all is loaded on the front end of your site unless you switch on one of the optional front-end features.

**No false alarms.** A link is marked broken only after it fails twice, at least 30 minutes apart. Sites that block automated checks (login walls, bot protection, rate limits) are shown as "Could not verify" instead of "Broken", and links that redirect to a login page are not reported as redirects.

= What Relinkly finds =

* Broken links (404, 410, server errors, timeouts, domains that no longer exist, redirect loops)
* Broken images in your content
* Redirected links, with the final address they lead to
* Broken custom links in navigation menus
* Internal and external links, in any public post type, including WooCommerce products and custom post types

= Fix in one click =

* **Edit URL** – change the link everywhere it is used, in all posts at once
* **Use final URL** – replace a redirected link with the address it ends on (one by one or in bulk)
* **Use suggestion** – for a broken internal link, Relinkly looks for a published page with the same slug and offers it as the replacement
* **Unlink** – remove the link but keep its text
* **Dismiss** – hide a link you know is fine
* Works with the block editor: URLs stored in block attributes (buttons, images) are updated too
* Every change is saved as a normal post revision, so you can restore the previous version, and is listed in the Fix history

= Also included =

* Dashboard widget and a count of broken links in the admin menu
* Optional weekly e-mail when broken links are found
* Optional rel="nofollow" and strike-through for broken links on the front end (off by default)
* Exclude list with wildcards (e.g. affiliate links)
* CSV export
* WP-CLI: `wp relinkly scan`, `wp relinkly list --status=broken`, `wp relinkly stats`
* Translation ready

== Installation ==

1. Install and activate the plugin. The first scan starts in the background automatically.
2. Go to **Relinkly** in the admin menu. Click **Check now** to run the scan while you watch, or leave it to run in the background.
3. Fix links from the **Broken** and **Redirects** lists. Hover over a row to see the actions.
4. Optional: choose post types, exclusions, the weekly e-mail and front-end options under **Relinkly → Settings**.

== Frequently Asked Questions ==

= Does Relinkly slow down my site? =

No. Visitors never trigger link checks. Checks run in the background through WP-Cron in short batches of about 20 seconds, one minute apart, only while there is work to do. When everything is checked, only an hourly event remains. You can lower the batch size or the timeout under Settings.

= Is it really local? Is anything sent to a cloud service? =

Relinkly does not use any external service of its own. To find out whether a link works, your server requests that link directly, the same way a browser would. See "External services" below.

= Why is a link shown as "Could not verify"? =

Some sites (social networks, shops behind bot protection, pages that need a login) refuse requests that do not come from a normal browser, or limit how many they accept. Relinkly cannot know if such a link works, so it does not call it broken. Open the link yourself and dismiss it if it is fine.

= Why is a link "Rechecking"? =

It failed once. Relinkly checks it again after 30 minutes and marks it broken only if it fails again, so a short outage of the other site does not trigger a false alarm.

= Can I undo a fix? =

Yes. Relinkly saves posts with wp_update_post(), so WordPress keeps a revision. Open the post's revisions (there is a link in Fix history) and restore the previous version.

= Should I replace every redirect with its final URL? =

Usually yes for your own pages and for sites that moved to https or a new address. Do not replace affiliate or tracking links that redirect on purpose. Add them to the exclude list instead.

= Does it check links in page builders, widgets or comments? =

Relinkly 1.0 checks the saved content of posts, pages and other public post types (including anything the block editor saves), and custom links in navigation menus. Content stored elsewhere, such as some page builders' own data, widgets and comments, is not checked yet.

= Does it work with WooCommerce? =

Yes. Products are a public post type, so product descriptions are checked when "Products" is ticked under Settings.

= My host disables WP-Cron. =

Background checks then depend on your server running wp-cron.php on a schedule. You can always use the "Check now" button or `wp relinkly scan`.

== External services ==

Relinkly does not connect to any service of its own and has no account or API.

To check a link, your server sends an HTTP HEAD request (and, if the site does not answer HEAD correctly, a GET request limited to 64 KB) to the address of that link, which is a site you or your authors linked to in your content or menus. The request contains the URL itself, a user agent of the form "Mozilla/5.0 (compatible; Relinkly/1.0.0; +your site address)", and your server's IP address, as with any web request. No content, user data or cookies are sent. The terms and privacy policy that apply are those of each linked site. You can stop checks of external links under Relinkly → Settings → "External links", or exclude individual sites.

== Screenshots ==

1. Broken links list with the reason, where each link is used, and one-click fixes.
2. Redirects with the final address and "Use final URL".
3. Fixing a link everywhere it is used.
4. Settings: what to scan, exclusions, server load, weekly e-mail.
5. Fix history with links to the post revisions.

== Changelog ==

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.0 =
First release.
