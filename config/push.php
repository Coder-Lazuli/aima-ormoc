<?php

/*
|--------------------------------------------------------------------------
| Push notifications (R6.1)
|--------------------------------------------------------------------------
|
| The sender is how a push reaches a donor's phone: `fcm` sends it through Firebase Cloud Messaging (Android only; Backlog
| B176), `log` writes it to the application log. The `log` sender refuses to run in production.
|
| `fcm` needs the Firebase project's id and the path to the service-account JSON key Firebase gives out (Project settings,
| Service accounts, Generate new private key). The key is a secret: it stays outside the repository and the web root, and
| comes from the environment only. Without them a push is skipped, not failed.
|
*/

return [
    'sender' => env('PUSH_SENDER', 'log'),

    'fcm' => [
        'project_id' => env('FCM_PROJECT_ID'),
        'credentials' => env('FCM_CREDENTIALS_PATH'),
    ],

    /*
    | Push to a donor's browser (Web Push, B176). The VAPID key pair identifies this server to the browsers' push services;
    | make one with `php artisan push:vapid-keys`. The private key is a secret, from the environment only. Without both keys
    | a browser push is skipped, not failed.
    |
    | The subject is sent to the push services (Google, Mozilla, Apple) with every push, so it is the site's own address,
    | never a person's email. `allowed_hosts` are the only hosts the server will post a push to (a `*.` entry is any host
    | under it): a browser gives the server its address, and an address on any other host is refused.
    */
    'web' => [
        'public_key' => env('WEBPUSH_VAPID_PUBLIC_KEY'),
        'private_key' => env('WEBPUSH_VAPID_PRIVATE_KEY'),
        'subject' => env('WEBPUSH_VAPID_SUBJECT', env('APP_URL', 'http://localhost')),
        'allowed_hosts' => [
            'fcm.googleapis.com',
            '*.push.services.mozilla.com',
            '*.notify.windows.com',
            '*.push.apple.com',
        ],
    ],
];
