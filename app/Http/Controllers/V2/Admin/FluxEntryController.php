<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\Flux\FluxClient;
use App\Services\Flux\FluxEntryManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class FluxEntryController extends Controller
{
    public function __construct(private FluxClient $client, private FluxEntryManager $manager) {}

    private const CONFLICTS = [
        'FLUX_BUSY' => '另一个入口操作正在执行，请稍后再试',
        'FLUX_SOURCE_CHANGED' => 'Flux 地址已更改，请核对面板后重新绑定',
        'FLUX_PARENT_CHANGED' => '父节点已变更，请重新预览',
        'FLUX_BINDINGS_CHANGED' => '绑定已变更，请重新预览',
        'FLUX_SERVER_ALREADY_BOUND' => '节点已由其他入口组管理',
        'FLUX_NYA_SERVER_CONFLICT' => '节点已在 NYA 同步范围内，请先移出',
        'FLUX_PARENT_SERVER' => '仅可绑定具有有效父节点的末级子节点',
        'FLUX_RULE_MISSING_OR_DUPLICATE' => '转发规则缺失或不唯一',
        'FLUX_RULE_TUNNEL_MISMATCH' => '转发不属于所选隧道', 'FLUX_RULE_DISABLED' => '转发未启用',
        'FLUX_RULE_PORT_MISMATCH' => '转发入口端口与节点连接端口不同',
        'FLUX_ADDRESS_NOT_IN_RULE' => '所选地址不在此转发的入口中', 'FLUX_NO_CHANGES' => '当前配置与目标配置相同',
        'FLUX_INVALID_PREVIEW_TOKEN' => '预览凭据无效，请重新预览', 'FLUX_EXPIRED_PREVIEW_TOKEN' => '预览已过期，请重新预览',
        'FLUX_STALE_PREVIEW' => '预览后节点或转发已改变，请重新预览', 'FLUX_ROLLBACK_CONFLICT' => '发布后节点已被修改，未执行回滚',
        'FLUX_BATCH_NOT_LATEST' => '只可回滚当前组最近一次发布', 'FLUX_BATCH_NOT_AVAILABLE' => '此发布记录不可回滚',
        'FLUX_GROUP_NOT_FOUND' => '入口组不存在或已解绑', 'FLUX_SERVER_NOT_FOUND' => '绑定节点不存在',
        'FLUX_SERVER_DISABLED' => '节点已禁用', 'FLUX_DUPLICATE_ENTRY' => '入口地址重复',
        'FLUX_INVALID_ADDRESS' => '入口地址格式错误', 'FLUX_ENTRY_HEALTH_FAILED' => '候选入口探测未通过',
        'FLUX_OPERATION_EXPIRED' => '操作超时，节点配置未修改', 'FLUX_ENTRY_HEALTH_EXPIRED' => '探测结果已过期，请重试',
    ];

    public function callAction($method, $parameters)
    {
        try {
            return parent::callAction($method, $parameters);
        } catch (\RuntimeException $e) {
            $reason = $e->getMessage();
            if (!preg_match('/^(?:Server [0-9]+: )?FLUX_[A-Z_]+(?:: [0-9]+)?(?:; Server [0-9]+: FLUX_[A-Z_]+)*$/D', $reason)) {
                throw $e;
            }
            return $this->fail([409001, $this->describe($reason)]);
        }
    }

    private function describe(string $conflict): string
    {
        return strtr($conflict, self::CONFLICTS + ['Server ' => '节点 #']);
    }

    public function state(): JsonResponse
    {
        return $this->success($this->manager->state() + [
            'configured' => $this->client->configured(),
            'nodes' => Server::query()->where('parent_id', '>', 0)->orderBy('id')
                ->get(['id', 'name', 'parent_id', 'host', 'port', 'entry_points', 'entry_points_enabled'])
                ->map->only(['id', 'name', 'parent_id', 'host', 'port', 'entry_points', 'entry_points_enabled']),
        ]);
    }

    public function refresh(): JsonResponse
    {
        return $this->success(['rules' => $this->rules()]);
    }

    public function connection(): JsonResponse
    {
        return $this->success($this->client->connectionInfo())->header('Cache-Control', 'no-store');
    }

    public function testConnection(): JsonResponse
    {
        return $this->success(['rule_count' => count($this->rules()), 'checked_at' => now()->toIso8601String()])
            ->header('Cache-Control', 'no-store');
    }

    public function bind(Request $request): JsonResponse
    {
        $values = $request->validate([
            'name' => 'required|string|max:100', 'tunnel_id' => 'required|integer|min:1',
            'bindings' => 'required|array|list|min:1|max:100',
            'bindings.*' => 'required|array:server_id,forward_id',
            'bindings.*.server_id' => 'required|integer|min:1|distinct',
            'bindings.*.forward_id' => 'required|integer|min:1|distinct',
        ]);
        return $this->success($this->manager->bind($values, $this->rules()));
    }

    public function unbind(Request $request): JsonResponse
    {
        $id = $request->validate(['group_id' => 'required|integer|min:1'])['group_id'];
        $this->manager->unbind((int) $id);
        return $this->success(['group_id' => (int) $id]);
    }

    public function preview(Request $request): JsonResponse
    {
        return $this->plan($request, false);
    }

    public function publish(Request $request): JsonResponse
    {
        return $this->plan($request, true);
    }

    public function rollback(Request $request): JsonResponse
    {
        $id = $request->validate(['batch_id' => 'required|integer|min:1'])['batch_id'];
        return $this->success($this->manager->rollback((int) $id));
    }

    private function plan(Request $request, bool $publish): JsonResponse
    {
        $values = $request->validate([
            'group_id' => 'required|integer|min:1', 'primary' => 'required|string|max:255',
            'extras' => 'present|array|list|max:20', 'extras.*' => 'required|string|max:255|distinct',
            'mode' => 'required|in:preserve,only,random',
            'token' => $publish ? 'required|string|max:2048' : 'prohibited',
        ]);
        $policy = array_intersect_key($values, array_flip(['primary', 'mode', 'extras']));
        $id = (int) $values['group_id'];
        $rules = $this->rules();
        if ($publish) {
            return $this->success($this->manager->publish($id, $policy, $rules, $values['token']));
        }
        $plan = $this->manager->preview($id, $policy, $rules);
        $plan['conflicts'] = array_map($this->describe(...), $plan['conflicts']);
        return $this->success($plan);
    }

    private function rules(): array
    {
        try {
            return $this->client->rules();
        } catch (Throwable) {
            throw ValidationException::withMessages(['flux' => '读取 Flux 转发失败，请检查服务端连接配置、凭据及接口响应。本次未更新节点。']);
        }
    }
}
