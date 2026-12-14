<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lee, Dec 15: every family gets 90 days of the full Family membership free, starting when they
 * sign up. Families who had already signed up start their 90 days today.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('trial_ends_at')->nullable()->after('subscription_cancel_at_period_end');
        });

        DB::table('users')
            ->where('role', 'athlete')
            ->whereNull('trial_ends_at')
            ->update(['trial_ends_at' => now()->addDays(90)->endOfDay()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('trial_ends_at');
        });
    }
};
