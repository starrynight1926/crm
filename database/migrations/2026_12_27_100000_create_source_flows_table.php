<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Luật của từng nguồn khách (trước viết cứng trong Lead + 6 lệnh thu hồi), nạp sẵn đúng giá trị đang chạy.
 * Khác duy nhất: SA / BOD / WI / HL tắt thu hồi thật — trước chỉ ghi "không thu hồi" trên màn hình, lệnh vẫn thu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_flows', function (Blueprint $t) {
            $t->id();
            $t->string('source_group', 20)->unique();
            $t->string('distribute_mode', 10);              // ups | manager | self
            $t->string('first_team', 10);                   // booking (Tele) | sale
            $t->boolean('one_save')->default(false);        // nhập một lần tới hết khâu Đặt lịch
            $t->boolean('need_call')->default(true);        // phải có cuộc gọi thành công mới được đặt lịch
            $t->boolean('recall_enabled')->default(false);
            // Các mốc thu hồi tính bằng phút, để trống = không áp mốc đó.
            $t->unsignedInteger('recall_no_call')->nullable();
            $t->unsignedInteger('recall_not_updated')->nullable();
            $t->unsignedInteger('recall_after_call')->nullable();
            $t->unsignedInteger('recall_after_booking')->nullable();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        // Quá giờ SLA mặc định (nếu công ty từng bật) siết mốc "chưa gọi" của các nguồn có thu hồi.
        $sla = DB::table('sla_policies')->whereNull('org_unit_id')->where('mode', 'auto')->value('recall_after_hours');
        $noCall = min(1440, $sla ? $sla * 60 : 1440);

        $rows = [
            // nguồn     chia       đội đầu    1 lần  cần gọi thu hồi  chưa gọi        chưa cập nhật  sau gọi  sau đặt lịch
            ['mkt',    'ups',     'booking', false, true,  true,  min(10, $noCall), 4320, 4320, 43200],
            ['mkt_br', 'self',    'booking', true,  true,  true,  $noCall,          4320, null, null],
            ['bdm',    'manager', 'booking', false, true,  true,  $noCall,          4320, null, null],
            ['bod',    'manager', 'sale',    false, true,  false, $noCall,          4320, null, null],
            ['sa',     'self',    'sale',    true,  true,  false, $noCall,          4320, null, null],
            ['ba',     'self',    'sale',    true,  true,  true,  $noCall,          4320, null, null],
            ['wi',     'manager', 'sale',    true,  false, false, $noCall,          4320, null, null],
            ['hl',     'self',    'sale',    true,  true,  false, $noCall,          4320, null, null],
        ];
        $cols = ['source_group', 'distribute_mode', 'first_team', 'one_save', 'need_call', 'recall_enabled',
            'recall_no_call', 'recall_not_updated', 'recall_after_call', 'recall_after_booking'];
        foreach ($rows as $row) {
            DB::table('source_flows')->insert(array_combine($cols, $row) + ['created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('source_flows');
    }
};
