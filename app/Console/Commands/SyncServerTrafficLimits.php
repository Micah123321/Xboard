<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\ServerTrafficLimitService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncServerTrafficLimits extends Command
{
    protected $signature = 'sync:server-traffic-limits
        {--reconcile= : Rebuild usage for a node and its shared scope}
        {--dry-run : Preview reconciliation without changing state}';

    protected $description = '重置到期的节点流量限额状态';

    public function handle(ServerTrafficLimitService $service): int
    {
        try {
            $serverId = $this->option('reconcile');
            if ($serverId !== null || $this->input->hasParameterOption('--reconcile')) {
                if (!ctype_digit((string) $serverId) || (int) $serverId <= 0) {
                    $this->error('--reconcile 必须指定有效的节点 ID');
                    return self::FAILURE;
                }
                $rows = $service->reconcileServerUsage(
                    Server::query()->findOrFail((int) $serverId),
                    dryRun: (bool) $this->option('dry-run')
                );
                if ($rows === []) {
                    $this->error('该共享范围没有启用流量限额的节点');
                    return self::FAILURE;
                }
                $this->table(['节点 ID', '原已用（字节）', '校准后（字节）', '下次重置'], array_map(fn (array $row) => [
                    $row['server_id'], $row['previous_used'], $row['used'],
                    Carbon::createFromTimestamp($row['next_reset_at'], $row['timezone'])->format('Y-m-d H:i:s T'),
                ], $rows));
                $this->info($this->option('dry-run') ? '预览完成，未修改数据或通知节点' : '已校准共享范围并保留历史流量，节点将在推送或下次同步时应用');
                return self::SUCCESS;
            }
            if ($this->option('dry-run')) {
                $this->error('--dry-run 需要与 --reconcile=节点ID 一起使用');
                return self::FAILURE;
            }

            $result = $service->resetDueServers();
            $this->info("处理 {$result['processed']} 个节点，重置 {$result['reset']} 个节点");

            if (!empty($result['errors'])) {
                $this->warn('部分节点重置失败，详情请查看日志');
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('节点流量限额同步失败', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->error("节点流量限额同步失败: {$e->getMessage()}");

            return self::FAILURE;
        }
    }
}
