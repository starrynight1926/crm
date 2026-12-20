<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2026-11-28 — Thêm Facility root "Cơ sở 4: 137C Nguyễn Chí Thanh, HCM" bên SCRM
 * để map với cơ sở sbooking slug '137cnct-hcm' (sbooking co_so.id = 4).
 *
 * Kèm 1 child "Khối chuyên môn" theo pattern 3 cơ sở hiện tại.
 * Idempotent theo booking_co_so_slug.
 */
return new class extends Migration {
    public function up(): void
    {
        $exists = DB::table('facilities')
            ->where('booking_co_so_slug', '137cnct-hcm')
            ->exists();
        if ($exists) return;

        $now = now();
        $rootId = DB::table('facilities')->insertGetId([
            'name'               => 'Cơ sở 4: 137C Nguyễn Chí Thanh, phường An Đông, TP. Hồ Chí Minh',
            'parent_id'          => null,
            'active'             => 1,
            'booking_co_so_slug' => '137cnct-hcm',
            'sbooking_co_so_id'  => 4,
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);

        DB::table('facilities')->insert([
            'name'               => 'Khối chuyên môn',
            'parent_id'          => $rootId,
            'active'             => 1,
            'booking_co_so_slug' => null,
            'sbooking_co_so_id'  => null,
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);
    }

    public function down(): void
    {
        $rootId = DB::table('facilities')
            ->where('booking_co_so_slug', '137cnct-hcm')
            ->value('id');
        if (!$rootId) return;
        DB::table('facilities')->where('parent_id', $rootId)->delete();
        DB::table('facilities')->where('id', $rootId)->delete();
    }
};
