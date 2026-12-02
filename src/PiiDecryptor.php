<?php

declare(strict_types=1);

namespace Rcs\OpenApi;

/**
 * PII 密文解密器（enc:v1: AES-256-GCM）。
 *
 * 拉取接口返回的客户字段、webhook 推送信封里 lead 的内联客户字段，都用同一把
 * OPEN_API_PII_AES_KEY 加密。抽成独立类，让 RcsOpenApiClient 与 Webhook\WebhookReceiver
 * 复用同一份解密逻辑，避免密文格式在两处分叉。
 *
 * 密文格式：`enc:v1:` + base64( iv[12] || ciphertext || tag[16] )，AES-256-GCM。
 */
class PiiDecryptor
{
    /** @var string 32 字节原始密钥 */
    private $key;

    /** @param string $piiAesKey 64 位 hex 或 base64 编码的 32 字节密钥 */
    public function __construct(string $piiAesKey)
    {
        $this->key = self::parseKey($piiAesKey);
    }

    /**
     * 解密单个 PII 密文字段（enc:v1:...）。
     * 非密文（不带前缀）原样返回；null 返回 null。
     */
    public function decrypt(?string $encoded): ?string
    {
        if ($encoded === null) {
            return null;
        }
        $prefix = 'enc:v1:';
        if (strncmp($encoded, $prefix, strlen($prefix)) !== 0) {
            return $encoded;
        }
        $raw = base64_decode(substr($encoded, strlen($prefix)), true);
        if ($raw === false || strlen($raw) < 12 + 16) {
            throw new \RuntimeException('PII 密文格式非法');
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, -16);
        $ciphertext = substr($raw, 12, strlen($raw) - 12 - 16);
        $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new \RuntimeException('PII 解密失败（密钥错误或密文被篡改）');
        }
        return $plain;
    }

    /**
     * 就地解密数组里指定的多个字段（存在且非 null 才解密），返回新数组。
     *
     * @param array    $obj
     * @param string[] $fields
     */
    public function decryptFields(array $obj, array $fields): array
    {
        foreach ($fields as $f) {
            if (array_key_exists($f, $obj) && $obj[$f] !== null) {
                $obj[$f] = $this->decrypt($obj[$f]);
            }
        }
        return $obj;
    }

    /** 解析 piiAesKey（hex64 或 base64）为 32 字节原始密钥。 */
    public static function parseKey(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/^[0-9a-fA-F]{64}$/', $raw)) {
            $key = hex2bin($raw);
        } else {
            $key = base64_decode($raw, true);
        }
        if ($key === false || strlen($key) !== 32) {
            throw new \InvalidArgumentException('piiAesKey 必须是 32 字节（hex64 或 base64）');
        }
        return $key;
    }
}
