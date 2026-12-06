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
| M9 | Accounts | users, roles/permissions, login codes, sessions, TOTP for staff, trust score | Full login round-trip using the code from the dev log; 5 wrong codes lock the phone | ⚪ |
| M10 | Buildings | model, repository, service, caretaker pages | A caretaker saves a building with `POINT` location; another caretaker gets 403 editing it | ⚪ |
| M11 | Listings | public map, listing page, `/api/listings`, `map.js`, `filters.js` | Map shows live pins only; moving the map refreshes cards + pins; move-in cost is visible on the card and the page | ⚪ |
| M12 | FieldOps | field-agent pages, GPS-stamped onboarding, consent SMS | Agent creates building + caretaker; consent YES arrives (log in dev); listing goes live with Field verified badge | ⚪ |
| M13 | Renewals | 7-day check, one open question per phone, `/r/{token}` link page, `reminders:send` | Reply `1` resets `last_verified_at`; reply `2` marks taken; GET on `/r/{token}` changes nothing | ⚪ |
| M14 | Reports | report endpoint, two-report dispute, viewing-fee flag | Two `taken` reports hide the listing (`disputed`); caretaker SMS goes out; `1` restores it | ⚪ |
| M15 | Leads | `/l/{id}/reveal`, `lead_events` | Reveal returns the phone number, writes a lead event, and 429s past the limit | ⚪ |
| M16 | Moderation | probation queue, content filter, duplicate/phash check | A probation listing is `pending_review`; a description containing a phone number is rejected | ⚪ |
| M17 | Admin | back office, suspend, audit views | Admin suspends a user; the action lands in `audit_logs` | ⚪ |
| P2 | Phase 2, after launch | Places + location facts, Alerts, WhatsApp channel, EmailChannel (SES) | Out of MVP scope | ⚪ |

## Notes

- **M4 follow-up (fixed in M5):** `POINT` columns had no SRID, so MySQL 8 ignored the spatial index. Migration `0042_set_point_srid` sets SRID 4326 on both engines.
- **Spatial SQL:** MySQL and MariaDB read SRID 4326 axes in opposite order. Build every spatial query through `App\Shared\Support\Geo\SpatialSql`; never hand-write `ST_GeomFromText`, `ST_X` or `ST_Y`.
- **Integration tests** (`tests/Integration`) need a migrated, seeded database; they skip when none is reachable. CI migrates and seeds before PHPUnit.
- **Queue:** only job names listed in `config/queue.php` can be queued or run; handlers must be idempotent. Workers exit after an hour or 128 MB by design: run them under systemd/supervisord with automatic restart, and stop them with SIGTERM so the current job finishes. Job timeouts and signals need `pcntl` (Linux); on Windows they are off.
- **Queue locking (measured):** a worker's `FOR UPDATE SKIP LOCKED` claim also locks the index record just past its queue's range, even under READ COMMITTED. With a worker polling, ~10 % of claims on the queue that sorts next skip a free job for one poll. Harmless in production (picked up on the next poll); `JobRepositoryTest` uses `0_test_…` queue names so a running `queue:work` cannot disturb it.
- **Audit:** `audit_logs` rejects UPDATE and DELETE via triggers (migration `0044`). Audit-writing tests run inside rolled-back transactions; running `queue:heartbeat` by hand leaves a real row, which is intended.
- **Notifications:** call `NotificationService::send()` only; it renders, applies opt-outs, the 5-a-day cap and quiet hours, and queues `notification.send` in the caller's transaction. Every template code needs a policy in `config/notifications.php`. Modules that answer SMS replies (Renewals, M13) register an `InboundRouter` in `notifications.routers`; unclaimed replies get the help text. `SMS_GATEWAY=log` is refused in production.
- **Storage:** S3 is not built yet (`STORAGE_DRIVER=s3` is refused); it lands with deployment, behind the same `Storage` interface plus a presigned-POST sign step. Run `uploads:prune` daily. Listings (M11) must copy a ready upload into `listing_photos`, set `upload_sessions.attached_at`, and extend `storage:move` to `listing_photos`.
- **Accounts (M9) follow-ups:** add the auth middleware to `/uploads/*`, then remove `UPLOADS_ALLOW_ANONYMOUS`; add `Recipient::user()`.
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
| Queue | Terminal 2: `php bin/console queue:work`; `php bin/console reminders:send` runs the cron by hand |
| Rate limits | Loop `curl` against an endpoint; expect `429` + `Retry-After` |
| Real provider smoke test (later) | `cloudflared tunnel` or ngrok for a public URL, plus Africa's Talking sandbox credentials |

### 5. Verification per milestone

- Unit: PHPUnit. Static: PHPStan level 8. Both run in CI.
- Each "Done when" cell above is the manual check; run it on `http://kodihub.co.ke` before flipping a row to 🟢.
