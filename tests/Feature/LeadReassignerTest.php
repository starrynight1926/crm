<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\BookingLog;
use App\Models\Facility;
use App\Models\Lead;
use App\Models\OrgUnit;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\LeadReassigner;
use App\Services\SbookingClient;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Phase 6.28 — LeadReassigner guard + logic.
 */
class LeadReassignerTest extends TestCase
{
    use RefreshDatabase;

    private Facility $facility;
    private OrgUnit $org;
    private Role $tlRole;
    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();

        $this->facility = Facility::create([
            'name' => 'CS Test',
            'active' => true,
            'allow_lead_reassign' => true,
        ]);
        $this->org = OrgUnit::createNode(['name' => 'Team CS', 'code' => 'team-cs']);

        $permFacility = Permission::firstOrCreate(['key' => 'lead.reassign_facility'], ['label' => 'TL reassign', 'group' => 'lead']);
        $permAny      = Permission::firstOrCreate(['key' => 'lead.reassign_any'], ['label' => 'Admin reassign', 'group' => 'lead']);

        $this->tlRole = Role::firstOrCreate(['name' => 'Team Leader TestRole']);
        $this->tlRole->permissions()->syncWithoutDetaching([$permFacility->id]);

        $this->adminRole = Role::firstOrCreate(['name' => 'Admin TestRole']);
        $this->adminRole->permissions()->syncWithoutDetaching([$permFacility->id, $permAny->id]);

        // Mock SbookingClient — không gọi HTTP thực.
        $this->mock(SbookingClient::class, function ($m) {
            $m->shouldReceive('pushReassign')->andReturn(true);
        });
    }

    private function makeUser(Role $role, bool $attachFacility = true): User
    {
        $u = User::factory()->create();
        Assignment::create([
            'user_id' => $u->id, 'role_id' => $role->id,
            'org_unit_id' => $this->org->id, 'data_scope' => 'team',
        ]);
        if ($attachFacility) {
            $u->facilities()->attach($this->facility->id, ['is_primary' => true]);
        }
        return $u;
    }

    private function makeLead(User $owner, string $bookingStatus = Lead::BOOKING_CHO_DUYET): Lead
    {
        return Lead::create([
            'name' => 'Test KH',
            'phone' => '0900' . random_int(100000, 999999),
            'source_group' => Lead::SOURCE_MKT,
            'org_unit_id' => $this->org->id,
            'facility_id' => $this->facility->id,
            'owner_id' => $owner->id,
            'received_date' => now(),
            'booking_status' => $bookingStatus,
        ]);
    }

    public function test_tl_reassign_success_when_all_conditions_met(): void
    {
        $tl = $this->makeUser($this->tlRole);
        $oldOwner = $this->makeUser($this->tlRole);
        $newOwner = $this->makeUser($this->tlRole);
        $lead = $this->makeLead($oldOwner);

        $this->actingAs($tl);
        app(LeadReassigner::class)->reassign($lead, $newOwner, $tl, 'Ca sáng Sale A bận');

        $this->assertSame($newOwner->id, $lead->fresh()->owner_id);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'reassign_lead', 'entity_id' => $lead->id, 'user_id' => $tl->id,
        ]);
    }

    public function test_tl_fail_when_facility_toggle_off(): void
    {
        $this->facility->update(['allow_lead_reassign' => false]);

        $tl = $this->makeUser($this->tlRole);
        $oldOwner = $this->makeUser($this->tlRole);
        $newOwner = $this->makeUser($this->tlRole);
        $lead = $this->makeLead($oldOwner);

        $this->expectException(DomainException::class);
        app(LeadReassigner::class)->reassign($lead, $newOwner, $tl, 'x');
    }

    public function test_tl_fail_when_different_facility(): void
    {
        $tl = $this->makeUser($this->tlRole);
        $other = Facility::create(['name' => 'CS Khác', 'active' => true, 'allow_lead_reassign' => true]);
        $oldOwner = $this->makeUser($this->tlRole);
        $newOwner = $this->makeUser($this->tlRole, attachFacility: false);
        $newOwner->facilities()->attach($other->id);
        $lead = $this->makeLead($oldOwner);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/Sale mới không thuộc cơ sở/');
        app(LeadReassigner::class)->reassign($lead, $newOwner, $tl, 'x');
    }

    public function test_tl_fail_when_booking_status_not_cho_duyet(): void
    {
        $tl = $this->makeUser($this->tlRole);
        $oldOwner = $this->makeUser($this->tlRole);
        $newOwner = $this->makeUser($this->tlRole);
        $lead = $this->makeLead($oldOwner, bookingStatus: Lead::BOOKING_BOOKED);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/chờ duyệt/');
        app(LeadReassigner::class)->reassign($lead, $newOwner, $tl, 'x');
    }

    public function test_tl_fail_when_role_is_creator(): void
    {
        $tl = $this->makeUser($this->tlRole);
        $oldOwner = $this->makeUser($this->tlRole);
        $newOwner = $this->makeUser($this->tlRole);
        $lead = $this->makeLead($oldOwner);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/Admin hệ thống/');
        app(LeadReassigner::class)->reassign($lead, $newOwner, $tl, 'x', LeadReassigner::ROLE_CREATOR);
    }

    public function test_admin_reassign_all_three_roles_anywhere(): void
    {
        $admin = $this->makeUser($this->adminRole, attachFacility: false);
        $oldOwner = $this->makeUser($this->tlRole);
        $newOwner = $this->makeUser($this->tlRole, attachFacility: false); // Admin bypass facility
        $lead = $this->makeLead($oldOwner, bookingStatus: Lead::BOOKING_BOOKED);
        $lead->update(['imported_by' => $oldOwner->id, 'consultant_1_id' => $oldOwner->id]);

        $svc = app(LeadReassigner::class);
        $svc->reassign($lead, $newOwner, $admin, 'owner', LeadReassigner::ROLE_OWNER);
        $svc->reassign($lead->fresh(), $newOwner, $admin, 'creator', LeadReassigner::ROLE_CREATOR);
        $svc->reassign($lead->fresh(), $newOwner, $admin, 'cv', LeadReassigner::ROLE_CONSULTANT);

        $fresh = $lead->fresh();
        $this->assertSame($newOwner->id, $fresh->owner_id);
        $this->assertSame($newOwner->id, $fresh->imported_by);
        $this->assertSame($newOwner->id, $fresh->consultant_1_id);
    }

    public function test_fail_when_no_permission(): void
    {
        $roleNone = Role::create(['name' => 'None']);
        $actor = User::factory()->create();
        Assignment::create([
            'user_id' => $actor->id, 'role_id' => $roleNone->id,
            'org_unit_id' => $this->org->id, 'data_scope' => 'team',
        ]);
        $oldOwner = $this->makeUser($this->tlRole);
        $newOwner = $this->makeUser($this->tlRole);
        $lead = $this->makeLead($oldOwner);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/không có quyền/');
        app(LeadReassigner::class)->reassign($lead, $newOwner, $actor, 'x');
    }

    public function test_fail_when_same_user(): void
    {
        $admin = $this->makeUser($this->adminRole);
        $owner = $this->makeUser($this->tlRole);
        $lead = $this->makeLead($owner);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/trùng với sale hiện tại/');
        app(LeadReassigner::class)->reassign($lead, $owner, $admin, 'x');
    }

    public function test_empty_reason_rejected(): void
    {
        $admin = $this->makeUser($this->adminRole);
        $oldOwner = $this->makeUser($this->tlRole);
        $newOwner = $this->makeUser($this->tlRole);
        $lead = $this->makeLead($oldOwner);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/lý do/');
        app(LeadReassigner::class)->reassign($lead, $newOwner, $admin, '   ');
    }
}
