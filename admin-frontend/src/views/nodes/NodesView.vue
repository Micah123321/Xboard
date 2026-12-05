<script setup lang="ts">
import PageHeader from '@/components/PageHeader.vue'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import type { TableInstance } from 'element-plus'
import {
  Connection,
  CopyDocument,
  Delete,
  MoreFilled,
  Plus,
  RefreshRight,
  Search,
  User,
} from '@element-plus/icons-vue'
import {
  batchDeleteNodes,
  batchUpdateNodes,
  checkNodeGfw,
  copyNode,
  deleteNode,
  fetchAllNodes,
  fetchNodeInstallCommand,
  fetchNodesPaginated,
  fetchNodeRoutes,
  getServerGroups,
  getPlanOptions,
  fetchSubscriptionLabels,
  sortNodes,
  updateNode,
} from '@/api/admin'
import type {
  AdminNodeBatchUpdatePayload,
  AdminNodeItem,
  NodeInstallResult,
  AdminNodeRouteItem,
  AdminPlanListItem,
  AdminServerGroupItem,
  AdminSubscriptionLabel,
  ApiResponse,
} from '@/types/api'
import { copyToClipboard } from '@/utils/clipboard'
import NodeInstallDialog from '@/components/nodes/NodeInstallDialog.vue'
import NodeBatchEditDialog from './NodeBatchEditDialog.vue'
import NodeEditorDialog from './NodeEditorDialog.vue'
import NodeSortableHeader from './NodeSortableHeader.vue'
import NodeSortDialog from './NodeSortDialog.vue'
import {
  buildNodeTypeOptions,
  countAutoGfwCheckNodes,
  countAutoOnlineNodes,
  countVisibleNodes,
  formatNodeRate,
  getNodeGfwMeta,
  getNodeGfwTooltip,
  getNodeGfwStatisticDetails,
  getNodeAddress,
  getNodeGroupNames,
  getNodePlanRestrictionDetail,
  getNodeIdLabel,
  getNodeStatusMeta,
  getNodeBandwidthDetail,
  getNodeVisibilityDisabledReason,
  getNodeTrafficLimitDetail,
  getNodeTrafficDetails,
  getMachineTrafficDetails,
  getNodeTypeLabel,
  type NodeRelationFilter,
  type NodeGfwFilter,
  type NodeStatusFilter,
  type NodeVisibilityFilter,
} from '@/utils/nodes'
import { sortNodesByOrder } from '@/utils/nodeEditor'

type NodeAction = 'edit' | 'copy' | 'pin-top' | 'delete' | 'check-gfw' | 'view-access-traffic'
type NodeDialogMode = 'create' | 'edit'
type NodeBatchEditPayload = Omit<AdminNodeBatchUpdatePayload, 'ids'>
type NodeSortField = 'id' | 'show' | 'gfw' | 'autoOnline' | 'name' | 'address' | 'online' | 'rate' | 'groups'
type NodeSortDirection = 'top' | 'bottom'
type NodeSortLabel = '默认' | '置顶' | '置底'

interface NodeSortState {
  field: NodeSortField
  direction: NodeSortDirection
}

interface NodeSortableColumn {
  field: NodeSortField
  label: string
}

const NODE_SORTABLE_COLUMNS: Record<NodeSortField, NodeSortableColumn> = {
  id: { field: 'id', label: '节点ID' },
  show: { field: 'show', label: '显隐' },
  gfw: { field: 'gfw', label: '墙检测' },
  autoOnline: { field: 'autoOnline', label: '自动上线' },
  name: { field: 'name', label: '节点' },
  address: { field: 'address', label: '地址' },
  online: { field: 'online', label: '在线人数' },
  rate: { field: 'rate', label: '倍率' },
  groups: { field: 'groups', label: '权限组' },
}

const route = useRoute()
const router = useRouter()
const tableRef = ref<TableInstance>()
const proxyTrafficNodeId = ref<number | null>(null)
const trafficTrigger = window.matchMedia('(hover: none)').matches ? 'click' : 'hover'
const sampleTime = new Intl.DateTimeFormat('zh-CN', { dateStyle: 'medium', timeStyle: 'short' })
const loading = ref(false)
const pageError = ref('')
const allNodesError = ref('')
const referenceError = ref('')
const errorMessage = computed(() => [pageError.value, allNodesError.value, referenceError.value].filter(Boolean).join('；'))
const nodes = ref<AdminNodeItem[]>([])
const allNodes = ref<AdminNodeItem[]>([])
const allNodesReady = ref(false)
const pinning = ref(false)
const totalCount = ref(0)
const groups = ref<AdminServerGroupItem[]>([])
const plans = ref<AdminPlanListItem[]>([])
const planLoadError = ref('')
const labels = ref<AdminSubscriptionLabel[]>([])
const labelsLoaded = ref(false)
const labelLoadError = ref('')
const optionsLoading = ref(false)
const routes = ref<AdminNodeRouteItem[]>([])
const keyword = ref('')
const typeFilter = ref('all')
const groupFilter = ref(getRouteGroupQuery().trim() || 'all')
const subscriptionLabelFilter = ref('all')
const statusFilter = ref<NodeStatusFilter>('all')
const visibilityFilter = ref<NodeVisibilityFilter>('all')
const relationFilter = ref<NodeRelationFilter>('all')
const gfwFilter = ref<NodeGfwFilter>('all')
const currentPage = ref(1)
const pageSize = ref(20)
const nodeSortState = ref<NodeSortState | null>(null)
const selectedNodeIds = ref<number[]>([])
const syncingSelection = ref(false)
const switchingIds = ref<number[]>([])
const autoSwitchingIds = ref<number[]>([])
const gfwSwitchingIds = ref<number[]>([])
const workingIds = ref<number[]>([])
const installLoadingId = ref<number | null>(null)
const installDialog = ref<{ name: string; result: NodeInstallResult } | null>(null)
let installController: AbortController | undefined

function canInstallNode(node: AdminNodeItem) {
  return !(Number(node.parent_id) > 0) && node.type !== 'snell'
    && (node.is_online === 0 || !node.installation_discovery?.discovered)
}

async function installNode(node: AdminNodeItem) {
  if (installLoadingId.value === node.id) return
  installController?.abort()
  const { signal } = installController = new AbortController()
  installLoadingId.value = node.id
  try {
    const result = await fetchNodeInstallCommand(node.id, undefined, signal)
    if (signal.aborted) return
    if (result.command) {
      const copied = await copyToClipboard(result.command, signal)
      if (signal.aborted) return
      if (copied) {
        ElMessage.success('安装命令已复制，请在节点实际服务器执行')
        return
      }
    } else if (!result.needs_configuration) {
      throw new Error('安装命令为空')
    }
    installDialog.value = { name: node.name, result }
  } catch {
    if (!signal.aborted) ElMessage.error('获取安装命令失败，请重试')
  } finally {
    if (!signal.aborted) installLoadingId.value = null
  }
}
const editorVisible = ref(false)
const editorMode = ref<NodeDialogMode>('create')
const activeNode = ref<AdminNodeItem | null>(null)
const sortDialogVisible = ref(false)
const batchEditVisible = ref(false)
const batchSubmitting = ref(false)
const batchDeleting = ref(false)
const batchGfwChecking = ref(false)
const currentTimestamp = ref(Math.floor(Date.now() / 1000))
let autoCheckCountdownTimer: number | undefined
let searchTimer: number | undefined
let pageController: AbortController | undefined
let allNodesController: AbortController | undefined
let referenceController: AbortController | undefined
let optionsController: AbortController | undefined
let disposed = false

const GFW_AUTO_CHECK_INTERVAL_MINUTES = 30

const displayNodes = computed(() => nodes.value)

const selectedNodes = computed(() => allNodes.value.filter((node) => selectedNodeIds.value.includes(node.id)))
const typeOptions = computed(() => buildNodeTypeOptions(allNodes.value))
const selectedSubscriptionLabelMissing = computed(() => (
  subscriptionLabelFilter.value !== 'all'
  && subscriptionLabelFilter.value !== 'none'
  && !labels.value.some((label) => String(label.id) === subscriptionLabelFilter.value)
))
const hasSelectedNodes = computed(() => selectedNodeIds.value.length > 0)
const hasActiveFilters = computed(() => (
  keyword.value !== ''
  || typeFilter.value !== 'all'
  || groupFilter.value !== 'all'
  || subscriptionLabelFilter.value !== 'all'
  || statusFilter.value !== 'all'
  || visibilityFilter.value !== 'all'
  || relationFilter.value !== 'all'
  || gfwFilter.value !== 'all'
))

const summaryCards = computed(() => [
  { label: '节点总数', value: String(totalCount.value) },
  { label: '显示中', value: allNodesReady.value ? String(countVisibleNodes(allNodes.value)) : '—' },
  { label: '自动上线', value: allNodesReady.value ? String(countAutoOnlineNodes(allNodes.value)) : '—' },
  { label: '自动墙检', value: allNodesReady.value ? String(countAutoGfwCheckNodes(allNodes.value)) : '—' },
  { label: '已勾选', value: String(selectedNodeIds.value.length) },
])

const batchTargetLabel = computed(() => (hasSelectedNodes.value ? `当前已选 ${selectedNodeIds.value.length} 个节点` : ''))
const autoGfwParentNodes = computed(() => nodes.value.filter((node) => !node.parent_id && node.gfw_check_enabled !== false))
const hasRunningAutoGfwTask = computed(() => autoGfwParentNodes.value.some((node) => {
  const status = String(node.gfw_check?.status ?? '').toLowerCase()
  return status === 'pending' || status === 'checking'
}))

const nextAutoGfwCheckHint = computed(() => {
  if (loading.value) return '本页墙检状态加载中'
  if (pageError.value) return '本页墙检状态加载失败'
  if (autoGfwParentNodes.value.length === 0) {
    return '本页无开启自动墙检的父节点'
  }

  if (hasRunningAutoGfwTask.value) {
    return '本页有父节点墙检进行中'
  }

  const nextTimestamp = getNextAutoGfwCheckTimestamp(currentTimestamp.value)
  return `本页暂无进行中的父节点墙检；预计下次调度：${formatCountdown(nextTimestamp - currentTimestamp.value)}（${formatClockTime(nextTimestamp)}）`
})

function getRouteGroupQuery(): string {
  const rawValue = route.query.group
  if (Array.isArray(rawValue)) {
    return String(rawValue[0] ?? '')
  }
  return String(rawValue ?? '')
}

function applyRouteGroupFilter() {
  const groupValue = getRouteGroupQuery().trim()
  groupFilter.value = groupValue || 'all'
  currentPage.value = 1
}

function markPending(list: typeof switchingIds, id: number, pending: boolean) {
  if (pending) {
    if (!list.value.includes(id)) {
      list.value = [...list.value, id]
    }
    return
  }

  list.value = list.value.filter((item) => item !== id)
}

function isSwitching(id: number): boolean {
  return switchingIds.value.includes(id)
}

function isAutoSwitching(id: number): boolean {
  return autoSwitchingIds.value.includes(id)
}

function isGfwSwitching(id: number): boolean {
  return gfwSwitchingIds.value.includes(id)
}

function isWorking(id: number): boolean {
  return workingIds.value.includes(id)
}

function responseData<T>(response: ApiResponse<T>, fallback: string): T {
  if (response.status === 'fail' || response.error) throw new Error(response.error || response.message || fallback)
  return response.data
}

function requireWriteSuccess(response: ApiResponse<boolean>, fallback: string) {
  if (responseData(response, fallback) !== true) throw new Error(response.message || fallback)
}

async function requestGfwChecks(ids: number[]) {
  const result = responseData(await checkNodeGfw(ids), '墙状态检测发起失败')
  if (!Array.isArray(result?.started) || !Array.isArray(result.skipped)) throw new Error('墙状态检测响应格式异常')
  return result
}

function getNextAutoGfwCheckTimestamp(timestamp: number): number {
  const nextRun = new Date(timestamp * 1000)
  const minutes = nextRun.getMinutes()
  nextRun.setSeconds(0, 0)

  if (minutes < GFW_AUTO_CHECK_INTERVAL_MINUTES) {
    nextRun.setMinutes(GFW_AUTO_CHECK_INTERVAL_MINUTES)
  } else {
    nextRun.setHours(nextRun.getHours() + 1)
    nextRun.setMinutes(0)
  }

  return Math.floor(nextRun.getTime() / 1000)
}

function formatCountdown(seconds: number): string {
  const minutes = Math.max(1, Math.ceil(seconds / 60))
  return `${minutes} 分钟后`
}

function formatClockTime(timestamp: number): string {
  return new Date(timestamp * 1000).toLocaleTimeString([], {
    hour: '2-digit',
    minute: '2-digit',
  })
}


function getSortLabel(field: NodeSortField): NodeSortLabel {
  if (nodeSortState.value?.field !== field) {
    return '默认'
  }
  return nodeSortState.value.direction === 'top' ? '置顶' : '置底'
}

function getSortAriaLabel(field: NodeSortField): string {
  const column = NODE_SORTABLE_COLUMNS[field]
  const currentSort = nodeSortState.value
  if (currentSort?.field !== field) {
    return `按${column.label}置顶排序`
  }
  if (currentSort.direction === 'top') {
    return `按${column.label}置底排序`
  }
  return `恢复${column.label}默认排序`
}

function toggleNodeSort(field: NodeSortField) {
  const currentSort = nodeSortState.value
  if (currentSort?.field !== field) {
    nodeSortState.value = { field, direction: 'top' }
    return
  }

  if (currentSort.direction === 'top') {
    nodeSortState.value = { field, direction: 'bottom' }
  } else {
    nodeSortState.value = null
  }
}

function openCreateEditor() {
  editorMode.value = 'create'
  activeNode.value = null
  editorVisible.value = true
}

function openEditEditor(node: AdminNodeItem) {
  editorMode.value = 'edit'
  activeNode.value = node
  editorVisible.value = true
}

function openSortEditor() {
  sortDialogVisible.value = true
}

function setCurrentPageInRange() {
  const totalPages = Math.max(1, Math.ceil(totalCount.value / pageSize.value))
  if (currentPage.value > totalPages) {
    currentPage.value = totalPages
  }
}

function pruneSelection() {
  const validIds = new Set(allNodes.value.map((node) => node.id))
  selectedNodeIds.value = selectedNodeIds.value.filter((id) => validIds.has(id))
}

function syncTableSelection() {
  nextTick(() => {
    const table = tableRef.value
    if (!table) {
      return
    }

    syncingSelection.value = true

    try {
      table.clearSelection()
      nodes.value.forEach((node) => {
        if (selectedNodeIds.value.includes(node.id)) {
          table.toggleRowSelection(node, true)
        }
      })
    } finally {
      nextTick(() => {
        syncingSelection.value = false
      })
    }
  })
}

function stopPage() {
  window.clearTimeout(searchTimer)
  pageController?.abort()
}

async function loadAllNodes() {
  allNodesController?.abort()
  const { signal } = allNodesController = new AbortController()
  allNodesReady.value = false
  try {
    const response = await fetchAllNodes(signal)
    if (signal.aborted) return
    const rows = responseData(response, '节点概览加载失败')
    if (!Array.isArray(rows)) throw new Error('节点概览响应格式异常')
    allNodes.value = rows
    allNodesReady.value = true
    allNodesError.value = ''
    pruneSelection()
  } catch (error) {
    if (!signal.aborted) allNodesError.value = error instanceof Error ? error.message : '节点概览加载失败，请刷新重试'
  }
}

// Groups and routes are independent of node mutations and the current page.
async function loadReferences() {
  referenceController?.abort()
  const controller = referenceController = new AbortController()
  const signal = controller.signal
  const commit = <T,>(request: Promise<ApiResponse<T[]>>, apply: (rows: T[]) => void) => request.then(response => {
    if (signal.aborted) return
    const rows = responseData(response, '选项加载失败')
    if (!Array.isArray(rows)) throw new Error('选项响应格式异常')
    apply(rows)
  })
  const results = await Promise.allSettled([
    commit(getServerGroups(signal), rows => {
      groups.value = rows
      if (groupFilter.value !== 'all' && !rows.some(group => String(group.id) === groupFilter.value)) groupFilter.value = 'all'
    }),
    commit(fetchNodeRoutes(signal), rows => { routes.value = rows }),
  ])
  if (!signal.aborted) referenceError.value = results.some(r => r.status === 'rejected') ? '权限组或路由加载失败，请刷新重试' : ''
}

function getPlanDetail(node: AdminNodeItem) {
  return getNodePlanRestrictionDetail(node, plans.value, labelsLoaded.value ? labels.value : undefined, {
    labels: labelLoadError.value || (!labelsLoaded.value && optionsLoading.value ? '加载中' : ''),
    plans: planLoadError.value || (optionsLoading.value ? '加载中' : ''),
  })
}

async function loadSubscriptionOptions() {
  optionsController?.abort()
  const { signal } = optionsController = new AbortController()
  optionsLoading.value = true
  const results = await Promise.allSettled([
    getPlanOptions(signal).then((response) => {
      if (signal.aborted) return
      if (response.status === 'fail' || response.error || !Array.isArray(response.data)) throw new Error(response.message || response.error || '套餐响应格式异常')
      plans.value = response.data
      planLoadError.value = ''
    }),
    fetchSubscriptionLabels(signal).then((response) => {
      if (signal.aborted) return
      if (response.status === 'fail' || response.error || !Array.isArray(response.data)) throw new Error(response.message || response.error || '标签响应格式异常')
      labels.value = response.data
      labelsLoaded.value = true
      labelLoadError.value = ''
    }),
  ])
  if (signal.aborted) return
  if (results[0].status === 'rejected') planLoadError.value = '套餐列表加载失败，请重试'
  if (results[1].status === 'rejected') labelLoadError.value = '订阅标签加载失败，请重试'
  optionsLoading.value = false
}

async function refreshNodeData() {
  if (!disposed) await Promise.all([loadPage(), loadAllNodes()])
}

async function loadNodeBoard(refreshReferences = false) {
  if (disposed) return
  if (refreshReferences) {
    await Promise.all([refreshNodeData(), loadReferences(), loadSubscriptionOptions()])
  } else {
    await loadPage()
  }
}

async function loadPage() {
  stopPage()
  const { signal } = pageController = new AbortController()
  loading.value = true
  pageError.value = ''

  try {
    const paginationParams: Record<string, unknown> = {
      current: currentPage.value,
      page_size: pageSize.value,
    }
    if (keyword.value) paginationParams.keyword = keyword.value
    if (typeFilter.value !== 'all') paginationParams.type = typeFilter.value
    if (groupFilter.value !== 'all') paginationParams.group_id = groupFilter.value
    if (subscriptionLabelFilter.value !== 'all') {
      paginationParams.subscription_label_id = subscriptionLabelFilter.value === 'none' ? 0 : Number(subscriptionLabelFilter.value)
    }
    if (statusFilter.value !== 'all') paginationParams.status = statusFilter.value
    if (visibilityFilter.value !== 'all') paginationParams.visibility = visibilityFilter.value
    if (relationFilter.value !== 'all') paginationParams.relation = relationFilter.value
    if (gfwFilter.value !== 'all') paginationParams.gfw = gfwFilter.value
    if (nodeSortState.value) {
      paginationParams.sort_field = nodeSortState.value.field
      paginationParams.sort_direction = nodeSortState.value.direction
    }

    const paginatedResult = await fetchNodesPaginated(paginationParams, signal)
    if (signal.aborted) return

    if (!Array.isArray(paginatedResult.data) || !Number.isInteger(paginatedResult.total) || paginatedResult.total < 0) {
      throw new Error('节点分页响应格式异常')
    }
    nodes.value = paginatedResult.data
    totalCount.value = paginatedResult.total

    setCurrentPageInRange()
    syncTableSelection()
  } catch (error) {
    if (!signal.aborted) pageError.value = error instanceof Error ? error.message : '节点数据加载失败'
  } finally {
    if (!signal.aborted) loading.value = false
  }
}

function handleReset() {
  keyword.value = ''
  typeFilter.value = 'all'
  groupFilter.value = 'all'
  subscriptionLabelFilter.value = 'all'
  statusFilter.value = 'all'
  visibilityFilter.value = 'all'
  relationFilter.value = 'all'
  gfwFilter.value = 'all'
  currentPage.value = 1
}

function openFluxEntry() {
  if (selectedNodeIds.value.length && !allNodesReady.value) {
    ElMessage.warning('节点概览尚未加载完成，暂时无法确认所选子节点；请刷新后重试')
    return
  }
  const ids = selectedNodes.value.filter(node => Number(node.parent_id) > 0).map(node => node.id)
  if (ids.length !== selectedNodeIds.value.length) ElMessage.info('入口管理仅带入已勾选的子节点')
  void router.push({ name: 'FluxEntry', query: ids.length ? { ids: ids.join(',') } : {} })
}

function openNodeGroupManagement() {
  void router.push('/node-groups')
}

function handleSelectionChange(selection: AdminNodeItem[]) {
  if (syncingSelection.value) {
    return
  }

  const currentPageIds = nodes.value.map((item) => item.id)
  const selectionIds = selection.map((item) => item.id)
  const persistedIds = selectedNodeIds.value.filter((id) => !currentPageIds.includes(id))
  selectedNodeIds.value = [...new Set([...persistedIds, ...selectionIds])]
}

function clearSelection() {
  selectedNodeIds.value = []
  syncTableSelection()
}

function removeSubmittedSelection(ids: number[]) {
  const submitted = new Set(ids)
  selectedNodeIds.value = selectedNodeIds.value.filter(id => !submitted.has(id))
  syncTableSelection()
}

function openBatchEditor() {
  if (!hasSelectedNodes.value) {
    ElMessage.warning('请先勾选需要批量修改的节点')
    return
  }

  batchEditVisible.value = true
}

// The settings are already saved here. Only the decorated page depends on the new check.
async function checkAfterUpdate(ids: number[]) {
  stopPage()
  const overview = disposed ? undefined : loadAllNodes()
  try {
    const { started, skipped } = await requestGfwChecks(ids)
    if (started.length) {
      ElMessage.success(`已发起 ${started.length} 个父节点墙状态检测`)
    } else {
      ElMessage.info(skipped[0]?.reason || '没有新的父节点墙检任务')
    }
  } catch (error) {
    ElMessage.warning(error instanceof Error ? `设置已保存，但墙状态检测发起失败：${error.message}` : '设置已保存，但墙状态检测发起失败')
  } finally {
    if (!disposed) await loadPage()
    await overview
  }
}

async function handleBatchSubmit(payload: NodeBatchEditPayload) {
  const ids = [...selectedNodeIds.value]
  if (!ids.length) {
    ElMessage.warning('请先勾选需要批量修改的节点')
    return
  }
  try {
    await ElMessageBox.confirm(
      `确认批量修改 ${ids.length} 个节点吗？本次只会更新已启用的字段。`,
      '批量修改节点',
      { type: 'warning' },
    )
    batchSubmitting.value = true
    requireWriteSuccess(await batchUpdateNodes({ ...payload, ids }), '批量修改失败')
  } catch (error) {
    batchSubmitting.value = false
    if (error !== 'cancel' && error !== 'close') ElMessage.error(error instanceof Error ? error.message : '批量修改失败')
    return
  }

  try {
    batchEditVisible.value = false
    removeSubmittedSelection(ids)
    ElMessage.success(`已批量更新 ${ids.length} 个节点`)
    if (payload.gfw_check_enabled === true) await checkAfterUpdate(ids)
    else await refreshNodeData()
  } finally {
    batchSubmitting.value = false
  }
}

async function handleBatchDelete() {
  const ids = [...selectedNodeIds.value]
  if (!ids.length) {
    ElMessage.warning('请先勾选需要批量删除的节点')
    return
  }

  try {
    await ElMessageBox.confirm(
      `确认批量删除 ${ids.length} 个节点吗？此操作不可恢复。`,
      '批量删除节点',
      {
        type: 'warning',
        confirmButtonText: '确认删除',
        cancelButtonText: '取消',
      },
    )

    batchDeleting.value = true
    requireWriteSuccess(await batchDeleteNodes(ids), '批量删除失败')
    removeSubmittedSelection(ids)
    ElMessage.success(`已批量删除 ${ids.length} 个节点`)
    await refreshNodeData()
  } catch (error) {
    if (error === 'cancel' || error === 'close') {
      return
    }

    ElMessage.error(error instanceof Error ? error.message : '批量删除失败')
  } finally {
    batchDeleting.value = false
  }
}

async function handleCheckGfw(ids: number[], label: string) {
  if (ids.length === 0) {
    ElMessage.warning('请先选择需要检测的节点')
    return
  }

  try {
    const response = await requestGfwChecks(ids)
    const started = response.started.length
    const skipped = response.skipped.length

    if (started > 0) {
      ElMessage.success(`${label}已发起墙状态检测，${started} 个父节点等待上报`)
    } else if (skipped > 0) {
      const reason = response.skipped[0]?.reason
      ElMessage.info(reason || '所选节点暂未发起新的墙状态检测')
    } else {
      ElMessage.info('没有可检测的节点')
    }

    await loadNodeBoard()
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '墙状态检测发起失败')
  }
}

async function handleBatchCheckGfw() {
  if (!hasSelectedNodes.value) {
    ElMessage.warning('请先勾选需要检测的节点')
    return
  }

  batchGfwChecking.value = true
  try {
    await handleCheckGfw([...selectedNodeIds.value], '批量')
  } finally {
    batchGfwChecking.value = false
  }
}

async function handleNodeCheckGfw(node: AdminNodeItem) {
  if (node.parent_id) {
    ElMessage.info('子节点不单独检测，墙状态随父节点显示')
    return
  }

  markPending(workingIds, node.id, true)
  try {
    await handleCheckGfw([node.id], '')
  } finally {
    markPending(workingIds, node.id, false)
  }
}

async function handleToggleShow(node: AdminNodeItem, nextValue: boolean) {
  const previous = Boolean(node.show)
  if (previous === nextValue) {
    return
  }

  node.show = nextValue
  markPending(switchingIds, node.id, true)

  try {
    requireWriteSuccess(await updateNode({ id: node.id, show: nextValue ? 1 : 0 }), '显隐状态更新失败')
    ElMessage.success(nextValue ? '节点已显示' : '节点已隐藏')
    await refreshNodeData()
  } catch (error) {
    node.show = previous
    ElMessage.error(error instanceof Error ? error.message : '显隐状态更新失败')
  } finally {
    markPending(switchingIds, node.id, false)
  }
}

async function handleToggleAutoOnline(node: AdminNodeItem, nextValue: boolean) {
  const previous = Boolean(node.auto_online)
  if (previous === nextValue) {
    return
  }

  node.auto_online = nextValue
  markPending(autoSwitchingIds, node.id, true)

  try {
    requireWriteSuccess(await updateNode({ id: node.id, auto_online: nextValue }), '自动上线状态更新失败')
    ElMessage.success(nextValue ? '已开启自动上线' : '已关闭自动上线')
    await refreshNodeData()
  } catch (error) {
    node.auto_online = previous
    ElMessage.error(error instanceof Error ? error.message : '自动上线状态更新失败')
  } finally {
    markPending(autoSwitchingIds, node.id, false)
  }
}

async function handleToggleGfwCheck(node: AdminNodeItem, nextValue: boolean) {
  const previous = node.gfw_check_enabled !== false
  if (previous === nextValue) return

  node.gfw_check_enabled = nextValue
  markPending(gfwSwitchingIds, node.id, true)
  try {
    try {
      requireWriteSuccess(await updateNode({ id: node.id, gfw_check_enabled: nextValue }), '墙检测托管状态更新失败')
    } catch (error) {
      node.gfw_check_enabled = previous
      ElMessage.error(error instanceof Error ? error.message : '墙检测托管状态更新失败')
      return
    }
    ElMessage.success(nextValue ? '已开启墙检测托管' : '已关闭墙检测托管')
    if (nextValue && !node.parent_id) await checkAfterUpdate([node.id])
    else await refreshNodeData()
  } finally {
    markPending(gfwSwitchingIds, node.id, false)
  }
}

async function handlePinTop(node: AdminNodeItem) {
  if (pinning.value) return
  if (!allNodesReady.value || !allNodes.value.some(item => item.id === node.id)) {
    ElMessage.warning('全量节点列表尚未就绪或已变更，请刷新后重试')
    return
  }
  const orderedNodes = sortNodesByOrder(allNodes.value)
  if (orderedNodes[0]?.id === node.id) {
    ElMessage.info('当前节点已经在全局排序顶部')
    return
  }

  pinning.value = true
  markPending(workingIds, node.id, true)

  try {
    const nextOrder = [node, ...orderedNodes.filter((item) => item.id !== node.id)]
    requireWriteSuccess(await sortNodes(nextOrder.map((item, index) => ({
      id: item.id,
      order: index + 1,
    }))), '节点置顶失败')
    ElMessage.success(`已将“${node.name}”置顶`)
    if (currentPage.value === 1) {
      await refreshNodeData()
    } else {
      stopPage()
      currentPage.value = 1 // The page watcher reloads page one.
      await loadAllNodes()
    }
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '节点置顶失败')
  } finally {
    pinning.value = false
    markPending(workingIds, node.id, false)
  }
}

async function handleAction(action: NodeAction, node: AdminNodeItem) {
  if (action === 'view-access-traffic') {
    await router.push({ path: '/access-traffic', query: { node_id: node.id } })
    return
  }

  if (action === 'edit') {
    openEditEditor(node)
    return
  }

  if (action === 'pin-top') {
    await handlePinTop(node)
    return
  }

  if (action === 'check-gfw') {
    await handleNodeCheckGfw(node)
    return
  }

  markPending(workingIds, node.id, true)

  try {
    if (action === 'copy') {
      await copyNode(node.id)
      ElMessage.success('节点已复制')
      await loadNodeBoard(true)
      return
    }

    await ElMessageBox.confirm(
      `删除节点 “${node.name}” 后无法恢复，确认继续吗？`,
      '删除节点',
      { type: 'warning' },
    )

    await deleteNode(node.id)
    ElMessage.success('节点已删除')
    await loadNodeBoard(true)
  } catch (error) {
    if (action === 'delete' && (error === 'cancel' || error === 'close')) {
      return
    }

    ElMessage.error(error instanceof Error ? error.message : '节点操作失败')
  } finally {
    markPending(workingIds, node.id, false)
  }
}

onMounted(() => {
  currentTimestamp.value = Math.floor(Date.now() / 1000)
  autoCheckCountdownTimer = window.setInterval(() => {
    currentTimestamp.value = Math.floor(Date.now() / 1000)
  }, 30 * 1000)
  void loadNodeBoard(true)
})

onBeforeUnmount(() => {
  disposed = true
  installController?.abort()
  installDialog.value = null
  stopPage()
  allNodesController?.abort()
  referenceController?.abort()
  optionsController?.abort()
  if (autoCheckCountdownTimer !== undefined) {
    window.clearInterval(autoCheckCountdownTimer)
  }
})

watch(
  () => route.query.group,
  () => {
    applyRouteGroupFilter()
  },
)

const filters = [keyword, typeFilter, groupFilter, subscriptionLabelFilter, statusFilter, visibilityFilter, relationFilter, gfwFilter, nodeSortState, pageSize] as const
watch(filters, () => { currentPage.value = 1 }, { flush: 'sync' })
watch([...filters, currentPage], (next, previous) => {
  stopPage()
  if (next[0] !== previous[0]) {
    searchTimer = window.setTimeout(() => void loadPage(), 300)
  } else {
    void loadPage()
  }
})

watch(
  () => nodes.value.map((item) => item.id).join(','),
  () => {
    syncTableSelection()
  },
  { flush: 'post' },
)
</script>

<template>
  <div class="nodes-page">
    <PageHeader title="节点管理" :stats="summaryCards" />

    <section class="nodes-board">
      <header class="board-toolbar">
        <div class="toolbar-fields">
          <ElButton type="primary" @click="openCreateEditor">
            <ElIcon><Plus /></ElIcon>
            添加节点
          </ElButton>

          <ElInput
            v-model="keyword"
            clearable
            placeholder="搜索节点..."
            class="toolbar-input"
          >
            <template #prefix>
              <ElIcon><Search /></ElIcon>
            </template>
          </ElInput>
        </div>

        <div class="toolbar-actions">
          <span v-if="batchTargetLabel" class="scope-hint">{{ batchTargetLabel }}</span>
          <ElButton :disabled="!hasSelectedNodes || batchDeleting" @click="openBatchEditor">批量修改</ElButton>
          <ElButton
            :disabled="!hasSelectedNodes || batchGfwChecking"
            :loading="batchGfwChecking"
            @click="handleBatchCheckGfw"
          >
            <ElIcon><Connection /></ElIcon>
            检测墙状态
          </ElButton>
          <ElButton
            :loading="loading"
            @click="loadNodeBoard(true)"
          >
            <ElIcon><RefreshRight /></ElIcon>
            刷新数据
          </ElButton>
          <ElButton
            type="danger"
            plain
            :disabled="!hasSelectedNodes"
            :loading="batchDeleting"
            @click="handleBatchDelete"
          >
            <ElIcon><Delete /></ElIcon>
            批量删除
          </ElButton>
          <ElButton :icon="Connection" @click="openFluxEntry">入口管理</ElButton>
          <ElButton @click="openNodeGroupManagement">管理权限组</ElButton>
          <ElButton @click="handleReset" :disabled="!hasActiveFilters">
            <ElIcon><RefreshRight /></ElIcon>
            重置筛选
          </ElButton>
          <ElButton :disabled="!allNodesReady || pinning" @click="openSortEditor">编辑排序</ElButton>
        </div>
      </header>

      <div class="toolbar-filters">
        <ElSelect v-model="typeFilter" class="toolbar-select" placeholder="类型">
          <ElOption label="全部类型" value="all" />
          <ElOption
            v-for="option in typeOptions"
            :key="option.value"
            :label="option.label"
            :value="option.value"
          />
        </ElSelect>

        <ElSelect v-model="groupFilter" class="toolbar-select" placeholder="权限组">
          <ElOption label="全部权限组" value="all" />
          <ElOption
            v-for="group in groups"
            :key="group.id"
            :label="group.name"
            :value="String(group.id)"
          />
        </ElSelect>

        <ElSelect
          v-model="subscriptionLabelFilter"
          class="toolbar-select"
          placeholder="订阅标签"
          aria-label="筛选订阅标签"
          filterable
          :loading="optionsLoading"
        >
          <ElOption label="全部订阅标签" value="all" />
          <ElOption label="无标签" value="none" />
          <ElOption
            v-for="label in labels"
            :key="label.id"
            :label="label.name"
            :value="String(label.id)"
          />
          <ElOption
            v-if="selectedSubscriptionLabelMissing"
            :value="subscriptionLabelFilter"
            :label="'订阅标签 #' + subscriptionLabelFilter + (labelLoadError || optionsLoading ? '（信息待重试）' : '（已删除）')"
            disabled
          />
        </ElSelect>

        <ElSelect v-model="statusFilter" class="toolbar-select" placeholder="状态">
          <ElOption label="全部节点" value="all" />
          <ElOption label="在线节点" value="online" />
          <ElOption label="离线节点" value="offline" />
        </ElSelect>

        <ElSelect v-model="visibilityFilter" class="toolbar-select" placeholder="显隐">
          <ElOption label="全部显隐" value="all" />
          <ElOption label="显示中" value="visible" />
          <ElOption label="已隐藏" value="hidden" />
        </ElSelect>

        <ElSelect v-model="relationFilter" class="toolbar-select" placeholder="节点关系">
          <ElOption label="全部节点" value="all" />
          <ElOption label="父节点" value="parent" />
          <ElOption label="子节点" value="child" />
        </ElSelect>

        <ElSelect v-model="gfwFilter" class="toolbar-select" placeholder="墙状态">
          <ElOption label="全部墙状态" value="all" />
          <ElOption label="正常" value="normal" />
          <ElOption label="疑似被墙" value="blocked" />
          <ElOption label="部分异常" value="partial" />
          <ElOption label="检测失败" value="failed" />
          <ElOption label="等待/检测中" value="checking" />
          <ElOption label="未检测" value="unchecked" />
          <ElOption label="随父节点" value="inherited" />
        </ElSelect>
      </div>

      <div v-if="hasSelectedNodes" class="selection-summary">
        <span class="selection-summary__label">已勾选 {{ selectedNodeIds.length }} 个节点</span>
        <ElButton text @click="clearSelection">清空勾选</ElButton>
      </div>

      <ElAlert
        v-if="errorMessage"
        type="error"
        show-icon
        :closable="false"
        class="board-alert"
        :title="errorMessage"
      >
        <template #default>
          <ElButton text @click="loadNodeBoard(true)">重新加载</ElButton>
        </template>
      </ElAlert>

      <ElAlert v-if="labelLoadError || planLoadError" type="warning" :closable="false" show-icon class="board-alert" :title="[labelLoadError, planLoadError].filter(Boolean).join('；') + '；已有绑定与选择已保留'">
        <ElButton text :loading="optionsLoading" @click="loadSubscriptionOptions">重试加载标签与套餐</ElButton>
      </ElAlert>

      <ElTable
        ref="tableRef"
        :data="displayNodes"
        v-loading="loading"
        row-key="id"
        class="nodes-table"
        @selection-change="handleSelectionChange"
      >
        <ElTableColumn type="selection" width="52" reserve-selection />
        <ElTableColumn label="节点ID" width="132">
          <template #header>
            <NodeSortableHeader
              label="节点ID"
              :active="nodeSortState?.field === 'id'"
              :state="getSortLabel('id')"
              :sort-aria-label="getSortAriaLabel('id')"
              @click="toggleNodeSort('id')"
            />
          </template>
          <template #default="{ row }">
            <ElTag
              round
              effect="plain"
              :type="row.parent_id ? 'warning' : 'success'"
              class="id-tag"
            >
              {{ getNodeIdLabel(row as AdminNodeItem) }}
            </ElTag>
          </template>
        </ElTableColumn>

        <ElTableColumn label="显隐" width="96">
          <template #header>
            <NodeSortableHeader
              label="显隐"
              :active="nodeSortState?.field === 'show'"
              :state="getSortLabel('show')"
              :sort-aria-label="getSortAriaLabel('show')"
              @click="toggleNodeSort('show')"
            />
          </template>
          <template #default="{ row }">
            <ElTooltip :content="getNodeVisibilityDisabledReason(row)" :disabled="!getNodeVisibilityDisabledReason(row)" placement="top">
              <div
                class="switch-shell"
                :style="{ '--node-switch-color': row.parent_id ? '#7c5cff' : '#22c55e' }"
              >
                <ElSwitch
                  :model-value="Boolean(row.show)"
                  :loading="isSwitching(row.id)"
                  :disabled="Boolean(getNodeVisibilityDisabledReason(row))"
                  @change="(value) => handleToggleShow(row as AdminNodeItem, Boolean(value))"
                />
              </div>
            </ElTooltip>
          </template>
        </ElTableColumn>

        <ElTableColumn label="墙检测" width="118">
          <template #header>
            <NodeSortableHeader
              label="墙检测"
              :active="nodeSortState?.field === 'gfw'"
              :state="getSortLabel('gfw')"
              :sort-aria-label="getSortAriaLabel('gfw')"
              @click="toggleNodeSort('gfw')"
            />
          </template>
          <template #default="{ row }">
            <ElTooltip
              :content="row.parent_id ? '子节点不单独检测；此开关只控制是否随父节点自动隐藏或恢复。' : '关闭后不参与自动墙检测和墙状态自动显隐。'"
              placement="top"
            >
              <div class="switch-shell switch-shell--gfw">
                <ElSwitch
                  :model-value="row.gfw_check_enabled !== false"
                  :loading="isGfwSwitching(row.id)"
                  @change="(value) => handleToggleGfwCheck(row as AdminNodeItem, Boolean(value))"
                />
              </div>
            </ElTooltip>
          </template>
        </ElTableColumn>

        <ElTableColumn label="自动上线" width="118">
          <template #header>
            <NodeSortableHeader
              label="自动上线"
              :active="nodeSortState?.field === 'autoOnline'"
              :state="getSortLabel('autoOnline')"
              :sort-aria-label="getSortAriaLabel('autoOnline')"
              @click="toggleNodeSort('autoOnline')"
            />
          </template>
          <template #default="{ row }">
            <div class="switch-shell switch-shell--auto">
              <ElSwitch
                :model-value="Boolean(row.auto_online)"
                :loading="isAutoSwitching(row.id)"
                @change="(value) => handleToggleAutoOnline(row as AdminNodeItem, Boolean(value))"
              />
            </div>
          </template>
        </ElTableColumn>

        <ElTableColumn label="节点" min-width="280">
          <template #header>
            <NodeSortableHeader
              label="节点"
              :active="nodeSortState?.field === 'name'"
              :state="getSortLabel('name')"
              :sort-aria-label="getSortAriaLabel('name')"
              @click="toggleNodeSort('name')"
            />
          </template>
          <template #default="{ row }">
            <div class="node-cell">
              <ElPopover
                placement="right-start"
                popper-class="node-traffic-popover"
                :trigger="trafficTrigger"
                :enterable="true"
                :hide-after="250"
                width="min(420px, calc(100vw - 24px))"
                :fallback-placements="['left-start', 'bottom', 'top']"
                @before-enter="proxyTrafficNodeId = null"
              >
                <template #reference>
                  <button class="node-cell__main node-name-trigger" type="button">
                    <span class="node-dot" :class="getNodeStatusMeta(row as AdminNodeItem).dotClass" />
                    <strong>{{ row.name }}</strong>
                  </button>
                </template>
                <div class="node-traffic-card">
                  <header class="node-traffic-card__header">
                    <span>节点详情</span>
                    <strong>{{ row.name }}</strong>
                  </header>
                  <section class="node-detail-section">
                    <header class="node-detail-section__header">
                      <span>带宽检测</span>
                      <small>{{ getNodeBandwidthDetail(row).label }}</small>
                    </header>
                    <article class="node-traffic-row">
                      <div class="node-traffic-row__summary">
                        <span>Cloudflare → 节点（下行）</span>
                        <strong>{{ getNodeBandwidthDetail(row).speed }}</strong>
                      </div>
                      <div class="node-traffic-row__split">
                        <span>检测时间</span>
                        <span>{{ getNodeBandwidthDetail(row).checkedAt }}</span>
                      </div>
                      <div v-if="getNodeBandwidthDetail(row).enabled" class="node-traffic-row__split">
                        <span>连续低速 {{ getNodeBandwidthDetail(row).lowCount }} 次</span>
                        <span>连续成功 {{ getNodeBandwidthDetail(row).successCount }} 次</span>
                      </div>
                      <p v-if="getNodeBandwidthDetail(row).error">测速异常：{{ getNodeBandwidthDetail(row).error }}</p>
                    </article>
                  </section>
                  <section class="node-detail-section">
                    <header class="node-detail-section__header">
                      <span>流量统计</span>
                      <div class="traffic-switch" role="group" aria-label="流量统计口径">
                        <button type="button" :aria-pressed="proxyTrafficNodeId !== row.id" @click="proxyTrafficNodeId = null">机器实际流量</button>
                        <button type="button" :aria-pressed="proxyTrafficNodeId === row.id" @click="proxyTrafficNodeId = row.id">代理流量</button>
                      </div>
                    </header>
                    <template v-if="proxyTrafficNodeId !== row.id">
                      <p v-if="(row.machine_traffic_id ?? row.machine_id) == null" class="traffic-note">此节点未绑定机器。</p>
                      <template v-else>
                        <p class="traffic-note">机器 #{{ row.machine_traffic_id ?? row.machine_id }} · 同机节点共享此统计，请勿累加。</p>
                        <p v-if="!row.machine_traffic_stats" class="traffic-note">机器尚未上报流量。</p>
                        <template v-else>
                          <div class="traffic-dates">
                            <span>统计始于 {{ sampleTime.format(row.machine_traffic_stats.started_at * 1000) }}</span>
                            <span>最近采样 {{ sampleTime.format(row.machine_traffic_stats.sampled_at * 1000) }}</span>
                          </div>
                          <p v-if="!row.machine_traffic_stats.today && !row.machine_traffic_stats.yesterday && !row.machine_traffic_stats.month && !row.machine_traffic_stats.total" class="traffic-note">暂无可比较采样，待后续上报。</p>
                        </template>
                      </template>
                    </template>
                    <table v-if="proxyTrafficNodeId === row.id || ((row.machine_traffic_id ?? row.machine_id) != null && row.machine_traffic_stats)" class="traffic-periods" :aria-label="proxyTrafficNodeId === row.id ? '代理流量统计' : '机器实际流量统计'">
                      <thead><tr>
                        <th scope="col">周期</th>
                        <th scope="col">{{ proxyTrafficNodeId === row.id ? '上行' : '出站' }}</th>
                        <th scope="col">{{ proxyTrafficNodeId === row.id ? '下行' : '入站' }}</th>
                        <th scope="col">合计</th>
                      </tr></thead>
                      <tbody>
                        <tr v-for="traffic in (proxyTrafficNodeId === row.id ? getNodeTrafficDetails(row as AdminNodeItem) : getMachineTrafficDetails(row as AdminNodeItem))" :key="traffic.key">
                          <th scope="row">{{ traffic.label }}<small v-if="traffic.quality">{{ traffic.quality }}</small></th>
                          <td>{{ traffic.upload }}</td><td>{{ traffic.download }}</td><td>{{ traffic.total }}</td>
                        </tr>
                      </tbody>
                    </table>
                    <article
                      v-if="proxyTrafficNodeId === row.id && getNodeTrafficLimitDetail(row as AdminNodeItem).enabled"
                      class="node-traffic-row node-traffic-row--limit"
                    >
                      <div class="node-traffic-row__summary">
                        <span>代理月额度</span>
                        <strong>{{ getNodeTrafficLimitDetail(row as AdminNodeItem).used }} / {{ getNodeTrafficLimitDetail(row as AdminNodeItem).limit }}</strong>
                      </div>
                      <div class="node-traffic-row__split">
                        <span>限额统计口径</span>
                        <span>{{ getNodeTrafficLimitDetail(row as AdminNodeItem).accountingLabel }}</span>
                      </div>
                      <div class="node-traffic-limit-bar">
                        <span :style="{ width: `${getNodeTrafficLimitDetail(row as AdminNodeItem).percent}%` }" />
                      </div>
                      <div class="node-traffic-row__split">
                        <span>{{ getNodeTrafficLimitDetail(row as AdminNodeItem).statusLabel }}</span>
                        <span>{{ getNodeTrafficLimitDetail(row as AdminNodeItem).nextReset }}</span>
                      </div>
                    </article>
                  </section>
                  <section class="node-detail-section">
                    <header class="node-detail-section__header">
                      <span>节点统计</span>
                      <small>{{ getNodeGfwMeta(row as AdminNodeItem).label }}</small>
                    </header>
                    <div class="node-gfw-stat-grid">
                      <article
                        v-for="stat in getNodeGfwStatisticDetails(row as AdminNodeItem)"
                        :key="`${row.id}-${stat.key}`"
                        class="node-gfw-stat"
                      >
                        <span>{{ stat.label }}</span>
                        <strong>{{ stat.value }}</strong>
                        <small v-if="stat.hint">{{ stat.hint }}</small>
                      </article>
                    </div>
                  </section>
                </div>
              </ElPopover>
              <div class="node-cell__sub">
                <ElTag round effect="plain" :type="getNodeStatusMeta(row as AdminNodeItem).tagType">
                  {{ getNodeStatusMeta(row as AdminNodeItem).label }}
                </ElTag>
                <ElTooltip v-if="getNodeBandwidthDetail(row).enabled" :content="`检测时间：${getNodeBandwidthDetail(row).checkedAt}`" placement="top">
                  <ElTag round effect="plain" :type="getNodeBandwidthDetail(row).tagType">
                    {{ getNodeBandwidthDetail(row).label }} · {{ getNodeBandwidthDetail(row).speed }}
                  </ElTag>
                </ElTooltip>
                <ElTag
                  v-if="getNodeTrafficLimitDetail(row as AdminNodeItem).enabled"
                  round
                  effect="plain"
                  :type="getNodeTrafficLimitDetail(row as AdminNodeItem).tagType"
                >
                  {{ getNodeTrafficLimitDetail(row as AdminNodeItem).statusLabel }}
                </ElTag>
                <ElTag
                  v-if="row.auto_online"
                  round
                  effect="plain"
                  type="primary"
                  class="auto-online-tag"
                >
                  自动上线
                </ElTag>
                <ElTag
                  v-if="row.gfw_check_enabled !== false"
                  round
                  effect="plain"
                  type="primary"
                  class="auto-online-tag"
                >
                  墙检测
                </ElTag>
                <ElTag
                  v-if="row.gfw_auto_hidden"
                  round
                  effect="plain"
                  type="danger"
                  class="auto-online-tag"
                >
                  自动隐藏
                </ElTag>
                <ElTooltip :content="getNodeGfwTooltip(row as AdminNodeItem)" placement="top">
                  <ElTag
                    round
                    effect="plain"
                    :type="getNodeGfwMeta(row as AdminNodeItem).tagType"
                    class="gfw-tag"
                    :class="`gfw-tag--${getNodeGfwMeta(row as AdminNodeItem).tone}`"
                  >
                    {{ getNodeGfwMeta(row as AdminNodeItem).label }}
                  </ElTag>
                </ElTooltip>
                <span>{{ getNodeTypeLabel(row.type) }}</span>
                <ElButton
                  v-if="canInstallNode(row as AdminNodeItem)" class="install-inline"
                  link type="primary" :icon="CopyDocument" :loading="installLoadingId === row.id"
                  @click.stop="installNode(row as AdminNodeItem)"
                >安装命令</ElButton>
              </div>
            </div>
          </template>
        </ElTableColumn>

        <ElTableColumn label="地址" min-width="260">
          <template #header>
            <NodeSortableHeader
              label="地址"
              :active="nodeSortState?.field === 'address'"
              :state="getSortLabel('address')"
              :sort-aria-label="getSortAriaLabel('address')"
              @click="toggleNodeSort('address')"
            />
          </template>
          <template #default="{ row }">
            <div class="stack-cell">
              <div class="node-address-primary">
                <strong>{{ getNodeAddress(row as AdminNodeItem).primary }}</strong>
                <ElTooltip v-if="getNodeAddress(row as AdminNodeItem).alternatives.length > 0" placement="top" effect="light">
                  <button type="button" class="node-address-hint" aria-label="查看其他入口地址">?</button>
                  <template #content>
                    <div class="node-address-tooltip">
                      <strong class="node-address-tooltip__title">其他入口地址</strong>
                      <span v-for="address in getNodeAddress(row as AdminNodeItem).alternatives" :key="address" class="node-address-tooltip__item">{{ address }}</span>
                    </div>
                  </template>
                </ElTooltip>
              </div>
              <span>{{ getNodeAddress(row as AdminNodeItem).secondary }}</span>
            </div>
          </template>
        </ElTableColumn>

        <ElTableColumn label="在线人数" width="116">
          <template #header>
            <NodeSortableHeader
              label="在线人数"
              :active="nodeSortState?.field === 'online'"
              :state="getSortLabel('online')"
              :sort-aria-label="getSortAriaLabel('online')"
              @click="toggleNodeSort('online')"
            />
          </template>
          <template #default="{ row }">
            <div class="online-cell">
              <span class="online-cell__primary">
                <ElIcon><User /></ElIcon>
                {{ row.online }}
              </span>
              <span>连接 {{ row.online_conn }}</span>
            </div>
          </template>
        </ElTableColumn>

        <ElTableColumn label="倍率" width="96">
          <template #header>
            <NodeSortableHeader
              label="倍率"
              :active="nodeSortState?.field === 'rate'"
              :state="getSortLabel('rate')"
              :sort-aria-label="getSortAriaLabel('rate')"
              @click="toggleNodeSort('rate')"
            />
          </template>
          <template #default="{ row }">
            <ElTag round effect="plain" class="rate-tag">
              {{ formatNodeRate(row.rate) }}
            </ElTag>
          </template>
        </ElTableColumn>

        <ElTableColumn label="权限组 / 订阅标签" min-width="180">
          <template #header>
            <NodeSortableHeader
              label="权限组 / 订阅标签"
              :active="nodeSortState?.field === 'groups'"
              :state="getSortLabel('groups')"
              :sort-aria-label="getSortAriaLabel('groups')"
              @click="toggleNodeSort('groups')"
            />
          </template>
          <template #default="{ row }">
            <ElTooltip
              v-if="getPlanDetail(row as AdminNodeItem).enabled"
              :content="getPlanDetail(row as AdminNodeItem).tooltip"
              placement="top"
            >
              <ElTag round effect="plain" :type="getPlanDetail(row as AdminNodeItem).tagType">
                {{ getPlanDetail(row as AdminNodeItem).label }}
              </ElTag>
            </ElTooltip>
            <div class="group-tags" data-testid="node-access-groups" aria-label="权限组">
              <span v-if="!getPlanDetail(row as AdminNodeItem).enabled" class="muted-copy">沿用权限组</span>
              <ElTag
                v-for="groupName in getNodeGroupNames(row as AdminNodeItem)"
                :key="`${row.id}-${groupName}`"
                round
                effect="plain"
              >
                {{ groupName }}
              </ElTag>
              <span v-if="getNodeGroupNames(row as AdminNodeItem).length === 0" class="muted-copy">未分配</span>
            </div>
          </template>
        </ElTableColumn>

        <ElTableColumn label="操作" width="92" fixed="right">
          <template #default="{ row }">
            <ElDropdown
              trigger="click"
              @command="(command) => handleAction(command as NodeAction, row as AdminNodeItem)"
            >
              <ElButton
                text
                class="action-trigger"
                :loading="isWorking(row.id)"
              >
                <ElIcon><MoreFilled /></ElIcon>
              </ElButton>
              <template #dropdown>
                <ElDropdownMenu>
                  <ElDropdownItem command="edit">编辑节点</ElDropdownItem>
                  <ElDropdownItem command="view-access-traffic">访问流量分析</ElDropdownItem>
                  <ElDropdownItem command="check-gfw" :disabled="Boolean(row.parent_id)">
                    检测墙状态
                  </ElDropdownItem>
                  <ElDropdownItem command="pin-top" :disabled="!allNodesReady || pinning">置顶节点</ElDropdownItem>
                  <ElDropdownItem command="copy">复制节点</ElDropdownItem>
                  <ElDropdownItem command="delete" divided>删除节点</ElDropdownItem>
                </ElDropdownMenu>
              </template>
            </ElDropdown>
            <ElButton v-if="canInstallNode(row as AdminNodeItem)" class="install-mobile" link type="primary"
              :loading="installLoadingId === row.id" @click.stop="installNode(row as AdminNodeItem)">安装命令</ElButton>
          </template>
        </ElTableColumn>

        <template #empty>
          <div class="table-empty">
            <ElEmpty
              :description="hasActiveFilters ? '当前筛选条件下暂无节点。' : '暂无节点数据。'"
            >
              <ElButton v-if="hasActiveFilters" @click="handleReset">清空筛选</ElButton>
              <ElButton v-else @click="loadNodeBoard(true)">
                <ElIcon><RefreshRight /></ElIcon>
                重新加载
              </ElButton>
            </ElEmpty>
          </div>
        </template>
      </ElTable>

      <footer class="board-footer">
        <span>第 {{ currentPage }} 页 · 已显示 {{ displayNodes.length }} / {{ totalCount }} 个节点</span>
        <ElPagination
          v-model:current-page="currentPage"
          v-model:page-size="pageSize"
          :page-sizes="[10, 20, 50, 100]"
          layout="total, sizes, prev, pager, next"
          :total="totalCount"
          background
          class="footer-pagination"
        />
        <ElTooltip
          content="按 Laravel Scheduler 每 30 分钟调度估算；scheduler 未运行时不会自动创建检测任务。"
          placement="top"
        >
          <div class="footer-hint">
            <ElIcon><Connection /></ElIcon>
            <span>{{ nextAutoGfwCheckHint }}</span>
          </div>
        </ElTooltip>
      </footer>
    </section>

    <NodeInstallDialog
      v-if="installDialog" :key="installDialog.result.node_id"
      :node-name="installDialog.name" :initial="installDialog.result"
      @close="installDialog = null"
    />

    <NodeEditorDialog
      v-model:visible="editorVisible"
      :mode="editorMode"
      :node="activeNode"
      :plans="plans"
      :plan-load-error="planLoadError"
      :labels="labels"
      :label-load-error="labelLoadError"
      :options-loading="optionsLoading"
      @retry-options="loadSubscriptionOptions"
      :groups="groups"
      :routes="routes"
      :all-nodes="allNodes"
      @success="() => loadNodeBoard(true)"
    />

    <NodeSortDialog
      v-model:visible="sortDialogVisible"
      :nodes="allNodes"
      @success="() => loadNodeBoard(true)"
    />

    <NodeBatchEditDialog
      v-model:visible="batchEditVisible"
      :groups="groups"
      :selected-count="selectedNodeIds.length"
      :labels="labels" :plans="plans"
      :label-load-error="labelLoadError" :plan-load-error="planLoadError"
      :options-loading="optionsLoading"
      @retry-options="loadSubscriptionOptions"
      :loading="batchSubmitting"
      @submit="handleBatchSubmit"
    />
  </div>
</template>

<style scoped>
.install-mobile.el-button { display: none; }
@media (max-width: 700px) {
  .install-inline.el-button { display: none; }
  .install-mobile.el-button { display: flex; padding: 2px 0; min-height: 28px; }
}

.nodes-page {
  display: grid;
  gap: 16px;
}

.nodes-board {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 18px;
  min-width: 0;
  padding: 20px;
  border-radius: 16px;
  background: #ffffff;
  box-shadow: var(--xboard-shadow);
}

.board-toolbar,
.toolbar-fields,
.toolbar-actions,
.board-footer,
.footer-hint,
.selection-summary {
  display: flex;
  align-items: center;
  gap: 12px;
}

.board-toolbar,
.board-footer {
  justify-content: space-between;
}

.board-toolbar {
  flex-wrap: wrap;
  gap: 12px;
}

.toolbar-fields {
  flex: 1 1 340px;
  min-width: 0;
}

.toolbar-fields > .el-button {
  flex-shrink: 0;
}

.toolbar-actions {
  flex-wrap: wrap;
  gap: 8px;
}

.toolbar-actions :deep(.el-button + .el-button) {
  margin-left: 0;
}

.toolbar-filters {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
  gap: 8px;
}

.toolbar-input {
  flex: 1;
  max-width: 280px;
  min-width: 0;
}

.toolbar-select {
  width: 100%;
  min-width: 0;
}

.board-alert {
  border-radius: 16px;
}

.scope-hint,
.selection-summary__label {
  color: var(--xboard-text-muted);
  line-height: 1.5;
}

.selection-summary {
  justify-content: space-between;
  flex-wrap: wrap;
  padding: 14px 16px;
  border-radius: 18px;
  background: #fbfbfd;
  border: 1px solid rgba(0, 0, 0, 0.05);
}

.nodes-table :deep(th.el-table__cell) {
  color: var(--xboard-text-secondary);
  background: #fbfbfd;
}

.nodes-table :deep(.el-table__row td.el-table__cell) {
  padding-top: 10px;
  padding-bottom: 10px;
}

.switch-shell :deep(.el-switch) {
  --el-switch-on-color: var(--node-switch-color);
}

.switch-shell--auto :deep(.el-switch) {
  --el-switch-on-color: #0071e3;
}

.switch-shell--gfw :deep(.el-switch) {
  --el-switch-on-color: #34c759;
}

.node-cell,
.stack-cell,
.online-cell {
  display: grid;
  gap: 6px;
}

.node-address-primary {
  display: flex;
  align-items: center;
  min-width: 0;
  gap: 6px;
}

.node-address-hint {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 18px;
  height: 18px;
  padding: 0;
  border: 1px solid rgba(0, 113, 227, 0.28);
  border-radius: 50%;
  background: #f5f9ff;
  color: #0071e3;
  font: inherit;
  font-size: 12px;
  font-weight: 700;
  line-height: 1;
  cursor: help;
}

.node-address-hint:hover,
.node-address-hint:focus-visible {
  border-color: #0071e3;
  background: #eaf3ff;
}

.node-address-hint:focus-visible {
  outline: 2px solid rgba(0, 113, 227, 0.28);
  outline-offset: 2px;
}

.node-cell__main,
.node-cell__sub,
.online-cell__primary,
.footer-hint {
  display: flex;
  align-items: center;
  gap: 8px;
}

.node-name-trigger {
  width: fit-content;
  max-width: 100%;
  padding: 0;
  border: 0;
  background: transparent;
  font: inherit;
  text-align: left;
  cursor: default;
}

.node-name-trigger strong {
  transition: color 0.18s ease;
}

.node-name-trigger:hover strong,
.node-name-trigger:focus-visible strong {
  color: #0071e3;
}

.node-name-trigger:focus-visible {
  outline: 2px solid #0071e3;
  outline-offset: 3px;
  border-radius: 8px;
}

.node-cell__sub {
  flex-wrap: wrap;
}

.node-cell__main strong,
.stack-cell strong {
  color: var(--xboard-text-strong);
}

.node-cell__sub span,
.stack-cell span,
.online-cell span,
.board-footer span,
.muted-copy {
  color: var(--xboard-text-muted);
}

.node-dot {
  width: 8px;
  height: 8px;
  border-radius: 999px;
  flex-shrink: 0;
}

.node-dot.online {
  background: #34c759;
}

.node-dot.pending {
  background: #f5a623;
}

.node-dot.offline {
  background: #ff5f57;
}

.node-dot.disabled {
  background: #9ca3af;
}

.group-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.rate-tag,
.id-tag,
.gfw-tag,
.auto-online-tag {
  font-variant-numeric: tabular-nums;
}

.gfw-tag {
  max-width: 150px;
}

.action-trigger {
  font-size: 18px;
}

.table-empty {
  padding: 24px 0;
}

.board-footer {
  flex-wrap: wrap;
}

.footer-pagination {
  margin-left: auto;
}

.footer-hint {
  justify-content: flex-end;
  color: var(--xboard-text-muted);
}

:global(.node-address-tooltip) {
  display: grid;
  min-width: 180px;
  gap: 6px;
}

:global(.node-address-tooltip__title) {
  color: #1d1d1f;
  font-size: 12px;
}

:global(.node-address-tooltip__item) {
  color: rgba(0, 0, 0, 0.72);
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  white-space: nowrap;
}

:global(.node-traffic-popover) {
  padding: 0 !important;
  border: 0 !important;
  border-radius: 18px !important;
  box-shadow: rgba(0, 0, 0, 0.18) 0 12px 36px 0 !important;
}

:global(.node-traffic-popover .node-traffic-card) {
  display: grid;
  box-sizing: border-box;
  max-height: min(680px, calc(100dvh - 28px));
  overflow-y: auto;
  overscroll-behavior: contain;
  gap: 10px;
  padding: 14px;
  color: #1d1d1f;
}

:global(.node-traffic-card__header) {
  display: grid;
  gap: 3px;
  padding: 2px 2px 6px;
}

:global(.node-traffic-card__header span) {
  color: rgba(0, 0, 0, 0.48);
  font-size: 12px;
  line-height: 1.33;
}

:global(.node-traffic-card__header strong) {
  overflow-wrap: anywhere;
  color: #1d1d1f;
  font-size: 15px;
  line-height: 1.25;
}

:global(.node-detail-section) {
  display: grid;
  gap: 8px;
}

:global(.node-detail-section__header) {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 0 2px;
  color: rgba(0, 0, 0, 0.52);
  font-size: 12px;
  line-height: 1.33;
}

:global(.node-detail-section__header small) {
  min-width: 0;
  overflow: hidden;
  color: rgba(0, 0, 0, 0.42);
  font-size: 12px;
  line-height: 1.33;
  text-overflow: ellipsis;
  white-space: nowrap;
}

:global(.node-traffic-row) {
  display: grid;
  gap: 8px;
  padding: 12px;
  border-radius: 12px;
  background: #f5f5f7;
}

:global(.node-traffic-row__summary),
:global(.node-traffic-row__split) {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

:global(.node-traffic-row__summary span),
:global(.node-traffic-row__split span) {
  color: rgba(0, 0, 0, 0.56);
  font-size: 12px;
  line-height: 1.33;
}

:global(.node-traffic-row__summary strong) {
  color: #0071e3;
  font-size: 17px;
  line-height: 1.19;
  font-variant-numeric: tabular-nums;
}

:global(.node-traffic-row__split span) {
  font-variant-numeric: tabular-nums;
}

:global(.node-traffic-row--limit) {
  background: #fff7ed;
}

.traffic-switch {
  display: inline-flex;
  padding: 3px;
  border-radius: 7px;
  background: #f0f1f3;
}

.traffic-switch button {
  background: transparent;
  border: 0;
  border-radius: 5px;
  padding: 5px 9px;
  color: #525257;
  font: inherit;
  cursor: pointer;
}

.traffic-switch button[aria-pressed='true'] {
  background: white;
  color: #005fbb;
  box-shadow: 0 1px 3px #0002;
}

.traffic-note, .traffic-dates {
  margin: 0 2px;
  color: #55565c;
  font-size: 12px;
  line-height: 1.5;
}

.traffic-dates {
  display: flex;
  flex-wrap: wrap;
  gap: 2px 12px;
}

.traffic-periods {
  width: 100%;
  border-spacing: 0;
  border-radius: 8px;
  overflow: hidden;
  background: #f5f5f7;
  font-size: 12px;
  font-variant-numeric: tabular-nums;
}

.traffic-periods th, .traffic-periods td {
  padding: 5px 8px;
  text-align: right;
  white-space: nowrap;
}

.traffic-periods th:first-child { text-align: left; }
.traffic-periods thead th { color: #57575c; background: #ebedf0; font-weight: 500; }
.traffic-periods tbody th { font-weight: 500; }
.traffic-periods tbody tr + tr > * { border-top: 1px solid #e1e2e6; }
.traffic-periods td:last-child { font-weight: 600; color: #005fbb; }
.traffic-periods small { display: block; font-size: 11px; color: #81500a; }

:global(.node-gfw-stat-grid) {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}

:global(.node-gfw-stat) {
  display: grid;
  min-width: 0;
  gap: 4px;
  padding: 10px 12px;
  border-radius: 8px;
  background: #eef7f2;
}

:global(.node-gfw-stat:first-child) {
  grid-column: 1 / -1;
  background: #f5f5f7;
}

:global(.node-gfw-stat span),
:global(.node-gfw-stat small) {
  min-width: 0;
  overflow: hidden;
  color: rgba(0, 0, 0, 0.56);
  font-size: 12px;
  line-height: 1.33;
  text-overflow: ellipsis;
  white-space: nowrap;
}

:global(.node-gfw-stat strong) {
  min-width: 0;
  overflow: hidden;
  color: #0f766e;
  font-size: 16px;
  line-height: 1.2;
  font-variant-numeric: tabular-nums;
  text-overflow: ellipsis;
  white-space: nowrap;
}

:global(.node-traffic-limit-bar) {
  width: 100%;
  height: 6px;
  overflow: hidden;
  border-radius: 999px;
  background: rgba(0, 0, 0, 0.08);
}

:global(.node-traffic-limit-bar span) {
  display: block;
  height: 100%;
  border-radius: inherit;
  background: #f97316;
}

@media (max-width: 1360px) {
  .toolbar-filters {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
}

@media (max-width: 1180px) {
  .board-footer,
  .selection-summary {
    flex-direction: column;
    align-items: stretch;
  }

  .toolbar-actions {
    justify-content: flex-end;
    flex-wrap: wrap;
  }
}

@media (max-width: 767px) and (hover: none) {
  /* A tall detail card has no room beside its trigger on a narrow screen. */
  :global(.node-traffic-popover) {
    position: fixed !important;
    inset: auto 0 14px !important;
    margin-inline: auto;
    transform: none !important;
  }

  :global(.node-traffic-popover .el-popper__arrow) {
    display: none;
  }
}

@media (max-width: 767px) {
  .nodes-board {
    padding: 14px;
    gap: 12px;
  }

  .toolbar-fields {
    flex-basis: 100%;
  }

  .toolbar-input {
    max-width: none;
  }

  .toolbar-actions {
    justify-content: flex-start;
  }

  .toolbar-filters {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .footer-pagination {
    margin-left: 0;
    max-width: 100%;
    overflow-x: auto;
  }

  .footer-hint {
    justify-content: flex-start;
  }
}
</style>
