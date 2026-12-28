<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Login history, e-mail verification codes and the deletion audit trail. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_login_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('login_at');
            $table->date('activity_date');
            $table->string('type', 20);                 // login | daily_access
            $table->string('source', 20)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'activity_date', 'type'], 'user_login_activities_user_day_type_idx');
        });

        Schema::create('email_verification_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'verified_at']);
        });

        Schema::create('deletion_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->string('summary');
            $table->json('payload');
            $table->timestamp('deleted_at')->useCurrent();

            $table->index(['company_id', 'deleted_at']);
            $table->index(['model_type', 'model_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deletion_logs');
        Schema::dropIfExists('email_verification_codes');
        Schema::dropIfExists('user_login_activities');
    }
};
