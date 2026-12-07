<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Text alerts are opt-in. Parents also need an active Family membership to get them.
            $table->boolean('sms_opt_in')->default(false)->after('phone');
            $table->timestamp('sms_opt_in_at')->nullable()->after('sms_opt_in');
        });

        Schema::table('bookings', function (Blueprint $table) {
            // Set once the 24-hour reminder run has dealt with this booking (sent or skipped).
            $table->timestamp('reminder_texted_at')->nullable()->after('status');
        });

        // Every text CoachNow sends or would send (test mode), for checking and support.
        Schema::create('text_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 40);
            $table->string('to', 20);
            $table->text('body');
            $table->string('status', 20); // logged | sent | failed
            $table->string('provider_sid', 64)->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('text_messages');

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('reminder_texted_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['sms_opt_in', 'sms_opt_in_at']);
        });
    }
};
