# Changelog

## v1.28.0 — 2026-12-31

- 支持共享计费账户、商品目录、额度流水和购买记录查询。合作方可创建、查询和取消订单，沿用 `checkoutUrl` 收银台。支持读取已验签的 `credit.changed` 事件。

## v1.27.0 — 2026-12-28

- 支持统一异步导出任务的创建、历史查询、详情和流式下载。通话列表补充场景模板别名和营销结果筛选说明。

## v1.26.0 — 2026-12-28

- 新增 `triggerCampaign()`，按后台“立即触发”规则调度等待中或已暂停的普通营销计划。

## v1.25.0 — 2026-12-11

- 提取字段分布支持可选营销结果筛选。
- 文档补充计划和轮次响应的 `lifecycle` 字段。新增能力在对应开放 API 完成部署后可用。

## v1.24.0 — 2026-12-07

- 外呼日报支持按场景 ID、场景模板别名和营销计划 ID 筛选，兼容原有日期调用。

## v1.23.0 — 2026-12-03

- 新增 `getMarketingLeadStats()`，统计区间内新增线索的当前处理状态。
- 文档和回归同步线索与通话主体筛选、可选拨号截止时间。

## v1.22.0 — 2026-12-02

- Satis 继续发布 `rcs/open-api-client`，并保留历史版本。Packagist 从本版本起发布 `akimimi/rcs-open-api-client`。两个包使用同一套 PHP 源码及 `Rcs\OpenApi` 命名空间。
- 新增 `getCampaignExtractedFieldStats()`，按北京日期区间查询指定营销计划的提取字段分布，返回场景 ID、名称和模板别名。单次最多 366 天，首尾均计入，超限返回 `422 validation_error`。

## v1.21.0 — 2026-11-24

- 增加营销计划短信规则查询和编辑，以及短信列表和详情方法。
- 通话列表和详情透传场景模板别名及关联短信 ID。

## v1.20.0 — 2026-11-20

- 同步客户导入三态、updatable、更新/重放200及批次登记口径（新增/更新登记、跳过不登记）。
- 补本机真实HTTP协议回归，确认明确false和省略原样传递、200/updatable及agent/null完整返回。
- 请求与JSON透传逻辑不变，调用方需处理新增预检状态。

## v1.19.0 — 2026-11-19

- 三方 SSO 完成码兑换可返回同一用户的业务 `accessToken`、`tokenType`、`expiresIn` 和 `refreshesRemaining`，兼容旧版身份响应。
- 新增 `refreshAccessToken()`，统一刷新三方 SSO 及合作方 API 登录的业务令牌。日报等业务接口使用同一套令牌。
- 移除旧的日报授权及专用令牌刷新方法。

## v1.18.0 — 2026-11-19

- `createAgent()` 新增必填主体名称 `storeName`，与必填别称 `aliasName` 分别保存，不再使用别称代填；旧创建调用需补充该字段。
- 新增三方 SSO 后端申请、状态补查、完成码兑换及会话校验方法：`createDelegatedSsoRequest()`、`getDelegatedSsoRequest()`、`exchangeDelegatedSsoCompletion()`、`validateDelegatedSsoSession()`。
- 三方 SSO 使用独立 HTTPS origin 和双方各自的 Basic 凭证，不携带业务 Bearer、`partner_id` 或幂等键，不自动重试或跟随重定向；严格校验成功响应，保留原结构化错误。

## v1.17.0 — 2026-11-17

- 新增 `refreshPartnerReportAccess`，使用合作方凭证和调用方提供的幂等键续期日报授权。
- 补充登录授权、日报查询及续期后凭证保存说明。

## v1.16.0（已发布）

- 支持 Partner 客户单条预检、短号码警告、幂等创建和跳过回执。
- 支持固定名单计划创建、追加 Partner 批次、名单分页、查询和推进名单操作。
- 开放 API 请求在非环回地址须使用 HTTPS，3xx 和无效 JSON 成功响应会报错。

## v1.15.0 — 2026-11-13

- 新增 getCurrentUser，读取 Bearer 令牌对应的用户资料与合作方绑定。

## v1.14.0 — 2026-11-13

- 新增 createAgent 与 deleteAgent，支持创建和归档本人主体。
- getOutboundDailyStats 保留服务端返回的三项营销结果计数。归档冲突与可重试错误沿用现有异常结构。

## v1.13.0 — 2026-11-12

- 增加合作方发码、登录、单次兑换与 HTTPS 回调验签。开放 API 异常保留可选 retryable。

## v1.12.0 — 2026-11-10

- 新增 createOutboundCall/getOutboundCallTask/listOutboundCalls，原样传递必填externalRef，不自动重试写入或重拨。
- 异常兼容追加requestId/details；WebhookEvent支持outbound_call.finished识别与任务快照。
- 新增22项真实本机HTTP与验签回归，保持客户写入、场景汇总和已有事件能力。

## v1.11.0 — 2026-11-04

- 新增 `getScenarioSummary($startDate, $endDate, $filters = [])`，查询当前账号已落库场景日汇总，支持 `scenarioId` / `scenarioAlias` 精确筛选，包含首尾日期，返回六项累加字段。
- 保留 v1.10.0 客户创建、资料编辑及既有API功能。
- 新增6项本机HTTP回归，验证查询编码、Bearer、六字段返回、必填日期不被filters覆盖及422错误传播。

## v1.10.0 — 2026-10-23 — 客户创建与资料编辑

- 新增 createCustomer()，扩展 updateCustomer() 文档与示例，支持基础资料及中文自定义字段；免打扰便捷方法保持兼容。
- 保留服务端 409/422/404 状态和错误码，明文 PII 只用于请求，返回仍可用 decryptCustomer 解密。
- 新增 CustomerWriteTest.php 的真实本地 HTTP 协议验证及 live-customer-write.php 的真实接口验收。
- 配套服务 PR !681 已在 rcs-api 测试实例部署并通过公开域名接口、数据库及真实事务回滚验收；其他服务端部署仍需先具备客户创建/编辑能力。
- 本版本不新增接口触发外呼或 api 类型营销计划。
