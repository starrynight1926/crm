<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\BookingLateLog;
use App\Models\BookingLog;
use App\Models\Facility;
use App\Models\Lead;
use App\Models\OrgUnit;
use App\Models\User;
use App\Services\BookingRescheduler;
use App\Services\SbookingClient;
use App\Services\SbookingPuller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Cron bookings:sync: gửi lại thay đổi bị lỗi và kéo bù tin sbooking bị mất. */
class BookingSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private OrgUnit $org;
    private Facility $facility;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.booking.api_url' => 'http://sbooking.test/api', 'services.booking.api_token' => 'tok']);
        Http::preventStrayRequests();
        AppSetting::set('sbooking_pulled_at', null);
        $this->facility = Facility::create(['name' => 'CS', 'active' => true, 'sbooking_co_so_id' => 3]);
        $this->org = OrgUnit::createNode(['name' => 'T', 'code' => 't-sync']);
        $this->owner = User::factory()->create(['sbooking_user_id' => 10]);
    }

    /** Booking đã đổi từ 5 phút trước (cron bỏ qua bản ghi vừa đổi trong 1 phút). */
    private function booking(array $o = [], string $source = Lead::SOURCE_MKT): BookingLog
    {
        return $this->travelTo(now()->subMinutes(5), function () use ($o, $source) {
            $lead = Lead::create(['name' => 'KH', 'phone' => '09' . random_int(10000000, 99999999), 'code' => 'KH-' . random_int(1, 9999999),
                'source_group' => $source, 'org_unit_id' => $this->org->id, 'owner_id' => $this->owner->id, 'received_date' => now()]);

            return BookingLog::create(array_merge(['lead_id' => $lead->id, 'user_id' => $this->owner->id, 'type' => 'kham_ls',
                'status' => BookingLog::STATUS_CHO_XAC_NHAN, 'facility_id' => $this->facility->id, 'note' => 'cũ',
                'scheduled_at' => now()->addDay()->setTime(9, 0), 'sync_status' => 'synced', 'synced_at' => now(),
                'sbooking_booking_id' => random_int(1, 999999)], $o));
        });
    }

    /** Dòng JSON đúng dạng sbooking trả: ngày 00:00 giờ VN thành UTC hôm trước. */
    private function row(BookingLog $b, array $o = []): array
    {
        return array_merge(['id' => $b->sbooking_booking_id, 'ma_booking' => 'BK', 'trang_thai' => 'cho_duyet', 'trang_thai_khach' => null,
            'ngay_dat' => $b->scheduled_at->copy()->startOfDay()->utc()->toJSON(), 'gio_thuc_hien' => $b->scheduled_at->format('H:i:s'),
            'gio_ket_thuc' => null, 'ghi_chu' => 'cũ', 'bac_si_id' => null, 'ho_tro_id' => null, 'tiep_don_user_id' => null], $o);
    }

    private function fakeList(array ...$rows): array
    {
        return ['*/bookings?*' => Http::response(['data' => $rows, 'meta' => ['last_page' => 1]])];
    }

    private function cv1(BookingLog $b): ?int
    {
        return $b->consultants()->wherePivot('position', 1)->value('users.id');
    }

    public function test_nhan_ghim_tu_callback_va_tu_luot_keo(): void
    {
        $b = $this->booking(['synced_at' => null]); // còn thay đổi chưa gửi vẫn phải nhận ghim
        $handler = app(\App\Services\BookingEventHandler::class);
        $handler->handle($b->lead, ['type' => 'ghim', 'sbooking_booking_id' => $b->sbooking_booking_id, 'ghim' => true]);
        $this->assertTrue($b->fresh()->sbooking_ghim);
        $this->assertSame('synced', $b->fresh()->sync_status);

        Http::fakeSequence('*/bookings?*')
            ->push(['data' => [$this->row($b, ['ghim_luc' => null])], 'meta' => ['last_page' => 1]])
            ->push(['data' => [$this->row($b, ['ghim_luc' => now()->toJSON()])], 'meta' => ['last_page' => 1]])
            ->push(['data' => [$this->row($b)], 'meta' => ['last_page' => 1]]); // sbooking bản cũ không trả ghim_luc
        foreach ([false, true, true] as $mong) {
            app(SbookingPuller::class)->pull();
            $this->assertSame($mong, $b->fresh()->sbooking_ghim);
        }
    }

    public function test_sua_loi_mang_thi_giu_trang_thai_va_cron_gui_ban_moi_nhat(): void
    {
        $b = $this->booking(['sync_status' => 'approved']);
        Http::fake(['*/bookings/' . $b->sbooking_booking_id => Http::sequence()->push('', 503)->push('', 502)->push(['id' => 1])] + $this->fakeList());
        $client = app(SbookingClient::class);
        foreach (['sửa 1', 'sửa 2'] as $note) {
            $b->update(['note' => $note]);
            $this->assertFalse($client->pushBookingUpdate($b));
        }
        $this->assertSame('approved', $b->fresh()->sync_status);
        $this->assertTrue($b->fresh()->hasUnsentChanges());

        $this->travel(5)->minutes();
        $this->artisan('bookings:sync')->assertSuccessful();

        $this->assertFalse($b->fresh()->hasUnsentChanges());
        $put = Http::recorded(fn ($r) => $r->method() === 'PUT');
        $this->assertCount(3, $put); // 2 lần sửa + đúng 1 lần cron
        $this->assertSame('sửa 2', $put->last()[0]['ghi_chu']);
    }

    public function test_huy_loi_mang_duoc_gui_lai_va_khong_bi_keo_nguoc(): void
    {
        $b = $this->booking(['sync_status' => 'canceled', 'sync_error' => 'Khách bận', 'synced_at' => null, 'status' => BookingLog::STATUS_HUY_DOI_LICH]);
        Http::fake(['*/bookings/' . $b->sbooking_booking_id => Http::sequence()->push('', 503)->push(['id' => 1])]
            + $this->fakeList($this->row($b, ['trang_thai' => 'da_duyet'])));

        $this->artisan('bookings:sync')->assertSuccessful();
        $this->assertSame('canceled', $b->fresh()->sync_status);

        AppSetting::set('sbooking_pulled_at', now()->toDateTimeString());
        app(SbookingClient::class)->pushBookingUpdate($b->fresh());
        $this->assertFalse($b->fresh()->hasUnsentChanges());
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && $r['trang_thai'] === 'huy' && $r['ly_do_huy'] === 'Khách bận');
    }

    public function test_cron_gui_lai_booking_moi_va_bao_loi_khi_qua_gio(): void
    {
        $new = ['sbooking_booking_id' => null, 'sync_status' => 'pending', 'synced_at' => null];
        $ok = $this->booking($new);
        $qua = $this->booking(['scheduled_at' => now()->subHour()] + $new);
        $cu = $this->booking($new);
        BookingLog::whereKey($cu->id)->update(['updated_at' => now()->subDays(3)]);
        Http::fake($this->fakeList() + ['*/comments' => Http::response(['id' => 1]), '*/bookings' => Http::response(['id' => 77, 'ma_booking' => 'BK77'], 201)]);

        $this->artisan('bookings:sync')->assertSuccessful();

        $this->assertSame(['synced', 77], [$ok->fresh()->sync_status, $ok->fresh()->sbooking_booking_id]);
        $this->assertSame('failed', $qua->fresh()->sync_status);
        $this->assertSame('pending', $cu->fresh()->sync_status); // quá 24 giờ: không tự tạo lịch cũ
    }

    public function test_sbooking_sap_thi_dung_som(): void
    {
        $new = ['sbooking_booking_id' => null, 'sync_status' => 'pending', 'synced_at' => null];
        $this->booking($new);
        $this->booking($new);
        Http::fake(['*' => Http::response('', 503)]);
        $this->artisan('bookings:sync')->assertFailed();
        Http::assertSentCount(2); // 1 lần gửi lại + 1 lần kéo
        $this->assertFalse(SbookingPuller::isFresh());
    }

    public function test_keo_bu_duyet_doi_gio_ghi_chu_va_nguoi_tiep_don(): void
    {
        $b = $this->booking();
        $sale = User::factory()->create(['sbooking_user_id' => 48]);
        Http::fake($this->fakeList($this->row($b, ['trang_thai' => 'da_duyet', 'gio_thuc_hien' => '10:30:00', 'gio_ket_thuc' => '11:00:00', 'ghi_chu' => 'mới', 'tiep_don_user_id' => 48])));

        $this->artisan('bookings:sync')->assertSuccessful();

        $f = $b->fresh();
        $this->assertSame(['approved', BookingLog::STATUS_DA_XAC_NHAN, 'mới'], [$f->sync_status, $f->status, $f->note]);
        $this->assertSame($b->scheduled_at->toDateString() . ' 10:30', $f->scheduled_at->format('Y-m-d H:i')); // không lùi ngày
        $this->assertSame('11:00', $f->scheduled_end_at->format('H:i'));
        $this->assertSame($sale->id, $this->cv1($b));
        $this->assertTrue(SbookingPuller::isFresh());
        Http::assertSent(fn ($r) => str_contains($r->url(), 'updated_since='));
    }

    public function test_keo_checkin_bi_mat_thi_khong_bi_tu_huy(): void
    {
        $b = $this->booking(['sync_status' => 'approved', 'status' => BookingLog::STATUS_DA_XAC_NHAN, 'scheduled_at' => now()->subMinutes(45)]);
        Http::fake($this->fakeList($this->row($b, ['trang_thai' => 'da_duyet', 'trang_thai_khach' => 'da_toi'])));

        $this->artisan('bookings:sync')->assertSuccessful();
        $this->artisan('bookings:auto-cancel-late')->assertSuccessful();

        $this->assertSame('checkedin', $b->fresh()->sync_status);
        $this->assertSame(Lead::BOOKING_KHACH_DA_TOI, $b->lead->fresh()->booking_status);
    }

    public function test_keo_lai_nhieu_lan_khong_ghi_trung(): void
    {
        $b = $this->booking(['sync_status' => 'approved', 'scheduled_at' => now()->subMinutes(20)]);
        Http::fake($this->fakeList($this->row($b, ['trang_thai' => 'da_duyet', 'trang_thai_khach' => 'toi_tre'])));
        $this->assertSame(1, app(SbookingPuller::class)->pull()['changed']);
        $logs = $b->lead->statusLogs()->count();
        $this->assertSame(0, app(SbookingPuller::class)->pull()['changed']);
        $this->assertSame(1, BookingLateLog::where('booking_log_id', $b->id)->count());
        $this->assertSame($logs, $b->lead->statusLogs()->count());
    }

    public function test_khong_de_len_thay_doi_chua_gui_loi_duyet_va_chu_khach(): void
    {
        $unsent = $this->booking(['synced_at' => null, 'note' => 'sale vừa sửa', 'updated_at' => now()]);
        $blocked = $this->booking(['sync_status' => 'failed', 'sync_error' => 'Bác sĩ trùng lịch']);
        $sa = $this->booking([], Lead::SOURCE_SA);
        $sa->consultants()->sync([$this->owner->id => ['position' => 1]]);
        User::factory()->create(['sbooking_user_id' => 48]);
        Http::fake($this->fakeList($this->row($unsent, ['ghi_chu' => 'bản cũ']), $this->row($blocked), $this->row($sa, ['tiep_don_user_id' => 48])));

        app(SbookingPuller::class)->pull();

        $this->assertSame('sale vừa sửa', $unsent->fresh()->note);
        $this->assertSame(['failed', 'Bác sĩ trùng lịch'], [$blocked->fresh()->sync_status, $blocked->fresh()->sync_error]);
        $this->assertSame($this->owner->id, $this->cv1($sa));
    }

    public function test_callback_nhan_gio_ghi_chu_va_changes(): void
    {
        $b = $this->booking();
        $this->owner->forceFill(['api_token' => str_repeat('t', 40)])->save();
        $url = "/api/leads/{$b->lead->code}/booking-event";
        $base = ['sbooking_booking_id' => $b->sbooking_booking_id];
        $day = now()->addDays(2)->toDateString();
        $this->withToken(str_repeat('t', 40));

        $this->postJson($url, $base + ['type' => 'status', 'trang_thai' => 'da_duyet', 'scheduled_at' => "$day 14:00:00", 'scheduled_end_at' => "$day 14:30:00", 'note' => null])->assertOk();
        $this->assertSame(["$day 14:00", 'cũ'], [$b->fresh()->scheduled_at->format('Y-m-d H:i'), $b->fresh()->note]); // ghi chú trống không xóa ghi chú cũ

        $this->postJson($url, $base + ['type' => 'edit', 'summary' => 'x', 'changes' => ['ngay_dat' => $day, 'gio_thuc_hien' => '15:00:00', 'phong_id' => 16]])->assertOk();
        $this->assertSame(['15:00', 16], [$b->fresh()->scheduled_at->format('H:i'), (int) $b->fresh()->sb_phong_id]);

        $this->postJson($url, $base + ['type' => 'validation_error', 'validation_error' => 'Phòng đầy'])->assertOk();
        $this->assertSame('failed', $b->fresh()->sync_status);
    }

    public function test_hen_lai_gui_huy_truoc_roi_tao_moi(): void
    {
        $b = $this->booking(['sync_status' => 'approved']);
        Http::fake(['*/bookings/' . $b->sbooking_booking_id => Http::response(['id' => 1]), '*/comments' => Http::response([]), '*/bookings' => Http::response(['id' => 5555], 201)]);
        $res = app(BookingRescheduler::class)->reschedule($b, now()->addDays(3), 'Khách bận', $this->owner);
        $this->assertTrue($res['ok']);
        $this->assertSame('synced', $res['new']->fresh()->sync_status);
        $this->assertSame(['PUT', 'POST'], Http::recorded()->take(2)->map(fn ($x) => $x[0]->method())->all());
    }

    public function test_hen_lai_luc_sbooking_sap_thi_cron_huy_truoc_roi_moi_tao(): void
    {
        $b = $this->booking(['sync_status' => 'approved']);
        Http::fake(['*/bookings/' . $b->sbooking_booking_id => Http::sequence()->push('', 503)->push(['id' => 1]),
            '*/comments' => Http::response([]), '*/bookings' => Http::response(['id' => 5555], 201)] + $this->fakeList());

        $new = app(BookingRescheduler::class)->reschedule($b, now()->addDays(3), 'Khách bận', $this->owner)['new'];
        $this->assertSame('pending', $new->fresh()->sync_status);
        Http::assertSentCount(1);

        $this->travel(5)->minutes();
        $this->artisan('bookings:sync')->assertSuccessful();

        $this->assertSame('synced', $new->fresh()->sync_status);
        $this->assertFalse($b->fresh()->hasUnsentChanges());
        $this->assertSame(['PUT', 'PUT', 'POST'], Http::recorded()->take(3)->map(fn ($x) => $x[0]->method())->all());
    }

    public function test_callback_khach_da_toi_khong_loi(): void
    {
        // Từng gọi hàm không tồn tại → 500 và hoàn tác, CRM không bao giờ biết khách đã tới.
        $this->owner->forceFill(['api_token' => str_repeat('t', 40)])->save();
        foreach ([Lead::SOURCE_MKT, Lead::SOURCE_SA] as $source) {
            $b = $this->booking(['sync_status' => 'approved'], $source);
            $this->withToken(str_repeat('t', 40))->postJson("/api/leads/{$b->lead->code}/booking-event", ['type' => 'status',
                'sbooking_booking_id' => $b->sbooking_booking_id, 'trang_thai' => 'da_duyet', 'trang_thai_khach' => 'da_toi'])->assertOk();
            $this->assertSame('checkedin', $b->fresh()->sync_status);
        }
    }
}
