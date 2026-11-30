<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Connection, RefreshRight } from '@element-plus/icons-vue'
import { getFluxConnection, testFluxConnection } from '@/api/fluxEntry'
import type { FluxConnectionInfo, FluxConnectionTest } from '@/api/fluxEntry'

const props = defineProps<{ refreshKey: string | null }>()
const info = ref<FluxConnectionInfo | null>(null)
const result = ref<FluxConnectionTest | null>(null)
const loading = ref(false)
const testing = ref(false)
const error = ref('')
let revision = 0
const status = computed(() => !info.value ? '未知' : !info.value.configured ? '配置不完整' : result.value ? '已连通' : error.value ? '连接失败' : '尚未测试')

async function load() {
  const id = ++revision
  loading.value = true; testing.value = false; info.value = null; result.value = null; error.value = ''
  try { const data = await getFluxConnection(); if (id === revision) info.value = data }
  catch { if (id === revision) error.value = '读取 Flux 配置状态失败。' }
  finally { if (id === revision) loading.value = false }
}
async function check() {
  if (!info.value?.configured || testing.value) return
  const id = ++revision
  testing.value = true; result.value = null; error.value = ''
  try { const data = await testFluxConnection(); if (id === revision) result.value = data }
  catch { if (id === revision) error.value = '读取转发列表失败，请检查面板地址、网络和凭据。' }
  finally { if (id === revision) testing.value = false }
}
watch(() => props.refreshKey, load, { immediate: true })
onBeforeUnmount(() => { revision++ })
</script>

<template>
  <section aria-label="Flux 生产连接" :aria-busy="loading || testing" class="flux-connection">
    <h3>Flux 入口连接</h3>
    <dl>
      <dt>面板地址</dt><dd>{{ info?.url || (info ? '未配置有效 HTTPS 地址' : '—') }}</dd>
      <dt>访问令牌</dt><dd>{{ info ? (info.token_present ? '已设置' : '未设置') : '—' }}</dd>
      <dt>连接状态</dt><dd aria-live="polite">{{ loading ? '读取中' : testing ? '正在测试' : status }}</dd>
      <template v-if="result"><dt>本次检测</dt><dd>{{ new Date(result.checked_at).toLocaleString() }} · {{ result.rule_count }} 条可见转发</dd></template>
    </dl>
    <ElAlert v-if="error" :title="error" type="warning" :closable="false" show-icon />
    <div class="flux-actions">
      <ElButton :icon="Connection" :disabled="!info?.configured || loading" :loading="testing" @click="check">测试连接</ElButton>
      <ElButton v-if="!info && !loading" :icon="RefreshRight" @click="load">重新读取</ElButton>
      <RouterLink :to="{ name: 'FluxEntry' }">入口管理</RouterLink>
    </div>
  </section>
</template>

<style scoped>
.flux-connection h3 { margin: 0 0 12px; font-size: 15px; }
.flux-connection dl { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 8px 20px; margin: 0 0 14px; }
.flux-connection dt { color: var(--xboard-text-secondary); }
.flux-connection dd { margin: 0; overflow-wrap: anywhere; }
.flux-actions { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; margin-top: 12px; }
.flux-actions a { color: var(--el-color-primary); }
</style>
