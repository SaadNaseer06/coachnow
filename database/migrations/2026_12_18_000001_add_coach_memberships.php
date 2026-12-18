<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lee, Dec 15–17: coaches get 90 days of Full Access free, then pay for Standard or Full Access
 * to stay on Find a Coach. Coaches who had already signed up get the same end date as the
 * families (90 days from Dec 15), or 90 days from their own sign-up if that is later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coaches', function (Blueprint $table) {
            $table->timestamp('trial_ends_at')->nullable()->after('founding_coach_at');
            $table->timestamp('trial_reminder_sent_at')->nullable()->after('trial_ends_at');
            $table->string('stripe_subscription_id')->nullable()->after('trial_reminder_sent_at');
            $table->string('subscription_plan', 20)->nullable()->after('stripe_subscription_id');
            $table->string('subscription_status', 30)->nullable()->after('subscription_plan');
            $table->timestamp('subscription_ends_at')->nullable()->after('subscription_status');
            $table->boolean('subscription_cancel_at_period_end')->default(false)->after('subscription_ends_at');
        });

        $existingTrialEnds = Carbon::parse('2027-03-14 23:59:59', config('app.timezone'));

        DB::table('coaches')->whereNull('trial_ends_at')->orderBy('id')->each(function ($coach) use ($existingTrialEnds) {
            $own = Carbon::parse($coach->created_at ?? now(), config('app.timezone'))->addDays(90)->endOfDay();

            DB::table('coaches')->where('id', $coach->id)->update([
                'trial_ends_at' => $own->greaterThan($existingTrialEnds) ? $own : $existingTrialEnds,
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('coaches', function (Blueprint $table) {
            $table->dropColumn([
                'trial_ends_at', 'trial_reminder_sent_at', 'stripe_subscription_id', 'subscription_plan',
                'subscription_status', 'subscription_ends_at', 'subscription_cancel_at_period_end',
            ]);
        });
    }
};
