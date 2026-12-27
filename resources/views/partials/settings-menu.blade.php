{{-- Menu Thiết lập, file GIỐNG HỆT NHAU ở lara-scrm và lara-sbooking. Nhận $menu từ App\Support\SettingsMenu::forApp(). --}}
<script>
    // Tìm không cần dấu: "phong ky thuat" vẫn ra "phòng kỹ thuật".
    window.settingsMenu = () => ({
        q: '',
        norm: (s) => s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd'),
        hit(el) {
            const words = this.norm(this.q).split(/\s+/).filter(Boolean);
            const hay = this.norm(el.dataset.search);
            return words.every((w) => hay.includes(w));
        },
        groupHit(el) { return [...el.querySelectorAll('[data-search]')].some((i) => this.hit(i)); },
        any() { return [...this.$root.querySelectorAll('[data-search]')].some((i) => this.hit(i)); },
        openFirst() {
            const first = this.q && [...this.$root.querySelectorAll('[data-search]')].find((i) => this.hit(i));
            if (first) first.click();
        },
    });
</script>
<div class="max-w-6xl mx-auto" x-data="settingsMenu()">
    <h1 class="text-3xl font-bold mb-4">Thiết lập</h1>

    <input type="search" x-model="q" @keydown.enter="openFirst()" autofocus
           aria-label="Tìm mục thiết lập"
           placeholder="Muốn làm gì? Ví dụ: thêm nhân viên, thời gian dịch vụ, thu hồi"
           class="w-full max-w-2xl bg-white border border-gold-300 rounded-lg px-4 py-3 text-base mb-8 focus:outline-none focus:border-gold-600 focus:ring-1 focus:ring-gold-600">

    <p x-show="q && !any()" x-cloak class="text-sm text-ink/60 mb-8">Không có mục nào khớp. Thử từ khác ngắn hơn.</p>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 items-start">
        @foreach ($menu as $group => $items)
            <section x-show="groupHit($el)" class="bg-white border border-gold-200 rounded-xl shadow-card overflow-hidden">
                <h2 class="px-5 py-3 text-base font-bold text-gold-700 bg-gold-50 border-b border-gold-200">{{ $group }}</h2>
                <div class="divide-y divide-gold-100">
                    @foreach ($items as $item)
                        <a href="{{ $item['url'] }}" data-search="{{ $item['search'] }}" x-show="hit($el)"
                           @if ($item['external']) target="_blank" rel="noopener" @endif
                           class="flex items-start justify-between gap-4 px-5 py-3 hover:bg-gold-50 focus:bg-gold-50 focus:outline-none">
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-ink">{{ $item['label'] }}</span>
                                <span class="block text-sm text-ink/60 leading-snug">{{ $item['desc'] }}</span>
                            </span>
                            @if ($item['external'])
                                <span class="shrink-0 mt-0.5 text-xs text-gold-700 border border-gold-300 rounded px-1.5 py-0.5 whitespace-nowrap" title="Mở tab mới">Mở bên {{ $item['app'] }}</span>
                            @endif
                        </a>
                    @endforeach
                </div>
            </section>
        @endforeach
    </div>

    @if (empty($menu))
        <p class="text-sm text-ink/60 bg-white border border-gold-200 rounded-xl p-8 text-center">Tài khoản của bạn chưa được cấp quyền thiết lập nào.</p>
    @endif
</div>
