# Vorwerk Earning Portal (WordPress plugin)

Studio Owner / Advisor Earning Programs (TM7): enrollment, serial-number sales, rewards, email-OTP login.

**Requires** WordPress 5.8+, PHP 7.4+, MySQL 5.6.5+ / MariaDB 10.0+.

## Install on a site
1. Download `vorwerk-earning-portal.zip` from the [latest release](https://github.com/sevenseas85/earning_program_wp_plugin/releases/latest).
   Use the release asset, not GitHub's "Source code" zip.
2. wp-admin → Plugins → Add New → Upload Plugin → activate.
   Activation creates the `wp_vw_*` tables, the roles and the "Earning Portal" page.

## Updates
The plugin checks this repository's GitHub Releases every 6 hours. A newer release shows under
Dashboard → Updates, and WordPress's auto-update toggle works. "Check for updates now" on the
Plugins screen (or Vorwerk Earning → Import / Export) checks right away.

Optional `wp-config.php` constants:

```php
define('VW_EP_GITHUB_REPO', 'owner/repo');     // a fork or another repository
define('VW_EP_GITHUB_TOKEN', 'github_pat_...'); // only if the repository is private (read-only "Contents" access)
```

## Import / Export (configuration only)
Vorwerk Earning → Import / Export downloads the programs (campaigns), their reward rules and the
serial-number pattern as JSON. Import shows a preview per program:

| Action  | When | Result |
|---------|------|--------|
| New     | No program with that code | Created as Draft (or the file's status if "Keep status" is ticked) |
| Replace | Code exists, no enrollments/sales/rewards yet | Fields updated, rules replaced |
| Skip    | Code exists and is in use | Unchanged |

People, enrollments, sales, rewards, audit log and contract files are never exported.

## Releasing (maintainers)
Development happens in the site repository; this repository receives the plugin folder via
`git subtree`. From the site repository root:

```sh
git remote add plugin https://github.com/sevenseas85/earning_program_wp_plugin.git   # once
wp-content/plugins/vorwerk-earning-portal/bin/release.sh 2.5.1
```

Bump `Version:` in `vorwerk-earning-portal.php`, `VW_EP_VERSION`, `Stable tag` and the changelog in
`readme.txt` first. The script pushes the plugin to `main` and tags `v2.5.1`; the Release workflow
then checks the versions, builds `vorwerk-earning-portal.zip` and publishes the GitHub release.
