<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('veo_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('label')->comment('Human-readable name, e.g. "account-01"');
            $table->text('session_token')->comment('__Secure-next-auth.session-token cookie value');
            $table->text('bearer_token')->nullable()->comment('Cached access_token from /api/auth/session');
            $table->timestamp('bearer_expires_at')->nullable();
            $table->string('project_id')->nullable()->comment('Cached Flow project ID');
            $table->boolean('is_active')->default(true);
            $table->string('last_error')->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->unsignedBigInteger('total_clips_submitted')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }
};
