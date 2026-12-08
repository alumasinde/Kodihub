<?php

declare(strict_types=1);

// Keys are the directory names under app/Modules/. Off means no routes, no templates.
return [
    'Accounts' => true,
    'Buildings' => true,
    'Listings' => true,
    'Renewals' => true,
    'Reports' => true,
    'Leads' => true,
    'FieldOps' => true,
    'Moderation' => true,
    'Admin' => true,
    'Seo' => true, // design §15; S0 has no routes yet
    'Places' => false, // Phase 2
    'Alerts' => true, // design §16: renter alerts by SMS / WhatsApp
];
