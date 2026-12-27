{{-- Node cây tổ chức, render đệ quy. Cần: $node, $memberCounts (từ ⚡org-chart) --}}
<div class="{{ $node->depth > 0 ? 'ml-2 pl-2 md:ml-8 md:pl-4 border-l-2 border-gold-100' : '' }}">
    <div class="bg-white border {{ $node->active ? 'border-gold-200' : 'border-gold-100 opacity-60' }} rounded-lg px-3 md:px-4 py-3 flex flex-wrap md:flex-nowrap items-center gap-x-3 gap-y-1 shadow-card max-w-3xl">
        <span class="hidden md:flex w-9 h-9 rounded-lg bg-gold-50 border border-gold-100 text-gold-600 items-center justify-center shrink-0">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21"/>
            </svg>
        </span>

        @if ($editingId === $node->id)
            <input type="text" wire:model="editName" wire:keydown.enter="saveEdit"
                   class="flex-1 border border-gold-300 rounded-md px-3 py-1.5 text-sm focus:outline-none focus:border-gold-500">
            <button wire:click="saveEdit" class="text-sm font-semibold text-gold-700">Lưu</button>
            <button wire:click="cancelEdit" class="text-sm text-ink/50">Hủy</button>
        @else
            <div class="basis-full md:basis-0 grow min-w-0">
                <div class="font-semibold md:truncate">
                    {{ $node->name }}
                    @unless ($node->active)
                        <span class="text-[10px] font-semibold uppercase tracking-wider bg-gray-100 text-gray-500 px-2 py-0.5 rounded ml-1">Ngưng hoạt động</span>
                    @endunless
                </div>
                <div class="text-xs text-ink/40">
                    {{ $node->code }} · cấp {{ $node->depth }} · {{ $memberCounts[$node->id] ?? 0 }} nhân sự
                </div>
                @php $unitMgrs = $managersByUnit[$node->id] ?? collect(); @endphp
                @if ($unitMgrs->isNotEmpty())
                    <div class="text-xs text-gold-700 mt-0.5">
                        <span class="font-semibold">Quản lý:</span>
                        {{ $unitMgrs->map(fn ($m) => $m->name . ($m->job_title ? ' ('.$m->job_title.')' : ''))->join(', ') }}
                    </div>
                @endif
            </div>
            <div class="flex items-center gap-2 md:gap-1 shrink-0 -ml-1.5 md:ml-0">
                <button wire:click="startAdd({{ $node->id }})" class="p-1.5 rounded text-gold-600 hover:bg-gold-50" title="Thêm đơn vị con">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
                </button>
                <button wire:click="startManagers({{ $node->id }})" class="p-1.5 rounded text-blue-600 hover:bg-blue-50" title="Người quản lý">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 002.625.372 9.337 9.337 0 004.121-.952 4.125 4.125 0 00-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 018.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0111.964-3.07M12 6.375a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zm8.25 2.25a2.625 2.625 0 11-5.25 0 2.625 2.625 0 015.25 0z"/></svg>
                </button>
                <button wire:click="startEdit({{ $node->id }})" class="p-1.5 rounded text-ink/50 hover:bg-gold-50" title="Đổi tên">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L6.832 19.82a4.5 4.5 0 01-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 011.13-1.897L16.863 4.487z"/></svg>
                </button>
                <button wire:click="toggleActive({{ $node->id }})" class="p-1.5 rounded text-ink/50 hover:bg-gold-50" title="{{ $node->active ? 'Ngưng hoạt động' : 'Kích hoạt lại' }}">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5.636 5.636a9 9 0 1012.728 0M12 3v9"/></svg>
                </button>
                <button wire:click="deleteUnit({{ $node->id }})" wire:confirm="Xóa đơn vị '{{ $node->name }}'?" class="p-1.5 rounded text-red-400 hover:bg-red-50" title="Xóa">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0"/></svg>
                </button>
            </div>
        @endif
    </div>

    @if ($managingUnitId === $node->id)
        <div class="md:ml-8 mt-2 bg-white border border-blue-300 rounded-lg p-4 max-w-2xl">
            <div class="flex items-center justify-between mb-3">
                <div class="text-sm font-semibold text-blue-800">Người quản lý — {{ $node->name }}</div>
                <div class="flex items-center gap-2">
                    <button wire:click="saveManagers" class="bg-blue-600 text-white text-sm font-semibold px-4 py-1.5 rounded-md">Lưu</button>
                    <button wire:click="cancelManagers" class="text-sm text-ink/50 px-1">Hủy</button>
                </div>
            </div>
            <input type="text" wire:model.live.debounce.300ms="managerSearch" placeholder="Tìm theo tên/email…"
                   class="w-full border border-gold-200 rounded-md px-3 py-1.5 text-sm mb-3 focus:outline-none focus:border-blue-500">
            <div class="max-h-64 overflow-y-auto divide-y divide-gold-100 border border-gold-100 rounded-md">
                @forelse ($managerUsers as $u)
                    <label class="flex items-center gap-3 px-3 py-2 hover:bg-gold-50 cursor-pointer text-sm">
                        <input type="checkbox" wire:click="toggleManager({{ $u->id }})" @checked(in_array($u->id, $managerIds))
                               class="rounded border-gold-300 text-blue-600 focus:ring-blue-500">
                        <div class="flex-1 min-w-0">
                            <div class="font-medium truncate">{{ $u->name }}</div>
                            <div class="text-xs text-ink/50 truncate">{{ $u->job_title ?: $u->email }}</div>
                        </div>
                    </label>
                @empty
                    <div class="px-3 py-4 text-center text-sm text-ink/50">Không có user nào khớp.</div>
                @endforelse
            </div>
            <div class="text-xs text-ink/50 mt-2">Đã chọn: {{ count($managerIds) }} người</div>
        </div>
    @endif

    @if ($addingParentId === $node->id)
        <div class="ml-8 mt-2 bg-white border border-gold-300 rounded-lg p-3 flex items-center gap-3 max-w-xl">
            <input type="text" wire:model="newName" wire:keydown.enter="saveAdd" placeholder="Tên đơn vị con của {{ $node->name }}"
                   class="flex-1 border border-gold-200 rounded-md px-3 py-1.5 text-sm focus:outline-none focus:border-gold-500">
            <button wire:click="saveAdd" class="bg-gold-600 text-white text-sm font-semibold px-4 py-1.5 rounded-md">Thêm</button>
            <button wire:click="cancelAdd" class="text-sm text-ink/50 px-1">Hủy</button>
        </div>
        @error('newName')<p class="ml-8 mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
    @endif

    @if ($node->children->isNotEmpty())
        <div class="mt-2 space-y-2">
            @foreach ($node->children as $child)
                @include('partials.org-node', ['node' => $child, 'memberCounts' => $memberCounts, 'managersByUnit' => $managersByUnit, 'managerUsers' => $managerUsers])
            @endforeach
        </div>
    @endif
</div>
