<?php

return [
    // This is a separate operational opt-in, in addition to an administrator's
    // in-app approval. Do not set it merely to preview reminders.
    'enabled' => env('FEE_REMINDER_DISPATCH_ENABLED', false),
    'max_claims_per_run' => 100,
];
