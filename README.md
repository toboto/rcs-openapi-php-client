# akimimi/rcs-open-api-client

RCS 开放 API 的 PHP SDK，提供 AK/SK 鉴权、客户和营销计划接口、通话数据查询、PII 解密和 Webhook 验签。

## 安装

需要 PHP 7.3 或更新版本，以及 `curl`、`openssl` 和 `json` 扩展。

```bash
composer require akimimi/rcs-open-api-client
```

两个包使用同一套 PHP 类，Composer 会阻止同时安装。已有项目切换时，用 `composer why rcs/open-api-client` 查找仍依赖旧包的组件。先升级或替换这些组件，再在项目的 `composer.json` 中用公开包替换旧包的直接依赖并重新解析锁文件。

## 快速开始

```php
require __DIR__ . '/vendor/autoload.php';

use Rcs\OpenApi\RcsOpenApiClient;

$client = new RcsOpenApiClient([
    'baseUrl' => 'https://rcs.example.com',
    'accessKeyId' => getenv('RCS_ACCESS_KEY'),
    'secretKey' => getenv('RCS_SECRET_KEY'),
]);

$client->authenticate();

$stats = $client->getCampaignExtractedFieldStats(
    'cmp_xxx',
    '2026-12-01',
    '2026-12-02'
);
```

API 基址和凭据由服务端管理员提供。提取字段统计接口需要营销计划和通话权限。查询范围按北京日期包含首尾，单次最多 366 天，截止日期支持当天。响应包含场景 ID、名称、模板别名，以及按场景配置顺序排列的字段分布。

第四个参数可选，支持 `success`、`failure`、`no_effective_communication`。省略时统计成功、失败和待定。对应 API 部署后，`getCampaign()`、`updateCampaign()` 的 `lifecycle` 及 `getCampaignRound()` 的 `round.lifecycle` 返回各关键状态的时间。

正式版本见 [CHANGELOG](CHANGELOG.md)。本 SDK 为专有软件。源码公开供查阅，使用和再分发须取得权利方授权。详见 [LICENSE](LICENSE)。

## 异步批量导出（1.27.0）

需要目标服务端已部署导出任务接口，并为当前凭证或合作方开通对应资源。只读委托令牌不可用。仅导出本账号数据，表格默认提供所有获准导出的字段，敏感字段受单独授权限制。

```php
// 提交。网络异常重试同一请求时复用原键，每次新导出使用新键。
$key = bin2hex(random_bytes(16));
$job = $client->createExportTask([
    'resource' => 'call_records',
    'format' => 'xlsx',
    'filters' => ['startDate' => '2026-12-01', 'endDate' => '2026-12-07',
                  'scenarioAlias' => 'service_callback', 'marketingOutcome' => 'success'],
], $key);

// 保存 $job['id']，稍后查询进度。历史页可按资源和状态筛选。
$page = $client->listExportTasks(['resource' => 'call_records', 'page' => 1]);
$task = $client->getExportTask($job['id']);
if ($task['status'] === 'failed') {
    throw new RuntimeException($task['failureReason']);
}
if ($task['canDownload']) {
    $stream = tmpfile();
    try {
        $bytes = $client->downloadExportTask($task['id'], $stream);
        rewind($stream);
        // 消费成功下载的文件流。大文件可在初始化客户端时增加 timeout（秒）。
    } finally {
        fclose($stream);
    }
}
```

- `call_records` 和 `marketing_leads` 支持 `xlsx`、`csv`，最多 31 个北京时间自然日和 10,000 行。`recordings` 支持 `zip`，最多 7 天、100 条可用录音。
- 两个日期均必填且含首尾。可选 `agentId`、`campaignId`、`scenarioId`、`scenarioAlias`。通话和录音支持 `marketingOutcome`，线索的 `status` 表示处理状态。
- `pending` 或 `processing` 时可每 5 秒查询一次。只在 `canDownload` 为 true 时下载，生成后 72 小时过期。超限、录音缺失等后台失败请读取详情的 `errorCode` 和 `failureReason`。
- `downloadExportTask($id, $stream)` 以 Bearer 鉴权写入可写流并返回字节数，调用方负责关闭。HTTP 错误抛出 `RcsOpenApiException`，例如 410 过期。传输失败请丢弃临时文件，避免使用不完整的内容。

## 立即触发营销计划（1.26.0）

服务端部署 `POST /api/open/v1/campaigns/{id}/trigger` 后，具有营销计划权限的账号可调用 `$plan = $client->triggerCampaign($campaignId);`，按后台“立即触发”规则调度自己等待中或已暂停的普通计划。该操作可能引发真实外呼。

成功返回的计划含 `nextRunAt` 和 `lifecycle`。已暂停的计划可能继续原轮次，已暂停的固定名单计划按恢复规则安排执行。实际拨出时间取决于可拨时段和资源。该操作不保证幂等，超时后请先用 `getCampaign` 和 `listCampaignRounds` 核对结果。

## 营销线索筛选与统计（1.23.0）

```php
$client->listMarketingLeads(['scenarioAlias' => 'insurance_renewal', 'agentId' => 'agent-id']);
$client->listCallRecords(['agentId' => 'agent-id']);
$stats = $client->getMarketingLeadStats(
    '2026-12-01T00:00:00+08:00',
    '2026-12-02T00:00:00+08:00',
    ['campaignId' => 'plan-id']
);
```

统计时间包含秒和时区，包含开始时刻、排除结束时刻。可按场景 ID、场景别名或营销计划筛选。响应为 `total`、`pendingCount`、`successCount`、`failedCount`、`noActionCount`。提交外呼任务可选 `expireAt`，到期前尚未下发拨号的任务以 `failed / expired` 结束。

## 外呼日报筛选

```php
$stats = $client->getOutboundDailyStatsWithFilters('2026-12-01', [
    'scenarioId' => 'scenario-id',
    'scenarioAlias' => 'insurance_renewal',
    'campaignId' => 'plan-id',
]);
```

原有 `getOutboundDailyStats($date)` 调用继续可用。三个筛选项均可选，同时传入时取交集。传 `null` 日期时查询北京时间今天。
场景 ID 和模板别名按查询时的营销计划绑定匹配。

## 计费与对账

普通查询使用 Bearer 凭证。合作方接口使用独立的后端 Basic 凭证。在构造参数中单独配置 `partnerCredit` 数组，包含 `origin`、`clientId` 和 `clientSecret`。地址填 VAS 的 HTTPS 根地址，SDK 禁止自动跟随重定向。业务参数沿用 API 的 camelCase 字段。

下单前先查询商户可购额度。用所选商品的 `id` 和正整数 `version` 分别填写 `planId` 和 `expectedVersion`，从返回的 `channels` 中选择 `wechat` 或 `alipay`。渠道列表为空时无法在线支付。

| 方法 | HTTP 请求 | 说明 |
| --- | --- | --- |
| `getCreditAccount()` | `GET /api/open/v1/credit/account` | 查询账户和余额。可用净额看 `availableCredits`，有效批次和免费场景见 `trialGrants`、`freeScenarios`。 |
| `getCreditCatalog()` | `GET /api/open/v1/credit/catalog` | 查询当前账号可购商品和渠道。 |
| `listCreditHistory(params)` | `GET /api/open/v1/credit/history` | 查询额度流水，支持 `kind`、`ledgerKind`、`scenarioAlias`、`orderId`，响应含 `ledgerTypes`。 |
| `listCreditOrders(params)` | `GET /api/open/v1/credit/orders` | 查询购买记录，支持 `orderId`、`orderStatus`、`paymentStatus`、`channel`、`paidStartTime`、`paidEndTime`。 |
| `getPartnerCreditCatalog(merchantId)` | `POST /api/partner/v1/sso/credit/catalog` | 查询绑定商户可购商品。 |
| `createPartnerCreditOrder(input)` | `POST /api/partner/v1/sso/credit/orders` | 提交 `merchantId`、`requestKey`、`planId`、`expectedVersion`、`channel`。按需充值另传 `amountCents`，固定套餐省略。保存 `orderId`，浏览器跳转 `checkoutUrl`。 |
| `getPartnerCreditOrderStatus(input)` | `POST /api/partner/v1/sso/credit/order-status` | 传入 `merchantId` 和 `orderId` 查单。以 `order.status` 为 `credited` 确认到账。 |
| `cancelPartnerCreditOrder(input)` | `POST /api/partner/v1/sso/credit/order-cancel` | 用同一组标识取消本合作方为该商户当前绑定账号创建的待付款订单。返回 `closed` 表示已关闭，若已支付则以实际到账结果为准。超时时先查单。 |

**充值金额以分为单位。** 例如充值 100 元传 `amountCents: 10000`。线上按需充值须传整数，范围为 1000 至 100000000 分，须为 100 的倍数且不低于商品的 `minimumCents`。

下单时把 `requestKey` 放进 JSON 请求体，使用 8 至 100 位英文字母、数字或 `.`、`_`、`:`、`-`。同一次下单重试时复用原键和原参数。SDK 不自动重试下单。支付由浏览器打开 `checkoutUrl` 完成。

流水的 `orderId` 匹配该订单的购买到账和购买额度到期记录。购买记录的 `paymentStatus` 中，`unpaid` 包括线上关闭和线下作废，`unconfirmed` 表示待付款或待确认。

两个列表均支持 `startTime`、`endTime`（含起点、不含终点，带时区的 ISO 时间）、`pageSize`（1 至 100）及 `cursor`。翻页传回 `nextCursor`，筛选变化时清空游标。

收到 `credit.changed` 后先验签，调用事件对象的 `creditChanged()` 取得变动数据，按 `ledgerId` 去重。`mode` 为入账时的计费模式，`delta` 为额度变动，`balanceAfter` 为入账净余额快照。通知可能乱序，发送提醒前可查询当前余额。
