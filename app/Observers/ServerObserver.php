<?php

namespace App\Observers;

use App\Models\Server;
use App\Services\NodeSyncService;

class ServerObserver
{
    public bool $afterCommit = true;

    public function created(Server $server): void
    {
        $this->notifyMachineNodesChanged($server->machine_id);
        $this->notifyChildRateParent($server);
    }

    public function updated(Server $server): void
    {
        if ($server->wasChanged(['group_ids', 'plan_restriction_enabled', 'allowed_plan_ids', 'subscription_label_id'])) {
            NodeSyncService::notifyFullSync($server->id);
        } elseif ($server->wasChanged([
            'server_port',
            'protocol_settings',
            'type',
            'route_ids',
            'custom_outbounds',
            'custom_routes',
            'cert_config',
            'transfer_enable',
            'traffic_limit_enabled',
            'traffic_limit_accounting_mode',
            'traffic_limit_reset_day',
            'traffic_limit_reset_time',
            'traffic_limit_timezone',
            'traffic_limit_last_reset_at',
            'traffic_limit_next_reset_at',
        ])) {
            NodeSyncService::notifyConfigUpdated($server->id);
        }

        if ($server->wasChanged(['parent_id', 'child_rate_enabled', 'show', 'enabled', 'group_ids',
            'plan_restriction_enabled', 'allowed_plan_ids', 'subscription_label_id', 'protocol_settings',
            'transfer_enable', 'traffic_limit_status'])) {
            $this->notifyChildRateParent($server);
        }
        if ($server->wasChanged(['machine_id', 'enabled', 'bandwidth_check_enabled', 'child_rate_enabled'])) {
            $this->notifyMachineChange(
                $server->machine_id,
                $server->getOriginal('machine_id')
            );
        }
    }

    public function deleted(Server $server): void
    {
        $this->notifyMachineChange(null, $server->getOriginal('machine_id') ?: $server->machine_id);
        $this->notifyChildRateParent($server);
    }

    private function notifyChildRateParent(Server $server): void
    {
        foreach (array_unique(array_filter([$server->parent_id, $server->getOriginal('parent_id')])) as $parentId) {
            NodeSyncService::notifyFullSync((int) $parentId);
        }
    }

    private function notifyMachineChange(?int $newMachineId, ?int $oldMachineId): void
    {
        $notified = [];

        if ($newMachineId) {
            NodeSyncService::notifyMachineNodesChanged($newMachineId);
            $notified[] = $newMachineId;
        }

        if ($oldMachineId && !in_array($oldMachineId, $notified, true)) {
            NodeSyncService::notifyMachineNodesChanged($oldMachineId);
        }
    }

    private function notifyMachineNodesChanged(?int $machineId): void
    {
        if ($machineId) {
            NodeSyncService::notifyMachineNodesChanged($machineId);
        }
    }
}
