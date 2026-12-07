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

    // Longer messages are refused: each 153-character part is billed.
    'sms_max_segments' => 3,

    // No non-critical messages between these hours, Nairobi time; they wait until 'end'.
    'quiet_hours' => ['start' => 21, 'end' => 7],

    // Non-critical messages per phone in any 24 hours; the rest are suppressed.
    'daily_cap' => 5,

    // Every template code that may be sent. Unknown codes are refused.
    // critical: skips quiet hours, the daily cap and opt-outs (user asked for it, or confirms an opt-out).
    // ttl: seconds after which an unsent message is dropped as stale.
    'templates' => [
        'login_code' => ['critical' => true, 'queue' => 'high', 'ttl' => 300],
        'opt_out' => ['critical' => true, 'queue' => 'high'],
        'opt_in' => ['critical' => true, 'queue' => 'high'],
        'consent' => ['queue' => 'default'],
        'renewal_check' => ['queue' => 'default', 'ttl' => 86400],
        'dispute_check' => ['queue' => 'high', 'ttl' => 86400],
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
