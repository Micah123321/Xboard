# Mieru 订阅兼容说明

当前后端同时支持 ClashMeta YAML、Stash YAML、Shadowrocket 链接、通用链接和支持 Mieru 的 Sing-box 扩展内核。各客户端沿用同一节点密码作为 Mieru 用户名与密码。

| 订阅格式 | 选择方式 | Mieru 字段与兼容要求 |
| --- | --- | --- |
| Stash | 自动识别 Stash，或 `flag=stash` | iOS/tvOS 3.6+、macOS 4.3+；`transport` 小写，`port` / `port-range` 二选一，`traffic-pattern` |
| 通用链接 | 默认格式，或 `flag=general` | 输出标准 `mierus://` 分享链接；消费该链接的客户端需要支持 Mieru |
| Shadowrocket | 自动识别，或 `flag=shadowrocket` | 与通用链接共用同一个 Mieru 构建器 |
| Hiddify | 自动识别 Hiddify，或 `flag=hiddify` | 使用支持 Mieru 的 Hiddify 内核；`portBindings` 内使用 `protocol` 和 `port` / `portRange` |
| mbox / cedar Sing-box 扩展 | `flag=sing-box-mieru`，或 `flag=mbox` / mbox UA | `transport` 大写，`server_port` / `server_ports` 二选一，`traffic_pattern` |
| 官方 Sing-box / SFM | 自动识别，或 `flag=sing-box` | 当前官方内核没有 Mieru 出站，保持其他协议可用；Mieru 扩展内核使用上一行的显式格式 |

如果原订阅 URL 已有查询参数，使用 `&flag=...` 追加或替换既有 `flag`，避免重复参数。协议策略中的 `mieru=0` 和 `types` 过滤仍在格式生成之前生效。

Stash 的已知旧版本会过滤 Mieru，并同步移除策略组引用。真实 User-Agent 中的版本优先，格式参数不会把旧客户端伪装成新版本。没有版本信息的显式 Stash 导出使用当前格式；客户端导入时需满足上述版本要求。

Hiddify 被强制选择通用 Sing-box JSON 格式时，仍依据真实 User-Agent 使用 Hiddify 的 `portBindings` 字段。显式 `flag=sing-box-mieru` / `flag=mbox` 则选择 mbox/cedar 格式。`network` 表示被代理的流量类型，与连接 Mieru 服务端使用的 TCP/UDP 传输不同，后端不将两者混用。

Hiddify 当前 `v5/option/mieru.go` 没有 `traffic_pattern` 字段，因此该格式省略此字段，避免未知字段导致配置加载失败。Stash、通用链接和 mbox/cedar 格式会保留非空的流量模式。Mieru 官方允许客户端与服务端使用独立的流量模式。

端口范围和流量模式会去除首尾空白；空端口范围回退节点单端口。链接中的凭据、名称和查询参数按 RFC 3986 编码；IPv6 链接地址加方括号，JSON/YAML 保持原始 IPv6 地址。

验证命令：

```sh
php vendor/phpunit/phpunit/phpunit --bootstrap vendor/autoload.php --do-not-cache-result tests/Unit/Protocols
```

依据：

- [Stash Mieru 配置](https://stash.wiki/en/proxy-protocols/proxy-types#mieru)
- [Mieru 标准简单分享链接](https://github.com/enfein/mieru/blob/main/docs/client-install.md#simple-sharing-link)
- [官方 Sing-box 出站列表](https://sing-box.sagernet.org/configuration/outbound/)
- [Hiddify Mieru 配置](https://hiddify.com/core/sing-box/features/protocols/mieru/)
- [Hiddify Mieru 出站类型](https://github.com/hiddify/hiddify-sing-box/blob/v5/option/mieru.go)
- [mbox Mieru 出站类型](https://github.com/enfein/mbox/blob/mieru/option/mieru.go)
- [Mieru 客户端与服务端独立流量模式](https://github.com/enfein/mieru/blob/main/docs/traffic-pattern.md)
