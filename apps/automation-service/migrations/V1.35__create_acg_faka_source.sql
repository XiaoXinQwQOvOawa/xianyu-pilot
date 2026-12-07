-- ============================================================
-- V1.35__create_acg_faka_source.sql
-- ACG-Faka 发卡网外部卡密组配置：
--   每个 card_group 最多绑定一个发卡网货源（tenant_id + card_group_id 唯一）。
--   客户端私钥以 enc:v1: 前缀的 AES-GCM 密文保存，密钥由 COOKIE_CRYPTO_SECRET 派生。
-- ============================================================

CREATE TABLE IF NOT EXISTS `acg_faka_source` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `tenant_id` BIGINT NOT NULL COMMENT '租户ID',
    `user_id` BIGINT NULL COMMENT '所属用户ID',
    `card_group_id` BIGINT NOT NULL COMMENT '绑定的本地卡密组ID（card_group.id）',
    `name` VARCHAR(200) NOT NULL DEFAULT '' COMMENT '货源名称',
    `base_url` VARCHAR(500) NOT NULL COMMENT 'ACG-Faka 站点根地址',
    `commodity_id` BIGINT NOT NULL COMMENT '发卡网商品ID（commodity.id）',
    `race` VARCHAR(32) NULL COMMENT '可选：只提该种类的卡',
    `sku_json` JSON NULL COMMENT '可选：只提匹配该SKU的卡',
    `key_id` VARCHAR(100) NOT NULL DEFAULT '' COMMENT '与插件 key_id 对应',
    `client_private_key` TEXT NOT NULL COMMENT '客户端私钥（enc:v1: AES-GCM 密文）',
    `client_public_key` TEXT NOT NULL COMMENT '客户端公钥（PEM，给插件配置）',
    `server_public_key` TEXT NULL COMMENT '插件服务端公钥（PEM，用于校验响应签名）',
    `encrypt_payload` TINYINT NOT NULL DEFAULT 0 COMMENT '1=启用 RSA-OAEP + AES-GCM 载荷加密',
    `timeout_ms` INT NOT NULL DEFAULT 15000 COMMENT '请求超时毫秒',
    `status` TINYINT NOT NULL DEFAULT 1 COMMENT '1启用 0停用',
    `deleted` TINYINT NOT NULL DEFAULT 0,
    `last_check_time` DATETIME NULL COMMENT '最近一次连通性检查时间',
    `last_check_result` VARCHAR(500) NULL COMMENT '最近一次检查结果',
    `last_stock` INT NULL COMMENT '最近一次同步到的远程库存',
    `created_time` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_time` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_acg_faka_source_group` (`tenant_id`, `card_group_id`),
    KEY `idx_acg_faka_source_tenant` (`tenant_id`, `deleted`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ACG-Faka 发卡网外部卡密组配置';