<?php

namespace App\Jobs;

use App\Models\TrafficReport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;

class TrafficBillingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Ten bindings per statistic row also fit SQLite's historical 999-variable limit.
    public const WRITE_BATCH_SIZE = 90;

    public $tries = 5;
    public $timeout = 60;
    protected string $reportKey;
    protected string $payloadHash;

    public function __construct(
        protected array $server,
        protected array $data,
        protected string $protocol,
        protected int $receivedAt,
        ?string $reportId = null,
        ?string $payloadHash = null,
    ) {
        self::recordAt($receivedAt);
        $this->data = self::normalize($data);
        foreach ($this->data as $traffic) {
            self::bill($traffic[0], $server['rate']);
            self::bill($traffic[1], $server['rate']);
        }
        if ($reportId !== null && (trim($reportId) === '' || strlen($reportId) > 128)) {
            throw new InvalidArgumentException('Invalid report_id.');
        }
        $this->reportKey = $reportId === null ? 'q:' . bin2hex(random_bytes(32)) : 'h:' . hash('sha256', $reportId);
        $this->payloadHash = $payloadHash ?? self::fingerprint($this->data);
        $this->onQueue('traffic_fetch');
    }

    public static function normalize(array $data): array
    {
        $result = [];
        $total = 0;
        foreach ($data as $uid => $traffic) {
            if (filter_var($uid, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
                || !is_array($traffic) || array_keys($traffic) !== [0, 1]) {
                throw new InvalidArgumentException('Invalid traffic user or byte pair.');
            }
            foreach ($traffic as $bytes) {
                if ((!is_int($bytes) && !is_string($bytes))
                    || filter_var($bytes, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false
                    || (int) $bytes > PHP_INT_MAX - $total) {
                    throw new InvalidArgumentException('Traffic bytes must be non-negative integers within range.');
                }
                $total += (int) $bytes;
            }
            $result[(int) $uid] = [(int) $traffic[0], (int) $traffic[1]];
        }
        ksort($result, SORT_NUMERIC);
        return $result;
    }

    public static function fingerprint(array $data): string
    {
        return hash('sha256', json_encode(self::normalize($data), JSON_THROW_ON_ERROR));
    }

    public static function bill(int $bytes, $rate): int
    {
        if ($bytes < 0 || !is_numeric($rate) || !is_finite((float) $rate)) {
            throw new InvalidArgumentException('Invalid traffic rate or billed byte overflow.');
        }
        $decimal = is_float($rate) ? json_encode($rate, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) : trim((string) $rate);
        preg_match('/^([+-]?)(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d+))?$/D', $decimal, $parts);
        $fraction = $parts[3] ?? '';
        $coefficient = ltrim($parts[2] . $fraction, '0');
        if ($parts[1] === '-' && $coefficient !== '') {
            throw new InvalidArgumentException('Invalid traffic rate or billed byte overflow.');
        }
        if ($bytes === 0 || $coefficient === '') return 0;

        // Bound the exponent before converting it; extreme negative exponents floor to zero.
        $exponentText = $parts[4] ?? '0';
        $exponentDigits = ltrim(ltrim($exponentText, '+-'), '0');
        $bound = strlen($decimal) + strlen((string) PHP_INT_MAX) + 1;
        $exponent = strlen($exponentDigits) > strlen((string) $bound)
            || (strlen($exponentDigits) === strlen((string) $bound) && strcmp($exponentDigits, (string) $bound) > 0)
            ? $bound : (int) $exponentDigits;
        if (str_starts_with($exponentText, '-')) $exponent = -$exponent;
        $scale = strlen($fraction) - $exponent;
        $trimmed = rtrim($coefficient, '0');
        $scale -= strlen($coefficient) - strlen($trimmed);
        $coefficient = $trimmed;

        // Decimal long multiplication keeps both byte counts and database DECIMAL rates exact.
        $left = (string) $bytes;
        $digits = array_fill(0, strlen($left) + strlen($coefficient), 0);
        for ($i = strlen($left) - 1; $i >= 0; $i--) {
            for ($j = strlen($coefficient) - 1; $j >= 0; $j--) {
                $position = $i + $j + 1;
                $value = (int) $left[$i] * (int) $coefficient[$j] + $digits[$position];
                $digits[$position] = $value % 10;
                $digits[$position - 1] += intdiv($value, 10);
            }
        }
        $product = ltrim(implode('', $digits), '0');
        if ($scale > 0) {
            if ($scale >= strlen($product)) return 0;
            $product = substr($product, 0, -$scale);
        } elseif (strlen($product) - $scale <= strlen((string) PHP_INT_MAX)) {
            $product .= str_repeat('0', -$scale);
        } else {
            throw new InvalidArgumentException('Invalid traffic rate or billed byte overflow.');
        }
        $maximum = (string) PHP_INT_MAX;
        if (strlen($product) > strlen($maximum)
            || (strlen($product) === strlen($maximum) && strcmp($product, $maximum) > 0)) {
            throw new InvalidArgumentException('Invalid traffic rate or billed byte overflow.');
        }
        return (int) $product;
    }

    public static function recordAt(int $timestamp, string $type = 'd'): int
    {
        if ($timestamp <= 0 || $timestamp > 253402214400 || !in_array($type, ['d', 'm'], true)) {
            throw new InvalidArgumentException('Invalid traffic date or record type.');
        }
        $date = Carbon::createFromTimestamp($timestamp, config('app.timezone', 'UTC'));
        return ($type === 'm' ? $date->startOfMonth() : $date->startOfDay())->timestamp;
    }

    public function backoff(): array
    {
        return [1, 5, 10, 30];
    }

    public function handle(): void
    {
        $this->settle();
        if (DB::connection()->transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->notify());
        } else {
            $this->notify();
        }
    }

    /** Acquire every node before the sorted user union, independent of group order. */
    public static function lockForSettlement(array $groups): void
    {
        $nodes = $users = [];
        foreach ($groups as $group) {
            $nodes[(int) $group->server['id']] = true;
            foreach ($group->data as $uid => $_) $users[$uid] = true;
        }
        foreach (['v2_server' => $nodes, 'v2_user' => $users] as $table => $ids) {
            ksort($ids, SORT_NUMERIC);
            foreach (array_chunk(array_keys($ids), self::WRITE_BATCH_SIZE) as $chunk) {
                DB::table($table)->whereIn('id', $chunk)->orderBy('id')->lockForUpdate()->pluck('id');
            }
        }
    }

    public function settle(): bool
    {
        return DB::transaction(function (): bool {
            // The node lock serializes reports and protects all node-scoped aggregates.
            if (!DB::table('v2_server')->where('id', $this->server['id'])->lockForUpdate()->first()) {
                throw new InvalidArgumentException('Traffic node no longer exists.');
            }
            $key = ['node_id' => $this->server['id'], 'report_id' => $this->reportKey];
            $existing = TrafficReport::where($key)->first();
            if ($existing) {
                if (!hash_equals($existing->payload_hash, $this->payloadHash)) {
                    throw new InvalidArgumentException('report_id was reused with different traffic.');
                }
                return false;
            }
            $snapshot = ['rate' => (float) $this->server['rate'], 'raw_upload' => 0, 'raw_download' => 0, 'users' => []];
            foreach (array_chunk($this->data, self::WRITE_BATCH_SIZE, true) as $chunk) {
                $charged = $this->chargeUsers($chunk);
                foreach ($chunk as $uid => $traffic) {
                    $snapshot['raw_upload'] += $traffic[0];
                    $snapshot['raw_download'] += $traffic[1];
                    $snapshot['users'][$uid] = [
                        'final_u' => $traffic[0], 'final_d' => $traffic[1],
                        'billed_u' => isset($charged[$uid]) ? $charged[$uid][0] : 0,
                        'billed_d' => isset($charged[$uid]) ? $charged[$uid][1] : 0,
                    ];
                }
            }
            $totals = TrafficReport::supportsRawTotals() ? [
                'raw_upload' => $snapshot['raw_upload'], 'raw_download' => $snapshot['raw_download'],
            ] : [];
            TrafficReport::create($key + $totals + [
                'payload_hash' => $this->payloadHash, 'received_at' => $this->receivedAt,
                'billed_at' => time(), 'billing_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            ]);
            (new StatUserJob($this->server, $this->data, $this->protocol, 'd', $this->receivedAt))->handle();
            (new StatServerJob($this->server, $this->data, $this->protocol, 'd', $this->receivedAt))->handle();
            return true;
        }, 3);
    }

    private function chargeUsers(array $traffic): array
    {
        // Lock existing IDs in the normalized order before updating the set. Missing
        // users stay in the raw receipt/statistics with zero billed snapshot bytes.
        $ids = DB::table('v2_user')->whereIn('id', array_keys($traffic))
            ->orderBy('id')->lockForUpdate()->pluck('id')->all();
        if (!$ids) return [];

        $grammar = DB::connection()->getQueryGrammar();
        $idColumn = $grammar->wrap('id');
        $uCases = $dCases = [];
        $uBindings = $dBindings = $charged = [];
        foreach ($ids as $uid) {
            $charged[$uid] = [self::bill($traffic[$uid][0], $this->server['rate']), self::bill($traffic[$uid][1], $this->server['rate'])];
            $uCases[] = 'WHEN ? THEN ?';
            $dCases[] = 'WHEN ? THEN ?';
            array_push($uBindings, $uid, $charged[$uid][0]);
            array_push($dBindings, $uid, $charged[$uid][1]);
        }
        $u = $grammar->wrap('u');
        $d = $grammar->wrap('d');
        $table = $grammar->wrapTable('v2_user');
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        // PostgreSQL infers native prepared CASE result parameters from the ELSE arm.
        $zero = DB::connection()->getDriverName() === 'pgsql' ? 'CAST(0 AS BIGINT)' : '0';
        $t = $grammar->wrap('t');
        DB::update(
            "UPDATE {$table} SET {$u} = {$u} + CASE {$idColumn} " . implode(' ', $uCases) . " ELSE {$zero} END, "
            . "{$d} = {$d} + CASE {$idColumn} " . implode(' ', $dCases) . " ELSE {$zero} END, "
            . "{$t} = CASE WHEN {$t} IS NULL OR {$t} < ? THEN ? ELSE {$t} END WHERE {$idColumn} IN ({$placeholders})",
            array_merge($uBindings, $dBindings, [$this->receivedAt, $this->receivedAt], $ids),
        );
        return $charged;
    }

    public function notify(): void
    {
        // Detail processing is separate; durable receipts also have scheduled repair.
        $accessId = DB::table('v2_access_report')->where('node_id', $this->server['id'])
            ->where('billing_report_id', $this->reportKey)->whereNull('settled_at')->value('id');
        if ($accessId) app(\App\Services\AccessTrafficService::class)->enqueue((int) $accessId);

        // A failed notification retries the same ledger key without charging again.
        if ($this->data) {
            Redis::sadd('traffic:pending_check', ...array_keys($this->data));
        }
    }
}
