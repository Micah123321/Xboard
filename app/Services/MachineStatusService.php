<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\ServerMachine;
use App\Models\ServerMachineLoadHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class MachineStatusService
{
    public static function rules(): array
    {
        return [
            'mem' => 'required|array',
            'swap' => 'nullable|array',
            'disk' => 'nullable|array',
            'net' => 'nullable|array',
            'cpu' => 'required|numeric|min:0|max:100',
            'mem.total' => 'required|integer|min:0',
            'mem.used' => 'required|integer|min:0',
            'swap.total' => 'nullable|integer|min:0',
            'swap.used' => 'nullable|integer|min:0',
            'disk.total' => 'nullable|integer|min:0',
            'disk.used' => 'nullable|integer|min:0',
            'net.in_speed' => 'nullable|numeric|min:0',
            'net.out_speed' => 'nullable|numeric|min:0',
            'net.counters' => 'sometimes|required|array:boot_id,sampled_at,interfaces',
            'net.counters.boot_id' => 'required_with:net.counters|string|max:128',
            'net.counters.sampled_at' => 'required_with:net.counters|integer|min:1|max:' . (time() + 30),
            'net.counters.interfaces' => 'required_with:net.counters|array|list|min:1|max:128',
            'net.counters.interfaces.*' => 'required|array:name,rx_bytes,tx_bytes',
            'net.counters.interfaces.*.name' => 'required|string|distinct:strict|max:128',
            'net.counters.interfaces.*.rx_bytes' => 'required|integer|min:0',
            'net.counters.interfaces.*.tx_bytes' => 'required|integer|min:0',
        ];
    }

    public function validate(array $payload, array $extraRules = []): array
    {
        return Validator::make($payload, $extraRules + self::rules())->validate();
    }

    /** Store validated status and counters together, including when called by host enrollment. */
    public function record(ServerMachine $machine, array $data): void
    {
        DB::transaction(function () use ($machine, $data): void {
            $machine = ServerMachine::whereKey($machine->id)->lockForUpdate()->first();
            if (!$machine || !$machine->is_active) {
                throw new ApiException('Machine not found or disabled', 403);
            }
            $this->store($machine, $data);
        }, 3);
    }

    private function store(ServerMachine $machine, array $data): void
    {
        $recordedAt = now()->timestamp;

        if ($counters = data_get($data, 'net.counters')) {
            $sampledAt = DB::table('v2_machine_traffic_state')
                ->where('machine_id', $machine->id)->value('sampled_at');
            // The machine row remains locked through this check and the ledger update.
            if ($sampledAt !== null && (int) $sampledAt >= (int) $counters['sampled_at']) {
                $machine->forceFill(['last_seen_at' => $recordedAt])->save();
                return;
            }
            app(MachineTrafficService::class)->record((int) $machine->id, $counters);
        }

        $loadStatus = [
            'cpu' => (float) data_get($data, 'cpu'),
            'mem' => [
                'total' => (int) data_get($data, 'mem.total'),
                'used' => (int) data_get($data, 'mem.used'),
            ],
            'swap' => [
                'total' => (int) data_get($data, 'swap.total', 0),
                'used' => (int) data_get($data, 'swap.used', 0),
            ],
            'disk' => [
                'total' => (int) data_get($data, 'disk.total', 0),
                'used' => (int) data_get($data, 'disk.used', 0),
            ],
            'updated_at' => $recordedAt,
        ];

        $netInSpeed = data_get($data, 'net.in_speed');
        $netOutSpeed = data_get($data, 'net.out_speed');

        if ($netInSpeed !== null && $netOutSpeed !== null) {
            $loadStatus['net'] = [
                'in_speed' => (float) $netInSpeed,
                'out_speed' => (float) $netOutSpeed,
            ];
        }

        $machine->forceFill([
            'load_status' => $loadStatus,
            'last_seen_at' => $recordedAt,
        ])->save();

        $historyData = [
            'machine_id' => $machine->id,
            'cpu' => (float) data_get($data, 'cpu'),
            'mem_total' => (int) data_get($data, 'mem.total'),
            'mem_used' => (int) data_get($data, 'mem.used'),
            'disk_total' => (int) data_get($data, 'disk.total', 0),
            'disk_used' => (int) data_get($data, 'disk.used', 0),
            'recorded_at' => $recordedAt,
        ];

        if ($netInSpeed !== null && $netOutSpeed !== null) {
            $historyData['net_in_speed'] = (float) $netInSpeed;
            $historyData['net_out_speed'] = (float) $netOutSpeed;
        }

        ServerMachineLoadHistory::create($historyData);

        // Time-based cleanup: keep 24h of data, runs on ~5% of requests
        if (random_int(1, 20) === 1) {
            ServerMachineLoadHistory::query()
                ->where('machine_id', $machine->id)
                ->where('recorded_at', '<', now()->subDay()->timestamp)
                ->delete();
        }
    }
}
