<?php

/*
|--------------------------------------------------------------------------
| What a non-production server may send to the outside
|--------------------------------------------------------------------------
|
| Seeded and tested accounts carry made-up contacts: addresses on reserved domains that cannot receive mail, and
| numbers that may belong to real people. With the guard on, an email to a reserved address is dropped and a text goes
| only to the team's own numbers (UAT_PHONES), so a pilot server does not fill its sender's inbox with bounces or text a
| stranger. Written down in storage/logs/outbound.log.
|
| Off by default (local development reads its mail in Mailpit), switched on in the pilot host's .env, and ignored in
| production, where every real recipient must be reached.
|
*/

return [
    'guard' => (bool) env('OUTBOUND_GUARD', false),

    // An address on one of these, or on a subdomain of one, cannot receive mail (RFC 2606, RFC 6761).
    'reserved_domains' => ['example.com', 'example.org', 'example.net', 'example', 'test', 'invalid', 'localhost'],
];
