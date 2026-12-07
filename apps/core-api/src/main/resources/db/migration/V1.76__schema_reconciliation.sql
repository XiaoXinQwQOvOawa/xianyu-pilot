-- ============================================================
-- V1.76: 结构对账（幂等）
-- 背景：历史库存在部分迁移未执行导致的缺列/约束不一致：
--   1. payment_order 缺活动订单快照字段 -> 支付下单与活动定时任务报 Unknown column
--   2. operation_log.tenant_id NOT NULL -> 平台管理员（无租户）审计写入失败
--   3. sys_user 缺头像/登录信息字段 -> 后台用户列表 BadSqlGrammar
--   4. xianyu_sys_setting 缺 description/deleted -> 启动时桥接实例令牌持久化失败
--   5. notification_channel_default 全局默认通知渠道表
-- 本文件使用 INFORMATION_SCHEMA + PREPARE 实现幂等，可重复执行。
-- ============================================================

-- 1. payment_order 活动订单字段
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_order' AND COLUMN_NAME = 'activity_id');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE payment_order ADD COLUMN activity_id BIGINT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_order' AND COLUMN_NAME = 'activity_plan_id');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE payment_order ADD COLUMN activity_plan_id BIGINT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_order' AND COLUMN_NAME = 'activity_name');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE payment_order ADD COLUMN activity_name VARCHAR(100) NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_order' AND COLUMN_NAME = 'original_price_cent');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE payment_order ADD COLUMN original_price_cent BIGINT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_order' AND COLUMN_NAME = 'activity_price_cent');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE payment_order ADD COLUMN activity_price_cent BIGINT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_order' AND COLUMN_NAME = 'discount_cent');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE payment_order ADD COLUMN discount_cent BIGINT NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_order' AND COLUMN_NAME = 'is_activity_order');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE payment_order ADD COLUMN is_activity_order TINYINT NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_order' AND COLUMN_NAME = 'quota_preoccupied');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE payment_order ADD COLUMN quota_preoccupied TINYINT NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_order' AND COLUMN_NAME = 'activity_rule_version');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE payment_order ADD COLUMN activity_rule_version INT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_order' AND INDEX_NAME = 'idx_payment_order_activity');
SET @sql = IF(@idx_exists = 0,
  'ALTER TABLE payment_order ADD INDEX idx_payment_order_activity (activity_id, is_activity_order, deleted)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. 平台管理员的审计日志允许 tenant_id 为空
ALTER TABLE operation_log MODIFY COLUMN tenant_id BIGINT NULL;

-- 3. sys_user 头像/类型/登录信息
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sys_user' AND COLUMN_NAME = 'avatar');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE sys_user ADD COLUMN avatar TEXT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sys_user' AND COLUMN_NAME = 'user_type');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE sys_user ADD COLUMN user_type TINYINT DEFAULT 1', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sys_user' AND COLUMN_NAME = 'last_login_time');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE sys_user ADD COLUMN last_login_time DATETIME NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sys_user' AND COLUMN_NAME = 'last_login_ip');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE sys_user ADD COLUMN last_login_ip VARCHAR(50) NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. xianyu_sys_setting：表不存在则创建，补齐列与唯一键
CREATE TABLE IF NOT EXISTS xianyu_sys_setting (
    id BIGINT PRIMARY KEY AUTO_INCREMENT,
    setting_key VARCHAR(100) NOT NULL,
    setting_value TEXT,
    description VARCHAR(500),
    deleted TINYINT NOT NULL DEFAULT 0,
    created_time DATETIME,
    updated_time DATETIME,
    UNIQUE KEY uk_xianyu_sys_setting_key(setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xianyu_sys_setting' AND COLUMN_NAME = 'description');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE xianyu_sys_setting ADD COLUMN description VARCHAR(500) NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xianyu_sys_setting' AND COLUMN_NAME = 'deleted');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE xianyu_sys_setting ADD COLUMN deleted TINYINT NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xianyu_sys_setting' AND INDEX_NAME = 'uk_xianyu_sys_setting_key');
SET @sql = IF(@idx_exists = 0,
  'ALTER TABLE xianyu_sys_setting ADD UNIQUE KEY uk_xianyu_sys_setting_key (setting_key)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5. 全局默认通知渠道
CREATE TABLE IF NOT EXISTS notification_channel_default (
    id BIGINT PRIMARY KEY AUTO_INCREMENT,
    channel_key VARCHAR(64) NOT NULL,
    name VARCHAR(120) NOT NULL,
    channel_type VARCHAR(32) NOT NULL,
    enabled TINYINT NOT NULL DEFAULT 0,
    config_json JSON NOT NULL,
    created_time DATETIME,
    updated_time DATETIME,
    deleted TINYINT DEFAULT 0,
    UNIQUE KEY uk_ncd_channel_key(channel_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO notification_channel_default(channel_key, name, channel_type, enabled, config_json, created_time, updated_time, deleted) VALUES
('webhook','通用 Webhook','webhook',0,'{}',NOW(),NOW(),0),
('feishu','飞书机器人','feishu',0,'{}',NOW(),NOW(),0),
('dingtalk','钉钉机器人','dingtalk',0,'{}',NOW(),NOW(),0),
('wechat_work','企业微信群机器人','wechat_work',0,'{}',NOW(),NOW(),0),
('pushplus','Push Plus','pushplus',0,'{}',NOW(),NOW(),0);