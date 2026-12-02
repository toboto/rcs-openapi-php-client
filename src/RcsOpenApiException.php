<?php

declare(strict_types=1);

namespace Rcs\OpenApi;

/**
 * RCS 开放 API 异常，携带业务 code 与 HTTP status。
 */
class RcsOpenApiException extends \Exception
{
    /** @var string 业务错误码，如 invalid_credentials / token_expired / not_found */
    public $errorCode;
    /** @var int HTTP 状态码 */
    public $status;
    /** @var string|null 请求追踪 ID */
    public $requestId;
    /** @var array|null 任务冲突及字段校验详情 */
    public $details;
    /** @var bool|null */
    public $retryable;

    public function __construct(string $errorCode, string $message, int $status, ?string $requestId = null, ?array $details = null, ?bool $retryable = null)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->status = $status;
        $this->requestId = $requestId;
        $this->details = $details;
        $this->retryable = $retryable;
    }
}
