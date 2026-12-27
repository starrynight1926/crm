<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Bỏ cấu hình thu hồi cũ: đã gom vào source_flows + lệnh leads:recall. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $t) {
            $t->dropIndex(['source_group', 'mkt_recall_at']);
            $t->dropColumn('mkt_recall_at');
        });
        Schema::dropIfExists('sla_policies');
        DB::table('app_settings')->where('key', 'like', 'idle_booking_recall_%')->delete();
    }

    public function down(): void
    {
        Schema::create('sla_policies', function (Blueprint $t) {
            $t->id();
            $t->foreignId('org_unit_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $t->foreignId('pool_unit_id')->nullable()->constrained('pool_units')->nullOnDelete();
            $t->string('mode', 10)->default('off');
            $t->unsignedSmallInteger('recall_after_hours')->default(24);
            $t->string('recall_to', 10)->default('team');
            $t->timestamps();
        });
        Schema::table('leads', function (Blueprint $t) {
            $t->timestamp('mkt_recall_at')->nullable()->after('recall_at');
            $t->index(['source_group', 'mkt_recall_at']);
        });
    }
};
