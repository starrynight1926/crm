{{--
    Giao diện điện thoại (dưới 768px), dùng chung cho Data và Booking.
    File này giống hệt nhau ở lara-scrm và lara-sbooking: sửa một bên thì chép sang bên kia.

    - Bảng từ 4 cột trở lên tự thành thẻ. Bảng dạng lưới hoặc bảng tính: thêm data-no-cards để giữ nguyên.
    - .m-tabs   : hàng tab hoặc nút nằm một dòng, vuốt ngang.
    - .m-filter : bộ lọc thu gọn; ô có .m-more, hoặc các ô sau ô đầu trong
      .m-fields, chỉ hiện khi khung có .is-open.
    - .m-hide   : ẩn trên điện thoại, dùng cho cột phụ đã có ở trang chi tiết.
--}}
<style>
@media (max-width: 767.98px) {
    main h1 { font-size: 1.375rem !important; line-height: 1.8rem !important; }
    /* iPhone tự phóng to trang khi chạm vào ô nhập có chữ dưới 16px */
    main input:not([type=checkbox]):not([type=radio]):not([type=file]), main select, main textarea { font-size: 16px !important; }
    main table[data-no-cards] :is(input, select, textarea) { font-size: inherit !important; }

    main select, main input[type=file] { max-width: 100%; }
    main .grid > *, main .flex > label, main form.flex { min-width: 0; }

    .m-tabs { flex-wrap: nowrap !important; overflow-x: auto; scrollbar-width: none; }
    .m-tabs::-webkit-scrollbar { display: none; }
    .m-tabs > * { flex-shrink: 0; white-space: nowrap; }
    .m-tabs > .flex-1 { display: none; }

    .m-filter:not(.is-open) :is(.m-more, .m-fields > :not(:first-child)) { display: none !important; }
    .m-fields > :first-child { grid-column: 1 / -1; }
    .m-hide { display: none !important; }

    table[data-cards] { display: block; width: 100% !important; min-width: 0 !important; white-space: normal !important; }
    table[data-cards] > tbody, table[data-cards] > tfoot { display: block; }
    table[data-cards] > thead { display: none; }
    table[data-cards] > thead[data-tools] { display: block; }
    table[data-cards] > thead[data-tools] > tr { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 16px; padding: 10px 16px; }
    table[data-cards] > thead[data-tools] > tr:has(> th[data-tool=sort])::before { content: 'Sắp xếp:'; font-size: 12px; color: #8A8172; }
    table[data-cards] > thead[data-tools] th { display: none; position: static !important; width: auto !important; padding: 0 !important; background: none !important; box-shadow: none !important; }
    table[data-cards] > thead[data-tools] th[data-tool] { display: flex; align-items: center; gap: 8px; }
    table[data-cards] > thead[data-tools] th[data-tool=check]::after { content: 'Chọn tất cả'; text-transform: none; letter-spacing: 0; }

    table[data-cards] > :is(tbody, tfoot) > tr:not(.hidden) { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 8px 16px; padding: 14px 16px; position: relative; height: auto !important; }
    table[data-cards] > :is(tbody, tfoot) > tr > td:not(.hidden) {
        display: block; position: static !important; width: auto !important; min-width: 0 !important; max-width: none !important;
        padding: 0 !important; border: 0 !important; box-shadow: none !important; background: none !important;
        text-align: left !important; white-space: normal !important; overflow-wrap: anywhere;
    }
    table[data-cards] > tbody > tr > td[data-label]::before { content: attr(data-label); display: block; margin-bottom: 1px; font: 500 11px/1.4 'Be Vietnam Pro', sans-serif; letter-spacing: 0; text-transform: none; color: #8A8172; }
    table[data-cards] > tbody > tr > td[data-cell=empty] { display: none; }
    table[data-cards] > tbody > tr > td:is([data-cell=title], [data-cell=wide], [data-cell=actions]) { grid-column: 1 / -1; }
    table[data-cards] > tbody > tr > td[data-cell=title] { order: -1; padding-right: 32px !important; font-size: 15px; font-weight: 600; }
    table[data-cards] > tbody > tr > td[data-cell=check] { position: absolute !important; top: 14px; right: 16px; }
    table[data-cards] > tbody > tr > td span[class*=bg-]:not(.hidden):not(.flex):not(.inline-flex) { display: inline-block; }
    table[data-cards] > tbody > tr > td[data-cell=actions] :is(.flex, .inline-flex):not(button):not(a) { justify-content: flex-start; flex-wrap: wrap; }
}
</style>
<script>
(() => {
    const mobile = window.matchMedia('(max-width: 767.98px)');
    const titleRe = /^(họ (và )?tên|tên|khách|nhân viên|dịch vụ$|tiêu đề)/i;
    const put = (el, key, value) => {
        if (value === null) { if (key in el.dataset) delete el.dataset[key]; }
        else if (el.dataset[key] !== value) el.dataset[key] = value;
    };

    function toCards(table) {
        const head = table.tHead;
        if (! head || head.rows.length !== 1 || table.closest('[data-no-cards]')) return;
        const ths = [...head.rows[0].cells];
        if (ths.length < 4 || table.querySelector('th[colspan], tbody [rowspan]')) return;

        const labels = ths.map((th) => {
            const copy = th.cloneNode(true);
            copy.querySelectorAll('.material-symbols-outlined, svg, [data-col-resizer]').forEach((x) => x.remove());
            const s = copy.textContent.replace(/[▲▼⇅]|^[^\p{L}\p{N}#]+/gu, '').replace(/\s+/g, ' ').trim();
            if (s !== s.toUpperCase()) return s;
            const t = s.toLowerCase().split(' ').map((w) => /^(kh|đl|dv|sđt|ktv|bs|ip|id|stt)$/.test(w) ? w.toUpperCase() : w).join(' ');
            return t.charAt(0).toUpperCase() + t.slice(1);
        });
        let title = labels.findIndex((l) => titleRe.test(l));
        if (title < 0) title = labels.findIndex((l) => l && ! /^(stt|#|id)$/i.test(l));

        ths.forEach((th) => put(th, 'tool', th.querySelector('input[type=checkbox]') ? 'check' : (th.querySelector('a, button') ? 'sort' : null)));
        put(head, 'tools', ths.some((th) => th.dataset.tool) ? '1' : null);

        for (const body of table.tBodies) for (const row of body.rows) {
            const cells = [...row.cells];
            const whole = cells.length !== ths.length;
            cells.forEach((td, i) => {
                const text = td.textContent.trim();
                const control = td.querySelector('button, a, input, select, textarea, form');
                let cell = null;
                if (whole) cell = 'wide';
                else if (! control && ! td.querySelector('img, svg') && /^[—–-]?$/.test(text)) cell = 'empty';
                else if (i === title) cell = 'title';
                else if (/^(stt|#)$/i.test(labels[i])) cell = 'empty';
                else if (! text && td.querySelector('input[type=checkbox]') && i === 0) cell = 'check';
                else if (i === cells.length - 1 && control) cell = 'actions';
                else if (text.length > 45) cell = 'wide';
                put(td, 'cell', cell);
                put(td, 'label', cell === null || (cell === 'wide' && ! whole) ? labels[i] || null : null);
            });
        }
        put(table, 'cards', '1');
    }

    function run() {
        if (mobile.matches) document.querySelectorAll('table').forEach(toCards);
    }

    document.addEventListener('DOMContentLoaded', () => {
        run();
        document.querySelectorAll('.m-tabs').forEach((bar) => {
            const on = bar.querySelector('.border-gold-600');
            if (on && bar.scrollWidth > bar.clientWidth) bar.scrollLeft = on.offsetLeft - bar.offsetLeft - 16;
        });
        // Bảng vẽ lại khi Livewire hoặc Dashboard tự cập nhật. Chạy trước khi trình duyệt vẽ nên không nháy.
        new MutationObserver(run).observe(document.body, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['data-cards', 'data-cell', 'data-label'] });
        mobile.addEventListener('change', run);
    });
})();
</script>
