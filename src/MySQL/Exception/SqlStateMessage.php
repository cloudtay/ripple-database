<?php declare(strict_types=1);

namespace Ripple\Database\MySQL\Exception;

enum SqlStateMessage: string
{
    /** 无错误 */
    case SUCCESSFUL_COMPLETION = '00000';

    /** 无数据 */
    case NO_DATA = '02000';

    /** 违反完整性约束 */
    case INTEGRITY_CONSTRAINT_VIOLATION = '23000';

    /** 数据类型不匹配 */
    case DATATYPE_MISMATCH = '22005';

    /** 除零错误 */
    case DIVISION_BY_ZERO = '22012';

    /** 语法错误或访问规则违反 */
    case SYNTAX_ERROR_OR_ACCESS_RULE_VIOLATION = '42000';

    /** 列不存在 */
    case COLUMN_NOT_FOUND = '42S22';

    /** 表不存在 */
    case TABLE_NOT_FOUND = '42S02';

    /** 功能未实现 */
    case FEATURE_NOT_SUPPORTED = '0A000';

    /** 通信错误 */
    case COMMUNICATION_ERROR = '08S01';

    /** 权限不足 */
    case ACCESS_DENIED = '28000';

    /** 一般错误 */
    case GENERAL_ERROR = 'HY000';


    /**
     * 根据 SQLSTATE 获取描述信息
     */
    public static function describe(string $state): string
    {
        return match (self::tryFrom($state)) {
            self::SUCCESSFUL_COMPLETION => 'Successful completion',
            self::NO_DATA => 'No data',
            self::INTEGRITY_CONSTRAINT_VIOLATION => 'Integrity constraint violation',
            self::DATATYPE_MISMATCH => 'Data type mismatch',
            self::DIVISION_BY_ZERO => 'Division by zero',
            self::SYNTAX_ERROR_OR_ACCESS_RULE_VIOLATION => 'Syntax error or access rule violation',
            self::COLUMN_NOT_FOUND => 'Column not found',
            self::TABLE_NOT_FOUND => 'Table not found',
            self::FEATURE_NOT_SUPPORTED => 'Feature not supported',
            self::COMMUNICATION_ERROR => 'Communication link failure',
            self::ACCESS_DENIED => 'Access denied',
            self::GENERAL_ERROR => 'General error',
            default => "Unknown SQLSTATE {$state}",
        };
    }
}
