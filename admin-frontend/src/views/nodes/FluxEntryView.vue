<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { RefreshRight, Connection, Switch, View, RefreshLeft, Link } from '@element-plus/icons-vue'
import PageHeader from '@/components/PageHeader.vue'
import { bindEntry, getEntryState, previewEntry, publishEntry, refreshEntryRules, rollbackEntry, unbindEntry } from '@/api/fluxEntry'
import type { EntryConfig, EntryHistory, EntryMode, EntryNode, EntryPolicy, EntryPreview, EntryRule, EntryState } from '@/api/fluxEntry'

const route = useRoute()
const state = ref<EntryState>()
const rules = ref<EntryRule[]>([])
const ready = ref(false)
const busy = ref('')
const error = ref('')
const tab = ref('switch')
const groupId = ref<number>()
const tunnel = ref<number>()
const name = ref('')
const selected = ref<number[]>([])
const mapping = ref<Record<number, number | undefined>>({})
const primary = ref('')
const extras = ref<string[]>([])
const mode = ref<EntryMode>('preserve')
const acknowledged = ref(false)
const preview = ref<EntryPreview>()
let revision = 0
let lifecycle = 0
let initialized = false
function norm(host: string) {
  const value = host.trim().toLowerCase()
  if (value.includes(':')) {
    const address = value.startsWith('[') && value.endsWith(']') ? value.slice(1, -1) : value
    try { return new URL('http://[' + address + ']/').hostname.slice(1, -1) } catch { return value }
  }
  return value.endsWith('.') ? value.slice(0, -1) : value
}
const unique = (hosts: string[]) => [...new Set(hosts.map(norm))]
const poolKey = (hosts: string[]) => JSON.stringify(unique(hosts).sort())
const pool = (n: EntryConfig) => unique([n.host, ...(n.entry_points || []).map(e => e.host)])
const nodes = computed(() => state.value?.nodes.filter(n => Number(n.parent_id) > 0) || [])
const groups = computed(() => state.value?.groups || [])
const group = computed(() => groups.value.find(g => g.id === groupId.value))
const nodeMap = computed(() => new Map(nodes.value.map(n => [n.id, n])))
const owned = computed(() => new Set(groups.value.flatMap(g => g.bindings.map(b => b.server_id))))
const available = computed(() => nodes.value.filter(n => !owned.value.has(n.id)))
const incoming = computed(() => [...new Set(String(route.query.ids || '').split(',').map(Number).filter(id => Number.isSafeInteger(id) && id > 0))])
const excluded = computed(() => incoming.value.filter(id => !available.value.some(n => n.id === id)))
const tunnels = computed(() => [...new Map(rules.value.map(r => [r.tunnel_id, r.tunnel_name || '隧道 #' + r.tunnel_id])).entries()])
const tunnelRules = computed(() => rules.value.filter(r => r.tunnel_id === tunnel.value))
const ruleCounts = computed(() => { const counts = new Map<number, number>(); for (const r of rules.value) counts.set(r.id, (counts.get(r.id) || 0) + 1); return counts })
const chosenNodes = computed(() => selected.value.flatMap(id => nodeMap.value.get(id) ?? []))
function compatible(n: EntryNode, r: EntryRule) {
  return r.tunnel_id === tunnel.value && ruleCounts.value.get(r.id) === 1 && Number(r.status) === 1
    && Number(r.port) === Number(n.port) && Number(r.port) > 0 && r.hosts.some(h => norm(h) === norm(n.host))
}
const choices = computed(() => new Map(available.value.map(n => [n.id, tunnelRules.value.filter(r => compatible(n, r))])))
const used = computed(() => new Set(selected.value.map(id => mapping.value[id]).filter(Boolean)))
const unmatched = computed(() => tunnelRules.value.filter(r => !used.value.has(r.id)))
function match(discover = false) {
  const scope = discover && !selected.value.length && !incoming.value.length ? available.value : chosenNodes.value
  const reverse = new Map<number, number>()
  for (const n of scope) for (const r of choices.value.get(n.id) || []) reverse.set(r.id, (reverse.get(r.id) || 0) + 1)
  const result: Record<number, number> = {}
  for (const n of scope) {
    const options = choices.value.get(n.id) || []
    const r = options[0]
    if (options.length === 1 && r && reverse.get(r.id) === 1) result[n.id] = r.id
  }
  if (discover && !selected.value.length && !incoming.value.length) selected.value = scope.filter(n => result[n.id]).map(n => n.id)
  mapping.value = result
}
function selectTunnel(id: number) { tunnel.value = id; match(true) }
function changeSelection(ids: number[]) { selected.value = ids; match() }
const canBind = computed(() => ready.value && !!name.value.trim() && !!tunnel.value && selected.value.length > 0 && selected.value.length <= 100
  && selected.value.length === used.value.size && selected.value.every(id => choices.value.get(id)?.some(r => r.id === mapping.value[id])))

const members = computed(() => (group.value?.bindings || []).map(b => ({ node: nodeMap.value.get(b.server_id), binding: b,
  rule: rules.value.find(r => r.id === b.forward_id && ruleCounts.value.get(r.id) === 1 && r.tunnel_id === group.value?.tunnel_id && Number(r.status) === 1) })))
const memberNodes = computed(() => members.value.flatMap(m => m.node ?? []))
const candidates = computed(() => {
  const all = members.value.map(m => m.rule && m.node && Number(m.node.port) === Number(m.rule.port) ? unique(m.rule.hosts) : [])
  return (all[0] || []).filter(h => all.every(hosts => hosts.includes(h)))
})
function resetPolicy() {
  const ns = memberNodes.value
  const first = ns[0]
  mode.value = 'preserve'
  primary.value = first && ns.every(n => norm(n.host) === norm(first.host)) ? norm(first.host) : ''
  extras.value = first ? pool(first).filter(h => h !== primary.value && ns.every(n => pool(n).includes(h))) : []
  invalidate()
}
function choosePrimary(value: string) {
  const previous = primary.value
  primary.value = value
  extras.value = unique([...extras.value, ...(previous ? [previous] : [])]).filter(h => h !== value)
}
const extraOptions = computed(() => unique([...candidates.value, ...extras.value]).filter(h => h !== primary.value))
const mixed = computed(() => {
  const ms = members.value
  return new Set(ms.map(m => poolKey(m.rule?.hosts || []))).size > 1 || new Set(memberNodes.value.map(n => JSON.stringify([norm(n.host), poolKey(pool(n))]))).size > 1
})
const changedPool = computed(() => memberNodes.value.some(n => poolKey(pool(n)) !== poolKey([primary.value, ...extras.value])
  || (n.entry_points || []).some(e => Number(e.port) !== Number(n.port))))
const customPool = computed(() => members.value.some(m => m.node && m.rule && poolKey(pool(m.node)) !== poolKey(m.rule.hosts)))
const caution = computed(() => mixed.value || customPool.value || changedPool.value)
const policyValid = computed(() => ready.value && !!group.value && candidates.value.includes(primary.value) && extras.value.length <= 20
  && extras.value.every(h => h !== primary.value && candidates.value.includes(h)) && (!caution.value || acknowledged.value))
function policy(): EntryPolicy { return { group_id: groupId.value!, primary: primary.value, extras: [...extras.value], mode: mode.value } }
function invalidate() { ++revision; preview.value = undefined; acknowledged.value = false }
watch([primary, extras, mode, tab], invalidate, { deep: true, flush: 'sync' })
watch(groupId, resetPolicy, { flush: 'sync' })
watch(acknowledged, () => { ++revision; preview.value = undefined }, { flush: 'sync' })
watch([selected, mapping, tunnel, name], invalidate, { deep: true, flush: 'sync' })
const canPublish = computed(() => policyValid.value && !!preview.value?.token && !preview.value.conflicts.length && !!members.value.length
  && preview.value.rows.length === members.value.length && members.value.every(m => preview.value!.rows.some(r => r.server_id === m.binding.server_id)))
function seedSelection() {
  selected.value = incoming.value.filter(id => available.value.some(n => n.id === id))
  tunnel.value = tunnels.value.some(([id]) => id === tunnel.value) ? tunnel.value : tunnels.value.length === 1 ? tunnels.value[0]?.[0] : undefined
  if (incoming.value.length) tab.value = 'bind'
  match(!!tunnel.value)
}
watch(incoming, () => { invalidate(); if (ready.value) seedSelection() })
async function load() {
  busy.value = 'refresh'; ready.value = false; error.value = ''; rules.value = []; invalidate()
  const version = ++lifecycle
  try {
    const s = await getEntryState()
    if (version !== lifecycle) return
    state.value = s
    if (!s.configured) return
    const fresh = await refreshEntryRules()
    if (version !== lifecycle) return
    rules.value = fresh.rules
    groupId.value = s.groups.some(g => g.id === groupId.value) ? groupId.value : s.groups[0]?.id
    if (!initialized) { tab.value = incoming.value.length || !s.groups.length ? 'bind' : 'switch'; initialized = true; seedSelection() }
    else { selected.value = selected.value.filter(id => available.value.some(n => n.id === id)); if (!tunnels.value.some(([id]) => id === tunnel.value)) tunnel.value = undefined; match() }
    resetPolicy(); ready.value = true
  } catch { if (version === lifecycle) error.value = '刷新失败，操作已暂停。请检查服务端连接后重试。' }
  finally { if (version === lifecycle) busy.value = '' }
}
function reload() { if (!busy.value) void load() }
async function confirmAction(text: string, title: string) {
  try { await ElMessageBox.confirm(text, title, { type: 'warning', confirmButtonText: title, cancelButtonText: '取消' }); return true } catch { return false }
}
async function mutate(key: string, action: () => Promise<unknown>, message: string, confirmText?: string, title?: string) {
  if (!ready.value || busy.value) return
  const version = revision, epoch = lifecycle
  busy.value = key
  try {
    if (confirmText && !(await confirmAction(confirmText, title || '确认'))) return
    if (version !== revision || epoch !== lifecycle) return
    invalidate(); await action(); if (epoch === lifecycle) ElMessage.success(message)
  } catch (e) { if (epoch === lifecycle) ElMessage.error(e instanceof Error ? e.message : '操作失败，请刷新后重试') }
  finally { if (epoch === lifecycle) busy.value = '' }
  if (epoch === lifecycle) await load()
}
function bind() {
  if (!canBind.value) return
  const request = { name: name.value.trim(), tunnel_id: tunnel.value!, bindings: selected.value.map(id => ({ server_id: id, forward_id: mapping.value[id]! })) }
  void mutate('bind', async () => { const g = await bindEntry(request); groupId.value = g.id; tab.value = 'switch'; name.value = '' }, '已建立绑定')
}
async function showPreview() {
  if (!policyValid.value || busy.value) return
  const version = ++revision, epoch = lifecycle
  preview.value = undefined; busy.value = 'preview'
  try { const result = await previewEntry(policy()); if (version === revision && epoch === lifecycle) preview.value = result }
  catch (e) { if (epoch === lifecycle) ElMessage.error(e instanceof Error ? e.message : '预览失败') }
  finally { if (epoch === lifecycle) busy.value = '' }
}
function publish() {
  if (!canPublish.value) return
  const token = preview.value!.token, payload = policy()
  void mutate('publish', () => publishEntry(payload, token), '已发布入口切换', '将按预览更新「' + group.value!.name + '」的 ' + members.value.length + ' 个子节点。', '确认发布')
}
function unbind() {
  const g = group.value
  if (g) void mutate('unbind', () => unbindEntry(g.id), '已解除绑定', '解除「' + g.name + '」的绑定？节点入口保持不变，原组的发布记录将不可回滚。', '解除绑定')
}
const history = computed(() => [...(state.value?.history || [])].sort((a, b) => b.id - a.id))
function reversible(h: EntryHistory) { return !h.rolled_back && groups.value.some(g => g.id === h.group_id) && history.value.find(b => b.group_id === h.group_id)?.id === h.id }
function rollback(h: EntryHistory) { if (reversible(h)) void mutate('rollback', () => rollbackEntry(h.id), '已回滚发布', '将恢复批次 #' + h.id + ' 发布前的主入口、额外入口及随机模式。', '确认回滚') }
const point = (host: string, port: number | string) => (host.includes(':') && !host.startsWith('[') ? '[' + host + ']' : host) + ':' + port
const extraLabel = (c: EntryConfig) => (c.entry_points || []).map(e => point(e.host, e.port)).join('、') || '无'
const stats = computed(() => [{ label: '绑定组', value: groups.value.length }, { label: '已绑定节点', value: owned.value.size }])
void load()
onBeforeUnmount(() => { ++lifecycle; invalidate() })
</script>

<template>
  <main class="flux-page">
    <PageHeader title="入口管理" :stats="stats">
      <template #actions><ElButton :icon="RefreshRight" :loading="busy === 'refresh'" :disabled="!!busy" @click="reload">刷新数据</ElButton></template>
    </PageHeader>
    <ElAlert v-if="error" type="error" :title="error" show-icon :closable="false" />
    <ElAlert v-else-if="state && !state.configured" type="warning" title="Flux 服务尚未配置" description="请在服务端设置 FLUX_ENTRY_URL 和 FLUX_ENTRY_TOKEN，然后刷新数据。" show-icon :closable="false" />
    <section v-loading="busy === 'refresh'" class="workspace" aria-label="入口工作区">
      <ElTabs v-model="tab">
        <ElTabPane label="一键切换" name="switch">
          <ElEmpty v-if="!groups.length" description="暂无绑定组"><ElButton :disabled="!ready || !!busy" @click="tab = 'bind'">建立绑定</ElButton></ElEmpty>
          <template v-else>
            <div class="bar">
              <div class="group-picker"><label>绑定组</label><ElSelect v-model="groupId" aria-label="绑定组" :disabled="!ready || !!busy" filterable><ElOption v-for="g in groups" :key="g.id" :value="g.id" :label="g.name + ' · ' + g.bindings.length + ' 个节点'" /></ElSelect></div>
              <ElButton text type="danger" :disabled="!ready || !!busy || !group" @click="unbind">解除绑定</ElButton>
            </div>
            <template v-if="group">
              <h3>当前入口 <small>隧道 #{{ group.tunnel_id }}</small></h3>
              <div class="member-row" v-for="m in members" :key="m.binding.server_id">
                <div><strong>{{ m.node?.name || '节点 #' + m.binding.server_id }}</strong><small>转发 #{{ m.binding.forward_id }} · {{ m.rule?.name || '规则不可用' }}</small></div>
                <div v-if="m.node"><span>{{ point(m.node.host, m.node.port) }}</span><small>额外：{{ extraLabel(m.node) }} · 随机{{ m.node.entry_points_enabled ? '开启' : '关闭' }}</small></div>
              </div>
              <ElAlert v-if="ready && !candidates.length" class="notice" type="warning" title="绑定规则当前没有共同可用地址，请核对隧道、规则状态及节点端口。" :closable="false" show-icon />
              <ElForm label-position="top" :disabled="!ready || !!busy" class="fields">
                <ElFormItem label="主入口"><ElSelect :model-value="primary || undefined" placeholder="选择共同可用地址" filterable @change="choosePrimary"><ElOption v-for="h in candidates" :key="h" :label="h" :value="h" /></ElSelect></ElFormItem>
                <ElFormItem label="最终额外入口池"><ElSelect v-model="extras" multiple filterable clearable placeholder="无额外入口" :multiple-limit="20"><ElOption v-for="h in extraOptions" :key="h" :label="candidates.includes(h) ? h : h + '（规则外）'" :value="h" /></ElSelect></ElFormItem>
                <ElFormItem label="下发模式" class="full"><ElRadioGroup v-model="mode"><ElRadioButton value="preserve">保留原随机状态</ElRadioButton><ElRadioButton value="only">仅主入口</ElRadioButton><ElRadioButton value="random">随机入口</ElRadioButton></ElRadioGroup></ElFormItem>
              </ElForm>
              <div v-if="caution" class="warning">
                <ElAlert type="warning" title="候选池不一致或将被更改" description="此组将使用相同的最终额外池，额外入口端口将随各节点主端口。未选的地址不会保留。" :closable="false" show-icon />
                <ElCheckbox v-model="acknowledged" :disabled="!ready || !!busy">我已核对每个节点，同意使用此候选池</ElCheckbox>
              </div>
              <div class="actions"><ElButton type="primary" plain :icon="View" :disabled="!policyValid || !!busy" :loading="busy === 'preview'" @click="showPreview">预览变更</ElButton></div>
              <section v-if="preview" class="review" aria-label="变更预览">
                <h3>变更预览 <small>{{ preview.rows.length }} 个节点</small></h3>
                <ElAlert v-for="c in preview.conflicts" :key="c" :title="c" type="warning" :closable="false" show-icon />
                <article v-for="row in preview.rows" :key="row.server_id" class="diff">
                  <strong>{{ row.name }} <small>#{{ row.server_id }}</small></strong>
                  <div><label>发布前 · 随机{{ row.before.entry_points_enabled ? '开启' : '关闭' }}</label><span>{{ point(row.before.host, row.port) }}</span><small>额外：{{ extraLabel(row.before) }}</small></div>
                  <div><label>发布后 · 随机{{ row.after.entry_points_enabled ? '开启' : '关闭' }}</label><span>{{ point(row.after.host, row.port) }}</span><small>额外：{{ extraLabel(row.after) }}</small></div>
                </article>
                <div class="actions"><ElButton type="primary" :icon="Switch" :loading="busy === 'publish'" :disabled="!canPublish || !!busy" @click="publish">发布切换</ElButton></div>
              </section>
            </template>
          </template>
        </ElTabPane>
        <ElTabPane label="建立绑定" name="bind">
          <ElAlert v-if="excluded.length" type="warning" :title="'已跳过已绑定或不可用的子节点：' + excluded.map(id => '#' + id).join('、')" :closable="false" show-icon />
          <ElForm label-position="top" :disabled="!ready || !!busy" class="fields">
            <ElFormItem label="隧道"><ElSelect :model-value="tunnel" filterable placeholder="选择转发隧道" @change="selectTunnel"><ElOption v-for="[id, label] in tunnels" :key="id" :label="label + ' · #' + id" :value="id" /></ElSelect></ElFormItem>
            <ElFormItem label="绑定组名称"><ElInput v-model="name" maxlength="100" placeholder="例如：香港入口" /></ElFormItem>
            <ElFormItem label="子节点" class="full"><ElSelect :model-value="selected" multiple filterable clearable collapse-tags collapse-tags-tooltip :multiple-limit="100" placeholder="选择未绑定的子节点" @update:model-value="changeSelection"><ElOption v-for="n in available" :key="n.id" :value="n.id" :label="n.name + ' · #' + n.id + ' · ' + point(n.host, n.port)" /></ElSelect></ElFormItem>
          </ElForm>
          <div class="bar"><h3>转发匹配 <small>{{ used.size }} / {{ selected.length }}</small></h3><ElButton :icon="Connection" :disabled="!ready || !tunnel || !!busy" @click="match(true)">自动匹配</ElButton></div>
          <ElEmpty v-if="!chosenNodes.length" :image-size="48" description="尚未选定子节点" />
          <div v-for="n in chosenNodes" :key="n.id" class="member-row">
            <div><strong>{{ n.name }} <small>#{{ n.id }}</small></strong><small>{{ point(n.host, n.port) }}</small></div>
            <ElSelect v-model="mapping[n.id]" clearable filterable :aria-label="n.name + ' 的转发规则'" :disabled="!ready || !tunnel || !!busy" :placeholder="choices.get(n.id)?.length ? '选择匹配的转发规则' : '无匹配规则'"><ElOption v-for="r in choices.get(n.id)" :key="r.id" :label="r.name + ' · #' + r.id" :value="r.id" :disabled="used.has(r.id) && mapping[n.id] !== r.id" /></ElSelect>
          </div>
          <details v-if="tunnel" class="unused" open><summary>未匹配规则（{{ unmatched.length }}）</summary>
            <p v-if="!unmatched.length">该隧道没有未匹配规则</p>
            <div v-for="(r, index) in unmatched" :key="r.id + ':' + index" class="unused-row"><strong>{{ r.name }} <small>#{{ r.id }}</small></strong><span>{{ r.hosts.join('、') || '无地址' }} · 端口 {{ r.port }}</span><ElTag size="small" :type="r.status ? 'info' : 'warning'">{{ r.status ? '未绑定' : '已停用' }}</ElTag></div>
          </details>
          <div class="actions"><ElButton type="primary" :icon="Link" :disabled="!canBind || !!busy" :loading="busy === 'bind'" @click="bind">建立绑定</ElButton></div>
        </ElTabPane>
        <ElTabPane label="发布记录" name="history">
          <ElEmpty v-if="!history.length" description="暂无发布记录" />
          <div v-for="h in history" :key="h.id" class="history-row"><div><strong>批次 #{{ h.id }}</strong><small>{{ groups.find(g => g.id === h.group_id)?.name || '组 #' + h.group_id }} · {{ new Date(h.created_at * 1000).toLocaleString() }}</small></div>
            <ElTag size="small" :type="h.rolled_back ? 'info' : 'success'">{{ h.rolled_back ? '已回滚' : '已发布' }}</ElTag>
            <ElButton :icon="RefreshLeft" :disabled="!ready || !!busy || !reversible(h)" @click="rollback(h)">回滚</ElButton>
          </div>
        </ElTabPane>
      </ElTabs>
    </section>
  </main>
</template>

<style scoped>
.flux-page { display: grid; gap: 16px; min-width: 0; }
.workspace { min-width: 0; padding: 8px 20px 20px; background: var(--xboard-surface); border: 1px solid var(--xboard-border); border-radius: 12px; }
.bar, .actions { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
.actions { justify-content: flex-end; margin-top: 18px; }
.group-picker { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; max-width: 100%; }
.group-picker .el-select { width: min(290px, 100%); }
h3 { display: flex; align-items: baseline; gap: 10px; margin: 16px 0 10px; font-size: 15px; }
label, small, .unused-row span, .unused p { color: var(--xboard-text-muted); font-size: 13px; font-weight: 400; }
.member-row, .diff, .history-row, .unused-row { display: grid; align-items: center; gap: 12px; padding: 12px 0; border-bottom: 1px solid var(--xboard-border); overflow-wrap: anywhere; }
.member-row { grid-template-columns: minmax(0, 1fr) minmax(0, 1.5fr); }
.member-row > div, .diff > div, .history-row > div { display: grid; min-width: 0; gap: 4px; }
.member-row > .el-select { display: inline-flex; }
strong { font-size: 14px; color: var(--xboard-text-strong); }
.fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 16px; margin-top: 16px; }
.full { grid-column: 1 / -1; }
.fields :deep(.el-form-item) { min-width: 0; margin-bottom: 12px; }
.fields :deep(.el-radio-group) { flex-wrap: wrap; }
.notice, .review, .unused { margin-top: 16px; }
.warning { margin-top: 4px; }
.warning .el-checkbox { max-width: 100%; height: auto; margin-top: 10px; white-space: normal; }
.unused summary { cursor: pointer; color: var(--xboard-text-strong); font-size: 14px; }
.unused-row, .history-row { grid-template-columns: minmax(0, 1fr) auto auto; }
.unused-row { grid-template-columns: minmax(0, 1fr) minmax(0, 1.5fr) auto; }
.diff { grid-template-columns: minmax(0, .8fr) repeat(2, minmax(0, 1fr)); }
@media (max-width: 640px) {
  .workspace { padding: 4px 12px 16px; }
  .fields, .member-row { grid-template-columns: minmax(0, 1fr); }
  .diff { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .diff > strong { grid-column: 1 / -1; }
  .group-picker { width: 100%; }
  .group-picker .el-select { flex: 1; min-width: 0; }
  .fields :deep(.el-radio-button__inner) { padding: 7px 9px; }
}
</style>
