import { createRouter, createWebHashHistory } from 'vue-router'
import type { RouteRecordRaw } from 'vue-router'

const routes: RouteRecordRaw[] = [
  {
    path: '/login',
    name: 'Login',
    component: () => import('@/views/login/LoginView.vue'),
    meta: { public: true, title: '管理员登录', kicker: 'Xboard Admin' },
  },
  {
    path: '/',
    name: 'AdminRoot',
    component: () => import('@/layouts/AdminLayout.vue'),
    children: [
      {
        path: '',
        redirect: '/dashboard',
      },
      {
        path: 'dashboard',
        name: 'Dashboard',
        component: () => import('@/views/dashboard/DashboardView.vue'),
        meta: { title: '仪表盘', kicker: 'Overview' },
      },
      {
        path: 'users',
        name: 'Users',
        component: () => import('@/views/users/UsersView.vue'),
        meta: { title: '用户管理', kicker: 'Users' },
      },
      {
        path: 'nodes',
        name: 'Nodes',
        component: () => import('@/views/nodes/NodesView.vue'),
        meta: { title: '节点管理', kicker: 'Nodes' },
      },
      {
        path: 'flux-entry',
        name: 'FluxEntry',
        component: () => import('@/views/nodes/FluxEntryView.vue'),
        meta: { title: '入口管理', kicker: 'Flux Entry' },
      },
      {
        path: 'node-entry-sync',
        name: 'NodeEntrySync',
        component: () => import('@/views/nodes/EntrySyncView.vue'),
        meta: { title: '入口 IP 同步', kicker: 'Entry Sync' },
      },
      {
        path: 'access-traffic',
        name: 'AccessTraffic',
        component: () => import('@/views/traffic/AccessTrafficView.vue'),
        meta: { title: '节点访问流量', kicker: 'Access Traffic' },
      },
      {
        path: 'node-updates',
        name: 'NodeUpdates',
        component: () => import('@/views/node-updates/NodeUpdatesView.vue'),
        meta: { title: '节点更新', kicker: 'Node Updates' },
      },
      {
        path: 'app-updates',
        name: 'AppUpdates',
        component: () => import('@/views/app-updates/AppUpdatesView.vue'),
        meta: { title: '应用版本', kicker: 'App Releases' },
      },
      {
        path: 'node-groups',
        name: 'NodeGroups',
        component: () => import('@/views/nodes/NodeGroupsView.vue'),
        meta: { title: '权限组管理', kicker: 'Node Groups' },
      },
      {
        path: 'node-routes',
        name: 'NodeRoutes',
        component: () => import('@/views/nodes/NodeRoutesView.vue'),
        meta: { title: '路由管理', kicker: 'Node Routes' },
      },
      {
        path: 'tickets',
        name: 'Tickets',
        component: () => import('@/views/tickets/TicketsView.vue'),
        meta: { title: '工单管理', kicker: 'Tickets' },
      },
      {
        path: 'subscriptions/plans',
        name: 'SubscriptionPlans',
        component: () => import('@/views/subscriptions/PlansView.vue'),
        meta: { title: '订阅套餐', kicker: 'Plans' },
      },
      {
        path: 'subscriptions/labels',
        name: 'SubscriptionLabels',
        component: () => import('@/views/subscriptions/LabelsView.vue'),
        meta: { title: '订阅标签', kicker: 'Subscription Labels' },
      },
      {
        path: 'subscriptions/distribution',
        name: 'SubscriptionDistribution',
        component: () => import('@/views/subscriptions/DistributionView.vue'),
        meta: { title: '订阅下发策略', kicker: 'Distribution Policy' },
      },
      {
        path: 'subscriptions/orders',
        name: 'SubscriptionOrders',
        component: () => import('@/views/subscriptions/OrdersView.vue'),
        meta: { title: '订单管理', kicker: 'Orders' },
      },
      {
        path: 'subscriptions/coupons',
        name: 'SubscriptionCoupons',
        component: () => import('@/views/subscriptions/CouponsView.vue'),
        meta: { title: '优惠券管理', kicker: 'Coupons' },
      },
      {
        path: 'marketing/activities',
        name: 'MarketingActivities',
        component: () => import('@/views/marketing/ActivitiesView.vue'),
        meta: { title: '活动发布', kicker: 'Activities' },
      },
      {
        path: 'marketing/ai-topup',
        name: 'MarketingAiTopup',
        component: () => import('@/views/marketing/AiTopupView.vue'),
        meta: { title: 'AI 充值', kicker: 'Marketing' },
      },
      {
        path: 'marketing/ai-credit',
        name: 'MarketingAiCredit',
        component: () => import('@/views/marketing/AiCreditView.vue'),
        meta: { title: 'AI 中转福利', kicker: 'Marketing' },
      },
      {
        path: 'subscriptions/gift-cards',
        name: 'SubscriptionGiftCards',
        component: () => import('@/views/subscriptions/GiftCardsView.vue'),
        meta: { title: '礼品卡管理', kicker: 'Gift Cards' },
      },
      {
        path: 'system/config',
        name: 'SystemConfig',
        component: () => import('@/views/system/SystemConfigView.vue'),
        meta: { title: '系统配置', kicker: 'System Management' },
      },
      {
        path: 'system/plugins',
        name: 'SystemPlugins',
        component: () => import('@/views/system/PluginManagementView.vue'),
        meta: { title: '插件管理', kicker: 'System Management' },
      },
      {
        path: 'system/themes',
        name: 'SystemThemes',
        component: () => import('@/views/system/ThemesView.vue'),
        meta: { title: '主题配置', kicker: 'System Management' },
      },
      {
        path: 'system/notices',
        name: 'SystemNotices',
        component: () => import('@/views/system/SystemNoticesView.vue'),
        meta: { title: '公告管理', kicker: 'System Management' },
      },
      {
        path: 'system/payments',
        name: 'SystemPayments',
        component: () => import('@/views/system/SystemPaymentsView.vue'),
        meta: { title: '支付配置', kicker: 'System Management' },
      },
      {
        path: 'system/knowledge',
        name: 'SystemKnowledge',
        component: () => import('@/views/system/SystemKnowledgeView.vue'),
        meta: { title: '知识库管理', kicker: 'System Management' },
      },
    ],
  },
]

const router = createRouter({
  history: createWebHashHistory(),
  routes,
})

export default router
