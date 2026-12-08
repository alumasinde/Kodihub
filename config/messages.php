<?php

declare(strict_types=1);

// Default SMS copy (English). A matching active row in notification_templates overrides it.
// Placeholders in {curly}; {app.name} comes from config. Every code needs a policy in config/notifications.php.
return [
    'login_code' => '{app.name}: your login code is {code}. It expires in 5 minutes.',
    'consent' => '{app.name}: {agent} added you as caretaker for {building}. Reply YES to manage it and get vacancy checks, or STOP to opt out.',
    'renewal_check' => '{app.name}: Is the {unit} still vacant? Reply 1 = Yes, 2 = Taken. Or tap {link}',
    'dispute_check' => '{app.name}: renters say the {unit} is taken, so it is hidden. Reply 1 = still vacant, 2 = taken. Or tap {link}',
    'listing_rejected' => '{app.name}: your {unit} listing was not approved{reason}. Fix it and post again.',
    'moderation_alert' => '{app.name}: {name} ({phone}) was auto-suspended — a rejected listing left their trust at 0.',
    'account_suspended' => '{app.name}: your account was suspended{reason}. Reply HELP to reach us.',
    'account_restored' => '{app.name}: your account is active again. You can sign in and post as before.',
    'password_changed' => '{app.name}: the sign-in email and password on your staff account were changed{when}. Not you? Reply HELP now.',
    'password_locked' => '{app.name}: 5 wrong passwords on your staff account. Password sign-in is locked for 30 minutes. Not you? Reply HELP.',
    'password_removed' => '{app.name}: your staff sign-in was reset on our server and every device was signed out. Use the new setup link you were given. Not expecting this? Call your admin now.',
    'help' => '{app.name}: reply 1 = still vacant, 2 = taken, STOP = no more messages.',
    'opt_out' => '{app.name}: you are opted out. Reply START to opt back in.',
    'opt_in' => '{app.name}: you will get messages again. Reply STOP to opt out.',
    'test' => '{app.name}: test message. Delivery works.',
    'whatsapp_welcome' => '{app.name}: reminders will now come on WhatsApp. Send STOP there any time to go back to SMS.',
    'whatsapp_stopped' => '{app.name}: no more WhatsApp messages; we will use SMS. Send START on WhatsApp to allow it again.',
    'whatsapp_started' => '{app.name}: WhatsApp allowed again. To get reminders here, choose WhatsApp in your account.',
    'whatsapp_media' => '{app.name}: we can only read text and button replies, not photos or voice notes. Reply HELP for options.',
    'alert_confirm' => '{app.name}: reply YES to get SMS alerts for {label}. Ignore this if you did not ask.',
    'alert_on' => '{app.name}: alert on for {label}. We will tell you when one is listed. Manage: {link}',
    'alert_full' => '{app.name}: you already have 3 alerts. Stop one first, then sign up again: {link}',
    'alert_match' => '{app.name}: {unit}, {rent}, just listed ({label}). {link}',
    'alert_matches' => '{app.name}: {count} new places for {label}. See them: {link}',
    'alert_ended' => '{app.name}: your alert for {label} has ended. Set a new one any time: {link}',
];
