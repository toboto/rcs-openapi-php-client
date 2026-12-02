<?php

declare(strict_types=1);

namespace Rcs\OpenApi\Webhook;

/**
 * Webhook 校验 / 解析失败。
 *
 * $reason 便于接收方按类型处置（返回不同 4xx、记不同日志）：
 *   - missing_header  ：缺少签名 / 时间戳头
 *   - bad_signature   ：HMAC 签名不匹配（来源不可信或被篡改）
 *   - stale_timestamp ：时间戳超出容忍窗口（疑似重放）
 *   - invalid_body    ：请求体不是合法的事件信封 JSON
 *
 * 收到本异常时应拒收该请求（返回 4xx），不要当作有效事件处理。
 */
class WebhookException extends \Exception
{
    /** @var string 失败原因分类，见类注释 */
    public $reason;

    public function __construct(string $reason, string $message)
    {
        parent::__construct($message);
        $this->reason = $reason;
    }
}
