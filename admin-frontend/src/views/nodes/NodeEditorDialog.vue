<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import { Plus } from '@element-plus/icons-vue'
import { saveNode } from '@/api/admin'
import { getNodeVisibilityDisabledReason } from '@/utils/nodes'
import type { AdminNodeItem, AdminNodeRouteItem, AdminPlanListItem, AdminServerGroupItem, AdminSubscriptionLabel } from '@/types/api'
import NodeEditorProtocolSection from './NodeEditorProtocolSection.vue'
import SubscriptionLabelPicker from './SubscriptionLabelPicker.vue'
import {
  applyNodeProtocolDefaults,
  generateRandomRealityShortId,
  createEmptyNodeForm,
  createNodeRateRange,
  createNodeEntryPoint,
  NODE_ENTRY_POINT_LIMIT,
  getNodeProtocolLabel,
  getNodeProtocolOptions,
  toNodeFormModel,
  toNodeSavePayload,
  type NodeFormModel,
  validateNodeForm,
} from '@/utils/nodeEditor'

const props = defineProps<{
  visible: boolean
  mode: 'create' | 'edit'
  node?: AdminNodeItem | null
  groups: AdminServerGroupItem[]
  plans: AdminPlanListItem[]
  planLoadError?: string
  labels: AdminSubscriptionLabel[]
  labelLoadError?: string
  optionsLoading?: boolean
  routes: AdminNodeRouteItem[]
  nodes?: AdminNodeItem[] | null
  allNodes: AdminNodeItem[]
}>()

const emit = defineEmits<{
  'update:visible': [value: boolean]
  success: [message: string]
  retryOptions: []
}>()

const formRef = ref<FormInstance>()
const submitting = ref(false)
const form = reactive<NodeFormModel>(createEmptyNodeForm())

const missingPlanIds = computed(() => form.allowedPlanIds.filter((id) => !props.plans.some((plan) => plan.id === id)))

const protocolOptions = computed(() => getNodeProtocolOptions())
const dialogTitle = computed(() => props.mode === 'create' ? '新建节点' : '编辑节点')
const dialogDescription = computed(() => props.mode === 'create'
  ? '管理所有节点，包括添加、删除、编辑等操作。'
  : '调整节点基础配置、协议细节与排序前置参数。')
const currentProtocolLabel = computed(() => getNodeProtocolLabel(form.type))
const parentNodeOptions = computed(() => props.allNodes.filter((item) => item.id !== props.node?.id))
const showDisabledReason = computed(() => getNodeVisibilityDisabledReason({
  auto_online: form.autoOnline,
  gfw_check_enabled: form.gfwCheckEnabled,
  gfw_auto_hidden: props.node?.gfw_auto_hidden,
  bandwidth_check_enabled: form.bandwidthCheckEnabled,
  bandwidth_health: props.node?.bandwidth_health,
}))

const rules = computed<FormRules<NodeFormModel>>(() => ({
  type: [{ required: true, message: '请选择协议类型', trigger: 'change' }],
  name: [{ required: true, message: '请输入节点名称', trigger: 'blur' }],
  host: [{ required: true, message: '请输入节点地址', trigger: 'blur' }],
  port: [{ required: true, message: '请输入连接端口', trigger: 'blur' }],
  serverPort: [{ required: true, message: '请输入服务端口', trigger: 'blur' }],
  rate: [
    {
      validator: (_rule, value, callback) => {
        if (!Number.isFinite(Number(value)) || Number(value) <= 0) {
          callback(new Error('请输入大于 0 的倍率'))
          return
        }
        callback()
      },
      trigger: 'blur',
    },
  ],
}))

function closeDialog() {
  emit('update:visible', false)
}

function syncForm() {
  Object.assign(form, toNodeFormModel(props.node))
}

function applyProtocolDefaults() {
  applyNodeProtocolDefaults(form)
}

function addEntryPoint() {
  if (form.entryPoints.length >= NODE_ENTRY_POINT_LIMIT) return
  form.entryPoints.push(createNodeEntryPoint())
}

function removeEntryPoint(index: number) {
  form.entryPoints.splice(index, 1)
}

function addRateRange() {
  form.rateTimeRanges.push(createNodeRateRange())
}

function removeRateRange(index: number) {
  if (form.rateTimeRanges.length === 1) {
    form.rateTimeRanges.splice(0, 1, createNodeRateRange())
    return
  }
  form.rateTimeRanges.splice(index, 1)
}

async function handleSubmit() {
  const instance = formRef.value
  if (!instance) {
    return
  }

  const valid = await instance.validate().catch(() => false)
  if (!valid) {
    return
  }

  if (form.subscriptionLabelId == null && form.planRestrictionEnabled && (props.planLoadError || props.optionsLoading)) {
    ElMessage.warning(props.planLoadError || '套餐加载中，请稍后重试')
    return
  }

  const originalLabelId = toNodeFormModel(props.node).subscriptionLabelId
  const labelChanged = form.subscriptionLabelId !== originalLabelId
  if (labelChanged && form.subscriptionLabelId != null && (props.optionsLoading || props.labelLoadError || props.planLoadError)) {
    ElMessage.warning('请重试加载标签与套餐后再更换订阅标签')
    return
  }
  if (labelChanged && form.subscriptionLabelId != null && !props.labels.some((label) => label.id === form.subscriptionLabelId)) {
    ElMessage.warning('所选订阅标签已不存在，请重新选择')
    return
  }

  const validationMessage = validateNodeForm(form, props.plans)
  if (validationMessage) {
    ElMessage.warning(validationMessage)
    return
  }

  submitting.value = true
  try {
    const payload = toNodeSavePayload(form)
    // Omission preserves a binding even when its label could not be loaded.
    if (props.mode === 'edit' && !labelChanged) delete payload.subscription_label_id
    await saveNode(payload)
    const message = props.mode === 'create' ? '节点已创建' : '节点已更新'
    ElMessage.success(message)
    emit('success', message)
    closeDialog()
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '节点保存失败')
  } finally {
    submitting.value = false
  }
}

watch(
  () => [props.visible, props.node, props.mode],
  ([visible]) => {
    if (!visible) {
      return
    }

    syncForm()
    applyProtocolDefaults()
    nextTick(() => {
      formRef.value?.clearValidate()
    })
  },
  { immediate: true },
)

watch(
  () => form.type,
  () => {
    applyProtocolDefaults()
  },
)

watch(
  () => form.parentId,
  (value) => {
    if (!value) {
      form.childRateEnabled = false
      form.tcpCheckEnabled = false
    }
  },
)

watch(
  () => form.tlsMode,
  (value) => {
    if (value === 2 && !form.id) {
      form.realityServerPort ||= '443'
      form.realityShortId ||= generateRandomRealityShortId()
    }
  },
)

watch(
  () => form.autoOnline,
  (value) => {
    if (!value) {
      form.autoOnlineCooldownEnabled = false
    }
  },
)
</script>

<template>
  <ElDialog
    :model-value="props.visible"
    width="min(960px, calc(100vw - 24px))"
    top="4vh"
    destroy-on-close
    class="node-editor-dialog"
    @close="closeDialog"
    @update:model-value="emit('update:visible', $event)"
  >
    <div class="node-editor-shell">
      <header class="node-editor-hero">
        <div class="hero-copy">
          <div class="hero-copy__title">
            <h2>{{ dialogTitle }}</h2>
            <ElTag v-if="form.type" round effect="dark" class="protocol-badge">
              {{ currentProtocolLabel }}
            </ElTag>
          </div>
          <p>{{ dialogDescription }}</p>
        </div>

        <div class="hero-protocol">
          <span class="hero-protocol__label">选择协议类型</span>
          <ElSelect v-model="form.type" placeholder="选择协议类型">
            <ElOption
              v-for="option in protocolOptions"
              :key="option.value"
              :label="option.label"
              :value="option.value"
            >
              <div class="protocol-option">
                <span class="protocol-option__dot" :style="{ background: option.dotColor }" />
                <span>{{ option.label }}</span>
              </div>
            </ElOption>
          </ElSelect>
        </div>
      </header>

      <ElForm
        ref="formRef"
        :model="form"
        :rules="rules"
        label-position="top"
        class="node-editor-form"
      >
        <section class="form-section">
          <div class="section-head">
            <div>
              <h3>基础信息</h3>
              <p>节点标识、计费与连接设置。</p>
            </div>
          </div>

          <div class="form-grid">
            <ElFormItem label="节点名称" prop="name">
              <ElInput v-model="form.name" placeholder="请输入节点名称" />
            </ElFormItem>
            <ElFormItem label="基础倍率" prop="rate">
              <ElInputNumber
                v-model="form.rate"
                :min="0.01"
                :step="0.01"
                :precision="2"
                :controls="false"
                class="full-width"
              />
            </ElFormItem>

            <ElFormItem class="form-grid--full">
              <div class="switch-row">
                <div>
                  <strong>动态倍率</strong>
                  <span>按时段调整倍率；关闭后使用基础倍率。</span>
                </div>
                <ElSwitch v-model="form.rateTimeEnable" />
              </div>
            </ElFormItem>

            <ElFormItem label="自定义节点 ID（选填）">
              <ElInput v-model="form.code" placeholder="请输入自定义节点 ID" />
            </ElFormItem>
            <ElFormItem label="节点标签">
              <ElSelect
                v-model="form.tags"
                multiple
                filterable
                allow-create
                default-first-option
                collapse-tags
                collapse-tags-tooltip
                placeholder="输入后回车添加标签"
              />
            </ElFormItem>

            <ElFormItem label="权限组">
              <ElSelect v-model="form.groupIds" multiple collapse-tags collapse-tags-tooltip placeholder="请选择权限组">
                <ElOption
                  v-for="group in props.groups"
                  :key="group.id"
                  :label="group.name"
                  :value="group.id"
                />
              </ElSelect>
            </ElFormItem>
            <ElFormItem label="父级节点">
              <ElSelect
                v-model="form.parentId"
                clearable
                filterable
                default-first-option
                no-match-text="未找到匹配节点"
                placeholder="搜索 ID 或名称"
              >
                <ElOption
                  v-for="node in parentNodeOptions"
                  :key="node.id"
                  :label="`${node.name} (#${node.id})`"
                  :value="node.id"
                />
              </ElSelect>
            </ElFormItem>

            <ElFormItem v-if="form.parentId && form.type !== 'snell'" class="form-grid--full">
              <div class="switch-row">
                <div>
                  <strong>子节点独立倍率</strong>
                  <span>使用子节点倍率计费；需父节点支持，开启后刷新订阅。</span>
                </div>
                <ElSwitch v-model="form.childRateEnabled" />
              </div>
            </ElFormItem>

            <ElFormItem label="订阅标签（优先）" class="form-grid--full">
              <SubscriptionLabelPicker
                v-model="form.subscriptionLabelId"
                :labels="props.labels" :plans="props.plans"
                :label-load-error="props.labelLoadError" :plan-load-error="props.planLoadError"
                :loading="props.optionsLoading" :existing-label="props.node?.subscription_label"
                @retry="emit('retryOptions')"
              />
            </ElFormItem>
            <div class="form-grid--full">
              <ElCollapse data-testid="advanced-manual-plan-rules">
                <ElCollapseItem title="高级：手动套餐限制" name="manual-plans">
                  <p v-if="form.subscriptionLabelId != null" class="footer-hint">订阅标签优先；清除标签后恢复以下规则。</p>
                  <ElFormItem label="启用手动套餐限制">
                    <div class="switch-row">
                      <div>
                        <strong>套餐限制</strong>
                        <span>需同时匹配权限组与套餐；关闭后仅匹配权限组。</span>
                      </div>
                      <ElSwitch v-model="form.planRestrictionEnabled" :disabled="form.subscriptionLabelId != null" />
                    </div>
                  </ElFormItem>
                  <ElFormItem v-if="form.planRestrictionEnabled" label="允许使用的套餐" required class="form-grid--full">
                    <ElAlert v-if="props.planLoadError" :title="props.planLoadError" type="warning" :closable="false" show-icon><ElButton @click="emit('retryOptions')">重试加载</ElButton></ElAlert>
                    <ElSelect
                      :disabled="form.subscriptionLabelId != null || props.optionsLoading || Boolean(props.planLoadError)"
                      v-model="form.allowedPlanIds"
                      multiple
                      filterable
                      collapse-tags
                      collapse-tags-tooltip
                      placeholder="搜索套餐名称或 ID，至少选择一个套餐"
                      no-data-text="暂无套餐，请先创建套餐或重新加载"
                      no-match-text="未找到匹配套餐"
                    >
                      <ElOption
                        v-for="plan in props.plans"
                        :key="plan.id"
                        :label="`${plan.name} (#${plan.id})${plan.show ? '' : '（隐藏）'}`"
                        :value="plan.id"
                      />
                      <ElOption
                        v-for="id in missingPlanIds"
                        :key="id"
                        :label="`套餐 #${id}（已删除）`"
                        :value="id"
                      />
                    </ElSelect>
                  </ElFormItem>
                </ElCollapseItem>
              </ElCollapse>
            </div>

            <ElFormItem label="节点地址" prop="host" class="form-grid--full">
              <ElInput v-model="form.host" placeholder="请输入节点域名或者 IP" />
            </ElFormItem>
            <ElFormItem label="连接端口" prop="port">
              <ElInput v-model="form.port" placeholder="用户连接端口" />
            </ElFormItem>
            <ElFormItem label="服务端口" prop="serverPort">
              <ElInput v-model="form.serverPort" placeholder="请输入服务端口" />
            </ElFormItem>

            <div class="entry-points form-grid--full">
              <ElFormItem>
                <div class="switch-row full-width">
                  <div>
                    <strong>随机入口</strong>
                    <span>每次订阅从主入口与额外入口中随机下发一组。</span>
                  </div>
                  <ElSwitch v-model="form.entryPointsEnabled" aria-label="随机入口" />
                </div>
              </ElFormItem>
              <p class="entry-points-hint">TCP 检测会排除故障入口，SS 多入口同时验证转发；全部故障时暂停下发。客户端需刷新订阅切换入口。</p>
              <div v-if="form.entryPointsEnabled" class="entry-points-list">
                <div v-for="(entry, index) in form.entryPoints" :key="entry.key" class="entry-point-row">
                  <ElFormItem :label="`额外入口 ${index + 1} 地址`" required>
                    <ElInput v-model="entry.host" placeholder="域名、IPv4 或 IPv6，不含协议与路径" />
                  </ElFormItem>
                  <ElFormItem label="连接端口" required>
                    <ElInput v-model="entry.port" inputmode="numeric" placeholder="1-65535" />
                  </ElFormItem>
                  <ElButton text type="danger" :aria-label="`删除额外入口 ${index + 1}`" @click="removeEntryPoint(index)">删除</ElButton>
                </div>
                <div class="entry-points-actions">
                  <ElButton :disabled="form.entryPoints.length >= NODE_ENTRY_POINT_LIMIT" @click="addEntryPoint">
                    <ElIcon><Plus /></ElIcon>
                    添加入口
                  </ElButton>
                  <span>额外入口 {{ form.entryPoints.length }}/{{ NODE_ENTRY_POINT_LIMIT }}，至少填写 1 条完整入口。</span>
                </div>
              </div>
            </div>

            <ElFormItem v-if="form.type !== 'snell'" label="路由组" class="form-grid--full">
              <ElSelect v-model="form.routeIds" multiple collapse-tags collapse-tags-tooltip placeholder="选择路由组">
                <ElOption
                  v-for="route in props.routes"
                  :key="route.id"
                  :label="route.remarks"
                  :value="route.id"
                />
              </ElSelect>
            </ElFormItem>

            <ElFormItem label="节点状态" class="form-grid--full">
              <div class="switch-panel">
                <label class="switch-card">
                  <div>
                    <strong>前台显示</strong>
                    <span>{{ showDisabledReason || '在前台显示此节点。' }}</span>
                  </div>
                  <ElSwitch v-model="form.show" :disabled="Boolean(showDisabledReason)" />
                </label>
                <label class="switch-card">
                  <div>
                    <strong>自动上线</strong>
                    <span>在线显示，离线隐藏。</span>
                  </div>
                  <ElSwitch v-model="form.autoOnline" />
                </label>
                <label class="switch-card">
                  <div>
                    <strong>重连冷却</strong>
                    <span>1 小时内断连超过 10 次，隐藏 6 小时。</span>
                  </div>
                  <ElSwitch v-model="form.autoOnlineCooldownEnabled" :disabled="!form.autoOnline" />
                </label>
                <label class="switch-card">
                  <div>
                    <strong>墙检测托管</strong>
                    <span>{{ form.parentId ? '随父节点的墙检测结果隐藏或恢复。' : '自动检测，疑似被墙时隐藏。' }}</span>
                  </div>
                  <ElSwitch v-model="form.gfwCheckEnabled" />
                </label>
                <label v-if="form.parentId" class="switch-card">
                  <div>
                    <strong>TCP 端口检测</strong>
                    <span>检测入口连通性，SS 多入口同时验证转发；全部失败时配合自动上线隐藏节点。</span>
                  </div>
                  <ElSwitch v-model="form.tcpCheckEnabled" />
                </label>
                <label class="switch-card">
                  <div>
                    <strong>带宽检测</strong>
                    <span>连续 3 次低于阈值自动停用，异常不计入；关闭后解除带宽阻断。</span>
                  </div>
                  <ElSwitch v-model="form.bandwidthCheckEnabled" />
                </label>
                <label class="switch-card">
                  <div>
                    <strong>启用节点</strong>
                    <span>关闭后停用，保留配置。</span>
                  </div>
                  <ElSwitch v-model="form.enabled" />
                </label>
              </div>
            </ElFormItem>
          </div>
        </section>

        <section class="form-section">
          <div class="section-head">
            <div>
              <h3>流量限额</h3>
              <p>{{ form.type === 'snell' ? '按节点月流量控制 Snell Agent 的接入与恢复。' : '按节点月流量控制 mi-node 内核下线与恢复。' }}</p>
            </div>
          </div>

          <div class="form-grid">
            <ElFormItem label="启用限额" class="form-grid--full">
              <div class="switch-row">
                <div>
                  <strong>月流量限额</strong>
                  <span>达到额度后节点内核停止，重置后恢复。</span>
                </div>
                <ElSwitch v-model="form.trafficLimitEnabled" />
              </div>
            </ElFormItem>

            <ElFormItem label="限额统计口径" class="form-grid--full">
              <ElSelect v-model="form.trafficLimitAccountingMode" :disabled="!form.trafficLimitEnabled" class="full-width">
                <ElOption label="代理流量（上传 + 下载）" value="proxy" />
                <ElOption label="双向收发估算（2 × 代理流量）" value="bidirectional" />
              </ElSelect>
              <p class="footer-hint">双向模式仅估算服务器收发消耗，与用户套餐倍率独立；建议预留协议开销。</p>
            </ElFormItem>
            <ElFormItem label="月流量额度（GiB）">
              <ElInputNumber
                v-model="form.trafficLimitGb"
                :min="1"
                :step="10"
                :precision="2"
                :controls="false"
                :disabled="!form.trafficLimitEnabled"
                class="full-width"
              />
            </ElFormItem>
            <ElFormItem label="重置日期">
              <ElInputNumber
                v-model="form.trafficLimitResetDay"
                :min="1"
                :max="31"
                :step="1"
                :precision="0"
                :controls="false"
                :disabled="!form.trafficLimitEnabled"
                class="full-width"
              />
            </ElFormItem>
            <ElFormItem label="重置时间">
              <ElTimePicker
                v-model="form.trafficLimitResetTime"
                value-format="HH:mm"
                format="HH:mm"
                placeholder="00:00"
                :disabled="!form.trafficLimitEnabled"
                class="full-width"
              />
            </ElFormItem>
            <ElFormItem label="时区">
              <ElInput
                v-model="form.trafficLimitTimezone"
                placeholder="Asia/Shanghai"
                :disabled="!form.trafficLimitEnabled"
              />
            </ElFormItem>
          </div>
        </section>

        <section v-if="form.rateTimeEnable" class="form-section">
          <div class="section-head">
            <div>
              <h3>动态倍率</h3>
              <p>设置各时段的倍率乘数。</p>
            </div>
            <ElButton @click="addRateRange">
              <ElIcon><Plus /></ElIcon>
              添加时间段
            </ElButton>
          </div>

          <div class="rate-list">
            <article
              v-for="(item, index) in form.rateTimeRanges"
              :key="item.key"
              class="rate-item"
            >
              <div class="rate-item__grid">
                <ElFormItem label="开始时间">
                  <ElTimePicker v-model="item.start" value-format="HH:mm" format="HH:mm" placeholder="09:00" />
                </ElFormItem>
                <ElFormItem label="结束时间">
                  <ElTimePicker v-model="item.end" value-format="HH:mm" format="HH:mm" placeholder="18:00" />
                </ElFormItem>
                <ElFormItem label="倍率">
                  <ElInputNumber
                    v-model="item.rate"
                    :min="0.01"
                    :step="0.01"
                    :precision="2"
                    :controls="false"
                    class="full-width"
                  />
                </ElFormItem>
              </div>

              <div class="rate-item__footer">
                <span>规则 {{ index + 1 }}</span>
                <ElButton text type="danger" @click="removeRateRange(index)">删除</ElButton>
              </div>
            </article>
          </div>
        </section>

        <section v-if="!form.type" class="form-placeholder">
          <ElEmpty description="请选择协议类型后继续配置协议参数。">
            <p class="placeholder-copy">不同协议会自动切换不同的安全层、传输层与专属配置项。</p>
          </ElEmpty>
        </section>

        <NodeEditorProtocolSection v-else :form="form" />
      </ElForm>
    </div>

    <template #footer>
      <div class="node-editor-footer">
        <span class="footer-hint">当前协议：{{ form.type ? currentProtocolLabel : '未选择' }}</span>
        <div class="footer-actions">
          <ElButton @click="closeDialog">取消</ElButton>
          <ElButton type="primary" :loading="submitting" @click="handleSubmit">
            {{ props.mode === 'create' ? '提交' : '保存修改' }}
          </ElButton>
        </div>
      </div>
    </template>
  </ElDialog>
</template>

<style lang="scss" src="./NodeEditorDialog.scss"></style>
