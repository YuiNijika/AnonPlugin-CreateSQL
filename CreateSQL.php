<?php
if (!defined('ANON_ALLOWED_ACCESS')) exit;

const Anon_PluginMeta = [
    'name' => 'CreateSQL',
    'description' => '同步创建useSQL中的数据表',
    'version' => '1.0.0',
    'author' => 'YuiNijika',
    'url' => 'https://github.com/YuiNijika/AnonPlugin-CreateSQL',
];

class Anon_Plugin_CreateSQL
{
    /**
     * 插件初始化方法
     */
    public static function init()
    {
        // 注册同步创建表的路由
        Anon::route('/plugin/createsql/sync', function () {
            // 检查登录状态
            if (!Anon::isLoggedIn()) {
                Anon::error('请先登录', [], 401);
                return;
            }

            // 检查管理员权限
            $userId = Anon::userId();
            if (!$userId) {
                Anon::error('无法获取用户ID', [], 401);
                return;
            }

            $db = new Anon_Database();
            if (!$db->isUserAdmin($userId)) {
                Anon::error('需要管理员权限才能执行此操作', [], 403);
                return;
            }

            try {
                $result = self::syncTables();
                Anon::success($result, '数据表同步完成');
            } catch (Exception $e) {
                Anon::error($e->getMessage(), [], 500);
            }
        }, [
            'requireLogin' => true,
            'method' => ['POST', 'GET'],
        ]);
    }

    /**
     * 同步创建所有表
     * @return array 同步结果
     */
    public static function syncTables(): array
    {
        $db = new Anon_Database();
        $sqlConfig = Anon_SqlConfig::load();
        $results = [];
        $prefix = defined('ANON_DB_PREFIX') ? ANON_DB_PREFIX : '';

        foreach ($sqlConfig as $tableKey => $sql) {
            try {
                // 解析 SQL 获取表名
                $tableName = self::extractTableName($sql, $prefix);
                
                // 检查表是否存在
                if ($db->tableExists($tableName)) {
                    $results[$tableKey] = [
                        'table' => $tableName,
                        'status' => 'exists',
                        'message' => '表已存在，跳过创建'
                    ];
                    continue;
                }

                // 解析 SQL 提取字段定义和表选项
                $parsed = self::parseCreateTableSql($sql, $prefix);
                
                // 使用查询构建器创建表
                $db->db($tableName)->createTable($parsed['columns'], $parsed['options']);
                
                $results[$tableKey] = [
                    'table' => $tableName,
                    'status' => 'created',
                    'message' => '表创建成功'
                ];
            } catch (Exception $e) {
                $results[$tableKey] = [
                    'table' => $tableKey,
                    'status' => 'error',
                    'message' => $e->getMessage()
                ];
            }
        }

        return $results;
    }


    /**
     * 从 SQL 中提取表名
     * @param string $sql SQL 语句
     * @param string $prefix 表前缀
     * @return string 表名
     */
    private static function extractTableName(string $sql, string $prefix): string
    {
        // 匹配 CREATE TABLE IF NOT EXISTS `{prefix}table_name`
        if (preg_match('/CREATE TABLE\s+(?:IF NOT EXISTS\s+)?`?([^`\s]+)`?/i', $sql, $matches)) {
            $tableName = $matches[1];
            // 替换 {prefix} 占位符
            $tableName = str_replace('{prefix}', $prefix, $tableName);
            return $tableName;
        }
        
        throw new RuntimeException("无法从 SQL 中提取表名");
    }

    /**
     * 解析 CREATE TABLE SQL 语句
     * @param string $sql SQL 语句
     * @param string $prefix 表前缀
     * @return array 包含 columns 和 options 的数组
     */
    private static function parseCreateTableSql(string $sql, string $prefix): array
    {
        // 提取字段定义部分（括号内的内容）
        if (!preg_match('/CREATE TABLE[^(]*\(([^)]+)\)/is', $sql, $matches)) {
            throw new RuntimeException("无法解析 SQL 字段定义");
        }

        $columnSection = $matches[1];
        
        // 提取表选项
        $options = self::extractTableOptions($sql);
        
        // 解析字段定义
        $columns = self::parseColumns($columnSection);

        return [
            'columns' => $columns,
            'options' => $options
        ];
    }

    /**
     * 提取表选项（ENGINE, CHARSET, COLLATE）
     * @param string $sql SQL 语句
     * @return array
     */
    private static function extractTableOptions(string $sql): array
    {
        $options = [
            'engine' => 'InnoDB',
            'charset' => 'utf8mb4',
            'collate' => 'utf8mb4_unicode_ci',
            'ifNotExists' => true
        ];

        // 提取 ENGINE
        if (preg_match('/ENGINE\s*=\s*(\w+)/i', $sql, $matches)) {
            $options['engine'] = $matches[1];
        }

        // 提取 CHARSET
        if (preg_match('/CHARSET\s*=\s*(\w+)/i', $sql, $matches)) {
            $options['charset'] = $matches[1];
        }

        // 提取 COLLATE
        if (preg_match('/COLLATE\s*=\s*([^\s]+)/i', $sql, $matches)) {
            $options['collate'] = $matches[1];
        }

        return $options;
    }

    /**
     * 解析字段定义
     * @param string $columnSection 字段定义部分
     * @return array 字段定义数组
     */
    private static function parseColumns(string $columnSection): array
    {
        $columns = [];
        
        // 按逗号分割字段，但要注意处理括号内的内容（如函数调用）
        $parts = self::splitColumnDefinitions($columnSection);
        
        foreach ($parts as $part) {
            $part = trim($part);
            
            // 跳过索引定义（INDEX, UNIQUE, PRIMARY KEY 等）
            if (preg_match('/^\s*(INDEX|UNIQUE|PRIMARY\s+KEY|FOREIGN\s+KEY|KEY)\s+/i', $part)) {
                continue;
            }
            
            // 解析字段定义：`field_name` TYPE [NOT NULL] [DEFAULT value] [AUTO_INCREMENT] [PRIMARY KEY] [COMMENT 'comment']
            if (preg_match('/`([^`]+)`\s+(.+)/i', $part, $matches)) {
                $fieldName = $matches[1];
                $fieldDef = trim($matches[2]);
                
                // 将字段定义作为字符串直接使用（查询构建器会验证安全性）
                $columns[$fieldName] = $fieldDef;
            }
        }

        return $columns;
    }

    /**
     * 分割字段定义
     * @param string $columnSection 字段定义部分
     * @return array
     */
    private static function splitColumnDefinitions(string $columnSection): array
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $length = strlen($columnSection);

        for ($i = 0; $i < $length; $i++) {
            $char = $columnSection[$i];
            
            if ($char === '(') {
                $depth++;
                $current .= $char;
            } elseif ($char === ')') {
                $depth--;
                $current .= $char;
            } elseif ($char === ',' && $depth === 0) {
                if (trim($current) !== '') {
                    $parts[] = $current;
                }
                $current = '';
            } else {
                $current .= $char;
            }
        }

        if (trim($current) !== '') {
            $parts[] = $current;
        }

        return $parts;
    }

    /**
     * 插件激活时调用
     */
    public static function activate()
    {
        Anon_Debug::info('CreateSQL 插件已激活');
    }

    /**
     * 插件停用时调用
     */
    public static function deactivate()
    {
        Anon_Debug::info('CreateSQL 插件已停用');
    }
}
