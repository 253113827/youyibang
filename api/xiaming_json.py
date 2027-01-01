# -*- coding=utf-8 -*-
"""施宣赫【太素八部】详细测算（一甲子逐年白话披露）

用法：python3 xiaming_json.py "1985-02-22" "11:30" 118.1 female
输出 JSON：{ok, detail:{...}}，供 reception.php 的「五运六气详细测算」按钮调用。

依据（均为施宣赫【太素八部】口径，不引其他流派）：
- 旺衰数值法：月令旺相休囚死配 5/4/3/2/1，同党（印+比劫）对异党（官杀+财+食伤），
  坐下地支再加 1（太素八部 p39–40）。
- 用神三法：调候为急 > 扶抑（身强抑、身弱扶）> 通关（太素八部 p40–44）。
- 十神/六亲：印为母、偏财为父、比劫为兄弟姐妹；男命正财为妻、正官为女、七杀为儿；
  女命正官为夫、七杀为偏缘、食神为女、伤官为儿（太素八部 p59、p87–89）。
- 神煞：天乙贵人（p67）、羊刃驿马魁罡（p69）、华盖（p76）、空亡（p78–79）。
- 格局：月令本气十神定格局；官杀混杂、伤官见官按 p61、p86 提示。
- 流年以立春为界，大运起运沿用排盘引擎的简化口径（每 10 年一运），已在文末声明。
全部断语用大白话，只讲倾向、不作绝对化断言，健康只作调护提醒、不构成诊断。
"""
import json
import sys
from datetime import date

import sxtwl

import bazi_json as B

Gan, Zhi = B.Gan, B.Zhi
GI, ZI = B.GI, B.ZI
WX_G, WX_Z = B.WX_G, B.WX_Z
WX_ORDER = ["木", "火", "土", "金", "水"]
SHENG = {"木": "火", "火": "土", "土": "金", "金": "水", "水": "木"}
KE = {"木": "土", "土": "水", "水": "火", "火": "金", "金": "木"}
SHENG_ME = {v: k for k, v in SHENG.items()}   # 生我者
KE_ME = {v: k for k, v in KE.items()}         # 克我者
ZI_CHONG = {("子", "午"), ("丑", "未"), ("寅", "申"), ("卯", "酉"), ("辰", "戌"), ("巳", "亥")}
ZI_HE = {("子", "丑"), ("寅", "亥"), ("卯", "戌"), ("辰", "酉"), ("巳", "申"), ("午", "未")}
ZI_HAI = {("子", "未"), ("丑", "午"), ("寅", "巳"), ("卯", "辰"), ("申", "亥"), ("酉", "戌")}
ZI_XING = {("寅", "巳"), ("巳", "申"), ("申", "寅"), ("丑", "戌"), ("戌", "未"), ("未", "丑"), ("子", "卯"), ("卯", "子")}
ZI_SELF_XING = {"辰", "午", "酉", "亥"}
GAN_HE = {("甲", "己"), ("乙", "庚"), ("丙", "辛"), ("丁", "壬"), ("戊", "癸")}
GAN_CHONG = {("甲", "庚"), ("乙", "辛"), ("丙", "壬"), ("丁", "癸")}

# 十干性情（太素八部 p21–29 十干体象白话）
GAN_XING = {
    "甲": "像一棵大树，正直有上进心、讲情义，喜欢带头张罗；认死理，转弯慢一点。",
    "乙": "像花草藤蔓，温和柔顺、会变通，擅长借力与协调；内心有主见，不爱硬碰硬。",
    "丙": "像太阳，热情外向、直爽大方、爱面子，乐于照顾人；脾气来得快去得也快。",
    "丁": "像灯火，外静内热、心思细腻、敏感重感情，喜欢钻研；容易想得多、睡不好。",
    "戊": "像城墙高山，稳重厚道、守信能扛事，包容力强；反应偏慢，认准了很固执。",
    "己": "像田园土，亲切随和、细心务实、能忍能容；顾虑多，常替别人操心。",
    "庚": "像刀剑矿石，刚直果断、讲义气、行动力强；说话直，容易无意中得罪人。",
    "辛": "像珠玉首饰，爱美讲究、细致敏感、自尊心强、要面子；灵巧、有审美和才气。",
    "壬": "像江河大海，聪明豪爽、心胸开阔、应变快、爱自由；有时随性、耐心不足。",
    "癸": "像雨露泉水，温柔内敛、想象力丰富、重感情、心思细；容易多愁善感、钻牛角尖。",
}
# 坐下十神（日支本气十神）白话
ZUOXIA = {
    "正官": "自律守规矩、重名声，做事有分寸，适合稳定平台或管理岗，也容易给自己压力。",
    "七杀": "抗压、利落、有魄力，做事说干就干；对自己要求高，容易紧绷急躁。",
    "正印": "好学、讲原则、心软有包容，和母亲/长辈缘分深，容易得到贵人照顾。",
    "偏印": "思维独特、爱钻研冷门，主观性强；想得多，偶尔有孤独感或不被理解。",
    "正财": "务实顾家、会过日子、对钱有规划，做事讲实际，不喜欢虚的。",
    "偏财": "人缘活络、大方、机会多，花钱也爽，容易得外界或长辈的助力。",
    "食神": "随和有福气、爱美食、心态宽，表达温和，适合技术、服务、餐饮、带人。",
    "伤官": "聪明外露、口才好、不服输，创意强；容易看不惯规矩、顶撞上级。",
    "比肩": "自立、主见强，靠朋友也肯帮朋友，竞争意识好，有利有弊。",
    "劫财": "行动力强、敢冒险、人情重，也容易为朋友破费、替人担保。",
}
SS_FAMILY_ROLE = {
    "正印": "母亲、长辈、老师贵人", "偏印": "继母/长辈偏缘、专业上的引路人",
    "偏财": "父亲、外界机会（男命也主偏缘）", "正财": "男命的妻子、稳定收入",
    "比肩": "同辈、兄弟姐妹、合作伙伴", "劫财": "兄弟朋友、竞争与开销",
    "正官": "男命的女儿、工作职位与规矩（女命的丈夫）", "七杀": "男命的儿子、压力与挑战（女命的偏缘/强势对象）",
    "食神": "女命的女儿、表达与享受", "伤官": "女命的儿子、才华与锋芒",
}
SS_EVENT = {
    "比肩": "同辈朋友、合作的事变多，也容易有不小的开销或竞争；合伙办事先把账和分工说清。",
    "劫财": "人情往来、借贷、担保类的事多，钱容易左手进右手出；大额支出与合作留书面凭据。",
    "食神": "心思活、想表达想尝试，吃喝应酬也多；适合学手艺、做内容、带新人，心情总体舒展。",
    "伤官": "想法多、口才旺，容易看不惯规矩或与上级较劲；适合搞创作、技术攻关，少争一时之气。",
    "偏财": "赚钱机会与开销都多、人面广；男命也主异性缘活跃，女命主父亲之事与消费支出。",
    "正财": "踏实做事、正职收入为主的一年；男命主妻子/家庭，适合置办家当、做长期打算。",
    "七杀": "压力、任务、检查考核多，容易碰到强势的人或突发变动；扛住了是升级，急了容易出错。",
    "正官": "工作、职位、证照、规范的事为主，适合考试升职、定名分；女命也主丈夫/正缘。",
    "偏印": "想得多、学得进，适合进修、钻研冷门或安静独处；也容易多虑、失眠，别钻牛角尖。",
    "正印": "贵人、长辈、学习、证书、房产文书类的事顺一些；适合读书进修、签正式文件，也主母亲。",
}
SS_HEALTH = {
    "比肩": "体力尚可但别逞强，运动损伤与肩颈劳损要防。",
    "劫财": "应酬多、肝火易旺，少酒少熬夜，防意外磕碰。",
    "食神": "胃口好容易吃多，注意体重、血糖血脂；脾胃宜七分饱。",
    "伤官": "情绪起伏、睡眠浅，注意咽喉、神经紧绷与血压波动。",
    "偏财": "酒局应酬多，注意肝胆、血脂与脾胃湿热。",
    "正财": "操劳务实，注意颈肩腰劳损与饮食不规律伤胃。",
    "七杀": "压力大，注意血压、心脏负荷、头颈外伤与睡眠。",
    "正官": "思虑规矩多，注意头痛、颈肩紧张与脾胃受制。",
    "偏印": "想得多，注意失眠、食欲差、内分泌与情绪低落。",
    "正印": "总体有护，但别久坐少动，注意脾胃运化与体重。",
}
YOUTH_SS = {
    "比肩": "同学朋友玩在一起，讲义气、爱扎堆，也容易因玩伴分心；注意别逞强。",
    "劫财": "好动、爱跟同伴比，零花钱和东西容易借来借去；运动防磕碰。",
    "食神": "胃口好、爱玩爱表达，兴趣班和才艺容易出彩；零食别吃太多。",
    "伤官": "聪明、点子多、嘴快，容易跟老师顶嘴；适合学才艺、编程、动手类。",
    "偏财": "爱新鲜、花钱大方，红包零花钱多；朋友多但要防被人带着玩野。",
    "正财": "踏实认真，学习偏稳，也懂事会帮家里做事；别给自己太大压力。",
    "七杀": "管得严、竞争多，容易遇到严厉老师；扛住了进步快，别被吓住。",
    "正官": "守纪律、当小干部的机会多，也容易考试紧张；适合定目标按步走。",
    "偏印": "爱想、爱钻研课本外的东西，偏科或独来独往；别熬夜、多跟人聊。",
    "正印": "老师长辈照顾多，学习考试偏顺；适合多读书打基础，别被宠懒。",
}
YOUTH_FAMILY = {
    "比肩": "兄弟姐妹或同学玩伴来往多，容易为朋友分心或花零花钱",
    "劫财": "和同辈攀比、借东西的事多，注意引导，别让孩子替人扛事",
    "食神": "兴趣和吃穿的事多，家里气氛轻松；注意控制零食与体重",
    "伤官": "孩子主见强、爱顶嘴，家长少硬压、多讲道理，留意情绪与睡眠",
    "偏财": "父亲忙或家里为钱的事商量多，孩子花销也大，量入为出",
    "正财": "父亲踏实顾家、家用有条理，孩子也懂事；注意别太省着孩子",
    "七杀": "管教偏严或孩子压力大，防磕碰、防惊吓，多鼓励少责备",
    "正官": "家里讲规矩、孩子也自律，学业有目标；别用名次压太紧",
    "偏印": "孩子心思重、爱独处，多陪伴多聊天，留意食欲与睡眠",
    "正印": "母亲/长辈照顾多、学习有贵人；注意别过度包办，让孩子自己动手",
}
YOUTH_HEALTH = {
    "比肩": "跑跳多，防磕碰与运动扭伤；别逞强。",
    "劫财": "好动易磕碰，骑车运动戴好护具；别跟同伴比危险动作。",
    "食神": "胃口好，防吃撑、零食过量与积食；多运动。",
    "伤官": "性子急、睡得浅，防感冒发烧与上火；少熬夜玩手机。",
    "偏财": "花销和零食多，注意肠胃与零花钱习惯。",
    "正财": "懂事但容易憋着，注意坐姿、视力与情绪表达。",
    "七杀": "压力大、易紧张，防惊吓磕碰，注意睡眠与食欲。",
    "正官": "守规矩易紧张，注意视力、坐姿、考试焦虑与睡眠。",
    "偏印": "想得多，注意食欲、睡眠与情绪，多带到户外。",
    "正印": "被照顾得好，防挑食与久坐，多运动晒太阳。",
}
WX_ORGAN = {
    "木": "肝胆、筋、目、情绪", "火": "心脏、小肠、血脉、睡眠", "土": "脾胃、肌肉、口",
    "金": "肺、大肠、皮肤、鼻咽", "水": "肾、膀胱、腰膝、耳与骨",
}
WX_SYMP = B.WX_SYMPTOMS


def gz_idx(gz):
    return next(k for k in range(60) if k % 10 == GI[gz[0]] and k % 12 == ZI[gz[1]])


def rel_gan(a, b):
    if (a, b) in GAN_HE or (b, a) in GAN_HE:
        return "合绊"
    if (a, b) in GAN_CHONG or (b, a) in GAN_CHONG:
        return "相克"
    return ""


def rel_zhi(a, b):
    if a == b:
        return "伏吟"
    if (a, b) in ZI_CHONG or (b, a) in ZI_CHONG:
        return "相冲"
    if (a, b) in ZI_HE or (b, a) in ZI_HE:
        return "六合"
    if (a, b) in ZI_HAI or (b, a) in ZI_HAI:
        return "相害"
    if (a, b) in ZI_XING or (b, a) in ZI_XING:
        return "相刑"
    return ""


def build_chart(solar_str, clock_str, lon, sex):
    y, m, d = [int(x) for x in solar_str.split("-")]
    hh, mm = [int(x) for x in clock_str.split(":")]
    N = date(y, m, d).timetuple().tm_yday
    lm = (lon - 120) * 4
    em = B.eot_min(N)
    ts = (hh * 60 + mm + lm + em) % 1440
    zhi_idx = int(((ts / 60) + 1) % 24 // 2)
    zhi_name = Zhi[zhi_idx]
    day = sxtwl.fromSolar(y, m, d)
    yg, mg, dg = day.getYearGZ(True), day.getMonthGZ(), day.getDayGZ()
    yc = Gan[yg.tg] + Zhi[yg.dz]
    mc = Gan[mg.tg] + Zhi[mg.dz]
    dc = Gan[dg.tg] + Zhi[dg.dz]
    hc = B.wudun(dg.tg, zhi_name)
    pillars = [("年柱", yc), ("月柱", mc), ("日柱", dc), ("时柱", hc)]
    return {
        "solar": solar_str, "time": clock_str, "lon": lon,
        "sex_male": sex == "male", "birth_year": y,
        "pillars": pillars, "day_idx": dg.tg,
        "day_gan": Gan[dg.tg], "day_zhi": Zhi[dg.dz],
        "year_gan_idx": yg.tg, "year_zhi_idx": yg.dz, "month_zhi": Zhi[mg.dz],
        "month_gz_idx": gz_idx(mc), "day_gz_idx": gz_idx(dc),
        "zhen": "%02d:%02d" % (int(ts) // 60, int(ts) % 60),
        "shichen": zhi_name + "时",
    }


def state_of(wx, month_wx):
    """月令五态：旺5 相4 休3 囚2 死1（太素八部 p39）"""
    if wx == month_wx:
        return 5, "旺"
    if SHENG[month_wx] == wx:
        return 4, "相"
    if SHENG[wx] == month_wx:
        return 3, "休"
    if KE[wx] == month_wx:
        return 2, "囚"
    return 1, "死"


def compute_wangshuai(ch):
    """数值法算旺衰：八个字按月令五态计分，日支+1，同党=生我+同我（太素八部 p39–40）"""
    month_wx = WX_Z[ZI[ch["month_zhi"]]]
    day_wx = WX_G[ch["day_idx"]]
    sheng_wx = SHENG_ME[day_wx]
    items = []
    for i, (label, gz) in enumerate(ch["pillars"]):
        g_char, z_char = gz[0], gz[1]
        g_wx, z_wx = WX_G[GI[g_char]], WX_Z[ZI[z_char]]
        gw, gs = state_of(g_wx, month_wx)
        zw, zs = state_of(z_wx, month_wx)
        if label == "日柱":
            zw += 1  # 坐下对日主影响最大，加 1
        items.append({"where": label + "天干", "char": g_char, "wx": g_wx, "state": gs, "score": gw})
        items.append({"where": label + "地支", "char": z_char, "wx": z_wx, "state": zs, "score": zw})
    by_wx = {w: 0 for w in WX_ORDER}
    for it in items:
        by_wx[it["wx"]] += it["score"]
    same = by_wx[day_wx] + by_wx[sheng_wx]
    diff = sum(by_wx.values()) - same
    total = same + diff
    ratio = round(same / total, 3) if total else 0.5
    if ratio >= 0.56:
        level = "身强"
    elif ratio >= 0.51:
        level = "偏强"
    elif ratio > 0.49:
        level = "中和（略偏强）" if ratio >= 0.5 else "中和（略偏弱）"
    elif ratio > 0.44:
        level = "偏弱"
    else:
        level = "身弱"
    # 得令/得地/得势
    d_state_w, d_state = state_of(day_wx, month_wx)
    day_zhi_wx = WX_Z[ZI[ch["day_zhi"]]]
    de_ling = d_state in ("旺", "相")
    de_di = day_zhi_wx in (day_wx, sheng_wx) or any(
        WX_G[GI[g]] in (day_wx, sheng_wx) for g in B.CANGGAN[ch["day_zhi"]])
    support_cnt = sum(1 for it in items if it["wx"] in (day_wx, sheng_wx))
    de_shi = support_cnt >= 4
    strong = ratio >= 0.5
    return {
        "month_wx": month_wx, "day_wx": day_wx, "sheng_wx": sheng_wx,
        "same": same, "diff": diff, "ratio": ratio, "level": level,
        "strong": strong, "by_wx": by_wx, "items": items,
        "de_ling": de_ling, "de_di": de_di, "de_shi": de_shi,
        "day_state": d_state, "support_cnt": support_cnt,
    }


def compute_yongshen(ch, ws):
    day_wx = ws["day_wx"]
    sheng = ws["sheng_wx"]
    wo_sheng = SHENG[day_wx]
    wo_ke = KE[day_wx]
    ke_me = KE_ME[day_wx]
    if ws["strong"]:
        yong = [ke_me]
        xi = [wo_ke, wo_sheng]
        ji = [day_wx, sheng]
        role_names = {"用神": "官杀（克我，给我立规矩、压担子）",
                      "喜神": "财星（我克）与食伤（我生，泄秀出力）",
                      "忌神": "印星（生我）与比劫（同我，越帮越旺）"}
    else:
        yong = [sheng]
        xi = [day_wx]
        ji = [ke_me, wo_ke, wo_sheng]
        role_names = {"用神": "印星（生我，贵人、学习、靠山）",
                      "喜神": "比劫（同我，朋友伙伴帮我分担）",
                      "忌神": "官杀（压我）、财星（耗我）、食伤（泄我）"}
    mz = ch["month_zhi"]
    tiaohou = None
    tiaohou_note = ""
    if mz in "亥子丑":
        tiaohou = "火"
        tiaohou_note = "生于冬月（亥子丑），天寒，先要火来暖局（调候为急）"
    elif mz in "巳午未":
        tiaohou = "水"
        tiaohou_note = "生于夏月（巳午未），天热，先要水来润局（调候为急）"
    else:
        tiaohou_note = "生于春/秋月，寒暖较适中，调候不急，以扶抑为主"
    # 通关：最旺与被克两行相战，取中间通关
    sorted_wx = sorted(ws["by_wx"].items(), key=lambda kv: -kv[1])
    top_wx = sorted_wx[0][0]
    tongguan = ""
    if len(sorted_wx) > 1:
        second_wx = sorted_wx[1][0]
        if KE[top_wx] == second_wx or KE[second_wx] == top_wx:
            med = SHENG[top_wx] if SHENG[top_wx] == SHENG_ME.get(second_wx, "") or KE[top_wx] == second_wx else SHENG[second_wx]
            # 通关五行：能同时化掉相克双方的那一行
            med = next((w for w in WX_ORDER if (KE[w] == top_wx or SHENG[w] == top_wx) and (SHENG[w] == second_wx or KE[second_wx] == w)), "")
            if top_wx in ("金", "木") and second_wx in ("金", "木"):
                med = "水"
            elif top_wx in ("水", "火") and second_wx in ("水", "火"):
                med = "木"
            elif top_wx in ("火", "金") and second_wx in ("火", "金"):
                med = "土"
            elif top_wx in ("金", "火") and second_wx in ("金", "火"):
                med = "土"
            elif top_wx in ("土", "水") and second_wx in ("土", "水"):
                med = "金"
            elif top_wx in ("木", "土") and second_wx in ("木", "土"):
                med = "火"
            elif top_wx in ("木", "金") and second_wx in ("木", "金"):
                med = "水"
            elif top_wx in ("土", "木") and second_wx in ("土", "木"):
                med = "火"
            if med:
                tongguan = ("%s与%s两气都偏旺，容易互相顶着来，可用%s在中间通关（气势一通，事情就顺）" %
                            (top_wx, second_wx, med))
    if tiaohou and tiaohou in ji:
        # 调候与扶抑冲突：说明并保留扶抑为主，调候作参考
        tiaohou_conflict = True
        tiaohou_note += "；不过按扶抑法此五行属忌，日常调候（如饮食居处）可借用，做事取舍仍以扶抑喜忌为主"
    else:
        tiaohou_conflict = False
        if tiaohou and tiaohou not in xi and tiaohou not in yong:
            xi = xi + [tiaohou]
    return {
        "yong": yong, "xi": xi, "ji": ji,
        "xi_all": yong + xi, "tiaohou": tiaohou, "tiaohou_note": tiaohou_note,
        "tiaohou_conflict": tiaohou_conflict,
        "tongguan": tongguan, "role_names": role_names,
        "day_wx": day_wx, "wo_sheng": wo_sheng, "wo_ke": wo_ke, "ke_me": ke_me,
    }


def compute_geju(ch):
    day_idx = ch["day_idx"]
    mz = ch["month_zhi"]
    main_g = B.CANGGAN[mz][0]
    main_ss = B.shi_shen(day_idx, GI[main_g])
    mapping = {
        "正官": "正官格", "七杀": "七杀格", "正财": "正财格", "偏财": "偏财格",
        "食神": "食神格", "伤官": "伤官格", "正印": "正印格", "偏印": "偏印格",
    }
    if main_ss == "比肩":
        ge = "建禄格"
        ge_text = "月令本气与日主同类（比肩当令），为建禄格：自立性强，靠本事吃饭，适合自己闯或做专业。"
    elif main_ss == "劫财":
        day_yang = day_idx % 2 == 0
        is_yangren = day_yang and B.YANGREN.get(ch["day_gan"]) == mz
        ge = "羊刃格" if is_yangren else "建禄格"
        ge_text = ("月令为日主羊刃，为羊刃格：性子直、有冲劲、能扛硬仗，但要学会收锋芒，防冲动。" if is_yangren
                   else "月令与日主同类（劫财当令），为建禄格：自立、重朋友，适合凭一技之长立足。")
    else:
        ge = mapping.get(main_ss, main_ss + "格")
        ge_text = "月令本气透出「%s」，为%s：做事风格带%s的味道（%s）。" % (
            main_ss, ge, main_ss, ZUOXIA.get(main_ss, "").split("，")[0])
    # 全盘十神统计
    inv = []
    for label, gz in ch["pillars"]:
        if label != "日柱":
            inv.append(B.shi_shen(day_idx, GI[gz[0]]))
        for hg in B.CANGGAN[gz[1]]:
            inv.append(B.shi_shen(day_idx, GI[hg]))
    notes = []
    has_guan = "正官" in inv
    has_sha = "七杀" in inv
    has_shang = "伤官" in inv
    if has_guan and has_sha:
        notes.append("命局里正官、七杀都出现，叫「官杀混杂」：压力和机会来自多方，容易犹豫或被人牵着走；好在有印（学习、贵人、规矩）来化解就更稳。")
    if has_shang and has_guan:
        notes.append("伤官与正官同见，叫「伤官见官」：有才华但容易顶撞规矩或上司，职场说话留余地，靠技术和结果说话更顺。")
    if inv.count("七杀") >= 2:
        notes.append("七杀偏多：自我要求高、压力感强，适合有挑战的岗位，但要防长期紧绷。")
    if inv.count("劫财") >= 2:
        notes.append("比劫偏多：好交朋友、重义气，也容易替人扛账；合作与担保要留心。")
    if inv.count("偏财") + inv.count("正财") >= 3:
        notes.append("财星偏多：机会多、欲望也多，身弱时反而容易被钱和事压住；量力而行、别铺太大摊子（太素八部 p113「富屋贫人」）。")
    return {"name": ge, "text": ge_text, "notes": notes, "main_ss": main_ss, "all_ss": inv}


def compute_shensha(ch):
    day_gan = ch["day_gan"]
    zhis = [gz[1] for _, gz in ch["pillars"]]
    tr = [z for z in zhis if z in B.TIANREN[day_gan]]
    yr = None
    if day_gan in B.YANGREN and B.YANGREN[day_gan] in zhis:
        yr = B.YANGREN[day_gan]
    yima = B.YIMA.get(ch["pillars"][0][1][1]) or B.YIMA.get(ch["day_zhi"])
    yima_hit = yima if yima in zhis else None
    hg = B.HUAGAI.get(ch["pillars"][0][1][1]) or B.HUAGAI.get(ch["day_zhi"])
    hg_hit = hg if hg in zhis else None
    kw = B.xunkong(ch["day_gz_idx"])
    return {
        "tianren": tr, "yangren": yr, "yima": yima_hit, "huagai": hg_hit,
        "kuigang": ch["pillars"][2][1] in B.KUIGANG, "kongwang": kw,
    }


def count_star(ch, star_names):
    """统计某类十神在四柱（天干+藏干）出现次数及是否透干"""
    day_idx = ch["day_idx"]
    cnt, tou = 0, 0
    positions = []
    for label, gz in ch["pillars"]:
        if label != "日柱":
            if B.shi_shen(day_idx, GI[gz[0]]) in star_names:
                cnt += 1
                tou += 1
                positions.append(label + "天干")
        for i, hg in enumerate(B.CANGGAN[gz[1]]):
            if B.shi_shen(day_idx, GI[hg]) in star_names:
                cnt += 1
                if label + "地支" not in positions:
                    positions.append(label + "地支")
    return cnt, tou, positions


def build_liuqin(ch, yong):
    day_idx = ch["day_idx"]
    male = ch["sex_male"]
    xi_set = set(yong["xi_all"])
    ji_set = set(yong["ji"])
    kw = B.xunkong(ch["day_gz_idx"])
    kong_chars = set(kw)
    day_gan_wx = WX_G[day_idx]

    def star_wx(star):
        # 十神→五行
        mapping = {
            "比肩": day_gan_wx, "劫财": day_gan_wx,
            "食神": SHENG[day_gan_wx], "伤官": SHENG[day_gan_wx],
            "偏财": KE[day_gan_wx], "正财": KE[day_gan_wx],
            "七杀": KE_ME[day_gan_wx], "正官": KE_ME[day_gan_wx],
            "偏印": SHENG_ME[day_gan_wx], "正印": SHENG_ME[day_gan_wx],
        }
        return mapping[star]

    def describe(role, stars, fallback_note, extra=""):
        cnt, tou, pos = count_star(ch, stars)
        star = "/".join(stars)
        if cnt == 0:
            return {"role": role, "star": star, "present": False, "count": 0,
                    "text": "命局里%s星不显（%s）。%s" % (star, fallback_note, extra)}
        wx = star_wx(stars[0])
        if wx in xi_set:
            tone = "这颗星是命局喜用，代表人和关系能给你助力，相处总体顺、遇事有人帮"
        elif wx in ji_set:
            tone = "这颗星是命局忌神，代表关系里操心多、容易互相消耗，要多体谅、少计较"
        else:
            tone = "这颗星不喜不忌，关系平平，靠日常经营"
        cnt_txt = "出现 %d 次%s" % (cnt, "，且透在表面（性格和事情上都看得见）" if tou else "，藏在地支里（内敛、不显山露水）")
        pos_txt = ("，落在" + "、".join(pos[:5])) if pos else ""
        return {"role": role, "star": star, "present": True, "count": cnt,
                "text": "%s：%s；%s%s。%s" % (star, tone, cnt_txt, pos_txt, extra)}

    out = []
    # 父亲
    out.append(describe("父亲", ["偏财"], "缘份偏淡或聚少离多，很多事更靠自己拿主意；也可从母亲或长辈那边看父亲消息",
                         "逢财星受冲克之年，多留意父亲身体与情绪。"))
    # 母亲
    out.append(describe("母亲", ["正印"], "与母亲缘分不算黏，可能各忙各的；有事时长辈层面仍有照应",
                         "印星受克（财星旺）之年，多关心母亲身体与情绪。"))
    # 兄弟姐妹/同辈
    out.append(describe("兄弟姐妹与同辈", ["比肩", "劫财"], "兄弟姐妹缘偏淡或各自独立，朋友多往来也能填补",
                         "比劫被官杀冲克之年，兄弟姐妹或好友容易有难处，量力帮。"))
    if male:
        out.append(describe("妻子/配偶", ["正财"], "妻星不显，感情容易晚一点定下来，或另一半比较独立；成家后靠日常沟通稳关系",
                             "财星逢冲、夫妻宫（日支）被冲之年，多沟通、别冷战。"))
        out.append(describe("女儿", ["正官"], "正官不显，不一定代表没有女儿，更多是子女缘/相处方式需耐心经营",
                             "官星受冲克之年，多关心子女的健康与学业压力。"))
        out.append(describe("儿子", ["七杀"], "七杀不显，不一定代表没有儿子，更多是父子/母子相处需要多花时间",
                             "七杀受冲克之年，多留意子女的意外磕碰与情绪。"))
    else:
        out.append(describe("丈夫/配偶", ["正官"], "夫星不显，正缘容易晚到或对方低调独立；感情靠相处慢慢磨",
                             "官星逢冲、夫妻宫（日支）被冲之年，多沟通、少赌气。"))
        out.append(describe("情缘/偏缘", ["七杀"], "七杀不显，偏缘不多；若逢七杀流年，容易遇到强势或年长的对象，留心别急",
                             "七杀流年容易感情起波澜，先看人品再谈投入。"))
        out.append(describe("女儿", ["食神"], "食神不显，不一定代表没有女儿，更多是母女/母子相处方式需耐心",
                             "食伤受冲克之年，多关心子女的健康与情绪。"))
        out.append(describe("儿子", ["伤官"], "伤官不显，不一定代表没有儿子，更多是相处中容易有主见碰撞，多给空间",
                             "伤官受冲克之年，多留意子女的磕碰与叛逆情绪。"))
    return out


def build_health(ch, ws, yong, yunqi_birth):
    by_wx = ws["by_wx"]
    sorted_wx = sorted(WX_ORDER, key=lambda w: -by_wx[w])
    strong_wx = sorted_wx[0]
    weak_wx = sorted_wx[-1]
    day_wx = ws["day_wx"]
    xi_set = set(yong["xi_all"])
    ji_set = set(yong["ji"])
    parts = []
    parts.append("五行力量从强到弱：%s。" % "＞".join("%s(%d分)" % (w, by_wx[w]) for w in sorted_wx))
    if by_wx[strong_wx] >= by_wx[weak_wx] * 2:
        parts.append("「%s」偏旺（对应%s）：容易往偏亢的方向走，平时要泻一泻——饮食清淡、多活动、把情绪和压力放出去；忌再大补。"
                     % (strong_wx, WX_ORGAN[strong_wx]))
    if by_wx[weak_wx] * 3 <= sum(by_wx.values()):
        parts.append("「%s」偏弱（对应%s）：是命局的短板，换季、劳累、熬夜后更容易先出问题，宜温和补养、别硬扛。"
                     % (weak_wx, WX_ORGAN[weak_wx]))
    summ = []
    for w in WX_ORDER:
        role = "喜" if w in xi_set else ("忌" if w in ji_set else "平")
        organ = WX_ORGAN[w]
        if role == "忌":
            summ.append("%s（%s）为忌：这块压力最大，容易出现%s，要主动防、定期体检" %
                        (w, organ, WX_SYMP[w]))
        elif role == "喜":
            summ.append("%s（%s）为喜：多养这块（%s）反而能带动全身" % (w, organ, B.WX_ORG[w]["tip"].split("：")[-1]))
    tips = []
    for w in [strong_wx, weak_wx]:
        tips.append(B.WX_ORG[w]["tip"])
    if yunqi_birth:
        tips.append("先天五运六气属「%s · %s」，病性偏「%s」：%s" % (
            yunqi_birth.get("suiyun", {}).get("label", ""),
            yunqi_birth.get("suiyun", {}).get("type", ""),
            yunqi_birth.get("bixing", ""),
            "；".join(B.ADVICE_XING[yunqi_birth["bixing"]]) if yunqi_birth.get("bixing") in B.ADVICE_XING else ""))
    return {
        "strong_wx": strong_wx, "weak_wx": weak_wx, "by_wx": by_wx,
        "text": "".join(parts),
        "organ_summary": summ,
        "tips": tips,
        "yunqi": yunqi_birth,
    }


def role_of_wx(wx, yong):
    if wx in yong["xi_all"]:
        return "喜"
    if wx in yong["ji"]:
        return "忌"
    return "平"


def make_dayun(ch, yong, liuqin):
    """8 步大运，每步断语 + 健康 + 家人 + 关键提示"""
    day_idx = ch["day_idx"]
    year_gan_idx = ch["year_gan_idx"]
    year_yang = year_gan_idx % 2 == 0
    forward = (year_yang and ch["sex_male"]) or (not year_yang and not ch["sex_male"])
    mg_idx = ch["month_gz_idx"]
    day_wx = WX_G[day_idx]
    day_zhi = ch["day_zhi"]
    out = []
    for i in range(1, 9):
        k = (mg_idx + i) % 60 if forward else (mg_idx - i) % 60
        gz = Gan[k % 10] + Zhi[k % 12]
        ss = B.shi_shen(day_idx, GI[gz[0]])
        g_wx, z_wx = WX_G[GI[gz[0]]], WX_Z[ZI[gz[1]]]
        r1, r2 = role_of_wx(g_wx, yong), role_of_wx(z_wx, yong)
        score = (2 if r1 == "喜" else -2 if r1 == "忌" else 0) + (1 if r2 == "喜" else -1 if r2 == "忌" else 0)
        rels, tags = [], []
        for label, pgz in ch["pillars"]:
            rg = rel_gan(gz[0], pgz[0])
            rz = rel_zhi(gz[1], pgz[1])
            if rg == "合绊":
                rels.append("与%s天干合绊" % label)
            if rg == "相克":
                rels.append("与%s天干相克" % label)
            if rz == "相冲":
                rels.append("冲%s" % label)
                score -= 2
            elif rz in ("相刑", "相害"):
                rels.append("%s%s" % (rz, label))
                score -= 1
            elif rz == "六合":
                rels.append("合%s" % label)
                score += 1
            elif rz == "伏吟":
                rels.append("与%s伏吟" % label)
                score -= 1
        if gz == ch["pillars"][2][1]:
            tags.append("与日柱伏吟")
        if gz[1] in B.TIANREN[ch["day_gan"]]:
            tags.append("天乙贵人")
            score += 2
        if gz[1] == day_zhi:
            tags.append("伏吟夫妻宫")
        if score >= 3:
            jixiong = "吉"
            tone = "这步运整体顺风，适合主动推进、争取机会"
        elif score >= 1:
            jixiong = "偏吉"
            tone = "这步运偏顺，做事阻力小，可以稳中有进"
        elif score >= -1:
            jixiong = "平"
            tone = "这步运平中有起伏，按部就班、别贪快"
        elif score >= -3:
            jixiong = "偏慎"
            tone = "这步运偏吃力，做事多留余地，忌冲动与大额冒险"
        else:
            jixiong = "需留意"
            tone = "这步运压力较重，以守为主、保养身体，重大决定多听意见"
        youth = (i - 1) * 10 < 18
        if youth:
            tone = ("这步运孩子成长环境宽松、有人帮，学东西吸收快" if score >= 3 else
                    "这步运偏顺，按部就班成长即可" if score >= 1 else
                    "这步运平中有起伏，家长多陪伴、少施压" if score >= -1 else
                    "这步运偏吃力，容易生病或磕碰，家里多照顾、少责骂" if score >= -3 else
                    "这步运要多留意，孩子身体与情绪都要顾好，多陪伴少折腾")
        summary = "%s大运（%d–%d岁，%d–%d年），运干「%s」是日主的%s，%s。%s。%s" % (
            gz, (i - 1) * 10, i * 10 - 1, ch["birth_year"] + (i - 1) * 10, ch["birth_year"] + i * 10 - 1,
            gz[0], ss, "喜用之气" if r1 == "喜" else ("忌神之气" if r1 == "忌" else "闲神之气"),
            tone, (YOUTH_SS.get(ss, "") if youth else SS_EVENT.get(ss, "")).rstrip("。"))
        summary += "。"
        if rels:
            summary += "这步运与原局：" + "、".join(rels) + "。"
        if tags:
            summary += "提示：" + "、".join(tags) + "。"
        # 健康
        health = "这步运整体%s，重点顾好%s（%s）：%s" % (
            "偏顺" if score >= 1 else ("偏吃力" if score <= -1 else "平"),
            WX_ORGAN[g_wx], ss, (YOUTH_HEALTH.get(ss, "") if youth else SS_HEALTH.get(ss, "")).rstrip("。"))
        if "冲日柱" in rels:
            health += "；冲日柱，防身体突发小毛病与情绪波动。"
        # 家人
        fam_bits = []
        if youth:
            fam_bits.append(YOUTH_FAMILY.get(ss, "家里按平常节奏照顾即可"))
            if any("冲年柱" in x or "冲月柱" in x for x in rels):
                fam_bits.append("父母长辈较忙或家有搬迁，多陪伴、少让孩子不安")
        else:
            if ss in ("正印", "偏印"):
                fam_bits.append("母亲/长辈的事较多，适合多陪伴、多听长辈意见")
            if ss in ("偏财", "正财"):
                fam_bits.append("父亲与配偶（男命）或家庭财务的事较多，钱上多商量")
            if ss in ("比肩", "劫财"):
                fam_bits.append("兄弟姐妹、朋友往来多，帮忙要有底线")
            if ss in ("正官", "七杀"):
                if ch["sex_male"]:
                    fam_bits.append("子女与工作压力并来，别把单位情绪带回家")
                else:
                    fam_bits.append("配偶/感情与工作压力并来，多沟通少赌气")
            if ss in ("食神", "伤官") and not ch["sex_male"]:
                fam_bits.append("子女的事费心，别替孩子包办")
            if any("冲年柱" in x or "冲月柱" in x for x in rels):
                fam_bits.append("父母长辈处易有走动或健康小事要操心")
            if any("冲日柱" in x for x in rels):
                fam_bits.append("夫妻宫受冲，伴侣关系要主动维护、少冷战")
            if any("冲时柱" in x for x in rels):
                fam_bits.append("子女宫受冲，子女/晚辈或住处易有变动")
        family = "；".join(x.rstrip("。；") for x in fam_bits) + "。" if fam_bits else "家人方面总体平稳，按平常节奏走动即可。"
        out.append({
            "gz": gz, "start": (i - 1) * 10, "end": i * 10 - 1,
            "start_year": ch["birth_year"] + (i - 1) * 10, "end_year": ch["birth_year"] + i * 10 - 1,
            "shishen": ss, "jixiong": jixiong, "summary": summary,
            "health": health, "family": family, "rels": rels, "tags": tags,
        })
    return out


def pillar_short(label):
    return {"年柱": "父母宫(年柱)", "月柱": "父母兄弟宫(月柱)", "日柱": "夫妻宫(日柱)", "时柱": "子女宫(时柱)"}[label]


def make_year(ch, year, idx, dayun_list, yong, current_year):
    """单个流年的白话断语"""
    gz = ch["pillars"][0][1] if year == ch["birth_year"] else B.year_gz_of(year)
    age = year - ch["birth_year"]
    dy_i = min(max(age // 10, 0), len(dayun_list) - 1)
    dy = dayun_list[dy_i]
    day_idx = ch["day_idx"]
    ss = B.shi_shen(day_idx, GI[gz[0]])
    ss_z = B.shi_shen(day_idx, GI[B.CANGGAN[gz[1]][0]])
    g_wx, z_wx = WX_G[GI[gz[0]]], WX_Z[ZI[gz[1]]]
    r_g, r_z = role_of_wx(g_wx, yong), role_of_wx(z_wx, yong)
    score = 0
    score += 2 if r_g == "喜" else (-2 if r_g == "忌" else 0)
    score += 1 if r_z == "喜" else (-1 if r_z == "忌" else 0)
    rels, tags, flags = [], [], {}
    day_pillar = ch["pillars"][2][1]
    # 与原局四柱关系
    for label, pgz in ch["pillars"]:
        rg, rz = rel_gan(gz[0], pgz[0]), rel_zhi(gz[1], pgz[1])
        if rg == "合绊":
            rels.append("天干合%s" % label)
            score -= 1 if r_g == "忌" else 0
        if rg == "相克":
            rels.append("天干克%s" % label)
            score -= 1
        if rz == "相冲":
            rels.append("冲%s" % pillar_short(label))
            score -= 2
            flags["冲" + label] = True
        elif rz in ("相刑", "相害"):
            rels.append("%s%s" % ("刑" if rz == "相刑" else "害", pillar_short(label)))
            score -= 1
            flags[("刑" if rz == "相刑" else "害") + label] = True
        elif rz == "六合":
            rels.append("合%s" % pillar_short(label))
            score += 1
        elif rz == "伏吟":
            rels.append("伏吟%s" % pillar_short(label))
            score -= 1
    # 与当前大运关系
    if gz == dy["gz"]:
        tags.append("岁运并临")
        flags["岁运并临"] = True
        score -= 2 if r_g == "忌" else 1
    else:
        if rel_gan(gz[0], dy["gz"][0]) == "合绊":
            rels.append("合大运天干")
        if rel_zhi(gz[1], dy["gz"][1]) == "相冲":
            rels.append("冲大运")
            score -= 1
    # 日柱特殊
    if gz[0] != ch["day_gan"] and rel_gan(gz[0], ch["day_gan"]) == "相克" and rel_zhi(gz[1], ch["day_zhi"]) == "相冲":
        tags.append("天克地冲日柱")
        flags["天克地冲"] = True
        score -= 2
    if gz == day_pillar:
        tags.append("伏吟日柱")
        flags["伏吟日柱"] = True
    if rel_zhi(gz[1], ch["day_zhi"]) == "相冲" and "冲日柱" not in flags:
        flags["冲日柱"] = True
        tags.append("冲夫妻宫")
    if gz[1] in B.TIANREN[ch["day_gan"]]:
        tags.append("天乙贵人")
        flags["贵人"] = True
        score += 2
    if gz[1] == B.YANGREN.get(ch["day_gan"]) and ch["day_gan"] in B.YANGREN:
        tags.append("羊刃年")
    yima_z = B.YIMA.get(ch["pillars"][0][1][1]) or B.YIMA.get(ch["day_zhi"])
    if gz[1] == yima_z:
        tags.append("驿马动")
    # 吉凶分级
    if score >= 3:
        jx = "吉"
    elif score >= 1:
        jx = "偏吉"
    elif score > -1:
        jx = "平"
    elif score > -3:
        jx = "偏慎"
    else:
        jx = "需留意"
    key = bool(tags and any(t in tags for t in ("岁运并临", "天克地冲日柱", "冲夫妻宫", "冲父母宫(年柱)", "冲子女宫(时柱)", "伏吟日柱", "天乙贵人")))
    # 事件白话（按年龄换口吻：幼年/读书/成年）
    youth = age < 18
    if youth:
        tone = ("今年运气偏顺，适合学新东西、参加活动、长本事" if jx in ("吉", "偏吉") else
                "今年偏辛苦一点，容易生病或情绪起伏，注意作息与安全" if jx in ("偏慎", "需留意") else
                "今年平顺中有小波动，按平常节奏即可")
    else:
        tone = "今年运气偏顺（喜用年），适合主动推进、办事签约" if jx in ("吉", "偏吉") else (
            "今年整体偏吃力（忌神年），宜稳守、少铺新摊子" if jx in ("偏慎", "需留意") else "今年平中有波动，按计划走即可")
    if age == 0:
        ev = "出生当年（%s年）：你来到这个家，家里添丁进口、节奏和开销都会为之一变；先天体质见下面「健康」栏。" % gz
    else:
        ev = "流年「%s」是日主的%s，%s。%s" % (
            gz, ss, tone, (YOUTH_SS.get(ss, "") if youth else SS_EVENT.get(ss, "")))
        if rels:
            ev += "与原局/大运：" + "、".join(rels) + "，代表这一年相关的人和事容易有变动。"
        if flags.get("冲年柱") or flags.get("冲月柱"):
            ev += ("父母长辈走动多、家里或学校环境有调整，多陪伴。" if youth
                   else "父母长辈或工作环境方面容易有走动、搬迁、岗位或家里的事要你出力。")
        if flags.get("冲日柱"):
            ev += ("自身状态和情绪容易起伏，住处或作息有调整，防磕碰。" if youth
                   else "夫妻宫受冲：伴侣之间容易因为忙、钱或家务起摩擦，住处/出行也可能变动；多沟通、别赌气，遇事让一步。")
        if flags.get("冲时柱"):
            ev += ("兴趣、作息或住处有变化，注意睡眠与腿脚。" if youth
                   else "子女宫受冲：子女、晚辈的事需要多操心，或住处/作息有调整，留意睡眠与腿脚。")
        if "天乙贵人" in tags:
            ev += ("有老师、长辈照顾提携，学习或面试容易顺。" if youth
                   else "贵人年：遇事容易有人搭把手，适合求助、考试、面试、办手续。")
        if "岁运并临" in tags:
            ev += "岁运并临（流年与大运同干支）：事情容易集中、放大，顺则更顺、逆则要稳，重大决定多商量。"
        if "天克地冲" in tags:
            ev += ("这一年变化偏大，防磕碰、情绪和身体小毛病，家里多关心。" if youth
                   else "天克地冲日柱：自身节奏、健康和关系都易受冲击，这一年别硬扛、别冒险，体检与家人陪伴都要跟上。")
        if "羊刃年" in tags:
            ev += "羊刃年：脾气与劲头都足，防冲动、防磕碰与刀火伤。"
        if "驿马动" in tags:
            ev += ("走动多（转学、搬家、出游），动中长见识，注意安全。" if youth
                   else "驿马年：走动、出差、搬迁、换环境的机会多，动中求进但要防疲劳。")
    # 健康
    h = []
    if age == 0:
        h.append("新生儿期：重点看喂养、睡眠、黄疸与保暖，按儿保时间体检；先天体质看下方「先天五运六气」")
        try:
            bx0 = B.yunqi_one(gz).get("bixing", "")
            if bx0 and bx0 in B.ADVICE_XING:
                h.append("出生年五运六气偏「%s」：%s" % (bx0, "；".join(B.ADVICE_XING[bx0][:2])))
        except Exception:
            pass
    elif youth:
        h.append("%s年（%s气）%s" % (gz[0], g_wx, "偏重，孩子容易上火或感冒，注意穿衣与睡眠" if r_g == "忌" else "平和，按季节正常调养" if r_g != "喜" else "为喜，精神头足、恢复快"))
        if r_g == "忌" or r_z == "忌":
            bad_wx = g_wx if r_g == "忌" else z_wx
            h.append("%s（%s）弱时要防：%s" % (bad_wx, WX_ORGAN[bad_wx], WX_SYMP[bad_wx]))
        if flags.get("冲日柱") or flags.get("天克地冲") or flags.get("刑日柱"):
            h.append("防磕碰、发烧、睡眠不安，少去人多拥挤处")
        if flags.get("冲时柱"):
            h.append("注意腿脚与作息")
        h.append("成长提示：" + YOUTH_HEALTH.get(ss, ""))
    else:
        h.append("%s年（%s）%s" % (gz[0], g_wx, "为喜，身体状态相对舒展" if r_g == "喜" else ("为忌，%s压力大" % WX_ORGAN[g_wx] if r_g == "忌" else "平，按平常调养")))
        if r_g == "忌" or r_z == "忌":
            bad_wx = g_wx if r_g == "忌" else z_wx
            h.append("容易在%s（%s）上出小毛病：%s" % (bad_wx, WX_ORGAN[bad_wx], WX_SYMP[bad_wx]))
        if flags.get("冲日柱") or flags.get("天克地冲") or flags.get("刑日柱"):
            h.append("日柱受冲刑：防疲劳、睡眠差、血压/心悸等突发不适，别熬夜硬撑")
        if flags.get("冲时柱"):
            h.append("时柱受冲：注意腿脚、腰背与睡眠")
        h.append("流年十神提示：" + SS_HEALTH.get(ss, ""))
    # 流年五运六气病性提示（出生当年已在上面单独给出）
    if age > 0:
        try:
            yq = B.yunqi_one(gz)
            bx = yq.get("bixing", "")
            if bx:
                h.append("当年五运六气偏「%s」：%s" % (bx, "；".join(B.ADVICE_XING.get(bx, [])[:2])))
        except Exception:
            pass
    health = "；".join(x.rstrip("。；") for x in h) + "。"
    # 家人
    fam = []
    if age == 0:
        fam.append("父母长辈因你出生而忙碌，母亲生产与月子期要好好调养，家里开销增加但喜气足")
        fam.append("如有兄姐，会开始适应“当哥哥姐姐”的新角色，需要大人多照顾情绪")
    else:
        if youth:
            fam.append(YOUTH_FAMILY.get(ss, "家人按平常节奏来往即可"))
            if flags.get("冲年柱") or flags.get("冲月柱"):
                fam.append("父母长辈较忙或有走动，多沟通、少让孩子不安")
            if flags.get("冲日柱") or flags.get("冲时柱"):
                fam.append("家里的住处或作息可能有调整，注意孩子情绪与睡眠")
        else:
            if ss in ("正印", "偏印"):
                fam.append("母亲/长辈那边消息多，适合多打电话、陪体检")
            if ss in ("偏财", "正财"):
                fam.append("父亲的健康或家中的钱事要留意" + ("；男命也主妻子的事" if ch["sex_male"] else ""))
            if ss in ("比肩", "劫财"):
                fam.append("兄弟姐妹或朋友有事找你，帮忙量力而行")
            if ss in ("正官", "七杀"):
                if ch["sex_male"]:
                    fam.append("子女的学业、工作或情绪需要多关心")
                else:
                    fam.append("配偶/感情的事多沟通，别把工作压力带回家")
            if ss in ("食神", "伤官") and not ch["sex_male"]:
                fam.append("子女的健康与学业要费心，别替孩子包办")
            if flags.get("冲年柱") or flags.get("冲月柱"):
                fam.append("父母长辈处要有耐心，可能有走动、体检或家务事")
            if flags.get("冲日柱"):
                fam.append("伴侣关系需主动经营，少冷战、多商量")
            if flags.get("冲时柱"):
                fam.append("子女/晚辈的事多留心，或住所有调整")
        if not fam:
            fam.append("家人方面总体平稳，按平常节奏来往即可")
    family = "；".join(x.rstrip("。；") for x in fam) + "。"
    return {
        "year": year, "age": age, "gz": gz, "dayun_gz": dy["gz"], "dayun_idx": dy_i,
        "shishen": ss, "shishen_zhi": ss_z, "jixiong": jx, "score": score,
        "key": key, "tags": tags, "rels": rels,
        "event": ev, "health": health, "family": family,
        "is_current": year == current_year,
    }


def build_all(solar_str, clock_str, lon, sex):
    ch = build_chart(solar_str, clock_str, lon, sex)
    ws = compute_wangshuai(ch)
    yong = compute_yongshen(ch, ws)
    ge = compute_geju(ch)
    ss = compute_shensha(ch)
    birth_year = ch["birth_year"]
    year_yang = ch["year_gan_idx"] % 2 == 0
    forward = (year_yang and ch["sex_male"]) or (not year_yang and not ch["sex_male"])
    try:
        yq_birth = B.build_yunqi(ch["pillars"][0][1], *[int(x) for x in solar_str.split("-")],
                                 *[int(x) for x in clock_str.split(":")])["birth"]
    except Exception:
        yq_birth = None
    liuqin = build_liuqin(ch, yong)
    health = build_health(ch, ws, yong, yq_birth)
    dayun = make_dayun(ch, yong, liuqin)
    cur_year = date.today().year
    years = []
    for i in range(60):
        yr = birth_year + i
        years.append(make_year(ch, yr, i, dayun, yong, cur_year))

    day_idx = ch["day_idx"]
    day_wx = ws["day_wx"]
    sheng = ws["sheng_wx"]
    # 八部白话
    sitting_main = B.shi_shen(day_idx, GI[B.CANGGAN[ch["day_zhi"]][0]])
    sitting_all = [B.shi_shen(day_idx, GI[g]) for g in B.CANGGAN[ch["day_zhi"]]]
    sitting_extra = [x for x in sitting_all if x != sitting_main]
    ss_stem = [B.shi_shen(day_idx, GI[gz[0]]) for lbl, gz in ch["pillars"] if lbl != "日柱"]
    eight = [
        {"no": 1, "title": "看日主十干",
         "text": "日主是「%s%s」，%s 八字里日主就是“自己”的代号，看性格和做事底色先看它。" %
                 (ch["day_gan"], day_wx, GAN_XING[ch["day_gan"]]),
         "ref": "太素八部 p21–29"},
        {"no": 2, "title": "明坐下十神",
         "text": "日柱坐下是「%s」（地支%s，本气十神：%s）。%s%s" %
                 (ch["pillars"][2][1], ch["day_zhi"], sitting_main, ZUOXIA.get(sitting_main, ""),
                  (" 另外藏干里还有：" + "、".join(sitting_extra) + "，代表内心还有这些侧面。" if sitting_extra else "")),
         "ref": "太素八部 p52–66"},
        {"no": 3, "title": "定日主旺衰",
         "text": "日主%s生于%s月（月令%s），在月令处「%s」，数值 %d 分。按月令旺相休囚死配 5/4/3/2/1 分（日支再加 1 分），"
                 "同党（生我的%s + 同我的%s）合计 %d 分，异党（官杀、财、食伤）合计 %d 分，同党占 %.0f%%，判为「%s」。"
                 "%s%s%s 简单说：%s" %
                 (ch["day_gan"], ch["month_zhi"], ws["month_wx"], ws["day_state"],
                  dict((it["where"], it["score"]) for it in ws["items"]).get("月柱地支", 5),
                  sheng, day_wx, ws["same"], ws["diff"], ws["ratio"] * 100, ws["level"],
                  "得令（月令旺相，先天底气足）；" if ws["de_ling"] else "不得令（月令不帮，先天底气弱一些）；",
                  "得地（坐下有根）；" if ws["de_di"] else "不得地（坐下根浅）；",
                  "得势（帮衬的字多）" if ws["de_shi"] else "不得势（帮衬的字少）",
                  "身强的人扛得住压力、适合主动做事，但要防太满太冲；身弱的人懂借力、适合合作，但别硬扛，先把身体和底盘顾好。"),
         "ref": "太素八部 p39–40"},
        {"no": 4, "title": "取喜忌用神",
         "text": "%s。扶抑法取用：命局%s，按「强则抑、弱则扶」，用神为「%s」%s；喜神为%s；忌神为%s。%s 白话讲：%s" %
                 (yong["tiaohou_note"],
                  ws["level"],
                  "、".join(yong["yong"]), yong["role_names"]["用神"],
                  yong["role_names"]["喜神"], yong["role_names"]["忌神"],
                  (yong["tongguan"] + "。") if yong["tongguan"] else "",
                  "凡遇喜用五行的年份/大运和行业，做起来顺、有人帮、身体也轻松；遇忌神五行则事倍功半，要多留余地、别硬上。"),
         "ref": "太素八部 p40–44"},
        {"no": 5, "title": "辩命主格局",
         "text": ge["text"] + (" " + " ".join(ge["notes"]) if ge["notes"] else " 格局较清，没有明显的官杀混杂或伤官见官，做事路数比较专一。"),
         "ref": "太素八部 p86–99"},
        {"no": 6, "title": "查神煞与六亲",
         "text": "神煞：%s%s%s%s%s。 六亲看法：印为母、偏财为父、比劫为兄弟姐妹；%s。具体每位家人见下面「家人」栏。" %
                 ("天乙贵人落%s（遇事有人帮，逢贵人年更明显）" % "、".join(ss["tianren"]) if ss["tianren"] else "四柱未见天乙贵人（不靠天降贵人，靠自己和平台）",
                  "；羊刃在%s（性子直、有冲劲）" % ss["yangren"] if ss["yangren"] else "",
                  "；驿马在%s（多走动、适合外出发展）" % ss["yima"] if ss["yima"] else "",
                  "；华盖在%s（爱钻研、有悟性，耐得住独处）" % ss["huagai"] if ss["huagai"] else "",
                  "；空亡在%s（相关宫位的事容易落空或慢半拍，别太执着）" % "/".join(ss["kongwang"]),
                  "男命正财看妻、正官看女、七杀看儿" if ch["sex_male"] else "女命正官看夫、七杀看偏缘、食神看女、伤官看儿"),
         "ref": "太素八部 p59、p67–79、p87–89"},
        {"no": 7, "title": "排大运走势",
         "text": "大运%s起运（按排盘引擎的简化口径：每 10 年一运，起运岁数未按节气精算），共排 8 步：%s。大运是十年的背景，流年是每年的天气，背景顺则冬天也不冷。详见下面「大运走势」。" %
                 ("顺行" if forward else "逆行", "、".join("%s（%d–%d岁）" % (d["gz"], d["start"], d["end"]) for d in dayun)),
         "ref": "太素八部 p139"},
        {"no": 8, "title": "推一甲子流年",
         "text": "从出生年 %d 起到 %d 年共 60 年（一甲子）逐年排：每年看流年干支与日主的十神、与原局和大运的冲合刑害，"
                 "再叠上当年的五运六气，给出白话提示。带「关键」标记的是冲夫妻宫/子女宫/父母宫、岁运并临、天克地冲日柱、伏吟日柱或贵人年，"
                 "这些年份的事更容易记住：吉年适合办事，慎年适合守成与体检。每一位家人、每年健康都在对应年份里写清；"
                 "命理只讲倾向，不绝对化，健康只作调护提醒，不替代医生诊断。" % (birth_year, birth_year + 59),
         "ref": "太素八部 p139（运命关系）"},
    ]
    keys4 = ["year", "month", "day", "hour"]
    base = {
        "pillars": {keys4[i]: gz for i, (lbl, gz) in enumerate(ch["pillars"])},
        "shishen": {"year": ss_stem[0], "month": ss_stem[1], "day": "日主", "hour": ss_stem[2]},
        "nayin": {keys4[i]: B.nayin(gz_idx(gz)) for i, (lbl, gz) in enumerate(ch["pillars"])},
        "canggan": {keys4[i]: B.CANGGAN[gz[1]] for i, (lbl, gz) in enumerate(ch["pillars"])},
        "changsheng": {keys4[i]: B.CS_TABLE[ch["day_gan"]].get(gz[1], "") for i, (lbl, gz) in enumerate(ch["pillars"])},
        "kongwang": ss["kongwang"], "sex": "男" if ch["sex_male"] else "女",
        "day_gan": ch["day_gan"], "solar": ch["solar"], "time": ch["time"],
        "zhen": ch["zhen"], "shichen": ch["shichen"],
        "birth_year": birth_year, "current_year": cur_year,
    }
    return {
        "base": base, "eight": eight, "wangshuai": {
            "level": ws["level"], "ratio": ws["ratio"], "same": ws["same"], "diff": ws["diff"],
            "de_ling": ws["de_ling"], "de_di": ws["de_di"], "de_shi": ws["de_shi"],
            "by_wx": ws["by_wx"], "items": ws["items"],
        },
        "yongshen": {
            "yong": yong["yong"], "xi": yong["xi"], "ji": yong["ji"],
            "tiaohou": yong["tiaohou"], "tiaohou_note": yong["tiaohou_note"],
            "tongguan": yong["tongguan"], "role_names": yong["role_names"],
        },
        "geju": ge, "shensha": ss, "liuqin": liuqin, "health": health,
        "dayun": dayun, "years": years,
        "disclaimer": "按施宣赫【太素八部】流程推演：排盘与节气实算，旺衰用月令旺相休囚死数值法，"
                      "用神按调候为急＞扶抑＞通关；起运岁数为简化口径（每 10 年一运），流年以立春为界。"
                      "传统术数只讲倾向、不绝对化，健康内容仅为调护提醒，不构成诊断或治疗方案，如有不适请及时就医。",
    }


def main():
    if len(sys.argv) < 5:
        print(json.dumps({"ok": False, "error": "用法: xiaming_json.py YYYY-MM-DD HH:MM 经度 sex"}, ensure_ascii=False))
        return
    try:
        detail = build_all(sys.argv[1], sys.argv[2], float(sys.argv[3]), sys.argv[4])
    except Exception as e:
        print(json.dumps({"ok": False, "error": "详细测算异常：%s" % e}, ensure_ascii=False))
        return
    print(json.dumps({"ok": True, "detail": detail}, ensure_ascii=False))


if __name__ == "__main__":
    main()
