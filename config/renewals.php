<?php

declare(strict_types=1);

/*
 * Renewals (design §10 flow B, M13). A live listing drops off the map 7 days
 * after its last confirmation; the caretaker is asked on day 6.
 */
return [
    // Ask once a listing's last confirmation is this old.
    'ask_after_days' => 6,
    // Never ask about listings confirmed longer ago than this (stale since before renewals ran).
    'give_up_after_days' => 14,
    // A question stays "open" this long: one open question per phone, and SMS replies match it.
    'open_hours' => 72,
    // The /r/{token} link answers for this long after the SMS went out.
    'link_ttl_days' => 7,
    // Caretakers asked per reminders:send run.
    'batch_limit' => 500,
];
