<?php

use App\Models\Facility;
use App\Models\Lead;
use App\Models\User;
use App\Services\LeadReassigner;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app')]
#[Title('Đổi người tiếp đón')]
class extends Component {
    public Lead $lead;

    /** 'owner' | 'creator' | 'consultant' */
    public string $role = 'owner';

    public ?int $newOwnerId = null;

    public string $reason = '';

    public function mount(Lead $lead): void
    {
        $viewer = auth()->user();
        abort_unless(
            $viewer->hasPermission('lead.reassign_any') || $viewer->hasPermission('lead.reassign_facility'),
            403,
            'Bạn không có quyền đổi người tiếp đón.'
        );
        $this->lead = $lead;

        // Default role phụ thuộc quyền.
        if (! $viewer->hasPermission('lead.reassign_any')) {
            $this->role = LeadReassigner::ROLE_OWNER;
        }
    }

    /** Admin chọn được 3 vai trò; TL chỉ owner. */
    public function roleOptions(): array
    {
        if (auth()->user()->hasPermission('lead.reassign_any')) {
            return [
                LeadReassigner::ROLE_OWNER      => 'Sale phụ trách (owner)',
                LeadReassigner::ROLE_CREATOR    => 'Sale tạo (creator)',
                LeadReassigner::ROLE_CONSULTANT => 'Sale tư vấn (CV1)',
            ];
        }
        return [LeadReassigner::ROLE_OWNER => 'Sale phụ trách (owner)'];
    }

    /**
     * Admin thấy toàn bộ user active; TL chỉ thấy user cùng facility của lead,
     * trừ owner hiện tại.
     */
    public function candidateUsers(): array
    {
        $viewer = auth()->user();
        $q = User::query()->where('status', User::STATUS_ACTIVE);

        if (! $viewer->hasPermission('lead.reassign_any')) {
            $facilityId = $this->lead->facility_id;
            if (! $facilityId) return [];
            $q->whereHas('facilities', fn ($qq) => $qq->where('facilities.id', $facilityId));
        }

        $excludeId = match ($this->role) {
            LeadReassigner::ROLE_OWNER      => $this->lead->owner_id,
            LeadReassigner::ROLE_CREATOR    => $this->lead->imported_by,
            LeadReassigner::ROLE_CONSULTANT => $this->lead->consultant_1_id,
        };
        if ($excludeId) $q->where('id', '!=', $excludeId);

        return $q->orderBy('name')->get(['id', 'name', 'email'])
            ->map(fn ($u) => ['id' => $u->id, 'label' => $u->name . ' <' . $u->email . '>'])->all();
    }

    public function currentUserLabel(): string
    {
        $uid = match ($this->role) {
            LeadReassigner::ROLE_OWNER      => $this->lead->owner_id,
            LeadReassigner::ROLE_CREATOR    => $this->lead->imported_by,
            LeadReassigner::ROLE_CONSULTANT => $this->lead->consultant_1_id,
        };
        if (! $uid) return '— (chưa gán)';
        $u = User::find($uid);
        return $u ? $u->name . ' <' . $u->email . '>' : '#' . $uid;
    }

    public function submit(LeadReassigner $svc): void
    {
        $this->validate([
            'role'       => 'required|in:' . implode(',', array_keys($this->roleOptions())),
            'newOwnerId' => 'required|integer|exists:users,id',
            'reason'     => 'required|string|min:3|max:500',
        ], [], [
            'newOwnerId' => 'sale mới',
            'reason'     => 'lý do',
        ]);

        try {
            $svc->reassign(
                lead: $this->lead->fresh(),
                newOwner: User::findOrFail($this->newOwnerId),
                actor: auth()->user(),
                reason: $this->reason,
                role: $this->role,
                channel: LeadReassigner::CHANNEL_CRM,
            );
        } catch (\DomainException $e) {
            $this->addError('newOwnerId', $e->getMessage());
            return;
        }

        session()->flash('status', 'Đổi người tiếp đón thành công.');
        $this->redirectRoute('leads.edit', ['lead' => $this->lead->id], navigate: false);
    }

    public function updatedRole(): void
    {
        $this->newOwnerId = null;
    }
}; ?>

<div class="max-w-2xl mx-auto px-6 py-8">
    <div class="mb-6">
        <h1 class="text-3xl font-bold mb-1">Đổi người tiếp đón</h1>
        <p class="text-sm text-ink/60">
            Lead <span class="font-mono text-gold-700">{{ $lead->code }}</span> — {{ $lead->name }}
            @if ($lead->facility) · Cơ sở: <strong>{{ $lead->facility->name }}</strong> @endif
            @if ($lead->booking_status) · Booking: <strong>{{ $lead->booking_status }}</strong> @endif
        </p>
    </div>

    @if (session('status'))
        <div class="mb-4 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-md px-4 py-2 text-sm">{{ session('status') }}</div>
    @endif

    <form wire:submit="submit" class="bg-white border border-gold-200 rounded-xl shadow-card p-6 space-y-4">
        <div>
            <label class="block text-xs font-semibold uppercase text-ink/60 mb-1">Vai trò đổi</label>
            <select wire:model.live="role" class="w-full border border-slate-300 rounded-md px-3 py-2 text-sm">
                @foreach ($this->roleOptions() as $k => $lbl)
                    <option value="{{ $k }}">{{ $lbl }}</option>
                @endforeach
            </select>
        </div>

        <div class="bg-slate-50 border border-slate-200 rounded-md px-3 py-2 text-xs">
            Hiện tại: <span class="font-semibold">{{ $this->currentUserLabel() }}</span>
        </div>

        <div>
            <label class="block text-xs font-semibold uppercase text-ink/60 mb-1">Sale mới <span class="text-red-600">*</span></label>
            <select wire:model="newOwnerId" class="w-full border border-slate-300 rounded-md px-3 py-2 text-sm">
                <option value="">— Chọn sale —</option>
                @foreach ($this->candidateUsers() as $u)
                    <option value="{{ $u['id'] }}">{{ $u['label'] }}</option>
                @endforeach
            </select>
            @error('newOwnerId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
        </div>

        <div>
            <label class="block text-xs font-semibold uppercase text-ink/60 mb-1">Lý do <span class="text-red-600">*</span></label>
            <textarea wire:model="reason" rows="3" placeholder="VD: Sale A bận ca sáng, bàn giao Sale B tiếp đón khách."
                      class="w-full border border-slate-300 rounded-md px-3 py-2 text-sm"></textarea>
            @error('reason')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
        </div>

        <div class="flex gap-2 pt-2">
            <button type="submit" class="px-4 py-2 rounded-md bg-emerald-600 text-white text-sm font-semibold">
                Xác nhận đổi
            </button>
            <a href="{{ route('leads.edit', $lead) }}" class="px-4 py-2 rounded-md bg-slate-200 text-ink text-sm">Hủy</a>
        </div>

        <p class="text-[11px] text-ink/50 mt-2 border-t border-slate-100 pt-2">
            Team Leader: chỉ đổi Sale phụ trách, cùng cơ sở lead, khi booking ở trạng thái <em>chờ duyệt</em> và cơ sở bật toggle.<br>
            Admin hệ thống: đổi được cả 3 vai trò, không giới hạn cơ sở/trạng thái. Sale cũ giữ nguyên vị trí vòng UPS; sale mới nhận hộ không tăng counter.
        </p>
    </form>
</div>
