<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Full membership given free by an admin: never billed and never runs out. */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('membership_complimentary')->default(false)->after('subscription_cancel_at_period_end');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('membership_complimentary');
        });
    }
};
