# KodiHub · Build Progress

> Companion to `docs/DESIGN.md` (v5). Update the marker when a milestone moves.
> ⚪ not started · 🟡 in progress or partial · 🟢 done and verified locally
> When a row goes green, add the date and the command or flow that proved it.

## Build order

Each milestone depends only on the ones above it. Shared services come before the modules that call them; modules come in the order the product needs them.

| # | Milestone | Produces | Done when | Status |
|---|---|---|---|---|
| M0 | Skeleton | `composer.json` (PSR-4 `App\`), `.env.example`, `config/*.php`, `public/index.php`, `bin/console`, PHPUnit + PHPStan config | `composer install` works, `php -S` serves a health page, PHPStan passes | 🟢 2026-12-06 |
| M1 | Core Http | Request, Response, middleware pipeline, Router + FastRoute wiring, route middleware, HttpException | Routes dispatch; 404 and 405 return correct pages | 🟢 2026-12-06 |
| M2 | Core Security | TrustedProxy, SecurityHeaders, RateLimiter, Csrf, Session | CSP/HSTS headers present, POST without token fails, burst of requests returns 429 | 🟢 2026-12-06 |
| M3 | Frontend base | `base.twig`, `app.css` tokens, components (card, badge, money, icon, toast, skeleton), vendored HTMX/Alpine/Leaflet, `icons.svg` | A page renders from `base.twig`, icons show from the sprite, vendor files load with no console errors | 🟢 |
| M4 | Database | PDO factory, `bin/console migrate`, lookup tables + seeds, core table migrations | `migrate` builds the schema; seeds fill all lookup tables | 🟢 |
| M5 | Lookups + Support | LookupService (cached), Phone (E.164), Clock, Geo, PublicId | `+254` numbers normalize; lookups resolve by `code` without repeated queries | 🟢 2026-12-06 · `php bin/console lookups:clear`, resolve once (fills `var/cache/lookups.json`), resolve again with `DB_PORT=1` → served from cache; integration tests pass on MariaDB 10.6 and MySQL 8.4 |
| M6 | Queue + Audit | `jobs` table, `JobRepository`, `Worker`, `AuditLogger` | A queued job runs via `queue:work`; an audit row is written | 🟢 2026-12-06 · `queue:heartbeat` → `queue:work --stop-when-empty` ran the job and wrote a `system.heartbeat` audit row; an unknown job went to `queue:failed` with a `job.failed` audit row and `queue:retry` put it back; integration tests pass on MariaDB 10.6 and MySQL 8.4 |
| M7 | Notifications | NotificationService, `notification_templates`, SmsChannel, `LogGateway` (dev) + Africa's Talking gateway, `/hooks/sms/inbound` | `send()` writes to `var/notifications.log` in dev; a curl POST to the inbound hook stores a row | 🟢 2026-12-06 · `notify:test +254712345678` → `queue:work` wrote the line to `var/notifications.log`; curl POST to `/hooks/sms/inbound` stored one `inbound_messages` row (repeat → `duplicate`, missing id → 400) and queued the help reply; STOP suppressed the number and confirmed, START reversed it; a delivery report moved the help SMS to `delivered`; integration tests pass on MariaDB 10.6 and MySQL 8.4 |
| M8 | Storage | Local + MySQL drivers, `/uploads/sign` + `/uploads/complete`, ImageProcessor (type check, EXIF read then strip, WebP re-encode, phash) | An image uploads, re-encodes to WebP, serves from `/files/{key}`; EXIF is gone | 🟢 2026-12-06 · over HTTP: sign → `/uploads/{id}/file` (a 1600×1200 JPEG with EXIF GPS + orientation 6) → complete → `queue:work` → `ready` 960×1280; `/files/photos/{id}.webp` returned `image/webp`, a single `VP8` chunk, `exif_read_data` false, GPS kept in `upload_sessions`; repeated on `STORAGE_DRIVER=mysql`, then `storage:move mysql local`; `incoming/` keys 404; integration tests pass on MariaDB 10.6 and MySQL 8.4 |
| M9 | Accounts | users, roles/permissions, login codes, sessions, TOTP for staff, trust score | Full login round-trip using the code from the dev log; 5 wrong codes lock the phone | 🟢 2026-12-06 · over HTTP: `/login` → code to `var/notifications.log` → verify created the probation caretaker, set `phone_verified_at`, regenerated the session id, wrote a `sessions` row + `user.created`/`user.logged_in` audit rows → `303 /`; staff (`field_agent`) diverted to `/login/totp`, first login enrolled a sealed secret (confirmed with a real TOTP code); logout deleted the session row; anonymous `/uploads/sign` → 403, signed-in → 201; lockout after 5 wrong codes covered by `AccountsDatabaseTest` |
| S0 | SEO: areas | `area_levels` lookup, `areas` table (county → town → estate, centre lat/lng + radius) + seeds, `buildings.area_id` (NOT NULL, free-text `area` dropped in 0051), `config/seo.php` vocabulary, `seo:check`, area picker + pin-outside-area warning on the building form (DESIGN §15) | The building form picks an area from the list; no free-text areas remain | 🟢 2026-12-06 · over HTTP as a signed-in caretaker: `/my/buildings/new` shows a picker (Ruaka, Kiambu · Rosslyn, Nairobi · Two Rivers, Nairobi); posting free text `Ruaka` → 400; `ruaka` → 303 `?saved=1`, picker preselected on edit; a Ruaka pin filed under `rosslyn` → saved with `&pin=outside` and a warning; list shows the area name. Migration 0051 links leftovers by name/slug and refuses (no change) when one matches nothing; 0048–0051 roll back and re-apply; `seo:check` lists 11 page types; 303 tests and PHPStan level 8 pass. Seeded centres are approximate: confirm on the ground; 2026-12-06 · **directory:** `database/data/areas.json` (Nairobi + Kiambu: 42 areas, 179 estates, curated from the location guide with county errors, duplicates and roads/malls removed) → `areas:geocode` (Nominatim) placed 188 (19 `approximate`), 33 estates unresolved and left out → `areas:seed` → 190 areas + 48 aliases loaded; re-seed keeps ids. Over HTTP: grouped picker (42 groups, 188 options), Kamakis pin saved clean, Ruaka pin under Kamakis flagged, alias/county slugs → 400; filter script finds Kitisuru by alias `Kitusuru`. 314 tests, PHPStan clean |
| M10 | Buildings | model, repository, service, caretaker pages | A caretaker saves a building with `POINT` location; another caretaker gets 403 editing it | 🟢 2026-12-06 · over HTTP: signed-in caretaker POSTed `/my/buildings` with a map pin → 303 to the prefilled edit page (`?saved=1` toast), POINT round-trips (−1.20090, 36.78200), list shows amenity/water badges; `buildings.place_distances` queued and ran via `queue:work`; a second caretaker got 403 on both GET edit and POST update; anonymous GET redirects to `/login`; `buildingsDatabaseTest` covers POINT round-trip, ownership 403, staff `building.manage` override, audit diff and the nearest-place job (near stage beats far one) |
| M11 | Listings | public map, listing page, `/api/listings`, `map.js`, `filters.js` | Map shows live pins only; moving the map refreshes cards + pins; move-in cost is visible on the card and the page | 🟢 2026-12-06 · over HTTP: caretaker `POST /my/listings` → `pending_review` (trust<3) / `active` (trust≥3, `listing.verify` staff); `GET /` shows the card + `N verified listings` + pins JSON; `GET /api/listings?bbox=` returns `{pins,count}` (JSON) or the cards fragment + pins in `HX-Trigger` when `HX-Request`; `/l/{id}` and a wrong slug → 301 to `/l/{id}/{category-area}`; the page renders gallery, KSh move-in breakdown (rent+deposit+water+power+agent), facts, place distances, sticky Call/WhatsApp/Report bar; reveal → tel: link + `lead_events` row, report → toast + `reports` row; `/map` = split list/map (bottom sheet on mobile), chips filter live; non-owner building → 403, anon → 303 `/login`; `storage:move` drains `listing_photos` too; `ListingsDatabaseTest` covers the 7-day live rule, bbox, filters (direct/free-viewing/max-move-in), ownership 403, contact-info rejection, lead/report logging. **Fixed:** `Request::header()` was case-sensitive so `isHtmx()` never fired — headers now normalize to lowercase; 2026-12-06 · **map pass:** blank home map fixed (pins JSON was HTML-escaped twice → `json_script` filter, `JsonScript`); htmx indicator styles broke CSP → `htmx-config` meta; pins ride in the fragment as `#pins-update[data-pins]` (not `HX-Trigger`: header size; not `<script>`: htmx drops it), cards capped at 60 with a "Showing N of M" note, pins at 300; bbox capped at 1° around its centre; kind chips/URLs map `houses`/`business-premises` to codes; live excludes soft-deleted listings and suspended caretakers; popups built from DOM text (no innerHTML); first photo folded into the live SELECT (N+1 gone: 100 cards 4.7s → 0.12s); desktop split view gave the map 0px (sheet, not list, is the flex child) and Leaflet panes covered the mobile sheet (`isolation: isolate`) — both fixed; **fixed:** `addPhoto()` dropped null GPS params so photos without EXIF location failed to attach (HY093). `demo:seed` adds 140 demo listings; 338 tests, PHPStan clean; 2026-12-07 · **review fixes:** page pins moved to `#pins-data[data-pins]` (htmx stripped the `<script>` on boosted navigation, so maps reached by a link had no pins); `draft`/`pending_review` listings 404 for the public (before the slug 301, so ids do not leak) and preview only for poster, caretaker or `listing.verify` via new `auth_optional` middleware (`private, no-store`, noindex); probation cap enforced in `ListingService` against the DB (5/24h probation, 50 trusted, poster row locked, deletes still count, 429 + Retry-After); `_seed_photos.php` (wiped all `listing_photos`, no env guard) folded into `demo:seed` with `_thumb` files. 343 tests, PHPStan clean |
| S1 | SEO: groundwork | Seo head object in `base.twig`, breadcrumbs, `/l/{id}/{slug}` with 301 on a wrong slug, listing JSON-LD, generated robots.txt, staging `Disallow: /` + `X-Robots-Tag: noindex` | A listing passes Google's Rich Results Test; staging robots.txt blocks everything | 🟢 2026-12-06 · every page sets one `Seo` object (title, description, canonical, robots, OG, JSON-LD) rendered by `base.twig`; `/l/{id}` carries `Residence`/`Place`+`Offer` and `BreadcrumbList` JSON-LD (escaped via `JSON_HEX_TAG|AMP|UNESCAPED_SLASHES`), live pages `index, follow`, taken ones `noindex` then 410 after `seo.taken_grace_days` (30); `/` has `Organization`+`WebSite`, `/map` is `index, follow` bare / `noindex` filtered; `robots.txt` is generated — non-prod `Disallow: /` and `X-Robots-Tag: noindex` on every response via `SecurityHeaders` |
| S2 | SEO: landing pages | `/{type}-for-rent-in-{area}` · `/{type}-to-let-in-{area}`, server-rendered cards, `seo_pages` + `seo:refresh` cron, index gate (≥3 live, 14 days at zero to drop), sitemap.xml, homepage sections, `/map` | curl shows the H1, canonical and cards; an empty pair is `noindex` and absent from the sitemap; the wrong wording 301s | 🟢 2026-12-06 · `SeoPageResolver` parses `/{type}-{wording}-in-{area}` → type+area (301 on alias/wrong wording, real 404 on unknown); landing template renders H1, live-count/rent-range summary, cards, ItemList JSON-LD, FAQ-free facts, related links, empty state with same-type links into neighbouring areas; `/areas/{slug}` guide pages (alias→301); `seo_pages` one row per type×area, `seo:refresh` recounts live (batch upsert, ~3s for 2068 pairs) and applies the gate (≥3 indexable, thin drops, zero keeps 14-day grace); sitemap.xml built by refresh into var/cache (home, /map, area guides, indexable landings, live listings); homepage gained Popular Searches + Browse by Area chips; query params allow-listed (unknown → 301 clean); all under `rate:public.read`, catch-all registered last. `SeoDatabaseTest` covers resolver outcomes, gate transitions, refresh counts and sitemap contents |
| M12 | FieldOps | field-agent pages, GPS-stamped onboarding, consent SMS | Agent creates building + caretaker; consent YES arrives (log in dev); listing goes live with Field verified badge | 🟢 2026-12-06 · over HTTP: anon `GET /field` → 303 `/login?next=%2Ffield`; agent sign-in (phone → SMS code → TOTP enroll) lands on `next`; `GET /field` + `/field/onboard` 200; `POST /field/onboard` → 303 `?sent=1&sms=1`, `field_onboardings` row `awaiting` + building + `pending_review` listing; consent SMS queued (quiet-hours delay) → `notifications.log`; `POST /hooks/sms/inbound` `YES` → `notification.inbound` job → row `consented` + `consents` row, listing → `active` + `field_verified_at`, page shows "Field verified"; `FieldOpsDatabaseTest`: onboard queues SMS + pending listing, YES → consented + live + verified, NO → declined + stays pending |
| M13 | Renewals | 7-day check, one open question per phone, `/r/{token}` link page, `reminders:send` | Reply `1` resets `last_verified_at`; reply `2` marks taken; GET on `/r/{token}` changes nothing | ⚪ |
| M14 | Reports | report endpoint, two-report dispute, viewing-fee flag | Two `taken` reports hide the listing (`disputed`); caretaker SMS goes out; `1` restores it | ⚪ |
| M15 | Leads | `/l/{id}/reveal`, `lead_events` | Reveal returns the phone number, writes a lead event, and 429s past the limit | ⚪ |
| M16 | Moderation | probation queue, content filter, duplicate/phash check | A probation listing is `pending_review`; a description containing a phone number is rejected | ⚪ |
| M17 | Admin | back office, suspend, audit views | Admin suspends a user; the action lands in `audit_logs` | ⚪ |
| S3 | SEO: area guides | Area guide editor in admin, `/areas/{slug}`, landmark pages | An edited guide shows on `/areas/ruaka` | ⚪ |
| P2 | Phase 2, after launch | Places + location facts, Alerts, WhatsApp channel, EmailChannel (SES) | Out of MVP scope | ⚪ |

## Notes

- **SEO (S0–S3):** S0 must land with or before M10, so buildings never store free-text areas. Search intent (rent, to let, affordable, near me) lives in copy, not URLs; see DESIGN §15 and decisions #7–8.
- **Areas still to place (field team):** Muthaiga North, Golf Course, Miotoni, Mugumoini, Nyayo Estate, Seasons, Gacharage, Joyland, Lower Kabete, Ondiri, Nderi, Ngecha, Kamandura, Nyambari, Rukuma, Githirioni, Kanjai, Gathiruini, Gwa Kairu, Gatong'ora, Mugutha, Githurai 45, Highpoint, Matangi, Landless, Kiganjo, Biafra, Majengo (Thika), Section 9, Madaraka (Thika), Ngoliba, Githobokoni, Kairi. Add a `query` or a `manual` centre in `areas.json`, then `areas:geocode --retry` and `areas:seed`. Also check the 19 `approximate` centres on the ground.
- **M4 follow-up (fixed in M5):** `POINT` columns had no SRID, so MySQL 8 ignored the spatial index. Migration `0042_set_point_srid` sets SRID 4326 on both engines.
- **Spatial SQL:** MySQL and MariaDB read SRID 4326 axes in opposite order. Build every spatial query through `App\Shared\Support\Geo\SpatialSql`; never hand-write `ST_GeomFromText`, `ST_X` or `ST_Y`.
- **Integration tests** (`tests/Integration`) need a migrated, seeded database; they skip when none is reachable. CI migrates and seeds before PHPUnit.
- **Queue:** only job names listed in `config/queue.php` can be queued or run; handlers must be idempotent. Workers exit after an hour or 128 MB by design: run them under systemd/supervisord with automatic restart, and stop them with SIGTERM so the current job finishes. Job timeouts and signals need `pcntl` (Linux); on Windows they are off.
- **Open (queue tests vs a live worker):** while a `queue:work` polls the same database, `JobRepositoryTest` fails now and then (its own claim skips its job). Measured: with a worker polling, 3–4 of 30 claims on another queue skip a free job for one poll; with no worker, 0 of 30. Harmless in production (the job is taken on the next poll), but the M6 tests assume a quiet `jobs` table. Run tests with no worker on that database (CI never has one); a separate test database would remove it for good.
- **Audit:** `audit_logs` rejects UPDATE and DELETE via triggers (migration `0044`). Audit-writing tests run inside rolled-back transactions; running `queue:heartbeat` by hand leaves a real row, which is intended.
- **UI format (applies to all new pages):** orange brand `#ea580c` (`APP_COLOR`), green accent `#16a34a` for verified/live states. Pages extend `base.twig` (branded header, `nav_active` for the active link, `footer` block = green trust strip). Components: `icon.twig` (Lucide sprite `/assets/icons.svg`, `i-{name}`), `badge.twig`, `money.twig`, `card.twig`, `listing-card.twig` (horizontal: media + specs + CTA), `toast.twig`, `skeleton.twig`. Layout: `.page` container, `.card`, `.section-head`, `.u-*` utilities; forms use `.field` + `csrf_field()`; `.pin-map` (pick) and `.home-map` (browse) map patterns, `.map-pin` DivIcons. CSP blocks inline `style=` attributes — use classes, never `style=` or `<style>`.
- **Listing page layout:** BuyRentKenya-style two-column — `.listing-head` (title + `.stat-cards`) → `.listing-layout` (`.listing-main` + sticky `.listing-side` contact card) on desktop, single column + sticky `.contact-bar` on mobile (bar hides ≥60rem). Gallery is `[data-gallery]` scroll-snap + thumbs/arrows via `gallery.js` (boot-registered); thumbs use the `photos/{id}_thumb.webp` keys the pipeline already writes. Amenities grid is built in `ListingsController::amenities()` from real building flags (gate/guard/cctv/parking/fibre/water) + listing fields. Reveal buttons share one `hx-target="closest .reveal-zone"` pattern — no duplicate IDs between sidebar and mobile bar.
- **Dev photos:** `demo:seed` uses the real images in `var/tmp-photos/` (gitignored) when present, re-encoded through GD to WebP plus `_thumb` variants (EXIF dropped), else draws placeholders (`--placeholders` forces them). It only ever touches demo rows; the old `_seed_photos.php` (which deleted every `listing_photos` row with no env check) is gone.
- **Frontend JS — NEVER per-page script tags:** `hx-boost` swaps `<body>` on navigation and swapped scripts never execute, so page-level `<script>` tags and inline `csp_nonce()` blocks silently die after boosted navs. All components are declarative (data attributes) and initialized by `public/assets/js/boot.js` — the only script `base.twig` loads — which runs on `DOMContentLoaded` + every `htmx:load`/`htmx:historyRestore`. New components: export an `initX(root)` from a module, scan with `scan(root, sel)` (`dom.js`), guard with `el.dataset.boot`, and register it in `boot.js`. Leaflet is lazy-loaded by boot.js only when `#map`, `.js-mini-map` or `.pin-map` exists. Beware: `hx-target` is INHERITED by boosted links inside it (a card link inside `hx-target="this"` swaps a whole page into the container) — put `hx-boost="false"` on containers that hold navigating links (`#listing-list` does this). Map pins are grid-clustered client-side (pins.js drawClustered, world-pixel cells, re-cluster on zoomend) so 500+ listings render ~20 markers; template buttons adopted into Leaflet control corners need DIRECT listeners (Leaflet stops propagation inside controls).
- **Notifications:** call `NotificationService::send()` only; it renders, applies opt-outs, the 5-a-day cap and quiet hours, and queues `notification.send` in the caller's transaction. Every template code needs a policy in `config/notifications.php`. Modules that answer SMS replies (Renewals, M13) register an `InboundRouter` in `notifications.routers`; unclaimed replies get the help text. `SMS_GATEWAY=log` is refused in production.
- **Storage:** S3 is not built yet (`STORAGE_DRIVER=s3` is refused); it lands with deployment, behind the same `Storage` interface plus a presigned-POST sign step. Run `uploads:prune` daily. Listings copy a ready upload into `listing_photos` (M11 done: `attachPhotos` sets `upload_sessions.attached_at`, `storage:move` drains `listing_photos`).
- **Accounts:** `sessions` is the signed-in-device registry (id = session id); the file store still holds session data. `auth` middleware requires a sessions row + idle window (30 min staff, 7 days others) and attaches `user`/`user_id` attributes; `perm:code` checks role permissions. Staff get TOTP at login (enrollment on first sign-in, secret sealed in `totp_secret_enc`). `user:create <phone> <first> <last> --role=…` bootstraps accounts. New numbers self-sign-up (name on the verify form) as probation caretakers.
- **Images** need PHP `gd` (with WebP), `exif` and `fileinfo`; `composer.json` and CI require them. GD needs about 5 bytes per pixel, so the processor raises `memory_limit` for a large photo (40 MP ≈ 260 MB) inside the worker.

## Local development

### 1. Local domain

Add to `C:\Windows\System32\drivers\etc\hosts` (run editor as admin):

```
127.0.0.1  kodihub.co.ke
```

Local runs plain HTTP on the same name; only the scheme differs from production:

```
php -S 127.0.0.1:80 -t public public/index.php
```

The trailing `public/index.php` is the router script. Without it the built-in server answers its own 404 for any missing path with a file extension, such as `/files/photos/….webp`, instead of passing it to the app.

Browse `http://kodihub.co.ke`. If port 80 is taken (IIS, another server), run on `8000` and use `http://kodihub.co.ke:8000` everywhere, `APP_URL` included.

Two consequences of HTTP locally:

- `SESSION_SECURE=false` and no HSTS when `APP_ENV=local`. `Secure` cookies and HSTS only work over HTTPS.
- Once production sends HSTS, any browser that visited the real site will force HTTPS for `kodihub.co.ke`. Test in a separate browser profile then, or clear the entry via `chrome://net-internals/#hsts`.

### 2. Services on this machine

| Need | Options on Windows |
|---|---|
| PHP 8.2 + Composer | Native install; extensions: pdo_mysql, redis, gd, sodium |
| MariaDB 10.6+ / MySQL 8 | XAMPP ships MariaDB; `docker compose up -d` gives MySQL 8.4 on `3307` + MariaDB 10.6 on `3310` |
| Redis | `php_redis` 6.3 already enabled on XAMPP; a server already answers on `127.0.0.1:6379` (`docker compose up -d redis` maps a spare on `6380`) |

CI: `.github/workflows/ci.yml` runs lint, `composer audit`, PHPStan 8 and PHPUnit on PHP 8.2 + 8.4 against both `mysql:8.4` and `mariadb:10.6` with a real Redis service.

### 3. `.env` for local

```
APP_ENV=local
APP_URL=http://kodihub.co.ke
SESSION_SECURE=false          # local only: plain HTTP cannot carry Secure cookies
STORAGE_DRIVER=local          # mysql to exercise the BLOB driver
SMS_GATEWAY=log               # LogGateway appends to var/notifications.log
UPLOADS_ALLOW_ANONYMOUS=true  # until M9: upload photos at /dev/upload without signing in
EMAIL_GATEWAY=log
MAP_TILE_URL=                 # public OSM tiles, dev only (§14 decision 6)
TURNSTILE_SITE_KEY=1x00000000000000000000AA      # Cloudflare always-pass test pair
TURNSTILE_SECRET=1x0000000000000000000000000000000AA
```

### 4. Testing without real providers

| What | How |
|---|---|
| Outbound SMS / email | `LogGateway` appends each Message to `var/notifications.log`; read login codes and renewal URLs from there |
| Outbound test | `php bin/console notify:test +254712345678 [template]`, then `queue:work --stop-when-empty` |
| Inbound SMS reply | `curl -X POST http://kodihub.co.ke/hooks/sms/inbound --data-urlencode "id=ATXid_test1" --data-urlencode "from=+254712345678" --data-urlencode "text=KODI 1"` (dev allows 127.0.0.1 and no secret; `id` must be new each time) |
| Delivery report | `curl -X POST http://kodihub.co.ke/hooks/sms/delivery -d "id=<ref from the log line>&status=Success"` |
| Photo upload | Open `/dev/upload`, pick a photo, keep `queue:work` running; the processed WebP shows on the page |
| Renewal link | Copy the `/r/{token}` URL from the log; GET shows the buttons, POST answers |
| Demo data | `php bin/console demo:seed --reset` (default `--count=140`, `--no-photos` to skip images, `--placeholders` to ignore `var/tmp-photos`), then `seo:refresh`. Refuses unless `APP_ENV` is local/development/testing; demo caretakers use `@demo.kodihub.invalid` emails and `+254700000NNN` phones, and `--reset` removes only them and what hangs off them (rows + photo files) |
| Queue | Terminal 2: `php bin/console queue:work`; `php bin/console reminders:send` runs the cron by hand |
| Rate limits | Loop `curl` against an endpoint; expect `429` + `Retry-After` |
| Real provider smoke test (later) | `cloudflared tunnel` or ngrok for a public URL, plus Africa's Talking sandbox credentials |

### 5. Verification per milestone

- Unit: PHPUnit. Static: PHPStan level 8. Both run in CI.
- Each "Done when" cell above is the manual check; run it on `http://kodihub.co.ke` before flipping a row to 🟢.
