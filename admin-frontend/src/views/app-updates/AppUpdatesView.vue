<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { AppReleaseError, appReleases } from '@/api/appReleases'
import type { AdminAppRelease, AppArtifactAbi, CreateAppReleaseInput, UpdateAppReleaseInput } from '@/types/appReleases'

const abis: AppArtifactAbi[] = ['universal', 'arm64-v8a', 'armeabi-v7a', 'x86', 'x86_64']
const abiLabels: Record<AppArtifactAbi, string> = { universal: 'Universal', 'arm64-v8a': 'ARM64', 'armeabi-v7a': 'ARMv7', x86: 'x86', x86_64: 'x86_64' }
const statusLabels: Record<AdminAppRelease['status'], string> = { draft: '草稿', verified: '已校验', published: '已发布', paused: '已暂停', revoked: '已撤回' }
const statusTypes: Record<AdminAppRelease['status'], 'info' | 'success' | 'warning' | 'danger'> = { draft: 'info', verified: 'success', published: 'success', paused: 'warning', revoked: 'danger' }
const emptyForm = (): CreateAppReleaseInput => ({ versionName: '', versionCode: 1, channel: 'stable', notes: '', minSupportedVersionCode: 0, forceUpdate: false, mandatoryAfter: 0, rolloutPercent: 100 })
const releases = ref<AdminAppRelease[]>([])
const total = ref(0)
const page = ref(1)
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const dialogOpen = ref(false)
const editing = ref<AdminAppRelease | null>(null)
const form = reactive<CreateAppReleaseInput>(emptyForm())
const formError = ref('')
const files = reactive<Partial<Record<AppArtifactAbi, File | null>>>({})
const settings = ref<{ packageName: string; signerSha256: string; feedUrl: string; signingConfigured: boolean; verifierConfigured: boolean }>()
const dialogTitle = computed(() => editing.value ? '编辑发布策略' : '创建版本草稿')
const canPublish = (release: AdminAppRelease) => ['verified', 'paused'].includes(release.status) && release.artifacts.length > 0

function validateForm(input: CreateAppReleaseInput): string {
  if (!input.versionName.trim()) return '请填写版本名称'
  if (!Number.isSafeInteger(input.versionCode) || input.versionCode < 1) return 'versionCode 必须是正整数'
  if (!['stable', 'preview'].includes(input.channel)) return '发布渠道无效'
  if (!Number.isSafeInteger(input.minSupportedVersionCode) || input.minSupportedVersionCode < 0) return '最低支持版本号必须是非负整数'
  if (input.minSupportedVersionCode > input.versionCode) return '最低支持版本号应小于或等于目标版本号'
  if (typeof input.forceUpdate !== 'boolean') return '强制更新开关无效'
  if (!Number.isSafeInteger(input.mandatoryAfter) || input.mandatoryAfter < 0) return 'mandatoryAfter 必须是非负 epoch 秒'
  if (!Number.isInteger(input.rolloutPercent) || input.rolloutPercent < 0 || input.rolloutPercent > 100) return '灰度比例必须在 0 到 100 之间'
  return ''
}
function resetForm() { Object.assign(form, emptyForm()); for (const abi of abis) files[abi] = null; formError.value = '' }
function openCreate() { editing.value = null; resetForm(); dialogOpen.value = true }
function openEdit(release: AdminAppRelease) { resetForm(); editing.value = release; Object.assign(form, { versionName: release.versionName, versionCode: release.versionCode, channel: release.channel, notes: release.notes, minSupportedVersionCode: release.minSupportedVersionCode, forceUpdate: release.forceUpdate, mandatoryAfter: release.mandatoryAfter, rolloutPercent: release.rolloutPercent }); formError.value = ''; dialogOpen.value = true }
function openUpload(release: AdminAppRelease) { openEdit(release) }
function formatDate(value: number | null) { return value ? new Date(value * 1000).toLocaleString() : '—' }
function formatSize(value: number) { return (value / 1024 / 1024).toFixed(1) + ' MB' }
function setFile(abi: AppArtifactAbi, event: Event) { files[abi] = ((event.target as HTMLInputElement).files || [])[0] || null }
const errorMessages: Record<string, string> = {
  app_update_revision_conflict: '版本已被修改，请刷新后重新核对',
  app_update_version_exists: '版本号已存在，请使用新的 versionCode',
  app_update_release_revoked: '此版本已撤回',
  app_update_min_supported_invalid: '最低支持版本号应小于或等于目标版本号',
  app_update_release_is_immutable: '当前版本制品已锁定，请创建新草稿',
  app_update_artifact_abi_exists: '该 ABI 的制品已存在，请核对上传文件',
  app_update_invalid_transition: '当前版本状态不支持此操作，请刷新后重试',
  app_update_artifacts_missing: '请先上传 APK 制品',
  app_update_artifacts_not_verified: '请先完成全部 APK 制品校验',
  app_update_upload_invalid: '上传文件或 ABI 无效，请重新选择 APK',
  app_update_artifact_size_invalid: 'APK 为空或超过服务端大小限制',
  app_update_apk_tools_not_configured: '服务端 APK 校验工具尚未配置',
  app_update_signing_not_configured: '服务端更新清单签名尚未配置',
  app_update_storage_not_configured: '服务端 APK 存储尚未配置',
  app_update_storage_write_failed: 'APK 存储写入失败，请检查服务端存储',
  app_update_apk_signer_invalid: 'APK 签名证书无效',
  app_update_apk_verification_failed: 'APK 签名校验失败，请检查构建产物',
  app_update_apk_tool_failed: '服务端 APK 校验工具执行失败',
  app_update_apk_abi_mismatch: 'APK 架构与所选 ABI 不一致',
  app_update_apk_metadata_missing: 'APK 缺少包名或版本信息',
  app_update_apk_metadata_invalid: 'APK 元数据无效',
  app_update_release_not_found: '该版本已不存在，请刷新列表',
}
function friendlyError(failure: unknown, fallback = '操作失败，请稍后重试'): string {
  const message = typeof failure === 'string' ? failure : failure instanceof Error ? failure.message : ''
  const code = message.match(/app_update_[a-zA-Z0-9_]+/)?.[0]
  if (code && errorMessages[code]) return errorMessages[code]!
  if (code?.startsWith('app_update_apk_') && code.endsWith('_mismatch')) return 'APK 包名、版本、签名或文件信息与发布配置不一致'
  if (code) return fallback + '（' + code + '）'
  if (/network|timeout|fetch/i.test(message)) return '网络连接失败或请求超时，请稍后重试'
  return /[\u4e00-\u9fff]/.test(message) ? message : fallback
}
let refreshGeneration = 0
async function refresh() { const generation = ++refreshGeneration; loading.value = true; error.value = ''; try { const result = await appReleases.list(page.value); if (generation !== refreshGeneration) return; releases.value = result.items; total.value = result.total } catch (failure) { if (generation === refreshGeneration) error.value = friendlyError(failure, '读取版本列表失败') } finally { if (generation === refreshGeneration) loading.value = false } }
async function reloadAfterConflict(failure: unknown) { dialogOpen.value = false; resetForm(); await refresh(); ElMessage.warning(friendlyError(failure, '版本状态已变化，请重新核对') + (error.value ? '；列表刷新失败，请手动刷新' : '；列表已刷新，请重新核对')) }
function handleFailure(failure: unknown) { if (failure instanceof AppReleaseError && failure.status === 409) { void reloadAfterConflict(failure); return } ElMessage.error(friendlyError(failure)) }
async function saveRelease() { if (busy.value) return; formError.value = validateForm(form); if (formError.value) return; busy.value = true; try { if (editing.value) { const payload: UpdateAppReleaseInput = { revision: editing.value.revision, notes: form.notes, minSupportedVersionCode: form.minSupportedVersionCode, forceUpdate: form.forceUpdate, mandatoryAfter: form.mandatoryAfter, rolloutPercent: form.rolloutPercent }; await appReleases.update(editing.value.id, payload); ElMessage.success('发布策略已保存') } else { await appReleases.create({ ...form }); ElMessage.success('版本草稿已创建') }; dialogOpen.value = false; await refresh() } catch (failure) { handleFailure(failure) } finally { busy.value = false } }
async function uploadFiles(release: AdminAppRelease) { if (busy.value || !['draft', 'verified'].includes(release.status)) return; const selected = abis.filter(abi => files[abi]); if (!selected.length) { ElMessage.warning('请至少选择一个 APK 文件'); return }; busy.value = true; try { let current = release; for (const abi of selected) { current = await appReleases.uploadArtifact(current.id, files[abi]!, abi, current.revision); editing.value = current; files[abi] = null } ElMessage.success('已上传 ' + selected.length + ' 个 ABI 制品'); dialogOpen.value = false; await refresh() } catch (failure) { handleFailure(failure) } finally { busy.value = false } }
const canVerify = (release: AdminAppRelease) => ['draft', 'verified'].includes(release.status)
async function verify(release: AdminAppRelease) { if (!canVerify(release)) return; await runAction(release, 'verify', '开始校验 APK？') }
async function runAction(release: AdminAppRelease, action: 'verify' | 'publish' | 'pause' | 'revoke', message: string) { if (busy.value) return; try { await ElMessageBox.confirm(message, '确认操作', { type: action === 'revoke' ? 'warning' : 'info', confirmButtonText: '确认', cancelButtonText: '取消' }); busy.value = true; if (action === 'verify') await appReleases.verify(release.id, release.revision); else await appReleases.action(release.id, action, release.revision); ElMessage.success('操作已完成'); await refresh() } catch (failure) { if (failure !== 'cancel' && failure !== 'close') handleFailure(failure) } finally { busy.value = false } }
function actionLabel(action: 'publish' | 'pause' | 'revoke', status?: AdminAppRelease['status']) { return action === 'publish' ? (status === 'paused' ? '恢复发布' : '发布') : action === 'pause' ? '暂停' : '撤回' }

onMounted(async () => { await refresh(); try { settings.value = await appReleases.settings() } catch { /* supplementary */ } })
</script>

<template>
  <div class="release-page">
    <div class="page-intro"><div><p class="eyebrow">SIGNED UPDATE FEED</p><h1>应用版本</h1><p class="subtitle">管理版本策略、APK 制品和公开更新清单。</p></div><div class="intro-actions"><ElButton @click="refresh" :loading="loading">刷新</ElButton><ElButton type="primary" @click="openCreate">创建草稿</ElButton></div></div>
    <ElAlert v-if="settings" class="settings-alert" type="info" :closable="false">包名 {{ settings.packageName }} · Feed {{ settings.feedUrl }} · 签名 {{ settings.signerSha256.slice(0, 12) }}… · 清单签名 {{ settings.signingConfigured ? '已配置' : '未配置' }} · APK 校验器 {{ settings.verifierConfigured ? '已配置' : '未配置' }}</ElAlert>
    <ElAlert v-if="error" type="error" show-icon :closable="false" class="error-alert">{{ error }}</ElAlert>
    <ElCard shadow="never" class="release-card"><p class="mobile-table-hint">左右滑动查看状态、发布时间和操作</p><ElTable :data="releases" v-loading="loading" row-key="id" empty-text="暂无应用版本">
      <ElTableColumn type="expand"><template #default="{ row }"><div class="release-detail"><div class="detail-grid"><div><span>revision</span><strong>{{ row.revision }}</strong></div><div><span>最低支持</span><strong>{{ row.minSupportedVersionCode }}</strong></div><div><span>强制更新</span><strong>{{ row.forceUpdate ? '已开启' : '未开启' }}</strong></div><div><span>mandatoryAfter</span><strong>{{ row.mandatoryAfter || '0（立即）' }}</strong></div><div><span>灰度</span><strong>{{ row.rolloutPercent }}%</strong></div></div><p class="muted">客户端回报次数（不代表实际安装设备数）</p><div class="detail-grid"><div><span>已下载</span><strong>{{ row.metrics?.downloaded ?? 0 }}</strong></div><div><span>安装尝试</span><strong>{{ row.metrics?.install_started ?? 0 }}</strong></div><div><span>安装成功</span><strong>{{ row.metrics?.install_succeeded ?? 0 }}</strong></div><div><span>安装失败</span><strong>{{ row.metrics?.install_failed ?? 0 }}</strong></div><div><span>已取消</span><strong>{{ row.metrics?.cancelled ?? 0 }}</strong></div></div><p>包名：{{ row.packageName }} · 发布时间：{{ formatDate(row.publishedAt) }}</p><ElAlert v-if="row.verificationError" type="error" :closable="false">{{ friendlyError(row.verificationError) }}</ElAlert><p v-if="row.notes" class="notes">{{ row.notes }}</p><ElTable :data="row.artifacts" size="small"><ElTableColumn prop="abi" label="ABI" width="150" /><ElTableColumn label="APK" min-width="220"><template #default="{ row: artifact }">{{ artifact.url || '待生成' }}</template></ElTableColumn><ElTableColumn label="校验 / 签名" min-width="260"><template #default="{ row: artifact }"><span class="hash">{{ artifact.sha256 }}<br>{{ artifact.signerSha256 }}</span></template></ElTableColumn><ElTableColumn label="SDK / 大小" width="150"><template #default="{ row: artifact }">{{ artifact.minSdk }} / {{ artifact.targetSdk }} · {{ formatSize(artifact.size) }}</template></ElTableColumn></ElTable></div></template></ElTableColumn>
      <ElTableColumn label="版本" min-width="180"><template #default="{ row }"><strong>{{ row.versionName }}</strong><span class="muted"> #{{ row.versionCode }}</span></template></ElTableColumn><ElTableColumn prop="channel" label="渠道" width="100"><template #default="{ row }"><ElTag :type="row.channel === 'stable' ? 'success' : 'info'">{{ row.channel }}</ElTag></template></ElTableColumn><ElTableColumn label="状态" width="110"><template #default="{ row }"><ElTag :type="statusTypes[row.status as AdminAppRelease['status']]">{{ statusLabels[row.status as AdminAppRelease['status']] }}</ElTag></template></ElTableColumn><ElTableColumn label="创建时间" width="170"><template #default="{ row }">{{ formatDate(row.createdAt) }}</template></ElTableColumn><ElTableColumn label="操作" width="340"><template #default="{ row }"><ElButton link @click="openEdit(row as AdminAppRelease)" :disabled="busy || row.status === 'revoked'">编辑</ElButton><ElButton link @click="openUpload(row as AdminAppRelease)" :disabled="busy || !['draft', 'verified'].includes(row.status)">上传</ElButton><ElButton link type="success" @click="verify(row as AdminAppRelease)" :disabled="busy || !canVerify(row as AdminAppRelease)">校验</ElButton><ElDropdown v-if="row.status !== 'revoked'" @command="(command: 'publish' | 'pause' | 'revoke') => runAction(row as AdminAppRelease, command, '确认' + actionLabel(command, row.status) + '此版本？')" :disabled="busy"><ElButton link type="primary">更多</ElButton><template #dropdown><ElDropdownMenu><ElDropdownItem command="publish" :disabled="!canPublish(row as AdminAppRelease)">{{ row.status === 'paused' ? '恢复发布' : '发布' }}</ElDropdownItem><ElDropdownItem command="pause" :disabled="row.status !== 'published'">暂停</ElDropdownItem><ElDropdownItem command="revoke" divided>撤回</ElDropdownItem></ElDropdownMenu></template></ElDropdown></template></ElTableColumn>
    </ElTable><div class="pager"><ElPagination v-model:current-page="page" :page-size="20" :total="total" layout="total, prev, pager, next" @current-change="refresh" /></div></ElCard>
    <ElDialog v-model="dialogOpen" :title="dialogTitle" width="min(720px, 95vw)" :close-on-click-modal="!busy" :close-on-press-escape="!busy" :show-close="!busy" destroy-on-close><ElForm label-position="top" :disabled="busy"><div class="form-grid"><ElFormItem label="版本名称"><ElInput v-model="form.versionName" :disabled="!!editing" placeholder="例如 1.2.0" /></ElFormItem><ElFormItem label="versionCode"><ElInputNumber v-model="form.versionCode" :disabled="!!editing" :min="1" :precision="0" /></ElFormItem><ElFormItem label="渠道"><ElSelect v-model="form.channel" :disabled="!!editing"><ElOption label="stable" value="stable" /><ElOption label="preview" value="preview" /></ElSelect></ElFormItem><ElFormItem label="灰度比例"><ElInputNumber v-model="form.rolloutPercent" :min="0" :max="100" :precision="0" /><span class="suffix">%</span></ElFormItem><ElFormItem label="最低支持 versionCode"><ElInputNumber v-model="form.minSupportedVersionCode" :min="0" :precision="0" /></ElFormItem><ElFormItem label="强制更新"><ElSwitch v-model="form.forceUpdate" /><span class="switch-hint">开启后，低于此版本的客户端必须完成更新</span></ElFormItem><ElFormItem label="mandatoryAfter（epoch 秒，0 为立即）"><ElInputNumber v-model="form.mandatoryAfter" :min="0" :precision="0" controls-position="right" /></ElFormItem></div><ElFormItem label="更新说明"><ElInput v-model="form.notes" type="textarea" :rows="3" maxlength="2000" show-word-limit /></ElFormItem><ElAlert v-if="formError" type="error" :closable="false">{{ formError }}</ElAlert><template v-if="editing && ['draft', 'verified'].includes(editing.status)"><div class="upload-heading"><span>APK 制品（当前 revision {{ editing.revision }}）</span><small>每个 ABI 单独上传，服务端会校验 package/version/hash/签名。</small></div><div class="upload-grid"><div v-for="abi in abis" :key="abi" class="upload-item"><span>{{ abiLabels[abi] }}</span><input type="file" :disabled="busy" accept=".apk,application/vnd.android.package-archive" @change="setFile(abi, $event)"><small>{{ files[abi]?.name || '未选择文件' }}</small></div></div></template></ElForm><template #footer><ElButton :disabled="busy" @click="dialogOpen = false">取消</ElButton><ElButton v-if="editing && ['draft', 'verified'].includes(editing.status)" :loading="busy" @click="uploadFiles(editing)">上传选中文件</ElButton><ElButton type="primary" :loading="busy" @click="saveRelease">{{ editing ? '保存策略' : '创建草稿' }}</ElButton></template></ElDialog>
  </div>
</template>

<style scoped>
.mobile-table-hint { display: none; }
.release-page { min-width: 0; max-width: 1480px; margin: 0 auto; }.page-intro { display: flex; justify-content: space-between; align-items: flex-end; gap: 20px; margin-bottom: 22px; }.eyebrow { margin: 0 0 7px; color: #0071e3; font-size: 11px; font-weight: 700; letter-spacing: .12em; }h1 { margin: 0; color: var(--xboard-text-strong); font-size: 32px; letter-spacing: -.03em; }.subtitle { margin: 8px 0 0; color: var(--xboard-text-muted); }.intro-actions { display: flex; gap: 10px; }.settings-alert, .error-alert { margin-bottom: 16px; }.release-card { border: 0; border-radius: 18px; }.release-detail { padding: 8px 18px 18px; }.detail-grid { display: grid; grid-template-columns: repeat(4, minmax(120px, 1fr)); gap: 14px; margin-bottom: 14px; }.detail-grid div { display: grid; gap: 4px; }.detail-grid span, .upload-item small, .upload-heading small { color: var(--xboard-text-muted); font-size: 12px; }.notes { white-space: pre-wrap; color: var(--xboard-text-secondary); }.muted { color: var(--xboard-text-muted); }.hash { word-break: break-all; font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-size: 11px; }.pager { display: flex; justify-content: flex-end; padding-top: 20px; }.form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 18px; }.form-grid :deep(.el-input-number), .form-grid :deep(.el-select) { width: 100%; }.switch-hint { display: block; margin-left: 10px; color: var(--xboard-text-muted); font-size: 12px; }.suffix { margin-left: 8px; color: var(--xboard-text-muted); }.upload-heading { display: grid; gap: 4px; margin: 18px 0 10px; font-weight: 600; }.upload-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }.upload-item { display: grid; gap: 6px; padding: 12px; border: 1px solid var(--el-border-color-light); border-radius: 10px; }@media (max-width: 760px) { .mobile-table-hint { display: block; margin: 0 0 12px; font-size: 12px; color: var(--xboard-text-muted); } .release-card :deep(.el-scrollbar__bar.is-horizontal) { height: 8px; } .page-intro { align-items: flex-start; flex-direction: column; }.detail-grid, .form-grid, .upload-grid { grid-template-columns: 1fr; }.release-card { overflow-x: auto; }}
</style>