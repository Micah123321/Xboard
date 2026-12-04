import type { AdminNodeGfwStatistics, AdminNodeItem, AdminPlanListItem, AdminSubscriptionLabel, TrafficAmount } from '@/types/api'

export type NodeRelationFilter = 'all' | 'parent' | 'child'
export type NodeGfwFilter = 'all' | 'normal' | 'blocked' | 'partial' | 'failed' | 'unchecked' | 'checking' | 'inherited'
export type NodeStatusFilter = 'all' | 'online' | 'offline'
export type NodeVisibilityFilter = 'all' | 'visible' | 'hidden'

export interface NodeStatusMeta {
  label: string
  dotClass: 'online' | 'pending' | 'offline' | 'disabled'
  tagType: 'success' | 'warning' | 'danger' | 'info'
}

type NodeStatusClass = NodeStatusMeta['dotClass']

export interface NodeBandwidthDetail {
  enabled: boolean
  suspended: boolean
  label: string
  tagType: NodeStatusMeta['tagType']
  speed: string
  checkedAt: string
  error: string | null
  lowCount: number
  successCount: number
}

export interface NodeGfwMeta {
  label: string
  searchText: string
  tagType: 'success' | 'warning' | 'danger' | 'info' | 'primary'
  tone: 'normal' | 'blocked' | 'partial' | 'failed' | 'unchecked' | 'checking'
  inherited: boolean
}

export interface NodeTrafficDetail {
  key: 'today' | 'yesterday' | 'month' | 'total'
  label: string
  upload: string
  download: string
  total: string
  quality?: string
}

export interface NodeTrafficLimitDetail {
  accountingLabel: string
  enabled: boolean
  used: string
  limit: string
  percent: number
  statusLabel: string
  tagType: 'success' | 'warning' | 'danger' | 'info'
  nextReset: string
}

export interface NodeGfwStatisticDetail {
  key: 'blocked_count' | 'average_duration' | 'last_duration' | 'max_duration' | 'min_duration'
  label: string
  value: string
  hint?: string
}

type TrafficAmountLike = {
  upload?: number | string | null
  download?: number | string | null
  total?: number | string | null
}

const NODE_TYPE_LABELS: Record<string, string> = {
  shadowsocks: 'Shadowsocks',
  trojan: 'Trojan',
  vmess: 'VMess',
  vless: 'VLess',
  hysteria: 'Hysteria',
  tuic: 'TUIC',
  anytls: 'AnyTLS',
  socks: 'SOCKS',
  http: 'HTTP',
  naive: 'Naive',
  mieru: 'Mieru',
  snell: 'Snell',
}

const TRAFFIC_UNITS = ['B', 'KB', 'MB', 'GB', 'TB', 'PB']

function normalizeText(value: unknown): string {
  return String(value ?? '').trim().toLowerCase()
}

function normalizeTrafficValue(value: unknown): number {
  const normalized = Number(value)
  return Number.isFinite(normalized) && normalized > 0 ? normalized : 0
}

function normalizeOptionalTrafficValue(value: unknown): number | null {
  if (value === null || value === undefined || value === '') {
    return null
  }

  const normalized = Number(value)
  return Number.isFinite(normalized) && normalized >= 0 ? normalized : null
}

function normalizeTrafficAmount(amount?: TrafficAmountLike | null): TrafficAmount {
  const upload = normalizeTrafficValue(amount?.upload)
  const download = normalizeTrafficValue(amount?.download)
  const total = normalizeTrafficValue(amount?.total) || upload + download

  return { upload, download, total }
}

export function formatTrafficBytes(value?: number | string | null): string {
  let amount = normalizeTrafficValue(value)
  let unitIndex = 0

  while (amount >= 1024 && unitIndex < TRAFFIC_UNITS.length - 1) {
    amount /= 1024
    unitIndex += 1
  }

  if (unitIndex === 0) {
    return `${Math.round(amount)} B`
  }

  return `${amount >= 100 ? amount.toFixed(0) : amount.toFixed(2)} ${TRAFFIC_UNITS[unitIndex]}`
}

export function getNodeTypeLabel(type: string): string {
  const normalized = normalizeText(type)
  return NODE_TYPE_LABELS[normalized] ?? String(type || '未知协议').toUpperCase()
}

export function getNodeStatusMeta(node: AdminNodeItem): NodeStatusMeta {
  if (node.enabled === false) {
    return {
      label: '已停用',
      dotClass: 'disabled',
      tagType: 'info',
    }
  }

  if (node.available_status === 2) {
    return {
      label: '在线',
      dotClass: 'online',
      tagType: 'success',
    }
  }

  if (node.available_status === 1) {
    return {
      label: '待同步',
      dotClass: 'pending',
      tagType: 'warning',
    }
  }

  return {
    label: '离线',
    dotClass: 'offline',
    tagType: 'danger',
  }
}

export function getNodeBandwidthDetail(node: Pick<AdminNodeItem, 'bandwidth_check_enabled' | 'bandwidth_health'>): NodeBandwidthDetail {
  const enabled = node.bandwidth_check_enabled === true
  const health = node.bandwidth_health
  const suspended = enabled && (health?.suspended === true || health?.status === 'suspended')
  const error = health?.error || null
  const mbps = health?.mbps
  const checkedAt = health?.checked_at
  const checkedDate = typeof checkedAt === 'number' && checkedAt > 0 ? new Date(checkedAt * 1000) : null
  let label = enabled ? '带宽待检测' : '带宽检测已关闭'
  let tagType: NodeBandwidthDetail['tagType'] = 'info'
  if (suspended) {
    label = '带宽不足 · 已停用'
    tagType = 'danger'
  } else if (enabled && error) {
    label = '带宽检测异常'
    tagType = 'warning'
  } else if (enabled && health?.status === 'suspect') {
    label = '带宽偏低 · 待确认'
    tagType = 'warning'
  } else if (enabled && health?.status === 'healthy') {
    label = '带宽正常'
    tagType = 'success'
  }
  return {
    enabled, suspended, label, tagType, error,
    speed: error ? '测速异常' : typeof mbps === 'number' && Number.isFinite(mbps) && mbps >= 0 ? `${mbps.toFixed(2)} Mbps` : '暂无测速数据',
    checkedAt: checkedDate && Number.isFinite(checkedDate.getTime()) ? checkedDate.toLocaleString() : '未检测',
    lowCount: health?.low_count ?? 0,
    successCount: health?.success_count ?? 0,
  }
}

export function getNodeVisibilityDisabledReason(node: Pick<AdminNodeItem, 'auto_online' | 'gfw_check_enabled' | 'gfw_auto_hidden' | 'bandwidth_check_enabled' | 'bandwidth_health'>): string {
  const reasons: string[] = []
  if (getNodeBandwidthDetail(node).suspended) reasons.push('带宽不足已自动停用；关闭带宽检测并保存可解除该节点的带宽阻断。')
  if (node.auto_online) reasons.push('已由自动上线托管，后台会按在线状态同步显示。')
  if (node.gfw_auto_hidden && node.gfw_check_enabled !== false) reasons.push('墙检测已自动隐藏；关闭墙检测托管可解除墙状态自动显隐。')
  return reasons.join(' ')
}

export function getNodeGfwMeta(node: AdminNodeItem): NodeGfwMeta {
  const status = normalizeText(node.gfw_check?.status || 'unchecked')
  const inherited = Boolean(node.gfw_check?.inherited)
  const inheritedPrefix = inherited ? '随父节点 · ' : ''

  if (status === 'normal') {
    return {
      label: `${inheritedPrefix}正常`,
      searchText: `${inherited ? '随父节点 继承 ' : ''}正常 未被墙 墙正常 gfw normal`,
      tagType: 'success',
      tone: 'normal',
      inherited,
    }
  }

  if (status === 'blocked') {
    return {
      label: `${inheritedPrefix}疑似被墙`,
      searchText: `${inherited ? '随父节点 继承 ' : ''}被墙 疑似被墙 gfw blocked`,
      tagType: 'danger',
      tone: 'blocked',
      inherited,
    }
  }

  if (status === 'partial') {
    return {
      label: `${inheritedPrefix}部分异常`,
      searchText: `${inherited ? '随父节点 继承 ' : ''}异常 部分异常 gfw partial`,
      tagType: 'warning',
      tone: 'partial',
      inherited,
    }
  }

  if (status === 'failed') {
    return {
      label: `${inheritedPrefix}检测失败`,
      searchText: `${inherited ? '随父节点 继承 ' : ''}失败 检测失败 异常 gfw failed`,
      tagType: 'danger',
      tone: 'failed',
      inherited,
    }
  }

  if (status === 'pending') {
    return {
      label: `${inheritedPrefix}等待节点领取`,
      searchText: `${inherited ? '随父节点 继承 ' : ''}等待节点领取 等待检测 gfw pending`,
      tagType: 'primary',
      tone: 'checking',
      inherited,
    }
  }

  if (status === 'checking') {
    return {
      label: `${inheritedPrefix}检测中`,
      searchText: `${inherited ? '随父节点 继承 ' : ''}检测中 正在检测 gfw checking`,
      tagType: 'primary',
      tone: 'checking',
      inherited,
    }
  }

  return {
    label: inherited ? '随父节点 · 未检测' : '未检测',
    searchText: `${inherited ? '随父节点 继承 ' : ''}未检测 unchecked`,
    tagType: 'info',
    tone: 'unchecked',
    inherited,
  }
}

export function getNodeGfwTooltip(node: AdminNodeItem): string {
  const meta = getNodeGfwMeta(node)
  const source = node.gfw_check?.source_node_id
  const checkedAt = node.gfw_check?.checked_at
    ? new Date(Number(node.gfw_check.checked_at) * 1000).toLocaleString()
    : ''
  const actionAt = node.gfw_auto_action_at
    ? new Date(Number(node.gfw_auto_action_at) * 1000).toLocaleString()
    : ''
  const sourceText = meta.inherited && source ? `，来源父节点 #${source}` : ''
  const timeText = checkedAt ? `，检测时间 ${checkedAt}` : ''
  const autoText = node.gfw_auto_hidden ? `，已自动隐藏${actionAt ? `（${actionAt}）` : ''}` : ''
  const errorText = node.gfw_check?.error_message ? `，错误：${node.gfw_check.error_message}` : ''

  return `${meta.label}${sourceText}${timeText}${autoText}${errorText}`
}

function isNodeOnlineStatus(status: NodeStatusClass): boolean {
  return status === 'online' || status === 'pending'
}

export function getNodeIdLabel(node: AdminNodeItem): string {
  return node.parent_id ? `${node.id} → ${node.parent_id}` : String(node.id)
}

function formatNodeEndpoint(host: unknown, port: unknown): string {
  const normalizedHost = String(host ?? '').trim() || '--'
  const normalizedPort = String(port ?? '--')
  const displayHost = normalizedHost.includes(':') && !normalizedHost.startsWith('[')
    ? `[${normalizedHost}]`
    : normalizedHost

  return displayHost + ':' + normalizedPort
}

function dedupeNodeEndpoints(primary: string, addresses: string[]): string[] {
  const seen = new Set([primary.toLowerCase()])

  return addresses.filter((address) => {
    const key = address.toLowerCase()
    if (seen.has(key)) return false
    seen.add(key)
    return true
  })
}

export function getNodeAddress(node: AdminNodeItem): { primary: string; secondary: string; alternatives: string[] } {
  const publicPort = node.server_port ?? node.port ?? '--'
  const innerPort = node.port ?? node.server_port ?? '--'
  const primary = formatNodeEndpoint(node.host, publicPort)
  const alternatives = node.entry_points_enabled === true
    ? dedupeNodeEndpoints(primary, (node.entry_points ?? []).map((entry) => formatNodeEndpoint(entry.host, entry.port)))
    : []

  return {
    primary,
    secondary: '内部端口 ' + innerPort,
    alternatives,
  }
}

export function formatNodeRate(rate?: number | null): string {
  const normalized = Number.isFinite(Number(rate)) ? Number(rate) : 1
  return `${normalized.toFixed(2)} x`
}

const trafficPeriods = [
  ['today', '今日'], ['yesterday', '昨日'], ['month', '本月'], ['total', '累计'],
] as const

export function getMachineTrafficDetails(node: AdminNodeItem): NodeTrafficDetail[] {
  return trafficPeriods.map(([key, label]) => {
    const period = node.machine_traffic_stats?.[key]
    return {
      key, label,
      upload: period ? formatTrafficBytes(period.upload) : '—',
      download: period ? formatTrafficBytes(period.download) : '—',
      total: period ? formatTrafficBytes(period.total) : '—',
      quality: period ? [period.estimated && '估算', period.partial && '部分缺测'].filter(Boolean).join(' · ') : '缺测',
    }
  })
}

export function getNodeTrafficDetails(node: AdminNodeItem): NodeTrafficDetail[] {
  const stats = node.traffic_stats
  const totalFallback = normalizeTrafficAmount({
    upload: node.u ?? 0,
    download: node.d ?? 0,
  })

  return trafficPeriods.map(([key, label]) => {
    const amount = normalizeTrafficAmount(stats?.[key] ?? (key === 'total' ? totalFallback : null))
    return {
      key, label,
      upload: formatTrafficBytes(amount.upload),
      download: formatTrafficBytes(amount.download),
      total: formatTrafficBytes(amount.total),
    }
  })
}

export function getNodeTrafficLimitDetail(node: AdminNodeItem): NodeTrafficLimitDetail {
  const snapshot = node.traffic_limit_snapshot
  const accountingMode = snapshot?.accounting_mode ?? node.traffic_limit_accounting_mode ?? 'proxy'
  const reportedMetrics = node.metrics?.traffic_limit
  const metrics = (reportedMetrics?.accounting_mode ?? 'proxy') === accountingMode ? reportedMetrics : undefined
  const limit = normalizeOptionalTrafficValue(snapshot?.limit)
    ?? normalizeOptionalTrafficValue(metrics?.limit)
    ?? normalizeTrafficValue(node.transfer_enable)
  const used = normalizeOptionalTrafficValue(snapshot?.used)
    ?? normalizeOptionalTrafficValue(metrics?.used)
    ?? (accountingMode === 'proxy' ? normalizeTrafficValue(node.u) + normalizeTrafficValue(node.d) : null)
  const status = normalizeText(snapshot ? snapshot.status : metrics?.status || node.traffic_limit_status)
  const suspended = snapshot ? Boolean(snapshot.suspended) || status === 'suspended' : Boolean(metrics?.suspended) || status === 'suspended'
  const nextResetAt = normalizeOptionalTrafficValue(snapshot?.next_reset_at)
    ?? normalizeOptionalTrafficValue(metrics?.next_reset_at)
    ?? normalizeTrafficValue(node.traffic_limit_next_reset_at)
  const percent = limit > 0 ? Math.min(100, Math.round(((used ?? 0) / limit) * 100)) : 0
  const enabled = (snapshot ? Boolean(snapshot.enabled) : Boolean(node.traffic_limit_enabled)) && limit > 0

  let statusLabel = '未启用'
  let tagType: NodeTrafficLimitDetail['tagType'] = 'info'
  if (enabled) {
    if (suspended) {
      statusLabel = '已限额'
      tagType = 'danger'
    } else if (percent >= 90) {
      statusLabel = '接近额度'
      tagType = 'warning'
    } else {
      statusLabel = '正常'
      tagType = 'success'
    }
  }

  return {
    enabled,
    accountingLabel: accountingMode === 'bidirectional' ? '双向估算' : '代理流量',
    used: used === null ? '待同步' : `${Number((used / 1073741824).toFixed(2))} GiB`,
    limit: `${Number((limit / 1073741824).toFixed(2))} GiB`,
    percent,
    statusLabel,
    tagType,
    nextReset: formatTimestamp(nextResetAt),
  }
}

export function getNodeGfwStatisticDetails(node: AdminNodeItem): NodeGfwStatisticDetail[] {
  const statistics = normalizeGfwStatistics(node.gfw_check?.statistics)

  return [
    {
      key: 'blocked_count',
      label: '总共被墙',
      value: `${statistics.blocked_count} 次`,
    },
    {
      key: 'average_duration',
      label: '平均时长',
      value: formatGfwDurationDays(statistics.average_duration_seconds),
    },
    {
      key: 'last_duration',
      label: '最后一次',
      value: formatGfwDurationDays(statistics.last_duration_seconds),
      hint: statistics.current_blocked ? '当前仍被墙' : undefined,
    },
    {
      key: 'max_duration',
      label: '最长时长',
      value: formatGfwDurationDays(statistics.max_duration_seconds),
    },
    {
      key: 'min_duration',
      label: '最短时长',
      value: formatGfwDurationDays(statistics.min_duration_seconds),
    },
  ]
}

function normalizeGfwStatistics(statistics?: AdminNodeGfwStatistics | null): Required<AdminNodeGfwStatistics> {
  return {
    blocked_count: Math.max(0, Math.trunc(Number(statistics?.blocked_count ?? 0)) || 0),
    average_duration_seconds: normalizeOptionalDurationSeconds(statistics?.average_duration_seconds),
    last_duration_seconds: normalizeOptionalDurationSeconds(statistics?.last_duration_seconds),
    max_duration_seconds: normalizeOptionalDurationSeconds(statistics?.max_duration_seconds),
    min_duration_seconds: normalizeOptionalDurationSeconds(statistics?.min_duration_seconds),
    current_blocked: Boolean(statistics?.current_blocked),
  }
}

function normalizeOptionalDurationSeconds(value?: number | string | null): number | null {
  if (value === null || value === undefined || value === '') {
    return null
  }

  const normalized = Number(value)
  return Number.isFinite(normalized) && normalized >= 0 ? normalized : null
}

function formatGfwDurationDays(value?: number | string | null): string {
  const seconds = normalizeOptionalDurationSeconds(value)
  if (seconds === null) {
    return '--'
  }

  const days = seconds / 86400
  if (days <= 0) {
    return '0 天'
  }

  if (days < 1) {
    return `${Math.max(days, 0.01).toFixed(2)} 天`
  }

  if (days < 10) {
    return `${days.toFixed(1)} 天`
  }

  return `${Math.round(days)} 天`
}

function formatTimestamp(value: number): string {
  if (!value) return '未设置'
  return new Date(value * 1000).toLocaleString('zh-CN', {
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  })
}

export function getNodePlanRestrictionDetail(
  node: AdminNodeItem,
  plans: readonly (Pick<AdminPlanListItem, 'id' | 'name'> & { show?: boolean })[],
  labels?: readonly AdminSubscriptionLabel[],
  errors: { labels?: string; plans?: string } = {},
) {
  const labelId = node.subscription_label_id === undefined ? node.subscription_label?.id : node.subscription_label_id
  if (labelId != null) {
    const label = labels === undefined ? node.subscription_label : labels.find((item) => item.id === labelId)
    if (!label) {
      const pending = Boolean(errors.labels)
      return {
        enabled: true, label: pending ? '订阅标签 #' + labelId + ' · 信息待重试' : '标签 #' + labelId + ' 已不存在 · 无人可用',
        tooltip: pending ? '标签信息加载失败，当前绑定保留，请重试' : '绑定的订阅标签已不存在，无人可用；请解绑或更换标签',
        tagType: pending ? 'warning' as const : 'danger' as const, planNames: [] as string[],
      }
    }
    const names = label.plan_ids.map((id) => {
      const plan = plans.find((item) => item.id === id)
      return plan ? plan.name + (plan.show === false ? '（隐藏）' : '') : '套餐 #' + id + (errors.plans ? '（信息待重试）' : '（已删除）')
    })
    const empty = !label.plan_ids.length || (!errors.plans && !label.plan_ids.some((id) => plans.some((plan) => plan.id === id)))
    return {
      enabled: true, label: '订阅标签 · ' + label.name + (empty ? ' · 无人可用' : ''),
      tooltip: '按标签套餐分配：' + (names.join('、') || '未绑定套餐，无人可用') + '；清除标签后恢复原节点规则',
      tagType: empty ? 'danger' as const : 'primary' as const, planNames: names,
    }
  }
  const enabled = node.plan_restriction_enabled === true
  const ids = [...new Set(node.allowed_plan_ids ?? [])]
  const names = ids.map((id) => plans.find((plan) => plan.id === id)?.name ?? ('套餐 #' + id + (errors.plans ? '（信息待重试）' : '（已删除）')))
  return {
    enabled,
    label: enabled ? (ids.length ? '套餐限制 · ' + ids.length + ' 个' : '未配置套餐 · 无人可用') : '沿用权限组',
    tooltip: enabled ? (names.length ? '仅以下套餐可用：' + names.join('、') : '已启用套餐限制但未选择套餐，无人可用') : '按权限组分配节点',
    tagType: enabled && ids.length === 0 ? 'danger' as const : 'info' as const,
    planNames: enabled ? names : [],
  }
}

export function getNodeGroupNames(node: AdminNodeItem): string[] {
  return (node.groups ?? [])
    .map((group) => group.name)
    .filter(Boolean)
}

export function buildNodeTypeOptions(nodes: AdminNodeItem[]): Array<{ label: string; value: string }> {
  const uniqueTypes = [...new Set(nodes.map((node) => normalizeText(node.type)).filter(Boolean))]
  return uniqueTypes.map((value) => ({
    value,
    label: getNodeTypeLabel(value),
  }))
}

function buildNodeSearchText(node: AdminNodeItem): string {
  return [
    node.id,
    node.parent_id,
    node.name,
    node.host,
    node.port,
    node.server_port,
    getNodeTypeLabel(node.type),
    node.auto_online ? '自动上线 自动托管 auto online' : '',
    node.traffic_limit_enabled ? '流量限额 月流量 超额下线 traffic limit quota' : '',
    node.traffic_limit_status === 'suspended' ? '限额下线 已限额 suspended quota exceeded' : '',
    node.gfw_check_enabled === false ? '关闭墙检测 关闭自动墙检 gfw disabled' : '自动墙检 墙检测托管 gfw enabled',
    node.gfw_auto_hidden ? '自动隐藏 墙检测隐藏 疑似被墙已隐藏 gfw auto hidden' : '',
    getNodeGfwMeta(node).searchText,
    ...getNodeGroupNames(node),
  ]
    .map((item) => String(item ?? '').trim())
    .filter(Boolean)
    .join(' ')
    .toLowerCase()
}

export function filterNodes(
  nodes: AdminNodeItem[],
  keyword: string,
  typeFilter: string,
  groupFilter: string,
  statusFilter: NodeStatusFilter = 'all',
  visibilityFilter: NodeVisibilityFilter = 'all',
  relationFilter: NodeRelationFilter = 'all',
  gfwFilter: NodeGfwFilter = 'all',
): AdminNodeItem[] {
  const normalizedKeyword = normalizeText(keyword)
  const normalizedType = normalizeText(typeFilter)
  const normalizedGroup = normalizeText(groupFilter)
  const normalizedStatus = normalizeText(statusFilter)
  const normalizedVisibility = normalizeText(visibilityFilter)
  const normalizedRelation = normalizeText(relationFilter)
  const normalizedGfw = normalizeText(gfwFilter)

  return nodes.filter((node) => {
    if (normalizedKeyword && !buildNodeSearchText(node).includes(normalizedKeyword)) {
      return false
    }

    if (normalizedType !== '' && normalizedType !== 'all' && normalizeText(node.type) !== normalizedType) {
      return false
    }

    if (normalizedGroup !== '' && normalizedGroup !== 'all') {
      const belongsToGroup = (node.groups ?? []).some((group) => String(group.id) === normalizedGroup)
      if (!belongsToGroup) {
        return false
      }
    }

    const nodeStatus = getNodeStatusMeta(node).dotClass
    if (normalizedStatus === 'online' && !isNodeOnlineStatus(nodeStatus)) {
      return false
    }

    if (normalizedStatus === 'offline' && nodeStatus !== 'offline') {
      return false
    }

    if (normalizedVisibility === 'visible' && !Boolean(node.show)) {
      return false
    }

    if (normalizedVisibility === 'hidden' && Boolean(node.show)) {
      return false
    }

    if (normalizedRelation === 'parent' && node.parent_id) {
      return false
    }

    if (normalizedRelation === 'child' && !node.parent_id) {
      return false
    }

    const gfwMeta = getNodeGfwMeta(node)
    if (normalizedGfw === 'inherited' && !gfwMeta.inherited) {
      return false
    }

    if (normalizedGfw !== '' && normalizedGfw !== 'all' && normalizedGfw !== 'inherited' && gfwMeta.tone !== normalizedGfw) {
      return false
    }

    return true
  })
}

export function countOnlineNodes(nodes: AdminNodeItem[]): number {
  return nodes.filter((node) => isNodeOnlineStatus(getNodeStatusMeta(node).dotClass)).length
}

export function countVisibleNodes(nodes: AdminNodeItem[]): number {
  return nodes.filter((node) => Boolean(node.show)).length
}

export function countAutoOnlineNodes(nodes: AdminNodeItem[]): number {
  return nodes.filter((node) => Boolean(node.auto_online)).length
}

export function countAutoGfwCheckNodes(nodes: AdminNodeItem[]): number {
  return nodes.filter((node) => !node.parent_id && node.gfw_check_enabled !== false).length
}
