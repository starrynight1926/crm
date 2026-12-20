<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Concerns\HasAccessControl;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['username', 'name', 'email', 'phone', 'job_title', 'avatar', 'status', 'password', 'last_login_at', 'report_prefs', 'api_token', 'sbooking_user_id'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasAccessControl, HasApiTokens, HasFactory, Notifiable;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_LOCKED = 'locked';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'report_prefs' => 'array',
        ];
    }

    public function isLocked(): bool
    {
        return $this->status === self::STATUS_LOCKED;
    }

    public function initials(): string
    {
        return collect(explode(' ', trim($this->name)))
            ->map(fn ($word) => mb_substr($word, 0, 1))
            ->take(2)
            ->implode('');
    }

    /** Cơ sở mà user được tick vào UPS List (Settings → Danh sách UPS List, chỉ super admin sửa). */
    public function upsListMemberships()
    {
        return $this->hasMany(UpsListMember::class);
    }

    /**
     * Phase 6.28 — Cơ sở nhân viên phụ trách (có thể nhiều). Dùng guard reassign + scope report.
     */
    public function facilities(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Facility::class, 'user_facilities')
            ->withPivot('is_primary')->withTimestamps();
    }

    /** @return int[] */
    public function facilityIds(): array
    {
        return $this->facilities()->pluck('facilities.id')->map(fn ($id) => (int) $id)->all();
    }
}
