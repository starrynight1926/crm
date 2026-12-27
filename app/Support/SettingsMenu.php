<?php

namespace App\Support;

/**
 * Menu Thiết lập dùng chung cho CRM (lara-scrm) và Booking (lara-sbooking).
 *
 * File này GIỐNG HỆT NHAU ở hai repo: sửa bên này thì chép sang bên kia.
 * Mỗi mục thuộc một app; mở từ app còn lại thì thành link sang app chủ.
 * Path của Booking không gồm slug cơ sở, `forApp()` tự ghép.
 */
class SettingsMenu
{
    public const CRM = 'crm';
    public const BOOKING = 'booking';

    /**
     * [nhãn, mô tả, app chủ, path, quyền bên CRM (một trong số đó; null = chỉ admin hệ thống), từ khóa tìm thêm]
     */
    private const GROUPS = [
        'Nhân sự' => [
            ['Nhân viên', 'Thêm, sửa, khóa nhân viên. Một form cho cả Data và Booking.', self::CRM, '/org/users', ['user.manage'], 'thêm nhân viên mới tài khoản sale tele lễ tân nghỉ việc khóa phân quyền'],
            ['Vai trò và quyền bên Data', 'Vai trò nào được xem, nhập, chia, duyệt.', self::CRM, '/org/roles', ['role.manage'], 'phân quyền role permission'],
            ['Vai trò bên Booking', 'Danh sách vai trò dùng trong Booking.', self::BOOKING, '/thiet-lap/vai-tro', null, 'role'],
            ['Quyền bên Booking', 'Vai trò nào được xem, sửa, duyệt lịch.', self::BOOKING, '/thiet-lap/quyen', null, 'phân quyền permission duyệt lịch'],
            ['Bác sĩ', 'Danh sách bác sĩ, chức danh, giờ làm, số phút khám.', self::BOOKING, '/thiet-lap/bac-si', null, 'thêm bác sĩ thời gian khám tư vấn'],
            ['Kỹ thuật viên', 'Danh sách KTV và giờ làm.', self::BOOKING, '/thiet-lap/ktv', null, 'ktv thêm kỹ thuật viên'],
            ['Ai có trong UPS list', 'Tick người được check-in UPS ở từng cơ sở.', self::CRM, '/settings/ups-list', null, 'ups checkin tiếp đón chia số'],
            ['Tài khoản Booking', 'Chỉnh riêng phần Booking: nhận tư vấn, nhận khám, số phút mỗi lượt.', self::BOOKING, '/thiet-lap/nguoi-dung', null, 'người dùng user nhận tư vấn'],
            ['Bác sĩ và cơ sở trong form khách', 'Danh mục bác sĩ hiện trong form nhập khách bên Data.', self::CRM, '/settings/staff', ['staff.manage'], 'nhân sự chuyên môn excel'],
        ],
        'Dịch vụ và phòng' => [
            ['Dịch vụ và số phút', 'Tên dịch vụ, thời gian làm, nhóm. Data tự cập nhật theo.', self::BOOKING, '/thiet-lap/dich-vu', null, 'liệu pháp thời gian dịch vụ sửa phút thêm dịch vụ'],
            ['Phòng', 'Số chỗ, giờ mở cửa, loại phòng, số phút mỗi khách.', self::BOOKING, '/thiet-lap/phong', null, 'phòng kỹ thuật phòng chức năng slot giường khung giờ'],
            ['Dịch vụ làm ở phòng nào, ai làm', 'Tra dịch vụ theo cơ sở, phòng và người thực hiện.', self::BOOKING, '/thiet-lap/danh-muc-dich-vu', null, 'gắn phòng gắn bác sĩ danh mục tra cứu'],
            ['Sửa nhanh dạng bảng', 'Sửa nhiều dịch vụ, bác sĩ, phòng cùng lúc như Google Sheets.', self::BOOKING, '/thiet-lap/quick-sheets', null, 'quick sheets hàng loạt csv'],
            ['Sửa bằng Excel', 'Xuất phòng, dịch vụ, bác sĩ ra Excel, sửa rồi nhập lại.', self::BOOKING, '/thiet-lap/cau-hinh-excel', null, 'import export nhập xuất cấu hình'],
            ['Menu', 'Các tên Menu trong form đặt lịch.', self::BOOKING, '/thiet-lap/menu', null, 'ô tick'],
            ['Giá và phần trăm đóng góp', 'Phase và mẫu chia phần trăm doanh thu theo dịch vụ.', self::CRM, '/services', ['service.manage'], 'dịch vụ hoa hồng doanh thu phase'],
            ['Dịch vụ, phòng Data đang nhận', 'Kiểm tra bản sao dịch vụ, phòng, bác sĩ Data lấy từ Booking.', self::CRM, '/admin/danh-muc-dich-vu-mirror', ['user.manage'], 'đồng bộ mirror sync'],
        ],
        'Lịch làm việc' => [
            ['Lịch làm việc bác sĩ', 'Đăng ký hoặc tải lên lịch làm theo tháng, duyệt lịch.', self::BOOKING, '/lich-lam-viec', null, 'ca làm ca trực'],
            ['Ngày nghỉ', 'Ngày nghỉ chung và ngày nghỉ của từng người.', self::BOOKING, '/ngay-nghi', null, 'nghỉ phép nghỉ lễ'],
            ['Tổng hợp lịch đặt', 'Gộp mọi lịch đặt của cơ sở, xuất và nhập Excel.', self::BOOKING, '/thiet-lap/tong-hop-lich-dat', null, 'xuất lịch excel xóa hàng loạt'],
        ],
        'Luồng khách' => [
            ['Sơ đồ luồng theo nguồn', 'Mỗi nguồn (BA, SA, MKT...) ai nhập, chia thế nào, có thu hồi không.', self::CRM, '/settings/source-flow', ['rule.manage'], 'luồng nguồn ba sa mkt bdm bod wi hl flow khâu thu hồi'],
            ['Quy tắc chia số', 'Quy tắc chia theo cơ sở, nguồn, loại khách.', self::CRM, '/distribution/rules', ['rule.manage'], 'rule phân bổ lead'],
            ['Quy tắc vận hành', 'Ai có quyền chia, hạn thu hồi khi chia tay, lịch hẹn quá hạn.', self::CRM, '/ops/rules', ['ops.manage'], 'ops rule cảnh báo'],
            ['Lịch sử UPS', 'Check-in, nhóm và danh sách nhận MKT theo ngày.', self::CRM, '/admin/ups-history', ['user.manage'], 'daily attendance bucket'],
        ],
        'Cơ sở và tổ chức' => [
            ['Cơ sở', 'Danh sách chi nhánh.', self::BOOKING, '/thiet-lap/co-so', null, 'chi nhánh địa chỉ'],
            ['Phòng ban và đội nhóm', 'Cây phòng ban, đội nhóm, quản lý.', self::CRM, '/org/chart', ['org.manage'], 'sơ đồ tổ chức team'],
            ['Phòng ban bên Booking', 'Phòng ban dùng để phân quyền trong Booking.', self::BOOKING, '/thiet-lap/phong-ban', null, 'bộ phận'],
            ['Sơ đồ nhân sự bên Booking', 'Xem phòng ban và người theo cơ sở.', self::BOOKING, '/so-do-to-chuc', null, 'sơ đồ tổ chức'],
            ['Trường thông tin khách', 'Thêm trường riêng vào form khách, mã phân loại.', self::CRM, '/settings/fields', ['field.manage'], 'trường tùy biến field mã khách'],
            ['Duyệt trường', 'Duyệt trường bắt buộc do cấp dưới đề xuất.', self::CRM, '/settings/field-approvals', ['field.approve'], 'field'],
            ['Nhập, xuất danh mục', 'Tổ chức, nhân sự, dịch vụ, khách, trường thông tin.', self::CRM, '/admin/catalog', ['user.manage'], 'danh mục hệ thống import export excel'],
            ['Sửa nhanh bên Data', 'Sửa nhân sự, cơ sở, nguồn dạng bảng.', self::CRM, '/settings/quick-sheets', null, 'quick sheets hàng loạt'],
        ],
        'Hệ thống' => [
            ['Kết nối sang Booking', 'Địa chỉ, token và nối tài khoản hai bên.', self::CRM, '/settings/booking-connection', ['connection.manage'], 'api token đồng bộ mapping'],
            ['Kết nối sang Data', 'Địa chỉ và token gọi ngược về Data.', self::BOOKING, '/thiet-lap/ket-noi/scrm', null, 'api token scrm'],
            ['Nguồn quảng cáo', 'Kết nối nguồn Ads để tự kéo khách về.', self::CRM, '/sources', ['connection.manage'], 'facebook google sheet ads lead'],
            ['Ai nhận thông báo gì', 'Chọn loại thông báo cho từng vai trò.', self::CRM, '/settings/notifications', ['role.manage'], 'notification chuông'],
            ['Nhật ký thông báo bên Data', 'Mọi thông báo đã gửi.', self::CRM, '/settings/notification-log', ['role.manage'], 'log'],
            ['Nhật ký thông báo bên Booking', 'Mọi thông báo đã gửi.', self::BOOKING, '/thiet-lap/nhat-ky-thong-bao', null, 'log'],
            ['Nhật ký thao tác bên Data', 'Ai đăng nhập, tạo, xóa khách.', self::CRM, '/admin/logs', ['user.manage'], 'log hệ thống'],
            ['Nhật ký thao tác bên Booking', 'Ai tạo, sửa, xóa, duyệt lịch.', self::BOOKING, '/thiet-lap/nhat-ky-hanh-dong', null, 'log hệ thống'],
            ['Sao lưu và khôi phục', 'Xuất cấu hình, nhập lại, tải toàn bộ dữ liệu.', self::CRM, '/settings/backup', ['system.backup'], 'backup restore'],
            ['Danh sách API', 'Các endpoint API v1 của hai app.', self::CRM, '/admin/api-list', ['user.manage'], 'api endpoint'],
        ],
    ];

    /**
     * @param  string  $self  app đang mở menu (self::CRM | self::BOOKING)
     * @param  string  $otherBase  địa chỉ app còn lại; rỗng = ẩn mục của app đó
     * @param  string  $coSoSlug  slug cơ sở bên Booking
     * @param  callable(?array): bool  $can  nhận danh sách quyền CRM (null = chỉ admin hệ thống)
     * @return array<string, list<array{label:string,desc:string,url:string,external:bool,app:string,search:string}>>
     */
    public static function forApp(string $self, string $otherBase, string $coSoSlug, callable $can): array
    {
        $otherBase = rtrim($otherBase, '/');
        $out = [];
        foreach (self::GROUPS as $group => $items) {
            foreach ($items as [$label, $desc, $app, $path, $perms, $keywords]) {
                $external = $app !== $self;
                if (($external && $otherBase === '') || ! $can($perms)) {
                    continue;
                }
                $path = $app === self::BOOKING ? '/' . $coSoSlug . $path : $path;
                $out[$group][] = [
                    'label' => $label,
                    'desc' => $desc,
                    'url' => $external ? $otherBase . $path : url($path),
                    'external' => $external,
                    'app' => $app === self::CRM ? 'Data' : 'Booking',
                    'search' => "$group $label $desc $keywords",
                ];
            }
        }

        return $out;
    }
}
