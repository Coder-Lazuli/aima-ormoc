<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // R6.1 (B176, B178): where to push for a person's browser. One subscription per browser (its `device_id` cookie) and
        // panel, because a person's donor, facility and admin sessions in one browser each start and end on their own. The
        // browser's address is long, so it is stored whole and found by its hash; it is shared by a browser's panels, and
        // belongs to whoever last signed in on it.
        Schema::create('user_web_push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->enum('panel', ['donor', 'facility', 'admin'])->comment('the panel the person turned push on in; the notices of its list are the ones pushed');
            $table->string('device_id')->comment('the browser (the device_id cookie, user_trusted_devices.device_id) the subscription was made in');
            $table->text('endpoint')->comment('the push service\'s address for this browser, on one of its own hosts; the server posts here');
            $table->char('endpoint_hash', 64)->comment('sha256 of the endpoint, to find the rows of one browser');
            $table->string('p256dh', 128)->comment('the browser\'s public key, for encrypting the push');
            $table->string('auth', 64)->comment('the browser\'s authentication secret, for encrypting the push');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('last_seen_at')->useCurrent();

            $table->unique(['user_id', 'device_id', 'panel']);
            $table->index('endpoint_hash');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_web_push_subscriptions');
    }
};
