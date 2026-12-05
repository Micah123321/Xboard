<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { CopyDocument, Hide, View } from '@element-plus/icons-vue'
import { fetchNodeInstallCommand } from '@/api/admin'
import type { NodeInstallCertMode, NodeInstallOptions, NodeInstallResult } from '@/types/api'
import { copyToClipboard } from '@/utils/clipboard'

const props = defineProps<{ nodeName: string; initial: NodeInstallResult }>()
const emit = defineEmits<{ close: [] }>()
const { defaults } = props.initial
const mode = ref<NodeInstallCertMode>(defaults.cert_mode ?? '')
const panel = ref(defaults.panel_url ?? '')
const domain = ref(defaults.cert_domain ?? '')
const email = ref(defaults.cert_email ?? '')
const provider = ref(defaults.dns_provider || 'cloudflare')
const certFile = ref(defaults.cert_file ?? '')
const keyFile = ref(defaults.key_file ?? '')
const env = ref('')
const revealed = ref(false)
const manual = ref(props.initial.command ?? '')
const commandInput = ref<HTMLTextAreaElement>()
const saveCertificate = ref(false)
const certificateSaved = ref(props.initial.certificate_saved === true)
const pending = ref(false)
const controller = new AbortController()
const domainMode = computed(() => ['self', 'http', 'dns'].includes(mode.value))
const acme = computed(() => mode.value === 'http' || mode.value === 'dns')
const savedDns = computed(() => props.initial.has_saved_dns_env && provider.value === defaults.dns_provider)
const modes = { none: '不使用证书', self: '自签名', http: 'HTTP 验证', dns: 'DNS 验证', file: '已有证书文件' } as const
const labels: Record<string, string> = { panel_url: '面板地址', cert_mode: '证书模式', cert_domain: '证书域名', cert_email: '证书邮箱', dns_provider: 'DNS 服务商', dns_env: 'DNS 凭据', cert_file: '证书路径', key_file: '私钥路径' }
function configurationIssue(fields: string[]) {
  const missing = fields.map(key => labels[key]).filter(Boolean)
  const messages = missing.length ? ['请补全：' + missing.join('、') + '。'] : []
  if (fields.includes('cert_config')) {
    messages.push(mode.value === 'content' ? '面板证书配置不完整，请检查节点已有证书，或选择其他模式。'
      : '面板会优先使用已存配置。要使用本次修改，请勾选“保存为节点证书配置”。')
  }
  return messages.join('') || '尚未生成命令，请检查安装配置。'
}
const error = ref(props.initial.fields.includes('cert_config') ? configurationIssue(props.initial.fields) : '')
watch(saveCertificate, () => { error.value = '' })
watch([mode, provider], () => { env.value = ''; revealed.value = false; error.value = '' }, { flush: 'sync' })
onBeforeUnmount(() => { controller.abort(); env.value = ''; manual.value = '' })

function options(): NodeInstallOptions {
  const data: NodeInstallOptions = { panel_url: panel.value.trim(), cert_mode: mode.value }
  if (domainMode.value) data.cert_domain = domain.value.trim()
  if (acme.value) data.cert_email = email.value.trim()
  if (mode.value === 'file') { data.cert_file = certFile.value.trim(); data.key_file = keyFile.value.trim() }
  if (mode.value === 'dns') {
    data.dns_provider = provider.value
    const pairs: [string, string][] = []
    for (const line of env.value.split(/\r?\n/)) {
      if (!line.trim()) continue
      const match = /^([A-Za-z_][A-Za-z0-9_]*)=(.+)$/.exec(line)
      if (!match || pairs.some(([key]) => key === match[1])) throw new Error('每行请输入一个不重复的 KEY=VALUE')
      pairs.push([match[1], match[2]])
    }
    if (pairs.length) data.dns_env = Object.fromEntries(pairs)
  }
  return data
}

async function generate() {
  if (pending.value) return
  error.value = ''
  let payload: NodeInstallOptions
  try { payload = options() } catch { error.value = '每行请输入一个不重复的 KEY=VALUE'; return }
  pending.value = true
  const { signal } = controller
  try {
    const result = await fetchNodeInstallCommand(props.initial.node_id, payload, signal, saveCertificate.value)
    if (signal.aborted) return
    if (result.needs_configuration || !result.command) {
      error.value = configurationIssue(result.fields)
      return
    }
    env.value = ''; revealed.value = false
    certificateSaved.value = result.certificate_saved === true
    const copied = await copyToClipboard(result.command, signal).catch(() => false)
    if (signal.aborted) return
    if (copied) {
      ElMessage.success(certificateSaved.value ? '节点证书配置已保存，安装命令已复制' : '安装命令已复制，请在节点实际服务器执行')
      emit('close')
    } else manual.value = result.command
  } catch {
    if (!signal.aborted) error.value = '生成安装命令失败，请检查配置后重试'
  } finally { if (!signal.aborted) pending.value = false }
}
</script>

<template>
  <ElDialog :model-value="true" :title="manual ? '安装命令' : '安装配置'" width="min(460px, calc(100vw - 24px))"
    align-center append-to-body destroy-on-close :close-on-click-modal="false" @close="emit('close')">
    <div class="install-body">
      <p class="install-context"><strong>{{ nodeName }}</strong><span>请在节点实际服务器执行安装命令。</span></p>
      <template v-if="manual">
        <p class="install-warning" role="status">{{ certificateSaved ? '节点证书配置已保存。' : '' }}未能自动复制，请选中命令后手动复制。</p>
        <textarea ref="commandInput" class="install-text" aria-label="待复制的安装命令" :value="manual" rows="4" readonly spellcheck="false" @focus="commandInput?.select()" />
      </template>
      <form v-else id="node-install-form" class="install-form" autocomplete="off" @submit.prevent="generate">
        <label>面板地址<input v-model="panel" type="url" placeholder="https://panel.example.com" required /></label>
        <label>证书模式<select v-model="mode" required>
          <option value="" disabled>请选择证书模式</option>
          <option v-for="(label, key) in modes" :key="key" :value="key">{{ label }}</option>
          <option v-if="defaults.cert_mode === 'content'" value="content">已有面板证书</option>
        </select></label>
        <small v-if="mode === 'content'">将使用面板已存的证书和私钥。</small>
        <label v-if="domainMode">证书域名<input v-model="domain" placeholder="node.example.com" /></label>
        <label v-if="acme">证书邮箱<input v-model="email" type="email" placeholder="admin@example.com" /></label>
        <template v-if="mode === 'dns'">
          <label>DNS 服务商<select v-model="provider"><option value="cloudflare">Cloudflare</option><option value="alidns">阿里云 DNS</option><option v-if="defaults.dns_provider && !['cloudflare', 'alidns'].includes(defaults.dns_provider)" :value="defaults.dns_provider">{{ defaults.dns_provider }}</option></select></label>
          <div class="install-secret-head"><label for="install-env">DNS 凭据</label>
            <ElButton link type="primary" native-type="button" :icon="revealed ? Hide : View" :aria-pressed="revealed" @click="revealed = !revealed">{{ revealed ? '隐藏' : '显示' }}</ElButton>
          </div>
          <textarea id="install-env" v-model="env" class="install-text" :class="{ 'install-masked': !revealed }" rows="3" spellcheck="false" autocapitalize="off" autocomplete="off" placeholder="每行一个 KEY=VALUE" />
          <small v-if="savedDns">{{ props.initial.dns_env_source === 'global' ? '已配置全局 DNS 凭据，留空将沿用。' : '已有 DNS 凭据，留空将沿用。' }}</small>
          <small v-else>可在系统配置 → 节点配置中设置默认 DNS 服务商和凭据。</small>
        </template>
        <template v-if="mode === 'file'">
          <label>证书路径<input v-model="certFile" placeholder="/path/to/fullchain.pem" /></label>
          <label>私钥路径<input v-model="keyFile" placeholder="/path/to/key.pem" /></label>
        </template>
        <div class="install-save">
          <label><input v-model="saveCertificate" type="checkbox" aria-describedby="install-save-help" />保存为节点证书配置</label>
          <small id="install-save-help">保存后，后续安装将直接复用。<template v-if="mode === 'file'">使用新路径需勾选保存。</template></small>
        </div>
        <span v-if="error" class="install-warning" role="alert">{{ error }}</span>
      </form>
    </div>
    <template #footer>
      <ElButton @click="emit('close')">{{ manual ? '关闭' : '取消' }}</ElButton>
      <ElButton v-if="manual" type="primary" @click="commandInput?.focus(); commandInput?.select()">选中命令</ElButton>
      <ElButton v-else type="primary" :icon="CopyDocument" :loading="pending" native-type="submit" form="node-install-form">生成并复制</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.install-body { max-height: calc(100dvh - 150px); overflow-y: auto; overscroll-behavior: contain; }
.install-context { display: grid; gap: 4px; margin: 0 0 16px; color: var(--el-text-color-secondary); }
.install-context strong { color: var(--el-text-color-primary); overflow-wrap: anywhere; }
.install-form { display: grid; gap: 10px; }
.install-form label { display: grid; gap: 4px; color: var(--el-text-color-regular); }
.install-form input:not([type="checkbox"]), .install-form select, .install-text { box-sizing: border-box; width: 100%; min-width: 0; padding: 7px 10px; border: 1px solid var(--el-border-color); border-radius: var(--el-border-radius-base); background: var(--el-bg-color); color: var(--el-text-color-primary); font: inherit; }
.install-form :is(input, select, textarea):focus, .install-text:focus { outline: none; border-color: var(--el-color-primary); }
.install-text { display: block; resize: vertical; font-family: ui-monospace, monospace; }
.install-secret-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: -6px; }
.install-masked { -webkit-text-security: disc; }
@supports not (-webkit-text-security: disc) { .install-masked { color: transparent; caret-color: var(--el-text-color-primary); } }
.install-form small { color: var(--el-text-color-secondary); }
.install-save { display: grid; gap: 3px; padding-top: 10px; border-top: 1px solid var(--el-border-color-lighter); }
.install-save label { display: flex; align-items: center; gap: 8px; width: fit-content; cursor: pointer; color: var(--el-text-color-primary); }
.install-save input { width: 16px; height: 16px; margin: 0; accent-color: var(--el-color-primary); }
.install-save input:focus-visible { outline: 2px solid var(--el-color-primary); outline-offset: 2px; }
.install-save small { padding-left: 24px; }
.install-warning { margin: 0 0 6px; color: var(--el-color-warning-dark-2); }
</style>
