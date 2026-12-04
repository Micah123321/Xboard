import { adminClient } from './client'
import type {
  AdminCouponFetchParams,
  AdminCouponGeneratePayload,
  AdminCouponListItem,
  AdminConfigGroupKey,
  AdminConfigMappings,
  AdminOrderAssignPayload,
  AdminOrderDetail,
  AdminOrderFetchParams,
  AdminOrderListItem,
  AdminGiftCardCodeGeneratePayload,
  AdminGiftCardCodeBatchDeleteResult,
  AdminGiftCardCodeItem,
  AdminGiftCardCodeStatus,
  AdminGiftCardCodeUpdatePayload,
  AdminGiftCardStatistics,
  AdminGiftCardTemplateItem,
  AdminGiftCardTemplatePayload,
  AdminGiftCardTemplateType,
  AdminGiftCardUsageItem,
  AdminKnowledgeDetail,
  AdminKnowledgeListItem,
  AdminKnowledgeSavePayload,
  AdminNoticeItem,
  AdminNoticeSavePayload,
  AdminNodeItem,
  NodeInstallOptions,
  NodeInstallResult,
  AdminNodeBatchUpdatePayload,
  AdminNodeGfwCheckResult,
  AdminNodePaginationResult,
  AdminNodeSavePayload,
  AdminNodeRouteItem,
  AdminNodeRouteSavePayload,
  AdminNodeUpdatePayload,
  AdminOrderBatchCommissionResult,
  AdminPaymentConfigFields,
  AdminPaymentListItem,
  AdminPaymentSavePayload,
  AdminQueueFailedJobResult,
  AdminPaginationResult,
  AdminPlanListItem,
  AdminPlanSavePayload,
  AdminSubscriptionLabel,
  AdminSubscriptionLabelSavePayload,
  AdminSubscribePolicyConfig,
  AdminSubscribePolicySavePayload,
  AdminThemeConfigRecord,
  AdminThemeListResult,
  AdminPluginItem,
  AdminPluginTypeItem,
  AdminServerGroupItem,
  AdminServerGroupSavePayload,
  AdminTicketDetail,
  AdminTicketFetchParams,
  AdminTicketListItem,
  AdminTrafficLogResult,
  AccessTrafficConfig,
  AccessTrafficFilters,
  AccessTrafficResult,
  AdminUserBulkBanPayload,
  AdminUserBulkMailPayload,
  AdminUserBulkScopePayload,
  AdminUserFetchParams,
  AdminUserGeneratePayload,
  AdminUserListItem,
  AdminUserTemporaryTrafficPayload,
  AdminUserTemporaryTrafficResult,
  AdminUserInviteInfo,
  AdminUserUpdatePayload,
  ApiResponse,
  DashboardStats,
  OrderTrendData,
  QueueStats,
  SystemStatus,
  TrafficRankResponse,
} from '@/types/api'

function unwrap<T>(url: string, params?: Record<string, unknown>, signal?: AbortSignal): Promise<ApiResponse<T>> {
  return adminClient
    .get<ApiResponse<T>>(url, { params, signal })
    .then((res) => res.data)
}

function unwrapPost<T>(url: string, data?: Record<string, unknown>): Promise<ApiResponse<T>> {
  return adminClient
    .post<ApiResponse<T>>(url, data)
    .then((res) => res.data)
}

function splitEmail(email: string): { email_prefix: string; email_suffix: string } {
  const normalized = email.trim()
  const atIndex = normalized.lastIndexOf('@')
  if (atIndex <= 0 || atIndex === normalized.length - 1) {
    throw new Error('请输入有效的邮箱地址')
  }

  return {
    email_prefix: normalized.slice(0, atIndex),
    email_suffix: normalized.slice(atIndex + 1),
  }
}

export function getDashboardStats(): Promise<ApiResponse<DashboardStats>> {
  return unwrap<DashboardStats>('/stat/getStats')
}

export function getOrderTrend(params: {
  startDate: string
  endDate: string
  type?: 'paid_total' | 'paid_count' | 'commission_total' | 'commission_count'
}): Promise<ApiResponse<OrderTrendData>> {
  return unwrap<OrderTrendData>('/stat/getOrder', {
    start_date: params.startDate,
    end_date: params.endDate,
    type: params.type,
  })
}

export function getTrafficRank(params: {
  type: 'node' | 'user'
  startDate?: string
  endDate?: string
  startTime?: number
  endTime?: number
  keyword?: string
  limit?: 10 | 20
}): Promise<TrafficRankResponse> {
  return adminClient
    .get<TrafficRankResponse>('/stat/getTrafficRank', {
      params: {
        type: params.type,
        start_date: params.startDate,
        end_date: params.endDate,
        start_time: params.startTime,
        end_time: params.endTime,
        keyword: params.keyword,
        limit: params.limit,
      },
    })
    .then((res) => res.data)
}

export function getSystemStatus(): Promise<ApiResponse<SystemStatus>> {
  return unwrap<SystemStatus>('/system/getSystemStatus')
}

export function getQueueStats(): Promise<ApiResponse<QueueStats>> {
  return unwrap<QueueStats>('/system/getQueueStats')
}

export function getHorizonFailedJobs(params: {
  current?: number
  pageSize?: number
} = {}): Promise<AdminQueueFailedJobResult> {
  return adminClient
    .get<AdminQueueFailedJobResult>('/system/getHorizonFailedJobs', {
      params: {
        current: params.current,
        page_size: params.pageSize,
      },
    })
    .then((res) => res.data)
}

export function fetchSubscriptionLabels(signal?: AbortSignal): Promise<ApiResponse<AdminSubscriptionLabel[]>> {
  return unwrap<AdminSubscriptionLabel[]>('/subscription-label/fetch', undefined, signal)
}

export function saveSubscriptionLabel(payload: AdminSubscriptionLabelSavePayload): Promise<ApiResponse<AdminSubscriptionLabel>> {
  return unwrapPost<AdminSubscriptionLabel>('/subscription-label/save', { ...payload })
}

export function deleteSubscriptionLabel(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/subscription-label/drop', { id })
}

export function fetchSubscribePolicy(): Promise<ApiResponse<AdminSubscribePolicyConfig>> {
  return unwrap<AdminSubscribePolicyConfig>('/subscribe-policy/fetch')
}

export function saveSubscribePolicy(payload: AdminSubscribePolicySavePayload): Promise<ApiResponse<AdminSubscribePolicyConfig>> {
  return unwrapPost<AdminSubscribePolicyConfig>('/subscribe-policy/save', { rules: payload.rules })
}

export function getPlans(): Promise<ApiResponse<AdminPlanListItem[]>> {
  return unwrap<AdminPlanListItem[]>('/plan/fetch')
}

export function getPlanOptions(signal?: AbortSignal): Promise<ApiResponse<AdminPlanListItem[]>> {
  return unwrap<AdminPlanListItem[]>('/plan/fetch', { view: 'options' }, signal)
}

export function fetchOrders(params: AdminOrderFetchParams): Promise<AdminPaginationResult<AdminOrderListItem>> {
  return adminClient
    .get<AdminPaginationResult<AdminOrderListItem>>('/order/fetch', { params })
    .then((res) => res.data)
}

export function getOrderDetail(id: number): Promise<ApiResponse<AdminOrderDetail>> {
  return unwrapPost<AdminOrderDetail>('/order/detail', { id })
}

export function assignOrder(payload: AdminOrderAssignPayload): Promise<ApiResponse<string>> {
  return unwrapPost<string>('/order/assign', payload as unknown as Record<string, unknown>)
}

export function markOrderPaid(tradeNo: string): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/order/paid', { trade_no: tradeNo })
}

export function cancelOrder(tradeNo: string): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/order/cancel', { trade_no: tradeNo })
}

export function updateOrderCommissionStatus(tradeNo: string, commissionStatus: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/order/update', {
    trade_no: tradeNo,
    commission_status: commissionStatus,
  })
}

export function batchConfirmOrderCommissions(ids: number[]): Promise<ApiResponse<AdminOrderBatchCommissionResult>> {
  return unwrapPost<AdminOrderBatchCommissionResult>('/order/batchConfirmCommission', { ids })
}

export function getThemes(): Promise<ApiResponse<AdminThemeListResult>> {
  return unwrap<AdminThemeListResult>('/theme/getThemes')
}

export function getThemeConfig(name: string): Promise<ApiResponse<AdminThemeConfigRecord>> {
  return unwrapPost<AdminThemeConfigRecord>('/theme/getThemeConfig', { name })
}

export function saveThemeConfig(
  name: string,
  config: AdminThemeConfigRecord,
): Promise<ApiResponse<AdminThemeConfigRecord>> {
  return unwrapPost<AdminThemeConfigRecord>('/theme/saveThemeConfig', { name, config })
}

export function uploadTheme(file: File): Promise<ApiResponse<boolean>> {
  const formData = new FormData()
  formData.append('file', file)
  return adminClient
    .post<ApiResponse<boolean>>('/theme/upload', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })
    .then((res) => res.data)
}

export function fetchCoupons(params: AdminCouponFetchParams = {}): Promise<AdminPaginationResult<AdminCouponListItem>> {
  return adminClient
    .get<AdminPaginationResult<AdminCouponListItem>>('/coupon/fetch', {
      params: {
        current: params.current,
        pageSize: params.pageSize,
      },
    })
    .then((res) => res.data)
}

export function saveCoupon(payload: AdminCouponGeneratePayload): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/coupon/generate', payload as unknown as Record<string, unknown>)
}

export function updateCoupon(id: number, payload: Pick<AdminCouponListItem, 'show'>): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/coupon/update', {
    id,
    ...payload,
  })
}

export function deleteCoupon(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/coupon/drop', { id })
}

export function fetchGiftCardTemplates(params: {
  page?: number
  per_page?: number
  type?: AdminGiftCardTemplateType
  status?: 0 | 1
} = {}): Promise<AdminPaginationResult<AdminGiftCardTemplateItem>> {
  return adminClient
    .get<AdminPaginationResult<AdminGiftCardTemplateItem>>('/gift-card/templates', { params })
    .then((res) => res.data)
}

export function createGiftCardTemplate(payload: AdminGiftCardTemplatePayload): Promise<ApiResponse<AdminGiftCardTemplateItem>> {
  return unwrapPost<AdminGiftCardTemplateItem>('/gift-card/create-template', payload as unknown as Record<string, unknown>)
}

export function updateGiftCardTemplate(payload: AdminGiftCardTemplatePayload): Promise<ApiResponse<AdminGiftCardTemplateItem>> {
  return unwrapPost<AdminGiftCardTemplateItem>('/gift-card/update-template', payload as unknown as Record<string, unknown>)
}

export function deleteGiftCardTemplate(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/gift-card/delete-template', { id })
}

export function fetchGiftCardCodes(params: {
  page?: number
  per_page?: number
  template_id?: number
  batch_id?: string
  status?: AdminGiftCardCodeStatus
} = {}): Promise<AdminPaginationResult<AdminGiftCardCodeItem>> {
  return adminClient
    .get<AdminPaginationResult<AdminGiftCardCodeItem>>('/gift-card/codes', { params })
    .then((res) => res.data)
}

export function generateGiftCardCodes(payload: AdminGiftCardCodeGeneratePayload): Promise<ApiResponse<{ batch_id: string, count: number, message: string }>> {
  return unwrapPost<{ batch_id: string, count: number, message: string }>(
    '/gift-card/generate-codes',
    payload as unknown as Record<string, unknown>,
  )
}

export function toggleGiftCardCode(id: number, action: 'disable' | 'enable'): Promise<ApiResponse<{ message: string }>> {
  return unwrapPost<{ message: string }>('/gift-card/toggle-code', { id, action })
}

export function exportGiftCardCodes(batchId: string): Promise<Blob> {
  return adminClient
    .get<Blob>('/gift-card/export-codes', {
      params: { batch_id: batchId },
      responseType: 'blob',
    })
    .then((res) => res.data)
}

export function updateGiftCardCode(payload: AdminGiftCardCodeUpdatePayload): Promise<ApiResponse<AdminGiftCardCodeItem>> {
  return unwrapPost<AdminGiftCardCodeItem>('/gift-card/update-code', payload as unknown as Record<string, unknown>)
}

export function deleteGiftCardCode(id: number): Promise<ApiResponse<{ message: string }>> {
  return unwrapPost<{ message: string }>('/gift-card/delete-code', { id })
}

export function batchDeleteGiftCardCodes(ids: number[]): Promise<ApiResponse<AdminGiftCardCodeBatchDeleteResult>> {
  return unwrapPost<AdminGiftCardCodeBatchDeleteResult>('/gift-card/batch-delete-codes', { ids })
}

export function fetchGiftCardUsages(params: {
  page?: number
  per_page?: number
  template_id?: number
  user_id?: number
} = {}): Promise<AdminPaginationResult<AdminGiftCardUsageItem>> {
  return adminClient
    .get<AdminPaginationResult<AdminGiftCardUsageItem>>('/gift-card/usages', { params })
    .then((res) => res.data)
}

export function getGiftCardStatistics(params: {
  start_date?: string
  end_date?: string
} = {}): Promise<ApiResponse<AdminGiftCardStatistics>> {
  return unwrap<AdminGiftCardStatistics>('/gift-card/statistics', params)
}

export function getGiftCardTypes(): Promise<ApiResponse<Record<string, string>>> {
  return unwrap<Record<string, string>>('/gift-card/types')
}

export function fetchAdminConfig(key?: AdminConfigGroupKey): Promise<ApiResponse<AdminConfigMappings>> {
  return unwrap<AdminConfigMappings>('/config/fetch', key ? { key } : undefined)
}

export function saveAdminConfig(payload: Record<string, unknown>): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/config/save', payload)
}

export function testAdminMail(): Promise<ApiResponse<Record<string, unknown>>> {
  return unwrapPost<Record<string, unknown>>('/config/testSendMail', {})
}

export function setTelegramWebhook(payload: {
  telegram_bot_token?: string
} = {}): Promise<ApiResponse<Record<string, unknown>>> {
  return unwrapPost<Record<string, unknown>>('/config/setTelegramWebhook', payload)
}

export function getKnowledges(): Promise<ApiResponse<AdminKnowledgeListItem[]>> {
  return unwrap<AdminKnowledgeListItem[]>('/knowledge/fetch')
}

export function getKnowledgeById(id: number): Promise<ApiResponse<AdminKnowledgeDetail>> {
  return unwrap<AdminKnowledgeDetail>('/knowledge/fetch', { id })
}

export function getKnowledgeCategories(): Promise<ApiResponse<string[]>> {
  return unwrap<string[]>('/knowledge/getCategory')
}

export function saveKnowledge(payload: AdminKnowledgeSavePayload): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/knowledge/save', payload as unknown as Record<string, unknown>)
}

export function toggleKnowledgeVisibility(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/knowledge/show', { id })
}

export function deleteKnowledge(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/knowledge/drop', { id })
}

export function sortKnowledges(ids: number[]): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/knowledge/sort', { ids })
}

export function fetchNotices(): Promise<ApiResponse<AdminNoticeItem[]>> {
  return unwrap<AdminNoticeItem[]>('/notice/fetch')
}

export function saveNotice(payload: AdminNoticeSavePayload): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/notice/save', payload as unknown as Record<string, unknown>)
}

export function toggleNoticeVisibility(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/notice/show', { id })
}

export function deleteNotice(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/notice/drop', { id })
}

export function sortNotices(ids: number[]): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/notice/sort', { ids })
}

export function fetchPayments(): Promise<ApiResponse<AdminPaymentListItem[]>> {
  return unwrap<AdminPaymentListItem[]>('/payment/fetch')
}

export function getPaymentMethods(): Promise<ApiResponse<string[]>> {
  return unwrap<string[]>('/payment/getPaymentMethods')
}

export function getPaymentForm(payload: {
  payment: string
  id?: number
}): Promise<ApiResponse<AdminPaymentConfigFields>> {
  return unwrapPost<AdminPaymentConfigFields>('/payment/getPaymentForm', payload as unknown as Record<string, unknown>)
}

export function savePayment(payload: AdminPaymentSavePayload): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/payment/save', payload as unknown as Record<string, unknown>)
}

export function togglePaymentVisibility(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/payment/show', { id })
}

export function deletePayment(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/payment/drop', { id })
}

export function sortPayments(ids: number[]): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/payment/sort', { ids })
}

export function getPluginTypes(): Promise<ApiResponse<AdminPluginTypeItem[]>> {
  return unwrap<AdminPluginTypeItem[]>('/plugin/types')
}

export function getPlugins(params: {
  type?: string
} = {}): Promise<ApiResponse<AdminPluginItem[]>> {
  return unwrap<AdminPluginItem[]>('/plugin/getPlugins', params)
}

export function installPlugin(code: string): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/plugin/install', { code })
}

export function uninstallPlugin(code: string): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/plugin/uninstall', { code })
}

export function enablePlugin(code: string): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/plugin/enable', { code })
}

export function disablePlugin(code: string): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/plugin/disable', { code })
}

export function getPluginConfig(code: string): Promise<ApiResponse<Record<string, unknown>>> {
  return unwrap<Record<string, unknown>>('/plugin/config', { code })
}

export function savePluginConfig(code: string, config: Record<string, unknown>): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/plugin/config', { code, config })
}

export function upgradePlugin(code: string): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/plugin/upgrade', { code })
}

export function uploadPluginPackage(file: File): Promise<ApiResponse<boolean>> {
  const formData = new FormData()
  formData.append('file', file)

  return adminClient
    .post<ApiResponse<boolean>>('/plugin/upload', formData, {
      headers: {
        'Content-Type': 'multipart/form-data',
      },
    })
    .then((res) => res.data)
}

export function savePlan(payload: AdminPlanSavePayload): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/plan/save', payload as unknown as Record<string, unknown>)
}

export function updatePlan(id: number, payload: Partial<Pick<AdminPlanListItem, 'show' | 'renew' | 'sell'>>): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/plan/update', {
    id,
    ...payload,
  })
}

export function deletePlan(id: number, replacementPlanId?: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/plan/drop', {
    id,
    replacement_plan_id: replacementPlanId,
  })
}

export function copyPlan(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/plan/copy', { id })
}

export function sortPlans(ids: number[]): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/plan/sort', { ids })
}

export function getServerGroups(signal?: AbortSignal): Promise<ApiResponse<AdminServerGroupItem[]>> {
  return unwrap<AdminServerGroupItem[]>('/server/group/fetch', undefined, signal)
}

export function saveServerGroup(payload: AdminServerGroupSavePayload): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/server/group/save', payload as unknown as Record<string, unknown>)
}

export function deleteServerGroup(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/server/group/drop', { id })
}

export function fetchNodes(): Promise<ApiResponse<AdminNodeItem[]>> {
  return unwrap<AdminNodeItem[]>('/server/manage/getNodes')
}

export function fetchNodesPaginated(params: {
  current?: number
  page_size?: number
  keyword?: string
  type?: string
  group_id?: string
  subscription_label_id?: number
  status?: 'online' | 'offline'
  visibility?: string
  relation?: string
  gfw?: 'normal' | 'blocked' | 'partial' | 'failed' | 'unchecked' | 'checking' | 'inherited'
  sort_field?: 'id' | 'show' | 'gfw' | 'autoOnline' | 'name' | 'address' | 'online' | 'rate' | 'groups'
  sort_direction?: 'top' | 'bottom'
} = {}, signal?: AbortSignal): Promise<AdminNodePaginationResult> {
  return adminClient
    .get<AdminNodePaginationResult>('/server/manage/getNodesPaginated', { params, signal })
    .then((res) => res.data)
}

export async function fetchNodeInstallCommand(id: number, options?: NodeInstallOptions, signal?: AbortSignal, saveCertificate = false): Promise<NodeInstallResult> {
  const body = { id, options, ...(saveCertificate ? { save_certificate: true } : {}) }
  const { data } = await adminClient.post<ApiResponse<NodeInstallResult>>('/server/manage/installCommand', body, { signal })
  if (data.status === 'fail' || data.error || data.data?.node_id !== id || data.data.agent !== 'mi-node') {
    throw new Error('安装命令响应异常')
  }
  return data.data
}

export function fetchAllNodes(signal?: AbortSignal): Promise<ApiResponse<AdminNodeItem[]>> {
  return unwrap<AdminNodeItem[]>('/server/manage/getAllNodes', undefined, signal)
}

export function fetchNodeRoutes(signal?: AbortSignal): Promise<ApiResponse<AdminNodeRouteItem[]>> {
  return unwrap<AdminNodeRouteItem[]>('/server/route/fetch', undefined, signal)
}

export function saveNodeRoute(payload: AdminNodeRouteSavePayload): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/server/route/save', payload as unknown as Record<string, unknown>)
}

export function deleteNodeRoute(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/server/route/drop', { id })
}

export function updateNode(payload: AdminNodeUpdatePayload): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/server/manage/update', payload as unknown as Record<string, unknown>)
}

export function batchUpdateNodes(payload: AdminNodeBatchUpdatePayload): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/server/manage/batchUpdate', payload as unknown as Record<string, unknown>)
}

export function batchDeleteNodes(ids: number[]): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/server/manage/batchDelete', { ids })
}

export function checkNodeGfw(ids: number[]): Promise<ApiResponse<AdminNodeGfwCheckResult>> {
  return unwrapPost<AdminNodeGfwCheckResult>('/server/manage/checkGfw', { ids })
}

export function saveNode(payload: AdminNodeSavePayload): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/server/manage/save', payload as unknown as Record<string, unknown>)
}

export function sortNodes(payload: Array<{ id: number; order: number }>): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/server/manage/sort', payload as unknown as Record<string, unknown>)
}

export function copyNode(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/server/manage/copy', { id })
}

export function deleteNode(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/server/manage/drop', { id })
}

export function fetchUsers(params: AdminUserFetchParams): Promise<AdminPaginationResult<AdminUserListItem>> {
  return adminClient
    .get<AdminPaginationResult<AdminUserListItem>>('/user/fetch', { params })
    .then((res) => res.data)
}

export function getUserById(id: number): Promise<ApiResponse<AdminUserListItem>> {
  return unwrap<AdminUserListItem>('/user/getUserInfoById', { id })
}

export function fetchUserInviteInfo(id: number): Promise<ApiResponse<AdminUserInviteInfo>> {
  return unwrap<AdminUserInviteInfo>('/user/inviteInfo', { id })
}

export function createUser(payload: AdminUserGeneratePayload): Promise<ApiResponse<boolean>> {
  const email = splitEmail(payload.email)
  return unwrapPost<boolean>('/user/generate', {
    ...email,
    password: payload.password,
    plan_id: payload.plan_id,
    expired_at: payload.expired_at,
  })
}

export function updateUser(payload: AdminUserUpdatePayload): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/user/update', payload as unknown as Record<string, unknown>)
}

export function assignUserTemporaryTraffic(
  payload: AdminUserTemporaryTrafficPayload,
): Promise<ApiResponse<AdminUserTemporaryTrafficResult>> {
  return unwrapPost<AdminUserTemporaryTrafficResult>(
    '/user/assignTemporaryTraffic',
    payload as unknown as Record<string, unknown>,
  )
}

export function resetUserSecret(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/user/resetSecret', { id })
}

export function deleteUser(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/user/destroy', { id })
}

export function exportUsersCsv(payload: AdminUserBulkScopePayload): Promise<Blob> {
  return adminClient
    .post<Blob>('/user/dumpCSV', payload as unknown as Record<string, unknown>, {
      responseType: 'blob',
    })
    .then((res) => res.data)
}

export function sendUsersMail(payload: AdminUserBulkMailPayload): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/user/sendMail', payload as unknown as Record<string, unknown>)
}

export function batchUpdateUserBan(payload: AdminUserBulkBanPayload): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/user/ban', payload as unknown as Record<string, unknown>)
}

export function resetUserTraffic(userId: number, reason?: string): Promise<ApiResponse<Record<string, unknown>>> {
  return unwrapPost<Record<string, unknown>>('/traffic-reset/reset-user', {
    user_id: userId,
    reason,
  })
}

export function fetchTickets(params: AdminTicketFetchParams): Promise<AdminPaginationResult<AdminTicketListItem>> {
  return adminClient
    .get<AdminPaginationResult<AdminTicketListItem>>('/ticket/fetch', { params })
    .then((res) => res.data)
}

export function getTicketById(id: number): Promise<ApiResponse<AdminTicketDetail>> {
  return unwrap<AdminTicketDetail>('/ticket/fetch', { id })
}

export function replyTicket(id: number, message: string): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/ticket/reply', { id, message })
}

export function closeTicket(id: number): Promise<ApiResponse<boolean>> {
  return unwrapPost<boolean>('/ticket/close', { id })
}

const ACCESS_TRAFFIC_TIMEOUT_MS = 60_000

export function fetchAccessTraffic(
  params: AccessTrafficFilters & { page: number; pageSize: number },
): Promise<AccessTrafficResult> {
  return adminClient.get<AccessTrafficResult>('/stat/getAccessTraffic', {
    params,
    timeout: ACCESS_TRAFFIC_TIMEOUT_MS,
  })
    .then((res) => res.data)
}

export function exportAccessTraffic(params: AccessTrafficFilters, format: 'csv' | 'html'): Promise<Blob> {
  return adminClient.get<Blob>('/stat/exportAccessTraffic', {
    params: { ...params, format },
    responseType: 'blob',
    timeout: ACCESS_TRAFFIC_TIMEOUT_MS,
  }).then((res) => res.data)
}

export function getAccessTrafficConfig(): Promise<AccessTrafficConfig> {
  return adminClient.get<AccessTrafficConfig | ApiResponse<AccessTrafficConfig>>('/stat/accessTrafficConfig')
    .then((res) => 'data' in res.data ? res.data.data : res.data)
}

export function saveAccessTrafficConfig(config: AccessTrafficConfig): Promise<unknown> {
  return adminClient.post('/stat/accessTrafficConfig', config).then((res) => res.data)
}

export function fetchUserTrafficLogs(params: {
  userId: number
  pageSize?: number
  page?: number
  minTotal?: number
  startTime?: number
  endTime?: number
}): Promise<AdminTrafficLogResult> {
  return adminClient
    .get<AdminTrafficLogResult>('/stat/getStatUser', {
      params: {
        user_id: params.userId,
        pageSize: params.pageSize,
        page: params.page,
        min_total: params.minTotal,
        start_time: params.startTime,
        end_time: params.endTime,
      },
    })
    .then((res) => res.data)
}
