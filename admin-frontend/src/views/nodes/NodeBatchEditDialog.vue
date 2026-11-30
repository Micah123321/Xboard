<script setup lang="ts">
import { computed, reactive, watch } from 'vue'
import { ElMessage } from 'element-plus'
import type { AdminNodeBatchUpdatePayload, AdminPlanListItem, AdminServerGroupItem, AdminSubscriptionLabel } from '@/types/api'
import { buildNodeBatchEditPayload, createNodeBatchEditForm } from '@/utils/nodeBatchEditor'
import SubscriptionLabelPicker from './SubscriptionLabelPicker.vue'

type NodeBatchEditPayload = Omit<AdminNodeBatchUpdatePayload, 'ids'>

const props = defineProps<{
  visible: boolean
  groups: AdminServerGroupItem[]
  selectedCount: number
  loading?: boolean
  labels: AdminSubscriptionLabel[]
  plans: AdminPlanListItem[]
  labelLoadError?: string
  planLoadError?: string
  optionsLoading?: boolean
}>()

const emit = defineEmits<{
  'update:visible': [value: boolean]
  submit: [payload: NodeBatchEditPayload]
  retryOptions: []
}>()

const form = reactive(createNodeBatchEditForm())

const booleanOptions = [
  { update: 'updateChildRate', value: 'childRateEnabled', label: '子节点独立倍率', hint: '仅非 Snell 子节点；父节点须支持独立计费，开启后刷新订阅。' },
  { update: 'updateEntryPoints', value: 'entryPointsEnabled', label: '随机入口', hint: '主入口与额外入口随机下发；需已配置额外入口。' },
  { update: 'updateShow', value: 'show', label: '前台显示', hint: '控制前台可见性；自动上线或检测规则仍会影响显示。' },
  { update: 'updateAutoOnline', value: 'autoOnline', label: '自动上线', hint: '在线显示，离线隐藏；关闭时同时关闭重连冷却。' },
  { update: 'updateCooldown', value: 'autoOnlineCooldownEnabled', label: '重连冷却', hint: '需开启自动上线；1 小时内断连超过 10 次，隐藏 6 小时。' },
  { update: 'updateGfwCheck', value: 'gfwCheckEnabled', label: '墙检测托管', hint: '被墙时隐藏，恢复后显示；子节点跟随父节点。' },
  { update: 'updateTcpCheck', value: 'tcpCheckEnabled', label: 'TCP 端口检测', hint: '仅子节点：检测入口连通性，SS 多入口同时验证转发。' },
  { update: 'updateBandwidthCheck', value: 'bandwidthCheckEnabled', label: '带宽检测', hint: '连续 3 次低于阈值自动停用；关闭解除带宽阻断。' },
  { update: 'updateEnabled', value: 'enabled', label: '启用节点', hint: '关闭后停用，保留配置。' },
] as const

type BooleanOption = typeof booleanOptions[number]
const hasEnabledField = computed(() => Object.keys(buildNodeBatchEditPayload(form)).length > 0)
const changedFieldCount = computed(() => Object.keys(buildNodeBatchEditPayload(form)).length)

function setBooleanOption(option: BooleanOption, value: string | number | boolean | undefined) {
  form[option.update] = value !== -1
  if (value !== -1) form[option.value] = value === 1
}

function resetForm() {
  Object.assign(form, createNodeBatchEditForm())
}

function closeDialog() {
  emit('update:visible', false)
}

function handleSubmit() {
  if (!hasEnabledField.value) {
    ElMessage.warning('请至少开启一个需要批量修改的字段')
    return
  }

  if (form.updateHost && !form.host.trim()) {
    ElMessage.warning('请输入新的节点地址 host')
    return
  }

  if (form.updateRate && (!Number.isFinite(Number(form.rate)) || Number(form.rate) <= 0)) {
    ElMessage.warning('请输入大于 0 的倍率')
    return
  }

  if (form.updateSubscriptionLabel && form.labelAction === 'assign') {
    if (props.optionsLoading || props.labelLoadError || props.planLoadError) {
      ElMessage.warning('请重试加载标签与套餐后再绑定订阅标签')
      return
    }
    if (form.subscriptionLabelId == null || !props.labels.some((label) => label.id === form.subscriptionLabelId)) {
      ElMessage.warning('请选择订阅标签，或明确选择清除标签，恢复原规则')
      return
    }
  }
  emit('submit', buildNodeBatchEditPayload(form))
}

watch(
  () => props.visible,
  (visible) => {
    if (visible) {
      resetForm()
    }
  },
)
</script>

<template>
  <ElDialog
    :model-value="props.visible"
    width="min(760px, calc(100vw - 24px))"
    top="4vh"
    class="node-batch-edit-dialog"
    destroy-on-close
    @close="closeDialog"
    @update:model-value="emit('update:visible', $event)"
  >
    <div class="batch-shell">
      <header class="batch-hero">
        <div>
          <h2>批量修改节点</h2>
          <p>仅修改已选节点；未选择的项目保持不变。</p>
        </div>
        <ElTag round effect="dark">
          已选 {{ props.selectedCount }} 个节点
        </ElTag>
      </header>

      <section class="batch-section" data-testid="batch-subscription-label">
        <ElCheckbox v-model="form.updateSubscriptionLabel" data-testid="enable-batch-subscription-label">修改订阅标签</ElCheckbox>
        <template v-if="form.updateSubscriptionLabel">
          <ElRadioGroup v-model="form.labelAction" class="batch-label-actions">
            <ElRadio value="assign">绑定订阅标签</ElRadio>
            <ElRadio value="clear" data-testid="clear-batch-subscription-label">清除标签并恢复原节点规则</ElRadio>
          </ElRadioGroup>
          <SubscriptionLabelPicker
            v-if="form.labelAction === 'assign'"
            v-model="form.subscriptionLabelId" :labels="props.labels" :plans="props.plans"
            :label-load-error="props.labelLoadError" :plan-load-error="props.planLoadError"
            :loading="props.optionsLoading" @retry="emit('retryOptions')"
          />
          <ElAlert v-else title="清除标签后恢复各节点的手动套餐与权限组规则。" type="warning" :closable="false" show-icon />
        </template>
      </section>
      <section class="batch-section">
        <label class="batch-switch-card">
          <div>
            <strong>节点地址</strong>
            <span>替换域名或 IP，保留端口。</span>
          </div>
          <ElSwitch v-model="form.updateHost" />
        </label>

        <ElInput
          v-model="form.host"
          :disabled="!form.updateHost"
          placeholder="例如 node.example.com 或 1.2.3.4"
        />
      </section>

      <section class="batch-section">
        <label class="batch-switch-card">
          <div>
            <strong>权限组</strong>
            <span>替换原权限组；留空则清空。</span>
          </div>
          <ElSwitch v-model="form.updateGroups" />
        </label>

        <ElSelect
          v-model="form.groupIds"
          multiple
          collapse-tags
          collapse-tags-tooltip
          :disabled="!form.updateGroups"
          placeholder="请选择权限组"
        >
          <ElOption
            v-for="group in props.groups"
            :key="group.id"
            :label="group.name"
            :value="group.id"
          />
        </ElSelect>
      </section>

      <section class="batch-section">
        <label class="batch-switch-card">
          <div>
            <strong>基础倍率</strong>
            <span>统一基础倍率，保留动态倍率规则。</span>
          </div>
          <ElSwitch v-model="form.updateRate" />
        </label>

        <ElInputNumber
          v-model="form.rate"
          :disabled="!form.updateRate"
          :min="0.01"
          :step="0.01"
          :precision="2"
          :controls="false"
          class="full-width"
        />
      </section>

      <section class="batch-section batch-options" aria-label="节点选项">
        <div class="batch-options__head">
          <h3>节点选项</h3>
          <span>选择本次要应用的状态</span>
        </div>
        <div
          v-for="option in booleanOptions"
          :key="option.value"
          class="batch-option"
          :class="{ 'batch-option--changed': form[option.update] }"
          :data-testid="'batch-' + option.value"
        >
          <div class="batch-option__copy">
            <strong>{{ option.label }}</strong>
            <p>{{ option.hint }}</p>
          </div>
          <ElRadioGroup
            :model-value="form[option.update] ? Number(form[option.value]) : -1"
            :aria-label="option.label"
            size="small"
            @update:model-value="setBooleanOption(option, $event)"
          >
            <ElRadioButton :value="-1">保持不变</ElRadioButton>
            <ElRadioButton :value="1">开启</ElRadioButton>
            <ElRadioButton :value="0">关闭</ElRadioButton>
          </ElRadioGroup>
        </div>
      </section>
    </div>

    <template #footer>
      <div class="batch-footer">
        <span class="batch-footer__hint">本次修改 {{ changedFieldCount }} 项</span>
        <div class="batch-footer__actions">
          <ElButton @click="closeDialog">取消</ElButton>
          <ElButton type="primary" :loading="props.loading" :disabled="!hasEnabledField" @click="handleSubmit">
            确认批量修改
          </ElButton>
        </div>
      </div>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss" src="./NodeBatchEditDialog.scss"></style>
