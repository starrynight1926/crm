<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2026-11-28 — Đồng bộ booking_co_so_slug trong `facilities` (SCRM) sau khi
 * sbooking normalize slug sang pattern <slug>-<region>:
 *   59ntn      → 59ntn-hn
 *   207nvt     → 207nvt-hcm
 *   11-15tdn   → 1115tdn-dn
 *   137nct     → 137cnct-hcm  (chưa có bên SCRM nhưng để pattern đầy đủ)
 *
 * Idempotent.
 */
return new class extends Migration {
    public function up(): void
    {
        $this->remap([
            '59ntn'    => '59ntn-hn',
            '207nvt'   => '207nvt-hcm',
            '11-15tdn' => '1115tdn-dn',
            '137nct'   => '137cnct-hcm',
        ]);
    }

    public function down(): void
    {
        $this->remap([
            '59ntn-hn'    => '59ntn',
            '207nvt-hcm'  => '207nvt',
            '1115tdn-dn'  => '11-15tdn',
            '137cnct-hcm' => '137nct',
        ]);
    }

    private function remap(array $map): void
    {
        foreach ($map as $from => $to) {
            DB::table('facilities')
                ->where('booking_co_so_slug', $from)
                ->update(['booking_co_so_slug' => $to, 'updated_at' => now()]);
        }
    }
};
