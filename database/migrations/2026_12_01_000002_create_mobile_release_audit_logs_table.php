<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who registered, uploaded, published or withdrew a release — append-only.
 *
 * Kept apart from the website's `audit_logs` table, which is tied to a staff
 * user id and a branch; a release is often published by a machine credential
 * (the Streamlit dashboard) that has neither.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_release_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('release_id')->nullable();
            $table->string('version', 32)->nullable();
            $table->string('action', 64);
            $table->string('actor', 191);
            $table->string('actor_type', 32)->default('staff');
            $table->json('details')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index('release_id');
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_release_audit_logs');
    }
};
