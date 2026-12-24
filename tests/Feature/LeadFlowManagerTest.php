<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\BookingLog;
use App\Models\Facility;
use App\Models\Lead;
use App\Models\LeadFlow;
use App\Models\LeadFlowAssignee;
use App\Models\OrgUnit;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\LeadFlowManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Phase 6.29 — Luồng phụ trách: auto flow 1, CM add flow, guard.
 */
class LeadFlowManagerTest extends TestCase
{
    use RefreshDatabase;

    private Facility $facility;
    private Facility $facilityOther;
    private OrgUnit $org;
    private Role $cmRole;
    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();

        $this->facility = Facility::create(['name' => 'CS A', 'active' => true]);
        $this->facilityOther = Facility::create(['name' => 'CS B', 'active' => true]);
        $this->org = OrgUnit::createNode(['name' => 'Team A', 'code' => 'team-a']);

        $pGrant = Permission::firstOrCreate(['key' => 'lead.flow_grant'], ['label' => 'Flow grant', 'group' => 'lead']);
        $pAny   = Permission::firstOrCreate(['key' => 'lead.reassign_any'], ['label' => 'Admin', 'group' => 'lead']);

        $this->cmRole = Role::firstOrCreate(['name' => 'CM TestRole']);
        $this->cmRole->permissions()->syncWithoutDetaching([$pGrant->id]);

        $this->adminRole = Role::firstOrCreate(['name' => 'Admin FlowTest']);
        $this->adminRole->permissions()->syncWithoutDetaching([$pGrant->id, $pAny->id]);
    }

    private function makeUser(Role $role, Facility $f): User
    {
        $u = User::factory()->create();
        Assignment::create([
            'user_id' => $u->id, 'role_id' => $role->id,
            'org_unit_id' => $this->org->id, 'data_scope' => 'team',
        ]);
        $u->facilities()->attach($f->id, ['is_primary' => true]);
        return $u;
    }

    private function makeLead(User $owner, ?Facility $visited = null): Lead
    {
        $lead = Lead::create([
            'name' => 'KH ' . random_int(1, 9999),
            'phone' => '0901' . random_int(100000, 999999),
            'source_group' => Lead::SOURCE_MKT,
            'org_unit_id' => $this->org->id,
            'facility_id' => $this->facility->id,
            'owner_id' => $owner->id,
            'received_date' => now(),
        ]);
        if ($visited) {
            BookingLog::create([
                'lead_id' => $lead->id,
                'user_id' => $owner->id,
                'type' => 'kham_ls',
                'status' => 'cho_xac_nhan',
                'facility_id' => $visited->id,
                'scheduled_at' => now(),
            ]);
        }
        return $lead;
    }

    public function test_auto_create_flow1_idempotent(): void
    {
        $owner = $this->makeUser($this->cmRole, $this->facility);
        $lead = $this->makeLead($owner, $this->facility);

        // Luồng 1 phải được tạo tự động từ booking (hook static::created).
        $this->assertDatabaseHas('lead_flows', ['lead_id' => $lead->id, 'flow_no' => 1]);

        // Gọi lại không tạo trùng.
        $svc = app(LeadFlowManager::class);
        $svc->autoCreateFlow1($lead->fresh());
        $this->assertEquals(1, LeadFlow::where('lead_id', $lead->id)->count());

        // Owner phải có trong assignees.
        $flow = LeadFlow::where('lead_id', $lead->id)->first();
        $this->assertDatabaseHas('lead_flow_assignees', [
            'flow_id' => $flow->id, 'user_id' => $owner->id, 'role' => 'owner',
        ]);
    }

    public function test_cm_can_add_flow_for_lead_at_their_facility(): void
    {
        $cm = $this->makeUser($this->cmRole, $this->facility);
        $owner = $this->makeUser($this->cmRole, $this->facility);
        $tele = $this->makeUser($this->cmRole, $this->facility);
        $reception = $this->makeUser($this->cmRole, $this->facility);
        $lead = $this->makeLead($owner, $this->facility);

        $this->actingAs($cm);
        $flow = app(LeadFlowManager::class)->addFlow($lead->fresh(), $cm, $tele, $reception, 'Khách quay lại khám');

        $this->assertEquals(2, $flow->flow_no);
        $this->assertDatabaseHas('lead_flow_assignees', [
            'flow_id' => $flow->id, 'user_id' => $tele->id, 'role' => 'tele',
        ]);
        $this->assertDatabaseHas('lead_flow_assignees', [
            'flow_id' => $flow->id, 'user_id' => $reception->id, 'role' => 'reception',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'lead_flow_created', 'entity_id' => $lead->id,
        ]);
    }

    public function test_cm_cannot_add_flow_for_lead_at_other_facility(): void
    {
        $cm = $this->makeUser($this->cmRole, $this->facility);
        $owner = $this->makeUser($this->cmRole, $this->facilityOther);
        $tele = $this->makeUser($this->cmRole, $this->facility);
        $reception = $this->makeUser($this->cmRole, $this->facility);
        $lead = $this->makeLead($owner, $this->facilityOther);

        $this->actingAs($cm);
        $this->expectException(RuntimeException::class);
        app(LeadFlowManager::class)->addFlow($lead->fresh(), $cm, $tele, $reception, 'xxx');
    }

    public function test_cm_cannot_add_tele_from_other_facility(): void
    {
        $cm = $this->makeUser($this->cmRole, $this->facility);
        $owner = $this->makeUser($this->cmRole, $this->facility);
        $outsider = $this->makeUser($this->cmRole, $this->facilityOther);
        $reception = $this->makeUser($this->cmRole, $this->facility);
        $lead = $this->makeLead($owner, $this->facility);

        $this->actingAs($cm);
        $this->expectException(RuntimeException::class);
        app(LeadFlowManager::class)->addFlow($lead->fresh(), $cm, $outsider, $reception, 'xxx');
    }

    public function test_admin_can_add_flow_cross_facility(): void
    {
        $admin = $this->makeUser($this->adminRole, $this->facility);
        $owner = $this->makeUser($this->cmRole, $this->facilityOther);
        $tele = $this->makeUser($this->cmRole, $this->facilityOther);
        $reception = $this->makeUser($this->cmRole, $this->facilityOther);
        $lead = $this->makeLead($owner, $this->facilityOther);

        $this->actingAs($admin);
        $flow = app(LeadFlowManager::class)->addFlow($lead->fresh(), $admin, $tele, $reception, 'Admin chia');
        $this->assertEquals(2, $flow->flow_no);
    }

    public function test_reason_required(): void
    {
        $cm = $this->makeUser($this->cmRole, $this->facility);
        $owner = $this->makeUser($this->cmRole, $this->facility);
        $tele = $this->makeUser($this->cmRole, $this->facility);
        $reception = $this->makeUser($this->cmRole, $this->facility);
        $lead = $this->makeLead($owner, $this->facility);

        $this->actingAs($cm);
        $this->expectException(\InvalidArgumentException::class);
        app(LeadFlowManager::class)->addFlow($lead->fresh(), $cm, $tele, $reception, '  ');
    }

    public function test_tele_and_reception_must_differ(): void
    {
        $cm = $this->makeUser($this->cmRole, $this->facility);
        $owner = $this->makeUser($this->cmRole, $this->facility);
        $same = $this->makeUser($this->cmRole, $this->facility);
        $lead = $this->makeLead($owner, $this->facility);

        $this->actingAs($cm);
        $this->expectException(\InvalidArgumentException::class);
        app(LeadFlowManager::class)->addFlow($lead->fresh(), $cm, $same, $same, 'xxx');
    }
}
