-- 有医帮 · AI 模型配置表（第八十二章）
-- 为什么不用 sec_config：那是"安全基线"（密码策略/锁定阈值），键值都是标量；
-- AI 端点是"有序列表"（按顺序故障切换），需要排序位与启停状态，单独建表更清楚。
-- k 允许重复的本质：每个端点一行，靠 sort 排序决定切换顺序，enabled=0 表示停用不删。
CREATE TABLE IF NOT EXISTS ai_endpoints (
  id       INT AUTO_INCREMENT PRIMARY KEY,
  sort     INT NOT NULL DEFAULT 0 COMMENT '切换顺序，小者先用',
  base     VARCHAR(255) NOT NULL COMMENT 'OpenAI 兼容端点（如 http://127.0.0.1:18771/v1）',
  api_key  VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'API-Key',
  model    VARCHAR(120) NOT NULL COMMENT '模型名',
  note     VARCHAR(255) NOT NULL DEFAULT '' COMMENT '备注（如：SSH 隧道→局域网网关）',
  enabled  TINYINT NOT NULL DEFAULT 1 COMMENT '1 启用 / 0 停用（停用保留配置不删行）',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI 模型端点配置（llm_chat 按 sort 顺序故障切换）';
