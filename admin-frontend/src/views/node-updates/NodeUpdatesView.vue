<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { updates, UpdateError, createIdempotencyKeys } from '@/api/nodeUpdates'
import type { Settings, SettingsInput, Release, ReleaseSource, Installation, Policy, BulkPolicyInput, Batch, BatchInput, Task, TaskState, UpdateEvent, Page, Preview, Enrollment, Coverage, Scope, Discovery, OverviewRow, OverviewFilters } from '@/types/nodeUpdates'
import { batchMetrics, batchResultLabel, taskLabels, reasonLabel, discoveryVersionLabel, enrollmentStatusLabel, positiveIds } from './model'
import UpdatePager from './UpdatePager.vue'

const emptyPage = <T,>(): Page<T> => ({ items: [], page: 1, page_size: 20, total: 0 })
const tab = ref('installations')
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const settings = ref<Settings>()
const settingsDraft = ref<SettingsInput>()
const settingsRead = ref<'pending' | 'loaded' | 'failed'>('pending')
const scheduler = computed(() => settingsRead.value === 'loaded' ? settings.value?.scheduler : undefined)
const settingsDialog = ref(false)
const releases = ref(emptyPage<Release>())
const overview = ref(emptyPage<OverviewRow>())
const overviewError = ref('')
const installations = computed(() => ({ ...overview.value, items: overview.value.items.flatMap(row => row.installation ? [row.installation] : []) }))
const batches = ref(emptyPage<Batch>())
const tasks = ref(emptyPage<Task>())
const events = ref(emptyPage<UpdateEvent>())
const pages = reactive({ releases: 1, overview: 1, batches: 1, tasks: 1, events: 1 })
const defaultFilters = { kind: 'machine_id', id: '', capability_status: '', enrollment_status: '' as '' | NonNullable<OverviewFilters['enrollment_status']> }
const filters = reactive({ ...defaultFilters })
const appliedFilters = ref<OverviewFilters>({})
const taskState = ref<TaskState | ''>('')
const selected = ref<string[]>([])
const selectedInstallations = ref<Record<string, Installation>>({})
const pendingBulkPolicy = ref<BulkPolicyInput>()
const bulkMessage = ref('')
const pageSelectable = computed(() => installations.value.items.filter(policySelectable))
const pageAllSelected = computed(() => pageSelectable.value.length > 0 && pageSelectable.value.every(item => selected.value.includes(item.id)))
const pagePartlySelected = computed(() => pageSelectable.value.some(item => selected.value.includes(item.id)) && !pageAllSelected.value)
const canBulkEnable = computed(() => selected.value.length > 0 && selected.value.length <= 1000 && selected.value.every(id => { const item = selectedInstallations.value[id]; return item && selectable(item) }))
const batchId = ref<string>()
const batch = ref<Batch>()
// The API exposes paged rows, not standalone task or installation state.
const loadedTaskState = ref<TaskState | ''>()
const taskId = ref<string>()
const batchOpen = ref(false)
const taskOpen = ref(false)
const currentTasks = computed(() => batchOpen.value && tasks.value.page === pages.tasks && loadedTaskState.value === (taskState.value || '') ? tasks.value.items : [])
const task = computed(() => currentTasks.value.find(item => item.id === taskId.value))
const releaseSource = ref<ReleaseSource>()
const releaseSourceError = ref('')
const policyOpen = ref(false)
const policyInstallation = ref<Installation>()
const policyDraft = ref<Policy>()
const ticketOpen = ref(false)
const ticket = ref<Enrollment>()
const ticketKind = ref<'machine' | 'legacy'>('machine')
const ticketIds = ref('')
const ticketInstanceId = ref('')
const coverageKind = ref<'machine_id' | 'node_id'>('node_id')
const coverageId = ref('')
const coverage = ref<Coverage>()
const onlineOpen = ref(false)
const onlineId = ref<string>()
const loadedOverviewFilters = ref<OverviewFilters>()
const overviewCurrent = computed(() => tab.value === 'installations' && !overviewError.value && overview.value.page === pages.overview && loadedOverviewFilters.value === appliedFilters.value)
const onlineRow = computed(() => overviewCurrent.value ? overview.value.items.find(row => row.installation_id === onlineId.value) : undefined)
const onlineNode = computed(() => onlineRow.value?.discoveries[0])
const onlineInstallation = computed(() => onlineRow.value?.installation ?? undefined)
const plan = reactive<BatchInput>({ release_id: '', installation_ids: [], max_concurrency: 5, fail_pause_after: 1 })
const preview = ref<Preview>()
const frozenPlan = ref<BatchInput>()
const previewOpen = ref(false)
const acknowledged = ref(false)
const resolveOpen = ref(false)
const resolveTaskId = ref<string>()
const resolveTask = computed(() => currentTasks.value.find(item => item.id === resolveTaskId.value && item.state === 'uncertain'))
const resolution = reactive<{ state: 'failed' | 'rolled_back' | 'rollback_failed'; reason: string; agent_stopped: boolean }>({ state: 'failed', reason: '', agent_stopped: false })
const keys = createIdempotencyKeys()
const activeReleases = computed(() => releases.value.items.filter(r => !r.revoked_at))
let controller: AbortController | undefined
let timer: ReturnType<typeof setTimeout> | undefined
let disposed = false
let generation = 0
const advancedOpen = ref(false)
const metadataTTL = 60_000
const freshUntil = { settings: 0, source: 0, releases: 0 }
function stopRefresh() { clearTimeout(timer); controller?.abort(); generation++ }
function schedule() {
 clearTimeout(timer)
 if (disposed || document.hidden) return
 const running = (item?: Batch) => !!item && (item.state === 'running' || item.state === 'canceling' || batchMetrics(item).active > 0)
 const active = onlineOpen.value || (batchOpen.value && running(batch.value))
  || (tab.value === 'batches' && batches.value.items.some(running))
  || (tab.value === 'installations' && installations.value.items.some(i => i.active_task_id || i.update?.status === 'task_claimed'))
 timer = setTimeout(() => void refresh(), active ? 5000 : 30_000)
}
async function refresh(force = false) {
 if (disposed || document.hidden) return
 stopRefresh()
 const token = generation
 const { signal } = controller = new AbortController()
 const current = () => token === generation && !signal.aborted
 const jobs: Promise<void>[] = []
 function load<T>(request: Promise<T>, commit: (data: T) => void, onError?: (reason: unknown) => void) {
  jobs.push(request.then(data => { if (current()) commit(data) }, failure => {
   if (!current()) return
   if (onError) onError(failure); else throw failure
  }))
 }
 loading.value = true
 if (force) freshUntil.settings = freshUntil.source = freshUntil.releases = 0
 if (tab.value === 'installations') {
  const filters = appliedFilters.value
  load(updates.overview(pages.overview, filters, signal), result => {
   overview.value = result; loadedOverviewFilters.value = filters; overviewError.value = ''
   for (const row of result.items) {
    if (!selected.value.includes(row.installation_id)) continue
    if (row.installation) selectedInstallations.value[row.installation_id] = row.installation
    else delete selectedInstallations.value[row.installation_id]
   }
  }, failure => {
   overviewError.value = failure instanceof UpdateError && failure.status === 404
    ? '安装总览接口暂未部署，已有数据保留，稍后自动重试。'
    : '安装总览刷新失败，已有数据保留，稍后自动重试。'
  })
 }
 if (Date.now() >= freshUntil.settings) {
  settingsRead.value = 'pending'
  load(updates.settings(signal), data => {
   settings.value = data; settingsRead.value = 'loaded'; freshUntil.settings = Date.now() + metadataTTL
  }, failure => { settingsRead.value = 'failed'; throw failure })
 }
 if (Date.now() >= freshUntil.source) load(updates.releaseSource(signal), data => {
  releaseSource.value = data; releaseSourceError.value = ''; freshUntil.source = Date.now() + metadataTTL
 }, () => { releaseSourceError.value = '版本检测暂未就绪，已有节点信息保留；稍后自动重试。' })
 if ((tab.value === 'releases' || (tab.value === 'installations' && advancedOpen.value) || policyOpen.value)
  && (releases.value.page !== pages.releases || Date.now() >= freshUntil.releases)) {
  load(updates.releases(pages.releases, signal), result => { releases.value = result; freshUntil.releases = Date.now() + metadataTTL })
 }
 if (tab.value === 'batches') load(updates.batches(pages.batches, signal), result => { batches.value = result })
 if (batchOpen.value && batchId.value) {
  const id = batchId.value
  load(updates.batch(id, signal), result => { batch.value = result })
  const state = taskState.value || ''
  load(updates.tasks(id, pages.tasks, state || undefined, signal), result => {
   tasks.value = result; loadedTaskState.value = state
  }, failure => { loadedTaskState.value = undefined; throw failure })
 }
 if (taskOpen.value && taskId.value) load(updates.events(taskId.value, pages.events, signal), result => { events.value = result })
 const results = await Promise.allSettled(jobs)
 if (!current()) return
 const failed = results.find(r => r.status === 'rejected')
 error.value = failed?.status === 'rejected' ? (failed.reason instanceof UpdateError ? reasonLabel(failed.reason.code) + '：' + failed.reason.message : '请求失败，请检查连接后重试') : ''
 loading.value = false
 schedule()
}
function report(failure: unknown) {
 if (failure === 'cancel' || failure === 'close') return
 if (failure instanceof UpdateError) {
  error.value = reasonLabel(failure.code) + '：' + failure.message
  if (failure.excluded.length) error.value += '；' + failure.excluded.map(e => e.installation_id + '：' + reasonLabel(e.code)).join('；')
 } else error.value = failure instanceof Error ? failure.message : '请求失败，请重试'
 ElMessage.error(error.value)
}
async function mutate<T>(operation: string, payload: unknown, action: (key: string) => Promise<T>, done?: (data: T) => void) {
 if (busy.value) return
 busy.value = true
 try {
  const data = await action(keys.get(operation, payload))
  keys.clear(operation, payload)
  if (!disposed) {
   freshUntil.settings = 0
   if (operation === 'syncReleases' || operation.startsWith('revokeRelease:')) freshUntil.source = freshUntil.releases = 0
   done?.(data); ElMessage.success('操作成功'); await refresh()
  }
 } catch (failure) {
  if (disposed) return
  if (failure instanceof UpdateError && failure.code === 'revision_conflict') {
   try {
    if (operation === 'settings') {
     await refresh(true)
     if (settingsRead.value !== 'loaded' || !settings.value) throw new Error('settings unavailable')
     settingsDraft.value = editableSettings(settings.value)
    }
    else { policyOpen.value = false; await refresh() }
   } catch { error.value = '配置冲突后刷新失败，请重新加载后再保存'; ElMessage.error(error.value); return }
  }
  report(failure)
 } finally { busy.value = false }
}
async function confirmAction(message: string, action: () => Promise<unknown>) {
 try { await ElMessageBox.confirm(message, '确认节点更新操作', { type: 'warning', confirmButtonText: '确认', cancelButtonText: '取消' }); await action() } catch (failure) { report(failure) }
}
function editableSettings({ enabled, max_concurrency, revision }: Settings): SettingsInput { return { enabled, max_concurrency, revision } }
function editSettings() {
 if (!settings.value) return
 settingsDraft.value = editableSettings(settings.value); settingsDialog.value = true
}
function saveSettings() {
 if (!settingsDraft.value) return
 const data = editableSettings(settingsDraft.value)
 void mutate('settings', data, key => updates.saveSettings(data, key), () => { settingsDialog.value = false })
}
function checkReleases() { void mutate('syncReleases', {}, key => updates.syncReleases(key), result => { releaseSource.value = result }) }
function scopeLabel(scope: Scope) { return scope.kind === 'machine' ? '机器 ' + scope.machine_id : '节点 ' + scope.node_ids.join(' / ') }
function hasDiscoveryVersionDifference(row: OverviewRow) { return new Set(row.discoveries.map(item => item.version)).size > 1 }
function openOnlineUpdate(row: OverviewRow) { onlineId.value = row.installation_id; onlineOpen.value = true }
function installLatest(item: Installation) {
 if (!selectable(item) || !item.update?.available) return
 return confirmAction('将安装 ' + item.update.latest_version + '，并重启同一安装的全部绑定。', async () => {
  const latest = overviewCurrent.value && installations.value.items.find(current => current.id === item.id)
  if (!latest || !selectable(latest) || !latest.update?.available || latest.update.latest_release_id !== item.update?.latest_release_id) {
   ElMessage.warning('安装状态或目标版本已变化，请刷新后重新确认。'); return
  }
  await mutate('updateLatest:' + item.id, {}, key => updates.updateLatest(item.id, key), result => { onlineOpen.value = false; showCreatedBatch(result) })
 })
}
function followLatest(item: Installation, enabled: unknown) {
 if (item.revoked_at || (enabled === true && !selectable(item))) return
 const data: Policy = { enabled: enabled === true, follow_latest: enabled === true, target_release_id: null, revision: item.policy.revision }
 return mutate('policy:' + item.id, data, key => updates.policy(item.id, data, key))
}
function openPolicy(item: Installation) { policyInstallation.value = item; policyDraft.value = { ...item.policy }; policyOpen.value = true }
function savePolicy() {
 if (!policyDraft.value || !policyInstallation.value) return
 const data = { ...policyDraft.value }; const id = policyInstallation.value.id
 if (data.enabled && !data.follow_latest && !data.target_release_id) { ElMessage.error('启用策略须选择固定目标版本'); return }
 void mutate('policy:' + id, data, key => updates.policy(id, data, key), () => { policyOpen.value = false })
}
function applyFilters() {
 try {
  const ids = filters.id.trim() ? positiveIds(filters.id) : []
  if (ids.length > 1) throw new Error('筛选只接受一个 ID')
  appliedFilters.value = {
   ...(ids.length ? { [filters.kind]: ids[0] } : {}),
   ...(filters.capability_status ? { capability_status: filters.capability_status } : {}),
   ...(filters.enrollment_status ? { enrollment_status: filters.enrollment_status } : {}),
  }
  clearSelection(); pages.overview = 1; void refresh()
 } catch (failure) { report(failure) }
}
function resetFilters() { Object.assign(filters, defaultFilters); applyFilters() }
function toggleSelection(item: Installation, checked: unknown) {
 if (busy.value || (checked === true && !policySelectable(item))) return
 if (checked === true && !selected.value.includes(item.id) && selected.value.length >= 1000) { ElMessage.error('一次最多选择 1000 个安装'); return }
 selected.value = checked === true ? [...new Set([...selected.value, item.id])] : selected.value.filter(id => id !== item.id)
 if (checked === true) selectedInstallations.value[item.id] = item
 else delete selectedInstallations.value[item.id]
 pendingBulkPolicy.value = undefined; bulkMessage.value = ''; preview.value = undefined
}
function togglePageSelection(checked: unknown) {
 if (busy.value) return
 const items = pageSelectable.value
 if (checked === true && new Set([...selected.value, ...items.map(item => item.id)]).size > 1000) { ElMessage.error('一次最多选择 1000 个安装'); return }
 for (const item of items) toggleSelection(item, checked)
}
function clearSelection() {
 if (busy.value) return
 selected.value = []; selectedInstallations.value = {}; pendingBulkPolicy.value = undefined; bulkMessage.value = ''; preview.value = undefined
}
function selectable(item: Installation) { return !item.revoked_at && item.capability.status === 'supported' && item.runtime.os === 'linux' && ['amd64', 'arm64'].includes(item.runtime.arch ?? '') && item.runtime.init === 'systemd' && item.runtime.container === false }
function policySelectable(item: Installation) { return !item.revoked_at && (selectable(item) || item.policy.enabled) }
async function setSelectedAutoUpdate(enabled: boolean) {
 if (busy.value || !selected.value.length || selected.value.length > 1000 || (enabled && !canBulkEnable.value)) return
 const ids = [...selected.value].sort()
 let data = pendingBulkPolicy.value
 // Keep the exact request after an unknown network outcome, even if polling sees newer revisions.
 if (!data || data.enabled !== enabled || data.installations.map(item => item.id).join(',') !== ids.join(',')) {
  const snapshots = ids.map(id => selectedInstallations.value[id])
  if (snapshots.some(item => !item || item.revoked_at)) { ElMessage.error('选中安装信息尚未就绪，请重新选择'); return }
  data = { enabled, installations: snapshots.map(item => ({ id: item!.id, revision: item!.policy.revision })) }
  pendingBulkPolicy.value = data
 }
 const request = data
 await mutate('bulkPolicy', request, async key => {
  try { return await updates.bulkPolicy(request, key) }
  catch (failure) {
   if (failure instanceof UpdateError && failure.code === 'revision_conflict') pendingBulkPolicy.value = undefined
   throw failure
  }
 }, result => {
  pendingBulkPolicy.value = undefined
  for (const item of result.items) {
   const snapshot = selectedInstallations.value[item.id]
   if (snapshot) selectedInstallations.value[item.id] = { ...snapshot, policy: item.policy }
  }
  bulkMessage.value = '已为 ' + result.updated_count + ' 个安装' + (enabled ? '开启自动跟随最新版' : '关闭自动更新') + (enabled && !result.global_enabled ? '；全局自动更新当前关闭，开启后生效。' : '。')
 })
}
async function generateTicket() {
 try {
  const ids = positiveIds(ticketIds.value)
  if (ticketKind.value === 'machine' && ids.length !== 1) throw new Error('机器范围只接受一个 ID')
  const scope: Scope = ticketKind.value === 'machine' ? { kind: 'machine', machine_id: ids[0]! } : { kind: 'legacy', node_ids: ids }
  await mutate('enroll', scope, key => updates.enroll(scope, key), result => {
   if (!result.enrollment_secret) throw new Error('上次票据已生成，但秘密未被当前页面接收。请重新生成票据；旧票据将在到期后失效。')
   ticket.value = result
  })
 } catch (failure) { report(failure) }
}
function downloadTicket() {
 if (!ticket.value) return
 if (!ticketInstanceId.value.trim()) { ElMessage.error('请输入节点本机的绑定实例 ID'); return }
 const url = URL.createObjectURL(new Blob([JSON.stringify({ ...ticket.value, instance_id: ticketInstanceId.value.trim() }, null, 2)], { type: 'application/json' }))
 const anchor = document.createElement('a'); anchor.href = url; anchor.download = 'mi-node-enrollment.json'; anchor.click(); URL.revokeObjectURL(url)
}
async function checkCoverage() {
 if (busy.value) return
 busy.value = true; coverage.value = undefined
 try { const ids = positiveIds(coverageId.value); if (ids.length !== 1) throw new Error('请输入一个 ID'); coverage.value = await updates.coverage(coverageKind.value === 'machine_id' ? { machine_id: ids[0]! } : { node_id: ids[0]! }) } catch (failure) { report(failure) } finally { busy.value = false }
}
async function previewBatch() {
 if (busy.value) return
 if (!plan.release_id || selected.value.length === 0 || selected.value.length > 1000) { ElMessage.error('请选择固定发行及 1–1000 个安装实例'); return }
 busy.value = true
 try {
  const snapshot = { ...plan, installation_ids: [...new Set(selected.value)] }
  const result = await updates.preview({ release_id: snapshot.release_id, installation_ids: snapshot.installation_ids })
  frozenPlan.value = snapshot; preview.value = result; acknowledged.value = false; previewOpen.value = true
 } catch (failure) { report(failure) } finally { busy.value = false }
}
function createBatch() {
 if (!frozenPlan.value || !preview.value || preview.value.excluded.length || !acknowledged.value) return
 const data = frozenPlan.value
 void mutate('createBatch', data, key => updates.createBatch(data, key), result => { previewOpen.value = false; selected.value = []; selectedInstallations.value = {}; pendingBulkPolicy.value = undefined; bulkMessage.value = ''; showCreatedBatch(result) })
}
function selectBatch(id: string, item?: Batch) {
 batchId.value = id; batch.value = item; batchOpen.value = true; pages.tasks = 1; taskState.value = ''; tasks.value = emptyPage()
 taskOpen.value = false; resolveOpen.value = false
}
// mutate() owns the refresh after successful navigation; direct UI actions refresh themselves.
function showCreatedBatch(item: Batch) { tab.value = 'batches'; selectBatch(item.id, item) }
function openBatch(id: string, item?: Batch) { selectBatch(id, item); void refresh() }
function openTask(item: Task) { taskId.value = item.id; taskOpen.value = true; pages.events = 1; events.value = emptyPage(); void refresh() }
function batchAction(item: Batch, action: 'pause' | 'resume' | 'cancel') {
 const labels = { pause: '暂停后保留排队任务；已领取但未安装的任务会取消。', resume: '恢复批次；有结果不确定的任务时需先人工核验。', cancel: '取消排队任务并阻止尚未开始的安装；已经安装中的事务继续验证或回滚，不会被强杀。' }
 void confirmAction(labels[action], () => mutate('batch:' + item.id + ':' + action, {}, key => updates.batchAction(item.id, action, key), result => { if (batch.value?.id === result.id) batch.value = result }))
}
function openResolve(item: Task) { resolveTaskId.value = item.id; resolution.state = 'failed'; resolution.reason = ''; resolution.agent_stopped = false; resolveOpen.value = true }
function resolve() {
 if (!resolveTask.value || !resolution.agent_stopped || !resolution.reason.trim()) return
 const id = resolveTask.value.id
 const data = { state: resolution.state, reason: resolution.reason.trim(), agent_stopped: true as const }
 void mutate('resolve:' + id, data, key => updates.resolve(id, data, key), result => { resolveOpen.value = false; tasks.value.items = tasks.value.items.map(item => item.id === result.id ? result : item) })
}
function pageChange(kind: keyof typeof pages, page: number) { pages[kind] = page; void refresh() }
function visibility() { stopRefresh(); if (!document.hidden) void refresh() }
function changeTab(name: string | number) {
 if (typeof name !== 'string' || tab.value === name) return
 tab.value = name; void refresh()
}
watch([advancedOpen, policyOpen], ([advanced, policy], [wasAdvanced, wasPolicy]) => {
 if ((advanced && !wasAdvanced && tab.value === 'installations') || (policy && !wasPolicy)) void refresh()
})
watch(onlineOpen, () => { if (!loading.value) schedule() })
watch(ticketOpen, value => { if (!value) { ticket.value = undefined; ticketIds.value = ''; ticketInstanceId.value = '' } })
onMounted(() => { document.addEventListener('visibilitychange', visibility); void refresh() })
onBeforeUnmount(() => { disposed = true; stopRefresh(); ticket.value = undefined; document.removeEventListener('visibilitychange', visibility) })
</script>

<template>
 <div class="node-updates">
  <div class="toolbar"><div><h2>节点更新</h2><p>代码推送后自动构建新版本，面板检测更新；选择安装最新版，或让节点自动跟随最新版。</p></div><el-button :loading="loading" @click="refresh(true)">刷新</el-button></div>
  <el-alert title="更新会重启同一安装的全部绑定，包括其他面板的绑定。Docker 请更新镜像；OpenRC 请手工更新。" type="warning" show-icon :closable="false" />
  <el-alert v-if="error" :title="error" type="error" :closable="false" />
  <el-card shadow="never"><div class="toolbar"><div><h3>当前最新版：{{ releaseSource?.latest?.version ?? '等待自动构建' }}</h3><p>最近检查：{{ releaseSource?.checked_at ?? '尚未检查' }}。版本、下载地址和校验信息由构建流程自动生成。</p></div><el-button type="primary" :loading="busy" @click="checkReleases">检查新版本</el-button></div><el-alert v-if="releaseSourceError" :title="releaseSourceError" type="info" :closable="false" /><el-alert v-if="releaseSource?.error" :title="reasonLabel(releaseSource.error)" type="warning" :closable="false" /><p v-if="!releaseSource?.latest">等待代码推送后的首次自动发布；也可点击检查新版本同步构建结果。</p><details><summary>版本来源</summary><p>{{ releaseSource?.url }}</p></details></el-card>
  <el-card shadow="never" class="global-settings">
   <div class="toolbar"><div class="settings-summary"><h3>全局自动更新</h3><el-tag :type="settings?.enabled ? 'success' : 'info'">{{ settings ? (settings.enabled ? '已启用' : '已关闭') : '尚未读取' }}</el-tag><span>并发上限 {{ settings?.max_concurrency ?? '—' }} · 修订 {{ settings?.revision ?? '—' }}</span></div><el-button :disabled="settingsRead !== 'loaded' || busy" @click="editSettings">修改全局设置</el-button></div>
   <section class="scheduler" aria-label="自动更新调度">
    <div class="scheduler-heading"><strong>调度状态</strong><el-tag :type="scheduler?.state === 'blocked' ? 'warning' : scheduler?.state === 'ready' ? 'success' : 'info'">{{ scheduler?.state === 'blocked' ? '调度受阻' : scheduler?.state === 'ready' ? '调度就绪' : scheduler?.state === 'disabled' ? '调度已关闭' : settingsRead === 'pending' ? '正在读取' : '状态未知' }}</el-tag></div>
    <p v-if="scheduler?.state === 'blocked'">以下批次尚未结束，新的自动更新批次需等待。</p>
    <p v-else-if="scheduler?.state === 'ready'">当前没有阻塞批次。符合策略的安装将在后续调度时检查更新。</p>
    <p v-else-if="scheduler?.state === 'disabled'">全局自动更新已关闭；已开始的安装会继续完成。</p>
    <p v-else-if="settingsRead === 'failed'">调度状态读取失败，请刷新重试。</p>
    <p v-else-if="settingsRead === 'loaded'">服务端未返回调度状态。全局和安装均开启自动更新后，节点可按策略跟随最新版。</p>
    <ul v-if="scheduler?.state === 'blocked' && scheduler.blockers.length" class="blockers">
     <li v-for="item in scheduler.blockers" :key="item.batch_id">
      <div class="blocker-info"><strong>{{ item.release_version }}</strong><span>{{ item.manual ? '手动批次' : '自动批次' }} · {{ reasonLabel(item.reason) }}</span></div>
      <div class="blocker-counts"><span>排队 {{ item.queued }}</span><span>执行中 {{ item.active }}</span><span>待核验 {{ item.uncertain }}</span></div>
      <el-button link type="primary" :aria-label="item.release_version + ' 批次任务详情'" @click="openBatch(item.batch_id)">任务详情</el-button>
     </li>
    </ul>
   </section>
  </el-card>
  <el-tabs :model-value="tab" @update:model-value="changeTab">
   <el-tab-pane label="节点与更新" name="installations">
    <form class="overview-filters" aria-label="节点与更新筛选" @submit.prevent="applyFilters">
     <el-select v-model="filters.kind" aria-label="筛选范围"><el-option label="机器 ID" value="machine_id" /><el-option label="节点 ID" value="node_id" /></el-select>
     <el-input v-model="filters.id" aria-label="筛选 ID" placeholder="可选 ID" />
     <el-select v-model="filters.capability_status" aria-label="能力状态" placeholder="能力状态" clearable><el-option label="支持" value="supported" /><el-option label="不支持" value="unsupported" /></el-select>
     <el-select v-model="filters.enrollment_status" aria-label="接入状态" :empty-values="[null, undefined]">
      <el-option label="全部接入状态" value="" /><el-option label="成功接入" value="registered" /><el-option label="未成功接入" value="unregistered" />
     </el-select>
     <el-button type="primary" native-type="submit" :disabled="busy">查询</el-button><el-button :disabled="busy" @click="resetFilters">清除筛选</el-button>
    </form>
     <div class="overview-heading"><div><h3>节点与安装</h3><p>每个安装一行，汇总全部绑定节点；自动发现与受管接入状态同步展示。</p></div><div class="bulk-actions"><span>已选 {{ selected.length }} 个安装（支持跨页）</span><el-button type="primary" :disabled="busy || !canBulkEnable" @click="setSelectedAutoUpdate(true)">一键开启自动更新</el-button><el-button :disabled="busy || !selected.length" @click="setSelectedAutoUpdate(false)">一键关闭自动更新</el-button><el-button :disabled="busy || !selected.length" @click="clearSelection">清空选择</el-button></div></div>
     <el-alert v-if="overviewError" :title="overviewError" type="warning" :closable="false" show-icon />
     <el-alert v-if="bulkMessage" :title="bulkMessage" type="success" :closable="false" />
     <p v-if="selected.length && !canBulkEnable">部分选中安装当前不支持启用自动更新；已撤销或失去登记的安装需取消选择。</p>
     <el-table class="overview-table" :data="overview.items" row-key="installation_id" empty-text="暂无节点与安装，等待节点报告">
      <el-table-column type="expand" width="42"><template #default="{ row }"><div class="installation-details">
       <p>安装 ID：<code>{{ row.installation_id }}</code></p>
       <p>实际登记范围：{{ row.installation ? scopeLabel(row.installation.scope) : '尚未登记' }}</p>
       <p>当前发现范围：{{ row.discoveries.map((item: Discovery) => '节点 ' + item.node_id + (item.machine_id ? ' / 机器 ' + item.machine_id : '')).join('；') || '暂无发现报告' }}</p>
       <p v-if="row.scope_mismatch_node_ids.length">绑定不一致：节点 {{ row.scope_mismatch_node_ids.join(' / ') }}；请人工核对两个实际范围，本页不会自动改绑。</p>
       <template v-if="row.installation"><p>系统：{{ row.installation.runtime.os }} / {{ row.installation.runtime.arch }} / {{ row.installation.runtime.init }}；xbctl：{{ row.installation.versions.xbctl ?? '未知' }}</p><p>mi-node SHA256：{{ row.installation.installed_sha256.mi_node ?? '未知' }}</p><p>xbctl SHA256：{{ row.installation.installed_sha256.xbctl ?? '未知' }}</p><p>执行器报告：{{ row.installation.last_seen_at ?? '尚无' }}；在途任务：{{ row.installation.active_task_id ?? '无' }}</p><p v-if="row.installation.revoked_at">登记撤销时间：{{ row.installation.revoked_at }}</p></template>
       <p v-for="discovery in row.discoveries" :key="discovery.node_id">节点 {{ discovery.node_id }} · {{ discovery.version }} · {{ discovery.last_seen_at }}<br />{{ enrollmentStatusLabel(discovery.enrollment_status) }}</p>
      </div></template></el-table-column>
      <el-table-column width="52"><template #header><el-checkbox :model-value="pageAllSelected" :indeterminate="pagePartlySelected" :disabled="!pageSelectable.length || busy" aria-label="全选本页安装" @change="togglePageSelection($event)" /></template><template #default="{ row }"><el-checkbox :model-value="selected.includes(row.installation_id)" :disabled="busy || (!row.installation && !selected.includes(row.installation_id)) || (row.installation && !policySelectable(row.installation) && !selected.includes(row.installation_id))" :aria-label="'选择安装 ' + row.installation_id" @change="row.installation ? toggleSelection(row.installation, $event) : toggleSelection({ id: row.installation_id } as Installation, false)" /></template></el-table-column>
      <el-table-column label="节点与安装" min-width="205"><template #default="{ row }"><div class="binding-node" v-for="node in row.nodes" :key="node.id"><strong>{{ node.name }}</strong><small>#{{ node.id }}<template v-if="node.machine_id"> · 机器 {{ node.machine_id }}</template></small></div><strong v-if="!row.nodes.length">{{ row.installation ? scopeLabel(row.installation.scope) : '暂无节点绑定' }}</strong><small>{{ row.nodes.length }} 个绑定节点 · 1 个安装</small><el-tag v-if="row.scope_mismatch_node_ids.length" type="warning" size="small">绑定不一致</el-tag><div v-if="row.scope_mismatch_node_ids.length" class="scope-warning"><small>登记：{{ row.installation ? scopeLabel(row.installation.scope) : '尚未登记' }}</small><small>发现：{{ row.discoveries.map((item: Discovery) => '#' + item.node_id + (item.machine_id ? ' / 机器 ' + item.machine_id : '')).join('、') }}</small></div></template></el-table-column>
      <el-table-column label="版本与最新" min-width="165"><template #default="{ row }"><strong>{{ row.installation?.versions.mi_node ?? row.discoveries[0]?.version ?? '未知' }}</strong><small>最新 {{ row.installation?.update?.latest_version ?? releaseSource?.latest?.version ?? '等待构建' }}</small><small>{{ row.installation ? reasonLabel(row.installation.update?.status ?? 'no_release') : discoveryVersionLabel(row.discoveries[0]?.version ?? '', releaseSource?.latest?.version) }}</small><el-tag v-if="hasDiscoveryVersionDifference(row as OverviewRow)" type="warning" size="small">节点上报版本有差异</el-tag></template></el-table-column>
      <el-table-column label="接入 / 执行器" min-width="190"><template #default="{ row }"><el-tag :type="row.installation?.revoked_at ? 'danger' : row.installation ? 'success' : 'info'" size="small">{{ row.installation?.revoked_at ? '登记已撤销' : row.installation ? '已受管' : '仅发现 · 待接入' }}</el-tag><template v-if="row.installation"><small>{{ reasonLabel(row.installation.capability.reason || row.installation.capability.status) }}</small><small>{{ row.installation.online ? '执行器最近有报告' : '执行器离线或未报告' }}</small></template><small v-for="discovery in row.discoveries.filter((item: Discovery) => item.enrollment_status?.state !== 'registered')" :key="discovery.node_id">#{{ discovery.node_id }} {{ enrollmentStatusLabel(discovery.enrollment_status) }}</small></template></el-table-column>
      <el-table-column label="自动更新" min-width="170"><template #default="{ row }"><template v-if="row.installation"><el-switch :model-value="row.installation.policy.enabled && row.installation.policy.follow_latest === true" :disabled="busy || !!row.installation.revoked_at || (!selectable(row.installation) && !row.installation.policy.enabled)" active-text="跟随最新" @change="followLatest(row.installation, $event)" /><small v-if="row.installation.policy.enabled && !settings?.enabled">等待开启全局自动更新</small><small v-if="row.installation.policy.enabled && !row.installation.policy.follow_latest">使用固定版本策略</small></template><small v-else>接入后可配置</small></template></el-table-column>
      <el-table-column label="最近报告（UTC）" min-width="165"><template #default="{ row }"><span>{{ row.last_seen_at ?? '尚无报告' }}</span></template></el-table-column>
      <el-table-column label="操作" width="170"><template #default="{ row }"><div class="row-actions"><el-button link type="primary" :disabled="busy" @click="openOnlineUpdate(row as OverviewRow)">{{ row.installation ? '在线更新' : '接入诊断' }}</el-button><template v-if="row.installation"><el-button link type="primary" :disabled="busy || !selectable(row.installation) || !row.installation.update?.available" @click="installLatest(row.installation)">安装最新版</el-button><el-button link :disabled="busy || !!row.installation.revoked_at" @click="openPolicy(row.installation)">配置策略</el-button><el-button link type="danger" :disabled="busy || !!row.installation.revoked_at" @click="confirmAction('撤销登记将使该 agent 凭据失效；本地恢复继续，未补报事务可能需要人工核验。', () => mutate('revokeInstallation:' + row.installation.id, {}, key => updates.revokeInstallation(row.installation.id, key)))">撤销登记</el-button></template></div></template></el-table-column>
     </el-table>
     <UpdatePager :page="pages.overview" :total="overview.total" @change="pageChange('overview', $event)" />
    <details @toggle="advancedOpen = ($event.target as HTMLDetailsElement).open"><summary>高级设置：指定版本与批量更新</summary><el-button :disabled="busy" @click="ticketOpen = true">高级票据登记</el-button><el-card shadow="never"><h3>创建更新批次</h3><p>已跨页选择 {{ selected.length }} 个安装（按安装 ID 去重）。实际并发取全局与批次设置的较小值。</p><el-button :disabled="busy" @click="clearSelection">清空选择</el-button><el-form label-position="top"><el-form-item label="固定目标发行（当前发行页）"><el-select v-model="plan.release_id" placeholder="选择发行"><el-option v-for="release in activeReleases" :key="release.id" :label="release.version" :value="release.id" /></el-select></el-form-item><UpdatePager :page="pages.releases" :total="releases.total" @change="pageChange('releases', $event)" /><el-form-item label="批次并发"><el-input-number v-model="plan.max_concurrency" :min="1" :max="100" :precision="0" /></el-form-item><el-form-item label="新增失败达到此数量暂停"><el-input-number v-model="plan.fail_pause_after" :min="1" :max="1000" :precision="0" /></el-form-item><el-button type="primary" :loading="busy" :disabled="!settings?.enabled" @click="previewBatch">预览选中实例</el-button></el-form></el-card></details>
   </el-tab-pane>
   <el-tab-pane label="自动构建版本" name="releases"><p>成功构建的版本自动同步到此处，无需手工填写制品信息。</p><el-button type="primary" :disabled="busy" @click="checkReleases">检查新版本</el-button><el-table :data="releases.items"><el-table-column type="expand"><template #default="{ row }"><el-table :data="row.artifacts"><el-table-column prop="arch" label="架构" /><el-table-column prop="component" label="组件" /><el-table-column prop="https_url" label="HTTPS URL" min-width="240" /><el-table-column prop="sha256" label="SHA256" min-width="280" /><el-table-column prop="size_bytes" label="字节数" /></el-table></template></el-table-column><el-table-column prop="version" label="版本" /><el-table-column prop="id" label="发行 ID" min-width="260" /><el-table-column prop="min_agent_protocol" label="最低协议" /><el-table-column prop="published_at" label="发布时间" min-width="180" /><el-table-column label="状态"><template #default="{ row }">{{ row.revoked_at ? '已撤销' : '已发布' }}</template></el-table-column><el-table-column label="操作"><template #default="{ row }"><el-button link type="danger" :disabled="!!row.revoked_at || busy" @click="confirmAction('撤销发行将阻止尚未开始的安装，已安装中的事务继续。', () => mutate('revokeRelease:' + row.id, {}, key => updates.revokeRelease(row.id, key)))">撤销</el-button></template></el-table-column></el-table><UpdatePager :page="pages.releases" :total="releases.total" @change="pageChange('releases', $event)" /></el-tab-pane>
   <el-tab-pane label="更新批次" name="batches"><el-table :data="batches.items" row-key="id">
     <el-table-column label="目标版本 / 时间" min-width="260"><template #default="{ row }"><strong>{{ row.release_version ?? releases.items.find(item => item.id === row.release_id)?.version ?? '版本信息待同步' }}</strong><p>{{ row.manual ? '单次在线更新' : '自动更新批次' }}</p><small>创建：{{ row.created_at }}</small><small>结束：{{ row.finished_at ?? '尚未结束' }}</small><details><summary>批次与发行 ID</summary><code>{{ row.id }}</code><p>{{ row.release_id }}</p></details></template></el-table-column>
     <el-table-column label="更新对象" min-width="250"><template #default="{ row }"><strong>{{ row.installation_count ?? batchMetrics(row as Batch).total }} 个安装</strong><div v-for="target in row.targets ?? []" :key="target.id"><p>{{ target.scope.kind === 'machine' ? '机器 ' + target.scope.machine_id : '节点 ' + target.scope.node_ids.join(', ') }}</p><small v-for="node in target.nodes" :key="node.id">{{ node.name }}（节点 {{ node.id }}）</small><small v-if="target.node_count > target.nodes.length">另有 {{ target.node_count - target.nodes.length }} 个绑定节点</small></div><small v-if="(row.installation_count ?? batchMetrics(row as Batch).total) > (row.targets?.length ?? 0)">其余对象在任务详情中查看</small></template></el-table-column>
     <el-table-column label="完成进度" min-width="170"><template #default="{ row }"><el-progress :percentage="batchMetrics(row as Batch).percent" :status="batchMetrics(row as Batch).failed ? 'exception' : batchMetrics(row as Batch).finished === batchMetrics(row as Batch).total && batchMetrics(row as Batch).total > 0 && row.counts.canceled === 0 ? 'success' : undefined" /><p>已结束 {{ batchMetrics(row as Batch).finished }} / {{ batchMetrics(row as Batch).total }}</p></template></el-table-column>
     <el-table-column label="状态 / 结果" min-width="260"><template #default="{ row }"><strong>{{ batchResultLabel(row as Batch) }}</strong><div class="batch-results"><el-tag type="success">成功 {{ row.counts.succeeded }}</el-tag><el-tag>排队 {{ row.counts.queued }}</el-tag><el-tag>执行中 {{ batchMetrics(row as Batch).active }}</el-tag><el-tag :type="batchMetrics(row as Batch).failed ? 'danger' : 'info'">失败 {{ batchMetrics(row as Batch).failed }}</el-tag><el-tag type="info">取消 {{ row.counts.canceled }}</el-tag><el-tag type="info">已是目标版本 {{ row.counts.skipped }}</el-tag><el-tag :type="row.counts.uncertain ? 'warning' : 'info'">待核验 {{ row.counts.uncertain }}</el-tag></div></template></el-table-column><el-table-column label="操作" width="245"><template #default="{ row }"><el-button link @click="openBatch(row.id, row as Batch)">任务详情</el-button><el-button v-if="row.state === 'running'" link :disabled="busy" @click="batchAction(row as Batch, 'pause')">暂停</el-button><el-button v-if="row.state === 'paused'" link :disabled="busy || row.counts.uncertain > 0" @click="batchAction(row as Batch, 'resume')">恢复</el-button><el-button v-if="['running', 'paused'].includes(row.state)" link type="danger" :disabled="busy" @click="batchAction(row as Batch, 'cancel')">取消</el-button></template></el-table-column></el-table><UpdatePager :page="pages.batches" :total="batches.total" @change="pageChange('batches', $event)" /></el-tab-pane>
   <el-tab-pane label="托管覆盖查询" name="coverage"><el-form inline @submit.prevent="checkCoverage"><el-form-item label="查询范围"><el-select v-model="coverageKind"><el-option value="node_id" label="节点 ID" /><el-option value="machine_id" label="机器 ID" /></el-select></el-form-item><el-form-item label="ID"><el-input v-model="coverageId" /></el-form-item><el-button native-type="submit" :loading="busy">查询登记覆盖</el-button></el-form><template v-if="coverage"><el-alert :title="coverage.status === 'bootstrap_required' ? '尚未登记托管；远程升级需单独启用更新 agent' : '已有托管登记，请在受管安装实例中核对能力与策略'" :type="coverage.status === 'bootstrap_required' ? 'warning' : 'success'" :closable="false" /><p>自动发现与托管登记独立：升级后业务上报即可在安装实例页显示，无需登记票据；登记票据用于单独启用托管，自动发现不授予远程升级权限。</p><p v-for="id in coverage.installation_ids" :key="id">安装：{{ id }}</p></template></el-tab-pane>
  </el-tabs>
  <el-dialog v-model="onlineOpen" :title="(onlineRow && !onlineInstallation ? '接入诊断' : '在线更新') + ' · ' + (onlineRow?.nodes.map(node => node.name).join(' / ') || onlineId)" width="min(680px, 95vw)" destroy-on-close>
   <p v-for="discovery in onlineRow?.discoveries ?? []" :key="discovery.node_id">节点 #{{ discovery.node_id }}：{{ discovery.version }}；最近上报：{{ discovery.last_seen_at }}</p>
   <el-alert v-if="onlineRow && hasDiscoveryVersionDifference(onlineRow)" title="同一安装的节点上报版本有差异，请核对各节点的最近上报时间。" type="warning" :closable="false" />
   <template v-if="!onlineRow">
    <el-alert :title="overviewError ? '安装总览刷新失败，等待重新确认安装状态。' : '该安装不在当前查询结果中，等待刷新。'" type="warning" :closable="false" />
    <el-button :loading="loading" @click="refresh()">重新查询</el-button>
   </template>
   <template v-if="onlineInstallation">
    <el-tag :type="onlineInstallation.revoked_at ? 'danger' : 'success'">{{ onlineInstallation.revoked_at ? '登记已撤销' : '已接入在线更新' }}</el-tag><p>安装 ID：{{ onlineInstallation.id }}</p><p>实际登记范围：{{ scopeLabel(onlineInstallation.scope) }}</p><el-alert v-if="onlineRow?.scope_mismatch_node_ids.length" title="绑定不一致，请核对实际登记与当前发现范围；不会自动改绑。" type="warning" :closable="false" /><p v-if="onlineRow?.scope_mismatch_node_ids.length">当前发现范围：{{ onlineRow.discoveries.map(item => '节点 ' + item.node_id + (item.machine_id ? ' / 机器 ' + item.machine_id : '')).join('；') }}</p>
    <el-descriptions :column="1" border><el-descriptions-item label="mi-node">{{ onlineInstallation.versions.mi_node ?? '未知' }}</el-descriptions-item><el-descriptions-item label="xbctl">{{ onlineInstallation.versions.xbctl ?? '未知' }}</el-descriptions-item><el-descriptions-item label="可用最新版">{{ onlineInstallation.update?.latest_version ?? '等待构建' }}</el-descriptions-item><el-descriptions-item label="更新状态">{{ reasonLabel(onlineInstallation.update?.status ?? 'no_release') }}</el-descriptions-item><el-descriptions-item label="更新执行器">{{ onlineInstallation.online ? '最近有上报' : '离线或尚未上报，任务等待执行器连接' }}</el-descriptions-item></el-descriptions>
    <el-alert v-if="onlineInstallation.update?.status === 'version_unknown'" title="执行器尚未识别固定版本号，等待重新上报。" type="info" :closable="false" />
    <p>同一安装的全部绑定都会随更新重启。</p>
    <el-button type="primary" :loading="busy" :disabled="!selectable(onlineInstallation) || !onlineInstallation.update?.available" @click="installLatest(onlineInstallation)">安装最新版</el-button>
    <el-divider />
    <el-switch :model-value="onlineInstallation.policy.enabled && onlineInstallation.policy.follow_latest === true" :disabled="!selectable(onlineInstallation) || busy" active-text="自动跟随最新版" @change="followLatest(onlineInstallation, $event)" />
    <p v-if="onlineInstallation.policy.enabled && onlineInstallation.policy.follow_latest && !settings?.enabled">已设置，等待开启全局自动更新。</p>
   </template>
   <template v-if="onlineRow && !onlineInstallation">
    <div v-for="discovery in onlineRow?.discoveries ?? []" :key="discovery.node_id">
     <el-alert :title="'节点 #' + discovery.node_id + '：' + (discovery.enrollment_status ? enrollmentStatusLabel(discovery.enrollment_status) : discovery.auto_enroll_supported ? '尚未收到接入执行结果，正在检查登记状态' : '尚未报告自动接入能力，当前未登记更新执行器')" :type="discovery.enrollment_status?.state === 'retrying' ? 'error' : discovery.enrollment_status?.state === 'disabled' || discovery.enrollment_status?.state === 'unsupported' ? 'warning' : 'info'" :closable="false" />
     <p v-if="discovery.enrollment_status">执行结果时间（UTC）：{{ discovery.enrollment_status.updated_at }}</p>
     <p v-if="discovery.enrollment_status?.state === 'registered'">该节点已报告登记完成，尚未找到有效安装记录；请核对管理面板和登记范围。</p>
    </div>
    <p v-if="onlineNode">版本比对：{{ discoveryVersionLabel(onlineNode.version, releaseSource?.latest?.version) }}</p>
    <p>新版节点会读取已有面板绑定，在独立服务中自动登记并开始上报。无需生成票据、下载接入文件或填写本机实例 ID。</p>
    <el-steps v-if="onlineNode?.auto_enroll_supported" :active="1" finish-status="success" align-center><el-step title="节点能力已上报" /><el-step title="自动登记并上报" /><el-step title="在线安装与自动更新" /></el-steps>
    <p v-if="!onlineNode?.auto_enroll_supported">节点目前尚未报告自动接入能力。若刚完成升级，请等待节点重启后重新上报；该状态与版本比对结果分别展示，不据此判断版本新旧。</p>
    <p v-else>后台每 5 秒刷新。节点将接入执行结果随业务上报发送；临时失败由独立定时服务重试。</p>
    <p>自动登记与自动安装是独立设置。接入完成后可以直接安装最新版，也可以开启自动跟随。</p>
    <el-button v-if="onlineNode" :disabled="busy" @click="refresh()">重新检查</el-button>
   </template>
  </el-dialog>
  <el-dialog v-model="settingsDialog" title="全局更新设置" width="min(480px, 95vw)"><el-form v-if="settingsDraft" label-position="top" :disabled="busy"><el-form-item label="启用自动更新"><el-switch v-model="settingsDraft.enabled" /></el-form-item><el-form-item label="最大并发"><el-input-number v-model="settingsDraft.max_concurrency" :min="1" :max="100" :precision="0" /></el-form-item><el-button type="primary" :loading="busy" @click="saveSettings">保存修订 {{ settingsDraft.revision }}</el-button></el-form></el-dialog>
  <el-dialog v-model="policyOpen" title="安装更新策略" width="min(620px, 95vw)"><template v-if="policyDraft && policyInstallation"><p>{{ policyInstallation.id }}</p><el-alert title="同安装全部绑定（含其他面板）都会重启。固定目标适用于高级批次；跟随最新版会自动创建更新任务。" type="warning" :closable="false" /><el-form :disabled="busy" label-position="top"><el-form-item label="启用策略"><el-switch v-model="policyDraft.enabled" :disabled="!selectable(policyInstallation)" /></el-form-item><el-form-item label="自动跟随最新版"><el-switch v-model="policyDraft.follow_latest" /></el-form-item><el-form-item v-if="!policyDraft.follow_latest" label="固定目标发行"><el-select v-model="policyDraft.target_release_id" clearable @clear="policyDraft.target_release_id = null"><el-option v-for="release in activeReleases" :key="release.id" :label="release.version" :value="release.id" /></el-select><p>当前目标 ID：{{ policyDraft.target_release_id ?? '未设置' }}</p></el-form-item><UpdatePager :page="pages.releases" :total="releases.total" @change="pageChange('releases', $event)" /><el-button type="primary" :loading="busy" @click="savePolicy">保存修订 {{ policyDraft.revision }}</el-button></el-form></template></el-dialog>
  <el-dialog v-model="ticketOpen" title="一次性登记票据" width="min(650px, 95vw)" :close-on-click-modal="false" :before-close="done => { if (!busy) done() }"><el-alert title="有效期 900 秒。秘密仅在本弹窗展示，关闭即清除；下载后在节点以 0600 权限保存，勿放入命令行或日志。" type="warning" :closable="false" /><template v-if="ticket"><p>票据 ID：{{ ticket.enrollment_id }}</p><p>有效至：{{ ticket.expires_at }}</p><el-input :model-value="ticket.enrollment_secret" readonly type="textarea" aria-label="登记票据秘密" /><el-input v-model="ticketInstanceId" placeholder="本机绑定实例 ID（xbctl list 中的 ID）" aria-label="本机绑定实例 ID" maxlength="255" /><el-button :disabled="!ticketInstanceId.trim()" @click="downloadTicket">下载票据 JSON</el-button><p>本机绑定实例 ID 用于从既有配置读取认证信息，与面板机器 ID、节点 ID 不同。仅写入下载文件，不作为后台权限依据。</p></template><el-form v-else label-position="top" :disabled="busy"><el-form-item label="登记范围"><el-radio-group v-model="ticketKind"><el-radio value="machine">单机器</el-radio><el-radio value="legacy">旧节点集合</el-radio></el-radio-group></el-form-item><el-form-item :label="ticketKind === 'machine' ? '机器 ID' : '节点 ID（逗号分隔）'"><el-input v-model="ticketIds" /></el-form-item><el-button type="primary" :loading="busy" @click="generateTicket">生成并显示一次</el-button></el-form></el-dialog>
  <el-dialog v-model="previewOpen" title="核对更新批次" width="min(760px, 95vw)"><template v-if="preview && frozenPlan"><el-alert title="同一安装的全部绑定，包括其他面板绑定，都会重启。" type="warning" :closable="false" /><p>发行 {{ frozenPlan.release_id }}；影响 {{ preview.affected_installation_count }} 个安装；合格 {{ preview.eligible_ids.length }} 个；批次并发 {{ frozenPlan.max_concurrency }}；新增失败 {{ frozenPlan.fail_pause_after }} 次暂停。</p><details><summary>合格安装 ID</summary><p v-for="id in preview.eligible_ids" :key="id">{{ id }}</p></details><el-table :data="preview.excluded"><el-table-column prop="installation_id" label="排除安装" /><el-table-column label="原因"><template #default="{ row }">{{ reasonLabel(row.code) }}</template></el-table-column></el-table><p v-if="preview.excluded.length">存在不合格安装，请关闭预览调整选择后重新预览；不会静默忽略。</p><el-checkbox v-model="acknowledged">已确认全部绑定重启影响</el-checkbox><el-button type="primary" :loading="busy" :disabled="!acknowledged || preview.excluded.length > 0 || preview.eligible_ids.length === 0" @click="createBatch">创建批次（服务端再次校验）</el-button></template></el-dialog>
  <el-drawer v-model="batchOpen" title="批次与任务" size="90%"><div v-if="!batch"><p>{{ loading ? '正在读取批次与任务…' : '批次读取失败，请刷新重试。' }}</p><el-button :loading="loading" @click="refresh()">重新读取批次</el-button></div><template v-else><el-alert v-if="batch.counts.queued > 0" title="排队任务等待节点更新执行器轮询领取；自动更新开关设置成功不代表已开始安装。" type="info" :closable="false" /><p>目标版本：{{ batch.release_version ?? '版本信息待同步' }} / {{ batchResultLabel(batch) }}；共 {{ batchMetrics(batch).total }} 个安装；批次 ID：{{ batch.id }}</p><p>并发 {{ batch.max_concurrency }}；新增失败阈值 {{ batch.fail_pause_after }}；创建 {{ batch.created_at }}；结束 {{ batch.finished_at ?? '尚未结束' }}</p><div class="counts"><el-tag v-for="(count, state) in batch.counts" :key="state">{{ taskLabels[state] }}：{{ count }}</el-tag></div><el-select v-model="taskState" clearable placeholder="全部任务状态" @change="pages.tasks = 1; refresh()"><el-option v-for="(label, state) in taskLabels" :key="state" :label="label" :value="state" /></el-select><el-table :data="currentTasks"><el-table-column prop="id" label="任务 ID" min-width="240" /><el-table-column label="安装 / 节点" min-width="260"><template #default="{ row }"><code>{{ row.installation_id }}</code><p v-if="row.installation">{{ row.installation.scope.kind === 'machine' ? '机器 ' + row.installation.scope.machine_id : '节点 ' + row.installation.scope.node_ids.join(', ') }}</p><small v-for="node in row.installation?.nodes ?? []" :key="node.id">{{ node.name }}（节点 {{ node.id }}）</small><small v-if="row.installation">执行器：{{ row.installation.online ? '最近有上报' : '离线或尚未上报' }}；{{ row.installation.last_seen_at ?? '尚无报告时间' }}</small></template></el-table-column><el-table-column label="状态" min-width="200"><template #default="{ row }">{{ taskLabels[row.state as TaskState] }}<p>最后阶段：{{ row.last_phase ? taskLabels[row.last_phase as TaskState] : '—' }}</p></template></el-table-column><el-table-column label="原因" min-width="180"><template #default="{ row }">{{ reasonLabel(row.code) }}<p>{{ row.message }}</p></template></el-table-column><el-table-column label="操作" width="180"><template #default="{ row }"><el-button link @click="openTask(row as Task)">事件详情</el-button><el-button v-if="row.state === 'uncertain'" link type="danger" :disabled="busy" @click="openResolve(row as Task)">人工核验</el-button></template></el-table-column></el-table><UpdatePager :page="pages.tasks" :total="tasks.total" @change="pageChange('tasks', $event)" /></template></el-drawer>
  <el-drawer v-model="taskOpen" title="任务与事件详情" size="min(850px, 95vw)" append-to-body>
   <el-alert v-if="taskId && !task" :title="'任务 ' + taskId + ' 不在当前结果中或列表尚未刷新，以下仅显示该任务的事件。'" type="info" :closable="false" />
   <template v-if="task"><el-descriptions :column="1" border><el-descriptions-item label="任务">{{ task.id }}</el-descriptions-item><el-descriptions-item label="状态">{{ taskLabels[task.state] }}</el-descriptions-item><el-descriptions-item label="尝试 ID">{{ task.attempt_id ?? '未领取' }}</el-descriptions-item><el-descriptions-item label="租约到期">{{ task.lease_expires_at ?? '—' }}</el-descriptions-item><el-descriptions-item label="创建 / 结束">{{ task.created_at }} / {{ task.finished_at ?? '尚未结束' }}</el-descriptions-item><el-descriptions-item label="原因">{{ reasonLabel(task.code) }} {{ task.message }}</el-descriptions-item></el-descriptions><el-alert v-if="task.state === 'uncertain'" title="结果不确定持续占用并发容量。仅超时不构成人工结束依据。" type="warning" :closable="false" /></template>
   <el-card v-for="event in events.items" :key="event.id" shadow="never"><p>序号 {{ event.seq }} / 来源 {{ event.source === 'agent' ? '更新代理' : event.source === 'admin' ? '管理员' : event.source }} / {{ event.received_at }}</p><pre>{{ JSON.stringify(event.payload, null, 2) }}</pre></el-card><UpdatePager :page="pages.events" :total="events.total" @change="pageChange('events', $event)" />
  </el-drawer>
  <el-dialog v-model="resolveOpen" title="人工核验不确定任务" width="min(650px, 95vw)" append-to-body><el-alert title="必须实地确认 agent 已停止且本地事务已解决。此操作释放占位并记录审计依据，不能仅凭超时处理。" type="warning" :closable="false" /><el-alert v-if="!resolveTask" title="当前结果中没有这条待核验任务，已暂停提交。" type="info" :closable="false" /><el-form label-position="top" :disabled="busy || !resolveTask"><el-form-item label="确认结果"><el-select v-model="resolution.state"><el-option label="失败（本地事务已解决）" value="failed" /><el-option label="已回滚" value="rolled_back" /><el-option label="回滚失败（已核实现场并解决事务）" value="rollback_failed" /></el-select></el-form-item><el-form-item label="核验依据"><el-input v-model="resolution.reason" type="textarea" :rows="4" maxlength="1024" show-word-limit /></el-form-item><el-checkbox v-model="resolution.agent_stopped">已实地确认 agent 已停止，本地事务已解决</el-checkbox><el-button type="danger" :loading="busy" :disabled="!resolution.agent_stopped || !resolution.reason.trim()" @click="resolve">记录人工核验结果</el-button></el-form></el-dialog>
 </div>
</template>

<style scoped lang="scss">
.node-updates { display: grid; grid-template-columns: minmax(0, 1fr); gap: 18px; min-width: 0; }
.node-updates > * { min-width: 0; }
.settings-summary, .scheduler-heading, .blocker-counts { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 12px; }
.settings-summary h3 { margin: 0; }
.settings-summary span:not(.el-tag), .blocker-info span, .blocker-counts { font-size: 14px; color: var(--el-text-color-regular); }
.scheduler { margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--el-border-color-lighter); }
.scheduler p { margin: 6px 0 0; }
.blockers { list-style: none; margin: 12px 0 0; padding: 0; }
.blockers li { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 20px; padding: 10px 0; border-top: 1px solid var(--el-border-color-lighter); }
.blockers li:last-child { padding-bottom: 0; }
.blocker-info { display: grid; gap: 4px; flex: 1 1 240px; min-width: 0; overflow-wrap: anywhere; }
.blocker-counts { font-variant-numeric: tabular-nums; }
.overview-filters { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 12px; }
.overview-filters .el-input, .overview-filters .el-select { width: 150px; min-width: 0; }
.overview-filters .el-button { margin-left: 0; }
@media (max-width: 640px) {
 .overview-filters { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
 .overview-filters .el-input, .overview-filters .el-select { width: 100%; }
}
.overview-heading { display: grid; gap: 8px; margin: 20px 0 16px; }
.overview-table small { display: block; line-height: 1.6; color: var(--el-text-color-secondary); }
.binding-node + .binding-node { margin-top: 8px; }
.installation-details { padding: 8px 24px; }
.row-actions { display: flex; flex-wrap: wrap; gap: 10px; }
.row-actions .el-button { margin: 0; }
.scope-warning { margin-top: 6px; }
.bulk-actions { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
.bulk-actions .el-button { margin-left: 0; }
.batch-results { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
.toolbar { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; justify-content: space-between; }
.toolbar .el-input, .toolbar .el-select { width: 180px; }
h2, h3 { margin: 0 0 10px; }
p { color: var(--el-text-color-secondary); line-height: 1.6; overflow-wrap: anywhere; }
code, pre { overflow-wrap: anywhere; white-space: pre-wrap; word-break: break-all; }
.el-pagination { margin: 16px 0; overflow-x: auto; }
.el-card, .el-alert { margin-bottom: 12px; }
.el-select { min-width: 180px; }
.counts { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 16px; }
@media (max-width: 959px) {
 .node-updates { padding-left: 0; }
 .toolbar { align-items: flex-start; }
}
:deep(.el-dialog__body), :deep(.el-drawer__body) { overflow-wrap: anywhere; }
</style>
