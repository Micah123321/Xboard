<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Server;
use App\Models\ServerMachine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class NodeHostService
{
    /** host_id is a host identity, never an authentication credential. */
    public function report(Server $authenticatedNode, array $payload): ServerMachine
    {
        $status = app(MachineStatusService::class);
        $data = $status->validate($payload, [
            'host_id' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);

        for ($attempt = 0; ; $attempt++) {
            try {
                return DB::transaction(function () use ($authenticatedNode, $data, $status): ServerMachine {
                    // Re-read under lock: the middleware snapshot may predate another enrollment.
                    $node = Server::whereKey($authenticatedNode->getKey())->lockForUpdate()->first();
                    if (!$node || !$node->enabled) {
                        throw new ApiException('Node not found or disabled', 403);
                    }
                    if (!array_key_exists('host_machine_id', $node->getAttributes())) {
                        throw new \LogicException('Host identity migration is required');
                    }
                    $hostId = $data['host_id'];
                    $machineId = $node->host_machine_id ?? $node->machine_id;
                    if ($machineId) {
                        $machine = ServerMachine::whereKey($machineId)->lockForUpdate()->first();
                        if (!$machine) {
                            throw new ApiException('Node machine binding is missing', 409);
                        }
                        if (!$machine->is_active) {
                            throw new ApiException('Machine is disabled', 403);
                        }
                        if ($machine->host_id !== null && $machine->host_id !== $hostId) {
                            throw new ApiException('Node is already bound to a different host', 409);
                        }
                        if ($machine->host_id === null) {
                            $owner = ServerMachine::where('host_id', $hostId)->lockForUpdate()->first();
                            if ($owner && $owner->id !== $machine->id) {
                                throw new ApiException('Host is already bound to a different machine', 409);
                            }
                            $machine->forceFill(['host_id' => $hostId])->save();
                        }
                    } else {
                        $machine = ServerMachine::where('host_id', $hostId)->lockForUpdate()->first();
                        if (!$machine) {
                            $machine = ServerMachine::create([
                                'name' => 'Host ' . substr($hostId, 0, 12),
                                'host_id' => $hostId,
                                'token' => ServerMachine::generateToken(),
                                'is_active' => true,
                            ]);
                        }
                        if (!$machine->is_active) {
                            throw new ApiException('Machine is disabled', 403);
                        }
                    }
                    if ($node->host_machine_id === null) {
                        // Host accounting must not enroll the node in machine-agent control.
                        $node->forceFill(['host_machine_id' => $machine->id])->save();
                    }
                    $status->record($machine, $data);
                    return $machine;
                }, 3);
            } catch (UniqueConstraintViolationException $e) {
                // Retry the entire rolled-back transaction to see the winning host row.
                if ($attempt >= 2) {
                    throw $e;
                }
            }
        }
    }
}
