<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropUnique('profiles_account_id_unique');
            $table->unsignedBigInteger('revision')->default(0);
            $table->index(['account_id', 'revision']);
        });

        DB::table('profiles')->select(['id', 'payload'])->orderBy('id')->each(
            function (object $profile): void {
                $payload = json_decode($profile->payload, true);

                DB::table('profiles')
                    ->where('id', $profile->id)
                    ->update(['revision' => (int) ($payload['revision'] ?? 0)]);
            }
        );

        Schema::table('accounts', function (Blueprint $table) {
            $table->timestamp('refresh_pending_until')->nullable()->index();
            $table->timestamp('refresh_enqueued_at')->nullable()->index();
        });

        Schema::table('refresh_attempts', function (Blueprint $table) {
            $table->foreignId('profile_id')->nullable()->after('account_id')
                ->constrained()->nullOnDelete();
            $table->string('job_id')->nullable()->after('profile_id');
            $table->unsignedSmallInteger('attempt_number')->default(1)->after('job_id');
        });
    }

    public function down(): void
    {
        Schema::table('refresh_attempts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('profile_id');
            $table->dropColumn(['job_id', 'attempt_number']);
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropIndex(['refresh_pending_until']);
            $table->dropIndex(['refresh_enqueued_at']);
            $table->dropColumn(['refresh_pending_until', 'refresh_enqueued_at']);
        });

        Schema::table('profiles', function (Blueprint $table) {
            $table->dropIndex(['account_id', 'revision']);
            $table->dropColumn('revision');
            $table->unique('account_id');
        });
    }
};
