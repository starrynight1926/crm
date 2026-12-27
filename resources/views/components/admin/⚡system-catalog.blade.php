<?php

use App\Models\Assignment;
use App\Models\CustomField;
use App\Models\Facility;
use App\Models\Lead;
use App\Models\OrgUnit;
use App\Models\PoolUnit;
use App\Models\SbService;
use App\Models\User;
use App\Services\SystemCatalogImporter;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    /** Tab đang mở: org | staff | service | lead | field */
    public string $activeTab = 'org';

    /** File Excel người dùng upload để import (transient). */
    public $importFile = null;

    /** Filter Phase cho tab Khách hàng (empty = tất cả). */
    public string $leadPhaseFilter = '';

    /** Report sau khi import: {created, updated, skipped, errors[]} */
    public ?array $importReport = null;

    public const TABS = [
        'org' => 'Cơ cấu tổ chức',
        'facility' => 'Cơ sở',
        'staff' => 'Nhân sự',
        'service' => 'Dịch vụ',
        'lead' => 'Khách hàng',
        'field' => 'Trường thông tin KH',
    ];

    /** Phase 6.28 — id user đang mở panel "Sửa cơ sở" (null = đóng). */
    public ?int $editingFacilitiesUserId = null;

    /** Tạm giữ danh sách facility_id đang tick trong panel. */
    public array $editingFacilityIds = [];

    public function mount(): void
    {
        abort_unless(auth()->user()?->hasPermission('user.manage'), 403);
    }

    public function setTab(string $tab): void
    {
        if (! array_key_exists($tab, self::TABS)) return;
        $this->activeTab = $tab;
        $this->importReport = null;
        $this->importFile = null;
        $this->leadPhaseFilter = '';
        $this->resetErrorBag();
    }

    public function runImport(SystemCatalogImporter $importer): void
    {
        abort_unless(auth()->user()?->hasPermission('user.manage'), 403);

        $this->validate([
            'importFile' => 'required|file|max:10240|mimes:xlsx,xls,csv',
        ], [], ['importFile' => 'file']);

        $path = $this->importFile->getRealPath();
        $ext = $this->importFile->getClientOriginalExtension() ?: 'xlsx';

        try {
            $this->importReport = $importer->import($this->activeTab, $path, $ext);
        } catch (\Throwable $e) {
            $this->importReport = [
                'created' => 0, 'updated' => 0, 'skipped' => 0,
                'errors' => ['Import lỗi: ' . $e->getMessage()],
            ];
        }

        $this->importFile = null;
    }

    /** Rows hiện tại của tab để render bảng (chỉ mở lấy khi tab đang active). */
    public function rowsForActiveTab(): array
    {
        return match ($this->activeTab) {
            'org' => $this->orgRows(),
            'facility' => $this->facilityRows(),
            'staff' => $this->staffRows(),
            'service' => $this->serviceRows(),
            'lead' => $this->leadRows(),
            'field' => $this->fieldRows(),
        };
    }

    /** Phase 6.28 — cột cơ sở + toggle reassign. */
    private function facilityRows(): array
    {
        return Facility::orderBy('parent_id')->orderBy('id')->get()->map(fn ($f) => [
            'id' => $f->id,
            'name' => $f->name,
            'parent_id' => $f->parent_id,
            'active' => (bool) $f->active,
            'booking_co_so_slug' => $f->booking_co_so_slug,
            'allow_lead_reassign' => (bool) $f->allow_lead_reassign,
        ])->all();
    }

    public function toggleAllowReassign(int $facilityId): void
    {
        abort_unless(auth()->user()?->hasPermission('user.manage'), 403);
        $f = Facility::find($facilityId);
        if (! $f) return;
        $f->allow_lead_reassign = ! $f->allow_lead_reassign;
        $f->save();
    }

    private function orgRows(): array
    {
        return OrgUnit::orderBy('depth')->orderBy('position')->limit(500)->get()
            ->map(fn ($o) => [
                'id' => $o->id,
                'code' => $o->code,
                'name' => $o->name,
                'depth' => $o->depth,
                'path' => $o->path,
                'active' => $o->active,
                'allow_lead_without_phone' => (bool) $o->allow_lead_without_phone,
                // Toggle chỉ áp cho cấp chi nhánh HN/ĐN/HCM (code `branch-*`) — Phase 6.27.
                'can_toggle_no_phone' => $o->depth === 1 && str_starts_with((string) $o->code, 'branch-'),
            ])->all();
    }

    /** Phase 6.27 — toggle "Cho phép lead không SĐT" cho 1 chi nhánh (depth=1). */
    public function toggleAllowNoPhone(int $orgUnitId): void
    {
        abort_unless(auth()->user()?->hasPermission('user.manage'), 403);

        $org = OrgUnit::find($orgUnitId);
        if (! $org || $org->depth !== 1 || ! str_starts_with((string) $org->code, 'branch-')) return;

        $org->allow_lead_without_phone = ! $org->allow_lead_without_phone;
        $org->save();
    }

    private function staffRows(): array
    {
        return User::with(['assignments.role', 'assignments.orgUnit', 'facilities'])
            ->orderBy('email')->limit(500)->get()
            ->map(function ($u) {
                $assigns = $u->assignments->map(fn ($a) => ($a->role?->name ?? '?') . ' @ ' . ($a->orgUnit?->name ?? '?'))->implode('; ');
                return [
                    'id' => $u->id,
                    'username' => $u->username,
                    'name' => $u->name,
                    'email' => $u->email,
                    'status' => $u->status,
                    'assignments' => $assigns,
                    'facilities_label' => $u->facilities->pluck('name')->implode(', ') ?: '—',
                ];
            })->all();
    }

    /**
     * 2026-08-05: Đọc từ sb_services (mirror sbooking — nguồn thật, dropdown Phase 4 dùng).
     * sb_services lặp N record cho N cơ sở → distinct theo tên để catalog gọn (1 dòng/mục).
     * Cột "cơ sở" liệt kê danh sách cơ sở có mục này (qua sbooking_co_so_id).
     */
    private function serviceRows(): array
    {
        return SbService::orderBy('la_dich_vu')->orderBy('ten')->limit(1000)->get()
            ->groupBy('ten')
            ->map(function ($group) {
                $first = $group->first();
                return [
                    'ten' => $first->ten,
                    'loai' => $first->la_dich_vu ? '💆 Dịch vụ' : '🩺 Thăm khám',
                    'co_so_ids' => $group->pluck('sbooking_co_so_id')->unique()->sort()->values()->implode(', '),
                    'thoi_gian_phut' => $first->thoi_gian_phut,
                    'gia' => number_format((float) ($first->gia ?? 0), 0, ',', '.'),
                    'active' => $first->active,
                ];
            })->values()->all();
    }

    private function leadRows(): array
    {
        $q = Lead::query()->orderByDesc('id');
        if ($this->leadPhaseFilter !== '') {
            $q->where('phase', (int) $this->leadPhaseFilter);
        }
        return $q->limit(200)->get()
            ->map(fn ($l) => [
                'code' => $l->code,
                'name' => $l->name,
                'phone' => $l->phone,
                'source_group' => $l->source_group,
                'phase' => $l->phase,
                'classification' => $l->classification,
                'received_date' => $l->received_date?->format('Y-m-d'),
            ])->all();
    }

    private function fieldRows(): array
    {
        return CustomField::with('orgUnit')->orderBy('position')->limit(500)->get()
            ->map(fn ($f) => [
                'key' => $f->key,
                'label' => $f->label,
                'field_type' => $f->field_type,
                'org' => $f->orgUnit?->name ?? '(công ty)',
                'required' => $f->required,
                'active' => $f->active,
                // 2026-08-05: list options + label riêng nếu có (chỉ áp cho type select/code kind=select).
                'options' => (function () use ($f) {
                    if (empty($f->options)) return '—';
                    $lines = [];
                    foreach ($f->options as $opt) {
                        $lbl = $f->optionLabel($opt);
                        $lines[] = ($lbl !== '' && $lbl !== $opt) ? "$opt = $lbl" : $opt;
                    }
                    return implode(' | ', $lines);
                })(),
            ])->all();
    }

    public function tabCounts(): array
    {
        return [
            'org' => OrgUnit::count(),
            'facility' => Facility::count(),
            'staff' => User::count(),
            'service' => SbService::distinct('ten')->count('ten'),
            'lead' => Lead::count(),
            'field' => CustomField::count(),
        ];
    }

    /** Phase 6.28 — mở panel sửa cơ sở cho 1 user. */
    public function openEditFacilities(int $userId): void
    {
        abort_unless(auth()->user()?->hasPermission('user.manage'), 403);
        $u = User::find($userId);
        if (! $u) return;
        $this->editingFacilitiesUserId = $userId;
        $this->editingFacilityIds = $u->facilityIds();
    }

    public function cancelEditFacilities(): void
    {
        $this->editingFacilitiesUserId = null;
        $this->editingFacilityIds = [];
    }

    public function saveEditFacilities(): void
    {
        abort_unless(auth()->user()?->hasPermission('user.manage'), 403);
        if ($this->editingFacilitiesUserId === null) return;

        $u = User::find($this->editingFacilitiesUserId);
        if (! $u) return;

        $ids = array_values(array_unique(array_map('intval', $this->editingFacilityIds)));
        $validIds = Facility::whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $sync = [];
        foreach ($validIds as $fid) {
            $sync[$fid] = ['is_primary' => false];
        }
        $u->facilities()->sync($sync);

        \App\Models\AuditLog::record('update_user_facilities', $u, [
            'facility_ids' => $validIds,
        ]);

        $this->editingFacilitiesUserId = null;
        $this->editingFacilityIds = [];
    }

    public function activeFacilitiesList(): array
    {
        return Facility::where('active', true)->orderBy('name')->get()
            ->map(fn ($f) => ['id' => $f->id, 'name' => $f->name])->all();
    }
}; ?>

<div>
    <div class="mb-6 flex items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-gold-700">Danh mục hệ thống</h1>
            <p class="text-sm text-ink/60 mt-1">Xem – Nhập – Xuất dữ liệu core (chỉ Admin hệ thống). Import ghi thẳng vào DB, không qua raw pipeline.</p>
        </div>
    </div>

    {{-- Tabs --}}
    @php $counts = $this->tabCounts(); @endphp
    <div class="flex flex-wrap gap-1 border-b border-slate-200 mb-4 m-tabs">
        @foreach (self::TABS as $key => $label)
            <button type="button" wire:click="setTab('{{ $key }}')"
                    class="px-4 py-2 text-sm font-semibold border-b-2 -mb-px transition {{ $activeTab === $key ? 'border-gold-600 text-gold-700' : 'border-transparent text-ink/60 hover:text-ink/90' }}">
                {{ $label }}
                <span class="ml-1.5 inline-block text-xs bg-slate-100 text-ink/60 px-1.5 py-0.5 rounded">{{ $counts[$key] ?? 0 }}</span>
            </button>
        @endforeach
    </div>

    {{-- Action bar mỗi tab --}}
    <div class="mb-4 flex flex-wrap items-center gap-2 bg-amber-50 border border-amber-200 rounded p-3">
        <span class="text-xs text-ink/70 font-semibold mr-2">📁 {{ self::TABS[$activeTab] }}:</span>

        {{-- Tải mẫu --}}
        <a href="{{ route('admin.catalog.template', ['tab' => $activeTab]) }}"
           class="text-xs bg-white border border-slate-300 hover:border-blue-400 text-blue-700 hover:bg-blue-50 px-3 py-1.5 rounded">
            📄 Tải file mẫu
        </a>

        {{-- Xuất --}}
        <a href="{{ route('admin.catalog.export', ['tab' => $activeTab]) }}"
           class="text-xs bg-white border border-slate-300 hover:border-emerald-400 text-emerald-700 hover:bg-emerald-50 px-3 py-1.5 rounded">
            ⬇ Xuất Excel (tab hiện tại)
        </a>

        {{-- 2026-08-05: export tất cả — 1 xlsx multi-sheet đầy đủ danh mục (tổ chức, nhân sự, vai trò, cơ sở, BS/KTV/phòng/DV sbooking, custom fields, kho lead). --}}
        <a href="{{ route('admin.catalog.export-all') }}"
           class="text-xs bg-emerald-600 hover:bg-emerald-700 text-white font-semibold px-3 py-1.5 rounded">
            📦 Export tất cả (xlsx đầy đủ)
        </a>

        <div class="w-full md:w-auto md:ml-auto flex items-center gap-2" wire:key="upload-{{ $activeTab }}">
            <input type="file" wire:model="importFile" accept=".xlsx,.xls,.csv"
                   class="min-w-0 flex-1 text-xs file:mr-2 file:py-1 file:px-2 file:rounded file:border-0 file:bg-blue-100 file:text-blue-700 hover:file:bg-blue-200">
            <button type="button" wire:click="runImport" wire:loading.attr="disabled" wire:target="runImport,importFile"
                    class="shrink-0 text-xs bg-blue-600 hover:bg-blue-700 disabled:bg-slate-400 text-white font-semibold px-3 py-1.5 rounded">
                ⬆ <span wire:loading.remove wire:target="runImport,importFile">Nhập</span>
                <span wire:loading wire:target="runImport,importFile">Đang nhập…</span>
            </button>
        </div>
    </div>
    @error('importFile') <p class="text-xs text-red-700 mb-2">⚠ {{ $message }}</p> @enderror

    {{-- Import report --}}
    @if ($importReport)
        <div class="mb-4 p-3 rounded border text-sm
                    {{ ($importReport['errors'] ?? []) ? 'bg-amber-50 border-amber-300' : 'bg-emerald-50 border-emerald-300' }}">
            <b class="text-ink/80">Kết quả import:</b>
            <span class="text-emerald-700 ml-2">+ Tạo mới: <b>{{ $importReport['created'] }}</b></span>
            <span class="text-blue-700 ml-2">↻ Cập nhật: <b>{{ $importReport['updated'] }}</b></span>
            <span class="text-slate-600 ml-2">↷ Bỏ qua: <b>{{ $importReport['skipped'] }}</b></span>
            @if (! empty($importReport['errors']))
                <ul class="mt-2 text-xs text-red-700 list-disc pl-5 space-y-0.5 max-h-40 overflow-auto">
                    @foreach ($importReport['errors'] as $err)
                        <li>{{ $err }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    {{-- 2026-08-05: tab "Trường thông tin KH" — list core fields của form Lead 6 phase từ config/lead_form_fields.php --}}
    @if ($activeTab === 'field')
        @php $phases = config('lead_form_fields', []); @endphp
        <div class="mb-6 bg-amber-50 border border-amber-200 rounded p-4">
            <div class="flex items-start justify-between gap-3 mb-3">
                <div>
                    <div class="font-bold text-amber-900">📋 Trường form Lead theo phase (core system fields)</div>
                    <div class="text-xs text-amber-700 mt-0.5">Snapshot từ <code>config/lead_form_fields.php</code>. Sửa form → update file này.</div>
                </div>
                <div class="text-xs text-amber-800 whitespace-nowrap">Tổng {{ collect($phases)->sum(fn ($p) => collect($p['groups'])->sum(fn ($g) => count($g))) }} trường / {{ count($phases) }} phase</div>
            </div>
            @foreach ($phases as $pIdx => $phase)
                <details class="mb-2 bg-white border border-amber-200 rounded" {{ $pIdx === 1 ? 'open' : '' }}>
                    <summary class="cursor-pointer px-3 py-2 font-semibold text-sm text-amber-900 hover:bg-amber-50">
                        {{ $phase['title'] }}
                        <span class="text-xs text-ink/50 font-normal ml-2">— {{ collect($phase['groups'])->sum(fn ($g) => count($g)) }} trường</span>
                    </summary>
                    <div class="p-3 space-y-3">
                        @foreach ($phase['groups'] as $groupName => $fields)
                            <div>
                                <div class="text-xs font-bold text-ink/70 mb-1.5">▸ {{ $groupName }}</div>
                                <table data-no-cards class="w-full text-xs border-collapse">
                                    <thead>
                                        <tr class="bg-slate-100 text-ink/60">
                                            <th class="text-left px-2 py-1 border border-slate-200 w-56">Field</th>
                                            <th class="text-left px-2 py-1 border border-slate-200">Nhãn</th>
                                            <th class="text-left px-2 py-1 border border-slate-200 w-20">Type</th>
                                            <th class="text-center px-2 py-1 border border-slate-200 w-16">Bắt buộc</th>
                                            <th class="text-left px-2 py-1 border border-slate-200">Options / Ghi chú</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($fields as $f)
                                            <tr class="hover:bg-slate-50">
                                                <td class="px-2 py-1 border border-slate-200 font-mono text-[11px] text-secondary">{{ $f['field'] }}</td>
                                                <td class="px-2 py-1 border border-slate-200">{{ $f['label'] }}</td>
                                                <td class="px-2 py-1 border border-slate-200 text-ink/60">{{ $f['type'] }}</td>
                                                <td class="px-2 py-1 border border-slate-200 text-center">{!! $f['required'] === true ? '<span class="text-red-600 font-bold">*</span>' : ($f['required'] === false ? '' : '<span class="text-[10px] text-ink/50">'.$f['required'].'</span>') !!}</td>
                                                <td class="px-2 py-1 border border-slate-200 text-ink/60">
                                                    @if (! empty($f['options']))<span class="font-mono text-[11px]">{{ $f['options'] }}</span>@endif
                                                    @if (! empty($f['options']) && ! empty($f['note']))<br>@endif
                                                    @if (! empty($f['note']))<span class="text-[11px] italic">{{ $f['note'] }}</span>@endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endforeach
                    </div>
                </details>
            @endforeach
        </div>

        <div class="text-xs font-bold text-ink/70 mb-2">📝 Trường tùy biến (CustomField — dynamic, cấu hình per phòng ban)</div>
    @endif

    {{-- Filter Phase (chỉ tab Khách hàng) --}}
    @if ($activeTab === 'lead')
        <div class="mb-3 flex items-center gap-2">
            <label class="text-xs text-ink/60">Lọc theo Phase:</label>
            <select wire:model.live="leadPhaseFilter" class="text-xs border border-slate-300 rounded px-2 py-1">
                <option value="">Tất cả</option>
                @foreach (\App\Models\Lead::CF_PHASE_LABELS as $i => $label)
                    <option value="{{ $i }}">Phase {{ $i }} — {{ $label }}</option>
                @endforeach
            </select>
            <span class="text-xs text-ink/40 ml-auto">(hiển thị 200 record đầu — xuất Excel để lấy đủ)</span>
        </div>
    @endif

    {{-- Bảng data --}}
    @php $rows = $this->rowsForActiveTab(); @endphp
    <div class="bg-white border border-slate-200 rounded overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-slate-50 text-ink/70 text-xs uppercase">
                <tr>
                    @if ($activeTab === 'org')
                        <th class="px-3 py-2 text-left">Code</th>
                        <th class="px-3 py-2 text-left">Tên</th>
                        <th class="px-3 py-2 text-left">Depth</th>
                        <th class="px-3 py-2 text-left">Path</th>
                        <th class="px-3 py-2 text-left">Active</th>
                        <th class="px-3 py-2 text-center" title="Phase 6.27 — cho phép upload lead không có SĐT (chỉ cấp chi nhánh HN/ĐN/HCM)">Cho phép lead ⌀ SĐT</th>
                    @elseif ($activeTab === 'facility')
                        <th class="px-3 py-2 text-left">ID</th>
                        <th class="px-3 py-2 text-left">Tên cơ sở</th>
                        <th class="px-3 py-2 text-left">Slug sbooking</th>
                        <th class="px-3 py-2 text-left">Active</th>
                        <th class="px-3 py-2 text-center" title="Phase 6.28 — cho phép Team Leader của cơ sở đổi người tiếp đón booking chờ duyệt">Cho phép đổi người tiếp đón</th>
                    @elseif ($activeTab === 'staff')
                        <th class="px-3 py-2 text-left">Username</th>
                        <th class="px-3 py-2 text-left">Tên</th>
                        <th class="px-3 py-2 text-left">Email</th>
                        <th class="px-3 py-2 text-left">Status</th>
                        <th class="px-3 py-2 text-left">Assignments</th>
                        <th class="px-3 py-2 text-left" title="Phase 6.28 — cơ sở nhân viên phụ trách">Cơ sở</th>
                    @elseif ($activeTab === 'service')
                        <th class="px-3 py-2 text-left">Tên</th>
                        <th class="px-3 py-2 text-left">Loại</th>
                        <th class="px-3 py-2 text-left">Cơ sở áp dụng</th>
                        <th class="px-3 py-2 text-right">Thời gian (phút)</th>
                        <th class="px-3 py-2 text-right">Giá</th>
                        <th class="px-3 py-2 text-center">Active</th>
                    @elseif ($activeTab === 'lead')
                        <th class="px-3 py-2 text-left">Mã KH</th>
                        <th class="px-3 py-2 text-left">Tên</th>
                        <th class="px-3 py-2 text-left">SĐT</th>
                        <th class="px-3 py-2 text-left">Nguồn</th>
                        <th class="px-3 py-2 text-center">Phase</th>
                        <th class="px-3 py-2 text-left">Trạng thái</th>
                        <th class="px-3 py-2 text-left">Ngày nhận</th>
                    @elseif ($activeTab === 'field')
                        <th class="px-3 py-2 text-left">Key</th>
                        <th class="px-3 py-2 text-left">Label</th>
                        <th class="px-3 py-2 text-left">Loại</th>
                        <th class="px-3 py-2 text-left">Options</th>
                        <th class="px-3 py-2 text-left">Phòng ban</th>
                        <th class="px-3 py-2 text-center">Bắt buộc</th>
                        <th class="px-3 py-2 text-center">Active</th>
                    @endif
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($rows as $r)
                    <tr class="hover:bg-slate-50">
                        @if ($activeTab === 'org')
                            <td class="px-3 py-1.5 font-mono text-xs">{{ $r['code'] }}</td>
                            <td class="px-3 py-1.5">{{ $r['name'] }}</td>
                            <td class="px-3 py-1.5 text-xs text-ink/60">{{ $r['depth'] }}</td>
                            <td class="px-3 py-1.5 font-mono text-xs text-ink/50">{{ $r['path'] }}</td>
                            <td class="px-3 py-1.5">{!! $r['active'] ? '✅' : '⛔' !!}</td>
                            <td class="px-3 py-1.5 text-center">
                                @if ($r['can_toggle_no_phone'])
                                    <button type="button"
                                            wire:click="toggleAllowNoPhone({{ $r['id'] }})"
                                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-xs border {{ $r['allow_lead_without_phone'] ? 'bg-emerald-50 border-emerald-300 text-emerald-700' : 'bg-slate-50 border-slate-300 text-ink/50' }}"
                                            title="Click để {{ $r['allow_lead_without_phone'] ? 'TẮT' : 'BẬT' }}">
                                        {{ $r['allow_lead_without_phone'] ? '✅ Bật' : '⛔ Tắt' }}
                                    </button>
                                @else
                                    <span class="text-ink/20 text-xs">—</span>
                                @endif
                            </td>
                        @elseif ($activeTab === 'facility')
                            <td class="px-3 py-1.5 font-mono text-xs">{{ $r['id'] }}</td>
                            <td class="px-3 py-1.5">{{ $r['name'] }}</td>
                            <td class="px-3 py-1.5 text-xs font-mono">{{ $r['booking_co_so_slug'] ?? '—' }}</td>
                            <td class="px-3 py-1.5">{!! $r['active'] ? '✅' : '⛔' !!}</td>
                            <td class="px-3 py-1.5 text-center">
                                <button type="button"
                                        wire:click="toggleAllowReassign({{ $r['id'] }})"
                                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-xs border {{ $r['allow_lead_reassign'] ? 'bg-emerald-50 border-emerald-300 text-emerald-700' : 'bg-slate-50 border-slate-300 text-ink/50' }}"
                                        title="Click để {{ $r['allow_lead_reassign'] ? 'TẮT' : 'BẬT' }}">
                                    {{ $r['allow_lead_reassign'] ? '✅ Bật' : '⛔ Tắt' }}
                                </button>
                            </td>
                        @elseif ($activeTab === 'staff')
                            <td class="px-3 py-1.5 font-mono text-xs">{{ $r['username'] }}</td>
                            <td class="px-3 py-1.5">{{ $r['name'] }}</td>
                            <td class="px-3 py-1.5 text-xs">{{ $r['email'] }}</td>
                            <td class="px-3 py-1.5 text-xs">{{ $r['status'] }}</td>
                            <td class="px-3 py-1.5 text-xs text-ink/60">{{ $r['assignments'] }}</td>
                            <td class="px-3 py-1.5 text-xs">
                                @if ($editingFacilitiesUserId === $r['id'])
                                    <div class="space-y-1 bg-amber-50 p-2 rounded border border-amber-200">
                                        @foreach ($this->activeFacilitiesList() as $f)
                                            <label class="flex items-center gap-1 text-xs cursor-pointer">
                                                <input type="checkbox" wire:model="editingFacilityIds" value="{{ $f['id'] }}"
                                                       class="rounded border-slate-300">
                                                <span>{{ $f['name'] }}</span>
                                            </label>
                                        @endforeach
                                        <div class="flex gap-1 mt-2">
                                            <button type="button" wire:click="saveEditFacilities"
                                                    class="px-2 py-0.5 rounded bg-emerald-600 text-white text-xs">Lưu</button>
                                            <button type="button" wire:click="cancelEditFacilities"
                                                    class="px-2 py-0.5 rounded bg-slate-200 text-ink text-xs">Huỷ</button>
                                        </div>
                                    </div>
                                @else
                                    <div class="flex items-center gap-2">
                                        <span class="text-ink/70">{{ $r['facilities_label'] }}</span>
                                        <button type="button" wire:click="openEditFacilities({{ $r['id'] }})"
                                                class="px-2 py-0.5 rounded bg-indigo-50 border border-indigo-200 text-indigo-700 text-xs hover:bg-indigo-100">
                                            Sửa
                                        </button>
                                    </div>
                                @endif
                            </td>
                        @elseif ($activeTab === 'service')
                            <td class="px-3 py-1.5">{{ $r['ten'] }}</td>
                            <td class="px-3 py-1.5 text-xs whitespace-nowrap">{{ $r['loai'] }}</td>
                            <td class="px-3 py-1.5 font-mono text-xs">{{ $r['co_so_ids'] }}</td>
                            <td class="px-3 py-1.5 text-xs text-right">{{ $r['thoi_gian_phut'] }}</td>
                            <td class="px-3 py-1.5 text-xs text-right">{{ $r['gia'] }}</td>
                            <td class="px-3 py-1.5 text-center">{!! $r['active'] ? '✅' : '⛔' !!}</td>
                        @elseif ($activeTab === 'lead')
                            <td class="px-3 py-1.5 font-mono text-xs">{{ $r['code'] }}</td>
                            <td class="px-3 py-1.5">{{ $r['name'] }}</td>
                            <td class="px-3 py-1.5 text-xs">{{ $r['phone'] }}</td>
                            <td class="px-3 py-1.5 text-xs uppercase">{{ $r['source_group'] }}</td>
                            <td class="px-3 py-1.5 text-center">{{ $r['phase'] }}</td>
                            <td class="px-3 py-1.5 text-xs">{{ $r['classification'] }}</td>
                            <td class="px-3 py-1.5 text-xs">{{ $r['received_date'] }}</td>
                        @elseif ($activeTab === 'field')
                            <td class="px-3 py-1.5 font-mono text-xs">{{ $r['key'] }}</td>
                            <td class="px-3 py-1.5">{{ $r['label'] }}</td>
                            <td class="px-3 py-1.5 text-xs">{{ $r['field_type'] }}</td>
                            <td class="px-3 py-1.5 text-[11px] text-ink/60 whitespace-normal break-words max-w-md">{{ $r['options'] }}</td>
                            <td class="px-3 py-1.5 text-xs">{{ $r['org'] }}</td>
                            <td class="px-3 py-1.5 text-center">{!! $r['required'] ? '⚠' : '' !!}</td>
                            <td class="px-3 py-1.5 text-center">{!! $r['active'] ? '✅' : '⛔' !!}</td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-3 py-6 text-center text-ink/40 italic">(chưa có dữ liệu)</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
