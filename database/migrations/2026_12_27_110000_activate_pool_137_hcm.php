<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Kho 137 Nguyễn Chí Thanh bị tắt từ lúc khởi tạo, trong khi cơ sở đã hoạt động: bật để thu hồi / chia lead về đó. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('pool_units')->where('code', 'pool-cs-hcm-2')->update(['is_active' => true]);
    }

    public function down(): void
    {
        DB::table('pool_units')->where('code', 'pool-cs-hcm-2')->update(['is_active' => false]);
    }
};
