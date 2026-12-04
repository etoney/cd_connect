# CD Connect

A private MCP connector that lets Claude manage **castledangermusic.com**: theme and plugin files, content through the REST API, WP-CLI, media uploads, draft themes with a private preview, and page audits. It works like WPVibe, but it runs entirely on your own site, has no daily usage cap, and only answers for this one domain.

## How it works

CD Connect is a WordPress plugin. It adds an MCP endpoint to the site at

```
https://castledangermusic.com/wp-json/cd-connect/v1/mcp
```

and a small OAuth 2.1 sign-in server, so connecting from Claude is a one-click "Allow access" screen on your own site. There is no middle server: Claude talks straight to WordPress.

```
Claude ──HTTPS + bearer token──▶ /wp-json/cd-connect/v1/mcp ──▶ tools run inside WordPress as you
   │                                     ▲
   └── first connect: OAuth sign-in ─────┘  (wp-login + "Allow access", admins only)
```

## Install

1. Download `cd-connect-0.1.1.zip` (or run `./bin/build-zip.sh` to build it into `dist/`).
2. In WordPress: **Plugins > Add New > Upload Plugin**, choose the zip, then **Activate**.
3. Open **Settings > CD Connect** and check the **Health** table is all green.

## Connect Claude

**Claude (web, desktop, mobile):** Settings > Connectors > **Add custom connector**. Name it "Castle Danger", paste the connector URL above, leave the OAuth fields empty, and click **Connect**. You land on your site's login; sign in as an administrator and click **Allow access**.

**Claude Code:**

```sh
claude mcp add --transport http castle-danger https://castledangermusic.com/wp-json/cd-connect/v1/mcp
# then run /mcp inside Claude Code to sign in
```

Or create a personal token in Settings > CD Connect and add `--header "Authorization: Bearer <token>"`.

## Tools

| Tool | What it does |
| --- | --- |
| `site_info` | WordPress/PHP versions, active theme, plugins, permalinks, WP-CLI availability |
| `list_files`, `read_file`, `search_files` | Browse and search files (wp-content by default) |
| `write_file`, `edit_file`, `delete_file` | Change files. Every change is backed up first; PHP is syntax-checked and a broken file is never saved |
| `list_backups`, `restore_backup` | Undo any file change |
| `rest_get`, `rest_write` | Any WordPress REST route (pages, posts, settings, menus, templates, plugin APIs) as the connected admin |
| `run_wp_cli` | WP-CLI commands, when the host has WP-CLI |
| `upload_media` | Add images or files to the Media Library from a URL or base64 |
| `get_page_html`, `audit_page` | Fetch a page as visitors see it; quick SEO/accessibility audit |
| `create_draft_theme`, `get_preview_url`, `publish_draft_theme`, `delete_draft_theme` | Copy the live theme to a draft, preview it privately, publish only when you approve |
| `list_theme_backups`, `restore_theme_backup` | Every publish snapshots the live theme first, so a publish can be undone |

## Security

- **Only administrators can connect.** The OAuth approval screen requires a logged-in WordPress admin. You can narrow it to specific admins in settings.
- **Only known apps can register.** OAuth redirect addresses are limited to Claude (`claude.ai`, `claude.com`) and `localhost` for Claude Code. Others must be added by an admin.
- **PKCE (S256) is required**, authorization codes are single-use and expire in 10 minutes, access tokens last 1 hour, and refresh tokens rotate on every use (30-day lifetime).
- **Tokens are stored hashed** (SHA-256), never in plain text.
- **Domain lock.** The connector is locked to the domain it was activated on. A copy of the database on another domain (staging, a restored backup elsewhere) refuses every token until an admin re-locks it.
- **File sandbox.** File tools only reach `wp-content` unless you choose the whole install. `wp-config.php` is always blocked, and the plugin can't edit itself or its backups.
- **Kill switch and revocation.** Switch the connector off, revoke one app, or revoke everything from Settings > CD Connect. The page also lists recent tool calls.
- Backups live in `wp-content/cdc-backups/`, blocked from the web by `.htaccess`/`web.config`, with `.bak` names and random ids so they are never executed or guessable.

## Troubleshooting

- **Claude says it can't connect / 401 after approving.** Your host strips the `Authorization` header, so the token never reaches WordPress. Since 0.1.1 the plugin adds a small `# BEGIN CD Connect` block to the top of `.htaccess` on activation or update (backup saved as `.htaccess.cdc-backup`, removed again on deactivation), and the Health table has a button to add it. If the check still fails after that, ask your host to pass the Authorization header to PHP (`CGIPassAuth On` on Apache).
- **404 on the connector URL.** Turn on pretty permalinks (Settings > Permalinks, anything but "Plain"), and check that no security plugin (Wordfence, iThemes/Solid Security, "Disable REST API") or Cloudflare rule blocks `/wp-json/` for logged-out visitors. A blocked REST API is the most likely reason the earlier Novamira connector returned 404.
- **`run_wp_cli` says unavailable.** Many shared hosts don't allow PHP to start processes or don't have WP-CLI. Everything else still works through `rest_write`. If WP-CLI is installed somewhere unusual, set its path in settings.
- **Draft preview looks different from live on a block theme.** Templates customized in the Site Editor are stored in the database per theme, so the draft shows the theme files without those edits.

## Development

`tests/e2e.php` runs the whole OAuth flow and every tool against a running test site:

```sh
php tests/e2e.php http://localhost:8080 admin password
```

Use a throwaway install: the test creates and deletes pages, files, media and a draft theme.
