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
    'Places' => false, // Phase 2
    'Alerts' => false, // Phase 2
];
