# SPKUN 应用自动更新生产发布

状态：生产部署与最终验收完成，临时验收会话已撤销，旧会话返回403。发布编号 app-update-20261106-2052；日期2026-11-06（Asia/Shanghai）。正式版本1.7.0 / versionCode355，包名com.spkun.android；发布已按5%→20%→100%扩大。

## 本次增量与运行基线

以当前已上线AI福利规则的web镜像为基础，仅叠加AppUpdate领域新增控制器、路由、5个模型、服务、配置、单独迁移及管理员页面。管理端从HEAD125de2ec的隔离源码加已上线AI覆盖和AppUpdate入口构建，未把混合工作区其它功能带上生产。原AI50USD/账号一次规则、PHP8.2.35、upload_progress=0、mi-entry-probe摘要保持一致；horizon、scheduler、ws-server、user与redis容器ID不变。

正式管理入口：http://152.53.48.209:7002/assets/admin/#/app-updates；原始管理员入口也已通过真实页面验收。新增应用版本菜单、灰度、更新要求、APK制品和客户端结果统计。

更新来源：https://www2.spkun.com/api/v1/guest/app/update。现场通过实际nginx启动配置确认www2的/api/v1反代到127.0.0.1:7001；此前404原因是更新路由尚未部署。清单公开免登录，P256签名公钥与APK内置信任一致。三份APK采用现有固定签名，清单私钥通过SFTP独立落在受限目录，只读挂载到web，不在镜像、源码、日志或公开目录。

## 部署优化复用与恢复

沿用tools/deploy/run_release.py，将构建、备份、切换和首发任务与SSH连接分离；任务目录保存request/status/command/runner日志。连接间歇性握手失败时，先读取原任务状态，未重放成功部署。三份SFTP临时文件已完整传输但确认失败，通过精确大小/SHA256核对后原子恢复最终文件；未重复传输整个APK。

在线数据库备份1,009,953,322字节，总阶段177.04秒；首次SHA256+gzip校验15.666秒。摘要e6ecfbfa0e3d63782f9cb059177f558ca44e950de52a4449cd5a94879fbbbc90。管理静态备份2,986,031字节。两份均有release_io校验receipt；切换前复用未变更备份，未在维护窗口重复备份/完整遍历。

候选工具层3.175秒、后端/管理页/隔离测试准备5.084秒、指定迁移207.94ms、首次切换阶段22.911秒；这些为不同阶段实测，非整体部署耗时承诺。只执行2026_11_06_000001_create_app_update_tables迁移，新增5张app_release表，不修改账号、订单、订阅或福利表。

PHP upload_max_filesize256M/post_max_size260M，Octane的Swoole package_max_length提高到260MiB。实际47,577,757字节通用包经生产multipart接口上传并由真实aapt2/apksigner验证成功。Alpine生产镜像增加Java17、gcompat、官方aapt2和apksigner，明确路径固定，不在运行容器临时安装。

## 验收证据

本地AppUpdate回归35tests/575assertions，包含真实APK工具验证和Range输出；原Android80tests/管理员6tests验证复用。生产候选Linux31tests运行通过（新Range代码另做聚焦本地及真实Octane复验）。

真实管理页无mock、API调用真实生产：1440×1000、390×844布局，原始管理员入口，创建/取消草稿模态、展开制品及统计均通过；浏览器page/console/HTTP错误0，AI福利50USD只读规则保持。截图与报告在output/app-update-production-20261106/browser-evidence。

公网初次5%清单签名通过，三份包HTTP200完整下载且大小/SHA256与本地一致，清单ETag304、未知制品404。分段修复后公网bytes0-15=16字节、suffix3=3字节、从1507328字节续传=15,391,180字节，206/416/304通过。发现Octane原BinaryFileResponse忽略maxlen，controller对有限范围做流式适配；全包流式发送在一次公网慢链路复验中截断，本机全包哈希正确；最终保留完整200与延伸EOF的206为原生sendfile，只对提前结束的有限范围使用流式。最终公网三包完整性和全部分段再次通过，通用包47,577,757字节，SHA256与固定交付包相同。最终清单sequence4、100%灰度；35tests/575assertions回归通过。

API35专用emulator5580从正式www2签名清单发现更新，下载后长度/hash/签名/架构验证成功，系统确认后实际351→355；截图android-system-confirm.png、android-installed.png，后台真实install_succeeded计数1。验收引导351版的downloaded/install_started事件使用旧版本字段，后端按协议未接收；交付355已在前一实现阶段修复为目标版本字段。未使用用户真实账号登录或下单。

七天保留按当前发布和近期AI发布保护清单执行：候选0文件/0字节，保留32文件，本轮实际删除0。上一任务清除的37份旧备份没有再次删除。本轮未安装定时清理任务。

## 恢复指针

备份与任务目录：/root/Xboard-new/.deploy/app-update-20261106-2052。
最终web镜像sha256:0d105a3b8ec53bfb6cc3044f70e561e383f1ffc01a8edb74f6d85101d8f8f766；admin镜像sha256:e6f0e4b17f2f54790e4c2438e4905222184f65171bafba624bd12f8d5d0e68a6，运行restart0。服务初始恢复：使用该目录deploy.py rollback恢复原web/admin镜像和Compose；仅恢复应用，不默认回滚新增表或数据库，不影响其他worker。当前成功指针保存于/root/Xboard-new/.deploy/current-success.json，发布终态deployment-success.json。

已安装APK的行为回退通过旧稳定源码构建更高versionCode发布；不向设备下发低版本降级包。后续版本必须高于355，避免并行1.6任务版本码250引发降级冲突。原始1.5.x缺更新模块的用户仍需首次手动安装1.7.0，之后可应用内更新。
