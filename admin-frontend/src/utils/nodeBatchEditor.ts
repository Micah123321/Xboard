import type { AdminNodeBatchUpdatePayload } from '@/types/api'

export interface NodeBatchEditForm {
  updateHost: boolean
  host: string
  updateRate: boolean
  rate: number
  updateGroups: boolean
  groupIds: number[]
  updateChildRate: boolean
  childRateEnabled: boolean
  updateEntryPoints: boolean
  entryPointsEnabled: boolean
  updateShow: boolean
  show: boolean
  updateCooldown: boolean
  autoOnlineCooldownEnabled: boolean
  updateTcpCheck: boolean
  tcpCheckEnabled: boolean
  updateEnabled: boolean
  enabled: boolean
  updateAutoOnline: boolean
  autoOnline: boolean
  updateGfwCheck: boolean
  gfwCheckEnabled: boolean
  updateBandwidthCheck: boolean
  bandwidthCheckEnabled: boolean
  updateSubscriptionLabel: boolean
  labelAction: 'assign' | 'clear'
  subscriptionLabelId: number | null
}

export function createNodeBatchEditForm(): NodeBatchEditForm {
  return {
    updateSubscriptionLabel: false, labelAction: 'assign', subscriptionLabelId: null,
    updateHost: false, host: '', updateRate: false, rate: 1,
    updateGroups: false, groupIds: [],
    updateChildRate: false, childRateEnabled: false,
    updateEntryPoints: false, entryPointsEnabled: false,
    updateShow: false, show: false,
    updateAutoOnline: false, autoOnline: true,
    updateCooldown: false, autoOnlineCooldownEnabled: false,
    updateGfwCheck: false, gfwCheckEnabled: true,
    updateTcpCheck: false, tcpCheckEnabled: false,
    updateBandwidthCheck: false, bandwidthCheckEnabled: false,
    updateEnabled: false, enabled: true,
  }
}

export function buildNodeBatchEditPayload(form: NodeBatchEditForm): Omit<AdminNodeBatchUpdatePayload, 'ids'> {
  return {
    ...(form.updateHost ? { host: form.host.trim() } : {}),
    ...(form.updateRate ? { rate: Number(form.rate) } : {}),
    ...(form.updateGroups ? { group_ids: [...new Set(form.groupIds.map(String))] } : {}),
    ...(form.updateChildRate ? { child_rate_enabled: form.childRateEnabled } : {}),
    ...(form.updateEntryPoints ? { entry_points_enabled: form.entryPointsEnabled } : {}),
    ...(form.updateShow ? { show: form.show ? 1 : 0 } : {}),
    ...(form.updateCooldown ? { auto_online_cooldown_enabled: form.autoOnlineCooldownEnabled } : {}),
    ...(form.updateTcpCheck ? { tcp_check_enabled: form.tcpCheckEnabled } : {}),
    ...(form.updateEnabled ? { enabled: form.enabled } : {}),
    ...(form.updateAutoOnline ? { auto_online: form.autoOnline } : {}),
    ...(form.updateGfwCheck ? { gfw_check_enabled: form.gfwCheckEnabled } : {}),
    ...(form.updateBandwidthCheck ? { bandwidth_check_enabled: form.bandwidthCheckEnabled } : {}),
    ...(form.updateSubscriptionLabel ? { subscription_label_id: form.labelAction === 'clear' ? null : form.subscriptionLabelId } : {}),
  }
}
