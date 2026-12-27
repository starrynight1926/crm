<?php

namespace App\Support;

use App\Models\OrgUnit;
use Illuminate\Support\Facades\DB;

/**
 * Nối 3 cây cơ sở: OrgUnit branch (theo code) ↔ sbooking co_so.id ↔ PoolUnit kind=facility (UPS).
 * Không dò theo tên — tên cơ sở 2 bên khác nhau nên dò tên luôn trượt.
 */
class SbookingCoSoMap
{
    public const BRANCH_TO_SB_COSO = [
        'branch-hn'  => 1,  // CS1: 59NTN
        'branch-hcm' => 2,  // CS2: 207NVT
        'branch-dn'  => 3,  // CS3: 11-15TĐN
    ];

    /** Cơ sở UPS (PoolUnit facility) → sbooking co_so.id. */
    public static function coSoIdOfPool(int $facilityPoolUnitId): ?int
    {
        $code = OrgUnit::whereIn('id', DB::table('org_pool_map')->where('pool_unit_id', $facilityPoolUnitId)->select('org_unit_id'))
            ->whereIn('code', array_keys(self::BRANCH_TO_SB_COSO))
            ->value('code');

        return self::BRANCH_TO_SB_COSO[$code] ?? null;
    }

    /**
     * sbooking co_so.id → các PoolUnit facility đang hoạt động.
     *
     * @return array<int, int>
     */
    public static function poolIdsOfCoSo(int $sbCoSoId): array
    {
        $code = array_search($sbCoSoId, self::BRANCH_TO_SB_COSO, true);
        if ($code === false) return [];

        return DB::table('org_pool_map')
            ->join('org_units', 'org_units.id', '=', 'org_pool_map.org_unit_id')
            ->join('pool_units', 'pool_units.id', '=', 'org_pool_map.pool_unit_id')
            ->where('org_units.code', $code)
            ->where('pool_units.kind', 'facility')->where('pool_units.is_active', true)
            ->pluck('pool_units.id')->unique()->values()->all();
    }
}
