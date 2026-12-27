<?php

namespace App\Services;

use App\Models\SbUser;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Tạo và sửa tài khoản Booking ngay từ form nhân viên bên CRM (API v1/users của lara-sbooking),
 * rồi nối `users.sbooking_user_id`. Lỗi trả ra bằng RuntimeException có câu báo cho người dùng.
 */
class BookingAccountSync
{
    /**
     * Cơ sở, phòng ban, vai trò bên Booking để đổ vào form.
     *
     * @return array{co_so:list<array>, phong_ban:list<array>, vai_tro:list<array>}
     */
    public function options(): array
    {
        return $this->call(fn ($http) => $http->get('users/form-options'));
    }

    /** Tài khoản Booking đang nối với nhân viên; null nếu chưa nối. */
    public function find(User $user): ?array
    {
        return $user->sbooking_user_id
            ? $this->call(fn ($http) => $http->get('users/' . $user->sbooking_user_id))
            : null;
    }

    /**
     * Tạo mới hoặc cập nhật. Chưa nối nhưng Booking đã có tài khoản cùng email thì nối vào tài khoản đó,
     * nên bấm lưu lại sau khi lỗi mạng không tạo trùng.
     *
     * @param  array{co_so_id:?int, phong_ban_id:?int, vai_tro_id:?int}  $place
     */
    public function save(User $user, array $place, ?string $password): void
    {
        $current = $this->find($user) ?? $this->findByEmail($user->email);
        if ($current['is_admin'] ?? false) {
            throw new RuntimeException('Email này là tài khoản quản trị Booking, chỉ sửa được bên Booking. Bỏ tick phần Booking rồi lưu lại.');
        }
        $id = $current['id'] ?? null;
        $data = $place + [
            'name' => $user->name,
            'email' => $user->email,
            'chuc_danh' => $user->job_title,
        ];
        if ($password) {
            $data['password'] = $password;
        }

        if ($id) {
            $saved = $this->call(fn ($http) => $http->patch('users/' . $id, $data));
        } else {
            if (! $password) {
                throw new RuntimeException('Tài khoản Booking mới cần mật khẩu. Nhập mật khẩu rồi lưu lại.');
            }
            $data['username'] = trim(preg_replace('/[^a-z0-9._-]+/', '.', Str::lower(Str::before($user->email, '@'))), '.');
            $saved = $this->call(fn ($http) => $http->post('users', $data));
        }

        // sbooking_user_id là unique: tài khoản này đang nối nhầm vào người khác thì gỡ ra trước.
        User::where('sbooking_user_id', $saved['id'])->whereKeyNot($user->id)->update(['sbooking_user_id' => null]);
        $user->update(['sbooking_user_id' => $saved['id']]);
        SbUser::updateOrCreate(['sbooking_id' => $saved['id']], [
            'ten' => $saved['name'],
            'chuc_danh' => $saved['chuc_danh'] ?? null,
            'username' => $saved['username'] ?? null,
            'email' => $saved['email'] ?? null,
            'sbooking_co_so_id' => $saved['co_so_id'] ?? null,
            'sbooking_phong_ban_id' => $saved['phong_ban_id'] ?? null,
            'sbooking_vai_tro_id' => $saved['vai_tro_id'] ?? null,
            'synced_at' => now(),
        ]);
    }

    private function findByEmail(string $email): ?array
    {
        $rows = $this->call(fn ($http) => $http->get('users', ['filter' => ['email' => $email]]));

        return collect($rows)->first(fn ($r) => Str::lower($r['email'] ?? '') === Str::lower($email));
    }

    /** @param  callable(PendingRequest): \Illuminate\Http\Client\Response  $request */
    private function call(callable $request): array
    {
        $base = rtrim((string) config('services.booking.api_url'), '/');
        $token = config('services.booking.api_token');
        if (! $base || ! $token) {
            throw new RuntimeException('Chưa cấu hình kết nối sang Booking.');
        }

        try {
            $response = $request(Http::baseUrl($base . '/v1')->withToken($token)->connectTimeout(3)->timeout(10)->acceptJson());
        } catch (Throwable $e) {
            Log::warning('BookingAccountSync: ' . $e->getMessage());
            throw new RuntimeException('Không gọi được Booking. Thử lại sau ít phút.');
        }

        if ($response->status() === 422) {
            throw new RuntimeException('Booking từ chối: ' . collect($response->json('errors'))->flatten()->implode(' '));
        }
        if (! $response->successful()) {
            Log::warning('BookingAccountSync HTTP ' . $response->status(), ['body' => Str::limit($response->body(), 500)]);
            throw new RuntimeException("Booking báo lỗi (HTTP {$response->status()}).");
        }

        return $response->json('data') ?? [];
    }
}
