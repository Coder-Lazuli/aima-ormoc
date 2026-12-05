<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('facility_personnel', function (Blueprint $table) {
            $table->id()->comment('the physicians and other personnel a facility names; most have no account');
            $table->foreignId('bsf_verified_id')->constrained('bsf_verified');
            $table->enum('kind', ['OTHER', 'PHYSICIAN'])->default('OTHER')
                ->comment('which list: a physician is who a blood request names as having ordered it, everyone else is other personnel');
            $table->string('last_name');
            $table->string('first_name')->nullable();
            $table->string('middle_name', 100)->nullable();
            $table->string('suffix', 20)->nullable()->comment('generational only, as on a profile');
            $table->string('name')
                ->comment('first, middle, last and suffix as one line, derived on save: what the lists sort and search and the records show');
            $table->string('identity_key')
                ->comment('the four name parts lower-cased, derived on save; what makes two spellings of one name the same person');
            $table->foreignUuid('bsf_staff_account_id')->nullable()->unique()->constrained('bsf_staff_accounts')
                ->comment('set when this person has an account; the account then supplies the name');
            $table->timestamp('blocked_at')->nullable()
                ->comment('blocked: no longer suggested or accepted; never deleted while a record names them');
            $table->timestamp('created_at')->useCurrent();
            $table->foreignUuid('created_by')->constrained('bsf_staff_accounts');
            $table->timestamp('updated_at')->useCurrent();
            $table->unsignedInteger('version')->default(1)->comment('OCC');

            $table->unique(['bsf_verified_id', 'identity_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('facility_personnel');
    }
};
