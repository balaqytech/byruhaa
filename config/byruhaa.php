<?php

return [
    'approval_mechanism' => env('BYRUHAA_APPROVAL_MECHANISM', 'auto'),
    'seat_hold_minutes' => (int) env('BYRUHAA_SEAT_HOLD_MINUTES', 15),

    'minor_accounts' => [
        'enabled' => filter_var(env('MINOR_ACCOUNTS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'otp_expiry_minutes' => (int) env('MINOR_ACCOUNT_OTP_EXPIRY_MINUTES', 10),
        'policy_version' => env('MINOR_ACCOUNT_POLICY_VERSION', 'phase-2b'),
        'policy_text' => env('MINOR_ACCOUNT_POLICY_TEXT', 'guardian-consent-store-purchase-wallet-default'),
        'consent_text' => 'أوافق بصفتي ولي الأمر على إنشاء حساب للقائد (الابن أو الطالب) وربطه بحسابي، وعلى إتاحة استخدامه لمتجر بيرحاء. يُفعّل الدفع من محفظته تلقائيًا بعد تفعيل الحساب ويمكنني إيقافه أو تعليق المحفظة في أي وقت.',
        'browser_notifications' => [
            'enabled' => filter_var(env('MINOR_BROWSER_NOTIFICATIONS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'policy_version' => env('MINOR_BROWSER_NOTIFICATIONS_POLICY_VERSION', 'minor-account-notifications-v2'),
            'policy_text' => env('MINOR_BROWSER_NOTIFICATIONS_POLICY_TEXT', 'guardian-consent-minor-account-notifications'),
            'consent_text' => 'أوافق على تلقي القائد جميع الإشعارات المتعلقة بحسابه وخدماته، بما فيها الطلبات والمحفظة وأي أنواع تضاف مستقبلًا. قد تظهر تفاصيل الإشعار على شاشة القفل في جهازه.',
            'order_statuses' => [
                'confirmed',
                'ready_for_pickup',
                'completed',
                'rejected',
                'cancelled',
                'refunded',
            ],
            'duplicate_window_hours' => (int) env('MINOR_BROWSER_NOTIFICATIONS_DUPLICATE_WINDOW_HOURS', 24),
        ],
    ],

    'wallets' => [
        'enabled' => filter_var(env('WALLETS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'minimum_top_up_baisa' => (int) env('WALLET_MINIMUM_TOP_UP_BAISA', 100),
        'maximum_top_up_baisa' => (int) env('WALLET_MAXIMUM_TOP_UP_BAISA', 100_000_000),
        'phone_otp_expiry_minutes' => (int) env('WALLET_PHONE_OTP_EXPIRY_MINUTES', 10),
        'phone_otp_max_attempts' => (int) env('WALLET_PHONE_OTP_MAX_ATTEMPTS', 5),
        'phone_otp_resend_seconds' => (int) env('WALLET_PHONE_OTP_RESEND_SECONDS', 60),
        'consent_policy_version' => env('WALLET_CONSENT_POLICY_VERSION', 'wallet-spending-v1'),
        'consent_policy_text' => env('WALLET_CONSENT_POLICY_TEXT', 'guardian-consent-wallet-spending'),
    ],

    'admin_integration' => [
        'outbound_events_enabled' => filter_var(env('BYRUHAA_ADMIN_OUTBOUND_EVENTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'enabled' => filter_var(env('BYRUHAA_ADMIN_INTEGRATION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'review_enabled' => filter_var(env('BYRUHAA_ADMIN_BOOKING_REVIEW_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'cancel_enabled' => filter_var(env('BYRUHAA_ADMIN_BOOKING_CANCEL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'token' => env('BYRUHAA_ADMIN_INTEGRATION_TOKEN'),
        'staff_user_id' => (int) env('BYRUHAA_ADMIN_INTEGRATION_STAFF_USER_ID', 0),
    ],

    'customer_magic_links' => [
        'enabled' => filter_var(env('CUSTOMER_MAGIC_LINK_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'webhook_url' => env('CUSTOMER_MAGIC_LINK_WEBHOOK_URL'),
        'webhook_bearer_token' => env('CUSTOMER_MAGIC_LINK_WEBHOOK_BEARER_TOKEN'),
        'webhook_signing_secret' => env('CUSTOMER_MAGIC_LINK_WEBHOOK_SIGNING_SECRET'),
    ],

    'uchat' => [
        'api_token' => env('UCHAT_API_TOKEN'),
        'webhook_url' => env('UCHAT_WEBHOOK_URL'),
        'webhook_bearer_token' => env('UCHAT_WEBHOOK_BEARER_TOKEN'),
        'webhook_signing_secret' => env('UCHAT_WEBHOOK_SIGNING_SECRET'),
        'owner_key_secret' => env('UCHAT_STORE_OWNER_KEY_SECRET'),
        'rate_limit' => (int) env('UCHAT_RATE_LIMIT', 60),
    ],

    'webhooks' => [
        'timeout' => env('BYRUHAA_WEBHOOK_TIMEOUT', 10),
        'queue' => env('BYRUHAA_WEBHOOK_QUEUE', 'default'),
    ],
];
