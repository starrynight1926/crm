<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6.29 — Luồng phụ trách cho lead.
 * - Luồng 1 (auto): sinh khi lead có booking_log đầu tiên.
 * - Luồng 2+: CM cơ sở (nơi khách đã khám) chia thêm 1 tele + 1 reception.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('lead_flows', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('lead_id');
            $t->unsignedTinyInteger('flow_no');
            $t->unsignedBigInteger('created_by_id')->nullable(); // null = auto
            $t->string('reason', 255)->nullable();
            $t->timestamps();
            $t->unique(['lead_id', 'flow_no']);
            $t->index('created_by_id');
        });

        Schema::create('lead_flow_assignees', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('flow_id');
            $t->unsignedBigInteger('user_id');
            $t->enum('role', ['owner', 'tele', 'reception']);
            $t->timestamps();
            $t->unique(['flow_id', 'role']);
            $t->index(['user_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_flow_assignees');
        Schema::dropIfExists('lead_flows');
    }
};
