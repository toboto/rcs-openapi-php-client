<?php

declare(strict_types=1);

namespace Rcs\OpenApi;

// 兼容「不经 composer、直接 require 本单文件」的用法：确保依赖类已定义。
// 在 composer PSR-4 环境下 require_once 幂等，不与自动加载冲突。
require_once __DIR__ . '/RcsOpenApiException.php';
require_once __DIR__ . '/PiiDecryptor.php';
require_once __DIR__ . '/Campaign/LeadIntakeRule.php';

/**
 * RCS 开放 API 客户端。
 *
 * 用法：
 *   $client = new RcsOpenApiClient([
 *     'baseUrl'     => 'https://rcs.example.com',
 *     'accessKeyId' => 'AK...',
 *     'secretKey'   => '...',
 *     'piiAesKey'   => '<64位hex 或 base64>', // 可选，用于解密 PII
 *   ]);
 *   $client->authenticate();
 *   $list = $client->listCustomers(['pageSize' => 20]);
 *   $phone = $client->decryptPii($list['items'][0]['phoneNumber']);
 *
 * 依赖：ext-curl、ext-openssl、ext-json（PHP 7.3+；AES-256-GCM 需 OpenSSL ≥1.1）。
 */
class RcsOpenApiClient
{
    /** @var string */
    private $baseUrl;
    /** @var string|null */
    private $accessKeyId;
    /** @var string|null */
    private $secretKey;
    /** @var PiiDecryptor|null PII 解密器（配置了 piiAesKey 才有） */
    private $pii;
    /** @var string|null */
    private $accessToken;
    /** @var int 请求超时（秒） */
    private $timeout;
    /** @var array|null 合作方后端凭证 */
    private $partnerLogin;
    /** @var array|null 三方 SSO 后端 origin 与独立凭证 */
    private $delegatedSso;
    /** @var array|null 合作方计费后端 origin 与独立凭证 */
    private $partnerCredit;

    /**
     * @param array $config baseUrl(必填)、accessKeyId、secretKey、piiAesKey、accessToken、timeout、delegatedSso、partnerCredit（各自配置 origin/clientId/clientSecret）
     */
    public function __construct(array $config)
    {
        if (empty($config['baseUrl'])) {
            throw new \InvalidArgumentException('缺少 baseUrl');
        }
        $this->baseUrl = rtrim($config['baseUrl'], '/');
        $this->accessKeyId = $config['accessKeyId'] ?? null;
        $this->secretKey = $config['secretKey'] ?? null;
        $this->accessToken = $config['accessToken'] ?? null;
        $this->timeout = $config['timeout'] ?? 15;
        $this->partnerCredit = $config['partnerCredit'] ?? null;
        $this->partnerLogin = $config['partnerLogin'] ?? null;
        $this->delegatedSso = $config['delegatedSso'] ?? null;
        $this->pii = isset($config['piiAesKey']) ? new PiiDecryptor($config['piiAesKey']) : null;
    }

    /**
     * 用 AK/SK 换取 72h token 并缓存，返回 token。
     */
    public function authenticate(): string
    {
        if (!$this->accessKeyId || !$this->secretKey) {
            throw new \InvalidArgumentException('缺少 accessKeyId / secretKey');
        }
        $data = $this->request('POST', '/auth/token', [], [
            'accessKeyId' => $this->accessKeyId,
            'secretKey' => $this->secretKey,
        ], false);
        $this->accessToken = $data['accessToken'];
        return $this->accessToken;
    }

    public function sendPartnerLoginSms(string $phone): array
    {
        return $this->postWithPartnerAuth('/auth/partner-login/sms/send', ['phone' => $phone]);
    }

    /** input 为 password 或 sms 登录字段；同一次请求重试时复用幂等键。 */
    public function submitPartnerLogin(array $input, string $idempotencyKey): array
    {
        $body = array_intersect_key($input, array_flip(['method', 'username', 'password', 'phone', 'challengeId', 'code']));
        return $this->postWithPartnerAuth('/auth/partner-login', $body, $idempotencyKey);
    }

    /**
     * 返回业务令牌。调用方为每个用户单独保存令牌。
     *
     * @return array{accessToken: string, tokenType: 'Bearer', expiresIn: int, refreshesRemaining?: int}
     */
    public function exchangePartnerLoginCode(string $code): array
    {
        return $this->postWithPartnerAuth('/auth/partner-login/exchange', ['code' => $code]);
    }

    private function postWithPartnerAuth(string $path, array $body, ?string $key = null): array
    {
        $credentials = $this->partnerLogin;
        foreach (['partnerId', 'clientId', 'clientSecret'] as $field) {
            if (!is_string($credentials[$field] ?? null) || $credentials[$field] === '') {
                throw new \InvalidArgumentException('缺少合作方登录凭证');
            }
        }
        if (strtolower((string) parse_url($this->baseUrl, PHP_URL_SCHEME)) !== 'https') {
            throw new \InvalidArgumentException('合作方登录必须使用 HTTPS');
        }
        $headers = ['Authorization: Basic ' . base64_encode($credentials['clientId'] . ':' . $credentials['clientSecret'])];
        if ($key !== null) {
            if (!preg_match('/\A[A-Za-z0-9._:-]{8,128}\z/', $key)) {
                throw new \InvalidArgumentException('幂等键格式不正确');
            }
            $headers[] = 'Idempotency-Key: ' . $key;
        }
        $body['partner_id'] = $credentials['partnerId'];
        return $this->request('POST', $path, [], $body, false, [], $headers);
    }

    /** 客户系统后端申请三方 SSO，不会自动启动浏览器。 */
    public function createDelegatedSsoRequest(array $input): array
    {
        $body = array_intersect_key($input, array_flip([
            'platformPartnerId', 'merchantId', 'externalUserId', 'merchantRole',
            'intent', 'mode', 'state', 'launchChallenge', 'onboarding',
        ]));
        return $this->requestDelegatedSso('POST', '/requests', $body);
    }

    /** 客户系统后端补查所属申请。requestId 必须是 VAS 返回的小写字母数字编号。 */
    public function getDelegatedSsoRequest(string $requestId): array
    {
        if (!preg_match('/\A[a-z0-9]{1,128}\z/', $requestId)) {
            throw new \InvalidArgumentException('requestId 必须是 1–128 位小写字母数字编号');
        }
        return $this->requestDelegatedSso('GET', '/requests/' . $requestId);
    }

    /**
     * 行业平台后端兑换一次性完成码。开通业务数据访问后，同一次兑换也返回业务令牌。
     *
     * @return array{requestId: string, status: string, outcome: string, ownerPartnerId: string, merchantId: string,
     *     externalUserId: string, bindingId: string, accessToken?: string,
     *     tokenType?: 'Bearer', expiresIn?: int, refreshesRemaining?: int}
     */
    public function exchangeDelegatedSsoCompletion(array $input): array
    {
        $body = [];
        foreach (['requestId', 'transactionId', 'completionCode'] as $field) {
            if (!is_string($input[$field] ?? null) || trim($input[$field]) === '') {
                throw new \InvalidArgumentException($field . ' 必填且必须是字符串');
            }
            $body[$field] = $input[$field];
        }
        return $this->requestDelegatedSso('POST', '/completions/exchange', $body);
    }

    /**
     * 刷新合作方 API 登录或三方 SSO 签发的业务令牌。重试时复用原令牌和幂等键。
     *
     * @return array{accessToken: string, tokenType: 'Bearer', expiresIn: int, refreshesRemaining: int}
     */
    public function refreshAccessToken(string $accessToken, string $idempotencyKey): array
    {
        if (trim($accessToken) === '') {
            throw new \InvalidArgumentException('缺少 accessToken');
        }
        if (!preg_match('/\A[A-Za-z0-9._:-]{8,128}\z/', $idempotencyKey)) {
            throw new \InvalidArgumentException('幂等键格式不正确');
        }
        if (!self::isHttpsOrigin($this->baseUrl)) {
            throw new \InvalidArgumentException('业务令牌刷新要求 HTTPS 根地址');
        }
        $useDelegatedCredentials = is_array($this->delegatedSso) &&
            (isset($this->delegatedSso['clientId']) || isset($this->delegatedSso['clientSecret']));
        $authorization = $useDelegatedCredentials
            ? self::basicAuthorization($this->delegatedSso, 'delegatedSso')
            : self::basicAuthorization($this->partnerLogin, 'partnerLogin');
        return $this->sendRequest('POST', $this->baseUrl . '/api/open/v1/auth/refresh', [
            'Accept: application/json', $authorization, 'Idempotency-Key: ' . $idempotencyKey,
        ], ['accessToken' => $accessToken], false, [], static function (array $data): bool {
            return self::isBusinessAccessToken($data);
        });
    }

    /** 行业平台后端校验会话；只有 active === true 才返回成功。 */
    public function validateDelegatedSsoSession(string $requestId): array
    {
        return $this->requestDelegatedSso('POST', '/sessions/validate', ['requestId' => $requestId]);
    }

    public function getCreditAccount(): array
    {
        return $this->request('GET', '/credit/account');
    }

    public function getCreditCatalog(): array
    {
        return $this->request('GET', '/credit/catalog');
    }

    public function listCreditHistory(array $params = []): array
    {
        return $this->request('GET', '/credit/history', $params);
    }

    public function listCreditOrders(array $params = []): array
    {
        return $this->request('GET', '/credit/orders', $params);
    }

    public function getPartnerCreditCatalog(string $merchantId): array
    {
        return $this->postPartnerCredit('/catalog', ['merchantId' => $merchantId]);
    }

    public function createPartnerCreditOrder(array $input): array
    {
        self::requireCreditField($input, 'planId');
        if (!is_string($input['requestKey'] ?? null) || !preg_match('/\A[A-Za-z0-9._:-]{8,100}\z/', $input['requestKey'])) {
            throw new \InvalidArgumentException('requestKey 必须为 8 至 100 位字母、数字或 . _ : -');
        }
        if (!is_int($input['expectedVersion'] ?? null) || $input['expectedVersion'] < 1) {
            throw new \InvalidArgumentException('expectedVersion 必须为正整数');
        }
        if (!in_array($input['channel'] ?? null, ['wechat', 'alipay'], true)) {
            throw new \InvalidArgumentException('channel 必须为 wechat 或 alipay');
        }
        if (array_key_exists('amountCents', $input)) {
            $amount = $input['amountCents'];
            if (!is_int($amount) || $amount < 1000 || $amount > 100000000 || $amount % 100 !== 0) {
                throw new \InvalidArgumentException('amountCents 以分为单位，须为 1000 至 100000000 之间的整数且为 100 的倍数');
            }
        }
        return $this->postPartnerCredit('/orders', $input);
    }

    public function getPartnerCreditOrderStatus(array $input): array
    {
        self::requireCreditField($input, 'orderId');
        return $this->postPartnerCredit('/order-status', $input);
    }

    public function cancelPartnerCreditOrder(array $input): array
    {
        self::requireCreditField($input, 'orderId');
        return $this->postPartnerCredit('/order-cancel', $input);
    }

    private static function requireCreditField(array $body, string $field): void
    {
        $value = $body[$field] ?? null;
        if (!is_string($value) || !preg_match('/\S/u', $value) || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new \InvalidArgumentException($field . ' 必须为非空字符串且不含控制字符');
        }
    }

    private function postPartnerCredit(string $path, array $body): array
    {
        self::requireCreditField($body, 'merchantId');
        $authorization = self::basicAuthorization($this->partnerCredit, 'partnerCredit');
        $origin = $this->partnerCredit['origin'] ?? null;
        if (!is_string($origin) || !self::isHttpsOrigin($origin)) {
            throw new \InvalidArgumentException('partnerCredit.origin 必须是 HTTPS 根地址');
        }
        $url = rtrim($origin, '/') . '/api/partner/v1/sso/credit' . $path;
        return $this->sendRequest('POST', $url, ['Accept: application/json', $authorization], $body, false, []);
    }

    private static function basicAuthorization($config, string $label): string
    {
        if (!is_array($config)) {
            throw new \InvalidArgumentException('缺少 ' . $label . ' 后端配置');
        }
        foreach (['clientId', 'clientSecret'] as $field) {
            if (!is_string($config[$field] ?? null) || $config[$field] === '') {
                throw new \InvalidArgumentException('缺少 ' . $label . '.' . $field);
            }
        }
        if (strpos($config['clientId'], ':') !== false ||
            preg_match('/[\x00-\x1f\x7f]/', $config['clientId'] . $config['clientSecret'])) {
            throw new \InvalidArgumentException($label . ' Basic 凭证格式不正确');
        }
        return 'Authorization: Basic ' . base64_encode($config['clientId'] . ':' . $config['clientSecret']);
    }

    private function requestDelegatedSso(string $method, string $path, ?array $body = null): array
    {
        $authorization = self::basicAuthorization($this->delegatedSso, 'delegatedSso');
        $origin = $this->delegatedSso['origin'] ?? null;
        if (!is_string($origin) || $origin === '') {
            throw new \InvalidArgumentException('缺少 delegatedSso.origin');
        }
        if (!self::isHttpsOrigin($origin)) {
            throw new \InvalidArgumentException('delegatedSso.origin 必须是 HTTPS 根地址，不含用户信息、路径、query 或 fragment');
        }
        $url = rtrim($origin, '/') . '/api/partner/v1/delegated-sso' . $path;
        $headers = ['Accept: application/json', $authorization];
        return $this->sendRequest($method, $url, $headers, $body, false, [], static function (array $data) use ($path): bool {
            if (!is_string($data['requestId'] ?? null) || trim($data['requestId']) === '') {
                return false;
            }
            if ($path === '/sessions/validate') {
                return ($data['active'] ?? null) === true;
            }
            if ($path === '/completions/exchange' &&
                array_intersect(array_keys($data), ['accessToken', 'tokenType', 'expiresIn', 'refreshesRemaining'])) {
                return self::isBusinessAccessToken($data);
            }
            return true;
        });
    }

    private static function isHttpsOrigin(string $origin): bool
    {
        $parts = parse_url($origin);
        return filter_var($origin, FILTER_VALIDATE_URL) && $parts &&
            strtolower($parts['scheme'] ?? '') === 'https' && !empty($parts['host']) && strpbrk($origin, '?#') === false &&
            !preg_match('/[\x00-\x20\x7f\\\\]/', $origin) &&
            !array_key_exists('user', $parts) && !array_key_exists('pass', $parts) &&
            !array_key_exists('query', $parts) && !array_key_exists('fragment', $parts) &&
            in_array($parts['path'] ?? '', ['', '/'], true);
    }

    private static function isBusinessAccessToken(array $data): bool
    {
        return is_string($data['accessToken'] ?? null) && trim($data['accessToken']) !== '' &&
            ($data['tokenType'] ?? null) === 'Bearer' && is_int($data['expiresIn'] ?? null) && $data['expiresIn'] > 0 &&
            is_int($data['refreshesRemaining'] ?? null) && $data['refreshesRemaining'] >= 0;
    }

    public function setAccessToken(string $token): void
    {
        $this->accessToken = $token;
    }

    /** @param array $params page/pageSize/q/intentLevel/status/doNotDisturb(true|false 免打扰筛选) */
    public function listCustomers(array $params = []): array
    {
        return $this->request('GET', '/customers', $params);
    }

    /** 获取当前令牌对应的用户资料及适用的合作方绑定。 */
    public function getCurrentUser(): array
    {
        return $this->request('GET', '/users/me');
    }

    public function getCustomer(string $id): array
    {
        return $this->request('GET', '/customers/' . rawurlencode($id));
    }

    /**
     * 导入客户，phoneNumber/name 必填；归属由凭证决定。
     * PII 输入为明文。externalBatchId 由 Partner 管理；成功新增/更新登记批次，跳过不登记。
     * skipExisting=true 保留并跳过；明确false更新本人同号客户；省略严格创建，已有则409。
     * customFields 用中文名称或 fieldKey，类型与服务端定义一致。
     */
    public function createCustomer(array $input): array
    {
        return $this->request('POST', '/customers', [], $input);
    }

    /** 创建、更新、跳过或重放同一行，以服务端最终结果为准；网络失败后沿用原键和原请求体。 */
    public function createCustomerIdempotent(array $input, string $idempotencyKey): array
    {
        if (!preg_match('/\A[!-~](?:[ -~]{0,126}[!-~])?\z/', $idempotencyKey)) {
            throw new \InvalidArgumentException('Idempotency-Key 须为 1～128 位可打印 ASCII 字符，首尾不能有空格');
        }
        return $this->request('POST', '/customers', [], $input, true, [], ['Idempotency-Key: ' . $idempotencyKey]);
    }

    /** 只读预检，creatable/updatable均可导入，返回errors与可选非阻断warnings。 */
    public function validateCustomerImport(array $input): array
    {
        return $this->request('POST', '/customers/validate', [], $input);
    }

    /**
     * 编辑基础资料、自定义字段及免打扰；仅修改提供的字段。
     * null/空串清空可空字段，tags=[] 清空标签；name/phoneNumber 不可清空。
     * age 为整数或 null；未知字段/非法类型抛 422，越权或不存在抛 404。
     *
     * @param array $patch 例如 ['notes' => '资料更新', 'customFields' => ['保险到期日' => '2027-10-22']]
     * @return array 编辑后的客户详情（PII 仍加密，可用 decryptCustomer 解密）
     */
    public function updateCustomer(string $id, array $patch): array
    {
        return $this->request('PATCH', '/customers/' . rawurlencode($id), [], $patch);
    }

    /**
     * 便捷方法：设置/取消客户免打扰。
     * 开启（$doNotDisturb=true）时 $reason 必填（本地先行校验，避免无谓的 422 往返）。
     * 关闭时忽略 $reason，服务端会清空原因。
     *
     * @return array 编辑后的客户详情
     */
    public function setDoNotDisturb(string $id, bool $doNotDisturb, ?string $reason = null): array
    {
        $patch = ['doNotDisturb' => $doNotDisturb];
        if ($doNotDisturb) {
            if ($reason === null || trim($reason) === '') {
                throw new \InvalidArgumentException('设置免打扰时必须提供原因 reason');
            }
            $patch['dndReason'] = $reason;
        }
        return $this->updateCustomer($id, $patch);
    }

    /** 提交单客户异步任务；externalRef 必传，SDK 不重试写入或更换业务单号。 */
    public function createOutboundCall(array $input): array
    {
        return $this->request('POST', '/outbound-calls', [], $input);
    }

    public function getOutboundCallTask(string $taskId): array
    {
        return $this->request('GET', '/outbound-calls/' . rawurlencode($taskId));
    }

    /** @param array $params campaignId/status/externalRef/from/to/page/pageSize */
    public function listOutboundCalls(array $params = []): array
    {
        return $this->request('GET', '/outbound-calls', $params);
    }

    /** @param array $params page/pageSize/q/status */
    public function listAgents(array $params = []): array
    {
        return $this->request('GET', '/agents', $params);
    }

    public function getAgent(string $id): array
    {
        return $this->request('GET', '/agents/' . rawurlencode($id));
    }

    /**
     * 创建当前账号主体，主体名称和别称分别填写，均为必填且不互相代填。
     * @param array{storeName:string,aliasName:string,storeAddress:string,entityType:string,name:string,openTime?:?string,closeTime?:?string,storePhone?:?string} $input
     * 文本最多 200 字；必填字段清理空白后须有值，否则服务端返回 422。
     */
    public function createAgent(array $input): array
    {
        return $this->request('POST', '/agents', [], $input);
    }

    /** 归档当前账号主体。未结束的营销计划引用时抛 409。 */
    public function deleteAgent(string $id): void
    {
        $this->request('DELETE', '/agents/' . rawurlencode($id));
    }

    /** @param array $params page/pageSize/q/status/scenarioId/scenarioName/scenarioAlias */
    public function listCampaigns(array $params = []): array
    {
        return $this->request('GET', '/campaigns', $params);
    }

    public function getCampaign(string $id): array
    {
        return $this->request('GET', '/campaigns/' . rawurlencode($id));
    }

    /** 查询营销计划各轮次共用的短信规则及设备能力。 */
    public function getCampaignSmsRule(string $id): array
    {
        return $this->request('GET', '/campaigns/' . rawurlencode($id) . '/sms-rule');
    }

    /** 保存完整规则，包含 enabled、outcomes 和 template。 */
    public function updateCampaignSmsRule(string $id, array $rule): array
    {
        return $this->request('PATCH', '/campaigns/' . rawurlencode($id) . '/sms-rule', [], $rule);
    }

    /** @param array $params page/pageSize/view/search/conditions；conditions 为 JSON 字符串。 */
    public function listCampaignAudience(string $id, array $params = []): array
    {
        return $this->request('GET', '/campaigns/' . rawurlencode($id) . '/audience', $params);
    }

    /** @param string[] $externalImportBatchIds 同一 Partner 的批次号。 */
    public function attachCampaignImportBatches(string $id, array $externalImportBatchIds, string $requestKey): array
    {
        return $this->request('POST', '/campaigns/' . rawurlencode($id) . '/audience', [], [
            'action' => 'attachImports',
            'externalImportBatchIds' => array_values($externalImportBatchIds),
            'requestKey' => $requestKey,
        ]);
    }

    public function getCampaignAudienceOperation(string $id, string $operationId): array
    {
        return $this->request('GET', '/campaigns/' . rawurlencode($id) . '/audience/operations/' . rawurlencode($operationId));
    }

    /** $action 支持 continue、cancel 或 retry。调用方根据回执决定下一步。 */
    public function processCampaignAudienceOperation(string $id, string $operationId, string $action): array
    {
        return $this->request('POST', '/campaigns/' . rawurlencode($id) . '/audience/operations/' . rawurlencode($operationId), [], [
            'action' => $action,
        ]);
    }

    /**
     * 修改营销计划。两类字段：
     *   - 普通字段：name(≤100，不可为空)/description(≤500 或 null 清除)/
     *     startDate(YYYY-MM-DD，不可为空)/endDate(YYYY-MM-DD 或 null 清除)/
     *     campaignInfo(≤500 或 null)/
     *     workTimeWindows(≤5段 [{start,end}] HH:MM、start<end、不重叠)/
     *     blockWeekends/blockHolidays(bool)/callPriority(0低/1普通/2重要/3最高)/
     *     dailyCallLimit(≥1 或 null 不限)。
     *   - status 目标态：active/paused/completed/cancelled —— 服务端按当前状态映射到状态机
     *     （草稿→active=发布、active↔paused=暂停/恢复、→completed/cancelled=完成/取消）。
     *     非法转换（如终态改回 active、草稿直接 paused）返回 422。
     *   - leadIntakeRule：线索纳入规则（见 Campaign\LeadIntakeRule）。对象=整体替换，
     *     null=删除自定义规则、恢复系统默认（营销结果=成功即纳入）。只影响之后的通话。
     *     便捷方法 setCampaignLeadIntakeRule() / resetCampaignLeadIntakeRule()。
     *
     * 字段全部可选，不传即保持原值；出现任何非白名单字段整个请求 422；至少需 1 个可编辑字段。
     * 日期约束：startDate 不得晚于 endDate（按自然日比较，同日合法）；只改其一时服务端与
     * 库中现值比对。改动任一日期会触发下次执行时间重算。只能改本账号名下的计划。
     *
     * @param array $patch 上述字段任意组合（如 ['dailyCallLimit' => 200, 'status' => 'paused']）
     * @return array 修改后的营销计划详情
     */
    public function updateCampaign(string $id, array $patch): array
    {
        return $this->request('PATCH', '/campaigns/' . rawurlencode($id), [], $patch);
    }

    /**
     * 便捷方法：重命名营销计划。
     * @return array 修改后的营销计划详情
     */
    public function renameCampaign(string $id, string $name): array
    {
        return $this->updateCampaign($id, ['name' => $name]);
    }

    /**
     * 便捷方法：切换营销计划状态（发布/暂停/恢复/完成/取消）。
     * @param string $target active|paused|completed|cancelled
     * @return array 修改后的营销计划详情
     */
    public function setCampaignStatus(string $id, string $target): array
    {
        return $this->updateCampaign($id, ['status' => $target]);
    }

    /** 按后台“立即触发”规则提交调度。返回更新后的计划，超时请先回查计划和轮次。 */
    public function triggerCampaign(string $id): array
    {
        return $this->request('POST', '/campaigns/' . rawurlencode($id) . '/trigger');
    }

    /**
     * 便捷方法：整体替换营销计划的线索纳入规则。
     *
     * @param array $leadIntakeRule LeadIntakeRule::rules(...) 的产物 ['rules' => [...]]，
     *                              也接受直接传规则列表（[rule, rule, ...]，自动包一层 rules）。
     *                              本地先按服务端口径校验，不合法抛 \InvalidArgumentException。
     * @return array 修改后的营销计划详情（含 leadIntakeRule）
     */
    public function setCampaignLeadIntakeRule(string $id, array $leadIntakeRule): array
    {
        $rules = array_key_exists('rules', $leadIntakeRule) ? $leadIntakeRule['rules'] : $leadIntakeRule;
        if (!is_array($rules)) {
            throw new \InvalidArgumentException('leadIntakeRule.rules 必须是数组');
        }
        $body = Campaign\LeadIntakeRule::rules(...array_values($rules));
        return $this->updateCampaign($id, ['leadIntakeRule' => $body]);
    }

    /**
     * 便捷方法：删除营销计划的自定义线索纳入规则，恢复系统默认（营销结果=成功即纳入）。
     * @return array 修改后的营销计划详情（leadIntakeRule.isDefault=true）
     */
    public function resetCampaignLeadIntakeRule(string $id): array
    {
        return $this->updateCampaign($id, ['leadIntakeRule' => null]);
    }

    /**
     * 创建营销计划。创建后处于 draft（草稿）状态，不会自动执行；
     * 需再调 setCampaignStatus($id, 'active') 发布。
     *
     * $input 字段：
     *   - name(必填) / description
     *   - scenarioName(必填)：精确匹配已有场景（不自动创建）；不存在 404、同名歧义 409
     *   - scenarioTemplateAlias：交叉检验——匹配到的场景必须来自该模板，不一致 422
     *   - campaignInfo(≤500字) / agentId(缺省取最后创建的 active 主体) / subjectReferenceField
     *   - recurrenceType(必填)：once|daily（第一期仅这两种）
     *   - startDate(必填) / endDate(daily 必填，须 ≥ startDate)
     *   - workTimeWindows(必填)：[{start,end}] HH:MM，1-5 段、start<end、不重叠
     *   - blockWeekends / blockHolidays(bool) / dailyCallLimit(≥1 或 null) / callPriority(0-3)
     *   - leadIntakeRule：线索纳入规则（见 Campaign\LeadIntakeRule::rules()）。缺省=系统默认规则
     *     「营销结果=成功即纳入」；业务上通常还要纳入「待定」等结果，建议建计划时就显式给。
     *     与计划同一事务写入；source=extract 条件引用的 fieldKey 必须是场景已定义的提取字段，否则 422。
     *
     * @return array 计划摘要（含 id、status=draft、scenarioId、agentIds、leadIntakeRule 等）
     */
    public function createCampaign(array $input): array
    {
        return $this->request('POST', '/campaigns', [], $input);
    }

    /** 创建固定名单草稿。可选 audience 提供名单配置。 */
    public function createFixedAudienceCampaign(array $input): array
    {
        if (array_key_exists('audienceMode', $input) && $input['audienceMode'] !== 'manual') {
            throw new \InvalidArgumentException('固定名单的 audienceMode 必须为 manual');
        }
        $input['audienceMode'] = 'manual';
        return $this->createCampaign($input);
    }

    /**
     * 删除营销计划（仅本账号名下）。
     * 状态门：仅 draft/completed/cancelled 可删；进行中（active/running/paused）
     * 抛 409 conflict——需先 setCampaignStatus($id, 'completed'|'cancelled') 再删。
     * 不存在 / 不属于本账号统一抛 404（与 deleteMarketingLead 的幂等 204 语义不同，便于发现传错 id）。
     * 计划的轮次、外呼名单等子表级联清除。
     */
    public function deleteCampaign(string $id): void
    {
        $this->request('DELETE', '/campaigns/' . rawurlencode($id));
    }

    /** @param array $params page/pageSize/q/templateName/templateAlias */
    public function listScenarios(array $params = []): array
    {
        return $this->request('GET', '/scenarios', $params);
    }

    public function getScenario(string $id): array
    {
        return $this->request('GET', '/scenarios/' . rawurlencode($id));
    }

    /**
     * 从已发布模板创建场景（跟随模板 dependent 模式，内容取模板当前发布版本快照）。
     * 场景名同账号内唯一（大小写不敏感），重名 409；模板不存在/未发布 404；
     * 模板声明的缺失字段自动创建（响应 autoCreatedFields 为明细），类型冲突 409。
     *
     * @param string $name          场景名称
     * @param string $templateAlias 场景模板别名
     * @return array 场景摘要（含 id/templateAlias/templateVersion/autoCreatedFields）
     */
    public function createScenario(string $name, string $templateAlias): array
    {
        return $this->request('POST', '/scenarios', [], [
            'name' => $name,
            'templateAlias' => $templateAlias,
        ]);
    }

    /**
     * 修改场景。**本期只支持修改场景名称**（后续放开更多字段时接口形态不变）。
     *
     * 范围与删除一致：仅能改本账号自己创建的场景，租户共享场景抛 404。
     * 场景名在同一账号下唯一（大小写不敏感、忽略首尾空格），重名抛 409；
     * 改成与自己当前同名是允许的（幂等）。name 超 100 字或为空抛 422。
     *
     * @return array 场景摘要（id/name/description/templateAlias/templateVersion/updatedAt 等）
     */
    public function renameScenario(string $id, string $name): array
    {
        return $this->request('PATCH', '/scenarios/' . rawurlencode($id), [], ['name' => $name]);
    }

    /**
     * 删除场景。仅可删本账号自己创建的场景；租户共享场景（查询可见但无归属）
     * 不可经开放 API 删除，统一抛 404（防枚举）。
     * 注意：引用该场景的营销计划不会被拦截（计划保存的是场景 id 快照），删除前请自行确认。
     */
    public function deleteScenario(string $id): void
    {
        $this->request('DELETE', '/scenarios/' . rawurlencode($id));
    }

    /**
     * 测试拨打：让当前账号的一台空闲设备对指定手机号外呼一次（测试通道，不属于任何营销计划）。
     * $scenarioName 与 $scenarioTemplateAlias 必须恰好提供一个。
     *
     * 异步语义：拨号指令下发后立即返回（HTTP 202），不等待接通；
     * 通话结果需轮询 listCallRecords()（phoneNumber 为 PII 密文）。
     * 无空闲设备 / 拨号前设备被抢占 → 409（可稍后重试）。
     *
     * @param string      $phone                 目标手机号（5-20 位数字，可带 + 前缀）
     * @param string|null $scenarioName          场景名称（精确匹配）
     * @param string|null $scenarioTemplateAlias 场景模板别名
     * @return array { status: 'dial_sent', deviceId, taskId, phone }
     */
    public function testDial(string $phone, ?string $scenarioName = null, ?string $scenarioTemplateAlias = null): array
    {
        $body = ['phone' => $phone];
        if ($scenarioName !== null) {
            $body['scenarioName'] = $scenarioName;
        }
        if ($scenarioTemplateAlias !== null) {
            $body['scenarioTemplateAlias'] = $scenarioTemplateAlias;
        }
        return $this->request('POST', '/calls/test-dial', [], $body);
    }

    /**
     * @param array $params page/pageSize/status/phoneNumber/campaignId/callId/from/to
     *   + licensePlate(车牌搜索)/scenarioId/scenarioName/scenarioAlias(场景模板别名)/marketingOutcome(本次营销结果)/agentId(实际外呼主体)
     *   + sortBy(startTime|outcome|scenario)/order(asc|desc)
     *   按 outcome/scenario 排序为内存排序，超 1000 条时响应带 sortScanLimited=true。
     *   每条记录附 scenarioId/scenarioName/marketingOutcome。
     */
    public function listCallRecords(array $params = []): array
    {
        return $this->request('GET', '/call-records', $params);
    }

    public function getCallRecord(string $id): array
    {
        return $this->request('GET', '/call-records/' . rawurlencode($id));
    }

    /** 创建通话表、营销线索表或录音包任务。重试同一次提交时沿用原幂等键。 */
    public function createExportTask(array $input, ?string $idempotencyKey = null): array
    {
        $headers = [];
        if ($idempotencyKey !== null) {
            if (!preg_match('/\A[a-zA-Z0-9._:-]{1,128}\z/', $idempotencyKey)) {
                throw new \InvalidArgumentException('Idempotency-Key 限 1～128 位字母、数字或 . _ : -');
            }
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        return $this->request('POST', '/export-tasks', [], $input, true, [], $headers);
    }

    /** @param array $params page/pageSize/resource/status */
    public function listExportTasks(array $params = []): array
    {
        return $this->request('GET', '/export-tasks', $params);
    }

    public function getExportTask(string $id): array
    {
        return $this->request('GET', '/export-tasks/' . rawurlencode($id));
    }

    /**
     * 流式读取已完成的表格或录音包，返回实际写入字节。失败时由调用方丢弃临时文件。
     * @param resource $stream 调用方打开并负责关闭的可写二进制流
     */
    public function downloadExportTask(string $id, $stream): int
    {
        if (!$this->accessToken) {
            throw new \RuntimeException('未鉴权：请先 authenticate() 或传入 accessToken');
        }
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream'
            || !strpbrk(stream_get_meta_data($stream)['mode'], 'waxc+')) {
            throw new \InvalidArgumentException('需要可写文件流');
        }

        $directLoopback = $this->requiresDirectLoopback();
        $ch = curl_init($this->baseUrl . '/api/open/v1/export-tasks/' . rawurlencode($id) . '/download');
        if ($directLoopback) {
            curl_setopt($ch, CURLOPT_NOPROXY, '*');
        }
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $this->accessToken]);
        $bytes = 0;
        $errorBody = '';
        $invalidType = false;
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($curl, string $chunk) use ($stream, &$bytes, &$errorBody, &$invalidType): int {
            if (curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200) {
                $errorBody .= substr($chunk, 0, 65536 - strlen($errorBody));
                return strlen($chunk);
            }
            $mime = strtolower(trim(explode(';', (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE))[0]));
            if (!in_array($mime, ['application/zip', 'text/csv', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], true)) {
                $invalidType = true;
                return 0;
            }
            $written = fwrite($stream, $chunk);
            $bytes += (int) $written;
            return (int) $written;
        });
        try {
            $result = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($status >= 300) {
                throw self::responseError(json_decode($errorBody, true), $status);
            }
            if ($result === false && !$invalidType) {
                throw new \RuntimeException('下载导出文件失败: ' . curl_error($ch));
            }
            if ($status !== 200 || $bytes === 0 || $invalidType) {
                throw new RcsOpenApiException('invalid_response', '未收到有效的导出文件', $status);
            }
            return $bytes;
        } finally {
            curl_close($ch);
        }
    }

    /** 分页查询关联通话的出站短信。 */
    public function listSmsRecords(array $params = []): array
    {
        return $this->request('GET', '/sms-records', $params);
    }

    public function getSmsRecord(string $id): array
    {
        return $this->request('GET', '/sms-records/' . rawurlencode($id));
    }

    // ==================== 营销计划轮次 ====================

    /**
     * 营销计划轮次列表。每轮含物化计数器（targetCount/attemptedCount/connectedCount/…）
     * 与派生统计（outcomeCounts / totalCallDurationSec / pendingCount），口径与后台一致。
     * @param array $params page/pageSize
     */
    public function listCampaignRounds(string $campaignId, array $params = []): array
    {
        return $this->request('GET', '/campaigns/' . rawurlencode($campaignId) . '/rounds', $params);
    }

    /**
     * 营销计划轮次详情。返回 { round, kpi, customerCalls }。
     * kpi 为「按客户数」口径（contactCount/dialedCustomerCount/connectRate/…）；
     * customerCalls.items 内客户 name/phoneNumber 为 AES 密文，需 decryptPii。
     * @param array $params customerCalls 分页 page/pageSize
     */
    public function getCampaignRound(string $campaignId, string $roundId, array $params = []): array
    {
        return $this->request('GET', '/campaigns/' . rawurlencode($campaignId) . '/rounds/' . rawurlencode($roundId), $params);
    }

    // ==================== 设备 / SIM ====================

    /** @param array $params page/pageSize/status/isOnline(true|false)/q(name 或 deviceId) */
    public function listDevices(array $params = []): array
    {
        return $this->request('GET', '/devices', $params);
    }

    /** 设备详情：内联 sims（含限额配置 + 今日呼出/接通用量 todayAttempts/todayConnects）+ defaultCooldownSec。 */
    public function getDevice(string $id): array
    {
        return $this->request('GET', '/devices/' . rawurlencode($id));
    }

    /**
     * 设置 SIM 卡外呼限额。
     * @param array $quota 可含 cooldownSec(≥10 或 null=继承默认)、hourlyAttemptLimit、hourlyConnectLimit、
     *                     dailyAttemptLimit、dailyConnectLimit（整数 ≥0，0=不限）
     * @return array 更新后的 SIM
     */
    public function updateSimQuota(string $deviceId, string $simId, array $quota): array
    {
        return $this->request('PATCH', '/devices/' . rawurlencode($deviceId) . '/sims/' . rawurlencode($simId) . '/quota', [], $quota);
    }

    /**
     * 设置 SIM 卡手机号（phoneNumber）。设备自动上报的卡只有 ICCID/IMSI、手机号为空，
     * 收到 sim.registered 推送后用本方法补录。
     * 手机号 3~20 位数字、可选 + 前缀，本地先校验格式；**传空串 '' 表示清空**（也可用 clearSimPhoneNumber()）。
     * 黑名单号码服务端 422；设备不存在或 SIM 不属该设备 404；占位卡同号冲突 409。
     * @return array { id(设备 id), simId, phoneNumber }；清空后 phoneNumber 为 null
     */
    public function updateSimPhoneNumber(string $deviceId, string $simId, string $phoneNumber): array
    {
        $phone = trim($phoneNumber);
        if ($phone !== '' && !preg_match('/^\+?\d{3,20}$/', $phone)) {
            throw new \InvalidArgumentException('phoneNumber 必须是 3~20 位数字（可选 + 前缀），或空串表示清空');
        }
        return $this->request('PATCH', '/devices/' . rawurlencode($deviceId) . '/sims/' . rawurlencode($simId) . '/phone', [], ['phoneNumber' => $phone]);
    }

    /**
     * 便捷方法：清空 SIM 卡手机号（等价于 updateSimPhoneNumber($deviceId, $simId, '')）。
     * @return array { id(设备 id), simId, phoneNumber: null }
     */
    public function clearSimPhoneNumber(string $deviceId, string $simId): array
    {
        return $this->updateSimPhoneNumber($deviceId, $simId, '');
    }

    // ==================== 主体字段更新 ====================

    /**
     * 更新主体门店信息字段。白名单：name/jobNumber/storeName/aliasName/storeInfo/
     * storeAddress/storePhone/promotionInfo/entityType/openTime/closeTime（HH:mm）。
     * 出现任何非白名单字段整个请求 422。只能更新本账号名下的主体。
     * @param array $patch
     * @return array 更新后的主体
     */
    public function updateAgent(string $id, array $patch): array
    {
        return $this->request('PATCH', '/agents/' . rawurlencode($id), [], $patch);
    }

    // ==================== 营销线索 ====================

    /** @param array $params page/pageSize/status/q(姓名/手机号/车牌)/leadFrom/leadTo/scenarioId/scenarioAlias/campaignId/agentId/sortBy(leadAt|scenario)/order */
    public function listMarketingLeads(array $params = []): array
    {
        return $this->request('GET', '/marketing-leads', $params);
    }

    /**
     * 查询时间区间内新增线索的当前处理状态分布。
     * @param string $startTime 包含秒和时区的日期时间，包含该时刻。
     * @param string $endTime 包含秒和时区的日期时间，排除该时刻。
     * @param array $filters 可选 scenarioId、scenarioAlias、campaignId。
     * @return array 总数与四项处理状态计数。
     */
    public function getMarketingLeadStats(string $startTime, string $endTime, array $filters = []): array
    {
        $params = array_intersect_key($filters, ['scenarioId' => true, 'scenarioAlias' => true, 'campaignId' => true]);
        $params['startTime'] = $startTime;
        $params['endTime'] = $endTime;
        return $this->request('GET', '/stats/marketing-leads', $params);
    }

    /** 线索详情：内联 customer（PII 加密，含车牌）/ campaign / campaignCallRecord。 */
    public function getMarketingLead(string $id): array
    {
        return $this->request('GET', '/marketing-leads/' . rawurlencode($id));
    }

    /**
     * 从通话手动加入营销线索（线索的唯一创建入口）。
     * @param array $body { campaignCallRecordId } 或 { callRecordId } 二选一 + 可选 note
     * @return array { leadId, alreadyExisted }；线索已存在时 alreadyExisted=true（HTTP 409，SDK 不抛异常，仍返回 leadId）
     */
    public function createLeadFromCall(array $body): array
    {
        return $this->request('POST', '/marketing-leads/from-call', [], $body, true, [409]);
    }

    /**
     * 更新线索。可改 note / status(pending|success|failed|no_action) / failureReason。
     * status=failed 时 failureReason 必填；改为非 failed 状态会清空 failureReason。
     * @return array 更新后的线索
     */
    public function updateMarketingLead(string $id, array $patch): array
    {
        return $this->request('PATCH', '/marketing-leads/' . rawurlencode($id), [], $patch);
    }

    /** 物理删除线索（撤销入库），幂等：删不存在/非本账号的记录同样成功（204）。 */
    public function deleteMarketingLead(string $id): void
    {
        $this->request('DELETE', '/marketing-leads/' . rawurlencode($id));
    }

    /** 便捷方法：解密线索内联客户的 PII 字段（phoneNumber/name/address/licensePlate）。 */
    public function decryptMarketingLead(array $lead): array
    {
        if (isset($lead['customer']) && is_array($lead['customer'])) {
            $lead['customer'] = $this->decryptCustomer($lead['customer']);
        }
        return $lead;
    }

    // ==================== 账号统计 ====================

    /**
     * 账号级「指定日期外呼统计」（只读）。口径对齐 rcs 看板：统计当前账号在指定
     * 北京自然日的外呼总数 / 接通数 / 接通率 / 新增线索数。
     *
     * @param string|null $date YYYY-MM-DD（北京时区），缺省=今天。格式错/非真实日期 → 422。
     * @return array { date, outboundCount, connectedCount,
     *                 connectRate:{numerator,denominator,percent}, leadCount }
     */
    public function getOutboundDailyStats(?string $date = null): array
    {
        return $this->getOutboundDailyStatsWithFilters($date);
    }

    /**
     * 查询指定日外呼统计并按场景或营销计划筛选。
     * @param string|null $date YYYY-MM-DD（北京时区），缺省为今天。
     * @param array $filters 可选 scenarioId、scenarioAlias（模板别名）、campaignId，精确匹配并取交集。
     */
    public function getOutboundDailyStatsWithFilters(?string $date = null, array $filters = []): array
    {
        $params = $date !== null ? ['date' => $date] : [];
        $params += array_intersect_key($filters, [
            'scenarioId' => true,
            'scenarioAlias' => true,
            'campaignId' => true,
        ]);
        return $this->request('GET', '/stats/outbound-daily', $params);
    }

    /**
     * 已落库场景日统计合计（日期包含首尾，不补算）。
     * @param array $filters 可选 scenarioId、scenarioAlias，同时传入时取交集。
     * @return array 六项累加字段；outboundCustomerCount 不跨日期/场景重新去重。
     */
    public function getScenarioSummary(string $startDate, string $endDate, array $filters = []): array
    {
        $params = array_intersect_key($filters, ['scenarioId' => true, 'scenarioAlias' => true]);
        $params['startDate'] = $startDate;
        $params['endDate'] = $endDate;
        return $this->request('GET', '/stats/scenario-summary', $params);
    }

    /**
     * 指定营销计划的提取字段取值分布。北京日期范围包含首尾，可查当天已落库的结果。
     */
    public function getCampaignExtractedFieldStats(string $campaignId, string $startDate, string $endDate, ?string $marketingOutcome = null): array
    {
        return $this->request('GET', '/stats/campaign-extracted-fields', [
            'campaignId' => $campaignId,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'marketingOutcome' => $marketingOutcome,
        ]);
    }

    /**
     * 拉取录音音频字节（recordingUrl 已含限时签名 token）。返回原始二进制字符串。
     */
    public function fetchRecording(string $recordingUrl): string
    {
        $ch = curl_init($recordingUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        $resp = curl_exec($ch);
        if ($resp === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('拉取录音失败: ' . $err);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status >= 400) {
            $data = json_decode($resp, true);
            $code = $data['error']['code'] ?? 'unknown';
            $message = $data['error']['message'] ?? '拉取录音失败';
            throw new RcsOpenApiException($code, $message, $status);
        }
        return $resp;
    }

    /**
     * 便捷方法：返回解密了 phoneNumber 的通话记录副本。
     */
    public function decryptCallRecord(array $record): array
    {
        if (array_key_exists('phoneNumber', $record) && $record['phoneNumber'] !== null) {
            $record['phoneNumber'] = $this->decryptPii($record['phoneNumber']);
        }
        return $record;
    }

    /**
     * 解密单个 PII 密文字段（enc:v1:...）。需在构造时传 piiAesKey。
     * 非密文（不带前缀）原样返回；null 返回 null。
     */
    public function decryptPii(?string $encoded): ?string
    {
        if ($encoded === null) {
            return null;
        }
        if ($this->pii === null) {
            throw new \RuntimeException('未配置 piiAesKey，无法解密');
        }
        return $this->pii->decrypt($encoded);
    }

    /**
     * 便捷方法：返回解密了 4 个 PII 字段（phoneNumber/name/address/licensePlate）的客户副本。
     */
    public function decryptCustomer(array $customer): array
    {
        foreach (['phoneNumber', 'name', 'address', 'licensePlate'] as $f) {
            if (array_key_exists($f, $customer) && $customer[$f] !== null) {
                $customer[$f] = $this->decryptPii($customer[$f]);
            }
        }
        return $customer;
    }

    private function requiresDirectLoopback(): bool
    {
        $scheme = strtolower((string) parse_url($this->baseUrl, PHP_URL_SCHEME));
        if ($scheme === 'https') {
            return false;
        }
        $host = strtolower((string) parse_url($this->baseUrl, PHP_URL_HOST));
        if ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            return true;
        }
        throw new \InvalidArgumentException('开放 API 请求必须使用 HTTPS（本机环回调试除外）');
    }

    /**
     * @param array $query
     * @param array|null $body
     */
    private function request(string $method, string $path, array $query = [], ?array $body = null, bool $auth = true, array $okExtra = [], array $extraHeaders = []): array
    {
        $directLoopback = $this->requiresDirectLoopback();
        $url = $this->baseUrl . '/api/open/v1' . $path;
        $query = array_filter($query, static function ($v) {
            return $v !== null && $v !== '';
        });
        if ($query) {
            $url .= '?' . http_build_query($query);
        }

        $headers = array_merge(['Accept: application/json'], $extraHeaders);
        if ($auth) {
            if (!$this->accessToken) {
                throw new \RuntimeException('未鉴权：请先 authenticate() 或传入 accessToken');
            }
            $headers[] = 'Authorization: Bearer ' . $this->accessToken;
        }

        return $this->sendRequest($method, $url, $headers, $body, $directLoopback, $okExtra);
    }

    private static function responseError($data, int $status): RcsOpenApiException
    {
        $code = $data['error']['code'] ?? ($status < 400 ? 'http_redirect' : 'unknown');
        $message = $data['error']['message'] ?? ($status < 400 ? '开放 API 返回重定向（HTTP ' . $status . '）' : '请求失败');
        $requestId = $data['error']['requestId'] ?? null;
        $details = $data['error']['details'] ?? null;
        return new RcsOpenApiException($code, $message, $status,
            is_string($requestId) ? $requestId : null,
            is_array($details) ? $details : null,
            is_bool($data['error']['retryable'] ?? null) ? $data['error']['retryable'] : null);
    }

    private function sendRequest(string $method, string $url, array $headers, ?array $body, bool $directLoopback, array $okExtra, ?callable $validateResponse = null): array
    {
        $ch = curl_init($url);
        if ($directLoopback) {
            curl_setopt($ch, CURLOPT_NOPROXY, '*');
        }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $resp = curl_exec($ch);
        if ($resp === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('网络请求失败: ' . $err);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $data = json_decode($resp, true);
        // $okExtra 里的状态码视为成功并返回 body（如 from-call 的 409 需带回 leadId）
        if ($status >= 300 && !in_array($status, $okExtra, true)) {
            throw self::responseError($data, $status);
        }
        if ($validateResponse === null && $resp === '' && in_array($status, [204, 205], true)) {
            return [];
        }
        if (!is_array($data)) {
            throw new RcsOpenApiException('invalid_response', '开放 API 未返回 JSON 对象或数组', $status);
        }
        if ($validateResponse !== null && !$validateResponse($data)) {
            throw new RcsOpenApiException('invalid_response', '接口成功响应不符合约定', $status);
        }
        return $data;
    }
}
