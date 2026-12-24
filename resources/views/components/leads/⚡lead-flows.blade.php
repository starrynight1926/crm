<?php

use App\Models\BookingLog;
use App\Models\Lead;
use App\Models\LeadFlowAssignee;
use App\Models\User;
use App\Services\LeadFlowManager;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app')]
#[Title('Luồng phụ trách')]
class extends Component {
    public Lead $lead;

    public ?int $teleUserId = null;
    public ?int $receptionUserId = null;
    public string $reason = '';

    public function mount(Lead $lead): void
    {
        abort_unless($lead->isVisibleTo(auth()->user()), 403);
        $this->lead = $lead;
    }

    /** Facility nào khách đã khám (có booking_log). */
    public function visitedFacilityIds(): array
    {
        return BookingLog::where('lead_id', $this->lead->id)
            ->whereNotNull('facility_id')
            ->pluck('facility_id')->unique()->values()->all();
    }

    /** Actor có được phép thêm luồng cho lead này không. */
    public function canAddFlow(): bool
    {
        $u = auth()->user();
        if ($u->hasPermission('lead.reassign_any')) return true;
        if (! $u->hasPermission('lead.flow_grant')) return false;

        $cmFacilities = method_exists($u, 'facilityIds') ? $u->facilityIds() : [];
        return ! empty(array_intersect($cmFacilities, $this->visitedFacilityIds()));
    }

    /** Danh sách user cùng cơ sở CM (hoặc tất cả nếu admin). */
    public function candidateUsers(): array
    {
        $u = auth()->user();
        if ($u->hasPermission('lead.reassign_any')) {
            return User::orderBy('name')->get(['id', 'name', 'email'])->map(fn ($x) => [
                'id' => $x->id, 'label' => $x->name . ' · ' . $x->email,
            ])->all();
        }
        $cmFacilities = method_exists($u, 'facilityIds') ? $u->facilityIds() : [];
        if (! $cmFacilities) return [];

        return User::whereHas('facilities', fn ($q) => $q->whereIn('facilities.id', $cmFacilities))
            ->orderBy('name')->get(['id', 'name', 'email'])
            ->map(fn ($x) => ['id' => $x->id, 'label' => $x->name . ' · ' . $x->email])
            ->all();
    }

    public function save(): void
    {
        $this->validate([
            'teleUserId' => 'required|integer|different:receptionUserId',
            'receptionUserId' => 'required|integer',
            'reason' => 'required|string|min:3|max:255',
        ], [], [
            'teleUserId' => 'Sale Tele', 'receptionUserId' => 'Sale Tiếp đón', 'reason' => 'Lý do',
        ]);

        try {
            app(LeadFlowManager::class)->addFlow(
                $this->lead,
                auth()->user(),
                User::findOrFail($this->teleUserId),
                User::findOrFail($this->receptionUserId),
                $this->reason,
            );
            $this->teleUserId = null;
            $this->receptionUserId = null;
            $this->reason = '';
            session()->flash('ok', 'Đã thêm luồng phụ trách.');
        } catch (\Throwable $e) {
            $this->addError('reason', $e->getMessage());
        }
    }
}; ?>

<div class="max-w-4xl mx-auto p-4 space-y-4">
    <div class="flex items-center justify-between">
        <h1 class="text-xl font-bold">Luồng phụ trách — {{ $lead->name }} ({{ $lead->code }})</h1>
        <a href="{{ route('leads.show', $lead) }}" class="text-sm text-gold-600 hover:underline">← Về lead</a>
    </div>

    @if (session('ok'))
        <div class="p-3 bg-green-50 border border-green-300 text-green-800 text-sm rounded">{{ session('ok') }}</div>
    @endif

    {{-- Danh sách luồng --}}
    <div class="space-y-3">
        @forelse ($lead->flows()->with(['assignees.user', 'creator'])->get() as $flow)
            @php
                $byRole = $flow->assignees->groupBy('role');
                $owner = $byRole[LeadFlowAssignee::ROLE_OWNER][0]->user ?? null;
                $tele = $byRole[LeadFlowAssignee::ROLE_TELE][0]->user ?? null;
                $reception = $byRole[LeadFlowAssignee::ROLE_RECEPTION][0]->user ?? null;
            @endphp
            <div class="border border-gold-200 rounded-md p-3 bg-white">
                <div class="flex items-center justify-between mb-2">
                    <div class="font-semibold text-ink/90">
                        Luồng {{ $flow->flow_no }}
                        <span class="text-xs text-ink/60 font-normal">
                            ({{ $flow->created_at->format('d/m/Y') }})
                            @if ($flow->creator)
                                · Thêm bởi {{ $flow->creator->name }}
                            @endif
                        </span>
                    </div>
                </div>
                <div class="grid grid-cols-3 gap-3 text-sm">
                    <div>
                        <div class="text-xs text-ink/50">Sale phụ trách</div>
                        <div class="font-medium">{{ $owner?->name ?? '—' }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-ink/50">Sale Tele</div>
                        <div class="font-medium">{{ $tele?->name ?? '—' }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-ink/50">Sale Tiếp đón</div>
                        <div class="font-medium">{{ $reception?->name ?? '—' }}</div>
                    </div>
                </div>
                @if ($flow->reason && $flow->reason !== 'auto')
                    <div class="mt-2 text-xs text-ink/70 italic">Lý do: {{ $flow->reason }}</div>
                @endif
            </div>
        @empty
            <div class="text-sm text-ink/60 italic">Chưa có luồng phụ trách nào (lead chưa có booking).</div>
        @endforelse
    </div>

    {{-- Form thêm luồng mới --}}
    @if ($this->canAddFlow())
        <div class="border-2 border-dashed border-gold-300 rounded-md p-4 bg-gold-50/30">
            <div class="font-semibold mb-3">+ Thêm luồng mới</div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-medium mb-1">Sale Tele <span class="text-red-500">*</span></label>
                    <select wire:model="teleUserId" class="w-full border border-gold-200 rounded px-2 py-1.5 text-sm">
                        <option value="">— Chọn —</option>
                        @foreach ($this->candidateUsers() as $u)
                            <option value="{{ $u['id'] }}">{{ $u['label'] }}</option>
                        @endforeach
                    </select>
                    @error('teleUserId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="block text-xs font-medium mb-1">Sale Tiếp đón <span class="text-red-500">*</span></label>
                    <select wire:model="receptionUserId" class="w-full border border-gold-200 rounded px-2 py-1.5 text-sm">
                        <option value="">— Chọn —</option>
                        @foreach ($this->candidateUsers() as $u)
                            <option value="{{ $u['id'] }}">{{ $u['label'] }}</option>
                        @endforeach
                    </select>
                    @error('receptionUserId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="mt-3">
                <label class="block text-xs font-medium mb-1">Lý do <span class="text-red-500">*</span></label>
                <textarea wire:model="reason" rows="2" class="w-full border border-gold-200 rounded px-2 py-1.5 text-sm" placeholder="VD: Khách quay lại khám, chia thêm sale tele X và tiếp đón Y"></textarea>
                @error('reason')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            <div class="mt-3 flex justify-end">
                <button wire:click="save" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-gold-600 text-white text-sm font-semibold rounded hover:bg-gold-700">
                    Thêm luồng
                </button>
            </div>
        </div>
    @endif
</div>
