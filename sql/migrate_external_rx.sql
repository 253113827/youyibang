/* 外治处方（2026-12-01）
 * 对标 ABC 的「外治处方」（针/灸/罐/痧/推/贴六型 + 穴位/部位）。原处方类型只有
 * 西药/中药/输液三类，针灸推拿这类只能塞在「治疗项目」里，没有处方形态，也打不出处方笺。
 * 这里给 prescriptions.type 加 external 一档。
 * MODIFY COLUMN 本身就是幂等的（重复执行结果一致），不必做存在性判断。 */

ALTER TABLE `prescriptions`
  MODIFY COLUMN `type` enum('western','chinese','infusion','external') NOT NULL DEFAULT 'western'
  COMMENT '处方类型：西药/中药/输液/外治';
