import type { Artifact, TaskState, BatchState, Batch, EnrollmentStatus } from '@/types/nodeUpdates'
export const taskLabels: Record<TaskState, string> = { queued: '排队中', claimed: '已领取', downloading: '下载中', verifying_artifacts: '校验制品中', installing: '安装中', verifying: '健康验证中', succeeded: '更新成功', failed: '失败', canceled: '已取消', skipped: '已跳过（已是目标版本）', rolling_back: '回滚中', rolled_back: '已回滚', rollback_failed: '回滚失败', uncertain: '结果不确定（持续占用容量，需核验）' }
export const batchLabels: Record<BatchState, string> = { running: '进行中', paused: '已暂停', canceling: '取消中（等待在途事务结束）', completed: '已结束（不代表全部成功）', canceled: '已取消' }
const reasons: Record<string, string> = { update_available: '有新版本可安装', no_release: '等待自动构建版本', version_unknown: '尚未识别固定版本号', active_batch: '已有更新批次，请先处理当前批次', release_source_unavailable: '暂未获取到构建清单，请稍后重试', invalid_release_manifest: '构建清单格式错误', invalid_release_source: '版本源配置错误', supported: '支持自动更新', unsupported: '不支持自动更新', docker: 'Docker 不支持，请按镜像部署流程更新', openrc: 'OpenRC 仅支持手工更新', unsupported_os: '操作系统不支持', unsupported_arch: '架构不支持', shared_binary_layout: '共享二进制布局不支持', local_disabled: '本地已禁用', not_reported: '尚未报告能力', not_enrolled: '尚未登记更新执行器', already_current: '已是目标版本且散列一致', version_conflict: '同版本散列冲突', downgrade_forbidden: '禁止降级', binary_version_mismatch: '双二进制版本不一致', download_failed: '下载失败', checksum_mismatch: 'SHA256 不匹配', size_mismatch: '文件大小不匹配', arch_mismatch: '架构不匹配', backup_failed: '备份失败', lease_expired: '租约过期', policy_disabled: '策略已关闭', batch_paused: '批次已暂停', batch_running: '批次仍在运行', batch_canceling: '批次正在取消，等待在途任务结束', task_uncertain: '任务结果待人工核验', release_superseded: '已由更新版本接替', batch_canceled: '批次已取消', release_revoked: '发行已撤销', restart_failed: '重启失败', health_failed: '健康检查失败', rollback_legacy_health: '已回滚，旧版本采用降级健康检查', rollback_failed: '回滚失败', manual_resolution: '已人工核验处理', revision_conflict: '配置已被修改，已刷新，请重新核对后保存', policy_changed: '安装策略已变化', capacity_exhausted: '并发容量已满', scope_conflict: '绑定范围与现有安装冲突', task_terminal: '任务已结束', invalid_credentials: '登录凭据失效', scope_mismatch: '范围不匹配', not_found: '资源不存在', validation_failed: '参数校验失败', idempotency_conflict: '幂等请求冲突', task_claimed: '任务已领取', expected_seq: '事件序号不连续' }
export function batchMetrics(batch: Batch) {
 const counts = batch.counts
 const total = Object.values(counts).reduce((sum, value) => sum + value, 0)
 const finished = counts.succeeded + counts.failed + counts.rolled_back + counts.rollback_failed + counts.canceled + counts.skipped
 const active = counts.claimed + counts.downloading + counts.verifying_artifacts + counts.installing + counts.verifying + counts.rolling_back
 return { total, finished, active, failed: counts.failed + counts.rolled_back + counts.rollback_failed, percent: total ? Math.round(finished * 100 / total) : 0 }
}
export function batchResultLabel(batch: Batch) {
 const metrics = batchMetrics(batch)
 if (!['completed', 'canceled'].includes(batch.state)) return batchLabels[batch.state]
 if (!metrics.total) return '已结束，无任务'
 if (metrics.failed) return '已结束，有失败任务'
 if (batch.counts.uncertain) return '已结束，仍有结果待核验'
 if (batch.counts.skipped === metrics.total) return '全部已是目标版本'
 if (batch.counts.succeeded === metrics.total) return '全部更新成功'
 if (batch.counts.canceled === metrics.total) return '全部任务已取消'
 if (batch.counts.canceled) return '已结束，含取消任务'
 if (batch.counts.succeeded + batch.counts.skipped === metrics.total) return '更新完成，含已是目标版本'
 return batchLabels[batch.state]
}
export function reasonLabel(code: string | null) { return code ? (reasons[code] || '服务端原因：' + code) : '—' }
export function enrollmentStatusLabel(status?: EnrollmentStatus | null): string {
 if (!status) return '尚未收到接入执行结果'
 const stages: Record<EnrollmentStatus['stage'], string> = { bootstrap: '启动接入服务', layout: '检查安装布局', lock: '等待更新锁', config: '读取现有绑定', authority: '选择管理面板', enroll: '向面板登记', units: '启用更新执行器', poll: '执行器上报' }
 const codes: Record<string, string> = { systemd_failed: '系统服务命令执行失败', shared_binary_layout: '安装路径或共享服务布局未通过检查', unsupported_platform: '当前运行环境尚不支持自动接入', local_disabled: '本地已停用更新执行器', update_busy: '另一更新正在执行', config_invalid: '现有接入配置读取或校验失败', authority_unavailable: '现有绑定中没有可用的 HTTP/HTTPS 管理面板', credential_missing: '现有绑定缺少认证信息', scope_conflict: '绑定范围与已有安装冲突', scope_mismatch: '节点或机器范围校验失败', invalid_credentials: '现有节点认证失败', validation_failed: '登记接口参数校验失败', rate_limited: '登记请求被限流', api_unavailable: '登记接口暂未就绪', transport_failed: '连接管理面板失败', invalid_api_response: '登记接口响应格式错误', unknown_error: '执行失败，需核对节点服务日志' }
 const state = status.state === 'registered' ? '执行器已登记' : status.state === 'disabled' ? '接入已停用' : status.state === 'unsupported' ? '接入受运行环境限制' : status.state === 'retrying' ? '自动接入失败，等待重试' : '自动接入处理中'
 return state + '；阶段：' + stages[status.stage] + (status.code ? '；原因：' + (codes[status.code] ?? '执行失败，需核对节点服务日志') : '')
}
export function discoveryVersionLabel(current: string, latest?: string): string {
 const versionParts = (value: string) => /^v(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/.exec(value)?.slice(1).map(BigInt)
 const installed = versionParts(current)
 if (!installed) return /^[a-f0-9]{7,40}$/i.test(current) ? '提交 SHA 构建，尚未对应固定版本号' : '版本格式暂未识别'
 const target = latest ? versionParts(latest) : undefined
 if (!target) return '等待获取最新版进行比对'
 for (let i = 0; i < 3; i++) {
  if (installed[i]! < target[i]!) return '版本号低于最新版'
  if (installed[i]! > target[i]!) return '版本号高于当前发布源'
 }
 return '版本号与最新版一致'
}
export function positiveIds(value: string): number[] {
 const parts = value.trim().split(/[\s,，]+/)
 if (parts.some(v => !/^[1-9]\d*$/.test(v) || !Number.isSafeInteger(Number(v)))) throw new Error('请输入正整数 ID，以逗号或空格分隔')
 const ids = parts.map(Number)
 if (new Set(ids).size !== ids.length) throw new Error('节点 ID 不得重复')
 return ids
}
export function validateRelease(version: string, artifacts: Artifact[]) {
 if (!/^v(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/.test(version)) throw new Error('版本必须为固定 vMAJOR.MINOR.PATCH，不接受 latest 或预发布')
 if (!artifacts.length) throw new Error('至少选择一个架构')
 for (const artifact of artifacts) {
  const url = new URL(artifact.https_url)
  if (url.protocol !== 'https:' || url.username || url.password || url.hash || artifact.https_url.length > 2048) throw new Error('制品 URL 必须为 HTTPS，且不含用户信息或片段')
  if (!/^[a-f0-9]{64}$/.test(artifact.sha256)) throw new Error('SHA256 必须为可信构建提供的 64 位小写十六进制')
  if (!Number.isSafeInteger(artifact.size_bytes) || artifact.size_bytes < 1 || artifact.size_bytes > 512 * 1024 * 1024) throw new Error('文件大小必须为 1–512MiB 的整数字节数')
 }
 for (const arch of new Set(artifacts.map(a => a.arch))) {
  const pair = artifacts.filter(a => a.arch === arch)
  if (pair.length !== 2 || new Set(pair.map(a => a.component)).size !== 2) throw new Error('每个架构必须恰好包含 mi-node 和 xbctl')
 }
}
