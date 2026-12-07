<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $addedNeedsReview = ! Schema::hasColumn('users', 'needs_review');
        $addedPublicConsent = ! Schema::hasColumn('users', 'public_consent');

        Schema::table('users', function (Blueprint $table) use ($addedNeedsReview, $addedPublicConsent) {
            if ($addedNeedsReview) {
                $afterCol = Schema::hasColumn('users', 'is_verified') ? 'is_verified' : 'availability';
                $table->boolean('needs_review')->default(false)->after($afterCol);
            }

            if ($addedPublicConsent) {
                // Default false at schema level so raw/manual inserts never infer public consent.
                $table->boolean('public_consent')->default(false)->after('needs_review');
            }
        });

        $hasIsAvailable = Schema::hasColumn('users', 'is_available');

        // Preserve consent ONLY for donors who were unambiguously active/searchable before the migration.
        if ($addedPublicConsent) {
            $activeDonorsQuery = DB::table('users')
                ->where('role', 'donor')
                ->where('status', 'active')
                ->where('availability', true);

            if ($hasIsAvailable) {
                $activeDonorsQuery->where('is_available', true);
            }

            $activeDonorsQuery->update(['public_consent' => true]);
        }

        // Immediately flag pre-existing donors whose availability flags conflict; never auto-publish them.
        if ($addedNeedsReview && $hasIsAvailable) {
            DB::table('users')
                ->where('role', 'donor')
                ->whereColumn('availability', '!=', 'is_available')
                ->update(['needs_review' => true]);
        }

        // Allow 'active', 'blocked', and 'deactivated' statuses cleanly on MySQL / TiDB without enum truncation.
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true) && Schema::hasColumn('users', 'status')) {
            DB::statement("ALTER TABLE `users` MODIFY COLUMN `status` VARCHAR(30) NOT NULL DEFAULT 'active'");
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $drops = [];
            if (Schema::hasColumn('users', 'public_consent')) {
                $drops[] = 'public_consent';
            }
            if (Schema::hasColumn('users', 'needs_review')) {
                $drops[] = 'needs_review';
            }
            if (! empty($drops)) {
                $table->dropColumn($drops);
            }
        });
    }
};
