<?php

use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app')]
#[Title('Lịch sử thao tác')]
class extends Component {
    public Lead $lead;

    public function mount(Lead $lead): void
    {
        abort_unless($lead->isVisibleTo(auth()->user()), 403);
        $this->lead = $lead;
    }

    public function logs()
    {
        return AuditLog::where('entity_type', 'Lead')
            ->where('entity_id', $this->lead->id)
            ->whereIn('action', ['update_lead', 'reassign_lead', 'lead_flow_created', 'view_phone'])
            ->orderByDesc('created_at')
            ->limit(500)
            ->get();
    }

    public function userName(?int $id): string
    {
        if (! $id) return 'Hệ thống';
        return User::whereKey($id)->value('name') ?: ('User #' . $id);
    }
}; ?>

<div class="max-w-5xl mx-auto p-4 space-y-4">
    <div class="flex items-center justify-between">
        <h1 class="text-xl font-bold">Lịch sử thao tác — {{ $lead->name }} ({{ $lead->code }})</h1>
        <a href="{{ route('leads.show', $lead) }}" class="text-sm text-gold-600 hover:underline">← Về lead</a>
    </div>

    <div class="border border-gold-200 rounded-md bg-white overflow-hidden">
        <table class="w-full text-sm">
            <thead class="bg-gold-50 text-left text-xs uppercase text-ink/70">
                <tr>
                    <th class="px-3 py-2 w-40">Thời gian</th>
                    <th class="px-3 py-2 w-40">Người thao tác</th>
                    <th class="px-3 py-2 w-32">Hành động</th>
                    <th class="px-3 py-2">Chi tiết</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gold-100">
                @forelse ($this->logs() as $log)
                    <tr>
                        <td class="px-3 py-2 font-mono text-xs">{{ $log->created_at->format('d/m/Y H:i:s') }}</td>
                        <td class="px-3 py-2">{{ $this->userName($log->user_id) }}</td>
                        <td class="px-3 py-2">
                            @switch($log->action)
                                @case('update_lead') <span class="text-blue-700">Sửa thông tin</span> @break
                                @case('reassign_lead') <span class="text-indigo-700">Đổi phụ trách</span> @break
                                @case('lead_flow_created')
                                    <span class="text-emerald-700">
                                        Tạo luồng {{ $log->meta['flow_no'] ?? '?' }}
                                        @if (! ($log->meta['auto'] ?? false)) (CM thêm) @endif
                                    </span>
                                    @break
                                @case('view_phone') <span class="text-ink/60">Xem SĐT</span> @break
                                @default {{ $log->action }}
                            @endswitch
                        </td>
                        <td class="px-3 py-2 text-xs">
                            @if ($log->action === 'update_lead' && !empty($log->meta['changes']))
                                <ul class="space-y-0.5">
                                    @foreach ($log->meta['changes'] as $field => $diff)
                                        <li>
                                            <b class="text-ink/80">{{ $field }}</b>:
                                            <span class="text-red-600 line-through">{{ \Illuminate\Support\Str::limit((string)($diff['old'] ?? '—'), 60) }}</span>
                                            →
                                            <span class="text-green-700">{{ \Illuminate\Support\Str::limit((string)($diff['new'] ?? '—'), 60) }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @elseif ($log->action === 'reassign_lead')
                                Vai trò: {{ $log->meta['role'] ?? 'owner' }} ·
                                Mới: User #{{ $log->meta['new_owner_id'] ?? '?' }}
                                @if (! empty($log->meta['reason'])) · Lý do: {{ $log->meta['reason'] }} @endif
                            @elseif ($log->action === 'lead_flow_created')
                                @if (! empty($log->meta['tele_user_id']))
                                    Tele: {{ $this->userName($log->meta['tele_user_id']) }}
                                @endif
                                @if (! empty($log->meta['reception_user_id']))
                                    · Tiếp đón: {{ $this->userName($log->meta['reception_user_id']) }}
                                @endif
                                @if (! empty($log->meta['reason']) && $log->meta['reason'] !== 'auto')
                                    · Lý do: {{ $log->meta['reason'] }}
                                @endif
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-3 py-6 text-center text-ink/60 italic">Chưa có log nào.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
