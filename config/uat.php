<?php

/*
|--------------------------------------------------------------------------
| UAT and panel-demo sessions
|--------------------------------------------------------------------------
|
| What `php artisan uat:seed` needs. None of it is committed with a real value: the contacts are the team's own
| addresses and numbers, set in `.env` on the host that runs the sessions.
|
|  - UAT_DATABASES: the databases a session may be seeded into (comma-separated). Anything else is refused, so the
|    shared development database can never be reset by a session seeder.
|  - UAT_EMAILS / UAT_PHONES: the team's real contacts, in the order of `App\Support\Uat\UatSlot`.
|  - UAT_PASSWORD: the one password every seeded session account gets.
|
*/

$list = fn (string $key): array => array_values(array_filter(array_map('trim', explode(',', (string) env($key, '')))));

return [
    'databases' => $list('UAT_DATABASES'),
    'emails' => $list('UAT_EMAILS'),
    'phones' => $list('UAT_PHONES'),

    // Real contacts that only sit on donors with no account, as the contacts a blood bank has on file for them (sent
    // nothing, never verified). They must not be a contact a tester will type. Empty: invented addresses are used.
    'spare_emails' => $list('UAT_SPARE_EMAILS'),
    'spare_phones' => $list('UAT_SPARE_PHONES'),
    'password' => env('UAT_PASSWORD'),

    // Where the guard remembers that a database was seeded by a session, and where the dumps go.
    'markers_path' => storage_path('app/uat-markers'),
    'dumps_path' => storage_path('app/uat-dumps'),
    'mysqldump' => env('UAT_MYSQLDUMP', 'mysqldump'),
];
