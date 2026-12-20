<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2026-11-28 — Fix bổ sung: production vẫn còn record có
 * facilities.booking_co_so_slug = 'lo23tdn' (slug cũ xa xưa trước
 * 2026_09_14 rename, migration đó chỉ match 'l23tdn' nên bỏ sót
 * variant có chữ 'o').
 *
 * Remap thẳng 'lo23tdn' → '1115tdn-dn' để khớp slug mới sbooking.
 * Idempotent.
 */
return new class extends Migration {
    public function up(): void
    {
        DB::table('facilities')
            ->where('booking_co_so_slug', 'lo23tdn')
            ->update(['booking_co_so_slug' => '1115tdn-dn', 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Không rollback — slug cũ 'lo23tdn' là legacy không nên phục hồi.
    }
};
