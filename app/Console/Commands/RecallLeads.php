<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\SourceFlow;
use App\Services\SourceRecall;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RecallLeads extends Command
{
    protected $signature = 'leads:recall
        {--fast : Chỉ xét mốc "chưa gọi" (lịch chạy mỗi phút)}
        {--dry-run : Chỉ liệt kê khách sẽ bị thu hồi, không đổi gì}';

    protected $description = 'Thu hồi khách quá hạn về kho cơ sở theo luật từng nguồn (Thiết lập > Sơ đồ luồng theo nguồn).';

    public function handle(SourceRecall $recall): int
    {
        $total = 0;
        foreach (SourceFlow::map() as $source => $flow) {
            $due = $recall->due($flow, (bool) $this->option('fast'));
            if ($this->option('dry-run')) {
                $codes = Lead::whereIn('id', array_keys($due))->pluck('code', 'id');
                foreach ($due as $id => $reason) {
                    $this->line(strtoupper($source) . " · #{$id} " . ($codes[$id] ?? '') . " · {$reason}");
                }
                $total += count($due);
                continue;
            }
            foreach ($due as $id => $reason) {
                try {
                    $total += (int) $recall->recall($id, $reason);
                } catch (\Throwable $e) {
                    // Một khách lỗi không được chặn các khách còn lại.
                    Log::error('leads:recall lỗi', ['lead_id' => $id, 'err' => $e->getMessage()]);
                    $this->error("Khách #{$id}: {$e->getMessage()}");
                }
            }
        }
        $this->info($this->option('dry-run') ? "Sẽ thu hồi {$total} khách (chưa đổi gì)." : "Đã thu hồi {$total} khách.");

        return self::SUCCESS;
    }
}
