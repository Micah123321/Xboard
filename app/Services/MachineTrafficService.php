<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class MachineTrafficService
{
    private const STATE = 'v2_machine_traffic_state';
    private const DAY = 'v2_machine_traffic_day';
    private const MAX_SPLIT_SECONDS = 31 * 86400;

    /** The caller has authenticated the machine and validated the counter payload. */
    public function record(int $machineId, array $sample): void
    {
        $at = (int) $sample['sampled_at'];
        $boot = $sample['boot_id'];
        $interfaces = [];
        foreach ($sample['interfaces'] as $nic) {
            $interfaces[$nic['name']] = [(int) $nic['rx_bytes'], (int) $nic['tx_bytes']];
        }
        $snapshot = ['sampled_at' => $at, 'boot_id' => $boot, 'interfaces' => json_encode($interfaces, JSON_THROW_ON_ERROR)];

        DB::transaction(function () use ($machineId, $at, $boot, $interfaces, $snapshot) {
            // Lock a row that already exists even for two concurrent first reports.
            if (!DB::table('v2_server_machine')->where('id', $machineId)->lockForUpdate()->first(['id'])) {
                return;
            }
            $query = DB::table(self::STATE)->where('machine_id', $machineId);
            $state = $query->first();
            if (!$state) {
                DB::table(self::STATE)->insert($snapshot + ['machine_id' => $machineId, 'started_at' => $at]);
                return;
            }
            $from = (int) $state->sampled_at;
            if ($at <= $from) {
                return;
            }

            $previous = json_decode($state->interfaces, true, 512, JSON_THROW_ON_ERROR);
            $rx = $tx = $matched = 0;
            if ($state->boot_id === $boot) {
                foreach ($interfaces as $name => [$received, $sent]) {
                    $old = $previous[$name] ?? null;
                    if ($old === null || $received < $old[0] || $sent < $old[1]) {
                        continue;
                    }
                    $rx += $received - $old[0];
                    $tx += $sent - $old[1];
                    $matched++;
                }
            }
            $partial = $matched !== count($previous) || $matched !== count($interfaces);
            $measured = $matched > 0;
            $this->bookInterval($machineId, $from, $at, $rx, $tx, $measured, $partial);
            $query->update($snapshot + [
                'rx' => (int) $state->rx + $rx, 'tx' => (int) $state->tx + $tx,
                'partial' => $state->partial || $partial, 'measured' => $state->measured || $measured,
            ]);
        }, 3);
    }

    private function bookInterval(int $id, int $from, int $to, int $rx, int $tx, bool $measured, bool $partial): void
    {
        $tz = config('app.timezone', 'UTC');
        $day = CarbonImmutable::createFromTimestamp($from, $tz)->startOfDay();
        $last = CarbonImmutable::createFromTimestamp($to - 1, $tz);
        if ($to - $from > self::MAX_SPLIT_SECONDS) {
            // An extended outage has no reliable daily attribution. Keep the exact
            // lifetime delta in STATE, marking both boundary periods as incomplete.
            foreach ([$day, $last] as $boundary) {
                DB::table(self::DAY)->upsert([[
                    'machine_id' => $id, 'day' => $boundary->toDateString(),
                    'rx' => 0, 'tx' => 0, 'measured' => false, 'partial' => true,
                    'estimated_day' => false, 'estimated_month' => false,
                ]], ['machine_id', 'day'], ['partial']);
            }
            return;
        }
        $estimated = ($rx || $tx) && !$day->isSameDay($last);
        $estimatedMonth = $estimated && $day->format('Y-m') !== $last->format('Y-m');
        $bookedRx = $bookedTx = 0;
        do {
            $date = $day->toDateString();
            $day = $day->addDay()->startOfDay();
            $end = min($to, $day->timestamp);
            // Differences of integer cumulative shares conserve every byte, including at midnight/DST.
            $rxShare = self::share($rx, $end - $from, $to - $from);
            $txShare = self::share($tx, $end - $from, $to - $from);
            $key = ['machine_id' => $id, 'day' => $date];
            $old = DB::table(self::DAY)->where($key)->first();
            DB::table(self::DAY)->upsert([$key + [
                'rx' => (int) ($old->rx ?? 0) + ($rxShare - $bookedRx),
                'tx' => (int) ($old->tx ?? 0) + ($txShare - $bookedTx),
                'measured' => ($old->measured ?? false) || $measured,
                'partial' => ($old->partial ?? false) || $partial,
                'estimated_day' => ($old->estimated_day ?? false) || $estimated,
                'estimated_month' => ($old->estimated_month ?? false) || $estimatedMonth,
            ]], ['machine_id', 'day']);
            $bookedRx = $rxShare;
            $bookedTx = $txShare;
        } while ($end < $to);
    }

    private static function share(int $bytes, int $seconds, int $duration): int
    {
        return intdiv($bytes, $duration) * $seconds + intdiv(($bytes % $duration) * $seconds, $duration);
    }

    /** Read daily and lifetime figures from the same statement snapshot. */
    public function summaries(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $today = CarbonImmutable::now(config('app.timezone', 'UTC'))->startOfDay();
        $yesterday = $today->subDay()->startOfDay();
        $month = $today->startOfMonth();
        $dates = ['today' => $today, 'yesterday' => $yesterday, 'month' => $month];
        $range = [min($month->toDateString(), $yesterday->toDateString()), $today->toDateString()];
        $rows = DB::table(self::STATE . ' as s')->whereIn('s.machine_id', $ids)
            ->leftJoin(self::DAY . ' as d', fn ($join) => $join->on('s.machine_id', '=', 'd.machine_id')->whereBetween('d.day', $range))
            ->select('s.machine_id', 's.sampled_at', 's.started_at', 's.tx as total_tx', 's.rx as total_rx',
                's.measured as total_measured', 's.partial as total_partial', 'd.day', 'd.rx', 'd.tx',
                'd.partial', 'd.measured', 'd.estimated_day', 'd.estimated_month')
            ->get()->groupBy('machine_id');
        $result = [];
        foreach ($rows as $days) {
            $state = $days->first();
            $stats = ['started_at' => (int) $state->started_at, 'sampled_at' => (int) $state->sampled_at];
            foreach ($dates as $key => $start) {
                $date = $start->toDateString();
                $period = $days->filter(fn ($r) => $key === 'month' ? $r->day >= $date : $r->day === $date);
                $partial = $state->started_at > $start->timestamp || $period->contains('partial', true)
                    || ($key === 'yesterday' && $state->sampled_at < $today->timestamp);
                $stats[$key] = $period->contains('measured', true)
                    ? self::amount((int) $period->sum('tx'), (int) $period->sum('rx'), $period->contains($key === 'month' ? 'estimated_month' : 'estimated_day', true), $partial)
                    : null;
            }
            $stats['total'] = $state->total_measured ? self::amount((int) $state->total_tx, (int) $state->total_rx, false, (bool) $state->total_partial) : null;
            $result[$state->machine_id] = $stats;
        }
        return $result;
    }

    private static function amount(int $tx, int $rx, bool $estimated, bool $partial): array
    {
        return ['upload' => $tx, 'download' => $rx, 'total' => $tx + $rx, 'estimated' => $estimated, 'partial' => $partial];
    }
}
