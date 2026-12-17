# Client Content Auditor

A WordPress plugin that audits client WordPress sites for duplicate and near-duplicate content: titles, meta descriptions and body copy, within a site and across sites.

## How it works

- **Crawls through the WordPress REST API** (`/wp-json/wp/v2/{post_type}`) instead of scraping HTML, so it is light on both servers.
- **Runs in small batches** (20 posts per request) through AJAX, so a crawl of hundreds of pages works on shared hosting without timeouts.
- **Polite by default:** reads each site's `robots.txt`, skips paths it disallows, and honors `Crawl-delay` (minimum 3 seconds between requests).
- **Exact duplicates:** groups pages whose normalized title, meta description or content hash is identical.
- **Near-duplicates:** fingerprints each page with SimHash over 4-word shingles, then uses locality-sensitive hashing to find similar pairs without comparing every page to every other page. The similarity threshold is adjustable (Hamming distance out of 64 bits).
- **Own database tables** for sites and pages, created on activation.

## Admin screens

Under **Content Auditor** in WP Admin:

- **Client Sites:** add a site URL and post types, start a crawl, watch progress.
- **Exact Duplicates:** groups by title, meta description or full content.
- **Near-Duplicates:** pairs ranked by similarity score.

## Install

1. Copy `client-content-auditor/` to `wp-content/plugins/`.
2. Activate **Client Content Auditor**.
3. Go to **Content Auditor → Client Sites** and add a site.

The target site must have the WordPress REST API publicly readable (the default).

## Known limitations / roadmap

- Pages with no body text (for example WooCommerce Cart, Checkout and My Account) share the same empty fingerprint and show up as duplicates. Next version skips zero-word pages.
- Post types are entered as a comma-separated list; an invalid entry currently fails silently.
- The same site URL can be added twice.

## Author

Jhun Barredo, [jhunb.com](https://jhunb.com)
