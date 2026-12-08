# KodiHub setup guide: Cloudflare, SMS and WhatsApp

This guide covers the outside accounts KodiHub needs. All the code is built: you create the
accounts, paste the keys into `.env`, and run the check commands. Each part ends with a test.

The order matters a little. **SMS comes first**, because login codes and every fallback use it.
Cloudflare (domain, bot check, photos) comes next, and WhatsApp last, because it is optional and
Meta's approvals take a few days.

> Menu names on these websites change from time to time. If a button has moved, look for the
> words in **bold**.

---

## 0. Before you start

1. **Settings live in `.env`** in the project folder on the server. Never commit `.env` to git.
2. **Making a random secret:** run this command, and run it again for each secret you need:
   ```bash
   php -r "echo bin2hex(random_bytes(24)), PHP_EOL;"
   ```
3. **The one-screen check:** run this any time. It says what is set and what is still missing.
   ```bash
   php bin/console setup:check
   ```
4. After changing `.env` on the server, restart PHP-FPM and the queue worker so they read the new values.

---

## 1. SMS: Africa's Talking

The site uses SMS for login codes, caretaker consent, vacancy checks, renter alerts, and as the
fallback for WhatsApp.

### 1.1 Try it in the sandbox first (free)

1. Sign up at **africastalking.com** and open the **Sandbox** app.
2. In the sandbox, go to **Settings → API Key** and generate a key.
3. Put these in `.env`:
   ```ini
   SMS_GATEWAY=africastalking
   AT_USERNAME=sandbox
   AT_API_KEY=the-sandbox-key
   SMS_SENDER_ID=
   ```
4. Check the settings. This reads your balance and sends nothing:
   ```bash
   php bin/console sms:check
   ```
5. Open the **Simulator** on the Africa's Talking site and enter your phone number there. Then send a test:
   ```bash
   php bin/console notify:test +2547XXXXXXXX
   php bin/console queue:work --stop-when-empty
   ```
   The message appears in the simulator, not on a real phone.

### 1.2 Go live

1. On Africa's Talking, create a **Team** and an **App** for KodiHub (not the sandbox).
2. **Top up** the account under **Billing**. SMS is prepaid.
3. **A number people can reply to.** Caretakers answer by SMS ("1", "2", "YES", "STOP"), so you need a two-way number. Under **SMS → Shortcodes**, either:
   - ask for a **keyword on a shared shortcode** (cheaper). Use your keyword, for example `KODI`, and set `SMS_KEYWORD=KODI` in `.env`. People then reply "KODI 1", and the app removes the keyword itself; or
   - rent a **dedicated shortcode** and leave `SMS_KEYWORD` empty.
4. **Sender name (optional).** Under **SMS → Sender IDs**, ask for `KODIHUB`. Approval takes a few days and needs a company letter. Until it is approved, leave `SMS_SENDER_ID` empty: messages then come from Africa's Talking's shared sender. A sender ID that is not approved makes every SMS fail with `InvalidSenderId`.
5. Generate the live key under **Settings → API Key**, then update `.env`:
   ```ini
   SMS_GATEWAY=africastalking
   AT_USERNAME=your-app-username     # shown at the top of the app's dashboard, not your email
   AT_API_KEY=the-live-key
   SMS_SENDER_ID=                    # KODIHUB once it is approved
   SMS_KEYWORD=KODI                  # only if you use a shared shortcode
   WEBHOOK_SECRET=random-secret-from-step-0
   WEBHOOK_ALLOWED_IPS=0.0.0.0/0     # see the note below
   ```
6. Run `php bin/console sms:check --show-secret`. It prints two addresses. Paste them into Africa's Talking:
   - **SMS → Callback URLs → Incoming messages:** `https://kodihub.co.ke/hooks/sms/inbound?secret=…`
   - **SMS → Callback URLs → Delivery reports:** `https://kodihub.co.ke/hooks/sms/delivery?secret=…`

   On a shortcode, also set the incoming-messages address on the shortcode or keyword itself.
7. **Test it:** send yourself a message with `notify:test` (as in 1.1), then reply **HELP** from your phone. You should get the help text back. Reply **STOP** and you get the opt-out message; reply **START** to undo it.

**About `WEBHOOK_ALLOWED_IPS`:** callbacks are protected by the secret in the address and,
optionally, by an IP allow-list. Ask Africa's Talking support for the IP ranges their callbacks
come from and put them here, separated by commas. Until then, `0.0.0.0/0` (any address) is
acceptable because the secret is still checked on every call. Never leave `WEBHOOK_SECRET` empty:
in production the webhooks refuse everything without it.

---

## 2. Cloudflare

Cloudflare covers three things: the domain and HTTPS, **Turnstile** (the bot check on the sign-in
and alert forms), and **R2** (photo storage).

### 2.1 Domain and HTTPS

1. Add `kodihub.co.ke` to Cloudflare (**Add a site**). At your domain registrar, change the nameservers to the two Cloudflare gives you.
2. **DNS → Records:**
   - Add an `A` record: name `@`, pointing at your server's IP, with **Proxied** on (orange cloud).
   - Add a `CNAME` record: name `www`, target `kodihub.co.ke`, with **Proxied** on.
3. **SSL/TLS → Overview:** choose **Full (strict)**. Then go to **SSL/TLS → Origin Server → Create certificate** and install that certificate on your web server (nginx).
4. **SSL/TLS → Edge Certificates:** turn on **Always Use HTTPS**.
5. Set `APP_URL=https://kodihub.co.ke` and `APP_ENV=production` in `.env`.
6. The app trusts the visitor IP that Cloudflare sends only from Cloudflare's own addresses. Keep the server firewall open for ports 80 and 443 to Cloudflare's IP ranges only (they are listed at **cloudflare.com/ips**).

### 2.2 Turnstile (bot check)

1. In the Cloudflare dashboard, open **Turnstile → Add widget**.
2. Name it `KodiHub`, add the hostname `kodihub.co.ke` (and your staging host if you have one), and choose the **Managed** mode.
3. Copy the two keys into `.env`:
   ```ini
   TURNSTILE_SITE_KEY=0x4AAAA...
   TURNSTILE_SECRET=0x4AAAA...
   ```
4. **Test it:** open `/login` and `/alerts/new`. The check box should appear. `setup:check` warns while the test keys (`1x0000…`) are still in place, because those let every bot through.

### 2.3 R2 (photos)

1. In the dashboard, open **R2 Object Storage**. Enable it if asked; it needs a payment method, but small use is free.
2. **Create bucket** twice:
   - `kodihub-photos`, for the finished photos that people see.
   - `kodihub-incoming`, for uploads before they are checked. It must never be public.
3. Set up `kodihub-photos`:
   - Open the bucket, go to **Settings → Custom Domains → Connect Domain**, and enter `files.kodihub.co.ke`.
   - Leave **R2.dev subdomain** turned off.
4. Set up `kodihub-incoming`, which stays private (no custom domain, no r2.dev):
   - Go to **Settings → Object lifecycle rules → Add rule** and delete objects **1 day** after upload.
   - Go to **Settings → CORS policy → Add/Edit** and paste this (it lets browsers upload straight to the bucket):
     ```json
     [{"AllowedOrigins": ["https://kodihub.co.ke"], "AllowedMethods": ["PUT"],
       "AllowedHeaders": ["content-type"], "MaxAgeSeconds": 3600}]
     ```
5. Create a key under **R2 → Manage R2 API Tokens → Create API token**:
   - Permission: **Object Read & Write**.
   - **Specify buckets:** choose only `kodihub-photos` and `kodihub-incoming`.
   - Copy the **Access Key ID** and **Secret Access Key** now; the secret is shown once. Your **Account ID** is on the R2 overview page.
6. Put the values in `.env`:
   ```ini
   STORAGE_DRIVER=r2
   R2_ACCOUNT_ID=32-hex-characters
   R2_ACCESS_KEY_ID=...
   R2_SECRET_ACCESS_KEY=...
   R2_BUCKET=kodihub-photos
   R2_INCOMING_BUCKET=kodihub-incoming
   R2_PUBLIC_URL=https://files.kodihub.co.ke
   ```
7. **Test it.** This writes, reads and deletes a test file in each bucket, and checks that the photos bucket is public and the incoming bucket is not:
   ```bash
   php bin/console storage:check
   ```
8. If photos were already uploaded before the switch, move them to R2:
   ```bash
   php bin/console storage:move local r2
   ```
   Then add a photo to a listing in the browser to check uploads end to end.

---

## 3. WhatsApp: Meta WhatsApp Cloud API

WhatsApp is optional. While it is off, everything goes by SMS. Once it is on:
- Caretakers who choose it get vacancy checks and consent asks with **buttons**.
- Renters can get alerts on WhatsApp, with the listing's photo.
- Anyone who messages the number gets their replies there.
- Login codes and security notices **always** go by SMS.

### 3.1 Accounts and number

1. Create a **Meta Business** account at **business.facebook.com**, then complete **Business verification** under **Settings → Security Center**. This takes a few days and needs company documents.
2. At **developers.facebook.com**, go to **My Apps → Create App**, choose type **Business**, and connect it to the business account. Then add the **WhatsApp** product.
3. **Phone number:** open **WhatsApp → API Setup → Add phone number**. Use a number that is **not** already on the WhatsApp or WhatsApp Business app on a phone. Set the display name to `KodiHub`; Meta reviews it.
4. On **WhatsApp → API Setup**, copy the **Phone number ID** and the **WhatsApp Business Account ID**.
5. Add a **payment method** for the WhatsApp account under **Business settings → WhatsApp accounts → Payment settings**. Meta charges per conversation.

### 3.2 A token that does not expire

1. Go to **Business settings → Users → System users → Add**, name it `kodihub-server`, and give it the **Admin** role.
2. Click **Add assets** and give it the KodiHub app and the WhatsApp account (full control).
3. Click **Generate new token** and pick the app. Choose the permissions **`whatsapp_business_messaging`** and **`whatsapp_business_management`** only, with expiry **Never**. Copy the token.
4. On the app, go to **App settings → Basic** and copy the **App secret**.

### 3.3 `.env` and check

```ini
WHATSAPP_GATEWAY=meta
WHATSAPP_PHONE_NUMBER_ID=1234567890...
WHATSAPP_WABA_ID=9876543210...
WHATSAPP_TOKEN=the-system-user-token
WHATSAPP_APP_SECRET=the-app-secret
WHATSAPP_VERIFY_TOKEN=random-secret-from-step-0   # 32+ characters
WHATSAPP_GRAPH_VERSION=v23.0
```

Then run this. It reads your number from Meta and sends nothing:
```bash
php bin/console whatsapp:check
```

### 3.4 Webhook (replies and button taps)

1. In the app, open **WhatsApp → Configuration → Webhook → Edit**:
   - **Callback URL:** `https://kodihub.co.ke/hooks/whatsapp`
   - **Verify token:** the value of `WHATSAPP_VERIFY_TOKEN`
   - Click **Verify and save**.
2. Under **Webhook fields**, **Subscribe** to `messages`.
3. Switch the app to **Live** mode (top of the app dashboard). It needs a privacy policy URL; use `https://kodihub.co.ke/privacy`.

### 3.5 Message templates

WhatsApp messages that start a conversation must use templates that Meta has approved.

1. Print exactly what to create:
   ```bash
   php bin/console whatsapp:templates --print
   ```
2. In **WhatsApp Manager → Message templates → Create template**, create each template it lists:
   - Category: **Utility**. Name: exactly as printed. Language: as printed.
   - Body, header and buttons: as printed. Quick-reply buttons in the same order; URL buttons with the printed **Dynamic** URL.
   - Meta asks for sample values; any realistic example works.
3. Approval usually takes minutes to a day. Then copy the approvals into the app:
   ```bash
   php bin/console whatsapp:templates
   ```
   Run it again after any change at Meta. A template that is not approved is never used: that message goes by SMS.

### 3.6 Test it

1. Sign in as a caretaker, open **Account**, and click **Get them on WhatsApp**. You should get the welcome message on WhatsApp with a **Stop WhatsApp** button.
2. Send `hi` to the business number from your phone. You get the help text back on WhatsApp.
3. Tap **Stop WhatsApp** (or send `STOP`). The confirmation comes by SMS, and reminders go back to SMS.
4. On the field onboarding form, tick **Caretaker prefers WhatsApp**. The consent ask arrives with **Yes / No** buttons.
5. On an area page with no listings, tap **Tell me when one opens**, pick **WhatsApp**, and tap **Yes, alert me** on the message you receive.

---

## 4. Background jobs (all channels need these)

1. Keep one worker always running. With systemd, use a unit with `Restart=always` running:
   ```
   php /var/www/kodihub/bin/console queue:work
   ```
2. Add the scheduled jobs with `crontab -e` as the web user:
   ```cron
   * * * * *    cd /var/www/kodihub && php bin/console queue:heartbeat && php bin/console notifications:fallback
   */5 * * * *  cd /var/www/kodihub && php bin/console alerts:send
   0 * * * *    cd /var/www/kodihub && php bin/console reminders:send
   30 3 * * *   cd /var/www/kodihub && php bin/console alerts:prune && php bin/console uploads:prune
   ```

---

## 5. Trying everything on your computer (no accounts needed)

Put these in your local `.env`:

```ini
APP_ENV=local
SMS_GATEWAY=log          # every SMS is written to sms.txt in the project folder
WHATSAPP_GATEWAY=log     # WhatsApp messages go to var/notifications.log
STORAGE_DRIVER=local
```

Then:

```bash
php bin/console whatsapp:templates                         # approves the templates locally (log gateway only)
php bin/console whatsapp:opt-in +254712345678              # a caretaker who chose WhatsApp
php bin/console whatsapp:simulate +254712345678 "hi"        # pretend they wrote to us
php bin/console whatsapp:simulate +254712345678 --tap=r.42.v    # pretend they tapped "Still vacant" on renewal 42
php bin/console whatsapp:simulate +254712345678 --media=image   # pretend they sent a photo
php bin/console queue:work --stop-when-empty               # answer them
```

To see the messages, open `sms.txt` and `var/notifications.log`. A button's payload is printed
in the log; copy it into `whatsapp:simulate … --payload=…` to tap it. The simulate command
refuses to run in production.

---

## 6. When something does not work

| What you see | What to check |
|---|---|
| `sms:check`: HTTP 401 | `AT_USERNAME` must be the app's username (not your email), and the key must belong to that app. Sandbox keys only work with `AT_USERNAME=sandbox`. |
| SMS fails with `InvalidSenderId` | The sender ID is not approved yet. Empty `SMS_SENDER_ID`. |
| SMS fails with `InsufficientBalance` | Top up. The message is retried automatically. |
| Replies get no answer | The callback URL is missing or wrong (rerun `sms:check --show-secret`); `WEBHOOK_ALLOWED_IPS` blocks Africa's Talking; or the queue worker is not running. |
| Africa's Talking shows 403 on callbacks | The secret in the URL does not match `WEBHOOK_SECRET`, or the caller's IP is not in `WEBHOOK_ALLOWED_IPS`. |
| Meta says "callback could not be verified" | `WHATSAPP_VERIFY_TOKEN` does not match, the site is not on https, or `WHATSAPP_GATEWAY` is not `meta` (then `/hooks/whatsapp` does not exist). |
| WhatsApp messages still go by SMS | The template is not approved (`whatsapp:check` shows each one), or `whatsapp:templates` was not run after approval, or the person has not chosen WhatsApp. |
| `whatsapp:check`: "Meta refused" | The token expired or lacks the two permissions; generate a new system-user token. |
| Photo upload fails in the browser | The CORS policy on `kodihub-incoming` (step 2.3.4) must have exactly your site's address, with `https://` and no trailing slash. |
| `storage:check`: "incoming is NOT public" fails | Turn off public access and the r2.dev subdomain on `kodihub-incoming`. |
| Forms say "The anti-bot check failed" | The Turnstile widget's hostnames must include the site's exact host. |
