<?php

declare(strict_types=1);

use App\Core\Env;

return [
    // log: append to var/notifications.log (refused in production) | africastalking
    'sms_gateway' => Env::string('SMS_GATEWAY', 'log'),
    'log_file' => dirname(__DIR__) . '/var/notifications.log',

    // Dev only (ignored in production): each SMS is also written to this file as soon as it is
    // created, code first, so sign-in codes need no queue worker. SMS_DEV_FILE=off turns it off.
    'dev_file' => match ($devFile = Env::string('SMS_DEV_FILE')) {
        'off' => '',
        '' => Env::string('SMS_GATEWAY', 'log') === 'log' ? dirname(__DIR__) . '/sms.txt' : '',
        default => $devFile,
    },

    'africastalking' => [
        'username' => Env::string('AT_USERNAME', ''), // 'sandbox' selects the sandbox API
        'api_key' => Env::string('AT_API_KEY', ''),
        'sender_id' => Env::string('SMS_SENDER_ID', 'KODIHUB'),
    ],

    // WhatsApp (design §18). off: never used | log: dev, written to var/notifications.log and
    // sms.txt (refused in production) | meta: the WhatsApp Cloud API. SMS stays the base layer:
    // critical templates never use WhatsApp, and only people who opted in get it.
    'whatsapp' => [
        'gateway' => Env::string('WHATSAPP_GATEWAY', 'off'),
        'phone_number_id' => Env::string('WHATSAPP_PHONE_NUMBER_ID', ''),
        'waba_id' => Env::string('WHATSAPP_WABA_ID', ''),
        'token' => Env::string('WHATSAPP_TOKEN', ''),
        'app_secret' => Env::string('WHATSAPP_APP_SECRET', ''),
        'verify_token' => Env::string('WHATSAPP_VERIFY_TOKEN', ''),
        // Pinned on purpose; raise it after reading Meta's changelog.
        'graph_version' => Env::string('WHATSAPP_GRAPH_VERSION', 'v23.0'),
        // No "delivered" report this many seconds after sending: the SMS copy goes instead.
        'fallback_after' => 900,
        // This many failed WhatsApp sends in a row mark a number unreachable for unreachable_for seconds.
        'unreachable_after' => 3,
        'unreachable_for' => 2592000,
        // Our locale => Meta's language code for the template.
        'languages' => ['en' => 'en', 'sw' => 'sw'],
    ],

    // Longer messages are refused: each 153-character part is billed.
    'sms_max_segments' => 3,

    // No non-critical messages between these hours, Nairobi time; they wait until 'end'.
    'quiet_hours' => ['start' => 21, 'end' => 7],

    // Non-critical messages per phone in any 24 hours; the rest are suppressed.
    'daily_cap' => 5,

    // Every template code that may be sent. Unknown codes are refused.
    // critical: skips quiet hours, the daily cap and opt-outs (user asked for it, or confirms an opt-out).
    // ttl: seconds after which an unsent message is dropped as stale.
    // whatsapp: the approved Meta template to use for people who opted in (never on critical ones).
    //   template: its name in WhatsApp Manager; params: our placeholders, in {{1}}, {{2}}… order;
    //   url: a URL button whose fixed part is app.url + prefix and whose {{1}} is the rest of
    //   that placeholder (a link that does not start with it is refused, so no off-site links);
    //   fallback: if WhatsApp fails or is not delivered in time, send the SMS copy.
    'templates' => [
        'login_code' => ['critical' => true, 'queue' => 'high', 'ttl' => 300],
        'opt_out' => ['critical' => true, 'queue' => 'high'],
        'opt_in' => ['critical' => true, 'queue' => 'high'],
        // WhatsApp versions (design §18). Buttons in the template's order: ['reply' => answer] is a
        // quick reply whose payload is signed for 'kind' + the id in param 'ref'; ['url' => param,
        // 'prefix' => path] is a link button carrying what follows app.url + prefix. 'image' names
        // a param holding one of our photo URLs (header). `php bin/console whatsapp:templates --print`
        // prints what to create in Meta for each.
        'consent' => ['queue' => 'default', 'whatsapp' => [
            'template' => 'kodihub_consent', 'params' => ['agent', 'building'], 'kind' => 'c', 'ref' => 'ref',
            'buttons' => [['reply' => 'y'], ['reply' => 'n']], 'fallback' => true,
        ]],
        'renewal_check' => ['queue' => 'default', 'ttl' => 86400, 'whatsapp' => [
            'template' => 'kodihub_renewal_check', 'params' => ['unit'], 'kind' => 'r', 'ref' => 'ref',
            'buttons' => [['reply' => 'v'], ['reply' => 't'], ['url' => 'link', 'prefix' => '/r/']], 'fallback' => true,
        ]],
        'dispute_check' => ['queue' => 'high', 'ttl' => 86400, 'whatsapp' => [
            'template' => 'kodihub_dispute_check', 'params' => ['unit'], 'kind' => 'r', 'ref' => 'ref',
            'buttons' => [['reply' => 'v'], ['reply' => 't'], ['url' => 'link', 'prefix' => '/r/']], 'fallback' => true,
        ]],
        // Sent once when someone picks WhatsApp in their account: proves the number works, offers Stop.
        'whatsapp_welcome' => ['queue' => 'default', 'ttl' => 86400, 'whatsapp' => [
            'template' => 'kodihub_welcome', 'params' => [], 'kind' => 'w', 'ref' => 'ref',
            'buttons' => [['reply' => 's']], 'fallback' => false,
        ]],
        // The answer to STOP on WhatsApp goes by SMS, at any hour, like opt_out.
        'whatsapp_stopped' => ['critical' => true, 'queue' => 'high'],
        'whatsapp_started' => ['queue' => 'high', 'ttl' => 3600],
        'whatsapp_media' => ['queue' => 'default', 'ttl' => 3600],
        // Renter alerts (design §16). alert_confirm is the double opt-in: critical-free, but its
        // own limits (per IP and phone) stop it being used to spam a number.
        'alert_confirm' => ['queue' => 'high', 'ttl' => 3600, 'whatsapp' => [
            'template' => 'kodihub_alert_confirm', 'params' => ['label'], 'kind' => 'a', 'ref' => 'ref',
            'buttons' => [['reply' => 'y']], 'fallback' => true,
        ]],
        'alert_on' => ['queue' => 'high', 'ttl' => 86400],
        'alert_full' => ['queue' => 'high', 'ttl' => 86400],
        'alert_match' => ['queue' => 'default', 'ttl' => 43200, 'whatsapp' => [
            'template' => 'kodihub_alert_match', 'params' => ['unit', 'rent', 'label'], 'image' => 'photo',
            'buttons' => [['url' => 'link', 'prefix' => '/l/']], 'fallback' => true,
        ]],
        'alert_matches' => ['queue' => 'default', 'ttl' => 43200, 'whatsapp' => [
            'template' => 'kodihub_alert_matches', 'params' => ['count', 'label'],
            'buttons' => [['url' => 'link', 'prefix' => '/a/']], 'fallback' => true,
        ]],
        'alert_ended' => ['queue' => 'default', 'ttl' => 86400],
        'listing_rejected' => ['queue' => 'default', 'ttl' => 86400],
        'moderation_alert' => ['queue' => 'high', 'ttl' => 86400],
        'account_suspended' => ['queue' => 'high', 'ttl' => 86400],
        'account_restored' => ['queue' => 'default', 'ttl' => 86400],
        // Security notices: the account holder must hear about these even at night or over the cap.
        'password_changed' => ['critical' => true, 'queue' => 'high', 'ttl' => 86400],
        // Not critical: the daily cap stops a stranger using lockouts to flood the phone.
        'password_locked' => ['queue' => 'high', 'ttl' => 3600],
        'password_removed' => ['critical' => true, 'queue' => 'high', 'ttl' => 86400],
        'help' => ['queue' => 'default', 'ttl' => 3600],
        'test' => ['queue' => 'default'],
    ],
];
