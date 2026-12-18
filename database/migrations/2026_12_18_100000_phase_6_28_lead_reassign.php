<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6.28 — Đổi người tiếp đón.
 *
 * - org_units.allow_lead_reassign: toggle per cơ sở, mở quyền cho Team Leader cơ sở đó
 *   đổi người tiếp đón booking "chờ duyệt". Admin hệ thống (lead.reassign_any) bypass.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('org_units', function (Blueprint $table) {
            $table->boolean('allow_lead_reassign')->default(false)->after('allow_lead_without_phone');
        });
    }

    public function down(): void
    {
        Schema::table('org_units', function (Blueprint $table) {
            $table->dropColumn('allow_lead_reassign');
        });
    }
};
