<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('video_projects', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('status')->default('pending');
            $table->longText('script_text');
            $table->string('voiceover_url')->nullable();
            $table->decimal('voiceover_duration_seconds', 8, 3)->nullable();
            $table->json('transcript_data')->nullable();
            $table->unsignedInteger('chunk_count')->nullable();
            $table->json('baserow_row_ids')->nullable();
            $table->string('final_video_url')->nullable();
            $table->text('error_message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }
};
