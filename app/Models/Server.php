<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use App\Utils\CacheKey;
use App\Utils\Helper;
use App\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * App\Models\Server
 *
 * @property int $id
 * @property string $name 节点名称
 * @property string $type 服务类型
 * @property string $host 主机地址
 * @property string|int $port 端口
 * @property int|null $server_port 服务器端口
 * @property bool $entry_points_enabled 是否随机选择订阅入口
 * @property array|null $entry_points 额外订阅入口地址与连接端口
 * @property array|null $group_ids 分组IDs
 * @property bool $plan_restriction_enabled 是否限制可用套餐
 * @property array|null $allowed_plan_ids 允许使用的套餐IDs
 * @property int|null $subscription_label_id 复用的订阅标签ID
 * @property array|null $route_ids 路由IDs
 * @property array|null $tags 标签
 * @property boolean $show 是否显示
 * @property boolean $auto_online 是否根据在线状态自动同步显示
 * @property boolean $auto_online_cooldown_enabled 是否启用自动上线重连冷却
 * @property boolean $gfw_check_enabled 是否自动检测墙状态并同步显示
 * @property boolean $tcp_check_enabled 是否检测子节点 TCP 端口连通性
 * @property boolean $gfw_auto_hidden 是否由墙状态自动隐藏
 * @property int|null $gfw_auto_action_at 最近墙状态自动显隐时间
 * @property boolean $parent_auto_hidden 是否由父节点自动状态联动隐藏
 * @property int|null $parent_auto_action_at 最近父节点自动联动显隐时间
 * @property boolean $traffic_limit_enabled 是否启用节点流量限额强制下线
 * @property string|null $traffic_limit_accounting_mode 节点限额统计口径
 * @property int|null $traffic_limit_reset_day 节点流量每月重置日
 * @property string|null $traffic_limit_reset_time 节点流量重置时间
 * @property string|null $traffic_limit_timezone 节点流量重置时区
 * @property string|null $traffic_limit_status 节点流量限额运行状态
 * @property int|null $traffic_limit_last_reset_at 节点流量最近重置时间
 * @property int|null $traffic_limit_next_reset_at 节点流量下次重置时间
 * @property int|null $traffic_limit_suspended_at 节点流量限额下线时间
 * @property string|null $allow_insecure 是否允许不安全
 * @property string|null $network 网络类型
 * @property int|null $parent_id 父节点ID
 * @property boolean $child_rate_enabled 是否使用子节点独立计费身份
 * @property float|null $rate 倍率
 * @property boolean $rate_time_enable 是否启用时间范围功能
 * @property array|null $rate_time_ranges 倍率时间范围
 * @property int|null $sort 排序
 * @property array|null $protocol_settings 协议设置
 * @property int $created_at
 * @property int $updated_at
 * 
 * @property-read Server|null $parent 父节点
 * @property-read \Illuminate\Database\Eloquent\Collection<int, StatServer> $stats 节点统计
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ServerGfwCheck> $gfwChecks 墙状态检测记录
 * 
 * @property-read int|null $last_check_at 最后检查时间（Unix时间戳）
 * @property-read int|null $last_push_at 最后推送时间（Unix时间戳）
 * @property-read int $online 在线用户数
 * @property-read int $online_conn 在线连接数
 * @property-read array|null $metrics 节点指标指标
 * @property-read int $is_online 是否在线（1在线 0离线）
 * @property-read string $available_status 可用状态描述
 * @property-read string $cache_key 缓存键
 * @property string|null $ports 端口范围
 * @property string|null $password 密码
 * @property int|null $u 上行流量
 * @property int|null $d 下行流量
 * @property int|null $total 总流量
 * @property-read array|null $load_status 负载状态（包含CPU、内存、交换区、磁盘信息）
 * 
 * @property int $transfer_enable 流量上限，0或者null表示不限制
 * @property int $u 当前上传流量
 * @property int $d 当前下载流量
 */
class Server extends Model
{
    public const TYPE_HYSTERIA = 'hysteria';
    public const TYPE_VLESS = 'vless';
    public const TYPE_TROJAN = 'trojan';
    public const TYPE_VMESS = 'vmess';
    public const TYPE_TUIC = 'tuic';
    public const TYPE_SHADOWSOCKS = 'shadowsocks';
    public const TYPE_ANYTLS = 'anytls';
    public const TYPE_SOCKS = 'socks';
    public const TYPE_NAIVE = 'naive';
    public const TYPE_HTTP = 'http';
    public const TYPE_MIERU = 'mieru';
    public const TYPE_SNELL = 'snell';
    public const STATUS_OFFLINE = 0;
    public const STATUS_ONLINE_NO_PUSH = 1;
    public const STATUS_ONLINE = 2;
    public const TRAFFIC_LIMIT_STATUS_NORMAL = 'normal';
    public const TRAFFIC_LIMIT_STATUS_SUSPENDED = 'suspended';
    public const TRAFFIC_LIMIT_ACCOUNTING_PROXY = 'proxy';
    public const TRAFFIC_LIMIT_ACCOUNTING_BIDIRECTIONAL = 'bidirectional';

    public const CHECK_INTERVAL = 300; // 5 minutes in seconds

    private bool $runtimeParentTypeResolved = false;

    private ?string $runtimeParentTypeCache = null;

    private const CIPHER_CONFIGURATIONS = [
        '2022-blake3-aes-128-gcm' => [
            'serverKeySize' => 16,
            'userKeySize' => 16,
        ],
        '2022-blake3-aes-256-gcm' => [
            'serverKeySize' => 32,
            'userKeySize' => 32,
        ],
        '2022-blake3-chacha20-poly1305' => [
            'serverKeySize' => 32,
            'userKeySize' => 32,
        ]
    ];

    public const TYPE_ALIASES = [
        'v2ray' => self::TYPE_VMESS,
        'hysteria2' => self::TYPE_HYSTERIA,
    ];

    public const VALID_TYPES = [
        self::TYPE_HYSTERIA,
        self::TYPE_VLESS,
        self::TYPE_TROJAN,
        self::TYPE_VMESS,
        self::TYPE_TUIC,
        self::TYPE_SHADOWSOCKS,
        self::TYPE_ANYTLS,
        self::TYPE_SOCKS,
        self::TYPE_NAIVE,
        self::TYPE_HTTP,
        self::TYPE_MIERU,
        self::TYPE_SNELL,
    ];

    protected $table = 'v2_server';

    protected $guarded = ['id'];
    protected $casts = [
        'group_ids' => 'array',
        'plan_restriction_enabled' => 'boolean',
        'allowed_plan_ids' => 'array',
        'subscription_label_id' => 'integer',
        'child_rate_enabled' => 'boolean',
        'route_ids' => 'array',
        'tags' => 'array',
        'protocol_settings' => 'array',
        'custom_outbounds' => 'array',
        'custom_routes' => 'array',
        'cert_config' => 'array',
        'last_check_at' => 'integer',
        'last_push_at' => 'integer',
        'show' => 'boolean',
        'auto_online' => 'boolean',
        'auto_online_cooldown_enabled' => 'boolean',
        'gfw_check_enabled' => 'boolean',
        'tcp_check_enabled' => 'boolean',
        'entry_points_enabled' => 'boolean',
        'entry_points' => 'array',
        'bandwidth_check_enabled' => 'boolean',
        'gfw_auto_hidden' => 'boolean',
        'gfw_auto_action_at' => 'integer',
        'parent_auto_hidden' => 'boolean',
        'parent_auto_action_at' => 'integer',
        'traffic_limit_enabled' => 'boolean',
        'traffic_limit_accounting_mode' => 'string',
        'traffic_limit_reset_day' => 'integer',
        'traffic_limit_last_reset_at' => 'integer',
        'traffic_limit_next_reset_at' => 'integer',
        'traffic_limit_suspended_at' => 'integer',
        'enabled' => 'boolean',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'rate_time_ranges' => 'array',
        'rate_time_enable' => 'boolean',
        'transfer_enable' => 'integer',
        'u' => 'integer',
        'd' => 'integer',
        'machine_id' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $server): void {
            \App\Services\ChildNodeRateService::validate($server,
                $server->isDirty(['child_rate_enabled', 'parent_id', 'type', 'protocol_settings']));
            if ($server->type !== self::TYPE_SNELL) {
                return;
            }

            // Also enforce isolation for quick updates and protocol conversions.
            foreach (['machine_id', 'route_ids', 'custom_outbounds', 'custom_routes', 'cert_config'] as $field) {
                if (!blank($server->{$field})) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        $field => 'Snell uses a standalone agent; this setting is unsupported.',
                    ]);
                }
            }
        });
    }

    private function normalizeJsonIdList($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = json_last_error() === JSON_ERROR_NONE ? $decoded : [$value];
        }

        if (!is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            fn ($item) => trim((string) $item),
            $value
        ), fn ($item) => $item !== '')));
    }

    public function setGroupIdsAttribute($value): void
    {
        $this->attributes['group_ids'] = json_encode($this->normalizeJsonIdList($value));
    }

    public function setAllowedPlanIdsAttribute($value): void
    {
        $ids = array_filter($this->normalizeJsonIdList($value), fn ($id) => ctype_digit($id) && (int) $id > 0);
        $this->attributes['allowed_plan_ids'] = json_encode(array_values(array_unique(array_map('intval', $ids))));
    }

    public function setSubscriptionLabelIdAttribute($value): void
    {
        $this->attributes['subscription_label_id'] = $value === null ? null : (int) $value;
        $this->unsetRelation('subscriptionLabel');
    }

    public function subscriptionLabel(): BelongsTo
    {
        return $this->belongsTo(SubscriptionLabel::class, 'subscription_label_id');
    }

    public function effectivePlanIds(): ?array
    {
        if ($this->subscription_label_id !== null) {
            // A dangling reference remains restricted; it never falls back to the legacy open rule.
            return array_map('intval', $this->subscriptionLabel?->plan_ids ?? []);
        }
        return $this->plan_restriction_enabled ? array_map('intval', $this->allowed_plan_ids ?? []) : null;
    }

    public function allowsPlan(?int $planId): bool
    {
        $ids = $this->effectivePlanIds();
        return $ids === null || ($planId > 0 && in_array($planId, $ids, true));
    }

    public function scopeForPlan($query, ?int $planId)
    {
        return $query->where(function ($query) use ($planId) {
            $query->where(function ($legacy) use ($planId) {
                $legacy->whereNull('subscription_label_id')->where(function ($legacy) use ($planId) {
                    $legacy->where('plan_restriction_enabled', false);
                    if ($planId > 0) {
                        $legacy->orWhere(function ($restricted) use ($planId) {
                            $restricted->where('plan_restriction_enabled', true)->where(function ($ids) use ($planId) {
                                $ids->whereJsonContains('allowed_plan_ids', $planId)
                                    ->orWhereJsonContains('allowed_plan_ids', (string) $planId);
                            });
                        });
                    }
                });
            });
            if ($planId > 0) {
                $query->orWhereHas('subscriptionLabel', function ($label) use ($planId) {
                    $label->where(function ($ids) use ($planId) {
                        $ids->whereJsonContains('plan_ids', $planId)->orWhereJsonContains('plan_ids', (string) $planId);
                    });
                });
            }
        });
    }

    public function setRouteIdsAttribute($value): void
    {
        $this->attributes['route_ids'] = json_encode($this->normalizeJsonIdList($value));
    }

    public function scopeWhereGroupId($query, $groupId)
    {
        $normalized = trim((string) $groupId);

        return $query->where(function ($query) use ($normalized) {
            $query->whereJsonContains('group_ids', $normalized);

            if (ctype_digit($normalized)) {
                $query->orWhereJsonContains('group_ids', (int) $normalized);
            }
        });
    }

    private const MULTIPLEX_CONFIGURATION = [
        'multiplex' => [
            'type' => 'object',
            'fields' => [
                'enabled' => ['type' => 'boolean', 'default' => false],
                'protocol' => ['type' => 'string', 'default' => 'yamux'],
                'max_connections' => ['type' => 'integer', 'default' => null],
                // 'min_streams' => ['type' => 'integer', 'default' => null],
                // 'max_streams' => ['type' => 'integer', 'default' => null],
                'padding' => ['type' => 'boolean', 'default' => false],
                'brutal' => [
                    'type' => 'object',
                    'fields' => [
                        'enabled' => ['type' => 'boolean', 'default' => false],
                        'up_mbps' => ['type' => 'integer', 'default' => null],
                        'down_mbps' => ['type' => 'integer', 'default' => null],
                    ]
                ]
            ]
        ]
    ];

    private const REALITY_CONFIGURATION = [
        'reality_settings' => [
            'type' => 'object',
            'fields' => [
                'server_name' => ['type' => 'string', 'default' => null],
                'server_port' => ['type' => 'string', 'default' => null],
                'public_key' => ['type' => 'string', 'default' => null],
                'private_key' => ['type' => 'string', 'default' => null],
                'short_id' => ['type' => 'string', 'default' => null],
                'allow_insecure' => ['type' => 'boolean', 'default' => false],
            ]
        ]
    ];

    private const UTLS_CONFIGURATION = [
        'utls' => [
            'type' => 'object',
            'fields' => [
                'enabled' => ['type' => 'boolean', 'default' => false],
                'fingerprint' => ['type' => 'string', 'default' => 'chrome'],
            ]
        ]
    ];

    private const ECH_CONFIGURATION = [
        'ech' => [
            'type' => 'object',
            'fields' => [
                'enabled' => ['type' => 'boolean', 'default' => false],
                'config' => ['type' => 'string', 'default' => null],
                'query_server_name' => ['type' => 'string', 'default' => null],
                'key' => ['type' => 'string', 'default' => null],
                'key_path' => ['type' => 'string', 'default' => null],
                'config_path' => ['type' => 'string', 'default' => null],
            ]
        ]
    ];

    private const TLS_SETTINGS_CONFIGURATION = [
        'type' => 'object',
        'fields' => [
            'server_name' => ['type' => 'string', 'default' => null],
            'allow_insecure' => ['type' => 'boolean', 'default' => false],
            ...self::ECH_CONFIGURATION,
        ]
    ];

    private const TLS_CONFIGURATION = [
        'type' => 'object',
        'fields' => [
            'server_name' => ['type' => 'string', 'default' => null],
            'allow_insecure' => ['type' => 'boolean', 'default' => false],
            ...self::ECH_CONFIGURATION,
        ]
    ];

    private const PROTOCOL_CONFIGURATIONS = [
        self::TYPE_SNELL => [
            'version' => ['type' => 'integer', 'default' => 4],
            'obfs' => ['type' => 'string', 'default' => 'off'],
            'obfs_host' => ['type' => 'string', 'default' => ''],
            'udp' => ['type' => 'boolean', 'default' => false],
        ],
        self::TYPE_TROJAN => [
            'tls' => ['type' => 'integer', 'default' => 1],
            'network' => ['type' => 'string', 'default' => null],
            'network_settings' => ['type' => 'array', 'default' => null],
            'server_name' => ['type' => 'string', 'default' => null],
            'allow_insecure' => ['type' => 'boolean', 'default' => false],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION,
            ...self::REALITY_CONFIGURATION,
            ...self::MULTIPLEX_CONFIGURATION,
            ...self::UTLS_CONFIGURATION
        ],
        self::TYPE_VMESS => [
            'tls' => ['type' => 'integer', 'default' => 0],
            'network' => ['type' => 'string', 'default' => null],
            'rules' => ['type' => 'array', 'default' => null],
            'network_settings' => ['type' => 'array', 'default' => null],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION,
            ...self::MULTIPLEX_CONFIGURATION,
            ...self::UTLS_CONFIGURATION
        ],
        self::TYPE_VLESS => [
            'tls' => ['type' => 'integer', 'default' => 0],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION,
            'flow' => ['type' => 'string', 'default' => null],
            'encryption' => [
                'type' => 'object',
                'default' => null,
                'fields' => [
                    'enabled' => ['type' => 'boolean', 'default' => false],
                    'encryption' => ['type' => 'string', 'default' => null],  // 客户端公钥
                    'decryption' => ['type' => 'string', 'default' => null],   // 服务端私钥
                ]
            ],
            'network' => ['type' => 'string', 'default' => null],
            'network_settings' => ['type' => 'array', 'default' => null],
            ...self::REALITY_CONFIGURATION,
            ...self::MULTIPLEX_CONFIGURATION,
            ...self::UTLS_CONFIGURATION
        ],
        self::TYPE_SHADOWSOCKS => [
            'cipher' => ['type' => 'string', 'default' => null],
            'obfs' => ['type' => 'string', 'default' => null],
            'obfs_settings' => ['type' => 'array', 'default' => null],
            'plugin' => ['type' => 'string', 'default' => null],
            'plugin_opts' => ['type' => 'string', 'default' => null]
        ],
        self::TYPE_HYSTERIA => [
            'version' => ['type' => 'integer', 'default' => 2],
            'bandwidth' => [
                'type' => 'object',
                'fields' => [
                    'up' => ['type' => 'integer', 'default' => null],
                    'down' => ['type' => 'integer', 'default' => null]
                ]
            ],
            'obfs' => [
                'type' => 'object',
                'fields' => [
                    'open' => ['type' => 'boolean', 'default' => false],
                    'type' => ['type' => 'string', 'default' => 'salamander'],
                    'password' => ['type' => 'string', 'default' => null]
                ]
            ],
            'tls' => self::TLS_CONFIGURATION,
            'hop_interval' => ['type' => 'integer', 'default' => null]
        ],
        self::TYPE_TUIC => [
            'version' => ['type' => 'integer', 'default' => 5],
            'congestion_control' => ['type' => 'string', 'default' => 'cubic'],
            'alpn' => ['type' => 'array', 'default' => ['h3']],
            'udp_relay_mode' => ['type' => 'string', 'default' => 'native'],
            'tls' => self::TLS_CONFIGURATION
        ],
        self::TYPE_ANYTLS => [
            'padding_scheme' => [
                'type' => 'array',
                'default' => [
                    "stop=8",
                    "0=30-30",
                    "1=100-400",
                    "2=400-500,c,500-1000,c,500-1000,c,500-1000,c,500-1000",
                    "3=9-9,500-1000",
                    "4=500-1000",
                    "5=500-1000",
                    "6=500-1000",
                    "7=500-1000"
                ]
            ],
            'tls' => self::TLS_CONFIGURATION
        ],
        self::TYPE_SOCKS => [
            'tls' => ['type' => 'integer', 'default' => 0],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION
        ],
        self::TYPE_NAIVE => [
            'tls' => ['type' => 'integer', 'default' => 0],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION
        ],
        self::TYPE_HTTP => [
            'tls' => ['type' => 'integer', 'default' => 0],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION
        ],
        self::TYPE_MIERU => [
            'transport' => ['type' => 'string', 'default' => 'TCP'],
            'traffic_pattern' => ['type' => 'string', 'default' => ''],
            ...self::MULTIPLEX_CONFIGURATION,
        ]
    ];

    private function castValueWithConfig($value, array $config)
    {
        if ($value === null && $config['type'] !== 'object') {
            return $config['default'] ?? null;
        }

        return match ($config['type']) {
            'integer' => (int) $value,
            'boolean' => (bool) $value,
            'string' => (string) $value,
            'array' => (array) $value,
            'object' => is_array($value) ?
            $this->castSettingsWithConfig($value, $config['fields']) :
            $config['default'] ?? null,
            default => $value
        };
    }

    private function castSettingsWithConfig(array $settings, array $configs): array
    {
        $result = [];
        foreach ($configs as $key => $config) {
            $value = $settings[$key] ?? null;
            $result[$key] = $this->castValueWithConfig($value, $config);
        }
        return $result;
    }

    public function getProtocolSettingsAttribute($value)
    {
        $settings = json_decode($value ?? '{}', true) ?? [];
        $configs = self::PROTOCOL_CONFIGURATIONS[$this->type] ?? [];
        return $this->castSettingsWithConfig($settings, $configs);
    }

    public function setProtocolSettingsAttribute($value)
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        $configs = self::PROTOCOL_CONFIGURATIONS[$this->type] ?? [];
        $castedSettings = $this->castSettingsWithConfig($value ?? [], $configs);

        $this->attributes['protocol_settings'] = json_encode($castedSettings);
    }

    public function generateServerPassword(User $user): string
    {
        $uuid = $this->child_rate_enabled
            ? \App\Services\ChildNodeRateService::credential($this, $user)
            : $user->uuid;
        if ($this->type !== self::TYPE_SHADOWSOCKS) {
            return $uuid;
        }


        $cipher = data_get($this, 'protocol_settings.cipher');
        if (!$cipher || !isset(self::CIPHER_CONFIGURATIONS[$cipher])) {
            return $uuid;
        }

        $config = self::CIPHER_CONFIGURATIONS[$cipher];
        // Use parent's created_at if this is a child node
        $serverCreatedAt = $this->parent_id ? $this->parent->created_at : $this->created_at;
        $serverKey = Helper::getServerKey($serverCreatedAt, $config['serverKeySize']);
        $userKey = Helper::uuidToBase64($uuid, $config['userKeySize']);
        return "{$serverKey}:{$userKey}";
    }

    public static function normalizeType(?string $type): string | null
    {
        return $type ? strtolower(self::TYPE_ALIASES[$type] ?? $type) : null;
    }
    
    public static function isValidType(?string $type): bool
    {
        return $type ? in_array(self::normalizeType($type), self::VALID_TYPES, true) : true;
    }

    private function getRuntimeCacheValue(string $name, mixed $default = null): mixed
    {
        foreach ($this->runtimeCacheKeys($name) as $cacheKey) {
            $value = Cache::get($cacheKey);

            if ($value !== null) {
                return $value;
            }
        }

        return $default;
    }

    private function getOwnRuntimeCacheValue(string $name, mixed $default = null): mixed
    {
        foreach ($this->ownRuntimeCacheKeys($name) as $cacheKey) {
            $value = Cache::get($cacheKey);

            if ($value !== null) {
                return $value;
            }
        }

        return $default;
    }

    private function runtimeCacheKeys(string $name): array
    {
        $ownKeys = $this->ownRuntimeCacheKeys($name);

        if (!$this->shouldUseParentRuntimeCache()) {
            return $ownKeys;
        }

        if ($this->child_rate_enabled && in_array($name, ['ONLINE_USER', 'LAST_PUSH_AT'], true)) {
            return array_values(array_unique([...$ownKeys, ...$this->parentRuntimeCacheKeys($name)]));
        }
        return array_values(array_unique([
            ...$this->parentRuntimeCacheKeys($name),
            ...$ownKeys,
        ]));
    }

    private function ownRuntimeCacheKeys(string $name): array
    {
        $type = strtoupper((string) $this->type);
        return [
            CacheKey::get("SERVER_{$type}_{$name}", (int) $this->id),
        ];
    }

    private function parentRuntimeCacheKeys(string $name): array
    {
        $parentId = (int) ($this->parent_id ?? 0);

        if ($parentId <= 0) {
            return [];
        }

        $type = strtoupper((string) $this->type);
        $keys = [];
        $parentType = $this->runtimeParentType();
        if ($parentType !== null) {
            $keys[] = CacheKey::get("SERVER_{$parentType}_{$name}", $parentId);
        }
        $keys[] = CacheKey::get("SERVER_{$type}_{$name}", $parentId);

        return array_values(array_unique($keys));
    }

    private function shouldUseParentRuntimeCache(): bool
    {
        if ((int) ($this->parent_id ?? 0) <= 0) {
            return false;
        }

        if ((bool) ($this->tcp_check_enabled ?? false)) {
            return false;
        }

        $lastCheckAt = Cache::get($this->ownRuntimeCacheKeys('LAST_CHECK_AT')[0]);

        return !$lastCheckAt || (time() - self::CHECK_INTERVAL) >= (int) $lastCheckAt;
    }

    private function runtimeParentType(): ?string
    {
        $parentId = (int) ($this->parent_id ?? 0);
        if ($parentId <= 0) {
            return null;
        }

        if ($this->runtimeParentTypeResolved) {
            return $this->runtimeParentTypeCache;
        }

        $this->runtimeParentTypeResolved = true;

        if ($this->relationLoaded('parent') && $this->parent instanceof self) {
            $this->runtimeParentTypeCache = strtoupper((string) $this->parent->type);
            return $this->runtimeParentTypeCache;
        }

        $type = self::query()
            ->whereKey($parentId)
            ->value('type');

        $this->runtimeParentTypeCache = $type ? strtoupper((string) $type) : null;

        return $this->runtimeParentTypeCache;
    }

    public function getAvailableStatusAttribute(): int
    {
        return self::resolveAvailableStatus($this->last_check_at, $this->last_push_at);
    }

    public function ownAvailableStatus(): int
    {
        return self::resolveAvailableStatus(
            $this->getOwnRuntimeCacheValue('LAST_CHECK_AT'),
            $this->getOwnRuntimeCacheValue('LAST_PUSH_AT')
        );
    }

    private static function resolveAvailableStatus(mixed $lastCheckAt, mixed $lastPushAt): int
    {
        $now = time();
        if (!$lastCheckAt || ($now - self::CHECK_INTERVAL) >= (int) $lastCheckAt) {
            return self::STATUS_OFFLINE;
        }
        if (!$lastPushAt || ($now - self::CHECK_INTERVAL) >= (int) $lastPushAt) {
            return self::STATUS_ONLINE_NO_PUSH;
        }
        return self::STATUS_ONLINE;
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id', 'id');
    }

    public function stats(): HasMany
    {
        return $this->hasMany(StatServer::class, 'server_id', 'id');
    }

    public function gfwChecks(): HasMany
    {
        return $this->hasMany(ServerGfwCheck::class, 'server_id', 'id');
    }

    public function machine(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ServerMachine::class, 'machine_id');
    }

    public function groups()
    {
        return ServerGroup::whereIn('id', $this->group_ids ?? [])->get();
    }

    public function routes()
    {
        return ServerRoute::whereIn('id', $this->route_ids)->get();
    }

    /**
     * 最后检查时间访问器
     */
    protected function lastCheckAt(): Attribute
    {
        return Attribute::make(
            get: function () {
                return $this->getRuntimeCacheValue('LAST_CHECK_AT');
            }
        );
    }

    /**
     * 最后推送时间访问器
     */
    protected function lastPushAt(): Attribute
    {
        return Attribute::make(
            get: function () {
                return $this->getRuntimeCacheValue('LAST_PUSH_AT');
            }
        );
    }

    /**
     * 在线用户数访问器
     */
    protected function online(): Attribute
    {
        return Attribute::make(
            get: function () {
                return $this->getRuntimeCacheValue('ONLINE_USER', 0);
            }
        );
    }

    /**
     * 是否在线访问器
     */
    protected function isOnline(): Attribute
    {
        return Attribute::make(
            get: function () {
                return (time() - 300 > $this->last_check_at) ? 0 : 1;
            }
        );
    }

    /**
     * 缓存键访问器
     */
    protected function cacheKey(): Attribute
    {
        return Attribute::make(
            get: function () {
                return "{$this->type}-{$this->id}-{$this->updated_at}-{$this->is_online}";
            }
        );
    }

    /**
     * 服务器密钥访问器
     */
    protected function serverKey(): Attribute
    {
        return Attribute::make(
            get: function () {
                if ($this->type === self::TYPE_SHADOWSOCKS) {
                    return Helper::getServerKey($this->created_at, 16);
                }
                return null;
            }
        );
    }

    /**
     * 指标指标访问器
     */
    protected function metrics(): Attribute
    {
        return Attribute::make(
            get: function () {
                return $this->getRuntimeCacheValue('METRICS');
            }
        );
    }

    /**
     * 在线连接数访问器
     */
    protected function onlineConn(): Attribute
    {
        return Attribute::make(
            get: function () {
                return $this->metrics['active_connections'] ?? 0;
            }
        );
    }

    /**
     * 负载状态访问器
     */
    protected function loadStatus(): Attribute
    {
        return Attribute::make(
            get: function () {
                return $this->getRuntimeCacheValue('LOAD_STATUS');
            }
        );
    }

    public function getCurrentRate(): float
    {
        if (!$this->rate_time_enable) {
            return (float) $this->rate;
        }

        $now = now()->format('H:i');
        $ranges = $this->rate_time_ranges ?? [];
        $matchedRange = collect($ranges)
            ->first(fn($range) => $now >= $range['start'] && $now <= $range['end']);
        
        return $matchedRange ? (float) $matchedRange['rate'] : (float) $this->rate;
    }
}
