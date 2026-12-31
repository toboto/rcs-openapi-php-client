<?php

declare(strict_types=1);

namespace Rcs\OpenApi\Webhook;

require_once __DIR__ . '/../PiiDecryptor.php';

use Rcs\OpenApi\PiiDecryptor;

/**
 * 一个已验签、已解析的 webhook 事件信封。
 *
 * 信封结构（服务端统一封装）：
 *   {
 *     id:         "<投递ID，也是幂等去重键>",
 *     type:       "credit.changed" | "lead.created" | "outbound_call.finished" |
 *                 "device.offline" | "device.alarm" | "sim.registered",
 *     apiVersion: "1.0",
 *     occurredAt: "<ISO8601>",
 *     account:    { userId: "<RCS 用户ID>" },
 *     data:       { ... }   // 按 type 不同
 *   }
 *
 * 由 {@see WebhookReceiver::parse()} 构造，接收方一般不直接 new。
 */
class WebhookEvent
{
    const TYPE_LEAD_CREATED   = 'lead.created';
    const TYPE_DEVICE_OFFLINE = 'device.offline';
    const TYPE_DEVICE_ALARM   = 'device.alarm';
    const TYPE_CREDIT_CHANGED = 'credit.changed';
    const TYPE_SIM_REGISTERED = 'sim.registered';
    const TYPE_OUTBOUND_CALL_FINISHED = 'outbound_call.finished';

    /** @var array 原始信封 */
    private $envelope;
    /** @var PiiDecryptor|null 解密线索 PII 用（未配置则相关方法抛错） */
    private $pii;

    public function __construct(array $envelope, ?PiiDecryptor $pii = null)
    {
        $this->envelope = $envelope;
        $this->pii = $pii;
    }

    /** 投递 ID，也是幂等去重键（等于 X-RCS-Webhook-Id 头）。接收方应据此去重。 */
    public function id(): string
    {
        return (string) ($this->envelope['id'] ?? '');
    }

    /** 事件类型，如 lead.created。 */
    public function type(): string
    {
        return (string) ($this->envelope['type'] ?? '');
    }

    /** 信封版本，如 1.0。 */
    public function apiVersion(): string
    {
        return (string) ($this->envelope['apiVersion'] ?? '');
    }

    /** 事件发生时刻（ISO8601 字符串）。 */
    public function occurredAt(): string
    {
        return (string) ($this->envelope['occurredAt'] ?? '');
    }

    /** 事件归属的 RCS 用户 ID —— 平台据此区分是哪个下游用户的事件。 */
    public function userId(): string
    {
        return (string) ($this->envelope['account']['userId'] ?? '');
    }

    /** data 负载原样返回（结构随 type 不同）。 */
    public function data(): array
    {
        $d = $this->envelope['data'] ?? null;
        return is_array($d) ? $d : [];
    }

    /** 原始信封（只读副本）。 */
    public function envelope(): array
    {
        return $this->envelope;
    }

    public function isCreditChanged(): bool
    {
        return $this->type() === self::TYPE_CREDIT_CHANGED;
    }

    public function creditChanged(): ?array
    {
        return $this->isCreditChanged() ? $this->data() : null;
    }

    public function isOutboundCallFinished(): bool
    {
        return $this->type() === self::TYPE_OUTBOUND_CALL_FINISHED;
    }

    /** 任务终态快照；PII 仍为密文，非该事件返回 null。 */
    public function outboundCallTask(): ?array
    {
        $task = $this->data()['task'] ?? null;
        return $this->isOutboundCallFinished() && is_array($task) ? $task : null;
    }

    public function isLeadCreated(): bool
    {
        return $this->type() === self::TYPE_LEAD_CREATED;
    }

    public function isDeviceOffline(): bool
    {
        return $this->type() === self::TYPE_DEVICE_OFFLINE;
    }

    public function isDeviceAlarm(): bool
    {
        return $this->type() === self::TYPE_DEVICE_ALARM;
    }

    public function isSimRegistered(): bool
    {
        return $this->type() === self::TYPE_SIM_REGISTERED;
    }

    /**
     * lead.created 的线索对象（含内联 customer，其 PII 为密文）。非该事件返回 null。
     */
    public function lead(): ?array
    {
        if (!$this->isLeadCreated()) {
            return null;
        }
        $lead = $this->data()['lead'] ?? null;
        return is_array($lead) ? $lead : null;
    }

    /**
     * lead.created 的线索对象，并把内联 customer 的 4 个 PII 字段
     * （phoneNumber / name / address / licensePlate）解密为明文。
     * 需在构造 WebhookReceiver 时传入 piiAesKey；未配置则抛 RuntimeException。
     */
    public function decryptedLead(): ?array
    {
        $lead = $this->lead();
        if ($lead === null) {
            return null;
        }
        if (isset($lead['customer']) && is_array($lead['customer'])) {
            if ($this->pii === null) {
                throw new \RuntimeException('未配置 piiAesKey，无法解密线索 PII');
            }
            $lead['customer'] = $this->pii->decryptFields(
                $lead['customer'],
                ['phoneNumber', 'name', 'address', 'licensePlate']
            );
        }
        return $lead;
    }

    /** device.offline / device.alarm / sim.registered 携带的设备对象（无 PII）。其它事件返回 null。 */
    public function device(): ?array
    {
        if (!$this->isDeviceOffline() && !$this->isDeviceAlarm() && !$this->isSimRegistered()) {
            return null;
        }
        $d = $this->data()['device'] ?? null;
        return is_array($d) ? $d : null;
    }

    /**
     * sim.registered 详情：{ device, sim, registeredAt }。非该事件返回 null。
     * sim = { id(=simId), simNumber(ICCID), imsi, phoneNumber(设备上报的卡通常为 null), operator, isActive, createdAt }。
     * 收到后可用 RcsOpenApiClient::updateSimPhoneNumber($device['id'], $sim['id'], $phone) 补录手机号。
     */
    public function simRegistered(): ?array
    {
        if (!$this->isSimRegistered()) {
            return null;
        }
        $sim = $this->data()['sim'] ?? null;
        return [
            'device' => $this->device(),
            'sim' => is_array($sim) ? $sim : null,
            'registeredAt' => $this->data()['registeredAt'] ?? null,
        ];
    }

    /**
     * device.offline 详情：{ device, offlineAt, reason }。
     * reason ∈ disconnected（主动断开）| heartbeat_timeout（心跳超时）。非该事件返回 null。
     */
    public function offline(): ?array
    {
        if (!$this->isDeviceOffline()) {
            return null;
        }
        return [
            'device' => $this->device(),
            'offlineAt' => $this->data()['offlineAt'] ?? null,
            'reason' => $this->data()['reason'] ?? null,
        ];
    }

    /**
     * device.alarm 详情：{ errorType, message, details, occurredAt }。非该事件返回 null。
     */
    public function alarm(): ?array
    {
        if (!$this->isDeviceAlarm()) {
            return null;
        }
        $a = $this->data()['alarm'] ?? null;
        return is_array($a) ? $a : null;
    }
}
