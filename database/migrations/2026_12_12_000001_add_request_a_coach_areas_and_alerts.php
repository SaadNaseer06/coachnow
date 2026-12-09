<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Request a Coach: families pick an area (town) and a time window, and the coach who accepts
     * sets the exact field and start time. A hosting coach can close a group to new players.
     * Members choose their area for alerts about newly requested group sessions.
     */
    public function up(): void
    {
        Schema::table('session_requests', function (Blueprint $table) {
            $table->foreignId('town_id')->nullable()->after('location_city')->constrained('towns')->nullOnDelete();
            $table->string('time_window', 20)->nullable()->after('session_time');
            $table->timestamp('joins_closed_at')->nullable()->after('accepted_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('preferred_town_id')->nullable()->after('sport')->constrained('towns')->nullOnDelete();
            $table->boolean('request_alerts')->default(true)->after('preferred_town_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('preferred_town_id');
            $table->dropColumn('request_alerts');
        });

        Schema::table('session_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('town_id');
            $table->dropColumn(['time_window', 'joins_closed_at']);
        });
    }
};
