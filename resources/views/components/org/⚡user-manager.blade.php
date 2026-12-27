<?php

use App\Models\Assignment;
use App\Models\Facility;
use App\Models\OrgUnit;
use App\Models\PoolUnit;
use App\Models\Role;
use App\Models\SbUser;
use App\Models\UpsListMember;
use App\Models\User;
use App\Services\BookingAccountSync;
use App\Support\AdminScope;
use App\Support\DefaultPassword;
use App\Support\SbookingCoSoMap;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public string $search = '';

    public string $filterOrgUnit = '';

    public string $filterRole = '';

    public string $viewMode = 'list'; // tree | list

    // ----- Modal user -----
    public bool $showUserModal = false;

    public ?int $editingUserId = null;

    public string $uname = '';

    public string $uemail = '';

    public string $uphone = '';

    public string $upassword = '';

    public string $ujobTitle = '';

    public string $ustatus = User::STATUS_ACTIVE;

    /** @var list<string> facilities.id nhân viên làm việc */
    public array $ufacilities = [];

    /** @var list<string> pool_units.id (cơ sở UPS) mà nhân viên được check-in */
    public array $uups = [];

    // Phần tài khoản Booking trong cùng form.
    public bool $bEnabled = false;

    /** Tài khoản quản trị Booking: chỉ sửa bên Booking. */
    public bool $bIsAdmin = false;

    public string $bCoSoId = '';

    public string $bPhongBanId = '';

    public string $bVaiTroId = '';

    /** @var array{co_so?:list<array>, phong_ban?:list<array>, vai_tro?:list<array>} */
    public array $bOptions = [];

    /** Lý do không dùng được phần Booking (mất kết nối...). */
    public ?string $bError = null;

    // ----- Modal assignment -----
    public bool $showAssignModal = false;

    public ?int $assignUserId = null;

    public string $aRoleId = '';

    public string $aOrgUnitId = '';

    public string $aScope = Assignment::SCOPE_SELF;

    /** @var array<int, bool> org_unit_id => checked (khi scope = custom) */
    public array $aScopeNodes = [];

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedFilterOrgUnit(): void
    {
        $this->resetPage();
    }

    public function updatedFilterRole(): void
    {
        $this->resetPage();
    }

    // ---------- User CRUD ----------

    public function openCreateUser(): void
    {
        $this->resetUserForm();
        $this->loadBookingOptions();
        $this->bEnabled = $this->bError === null;
        $this->showUserModal = true;
    }

    public function openEditUser(int $userId): void
    {
        $user = User::findOrFail($userId);
        $this->resetUserForm();
        $this->editingUserId = $user->id;
        $this->uname = $user->name;
        $this->uemail = $user->email;
        $this->uphone = $user->phone ?? '';
        $this->ujobTitle = $user->job_title ?? '';
        $this->ustatus = $user->status;
        $this->ufacilities = array_map('strval', $user->facilityIds());
        $this->uups = $user->upsListMemberships()->pluck('facility_pool_unit_id')->map(fn ($id) => (string) $id)->all();

        $this->loadBookingOptions();
        if ($user->sbooking_user_id && $this->bError === null) {
            try {
                $account = app(BookingAccountSync::class)->find($user) ?? [];
                $this->bIsAdmin = (bool) ($account['is_admin'] ?? false);
                $this->bEnabled = ! $this->bIsAdmin;
                $this->bCoSoId = (string) ($account['co_so_id'] ?? '');
                $this->bPhongBanId = (string) ($account['phong_ban_id'] ?? '');
                $this->bVaiTroId = (string) ($account['vai_tro_id'] ?? '');
            } catch (RuntimeException $e) {
                $this->bError = $e->getMessage();
            }
        }
        $this->showUserModal = true;
    }

    private function resetUserForm(): void
    {
        $this->reset('editingUserId', 'uname', 'uemail', 'uphone', 'upassword', 'ujobTitle', 'ustatus', 'ufacilities', 'uups',
            'bEnabled', 'bIsAdmin', 'bCoSoId', 'bPhongBanId', 'bVaiTroId', 'bOptions', 'bError');
        $this->resetAssignmentForm();
        $this->resetErrorBag();
    }

    private function loadBookingOptions(): void
    {
        try {
            $this->bOptions = app(BookingAccountSync::class)->options();
        } catch (RuntimeException $e) {
            $this->bError = $e->getMessage();
        }
    }

    /** Chọn đơn vị xong thì điền sẵn cơ sở làm việc và cơ sở bên Booking. */
    public function updatedAOrgUnitId(): void
    {
        $unit = $this->showUserModal ? OrgUnit::find($this->aOrgUnitId) : null;
        $coSoId = $unit ? (SbookingCoSoMap::BRANCH_TO_SB_COSO[DefaultPassword::resolveBranchCode($unit)] ?? null) : null;
        if (! $coSoId) {
            return;
        }
        $this->ufacilities = Facility::where('sbooking_co_so_id', $coSoId)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->bCoSoId = (string) $coSoId;
        $this->bPhongBanId = '';
    }

    public function updatedBCoSoId(): void
    {
        $this->bPhongBanId = '';
    }

    /** Chọn vai trò xong thì gợi ý phạm vi dữ liệu và vai trò Booking theo những người đang giữ cùng vai trò. */
    public function updatedARoleId(): void
    {
        if (! $this->showUserModal || ! $this->aRoleId) {
            return;
        }
        $scope = Assignment::where('role_id', $this->aRoleId)->whereIn('data_scope', [Assignment::SCOPE_SELF, Assignment::SCOPE_TEAM])
            ->pluck('data_scope')->countBy()->sortDesc()->keys()->first();
        $this->aScope = $scope ?? Assignment::SCOPE_SELF;

        $vaiTro = SbUser::whereIn('sbooking_id', User::whereNotNull('sbooking_user_id')
            ->whereHas('assignments', fn ($q) => $q->where('role_id', $this->aRoleId))->select('sbooking_user_id'))
            ->whereNotNull('sbooking_vai_tro_id')->pluck('sbooking_vai_tro_id')->countBy()->sortDesc()->keys()->first();
        $this->bVaiTroId = (string) (collect($this->bOptions['vai_tro'] ?? [])->firstWhere('id', $vaiTro)['id'] ?? '');
    }

    public function saveUser(): void
    {
        $creating = ! $this->editingUserId;
        $data = $this->validate([
            'uname' => 'required|string|max:100',
            'uemail' => ['required', 'email', Rule::unique('users', 'email')->ignore($this->editingUserId)],
            'uphone' => 'nullable|string|max:20',
            'upassword' => $creating ? 'required|string|min:6' : 'nullable|string|min:6',
            'ujobTitle' => 'nullable|string|max:100',
            'ustatus' => 'required|in:active,locked',
            'aRoleId' => $creating ? 'required|exists:roles,id' : 'nullable',
            'aOrgUnitId' => $creating ? 'required|exists:org_units,id' : 'nullable',
            'aScope' => 'required|in:self,team',
            'ufacilities.*' => 'exists:facilities,id',
            'uups.*' => 'exists:pool_units,id',
            'bCoSoId' => $this->bEnabled ? 'required|integer' : 'nullable',
            'bVaiTroId' => $this->bEnabled ? 'required|integer' : 'nullable',
        ], [], [
            'uname' => 'họ tên', 'uemail' => 'email', 'uphone' => 'SĐT', 'upassword' => 'mật khẩu', 'ujobTitle' => 'chức danh',
            'aRoleId' => 'vai trò', 'aOrgUnitId' => 'đơn vị', 'bCoSoId' => 'cơ sở bên Booking', 'bVaiTroId' => 'vai trò bên Booking',
        ]);

        $attributes = [
            'name' => $data['uname'],
            'email' => $data['uemail'],
            'phone' => $data['uphone'] ?: null,
            'job_title' => $data['ujobTitle'] ?: null,
            'status' => $data['ustatus'],
        ];
        if ($data['upassword']) {
            $attributes['password'] = $data['upassword'];
        }

        try {
            // Booking từ chối thì không lưu gì cả: hai bên luôn khớp nhau.
            DB::transaction(function () use ($creating, $attributes) {
                $user = $creating ? User::create($attributes) : User::findOrFail($this->editingUserId);
                if ($creating) {
                    Assignment::create([
                        'user_id' => $user->id, 'role_id' => $this->aRoleId,
                        'org_unit_id' => $this->aOrgUnitId, 'data_scope' => $this->aScope,
                    ]);
                } else {
                    $user->update($attributes);
                }
                $this->saveFacilities($user);
                if (AdminScope::isSuperAdmin()) {
                    $this->saveUpsList($user);
                }
                if ($this->bEnabled && ! $this->bIsAdmin) {
                    app(BookingAccountSync::class)->save($user, [
                        'co_so_id' => (int) $this->bCoSoId,
                        'phong_ban_id' => $this->bPhongBanId ? (int) $this->bPhongBanId : null,
                        'vai_tro_id' => (int) $this->bVaiTroId,
                    ], $this->upassword ?: null);
                }
            });
        } catch (RuntimeException $e) {
            $this->addError('booking', $e->getMessage() . ' Chưa lưu gì bên Data.');
            return;
        }

        $this->showUserModal = false;
        session()->flash('ok', $creating ? "Đã thêm {$attributes['name']}." : "Đã lưu {$attributes['name']}.");
    }

    /** Giữ nguyên cơ sở chính (is_primary) nếu vẫn còn được chọn. */
    private function saveFacilities(User $user): void
    {
        $ids = array_map('intval', $this->ufacilities);
        $primary = $user->facilities()->wherePivot('is_primary', true)->value('facilities.id');
        $primary = in_array((int) $primary, $ids, true) ? (int) $primary : ($ids[0] ?? null);
        $user->facilities()->sync(collect($ids)->mapWithKeys(fn ($id) => [$id => ['is_primary' => $id === $primary]])->all());
    }

    private function saveUpsList(User $user): void
    {
        $ids = array_map('intval', $this->uups);
        UpsListMember::where('user_id', $user->id)->whereNotIn('facility_pool_unit_id', $ids)->delete();
        foreach ($ids as $id) {
            UpsListMember::firstOrCreate(['facility_pool_unit_id' => $id, 'user_id' => $user->id], ['added_by' => auth()->id()]);
        }
    }

    public function toggleLock(int $userId): void
    {
        if ($userId === auth()->id()) {
            session()->flash('error', 'Không thể tự khóa tài khoản của chính mình.');
            return;
        }
        $user = User::findOrFail($userId);
        $user->update(['status' => $user->isLocked() ? User::STATUS_ACTIVE : User::STATUS_LOCKED]);
    }

    // ---------- Assignment ----------

    public function openAssignments(int $userId): void
    {
        $this->assignUserId = $userId;
        $this->resetAssignmentForm();
        $this->resetErrorBag();
        $this->showAssignModal = true;
    }

    /** Từ form nhân viên nhảy sang popup vai trò. */
    public function switchToAssignments(): void
    {
        $this->showUserModal = false;
        $this->openAssignments($this->editingUserId);
    }

    public function resetAssignmentForm(): void
    {
        $this->aRoleId = '';
        $this->aOrgUnitId = '';
        $this->aScope = Assignment::SCOPE_SELF;
        $this->aScopeNodes = [];
    }

    public function addAssignment(): void
    {
        $this->validate([
            'aRoleId' => 'required|exists:roles,id',
            'aOrgUnitId' => 'required|exists:org_units,id',
            'aScope' => 'required|in:self,team,custom',
        ], [], ['aRoleId' => 'vai trò', 'aOrgUnitId' => 'đơn vị', 'aScope' => 'phạm vi dữ liệu']);

        $checkedNodes = array_keys(array_filter($this->aScopeNodes));
        if ($this->aScope === Assignment::SCOPE_CUSTOM && $checkedNodes === []) {
            $this->addError('aScopeNodes', 'Chọn ít nhất một node trên cây tổ chức.');
            return;
        }

        $exists = Assignment::where('user_id', $this->assignUserId)
            ->where('role_id', $this->aRoleId)
            ->where('org_unit_id', $this->aOrgUnitId)
            ->exists();
        if ($exists) {
            $this->addError('aRoleId', 'Nhân viên đã có assignment với vai trò này tại đơn vị này.');
            return;
        }

        $assignment = Assignment::create([
            'user_id' => $this->assignUserId,
            'role_id' => $this->aRoleId,
            'org_unit_id' => $this->aOrgUnitId,
            'data_scope' => $this->aScope,
        ]);

        if ($this->aScope === Assignment::SCOPE_CUSTOM) {
            $assignment->scopeNodes()->sync($checkedNodes);
        }

        $this->resetAssignmentForm();
    }

    public function toggleAssignment(int $assignmentId): void
    {
        $assignment = Assignment::where('user_id', $this->assignUserId)->findOrFail($assignmentId);
        $assignment->update(['active' => ! $assignment->active]);
    }

    public function removeAssignment(int $assignmentId): void
    {
        Assignment::where('user_id', $this->assignUserId)->findOrFail($assignmentId)->delete();
    }

    // ---------- Data ----------

    public function with(): array
    {
        $users = User::query()
            ->with(['assignments' => fn ($q) => $q->with('role', 'orgUnit')])
            ->when($this->search, fn ($q) => $q->where(fn ($qq) => $qq
                ->where('name', 'like', "%{$this->search}%")
                ->orWhere('email', 'like', "%{$this->search}%")))
            ->when($this->filterOrgUnit, function ($q) {
                $subtree = OrgUnit::find($this->filterOrgUnit)?->subtreeIds() ?? [];
                $q->whereHas('assignments', fn ($qq) => $qq->whereIn('org_unit_id', $subtree));
            })
            ->when($this->filterRole, fn ($q) => $q->whereHas('assignments', fn ($qq) => $qq->where('role_id', $this->filterRole)))
            ->orderBy('name')
            ->paginate(30);

        $allOrgUnits = OrgUnit::orderBy('path')->get();
        $allRoles = Role::orderBy('name')->get();

        $orgTree = [];
        if ($this->viewMode === 'tree') {
            $orgTree = $allOrgUnits->load(['children']);
            $allAssignments = \App\Models\Assignment::with(['user', 'role'])
                ->whereHas('user', fn ($q) => $q->where('status', User::STATUS_ACTIVE))
                ->where('active', true)
                ->get()
                ->groupBy('org_unit_id');

            $managersByUnit = \DB::table('org_unit_managers')
                ->join('users', 'users.id', '=', 'org_unit_managers.user_id')
                ->select('org_unit_managers.org_unit_id', 'users.id as user_id', 'users.name as user_name', 'users.job_title')
                ->orderBy('users.name')
                ->get()
                ->groupBy('org_unit_id');

            $orgTree = $allOrgUnits->map(function ($unit) use ($allAssignments, $managersByUnit) {
                $members = ($allAssignments[$unit->id] ?? collect())->map(fn ($a) => [
                    'user_id' => $a->user_id,
                    'user_name' => $a->user->name,
                    'user_email' => $a->user->email,
                    'job_title' => $a->user->job_title,
                    'role' => $a->role->name,
                    'scope' => $a->data_scope,
                    'locked' => $a->user->isLocked(),
                ])->unique('user_id')->values()->all();

                return [
                    'id' => $unit->id,
                    'name' => $unit->name,
                    'depth' => $unit->depth,
                    'parent_id' => $unit->parent_id,
                    'active' => $unit->active,
                    'members' => $members,
                    'managers' => ($managersByUnit[$unit->id] ?? collect())->map(fn ($m) => [
                        'user_id' => $m->user_id,
                        'user_name' => $m->user_name,
                        'job_title' => $m->job_title,
                    ])->values()->all(),
                ];
            })->all();
        }

        $unassigned = [];
        if ($this->viewMode === 'tree') {
            $assignedUserIds = \App\Models\Assignment::where('active', true)->pluck('user_id')->unique();
            $unassigned = User::where('status', User::STATUS_ACTIVE)
                ->whereNotIn('id', $assignedUserIds)
                ->orderBy('name')
                ->get(['id', 'name', 'email']);
        }

        return [
            'users' => $users,
            'allRoles' => $allRoles,
            'allOrgUnits' => $allOrgUnits,
            'editingAssignments' => $this->editingUserId ? Assignment::with('role', 'orgUnit')->where('user_id', $this->editingUserId)->get() : collect(),
            'facilities' => Facility::whereNull('parent_id')->where('active', true)->orderBy('id')->get(['id', 'name']),
            'upsFacilities' => AdminScope::isSuperAdmin()
                ? PoolUnit::where('kind', 'facility')->where('is_active', true)->with('parent')->orderBy('path')->get() : collect(),
            'assignUser' => $this->assignUserId ? User::with(['assignments.role', 'assignments.orgUnit', 'assignments.scopeNodes'])->find($this->assignUserId) : null,
            'orgTree' => $orgTree,
            'unassigned' => $unassigned,
            'stats' => [
                'total' => User::count(),
                'active' => User::where('status', User::STATUS_ACTIVE)->count(),
                'locked' => User::where('status', User::STATUS_LOCKED)->count(),
            ],
        ];
    }
};
?>

<div>
    <div class="flex flex-wrap items-start justify-between gap-4 mb-6">
        <div>
            <h1 class="text-3xl font-bold mb-1">Nhân viên</h1>
            <p class="text-sm text-ink/60">Thêm hoặc sửa một lần cho cả Data và Booking.</p>
        </div>
        <button wire:click="openCreateUser"
                class="bg-gold-600 hover:bg-gold-700 text-white font-semibold px-5 py-2.5 rounded-md text-sm">
            + Thêm nhân viên
        </button>
    </div>

    @if (session('error'))
        <p class="mb-4 text-sm text-red-600 bg-red-50 border border-red-200 rounded-md px-4 py-2">{{ session('error') }}</p>
    @endif

    @if (session('ok'))
        <p class="mb-4 text-sm text-green-800 bg-green-50 border border-green-200 rounded-md px-4 py-2">{{ session('ok') }}</p>
    @endif

    {{-- View mode tabs --}}
    <div class="border-b border-gold-200 mb-5 flex gap-1 text-sm font-semibold uppercase tracking-wide m-tabs">
        <button wire:click="$set('viewMode', 'tree')" class="px-4 py-3 border-b-2 -mb-px {{ $viewMode === 'tree' ? 'border-gold-600 text-gold-700' : 'border-transparent text-ink/50 hover:text-gold-700' }}">Sơ đồ tổ chức</button>
        <button wire:click="$set('viewMode', 'list')" class="px-4 py-3 border-b-2 -mb-px {{ $viewMode === 'list' ? 'border-gold-600 text-gold-700' : 'border-transparent text-ink/50 hover:text-gold-700' }}">Danh sách</button>
    </div>

    @if ($viewMode === 'tree')
        {{-- Tree view --}}
        <div class="bg-white border border-gold-200 rounded-xl shadow-card p-6" x-data="{ collapsed: {} }">
            @php
                $roots = collect($orgTree)->where('parent_id', null);
                $byParent = collect($orgTree)->groupBy('parent_id');
            @endphp

            @foreach ($roots as $root)
                @include('components.org._org-tree-node', ['node' => $root, 'byParent' => $byParent])
            @endforeach

            @if (count($unassigned))
                <div class="mt-6 pt-4 border-t border-gold-100">
                    <h3 class="text-sm font-bold text-ink/50 uppercase tracking-wider mb-3">Chưa gán đơn vị</h3>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($unassigned as $u)
                            <span class="inline-flex items-center gap-2 text-sm bg-gray-50 border border-gray-200 text-gray-600 px-3 py-1.5 rounded-lg">
                                <span class="w-7 h-7 rounded bg-gray-200 text-gray-500 text-xs font-bold flex items-center justify-center">{{ mb_substr($u->name, 0, 1) }}</span>
                                {{ $u->name }}
                            </span>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>
    @else

    <div class="bg-white border border-gold-200 rounded-xl shadow-card">
        {{-- Filter bar --}}
        <div class="px-4 md:px-5 py-4 border-b border-gold-100 grid grid-cols-2 md:flex md:flex-wrap items-center gap-3">
            <select wire:model.live="filterOrgUnit" class="min-w-0 border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                <option value="">Tất cả đơn vị</option>
                @foreach ($allOrgUnits as $unit)
                    <option value="{{ $unit->id }}">{{ str_repeat('— ', $unit->depth) }}{{ $unit->name }}</option>
                @endforeach
            </select>
            <select wire:model.live="filterRole" class="min-w-0 border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                <option value="">Tất cả vai trò</option>
                @foreach ($allRoles as $role)
                    <option value="{{ $role->id }}">{{ $role->name }}</option>
                @endforeach
            </select>
            <div class="hidden md:block flex-1"></div>
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="Tìm kiếm nhân viên..."
                   class="border border-gold-200 rounded-md px-3 py-2 text-sm w-full col-span-2 md:w-64 focus:outline-none focus:border-gold-500">
            @php
                $exportQuery = array_filter([
                    'org_unit' => $filterOrgUnit ?: null,
                    'role'     => $filterRole ?: null,
                    'q'        => $search ?: null,
                ]);
            @endphp
            <a href="{{ route('org.users.export', $exportQuery) }}"
               class="col-span-2 inline-flex items-center justify-center gap-1.5 border border-gold-300 bg-gold-50 hover:bg-gold-100 text-gold-800 rounded-md px-3 py-2 text-sm font-medium">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 10l5 5 5-5M12 15V3"/>
                </svg>
                Xuất dữ liệu
            </a>
        </div>

        {{-- Table --}}
        <div class="overflow-x-auto">
        <table class="w-full text-sm min-w-[640px]">
            <thead>
                <tr class="text-left text-xs uppercase tracking-wider text-ink/50 bg-gold-50/60">
                    <th class="px-5 py-3 font-semibold">Nhân viên</th>
                    <th class="px-5 py-3 font-semibold">Chức danh</th>
                    <th class="px-5 py-3 font-semibold">Vai trò @ Đơn vị</th>
                    <th class="px-5 py-3 font-semibold">Trạng thái</th>
                    <th class="px-5 py-3 font-semibold text-right">Hành động</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gold-100">
                @forelse ($users as $user)
                    <tr class="hover:bg-gold-50/40">
                        <td class="px-5 py-4">
                            <div class="flex items-center gap-3">
                                <span class="w-10 h-10 rounded-md bg-gold-100 text-gold-700 font-bold flex items-center justify-center">{{ $user->initials() }}</span>
                                <div>
                                    <div class="font-semibold">{{ $user->name }}</div>
                                    <div class="text-xs text-ink/50">{{ $user->email }}</div>
                                </div>
                            </div>
                        </td>
                        <td class="px-5 py-4 text-sm text-ink/70">{{ $user->job_title ?: '—' }}</td>
                        <td class="px-5 py-4">
                            <div class="flex flex-wrap gap-1.5">
                                @forelse ($user->assignments as $a)
                                    <span class="inline-flex items-center gap-1 text-xs {{ $a->active ? 'bg-gold-50 border-gold-200 text-gold-800' : 'bg-gray-50 border-gray-200 text-gray-400 line-through' }} border px-2 py-1 rounded">
                                        <strong>{{ $a->role->name }}</strong> @ {{ $a->orgUnit->name }}
                                        <span class="text-[10px] uppercase opacity-60">({{ ['self' => 'bản thân', 'team' => 'team', 'custom' => 'tùy chọn'][$a->data_scope] }})</span>
                                    </span>
                                @empty
                                    <span class="text-xs text-ink/30 italic">Chưa gán vai trò</span>
                                @endforelse
                            </div>
                        </td>
                        <td class="px-5 py-4">
                            @if ($user->isLocked())
                                <span class="inline-flex items-center gap-1.5 text-xs font-medium text-red-700"><span class="w-1.5 h-1.5 rounded-full bg-red-500"></span>Đã khóa</span>
                            @else
                                <span class="inline-flex items-center gap-1.5 text-xs font-medium text-green-700"><span class="w-1.5 h-1.5 rounded-full bg-green-500"></span>Đang làm việc</span>
                            @endif
                        </td>
                        <td class="px-5 py-4 text-right whitespace-nowrap">
                            <button wire:click="openAssignments({{ $user->id }})" class="text-xs font-semibold text-gold-700 border border-gold-300 hover:bg-gold-50 px-3 py-1.5 rounded-md">Phân quyền</button>
                            <button wire:click="openEditUser({{ $user->id }})" class="text-xs font-semibold text-ink/60 border border-gold-200 hover:bg-gold-50 px-3 py-1.5 rounded-md">Sửa</button>
                            <button wire:click="toggleLock({{ $user->id }})" wire:confirm="{{ $user->isLocked() ? 'Mở khóa' : 'Khóa' }} tài khoản {{ $user->name }}?"
                                    class="text-xs font-semibold {{ $user->isLocked() ? 'text-green-700 border-green-200 hover:bg-green-50' : 'text-red-700 border-red-200 hover:bg-red-50' }} border px-3 py-1.5 rounded-md">
                                {{ $user->isLocked() ? 'Mở khóa' : 'Khóa' }}
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-5 py-10 text-center text-ink/40">Không tìm thấy nhân viên nào.</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>

        <div class="px-5 py-4 border-t border-gold-100 flex flex-wrap gap-2 items-center justify-between text-sm text-ink/60">
            <span>Hiển thị {{ $users->count() }} trong tổng số {{ $users->total() }} nhân viên</span>
            {{ $users->links() }}
        </div>
    </div>

    {{-- Stats --}}
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mt-6">
        <div class="bg-white border border-gold-200 rounded-xl shadow-card p-5">
            <div class="text-xs font-semibold uppercase tracking-widest text-ink/50 mb-2">Tổng nhân viên</div>
            <div class="text-3xl font-extrabold">{{ $stats['total'] }}</div>
        </div>
        <div class="bg-white border border-gold-200 rounded-xl shadow-card p-5">
            <div class="text-xs font-semibold uppercase tracking-widest text-ink/50 mb-2">Đang làm việc</div>
            <div class="text-3xl font-extrabold text-green-700">{{ $stats['active'] }}</div>
        </div>
        <div class="bg-white border border-gold-200 rounded-xl shadow-card p-5">
            <div class="text-xs font-semibold uppercase tracking-widest text-ink/50 mb-2">Đã khóa</div>
            <div class="text-3xl font-extrabold text-red-700">{{ $stats['locked'] }}</div>
        </div>
    </div>

    @endif {{-- end viewMode list/tree --}}

    {{-- Form nhân viên: một lần lưu cho Data, UPS list và Booking --}}
    @if ($showUserModal)
        <div class="fixed inset-0 z-50 flex items-start md:items-center justify-center p-4 overflow-y-auto">
            <div class="fixed inset-0 bg-ink/40" wire:click="$set('showUserModal', false)"></div>
            <form wire:submit="saveUser" class="relative bg-white rounded-xl shadow-xl border border-gold-200 w-full max-w-3xl md:max-h-[92vh] flex flex-col">
                <h3 class="text-xl font-bold px-7 py-5 border-b border-gold-100">{{ $editingUserId ? 'Sửa nhân viên' : 'Thêm nhân viên' }}</h3>

                <div class="px-7 py-5 space-y-6 md:overflow-y-auto">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label for="uname" class="block text-sm font-semibold mb-1">Họ tên</label>
                            <input id="uname" type="text" wire:model="uname"  class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                            @error('uname')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="ujobTitle" class="block text-sm font-semibold mb-1">Chức danh</label>
                            <input id="ujobTitle" type="text" wire:model="ujobTitle" placeholder="VD: HC, SHC, Tele" class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                            @error('ujobTitle')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="uemail" class="block text-sm font-semibold mb-1">Email đăng nhập</label>
                            <input id="uemail" type="email" wire:model="uemail"  class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                            @error('uemail')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="uphone" class="block text-sm font-semibold mb-1">Số điện thoại</label>
                            <input id="uphone" type="text" wire:model="uphone"  class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                            @error('uphone')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="upassword" class="block text-sm font-semibold mb-1">{{ $editingUserId ? 'Mật khẩu mới (bỏ trống nếu giữ nguyên)' : 'Mật khẩu' }}</label>
                            <input id="upassword" type="password" wire:model="upassword" autocomplete="new-password" class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                            @error('upassword')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="ustatus" class="block text-sm font-semibold mb-1">Trạng thái</label>
                            <select id="ustatus" wire:model="ustatus" class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                                <option value="active">Đang làm việc</option>
                                <option value="locked">Khóa đăng nhập bên Data</option>
                            </select>
                            @error('ustatus')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                    </div>

                    <fieldset class="border-t border-gold-100 pt-5">
                        <legend class="sr-only">Vai trò bên Data</legend>
                        <h4 class="font-bold text-gold-700 mb-3">Vai trò bên Data</h4>
                        @if ($editingUserId)
                            <div class="flex flex-wrap items-center gap-2 text-sm">
                                @forelse ($editingAssignments as $a)
                                    <span class="border border-gold-200 bg-gold-50 rounded px-2 py-1 {{ $a->active ? '' : 'line-through text-ink/40' }}">{{ $a->role->name }}, {{ $a->orgUnit->name }}</span>
                                @empty
                                    <span class="text-ink/60">Chưa có vai trò nào.</span>
                                @endforelse
                                <button type="button" wire:click="switchToAssignments" class="font-semibold text-gold-700 hover:underline px-1 py-1">Đổi vai trò</button>
                            </div>
                        @else
                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label for="aRoleId" class="block text-sm font-semibold mb-1">Vai trò</label>
                            <select id="aRoleId" wire:model.live="aRoleId" class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                                <option value="">Chọn vai trò</option>
                                @foreach ($allRoles as $role)
                                    <option value="{{ $role->id }}">{{ $role->name }}</option>
                                @endforeach
                            </select>
                            @error('aRoleId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="aOrgUnitId" class="block text-sm font-semibold mb-1">Đơn vị</label>
                            <select id="aOrgUnitId" wire:model.live="aOrgUnitId" class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                                <option value="">Chọn đơn vị</option>
                                @foreach ($allOrgUnits->groupBy(fn ($unit) => explode('/', trim($unit->path, '/'))[1] ?? 0) as $branchId => $units)
                                    <optgroup label="{{ $allOrgUnits->firstWhere('id', $branchId)?->name ?? 'Công ty' }}">
                                        @foreach ($units as $unit)
                                            <option value="{{ $unit->id }}">{{ str_repeat('— ', max(0, $unit->depth - 1)) }}{{ $unit->name }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                            @error('aOrgUnitId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="aScope" class="block text-sm font-semibold mb-1">Xem được khách của</label>
                            <select id="aScope" wire:model="aScope" class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                                <option value="self">Chỉ bản thân</option>
                                <option value="team">Cả đơn vị</option>
                            </select>
                            @error('aScope')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                            </div>
                        @endif
                    </fieldset>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-6 border-t border-gold-100 pt-5">
                        <fieldset>
                            <legend class="font-bold text-gold-700 mb-2">Cơ sở làm việc</legend>
                            @foreach ($facilities as $f)
                                <label class="flex items-start gap-2 text-sm py-1"><input type="checkbox" wire:model="ufacilities" value="{{ $f->id }}" class="mt-0.5 w-4 h-4 shrink-0"> {{ $f->name }}</label>
                            @endforeach
                        </fieldset>
                        @if ($upsFacilities->isNotEmpty())
                            <fieldset>
                                <legend class="font-bold text-gold-700 mb-2">Được check-in UPS list tại</legend>
                                @foreach ($upsFacilities as $f)
                                    <label class="flex items-start gap-2 text-sm py-1"><input type="checkbox" wire:model="uups" value="{{ $f->id }}" class="mt-0.5 w-4 h-4 shrink-0"> {{ $f->parent?->name }}, {{ $f->name }}</label>
                                @endforeach
                            </fieldset>
                        @endif
                    </div>

                    <fieldset class="border-t border-gold-100 pt-5">
                        <legend class="sr-only">Tài khoản Booking</legend>
                        <h4 class="font-bold text-gold-700 mb-2">Tài khoản Booking</h4>
                        @if ($bError)
                            <p class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-md px-3 py-2">{{ $bError }} Vẫn lưu được phần bên Data.</p>
                        @elseif ($bIsAdmin)
                            <p class="text-sm text-ink/60">Người này là quản trị Booking, chỉ sửa được bên Booking.</p>
                        @else
                            <label class="flex items-center gap-2 text-sm mb-3"><input type="checkbox" wire:model.live="bEnabled" class="w-4 h-4"> Dùng Booking, đăng nhập bằng cùng email và mật khẩu</label>
                            @if ($bEnabled)
                                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label for="bCoSoId" class="block text-sm font-semibold mb-1">Cơ sở</label>
                            <select id="bCoSoId" wire:model.live="bCoSoId" class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                                <option value="">Chọn cơ sở</option>
                                @foreach ($bOptions['co_so'] ?? [] as $o)
                                    <option value="{{ $o['id'] }}">{{ $o['ten'] }}</option>
                                @endforeach
                            </select>
                            @error('bCoSoId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="bPhongBanId" class="block text-sm font-semibold mb-1">Phòng ban</label>
                            <select id="bPhongBanId" wire:model="bPhongBanId" class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                                <option value="">Không chọn</option>
                                @foreach (collect($bOptions['phong_ban'] ?? [])->where('co_so_id', (int) $bCoSoId) as $o)
                                    <option value="{{ $o['id'] }}">{{ $o['ten'] }}</option>
                                @endforeach
                            </select>
                            @error('bPhongBanId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="bVaiTroId" class="block text-sm font-semibold mb-1">Vai trò bên Booking</label>
                            <select id="bVaiTroId" wire:model="bVaiTroId" class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                                <option value="">Chọn vai trò</option>
                                @foreach ($bOptions['vai_tro'] ?? [] as $o)
                                    <option value="{{ $o['id'] }}">{{ $o['ten'] }}</option>
                                @endforeach
                            </select>
                            @error('bVaiTroId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                                </div>
                            @endif
                        @endif
                    </fieldset>
                </div>

                <div class="px-7 py-4 border-t border-gold-100">
                    @error('booking')<p class="text-sm text-red-700 bg-red-50 border border-red-200 rounded-md px-3 py-2 mb-3" role="alert">{{ $message }}</p>@enderror
                    <div class="flex justify-end gap-3">
                        <button type="button" wire:click="$set('showUserModal', false)" class="text-sm text-ink/60 px-4 py-2">Hủy</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="saveUser" class="bg-gold-600 hover:bg-gold-700 disabled:opacity-60 text-white font-semibold text-sm px-6 py-2 rounded-md">
                            <span wire:loading.remove wire:target="saveUser">Lưu</span><span wire:loading wire:target="saveUser">Đang lưu…</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    @endif

    {{-- Modal: assignments --}}
    @if ($showAssignModal && $assignUser)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-ink/40" wire:click="$set('showAssignModal', false)"></div>
            <div class="relative bg-white rounded-xl shadow-xl border border-gold-200 w-full max-w-2xl p-7 max-h-[90vh] overflow-y-auto">
                <h3 class="text-xl font-bold mb-1">Phân quyền: {{ $assignUser->name }}</h3>
                <p class="text-sm text-ink/50 mb-5">Mỗi assignment = vai trò + đơn vị + phạm vi dữ liệu. Một người có thể giữ nhiều vai trò ở nhiều đơn vị.</p>

                {{-- Assignment hiện có --}}
                <div class="space-y-2 mb-6">
                    @forelse ($assignUser->assignments as $a)
                        <div class="border {{ $a->active ? 'border-gold-200 bg-gold-50/50' : 'border-gray-200 bg-gray-50 opacity-70' }} rounded-lg px-4 py-3 flex items-center gap-3">
                            <div class="flex-1 text-sm">
                                <strong>{{ $a->role->name }}</strong> @ {{ $a->orgUnit->name }}
                                <span class="text-xs text-ink/50">
                                    · scope: {{ ['self' => 'Chỉ dữ liệu bản thân', 'team' => 'Dữ liệu team (cả node con)', 'custom' => 'Tùy chọn'][$a->data_scope] }}
                                </span>
                                @if ($a->data_scope === 'custom')
                                    <div class="text-xs text-ink/50 mt-1">
                                        Node: {{ $a->scopeNodes->pluck('name')->join(', ') ?: '—' }}
                                    </div>
                                @endif
                            </div>
                            <button wire:click="toggleAssignment({{ $a->id }})" class="text-xs font-semibold {{ $a->active ? 'text-ink/50' : 'text-green-700' }} border border-gold-200 px-3 py-1.5 rounded-md hover:bg-gold-50">
                                {{ $a->active ? 'Tạm ngưng' : 'Kích hoạt' }}
                            </button>
                            <button wire:click="removeAssignment({{ $a->id }})" wire:confirm="Gỡ assignment này?" class="text-xs font-semibold text-red-700 border border-red-200 px-3 py-1.5 rounded-md hover:bg-red-50">Gỡ</button>
                        </div>
                    @empty
                        <p class="text-sm text-ink/40 italic">Chưa có assignment nào.</p>
                    @endforelse
                </div>

                {{-- Thêm assignment --}}
                <div class="border-t border-gold-100 pt-5">
                    <h4 class="font-bold mb-3">Thêm assignment</h4>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mb-3">
                        <div>
                            <label class="block text-xs font-semibold uppercase tracking-widest text-ink/60 mb-1.5">Vai trò</label>
                            <select wire:model="aRoleId" class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                                <option value="">— chọn —</option>
                                @foreach ($allRoles as $role)
                                    <option value="{{ $role->id }}">{{ $role->name }}</option>
                                @endforeach
                            </select>
                            @error('aRoleId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label class="block text-xs font-semibold uppercase tracking-widest text-ink/60 mb-1.5">Đơn vị</label>
                            <select wire:model="aOrgUnitId" class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                                <option value="">— chọn —</option>
                                @foreach ($allOrgUnits as $unit)
                                    <option value="{{ $unit->id }}">{{ str_repeat('— ', $unit->depth) }}{{ $unit->name }}</option>
                                @endforeach
                            </select>
                            @error('aOrgUnitId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label class="block text-xs font-semibold uppercase tracking-widest text-ink/60 mb-1.5">Phạm vi dữ liệu</label>
                            <select wire:model.live="aScope" class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white focus:outline-none focus:border-gold-500">
                                <option value="self">Chỉ dữ liệu bản thân</option>
                                <option value="team">Dữ liệu team (cả node con)</option>
                                <option value="custom">Chọn phòng ban cụ thể</option>
                            </select>
                        </div>
                    </div>

                    @if ($aScope === 'custom')
                        <div class="border border-gold-200 rounded-lg p-4 mb-3 max-h-56 overflow-y-auto">
                            <p class="text-xs text-ink/50 mb-2">Tích node nào thì thấy dữ liệu node đó <strong>và toàn bộ node con</strong>:</p>
                            @foreach ($allOrgUnits as $unit)
                                <label class="flex items-center gap-2.5 text-sm py-1 cursor-pointer" style="padding-left: {{ $unit->depth * 24 }}px">
                                    <input type="checkbox" wire:model="aScopeNodes.{{ $unit->id }}"
                                           class="rounded border-gold-300 text-gold-600 focus:ring-gold-500 w-4 h-4">
                                    {{ $unit->name }}
                                </label>
                            @endforeach
                        </div>
                        @error('aScopeNodes')<p class="text-xs text-red-600 mb-2">{{ $message }}</p>@enderror
                    @endif

                </div>

                <div class="flex justify-end items-center gap-3 mt-6 pt-5 border-t border-gold-100">
                    <button wire:click="$set('showAssignModal', false)" class="text-sm font-semibold text-ink/60 border border-gold-200 px-5 py-2 rounded-md hover:bg-gold-50">Đóng</button>
                    <button wire:click="addAssignment" class="bg-gold-600 hover:bg-gold-700 text-white font-semibold text-sm px-6 py-2 rounded-md">Lưu phân quyền</button>
                </div>
            </div>
        </div>
    @endif
</div>
