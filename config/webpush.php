<?php

use App\Models\PushSubscription;

return [

    /**
     * These are the keys for authentication (VAPID).
     * These keys must be safely stored and should not change.
     */
    'vapid' => [
        'subject' => env('VAPID_SUBJECT'),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'pem_file' => env('VAPID_PEM_FILE'),
    ],

    /**
     * This is model that will be used to for push subscriptions.
     */
    'model' => PushSubscription::class,

    /**
     * This is the name of the table that will be created by the migration and
     * used by the PushSubscription model shipped with this package.
     */
    'table_name' => env('WEBPUSH_DB_TABLE', 'push_subscriptions'),

    /**
     * This is the database connection that will be used by the migration and
     * the PushSubscription model shipped with this package.
     */
    'database_connection' => env('WEBPUSH_DB_CONNECTION', env('DB_CONNECTION', 'mysql')),

    /**
     * The push services a subscription may point at (App\Rules\PushEndpoint). The server POSTs to a
     * subscription's endpoint, so an address anywhere else (an internal host, a port scan) is
     * refused when subscribing and never pushed to. `*.` matches any subdomain. Chrome, Edge (FCM
     * and WNS), Firefox, Safari and the browsers built on them. More, comma separated, in
     * WEBPUSH_EXTRA_ENDPOINT_HOSTS.
     */
    'endpoint_hosts' => array_values(array_filter(array_map('trim', [
        'fcm.googleapis.com',
        'android.googleapis.com',
        '*.push.services.mozilla.com',
        '*.notify.windows.com',
        '*.push.apple.com',
        ...explode(',', (string) env('WEBPUSH_EXTRA_ENDPOINT_HOSTS', '')),
    ]))),

    /**
     * The Guzzle client options used by Minishlink\WebPush.
     */
    'client_options' => [],

    /**
     * The automatic padding in bytes used by Minishlink\WebPush.
     * Set to false to support Firefox Android with v1 endpoint.
     */
    'automatic_padding' => env('WEBPUSH_AUTOMATIC_PADDING', true),

];
