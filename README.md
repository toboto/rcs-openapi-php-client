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
