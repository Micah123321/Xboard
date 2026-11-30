# CHANGELOG

## 2026-11-06

- **[ai-credit-promotion / cap-and-account-once]**: 赠额按GB×0.05、封顶50USD，账号总共限领一次；新增永久账号占位和存量迁移，发码前事务锁定并关闭其他候选，预算按账号去重；保留旧已发码及金额，超额/重复不确定请求仅查询不重发。活动、订单、充值和营销310项1703断言及真实HTTP隔离烟测通过；本次未生产部署，启用需执行增量迁移并重启旧进程。

## 2026-10-25

- **[ai-credit-promotion / eligibility-window]**: 将补领范围限定为北京时间2026-10-20零点起的合格已完成订单与现有有效订阅的并集；旧订单只按当前有效订阅补一次，近期订单逐单去重且允许当前订阅过期，用户刷新上限100条续接、后台按预览订单严格分批，保留实付>1500分及稳定发码编号。新增日期边界、旧订阅例外、交叠去重、归属与批次回归，PHP143项989断言通过。

- **[ai-credit-promotion]**: 完整新增流量套餐赠AI余额活动，GB×0.05 USD、实付严格>1500分，订单快照/永久台账/老用户补领、续费前保留旧资格、发码租约与自动恢复；Micah独立福利页、服务端分页、领取复制及明暗移动端，管理员配置/台账/历史预览补领/远端作废；插件专用凭据与Go PostgreSQL永久业务编号原子绑定，Compose传递配置。PHP137项959断言、插件75项、Go聚焦测试、真实PHP→Fastify→隔离上游HTTP烟测及两端构建/浏览器夹具通过；真实PG/MySQL并发未实测，未生产迁移或部署，说明见docs/ai-credit-promotion.md。

- **[orders / cancelled-payment]**: 已取消原订单在验签通道、订单号和含手续费原法币金额一致时允许迟到成功回调恢复开通；TokenPay仅使用ActualAmount，BEpusdt保留精确分金额校验，EPay/Alipay透传原报价。支付认领、余额重扣和开通同事务，取消与支付统一用户→订单行锁、状态重读及提交后成功钩子，防重复退款/回调与失败半开通；余额不足或历史折抵信用已用保持取消，所有开通入口统一校验折抵来源，提交后钩子异常记录日志并隔离；恢复时按当前套餐重判续费/升级且原报价不变。隔离SQLite相关回归146项1001断言及PHP语法、差异检查通过，含真实TokenPay验签到开通与取消交错；无新增迁移或生产部署，说明见docs/cancelled-order-payment.md。

## 2026-10-23

- **[orders / traffic-carryover]**: 新升级保留全额结转、不再重复金额折抵；旧折抵订单保留报价且不重复结转，旧套餐重置单开通前复核当前套餐。升级、续费、一次性套餐与重置包自动把旧套餐未用余额转为临时额度，开通后新套餐与临时额度合计可用；同事务行锁、状态检查与失败回滚防止重复结转。开通同步新重置时间，自动重置在锁内复查到期状态，避免旧任务清掉新额度。用户接口返回临时字段，Micah 首页与订阅页展示套餐/临时/合计及剩余量，购买页改为自动结转说明；沿用下次重置清除规则。后端隔离 SQLite 98 项754断言、用户端34用例/类型检查/独立生产构建、6项桌面手机浏览器检查及 Go panel/tracker 测试通过。无新增迁移、节点改动或生产部署；历史订单补偿未执行，说明见 docs/traffic-carryover.md，产物见 output/traffic-carryover-2026-10-23。

## 2026-10-22

- **[node-access-traffic / full-day-query]**: 全天接口改一次流式分组同时统计汇总、类别和总数，以有界堆保留前10000排名，选页后补资料；MySQL报告时间索引先关联明细，并按首条匹配统计报告，保留完整分组/NULL计费/重叠片段/数据库collation，4条数据查询。独立请求一致性快照修复并发清理缺资料错误，SQLite避免无外键索引相关扫描。生产只读MySQL8.0.25复现约746万历史明细全扫；旧部署19.3s后SQL超时，候选13.48/14.05s完整返回；原口径非窗口独立计数oracle22.46s与候选14.05s同快照完整响应一致（59034组、268538805554字节）。96项1044断言、80次对照和双连接WAL清理回归通过。按用户要求访问流量列表及CSV/HTML导出超时15→60秒，管理端构建通过，产物output/access-query-2026-10-22/admin。无新增迁移或生产发布；说明见docs/access-traffic-query-performance-2026-10-22.md。

- **[node-entry-points / forwarding-health]**: 修复 Shadowsocks 多入口仅凭 TCP 握手将转发失效入口加入随机池的问题；复用 mi-node 协议库新增面板侧独立 mi-entry-probe，执行 SS 加密、TLS 校验与 HTTPS 204 实际往返，覆盖 classic AEAD / SS2022。PHP 按批并发调用工具，隔离旧 TCP 健康缓存，校验父子协议一致，工具/响应/认证异常不回退 TCP；父节点有效基础账户是检测前提，支持已隐藏子节点恢复。隔离 SQLite 相关回归 48 项 629 断言通过，含真实 PHP→Go 子进程与 TCP 空转发验证；Go 两包测试、Windows 与 Linux amd64 构建、PHP 语法及管理端独立构建通过。工具、管理端产物与隔离验证环境位于 output/node-entry-forwarding；部署需先将工具安装至面板和 Scheduler，使用说明见 docs/node-entry-points.md。本次无新增迁移，未生产部署或使用线上用户凭据做实际代理请求。

- **[security / php2shell]**: 针对 CVE-2026-109618、CVE-2026-109619 升级镜像内 PHP 至 8.2.35。因上游镜像仍为 8.2.34，固定 Swoole 基础 digest，按官方发布 SHA256 校验源码并保留 configure 参数重建引擎；后续扩展同步使用新源码。生产与本地镜像接入按分支版本门禁、启动前检查及扩展/SQLite/Swoole 冒烟；关闭 session.upload_progress 仅作附加防护。版本边界2项26断言及旧8.2.34容器退出78验证通过；两份镜像amd64构建和扩展/协程检查通过，PHP8.2.35内85项893断言、JSON/multipart/正常上传与坏请求后续请求通过；修复Windows上下文脚本CRLF并加入LF规则，真实默认入口/Octane配置API返回200。候选阶段arm64未实测；生产发布独立核对明确提交、镜像ID及四类进程的实际PHP版本，结果见 output/releases/php2shell-deployment/deployment-result.json。说明见 docs/php2shell-runtime-security.md。

## 2026-10-19

- **[ticket / continuous-reply]**: 移除用户工单回复必须等待管理员的拦截与管理端开关；旧配置不再接受保存，管理端及客户端兼容字段固定为 false，已有开启配置无需数据库迁移即可失效。Micah 用户端已支持连续回复，无需修改，mi-node 不涉及。内存 SQLite 工单回归 10 项 44 断言、PHP 语法检查、管理端类型检查及独立生产构建通过；覆盖连续追加、管理员回复后再次追加、消息顺序、待回复状态、钩子、空消息、工单归属及现有关闭后重开行为。构建位于 output/ticket-continuous-reply/admin；未更新本地既有静态资产、未进行浏览器实测或生产部署。

## 2026-10-18

- **[release / classification-priority]**: 发布复核修复 NVIDIA、联想和网易通用组覆盖专业分类的问题；Hugging Face 保持 AI、网易云课堂保持教育、Filez 保持网盘，同步重建快照并新增离线回归。生产部署模板统一后端 `unless-stopped`，避免主机重启后服务缺失。

- **[node-access-traffic / calendar-day-review]**: 按北京时间10月17全天及18日截至17:13:41只读复评1394834明细，前10000日/目标组覆盖99.8908%未知量。两小时分段克服单条聚合15秒上限，日期互斥、数据守恒；逐日unknown覆盖8.3384%→23.8228%、48.2456%→61.4829%，新增45.865GiB/958组。补Zenodo、Pixiv、Oculus、DLsite、网易、游戏平台下载及有来源的社区视频/下载规则，124组13753规则；保留93.133GiB缺目标与48.068GiB仅IP缺口。PHP89项866断言、10项日期采样检查通过。18日未结束不冒称全天，未生产发布/重分类，报告见docs/access-traffic-calendar-review-2026-10-17-18.md。

- **[node-access-traffic / unknown-sample-review]**: 生产只读采样北京时间13:56:49–16:56:49的unknown前2000目标，覆盖99.9472%未知字节；同批样本规则覆盖3.5644%→68.7057%，新增识别26.521GiB、263组。补鸣潮/库洛、独立AI网关精确主机、jsDelivr、Google Public DNS等证据分级规则，GeoSite扩至96组12461规则；官方/维护清单/站点自述区分可信度，流量频次不加权成准确率。正反例证据保留于resources/data/access-traffic/reviewed-evidence.json；PHP89项800断言及采样SQL11项检查通过，历史重分类保持原始量/计费/账户不变。未部署或更新生产分类，报告见docs/access-traffic-unknown-review-2026-10-18.md。

- **[node-access-traffic / service-coverage]**: 补齐GeoSite未选中的交易所、钱包与通用类别，快照扩为72组11451规则、422上游依赖；增加加密货币/金融/工具/推送/遥测/社交/游戏/电商/效率/教育分类。OKX、OKLink、OneKey、ITDOG、OneSignal、BytePlus依据官方文档与源码识别，区分浏览器、钱包和交易所，不以访问推断交易。20类筛选与分批历史重分类保持4条SQL及原扣费不变；PHP87项690断言、管理员构建、Chrome16项mock交互通过。无新增迁移、节点改动或线上发布；说明见docs/access-traffic-service-coverage.md。

- **[node-access-traffic / ai-and-inference]**: 新增AI与即时通讯分类；补OpenAI/Claude/Gemini等独立域名、夸克网盘及Telegram官方IPv4/IPv6专用网段识别，37组5786条GeoSite规则排除共享广告/遥测误判。增加独立低可信度上下行流量线索及CSV/HTML说明，不把未知流量直接归类视频；新快照优先于过期运行时数据。历史重分类支持IP依据并保持扣费不变。PHP84项540断言、管理员构建及Chrome15项mock交互通过；未发布，无新增迁移或节点改动，说明见docs/access-traffic-service-inference.md。

- **[node-access-traffic / query-and-classification]**: 合并流量汇总、分类、采集区间与异常统计扫描，窗口计数复用分页分组，旧数据库回退轻量计数；补充待处理/计费缺口覆盖索引，百万条隔离 SQLite 完整响应对照一致，中位耗时 2.64s→1.55s（约41%），正常请求8→4条SQL。用户列及报告增加邮箱，过滤::/0.0.0.0占位目标而保留计费与报告幂等。接入24组5414条GeoSite本地规则、MIT许可与原子更新/失败回退，新增EOS云存储与历史分批重分类；页面展示识别依据及数据库状态。PHP76项438断言、Go四包与Linux构建、管理员构建及Chrome14项mock交互通过；未生产部署、迁移或MySQL实测。说明见docs/access-traffic-query-optimization.md。

## 2026-10-17

- **[node-access-summary]**: 节点列表权限列省略套餐明细长文本，仅显示订阅标签及权限组；绑定标签的节点也展示权限组，套餐明细保留在悬停提示中。类型检查、独立生产构建和5项模拟接口浏览器检查通过；10套餐示例行高74px，截图及验收记录位于output/node-access-summary-*。本次未发布生产。

- **[subscription-label-names]**: 订阅与 App 配置自动生成“倍率x (订阅标签名) 原始节点名”，如4x (高级) 台湾mhy 京粤闽苏专线；批量加载标签并与已有倍率、协议前缀逻辑组合。标签改名和当前动态倍率随下次订阅更新体现，已有同名括号备注去重，保留后台原名、原手写倍率兼容以及提示节点名称。普通链接、Mihomo、Surge节点与分组引用一致；133项599断言单元回归和11项124断言真实HTTP测试通过，使用隔离SQLite；随本轮固定镜像发布，生产验收记录位于 output/releases/labels-templates-deployment。

- **[subscription-labels]**: 新增订阅标签管理，标签绑定多个套餐，多个节点可复用同一标签，并支持已选节点批量绑定/清除；标签优先于原手动白名单，旧配置保留，清除后恢复。订阅、用户列表及节点全量/增量鉴权统一读取标签；套餐名单修改通过事务提交后的 node_sync 队列刷新引用节点，使用中标签删除受接口及外键保护。新增可回滚迁移 2026_10_15_000002_create_subscription_labels.php。标签/套餐加载失败保留绑定并支持重试，含桌面和手机交互。后端标签/套餐/策略/Snell 回归108项449断言、真实接口10项112断言，最终前端22项专项、独立生产构建及10项模拟接口浏览器验收通过；说明见 docs/subscription-labels.md，构建与截图位于 output/subscription-labels-*。生产发布先备份并执行指定增量迁移，验收记录位于 output/releases/labels-templates-deployment，保留并发节点模板与界面修改。

- **[node-template-defaults]**: 检查全部 12 种节点协议模板；补齐 HY2、传输路径、gRPC、Reality Short ID、Naive TLS 及可选复用默认参数，增加 Salamander/XHTTP/mKCP/插件下拉与随机密码、Short ID、seed 按钮。修复编辑后新建残留旧节点 ID、跨协议版本/混淆/传输串用、空数值转 0，以及保存丢失未显示 WS/TLS 扩展；兼容已有 TCP HTTP 空路径，并将 TUIC ALPN 同时下发给节点。29 项前端回归、6 项 PHP 17 断言、类型检查、生产构建及 17 项隔离 API 桌面/手机浏览器检查通过；mi-node Xray 配套解析回归与 Linux amd64 构建通过。构建位于 output/node-template-defaults/admin，本地静态资源已增量更新并保留旧资产及入口备份；生产与节点配套发行验收记录位于 output/releases/labels-templates-deployment。说明见 docs/node-template-defaults.md。

## 2026-10-15

- **[subscription-policy]**: 新增独立订阅下发策略页与管理员接口，按12种协议配置默认下发、允许URL参数覆盖及唯一参数名；Snell默认隐藏，通过snell=1显式开启，0排除，保留套餐/权限与客户端兼容过滤，并防止flag掩盖真实旧版Mihomo内核。Surge/Surfboard托管刷新保留有效策略参数及格式/筛选参数。沿用现有设置表，无新增迁移；说明见docs/subscription-policy.md。隔离PHP回归99项399断言、前端8项专项、独立生产构建和9项桌面/手机模拟接口浏览器交互通过；截图与构建位于output/subscription-policy-*；生产发布采用数据库备份与固定镜像，验收记录位于output/releases/subscription-policy-deployment。

- **[node-plan-restriction]**: 节点新增套餐白名单开关与多选配置，沿用现有权限组并执行权限组与当前套餐的交集；订阅、用户节点列表和节点全量/增量用户同步统一过滤，支持同组套餐升降级撤权。套餐强制更新与删除迁移通过事务提交后分组队列刷新；兼容旧客户端保留字段。管理端包含隐藏老套餐、已删除套餐移除、加载失败提示与手机端完整保存按钮。新增可回滚增量迁移，使用与部署说明见 docs/node-plan-restrictions.md；PHP 26 项 116 断言、前端 20 项脚本、生产构建及 8 项模拟接口浏览器交互通过。测试数据库为隔离 SQLite；生产部署先备份并执行指定增量迁移，记录位于 output/releases/plan-snell-deployment，构建和截图位于 output/node-plan-restriction-*。

## 2026-10-14

- **[dashboard-traffic]**: 管理员仪表盘新增滚动24小时节点原始上传+下载总量，按上报接收时间聚合幂等账本；新快照记录合计优化聚合，兼容旧快照且缺失记录明确展示。节点排行新增名称关键词检索及全量匹配汇总，10/20个仅控制列表，支持日期切换、清除和过期响应保护；手机标题和筛选区改为纵向布局。无新增迁移，仅涉及当前后端及管理员；统计25项98断言、计费38项216断言、访问流量23项139断言及日统计1项7断言通过；前端构建与12项模拟接口浏览器交互通过，验证脚本和截图位于output/dashboard-traffic-*与output/dashboard-node-search-*。上线使用数据库备份和固定镜像回滚，真实 MySQL 与公网资源验收记录位于 output/releases/dashboard-latest-deployment。

- **[system-notice]**: 修复弹窗公告保存时 `popup` 因数据库缺列被静默丢弃的问题，新增可回滚增量迁移及布尔类型/校验；Micah 用户端按开关与公告更新版本自动弹出，移除永久全局已读标记的影响，补齐分页公告读取与手动查看。后端 5 项 33 断言、用户端 13 项交互回归、类型检查和生产构建通过；验证使用隔离 SQLite 和模拟公告接口；上线先备份并执行指定增量迁移，再切换后端与用户端固定镜像，部署记录位于 output/releases/notice-popup-deployment。此前丢失的开关需重新保存。

- **[node-access-traffic]**: 新增mi-node双核心域名/IP目标流量采集、独立幂等上报与有界磁盘缓存；后端关联实际扣费及倍率快照，支持目标/时间查询、带依据服务分类、中文客户报告和过期清理；管理员新增筛选、配置、缺口和导出页面及用户/工单/节点入口。修复缓存故障阻塞计费、过期队首和保留期桶边界问题。PHP37项207断言、Go相关包、Vue构建和浏览器13项mock交互通过；local与production环境均使用独立明细supervisor，兼容实际线上APP_ENV=local配置；上线先备份和执行指定增量迁移，再切换后端及管理员镜像，采集保持关闭，部署记录位于output/releases/access-traffic-deployment。真实线上客户端及MySQL并发仍属试点验证项。

- **[invite / orders]**: 被邀请人首次成功付费购买套餐自动获得套餐流量的 10% 一次性奖励，复用临时流量字段，支持余额支付；在套餐开通与配置重置后发放，与订单完成状态同事务提交。锁定用户与订单并核验历史完成/折抵付费订单，防止重复回调或再次购买重复领奖；免费订单和重置包不发放，奖励按既有规则在重置/续费时清除，无新增迁移。用户首页返利比例由邀请统计接口动态获取，奖励说明同步为自动发放。支付回调使用待支付状态条件原子更新，仅首次认领者开通，阻止旧模型将已完成/取消订单重新写为开通中。开通重置失败（含保存返回 false）会抛异常并回滚奖励与订单，历史购买使用锁定当前读避免 MySQL 旧快照重复发奖；BEpusdt 回调按用户再订单的顺序加锁，订单与支付成功钩子等待最外层事务提交。后端订单/临时流量 54 项、412 断言，支付通道 30 项、124 断言及前端首页 3 项回归、类型检查和生产构建通过；浏览器隔离接口验证动态比例、0%比例、刷新和失败回退。SQLite 验证覆盖旧模型重放、真实同步支付回调与事务回滚，未进行 MySQL 并发双连接实测。

## 2026-10-12

- **[node-updates / http-enrollment]**: 根据修复版节点日志`no HTTPS authority binding`，接入客户端与后台接口改为沿用现有HTTP/HTTPS面板绑定，保留凭据/身份/范围/撤销校验以及制品下载HTTPS约束。接入阶段与固定错误码随业务上报，后台短期缓存按时间保护较新诊断并在窗口实时显示；无新增迁移。本地验证不表示线上已登记。

- **[node-updates / enrollment-fix]**: 根据线上日志修复systemd EnvironmentFile字面引号造成路径被忽略，以及查询getty@.service等无实例模板导致布局检查失败；按规范服务ID识别别名并保留实际实例共享检查。真实Linux解析器和服务枚举验证通过。dev旧下载入口增加CI兼容同步，新CLI及安装脚本dev跟随latest；界面独立比对版本与接入能力，SHA显示未映射而非旧版。

- **[node-updates / auto-enrollment]**: 接入改为新版节点启动自动引导独立服务，后台使用现有绑定认证无票据登记；身份/token请求前落盘、幂等重试且保留撤销与停用。发现能力字段区分旧构建与自动接入版本，管理界面自动等待与刷新；需同时发布Go/PHP/Vue并执行新增能力迁移。

- **[node-updates / admin-frontend]**: 在发现节点每行增加固定右侧的在线更新按钮，实际查询有效托管登记，覆盖撤销记录与分页；已接入可直接安装/自动跟随，未接入显示一次性指南并预填票据范围。查询失败保留错误状态，防止误报未接入。

- **[node-updates]**: 节点代码推送后自动构建固定版本与四制品清单；后台定时同步，显示最新版与比对结果，支持单次安装及自动追更。保留已有制品校验、并发与回滚；旧节点一次接入后使用新流程。后端/发现 30 项、253 断言，前端 15 项与构建、Linux 执行器和清单测试、实际四制品契约与隔离浏览器交互通过；未进行外部发布或真实节点更新。

## [0.12.7] - 2026-09-01

### 修复
- **[admin-frontend]**: 修正 AnyTLS 随机 SNI 生成结果；现在会在白名单根域名前追加由 3～4 个小写英文字母和 2～3 个数字组成的随机二级域名标签，例如 `abcz23.488448.xyz` — by HelloAGENTS
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/utils/nodeEditorRandomizers.ts, admin-frontend/scripts/check-node-editor-randomizers.mjs, public/assets/admin (构建产物刷新)

## [0.12.6] - 2026-09-01

### 新功能
- **[admin-frontend]**: 节点编辑器新增 AnyTLS 随机化辅助；SNI 输入可从自有域名池随机填充，Padding Scheme 可一键生成非默认多行方案，保留原字段自定义编辑能力 — by HelloAGENTS
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/utils/nodeEditorRandomizers.ts, admin-frontend/src/views/nodes/NodeEditorProtocolSection.vue, admin-frontend/scripts/check-node-editor-randomizers.mjs, public/assets/admin (构建产物刷新)

## [0.12.5] - 2026-09-01

### 修复
- **[admin-frontend]**: 修复节点管理分页与过滤顺序问题；`getNodesPaginated` 现在会在服务端先按全量候选应用在线 / 离线、墙状态筛选和在线人数等字段排序，再返回当前页，避免默认 `page_size=20` 只筛选当前页导致结果与 `page_size=100` 不一致 — by HelloAGENTS
  - 类型: 快速修改（无方案包）
  - 文件: app/Http/Controllers/V2/Admin/Server/ManageController.php, admin-frontend/src/views/nodes/NodesView.vue, admin-frontend/src/api/admin.ts, tests/Unit/Admin/ManageControllerGetNodesTest.php

## [0.12.4] - 2026-08-31

### 新功能
- **[node-auto-online / admin-frontend]**: 子节点新增 `tcp_check_enabled` TCP 端口检测开关；开启后 `sync:server-tcp-checks` 每分钟检测子节点 `host:server_port` 连通性，成功写入子节点自身心跳，失败清理自身心跳 / 推送缓存并触发自动上线隐藏，避免转发入口未接入 mi-node 上报时错误继承父节点在线状态 — by HelloAGENTS
  - 方案: [202608310920_child-tcp-port-check](plan/202608310920_child-tcp-port-check/)
  - 文件: app/Services/ServerTcpCheckService.php, app/Console/Commands/SyncServerTcpChecks.php, app/Models/Server.php, app/Console/Kernel.php, app/Http/Controllers/V2/Admin/Server/ManageController.php, app/Http/Requests/Admin/ServerSave.php, admin-frontend/src/*, database/migrations/*, tests/Unit/ServerTcpCheckServiceTest.php

## [0.12.3] - 2026-08-31

### 修复
- **[admin-frontend / subscription-protocols]**: 修复 Mieru 节点编辑表单的 `Traffic Pattern` 随机生成逻辑，由随机裸字节 Base64 改为官方 appctl `TrafficPattern.seed` protobuf Base64；ClashMeta Mieru 导出同步写入非空 `traffic-pattern`，避免管理端保存后订阅配置丢失该字段 — by HelloAGENTS
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/utils/mieruTrafficPattern.ts, admin-frontend/src/views/nodes/NodeEditorProtocolSection.vue, app/Protocols/ClashMeta.php, tests/Unit/Protocols/UpstreamProtocolFixesTest.php

## [0.12.2] - 2026-08-30

### 修复
- **[subscription-protocols / node-traffic-limit]**: 标准节点分发入口新增流量限额准入过滤，启用限额且 `traffic_limit_status=suspended` 或完整快照 `suspended=true` 的节点不再进入订阅、用户节点 API 和 App 配置下发结果；补充已限额但单节点 `u+d` 未超额的真实订阅回归测试 — by HelloAGENTS
  - 方案: [202608301856_exclude-limited-subscription-nodes](plan/202608301856_exclude-limited-subscription-nodes/)
  - 文件: app/Services/ServerService.php, tests/Feature/User/AvailableServerDistributionTest.php

## [0.12.1] - 2026-08-27

### 修复
- **[upstream-sync / auth / protocols / deploy]**: 选择性吸收 `cedar2025/Xboard` 上游低风险补丁：注册与找回密码邮箱验证码改为 6 位数字 + 缓存缺失拒绝 + `hash_equals`；General VLESS 节点名 fragment 改用 `rawurlencode`；Shadowrocket TUIC 下发补 `congestion_control`；Docker entrypoint 对 Redis 数据目录追加运行时权限修复；aaPanel 旧 compose 升级命令改为 `sh update.sh`，迁移文档补充 `web`/`xboard` 服务名差异说明 — by hlm123
  - 类型: 快速修改（无方案包）
  - 文件: app/Http/Requests/Passport/AuthForget.php, app/Services/Auth/LoginService.php, app/Services/Auth/RegisterService.php, app/Protocols/General.php, app/Protocols/Shadowrocket.php, .docker/entrypoint.sh, docs/en/*, tests/Unit/*

### 新功能
- **[subscription-protocols / admin-plugins]**: SingBox 模板的 `selector` / `urltest` 支持 `include`、`exclude` 与 `fallback` 过滤节点 tag，并对非法正则降级为日志警告；管理端用户查询、详情、转换、更新、重置密钥和删除流程接入 `admin.user.*` 插件 hook/filter，保留本分支已有用户管理增强 — by hlm123
  - 类型: 快速修改（无方案包）
  - 文件: app/Protocols/SingBox.php, app/Http/Controllers/V2/Admin/UserController.php, app/Http/Requests/Admin/UserUpdate.php, tests/Unit/*

### 暂缓
- **[order-payment / admin-assets]**: 未吸收上游 `refund_amount -> surplus_credit` 字段重命名和 `public/assets/admin` gitlink 更新；前者需要后端、数据库、admin-frontend 与构建产物全链路迁移，后者会覆盖本分支管理端构建资产 — by hlm123

## [0.12.0] - 2026-07-29

### 新功能
- **[user-frontend / gift-card]**: 套餐礼品卡允许有效订阅用户在兑换前选择“切换套餐”或“追加流量”；追加模式保留当前套餐与有效期，使用后端计算的目标套餐流量累加到当前周期，并在 Micah 主题预览、确认框和成功结果中显示实际兑换内容 — by hlm123
  - 方案: [202607292143_gift-card-redemption-modes](archive/2026-07/202607292143_gift-card-redemption-modes/)
  - 决策: gift-card-redemption-modes#D001(使用后端兑换模式而非前端奖励参数)
  - 文件: app/Services/GiftCardService.php, app/Services/GiftCardRedemptionService.php, app/Models/GiftCardTemplate.php, app/Http/Controllers/V1/User/GiftCardController.php, app/Http/Requests/User/GiftCardRedeemRequest.php, E:/code/vue/vue-xboard-theme-micah/src/views/finance/gift-card.vue

### 新功能
- **[admin-frontend / gift-card]**: 兑换码管理新增跨页多选与“删除已选”操作；后端仅删除未使用且无使用记录的兑换码，并返回已删除和跳过统计，避免批量操作绕过现有保护规则 — by hlm123
  - 方案: [202607292133_gift-card-type-and-code-bulk-delete](archive/2026-07/202607292133_gift-card-type-and-code-bulk-delete/)
  - 决策: gift-card-type-and-code-bulk-delete#D001(批量删除只接受已选 ID)

### 修复
- **[admin-frontend / gift-card]**: 修复礼品卡模板和兑换码分页接口未使用映射后集合导致附加展示字段丢失的问题；模板类型列同时增加基于 `type` 的前端标签兜底 — by hlm123
  - 方案: [202607292133_gift-card-type-and-code-bulk-delete](archive/2026-07/202607292133_gift-card-type-and-code-bulk-delete/)

## [0.11.0] - 2026-07-29

### 新功能
- **[admin-frontend / subscription-plans]**: 套餐管理支持选择替代套餐后强制删除关联套餐，后端在事务中锁定并迁移订单和用户的 `plan_id`，并为关联字段补充索引；新增套餐复制操作，复制全部配置并将名称追加 `--复制` — by hlm123
  - 方案: [202607292129_plan-force-delete-copy](archive/2026-07/202607292129_plan-force-delete-copy/)
  - 决策: plan-force-delete-copy#D001(后端事务迁移后删除)

## [0.10.2] - 2026-07-15

### 修复
- **[subscription-protocols]**: 修复离线节点仍进入用户节点分发和客户端自动选择候选的问题；标准分发入口现在统一排除 `STATUS_OFFLINE`，保留两种在线状态，并在节点恢复心跳后自动重新加入，同时补充真实订阅与 ETag 回归测试 — by hlm123
  - 方案: [202607150043_fix-offline-node-distribution](archive/2026-07/202607150043_fix-offline-node-distribution/)

## [0.10.1] - 2026-07-12

### 快速修改
- **[admin-frontend / coupons]**: 修正优惠券比例语义文案——后端 `value` 是减免百分比，不是中文“几折”；编辑页说明、列表展示与校验同步改为「减免 X% / 实付 Y%」，避免把 85 填成“85 折”导致超低价单 — by hlm123
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/utils/coupons.ts, admin-frontend/src/views/subscriptions/CouponEditorDialog.vue, admin-frontend/src/views/subscriptions/CouponsView.vue

## [0.10.0] - 2026-07-10

### 新功能
- **[invite-visibility]**: 完善邀请可见性——用户端可查看自己邀请到的用户邮箱；管理端可查看用户生成的邀请链接、被邀请用户邮箱与邀请订单摘要，并支持跳转到完整筛选列表 — by hlm123
  - 方案: [202607100107_invite-visibility](plan/202607100107_invite-visibility/)
  - 决策: invite-visibility#D001(增量 API + 复用现有列表跳转)
  - 文件: app/Http/Controllers/V1/User/InviteController.php, app/Http/Controllers/V2/Admin/UserController.php, app/Http/Routes/V1/UserRoute.php, app/Http/Routes/V2/AdminRoute.php, admin-frontend/src/views/users/*, admin-frontend/src/views/subscriptions/OrdersView.vue, E:/code/vue/vue-xboard-theme-micah/src/views/finance/invite.vue, tests/Unit/Admin/InviteVisibilityTest.php

## [0.9.9] - 2026-07-09

### 快速修改
- **[node-gfw-check / node-auto-online]**: 修复墙检测上报 `normal` 时强制 `show=true`，把已开启自动上线但仍离线的节点重新显示的问题；恢复路径改为只解除 `gfw_auto_hidden`，自动上线节点最终显隐交由 `ServerAutoOnlineService` 按运行状态判定，并同步修正历史子节点 hold 清理逻辑 — by hlm123
  - 类型: 快速修改（无方案包）
  - 文件: app/Services/ServerGfwCheckService.php:373-430, app/Services/ServerParentVisibilityService.php:22-50, tests/Unit/ServerGfwCheckServiceTest.php:143-200

## [0.9.8] - 2026-06-25

### 快速修改
- **[admin-frontend]**: 修复节点列表开启自动上线后仍保留旧显隐状态的问题；自动上线切换成功后会重新加载节点数据，使用后端 `ServerAutoOnlineService` 同步后的真实 `show` 值，并补充离线节点开启自动上线应立即隐藏的管理端接口回归测试 — by hlm123
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/views/nodes/NodesView.vue:717-736, tests/Unit/Admin/ManageControllerGetNodesTest.php:295-314

## [0.9.7] - 2026-06-24

### 性能优化
- **[admin-getnodes-performance]**: 节点管理列表 `GET /server/manage/getNodes` 性能优化，消除权限组和父节点的 N+1 查询，批量预取 `ServerGroup` 和父 `Server` 并构建内存查找表替代循环内查询；`ServerTrafficLimitService::buildSnapshotsForServers()` 按 traffic limit scope 缓存 `currentCycleUsed()` 聚合结果，避免同 scope 内服务器重复执行 `v2_stat_server` 账期聚合查询 — by hlm123
  - 方案: [202606241411_optimize-getnodes-performance](plan/202606241411_optimize-getnodes-performance/)
  - 决策: optimize-getnodes-performance#D001(优先批量化装饰而非整接口缓存)

## [0.9.6] - 2026-06-24

### 修复
- **[node-auto-online]**: 修复 `02bf268` 将自动上线写入 `show` 改为仅看自身心跳后，只由父入口上报运行缓存的转发子节点会被定时同步误隐藏的问题；`ServerAutoOnlineService` 重新使用 `available_status` 作为有效运行状态来源，保留当前节点优先、父运行缓存兜底，同时不恢复父节点对子节点的批量显隐联动 — by hlm123
  - 方案: [202606240054_fix-auto-online-forward-child-runtime](archive/2026-06/202606240054_fix-auto-online-forward-child-runtime/)
  - 决策: fix-auto-online-forward-child-runtime#D001(自动上线使用有效运行状态而非仅自身心跳)

## [0.9.5] - 2026-06-24

### 快速修改
- **[admin-frontend]**: 节点编辑弹窗的父级节点选择改为可搜索下拉，支持按节点名称或 `#ID` 模糊筛选候选父节点 — by hlm123
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/views/nodes/NodeEditorDialog.vue:302-314

## [0.9.4] - 2026-06-14

### 修复
- **[node-auto-online]**: 修复子节点运行缓存回退父节点后，自动上线会把自身已离线的转发子节点继续保持显示的问题；管理端展示态 `available_status`、在线用户和 metrics 仍可回退父缓存，但 `ServerAutoOnlineService` 写入 `show` 时只使用当前节点自身心跳判定 — by hlm123
  - 方案: [202606141635_fix-auto-online-child-offline](archive/2026-06/202606141635_fix-auto-online-child-offline/)
  - 决策: fix-auto-online-child-offline#D001(分离展示态缓存回退与自动上线自身心跳判定)

## [0.9.3] - 2026-06-13

### 修复
- **[node-auto-online]**: 修复上次独立转发子节点状态改动导致所有只依赖父入口运行缓存的子节点显示离线的问题；子节点运行状态现在优先读取自身缓存，缺失或过期时回退父节点运行缓存，同时父节点 `show`、墙检测 blocked 和流量限额状态仍不批量改写子节点 — by hlm123
  - 方案: [202606130205_child-runtime-cache-fallback](archive/2026-06/202606130205_child-runtime-cache-fallback/)
  - 决策: child-runtime-cache-fallback#D001(运行时缓存子节点优先、父节点兜底)

## [0.9.2] - 2026-06-12

### 新增
- **[local-php-runtime]**: 安装 Windows 本机 PHP 8.2.31 NTS x64 到 `E:\php`，启用 Laravel/Composer 基础验证所需扩展并安装 Composer 2.10.1 与 Redis 扩展；用户级 PATH 已包含 `E:\php`，同时记录 Windows 原生缺少 `ext-pcntl` / `ext-posix` 的 Horizon/Octane 验证边界 — by hlm123
  - 方案: [202606121621_php-environment-install](archive/2026-06/202606121621_php-environment-install/)
  - 决策: php-environment-install#D001(采用 PHP 8.2 NTS x64 匹配项目 Docker 运行时)

## [0.9.1] - 2026-06-12

### 修复
- **[node-auto-online]**: 修复父节点直连不可用时会通过自动在线、运行状态缓存、墙检测或流量限额链路误影响转发入口子节点的问题；父节点状态现在只改写父节点自身，子节点按自己的运行缓存、`show` 和 `enabled` 独立控制，mi-node 机器模式继续按 `enabled=true` 发现节点 — by hlm123
  - 方案: [202606121616_forward-child-node-independent-visibility](archive/2026-06/202606121616_forward-child-node-independent-visibility/)
  - 决策: forward-child-node-independent-visibility#D001(取消父节点对子节点的自动显隐联动)

## [0.9.0] - 2026-06-02

### 新增
- **[queue-mail]**: 新增全局邮箱禁发机制；邮件发送前会检查 `v2_mail_suppressions`，命中后不再真实发送并写入跳过日志，同步 SMTP 永久失败和 `MAILER-DAEMON` 退信正文中的 `550 Mailbox not found` / `550 Mail is rejected by recipients` 等原因会自动归一化邮箱并写入禁发表，避免后续通知继续发送给无效或拒收邮箱 — by yinjianm
  - 方案: [202606021547_mail-bounce-suppression](archive/2026-06/202606021547_mail-bounce-suppression/)
  - 决策: mail-bounce-suppression#D001(使用全局邮箱禁发表作为投递禁发事实源)

## [0.8.3] - 2026-05-26

### 快速修改
- **[admin-frontend]**: 节点编辑的 Mieru `Traffic Pattern` 字段新增一键随机生成 Base64 能力，点击后生成 7 字节随机值并写入原字段，同时保留自定义输入能力 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/views/nodes/NodeEditorProtocolSection.vue:39-430, .helloagents/modules/admin-frontend.md:49

## [0.8.2] - 2026-05-22

### 修复
- **[admin-frontend]**: 审查修复工单工作台“分配订单”在工单弹窗内打开时的层级和套餐加载时序问题；订单分配抽屉现在挂载至 body，套餐列表加载中的重复触发会等待同一个请求完成，避免打开空套餐抽屉 — by yinjianm
  - 方案: [202605221930_code-review-admin-ticket-user-actions](archive/2026-05/202605221930_code-review-admin-ticket-user-actions/)
  - 决策: code-review-admin-ticket-user-actions#D001(分配订单抽屉使用 body 挂载并等待套餐加载)

## [0.8.1] - 2026-05-22

### 新增
- **[admin-frontend]**: 工单工作台新增当前用户“用户操作”菜单，复用用户管理行级动作，支持复制订阅 URL、重置 UUID 及订阅 URL、分配订单、分配流量、查看 TA 的订单 / 邀请 / 流量记录、重置流量、封禁或恢复用户，并可带返回上下文跳到用户管理后回到原工单聊天页 — by yinjianm
  - 方案: [202605221908_admin-ticket-user-actions](archive/2026-05/202605221908_admin-ticket-user-actions/)
  - 决策: admin-ticket-user-actions#D001(用户行级动作抽为共享 composable)

## [0.8.0] - 2026-05-21

### 新增
- **[node-auto-online]**: 自动上线新增节点级“重连冷却”选项；开启后节点 1 小时内在线 / 离线切换超过 10 次会自动隐藏 6 小时，冷却期内自动上线不会重新发布该节点，关闭自动上线或重连冷却时会清理已有冷却缓存 — by yinjianm
  - 方案: [202605211535_node-reconnect-cooldown](archive/2026-05/202605211535_node-reconnect-cooldown/)
  - 决策: node-reconnect-cooldown#D001(冷却状态使用 Redis 短期缓存)

## [0.7.9] - 2026-05-18

### 新增
- **[admin-frontend]**: 节点管理页业务列新增三态字段排序，支持节点 ID、显隐、墙检测、自动上线、节点、地址、在线人数、倍率和权限组按“置顶 / 置底 / 默认”循环切换；默认态继续保留后端 `sort` 顺序，并抽出 `NodeSortableHeader` 复用表头交互 — by yinjianm
  - 方案: [202605181800_node-field-sort](archive/2026-05/202605181800_node-field-sort/)
  - 决策: node-field-sort#D001(使用前端本地三态排序)

## [0.7.8] - 2026-05-15

### 修复
- **[admin-frontend]**: 审查修复优惠券有效期仍可能漂移到异常年份的问题；Element Plus 时间选择器仅对 `value-format="x"` 做时间戳特殊处理，现已把表单日期范围统一为毫秒级数字，提交 `coupon/generate` / `coupon/update` 前再转换为后端需要的秒级 Unix 时间戳 — by yinjianm
  - 方案: [202605151647_code-review-coupon-date-format](archive/2026-05/202605151647_code-review-coupon-date-format/)
  - 文件: admin-frontend/src/utils/coupons.ts:88-191, admin-frontend/src/views/subscriptions/CouponEditorDialog.vue:203-209, public/assets/admin (构建产物刷新)

## [0.7.7] - 2026-05-15

### 快速修改
- **[ci-workflows]**: 修复管理端前端 Docker 发布可能因 build-push-action 构建记录、摘要上传或旧 BuildKit/GHA 缓存接口异常而失败的问题；前后端 Docker workflow 升级 Docker 官方 actions 主版本，Buildx 改用最新稳定版本，关闭构建记录和摘要上传，后端 workflow 额外忽略 `public/assets/admin/**` 并允许 GHA 缓存导出失败不影响镜像发布 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: .github/workflows/admin-frontend-docker-publish.yml:15-79, .github/workflows/docker-publish.yml:5-87, .helloagents/modules/ci-workflows.md:13-19

## [0.7.6] - 2026-05-15

### 快速修改
- **[admin-frontend]**: 修复优惠券新增弹窗默认有效期显示成 1784/1782 等异常年份的问题，新增优惠券默认有效期改为当前时间起 30 天，并补充保存前秒级 Unix 时间戳校验 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/utils/coupons.ts:15-174, admin-frontend/src/views/subscriptions/CouponEditorDialog.vue:202-211, public/assets/admin (构建产物刷新)

## [0.7.5] - 2026-05-15

### 快速修改
- **[admin-frontend]**: 修复优惠券新增/编辑弹窗状态串联和有效期错乱的问题；日期选择器改为 Date 对象绑定并由提交序列化统一转换为秒级 Unix 时间戳，新增弹窗会清理旧 `id`，避免新建被当成修改，同时拦截 1970 前、2038 后和结束早于开始的时间，并保留空使用次数为“不限制” — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/utils/coupons.ts:30-183, admin-frontend/src/utils/coupons.ts:270-279, admin-frontend/src/views/subscriptions/CouponEditorDialog.vue:11-209, public/assets/admin (构建产物刷新)

## [0.7.4] - 2026-05-09

### 修复
- **[deploy]**: 修复用户前端容器长驻 nginx 可能持有 Docker 内部旧上游 IP，导致 `/api/v1/*` 批量 502 的部署模板问题；用户端和管理端前端现在拆分后端上游变量并默认通过 `host.docker.internal:7001` 访问宿主机后端端口，同时新增 `USER_PORT` 区分用户端 `7003` 与管理端 `7002` — by yinjianm
  - 方案: [202605091640_fix-user-frontend-api-upstream](archive/2026-05/202605091640_fix-user-frontend-api-upstream/)
  - 决策: fix-user-frontend-api-upstream#D001(用户前端默认后端上游改为 host-gateway)

## [0.7.3] - 2026-05-09

### 修复
- **[user-temporary-traffic]**: 修复流量重置路径未在事务内锁定刷新用户的问题；重置现在基于数据库最新用户状态扣除 `temporary_transfer_enable`，避免管理员分配临时流量与套餐重置并发时被旧模型覆盖 — by yinjianm
  - 方案: [202605090034_code-review-temporary-traffic-reset-lock](archive/2026-05/202605090034_code-review-temporary-traffic-reset-lock/)
  - 决策: code-review-temporary-traffic-reset-lock#D001(重置事务内重新锁定用户行)

### 快速修改
- **[admin-frontend]**: 工单工作台新增“分配流量”入口，复用用户管理的一次性临时流量弹窗与 `user/assignTemporaryTraffic` 接口，分配成功后刷新当前工单详情 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/views/tickets/TicketWorkspaceDialog.vue:1-348, admin-frontend/src/views/users/UserTemporaryTrafficDialog.vue:46-53

## [0.7.2] - 2026-05-09

### 新增
- **[user-temporary-traffic]**: 新增管理员一次性临时流量分配能力；用户管理可给用户当前周期追加流量，后端用 `temporary_transfer_enable` 记录临时额度并同步增加 `transfer_enable`，套餐重置、升级、新购、一次性套餐购买和套餐强制同步都会清空临时额度，确保临时流量不进入新套餐或新周期 — by yinjianm
  - 方案: [202605082348_admin-temporary-user-traffic](archive/2026-05/202605082348_admin-temporary-user-traffic/)
  - 决策: admin-temporary-user-traffic#D001(临时流量独立字段并物化到当前总额度)

## [0.7.1] - 2026-05-09

### 修复
- **[admin-frontend]**: 修复工单工作台内联用户编辑和订单详情嵌套弹层的 body 挂载与关闭状态残留问题，用户编辑抽屉和订单详情抽屉可在工单弹窗内稳定打开，关闭订单列表后不再恢复旧详情抽屉 — by yinjianm
  - 方案: [202605090014_code-review-ticket-inline-dialog-state](archive/2026-05/202605090014_code-review-ticket-inline-dialog-state/)

## [0.7.0] - 2026-05-08

### 新增
- **[admin-frontend]**: 工单工作台新增内联“编辑用户”和“用户订单”入口；管理员可在当前工单会话内编辑用户资料、查看该用户订单列表并打开订单详情，订单详情继续复用现有标记已支付、取消订单和佣金状态维护动作 — by yinjianm
  - 方案: [202605082344_ticket-inline-user-orders](archive/2026-05/202605082344_ticket-inline-user-orders/)
  - 决策: ticket-inline-user-orders#D001(工单工作台采用内联弹窗复用现有业务组件)
- **[order-payment]**: 新增后台批量同意邀请佣金能力；订单页可勾选多笔订单后批量确认，后端在事务内只把真实待确认佣金订单更新为发放中，已发放、无效、无佣金或未完成订单自动跳过并返回统计 — by yinjianm
  - 方案: [202605082347_batch-approve-invite-commission](archive/2026-05/202605082347_batch-approve-invite-commission/)
  - 决策: batch-approve-invite-commission#D001(批量确认必须由后端统一筛选)

## [0.6.26] - 2026-05-07

### 修复
- **[admin-frontend]**: 修复订阅地址复制失败后无地址可手动复制的问题，并为工单外跳到用户页/订单页补齐“返回工单聊天”入口，返回后会自动打开原工单会话 — by yinjianm
  - 方案: [202605070140_admin-frontend-ticket-return-manual-subscribe-copy](archive/2026-05/202605070140_admin-frontend-ticket-return-manual-subscribe-copy/)
  - 决策: admin-frontend-ticket-return-manual-subscribe-copy#D001(使用 query 传递工单返回上下文)

## [0.6.25] - 2026-05-05

### 快速修改
- **[admin-frontend]**: 用户管理列表新增注册时间列，复用现有时间格式化逻辑展示 `created_at` — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/views/users/UsersView.vue:263-265

## [0.6.24] - 2026-05-01

### 新增
- **[admin-frontend]**: 为工单工作台对话页新增“查看用户 / 用户订单”跳转入口；当前工单用户可直接进入用户管理并按 `user_id` 精准筛选，或进入订单管理查看该用户订单 — by yinjianm
  - 方案: [202605011828_admin-ticket-user-order-links](archive/2026-05/202605011828_admin-ticket-user-order-links/)
  - 决策: admin-ticket-user-order-links#D001(使用路由 query 承载跨页面用户作用域)

## [0.6.23] - 2026-04-29

### 新增
- **[user-frontend-access]**: 新增用户前端访问开关；后台站点设置可切换 `frontend_enable`，关闭后仅用户首页 `/` 返回空 404，不渲染站点标题或用户主题内容，订阅/API、节点 API 与管理后台保持原有访问边界 — by yinjianm
  - 方案: [202604291559_user-frontend-access-toggle](archive/2026-04/202604291559_user-frontend-access-toggle/)
  - 决策: user-frontend-access-toggle#D001(使用路由级中间件控制用户入口)

## [0.6.22] - 2026-04-29

### 修复
- **[node-traffic-limit]**: 修复父节点自动下线后子节点仍可能保持上线的问题；新增 `parent_auto_hidden` 标记和父节点显隐联动服务，自动上线离线、流量限额 suspended 会隐藏当时仍显示的直接子节点，自动恢复或限额重置后只恢复这批由联动逻辑隐藏的子节点，手动隐藏的子节点不被误上线 — by yinjianm
  - 方案: [202604290153_parent-node-auto-visibility](archive/2026-04/202604290153_parent-node-auto-visibility/)
  - 决策: parent-node-auto-visibility#D001(使用独立父级自动隐藏标记)

## [0.6.21] - 2026-04-29

### 修复
- **[node-traffic-limit]**: 修正节点管理月额度使用量口径；同 `machine_id` 或同 host 节点现在共享当前账期用量，`server/manage/getNodes` 返回 `traffic_limit_snapshot`，mi-node 下发的 `traffic_limit.current_used` 也改为共享账期统计，管理端优先显示快照并保留旧 metrics / `u+d` 回退 — by yinjianm
  - 方案: [202604290132_shared-node-traffic-limit](archive/2026-04/202604290132_shared-node-traffic-limit/)
  - 决策: shared-node-traffic-limit#D001(共享范围优先 machine_id，兜底 host)

## [0.6.20] - 2026-04-29

### 新增
- **[admin-frontend]**: 节点流量详情卡新增“昨日”统计；`server/manage/getNodes` 现在返回 `traffic_stats.today/yesterday/month/total`，今日、昨日和本月均使用半开时间窗口聚合，便于对比“今日下行多、本月上行多”的流量分布来源 — by yinjianm
  - 方案: [202604290123_node-traffic-yesterday-stats](archive/2026-04/202604290123_node-traffic-yesterday-stats/)
  - 决策: node-traffic-yesterday-stats#D001(保持 u/d 语义并新增后端 yesterday 字段)

## [0.6.19] - 2026-04-29

### 快速修改
- **[node-traffic-limit]**: 修复节点提高月流量额度后管理端仍显示“已限额”的问题；保存配置、缓存 metrics 回写和节点下发配置现在都会按当前已用流量与新额度重新计算 suspended 状态，旧额度产生的 stale metrics 不会再把节点重新标记为限额下线 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: app/Services/ServerTrafficLimitService.php:16-320, app/Services/ServerService.php:247-252, tests/Unit/ServerTrafficLimitServiceTest.php:60-148, E:/code/go/mi-node/internal/trafficlimit/manager_test.go:120-157

## [0.6.18] - 2026-04-28

### 新增
- **[node-traffic-limit]**: 新增节点月流量限额强制下线能力；Xboard 可为单节点配置月额度、重置日、重置时间和时区，下发 `traffic_limit` 给 mi-node，并在手动/定时重置和 metrics 回传时同步限额状态；管理端节点编辑与流量浮层同步展示限额配置、用量、状态和下次重置 — by yinjianm
  - 方案: [202604281921_node-traffic-limit-enforcement](archive/2026-04/202604281921_node-traffic-limit-enforcement/)
  - 决策: node-traffic-limit-enforcement#D001(由 mi-node 本地强制节点下线), node-traffic-limit-enforcement#D002(复用 `transfer_enable` 作为节点月额度)

## [0.6.17] - 2026-04-28

### 快速修改
- **[ci-workflows]**: 修复后端 Docker 构建在 `composer dump-autoload` 阶段因旧锁文件中的 `laravel/reverb` provider 自动发现而失败的问题；项目未启用 Reverb，Composer package discovery 现在会跳过 `laravel/reverb` — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: composer.json:53-60

## [0.6.16] - 2026-04-28

### 快速修改
- **[ci-workflows]**: 优化后端 Docker 构建缓存命中；`composer.lock` 现在进入镜像构建上下文，Composer 依赖安装提前到源码复制前并使用 BuildKit 缓存挂载，构建期不再重复执行全量 `chown/chmod` — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: Dockerfile:1-44, .dockerignore:18-22

## [0.6.15] - 2026-04-28

### 快速修改
- **[admin-frontend]**: 修正节点 hover 流量详情的累计统计口径，今日、本月、累计现在全部从 `v2_stat_server` 按节点聚合，避免节点当前累计字段被重置后出现“本月大于累计”的展示错误 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: app/Http/Controllers/V2/Admin/Server/ManageController.php:34-66, .helloagents/modules/admin-frontend.md:49

## [0.6.14] - 2026-04-28

### 修复
- **[admin-frontend]**: 修复复制节点后在自动上线开启状态下不会立即显示的问题；自动上线同步现在可针对单节点执行，管理端保存 / 开启自动上线、REST 心跳和 WebSocket 状态上报都会立即按在线与墙状态同步 `show`，`sync:server-auto-online` 继续作为定时兜底 — by yinjianm
  - 方案: [202604281632_admin-frontend-node-auto-online-immediate-sync](archive/2026-04/202604281632_admin-frontend-node-auto-online-immediate-sync/)

## [0.6.13] - 2026-04-28

### 新增
- **[admin-frontend]**: 为节点管理页补齐节点名称 hover 流量详情；`server/manage/getNodes` 现在返回节点级 `traffic_stats.today/month/total`，前端展示今日、本月、累计的上行、下行和合计流量 — by yinjianm
  - 方案: [202604281625_admin-frontend-node-traffic-hover](archive/2026-04/202604281625_admin-frontend-node-traffic-hover/)
  - 决策: admin-frontend-node-traffic-hover#D001(在 getNodes 聚合节点流量而不是 hover 拉取)

## [0.6.12] - 2026-04-28

### 快速修改
- **[admin-frontend]**: 为节点管理页搜索过滤增加显隐条件，可按全部、显示中、已隐藏筛选节点，并同步重置与分页刷新逻辑 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/utils/nodes.ts, admin-frontend/src/views/nodes/NodesView.vue

## [0.6.11] - 2026-04-28

### 快速修改
- **[ci-workflows]**: 优化管理端前端 Docker 发布耗时，默认只构建 `linux/amd64`，移除 QEMU/ARM64 跨架构构建，并将 BuildKit GHA 缓存导出收敛为 `mode=min` — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: .github/workflows/admin-frontend-docker-publish.yml:34-82, .helloagents/modules/ci-workflows.md:14-15

## [0.6.10] - 2026-04-28

### 修复
- **[node-gfw-check]**: 修复 `parent_id=0` 的父节点在管理端显示已开启墙检测托管、但不会被自动墙检任务入队而长期显示“未检测”的问题；自动墙检现在同时兼容 `parent_id IS NULL` 与 `parent_id=0`，并把未明确关闭的 `gfw_check_enabled` 视为开启，管理端自动墙检统计也改为只统计父节点 — by yinjianm
  - 方案: [202604281441_fix-admin-node-gfw-null-enabled](archive/2026-04/202604281441_fix-admin-node-gfw-null-enabled/)
  - 决策: fix-admin-node-gfw-null-enabled#D001(自动墙检查询对齐项目父节点与启用语义)

## [0.6.9] - 2026-04-28

### 修复
- **[ci-workflows]**: 修复仅修改 `admin-frontend/**` 且附带 `.helloagents/**` 知识库记录时仍误触发后端 Docker 发布的问题；后端 workflow 现在会忽略 `.helloagents/**`，但混有后端相关文件时仍会正常运行 — by yinjianm
  - 方案: [202604281432_ci-ignore-helloagents-for-backend-docker](archive/2026-04/202604281432_ci-ignore-helloagents-for-backend-docker/)
  - 决策: ci-ignore-helloagents-for-backend-docker#D001(后端 Docker workflow 忽略 HelloAGENTS 知识库路径)

## [0.6.8] - 2026-04-28

### 快速修改
- **[admin-frontend]**: 精简节点管理页批量操作与工作台说明文案，并在表格底部新增基于 `sync:server-gfw-checks` 30 分钟调度节奏估算的下次自动墙检倒计时提示 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/views/nodes/NodesView.vue

## [0.6.7] - 2026-04-28

### 快速修改
- **[deploy]**: 调整 `deploy/xboard-server` 更新脚本，改为拉取镜像后通过一次性 `web` 容器执行 `php artisan xboard:update`，再重新 `up -d` 拉起服务；README 同步更新后续升级命令 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: deploy/xboard-server/scripts/update.sh, deploy/xboard-server/README.md

## [0.6.6] - 2026-04-28

### 新增
- **[deploy]**: 新增 `deploy/xboard-server` 可复用服务器部署模板，基于生产 compose 拓扑补齐 `scheduler` 服务，并提供 `.env.example`、初始化/部署/更新/状态检查脚本和部署说明 — by yinjianm
  - 方案: [202604281303_xboard-reusable-server-deploy](archive/2026-04/202604281303_xboard-reusable-server-deploy/)
  - 决策: xboard-reusable-server-deploy#D001(使用独立 scheduler 服务驱动 Laravel Scheduler), xboard-reusable-server-deploy#D002(默认不把 MySQL 纳入一键模板)

## [0.6.5] - 2026-04-28

### 修复
- **[queue-mail]**: 修复 `SendEmailJob` 10 秒超时导致 `send_email` 队列邮件作业批量失败的问题；邮件 job 现在使用 60 秒超时、明确 backoff、timeout 失败直接 fail，并把邮件发送错误交给队列异常机制处理。同时新增 `MAIL_TIMEOUT` / `QUEUE_RETRY_AFTER` 配置、刷新 Horizon 长驻 worker 的运行时 mailer 配置，并对 `MailLog.config` 中的敏感字段脱敏 — by yinjianm
  - 方案: [202604281258_fix-send-email-job-timeout](archive/2026-04/202604281258_fix-send-email-job-timeout/)
  - 决策: fix-send-email-job-timeout#D001(保留队列结构并修复 job 与 mail transport 超时)

## [0.6.4] - 2026-04-28

### 修复
- **[node-gfw-check]**: 修复墙检测任务卡在 `pending/checking` 后会长期占用 active 状态的问题；超过 5 分钟未被节点端领取或未上报的任务会标记为检测失败，管理端区分展示“等待节点领取”和“检测中”，并在开启父节点墙检测托管时立即发起一次检测。同时补齐 Docker/supervisor 的 `schedule:work` 进程和 compose scheduler 样例，确保自动墙检测调度会持续运行；修正 mi-node 的 ping 成功判定，避免正常可达但平均延迟解析不到时被误判为超时 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: app/Services/ServerGfwCheckService.php, app/Console/Commands/SyncServerGfwChecks.php, admin-frontend/src/utils/nodes.ts, admin-frontend/src/views/nodes/NodesView.vue, .docker/supervisor/supervisord.conf, .docker/entrypoint.sh, Dockerfile, compose.sample.yaml, E:/code/go/mi-node/internal/gfwcheck/gfwcheck.go

## [0.6.3] - 2026-04-28

### 新增
- **[node-gfw-check]**: 为节点墙状态检测打通自动检测与自动显隐；`sync:server-gfw-checks` 会自动为开启托管的父节点创建检测任务，`blocked` 时自动隐藏节点并阻止自动上线重新发布，`normal` 时只恢复由墙检测自动隐藏的节点；管理端节点页新增刷新数据、墙检测托管开关和批量设置入口 — by yinjianm
  - 方案: [202604280024_node-gfw-auto-check-and-online](archive/2026-04/202604280024_node-gfw-auto-check-and-online/)
  - 决策: node-gfw-auto-check-and-online#D001(使用自动隐藏标记隔离管理员手动显隐), node-gfw-auto-check-and-online#D002(自动上线服务必须把 blocked 作为显示否决)

## [0.6.2] - 2026-04-27

### 新增
- **[admin-frontend]**: 为节点管理新增可控“自动上线”能力；节点可单独或批量开启后台托管，`sync:server-auto-online` 会按在线状态自动同步前台显示，在线 / 待同步时显示，离线时隐藏，未开启自动上线的节点继续保持手动显隐控制 — by yinjianm
  - 方案: [202604272338_admin-frontend-node-auto-online](archive/2026-04/202604272338_admin-frontend-node-auto-online/)
  - 决策: admin-frontend-node-auto-online#D001(自动上线使用独立字段与独立同步服务)

## [0.6.1] - 2026-04-27

### 快速修改
- **[admin-frontend]**: 修复独立 admin 前端容器内 `/upload/rest/upload` 返回 404 的问题；`Caddyfile` 现在会把 `/upload/*` 去掉 `/upload` 前缀后反向代理到 `XBOARD_UPLOAD_UPSTREAM`，默认对齐开发环境的图片上传服务 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/Caddyfile:1-28

## [0.6.0] - 2026-04-27

### 新增
- **[node-gfw-check]**: 新增节点墙状态检测闭环，管理端可对父节点发起检测并在节点列表展示、搜索和筛选正常 / 疑似被墙 / 部分异常 / 检测失败 / 未检测状态；子节点不单独检测并继承父节点状态，mi-node 支持 `gfw.check` WS 触发、REST 兜底领取和三网 ping 结果上报 — by yinjianm
  - 方案: [202604272325_node-gfw-check](archive/2026-04/202604272325_node-gfw-check/)
  - 决策: node-gfw-check#D001(使用 WS 触发 + REST 兜底), node-gfw-check#D002(子节点继承父节点墙状态)

## [0.5.19] - 2026-04-27

### 新增
- **[admin-frontend]**: 为工单工作台回复区补齐图片拖拽上传与剪贴板粘贴上传，统一复用现有图片上传接口和 Markdown 图片插入逻辑，并将超大工单工作台组件拆分出上传 composable 与独立 SCSS 样式文件 — by yinjianm
  - 方案: [202604272310_ticket-chat-image-dnd-paste-upload](archive/2026-04/202604272310_ticket-chat-image-dnd-paste-upload/)
  - 决策: ticket-chat-image-dnd-paste-upload#D001(统一图片入口到现有 Markdown 上传链路)

## [0.5.18] - 2026-04-27

### 快速修改
- **[admin-frontend]**: 调整节点管理状态筛选口径，“在线节点”现在同时包含显式在线与待同步节点，顶部在线节点统计同步采用相同口径；“离线节点”仍只匹配显式离线节点 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/utils/nodes.ts:12-176

## [0.5.17] - 2026-04-25

### 修复
- **[admin-frontend]**: 修复节点编辑 / 批量修改保存权限组后订阅侧无法命中节点的问题；前端提交 `group_ids / route_ids` 时统一序列化为字符串 ID，后端 `whereGroupId` 同时兼容历史字符串与数字 JSON 值，并补齐 TUIC V5/V4、ALPN 选项与 AnyTLS 完整默认 Padding Scheme — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/utils/nodeEditorMapper.ts, admin-frontend/src/utils/nodeEditorOptions.ts, admin-frontend/src/views/nodes/NodeEditorProtocolSection.vue, app/Models/Server.php

## [0.5.16] - 2026-04-25

### 新增
- **[admin-frontend]**: 为用户管理高级筛选新增“活跃状态”条件，支持按“活跃 / 非活跃”筛选；后端 `user/fetch` 现可识别 `activity_status` 复合规则，并按“任意订阅 + 流量未用完 + 最后在线时间在半年内”为活跃标准返回结果 — by yinjianm
  - 方案: [202604250018_admin-frontend-user-activity-status-filter](archive/2026-04/202604250018_admin-frontend-user-activity-status-filter/)
  - 决策: admin-frontend-user-activity-status-filter#D001(活跃判断入口固定在高级筛选弹窗), admin-frontend-user-activity-status-filter#D002(复合活跃规则统一由后端 activity_status 承接), admin-frontend-user-activity-status-filter#D003(全部状态继续由无条件表达)

## [0.5.15] - 2026-04-25

### 新增
- **[admin-frontend]**: 为节点管理工作台补齐“在线节点 / 离线节点”状态筛选，并新增针对已勾选节点的批量删除入口，接通真实 `server/manage/batchDelete` 后端链路；其中“离线节点”按本轮确认只筛显式离线状态，不包含待同步 / 已停用节点 — by yinjianm
  - 方案: [202604250015_admin-frontend-node-status-filter-batch-delete](plan/202604250015_admin-frontend-node-status-filter-batch-delete/)
  - 决策: admin-frontend-node-status-filter-batch-delete#D001(离线筛选仅匹配显式 offline 状态), admin-frontend-node-status-filter-batch-delete#D002(批量删除复用现有勾选工作流)

## [0.5.14] - 2026-04-25

### 修复
- **[order-payment]**: 补齐订单支付成功快照保存链路；现在会在支付成功后保存支付渠道、支付方法、实际支付金额与支付 IP，并在后台订单详情中集中展示平台订单号 / 商户订单号 / 支付快照信息 — by yinjianm
  - 方案: [202604250002_order-payment-snapshot](archive/2026-04/202604250002_order-payment-snapshot/)
  - 决策: order-payment-snapshot#D001(支付快照优先展示真实快照并回退当前支付配置), order-payment-snapshot#D002(实际支付金额统一按“分”存储)

## [0.5.13] - 2026-04-25

### 修复
- **[admin-frontend]**: 修复前后台已关闭工单无法再次回复的问题；现在用户与管理员再次回复 closed ticket 时都会自动重新开启工单，管理端工单工作台也补上“发送并重开”交互提示 — by yinjianm
  - 方案: [202604250006_ticket-closed-reply-reopen](plan/202604250006_ticket-closed-reply-reopen/)
  - 决策: ticket-closed-reply-reopen#D001(自动重开语义统一下沉到 TicketService::reply), ticket-closed-reply-reopen#D002(用户端优先通过后端语义修复打通), ticket-closed-reply-reopen#D003(管理端仅修复交互门禁)

## [0.5.12] - 2026-04-25

### 新增
- **[admin-frontend]**: 为仪表盘顶部指标卡补齐快捷入口增强；“待处理工单 / 待处理佣金 / 总用户”现在可直接进入对应工作台，其中工单页与订单页还会自动识别 dashboard 来源并落在目标视图 — by yinjianm
  - 方案: [202604250002_admin-frontend-dashboard-shortcuts](plan/202604250002_admin-frontend-dashboard-shortcuts/)
  - 决策: admin-frontend-dashboard-shortcuts#D001(仅开放已有明确承接页的指标卡快捷入口), admin-frontend-dashboard-shortcuts#D002(用路由查询同步 dashboard 入口上下文)

## [0.5.11] - 2026-04-24

### 快速修改
- **[admin-frontend]**: 修复节点管理页多选框点击后立即被程序化同步清空的问题；现在仅在分页切换时回填勾选状态，并在回填期间忽略内部 `selection-change` 事件，节点多选可正常选中与跨页恢复 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/views/nodes/NodesView.vue:67,179-197,240-243,412-417

## [0.5.10] - 2026-04-24

### 快速修改
- **[ci-workflows]**: 将后端镜像发布工作流显式命名为 `Backend Docker Build and Publish`，并对 `admin-frontend/**` 及其独立 workflow 启用 `paths-ignore`；现在仅修改 `admin-frontend` 源码时只触发前端镜像发布，不再误触发后端镜像发布 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: .github/workflows/docker-publish.yml:1-76

## [0.5.9] - 2026-04-24

### 新增
- **[admin-frontend]**: 为节点管理工作台补齐本地分页、父/子节点筛选、单节点置顶与仅对已勾选节点生效的批量修改，支持统一更新 `host / group_ids / rate`，并接通真实 `server/manage/batchUpdate` 后端链路 — by yinjianm
  - 方案: [202604242245_admin-frontend-node-pagination-batch-edit](archive/2026-04/202604242245_admin-frontend-node-pagination-batch-edit/)
  - 决策: admin-frontend-node-pagination-batch-edit#D001(节点分页采用前端本地分页), admin-frontend-node-pagination-batch-edit#D002(批量修改范围固定为已勾选节点), admin-frontend-node-pagination-batch-edit#D003(置顶节点复用 server/manage/sort)

### 快速修改
- **[admin-frontend]**: 为独立 `xboard-admin-frontend` 容器补齐 `/api` 反向代理到后端 `web` 服务的链路，并在 compose 分支 `admin` 服务中显式声明 `XBOARD_BACKEND_UPSTREAM=http://web:7001`；同时把镜像名对齐到当前 fork `ghcr.io/micah123321/*` — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/Caddyfile:1-17, E:/code/php/Xboard-new-compose/compose.yaml:1-26

## [0.5.8] - 2026-04-24

### 新增
- **[admin-frontend]**: 为 `admin-frontend` 新增独立 Docker 镜像与 GHCR 自动发布链路，支持通过 `ADMIN_BUILD_OUT_DIR` 切换到容器专用 `dist` 输出，并在 `compose` 分支新增独立 `admin` 服务拉取 `ghcr.io/cedar2025/xboard-admin-frontend:new` 暴露运行 — by yinjianm
  - 方案: [202604242250_admin-frontend-ghcr-compose](plans/202604242250_admin-frontend-ghcr-compose/)
  - 决策: admin-frontend-ghcr-compose#D001(前端镜像发布链路独立于后端 docker-publish), admin-frontend-ghcr-compose#D002(容器内统一重定向到 /assets/admin/), admin-frontend-ghcr-compose#D003(compose 分支采用独立 admin 服务并暴露 7002)

## [0.5.7] - 2026-04-24

### 新增
- **[admin-frontend]**: 为用户管理“更多操作”菜单补齐旧后台常用行级动作，新增分配订单、查看 TA 的订单、查看 TA 的邀请、查看 TA 的流量记录与重置流量，并接通订单页按用户过滤与真实 `traffic-reset/reset-user` 后端链路 — by yinjianm
  - 方案: [202604242236_admin-frontend-user-more-actions](plans/202604242236_admin-frontend-user-more-actions/)
  - 决策: admin-frontend-user-more-actions#D001(订单分配抽屉预填邮箱), admin-frontend-user-more-actions#D002(用户订单采用跳页 + user_id 过滤), admin-frontend-user-more-actions#D003(邀请结果复用当前用户页筛选视图)

## [0.5.6] - 2026-04-24

### 修复
- **[admin-frontend]**: 修复订单管理页把无佣金订单误显示为“待确认”的问题；现在佣金状态会按真实佣金金额与发放链路判断，同时新增“确认佣金”菜单，可筛出真实待确认订单并在列表行级直接手动确认 — by yinjianm
  - 方案: [202604242217_admin-frontend-orders-commission-confirmation](archive/2026-04/202604242217_admin-frontend-orders-commission-confirmation/)
  - 决策: admin-frontend-orders-commission-confirmation#D001(真实佣金判定以金额和发放链路为准), admin-frontend-orders-commission-confirmation#D002(列表页新增确认佣金菜单与单行快捷确认)

## [0.5.5] - 2026-04-24

### 新增
- **[admin-frontend]**: 为用户管理工作台新增高级筛选与批量操作能力，支持多条件筛选、批量发送邮件、导出 CSV、批量封禁，以及对筛选结果执行“恢复正常” — by yinjianm
  - 方案: [202604242200_admin-frontend-user-advanced-filter-batch-ops](plans/202604242200_admin-frontend-user-advanced-filter-batch-ops/)
  - 决策: admin-frontend-user-advanced-filter-batch-ops#D001(高级筛选采用独立弹窗), admin-frontend-user-advanced-filter-batch-ops#D002(批量作用域按 selected > filtered > all 解析), admin-frontend-user-advanced-filter-batch-ops#D003(恢复正常沿用 user/ban 并扩展 banned=0|1)

## [0.5.4] - 2026-04-24

### 修复
- **[admin-frontend]**: 修复仪表盘“节点流量排行 / 用户流量排行”在 `24h` 视图下涨跌始终显示 `0%` 的问题；后端现在会把单日排行改为精确对比昨天整日统计，前端同步补上悬浮详情卡，并把当前流量值右移强化显示 — by yinjianm
  - 方案: [202604241925_admin-frontend-dashboard-rank-24h-compare](plan/202604241925_admin-frontend-dashboard-rank-24h-compare/)
  - 决策: admin-frontend-dashboard-rank-24h-compare#D001(仅修复 24h 与昨天对比逻辑，7天/30天 保持现状), admin-frontend-dashboard-rank-24h-compare#D002(排行项补充 hover 详情卡，并将当前流量右移显示)

## [0.5.3] - 2026-04-24

### 新增
- **[admin-frontend]**: 完成节点管理真实新增 / 编辑 / 排序工作台，补齐 11 种协议的动态配置弹窗、动态倍率规则编辑、路由 / 权限组联动与排序保存流程，并接入真实 `server/manage/save`、`server/manage/sort`、`server/route/fetch` 后台接口 — by yinjianm
  - 方案: [202604241718_admin-frontend-node-management](plans/202604241718_admin-frontend-node-management/)
  - 决策: admin-frontend-node-management#D001(新增与编辑共用中央大弹窗), admin-frontend-node-management#D002(排序沿用本地草稿 + 上移 / 下移), admin-frontend-node-management#D003(协议配置采用通用字段 + 动态协议块)

## [0.5.2] - 2026-04-24

### 新增
- **[admin-frontend]**: 开放“礼品卡管理”入口，完整交付模板管理、兑换码管理、使用记录与统计数据四页签工作台，并接入真实 `gift-card/*` 后台接口 — by yinjianm
  - 方案: [202604241703_admin-frontend-gift-card-management](archive/2026-04/202604241703_admin-frontend-gift-card-management/)
  - 决策: admin-frontend-gift-card-management#D001(礼品卡管理采用单页四页签导航), admin-frontend-gift-card-management#D002(模板编辑使用分组式大抽屉), admin-frontend-gift-card-management#D003(兑换码导出按当前批次显式执行)

## [0.5.1] - 2026-04-24

### 新增
- **[admin-frontend]**: 完成“路由管理”真实工作台，支持路由列表、关键词搜索、新增/编辑弹窗、删除，以及基于节点 `route_ids` 推导的节点引用摘要，并接入真实 `server/route/*` 后台接口 — by yinjianm
  - 方案: [202604241701_admin-frontend-node-route-management](plan/202604241701_admin-frontend-node-route-management/)
  - 决策: admin-frontend-node-route-management#D001(列表页贴近用户截图并保留 Apple 化后台节奏), admin-frontend-node-route-management#D002(节点引用摘要先收敛为列表只读信息而不扩展拓扑视图), admin-frontend-node-route-management#D003(动作值仅在 dns/proxy 时显示独立输入)

## [0.5.0] - 2026-04-24

### 新增
- **[admin-frontend]**: 将 `#/node-groups` 从占位页升级为真实权限组管理工作台，支持搜索、新增/编辑中央弹窗、删除确认，并补齐到 `#/nodes` 的权限组筛选联动入口 — by yinjianm
  - 方案: [202604241659_admin-frontend-node-group-management](archive/2026-04/202604241659_admin-frontend-node-group-management/)
  - 决策: admin-frontend-node-group-management#D001(权限组页采用截图导向的轻量工作台), admin-frontend-node-group-management#D002(新增与编辑复用同一中央弹窗), admin-frontend-node-group-management#D003(节点数量列承担跳转到节点筛选的联动入口)

## [0.4.8] - 2026-04-24

### 修复
- **[admin-frontend]**: 修复 `#/system/knowledge` 仍回退到结构化占位页的问题，补齐真实知识库管理列表挂载、详情编辑加载与最新构建产物刷新 — by yinjianm
  - 方案: [202604241610_admin-frontend-knowledge-management](plan/202604241610_admin-frontend-knowledge-management/)
  - 决策: admin-frontend-knowledge-management#D001(编辑器采用轻量 Markdown 方案), admin-frontend-knowledge-management#D002(列表页采用真实表格与中央对话框), admin-frontend-knowledge-management#D003(排序采用本地草稿编辑后统一提交)

## [0.4.7] - 2026-04-24

### 修复
- **[admin-frontend]**: 修复管理端侧边栏在低窗口高度下会裁切底部菜单的问题；现在顶部品牌区保持固定，菜单区可独立滚动访问“礼品卡管理”“系统管理”“支付配置”“知识库管理”等底部入口 — by yinjianm
  - 方案: [202604241655_admin-frontend-sidebar-height-overflow](archive/2026-04/202604241655_admin-frontend-sidebar-height-overflow/)
  - 决策: admin-frontend-sidebar-height-overflow#D001(固定品牌区 + 独立滚动菜单区)

## [0.4.6] - 2026-04-24

### 修复
- **[subscription-protocols]**: 修复 `flag=stash` 订阅在未知版本或低版本客户端下仍导出 `AnyTLS` 节点的问题；现在只有 Stash `>= 3.3.0` 才会保留 `AnyTLS`，避免导入时报“**不支持 anytls 协议**” — by yinjianm
  - 方案: [202604241619_fix-stash-anytls-compat-filter](plan/202604241619_fix-stash-anytls-compat-filter/)
  - 决策: fix-stash-anytls-compat-filter#D001(未知版本按不支持 AnyTLS 处理), fix-stash-anytls-compat-filter#D002(仅在 Stash 导出器中做定点修复)

## [0.4.5] - 2026-04-24

### 新增
- **[admin-frontend]**: 开放“订单管理”入口，完整交付真实订单列表、类型/周期/状态筛选、分配订单抽屉、详情抽屉、手动标记已支付与佣金状态维护，并接入 `order/*` 后台接口 — by yinjianm
  - 方案: [202604241620_admin-frontend-order-management](archive/2026-04/202604241620_admin-frontend-order-management/)
  - 决策: admin-frontend-order-management#D001(列表页贴近用户截图并保留 Apple 化后台节奏), admin-frontend-order-management#D002(详情操作收口到订单详情抽屉而不是额外操作列), admin-frontend-order-management#D003(订单金额统一按“分→元”格式化展示)

## [0.4.4] - 2026-04-24

### 新增
- **[admin-frontend]**: 完成“支付配置”真实工作台，支持支付方式列表、关键词搜索、启停、删除、动态配置抽屉与排序模式，并接入真实 `payment/*` 后台接口 — by yinjianm
  - 方案: [202604241558_admin-frontend-payment-management](archive/2026-04/202604241558_admin-frontend-payment-management/)
  - 决策: admin-frontend-payment-management#D001(真实列表页+动态配置抽屉+排序对话框), admin-frontend-payment-management#D002(支付配置字段完全以后端动态表单为真相源), admin-frontend-payment-management#D003(启停继续沿用切换型接口并做同值短路保护)

## [0.4.3] - 2026-04-24

### 新增
- **[admin-frontend]**: 将 `#/system/themes` 从结构化占位页升级为真实主题管理页面，接入主题列表、当前主题切换、动态主题配置抽屉与 zip 主题上传入口 — by yinjianm
  - 方案: [202604241607_admin-frontend-theme-management](archive/2026-04/202604241607_admin-frontend-theme-management/)
  - 决策: admin-frontend-theme-management#D001(主题切换复用 config/save(frontend_theme)), admin-frontend-theme-management#D002(主题配置统一放入抽屉)

## [0.4.3] - 2026-04-24

### 新增
- **[admin-frontend]**: 将 `#/system/plugins` 从占位页升级为真实插件管理工作台，接入插件列表、类型 / 状态筛选、上传、安装、启停、升级、卸载，以及 README / 动态配置抽屉；同时补齐缺失的订单管理与知识库管理路由壳层以恢复 `npm run build` 通过 — by yinjianm
  - 方案: [202604241553_admin-frontend-plugin-management](archive/2026-04/202604241553_admin-frontend-plugin-management/)
  - 决策: admin-frontend-plugin-management#D001(插件管理采用卡片列表 + 详情抽屉), admin-frontend-plugin-management#D002(配置编辑使用动态 schema 渲染), admin-frontend-plugin-management#D003(README 与配置合并进同一个详情工作台)

## [0.4.2] - 2026-04-24

### 新增
- **[admin-frontend]**: 完成“知识库管理”真实工作台，支持知识列表、标题搜索、分类筛选、显隐切换、新增/编辑弹窗、删除与排序模式，并接入真实 `knowledge/*` 后台接口 — by yinjianm
  - 方案: [202604241610_admin-frontend-knowledge-management](plan/202604241610_admin-frontend-knowledge-management/)
  - 决策: admin-frontend-knowledge-management#D001(编辑器采用轻量 Markdown 方案), admin-frontend-knowledge-management#D002(列表页采用真实表格与中央对话框), admin-frontend-knowledge-management#D003(排序采用本地草稿编辑后统一提交)

## [0.4.1] - 2026-04-24

### 新增
- **[admin-frontend]**: 完成“公告管理”真实工作台，支持公告列表、标题搜索、显隐切换、新增/编辑弹窗、删除与排序模式，并接入真实 `notice/*` 后台接口 — by yinjianm
  - 方案: [202604241609_admin-frontend-notice-management](plan/202604241609_admin-frontend-notice-management/)
  - 决策: admin-frontend-notice-management#D001(真实列表页+编辑弹窗+排序对话框), admin-frontend-notice-management#D002(公告内容编辑继续使用轻量 Markdown 方案), admin-frontend-notice-management#D003(公告开关与标签统一归一化)

## [0.4.0] - 2026-04-24

### 新增
- **[admin-frontend]**: 开放“优惠券管理”入口，完整交付优惠券列表、关键字搜索、类型筛选、启停、删除，以及接入真实 `coupon/*` 接口的新增/编辑弹窗 — by yinjianm
  - 方案: [202604241551_admin-frontend-coupon-management](archive/2026-04/202604241551_admin-frontend-coupon-management/)
  - 决策: admin-frontend-coupon-management#D001(优惠券列表采用真实接口+本地搜索筛选分页), admin-frontend-coupon-management#D002(新增与编辑共用同一弹窗并统一序列化), admin-frontend-coupon-management#D003(优惠券编辑采用居中弹窗而非抽屉)

## [0.3.2] - 2026-04-24

### 修复
- **[admin-frontend]**: 修复 `#/subscriptions/plans` 页面首次加载时会误把套餐“新购”状态批量关闭的问题；现在会先归一化 `show / sell / renew` 开关值，并在同值事件下短路，避免浏览页面即触发真实写操作 — by yinjianm
  - 方案: [202604241542_admin-frontend-plan-toggle-regression](plan/202604241542_admin-frontend-plan-toggle-regression/)
  - 决策: admin-frontend-plan-toggle-regression#D001(前端入口先归一化套餐开关值), admin-frontend-plan-toggle-regression#D002(开关提交增加同值短路护栏)

## [0.3.0] - 2026-04-23

### 新增
- **[admin-frontend]**: 新增“节点管理”侧边栏分组、节点管理工作台，以及权限组/路由管理占位页；同时补齐缺失的 `PlansView` 占位组件以恢复 `npm run build` 构建通过 — by yinjianm
  - 方案: [202604232320_admin-frontend-node-management](archive/2026-04/202604232320_admin-frontend-node-management/)
  - 决策: admin-frontend-node-management#D001(首批聚焦节点列表运营链路), admin-frontend-node-management#D002(权限组与路由管理先交付结构化占位页)

## [0.3.1] - 2026-04-23

### 新增
- **[admin-frontend]**: 新增“系统管理”侧边栏分组，完整交付系统配置页，并接入插件/主题/公告/支付/知识库 5 个结构化占位页 — by yinjianm
  - 方案: [202604232329_admin-frontend-system-management](archive/2026-04/202604232329_admin-frontend-system-management/)
  - 决策: admin-frontend-system-management#D001(首批聚焦系统配置真实页), admin-frontend-system-management#D002(其余系统管理入口先交付结构化占位页), admin-frontend-system-management#D003(系统配置采用左侧分组导航与右侧连续 section)

## [0.1.0] - 2026-04-21

### 新增
- **[admin-frontend]**: 完成深色 Composio 风格管理端仪表盘、登录回跳和真实统计面板接入 — by yinjianm
  - 方案: [202604210326_admin-frontend-composio-dashboard](archive/2026-04/202604210326_admin-frontend-composio-dashboard/)
  - 决策: admin-frontend-composio-dashboard#D001(采用深色 Composio 风格), admin-frontend-composio-dashboard#D002(趋势图使用自绘 SVG)

## [0.1.1] - 2026-04-21

### 修复
- **[admin-frontend]**: 将登录页、主布局和仪表盘重构为 Apple 风格，并移除高成本视觉装饰以缓解页面卡顿 — by yinjianm
  - 方案: [202604210400_admin-frontend-apple-performance-refresh](archive/2026-04/202604210400_admin-frontend-apple-performance-refresh/)
  - 决策: admin-frontend-apple-performance-refresh#D001(采用 Apple 风格并优先性能减法), admin-frontend-apple-performance-refresh#D002(保留逻辑层只替换视图皮层)

## [0.1.2] - 2026-04-21

### 快速修改
- **[admin-frontend]**: 修正仪表盘金额显示单位，将后端返回的“分”统一转换为“元”后再格式化 — by yinjianm
  - 类型: 快速修改（无方案包）
  - 文件: admin-frontend/src/utils/dashboard.ts:75

## [0.2.0] - 2026-04-21

### 新增
- **[admin-frontend]**: 新增用户管理工作台、抽屉表单、用户操作菜单，以及“用户管理 / 工单管理”导航与路由骨架 — by yinjianm
  - 方案: [202604210441_admin-frontend-user-management](archive/2026-04/202604210441_admin-frontend-user-management/)
  - 决策: admin-frontend-user-management#D001(新增用户采用两段式创建), admin-frontend-user-management#D002(先补齐用户与工单入口结构)

## [0.2.1] - 2026-04-23

### 新增
- **[admin-frontend]**: 为仪表盘收入趋势面板新增“按金额 / 按数量”切换，并让图表摘要、Y 轴标签与最近记录跟随口径同步 — by yinjianm
  - 方案: [202604232313_admin-frontend-dashboard-trend-count-toggle](archive/2026-04/202604232313_admin-frontend-dashboard-trend-count-toggle/)
  - 决策: admin-frontend-dashboard-trend-count-toggle#D001(采用单图切换而不是双图/双线), admin-frontend-dashboard-trend-count-toggle#D002(数量模式复用现有接口字段)

## [0.2.2] - 2026-04-23

### 新增
- **[admin-frontend]**: 为仪表盘节点/用户流量排行新增 `10个 / 20个` 显示切换，并将长列表收进面板内滚动区域 — by yinjianm
  - 方案: [202604232318_admin-frontend-rank-limit-scroll](archive/2026-04/202604232318_admin-frontend-rank-limit-scroll/)
  - 决策: admin-frontend-rank-limit-scroll#D001(两个排行面板独立控制显示数量), admin-frontend-rank-limit-scroll#D002(使用固定高度滚动容器而不是整页自然拉伸)

## [0.2.3] - 2026-04-23

### 新增
- **[admin-frontend]**: 为仪表盘“作业详情”面板新增“查看报错详情”入口，并通过弹窗展示失败作业的报错摘要、失败时间与队列信息 — by yinjianm
  - 方案: [202604232330_admin-frontend-queue-error-details](plan/202604232330_admin-frontend-queue-error-details/)
  - 决策: admin-frontend-queue-error-details#D001(使用弹窗承载失败作业详情), admin-frontend-queue-error-details#D002(前端兼容式解析 Horizon 失败作业字段)

## [0.2.4] - 2026-04-23

### 新增
- **[admin-frontend]**: 为 traffic rank 前后端联动补齐 `limit=10|20` 支持，让排行数量切换真正驱动后端返回条数，并保留 24h 口径的涨跌展示 — by yinjianm
  - 方案: [202604232345_traffic-rank-limit-backend-adapt](archive/2026-04/202604232345_traffic-rank-limit-backend-adapt/)
  - 决策: traffic-rank-limit-backend-adapt#D001(在现有 getTrafficRank 接口上新增 limit 参数), traffic-rank-limit-backend-adapt#D002(24h 口径继续显示 change)

## [0.2.5] - 2026-04-23

### 新增
- **[admin-frontend]**: 为 Apple 风格仪表盘新增 Hero 区“刷新全部数据”按钮，并补齐最后刷新时间、加载反馈与防重复触发状态 — by yinjianm
  - 方案: [202604231515_admin-frontend-dashboard-refresh-button](archive/2026-04/202604231515_admin-frontend-dashboard-refresh-button/)
  - 决策: admin-frontend-dashboard-refresh-button#D001(刷新入口放在 Hero 状态区), admin-frontend-dashboard-refresh-button#D002(复用 refreshDashboard 作为唯一全量刷新入口)

## [0.2.6] - 2026-04-23

### 新增
- **[admin-frontend]**: 新增“订阅管理”侧边栏分组与套餐管理页面，支持真实套餐 CRUD、排序、价格矩阵与说明预览 — by yinjianm
  - 方案: [202604232325_admin-frontend-subscription-plan-management](plan/202604232325_admin-frontend-subscription-plan-management/)
  - 决策: admin-frontend-subscription-plan-management#D001(其余订阅菜单先保留禁用入口), admin-frontend-subscription-plan-management#D002(说明编辑采用轻量 Markdown 方案), admin-frontend-subscription-plan-management#D003(排序采用本地编辑对话框)
