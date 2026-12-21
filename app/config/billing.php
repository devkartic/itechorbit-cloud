<?php

return [
    // Grace preserves dashboard/payment access, not unpaid AI entitlements.
    'grace_days' => 7,
    'reminder_days' => [7, 3, 1, 0],
    // No gateway or reusable payment mandate has been configured.
    'automatic_collection_enabled' => false,
];
