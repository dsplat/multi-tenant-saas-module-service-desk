<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\ServiceDesk\Listeners;

use Illuminate\Support\Facades\Log;
use MultiTenantSaas\Context\TenantContext;
use MultiTenantSaas\Events\MessageReceived;
use MultiTenantSaas\Exceptions\PermissionDeniedException;
use MultiTenantSaas\Modules\Conversation\Models\Conversation;
use MultiTenantSaas\Modules\ServiceDesk\Events\SupportMessageReceived;
use MultiTenantSaas\Modules\ServiceDesk\Services\IdentityBridgeService;
use MultiTenantSaas\Modules\ServiceDesk\Services\ServiceDeskSettings;
use MultiTenantSaas\Modules\ServiceDesk\Services\SupportAgentResolver;
use MultiTenantSaas\Modules\ServiceDesk\Services\SupportSessionService;

/**
 * 客服入站接线：把渠道入站消息接入客服场景
 *
 * 挂框架的 `MessageReceived`（渠道无关的入站总事件），职责四件：
 *   1. **识别**：这条消息是否属于客服场景（渠道 + 会话类型）
 *   2. **初始化**：补齐租户上下文与接待态镜像（新会话默认由 AI 接待）
 *   3. **绑定客服 Agent**：把会话固定到一个「客服 Agent」上（人设与模型档位由它决定）
 *   4. **身份绑定**：若此前有「待绑定」（用户在进入会话事件里带来了 scene 短码），
 *      此刻会话已存在，把身份落到会话上
 *   5. **派发**：发出 SupportMessageReceived，供后续能力挂载
 *
 * 第 3 步为什么在这里而不是事件监听器里：会话由 ConversationRouter 在**首条消息**
 * 时才创建，而 enter_session 事件通常早于首条消息，那时无会话可绑 —— 两块必须分开。
 *
 * 有意**不做**的事（各自有归属，不塞进本监听器）：
 *   - AI 应答 → M1-D，挂 SupportMessageReceived，走队列（webhook 要求收到即 ACK）
 *   - 风险拦截 → M1-F，挂 SupportMessageReceived
 *   - 渠道接待态读取 → M1-E，需给渠道契约加服务态能力
 *
 * 已落库的入站消息提供租户。仅在缺失上下文时临时建立，冲突或已拒绝时停止。
 */
class HandleInboundSupportMessage
{
    public function __construct(
        private readonly SupportSessionService $sessions,
        private readonly IdentityBridgeService $identity,
        private readonly SupportAgentResolver $agents,
        private readonly ServiceDeskSettings $settings,
    ) {}

    public function handle(MessageReceived $event): void
    {
        $channel = $event->channel;

        if (! $this->isSupportChannel($channel)) {
            return;
        }

        $tenantId = (int) $event->message->tenant_id;
        $conversationId = $event->message->conversation_id;
        if ($tenantId <= 0 || $conversationId === null) {
            return;
        }

        try {
            TenantContext::runInTenant($tenantId, function () use ($event, $channel, $tenantId, $conversationId): void {
                $conversation = Conversation::query()
                    ->where('tenant_id', $tenantId)
                    ->find($conversationId);

                if ($conversation === null) {
                    return;
                }

                // 会话初始化（幂等）：写入接待态镜像初始值
                if ((bool) $this->settings->getForConversation($conversation, 'state_sync.enabled', true)) {
                    $this->sessions->ensureSession($conversation);
                }

                // 绑定客服 Agent（幂等）：它的 system_prompt / model_config 决定这条会话的
                // AI 人设与模型档位。未配置客服 Agent 时返回 null，链路回落到内置提示词。
                $this->agents->bindTo($conversation);

                $this->applyPendingIdentity($conversation, $tenantId);

                SupportMessageReceived::dispatch($conversation, $event->message, $channel);
            });
        } catch (PermissionDeniedException $e) {
            Log::warning('[ServiceDesk] 客服入站租户访问被拒绝', [
                'tenant_id' => $tenantId,
                'conversation_id' => $conversationId,
            ]);
        } catch (\Throwable $e) {
            // 消息已落库，记录接线错误，避免阻断原有渠道链路。
            Log::error('[ServiceDesk] 客服入站处理失败', [
                'tenant_id' => $tenantId,
                'conversation_id' => $conversationId,
                'channel' => $channel,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 落身份绑定（若有待绑定）
     *
     * 用户点带参链接进入会话时，短码已在 HandleChannelEvent 里兑换成 user_id 并存为
     * 待绑定；此刻会话刚被创建，是把它落到 conversations.created_by 的时机。
     */
    private function applyPendingIdentity(Conversation $conversation, int $tenantId): void
    {
        $externalConvId = (string) (($conversation->metadata ?? [])['external_conv_id'] ?? '');

        if ($externalConvId === '') {
            return;
        }

        $pending = $this->identity->pending($tenantId, $externalConvId);

        if ($pending === null) {
            return;
        }

        $userId = (int) ($pending['user_id'] ?? 0);

        // 无论绑定成功与否都清掉待绑定：留着只会让后续换人进入时贴回旧绑定。
        // 失败路径（已绑到别人）由 linkConversation 内部记日志。
        $this->identity->linkConversation($conversation, $userId, $pending['source'] ?? null);
        $this->identity->forgetPending($tenantId, $externalConvId);
    }

    /**
     * 是否客服渠道
     *
     * `wechat-kf` = 微信客服（企微接管版），首个场景的唯一入站渠道。
     * 未来接公众号 / 网页客服时在此扩展。
     */
    private function isSupportChannel(string $channel): bool
    {
        return in_array($channel, (array) config('service-desk.channels', []), true);
    }
}
