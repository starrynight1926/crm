<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6.28 — Đổi người tiếp đón.
 *
 * - facilities.allow_lead_reassign: toggle per CƠ SỞ vật lý (HCM có 2 cơ sở → 2 toggle).
 *   Khi bật, Team Leader thuộc cơ sở đó được đổi người tiếp đón booking "chờ duyệt" của
 *   lead có `facility_id` khớp. Admin hệ thống (lead.reassign_any) bypass toggle.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('facilities', function (Blueprint $table) {
            $table->boolean('allow_lead_reassign')->default(false)->after('active');
        });
    }

    public function down(): void
    {
        Schema::table('facilities', function (Blueprint $table) {
            $table->dropColumn('allow_lead_reassign');
        });
    }
};
