/* 药品知识库（2026-12-01）
 * ABC 有 20 万+ 说明书库；本项目原先只有药品字典的「名称/规格/价格/库存」，
 * 开方时看不到适应症、禁忌、相互作用，全靠医生记忆。
 * 一个品种一条（name+spec 唯一）：说明书是按规格写的，规格不同禁忌可能不同，合并成一条会误导。
 * 内置种子只放高频品种（真实规模靠 CSV 批量导入扩充，不假装自己有 20 万条）。 */

CREATE TABLE IF NOT EXISTS `drug_kb` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL COMMENT '药品名',
  `spec` varchar(80) NOT NULL DEFAULT '—' COMMENT '规格（说明书按规格写）',
  `category` enum('western','patent','herb','other') NOT NULL DEFAULT 'western' COMMENT '西药/中成药/饮片/其他',
  `manufacturer` varchar(80) NOT NULL DEFAULT '',
  `indications` text NOT NULL COMMENT '适应症/功能主治',
  `dosage` text,
  `contraindications` text COMMENT '禁忌',
  `adverse` text COMMENT '不良反应',
  `interactions` text COMMENT '药物相互作用',
  `precautions` text COMMENT '注意事项',
  `storage` varchar(255) NOT NULL DEFAULT '' COMMENT '贮藏',
  `source` varchar(120) NOT NULL DEFAULT '' COMMENT '来源（说明书/药监局/厂商）',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `uid` int(11) NOT NULL DEFAULT '0',
  `uname` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_name_spec` (`name`,`spec`),
  KEY `idx_cat` (`category`,`active`),
  KEY `idx_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='药品说明书知识库';
