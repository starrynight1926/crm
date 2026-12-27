<?php

use App\Models\CustomField;
use App\Models\Lead;
use App\Models\OrgUnit;
use App\Models\User;
use App\Services\DistributionEngine;
use App\Services\Ups\UpsGate;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    // 2026-08-05: 5 tab thay 3 — tách kho team theo cấp PoolUnit.
    // company | branch | facility | department | personal
    public string $tab = 'company';

    // 2026-08-19: label khớp cascade "Công ty → Địa điểm → Cơ sở → Phòng ban".
    //   DB kind: branch=Địa điểm, facility=Cơ sở, department=Phòng ban.
    //   Trước đây label lệch 1 cấp: branch→"Chi nhánh", facility→"địa điểm", department→"cơ sở"
    //   khiến lead pool_unit=facility (CS Lô 2 & 3) hiện ở tab "Kho địa điểm" gây nhầm lẫn.
    public const TAB_KINDS = [
        'company'    => ['label' => 'Kho công ty',    'pool_level' => Lead::POOL_COMMON,   'pool_kind' => null],
        'branch'     => ['label' => 'Kho Địa điểm',   'pool_level' => Lead::POOL_TEAM,     'pool_kind' => 'branch'],
        'facility'   => ['label' => 'Kho Cơ sở',      'pool_level' => Lead::POOL_TEAM,     'pool_kind' => 'facility'],
        'department' => ['label' => 'Kho Phòng ban',  'pool_level' => Lead::POOL_TEAM,     'pool_kind' => 'department'],
        'personal'   => ['label' => 'Kho cá nhân',    'pool_level' => Lead::POOL_PERSONAL, 'pool_kind' => null],
    ];

    public string $search = '';
    public string $fOrgUnit = '';

    // 2026-08-03 cascade: 3 select thay dropdown flat cho filter Team.
    public string $fBranchId = '';
    public string $fFacilityId = '';
    public string $fDepartmentId = '';

    public int $perPage = 20;

    /** @var array<int> id các lead được tick để thao tác hàng loạt */
    public array $selected = [];

    // Chia thủ công 1 lead
    public ?int $assigningLeadId = null;

    public string $assignUserId = '';

    // Phase 6.6 — mốc thu hồi khi chia (chỉ hiện với user có lead.recall)
    public string $assignRecallMode = 'default'; // default (dùng recall_after_days) | custom | permanent
    public ?int $assignRecallDays = null;

    // Chia về kho phòng/team 1 lead
    public ?int $poolingLeadId = null;

    public string $poolOrgId = '';

    // Thao tác hàng loạt
    public string $bulkMode = ''; // '' | 'assign' | 'pool'

    public string $bulkUserId = '';

    public string $bulkOrgId = '';

    // 2026-08-19: recall mode cho bulk assign — đồng bộ với confirmAssign per-lead.
    public string $bulkRecallMode = 'default'; // default | custom | permanent
    public ?int $bulkRecallDays = null;

    // Popup chi tiết
    public ?int $detailLeadId = null;

    public function mount(): void
    {
        // Sale cá nhân → default tab 'personal' (họ không có perm distribute).
        if (! auth()->user()->hasAnyPermission(['lead.distribute', 'lead.distribute_to_team', 'lead.distribute_to_sale'])) {
            $this->tab = 'personal';
        }
        // 2026-08-19: coerce về tab hợp lệ nếu default 'company' không nằm trong visibleTabs
        //   (CM/TL/Admin cơ sở ẩn tab công ty nhưng $tab='company' vẫn khiến query trả kho cty).
        $this->coerceTabIfHidden();
    }

    private function coerceTabIfHidden(): void
    {
        $tabs = $this->visibleTabs();
        if (! array_key_exists($this->tab, $tabs)) {
            $this->tab = array_key_first($tabs) ?: 'personal';
        }
    }

    public function switchTab(string $tab): void
    {
        abort_unless(array_key_exists($tab, self::TAB_KINDS), 422);
        // 2026-08-19: chặn user request tab bị ẩn qua URL/frontend.
        abort_unless(array_key_exists($tab, $this->visibleTabs()), 403, 'Bạn không có quyền xem tab này.');
        $this->tab = $tab;
        $this->assigningLeadId = null;
        $this->poolingLeadId = null;
        $this->bulkMode = '';
        $this->selected = [];
        $this->resetPage();
    }

    /** 2026-08-05: tab hợp lệ cho user hiện tại (Sale cá nhân chỉ thấy 'personal').
     *  2026-08-19: tab "Kho công ty" chỉ cho user có `report.view_all` (Admin công ty / DM / Manager cấp cao).
     *    CM/TL/Admin cơ sở không thấy tab — họ chỉ quản lead trong scope cơ sở/team. */
    public function visibleTabs(): array
    {
        $user = auth()->user();
        $canDistribute = $user->hasAnyPermission(['lead.distribute', 'lead.distribute_to_team', 'lead.distribute_to_sale']);
        // 2026-09-17: Trực Page (không có distribute) vẫn cần thấy kho cấp cơ sở/phòng ban để
        //   theo dõi lead mình vừa up + chọn được kho đích khi tạo. Mở tab theo perm view:
        //   - view_pool       → tab company (kho chung công ty)
        //   - view_team_pool  → tab branch / facility / department (kho cấp cơ sở)
        //   - luôn có tab personal.
        $tabs = ['personal' => self::TAB_KINDS['personal']];
        if ($user->hasPermission('lead.view_team_pool')) {
            $tabs = [
                'branch'     => self::TAB_KINDS['branch'],
                'facility'   => self::TAB_KINDS['facility'],
                'department' => self::TAB_KINDS['department'],
                'personal'   => self::TAB_KINDS['personal'],
            ];
        }
        if ($user->hasPermission('lead.view_pool')) {
            $tabs = ['company' => self::TAB_KINDS['company']] + $tabs;
        }
        // Distribute-only: chỉ chia được, không có view riêng → giữ full tab (backward compat).
        if ($canDistribute) {
            $tabs = self::TAB_KINDS;
        }
        // Gate tab company theo report.view_all cho user CÓ distribute nhưng KHÔNG có view rộng
        //   (giữ hành vi cũ để không lộ lead nationwide cho CM cơ sở).
        if ($canDistribute && ! $user->hasPermission('report.view_all') && ! $user->hasPermission('lead.view_pool')) {
            unset($tabs['company']);
        }
        return $tabs;
    }

    /** Bỏ các khách đang tick để không thao tác nhầm lên khách đã bị ẩn khỏi bảng. */
    public function updatedSearch(): void
    {
        $this->selected = [];
        $this->bulkMode = '';
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        $this->resetPage();
    }

    // 2026-08-03 cascade filter Team.
    public function updatedFBranchId(): void   { $this->fFacilityId = ''; $this->fDepartmentId = ''; $this->recomputeFOrgUnit(); }
    public function updatedFFacilityId(): void { $this->fDepartmentId = ''; $this->recomputeFOrgUnit(); }
    public function updatedFDepartmentId(): void { $this->recomputeFOrgUnit(); }
    private function recomputeFOrgUnit(): void
    {
        $this->fOrgUnit = (string) ($this->fDepartmentId ?: ($this->fFacilityId ?: $this->fBranchId));
        $this->resetPage();
    }

    /** Query kho theo tab + filter, chưa phân trang. */
    private function filtered()
    {
        $user = auth()->user();
        $spec = self::TAB_KINDS[$this->tab] ?? self::TAB_KINDS['company'];

        return Lead::query()
            ->where('pool_level', $spec['pool_level'])
            ->with(['owner', 'poolUnit'])
            // 2026-08-19: bỏ skip visibleTo cho tab company — trước đây skip khiến CM cơ sở
            //   thấy TOÀN BỘ lead kho công ty nationwide. Giờ apply đồng nhất mọi tab.
            //   scopeVisibleTo đã handle case pool_common qua perm lead.view_pool + org scope.
            ->visibleTo($user)
            ->search($this->search)
            // Lọc theo kind của PoolUnit cho các tab team (branch/facility/department).
            ->when($spec['pool_kind'], fn ($q) => $q->whereHas('poolUnit', fn ($pq) => $pq->where('kind', $spec['pool_kind'])))
            ->when($this->tab === 'department' && $this->fOrgUnit, fn ($q) => $q->where('pool_unit_id', $this->fOrgUnit))
            ->orderByDesc('id');
    }

    private function currentPageIds(): array
    {
        return $this->filtered()->paginate($this->perPage)->pluck('id')->all();
    }

    public function toggleAllOnPage(): void
    {
        $pageIds = $this->currentPageIds();
        $allSelected = $pageIds !== [] && count(array_intersect($pageIds, $this->selected)) === count($pageIds);
        $this->selected = $allSelected
            ? array_values(array_diff($this->selected, $pageIds))
            : array_values(array_unique(array_merge($this->selected, $pageIds)));
    }

    /**
     * Chuyển lead về kho đích: 'common' = kho công ty, còn lại = pool_units.id.
     * Chỉ nhận kho trong địa điểm của người bấm; trả false nếu ngoài phạm vi.
     */
    private function moveMany(iterable $leads, string $target): bool
    {
        $user = auth()->user();
        $pool = $target === 'common' ? null : \App\Models\PoolUnit::movableTargetsFor($user)->firstWhere('id', (int) $target);
        if (! $pool && ! ($target === 'common' && $user->coversCompany())) return false;

        $engine = app(DistributionEngine::class);
        foreach ($leads as $lead) {
            abort_unless($this->canDistributeLead($lead), 403);
            $pool ? $engine->moveToTeam($lead, $pool, $user->id) : $engine->recall($lead, Lead::POOL_COMMON, $user->id);
        }

        return true;
    }

    // ---------- Thao tác đơn ----------

    /**
     * Phase 6.20 — Gate chia lead theo cấp pool:
     * - Kho công ty (POOL_COMMON) → cần lead.distribute_to_team (CM cơ sở) hoặc lead.distribute (compat).
     * - Kho team (POOL_TEAM) → cần lead.distribute_to_sale (CM team) hoặc lead.distribute (compat).
     *
     * Ngoại lệ (trực page): user có distribute_to_team NHƯNG không có lead.distribute
     * (không phải CM cơ sở toàn quyền) → chỉ chia được lead CHÍNH MÌNH đã import
     * (imported_by = user). Lead do nguồn khác vào kho chung vẫn chờ CM chia.
     */
    /** Guard UPS: chi nhánh chưa chốt UPS hôm nay → chặn chia. */
    private function upsGuard(): void
    {
        abort_if(
            app(UpsGate::class)->isBlockedFor(auth()->user()),
            423,
            'UPS chưa được chốt — liên hệ bộ phận BO để xác nhận.'
        );
    }

    public function canDistributeLead(Lead $lead): bool
    {
        $user = auth()->user();
        if ($user->hasPermission('lead.distribute')) return true;
        // 2026-09-07: perm mới — chia kho số theo UPS. Cho phép Trực Page cùng chia
        //   với DM/CM khi lead còn trong kho (COMMON/TEAM). Không mở POOL_PERSONAL.
        if ($user->hasPermission('lead.distribute_pool_ups')
            && in_array($lead->pool_level, [Lead::POOL_COMMON, Lead::POOL_TEAM], true)) {
            return true;
        }
        if ($lead->pool_level === Lead::POOL_COMMON) {
            if (! $user->hasPermission('lead.distribute_to_team')) return false;
            return $lead->imported_by === $user->id;
        }
        if ($lead->pool_level === Lead::POOL_TEAM) return $user->hasPermission('lead.distribute_to_sale');
        return false;
    }

    public function autoDistribute(int $leadId): void
    {
        $this->upsGuard();
        $lead = Lead::findOrFail($leadId);
        abort_unless($this->canDistributeLead($lead), 403);
        app(DistributionEngine::class)->distribute($lead);

        $lead->refresh();
        session()->flash('status', $lead->owner_id
            ? "Đã chia {$lead->name} cho {$lead->owner->name}."
            : ($lead->pool_level === Lead::POOL_TEAM
                ? "{$lead->name} đã về kho team {$lead->poolUnit?->name}, chưa có rule/sale nhận tiếp."
                : "Không có rule nào khớp — {$lead->name} vẫn ở kho chung."));
    }

    public function startAssign(int $leadId): void
    {
        $lead = Lead::findOrFail($leadId);
        abort_unless($this->canDistributeLead($lead), 403);
        // #12: lead 'Gọi lại sau' đang khoá 1 ngày → chờ tự về kho, không cho chia lại.
        if ($lead->classification === 'goi_lai_sau' && $lead->recall_at && $lead->recall_at->isFuture()) {
            session()->flash('error', 'Lead "Gọi lại sau" đang khoá cho tele/sale đến ' . $lead->recall_at->format('H:i d/m') . '. Chờ hệ thống tự thu hồi về kho.');
            return;
        }
        $this->assigningLeadId = $leadId;
        $this->poolingLeadId = null;
        $this->assignUserId = '';
    }

    public function confirmAssign(): void
    {
        $this->upsGuard();
        $this->validate(['assignUserId' => 'required|exists:users,id'], [], ['assignUserId' => 'sale nhận']);

        $lead = Lead::findOrFail($this->assigningLeadId);
        abort_unless($this->canDistributeLead($lead), 403);
        $user = User::findOrFail((int) $this->assignUserId);
        app(DistributionEngine::class)->manualAssign($lead, $user, auth()->id());

        // Phase 6.6: nếu người chia có quyền recall, áp mốc thu hồi
        if (auth()->user()->hasPermission('lead.recall')) {
            $this->applyRecallChoice($lead->refresh(), $this->assignRecallMode, $this->assignRecallDays);
        }

        $this->assigningLeadId = null;
        $this->assignRecallMode = 'default';
        $this->assignRecallDays = null;
        session()->flash('status', "Đã chia tay {$lead->name} cho {$user->name}.");
    }

    /** Hạn thu hồi quản lý chọn lúc chia tay. Nguồn tắt thu hồi thì không đặt hạn. */
    private function applyRecallChoice(Lead $lead, string $mode, ?int $days): void
    {
        $policy = $lead->orgUnit ? \App\Services\RecallPolicyResolver::for($lead->orgUnit) : null;
        if ($mode === 'permanent' && ($policy === null || $policy['allow_permanent_assignment'])) {
            $lead->update(['is_permanent_assignment' => true, 'recall_at' => null]);

            return;
        }
        $days = $mode === 'custom' && $days > 0 ? $days : ($policy['recall_after_days'] ?? null);
        if ($days) {
            $lead->update([
                'is_permanent_assignment' => false,
                'recall_at' => Lead::isRecallableSource($lead->source_group) ? now()->addDays($days) : null,
            ]);
        }
    }

    public function startPool(int $leadId): void
    {
        abort_unless($this->canDistributeLead(Lead::findOrFail($leadId)), 403);
        $this->poolingLeadId = $leadId;
        $this->assigningLeadId = null;
        $this->poolOrgId = '';
    }

    public function confirmPool(): void
    {
        $this->upsGuard();
        $lead = Lead::findOrFail($this->poolingLeadId);
        if (! $this->moveMany([$lead], $this->poolOrgId)) {
            $this->addError('poolOrgId', 'Chọn kho để chuyển.');
            return;
        }

        $this->poolingLeadId = null;
        session()->flash('status', "Đã chuyển {$lead->name} về {$lead->refresh()->poolLabel()}.");
    }

    /** Hộp thu hồi (leads.recall-dialog) làm xong. */
    #[On('leads-recalled')]
    public function onRecalled(string $message): void
    {
        session()->flash('status', $message);
    }

    // 2026-08-13: bỏ pullLead ("Kéo về tôi") theo yêu cầu — CM/DM không tự kéo lead
    //   về owner mình, phải chia rõ ràng cho sale.

    // ---------- Thao tác hàng loạt ----------

    /** Lead hợp lệ trong lựa chọn, thuộc đúng tab hiện tại. */
    private function selectedLeads()
    {
        // 2026-08-10 fix: $this->tab là key ('company/branch/...'), còn pool_level DB
        //   là enum ('common/team/personal'). Trước đây where('pool_level', $this->tab)
        //   luôn 0 hit → bulk chia không tác dụng.
        $poolLevel = self::TAB_KINDS[$this->tab]['pool_level'] ?? null;
        if (! $poolLevel) return collect();
        return Lead::whereIn('id', $this->selected)->where('pool_level', $poolLevel)->get();
    }

    public function bulkAssign(): void
    {
        $this->upsGuard();
        $this->validate(['bulkUserId' => 'required|exists:users,id'], [], ['bulkUserId' => 'sale nhận']);

        $user = User::findOrFail((int) $this->bulkUserId);
        $engine = app(DistributionEngine::class);
        $canRecall = auth()->user()->hasPermission('lead.recall');
        $n = 0;
        foreach ($this->selectedLeads() as $lead) {
            abort_unless($this->canDistributeLead($lead), 403);
            $engine->manualAssign($lead, $user, auth()->id());
            // 2026-08-19: áp recall mode cho từng lead — mirror confirmAssign per-lead.
            if ($canRecall) {
                $this->applyRecallChoice($lead->refresh(), $this->bulkRecallMode, $this->bulkRecallDays);
            }
            $n++;
        }
        $this->bulkMode = '';
        $this->selected = [];
        $this->bulkRecallMode = 'default';
        $this->bulkRecallDays = null;
        session()->flash('status', "Đã chia tay {$n} lead cho {$user->name}.");
    }

    /**
     * 2026-08-13 — Chia tự động hàng loạt: dùng DistributionEngine::distribute
     * cho từng lead (rule-based, chia về team hoặc sale theo rule config).
     */
    public function bulkAutoDistribute(): void
    {
        $this->upsGuard();
        $engine = app(DistributionEngine::class);
        $n = 0; $fail = 0;
        foreach ($this->selectedLeads() as $lead) {
            abort_unless($this->canDistributeLead($lead), 403);
            try {
                $engine->distribute($lead);
                $lead->refresh();
                $lead->owner_id ? $n++ : $fail++;
            } catch (\Throwable $e) {
                $fail++;
            }
        }
        $this->bulkMode = '';
        $this->selected = [];
        session()->flash('status', "Chia tự động: {$n} lead đã có sale/kho, {$fail} không chia được (thiếu rule / UPS list rỗng).");
    }

    public function bulkPool(): void
    {
        $this->upsGuard();
        $leads = $this->selectedLeads();
        if (! $this->moveMany($leads, $this->bulkOrgId)) {
            $this->addError('bulkOrgId', 'Chọn kho để chuyển.');
            return;
        }
        $this->bulkMode = '';
        $this->selected = [];
        session()->flash('status', $leads->isEmpty()
            ? 'Không có lead nào được chuyển.'
            : "Đã chuyển {$leads->count()} lead về {$leads->first()->refresh()->poolLabel()}.");
    }

    /**
     * 2026-10-02 — Tập facility_pool_unit_id để lọc UPS list members cho dropdown chia số.
     * - null = union toàn bộ UPS list (lead POOL_COMMON, lead ở branch, hoặc chưa chọn lead).
     * - array = chỉ UPS list của các facility này.
     * Khi assign per-lead → lấy facility của lead đó; khi bulk → gom facility của các lead đã tick.
     */
    private function resolveUpsFacilityScope(): ?array
    {
        $leadIds = [];
        if ($this->assigningLeadId) {
            $leadIds[] = $this->assigningLeadId;
        } elseif ($this->bulkMode === 'assign' && $this->selected) {
            $leadIds = $this->selected;
        }
        if (! $leadIds) return null;

        $leads = Lead::whereIn('id', $leadIds)->get(['id', 'pool_unit_id', 'pool_level']);
        $facilityIds = [];
        foreach ($leads as $lead) {
            if ($lead->pool_level === Lead::POOL_COMMON || ! $lead->pool_unit_id) {
                return null; // có lead common → union toàn bộ
            }
            $fid = $this->leadFacilityPoolUnitId($lead);
            if ($fid === null) return null; // branch level → union toàn bộ
            $facilityIds[$fid] = true;
        }
        return array_keys($facilityIds);
    }

    private function leadFacilityPoolUnitId(Lead $lead): ?int
    {
        $pu = \App\Models\PoolUnit::find($lead->pool_unit_id);
        if (! $pu) return null;
        if ($pu->kind === 'facility') return (int) $pu->id;
        if ($pu->kind === 'department') return (int) $pu->parent_id; // leo lên facility
        return null; // branch (địa điểm) không có facility cụ thể
    }

    public function showDetail(int $leadId): void
    {
        $lead = Lead::findOrFail($leadId);
        abort_unless($this->tab === Lead::POOL_COMMON || $lead->isVisibleTo(auth()->user()), 403);
        $this->detailLeadId = $leadId;
    }

    public function with(): array
    {
        $user = auth()->user();
        $leads = $this->filtered()->paginate($this->perPage);
        $pageIds = $leads->pluck('id')->all();

        return [
            'leads' => $leads,
            'allPageSelected' => $pageIds !== [] && count(array_intersect($pageIds, $this->selected)) === count($pageIds),
            'counts' => collect(self::TAB_KINDS)->map(function ($spec, $key) use ($user) {
                // 2026-08-19: đồng bộ với query filtered() — visibleTo cho mọi tab.
                $q = Lead::where('pool_level', $spec['pool_level'])->visibleTo($user)->search($this->search);
                if ($spec['pool_kind']) $q->whereHas('poolUnit', fn ($pq) => $pq->where('kind', $spec['pool_kind']));
                return $q->count();
            })->all(),
            'visibleTabs' => $this->visibleTabs(),
            'poolTargets' => \App\Models\PoolUnit::movableTargetsFor($user),
            'assignableUsers' => (function () {
                // 2026-10-02: nguồn dropdown chia số = UPS list members của cơ sở lead.
                //   Admin tick ai vào /settings/ups-list thì người đó hiện ở đây — kể cả DM,
                //   CM, Observer… không còn blacklist role / scope visibleOrg nữa.
                //   - Chia 1 lead ở team pool → UPS list của facility của lead đó.
                //   - Chia 1 lead POOL_COMMON hoặc lead ở kho địa điểm (branch) → union UPS list toàn bộ.
                //   - Bulk assign: nếu các lead cùng 1 facility → list của facility đó;
                //     khác facility hoặc có lead common → union toàn bộ.
                $facilityIds = $this->resolveUpsFacilityScope();
                $q = \App\Models\UpsListMember::query();
                if ($facilityIds !== null) {
                    $q->whereIn('facility_pool_unit_id', $facilityIds);
                }
                $userIds = $q->distinct()->pluck('user_id')->all();
                if ($userIds === []) return collect();
                return User::whereIn('id', $userIds)
                    ->where('status', 'active')
                    ->orderBy('name')
                    ->get();
            })(),
            'canDistribute' => $user->hasAnyPermission(['lead.distribute', 'lead.distribute_to_team', 'lead.distribute_to_sale']),
            'canRecall' => $user->hasPermission('lead.recall'),
            'canPull' => $user->hasPermission('lead.pull_pool'),
            'detailLead' => $this->detailLeadId
                ? Lead::with(['owner', 'receiver', 'orgUnit', 'customValues.field'])->find($this->detailLeadId)
                : null,
        ];
    }
};
?>

<div wire:poll.5s>
    <div class="mb-6">
        <h1 class="text-3xl font-bold mb-1">Quản lý Kho Lead tập trung</h1>
        <p class="text-sm text-ink/60">5 cấp kho: Công ty → Địa điểm → Cơ sở → Phòng ban → Cá nhân. Sale cá nhân chỉ thấy kho của mình.</p>
    </div>

    @if (session('status'))
        <p class="mb-4 text-sm text-green-700 bg-green-50 border border-green-200 rounded-md px-4 py-2">{{ session('status') }}</p>
    @endif
    @if (session('error'))
        <p class="mb-4 text-sm text-red-600 bg-red-50 border border-red-200 rounded-md px-4 py-2">{{ session('error') }}</p>
    @endif

    {{-- 2026-08-05: 5 tab kho (Công ty / Chi nhánh / Địa điểm / Cơ sở / Cá nhân). Sale cá nhân chỉ thấy tab Cá nhân. --}}
    <div class="border-b border-gold-200 mb-5 flex gap-1 text-sm font-semibold uppercase tracking-wide flex-wrap m-tabs">
        @foreach ($visibleTabs as $key => $spec)
            <button wire:click="switchTab('{{ $key }}')"
                    class="px-4 py-3 border-b-2 -mb-px {{ $tab === $key ? 'border-gold-600 text-gold-700' : 'border-transparent text-ink/50 hover:text-gold-700' }}">
                {{ $spec['label'] }}
                <span class="ml-1 text-xs bg-gold-100 text-gold-800 px-2 py-0.5 rounded-full">{{ $counts[$key] ?? 0 }}</span>
            </button>
        @endforeach
        <div class="flex-1"></div>
        {{-- Filter phòng ban (kho Cơ sở = department) — chỉ khi tab='department'. --}}
        @if ($tab === 'department')
            <div class="flex flex-wrap items-center gap-2 mb-2">
                <select wire:model.live="fBranchId" class="border border-gold-200 rounded-md px-2.5 py-1.5 text-sm bg-white">
                    <option value="">Tất cả Chi nhánh</option>
                    @foreach (\App\Models\PoolUnit::where('is_active',true)->where('kind','branch')->orderBy('sort')->orderBy('name')->get() as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </select>
                <select wire:model.live="fFacilityId" @disabled(! $fBranchId) class="border border-gold-200 rounded-md px-2.5 py-1.5 text-sm bg-white disabled:bg-slate-100">
                    <option value="">{{ $fBranchId ? 'Tất cả Địa điểm' : '—' }}</option>
                    @foreach (($fBranchId ? \App\Models\PoolUnit::where('is_active',true)->where('kind','facility')->where('parent_id',$fBranchId)->orderBy('sort')->orderBy('name')->get() : []) as $f)
                        <option value="{{ $f->id }}">{{ $f->name }}</option>
                    @endforeach
                </select>
                <select wire:model.live="fDepartmentId" @disabled(! $fFacilityId) class="border border-gold-200 rounded-md px-2.5 py-1.5 text-sm bg-white disabled:bg-slate-100">
                    <option value="">{{ $fFacilityId ? 'Tất cả Cơ sở' : '—' }}</option>
                    @foreach (($fFacilityId ? \App\Models\PoolUnit::where('is_active',true)->where('kind','department')->where('parent_id',$fFacilityId)->orderBy('sort')->orderBy('name')->get() : []) as $d)
                        <option value="{{ $d->id }}">{{ $d->name }}</option>
                    @endforeach
                </select>
            </div>
        @endif
    </div>

    <div class="mb-4">
        <input type="search" wire:model.live.debounce.400ms="search" aria-label="Tìm khách trong kho" placeholder="Tìm tên / SĐT / mã KH / mã booking"
               class="w-full sm:w-96 border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
    </div>

    {{-- Thanh thao tác hàng loạt --}}
    @if ($tab !== 'personal' && $canDistribute && count($selected) > 0)
        <div class="mb-3 bg-gold-50 border border-gold-200 rounded-lg px-4 py-3 flex flex-wrap items-center gap-3">
            <span class="text-sm font-semibold text-gold-800">Đã chọn {{ count($selected) }} lead</span>
            <div class="flex-1"></div>
            @if ($bulkMode === 'assign')
                <select wire:model="bulkUserId" class="border border-gold-200 rounded-md px-2 py-1.5 text-xs bg-white focus:outline-none focus:border-gold-500">
                    <option value="">— chọn sale —</option>
                    @foreach ($assignableUsers as $u)<option value="{{ $u->id }}">{{ $u->name }}</option>@endforeach
                </select>
                @if (auth()->user()->hasPermission('lead.recall'))
                    <select wire:model.live="bulkRecallMode" class="border border-gold-200 rounded-md px-2 py-1.5 text-xs bg-white">
                        <option value="default">Mặc định (theo Quy tắc)</option>
                        <option value="custom">Thu hồi sau X ngày…</option>
                        <option value="permanent">Chia vĩnh viễn</option>
                    </select>
                    <span class="text-[11px] text-ink/50">Nguồn đang tắt thu hồi thì bỏ qua hạn này.</span>
                    @if ($bulkRecallMode === 'custom')
                        <input type="number" min="1" wire:model="bulkRecallDays" placeholder="ngày" class="w-20 border border-gold-200 rounded-md px-2 py-1.5 text-xs">
                    @endif
                @endif
                <button wire:click="bulkAssign" class="text-xs font-semibold bg-gold-600 text-white px-3 py-1.5 rounded-md">OK</button>
                <button wire:click="$set('bulkMode', '')" class="text-xs text-ink/50">Hủy</button>
                @error('bulkUserId')<p class="w-full text-xs text-red-600">{{ $message }}</p>@enderror
            @elseif ($bulkMode === 'pool')
                <select wire:model="bulkOrgId" class="border border-gold-200 rounded-md px-2.5 py-1.5 text-sm bg-white">
                    <option value="">— chọn kho —</option>
                    @include('partials.pool-options')
                </select>
                <button wire:click="bulkPool" class="text-sm font-semibold bg-gold-600 text-white px-4 py-1.5 rounded-md">Xác nhận chuyển kho</button>
                <button wire:click="$set('bulkMode', '')" class="text-sm text-ink/50">Hủy</button>
                @error('bulkOrgId')<p class="w-full text-xs text-red-600">{{ $message }}</p>@enderror
            @else
                <button wire:click="$set('bulkMode', 'assign')" class="text-sm font-semibold text-gold-700 border border-gold-300 hover:bg-white px-4 py-1.5 rounded-md">Chia thủ công hàng loạt</button>
                <button wire:click="$set('bulkMode', 'pool')" class="text-sm font-semibold text-gold-700 border border-gold-300 hover:bg-white px-4 py-1.5 rounded-md">Chia về kho hàng loạt</button>
                {{-- 2026-08-13: chia tự động theo rule engine cho toàn bộ lead đã tick. --}}
                <button wire:click="bulkAutoDistribute" wire:confirm="Chia tự động {{ count($selected) }} lead theo rule engine (rule chia số)?"
                        class="text-sm font-semibold bg-emerald-600 text-white hover:bg-emerald-700 px-4 py-1.5 rounded-md">
                    Chia tự động hàng loạt
                </button>
                <button wire:click="$set('selected', [])" class="text-sm text-ink/50">Bỏ chọn</button>
            @endif
        </div>
    @endif

    <div class="bg-white border border-gold-200 rounded-xl shadow-card overflow-x-auto">
        <table class="w-full text-sm whitespace-nowrap">
            <thead>
                <tr class="text-left text-xs uppercase tracking-wider text-ink/50 bg-gold-50/60">
                    @if ($tab !== 'personal' && $canDistribute)
                        <th class="px-3 py-3 w-10"><input type="checkbox" wire:click="toggleAllOnPage" @checked($allPageSelected) class="rounded border-gold-300 text-gold-600 focus:ring-gold-500 w-4 h-4"></th>
                    @endif
                    <th class="px-3 py-3 font-semibold">Mã KH</th>
                    <th class="px-3 py-3 font-semibold">Tên</th>
                    <th class="px-3 py-3 font-semibold">SĐT</th>
                    <th class="px-3 py-3 font-semibold">Khu vực / Nguồn</th>
                    @if ($tab !== 'common')<th class="px-3 py-3 font-semibold">Team</th>@endif
                    @if ($tab === 'personal')<th class="px-3 py-3 font-semibold">Đang giữ</th>@endif
                    <th class="px-3 py-3 font-semibold">Giờ chia</th>
                    <th class="px-3 py-3 font-semibold text-right md:sticky right-0 z-10 bg-gold-50">Hành động</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gold-100">
                @forelse ($leads as $lead)
                    <tr class="group hover:bg-gold-50">
                        @if ($tab !== 'personal' && $canDistribute)
                            <td class="px-3 py-3">
                                @if ($this->canDistributeLead($lead))
                                    <input type="checkbox" value="{{ $lead->id }}" wire:model.live="selected" class="rounded border-gold-300 text-gold-600 focus:ring-gold-500 w-4 h-4">
                                @endif
                            </td>
                        @endif
                        <td class="px-3 py-3 font-mono text-xs text-gold-700">
                            <a href="{{ route('leads.show', $lead) }}" class="hover:underline">{{ $lead->code ?: '#' . $lead->id }}</a>
                        </td>
                        <td class="px-3 py-3 min-w-[11rem]">
                            <button wire:click="showDetail({{ $lead->id }})" class="font-semibold text-gold-700 hover:underline text-left whitespace-normal">{{ $lead->name }}</button>
                        </td>
                        <td class="px-3 py-3 font-mono">{{ $lead->phoneFor(auth()->user()) }}</td>
                        <td class="px-3 py-3 text-ink/60">{{ $lead->region ?: '—' }}</td>
                        @if ($tab !== 'common')<td class="px-3 py-3 whitespace-normal min-w-[10rem]">{{ $lead->poolUnit?->name ?: '—' }}</td>@endif
                        @if ($tab === 'personal')
                            <td class="px-3 py-3 font-semibold text-gold-700 whitespace-normal min-w-[9rem]">{{ $lead->owner?->name }}</td>
                        @endif
                        <td class="px-3 py-3 text-ink/60 whitespace-nowrap">{{ $lead->assigned_at?->format('H:i d/m/Y') ?: '—' }}
                            @if ($tab === 'personal' && $lead->assigned_at)<span class="block text-xs text-ink/50">{{ $lead->assigned_at->diffForHumans() }}</span>@endif
                        </td>
                        <td class="px-3 py-3 text-right md:sticky right-0 z-10 bg-white group-hover:bg-gold-50">
                            @if ($assigningLeadId === $lead->id)
                                <span class="inline-flex flex-wrap items-center gap-2">
                                    <select wire:model="assignUserId" class="border border-gold-200 rounded-md px-2 py-1.5 text-xs bg-white focus:outline-none focus:border-gold-500">
                                        <option value="">— chọn sale —</option>
                                        @foreach ($assignableUsers as $u)<option value="{{ $u->id }}">{{ $u->name }}</option>@endforeach
                                    </select>
                                    @if (auth()->user()->hasPermission('lead.recall'))
                                        <select wire:model.live="assignRecallMode" class="border border-gold-200 rounded-md px-2 py-1.5 text-xs bg-white">
                                            <option value="default">Mặc định (theo Quy tắc)</option>
                                            <option value="custom">Thu hồi sau X ngày…</option>
                                            <option value="permanent">Chia vĩnh viễn</option>
                                        </select>
                                        @unless (\App\Models\Lead::isRecallableSource($lead->source_group))
                                            <span class="text-[11px] text-ink/50">Nguồn này đang tắt thu hồi.</span>
                                        @endunless
                                        @if ($assignRecallMode === 'custom')
                                            <input type="number" min="1" wire:model="assignRecallDays" placeholder="ngày" class="w-20 border border-gold-200 rounded-md px-2 py-1.5 text-xs">
                                        @endif
                                    @endif
                                    <button wire:click="confirmAssign" class="text-xs font-semibold bg-gold-600 text-white px-3 py-1.5 rounded-md">OK</button>
                                    <button wire:click="$set('assigningLeadId', null)" class="text-xs text-ink/50">Hủy</button>
                                </span>
                                @error('assignUserId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                            @elseif ($poolingLeadId === $lead->id)
                                <span class="inline-flex items-center gap-2">
                                    <select wire:model="poolOrgId" class="border border-gold-200 rounded-md px-2 py-1.5 text-xs bg-white focus:outline-none focus:border-gold-500">
                                        <option value="">— chọn kho —</option>
                                        @include('partials.pool-options')
                                    </select>
                                    <button wire:click="confirmPool" class="text-xs font-semibold bg-gold-600 text-white px-3 py-1.5 rounded-md">OK</button>
                                    <button wire:click="$set('poolingLeadId', null)" class="text-xs text-ink/50">Hủy</button>
                                </span>
                                @error('poolOrgId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                            @else
                                @if ($tab !== 'personal' && $canDistribute && $this->canDistributeLead($lead))
                                    {{-- 2026-08-19: thứ tự đồng bộ với bulk (thanh trên): Thủ công → Về kho → Tự động. --}}
                                    <button wire:click="startAssign({{ $lead->id }})" class="text-xs font-semibold text-ink/60 border border-gold-200 hover:bg-gold-50 px-3 py-1.5 rounded-md">Chia thủ công</button>
                                    <button wire:click="startPool({{ $lead->id }})" class="text-xs font-semibold text-ink/60 border border-gold-200 hover:bg-gold-50 px-3 py-1.5 rounded-md">Chia về kho</button>
                                    <button wire:click="autoDistribute({{ $lead->id }})" class="text-xs font-semibold text-gold-700 border border-gold-300 hover:bg-gold-50 px-3 py-1.5 rounded-md" title="Chạy engine theo rule">Chia tự động</button>
                                @endif
                                {{-- 2026-08-13: bỏ nút "Kéo về tôi" — CM/DM phải chia rõ cho sale, không tự kéo. --}}
                                @php
                                    // #12: lead 'Gọi lại sau' đang trong lock 1 ngày → CM/DM không được thu hồi/chia lại,
                                    // chờ leads:recall tự đưa về kho.
                                    $_goiLaiLocked = $lead->classification === 'goi_lai_sau'
                                        && $lead->recall_at && $lead->recall_at->isFuture();
                                @endphp
                                @if ($tab === 'personal' && $canRecall && ! $_goiLaiLocked)
                                    <button wire:click="$dispatch('open-recall', { ids: [{{ $lead->id }}] })" class="text-xs font-semibold text-red-700 border border-red-200 hover:bg-red-50 px-3 py-1.5 rounded-md">Thu hồi</button>
                                @endif
                                @if ($tab === 'personal' && $canDistribute && ! $_goiLaiLocked)
                                    <button wire:click="startAssign({{ $lead->id }})" class="text-xs font-semibold text-ink/60 border border-gold-200 hover:bg-gold-50 px-3 py-1.5 rounded-md">Chuyển người</button>
                                @endif
                                @if ($_goiLaiLocked)
                                    <span class="text-[10px] text-amber-700 bg-amber-50 border border-amber-200 px-2 py-0.5 rounded" title="Lead 'Gọi lại sau' khoá trong tay tele/sale đến {{ $lead->recall_at->format('d/m H:i') }}">🔒 Khoá đến {{ $lead->recall_at->format('H:i d/m') }}</span>
                                @endif
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-4 py-10 text-center text-ink/40">{{ trim($search) !== '' ? 'Không có khách nào khớp ở kho này. Số trên từng tab cho biết khách đang nằm ở kho nào.' : 'Kho trống.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
        <div class="px-5 py-4 border-t border-gold-100 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2 text-sm text-ink/60">
                <span>Hiển thị</span>
                <select wire:model.live="perPage" class="border border-gold-200 rounded-md px-2 py-1.5 text-sm bg-white focus:outline-none focus:border-gold-500">
                    @foreach ([20, 50, 100, 200] as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach
                </select>
                <span>/ trang</span>
            </div>
            {{ $leads->links() }}
        </div>
    </div>

    {{-- Popup chi tiết khách --}}
    @if ($detailLead)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-ink/40" wire:click="$set('detailLeadId', null)"></div>
            <div class="relative bg-white rounded-xl shadow-xl border border-gold-200 w-full max-w-2xl p-7 max-h-[90vh] overflow-y-auto">
                <div class="flex items-start justify-between gap-3 mb-4">
                    <div>
                        <h3 class="text-xl font-bold">{{ $detailLead->name }}</h3>
                        <p class="text-sm text-ink/50 font-mono">{{ $detailLead->code ?: '#' . $detailLead->id }}</p>
                    </div>
                    <a href="{{ route('leads.show', $detailLead) }}" class="text-sm font-semibold text-gold-700 hover:underline shrink-0">Mở trang đầy đủ →</a>
                </div>
                <table class="w-full text-sm">
                    <tbody class="divide-y divide-gold-100">
                        @php
                            $rows = [
                                'SĐT' => $detailLead->phoneFor(auth()->user()),
                                'Ngày thu thập' => $detailLead->received_date?->format('d/m/Y'),
                                'Khu vực' => $detailLead->region ?: '—',
                                'Camp' => $detailLead->camp ?: '—',
                                'Phân loại' => $detailLead->classificationLabel(),
                                'Kho' => ucfirst($detailLead->pool_level) . ($detailLead->poolUnit ? ' · ' . $detailLead->poolUnit->name : ''),
                                'Người thu thập' => $detailLead->receiver?->name ?? '—',
                                'Người phụ trách' => $detailLead->owner?->name ?? '— (chưa chia)',
                                'Ghi chú' => $detailLead->note ?: '—',
                            ];
                        @endphp
                        @foreach ($rows as $label => $val)
                            <tr>
                                <td class="py-2 pr-4 text-ink/50 w-40 align-top">{{ $label }}</td>
                                <td class="py-2 font-medium">{{ $val }}</td>
                            </tr>
                        @endforeach
                        @foreach ($detailLead->customValues as $cv)
                            @php $cf = $cv->field; @endphp
                            @if ($cf)
                                <tr>
                                    <td class="py-2 pr-4 text-ink/50 align-top">{{ $cf->label }}</td>
                                    <td class="py-2 font-medium">{{ $cf->field_type === 'select' ? $cf->optionLabel((string) $cv->value) : ($cf->field_type === 'tick' ? ((string) $cv->value !== '' ? '✓' : '—') : $cv->value) }}</td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
                <div class="flex justify-end mt-6">
                    <button wire:click="$set('detailLeadId', null)" class="text-sm text-ink/60 px-4 py-2">Đóng</button>
                </div>
            </div>
        </div>
    @endif

    <livewire:leads.recall-dialog key="recall-dialog" />
</div>
