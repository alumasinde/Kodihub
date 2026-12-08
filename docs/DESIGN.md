# KodiHub — System Design

> Version 5 · 2026-12-06 · Status: design (not yet built)
> The product name is configurable. "KodiHub" is the default value of `APP_NAME`.

---

## 1. Product

KodiHub is a map of houses and shops for rent where every pin was confirmed vacant in the last 7 days. It launches in one corridor (Ruaka – Two Rivers – Rosslyn), with a field team signing up caretakers on the ground.

### Principles

1. **Trusted supply comes first.** Every feature either brings in real vacancies or keeps out fake and stale ones.
2. **Show the full cost.** Renters see the total move-in cost before they travel to a viewing.
3. **Works on any phone.** Caretakers can manage listings entirely by SMS.
4. **Facts, not claims.** The app works out location facts itself; it doesn't ask landlords to describe their own location.
5. **Enterprise-grade by default.** Security, rate limiting and anti-spam are part of Core, not a later phase.

### Features

| Feature | Purpose |
|---|---|
| Map of verified listings | Only listings confirmed vacant in the last 7 days are shown |
| 7-day SMS renewal | Caretaker replies "1 = vacant, 2 = taken"; a link is the fallback |
| Move-in cost breakdown | Rent + deposit + water and power deposits + agent fee = total |
| Renter "Report taken" | Two reports hide the listing until the caretaker confirms |
| Trust badges | Direct, Free viewing, Field verified (strict rules, §13) |
| Location facts | Distances to stages and anchor businesses, worked out from mapped places |
| Lead tracking | Call and WhatsApp taps are logged: demand data and proof for landlords |
| Field team onboarding | Internal team signs up caretakers with GPS-stamped photos |
| Alerts (Phase 2) | "Tell me when…" by WhatsApp or SMS |

**Dropped:** public Snap-a-sign with credits (fraud, moderation load, no consent) and the self-reported foot-traffic score.

---

## 2. Branding (config only)

```
APP_NAME=KodiHub
APP_TAGLINE="Verified vacancies. Real move-in costs."
APP_COLOR=#0f766e
APP_URL=https://kodihub.co.ke
LAUNCH_AREA="Ruaka – Two Rivers – Rosslyn"
MAP_CENTER=-1.2085,36.7880
MAP_ZOOM=14
MAP_TILE_URL=https://api.maptiler.com/maps/streets/{z}/{x}/{y}.png?key=...
SMS_SENDER_ID=KODIHUB
SMS_KEYWORD=KODI
```

- Twig gets the `app` global, so templates use `{{ app.name }}`.
- SMS text lives in `config/messages.php` and uses `app.name`.
- Code uses the `App\` namespace and generic table names. The brand never appears in code.

---

## 3. Stack

| Area | Choice |
|---|---|
| Language | PHP 8.2+, `declare(strict_types=1)`, PSR-4 via Composer |
| Views | `twig/twig` (cache on in production, autoescape on) |
| Frontend | HTMX + Alpine.js + Leaflet, vendored static files (no npm, no build step); native ES modules (§5) |
| Routing | `nikic/fast-route` (cached route table) |
| Config | `vlucas/phpdotenv` |
| Database | MySQL 8 / MariaDB 10.6+ via PDO (no ORM) |
| Files | Cloudflare R2 (S3-compatible API, signed in-house with SigV4, no SDK); MySQL BLOB and local disk drivers as alternatives |
| Cache / rate limiting | Redis via the phpredis extension (no Composer package) |
| Queue | MySQL `jobs` table with `SELECT … FOR UPDATE SKIP LOCKED` |
| SMS | Africa's Talking (two-way), behind the Notifications module |
| WhatsApp | Meta WhatsApp Cloud API, direct (Phase 2) |
| Email | Not chosen yet (not AWS SES); nothing sends email today |
| Bot check | Cloudflare Turnstile (HTTP call, no package) |
| Map | Leaflet + MapTiler tiles (OpenStreetMap data); public OSM tiles in development only |
| Hosting | AWS `af-south-1`: EC2 (Nginx + PHP-FPM), RDS MariaDB, ElastiCache Redis; files on Cloudflare R2; Cloudflare in front *(hosting to be revisited: no longer tied to AWS)* |
| Dependency container | Home-made, explicit factories in `config/services.php` (no autowiring) |
| Quality | PHPStan level 8, PHPUnit, `composer audit` in CI |

**Speed:** OPcache with preload, `composer dump-autoload --classmap-authoritative`, Twig cache, cached routes, spatial indexes, lookup tables cached in memory, and no ORM.

---

## 4. Architecture

### Folders

```
app/
  Core/
    Kernel.php            # Boots config, container, middleware, routes
    Container.php         # Explicit container; factories in config/services.php
    Database.php          # PDO factory
    View.php              # Twig factory + globals
    Http/                 # Request, Response, Middleware pipeline
    Security/             # Csrf, RateLimiter, SecurityHeaders, TrustedProxy, Hasher, Turnstile
  Shared/
    Lookups/              # LookupRepository, LookupService (cached)
    Storage/              # Storage interface, R2/MySQL/Local drivers, SigV4, ImageProcessor
    Notifications/        # SMS, WhatsApp, email: channels, gateways, webhooks (§9)
    Queue/                # Job, JobRepository, Worker
    Audit/                # AuditLogger
    Support/              # Phone (E.164), Clock, Geo, PublicId
    View/                 # Shared Twig layout and components (§5)
  Modules/
    Accounts/             # Users, roles, permissions, login codes, TOTP, trust score
    Buildings/            # Compound/plaza: location, water, security, fibre
    Listings/             # Vacant unit: map, search, details, move-in cost
    Renewals/             # 7-day SMS/link check
    Reports/              # Renter reports
    Leads/                # Call/WhatsApp taps, phone reveal
    Places/               # Mapped stages/anchors, works out location facts
    Seo/                  # Areas, landing pages, sitemap, robots.txt (§15)
    FieldOps/             # Internal field team pages
    Moderation/           # Probation queue, content filter, duplicate checks
    Alerts/               # Phase 2
    Admin/                # Back office
config/   app.php database.php storage.php security.php messages.php modules.php services.php
public/   index.php assets/            # The only web root; assets = vendor/, css/, js/, icons.svg (§5)
database/ migrations/ seeds/
bin/      console                      # migrate, queue:work, reminders:send, storage:move
tests/
```

### Module layout

```
Modules/Listings/
  Listing.php               # Model
  ListingRepository.php     # SQL only
  ListingService.php        # Business rules
  ListingController.php     # Twig pages
  ListingApiController.php  # JSON for the map
  Requests/                 # Typed, validated input DTOs
  routes.php
  templates/
```

### Rules

- Modules call each other's **services only**, never another module's repository.
- `config/modules.php` turns modules on or off.

### Layers

| Layer | Does | Never does |
|---|---|---|
| Model | Data plus small checks and calculations | SQL, HTTP |
| Repository | SQL in, models out (prepared statements only) | Rules |
| Service | Rules, workflows, ownership checks, calls to other modules | SQL, HTML |
| Controller | Validated request in, call a service, Twig or JSON out | Logic |

### Comment style: short and clear

```php
final class Listing
{
    // Total cash needed to move in.
    public function moveInCost(): int
    {
        return $this->rent * (1 + $this->depositMonths)
            + $this->waterDeposit + $this->powerDeposit + $this->agentFee;
    }
}
```

---

## 5. Frontend

Server-rendered Twig pages enhanced with small vendored JavaScript files. There is no npm and no build step. Every page works without JavaScript first; scripts only make it faster and smoother (progressive enhancement).

### Libraries (vendored, pinned, immutable)

| File | Size | Purpose |
|---|---|---|
| `htmx.min.js` | ~14 KB | Partial page swaps, form POSTs without reloads |
| `alpine.min.js` | ~15 KB | Local UI state: drawers, modals, tabs, galleries |
| `leaflet.js` + `leaflet.markercluster.js` | ~40 KB | Map and pin clustering |

Files live under `public/assets/vendor/{name}/{version}/` and are served with far-future cache headers. Upgrading means adding a new version directory, never editing in place. Total JS budget: under 100 KB compressed including vendor files.

### Structure

```
public/assets/
  vendor/               # pinned third-party files, immutable
  css/app.css           # hand-written: design tokens, base, components, pages
  js/
    map.js              # Leaflet init, pins, debounced bbox fetch
    filters.js          # filter chips and drawer
    upload.js           # presigned upload with progress bar
    ui.js               # toasts, dialogs, bottom sheet
  icons.svg             # SVG icon sprite (Lucide set), only the icons in use
```

- Scripts load as native ES modules (`<script type="module">`) or with `defer`. Nothing is inline, so the CSP nonce (§8) is rarely needed.
- CSS is hand-written in `app.css`, mobile-first, in this order: design tokens, base styles, components, page rules. `prefers-reduced-motion` is respected for every animation.

### Components

Shared Twig partials live in `Shared/View/templates/components/` (layout, card, badge, money, photo_gallery, filter_chip, icon, toast, skeleton). The `icon` component renders an `<svg><use href="/assets/icons.svg#i-{name}"/></svg>`; icons come from the sprite, never an icon font or an emoji.

### Fragment convention

- One URL serves both a full page and a fragment. Controllers check the `HX-Request` header and render `page.twig` or `fragments/{name}.twig`; both share the same component partials.
- Markup comes from the server as HTML. JSON is only for data JavaScript renders itself (map pins), always in a hidden element's `data-pins` attribute (`#pins-data` on page load, `#pins-update` in each list fragment). Never a response header (300 pins overflow proxy header limits) and never a `<script>` block: htmx runs with `allowScriptTags` off and strips scripts from every swap, boosted page loads included.
- `hx-boost` on internal links swaps `<body>`, so navigation feels instant and the map keeps its state.

### Interaction patterns

| Need | How |
|---|---|
| Navigation without reloads | `hx-boost` on links and forms |
| Filter or pan refresh | Debounced `GET /api/listings`: HTML fragment for the list (≤60 cards, "Showing N of M" note), pins (≤300) in `#pins-update[data-pins]` for `map.js`; the bbox is capped at 1° around its centre |
| Drawer, modal, tab, lightbox | Alpine `x-data`, or a few lines of vanilla |
| Report, reveal phone | POST returns an HTML fragment swapped into place |
| Upload with progress | `upload.js`, `fetch` + progress after `/uploads/sign` |
| Loading states | Skeleton components (`aria-busy` + CSS shimmer) |
| Page transitions | View Transitions API where supported; plain navigation otherwise |

### Mobile map UX

- Map first. On phones the listing list sits in a bottom sheet with peek, half and full states.
- Desktop: split view, list left, map right; hovering a card highlights its pin.
- Photo galleries use CSS `scroll-snap`; a lightbox opens on tap.
- The Call / WhatsApp / Report bar stays sticky on the listing page.

### Rules

- No npm, no bundler, no transpiler. If a modern browser cannot run the file as written, it does not ship.
- Forms and links must work with plain GET/POST before any script touches them.
- All JavaScript talks to the routes in §11; there are no frontend-only endpoints.

---

## 6. Database

### Conventions

- **No ENUM, no SET, no hard-coded status strings.** Every fixed list is a lookup table with a foreign key.
- **People always have `first_name` and `last_name`.**
- `id BIGINT UNSIGNED` is internal only. `public_id CHAR(26)` (a random, sortable ID) is used in URLs and the API.
- Audit columns: `created_at`, `updated_at`, `created_by`, `updated_by`, `deleted_at`.
- Phone numbers are stored in international format (`+2547XXXXXXXX`).
- utf8mb4 and strict SQL mode. All times in UTC.

### Lookup tables

All lookup tables share one shape:

```sql
CREATE TABLE listing_statuses (
    id         SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code       VARCHAR(40)  NOT NULL UNIQUE,   -- stable key used in code
    label      VARCHAR(80)  NOT NULL,          -- display text
    sort_order SMALLINT     NOT NULL DEFAULT 0,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1
);
```

| Lookup | Values (seeded) |
|---|---|
| `property_kinds` | house, shop |
| `property_categories` (+ `kind_id`) | bedsitter, studio, 1br, 2br, 3br, shop, stall, office, godown |
| `listing_statuses` | draft, pending_review, active, disputed, taken, archived, rejected |
| `water_sources` | county, borehole, mixed |
| `power_types` | token, postpaid, none |
| `fibre_providers` | safaricom, zuku, faiba, other |
| `place_types` | stage, supermarket, school, hospital, bank, market |
| `lead_channels` | call, whatsapp |
| `notification_channels` | sms, whatsapp, email |
| `notification_statuses` | queued, sent, delivered, failed, fell_back, suppressed |
| `renewal_channels` | sms, link |
| `renewal_answers` | vacant, taken |
| `report_reasons` | taken, viewing_fee, fake_photos, wrong_price, scam |
| `storage_drivers` | r2, mysql, local (s3: unused, kept for old rows) |
| `upload_statuses` | pending, uploaded, processing, ready, failed |
| `area_levels` | county, town ("Town / area": also Nairobi areas such as Westlands), estate |
| `roles` / `permissions` | caretaker, owner, agent, field_agent, moderator, admin / `listing.create`, `listing.verify`… |

In code, rows are referenced by `code` through constants (e.g. `ListingStatus::ACTIVE`). `LookupService` loads all lookup tables at most once per request and caches them in Redis (production, shared by all servers) or a JSON file (`LOOKUP_CACHE=file`, one server). Run `php bin/console lookups:clear` after editing a lookup table; `seed` does it automatically.

### Core tables

| Table | Key columns |
|---|---|
| `users` | public_id, **first_name, last_name**, phone_e164 (unique), email, phone_verified_at, totp_secret_enc, trust_score, suspended_at |
| `user_roles`, `role_permissions` | Role-based access control |
| `login_codes` | phone_e164, code_hash, expires_at, attempts, ip_hash |
| `sessions` | id, user_id, ip_hash, user_agent_hash, last_seen_at, expires_at |
| `consents` | user_id, purpose, channel, given_at, withdrawn_at |
| `areas` | slug (unique, URL-safe CHECK), name (unique per parent), parent_id, area_level_id, centre_lat + centre_lng (plain decimals: few rows, no spatial index, and seeds stay engine-neutral), radius_m, osm_ref (where the centre came from), guide (admin-written text), sort_order, is_active, is_managed (from `database/data/areas.json`) (§15) |
| `area_aliases` | area_id, name, slug (unique; shares the namespace with area slugs, so alias URLs can 301), is_managed (§15) |
| `buildings` | public_id, name, `location POINT SRID 4326` + SPATIAL INDEX, area_id (replaces free-text `area`), street, caretaker_user_id, water_source_id, water_days_per_week, has_gate, has_guard, has_cctv, has_parking |
| `building_fibre_providers` | building_id, fibre_provider_id |
| `building_place_distances` | building_id, place_type_id, place_id, distance_m |
| `listings` | public_id, building_id, category_id, status_id, floor, rent, deposit_months, water_deposit, power_deposit, agent_fee, viewing_fee, power_type_id, has_three_phase, frontage_m, description, posted_by, last_verified_at, field_verified_at |
| `seo_pages` | type_key (category or group), area_id, live_count, min_rent, max_rent, indexable, indexed_since, zero_since, refreshed_at; unique per type_key + area (§15) |
| `listing_photos` | listing_id, storage_driver_id, storage_key, mime, bytes, width, height, phash, gps_lat, gps_lng, taken_at, sort_order |
| `files` | key (PK), mime, bytes, `data LONGBLOB` (MySQL storage driver only) |
| `upload_sessions` | public_id, user_id (or session_hash before sign-in, local only), incoming_key, storage_driver_id, status_id, expires_at; results: result_key, thumb_key, width, height, phash, gps_lat, gps_lng, taken_at, failed_reason, attached_at |
| `renewals` | listing_id, channel_id, token_hash, sent_at, answered_at, answer_id |
| `notification_templates` | code, channel_id, locale (en, sw), body, provider_template_name, is_active |
| `notifications` | user_id or phone_e164/email, channel_id, template_id, template_code, status_id, provider_ref (unique), cost, fallback_of_id, queued_at, sent_at, delivered_at, failed_reason |
| `notification_suppressions` | channel_id, recipient (phone or email), reason (stop, bounce), created_at; unique per channel + recipient |
| `inbound_messages` | channel_id, sender, body, provider_ref (unique), matched_renewal_id, received_at |
| `contact_preferences` | user_id, preferred_channel_id, whatsapp_opt_in_at, quiet_hours_opt_out |
| `reports` | listing_id, reason_id, visitor_hash, note, created_at, resolved_at, resolved_by |
| `places` | place_type_id, name, `location POINT SRID 4326` + SPATIAL INDEX |
| `lead_events` | listing_id, channel_id, visitor_hash, created_at |
| `alert_subscribers` | **first_name, last_name**, phone_e164, consent_id |
| `alerts` | subscriber_id, bbox, kind_id, category_id, max_move_in |
| `jobs` | queue, payload JSON (job name + plain data, never a class name), attempts, available_at, reserved_at |
| `failed_jobs` | queue, job, payload, attempts, error, failed_at (`queue:failed`, `queue:retry`) |
| `audit_logs` | actor_user_id, action, entity_type, entity_id, ip_hash, user_agent, changes JSON, created_at (append-only) |

### Key queries

- **Map:** `MBRContains(:bbox, b.location) AND l.status_id = :active AND l.last_verified_at >= NOW() - INTERVAL 7 DAY`
- **"Live" is not a stored status.** It means `active` plus confirmed within 7 days, so no background job is needed to expire listings, and a late renewal brings a listing back instantly.

### Database users

- `app` — SELECT, INSERT, UPDATE, DELETE only.
- `migrator` — DDL rights; used only by `bin/console migrate`.

---

## 7. File storage (Cloudflare R2, MySQL or local disk, switchable)

```php
interface Storage
{
    public function driver(): string;                 // r2 | mysql | local
    public function put(string $key, string $contents, string $mime): void;
    public function get(string $key): string;          // throws FileNotFound
    public function has(string $key): bool;
    public function url(string $key): string;          // R2: the public photo domain; MySQL/local: /files/{key}
    public function delete(string $key): void;
}

interface DirectUploads                               // R2 only: the browser sends the file itself
{
    public function presignPut(string $key, string $mime, int $bytes, int $ttl): array; // {url, headers}
    public function head(string $key): ?array;         // {bytes, mime} or null when missing
}
```

```
STORAGE_DRIVER=r2                # r2 | mysql | local
R2_ACCOUNT_ID=                   # 32 hex characters, from the Cloudflare dashboard
R2_ACCESS_KEY_ID=                # an R2 API token: Object Read & Write, these two buckets only
R2_SECRET_ACCESS_KEY=
R2_BUCKET=kodihub-photos         # processed photos only; public through the custom domain below
R2_INCOMING_BUCKET=kodihub-incoming  # unchecked uploads; never public
R2_PUBLIC_URL=https://files.kodihub.co.ke
```

- The database stores only `storage_key` and `storage_driver_id`, never full URLs.
- Each photo remembers its driver, so drivers can change while files of both kinds exist.
- `bin/console storage:move local r2` copies processed photos across and updates the rows.
- **Why R2:** no egress fees (photos are most of the traffic), served by Cloudflare's CDN, which is already in front of the site, and S3-compatible.
- **No AWS SDK.** `R2Storage` signs requests itself with AWS Signature V4 (`SigV4`, about 150 lines, region `auto`, service `s3`) over the existing curl client. Only five calls are used: PUT, GET, HEAD, DELETE and a presigned PUT. Endpoint: `https://{account}.r2.cloudflarestorage.com/{bucket}/{key}` (path style).
- **Two buckets.** A public R2 custom domain exposes a whole bucket, so unchecked uploads never share a bucket with served photos: `incoming/…` keys go to `R2_INCOMING_BUCKET` (no public access, lifecycle rule deletes objects after 1 day), `photos/…` keys go to `R2_BUCKET` (public through `R2_PUBLIC_URL` only, never `r2.dev`). `url()` refuses any key that is not `photos/…`.
- Photos are written with `Cache-Control: public, max-age=31536000, immutable`; keys never change content.

### Upload flow with R2 (fast: the browser uploads straight to R2)

```
1. POST /uploads/sign  size=…&type=…   server checks the user, rate limit, open-upload count, the declared size
                                       (≤ 8 MB) and type (JPEG, PNG, WebP), then returns a presigned PUT for
                                       incoming/{random} in the private bucket. Content-Type and Content-Length
                                       are signed, so R2 refuses any other type or size; it expires in 5 min.
2. Browser → R2  PUT                   the file goes straight to the bucket, not through PHP (no cookies, no CSRF
                                       token sent to Cloudflare)
3. POST /uploads/complete              server HEADs the object: it must exist, match the declared size and type
                                       and be ≤ 8 MB, else it is deleted and the upload fails. Then ProcessPhoto
                                       is queued.
4. Worker                              reads the incoming file (signed GET), then exactly as below
5. Listing (M11) copies the result into listing_photos and sets attached_at
```

Worker steps (every driver):
- check the real file type and dimensions before decoding (max 40 MP, blocks decompression bombs)
- read GPS from EXIF (for Field verified), then strip all EXIF
- re-encode with GD to WebP at 1280 px and a 320 px thumbnail (destroys any hidden payload)
- perceptual hash for duplicate detection
- write to photos/{upload public_id}.webp and …_thumb.webp, delete the incoming/ file

Upload statuses: `pending` (signed) → `uploaded` → `processing` → `ready` | `failed`. Every step is idempotent: a double-click on complete or a re-run of the job changes nothing. Another owner's upload answers 404, exactly like a missing one.

### Upload flow with MySQL or local disk

Same four steps; step 2 is `POST /uploads/{id}/file` (multipart, CSRF header) instead of R2. PHP checks size, real type and dimensions in the request, stores the file under `incoming/`, and the worker re-encodes it exactly as above. `GET /files/{key}` serves only `photos/…webp` keys (never `incoming/`), with `nosniff`, `Cache-Control: immutable` and an ETag. `bin/console storage:move mysql local` (or back) moves processed photos and updates their driver.

Until Accounts (M9), `UPLOADS_ALLOW_ANONYMOUS=true` lets a local browser session own an upload (stored as a keyed hash of the session id). It is ignored in production, where uploads need a signed-in user.

### Upload rules

- Random file keys only; the user's filename is never used.
- Unchecked files live only in the private incoming bucket; only re-encoded WebP photos are ever public.
- The R2 API token can read and write only the two buckets (no account-level token); it lives only in `.env` and is never logged.
- At most 20 open (unattached) uploads per owner per day. `uploads:prune` (daily cron) deletes abandoned and rejected uploads and processed photos not attached to a listing within 2 days.
- Rejected files are written to `audit_logs` (`upload.rejected`).
- **Config checks at boot:** with `STORAGE_DRIVER=r2` every `R2_*` value is required, the account id must be 32 hex, bucket names must be valid and different, and in production `R2_PUBLIC_URL` must be an `https` custom domain (not `r2.dev`).
- **Content-Security-Policy:** with R2, `connect-src` adds the account's `r2.cloudflarestorage.com` host (the PUT) and `img-src` adds `R2_PUBLIC_URL`.

### R2 setup (ops, once)

1. Create the buckets `kodihub-photos` and `kodihub-incoming` (location hint: Africa or Europe, whichever is offered *(verify)*).
2. `kodihub-photos`: connect the custom domain `files.kodihub.co.ke`; leave `r2.dev` access off.
3. `kodihub-incoming`: no public access; lifecycle rule "delete objects 1 day after upload"; CORS:
   ```json
   [{"AllowedOrigins": ["https://kodihub.co.ke"], "AllowedMethods": ["PUT"],
     "AllowedHeaders": ["content-type"], "MaxAgeSeconds": 3600}]
   ```
4. Create an R2 API token: Object Read & Write, limited to these two buckets. Put the values in `.env`.
5. `php bin/console storage:check` writes, reads and deletes a test object in both buckets and checks the public URL.
6. Switch `STORAGE_DRIVER=r2`, then `php bin/console storage:move local r2` (or `mysql r2`) for photos already stored.

---

## 8. Security

### Request pipeline (middleware, in order)

```
TrustedProxy → SecurityHeaders → RateLimit → Session → Csrf → Auth → Permission → Controller
```

### SQL injection

| Control | Detail |
|---|---|
| Prepared statements only | PDO with `EMULATE_PREPARES=false`; every value is bound |
| Column and table names | Sort and filter columns come from fixed lists in code, never from input |
| Enforced in CI | PHPStan level 8 plus a check that fails on string-built SQL or `->query($var)` |
| Least privilege | The app's DB user has no DDL rights |

### Input and output

- **Request DTOs:** each endpoint has a typed request class that rejects unknown fields and checks lengths, number ranges, coordinates and phone format.
- **Twig:** autoescape on; `|raw` is never used on user content.
- **CSP with nonces:** no inline scripts unless they carry the nonce.
- **Security headers:** HSTS, `frame-ancestors 'none'`, `X-Content-Type-Options: nosniff`, strict Referrer-Policy, and a Permissions-Policy allowing only `geolocation=self` and `camera=self`.
- **JSON:** sent with `JSON_THROW_ON_ERROR` and the correct `Content-Type`.

### Authentication and access

- **Who signs in how:** caretakers (and owners, agents) and **field agents** use their phone and an SMS code; field agents then add an authenticator code. **Office staff (admin, moderator, editor)** use email + password, then an authenticator code, and **never** the phone: a code request for an office staff number sends no SMS (the page looks the same, so it does not reveal staff numbers) and such a number cannot verify.
- **Login codes:** 6 digits, stored as an HMAC hash, valid 5 minutes. 5 wrong tries **across all codes sent to a phone in 30 minutes** lock it for 30 minutes (a fresh code does not reset the count). The live code row is read `FOR UPDATE` while it is checked, so parallel guesses count one by one and a right code works exactly once (two tabs cannot both sign in, two first sign-ins cannot create two accounts). Names for a new number are checked before the code, so a missing name never burns it. Pasted codes may contain spaces or dashes. "Send a new code" on the code page goes only to the number already in the session, unlocks after 60 seconds (counted down on the page) and stays inside the same caps. A suspended account gets its own message.
- **SMS-pumping protection:** only `+254` numbers, Turnstile before any code is sent, and caps per phone, per IP and per day. The per-phone rate limit keys on the digits of the number (last 9), so `0712…`, `+254712…` and `0712 345 678` share one budget; the code table enforces the same 1 a minute / 5 an hour per phone again on the server side.
- **Sessions:** Secure, HttpOnly, SameSite=Lax; a new session ID on login; idle timeout of 30 minutes for staff and 7 days for caretakers; an **absolute age** of 12 hours for staff and 30 days for caretakers, however active (a stolen cookie kept warm still dies); **staff sessions are bound to the browser** that signed in (keyed user-agent hash), so a staff cookie replayed from another browser is dropped. The same checks decide whether public pages show the account menu. Users can sign out other devices.
- **Staff:** the second factor is always an authenticator-app code (TOTP), enrolled on first sign-in; one step of clock drift either way. **Each code works once** (RFC 6238 §5.2): the accepted time step is stored in `users.totp_last_step` by one atomic `UPDATE … WHERE totp_last_step < :step`, so a code seen over a shoulder or replayed (even by two racing requests) fails, and so does any older code. Optional IP allowlist for `/admin`.
- **Office staff accounts are created only on the server**, never from a web page: `php bin/console staff:create <email> <first> <last> --role=admin|moderator|editor --phone=<+2547…>` (the phone only receives security alerts). It prints a **one-time setup link** (`/staff/setup/{token}`, 256-bit token, only its keyed hash stored, 48 hours, one use, sent with `Referrer-Policy: no-referrer`) where the person picks their own password and then enrolls the authenticator, so a password never passes through a terminal or another admin. `staff:reset <email> [--totp]` clears the password (and authenticator), ends every session, texts the owner and prints a new link. `staff:roles <email> <roles|none>` is the only way to grant or remove an office role (refuses to remove the last admin). The back office edits caretaker-side roles only (caretaker, owner, agent, field agent) and keeps office roles untouched, so a stolen admin session cannot mint admins. `user:create` makes phone accounts only.
- **Staff passwords:** Argon2id (`password_hash`, rehashed on sign-in when the cost changes); 12–128 characters, no composition rules, but common passwords and ones built from the name, email or phone are refused. One message for every failure (unknown email, wrong password, locked, suspended, not staff), and an unknown email still costs a hash check, so nothing reveals which emails have accounts. 5 wrong in a row lock sign-in for 30 minutes and text the owner (`password_locked`, capped). Rate limits: 5 per 5 minutes and 20 per hour per IP, 10 per hour per email. Set or changed only at `/account/security` with a fresh TOTP code; saving signs out every other device, audits `user.credentials_changed` and sends `password_changed` (critical). Forgot it: `staff:reset` on the server issues a new setup link. Field agents and caretakers have no password; a hash on their row is ignored.
- **Access control:** role-based permissions. **Ownership is checked in the service layer:** a caretaker can only edit their own buildings and listings.
- **CSRF:** a token on every POST form; webhooks are excluded and verified separately.
- **Search input:** every query is a bound parameter. Text that goes into `LIKE` is escaped (`Shared\Support\Like`: `%`, `_` and `\` are literal, capped at 100 characters), so `%` does not mean "every row". Back-office page numbers are capped at 1000.
- **Messages on admin pages** come from the server, never from the URL: an action's error rides in the session and is shown once, so a crafted link cannot print its own text on a trusted page.
- **Secrets:** `.env` sits outside `public/`. Secret fields (such as TOTP secrets) are encrypted with `APP_KEY` (libsodium).

### Rate limiting

- Redis with a sliding window.
- Requests are counted per user ID, or per IP (/64 block for IPv6) when signed out.
- Over the limit returns `429` with `Retry-After`.
- Cloudflare rate-limiting rules and Nginx `limit_req` sit in front as the first line of defence.

| Action | Limit |
|---|---|
| Send login code | 1 per 60 s, 5 per hour per phone; 10 per hour per IP |
| Verify login code | 5 per code; 20 per hour per IP |
| Map API | 120 per minute per IP |
| Reveal caretaker phone | 20 per hour per visitor |
| Report a listing | 1 per listing, 5 per day per visitor |
| Create listing | 5 per day on probation; 50 per day once trusted |
| Upload a photo | 30 per hour per user |
| Back-office searches (users, audit) | 120 per minute, 2000 per hour per user |
| Back-office and moderation writes, building writes | `admin.write` 30 per minute; buildings use `my.write` |
| Provider webhooks (SMS, WhatsApp, SES) | Signature or secret checked, allowed IPs, duplicates ignored (`provider_ref` is unique) |
| Notifications per recipient | Max 5 non-login messages per day; login codes limited as above |

### Anti-spam and anti-fraud

1. **Only verified phones can post.** New accounts start on **probation**: listings go to `pending_review` until 3 have been approved.
2. **Phone numbers are never in HTML or the API.** "Call" sends a rate-limited, logged POST that returns the number. This stops scrapers and spam calls.
3. **Content filter:** descriptions can't contain phone numbers, links, or phrases like "pay viewing fee" or "send to till".
4. **Duplicate detection:** same building, category and rent; photo perceptual hashes catch the same image reused across accounts.
5. **Trust score:** disputes, viewing-fee reports and rejected listings lower it. Below a threshold the user is suspended automatically and moderators are alerted.
6. **Forms:** Turnstile, a hidden honeypot field, and a minimum time before submission.
7. **Public IDs:** sequential IDs are never exposed, so listings can't be enumerated.

### Audit and logging

- `audit_logs` is append-only. It records every status change, every role change and every admin, moderator and field action.
- Users never see stack traces.
- Logs are structured, and phone numbers in them are masked (`+2547******123`).

### Privacy (Kenya Data Protection Act, 2019)

- **Consent:** each caretaker's SMS YES is recorded in `consents`.
- **Retention:** login codes are deleted daily, SMS logs after 12 months, visitor hashes are rotated daily.
- **Deletion:** on request, a user's records are anonymised and the audit trail is kept.

---

## 9. Notifications (SMS, WhatsApp, email)

### What each channel is for

| Channel | Used for | Phase |
|---|---|---|
| **SMS** | Login codes, 7-day renewals ("Reply 1 / 2"), consent YES, dispute checks | MVP (core: works on every phone, no data needed) |
| **Email** | Staff accounts, security alerts, invoices and landlord reports | MVP for staff, Phase 3 for billing |
| **WhatsApp** | Renter alerts, renewals with tap buttons, shareable listings | Phase 2: W1 built, off by default (§18) |

### Providers

| Channel | Provider | Why | Alternatives |
|---|---|---|---|
| SMS | **Africa's Talking** | Kenyan, direct to Safaricom/Airtel/Telkom, two-way SMS, delivery reports, USSD later | Onfon, Advanta, Celcom Africa (cheaper one-way bulk) |
| WhatsApp | **Meta WhatsApp Cloud API** (direct) | No reseller markup, hosted by Meta, plain REST | 360dialog, Africa's Talking WhatsApp |
| Email | **Amazon SES** | Already on AWS, ~$0.10 per 1,000, good deliverability | Postmark (best deliverability, pricier) |

All gateways are called over REST with the HTTP client already in use. No provider SDKs are needed. Prices change often: get current quotes before committing.

### Module layout

```
Shared/Notifications/
  NotificationService.php   # Picks channel, applies fallback, queues the send
  Channel.php               # Interface: send(Message): SendResult
  Channels/                 # SmsChannel, WhatsAppChannel, EmailChannel
  Gateways/                 # AfricasTalkingGateway, MetaWhatsAppGateway, SesGateway, LogGateway (dev)
  Webhooks/                 # Delivery reports + inbound replies, signature-checked
  TemplateRenderer.php      # Fills templates per channel and locale
```

```php
// Send "renewal_check" to a user on their preferred channel, with SMS fallback.
$this->notifications->send($user, 'renewal_check', ['unit' => $listing->label()]);
```

### Rules

- **Every send goes through the queue.** Controllers and services never call a gateway directly.
- **Channel choice:** the user's `contact_preferences`, otherwise SMS. Login codes always go by SMS.
- **Fallback:** if WhatsApp is not delivered within ~15 minutes, an SMS is sent and linked through `fallback_of_id`.
- **Templates:** stored in `notification_templates` per channel and locale (English, Swahili); an active row overrides the default English copy in `config/messages.php`, and a missing locale falls back to English. WhatsApp templates must be approved by Meta first and use the utility category.
- **Quiet hours:** no messages between 21:00 and 07:00 (Nairobi time), except login codes. Messages wait until 07:00.
- **Per-recipient cap:** at most 5 non-login messages per day.
- **Opt-out:** STOP (also STOPALL, UNSUBSCRIBE, ACHA) on any channel is honoured immediately: the number goes into `notification_suppressions`, any `consents` of its owner are withdrawn, and an opt-out confirmation is sent. START (or ANZA) reverses it. Opted-out recipients get status `suppressed`; the check runs again just before sending.
- **Critical messages** (login codes, opt-out/opt-in confirmations) skip quiet hours, the cap and opt-outs. Each template has a policy in `config/notifications.php`; unknown template codes are refused.
- **Secrets in the queue:** the rendered body is sealed (libsodium, key from `APP_KEY`) inside the job payload, so login codes are never stored in plain text. Stale login codes (older than 5 minutes) are dropped, not sent.
- **Length:** a message may be at most 3 SMS parts (GSM-7 160/153, UCS-2 70/67).
- **Cost tracking:** provider cost is stored per message for monthly reports.

### Inbound replies

1. A reply arrives on `/hooks/sms/inbound` (or `/hooks/whatsapp`) and is stored in `inbound_messages`.
2. The sender is matched to the **one open renewal** for that phone (see §10 flow B).
3. `1` or a "Still vacant" tap confirms the listing. `2` or "Taken" marks it taken. `STOP` opts out. Anything else gets a short help reply.

### Webhook security

| Provider | Check |
|---|---|
| Africa's Talking | IP allowlist plus a secret in the callback URL |
| Meta WhatsApp | `X-Hub-Signature-256` HMAC with the app secret; verify token on GET |
| Amazon SES (via SNS) | SNS message signature verified; bounces and complaints suppress the address |

Every webhook is idempotent: `provider_ref` is unique, so repeated deliveries are ignored.

### Before launch

- Register the SMS sender ID with Safaricom (can take weeks). See §14.
- Get a shared shortcode with a keyword for two-way SMS. Until it is live, renewals use links only.
- Set up SPF, DKIM and DMARC for the email domain.
- Start Meta Business verification early for Phase 2.

---

## 10. Key flows

**A. Field team signs up a caretaker**
1. The field agent creates a building pinned by GPS and uploads photos.
2. They enter the caretaker's first name, last name and phone. The caretaker gets an SMS asking for consent and replies YES.
3. The listing goes live with the **Field verified** badge.

**B. 7-day renewal**
1. On day 6 the caretaker gets: *"KodiHub: Is the 1BR at Ruaka Heights still vacant? Reply 1 = Yes, 2 = Taken."*
2. **Only one open question per phone at a time.** A caretaker with several units gets the next one after answering, so a reply of "1" is never ambiguous.
3. A reply of 1 resets `last_verified_at`. A reply of 2 sets the status to `taken`. No reply means the listing drops off the map on day 7.
4. The same question also goes out as a link to a page with buttons that submit a POST. A plain GET never changes anything, because link previews would trigger it.
5. As built (M13): `reminders:send` (run hourly) asks each caretaker about their oldest due unit. A question is open for 72 hours (`config/renewals.php`); after that, or once it is answered, the next unit can be asked. Each unit is asked once per confirmation. The link token is 256 random bits, and only its sha256 is stored. The link answers for 7 days, and only while the listing is active; the first answer wins. If the daily SMS cap suppresses the question, the row is dropped so a later run asks again.

**C. Renter reports a listing**
1. Two separate "taken" reports within 48 hours set the status to `disputed`, which hides the listing.
2. The caretaker gets an SMS asking them to confirm. Replying 1 restores the listing.
3. A "viewing fee" report removes the Free viewing badge and lowers the poster's trust score.
4. As built (M14): the "two reports" are from different visitor hashes, both unresolved and within 48 hours; one report per listing per visitor. The dispute is asked as a renewal question (`dispute_check`, same 1/2 reply and `/r/{token}` link), queued behind any open question for that phone and asked before routine checks. The answer clears `disputed_at` and resolves the open "taken" reports. A dispute and the first viewing-fee report on a listing each lower the poster's trust by 1. Automatic suspension below a threshold is left to Moderation/Admin (M16/M17), so anonymous reports alone cannot suspend anyone.

**D. Location facts**
1. Admins map the corridor's places once.
2. When a building is saved, a job works out the nearest place of each type and stores the result in `building_place_distances`.
3. The listing page shows, for example: *"40 m to Ruaka stage · 120 m to Naivas"*.

---

## 11. Routes

```
GET  /                          Home: search, compact map, SEO sections (§15)
GET  /map                       Full-screen map
GET  /l/{public_id}/{slug}      Listing page (shareable, WhatsApp preview); a wrong or missing slug 301s
GET  /{type}-for-rent-in-{area} · /{type}-to-let-in-{area}   SEO landing pages (§15)
GET  /areas/{slug}              Area guide
GET  /sitemap.xml · /robots.txt
POST /l/{public_id}/report
POST /l/{public_id}/reveal      Returns phone + logs lead (rate limited)
GET  /api/listings?bbox=&kind=&category=&max_move_in=&direct=&free_viewing=
GET  /login · POST /login/code · POST /login/verify · POST /login/resend · POST /logout
GET|POST /login/password         Office staff email + password (then /login/totp)
GET|POST /staff/setup/{token}    One-time password setup link from staff:create / staff:reset (then /login/totp)
GET|POST /account/security       Office staff: sign-in email + password (fresh TOTP to change)
GET  /my/buildings · /my/listings · /my/listings/new
POST /uploads/sign · POST /uploads/{id}/file (local/MySQL) · POST /uploads/complete · GET /uploads/{id}
GET  /r/{token} · POST /r/{token}
POST /hooks/sms/inbound         Africa's Talking replies (allowed IPs + secret)
POST /hooks/sms/delivery        Africa's Talking delivery reports
GET  /hooks/whatsapp            Meta subscription check (verify token); 404 while WHATSAPP_GATEWAY=off
POST /hooks/whatsapp            Meta statuses (X-Hub-Signature-256); W1: delivered / read / failed only
GET  /hooks/whatsapp            Meta webhook verification (Phase 2)
POST /hooks/whatsapp            Meta replies + statuses, X-Hub-Signature-256 checked (Phase 2)
POST /hooks/ses                 SES bounces/complaints via SNS, signature checked
GET  /files/{key}               Processed photos, local and MySQL drivers (S3 uses the CDN)
GET  /dev/upload                Upload test page (not registered in production)
GET  /field/…                   Field team (staff + TOTP)
GET  /admin/…                   Admin and moderation (staff + TOTP)
```

---

## 12. Roadmap

| Phase | Scope |
|---|---|
| **1 · MVP** | Core + Security, Lookups, Storage, Notifications (SMS + email), Queue, Audit, Accounts, Buildings, Listings, Renewals, Reports, Leads, FieldOps, Moderation, Admin |
| **2** | Places (location facts), Alerts, WhatsApp channel, viewing time slots, link previews |
| **3** | Paid plans for agents and landlords, featured listings, shop insights from lead data, tenant reviews of buildings, second corridor |

Renters never pay. Money comes from landlords and agents once lead data shows KodiHub brings them tenants.

---

## 13. Badges

| Badge | Rule |
|---|---|
| **Direct** | Posted by a caretaker or owner whose phone was verified by code |
| **Free viewing** | `viewing_fee = 0`; removed and flagged if a renter reports a fee |
| **Field verified** | Visited by the field team in the last 30 days, with GPS-stamped photos |

---

## 14. Decisions

| # | Topic | Decision | Why |
|---|---|---|---|
| 1 | Two-way SMS | **Shared shortcode with a keyword** (keyword set by `SMS_KEYWORD`, default `KODI`). Each renewal SMS also carries a link. Until the shortcode is live, renewals run on **links only**. | Replies by SMS are core for caretakers on feature phones; a shared shortcode costs a fraction of a dedicated one. The link fallback means launch is not blocked by the shortcode. |
| 2 | SMS sender ID | **Register an alphanumeric sender ID now** (`SMS_SENDER_ID`, default `KODIHUB`). | Safaricom approval can take weeks; without it, messages show a random number and look like spam. |
| 3 | WhatsApp | **Start Meta Business verification during the MVP build**; submit renewal and alert templates as soon as it is approved. | Verification and template approval take time; starting early keeps Phase 2 on schedule. |
| 4 | Hosting | **AWS `af-south-1` (Cape Town) for everything:** EC2 app servers (Nginx + PHP-FPM), RDS MariaDB, ElastiCache Redis, S3 + CloudFront, SES. **Cloudflare in front** for DNS, WAF, DDoS protection and Turnstile. | Closest AWS region to Nairobi; one region keeps app, database and files close together and simplifies IAM. Cloudflare adds the edge security layer. |
| 5 | Dependency container | **Home-made, explicit container.** Services are registered as factories in `config/services.php`; no reflection-based autowiring. | No extra package, no runtime reflection (faster), and every dependency is visible in one file. |
| 6 | Map tiles | **Leaflet + MapTiler** (OpenStreetMap data), set by `MAP_TILE_URL`. The public OpenStreetMap tile server is used **only in development**. | OpenStreetMap's public tile server does not allow production app traffic. MapTiler has a free tier and fixed pricing above it; switching provider is one config value. |
| 7 | SEO pages | **One page per property type + area; search intent is copy, not URLs.** Each type has one fixed wording (houses "for rent", shops "to let"); the other wording 301s. "Affordable" is a price filter, "near me" is the map's location button. | Pages per synonym would be near-duplicates, which Google treats as doorway pages. |
| 8 | Index gate | **A landing page is indexed only with 3 or more live listings**, and drops out after 14 days at zero. Sitemap and homepage links come from the same table. | Hundreds of empty template pages read as spam; only pages with real, available listings are worth ranking. |

### Launch checklist

- [ ] Apply for the SMS sender ID with Safaricom (via Africa's Talking).
- [ ] Apply for the shared shortcode keyword.
- [ ] Start Meta Business verification.
- [ ] Set up SPF, DKIM and DMARC for the email domain; request SES production access.
- [ ] Create the MapTiler account and key (restricted to the production domain).
- [ ] Put the domain behind Cloudflare.
- [ ] RDS parameter group: `log_bin_trust_function_creators = 1`, so the migrator can create the audit triggers (migration `0044`) with binary logging on.
- [ ] Run `php bin/console queue:work` under systemd with `Restart=always` (one unit per worker).
- [ ] Verify the domain in Google Search Console and Bing Webmaster Tools; submit `/sitemap.xml`.
- [ ] Confirm staging serves `Disallow: /` and `X-Robots-Tag: noindex` before it is reachable from the internet.
- [ ] Write the first area guides (Ruaka, Rosslyn, Two Rivers) by hand.
- [ ] Field team checks every `approximate` area centre and adds the `unresolved` estates (`php bin/console areas:check` lists them).
- [ ] "© OpenStreetMap contributors" credit in the footer (ODbL, for the area data).
- [ ] Cron: `php bin/console seo:refresh` hourly.

---

## 15. SEO (search-first pages)

People search for a type of property in a place ("bedsitter Ruaka", "shop to let Rosslyn"). Each of those searches should land on a real page that shows real, verified, available listings. The map stays the main way to browse. The SEO pages exist so search engines can find the stock.

### Three dimensions, one page

| Dimension | Values | In the URL? |
|---|---|---|
| Type | Listing categories (bedsitter, single room, 1–3 bedroom, shop, stall, office…) plus groups (houses, apartments, shops) from `config/seo.php` | Yes |
| Area | Rows in `areas` (Ruaka, Rosslyn, Two Rivers, estates under them) | Yes |
| Intent | for rent / to let / affordable / near me / cheap | **No.** Only in copy. |

Pages per intent would be near-duplicates, and Google treats those as doorway pages. So each type has one fixed wording: houses use "for rent", shops use "to let". The other wording 301s to the canonical URL. "Affordable" and "cheap" are a price filter on the same page, and "near me" is the map's location button (decision #7).

### URLs

| Page | URL | Example |
|---|---|---|
| Type in area | `/{type}-for-rent-in-{area}` (houses) · `/{type}-to-let-in-{area}` (shops) | `/bedsitters-for-rent-in-ruaka`, `/shops-to-let-in-rosslyn` |
| Area guide | `/areas/{slug}` | `/areas/two-rivers` |
| Listing | `/l/{public_id}/{slug}` | `/l/K7Q2M/2-bedroom-ruaka-near-ruaka-stage` |
| Search, filters, map state | query strings, canonical to the base page, `noindex` with more than one filter | `/bedsitters-for-rent-in-ruaka?max=12000` |

- Slugs are lowercase ASCII with hyphens and are generated from the vocabulary and `areas.slug`, never from user input.
- An unknown type or area is a 404, not a soft empty page.
- One route pattern with a constrained regex, resolved by `SeoPageResolver`. It is registered after every static route so it cannot shadow them.

### Index gate (decision #8)

`seo_pages` has one row per type + area pair. The `seo:refresh` cron (hourly) recounts live listings, and the rules come from that table:

| State | Rule | Result |
|---|---|---|
| Indexable | `live_count >= 3` | `index, follow`; in the sitemap; may be linked from the homepage |
| Thin | `live_count` 1–2 | Page works, `noindex, follow`; not in the sitemap |
| Empty | `live_count = 0` | Shows nearby areas and a "tell me when" alert sign-up; `noindex, follow` |
| Dropping | indexable and at zero for 14 days | Becomes `noindex` (`zero_since` tracks this), so a quiet week does not flap the page |

Pages are never made for pairs that cannot exist (shops in an estate that has no commercial zone, for example).

### What a landing page shows

1. **H1** written for humans: "Bedsitters for rent in Ruaka".
2. **One-line summary from data**: "14 verified bedsitters, KSh 8,000–13,500 a month, updated today."
3. **Listing cards, rendered on the server** (the `listing-card` component) so crawlers see them without JavaScript. Ordered by verified-recent first, with pagination by `?page=` (canonical to itself, `noindex` after page 1).
4. **Compact map** of the same results, loaded lazily.
5. **Area facts** from `areas.guide` and Places: matatu stages, distance to Two Rivers / Limuru Road, water and power notes. Written by people (M17), never generated.
6. **FAQ from real numbers**: average rent, cheapest, number of verified caretakers. It is not a block of keywords and it is hidden when there is no data.
7. **Related links**: the same type in nearby areas and other types in the same area. Only indexable pages are linked.
8. **Breadcrumbs**: Home › Kiambu › Ruaka › Bedsitters.

No keyword stuffing: one H1, a natural title, and the intent words appear only where a person would use them.

### Technical groundwork

- **One `Seo` object per page** (title, description, canonical, robots, Open Graph, JSON-LD). Controllers set it and `base.twig` renders it in `<head>`. The defaults are safe: canonical = current path without the query, and `noindex` when unsure.
- **JSON-LD**: `Organization` + `WebSite` on home; `BreadcrumbList` everywhere; `ItemList` on landing pages; on listings, `Residence`/`Apartment` or `Place` with `Offer` (price, KES, availability). Values are escaped with `json_encode(JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES)` so user text cannot break out of the script tag.
- **robots.txt** is generated. In production it allows the public pages and disallows `/account`, `/admin`, `/api`, `/dev` and search query strings. On staging and any non-production `APP_ENV` it is `Disallow: /` and every response carries `X-Robots-Tag: noindex`.
- **sitemap.xml** contains home, area guides, indexable landing pages and live listings. `lastmod` comes from the data. It is cached and rebuilt by `seo:refresh`; it becomes a sitemap index past 10,000 URLs.
- **Taken or expired listings** stay up for 30 days with "No longer available", `noindex`, and links to similar listings, then return 410. Withdrawn or moderated listings return 410 at once.
- **Speed**: landing pages are cached per type + area (invalidated when a listing in that pair changes), images are WebP with width/height set, there is no blocking JavaScript above the fold, and the map loads on interaction.
- **Abuse**: landing routes and the sitemap use the `public.read` rate policy. Query strings are allow-listed (unknown parameters 301 to the clean URL) so crawlers and scrapers cannot create endless URL variants.

### Homepage sections

The homepage becomes a content page with a compact map; `/map` keeps the full-screen map.

- H1: "Verified houses and shops for rent in Ruaka, Rosslyn and Two Rivers" (Ruaka is in Kiambu County, so pages say Kiambu, not Nairobi).
- Search box: type + area + budget, posting to the landing URL.
- Popular searches: the indexable `seo_pages` with the most live listings.
- Latest verified listings, rendered on the server.
- Browse by area: links to the area guides.
- How verification works (trust, in short).
- For landlords and caretakers: list a vacancy.

Every link on the homepage comes from data, so empty pages are never linked.

### Areas

- **Coverage: all of Nairobi and Kiambu counties.** The map opens on Ruaka (`MAP_CENTER`), but a caretaker anywhere in the two counties can list. Field work still starts in the launch corridor.
- **Hierarchy:** county → area (hub: Ruaka, Ruiru, Westlands, Kasarani…) → estate (Kamakis, Zimmerman, Kitisuru…). It is one `areas` table with `parent_id`. A county is just a level; sub-counties can be added as another level later. People search by town and estate, not sub-county.
- **Source of truth: `database/data/areas.json`.** People edit the names, the grouping and the aliases there. The pipeline:
  1. `php bin/console areas:check` finds slug clashes, alias clashes and unsafe names.
  2. `php bin/console areas:geocode` fills each centre from OpenStreetMap (Nominatim, at most 1 request a second, with an identifying User-Agent).
  3. `php bin/console areas:seed` writes `database/seeds/020_areas.sql`.
  4. `php bin/console seed` loads it. A unit test fails if the seed is out of date with the JSON.
- **Geocoding never guesses.** A hit must carry the place's name (or an alias), sit in the right county, and, for an estate, lie within 20 km of its parent area.
  - Ward boundaries are typed `ward`, with a 2.5 km radius.
  - Estates that exist on OSM only as bus stops or shop addresses ("Naivas, Kamakis") get an averaged centre, typed `approximate`. That fallback only counts points within 8 km of the parent area.
  - Anything else is recorded as `unresolved` and left out of the seed until someone adds a `query` override or a `manual` centre. A manual centre is never overwritten by later geocoding.
- **Re-seeding** updates managed areas in place, so ids stay and buildings keep their link. It deactivates managed areas that were dropped from the file, and rewrites managed aliases. It never touches area guides or admin-added areas and aliases.
- **Aliases** are hand-written (Kitusuru, CBD, Githurai Kimbo) plus OpenStreetMap alt names. Alias slugs share one namespace with area slugs, so a landing page can 301 from an alias (`AreaRepository::resolveSlug`).
- **The building form** picks from a select grouped by area. A type-to-filter box searches names, parent areas and aliases. A pin outside the chosen area's circle is saved but flagged.
- **Corrections to the source list used to build the catalog:**
  - Gatanga, Ithanga, Kigoro and Kakuzi are Murang'a; Joska, Syokimau and Mlolongo are Machakos.
  - Rosslyn, Two Rivers and Runda are Nairobi.
  - Roads (Ngong Road, Waiyaki Way…) and malls are landmarks for Places and S3, not areas.
  - Duplicate names get explicit slugs (`majengo-thika`, `madaraka-thika`).
- **Licence:** centres and OSM aliases are OpenStreetMap data (ODbL). The site credits "© OpenStreetMap contributors" wherever it shows maps or area data.
- `config/seo.php` holds the vocabulary (per category: its URL slug, names, wording and group) and the area pipeline settings (radii, Nominatim endpoint).

### S3 design: area guides and landmark pages (as built, 2026-12-07)

**Starting point.** `/areas/{slug}` already exists from S2. It shows an H1, the `areas.guide` text (one plain field, empty everywhere), type chips, estates and 12 live listings. It is always `index, follow`, even when empty. S3 adds:
1. An editor for guides.
2. Guides with sections and drafts.
3. An index gate on guides.
4. Landmark pages.

#### 1. Area guides

**Data (migration `0057`).**
- `area_guide_revisions` stores one row per save, and rows are never updated.
  - Columns: `id`, `area_id`, `intro`, `getting_around`, `water_power`, `shops_schools`, `rent_notes`, `meta_description` (≤ 160), `word_count`, `created_at`, `created_by`.
  - Each section is plain text of at most 2,000 characters.
- `area_guides` has one row per area.
  - Columns: `area_id` (PK), `draft_revision_id`, `published_revision_id` (NULL means not published), `published_at`, `published_by`, `version`, plus the usual timestamps.
  - Publish state is the `published_revision_id` pointer, not a status column. That needs no enum and no lookup table.
- The migration copies any existing `areas.guide` text into a first published revision. A later migration drops the `areas.guide` column, following the same pattern as `0051`.
- Re-seeding areas never touches either table.

**Content format.**
- Plain text only. Blank lines make paragraphs, and lines starting with `- ` make a bullet list.
- It is rendered by a small formatter that escapes everything. No HTML, Markdown links or images are accepted, so stored XSS is impossible by construction.
- `ContentFilter` (M16) runs on every section and rejects phone numbers, URLs and scam phrases. Guides describe the area; contacts belong to listings.

**Editor.**
- `/admin/areas` lists every active area with:
  - its level and parent;
  - its guide state: none, draft, published, or published with unpublished changes;
  - its word count and live listing count.
- It has a search box and a "needs a guide" filter: areas with live listings but no guide.
- `/admin/areas/{slug}/guide` is the form, with one textarea per section, a meta description with a counter, and a preview pane. The preview is rendered on the server with the same template and the draft text, inside admin, so a draft is never public.
- Actions:
  - **Save draft**: writes a new revision and updates the draft pointer.
  - **Publish**: points `published_revision_id` at the draft.
  - **Unpublish.**
  - **Restore**: copies an older revision into a new draft. The last 20 revisions are listed with who saved them and when.
- Concurrent edits are caught. The form carries `version`, and saving with a stale version returns the form with "Someone else changed this guide" rather than overwriting their work.
- Audit rows: `area_guide.saved` (which sections changed and the word count), `area_guide.published`, `area_guide.unpublished` and `area_guide.restored`.

**Permissions.**
- A new `content.manage` permission (seeded).
- It is granted to `admin`, and to a new `editor` role for content staff who must not manage users.
- Staff get TOTP as usual.
- Routes use `auth` + `perm:content.manage` + CSRF.
- Writes use a new `admin.write` rate policy: 30 per minute per user.

**Public page `/areas/{slug}`.**
- **H1:** "Houses and shops for rent in Ruaka".
- **Data line:** "N verified listings, KSh x–y a month, updated today".
- **Published sections, each under its own H2:**
  - "Living in Ruaka" (intro)
  - "Getting around"
  - "Water and power"
  - "Shops and schools"
  - "What rent looks like"
- **Facts from data**, shown only when there are 3 or more live listings: the median rent per category and how many caretakers are verified.
- **Unchanged from today:** type chips, estates and live listings.
- **New:** "Landmarks near {area}", listing the landmarks whose points fall inside the area's circle.
- **Head and JSON-LD:** `meta_description` becomes the description, and the JSON-LD adds a `Place` with `geo` from the area centre.

**Index gate for guides.**
- Indexed only if the guide is published with at least 150 words, or the area plus its estates have 3 or more live listings. Otherwise `noindex, follow` and left out of the sitemap.
- An area page with no guide and no listings is thin template content, which is the same risk as decision #8.
- The sitemap uses the guide's `published_at` as its `lastmod`.
- "Browse by area" on the home page links only to indexable guides.

#### 2. Landmark pages ("near Two Rivers Mall")

Roads and malls are not areas (see the Areas section). A landmark is its own thing, kept apart from Phase 2 `places`, which serve per-building distance facts.

**Data (migration `0058`).**
- `landmark_types` is a lookup table: `mall`, `road`, `university`, `hospital`, `market`, `stage`.
- `landmarks`:
  - Columns: `id`, `slug` (unique), `name`, `landmark_type_id`, `area_id` (the area it sits in, for breadcrumbs), `radius_m` (default 1,500; at most 5,000), `intro` (plain text, at most 2,000), `meta_description`, `live_count`, `zero_since`, `published_at`, `is_active`, plus the usual audit columns.
  - The slug is generated from the name by `Slug` and can't be edited once published.
- `landmark_points` holds `landmark_id` and a `location` POINT with SRID 4326 and a spatial index.
  - A mall has 1 point. A road has up to 30 points along it.
  - "Near" means within `radius_m` of any of its points.

**Query.**
- One query through `SpatialSql`. A bounding box around the points, widened by the radius, uses the spatial index. Then the minimum `ST_Distance_Sphere` to any point is checked against the radius.
- Only live listings are included (the M11 rule), sorted by distance and then by most recently verified.
- The listing card shows "1.2 km from Two Rivers Mall".

**URL.**
- `/near/{slug}`, e.g. `/near/two-rivers-mall`. It's a static prefix, so it can never clash with the landing catch-all.
- One page per landmark. There are no "type near landmark" pages: those would multiply into near-duplicates, as decision #7 warns. Type filtering is the chips with a query string, canonical to the base page and `noindex`.

**Page contents.**
- **H1:** "Houses and shops near Two Rivers Mall".
- **Data line** and **intro**.
- **Compact map** showing the landmark (marker or line) and the result pins.
- **Listings** with their distance.
- **Areas within reach**: areas whose circle overlaps the landmark's radius.
- **Breadcrumbs:** Home › Nairobi › Two Rivers Mall.

**Index gate.**
- `seo:refresh` also recounts `landmarks.live_count`, using the same rule as `seo_pages`.
- A landmark is indexed with 3 or more live listings and goes `noindex` after 14 days at zero.
- It appears in the sitemap only while indexable, and an unpublished landmark returns 404.

**Editor.**
- `/admin/landmarks` lists landmarks and lets staff create, edit, publish and deactivate them.
- The form has name, type, radius, intro and meta description, plus a map. Each click adds a point, up to 30 (a road is a click trail along it), and a point can be removed.
- Points are checked to lie inside Nairobi or Kiambu: within the county centres' radius, plus a margin.
- The form shows a live count of the units within reach before you publish.
- Audit rows: `landmark.created`, `landmark.updated`, `landmark.published` and `landmark.deactivated`.
- It uses the same `content.manage` permission and the same rate limit.

**Launch set (to confirm):** Two Rivers Mall, Village Market, Ruaka stage, Limuru Road, Northern Bypass, Kiambu Road, Thika Road (Ruaka–Ruiru section), Gigiri (UN), Rosslyn Riviera Mall.

#### 3. Security and speed

- Every write is protected by CSRF, the `admin.write` rate limit, `content.manage`, and a transaction that locks the row (`FOR UPDATE`).
- All SQL uses prepared statements with named placeholders. Slugs are matched by a route regex before any query runs.
- Public `/areas/*` and `/near/*` routes stay on `rate:public.read`. Query strings are allow-listed (`type`, `page`), and unknown parameters 301 to the clean URL.
- Rendered guide and landmark pages are cached per slug. A publish, an unpublish or a listing change in scope clears the cache.

#### 4. Tests

- `AreaGuideDatabaseTest` checks:
  - Saving a draft doesn't change the public page; publishing does; restoring makes a new draft.
  - A stale `version` is refused.
  - A phone number in a section gives 400.
  - HTML is escaped, and `- ` lists render as `<ul>`.
  - The index gate works in both directions, and the sitemap includes or drops the guide to match.
  - The audit rows are written.
  - Over HTTP: anonymous users are sent to `/login`, a caretaker gets 403, an editor can edit but gets 403 on `/admin/users`, and a POST without CSRF gets 403.
- `LandmarkDatabaseTest` checks:
  - Mall: a unit inside the radius is listed and one outside isn't.
  - Road with several points: a unit near the middle point is listed.
  - Sorting is by distance.
  - Stale, disputed and suspended units never show.
  - The index gate and the 14-day drop work.
  - Unpublished landmarks return 404, and points outside the counties are refused.
  - Tests run on both MariaDB and MySQL, because the axis order differs between them (`SpatialSql`).

#### Decisions and differences from the plan

1. **Editor role: built.** `editor` is a staff role (TOTP at sign-in) with `content.manage` only; admins also hold it. The nav shows "Content" to both.
2. **Landmark launch set: not seeded.** Landmarks need real points; staff add them in `/admin/landmarks`. The proposed set (Two Rivers Mall, Village Market, Ruaka stage, Limuru Road, Northern Bypass, Kiambu Road, Thika Road Ruaka–Ruiru, Gigiri, Rosslyn Riviera Mall) stays the checklist.
3. **First guides: still open.** Ruaka, Rosslyn and Two Rivers need facts from the ground (launch checklist).
4. **Page cache: not built.** Guide and landmark pages are a few indexed queries; add a per-slug cache if profiling asks for it.
5. **Validation:** guides refuse contact details (phones, emails, links) but not the scam-phrase list, so amenities such as "M-Pesa agents" can be written.
6. **htmx:** boosted forms now swap 409 and 422 responses (`responseHandling` in `htmx-config`), so validation errors and edit conflicts show on every form, the login page included.

### Milestones

| Step | Lands with | Content |
|---|---|---|
| S0 | before or with M10 | `areas` table, `buildings.area_id`, seeds, `config/seo.php` |
| S1 | after M11 | Seo head object, breadcrumbs, slugged listing URLs + JSON-LD, robots.txt, staging noindex |
| S2 | after S1 | Landing route + template, `seo_pages` + `seo:refresh`, index gate, sitemap, homepage sections |
| S3 | after M17 | Area guide editor and landmark pages ("near Two Rivers Mall") |

---

## 16. Phase 2 · A1: SMS alerts ("tell me when") (built)

**As built (2026-12):** module `app/Modules/Alerts` (migration 0063). Commands: `alerts:send` (every 5 min), `alerts:prune` (daily). Tests: `tests/Integration/AlertsDatabaseTest.php`. Differences from the proposal below:
- Matching runs only from the 5-minute cron; there is no per-listing job when a unit goes live.
- `listings.went_live_at` moves only when a unit becomes visible (new, or back after lapsing); a weekly renewal keeps it.
- `alert_ended` carries a `/map` link instead of a host name.
- START after STOP lifts the SMS block but does not restore alerts: they need a new sign-up and YES.
- Quiet hours are not rechecked at send time; the message TTL covers it.

A renter who finds nothing, or wants first pick, leaves their phone and what they want. When a matching vacancy goes live, they get one SMS with a link. This works on every phone and needs no approval beyond the SMS account. WhatsApp delivery comes later (A2), behind the same alerts.

### What already exists

- **Tables:** `alert_subscribers` (names, phone, `consent_id`) and `alerts` (a map box, kind, optional category and maximum move-in). Nothing uses them yet.
- **SMS stack:** quiet hours, the 5-a-day cap, STOP/START, and inbound routers (FieldOps, then Renewals) are all in place.
- **The gap:** `consents.user_id` is NOT NULL, but alert subscribers are renters without accounts.

### Flow

1. **Sign-up form.** It's a short "Tell me when" form with first name, last name and phone. What the renter wants is prefilled from the page they're on, and they can change it:

   | Page | Area | Type | Budget |
   |---|---|---|---|
   | Landing page (`/bedsitters-for-rent-in-ruaka`) | The area's circle (area plus its estates) | The page's type | Optional max move-in |
   | Area guide (`/areas/ruaka`) | The area's circle | Pick a kind or category | Optional |
   | Landmark (`/near/two-rivers-mall`) | The landmark's reach | Pick | Optional |
   | Map (`/map`) | The current viewport, capped like `/api/listings` | The current chips | The current max move-in |

   The empty states on landing and landmark pages put the form first ("Nothing live right now. Tell me when one opens").
2. **POST `/alerts`.** It's protected by Turnstile, CSRF and the rate limits below.
   - It stores a pending subscriber and alert: not confirmed, and no consent yet.
   - It sends `alert_confirm`: *"KodiHub: reply YES to get an SMS when a 1 Bedroom in Ruaka under KSh 40,000 is listed. STOP to opt out."*
   - The page says "Check your phone and reply YES".
3. **YES reply.** A new `AlertsInboundRouter`, third after FieldOps and Renewals, takes the phone's newest pending sign-up from the last 48 hours.
   - In one transaction it writes a `consents` row (purpose `alerts`, by phone), sets `confirmed_at` and starts the 60-day expiry.
   - It replies `alert_on`: *"Alert on. We'll text you when one is listed. Manage: {link}"*.
   - A pending sign-up never confirmed within 48 hours is deleted by the prune job.
4. **Matching (`alerts:send`, every 5 minutes, plus a run queued right after a listing goes live).** For each listing that went live since the last run, it finds active alerts whose box contains the building and whose kind, category and max move-in match.
   - **Never sent twice:** a unique `alert_deliveries (alert_id, listing_id)` row means the same listing never alerts the same person twice.
   - **No old stock:** only listings that went live after the alert was confirmed count. The renter can already see older ones on the page where they signed up.
5. **The SMS.** Each subscriber gets at most one SMS per run, and at most 2 alert SMS a day; any more wait for the next run.
   - One match: `alert_match` reads *"KodiHub: new 1 Bedroom in Ruaka, KSh 18,000/mo, move-in KSh 36,000. {listing link}"*.
   - Several matches: `alert_matches` reads *"KodiHub: 3 new places match your alert (1 Bedroom, Ruaka). {link}"*.
   - The link opens `/a/{token}`, the subscriber's page.
   - Quiet hours and the shared 5-a-day cap still apply. A message held by quiet hours is checked again before sending, and dropped if the listing is no longer live.
6. **`/a/{token}` (the manage page, no login).**
   - It shows the alert's matches that are still live, the alert itself (for example "1 Bedroom in Ruaka under KSh 40,000"), when it expires, and buttons to pause, resume, extend 60 days or stop. Each button is a POST with CSRF.
   - The token is 32 random bytes; only its sha256 is stored, the same as renewals.
   - Responses are `no-store` and `noindex`, rate limited, and the phone number appears masked (`07•• ••• 678`).
7. **Ending.**
   - **STOP:** the existing STOP flow suppresses the number and withdraws its consents, which now includes phone-only consents, so alerts stop at once. START lifts the suppression but does not switch alerts back on; that takes a new sign-up and a new YES.
   - **Expiry:** after 60 days the alert ends with one `alert_ended` SMS: *"Your KodiHub alert for … has ended. Set a new one: {link}"*.
   - **Clean-up:** subscribers whose consent was withdrawn, or who were never confirmed, are deleted after 90 days (`alerts:prune`). Delivery rows go with them.

### "Went live": the one event the matcher needs

Today nothing records when a listing became visible. Add `listings.went_live_at`. The repository sets it inside the same UPDATE wherever a listing turns live:
- `create` with status `active` (trusted or field-verified posts);
- `setStatus('active')`, for moderator approval;
- `activateFieldVerified`, when a caretaker replies YES to the field team;
- `settleDispute(stillVacant)`;
- `markVerified` when the previous confirmation was older than 7 days, so a lapsed unit has come back.

A weekly renewal of a unit that was already live does **not** move it, so confirmations never re-alert anyone. The matcher reads `went_live_at > last run` (stored in `alert_runs`) and checks that the listing is live at that moment, using the M11 rule.

### Data (migration `0063`)

| Change | Why |
|---|---|
| `consents.user_id` NULL, add `phone_e164` (indexed), CHECK that one of the two is set | Renters consent without an account. STOP withdraws by phone, whether the consent has a user or only a phone. |
| `alert_subscribers.consent_id` NULL; add `confirmed_at`, `token_hash` (unique, CHAR(64)), `last_alert_sent_at`; one row per phone (`uq_phone`) | Pending until YES. One manage link per phone. |
| `alerts`: add `label` (VARCHAR 120, built from data and never typed by the renter), `area_id` NULL, `landmark_id` NULL, `source_path` (the page it came from), `expires_at`, `paused_at`, `ended_at`; index `(kind_id, min_lat, max_lat)` | Readable SMS and manage page; expiry; a fast box match. |
| `alert_deliveries` (`alert_id`, `listing_id`, `notification_id` NULL, `created_at`), UNIQUE `(alert_id, listing_id)` | Never send the same listing twice; it also feeds the reports. |
| `alert_runs` (`id`, `started_at`, `finished_at`, `watermark`, `matched`, `sent`) | The matcher's watermark. A run that crashes leaves the watermark where it was, so the next run retries. |
| `listings.went_live_at` NULL + index | See above. It is backfilled with `last_verified_at` for listings that are live now, so the first run alerts nothing old. |

There are no enums: the alert kind and category are lookup ids, as today, and alert state comes from the timestamps (`confirmed_at`, `paused_at`, `ended_at`, `expires_at`).

### Limits and abuse (enterprise standard)

| Threat | Control |
|---|---|
| Sign-up spam or SMS bombing someone else's phone | Turnstile; `rate:alert.signup` allows 5 per hour per IP, 3 per day per phone and 20 per day per IP. Only one pending confirmation per phone: a repeat within 10 minutes updates the pending row and sends nothing new. A number that never replied YES to 3 confirmations in 30 days gets no more (no SMS, same "check your phone" page, so nothing leaks). Suppressed numbers are refused silently. |
| Too many alerts per person | At most 3 active alerts per phone. A fourth asks the renter to stop one first, from the manage page. |
| Alert floods | At most 1 alert SMS per subscriber per run and 2 per day, on top of the shared 5-a-day cap and quiet hours. A whole run stops after `alerts.max_per_run` sends (default 500) and the next run carries on. |
| Huge boxes that match everything | The box is capped like the map API (≤ 1° and inside Nairobi/Kiambu, as landmarks are), and kind is required. |
| Guessing manage links | 256-bit token, only the sha256 stored, `rate:alert.manage` (30 a minute per IP), uniform 404 for unknown tokens, `no-store` and `noindex`. |
| SQL injection and XSS | Prepared statements only; codes and ids are checked against lookups. The label is built server-side from lookup labels and area names, never from free text. Names are cleaned (control characters stripped, ≤ 60 characters) and only ever shown escaped. |
| Privacy | The phone is masked on every page. Names appear only in staff views. Data is deleted 90 days after the consent ends. The consent text in the confirmation SMS is stored with the consent (purpose `alerts`, channel `sms`). |

### Where it lives

```
app/Modules/Alerts/
  Alert.php · AlertSubscriber.php       value objects; state from the timestamps
  AlertRepository.php                   subscribers, alerts, deliveries, runs
  AlertService.php                      subscribe, confirm, pause/resume/extend/stop, expire
  AlertMatcher.php                      went_live watermark → matches → one SMS per subscriber
  AlertsInboundRouter.php               YES confirms the newest pending sign-up
  Http/AlertController.php              POST /alerts, GET/POST /a/{token}
  routes.php · templates/ (form partial, check-your-phone, manage page)
bin/console  alerts:send [--limit] · alerts:prune
```

- **Templates** in `config/messages.php` and `config/notifications.php`: `alert_confirm` (TTL 1 h), `alert_on`, `alert_match`, `alert_matches` (TTL 12 h, dropped if stale), and `alert_ended`.
- **Queue:** `alerts.match` is queued after a listing goes live, which keeps alerts quick. The 5-minute cron is the safety net.
- **Admin:** the back-office dashboard gets "Active alerts" and "Alert SMS · 7 days" counters, and the audit log records sign-up, confirm and stop (`alert.*`).

### Tests

- **`AlertsDatabaseTest`:**
  - Sign-up sends the confirmation, and YES confirms it and writes a phone-only consent.
  - A unit going live inside the box sends one `alert_match`; one outside the box, of the wrong kind or over budget sends nothing.
  - A weekly renewal re-alerts nobody, while a lapsed unit coming back does.
  - The same listing is never sent twice. Several matches go in one `alert_matches`, and the 2-a-day limit holds.
  - STOP ends the alerts and START does not restart them.
  - Expiry sends `alert_ended`. Pause and resume work, and so does a 4th alert being refused.
  - The SMS-bombing guards hold, and the manage page is `no-store` and 404s unknown tokens.
  - Over HTTP, sign-up needs CSRF and is rate limited.
- **Unit tests:** label building, phone masking, and the `went_live_at` rules for each path into live.
- **Spatial:** the box match runs on MariaDB and MySQL.

### Open questions

1. **Names:** the schema rule is first and last name. Should alert sign-up ask for both, or only a first name? I recommend both, kept short.
2. **Expiry:** 60 days, with an extend button on the manage page?
3. **Daily limit:** 2 alert SMS a day per renter, within the shared 5-a-day cap?

### Milestones

| Step | Content |
|---|---|
| A1 | This section: SMS alerts end to end |
| A2 | WhatsApp channel (Meta Cloud API, `/hooks/whatsapp`, contact preferences, SMS fallback after 15 minutes); alerts and renewals use it when the renter prefers it |
| A3 | Email via SES for staff (new-device sign-in, suspension and role notices), SNS bounce webhook |
| A4 | Places admin (stages, supermarkets), so location facts show on listings |

---

## 17. Signed-in experience: dashboards and the app layout (built: D1–D3, 2026-12-07)

**Problem:** sign-in changes almost nothing. Everyone lands back on the public home page and sees the same marketing header and footer as an anonymous renter. Caretakers have two separate pages (`/my/listings`, `/my/buildings`) with no overview. Staff tools are four header links (Field, Review, Content, Admin), which overflow the header at 1024 px. On phones, Sign in and Sign out are hidden altogether.

**Goal:** after sign-in, each person lands on a home that tells them what needs doing today, inside a layout that clearly says "you're in your account". The public site stays exactly as it is for renters.

### Principles

- **Renters keep browsing without accounts.** No renter sign-up: the product works without one (contact reveal, reports and alerts via `/a/{token}` need no login). Fewer accounts also means less personal data held.
- **URLs stay.** `/my/listings`, `/my/buildings`, `/field`, `/moderation` and `/admin/*` keep working; links and bookmarks don't break. New pages are added next to them.
- **One page answers "what do I do now?"** Cards lead with counts that need action, each linking to the filtered list that resolves it.
- **Same security as today:** ownership checked in the service layer, CSRF on every POST, rate-limited writes, audited state changes, `no-store` and `noindex` on every signed-in page.

### Two layouts

| | Public site (`base.twig`, as today) | App layout (new `app.twig`, extends the same head) |
|---|---|---|
| Used by | `/`, `/map`, `/l/…`, `/areas/…`, `/near/…`, landing pages, `/login*` | `/my*`, `/field*`, `/moderation`, `/admin*`, `/account/*` |
| Header | Marketing nav, "List your property", sign-in link | Logo, workspace name ("Caretaker" / "Staff"), "View site" link, account menu |
| Navigation | Top nav | **Desktop:** left sidebar. **Phone:** bottom tab bar, max 5 items, thumb-reachable |
| Footer | Full footer | None |
| Indexing | Per page (§15) | `noindex, nofollow`, `Cache-Control: no-store` for the whole layout |

- **Account menu (both layouts):** when signed in, the name link and Sign out button become one menu: Dashboard, Account security (staff), Sign out. It's a `<details>` element, so it works without JS, and it shows on phones too, which fixes the missing Sign in/Sign out.
- **Public header for signed-in staff** loses the Field/Review/Content/Admin links: one "Dashboard" entry in the menu replaces them, which fixes the 1024 px overflow.

### Where sign-in lands

A safe `next` link (internal path only, as today) still wins. Without one, `AuthService` picks a home from the account's roles, checked in this order:

| Account has | Home |
|---|---|
| `admin.access`, `listing.moderate` or `content.manage` | `/admin` (staff workspace) |
| `building.manage` without the above (field agent) | `/field` |
| Anything else (caretaker, owner, agent) | `/my` (new) |

The same rule backs the "Dashboard" menu link, so it's one function (`User::homePath()`), unit-tested.

### Caretaker home: `/my`

Sidebar or tabs: **Overview · Listings · Buildings · Leads · Account**.

**Overview cards**, each a count that links to the list that resolves it:

| Card | Means | Rule (from existing data) | Action on the card |
|---|---|---|---|
| **Confirm today** | Live units that drop off the map soon unless confirmed | `active` and `last_verified_at` older than 5 days (live ends at 7) | "Still vacant" and "Taken" buttons per unit |
| **Live** | Units renters can see now | `Listing::isLive` (active, confirmed within 7 days) | View on map |
| **Off the map** | Active but not confirmed for 7+ days | `active`, `last_verified_at` older than 7 days | "Still vacant" puts it back |
| **In review** | Waiting for a moderator | `pending_review` | None; shows "usually within a day" |
| **Needs your answer** | Renters say it's taken | `disputed` | "Still vacant" / "Taken" (same as the dispute SMS) |
| **Renters this week** | People who asked for the number | `lead_events` in the last 7 days, distinct `visitor_hash`, by channel (call / WhatsApp) | Per-unit breakdown on Leads |
| **Rejected** | Posts moderation refused | `rejected`, newest first, with the moderator's note | Post again |

Plus: a **"Post a vacancy"** primary button, and a **trust note** for probation accounts ("Your first 3 posts are checked by our team. 1 of 3 approved").

**New caretaker actions (web, so they don't depend on SMS):**
- `POST /my/listings/{id}/confirm`: "Still vacant". Same effect as renewal answer 1 (`markVerified`, and `went_live_at` when the unit had lapsed, per §16). Also closes any open renewal question for the unit, so the SMS and the web never disagree.
- `POST /my/listings/{id}/taken`: "Taken". Same as renewal answer 2; the unit leaves the map at once.
- A disputed unit uses the same two buttons: they go through the existing `settleDispute` and resolve the open "taken" reports. There is no separate `/dispute` route.

Both:
- check that the caretaker owns the building (404 if not, so other ids don't leak);
- are idempotent (a second "Taken" changes nothing and says so);
- are audited: `listing.confirmed` / `listing.taken` with `{channel: web, dispute}`, or `renewal.answered` when an SMS question was open;
- use rate policy `my.write` (30 a minute and 300 an hour per user);
- redirect back to `/my` or `/my/listings` (a fixed allow-list) with a toast; hx-boost makes that a swap, and without JS it is a plain reload.

**Leads tab:** per unit, renters in the last 7 and 30 days, split by call and WhatsApp, as counts only. No visitor data is shown; `visitor_hash` only de-duplicates.

**Buildings tab:** the existing `/my/buildings` list, moved into the layout.

**Account tab:** name and phone (read-only, changed through support), sign out of other devices (`logoutOthers` already exists), and for staff a link to `/account/security`.

### Staff workspace: `/admin`

One sidebar, with sections shown by permission (nobody sees a link they would get a 403 on):

| Section | Permission | Badge count |
|---|---|---|
| Overview | `admin.access` or any staff permission below | n/a |
| Review queue (`/moderation`) | `listing.moderate` | pending listings + open flags (open reports show on the Overview counters) |
| Field (`/field`) | `building.manage` | onboardings waiting for a YES |
| Area guides, Landmarks | `content.manage` | unpublished drafts |
| Users, Audit log | `admin.access` | n/a |
| Account security | any staff | n/a |

- The sidebar is grouped for office staff: **Work** (Overview, Review queue, Field), **Content** (Area guides, Landmarks), **Administration** (Users, Audit log), **You** (My listings, Account security, Account).
- The **Overview**: a "Needs attention" list (only queues with work, each linking to where it is resolved; "All clear" otherwise), the platform counters as one KPI grid (admins only) and the latest audit rows as a table (admins only).
- **Users** and **Audit log** are data tables with one inline filter bar and "Showing 26–50 of 312" paging. A user's page has a profile, activity, a Manage panel and their audit trail; "All entries" opens the audit log for everything by or about that account (`?user=<public id>`; user audit rows name a person by public id or, in older writers, numeric id, and both match).
- Moderators and editors, who used to get a 403 on `/admin`, can open the Overview (`User::isOfficeStaff`: `admin.access`, `listing.moderate` or `content.manage`). They see only their own sections; the admin-only data (counters, audit rows) stays behind `admin.access`. Field agents only are sent to `/field`, their home.
- Badge counts are three small `COUNT`s on indexed columns (`WorkspaceRepository::badges`), run once per staff page render.

### Field agents

`/field` moves into the app layout with the field sidebar: Today (onboardings waiting, consent SMS not answered after 24 h), New onboarding, Account. Nothing else changes.

### Phones

- The bottom tab bar holds 5 items. When a workspace has more sections, the last tab is **More**, a sheet with the rest (Account included), so every section is reachable on a phone. Caretakers get Overview · Listings · Post (centre, primary) · Buildings · More (Leads, Account).
- Card actions are full-width 48 px buttons, with the busy spinner from `forms.js`.
- The app layout has no marketing footer, so the actions sit within reach.

### Data and queries

- **No new tables.** One index: `lead_events (listing_id, created_at)` for the per-unit lead counts. The existing single-column indexes make it scan.
- **`MyDashboardQuery`:** one grouped query over the caretaker's listings (`status`, `last_verified_at` bucket) plus one lead query. It works per account, so the number of listings a caretaker has doesn't change the number of queries.
- **Staff badges:** `COUNT`s on `listings (status_id, …)`, `moderation_flags (resolved_at)`, `reports (resolved_at)`, `field_onboardings (status)`, and `area_guides` (draft ≠ published).

### Where it lives

```
app/Shared/View/templates/app.twig           app layout (sidebar, tab bar, account menu)
app/Shared/View/templates/components/account-menu.twig
app/Modules/Accounts/User.php                homePath()
app/Modules/Listings/Http/MyHomeController.php    GET /my, /my/leads, /my/account
app/Modules/Listings/MyDashboardQuery.php
app/Modules/Listings/Http/MyListingsController.php  + confirm / taken / dispute actions
app/Modules/Admin/StaffWorkspace.php         sections + badge counts by permission
```

### Tests

- **`homePath`:** for each role mix (admin; moderator; editor; field agent; caretaker; caretaker with field agent). Sign-in without `next` lands there, and an unsafe `next` (off-site, `//`) is ignored.
- **`/my`:** each card counts the right units at the 5- and 7-day edges, and leads count distinct visitors.
- **Caretaker actions:** confirm and taken change the unit and close the open renewal; another caretaker's unit gives 404; repeats change nothing; actions without CSRF give 403; the rate limit holds; actions are audited.
- **Staff workspace:** each role sees only its sections; moderators reach the Overview but get 403 on Users and Audit.
- **Layout:** every app-layout page sends `no-store` and `noindex`; the account menu renders for every role.

### Open questions

1. **Caretaker home URL:** decided: `/my`.
2. **Web confirm vs. SMS:** decided: the same. Both mean the caretaker vouched for it today.
3. **Owners and agents:** treated as caretakers. Staff who also hold one of those roles get a "My listings" item.

### Milestones

| Step | Content |
|---|---|
| D1 | App layout, account menu (fixes the phone and 1024 px header problems), `homePath` landing |
| D2 | Caretaker `/my`: overview cards, confirm/taken/dispute actions, Leads and Account tabs |
| D3 | Staff workspace sidebar, badges, moderators and editors on the Overview; field agents in the layout |

Order: D1–D3 before alerts (§16), because alerts will need a place in the signed-in area and staff counts.

**As built (D1–D3):**
- Code: `app.twig` + `components/account-menu.twig`; `Admin\Workspace` (sidebar and phone tab bar) and `WorkspaceRepository` (badges); `Listings\MyDashboard` (pure bucketing: Confirm today from day 5, Off the map after day 7) and `MyHomeController`; `RenewalService::answerFromWeb`; `LeadRepository::summaryPerListing`.
- Migration `0061_caretaker_dashboard`: `renewal_channels` row `web`, index `lead_events (listing_id, created_at)`.
- Sign-in lands on `User::homePath()` when there is no `next`; `safeNext` also rejects backslashes, control characters and anything over 512 characters (it let `/\evil.com` through before).
- Every page behind `auth` sends `Cache-Control: no-store` and `X-Robots-Tag: noindex, nofollow`.
- Tests: `WorkspaceDatabaseTest` (home path and sidebar by role, bucket edges, leads summary, confirm/taken over HTTP with CSRF, ownership and audit, staff overview and the field-agent redirect); `StaffPasswordDatabaseTest` checks an unsafe `next` lands on the home path.

---

## 18. Phase 2 · W: WhatsApp channel (W1–W3 built)

**As built (2026-12):** W2 (incoming messages, STOP/START, signed button payloads `v1.{kind}.{id}.{answer}.{mac}`, free-text replies inside the 23-hour window) and W3 (renewal/consent buttons, WhatsApp alerts with photo header, the account Reminders setting, the field "prefers WhatsApp" box, share links) are built; migration 0066. Commands: `whatsapp:check`, `whatsapp:templates [--print]`, `whatsapp:simulate`, `sms:check`, `setup:check`. Account setup for Meta, Africa's Talking and Cloudflare is in `GUIDE.md`.

Messages a caretaker or renter would rather get on WhatsApp go there, with tap buttons instead of "Reply 1 / 2". SMS stays the base layer: it reaches every phone, it carries everything security-related, and every WhatsApp message that is not delivered falls back to it. W1 is built (see "W1 as built" at the end of this section); W2 and W3 are not. Meta rules and prices change often: check each fact marked *(verify)* against Meta's current documentation before building.

### What exists today

- **SMS stack (built):** `NotificationService` (renders, applies opt-outs, the 5-a-day cap and quiet hours, writes a `notifications` row, queues a sealed body), the Africa's Talking gateway, the `/hooks/sms/*` webhooks, `inbound_messages`, the FieldOps and Renewals inbound routers, STOP/START.
- **Ready but unused:** the `whatsapp` row in `notification_channels`; `notification_templates.provider_template_name`; `notifications.fallback_of_id`; `contact_preferences` (`preferred_channel_id`, `whatsapp_opt_in_at`).
- **WhatsApp today:** only the renter's WhatsApp button on a listing (`wa.me` link, logged as a lead) and the contact-page number. No API sending.

### What goes on which channel

| Message | WhatsApp? | Why |
|---|---|---|
| Login codes, password and security alerts, suspension, opt-out/opt-in confirmations | **Never: SMS only** | They must arrive on any phone, a WhatsApp account can be taken over separately from the SIM, and "critical" messages must not depend on a second provider. |
| Renewal check (`renewal_check`) | Yes, with **Still vacant / Taken** buttons | The main win: one tap, and the answer names the exact unit. |
| Field consent (`consent`) | Yes, with **YES / NO** buttons | Same flow as the SMS YES; the tap is the recorded consent. |
| Dispute check, listing rejected, account restored | Yes, as text templates | Plain notices; WhatsApp is cheaper to read and keeps a history. |
| Alerts (§16, step A2): confirm, match, matches, ended | Yes; a match carries the listing photo and a **View** button | Renters live on WhatsApp; a photo sells the listing. Built after A1. |
| Replies inside an open chat (help text, "Thanks, marked as taken") | Yes, as free-form text | Allowed only inside the 24-hour customer-service window *(verify)*; outside it, a template or SMS. |

"Shareable listings" needs no API: the listing page gets a **Share on WhatsApp** button (`https://wa.me/?text=` + the listing URL), free and private.

### Who gets WhatsApp: opt-in, never assumed

- **Default stays SMS.** WhatsApp is used only when the person chose it, which is also what Meta's policy requires for business-started messages *(verify)*.
- **Caretakers:** a "Reminders" setting on `/my/account` (SMS / WhatsApp). Choosing WhatsApp records `whatsapp_opt_in_at`, sets `preferred_channel_id`, and sends `whatsapp_welcome` (*"KodiHub reminders will come here. Tap Stop to go back to SMS."*). If that message fails because the number is not on WhatsApp, the choice is reverted to SMS and the page says so.
- **Field onboarding:** the field agent can tick "Caretaker prefers WhatsApp"; the consent question then goes by WhatsApp with SMS fallback. The tap on YES is the opt-in.
- **Renters (alerts):** the sign-up form offers "SMS" or "WhatsApp"; the confirmation is a WhatsApp template with a **Yes, alert me** button, which is both the consent and the opt-in.
- **Back to SMS:** the same setting, a **Stop WhatsApp** button in `whatsapp_welcome`, or STOP in the chat (below).

### Choosing the channel for one message

`NotificationService::send()` keeps its signature. Per template, `config/notifications.php` gains `channels` (in order of preference, default `['sms']`) and, for WhatsApp, the parameter order and buttons. For each message:

1. **Critical** templates → SMS (unchanged).
2. WhatsApp only if **all** hold: the template lists `whatsapp`; the recipient opted in (`contact_preferences`, or a confirmed alert subscriber who chose WhatsApp); the number is not suppressed on WhatsApp and not marked unreachable; the template has an **approved** WhatsApp version for the locale (else the English one, else SMS).
3. Otherwise SMS. The `notifications` row records the channel actually chosen.

The daily cap and quiet hours are per **person**, across both channels, so moving to WhatsApp never means more messages.

### Fallback to SMS

- **Fails at once** (number not on WhatsApp, template paused, re-engagement refused, a permanent API error): the send job writes an SMS `notifications` row with `fallback_of_id` and queues it in the same transaction.
- **Not delivered in 15 minutes:** the WhatsApp row gets `fallback_due_at = sent_at + 15 min`. `notifications:fallback` (every minute) picks rows still not `delivered` or `read` past that time, marks them `fell_back`, and sends the SMS. A late "delivered" for a row that already fell back changes nothing and sends nothing.
- **Only once:** a fallback row never falls back again, and fallback is on only for templates with `fallback: true` (renewal, consent, dispute, alert confirm). An alert match that misses WhatsApp is simply skipped.
- **Unreachable numbers:** 3 failed WhatsApp sends in a row set `whatsapp_unreachable_at`; that number gets SMS for 30 days, then WhatsApp is tried again. The caretaker's account page shows "WhatsApp not reachable, using SMS".
- The fallback SMS respects quiet hours (a 20:50 message whose fallback is due at 21:05 waits until 07:00), but not the cap again: it replaces a message already counted.

### Templates

- **Copy:** `notification_templates` rows for channel `whatsapp`, per locale (`en`, `sw`), with `provider_template_name` and a new `provider_language` (`en`, `sw`). Category **utility** for all of them; no marketing templates *(verify the category rules and per-message prices)*.
- **Approval:** templates are written and submitted in WhatsApp Manager by a person; nothing here creates them. `php bin/console whatsapp:templates` reads their status from the Graph API (`GET /{waba-id}/message_templates`) and stores it (`provider_status_id`, a lookup: approved, pending, rejected, paused, disabled; `provider_synced_at`). Only **approved** rows are used; anything else falls back to SMS. It runs daily and on demand.
- **Parameters:** sent by position, from the config list (`renewal_check: ['unit', 'area']`). Values are cleaned before sending: no newlines or tabs, runs of spaces collapsed, at most 60 characters each *(verify current limits)*. A value that still fails is a bug: the send falls back to SMS and is logged.
- **Buttons:** quick-reply buttons carry a **signed payload** (below); URL buttons carry only a path suffix the template fixes (for example `l/{public_id}`), so a template can never link off-site.

First templates to submit: `whatsapp_welcome`, `renewal_check`, `consent`, `dispute_check`, `listing_rejected`, `account_restored`; with A2, `alert_confirm`, `alert_match` (image header), `alert_matches`, `alert_ended`.

### Button payloads

A quick-reply tap comes back with the payload we set. It is treated as untrusted:

- **Format:** `v1.{kind}.{id}.{answer}.{mac}` (`kind`: `r` renewal, `c` consent, `a` alert, `w` welcome), where `mac` is the first 16 hex of `HMAC-SHA256(APP_KEY-derived key, kind|id|answer|recipient phone)`.
- **Checks:** the MAC must verify for the **sender's** phone, so a payload copied to another number does nothing. The target must still be open: a renewal still unanswered and its listing active (the same rules as the web link, first answer wins); a consent still pending. Anything else gets the help reply.
- **Why it matters:** a tap names the exact renewal, so a caretaker with several units can answer them in any order. The SMS rule of one open question per phone stays for SMS only.

### Inbound: `/hooks/whatsapp`

- **GET (subscription check):** answers `hub.challenge` only when `hub.mode = subscribe` and `hub.verify_token` matches `WHATSAPP_VERIFY_TOKEN` (compared with `hash_equals`); otherwise 403.
- **POST:** the raw body must be at most 256 KB and carry `X-Hub-Signature-256` equal to `HMAC-SHA256(raw body, WHATSAPP_APP_SECRET)` (`hash_equals`, checked before any parsing). No IP allowlist (Meta's ranges change); the signature is the gate, plus the `hooks` rate policy. CSRF is already skipped for `/hooks/`.
- **Answer fast:** store, queue, reply 200. Each inbound message is a row in `inbound_messages` (channel `whatsapp`, `provider_ref` = the message id, unique, so retries are ignored), then the existing `RouteInboundJob` runs the routers. Messages with a timestamp older than 7 days are stored but not routed.
- **What is routed:**
  - **Button taps** go straight to the module named in the payload.
  - **Text** goes through the same routers as SMS: `1` / `2` / YES / STOP / START / help, in English and Swahili.
  - **Media, location and stickers** get a one-line "We can only read text and buttons" reply. Media is never downloaded.
- **Statuses** (`sent`, `delivered`, `read`, `failed`) update the `notifications` row found by `provider_ref`. `failed` triggers the fallback at once. Pricing fields (category, billable) are stored for the monthly cost report.
- **The sender:** WhatsApp gives digits without `+`. They are parsed with `Phone`, and only Kenyan mobile numbers are accepted; anything else is stored and ignored.

### STOP on WhatsApp

- STOP, ACHA and the welcome message's **Stop WhatsApp** button suppress the number on **WhatsApp** and switch the person back to SMS.
- STOP typed in the chat also withdraws consents, exactly like the SMS rule in §9.
- Blocking the business in WhatsApp shows up as failed sends. After the 3-failure rule the number is marked unreachable, and SMS carries on.

### Sending: `MetaWhatsAppGateway`

- `POST https://graph.facebook.com/{version}/{phone-number-id}/messages`, `Authorization: Bearer {system-user token}`, JSON body (`type: template` with name, language and components, or `type: text` inside the window). It uses the HTTP client already used for Africa's Talking: no SDK.
- **Pinned version:** the Graph API version is pinned in config (`WHATSAPP_GRAPH_VERSION`) and raised on purpose, not by Meta's default.
- **Errors:** sorted into *retry* (rate-limited, 5xx, timeouts; up to the job's backoff) and *permanent* (not on WhatsApp, template not approved or paused, invalid parameter; fallback at once). The error code and title are stored; the token never is.
- **Throughput:** the queue worker sends at most 20 a second, well under Meta's default *(verify)*. Volume is small: one renewal per caretaker per week.

### Configuration and secrets

```
WHATSAPP_GATEWAY=off            # off (default) | log (dev) | meta
WHATSAPP_PHONE_NUMBER_ID=
WHATSAPP_WABA_ID=
WHATSAPP_TOKEN=                 # permanent system-user token, whatsapp_business_messaging (+ management for the template sync) only
WHATSAPP_APP_SECRET=            # webhook signature
WHATSAPP_VERIFY_TOKEN=          # 32+ random characters
WHATSAPP_GRAPH_VERSION=v23.0    # (verify the current version)
```

- **Secrets:** they live only in `.env`, are never logged or put in queue payloads, and the token is sent only in the `Authorization` header.
- **Production checks:** in production `WHATSAPP_GATEWAY=log` is refused, as with SMS. If `meta` is set with any value missing, boot fails.
- **Dev:** the log gateway writes WhatsApp messages to `sms.txt` too, marked `[whatsapp]` and listing the buttons. `php bin/console whatsapp:simulate <phone> <text|payload>` (refused in production) feeds a fake inbound message through the real router, so button taps can be tested without Meta.

### Data changes (migration `0064_whatsapp_channel`; §16 keeps `0063`)

| Change | Why |
|---|---|
| `notification_templates`: add `provider_language` VARCHAR(10) NULL, `provider_status_id` NULL → new lookup `provider_template_statuses`, `provider_synced_at` | Only approved templates are used |
| `notifications`: add `fallback_due_at` DATETIME NULL + index `(fallback_due_at)`, `provider_error` VARCHAR(120) NULL, `read_at` DATETIME NULL | The fallback sweep; error reports |
| `notification_statuses`: add `read` (`fell_back` already existed) | No enums: statuses are lookup rows |
| `contact_preferences`: add `whatsapp_unreachable_at` DATETIME NULL, `whatsapp_failures` TINYINT UNSIGNED NOT NULL DEFAULT 0 | The 3-failure rule |
| `inbound_messages`: add `payload` VARCHAR(160) NULL; widen `body` handling to text or button title | Button taps |

`notification_suppressions` already has a channel, so WhatsApp opt-outs need no change.

### Abuse and security

| Risk | Defence |
|---|---|
| Forged webhook (fake "Taken" taps, fake STOPs) | `X-Hub-Signature-256` over the raw body, `hash_equals`, checked before parsing; replays ignored by the unique message id |
| A copied or guessed button payload | HMAC bound to the sender's phone; the target must still be open; first answer wins |
| Turning a renter's number into a WhatsApp spam target | Same sign-up limits and Turnstile as §16; WhatsApp only after the person taps **Yes** in a confirmation they asked for; one pending confirmation per number |
| Token leak | Least-scope system-user token, `.env` only, never logged; rotation documented; `staff:` style console checks print whether it is set, never its value |
| Template injection (renter-typed text inside a business message) | Only server-made values go into parameters (labels are built from data, as in §16); parameters are cleaned and length-capped |
| Quality rating drop → Meta lowers limits or pauses templates | Utility only, opt-in only, the shared 5-a-day cap, quiet hours, an easy Stop button; the template sync pauses use of anything Meta paused |
| Inbound data | Inbound bodies are kept 90 days like SMS, then deleted; media is never downloaded |

### Before building (ops, start now)

1. **Meta Business verification** for the company, with the documents §14 lists. It can take weeks.
2. **A dedicated phone number** not used in the WhatsApp app (a new Safaricom line), and approval of the **display name** "KodiHub".
3. A **system user** with a permanent token, scoped to the WhatsApp Business account.
4. Submit the first templates (English, then Swahili) as soon as verification passes.
5. Ask Meta for the current per-message prices for Kenya *(verify)* and add them to the cost report.

### Milestones

| # | Scope |
|---|---|
| W0 | Ops above (no code). |
| W1 | `MetaWhatsAppGateway`, `WhatsAppChannel`, the log gateway, config checks, `whatsapp:templates` sync, migration 0064. Channel choice and fallback in `NotificationService`. `/hooks/whatsapp` for statuses only. **`renewal_check` by WhatsApp** for caretakers who opt in. |
| W2 | Inbound: signed button payloads, text routing, STOP/START, `whatsapp:simulate`. The "Reminders" setting on `/my/account`; the field agent's "prefers WhatsApp" box and **consent** by WhatsApp. "Share on WhatsApp" on listings. |
| W3 | Alerts by WhatsApp (§16 step A2) once A1 is built: confirm button, photo match, manage link. |

### Tests

- **Unit:** gateway request shape and error sorting (fake HTTP), payload sign/verify (wrong phone, edited id, old version), parameter cleaning, webhook signature (valid, wrong, missing, body changed by one byte).
- **Integration:**
  - Channel choice: opted in, not opted in, suppressed, unreachable, template not approved.
  - Fallback: at once, after 15 minutes, never twice, late delivery after a fallback.
  - Taps: a renewal tap over HTTP (answered, already answered, listing no longer live, another phone's payload).
  - STOP on WhatsApp.
  - The cap and quiet hours across both channels.
- **Never:** a login code or security message reaching the WhatsApp gateway (asserted per critical template).

### Open questions

1. **Login codes:** keep them SMS-only (recommended), or offer WhatsApp authentication templates later to save SMS cost?
2. **Default for new caretakers:** SMS with WhatsApp as an opt-in (recommended, and simplest under Meta's policy), or WhatsApp first wherever the number is reachable?
3. **Order:** build W1–W2 before or after the §16 SMS alerts (A1)? W3 needs A1 either way.
4. **The business number:** which line, and who holds the SIM?

Answered: 1 → SMS-only; 2 → SMS by default, WhatsApp opt-in. 3 and 4 are still open (W1 does not depend on them).

### W1 as built

- **Off by default.** `WHATSAPP_GATEWAY=off` sends nothing by WhatsApp and `/hooks/whatsapp` answers 404. `WhatsAppConfig::validate()` runs when the container builds it: an unknown gateway fails, `log` fails in production, and `meta` needs both numeric ids, the token, the app secret, a 32+ character verify token and a `vNN.N` Graph version.
- **Templates in config:** `config/notifications.php` gives `renewal_check` and `dispute_check` a `whatsapp` block: the Meta template name (`kodihub_renewal_check`, `kodihub_dispute_check`), body params by position (`['unit']`), a URL button (`param: link`, `prefix: /r/`), and `fallback: true`. Critical templates never get one (`NotificationPolicy::whatsapp()` returns null for them).
- **No quick-reply buttons yet.** In W1 the renewal and dispute messages carry one **URL button** to the existing web answer page: its suffix is the `{token}` part of our own `/r/{token}` link. A link that does not start with `APP_URL/r/` makes the message go by SMS instead. Taps, text replies and STOP on WhatsApp wait for W2.
- **Routing:** `WhatsAppRouting::plan()` returns the message only when every rule in "Choosing the channel" holds, including that the approved row's name matches the config. The SMS copy is always rendered too and stored sealed in `notifications.fallback_body`; the job carries the template sealed as well.
- **Fallback:** `WhatsAppFallback::fallBack()` locks the row, ends it as `fell_back` (or `failed` when it has no SMS copy), and queues the stored SMS copy with `fallback_of_id`, quiet hours and the template's TTL. It runs on a permanent error, after the last retry, on a `failed` status from Meta, when the number opted out of WhatsApp while the message waited, and from `notifications:fallback`. The cap counts every channel but not `fell_back` rows, so a fallback is counted once.
- **Webhook:** statuses only. `delivered` / `read` move the row forward (never back), clear the fallback and reset the failure count; `failed` stores the error and falls back. Events for another `phone_number_id` are ignored. The raw body (JSON requests only, at most 256 KB) is kept on `Request::$rawBody` for the signature check.
- **Opt-in (until the W2 setting exists):** `php bin/console whatsapp:opt-in <+2547…> [--off]`, audited as `contact.whatsapp_opt_in` / `contact.whatsapp_opt_out`. Record who asked and how.
- **Commands:** `whatsapp:templates` (after any change at Meta, and daily; with the log gateway it approves the configured templates locally, never in production), `notifications:fallback` (every minute).
- **Dev:** `WHATSAPP_GATEWAY=log` writes WhatsApp sends to `var/notifications.log` and marks them `[whatsapp]` in `sms.txt`. `whatsapp:simulate` waits for W2.
- **Tests:** `tests/Unit/WhatsAppTest.php` (request shape, error sorting, template paging, message validation, config checks); `tests/Integration/WhatsAppDatabaseTest.php` (channel choice, fallback at once / after retries / by sweep / never twice, the cap, webhook statuses, signatures, verify); `BootTest` checks the hook is 404 while off.

**Go-live steps:** finish W0; submit `kodihub_renewal_check` and `kodihub_dispute_check` (utility, en + sw, body `{{1}}` = the unit, one URL button `https://<host>/r/{{1}}`); set the `WHATSAPP_*` values; subscribe the webhook to `https://<host>/hooks/whatsapp` (field `messages`); run `whatsapp:templates`; schedule `notifications:fallback` every minute; opt in one test caretaker first.
