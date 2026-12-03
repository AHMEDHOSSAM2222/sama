<?php
// Copy this file to config/config.php and adjust. Environment variables override these values.
return [
    'db' => [
        'host'    => getenv('DB_HOST') ?: '127.0.0.1',
        'port'    => (int) (getenv('DB_PORT') ?: 3306),
        'name'    => getenv('DB_NAME') ?: 'sama_hr',
        'user'    => getenv('DB_USER') ?: 'root',
        'pass'    => getenv('DB_PASS') !== false ? getenv('DB_PASS') : '',
    ],

    // Public URL of the app, e.g. "https://hr.example.com". Leave empty to detect it from the request.
    // Browser fingerprint (WebAuthn) only works on https:// or on http://localhost.
    'app_url' => getenv('APP_URL') ?: '',

    // Set to true when running behind a reverse proxy / load balancer that sets X-Forwarded-* headers.
    'trust_proxy' => filter_var(getenv('TRUST_PROXY') ?: false, FILTER_VALIDATE_BOOL),

    'debug' => filter_var(getenv('APP_DEBUG') ?: false, FILTER_VALIDATE_BOOL),

    // Folder for uploaded employee documents and leave attachments (medical reports). Empty = the "storage" folder.
    // It must not be inside "public".
    'storage_path' => getenv('STORAGE_PATH') ?: '',

    // Email notifications are hidden: requests notify people inside the system (the bell).
    // Set to true to show Settings → Email notifications and also send emails.
    'email_notifications' => filter_var(getenv('EMAIL_NOTIFICATIONS') ?: false, FILTER_VALIDATE_BOOL),
];
