<?php

/*
|--------------------------------------------------------------------------
| Text messages (R1.6, R1.17, R6.1)
|--------------------------------------------------------------------------
|
| The sender is how a text message reaches a mobile number: `smsgate` sends it
| through SMS Gateway for Android (capcom6/android-sms-gateway, Backlog B11),
| `log` writes it to the application log, `mail` emails it to Mailpit so it can
| be seen as it would read on a phone. The last two refuse to run in production.
|
| The gateway has three modes that differ only in URL and credentials: the
| phone's own local server, the public cloud (the default below) and a private
| server. The username and password are the ones its app shows, come from the
| environment only, and are never committed.
|
*/

return [
    'sender' => env('SMS_SENDER', 'log'),

    'gate' => [
        'url' => env('SMS_GATE_URL', 'https://api.sms-gate.app/3rdparty/v1/messages'),
        'username' => env('SMS_GATE_USERNAME'),
        'password' => env('SMS_GATE_PASSWORD'),
    ],
];
