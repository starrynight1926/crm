<?php

use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SourceFlow;
use App\Services\SourceRecall;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;

/** Sơ đồ 5 khâu của từng nguồn khách: bấm vào khâu nào sửa khâu đó. */
new class extends Component
{
    public const STEPS = ['nhap', 'chia', 'goi', 'lich', 'don', 'thuhoi'];

    public const UNITS = ['phut' => 1, 'gio' => 60, 'ngay' => 1440];

    #[Url(as: 'nguon')]
    public string $source = Lead::SOURCE_MKT;

    #[Url(as: 'khau')]
    public string $step = 'nhap';

    public string $mode = '';

    public string $firstTeam = '';

    public bool $oneSave = false;

    public bool $needCall = true;

    public bool $recallOn = false;

    /** @var array<string, array{on: bool, value: int|string|null, unit: string}> */
    public array $recall = [];

    /** @var string[] id vai trò được nhập nguồn này */
    public array $roles = [];

    public function mount(): void
    {
        if (! isset(Lead::SOURCE_GROUPS[$this->source])) {
            $this->source = Lead::SOURCE_MKT;
        }
        $this->openStep($this->step);
        $this->fillForm();
    }

    public function pick(string $source): void
    {
        abort_unless(isset(Lead::SOURCE_GROUPS[$source]), 422);
        $this->source = $source;
        $this->fillForm();
    }

    public function openStep(string $step): void
    {
        $this->step = in_array($step, self::STEPS, true) ? $step : 'nhap';
    }

    public function fillForm(): void
    {
        $flow = SourceFlow::for($this->source);
        $this->mode = $flow->distribute_mode;
        $this->firstTeam = $flow->first_team;
        $this->oneSave = $flow->one_save;
        $this->needCall = $flow->need_call;
        $this->recallOn = $flow->recall_enabled;
        foreach (array_keys(SourceFlow::RECALL_STEPS) as $col) {
            [$value, $unit] = $flow->$col ? SourceFlow::splitMinutes($flow->$col) : [1, 'ngay'];
            $this->recall[$col] = ['on' => (bool) $flow->$col, 'value' => $value, 'unit' => $unit];
        }
        $this->roles = $this->savedRoles();
        $this->resetErrorBag();
    }

    public function save(): void
    {
        abort_unless(auth()->user()->hasPermission('rule.manage'), 403);
        $this->validate([
            'mode' => 'required|in:' . implode(',', array_keys(SourceFlow::MODES)),
            'firstTeam' => 'required|in:' . Lead::PHASE_BOOKING . ',' . Lead::PHASE_SALE,
            'recall.*.unit' => 'required|in:' . implode(',', array_keys(self::UNITS)),
            'recall.*.value' => 'required_if:recall.*.on,true|nullable|integer|min:1|max:1000',
        ], [
            'recall.*.value.*' => 'Nhập số từ 1 đến 1000.',
        ]);
        if ($this->recallOn && ! collect($this->recall)->contains('on', true)) {
            $this->step = 'thuhoi';
            $this->addError('recallOn', 'Bật thu hồi thì phải chọn ít nhất một mốc thời gian.');

            return;
        }

        DB::transaction(function () {
            $flow = SourceFlow::firstOrNew(['source_group' => $this->source]);
            $flow->fill($this->draft()->only($this->columns()) + ['updated_by' => auth()->id()]);
            $changes = [];
            foreach (array_keys($flow->getDirty()) as $col) {
                if ($col !== 'updated_by') {
                    $changes[$col] = ['old' => $flow->getOriginal($col), 'new' => $flow->$col];
                }
            }
            $flow->save();

            if ($this->canEditRoles() && $this->sorted($this->roles) !== $this->sorted($this->savedRoles())) {
                $changes['roles'] = ['old' => $this->savedRoles(), 'new' => $this->roles];
                DB::table('permission_role')->where('permission_id', $this->permissionId())->delete();
                DB::table('permission_role')->insert(Role::whereIn('id', $this->roles)->pluck('id')
                    ->map(fn ($id) => ['role_id' => $id, 'permission_id' => $this->permissionId()])->all());
            }
            if ($changes) {
                AuditLog::record('update_source_flow', $flow, ['source' => $this->source, 'changes' => $changes]);
            }
        });

        $this->fillForm();
        session()->flash('status', 'Đã lưu luồng ' . Lead::SOURCE_GROUPS[$this->source] . '.');
    }

    /** Luật đang chỉnh trên màn hình, chưa lưu. */
    private function draft(): SourceFlow
    {
        $ups = $this->mode === SourceFlow::MODE_UPS;
        $flow = new SourceFlow([
            'source_group' => $this->source,
            'distribute_mode' => $this->mode,
            // UPS list chia cho người trực gọi điện nên khách luôn vào đội Tele trước.
            'first_team' => $ups ? Lead::PHASE_BOOKING : $this->firstTeam,
            'one_save' => $this->oneSave,
            'need_call' => $this->needCall,
            'recall_enabled' => $this->recallOn,
        ]);
        foreach ($this->recall as $col => $r) {
            if (array_key_exists($col, SourceFlow::RECALL_STEPS)) {
                $minutes = (int) $r['value'] * (self::UNITS[$r['unit']] ?? 1);
                $flow->$col = $r['on'] && $minutes > 0 ? $minutes : null;
            }
        }

        return $flow;
    }

    private function columns(): array
    {
        return ['distribute_mode', 'first_team', 'one_save', 'need_call', 'recall_enabled', ...array_keys(SourceFlow::RECALL_STEPS)];
    }

    private function permissionId(): int
    {
        return Permission::where('key', Lead::SOURCE_PERMISSIONS[$this->source])->valueOrFail('id');
    }

    /** @return string[] */
    private function savedRoles(): array
    {
        return Role::whereHas('permissions', fn ($q) => $q->where('key', Lead::SOURCE_PERMISSIONS[$this->source]))
            ->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    private function sorted(array $ids): array
    {
        $ids = array_map('intval', $ids);
        sort($ids);

        return $ids;
    }

    private function canEditRoles(): bool
    {
        return auth()->user()->hasPermission('role.manage');
    }

    public function with(): array
    {
        $draft = $this->draft();
        $saved = SourceFlow::for($this->source);
        $allRoles = Role::with('permissions:id,key')->orderBy('name')->get();
        $everySource = $allRoles->filter(fn ($r) => $r->permissions->contains('key', 'lead.source_all'))->pluck('id')->all();

        return [
            'flow' => $draft,
            'dirty' => $draft->only($this->columns()) != $saved->only($this->columns())
                || $this->sorted($this->roles) !== $this->sorted($this->savedRoles()),
            'allRoles' => $allRoles,
            'everySource' => $everySource,
            'roleNames' => $allRoles->filter(fn ($r) => in_array((string) $r->id, $this->roles) || in_array($r->id, $everySource))->pluck('name')->all(),
            'canEditRoles' => $this->canEditRoles(),
            'dueNow' => $this->step === 'thuhoi' ? count(app(SourceRecall::class)->due($draft)) : 0,
        ];
    }
}; ?>

@php
    $ups = $flow->distribute_mode === \App\Models\SourceFlow::MODE_UPS;
    $self = $flow->distribute_mode === \App\Models\SourceFlow::MODE_SELF;
    $team = $flow->first_team === \App\Models\Lead::PHASE_BOOKING ? 'Tele' : 'Sale';
    $sourceName = \App\Models\Lead::SOURCE_GROUPS[$source];
    $label = fn ($minutes) => \App\Models\SourceFlow::minutesLabel($minutes);
    $marks = collect(\App\Models\SourceFlow::RECALL_STEPS)->filter(fn ($t, $col) => $flow->$col);
    $steps = [
        'nhap' => ['Nhập khách', $roleNames ? implode(', ', array_slice($roleNames, 0, 3)) . (count($roleNames) > 3 ? ' và ' . (count($roleNames) - 3) . ' vai trò khác' : '') : 'Chưa vai trò nào được nhập'],
        'chia' => ['Chia khách', \App\Models\SourceFlow::MODES[$flow->distribute_mode] . ($self ? '' : ", vào đội {$team}")],
        'goi' => ['Gọi điện', $flow->need_call ? 'Phải gọi thành công mới được đặt lịch' : 'Không bắt gọi trước'],
        'lich' => ['Đặt lịch', $flow->one_save ? 'Đặt luôn trong một lần nhập' : 'Người giữ khách đặt sau khi gọi'],
        'don' => ['Tiếp đón', $self ? 'Người giữ khách tự đón' : 'Người đến lượt trong UPS list'],
    ];
@endphp

<div class="max-w-6xl mx-auto px-4 sm:px-6 py-8">
    <div class="mb-6">
        <a href="{{ route('settings.index') }}" class="text-sm text-gold-700 hover:underline">← Thiết lập</a>
        <h1 class="text-2xl sm:text-3xl font-bold mt-2 mb-1">Sơ đồ luồng theo nguồn</h1>
        <p class="text-sm text-ink/60">Chọn nguồn, rồi bấm vào khâu cần sửa.</p>
    </div>

    @if (session('status'))
        <div class="mb-4 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-md px-4 py-2 text-sm" role="status">{{ session('status') }}</div>
    @endif

    <div class="flex flex-wrap gap-2 mb-6" role="group" aria-label="Nguồn khách">
        @foreach (\App\Models\Lead::SOURCE_GROUPS as $key => $name)
            <button type="button" wire:key="src-{{ $key }}" wire:click="pick('{{ $key }}')" aria-pressed="{{ $source === $key ? 'true' : 'false' }}"
                @if ($dirty && $source !== $key) wire:confirm="Nguồn {{ $sourceName }} đang sửa dở chưa lưu. Bỏ thay đổi?" @endif
                class="px-3.5 py-2 rounded-md border text-sm font-semibold {{ $source === $key ? 'bg-gold-600 border-gold-600 text-white' : 'bg-white border-gold-200 text-ink/70 hover:border-gold-400' }}">
                {{ $name }}
            </button>
        @endforeach
    </div>

    {{-- Sơ đồ --}}
    <div class="bg-white border border-gold-200 rounded-xl shadow-card p-4 sm:p-6 mb-6">
        <div class="flex flex-col lg:flex-row lg:items-stretch">
            @foreach ($steps as $key => [$title, $summary])
                @unless ($loop->first)
                    <div class="flex items-center justify-center text-gold-500 shrink-0 h-6 lg:h-auto lg:w-8" aria-hidden="true">
                        <svg class="w-5 h-5 rotate-90 lg:rotate-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 12h16m-5-5 5 5-5 5"/></svg>
                    </div>
                @endunless
                <button type="button" wire:key="step-{{ $key }}" wire:click="openStep('{{ $key }}')" aria-pressed="{{ $step === $key ? 'true' : 'false' }}"
                    class="flex flex-col text-left lg:flex-1 lg:basis-0 min-w-0 rounded-lg border p-3.5 {{ $step === $key ? 'border-gold-600 bg-gold-50 ring-1 ring-gold-600' : 'border-gold-200 hover:border-gold-400' }}">
                    <span class="block font-bold">{{ $title }}</span>
                    <span class="block text-sm text-ink/60 mt-1">{{ $summary }}</span>
                </button>
            @endforeach
        </div>

        <button type="button" wire:click="openStep('thuhoi')" aria-pressed="{{ $step === 'thuhoi' ? 'true' : 'false' }}"
            class="w-full text-left mt-4 rounded-lg border border-dashed p-3.5 flex items-start gap-3 {{ $step === 'thuhoi' ? 'ring-1 ring-gold-600 border-gold-600 bg-gold-50' : ($flow->recall_enabled ? 'border-red-300 hover:border-red-400' : 'border-gold-200 hover:border-gold-400') }}">
            <svg class="w-5 h-5 mt-0.5 shrink-0 {{ $flow->recall_enabled ? 'text-red-600' : 'text-ink/40' }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 15 3 9m0 0 6-6M3 9h12a6 6 0 0 1 0 12h-3"/></svg>
            <span class="min-w-0">
                @if ($flow->recall_enabled)
                    <span class="block font-bold text-red-700">Quá hạn thì thu hồi về kho cơ sở</span>
                    <span class="grid sm:grid-cols-2 gap-x-8 gap-y-0.5 text-sm text-ink/60 mt-1">
                        @forelse ($marks as $col => $text)
                            <span>{{ $text }}: <b class="font-semibold text-ink/80">quá {{ $label($flow->$col) }}</b></span>
                        @empty
                            <span>Chưa chọn mốc thời gian nào.</span>
                        @endforelse
                    </span>
                @else
                    <span class="block font-bold text-ink/70">Không thu hồi</span>
                    <span class="block text-sm text-ink/60 mt-1">Khách ở nguyên với người đang giữ.</span>
                @endif
            </span>
        </button>
    </div>

    {{-- Sửa khâu đang chọn --}}
    <form wire:submit="save" class="bg-white border border-gold-200 rounded-xl shadow-card p-4 sm:p-6">
        <h2 class="text-lg font-bold mb-4">{{ $step === 'thuhoi' ? 'Thu hồi' : $steps[$step][0] }} <span class="text-ink/50 font-normal">· {{ $sourceName }}</span></h2>

        @if ($step === 'nhap')
            <fieldset @disabled(! $canEditRoles)>
                <legend class="text-sm font-semibold mb-2">Vai trò được nhập khách nguồn này</legend>
                <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-2">
                    @foreach ($allRoles as $role)
                        @php $always = in_array($role->id, $everySource); @endphp
                        <label wire:key="role-{{ $source }}-{{ $role->id }}" class="flex items-center gap-2.5 border border-gold-200 rounded-md px-3 py-2 text-sm {{ $always ? 'text-ink/50' : 'cursor-pointer hover:border-gold-400' }}">
                            @if ($always)
                                <input type="checkbox" checked disabled class="rounded border-gold-300 w-4 h-4">
                            @else
                                <input type="checkbox" value="{{ $role->id }}" wire:model.live="roles" class="rounded border-gold-300 text-gold-600 w-4 h-4">
                            @endif
                            <span>{{ $role->name }}@if ($always) <span class="text-xs">(nhập được mọi nguồn)</span>@endif</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
            @unless ($canEditRoles)
                <p class="text-sm text-ink/60 mt-3">Cần quyền quản lý vai trò mới đổi được phần này.</p>
            @endunless
            @if (in_array($source, [\App\Models\Lead::SOURCE_SA, \App\Models\Lead::SOURCE_BA], true))
                <p class="text-sm text-ink/60 mt-3">Ngày nào đã xếp UPS list thì theo danh sách hôm đó: người ở danh sách tiếp đón nhập được Sale Appointment, người ở danh sách MKT nhập được Booking Appointment.</p>
            @endif
            @if ($source === \App\Models\Lead::SOURCE_WI)
                <p class="text-sm text-ink/60 mt-3">Khách Walk-in nhập xong phải được quản lý duyệt.</p>
            @endif
        @elseif ($step === 'chia')
            <fieldset>
                <legend class="text-sm font-semibold mb-2">Cách chia</legend>
                <div class="grid sm:grid-cols-3 gap-2">
                    @foreach ([
                        'ups' => 'Hệ thống chia lần lượt cho người trực gọi điện trong UPS list hôm nay.',
                        'manager' => 'Khách vào kho, quản lý chọn người nhận.',
                        'self' => 'Ai nhập thì khách thuộc về người đó.',
                    ] as $key => $hint)
                        <label class="flex items-start gap-2.5 border rounded-md px-3 py-2.5 text-sm cursor-pointer {{ $mode === $key ? 'border-gold-600 bg-gold-50' : 'border-gold-200 hover:border-gold-400' }}">
                            <input type="radio" name="mode" value="{{ $key }}" wire:model.live="mode" class="mt-0.5 text-gold-600">
                            <span><span class="block font-semibold">{{ \App\Models\SourceFlow::MODES[$key] }}</span><span class="block text-ink/60 mt-0.5">{{ $hint }}</span></span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
            @unless ($ups)
                <div class="mt-5 max-w-xs">
                    <label for="first-team" class="block text-sm font-semibold mb-1.5">Đội nhận khách trước</label>
                    <select id="first-team" wire:model.live="firstTeam" class="w-full border border-gold-200 rounded-md px-3 py-2 text-sm bg-white">
                        <option value="booking">Tele (Booking)</option>
                        <option value="sale">Sale</option>
                    </select>
                </div>
            @endunless
            <p class="text-sm text-ink/60 mt-4">Đổi cách chia áp cho khách nhập từ lúc lưu, khách đã chia giữ nguyên người.</p>
        @elseif ($step === 'goi')
            <label class="flex items-start gap-2.5 text-sm cursor-pointer">
                <input type="checkbox" wire:model.live="needCall" class="rounded border-gold-300 text-gold-600 w-4 h-4 mt-0.5">
                <span><span class="block font-semibold">Phải có cuộc gọi thành công mới được đặt lịch</span><span class="block text-ink/60 mt-0.5">Bỏ tick khi khách tự tới, không cần gọi trước.</span></span>
            </label>
        @elseif ($step === 'lich')
            <label class="flex items-start gap-2.5 text-sm cursor-pointer">
                <input type="checkbox" wire:model.live="oneSave" class="rounded border-gold-300 text-gold-600 w-4 h-4 mt-0.5">
                <span><span class="block font-semibold">Nhập khách, gọi điện và đặt lịch trong một lần</span><span class="block text-ink/60 mt-0.5">Bật thì form thêm khách mở sẵn cả ba khâu. Tắt thì làm xong khâu nào mới mở khâu sau.</span></span>
            </label>
        @elseif ($step === 'don')
            <p class="text-sm text-ink/70">
                @if ($self)
                    Người giữ khách cũng là người tiếp đón.
                @else
                    Lịch được duyệt thì hệ thống lấy người đến lượt trong UPS list tiếp đón của cơ sở, danh sách A rồi B rồi C.
                @endif
                Phần này đi theo cách chia ở khâu Chia khách.
            </p>
            @if (\App\Support\AdminScope::isSuperAdmin())
            <a href="{{ route('settings.ups-list') }}" class="inline-block mt-3 text-sm font-semibold text-gold-700 hover:underline">Mở UPS list</a>
            @endif
        @else
            <label class="flex items-center gap-2.5 text-sm font-semibold cursor-pointer">
                <input type="checkbox" wire:model.live="recallOn" class="rounded border-gold-300 text-gold-600 w-4 h-4">
                Thu hồi khách của nguồn này khi quá hạn
            </label>
            @error('recallOn')<p class="text-sm text-red-600 mt-2">{{ $message }}</p>@enderror

            @if ($recallOn)
                <div class="mt-4 divide-y divide-gold-100 border-y border-gold-100">
                    @foreach (\App\Models\SourceFlow::RECALL_STEPS as $col => $text)
                        <div wire:key="recall-{{ $source }}-{{ $col }}" class="py-3 flex flex-wrap items-center gap-x-4 gap-y-2">
                            <label class="flex items-center gap-2.5 text-sm cursor-pointer w-full sm:w-96">
                                <input type="checkbox" wire:model.live="recall.{{ $col }}.on" class="rounded border-gold-300 text-gold-600 w-4 h-4">
                                {{ $text }}
                            </label>
                            @if ($recall[$col]['on'])
                                <div class="flex items-center gap-2 text-sm">
                                    <span class="text-ink/60">quá</span>
                                    <input type="number" min="1" max="1000" wire:model.live.blur="recall.{{ $col }}.value" aria-label="Số" class="w-20 border border-gold-200 rounded-md px-2 py-1.5">
                                    <select wire:model.live="recall.{{ $col }}.unit" aria-label="Đơn vị" class="border border-gold-200 rounded-md px-2 py-1.5 bg-white">
                                        <option value="phut">phút</option>
                                        <option value="gio">giờ</option>
                                        <option value="ngay">ngày</option>
                                    </select>
                                </div>
                                @error("recall.$col.value")<p class="text-sm text-red-600 w-full">{{ $message }}</p>@enderror
                            @endif
                        </div>
                    @endforeach
                </div>
                <p class="mt-4 text-sm rounded-md px-3 py-2 {{ $dueNow ? 'bg-amber-50 border border-amber-200 text-amber-900' : 'bg-slate-50 border border-gold-100 text-ink/70' }}" role="status">
                    @if ($dueNow)
                        Theo cài đặt này, <b>{{ $dueNow }} khách</b> đang quá hạn và sẽ về kho ở lượt quét tới (10 phút một lượt).
                    @else
                        Theo cài đặt này, hiện chưa khách nào quá hạn.
                    @endif
                </p>
            @endif
            <p class="text-sm text-ink/60 mt-3">Không bao giờ thu hồi khách có lịch chờ duyệt, khách hẹn lại, khách chia vĩnh viễn và khách được tick "Không áp dụng luật thu hồi".</p>
        @endif

        <div class="flex flex-wrap items-center gap-3 mt-6 pt-5 border-t border-gold-100">
            <button type="submit" @disabled(! $dirty) wire:loading.attr="disabled" wire:target="save" class="bg-gold-600 hover:bg-gold-700 disabled:opacity-40 disabled:cursor-not-allowed text-white font-semibold text-sm px-5 py-2.5 rounded-md">Lưu luồng {{ $sourceName }}</button>
            @if ($dirty)
                <button type="button" wire:click="fillForm" class="text-sm font-semibold text-ink/60 hover:text-ink">Bỏ thay đổi</button>
                <span class="text-sm text-amber-700">Có thay đổi chưa lưu</span>
            @endif
        </div>
    </form>
</div>
