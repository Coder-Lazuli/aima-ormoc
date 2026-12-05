<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

class PushVapidKeys extends Command
{
    /**
     * R6.1 (B176): makes the key pair this server signs browser pushes with, and prints it for the settings file. Nothing
     * is written, because the private key is a secret that belongs in `.env` and nowhere else. Make one pair per server and
     * keep it: a new pair stops every browser's subscription working, and each donor has to turn push on again.
     */
    protected $signature = 'push:vapid-keys';

    protected $description = 'Make a VAPID key pair for browser push notifications and print it for .env';

    public function handle(): int
    {
        $keys = VAPID::createVapidKeys();

        $this->line('Put these two lines in .env (the private key is a secret: never commit or share it):');
        $this->newLine();
        $this->line('WEBPUSH_VAPID_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('WEBPUSH_VAPID_PRIVATE_KEY='.$keys['privateKey']);
        $this->newLine();
        $this->comment('Then run: php artisan config:clear (and php artisan queue:restart on a server).');

        return self::SUCCESS;
    }
}
