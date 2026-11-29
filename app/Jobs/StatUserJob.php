<?php


namespace App\Jobs;

use App\Models\StatUser;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StatUserJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected array $data;
    protected array $server;
    protected string $protocol;
    protected string $recordType;
    protected ?int $receivedAt = null;

    public $tries = 3;
    public $timeout = 60;
    public $maxExceptions = 3;

    /**
     * Calculate the number of seconds to wait before retrying the job.
     */
    public function backoff(): array
    {
        return [1, 5, 10];
    }

    /**
     * Create a new job instance.
     */
    public function __construct(array $server, array $data, string $protocol, string $recordType = 'd', ?int $receivedAt = null)
    {
        $this->onQueue('stat');
        $this->data = $data;
        $this->server = $server;
        $this->protocol = $protocol;
        $this->recordType = $recordType;
        $this->receivedAt = $receivedAt ?? time();
        TrafficBillingJob::recordAt($this->receivedAt, $recordType);
    }

    public function handle(): void
    {
        $recordAt = TrafficBillingJob::recordAt($this->receivedAt ?? time(), $this->recordType);
        $this->data = TrafficBillingJob::normalize($this->data);

        DB::transaction(function () use ($recordAt): void {
            foreach (array_chunk($this->data, TrafficBillingJob::WRITE_BATCH_SIZE, true) as $chunk) {
                try {
                    $this->processUserStats($chunk, $recordAt);
                } catch (\Exception $e) {
                    Log::error('StatUserJob failed for user batch: ' . $e->getMessage());
                    throw $e;
                }
            }
        }, 3);
    }

    protected function processUserStats(array $data, int $recordAt): void
    {
        $now = time();
        $rows = [];
        foreach ($data as $uid => $traffic) {
            $rows[] = [
                'user_id' => $uid,
                'server_rate' => $this->server['rate'],
                'server_id' => $this->getServerId(),
                'server_type' => $this->getServerType(),
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
                'u' => TrafficBillingJob::bill($traffic[0], $this->server['rate']),
                'd' => TrafficBillingJob::bill($traffic[1], $this->server['rate']),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $table = (new StatUser())->getTable();
        $grammar = DB::connection()->getQueryGrammar();
        $updates = [];
        foreach (['u', 'd', 'updated_at'] as $column) {
            $incoming = in_array(DB::connection()->getDriverName(), ['sqlite', 'pgsql'], true)
                ? $grammar->wrap('excluded') . '.' . $grammar->wrap($column)
                : 'VALUES(' . $grammar->wrap($column) . ')';
            $updates[$column] = DB::raw($column === 'updated_at'
                ? $incoming : $grammar->wrapTable($table) . '.' . $grammar->wrap($column) . ' + ' . $incoming);
        }
        DB::table($table)->upsert($rows,
            ['user_id', 'server_rate', 'server_id', 'server_type', 'record_at', 'record_type'], $updates);
    }

    private function getServerId(): int
    {
        return (int) ($this->server['id'] ?? 0);
    }

    private function getServerType(): string
    {
        $serverType = $this->server['type'] ?? $this->protocol ?? '';
        return strtolower((string) $serverType);
    }
}
