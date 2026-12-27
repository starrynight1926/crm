<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Kéo danh mục từ Booking về Data: dịch vụ, phòng, bác sĩ, dịch vụ gắn phòng/bác sĩ, tài khoản.
 * Booking gọi POST /api/sync/catalog mỗi khi sửa danh mục; lịch chạy mỗi giờ là lưới đỡ khi cuộc gọi đó hụt.
 */
class SyncAllFromSbooking extends Command
{
    /** Bảng bên Booking => lệnh kéo. Thứ tự là thứ tự chạy: bảng gốc trước, bảng nối sau. */
    public const TABLES = [
        'dich_vu' => 'sb:sync-services',
        'phong' => 'sb:sync-rooms',
        'bac_si' => 'sb:sync-bac-si',
        'dich_vu_phong' => 'sb:sync-dich-vu-phong',
        'dich_vu_bac_si' => 'sb:sync-dich-vu-bac-si',
        'users' => 'sb:sync-users',
    ];

    protected $signature = 'sb:sync-all {--table=* : chỉ kéo các bảng này, mặc định tất cả}';

    protected $description = 'Kéo toàn bộ danh mục từ lara-sbooking về';

    public function handle(): int
    {
        $only = $this->option('table');
        $commands = $only ? array_intersect_key(self::TABLES, array_flip($only)) : self::TABLES;

        // Hai lượt kéo chạy đè nhau có thể tạo trùng dòng.
        return Cache::lock('sb:sync-all', 120)->block(60, function () use ($commands) {
            $failed = array_filter($commands, fn ($command) => $this->call($command) !== self::SUCCESS);
            if ($failed) {
                $this->error('Lỗi: ' . implode(', ', $failed));
            }

            return $failed ? self::FAILURE : self::SUCCESS;
        });
    }
}
