<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — organization subscription, the simple way.
 *
 * An organization no longer sits on a "plan". The Super Admin simply sets,
 * for each organization:
 *   · how many users it has bought      (companies.max_users)
 *   · the price of one user per month   (companies.price_per_user)
 *   · the date its subscription ends    (companies.subscription_ends_at)
 * and ticks which modules it gets (companies.features, as before).
 *
 * Also adds:
 *   · users.permissions       – the screens one person may open (set per person)
 *   · subscription_renewals   – every time the Super Admin creates, renews or
 *                               changes a subscription (a payment history)
 *
 * Additive only. The old columns (plan, trial_ends_at, plan_renews_at) stay in
 * the table untouched and are simply no longer used, so nothing is lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedInteger('max_users')->nullable()->after('features');          // null = no limit
            $table->decimal('price_per_user', 12, 2)->default(0)->after('max_users');     // per user, per month
            $table->date('subscription_ends_at')->nullable()->after('price_per_user');    // last day of access; null = never ends
        });

        Schema::table('users', function (Blueprint $table) {
            $table->json('permissions')->nullable()->after('role');                       // null = follow the role's starting set
        });

        Schema::create('subscription_renewals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('kind', 20);                                                   // created | renewed | changed
            $table->date('previous_ends_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->unsignedInteger('max_users')->nullable();
            $table->decimal('price_per_user', 12, 2)->default(0);
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['company_id', 'created_at']);
        });

        // Organizations that already exist keep working: their old end date becomes the new one.
        foreach (DB::table('companies')->get(['id', 'trial_ends_at', 'plan_renews_at']) as $c) {
            $end = $c->plan_renews_at ?? $c->trial_ends_at;

            if ($end) {
                DB::table('companies')->where('id', $c->id)->update(['subscription_ends_at' => substr((string) $end, 0, 10)]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_renewals');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('permissions'));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['max_users', 'price_per_user', 'subscription_ends_at']));
    }
};
