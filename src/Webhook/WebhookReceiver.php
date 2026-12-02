<?php

declare(strict_types=1);

namespace Rcs\OpenApi\Webhook;

// 兼容「不经 composer、直接 require 本单文件」的用法：确保依赖类已定义。
require_once __DIR__ . '/../PiiDecryptor.php';
require_once __DIR__ . '/WebhookException.php';
require_once __DIR__ . '/WebhookEvent.php';

use Rcs\OpenApi\PiiDecryptor;

/**
 * Webhook 接收端工具：验签 + 防重放 + 解析成 {@see WebhookEvent}。
 *
 * 本类**不包含任何 server 实例**，只负责「拿到原始请求体与请求头之后如何校验与解析」。
 * 起 HTTP 服务是接入方（框架 / php-fpm / 内置 server）的职责，示例见 examples/webhook-server.php。
 *
 * 典型用法（任意框架，把原始 body 与 header 传进来）：
 *   $receiver = new WebhookReceiver($secret, ['piiAesKey' => $piiKey]);
 *   try {
 *       $event = $receiver->parse($rawBody, $headers);   // 验签/校时/解析，失败抛 WebhookException
 *   } catch (WebhookException $e) {
 *       http_response_code(400); return;                 // 拒收，不当作有效事件
 *   }
 *   if ($event->isLeadCreated()) {
 *       $lead = $event->decryptedLead();                 // PII 已解密
 *   }
 *
 * 安全要点：
 *   - 必须用**原始请求体字节**验签，不要先 json_decode 再 re-encode（键序 / 转义会变，签名必失败）。
 *   - 幂等去重由接收方负责：按 $event->id() 记录已处理，重复投递直接 200 ack。
 *   - 校验通过应尽快返回 2xx；耗时处理请异步化，避免服务端因超时判为失败而重试。
 */
class WebhookReceiver
{
    /** @var string 端点签名密钥（whsec_...，管理端创建端点时一次性下发） */
    private $secret;
    /** @var int 时间戳容忍窗口（秒），防重放，默认 ±300 */
    private $tolerance;
    /** @var PiiDecryptor|null 解密线索 PII 用 */
    private $pii;

    /**
     * @param string $secret 端点签名密钥（whsec_...）
     * @param array  $opts   piiAesKey(可选，解密线索 PII)、toleranceSeconds(默认 300)
     */
    public function __construct(string $secret, array $opts = [])
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('缺少 webhook secret');
        }
        $this->secret = $secret;
        $this->tolerance = isset($opts['toleranceSeconds']) ? max(0, (int) $opts['toleranceSeconds']) : 300;
        $this->pii = isset($opts['piiAesKey']) ? new PiiDecryptor($opts['piiAesKey']) : null;
    }

    /**
     * 验签 + 校时 + 解析，返回 WebhookEvent。任一步失败抛 {@see WebhookException}。
     *
     * @param string   $rawBody 原始请求体字节（务必是未反序列化的 body）
     * @param array    $headers 请求头（键大小写不敏感），至少含 X-RCS-Webhook-Timestamp / X-RCS-Webhook-Signature
     * @param int|null $now     当前 unix 秒（测试可注入；默认 time()）
     */
    public function parse(string $rawBody, array $headers, ?int $now = null): WebhookEvent
    {
        $h = self::normalizeHeaders($headers);
        $ts = $h['x-rcs-webhook-timestamp'] ?? '';
        $sig = $h['x-rcs-webhook-signature'] ?? '';
        if ($ts === '' || $sig === '') {
            throw new WebhookException('missing_header', '缺少 X-RCS-Webhook-Timestamp / X-RCS-Webhook-Signature 头');
        }
        if (!$this->verifySignature($rawBody, $ts, $sig)) {
            throw new WebhookException('bad_signature', '签名校验失败（来源不可信或请求体被篡改）');
        }
        if (!$this->checkTimestamp($ts, $now)) {
            throw new WebhookException('stale_timestamp', "时间戳超出容忍窗口（±{$this->tolerance}s），疑似重放");
        }
        $env = json_decode($rawBody, true);
        if (!is_array($env) || !isset($env['id'], $env['type'])) {
            throw new WebhookException('invalid_body', '请求体不是合法的事件信封 JSON');
        }
        return new WebhookEvent($env, $this->pii);
    }

    /** 合作方登录结果使用独立事件格式，返回验签后的原始信封。 */
    public function parsePartnerLogin(string $rawBody, array $headers, ?int $now = null): array
    {
        $h = self::normalizeHeaders($headers);
        $ts = $h['x-rcs-webhook-timestamp'] ?? '';
        $sig = $h['x-rcs-webhook-signature'] ?? '';
        $eventId = $h['x-rcs-webhook-id'] ?? '';
        if (!preg_match('/\A[0-9]{10}\z/', $ts) || !preg_match('/\Av1=[0-9a-fA-F]{64}\z/', $sig) ||
            !$this->checkTimestamp($ts, $now) || !$this->verifySignature($rawBody, $ts, $sig)) {
            throw new WebhookException('bad_signature', '合作方登录回调验签失败');
        }
        $env = json_decode($rawBody, true);
        $status = $env['status'] ?? null;
        $success = $status === 'succeeded' && is_string($env['code'] ?? null) && $env['code'] !== '' &&
            is_string($env['expiresAt'] ?? null) && strtotime($env['expiresAt']) !== false;
        $failed = $status === 'failed' && ($env['error']['code'] ?? null) === 'INVALID_LOGIN';
        if ($eventId === '' || ($env['event'] ?? null) !== 'open_api.login.result' || ($env['version'] ?? null) !== 1 ||
            ($env['eventId'] ?? null) !== $eventId || ($env['requestId'] ?? null) !== $eventId ||
            !is_string($env['partner_id'] ?? null) || $env['partner_id'] === '' || (!$success && !$failed)) {
            throw new WebhookException('invalid_body', '合作方登录回调格式无效');
        }
        return $env;
    }

    /**
     * 便捷入口：直接从 PHP 超全局（php://input + $_SERVER）读取并解析。
     * 仅适用于标准 CGI / php-fpm / 内置 server 环境；框架内请改用 parse()。
     *
     * @param int|null $now 当前 unix 秒（测试可注入）
     */
    public function parseFromGlobals(?int $now = null): WebhookEvent
    {
        $raw = file_get_contents('php://input');
        return $this->parse($raw === false ? '' : $raw, self::serverHeaders(), $now);
    }

    /**
     * 纯验签：HMAC-SHA256(secret, "{timestamp}.{rawBody}") 的十六进制，
     * 与签名头（形如 v1=<hex>）比对。用 hash_equals 防时序侧信道。
     */
    public function verifySignature(string $rawBody, string $timestamp, string $signatureHeader): bool
    {
        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $this->secret);
        $got = preg_replace('/^v1=/', '', trim($signatureHeader));
        if (!preg_match('/^[0-9a-fA-F]+$/', $got) || strlen($got) !== strlen($expected)) {
            return false;
        }
        return hash_equals($expected, strtolower($got));
    }

    /** 时间戳（unix 秒）在 ±tolerance 秒内视为新鲜。非数字直接 false。 */
    public function checkTimestamp($timestamp, ?int $now = null): bool
    {
        if (!is_numeric($timestamp)) {
            return false;
        }
        $now = $now ?? time();
        return abs($now - (int) $timestamp) <= $this->tolerance;
    }

    /** 请求头键统一转小写，值取标量（数组取首个），便于大小写不敏感取值。 */
    private static function normalizeHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $out[strtolower((string) $k)] = is_array($v) ? (string) reset($v) : (string) $v;
        }
        return $out;
    }

    /** 从 $_SERVER 提取 HTTP 请求头（HTTP_X_FOO → X-Foo）。 */
    private static function serverHeaders(): array
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (strncmp($k, 'HTTP_', 5) === 0) {
                $name = str_replace('_', '-', substr($k, 5));
                $headers[$name] = $v;
            }
        }
        return $headers;
    }
}
