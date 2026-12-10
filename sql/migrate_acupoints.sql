-- 穴位字典（外治处方选穴用）
-- 为什么有这张表：外治处方的「穴位或部位」此前是自由文本，医生各写各的——同一条经的穴写成
-- 「足三里」「足三裏」「ST36」三种写法，统计没法按穴聚合，处方笺也没法标准化呈现。
-- 这里只放标准穴位知识（归经/定位/主治/常用手法），不含任何患者数据。
-- 幂等：按 name 唯一键 + INSERT IGNORE，复跑不重复插入。

CREATE TABLE IF NOT EXISTS `acupoints` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(30) NOT NULL COMMENT '穴位名（标准名）',
  `code` varchar(16) NOT NULL DEFAULT '' COMMENT '国际代码，如 LI4/ST36',
  `meridian` varchar(30) NOT NULL DEFAULT '' COMMENT '归经',
  `location` varchar(255) NOT NULL DEFAULT '' COMMENT '定位',
  `indication` varchar(255) NOT NULL DEFAULT '' COMMENT '主治要点',
  `method` varchar(40) NOT NULL DEFAULT '' COMMENT '常用手法（针/灸/刺络/推拿等）',
  `is_extra` tinyint(1) NOT NULL DEFAULT '0' COMMENT '经外奇穴/阿是穴',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_name` (`name`),
  KEY `idx_meridian` (`meridian`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
