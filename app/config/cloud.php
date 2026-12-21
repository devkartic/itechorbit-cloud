<?php

return [
    'bootstrap_admin_password' => env('CLOUD_BOOTSTRAP_ADMIN_PASSWORD'),
    'site_assistant_enabled' => (bool) env('SITE_ASSISTANT_ENABLED', env('SITE_CHATBOT_ENABLED', true)),
    'site_assistant_public_id' => env('SITE_ASSISTANT_PUBLIC_ID', env('SITE_CHATBOT_PUBLIC_ID')),
    'dashboard_host' => env('CLOUD_HOST', 'cloud.localhost'),
    'api_host' => env('API_HOST', 'api.localhost'),
    // Trust only the new gateway's addresses/CIDRs. Never trust every proxy.
    'trusted_proxies' => array_values(array_filter(explode(',', (string) env('TRUSTED_PROXIES', '')))),
    'local_mfa_bypass_user_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('LOCAL_MFA_BYPASS_USER_IDS', ''))), fn ($id) => ctype_digit($id))),
    'api_url' => env('API_URL', 'http://api.localhost:18081'),
];
