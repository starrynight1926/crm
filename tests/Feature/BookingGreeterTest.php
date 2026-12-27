<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\BookingLog;
use App\Models\DailyAttendance;
use App\Models\Facility;
use App\Models\Lead;
use App\Models\OrgUnit;
use App\Models\Permission;
use App\Models\PoolUnit;
use App\Models\Role;
use App\Models\UpsDailyConfirm;
use App\Models\User;
use App\Services\SbookingClient;
use App\Services\Ups\BookingGreeterAssigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Đặt lịch khi chưa chốt UPS → duyệt → chốt UPS thì chia sale tiếp đón. Kèm đẩy ngay + thử lại. */
class BookingGreeterTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private OrgUnit $branch;
    private PoolUnit $pool;
    private Facility $facility;

    protected function setUp(): void
    {
        parent::setUp();
        // UpsDispatcher dùng FIELD() của MySQL, sqlite không có.
        DB::connection()->getPdo()->sqliteCreateFunction('FIELD', fn ($v, ...$l) => (int) array_search($v, $l, true) + 1);
        config(['services.booking.api_url' => 'http://sbooking.test/api', 'services.booking.api_token' => 'tok']);
        Http::preventStrayRequests();

        $this->branch = OrgUnit::firstWhere('code', 'branch-dn') ?? OrgUnit::createNode(['name' => 'ĐN', 'code' => 'branch-dn']);
        $poolBranch = PoolUnit::createNode(['name' => 'ĐN', 'code' => 't-branch-dn', 'kind' => 'branch']);
        $this->pool = PoolUnit::createNode(['name' => 'CS ĐN', 'code' => 't-cs-dn', 'kind' => 'facility'], $poolBranch);
        DB::table('org_pool_map')->where('org_unit_id', $this->branch->id)->delete();
        DB::table('org_pool_map')->insert(['org_unit_id' => $this->branch->id, 'pool_unit_id' => $this->pool->id, 'created_at' => now(), 'updated_at' => now()]);
        $root = Facility::create(['name' => 'Cơ sở 3', 'active' => true, 'sbooking_co_so_id' => 3]);
        $this->facility = Facility::create(['name' => 'Khối chuyên môn', 'active' => true, 'parent_id' => $root->id]);

        $role = Role::create(['name' => 'T-admin']);
        foreach (['ups.view', 'ups.confirm_daily', 'lead.view', 'lead.book_action', 'lead.distribute', 'phase.rollback', 'user.manage'] as $k) {
            $role->permissions()->syncWithoutDetaching(Permission::firstOrCreate(['key' => $k], ['label' => $k, 'group' => 't'])->id);
        }
        $this->admin = User::factory()->create();
        Assignment::create(['user_id' => $this->admin->id, 'role_id' => $role->id, 'org_unit_id' => $this->branch->id, 'data_scope' => 'team', 'active' => true]);
    }

    private function sale(string $name, ?int $sbId): User
    {
        $u = User::factory()->create(['name' => $name, 'sbooking_user_id' => $sbId]);
        DailyAttendance::create(['user_id' => $u->id, 'facility_pool_unit_id' => $this->pool->id, 'work_date' => now()->toDateString(),
            'list_bucket' => 'A', 'checkin_at' => now()->addSeconds($u->id)]);

        return $u;
    }

    private function lead(): Lead
    {
        return Lead::create(['name' => 'KH', 'phone' => '09' . random_int(10000000, 99999999), 'code' => 'KH-' . random_int(1, 999999),
            'source_group' => Lead::SOURCE_MKT, 'org_unit_id' => $this->branch->id, 'owner_id' => $this->admin->id, 'received_date' => now()])->fresh();
    }

    private function booking(array $o = []): BookingLog
    {
        return BookingLog::create(array_merge(['lead_id' => $this->lead()->id, 'user_id' => $this->admin->id, 'type' => 'kham_ls',
            'status' => BookingLog::STATUS_DA_XAC_NHAN, 'facility_id' => $this->facility->id,
            'scheduled_at' => now()->setTime(15, 0), 'sync_status' => 'approved', 'synced_at' => now(), 'sbooking_booking_id' => random_int(1, 999999)], $o));
    }

    private function confirmUps(): void
    {
        UpsDailyConfirm::create(['facility_pool_unit_id' => $this->pool->id, 'work_date' => now()->toDateString(),
            'confirmed_by' => $this->admin->id, 'confirmed_at' => now()]);
    }

    private function cv1(BookingLog $b): ?int
    {
        return $b->consultants()->wherePivot('position', 1)->value('users.id');
    }

    public function test_nhan_theo_trang_thai(): void
    {
        $this->assertSame('Chưa chốt người tiếp đón', $this->booking(['sync_status' => 'synced'])->greeterLabel());
        $this->assertSame('Chờ chia sale tiếp đón', $this->booking()->greeterLabel());
        $this->assertNull($this->booking(['sync_status' => 'rejected'])->greeterLabel());
        $b = $this->booking();
        $b->consultants()->sync([$this->admin->id => ['position' => 1]]);
        $this->assertNull($b->fresh()->greeterLabel());
    }

    public function test_chot_ups_tu_chia_xoay_vong_va_chi_dung_lich_hom_nay_da_duyet(): void
    {
        Http::fake(['*/tiep-don' => Http::response(['ok' => true])]);
        [$a, $b] = [$this->sale('A', 101), $this->sale('B', 102)];
        [$b1, $b2, $b3] = [$this->booking(), $this->booking(), $this->booking()];
        $khong = [$this->booking(['sync_status' => 'synced']), $this->booking(['scheduled_at' => now()->addDay()]),
            $this->booking(['status' => BookingLog::STATUS_HUY_DOI_LICH]),
            $this->booking(['facility_id' => Facility::create(['name' => 'Khác', 'active' => true, 'sbooking_co_so_id' => 1])->id])];

        Livewire::actingAs($this->admin)->test('ups.ups-board')->call('confirmDaily', $this->pool->id)
            ->assertSee('Đã chia sale tiếp đón cho 3 lịch.')->assertSee('Chia sale vào các lịch còn trống (0)');

        $this->assertSame([$a->id, $b->id, $a->id], [$this->cv1($b1), $this->cv1($b2), $this->cv1($b3)]);
        foreach ($khong as $k) $this->assertNull($this->cv1($k));
        Http::assertSentCount(3);
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_ends_with($r->url(), "/bookings/{$b2->sbooking_booking_id}/tiep-don") && $r['tiep_don_user_id'] === 102);
    }

    public function test_nut_chia_chay_lai_khong_chia_de(): void
    {
        Http::fake(['*/tiep-don' => Http::response(['ok' => true])]);
        $this->sale('A', 101);
        $this->sale('B', 102);
        $this->confirmUps();
        $b1 = $this->booking();
        $page = Livewire::actingAs($this->admin)->test('ups.ups-board')->assertSee('còn trống (1)')->call('assignOpenBookings', $this->pool->id);
        $first = $this->cv1($b1);
        $page->call('assignOpenBookings', $this->pool->id)->assertSee('Không có lịch nào đang chờ chia sale.');
        $this->assertNotNull($first);
        $this->assertSame($first, $this->cv1($b1));
    }

    public function test_chua_chot_ups_thi_khong_chia(): void
    {
        $this->sale('A', 101);
        $b = $this->booking();
        $res = app(BookingGreeterAssigner::class)->assign($this->pool->id, $this->admin);
        $this->assertSame(0, $res['assigned']);
        $this->assertNull($this->cv1($b));
    }

    public function test_bo_qua_sale_chua_noi_sbooking_va_giu_trong_khi_sbooking_tu_choi(): void
    {
        $this->confirmUps();
        $this->sale('Chưa nối', null);
        $b = $this->booking();
        $res = app(BookingGreeterAssigner::class)->assign($this->pool->id, $this->admin);
        $this->assertSame(0, $res['assigned']);
        $this->assertStringContainsString('đã nối tài khoản sbooking', $res['errors'][0]);

        $linked = $this->sale('Đã nối', 102);
        Http::fake(['*/tiep-don' => Http::sequence()->push(['message' => 'Admin sbooking đã chọn'], 409)->push(['ok' => true])]);
        $res = app(BookingGreeterAssigner::class)->assign($this->pool->id, $this->admin);
        $this->assertStringContainsString('Admin sbooking đã chọn', $res['errors'][0]);
        $this->assertNull($this->cv1($b));
        $this->assertSame('approved', $b->fresh()->sync_status);

        app(BookingGreeterAssigner::class)->assign($this->pool->id, $this->admin);
        $this->assertSame($linked->id, $this->cv1($b));
    }

    public function test_loi_mang_thi_cho_gui_lai_bi_tu_choi_thi_failed(): void
    {
        Http::fake(['*/bookings' => Http::sequence()->push('', 503)->push(['message' => 'Phòng đầy'], 409)->push(['id' => 9, 'ma_booking' => 'BK9'], 201)]);
        $sb = app(SbookingClient::class);
        $b = $this->booking(['sbooking_booking_id' => null, 'sync_status' => null]);

        $this->assertFalse($sb->pushOrRetryLater($b));
        $this->assertSame('pending', $b->fresh()->sync_status);

        $this->assertFalse($sb->pushOrRetryLater($b));
        $this->assertSame(['failed', 'Phòng đầy'], [$b->fresh()->sync_status, $b->fresh()->sync_error]);

        $b->update(['sync_status' => 'pending']);
        $this->assertTrue($sb->pushOrRetryLater($b));
        $this->assertSame(['synced', 9], [$b->fresh()->sync_status, $b->fresh()->sbooking_booking_id]);
    }

    public function test_dat_trung_khong_gan_chung_mot_booking_sbooking(): void
    {
        Http::fake(['*/bookings' => Http::response(['id' => 77, 'ma_booking' => 'BK77'])]);
        $this->booking(['sbooking_booking_id' => 77]);
        $b = $this->booking(['sbooking_booking_id' => null, 'sync_status' => null]);
        $this->assertFalse(app(SbookingClient::class)->pushOrRetryLater($b));
        $this->assertSame('failed', $b->fresh()->sync_status);
        $this->assertNull($b->fresh()->sbooking_booking_id);
    }

    public function test_duyet_co_chon_sale_thi_crm_nhan_ve(): void
    {
        $sale = $this->sale('Admin chọn', 555);
        $b = $this->booking(['sync_status' => 'synced']);
        $token = str_repeat('t', 40);
        $this->admin->forceFill(['api_token' => $token])->save();
        $this->withToken($token)->postJson("/api/leads/{$b->lead->code}/booking-event", ['type' => 'status', 'trang_thai' => 'da_duyet',
            'sbooking_booking_id' => $b->sbooking_booking_id, 'cv1_user_id' => 555])->assertOk();
        $this->assertSame('approved', $b->fresh()->sync_status);
        $this->assertSame($sale->id, $this->cv1($b));
    }

    public function test_sales_today_tim_dung_co_so(): void
    {
        $this->sale('A', 101);
        $req = \Illuminate\Http\Request::create('/', 'GET', ['sbooking_co_so_id' => 3]);
        $names = fn () => array_column(app(\App\Http\Controllers\Api\UpsAttendanceController::class)->salesToday($req)->getData(true)['data'], 'name');
        $this->assertSame([], $names()); // chưa chốt UPS
        $this->confirmUps();
        $this->assertSame(['A'], $names());
    }

    private function form(Lead $lead, array $o = [])
    {
        \App\Models\SbRoom::updateOrCreate(['sbooking_id' => 51], ['sbooking_co_so_id' => 3, 'ten' => 'Phòng Khám', 'trang_thai' => 'hoat_dong']);
        $c = Livewire::actingAs($this->admin)->test('leads.lead-form', ['lead' => $lead]);
        foreach (array_merge(['newBookingType' => 'kham_ls', 'newBookingFacilityId' => $this->facility->id, 'newBookingDate' => now()->addDays(3)->toDateString(),
            'newBookingRoomId' => 51, 'newBookingTime' => '7|09:00|09:30'], $o) as $k => $v) $c->set($k, $v);

        return $c;
    }

    public function test_form_dat_ngay_chua_chot_ups_van_luu_va_bao_dung_ket_qua(): void
    {
        Http::fake(['*/bookings/preflight' => Http::response(['ok' => true]), '*/bookings' => Http::response(['id' => 88, 'ma_booking' => 'BK88'], 201), '*' => Http::response(['slots' => [], 'data' => []])]);
        $this->sale('A', 101);
        $this->confirmUps(); // chốt hôm nay, nhưng hẹn 3 ngày nữa
        $lead = $this->lead();
        $this->form($lead)->assertSee('Chưa chốt người tiếp đón.')->call('addBookingLog')->assertHasNoErrors()
            ->assertDispatched('scrm-swal', fn ($e, $p) => $p['icon'] === 'success' && str_contains($p['text'], 'BK88') && str_contains($p['text'], 'Chưa chốt người tiếp đón'));
        $b = $lead->bookingLogs()->firstOrFail();
        $this->assertSame('synced', $b->sync_status);
        $this->assertNull($this->cv1($b));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bookings') && $r['chong_trung'] === true && $r['tiep_don_user_id'] === null);
    }

    public function test_form_hom_nay_da_chot_ups_van_chia_ngay(): void
    {
        Http::fake(['*/bookings/preflight' => Http::response(['ok' => true]), '*/bookings' => Http::response(['id' => 89], 201), '*' => Http::response(['slots' => [], 'data' => []])]);
        $sale = $this->sale('A', 101);
        $this->confirmUps();
        $lead = $this->lead();
        $this->form($lead, ['newBookingDate' => now()->toDateString()])->call('addBookingLog')->assertHasNoErrors();
        $this->assertSame($sale->id, $this->cv1($lead->bookingLogs()->firstOrFail()));
    }

    public function test_form_chan_phong_day_va_ho_tro_trung_bac_si(): void
    {
        Http::fake(['*/bookings/preflight' => Http::response(['message' => 'Phòng đã đầy (1/1)'], 409), '*' => Http::response(['slots' => [], 'data' => []])]);
        $lead = $this->lead();
        $this->form($lead)->call('addBookingLog')->assertHasErrors('newBookingTime'); // không chọn bác sĩ/dịch vụ vẫn kiểm tra phòng
        $this->form($lead, ['newBookingSbBacSiId' => 5, 'newBookingSbHoTroId' => 5])->call('addBookingLog')->assertHasErrors('newBookingSbHoTroId');
        $this->assertSame(0, $lead->bookingLogs()->count());
    }

    public function test_form_bao_dung_khi_sbooking_chua_nhan(): void
    {
        Http::fake(['*/bookings/preflight' => Http::response('', 503), '*/bookings' => Http::response('', 503), '*' => Http::response(['slots' => [], 'data' => []])]);
        $lead = $this->lead();
        $this->form($lead)->call('addBookingLog')
            ->assertDispatched('scrm-swal', fn ($e, $p) => $p['icon'] === 'warning' && ! str_contains($p['title'], 'Đã tạo'));
        $this->assertSame('pending', $lead->bookingLogs()->firstOrFail()->sync_status);
    }

    public function test_form_doi_ngay_thi_bo_gio_khong_con_trong(): void
    {
        $slot = fn ($full) => ['slots' => [['id' => 7, 'gio_bat_dau' => '09:00', 'gio_ket_thuc' => '09:30', 'label' => '09:00–09:30', 'full' => $full],
            ['id' => 8, 'gio_bat_dau' => '09:30', 'gio_ket_thuc' => '10:00', 'label' => '09:30–10:00', 'full' => false]]];
        $dayNgay = now()->addDays(4)->toDateString();
        Http::fake(['*/sync/khung-gio*' => fn ($r) => Http::response($slot(str_contains($r->url(), $dayNgay))), '*' => Http::response(['data' => []])]);
        $c = $this->form($this->lead())->assertSet('newBookingTime', '7|09:00|09:30');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sync/phong') && $r['gio'] === '09:00' && $r['gio_ket_thuc'] === '09:30');
        $c->set('newBookingDate', now()->addDays(5)->toDateString())->assertSet('newBookingTime', '7|09:00|09:30')
            ->set('newBookingDate', $dayNgay)->assertSet('newBookingTime', '');
    }

    public function test_form_khong_tai_duoc_gio_thi_bao_dung(): void
    {
        Http::fake(['*' => Http::response('', 503)]);
        \App\Models\SbService::create(['sbooking_id' => 900, 'ten' => 'Khám', 'thuoc_nhom' => 'kham_ls', 'la_dich_vu' => false, 'thoi_gian_phut' => 5, 'active' => true]);
        $this->form($this->lead(), ['newBookingServiceId' => 900, 'newBookingTime' => ''])->set('newBookingRoomId', 51)
            ->assertSee('Chưa tải được giờ trống từ sbooking')->assertDontSee('Không có khung giờ phù hợp');
    }

    public function test_dich_vu_gan_phong_kham_van_chon_duoc_phong(): void
    {
        Http::fake(['*' => Http::response(['slots' => [], 'data' => []])]);
        \App\Models\SbService::create(['sbooking_id' => 901, 'ten' => 'TrueAge', 'thuoc_nhom' => 'khac', 'la_dich_vu' => true, 'thoi_gian_phut' => 30, 'active' => true]);
        \App\Models\SbRoom::updateOrCreate(['sbooking_id' => 47], ['sbooking_co_so_id' => 3, 'ten' => 'Phòng Xét nghiệm', 'kieu_phong' => 'phong_kham', 'trang_thai' => 'hoat_dong']);
        \Illuminate\Support\Facades\DB::table('sb_dich_vu_phong')->insert(['sbooking_dich_vu_id' => 901, 'sbooking_phong_id' => 47]);
        $c = $this->form($this->lead(), ['newBookingType' => 'dich_vu', 'newBookingServiceId' => 901, 'newBookingTime' => '']);
        $this->assertSame([47], array_column($c->get('availableRooms'), 'id'));
    }

    private function bacSi(): void
    {
        \App\Models\SbBacSi::create(['sbooking_id' => 29, 'sbooking_co_so_id' => 3, 'ten' => 'BS Mẫn', 'active' => true,
            'nhan_tu_van' => true, 'nhan_kham_ls' => true, 'gio_bat_dau' => '08:00', 'gio_ket_thuc' => '17:00']);
    }

    public function test_form_dat_ngoai_gio_bac_si_chi_canh_bao(): void
    {
        Http::fake(['*/bookings/preflight' => Http::response(['ok' => true]), '*/bookings' => Http::response(['id' => 90], 201), '*' => Http::response(['slots' => [], 'data' => []])]);
        $this->bacSi();
        $lead = $this->lead();
        $this->form($lead, ['newBookingSbBacSiId' => 29])->assertDontSee('Ngoài giờ làm');
        $this->form($lead, ['newBookingSbBacSiId' => 29, 'newBookingTime' => '7|17:30|18:00'])
            ->assertSee('Ngoài giờ làm của BS Mẫn (08:00–17:00).')->call('addBookingLog')->assertHasNoErrors();
        $this->assertSame('17:30', $lead->bookingLogs()->firstOrFail()->scheduled_at->format('H:i'));
    }

    public function test_hen_lai_ngoai_gio_bac_si_hien_canh_bao(): void
    {
        Http::fake(['*' => Http::response(['slots' => [], 'data' => []])]);
        $this->bacSi();
        $b = $this->booking(['sb_bac_si_id' => 29, 'status' => BookingLog::STATUS_CHO_XAC_NHAN, 'scheduled_at' => now()->addDays(2)->setTime(9, 0)]);
        Livewire::actingAs($this->admin)->test('leads.lead-form', ['lead' => $b->lead])->call('openReschedule', $b->id)
            ->assertDontSee('Ngoài giờ làm')->set('reschedTime', '18:00')->assertSee('Ngoài giờ làm của BS Mẫn');
    }

    public function test_dat_nhanh_ngoai_gio_bac_si_canh_bao_roi_van_luu(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        $this->bacSi();
        \App\Models\SbService::create(['sbooking_id' => 70, 'sbooking_co_so_id' => 3, 'ten' => 'Khám Nội', 'thoi_gian_phut' => 30, 'thuoc_nhom' => 'kham_ls', 'active' => true]);
        $root = Facility::find($this->facility->parent_id);
        $root->update(['booking_co_so_slug' => '1115tdn-dn']);
        $this->admin->forceFill(['email' => 'admin@longevity.com.vn'])->save();

        $c = Livewire::actingAs($this->admin)->test('booking.simple-booking');
        foreach (['facility_id' => $root->id, 'ngay_dat_lich' => now()->addDay()->toDateString(), 'gio' => '16:45', 'ho_ten' => 'KH', 'sb_dich_vu_id' => 70, 'sb_bac_si_id' => 29] as $k => $v) $c->set("draft.$k", $v);
        $c->call('save')->assertSee('Ngoài giờ làm của BS Mẫn');
        $this->assertSame(0, \App\Models\BookingDraft::count());
        $c->call('saveForce')->assertHasNoErrors();
        $this->assertSame(1, \App\Models\BookingDraft::count());
    }
}
