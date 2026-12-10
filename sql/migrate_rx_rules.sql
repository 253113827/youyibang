/* 有医帮 - 处方审核规则库（阶段二第 2 项）
 * 规则类型：
 *   pair      配伍禁忌（十八反/十九畏）——两侧药同时出现即命中
 *   limit     单味药每日（每剂）用量上限——超过上限即命中
 *   pregnancy 妊娠禁忌/慎用——女性且诊断含孕产相关字样时生效
 *   special   特殊人群（儿童/高龄）提示
 * level=block 命中即拦截保存；level=warn 仅提示。
 * 口径说明：中药 qty 为每剂克数，一剂一日，故直接与药典每日用量上限比较。
 * 脚本可重复执行（code 唯一键 + ON DUPLICATE KEY UPDATE）。 */

CREATE TABLE IF NOT EXISTS rx_rules (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(48) NOT NULL,
    kind ENUM('pair','limit','pregnancy','special') NOT NULL,
    level ENUM('block','warn') NOT NULL DEFAULT 'warn',
    title VARCHAR(120) NOT NULL,
    terms_a TEXT NOT NULL,
    terms_b TEXT NULL,
    max_dose DECIMAL(10,2) NULL,
    dose_unit VARCHAR(10) NOT NULL DEFAULT 'g',
    cond_json VARCHAR(255) NULL,
    note TEXT,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_code (code),
    KEY idx_kind (kind, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* ---------- 十八反 ---------- */
INSERT INTO rx_rules (code, kind, level, title, terms_a, terms_b, note) VALUES
('sf_gancao','pair','block','十八反：甘草反甘遂、大戟、海藻、芫花',
 '["甘草","炙甘草","生甘草","甘草梢"]',
 '["甘遂","醋甘遂","大戟","京大戟","海藻","芫花","醋芫花"]',
 '《儒门事亲》十八反。两药同方即为禁忌，须拆方或换药。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), terms_b=VALUES(terms_b), note=VALUES(note);

INSERT INTO rx_rules (code, kind, level, title, terms_a, terms_b, note) VALUES
('sf_wutou','pair','block','十八反：乌头（川乌/草乌/附子）反半夏、瓜蒌、贝母、白蔹、白及',
 '["川乌","制川乌","草乌","制草乌","附子","制附子","黑顺片","白附片","淡附片"]',
 '["半夏","法半夏","姜半夏","清半夏","生半夏","天南星","制天南星","瓜蒌","全瓜蒌","瓜蒌皮","瓜蒌子","天花粉","川贝母","浙贝母","平贝母","伊贝母","白蔹","白及"]',
 '《儒门事亲》十八反。附子与半夏同用属最常见误配，必须拆方。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), terms_b=VALUES(terms_b), note=VALUES(note);

INSERT INTO rx_rules (code, kind, level, title, terms_a, terms_b, note) VALUES
('sf_lilu','pair','block','十八反：藜芦反人参、沙参、丹参、玄参、苦参、细辛、芍药',
 '["藜芦"]',
 '["人参","红参","西洋参","沙参","南沙参","北沙参","丹参","玄参","苦参","细辛","白芍","赤芍","芍药"]',
 '《儒门事亲》十八反。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), terms_b=VALUES(terms_b), note=VALUES(note);

/* ---------- 十九畏 ---------- */
INSERT INTO rx_rules (code, kind, level, title, terms_a, terms_b, note) VALUES
('sw_liuhuang','pair','block','十九畏：硫黄畏朴硝（芒硝）',
 '["硫黄","硫磺"]','["朴硝","芒硝","玄明粉"]','《医经小学》十九畏。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), terms_b=VALUES(terms_b), note=VALUES(note);

INSERT INTO rx_rules (code, kind, level, title, terms_a, terms_b, note) VALUES
('sw_shuiyin','pair','block','十九畏：水银畏砒霜',
 '["水银"]','["砒霜","信石"]','《医经小学》十九畏。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), terms_b=VALUES(terms_b), note=VALUES(note);

INSERT INTO rx_rules (code, kind, level, title, terms_a, terms_b, note) VALUES
('sw_langdu','pair','block','十九畏：狼毒畏密陀僧',
 '["狼毒"]','["密陀僧"]','《医经小学》十九畏。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), terms_b=VALUES(terms_b), note=VALUES(note);

INSERT INTO rx_rules (code, kind, level, title, terms_a, terms_b, note) VALUES
('sw_badou','pair','block','十九畏：巴豆畏牵牛（牵牛子）',
 '["巴豆","巴豆霜"]','["牵牛子","黑丑","白丑"]','《医经小学》十九畏。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), terms_b=VALUES(terms_b), note=VALUES(note);

INSERT INTO rx_rules (code, kind, level, title, terms_a, terms_b, note) VALUES
('sw_dingxiang','pair','block','十九畏：丁香畏郁金',
 '["丁香","公丁香","母丁香"]','["郁金"]','《医经小学》十九畏。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), terms_b=VALUES(terms_b), note=VALUES(note);

INSERT INTO rx_rules (code, kind, level, title, terms_a, terms_b, note) VALUES
('sw_chuanwu','pair','block','十九畏：川乌、草乌畏犀角',
 '["川乌","制川乌","草乌","制草乌"]','["犀角","水牛角"]','《医经小学》十九畏（犀角现多以水牛角代用）。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), terms_b=VALUES(terms_b), note=VALUES(note);

INSERT INTO rx_rules (code, kind, level, title, terms_a, terms_b, note) VALUES
('sw_yaxiao','pair','block','十九畏：牙硝畏三棱',
 '["牙硝","芒硝"]','["三棱"]','《医经小学》十九畏。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), terms_b=VALUES(terms_b), note=VALUES(note);

INSERT INTO rx_rules (code, kind, level, title, terms_a, terms_b, note) VALUES
('sw_guigui','pair','block','十九畏：官桂（肉桂）畏石脂',
 '["肉桂","官桂"]','["赤石脂","石脂"]','《医经小学》十九畏。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), terms_b=VALUES(terms_b), note=VALUES(note);

INSERT INTO rx_rules (code, kind, level, title, terms_a, terms_b, note) VALUES
('sw_renshen','pair','block','十九畏：人参畏五灵脂',
 '["人参","红参","西洋参","生晒参"]','["五灵脂","炒五灵脂","醋五灵脂"]','《医经小学》十九畏。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), terms_b=VALUES(terms_b), note=VALUES(note);

/* ---------- 毒性药/烈性药用量上限（每剂克数，比药典每日上限从严） ---------- */
INSERT INTO rx_rules (code, kind, level, title, terms_a, max_dose, dose_unit, note) VALUES
('lm_fuzi','limit','block','用量上限：附子（制附子/黑顺片/白附片）每剂不超过 15g','["附子","制附子","黑顺片","白附片","淡附片"]',15,'g','药典 3–15g，须先煎。'),
('lm_chuanwu','limit','block','用量上限：川乌每剂不超过 3g','["川乌","制川乌"]',3,'g','药典 1.5–3g，须先煎。'),
('lm_caowu','limit','block','用量上限：草乌每剂不超过 3g','["草乌","制草乌"]',3,'g','药典 1.5–3g，须先煎。'),
('lm_banxia','limit','block','用量上限：半夏（法/姜/清半夏）每剂不超过 9g','["半夏","法半夏","姜半夏","清半夏","生半夏"]',9,'g','药典 3–9g，生半夏毒性更大。'),
('lm_nanxing','limit','block','用量上限：天南星每剂不超过 9g','["天南星","制天南星","胆南星"]',9,'g','药典 3–9g。'),
('lm_xixin','limit','block','用量上限：细辛每剂不超过 3g（细辛不过钱）','["细辛"]',3,'g','"细辛不过钱"约 3g。'),
('lm_gansui','limit','block','用量上限：甘遂每剂不超过 1.5g','["甘遂","醋甘遂"]',1.5,'g','药典 0.5–1.5g，入丸散。'),
('lm_yuanhua','limit','block','用量上限：芫花每剂不超过 3g','["芫花","醋芫花"]',3,'g','药典 1.5–3g。'),
('lm_daji','limit','block','用量上限：大戟每剂不超过 3g','["大戟","京大戟"]',3,'g','药典 1.5–3g。'),
('lm_maqianzi','limit','block','用量上限：马钱子每剂不超过 0.6g','["马钱子","制马钱子"]',0.6,'g','药典 0.3–0.6g，入丸散。'),
('lm_kuxingren','limit','warn','用量上限：苦杏仁每剂不超过 10g','["苦杏仁","炒苦杏仁"]',10,'g','药典 5–10g，含苦杏仁苷。'),
('lm_wuzhuyu','limit','warn','用量上限：吴茱萸每剂不超过 5g','["吴茱萸","制吴茱萸"]',5,'g','药典 2–5g。'),
('lm_shuizhi','limit','warn','用量上限：水蛭每剂不超过 3g','["水蛭","烫水蛭"]',3,'g','药典 1–3g。'),
('lm_wugong','limit','warn','用量上限：蜈蚣每剂不超过 5g','["蜈蚣"]',5,'g','药典 3–5g。'),
('lm_quanxie','limit','warn','用量上限：全蝎每剂不超过 6g','["全蝎","淡全蝎"]',6,'g','药典 3–6g。'),
('lm_mahuang','limit','warn','用量上限：麻黄每剂不超过 10g','["麻黄","生麻黄","炙麻黄"]',10,'g','药典 2–10g。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), max_dose=VALUES(max_dose), note=VALUES(note);

/* ---------- 妊娠禁忌 / 慎用 ---------- */
INSERT INTO rx_rules (code, kind, level, title, terms_a, note) VALUES
('pg_forbid','pregnancy','block','妊娠禁用：巴豆、牵牛子、大戟、甘遂、芫花、水蛭、虻虫、麝香、三棱、莪术、斑蝥、川乌、草乌、天南星',
 '["巴豆","巴豆霜","牵牛子","黑丑","白丑","大戟","京大戟","甘遂","醋甘遂","芫花","醋芫花","水蛭","烫水蛭","虻虫","麝香","三棱","莪术","斑蝥","川乌","草乌","天南星","水银","砒霜"]',
 '妊娠期绝对禁忌，须换药。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), note=VALUES(note);

INSERT INTO rx_rules (code, kind, level, title, terms_a, note) VALUES
('pg_care','pregnancy','warn','妊娠慎用：桃仁、红花、大黄、枳实、附子、干姜、肉桂、半夏、牛膝、常山、瞿麦、冬葵子',
 '["桃仁","红花","大黄","枳实","附子","制附子","干姜","肉桂","官桂","半夏","法半夏","姜半夏","牛膝","常山","瞿麦","冬葵子"]',
 '妊娠期慎用，需权衡剂量与疗程。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), note=VALUES(note);

/* ---------- 特殊人群 ---------- */
INSERT INTO rx_rules (code, kind, level, title, terms_a, cond_json, note) VALUES
('sp_child','special','warn','儿童慎用毒性药（未满 14 岁建议减量并注明）',
 '["附子","制附子","川乌","制川乌","草乌","制草乌","半夏","法半夏","姜半夏","天南星","细辛","甘遂","芫花","大戟","马钱子","蜈蚣","全蝎","水蛭","吴茱萸"]',
 '{"age_max":14}','儿童脏腑未充，毒性药宜减量并密切观察。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), cond_json=VALUES(cond_json), note=VALUES(note);

INSERT INTO rx_rules (code, kind, level, title, terms_a, cond_json, note) VALUES
('sp_old','special','warn','高龄慎用峻烈药（70 岁以上建议减量）',
 '["甘遂","芫花","大戟","巴豆","牵牛子","大黄","芒硝","马钱子"]',
 '{"age_min":70}','高龄正气多虚，峻下逐水之品宜减量。')
ON DUPLICATE KEY UPDATE title=VALUES(title), terms_a=VALUES(terms_a), cond_json=VALUES(cond_json), note=VALUES(note);
