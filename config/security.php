<?php

declare(strict_types=1);

use App\Core\Env;

$csv = static function (string $key, string $default = ''): array {
    return array_values(array_filter(array_map('trim', explode(',', Env::string($key, $default)))));
};

return [
    'session' => [
        'cookie' => 'KH_SID',
        'secure' => Env::bool('SESSION_SECURE', true),
        'lifetime' => 604800,             // 7 days; staff get 30 min idle enforced in Accounts
        'idle_timeout_staff' => 1800,
        'idle_timeout_caretaker' => 604800,
        // Absolute session age, however active: staff sign in again every working day.
        'max_age_staff' => 43200,          // 12 h
        'max_age_caretaker' => 2592000,    // 30 days
    ],
    // CIDRs allowed to set X-Forwarded-For (Cloudflare ranges in production). Empty: trust the peer IP.
    'trusted_proxies' => $csv('TRUSTED_PROXIES'),
    'rate_store' => Env::string('RATE_STORE', 'file'), // file | redis
    'csrf' => [
        'field' => '_token',
        'skip_prefixes' => ['/hooks/'], // provider webhooks are verified separately
    ],
    'login_code' => [
        'ttl' => 300,
        'max_attempts' => 5,
        'lockout' => 1800, // 30 minutes
    ],
    'turnstile' => [
        'site_key' => Env::string('TURNSTILE_SITE_KEY', ''),
        'secret' => Env::string('TURNSTILE_SECRET', ''),
    ],
    // Policy name -> ordered list of rules. First breach wins. Scopes: ip | visitor | phone | user.
    'rate_limits' => [
        'default' => [
            ['limit' => 300, 'window' => 60, 'scope' => 'ip'],
        ],
        'map.api' => [
            ['limit' => 120, 'window' => 60, 'scope' => 'ip'],
        ],
        // Landing pages + sitemap (design §15): generous for crawlers, bounded for scrapers.
        'public.read' => [
            ['limit' => 240, 'window' => 60, 'scope' => 'ip'],
        ],
        'login.send' => [
            ['limit' => 1, 'window' => 60, 'scope' => 'phone'],
            ['limit' => 5, 'window' => 3600, 'scope' => 'phone'],
            ['limit' => 10, 'window' => 3600, 'scope' => 'ip'],
        ],
        // Staff password: per IP and per address, so one bot cannot spray many accounts
        // and many bots cannot hammer one account (the account also locks after 5).
        'login.password' => [
            ['limit' => 5, 'window' => 300, 'scope' => 'ip'],
            ['limit' => 20, 'window' => 3600, 'scope' => 'ip'],
            ['limit' => 10, 'window' => 3600, 'scope' => 'email'],
        ],
        // Caretaker buttons (Still vacant / Taken, sign out other devices).
        'my.write' => [
            ['limit' => 30, 'window' => 60, 'scope' => 'user'],
            ['limit' => 300, 'window' => 3600, 'scope' => 'user'],
        ],
        // Staff setup links: 256-bit tokens, so this only stops hammering.
        'login.setup' => [
            ['limit' => 10, 'window' => 300, 'scope' => 'ip'],
            ['limit' => 30, 'window' => 3600, 'scope' => 'ip'],
        ],
        'account.security' => [
            ['limit' => 5, 'window' => 900, 'scope' => 'user'],
            ['limit' => 20, 'window' => 86400, 'scope' => 'user'],
        ],
        'login.verify' => [
            ['limit' => 5, 'window' => 300, 'scope' => 'ip'],
            ['limit' => 20, 'window' => 3600, 'scope' => 'ip'],
        ],
        // Phone reveal: a renter calls a handful of places; a scraper harvesting numbers hits these.
        // ip scope too: a visitor hash changes with the User-Agent.
        'reveal' => [
            ['limit' => 20, 'window' => 3600, 'scope' => 'visitor'],
            ['limit' => 60, 'window' => 86400, 'scope' => 'visitor'],
            ['limit' => 60, 'window' => 3600, 'scope' => 'ip'],
        ],
        // Reports: 1 per listing per visitor is enforced in the DB (ReportService).
        'report' => [
            ['limit' => 5, 'window' => 86400, 'scope' => 'visitor'],
            ['limit' => 20, 'window' => 86400, 'scope' => 'ip'],
        ],
        'listing.new' => [
            ['limit' => 50, 'window' => 86400, 'scope' => 'user'], // 5/day on probation: ListingService::PROBATION_DAILY_LIMIT, checked in the DB
        ],
        'upload' => [
            ['limit' => 30, 'window' => 3600, 'scope' => 'user'],
        ],
        // Each photo is three requests (sign, file, complete) plus status polls.
        'upload.step' => [
            ['limit' => 120, 'window' => 3600, 'scope' => 'user'],
        ],
        // Renewal links (/r/{token}): the token is 256 random bits, these only bound scanners.
        // Alert sign-up (design §16): each one can send an SMS, so it is tight per IP and phone.
        'alert.signup' => [
            ['limit' => 5, 'window' => 3600, 'scope' => 'ip'],
            ['limit' => 20, 'window' => 86400, 'scope' => 'ip'],
            ['limit' => 3, 'window' => 86400, 'scope' => 'phone'],
        ],
        // Alert manage links: 256-bit tokens, this only bounds scanners.
        'alert.manage' => [
            ['limit' => 30, 'window' => 60, 'scope' => 'ip'],
        ],
        'renewal.view' => [
            ['limit' => 30, 'window' => 60, 'scope' => 'ip'],
        ],
        'renewal.answer' => [
            ['limit' => 10, 'window' => 60, 'scope' => 'ip'],
            ['limit' => 60, 'window' => 3600, 'scope' => 'ip'],
        ],
        // Back-office searches (users, audit): generous for a person, a wall for a script.
        'admin.read' => [
            ['limit' => 120, 'window' => 60, 'scope' => 'user'],
            ['limit' => 2000, 'window' => 3600, 'scope' => 'user'],
        ],
        'admin.write' => [
            ['limit' => 30, 'window' => 60, 'scope' => 'user'],
            ['limit' => 600, 'window' => 3600, 'scope' => 'user'],
        ],
        // Provider callbacks come from a few IPs in bursts.
        'hooks' => [
            ['limit' => 600, 'window' => 60, 'scope' => 'ip'],
        ],
    ],
    'webhooks' => [
        'allowed_ips' => $csv('WEBHOOK_ALLOWED_IPS', '127.0.0.1'),
        'secret' => Env::string('WEBHOOK_SECRET', ''),
    ],
];
