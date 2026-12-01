-- 审计记录内容禁改：audit_logs 的内容列不允许 UPDATE
--
-- 为什么要有这道约束：哈希链与行签名是「事后查得出」，不是「当场改不动」。有人直接
-- UPDATE 一行改掉摘要，链会报篡改——但那已经是事后了；而且改库的人若把整段哈希重算，
-- 只剩行签名一层（要不知道密钥才拦得住）。数据库层再加一道：内容列一律拒绝修改，
-- 改内容这件事只能靠「再写一行」来表达（审计只增不改）。
--
-- 允许改的列只有三列：prev_hash / row_hash / row_sig。它们是「链与签名的维护列」，
-- 回填脚本（scripts/backfill_audit_chain.php、scripts/audit_sign_backfill.php）要修正它们；
-- 这三列不改「事实」，只改「事实的凭据形态」，所以放行。
--
-- 维护逃逸：会话变量 @yyb_audit_allow=1 时放行内容修改。只有「确实要改历史事实」的场合
-- （如测试脚本 scripts/t_audit_sig.php 故意改一行演示篡改检测）才需要显式打开，
-- 默认关闭——默认拒绝才是这道约束的意义。
--
-- 幂等：先 DROP IF EXISTS 再建，可重复执行。注意这个文件要用 mysql 客户端跑
-- （DELIMITER 是客户端指令，PDO 不认）。

DELIMITER $$
DROP TRIGGER IF EXISTS audit_logs_immutable_upd $$
CREATE TRIGGER audit_logs_immutable_upd BEFORE UPDATE ON audit_logs FOR EACH ROW
BEGIN
  IF (@yyb_audit_allow IS NULL OR @yyb_audit_allow = 0) THEN
    IF NOT (NEW.uid        <=> OLD.uid)
    OR NOT (NEW.username   <=> OLD.username)
    OR NOT (NEW.role       <=> OLD.role)
    OR NOT (NEW.action     <=> OLD.action)
    OR NOT (NEW.target_type<=> OLD.target_type)
    OR NOT (NEW.target_id  <=> OLD.target_id)
    OR NOT (NEW.visit_id   <=> OLD.visit_id)
    OR NOT (NEW.patient_id <=> OLD.patient_id)
    OR NOT (NEW.summary    <=> OLD.summary)
    OR NOT (NEW.before_json<=> OLD.before_json)
    OR NOT (NEW.after_json <=> OLD.after_json)
    OR NOT (NEW.diff_json  <=> OLD.diff_json)
    OR NOT (NEW.ip         <=> OLD.ip)
    OR NOT (NEW.created_at <=> OLD.created_at) THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'audit_logs 只增不改：内容列被改动（维护脚本请先 SET @yyb_audit_allow=1）';
    END IF;
  END IF;
END $$
DELIMITER ;
