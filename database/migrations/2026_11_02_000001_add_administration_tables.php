<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 3 part 2 (administration screens).
 *
 * Additive only: nothing already in the database is changed or removed.
 *   companies  → legal / contact details, tax & accounting settings,
 *                the "setup finished" stamp and the renewal date
 *   users      → when an invitation was sent
 *   audit_logs → who did what, when (written once, never edited)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('commercial_register', 60)->nullable()->after('name_ar');
            $table->string('tax_number', 60)->nullable()->after('commercial_register');
            $table->string('phone', 40)->nullable()->after('tax_number');
            $table->string('email')->nullable()->after('phone');
            $table->string('country', 2)->default('EG')->after('email');
            $table->json('settings')->nullable()->after('features');
            $table->timestamp('setup_completed_at')->nullable()->after('settings');
            $table->timestamp('plan_renews_at')->nullable()->after('trial_ends_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('invited_at')->nullable()->after('email_verified_at');
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();   // null = platform-level event
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event', 60);
            $table->string('description', 500)->nullable();
            $table->string('subject_type', 60)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('properties')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();          // no updated_at: a record is never edited

            $table->index(['company_id', 'created_at']);
            $table->index('event');
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');

        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('invited_at'));

        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn([
            'commercial_register', 'tax_number', 'phone', 'email', 'country',
            'settings', 'setup_completed_at', 'plan_renews_at',
        ]));
    }
};
