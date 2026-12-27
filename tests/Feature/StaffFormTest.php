<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\OrgUnit;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SbUser;
use App\Models\User;
use App\Services\BookingAccountSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Một form thêm nhân viên tạo luôn tài khoản bên Booking; Booking từ chối thì không lưu gì. */
class StaffFormTest extends TestCase
{
    use RefreshDatabase;

    private OrgUnit $org;

    private Role $sale;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.booking.api_url' => 'http://booking.test/api', 'services.booking.api_token' => 'tok']);
        $this->org = OrgUnit::createNode(['name' => 'C', 'code' => 'c']);
        $this->sale = Role::create(['name' => 'Sale thử form']);
        $admin = Role::create(['name' => 'QL thử form']);
        $admin->permissions()->attach(Permission::firstOrCreate(['key' => 'user.manage'], ['label' => 'u', 'group' => 'x'])->id);
        $me = User::factory()->create();
        $me->assignments()->create(['org_unit_id' => $this->org->id, 'role_id' => $admin->id, 'data_scope' => 'team']);
        $this->actingAs($me);
    }

    private function booking(array $byEmail, callable $write): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $r) use ($byEmail, $write) {
            return match (true) {
                str_contains($r->url(), 'form-options') => Http::response(['data' => [
                    'co_so' => [['id' => 1, 'ten' => 'CS1']], 'phong_ban' => [], 'vai_tro' => [['id' => 3, 'ten' => 'Sale', 'ma' => 'sale']],
                ]]),
                $r->method() === 'GET' => Http::response(['data' => $byEmail]),
                default => $write($r),
            };
        });
    }

    private function dienForm()
    {
        return Livewire::test('org.user-manager')->call('openCreateUser')
            ->set('uname', 'Người Mới')->set('uemail', 'moi@x.vn')->set('upassword', 'matkhau1')
            ->set('aRoleId', (string) $this->sale->id)->set('aOrgUnitId', (string) $this->org->id)
            ->set('bEnabled', true)->set('bCoSoId', '1')->set('bVaiTroId', '3');
    }

    public function test_them_mot_lan_co_o_ca_hai_ben(): void
    {
        $this->booking([], fn (Request $r) => Http::response(['data' => ['id' => 77, 'name' => $r['name'], 'email' => $r['email']]], 201));

        $this->dienForm()->call('saveUser')->assertHasNoErrors();

        $user = User::firstWhere('email', 'moi@x.vn');
        $this->assertSame(77, (int) $user->sbooking_user_id);
        $this->assertTrue(Assignment::where(['user_id' => $user->id, 'role_id' => $this->sale->id])->exists());
        $this->assertTrue(SbUser::where('sbooking_id', 77)->exists());
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['username'] === 'moi' && $r['co_so_id'] === 1);
    }

    public function test_booking_tu_choi_thi_khong_luu_gi(): void
    {
        $this->booking([], fn () => Http::response(['errors' => ['username' => ['Tên đăng nhập đã có.']]], 422));

        $this->dienForm()->call('saveUser')->assertHasErrors('booking')->assertSee('Tên đăng nhập đã có.');

        $this->assertFalse(User::where('email', 'moi@x.vn')->exists());
    }

    public function test_da_co_tai_khoan_cung_email_thi_noi_vao_khong_tao_trung(): void
    {
        $this->booking([['id' => 55, 'email' => 'MOI@x.vn']], fn (Request $r) => Http::response(['data' => ['id' => 55, 'name' => $r['name']]]));
        $user = User::factory()->create(['email' => 'moi@x.vn']);

        app(BookingAccountSync::class)->save($user, ['co_so_id' => 1, 'phong_ban_id' => null, 'vai_tro_id' => 3], null);

        $this->assertSame(55, (int) $user->refresh()->sbooking_user_id);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_khong_dung_vao_tai_khoan_quan_tri_booking(): void
    {
        $this->booking([['id' => 1, 'email' => 'moi@x.vn', 'is_admin' => true]], fn () => Http::response([], 500));

        $this->expectExceptionMessage('tài khoản quản trị Booking');
        app(BookingAccountSync::class)->save(User::factory()->create(['email' => 'moi@x.vn']), ['co_so_id' => 1], 'x');
    }
}
