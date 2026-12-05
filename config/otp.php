<?php

/*
|--------------------------------------------------------------------------
| One-time codes (R1.6)
|--------------------------------------------------------------------------
|
| The sender is how a code reaches a person: `log` writes it to the
| application log, `mail` emails it, and to a phone contact sends a text
| message through the SMS sender (config/sms.php).
|
*/

return [
    'sender' => env('OTP_SENDER', 'log'),

    // Outside production, also write every emailed or texted code to storage/logs/otp.log, whatever LOG_LEVEL is, so a
    // slow or lost message does not stop a tester. Never in production, whatever this says.
    'log_fallback' => (bool) env('OTP_LOG_FALLBACK', true),
];
