<?php

namespace Tests\Feature;

use App\Models\BookingLog;
use App\Models\Facility;
use App\Models\Lead;
use App\Models\OrgUnit;
use App\Models\User;
use App\Services\SbookingClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Phase 6.29 fix — AutoCancelLateBookings race condition.
 * Khách bấm "đã tới" trên sbooking nhưng webhook lag → trước giờ bị auto-hủy oan.
 * Giờ command verify qua sbooking trước khi hủy.
 */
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

    public function test_rescues_booking_when_sbooking_says_customer_arrived(): void
    {
        $this->mock(SbookingClient::class, function ($m) {
            $m->shouldReceive('fetchOne')->with(12345)->andReturn([
                'trang_thai' => 'da_duyet',
                'trang_thai_khach' => 'da_toi',
            ]);
            $m->shouldNotReceive('pushBookingUpdate');
        });

        $bl = $this->makeBooking();

        $this->artisan('bookings:auto-cancel-late')->assertExitCode(0);

        $bl->refresh();
        $this->assertEquals('checkedin', $bl->sync_status);
        $this->assertEquals(BookingLog::STATUS_DA_XAC_NHAN, $bl->status);
    }

    public function test_cancels_when_sbooking_still_pending(): void
    {
        $this->mock(SbookingClient::class, function ($m) {
            $m->shouldReceive('fetchOne')->andReturn([
                'trang_thai' => 'da_duyet',
                'trang_thai_khach' => null,
            ]);
            $m->shouldReceive('pushBookingUpdate')->andReturn(true);
        });

        $bl = $this->makeBooking();

        $this->artisan('bookings:auto-cancel-late')->assertExitCode(0);

        $bl->refresh();
        $this->assertEquals('canceled', $bl->sync_status);
    }

    public function test_grace_period_is_30_minutes(): void
    {
        $this->mock(SbookingClient::class, function ($m) {
            $m->shouldNotReceive('fetchOne');
            $m->shouldNotReceive('pushBookingUpdate');
        });

        $bl = $this->makeBooking(['scheduled_at' => now()->subMinutes(20)]); // chưa quá 30'

        $this->artisan('bookings:auto-cancel-late')->assertExitCode(0);

        $bl->refresh();
        $this->assertNotEquals('canceled', $bl->sync_status);
    }
}
