<?php
/**
 * Hostinger MySQL & Mail Configuration (Template)
 * Copy to php-api/config.php (gitignored) and fill in production credentials.
 */
return [
    'db_host' => getenv('DB_HOST') ?: 'localhost',
    'db_port' => (int)(getenv('DB_PORT') ?: 3306),
    'db_name' => getenv('DB_NAME') ?: 'u132569557_cortex_hms',
    'db_user' => getenv('DB_USER') ?: 'u132569557_cortex_admin',
    'db_pass' => getenv('DB_PASS') ?: '',

    // Optional: Hostinger Mail API token or SMTP for prescription email sending
    'hostinger_mail_api_token' => getenv('HOSTINGER_MAIL_API_TOKEN') ?: '',
    'smtp_host' => getenv('SMTP_HOST') ?: 'smtp.gmail.com',
    'smtp_port' => (int)(getenv('SMTP_PORT') ?: 587),
    'smtp_user' => getenv('SMTP_USER') ?: '',
    'smtp_pass' => getenv('SMTP_PASS') ?: '',
    'smtp_from' => getenv('SMTP_FROM') ?: '',

    // Public base URL for uploaded investigation files and print links
    'site_url' => getenv('SITE_URL') ?: 'https://springy-seashell-boar-09.hostingersite.com',

    // Convex deployment used by external channels (e.g. WhatsApp Assistant bookings)
    'convex_url' => getenv('CONVEX_URL') ?: 'https://majestic-setter-702.convex.cloud',

    // Shared secret for push webhooks from Convex -> Hostinger
    'sync_secret' => getenv('SYNC_SECRET') ?: '',

    // Allowed CORS origins (comma-separated or '*')
    'cors_origin' => '*',
];
