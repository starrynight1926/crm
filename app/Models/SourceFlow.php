<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** Luật của một nguồn khách: chia thế nào, đội nào nhận trước, khi nào thu hồi. Sửa ở Thiết lập > Sơ đồ luồng theo nguồn. */
#[Fillable([
    'source_group', 'distribute_mode', 'first_team', 'one_save', 'need_call', 'recall_enabled',
    'recall_no_call', 'recall_not_updated', 'recall_after_call', 'recall_after_booking', 'updated_by',
])]
class SourceFlow extends Model
{
    public const MODE_UPS = 'ups';
    public const MODE_MANAGER = 'manager';
    public const MODE_SELF = 'self';

    public const MODES = [
        self::MODE_UPS => 'Tự động theo UPS list',
        self::MODE_MANAGER => 'Quản lý chia tay',
        self::MODE_SELF => 'Người nhập giữ luôn',
    ];

    /** Mốc thu hồi: cột => câu mô tả. */
    public const RECALL_STEPS = [
        'recall_no_call' => 'Nhận khách mà chưa gọi',
        'recall_not_updated' => 'Nhận khách mà chưa điền Phân loại, Kết quả',
        'recall_after_call' => 'Gọi rồi để đó, chưa đặt lịch',
        'recall_after_booking' => 'Đặt lịch rồi để đó',
    ];

    protected $attributes = [
        'distribute_mode' => self::MODE_MANAGER, 'first_team' => Lead::PHASE_SALE,
        'one_save' => false, 'need_call' => true, 'recall_enabled' => false,
    ];

    protected function casts(): array
    {
        return ['one_save' => 'boolean', 'need_call' => 'boolean', 'recall_enabled' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => app()->forgetInstance(self::class . '.all'));
    }

    /** @return Collection<string, self> theo mã nguồn, đọc DB một lần mỗi lượt chạy. */
    public static function map(): Collection
    {
        $key = self::class . '.all';
        if (! app()->bound($key)) {
            app()->scoped($key, fn () => static::all()->keyBy('source_group'));
        }

        return app($key);
    }

    /** Nguồn lạ hoặc để trống: quản lý chia tay, không thu hồi. */
    public static function for(?string $source): self
    {
        return static::map()->get($source) ?? new self(['source_group' => $source]);
    }

    /** @return string[] */
    public static function sourcesWithMode(string $mode): array
    {
        return static::map()->where('distribute_mode', $mode)->keys()->all();
    }

    /** 4320 → "3 ngày", 90 → "90 phút". */
    public static function minutesLabel(int $minutes): string
    {
        [$value, $unit] = static::splitMinutes($minutes);

        return $value . ' ' . ['phut' => 'phút', 'gio' => 'giờ', 'ngay' => 'ngày'][$unit];
    }

    /** @return array{0:int,1:string} */
    public static function splitMinutes(int $minutes): array
    {
        return match (true) {
            $minutes % 1440 === 0 => [intdiv($minutes, 1440), 'ngay'],
            $minutes % 60 === 0 => [intdiv($minutes, 60), 'gio'],
            default => [$minutes, 'phut'],
        };
    }
}
