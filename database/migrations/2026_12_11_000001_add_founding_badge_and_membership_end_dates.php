<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lee, Dec 9: Founding Coach badges, complimentary memberships for a set time or for life,
 * and last sign-in so the admin can spot inactive accounts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coaches', function (Blueprint $table) {
            $table->timestamp('founding_coach_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            // Null with membership_complimentary on means a lifetime membership.
            $table->date('membership_complimentary_until')->nullable();
            $table->timestamp('last_login_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('coaches', function (Blueprint $table) {
            $table->dropColumn('founding_coach_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['membership_complimentary_until', 'last_login_at']);
        });
    }
};
