# 部署速度优化与七天备份保留

适用项目：Xboard-new 与 Micah 用户主题。更新：2026-11-06。活动已完成生产部署；本文记录已验证的工具、实际耗时和后续发布步骤，不要求重新部署已上线版本。

## 本次耗时与已落地优化

| 阶段 | 实测 | 处理方式 |
| --- | --- | --- |
| 服务器构建四个候选镜像与隔离 PHP 测试 | 约 13 秒 | 沿用本地生产基线与 Docker 缓存，只上传四个 PHP 增量文件和两端产物 |
| 1.01 GB 数据库备份及初次校验 | 约 200 秒 | 在线生成，放在停止服务之前；保留备份，不通过跳过备份提速 |
| 旧 PHP 服务停止 | 约 90 秒 | 保留既有优雅退出期限；停止期间的请求影响计入维护窗口 |
| 单个账号领取迁移 | 356.75 毫秒 | 仅执行指定迁移；恢复切换核验已执行状态，避免重复迁移 |
| 同一备份的 SHA256 与 gzip 完整校验 | 15.649 秒 | 新工具流式读取，峰值 RSS 18,392 KiB |
| 同一未变更备份复用有效校验凭据 | 0.000262 秒 | 同进程测量约 0.26 毫秒；不含 Python/SSH 启动耗时 |

前两项来自本次 SSH 任务时间与发布文件记录；停止时间为现场进程观察，不能据此推断全部 90 秒都可消除。未测量完整优化流程的新一轮生产部署总耗时，不承诺整体提速倍数。

发布时出现一次连接中断后的应用回退。最终已用独立进程日志恢复，历史码与领取台账保留，正式页面验收通过。新工具将进程输出、返回码和阶段终态落盘，减少再次断线后重建、重备份、重复切换的返工。

可复用工具已同步到服务器：/root/Xboard-new/.deploy-tools/20261106/tools/deploy。原始发布脚本和证据保留，新增工具不自动重跑线上发布。

## 独立运行与校验结果复用

### 发布任务独立于 SSH 会话

源码：[run_release.py](../tools/deploy/run_release.py)。仅依赖 Python 标准库。传入参数数组执行，不把命令拼接后交给 shell，也不接受凭据作为任务参数。

后续新发布可使用以下形式；RELEASE_ID 与发布脚本须来自当次已经检查过的计划：

~~~sh
python3 /root/Xboard-new/.deploy-tools/20261106/tools/deploy/run_release.py launch \
  --job /root/Xboard-new/.deploy/RELEASE_ID/jobs/cutover-attempt-1 \
  --cwd /root/Xboard-new \
  -- python3 /root/Xboard-new/.deploy/RELEASE_ID/deploy.py deploy

python3 /root/Xboard-new/.deploy-tools/20261106/tools/deploy/run_release.py status \
  /root/Xboard-new/.deploy/RELEASE_ID/jobs/cutover-attempt-1
~~~

任务目录保存 request.json、runner.log、command.log、status.json。status.json 包含 attempt、pid、开始/结束时间、耗时与退出码。

- launching / running 仅说明已启动或仍在执行；命令返回 0 也只是该阶段执行成功。
- completed 且 success=true、exit_code=0 表示所执行命令成功；完整发布仍需当次业务验收报告与 deployment-success.json。
- failed / interrupted 需要查看日志与实际镜像、迁移状态；查询工具此时返回非零状态。
- 相同 job 目录有状态时直接返回原任务，成功或失败均不会自动重复执行；三个并发启动请求已验证只运行一次。
- 文件锁覆盖一个 job 的执行周期，不是跨发布的全局锁；同一生产环境仍串行切换。
- 若 runner 被外部终止，业务子进程可能继续运行。先核对实际进程、数据库迁移和容器，再明确创建新 attempt；不要用删除状态文件强制重试。

启动器的 stdout 关闭不会影响已分离的任务。连接中断后只查询原 job，不立即重跑部署或回退。宿主重启后也以实际状态核验为准，工具不自动续跑生产操作。

### 备份只在文件未变化时复用校验

源码：[release_io.py](../tools/deploy/release_io.py)。第一次完整检查 SHA256 与 gzip CRC，以 1 MiB 分块读取，不把 1 GB 备份整体读入内存。两项都成功、且校验前后文件身份一致，才原子写入 receipt。

~~~sh
python3 /root/Xboard-new/.deploy-tools/20261106/tools/deploy/release_io.py \
  /root/Xboard-new/.deploy/RELEASE_ID/backup/database-before.sql.gz \
  --size BACKUP_BYTES --sha256 BACKUP_SHA256 --gzip \
  --receipt /root/Xboard-new/.deploy/RELEASE_ID/backup/database-verified.json
~~~

预期大小与摘要应取自该次备份生成阶段，不把其他发布的备份或未知摘要代入。恢复阶段再次执行同一检查命令，文件未变时输出 reused=true。

新发布脚本可在备份完成与切换前共用同一调用：

~~~python
from release_io import verify_artifact

verification = verify_artifact(
    backup_path,
    expected_sha256=backup_metadata['sha256'],
    expected_size=backup_metadata['bytes'],
    receipt=backup_directory / 'database-verified.json',
    gzip_check=True,
)
~~~

receipt 绑定规则版本、绝对路径、设备号、inode、大小、mtime_ns、ctime_ns、预期摘要与 gzip 检查要求；任何一项变化就重新验证。传 --fresh 可显式重验。receipt 和备份都放在受限、可信、完成后保持不可变的发布目录，receipt 不是抵御恶意篡改的签名。

Windows 的 ctime 在当前 Python 环境表示创建时间，工具在 Windows 始终完整校验；元数据缓存只在 POSIX 环境启用。本次 Linux 测试验证了同尺寸内容修改并恢复 mtime、校验中替换文件、截断 gzip、错误摘要及强制重验。

公开静态备份也应生成 SHA256 并使用单独 receipt，避免恢复阶段重复遍历；本次数据库实测结果不代表公开备份已单独进行性能测量。

### 后续发布的最短工作链

1. 一次预检确认目标、实际镜像、挂载、Compose、可用空间与改动清单，生成不可变发布编号。
2. 本地并行构建用户端与管理端；管理端使用隔离源码，排除工作区其他功能。只上传精确增量和产物清单。
3. 在当前生产镜像上叠加增量，完成隔离测试。已验证产物未变化就复用证据；不重复运行相同构建。
4. 服务运行期间完成数据库与静态备份，并写校验 receipt。全部准备完成后才进入维护。
5. 停止旧处理器，再暂停活动，执行指定迁移，核对历史数据，恢复原 enabled，再启动新进程；减少停机期间的构建、上传、全量备份工作。
6. 核验运行镜像和后台任务，再在正式 URL 检查页面、核心交互和截图。短期验收会话及时撤销。
7. 最终验收成功后执行七天备份清理，记录清理报告；清理失败单独报告，不把已成功的发布重新回退。

现有历史脚本的 backup 依赖 prepared.json，直接并发 prepare 与 backup 不成立。未来如要并行，应先抽出共同基线预检，再让“候选构建测试”与“备份”独立执行，全部成功后才切换。本次 13 秒构建与 200 秒备份重叠的理论直接收益约 13 秒，仍需测量 IO 竞争；本轮未增加通用并行调度器。

未缩短 90 秒停止期限，也未改动生产容器信号处理。后续可在隔离容器测试实际 PID1、PHP 任务退出及排队订单恢复，再单独决定退出期限与启动逻辑的改进。

## 七天备份清理

源码：[cleanup_backups.py](../tools/deploy/cleanup_backups.py)。规则为滚动 7×24 小时，不按目录名中的日期推算，不清空整个发布目录。

### 清理与保护范围

- 仅处理 /root/Xboard-new/.deploy/<release>/backup/ 下独立的普通文件。
- 以 max(mtime, ctime) 作为保留判断基准，严格早于当前时间减七天才入选；因此元数据最近变化的文件会多保留一段时间。
- 显式保护当前成功发布的全部备份，即使它超过七天；下次成功发布时把保护参数换成新的发布编号，再按七天规则清理旧版本。
- 保留源代码、发布脚本、状态记录、产物、镜像、业务数据库、日志与上传文件；本工具仅删除过期备份文件，不删除目录。
- 跳过符号链接、硬链接、运行中容器挂载与 Compose 引用的路径。执行前再次核对活动引用列表；变化时重新生成清单。
- 先保存精确计划，执行前校验所有候选的路径、大小及时间，逐项删除前再核对。清单超过一小时失效，文件变化则中止；部分失败时报告已删除项，不伪装完整成功。

copy2 会保留源文件很早的 mtime。此次初步盘点曾发现 11 月 1 日的新备份中有旧 mtime 配置文件；增加 ctime 判断后，这些文件全部保留。

### 执行步骤

每次成功发布后，在同一发布锁范围内或确认无并行生产变更时，先采集引用路径：

~~~sh
python3 - <<'PY'
import json, pathlib, subprocess
references = []
for container in subprocess.check_output(['docker', 'ps', '-q'], text=True).split():
    data = json.loads(subprocess.check_output(['docker', 'inspect', container]))[0]
    references.extend(m['Source'] for m in data['Mounts'])
    labels = data['Config'].get('Labels') or {}
    references.extend(f for f in labels.get('com.docker.compose.project.config_files', '').split(',') if f)
pathlib.Path('/root/Xboard-new/.deploy/RELEASE_ID/active-paths.json').write_text(json.dumps(sorted(set(references))))
PY

python3 /root/Xboard-new/.deploy-tools/20261106/tools/deploy/cleanup_backups.py plan \
  --root /root/Xboard-new/.deploy \
  --protect-release RELEASE_ID \
  --active-paths-json /root/Xboard-new/.deploy/RELEASE_ID/active-paths.json \
  --out /root/Xboard-new/.deploy/RELEASE_ID/retention-plan.json
~~~

查看 retention-plan.json 的根目录、保护版本、文件列表、数量与字节数。确认当前服务引用未变化后执行已有计划：

~~~sh
python3 /root/Xboard-new/.deploy-tools/20261106/tools/deploy/cleanup_backups.py apply \
  --root /root/Xboard-new/.deploy \
  --plan /root/Xboard-new/.deploy/RELEASE_ID/retention-plan.json \
  --report /root/Xboard-new/.deploy/RELEASE_ID/retention-result.json
~~~

RELEASE_ID 指当次验收成功的发布目录。受保护版本应由发布结果确定，避免长期写死为旧版本。不要针对 /root、项目根目录或 Docker 数据目录使用广泛递归删除命令。该工具没有安装每日定时任务，后续发布按上述收尾步骤执行；如需固定时间清理，应先提供可靠的当前成功发布指针与互斥机制。

### 2026-11-06 实际清理结果

清单基准：2026-11-06 20:45:53（Asia/Shanghai），截止 2026-10-30 20:45:53。执行前已再次确认运行挂载与 Compose 引用列表未变化。

| 旧发布 | 删除文件数 | 删除字节数 |
| --- | ---: | ---: |
| activities-20261025 | 6 | 442,648,080 |
| ai-credit-20261025-1912 | 6 | 434,385,466 |
| ai-topup-20261025-2050 | 6 | 439,346,750 |
| client-style-20261027-2250 | 3 | 8,678,430 |
| nya-entry-admin-20261029 | 12 | 46,580 |
| nya-multi-account-20261029 | 4 | 5,827 |
| 合计 | 37 | 1,325,111,133 |

约清理 1.33 GB（十进制）/1.23 GiB。该数为删除文件的逻辑大小，不等同于文件系统 df 可用空间的精确增量。当前 ai-credit-once-50-20261106 的 1.01 GB 数据库备份与静态备份保留，11 月 1 日及 10 月 31 日的近期备份保留。清理后所有本次服务持续运行。

旧发布记录属于历史证据；其中列出的已过期备份现已删除，对应历史回滚脚本不再保证具备完整备份。当前版本的恢复文件与命令见[当前生产发布记录](ai-credit-production-release-20261106.md)。

## 验证记录与限制

- Windows：22 项测试，21 项通过，1 项符号链接测试因权限条件跳过；Linux：22 项全部通过。
- 测试覆盖独立进程、stdout 关闭、并发同任务只执行一次、失败退出码持久化、陈旧 running 状态、校验凭据失效、gzip 损坏、当前备份保护、近期复制保护、挂载排除、越界路径和文件变化中止。
- Linux 同服务器现有备份性能检查：完整校验 15.649152 秒，未变更复用 0.000262 秒，进程峰值 RSS 18,392 KiB；独立 runner 最终状态 completed、exit_code=0。
- 工具没有重启生产业务、创建第二份数据库备份或重跑业务领取。本次新工具验证与过期备份清理独立于已经完成的活动发布。
- 不把缓存视为跨发布、跨机器或恢复后的备份证明。文件或环境变化后重验；数据库备份的时间点与业务一致性要求仍由当次发布判断。

本地复现：

~~~sh
python -m unittest discover -s tests/Deployment -v
~~~

本地性能与清理证据保存在 output/deployment-speed-20261106。服务器报告位于 /root/Xboard-new/.deploy/ai-credit-once-50-20261106 下的 backup-verification-benchmark.json、retention-plan.json、retention-result.json，runner 状态位于 /root/Xboard-new/.deploy-tools/20261106/jobs/verify-backup/status.json。
