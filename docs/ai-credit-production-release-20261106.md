# AI 中转福利：账号一次与 $50 上限生产发布

发布日期：2026-11-06（Asia/Shanghai）。最终验收时间：20:37。状态：已上线，活动已恢复开启，正式页面与接口验收通过。

## 生效规则

- 每个账号总共领取一次，领取后续费、升级或补领均不追加奖励。
- 赠额为 min(套餐标称 GB × 0.05 USD, 50 USD)：200/500/1000/3000/8000 GB 分别赠 $10/$25/$50/$50/$50。
- 实付严格大于 ¥15；保留原来的 2026-10-20 支付时间起点与当前有效订阅例外，余额支付统计保持关闭。
- 历史已发兑换码保留，已发及不确定请求按账号补录领取占位。完全未尝试发码的超额候选截到 $50，已领取账号的重复待领资格关闭。
- 用户福利页与套餐卡同步规则，宣传价为部分模型 0.03 倍（约 0.3 折）。

## 发布范围和基线

在现有生产镜像上仅叠加 AiCreditPolicy、AiCreditService、AiCreditAccountClaim 与 2026_11_06_000001_create_ai_credit_account_claims 迁移，以及两端静态构建。HTTP 与 worker 分别保留各自的生产基线，保留已有 PHP 8.2.35、入口探测和其他已上线功能。

管理端使用 HEAD 的隔离副本，只覆盖本次 AI 福利页面和类型，未混入工作区正在开发的应用版本菜单与路由。公开静态目录与用户容器同时更新；管理员独立静态入口与后端原始入口同步更新 manifest。线上没有 app.html 入口，本轮未新增客户端应用部署入口。

Client、OrderService、PlanResource、Grant、Setting 的规范化 SHA256 与生产完全一致，既有 sub2api 与插件桥接契约满足本次规则；本轮未更新它们。

| 服务 | 最终镜像 ID |
| --- | --- |
| HTTP | sha256:e104fe72531ec36cc164e0810ef5f264934e6034a8f81cf222a506743752fa89 |
| Horizon / Scheduler / WebSocket | sha256:7c2701e3236d8f7957d7878ae01ad0c2ecc0873bee87a8e6ecd65fe5a6d1cc1b |
| Admin | sha256:31eb27cebe47706fe1541d966a6de50d7775fbfb79ddf65f626d8f63a9b8bbff |
| User | sha256:690960d7dc61d79e4125f792398fd6c3e35264dc54241533ad032e7870bcac96 |

常规 compose.override.yaml 已持久化最终镜像，Compose 其余参数保持原值。Redis 容器未重建。最终各服务持续运行且重启计数为 0。

## 数据和运行核验

- 单个指定迁移执行成功，迁移记录 1 条，账号领取占位 40 条，历史已尝试请求遗漏占位数 0。
- 原 149 条权益记录保留。迁移将 1 条完全未尝试的超额候选封顶，并关闭 2 条已领取账号的重复待领资格；待领记录从 108 条变为 106 条。
- 19 条已发与 22 条已兑换共 41 条历史记录，其金额、业务编号、兑换码密文、上游编号摘要前后完全一致：6174da373f4d928ccfdfcc4cb0b700c100a68e20dbd94f0b8c336e9f1fad6ab8。
- 新策略实测 200/500/1000/3000/8000 GB 的计算结果为 10/25/50/50/50 USD；未尝试的待领超额记录为 0。
- 暂停期间无尚未领取账号的无资格订单被写入评估标记，无需修补订单数据。
- Horizon 状态检查通过；Scheduler 实际 ai-credit:reconcile 任务 DONE；dry-run 输出 Pending: 0。
- PHP 经现有凭据查询旧发布的 0.01 USD canary，得到 expired；本次没有生成新兑换码或执行批量补领。
- PHP 的封顶与账号一次行为由隔离测试、金额计算和迁移数据检查支持；API 中 max_amount_usd、one_time_per_account 固定字段仅作为版本与页面契约核验。

## 验证与页面证据

两端生产构建和类型检查通过。服务器无网络、无生产挂载的隔离 PHP 测试：161 项、1107 条断言。上轮本地 310 项、1703 条断言作为未变化范围的既有证据复用。

正式页面使用真实 API，未设置接口 mock。验收包括福利介绍、0.03 宣传价、规则、站外链接、记录分类、套餐赠额封顶、管理员固定上限、只读补领预览与两个管理员入口。控制台错误 0，HTTP 错误 0。

- 公开用户页：https://spkun.cc/dashboard/finance/ai-credit
- 用户容器直连：http://152.53.48.209:7003/dashboard/finance/ai-credit
- 管理员静态入口：http://152.53.48.209:7002/assets/admin/#/marketing/ai-credit
- 管理员原始入口：http://152.53.48.209:7001/adminadmin#/marketing/ai-credit
- 用户桌面 1440×1000、管理员桌面 1440×1080、手机 390×844 均截图并亲自查看，布局、间距、对齐、文字与横向溢出检查通过。
- 深色样式在正式页面加载后按现有 html.dark 状态单独检查，覆盖桌面和手机；这项证明深色 CSS 的渲染，不代表主题持久化切换流程的验收。

本地证据目录：output/ai-credit-once-50-production-20261106/browser-evidence。主报告 report.json、深色报告 dark-report.json，总计 15 张截图。线上状态记录另见同发布目录下 deployed.json、post-cutover.json、deployment-success.json。

两枚 30 分钟验收 Token 已撤销，无订单和福利的临时用户已删除；本地与远端的会话凭据文件已清理。

## 发布过程与恢复边界

第一次切换完成核验后，SSH 输出连接中断，脚本随后进入异常路径，应用回到旧镜像且活动暂停；数据库迁移与台账保留。原始异常堆栈未完整采集，底层断线原因未证实。已修正事件日志的断管处理这一已识别的脆弱点，并使用独立进程日志恢复切换，未重复迁移。恢复后重新验证正式页面、实际镜像、后台任务和历史码摘要。第一轮记录保留在 attempt-1-deployed.json 与 rollback.json，最终状态以 deployment-success.json 为准。

远端发布目录：/root/Xboard-new/.deploy/ai-credit-once-50-20261106。

- backup/database-before.sql.gz：1,008,322,310 字节，gzip -t 与 SHA256 通过；SHA256 为 bc4f0dec4611c86551301e670ad022ee2b358a79b33e563d687651b2ab483fd4。
- backup/public-before.tar.gz：10,405,692 字节，gzip -t 通过。
- backup/compose.yaml、backup/compose.override.yaml、backup/baseline.json 保存原配置与镜像。
- candidate.tar.gz：3,326,900 字节；SHA256 为 f8e275d173ef2e2fdea556d251e7cca3387517ab8f07a81fb6bdfc55aa61d659。

应用恢复命令（仅需回退时执行）：

~~~sh
python3 /root/Xboard-new/.deploy/ai-credit-once-50-20261106/deploy-v2.py rollback
~~~

该命令停用福利并恢复旧应用镜像及公开静态资源，保留本次迁移、账号领取台账和所有历史发码。它不会还原迁移截额或关闭的候选，也不会恢复整库覆盖上线后的订单、余额和兑换记录。如需调整这些数据，需依据备份单独核对，不执行 migrate:rollback。

后续按用户要求已完成部署加速工具及七天过期备份清理，删除旧发布备份 37 个文件、1,325,111,133 字节；本次与近七天恢复备份保留。耗时证据、工具用法及清理范围见 [部署速度与备份保留文档](deployment-speed-and-backup-retention.md)。

本轮没有新增真实 MySQL 双连接并发压测或生产数据库恢复演练；没有通过真实领取操作消耗额度。自动提交登记被宿主返回“自动任务仅由主模型派发”中止，未进行 Git 提交或推送。
