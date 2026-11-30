/* 业务事件回调与开放 API（2026-12-01）
 * ABC 的「业务事件回调/开放 API」：本系统把业务结果推给第三方（webhook），
 * 第三方用密钥只读拉数据（openapi.php）。
 * 密钥只存哈希（明文只在创建时返回一次）；投递留痕并可重试，5 次失败后不再重试。 */

SET @db := DATABASE();

CREATE TABLE IF NOT EXISTS `webhook_subs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `event` varchar(40) NOT NULL COMMENT '事件名（* 表示全部）',
  `url` varchar(255) NOT NULL COMMENT '回调地址',
  `secret` varchar(64) NOT NULL DEFAULT '' COMMENT '签名密钥（HMAC-SHA256）',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `note` varchar(120) NOT NULL DEFAULT '',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_event` (`event`,`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='业务事件订阅';

CREATE TABLE IF NOT EXISTS `webhook_deliveries` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `sub_id` int(11) NOT NULL DEFAULT '0',
  `event` varchar(40) NOT NULL DEFAULT '',
  `payload` text NOT NULL,
  `status` enum('pending','retry','ok','failed') NOT NULL DEFAULT 'pending',
  `http_code` int(11) NOT NULL DEFAULT '0',
  `resp` varchar(500) NOT NULL DEFAULT '',
  `attempts` int(11) NOT NULL DEFAULT '0',
  `next_retry_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `delivered_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`,`next_retry_at`),
  KEY `idx_sub` (`sub_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='回调投递留痕';

CREATE TABLE IF NOT EXISTS `api_keys` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(60) NOT NULL DEFAULT '',
  `prefix` varchar(12) NOT NULL COMMENT '密钥前缀（明文可见，用于定位）',
  `secret_hash` varchar(64) NOT NULL COMMENT 'sha256(secret)，明文不落库',
  `scopes` varchar(120) NOT NULL DEFAULT '' COMMENT '访问范围（逗号分隔）',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `call_cnt` int(11) NOT NULL DEFAULT '0',
  `last_used_at` datetime DEFAULT NULL,
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_prefix` (`prefix`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='开放 API 密钥';
