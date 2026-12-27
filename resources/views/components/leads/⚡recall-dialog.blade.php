<?php

use App\Models\Lead;
use App\Models\PoolUnit;
use App\Services\DistributionEngine;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Hộp thu hồi dùng chung cho Kho lead, chi tiết khách và danh sách khách: hỏi thu về kho nào.
 * Mở bằng event `open-recall` {ids}; xong thì bắn `leads-recalled` {message} cho màn cha.
 */
new class extends Component
{
    /** @var list<int> */
    #[Locked]
    public array $ids = [];

    /** pool_units.id, hoặc 'common' = kho công ty */
    public string $target = '';

    #[On('open-recall')]
    public function open(array $ids): void
    {
        abort_unless(auth()->user()->hasPermission('lead.recall'), 403);
        $this->resetErrorBag();
        $this->ids = array_values(array_map('intval', $ids));

        // Chọn sẵn kho hiện tại khi mọi khách cùng một kho và kho đó còn trong phạm vi.
        $current = $this->leads()->pluck('pool_unit_id')->unique();
        $this->target = $current->count() === 1 && $this->targets()->contains('id', $current->first())
            ? (string) $current->first() : '';
    }

    public function close(): void
    {
        $this->reset();
    }

    /** Khách đang có người giữ, trong phạm vi người bấm, không bị khóa "Gọi lại sau". */
    private function leads()
    {
        return Lead::visibleTo(auth()->user())->with('owner')
            ->whereIn('id', $this->ids)->whereNotNull('owner_id')->get()
            ->reject(fn (Lead $l) => $l->classification === 'goi_lai_sau' && $l->recall_at?->isFuture())
            ->values();
    }

    private function targets()
    {
        return PoolUnit::movableTargetsFor(auth()->user());
    }

    public function confirm(DistributionEngine $engine): void
    {
        $user = auth()->user();
        abort_unless($user->hasPermission('lead.recall'), 403);

        $toCommon = $this->target === 'common' && $user->coversCompany();
        $pool = $toCommon ? null : $this->targets()->firstWhere('id', (int) $this->target);
        if (! $toCommon && ! $pool) {
            $this->addError('target', 'Chọn kho muốn thu về.');

            return;
        }

        $leads = $this->leads();
        foreach ($leads as $lead) {
            $engine->recall($lead, $toCommon ? Lead::POOL_COMMON : Lead::POOL_TEAM, $user->id, target: $pool);
        }

        $n = $leads->count();
        $message = $n === 0 ? 'Không có khách nào thu hồi được.'
            : 'Đã thu hồi ' . ($n === 1 ? $leads->first()->name : "{$n} khách") . ' về ' . $leads->first()->refresh()->poolLabel() . '.';
        if ($skipped = count($this->ids) - $n) {
            $message .= " Bỏ qua {$skipped} khách chưa có người giữ hoặc đang khóa \"Gọi lại sau\".";
        }

        $this->close();
        $this->dispatch('leads-recalled', message: $message);
    }

    public function with(): array
    {
        return $this->ids === [] ? [] : [
            'leads' => $this->leads(),
            'targets' => $this->targets(),
            'canCommon' => auth()->user()->coversCompany(),
        ];
    }
};
?>

<div>
    @if ($ids !== [])
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4 whitespace-normal text-left" @keydown.escape.window="$wire.close()">
            <div class="absolute inset-0 bg-ink/40" wire:click="close"></div>
            <div role="dialog" aria-modal="true" aria-label="Thu hồi khách" class="relative bg-white rounded-xl shadow-xl border border-gold-200 w-full max-w-lg max-h-[90vh] flex flex-col">
                <div class="px-6 pt-5 pb-3">
                    <h3 class="text-xl font-bold">
                        {{ match ($leads->count()) { 0 => 'Không thu hồi được', 1 => 'Thu hồi ' . $leads->first()->name, default => "Thu hồi {$leads->count()} khách" } }}
                    </h3>
                    <p class="text-sm text-ink/60 mt-1">
                        @if ($leads->count() === 1)
                            Đang do {{ $leads->first()->owner?->name }} giữ. Chọn kho muốn thu về để chia lại.
                        @elseif ($leads->isEmpty())
                            Khách đã chọn chưa có người giữ hoặc đang khóa "Gọi lại sau".
                        @else
                            Tất cả sẽ về cùng một kho. Chọn kho muốn thu về để chia lại.
                        @endif
                    </p>
                </div>

                @if ($leads->isNotEmpty())
                    <div class="px-6 overflow-y-auto">
                        @foreach ($targets->where('kind', 'branch') as $branch)
                            <fieldset class="mb-4">
                                <legend class="text-sm font-bold text-gold-700 mb-1">{{ $branch->name }}</legend>
                                @foreach ($targets->filter(fn ($t) => str_starts_with($t->path, $branch->path)) as $t)
                                    <label class="flex items-center gap-3 rounded-md px-3 py-2 text-sm cursor-pointer hover:bg-gold-50 {{ ['branch' => '', 'facility' => '', 'department' => 'ml-6'][$t->kind] ?? '' }}">
                                        <input type="radio" wire:model="target" value="{{ $t->id }}" class="text-gold-600 focus:ring-gold-500">
                                        <span>{{ $t->kind === 'branch' ? "Kho địa điểm {$t->name} (chưa thuộc cơ sở nào)" : $t->name }}</span>
                                    </label>
                                @endforeach
                            </fieldset>
                        @endforeach
                        @if ($canCommon)
                            <label class="flex items-center gap-3 rounded-md px-3 py-2 mb-3 text-sm cursor-pointer hover:bg-gold-50">
                                <input type="radio" wire:model="target" value="common" class="text-gold-600 focus:ring-gold-500">
                                <span>Kho công ty</span>
                            </label>
                        @endif
                    </div>
                @endif

                <div class="px-6 py-4 border-t border-gold-100 flex items-center justify-end gap-3">
                    @error('target')<p class="text-sm text-red-600 mr-auto">{{ $message }}</p>@enderror
                    <button type="button" wire:click="close" class="text-sm text-ink/60 px-4 py-2">Hủy</button>
                    @if ($leads->isNotEmpty())
                        <button type="button" wire:click="confirm" wire:loading.attr="disabled" class="text-sm font-semibold bg-gold-600 hover:bg-gold-700 disabled:opacity-60 text-white px-5 py-2 rounded-md">Thu hồi</button>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
