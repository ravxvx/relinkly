# Relinkly – Broken Link Checker & Fixer

WordPress plugin by SmartSite.ie: lightweight broken link checker that runs on your own server (no account, no cloud). Finds broken links, broken images and redirects in posts, pages, products and menus, and fixes them in one click (edit URL everywhere, use final URL, suggested internal page, unlink, dismiss).

- Main file: `relinkly.php`, classes in `includes/class-relinkly-*.php` (prefix `Relinkly_`), text domain `relinkly`.
- Tables: `{prefix}relinkly_links`, `{prefix}relinkly_instances`.
- Background work: hourly WP-Cron event plus a one-off `relinkly_continue` event every minute while work is waiting.
- WP-CLI: `wp relinkly scan [--full]`, `wp relinkly list --status=broken`, `wp relinkly stats`.
- Release: bump `Version` in `relinkly.php` and `Stable tag` in `readme.txt`, merge, then Actions → "Deploy to WordPress.org" → Run workflow (needs secrets `SVN_USERNAME`, `SVN_PASSWORD` and variable `WPORG_LIVE=true`).
