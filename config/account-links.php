<?php

/*
|--------------------------------------------------------------------------
| Account links (R1.17)
|--------------------------------------------------------------------------
|
| Single-use links for activating a new account and for resetting a forgotten
| password (R1.9). An invitation may sit unopened in an inbox for a while; a
| reset link protects an account that already works, so it lives much shorter.
|
| The sender is how a link reaches a person: `mail` emails it, `log` writes
| it to the application log and refuses to run in production, because the log
| would then hold live tokens. `mail` sends a phone contact a text message
| through the SMS sender (config/sms.php).
|
| A mobile number is sent no link, since carriers may filter them in a text:
| the person asks for a 6-digit code on the forgot-password page instead.
| It lives as short as a reset link, and dies after a few wrong guesses.
|
*/

return [
    'activation_hours' => (int) env('ACCOUNT_ACTIVATION_HOURS', 24),

    'reset_minutes' => (int) env('ACCOUNT_RESET_MINUTES', 15),

    'code_minutes' => (int) env('ACCOUNT_CODE_MINUTES', 15),

    'code_max_attempts' => (int) env('ACCOUNT_CODE_MAX_ATTEMPTS', 5),

    'sender' => env('ACCOUNT_LINK_SENDER', 'log'),

    // R1.17: how many links one staff member may send, per hour. Per contact, so one inbox is not
    // flooded, and overall, so one account cannot send to many people in a row. A person's own
    // requests on the public form have their own limits (AccountLinkController).
    'staff_per_contact_per_hour' => (int) env('ACCOUNT_LINK_STAFF_PER_CONTACT', 3),

    'staff_per_hour' => (int) env('ACCOUNT_LINK_STAFF_PER_HOUR', 18),
];
