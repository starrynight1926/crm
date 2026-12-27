<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['parent_id', 'name', 'code', 'kind', 'path', 'depth', 'sort', 'is_active'])]
class PoolUnit extends Model
{
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort');
    }

    public static function createNode(array $attributes, ?self $parent = null): self
    {
        $node = new self($attributes);
        $node->parent_id = $parent?->id;
        $node->depth = $parent ? $parent->depth + 1 : 0;
        $node->path = '';
        $node->save();

        $node->path = ($parent ? rtrim($parent->path, '/') : '').'/'.$node->id.'/';
        $node->save();

        return $node;
    }

    /**
     * Kho người này được thu hồi / chia lead về: mọi kho đang bật thuộc địa điểm (branch) mà họ có phạm vi.
     * VD DM HCM chọn được cả 207 lẫn 137, không thấy kho Hà Nội.
     */
    public static function movableTargetsFor(User $user): \Illuminate\Support\Collection
    {
        $units = self::where('is_active', true)->orderBy('path')->get();
        $mine = self::whereIn('id', $user->visiblePoolUnitIds())->pluck('path');

        $branches = $units->where('kind', 'branch')
            ->filter(fn (self $b) => $mine->contains(fn ($path) => str_starts_with($path, $b->path)));

        return $units->filter(fn (self $u) => $branches->contains(fn (self $b) => str_starts_with($u->path, $b->path)))->values();
    }

    /** Phòng ban quản lý kho này: lấy ở chính kho, chưa gắn thì lên kho cha. */
    public function orgUnit(): ?OrgUnit
    {
        for ($node = $this; $node; $node = $node->parent) {
            $orgId = \DB::table('org_pool_map')->where('pool_unit_id', $node->id)->value('org_unit_id');
            if ($orgId) return OrgUnit::find($orgId);
        }

        return null;
    }

    public function subtreeIds(): array
    {
        return self::query()->where('path', 'like', $this->path.'%')->pluck('id')->all();
    }

    public function scopeInSubtreeOf($query, self $node)
    {
        return $query->where('path', 'like', $node->path.'%');
    }
}
