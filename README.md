# Comms.Church — PCO Events → The Events Calendar

Syncs Planning Center Events (Calendar API v2) into The Events Calendar (TEC) on WordPress. Optionally attaches PCO Registrations signup links and ticket pricing to matched events.

## Pay what's fair

This plugin is free so churches can spend less on their websites. If you use it in paid work — building or managing church websites for a fee — we ask that you [pay what you think is fair](https://buy.stripe.com/00w5kD8BF21R6SigP62B201). There are no license keys and no checks; it's the honor system. It keeps the plugins maintained and free for everyone else.

## What it does

- Pulls all upcoming event instances from PCO Calendar v2 on a configurable schedule (hourly by default via WP-Cron)
- Creates, updates, or trashes TEC event posts to match PCO — PCO is the source of truth
- Creates TEC Venues, with their addresses, from the place on each PCO event or signup (remembered, so they're never duplicated)
- Brings each event's photo across; every date of a repeating event shares one copy
- Marks canceled dates "Canceled", as Church Center does, and takes off their register button
- Optionally matches each calendar event to a PCO Signup of the same name and stores the registration URL, ticket types, and price range as post meta
- Detects unchanged events (via `updated_at`) so unchanged events don't get re-written on every pass
- **Conflict strategy** — choose "PCO wins" (always overwrite) or "Manual wins" (keep events edited in WordPress, with a button on each one to go back to PCO's version)
- Keeps register links and prices as they were when Registrations doesn't answer, and tries again next time
- Runs one sync at a time, and waits when Planning Center says it's being asked too often
- Full sync log visible in WP Admin, rolling 200 lines

## Requirements

- WordPress 6.2+
- PHP 8.1+
- **The Events Calendar** plugin (free or Pro) — active before this plugin activates
- A Planning Center account with access to the Calendar module
- The site timezone set to a **city** under Settings → General (WordPress defaults to UTC+0)

**Timezone.** PCO sends times in UTC and the sync writes them in the site timezone, so on a UTC+0 site a 6 pm Eastern event shows as 11 pm. The settings screen warns when the timezone is an offset rather than a city. Fixing it needs no force re-sync: an event whose stored timezone no longer matches the site's is rewritten on the next sync, even if nothing changed in PCO.

## Installation

1. Download the latest `comms-church-pco-tec.zip` from [Releases](https://github.com/Comms-Church/comms-church-pco-tec/releases).
2. In WordPress: **Plugins → Add New → Upload Plugin → Install → Activate**.
3. Go to **Settings → PCO Events Sync** and click **Connect to Planning Center**.
4. Click **Sync Now** to run the first sync manually.

After the first install, the plugin checks GitHub for new releases automatically.

## API Credentials

New sites connect with the button (below). Older sites may still use a Personal Access Token: create one at [api.planningcenteronline.com/oauth/applications](https://api.planningcenteronline.com/oauth/applications). Both the Calendar and Registrations modules use the same App ID / Secret pair. Required scopes: **Calendar** (read), **Registrations** (read, for every Sync Source but All Calendar Events).

## Connecting to Planning Center

In **Settings → PCO Events Sync**, click **Connect to Planning Center** and sign in as someone who can see the church's Calendar (and Registrations, unless Sync Source is All Calendar Events) in Planning Center. Planning Center hands the approval to `https://comms.church/pco-connect/`, which shows the church's website address and sends it back when they click Connect.

- The connection uses that person's access. If they leave or lose access, a warning shows across wp-admin until someone reconnects. Nothing on the public site breaks; it shows the last good data or nothing.
- Access renews on its own. Tokens are stored encrypted (key from the site's `AUTH_KEY` salt) and never leave the site. There's no app secret: the Comms.Church app is a public OAuth app using PKCE.
- Each plugin connects on its own; connecting one doesn't affect another.
- Sites already using a Personal Access Token keep working, and the token fields stay until they connect. Connecting removes the token. New sites only see the button.
- Disconnect cancels the access at Planning Center too, and so does deleting the plugin, which also removes any stored keys.
- **Copies and moves.** A connection belongs to the web address it was made at (http/https and www don't matter). A staging copy, or a site that moves to a new address, asks to be connected again and never uses, renews or cancels the original's access.
- For testing, `CCTEC_OAUTH_CLIENT_ID` and `CCTEC_OAUTH_REDIRECT_URI` can be set in `wp-config.php`. An empty client ID hides the button.
- Code: `includes/class-cctec-oauth.php`. PCO Registrations, PCO Groups and Church Links share a newer copy of the same class (`shared/pco-oauth/` in the suite folder); keep fixes in step.

- **Wrong church guard.** Events Sync deletes events that disappear from Planning Center, so it won't connect to a different church than the one its events came from: that would trash them all on the next sync.

## Settings Reference

| Setting | Default | Description |
|---|---|---|
| Sync Source | All Calendar Events (new sites) | Calendar events, chosen signups, or both |
| Sync Frequency | Hourly | WP-Cron schedule: hourly, every 6h, twice daily, daily |
| Conflict Strategy | PCO wins | When a WP-edited event changes in PCO: overwrite it, or keep the edits (see below) |
| Delete Removed Events | On | Trash upcoming and undated events that disappear from Planning Center. Past events stay. If Planning Center sends back nothing at all, five or more upcoming events are left alone and a notice asks the church to check |
| Hidden Events | Off | Also publish events that aren't listed in Church Center. Off: only events listed on the Church Center calendar are synced, and any already on the site are trashed when they stop being listed (even with Delete Removed Events off) |
| API Cache TTL | 300s | How long raw PCO API pages are cached between syncs |

## Staff edits

An event counts as edited when anyone saves it in WordPress after the last sync wrote it, however they saved it. The Planning Center box on the event's edit screen says where it stands.

- **PCO wins:** edits last until the event next changes in Planning Center.
- **Manual wins:** the event stops following Planning Center. If it later changes there, the box says so. An edited event that's removed from Planning Center still goes to the Trash.
- **Photos and venues chosen in WordPress:** on an event the sync never gave one, yours stays.
- **Updating to this version** rewrites each event once, to add all-day marks, places and photos that earlier versions missed. Events someone has edited are left until they next change in Planning Center.
- **Use Planning Center's Version** (in the box) replaces that one event, including its image, and it follows Planning Center again. **Force Full Re-sync** in the settings does this for every event.

## Calendar fields it reads

Checked against Planning Center's API documentation and a live account's field names, Dec 2026: `all_day_event`, `canceled`, `location` (one line of text; Calendar has no Location resource), `name` (one date can have its own) and `published_starts_at` / `published_ends_at` (the public times, without setup) on the event instance; `name`, `description`, `image_url`, `registration_url`, `visible_in_church_center` and `link_only` on its event.

## What reaches the public website

Synced events are public posts, so the plugin publishes only what the church already shows publicly in Church Center:

- **Calendar:** only events listed on the Church Center calendar. Events set to "Not available on Church Center" (staff meetings, private events) or "Direct link only" are skipped, unless the church turns on **Hidden Events**. If Planning Center ever stops saying which events are listed, the sync stops and changes nothing rather than guessing.
- **Registrations:** Planning Center's API doesn't say which signups are hidden from Church Center, so Registrations mode publishes only the signups, or categories of signups, ticked under **Public Signups**. New signups wait until they're chosen. Unticking one moves its event to the Trash at the next sync. A site updating from 1.6.0 or earlier starts with the signups already on its calendar ticked, and a notice asks the church to review them.
- **Extra copies:** versions up to 1.6.0 could publish the same signup or past event again at every sync. The first syncs after updating keep the original and move identical copies to the Trash.
- **Both** adds a register link and prices to a listed calendar event when a signup has the same name, whether or not that signup is hidden in Church Center. All Calendar Events uses only the register link on the calendar event itself, and has no prices.
- **Switching Sync Source** brings the same events in from the other side of Planning Center. The next sync moves the old copy to the Trash when the title and start match (not one edited under Manual wins). Events only the old source had stay on the site but no longer update.
- No people, attendee or contact details are read.

## Post Meta Written to TEC Events

| Key | Value |
|---|---|
| `_pco_event_id` | PCO Calendar event ID |
| `_pco_instance_id` | PCO event_instance ID (used to detect deletes) |
| `_pco_updated_at` | ISO8601 `updated_at` from PCO (informational) |
| `_pco_fingerprint` | Hash of every PCO field the sync writes — change detection. PCO's own `updated_at` misses edits to linked resources (an event's name, a signup's date). |
| `_pco_synced` | Unix timestamp of last successful sync |
| `_pco_registration_url` | Direct PCO registration URL (if matched) |
| `_pco_min_price` | Lowest ticket price in dollars (if matched) |
| `_pco_max_price` | Highest ticket price (if matched) |
| `_pco_ticket_types` | JSON array of `{name, price, capacity}` objects |
| `_pco_canceled` | 1 while PCO says this date is canceled |
| `_pco_venue_id` | The venue the last sync gave the event |
| `_pco_prices_due` | 1 when prices couldn't be read; the next sync tries again |
| `_pco_held` | Fingerprint of a newer PCO version that Manual wins kept off an edited event |

## Repo Structure

```
comms-church-pco-tec/
├── comms-church-pco-tec.php         # Main plugin file, version lives here
├── includes/
│   ├── class-cctec-api.php          # PCO Calendar v2 + Registrations v2 client
│   ├── class-cctec-cache.php        # Transient cache + circuit breaker
│   ├── class-cctec-sync.php         # Core sync engine: PCO → TEC mapper
│   ├── class-cctec-admin.php        # Settings page, sync log, manual trigger
│   └── class-cctec-updater.php      # GitHub-based auto-updater
└── assets/
    ├── admin.css
    └── admin.js
```

## Releasing a New Version

In Claude Code, say **"cut a release"** (or `/release`, optionally `minor` / `major` / an explicit version). The skill in `.claude/skills/release/` lints all PHP, bumps the version in both places, commits, tags `vX.Y.Z`, pushes, and verifies the GitHub release went live.

Manual equivalent:

1. Bump `Version:` in the plugin header and `CCTEC_VERSION` constant in `comms-church-pco-tec.php` (both must match the git tag).
2. Commit, tag `vX.Y.Z`, and push with `--tags`.
3. GitHub Actions builds and attaches `comms-church-pco-tec.zip` to a new Release automatically. Sites will see the update in **Plugins → Updates** within 24 hours (or immediately via the "Check for updates" link).

## Forked From

[Comms.Church — Planning Center Registrations](https://github.com/Comms-Church/comms-church-pco) — the same API credential pattern, cache, and auto-updater, focused on syncing Registrations signups to TEC instead of rendering them directly.
