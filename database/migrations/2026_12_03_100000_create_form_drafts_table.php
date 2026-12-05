<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // R8.4: the unfinished entry of a multi-step create form, kept for the person who was filling it in. One per person, facility
        // and form; it is replaced at each Next, and deleted when the form is submitted, discarded or past `expires_at`.
        Schema::create('form_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('scope', 64)->comment('where the person was working, e.g. bsf:12 (the facility), so a person who works at two facilities has a draft at each');
            $table->string('form_key', 64)->comment('which form, e.g. create-batch');
            $table->longText('data')->comment('the entry, encrypted; only the fields the form lists as keepable, never typed details of a person who is not on record');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->dateTime('expires_at')->comment('seven days after the last Next; the prune command deletes the row after it');

            $table->unique(['user_id', 'scope', 'form_key']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_drafts');
    }
};
