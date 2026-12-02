<?php
declare(strict_types=1);

namespace Rcs\OpenApi\Campaign;

/**
 * 营销计划「线索纳入规则」（leadIntakeRule）的构造器。
 *
 * 规则决定一次营销通话结束后是否自动生成营销线索（也是 lead.created 推送的来源）。
 * 不配置时服务端走系统默认：营销结果=成功即纳入。业务上通常还要纳入「待定」等结果，
 * 建议 createCampaign 时就显式给，之后随时 setCampaignLeadIntakeRule() 整体替换。
 *
 * 结构（与开放 API 请求体一致，rules 之间为 OR，命中任一条即纳入）：
 *   ['rules' => [
 *     ['outcome' => 'success'],                                   // 只看营销结果
 *     ['outcome' => 'pending', 'conditionMode' => 'or', 'conditions' => [
 *        ['source' => 'builtin', 'field' => 'followup', 'operator' => 'includes', 'keyword' => '再联系,考虑'],
 *        ['source' => 'extract', 'fieldKey' => '意向车型', 'operator' => 'notEquals', 'keyword' => '无'],
 *     ]],
 *   ]]
 *
 * 用构造器写：
 *   LeadIntakeRule::rules(
 *       LeadIntakeRule::rule('success'),
 *       LeadIntakeRule::rule('pending', 'or', [
 *           LeadIntakeRule::builtin('followup', 'includes', '再联系,考虑'),
 *           LeadIntakeRule::extract('意向车型', 'notEquals', '无'),
 *       ]),
 *   )
 *
 * 本类只做与服务端相同口径的**本地前置校验**（枚举、条件模式与条件数、关键词非空），
 * 不合法直接抛 \InvalidArgumentException，省一次 422 往返；fieldKey 是否是场景已定义的
 * 提取字段只有服务端知道，仍由服务端校验（422 会列出可用字段）。
 */
final class LeadIntakeRule
{
    public const OUTCOMES = ['success', 'failure', 'pending', 'no_effective_communication'];
    public const CONDITION_MODES = ['none', 'or', 'and'];
    public const BUILTIN_FIELDS = ['actionResult', 'followup', 'summary'];
    public const BUILTIN_OPERATORS = ['includes', 'excludes'];
    public const EXTRACT_OPERATORS = ['includes', 'excludes', 'equals', 'notEquals'];
    public const MAX_RULES = 50;
    public const MAX_CONDITIONS = 20;

    /**
     * 组装完整的 leadIntakeRule 请求体：['rules' => [...]]。
     * @param array ...$rules 由 rule() 产出的规则数组
     */
    public static function rules(array ...$rules): array
    {
        if (count($rules) === 0) {
            throw new \InvalidArgumentException('leadIntakeRule 至少要有 1 条规则（想恢复系统默认规则请用 resetCampaignLeadIntakeRule）');
        }
        if (count($rules) > self::MAX_RULES) {
            throw new \InvalidArgumentException('leadIntakeRule 最多 ' . self::MAX_RULES . ' 条规则');
        }
        foreach ($rules as $i => $r) {
            self::assertRule($r, $i);
        }
        return ['rules' => array_values($rules)];
    }

    /**
     * 一条规则。
     * @param string $outcome       营销结果：success / failure / pending / no_effective_communication
     * @param string $conditionMode none（只看营销结果，不得带条件）/ or（任一条件命中）/ and（全部命中）
     * @param array  $conditions    由 builtin() / extract() 产出的条件；or/and 时至少 1 条
     * @param bool   $enabled       false = 保留但不生效
     */
    public static function rule(string $outcome, string $conditionMode = 'none', array $conditions = [], bool $enabled = true): array
    {
        $rule = ['enabled' => $enabled, 'outcome' => $outcome, 'conditionMode' => $conditionMode, 'conditions' => array_values($conditions)];
        self::assertRule($rule, null);
        return $rule;
    }

    /**
     * 内置文本字段条件。
     * @param string $field    actionResult（执行结果）/ followup（跟进建议）/ summary（通话总结）
     * @param string $operator includes / excludes
     * @param string $keyword  关键词，多个用英文逗号分隔
     */
    public static function builtin(string $field, string $operator, string $keyword): array
    {
        $c = ['source' => 'builtin', 'field' => $field, 'operator' => $operator, 'keyword' => $keyword];
        self::assertCondition($c, '');
        return $c;
    }

    /**
     * 场景提取字段条件（fieldKey = 场景「字段提取」里定义的中文字段名）。
     * @param string $operator includes / excludes / equals / notEquals
     */
    public static function extract(string $fieldKey, string $operator, string $keyword): array
    {
        $c = ['source' => 'extract', 'fieldKey' => $fieldKey, 'operator' => $operator, 'keyword' => $keyword];
        self::assertCondition($c, '');
        return $c;
    }

    /** @param int|null $i 规则序号（rules() 里校验时用于报错定位） */
    private static function assertRule(array $rule, ?int $i): void
    {
        $p = $i === null ? '规则' : "rules[$i]";
        $outcome = $rule['outcome'] ?? '';
        if (!is_string($outcome) || !in_array($outcome, self::OUTCOMES, true)) {
            throw new \InvalidArgumentException("$p.outcome 取值非法：" . var_export($outcome, true) . '（可选：' . implode(' / ', self::OUTCOMES) . '）');
        }
        $mode = $rule['conditionMode'] ?? 'none';
        if (!is_string($mode) || !in_array($mode, self::CONDITION_MODES, true)) {
            throw new \InvalidArgumentException("$p.conditionMode 取值非法（可选：" . implode(' / ', self::CONDITION_MODES) . '）');
        }
        $conditions = $rule['conditions'] ?? [];
        if (!is_array($conditions)) {
            throw new \InvalidArgumentException("$p.conditions 必须是数组");
        }
        if ($mode === 'none' && count($conditions) > 0) {
            throw new \InvalidArgumentException("$p.conditionMode 为 none 时不能带 conditions；要用条件请设为 or / and");
        }
        if ($mode !== 'none' && count($conditions) === 0) {
            throw new \InvalidArgumentException("$p.conditionMode 为 $mode 时 conditions 至少要有 1 条");
        }
        if (count($conditions) > self::MAX_CONDITIONS) {
            throw new \InvalidArgumentException("$p.conditions 最多 " . self::MAX_CONDITIONS . ' 条');
        }
        if (isset($rule['enabled']) && !is_bool($rule['enabled'])) {
            throw new \InvalidArgumentException("$p.enabled 必须是布尔值");
        }
        foreach ($conditions as $j => $c) {
            if (!is_array($c)) {
                throw new \InvalidArgumentException("$p.conditions[$j] 必须是数组");
            }
            self::assertCondition($c, "$p.conditions[$j]");
        }
    }

    private static function assertCondition(array $c, string $p): void
    {
        $p = $p === '' ? '条件' : $p;
        $source = $c['source'] ?? 'builtin';
        $operator = $c['operator'] ?? '';
        $keyword = $c['keyword'] ?? '';
        if (!is_string($keyword) || trim($keyword) === '' || trim(str_replace(',', '', $keyword)) === '') {
            throw new \InvalidArgumentException("$p.keyword（关键词）必填，多个用英文逗号分隔");
        }
        if ($source === 'builtin') {
            if (!in_array($c['field'] ?? '', self::BUILTIN_FIELDS, true)) {
                throw new \InvalidArgumentException("$p.field 取值非法（可选：" . implode(' / ', self::BUILTIN_FIELDS) . '）');
            }
            if (!in_array($operator, self::BUILTIN_OPERATORS, true)) {
                throw new \InvalidArgumentException("$p.operator 取值非法（内置文本字段只支持：" . implode(' / ', self::BUILTIN_OPERATORS) . '）');
            }
            return;
        }
        if ($source === 'extract') {
            if (!is_string($c['fieldKey'] ?? null) || trim($c['fieldKey']) === '') {
                throw new \InvalidArgumentException("$p.fieldKey（场景提取字段 key）必填");
            }
            if (!in_array($operator, self::EXTRACT_OPERATORS, true)) {
                throw new \InvalidArgumentException("$p.operator 取值非法（提取字段可选：" . implode(' / ', self::EXTRACT_OPERATORS) . '）');
            }
            return;
        }
        throw new \InvalidArgumentException("$p.source 取值非法（可选：builtin / extract）");
    }
}
