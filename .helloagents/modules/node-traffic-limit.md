# node-traffic-limit

## 职责

- 保存节点级月流量限额配置、重置规则和运行状态
- 将限额配置下发给 `mi-node`，由节点端执行真实内核停启
- 在手动重置、定时重置和节点 metrics 回传时同步面板侧状态
- 为管理端和 mi-node 下发提供共享月额度快照，统一计算同机器 / 同 host 节点的当前账期已用流量

## 行为规范

- `v2_server.transfer_enable` 是节点月流量额度配置，单位为字节；新增字段只负责启用状态、重置日、重置时间、时区和运行状态
- `traffic_limit_enabled=false` 或 `transfer_enable<=0` 时不启用节点限额，`ServerTrafficLimitService::buildNodeConfig()` 仍会下发 disabled 配置，旧行为保持不变
- 重置日支持 `1-31`，短月按当月最后一天计算；重置时间使用 `HH:mm`，时区优先使用节点字段，空值或非法值回退 `config('app.timezone')`
- 月额度使用量按共享范围计算：优先按 `machine_id` 聚合，未绑定机器时按规范化后的 `host` 聚合，空 host 回退单节点范围；同一范围内的节点在管理端快照中返回相同 `used / scope_key / scope_node_ids`
- 共享月额度按当前账期统计：`ServerTrafficLimitService::calculateCurrentCycleStartAt()` 会取当前时间之前最近一次重置边界，`current_used` 优先聚合 `v2_stat_server.record_type='d'` 在 `[cycle_start_at, now]` 日粒度窗口内的 `u+d`
- 已保存节点的当前账期没有日统计行时，用量为 0，不回退历史 `v2_server.u+d`；仅当 mi-node metrics 的 `last_reset_at` 属于请求节点当前账期、不晚于参考时间，且 `next_reset_at` 与当前规则一致或缺省时，才合并其 `used` 和同额度的 `suspended` 状态
- 日桶窗口先转换到 `app.timezone` 后取日边界，包含重置时刻所在的整个统计日；不同重置日的节点按各自周期缓存，分页和筛选也会加载完整共享范围；未绑定机器的 host 范围排除已绑定其他机器的节点
- `ServerTrafficLimitService::buildNodeConfig()` 下发给 mi-node 的 `traffic_limit.current_used` 使用共享账期口径，不再只使用当前单节点的 `u+d`
- `ServerTrafficLimitService::buildSnapshotsForServers()` 为管理端节点列表批量生成 `traffic_limit_snapshot`，避免前端自行按 IP 猜测共享规则
- `ServerService::getAvailableServers()` 会在标准订阅、用户节点 API 和 App 配置下发前排除已限额节点：启用限额且 `traffic_limit_status=suspended`，或 `ServerTrafficLimitService::buildTrafficLimitSnapshot()` 完整快照显示 `suspended=true` 时不下发；限额重置或恢复正常后由下一次请求重新加入
- 管理端保存节点后调用 `ServerTrafficLimitService::refreshSchedule()` 计算 `traffic_limit_next_reset_at`，并通过 `NodeSyncService::notifyConfigUpdated()` 通知节点更新配置
- 手动重置和定时重置统一走 `ServerTrafficLimitService::resetServer()`：清空当前节点 `u/d`，恢复 `traffic_limit_status=normal`，记录 `traffic_limit_last_reset_at`，计算下一次重置时间，并触发 `notifyFullSync()`；该接口不批量重置同共享范围的其他节点
- `sync:server-traffic-limits` 每分钟扫描到期且启用限额的节点，只处理 `traffic_limit_next_reset_at <= now()` 的记录，不影响未启用限额的节点
- 存量偏大用量通过 `sync:server-traffic-limits --reconcile=节点ID --dry-run` 预览，去掉 `--dry-run` 后按日桶重算整个共享范围的已启用节点；保留节点 `u/d` 和历史日桶，推进重置身份，让 mi-node 替换同周期旧高值；详见 `docs/node-traffic-limit-reconciliation.md`
- `applyRuntimeMetrics()` 在事务锁内读取最新节点，防止校准前已加载的旧模型把重置身份和用量写回旧值
- `ServerService::updateMetrics()` 会缓存 `metrics.traffic_limit` 并把节点端 `suspended / last_reset_at / next_reset_at / suspended_at` 写回 `v2_server`
- 限额下线不修改节点自身或其子节点的 `show`、`auto_online`、`gfw_auto_hidden` 等显隐字段；真实下线由 `mi-node` 调用内核 `Stop()` 完成
- 父节点限额状态变为 `suspended` 或恢复 `normal` 时，不再自动隐藏或恢复直接子节点；转发入口子节点由自身 `show` 和 `enabled` 独立控制

## 依赖关系

- 依赖 `app/Services/ServerTrafficLimitService.php` 统一处理配置下发、时间计算、状态回写和重置
- 依赖 `app/Services/ServerParentVisibilityService.php` 清理历史 `parent_auto_hidden` 标记，限额流程不再通过它同步直接子节点显隐
- 依赖 `app/Services/ServerService.php` 在节点配置中追加 `traffic_limit` 并消费节点 metrics
- 依赖 `app/Http/Controllers/V2/Admin/Server/ManageController.php` 在 `server/manage/getNodes` 响应中返回 `traffic_limit_snapshot`
- 依赖 `v2_stat_server` 的日统计记录作为当前账期共享已用流量的主要来源
- 依赖 `app/Observers/ServerObserver.php` 在限额配置变化时推送 `sync.config`
- 依赖 `app/Console/Commands/SyncServerTrafficLimits.php` 与 Laravel Scheduler 执行到期重置
- 依赖管理端 `admin-frontend/src/utils/nodeEditor*`、`admin-frontend/src/utils/nodes.ts` 和 `admin-frontend/src/views/nodes/*` 提供配置与展示入口
- 依赖 `E:/code/go/mi-node/internal/trafficlimit` 和 `internal/service` 执行本地强制下线、重置恢复与状态持久化
