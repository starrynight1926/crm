<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6.28.pre — Mapping user ↔ facility (nhân viên có thể thuộc nhiều cơ sở).
 *
 * Dùng để:
 *  - Guard "Team Leader đổi người tiếp đón": chỉ đổi được lead cùng cơ sở.
 *  - Tương lai: scope report/dashboard theo cơ sở cá nhân.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_facilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('facility_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'facility_id']);
            $table->index('facility_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_facilities');
    }
};
