<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\BookingLog;
use App\Models\Facility;
use App\Models\Lead;
use App\Models\OrgUnit;
use App\Models\User;
use App\Services\SbookingClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Auto-hủy khách trễ: tin check-in có thể bị mất nên chỉ hủy khi vừa kéo được dữ liệu sbooking. */
class AutoCancelLateBookingsTest extends TestCase
{
    use RefreshDatabase;

    private Facility $facility;
    private OrgUnit $org;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->facility = Facility::create(['name' => 'CS', 'active' => true]);
        $this->org = OrgUnit::createNode(['name' => 'T', 'code' => 't']);
        $this->owner = User::factory()->create();
    }

    private function makeBooking(array $overrides = []): BookingLog
    {
        $lead = Lead::create([
            'name' => 'KH ' . random_int(1, 9999),
            'phone' => '0902' . random_int(100000, 999999),
            'source_group' => Lead::SOURCE_MKT,
            'org_unit_id' => $this->org->id,
            'facility_id' => $this->facility->id,
            'owner_id' => $this->owner->id,
            'received_date' => now(),
        ]);
        return BookingLog::create(array_merge([
            'lead_id' => $lead->id,
            'user_id' => $this->owner->id,
            'type' => 'kham_ls',
            'status' => BookingLog::STATUS_DA_XAC_NHAN,
            'sync_status' => 'approved',
            'facility_id' => $this->facility->id,
            'scheduled_at' => now()->subMinutes(45), // trễ 45' > grace 30'
            'sbooking_booking_id' => 12345,
        ], $overrides));
    }

    private function pulled(?\Carbon\Carbon $at): void
    {
        AppSetting::set('sbooking_pulled_at', $at?->toDateTimeString());
    }

    public function test_khong_huy_booking_da_dong_bo_khi_chua_keo_duoc_sbooking(): void
    {
        $this->mock(SbookingClient::class, fn ($m) => $m->shouldNotReceive('pushBookingUpdate'));
        $bl = $this->makeBooking();
        $local = $this->makeBooking(['sbooking_booking_id' => null, 'sync_status' => 'failed']);

        foreach ([null, now()->subMinutes(20)] as $at) {
            $this->pulled($at);
            $this->artisan('bookings:auto-cancel-late')->assertExitCode(0);
            $this->assertSame('approved', $bl->refresh()->sync_status);
        }
        $this->assertSame('canceled', $local->refresh()->sync_status); // chỉ có trong CRM thì vẫn hủy
    }

    public function test_huy_khi_du_lieu_sbooking_moi(): void
    {
        $this->pulled(now());
        $this->mock(SbookingClient::class, fn ($m) => $m->shouldReceive('pushBookingUpdate')->once()->andReturn(true));
        $bl = $this->makeBooking();

        $this->artisan('bookings:auto-cancel-late')->assertExitCode(0);

        $this->assertSame('canceled', $bl->refresh()->sync_status);
    }

    public function test_khong_huy_booking_dang_ghim(): void
    {
        $this->pulled(now());
        $this->mock(SbookingClient::class, fn ($m) => $m->shouldReceive('pushBookingUpdate')->once()->andReturn(true));
        $bl = $this->makeBooking(['sbooking_ghim' => true]);

        $this->artisan('bookings:auto-cancel-late')->assertExitCode(0);
        $this->assertSame('approved', $bl->refresh()->sync_status);

        $bl->update(['sbooking_ghim' => false]);
        $this->artisan('bookings:auto-cancel-late')->assertExitCode(0);
        $this->assertSame('canceled', $bl->refresh()->sync_status);
    }

    public function test_sbooking_loi_thi_chi_goi_mot_lan_con_lai_de_cron_gui(): void
    {
        $this->pulled(now());
        config(['services.booking.api_url' => 'http://sbooking.test/api', 'services.booking.api_token' => 'tok']);
        Http::fake(['*' => Http::response('', 503)]);
        $a = $this->makeBooking();
        $b = $this->makeBooking(['sbooking_booking_id' => 999]);

        $this->artisan('bookings:auto-cancel-late')->assertExitCode(0);

        Http::assertSentCount(1);
        foreach ([$a, $b] as $bl) {
            $this->assertSame('canceled', $bl->refresh()->sync_status);
            $this->assertTrue($bl->hasUnsentChanges());
        }
    }

    public function test_grace_period_is_30_minutes(): void
    {
        $this->pulled(now());
        $this->mock(SbookingClient::class, fn ($m) => $m->shouldNotReceive('pushBookingUpdate'));
        $bl = $this->makeBooking(['scheduled_at' => now()->subMinutes(20)]);

        $this->artisan('bookings:auto-cancel-late')->assertExitCode(0);

        $this->assertSame('approved', $bl->refresh()->sync_status);
    }
}
