<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadDistributionLog;
use App\Models\OrgUnit;
use App\Models\PoolUnit;
use App\Models\User;
use App\Services\DistributionEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ManualAssignTest extends TestCase
{
    use RefreshDatabase;

    private OrgUnit $teamA;
    private User $sale1;
    private User $sale2;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $root = OrgUnit::createNode(['name' => 'Công ty', 'code' => 'company']);
        $this->teamA = OrgUnit::createNode(['name' => 'Team A', 'code' => 'team-a'], $root);
        $this->sale1 = User::factory()->create();
        $this->sale2 = User::factory()->create();
    }

    private function assignedLead(User $owner, array $attrs = []): Lead
    {
        static $i = 0;
        $i++;

        return Lead::create(array_merge([
            'received_date' => now()->toDateString(),
            'name' => "Khách $i",
            'phone' => '09' . str_pad((string) (80000000 + $i), 8, '0', STR_PAD_LEFT),
            'pool_level' => Lead::POOL_PERSONAL,
            'org_unit_id' => $this->teamA->id,
            'owner_id' => $owner->id,
            'assigned_at' => now()->subHours(30),
        ], $attrs));
    }

    /** Câu báo thu hồi phải nói đúng kho lead thực sự về, không viết cứng "địa điểm". */
    public function test_recall_message_names_real_pool(): void
    {
        $admin = User::factory()->create();
        $branch = PoolUnit::where('kind', 'branch')->first() ?? PoolUnit::create(['name' => 'HCM', 'code' => 'b1', 'kind' => 'branch', 'path' => '/900/', 'depth' => 1, 'is_active' => true]);
        $facility = PoolUnit::create(['name' => 'CS thử', 'code' => 'f-thu', 'kind' => 'facility', 'parent_id' => $branch->id, 'path' => $branch->path . '901/', 'depth' => 2, 'is_active' => true]);
        $dept = PoolUnit::create(['name' => 'KD thử', 'code' => 'd-thu', 'kind' => 'department', 'parent_id' => $facility->id, 'path' => $facility->path . '902/', 'depth' => 3, 'is_active' => true]);

        foreach ([[$branch, 'kho địa điểm ' . $branch->name], [$facility, 'kho cơ sở CS thử'], [$dept, 'kho phòng ban KD thử']] as [$pool, $expected]) {
            $lead = $this->assignedLead($this->sale1, ['pool_unit_id' => $pool->id]);
            (new DistributionEngine())->recall($lead, Lead::POOL_TEAM, $admin->id);
            $this->assertSame($expected, $lead->refresh()->poolLabel());
        }

        // Người giữ không thuộc cơ sở nào và phòng ban của lead chưa gắn kho: về kho công ty, không để lead mất khỏi mọi tab.
        $lead = $this->assignedLead($this->sale1);
        (new DistributionEngine())->recall($lead, Lead::POOL_TEAM, $admin->id);
        $this->assertSame('kho công ty', $lead->refresh()->poolLabel());

        // Phòng ban của lead đã gắn kho: về đúng cơ sở đó.
        DB::table('org_pool_map')->insert(['org_unit_id' => $this->teamA->id, 'pool_unit_id' => $facility->id]);
        $lead = $this->assignedLead($this->sale1);
        (new DistributionEngine())->recall($lead, Lead::POOL_TEAM, $admin->id);
        $this->assertSame('kho cơ sở CS thử', $lead->refresh()->poolLabel());
    }

    // ---------- Thao tác thủ công ----------

    public function test_manual_assign_and_pull_log_correctly(): void
    {
        $engine = new DistributionEngine();
        $manager = User::factory()->create();

        $lead = $this->assignedLead($this->sale1, ['pool_level' => Lead::POOL_TEAM, 'owner_id' => null, 'assigned_at' => null]);

        $engine->manualAssign($lead, $this->sale1, $manager->id);
        $this->assertSame($this->sale1->id, $lead->refresh()->owner_id);
        $this->assertTrue(LeadDistributionLog::where('lead_id', $lead->id)->where('action', 'manual_assign')->where('actor_id', $manager->id)->exists());

        $engine->recall($lead->refresh(), Lead::POOL_TEAM, $manager->id);
        $this->assertNull($lead->refresh()->owner_id);

        $engine->pull($lead->refresh(), $this->sale2);
        $this->assertSame($this->sale2->id, $lead->refresh()->owner_id);
        $this->assertTrue(LeadDistributionLog::where('lead_id', $lead->id)->where('action', 'pull')->where('actor_id', $this->sale2->id)->exists());
    }
}
