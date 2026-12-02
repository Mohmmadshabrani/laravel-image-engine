<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('image-engine.table', 'media'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->uuid('client_key')->unique();
            $table->string('purpose', 64);
            $table->string('disk', 32);
            $table->string('path');
            $table->string('original_name');
            $table->string('mime', 64);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->json('parts');
            $table->string('multipart_upload_id')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('status', 16);
            $table->string('failure_reason')->nullable();
            $table->json('variants')->nullable();
            $table->nullableMorphs('owner');
            $table->unsignedInteger('position')->nullable();
            $table->foreignId('created_by_id')->constrained('users');
            $table->timestamp('claimed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('image-engine.table', 'media'));
    }
};
