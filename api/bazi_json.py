# -*- coding=utf-8 -*-
"""八字排盘 JSON 引擎（真太阳时 + 十神 + 藏干 + 大运 + 神煞）
输出给 reception.php 的 wuyunliuqi 模块调用
用法：python3 bazi_json.py "1988-08-26" "10:00" 118.1 male
"""
import json, math, sys
from datetime import datetime, date

try:
    import sxtwl
except ImportError:
    sys.exit('{"error": "缺依赖 sxtwl"}')

Gan = "甲乙丙丁戊己庚辛壬癸"
Zhi = "子丑寅卯辰巳午未申酉戌亥"
GI = {g: i for i, g in enumerate(Gan)}
ZI = {z: i for i, z in enumerate(Zhi)}

# 五行
WX_G = ["木","木","火","火","土","土","金","金","水","水"]
WX_Z = ["水","土","木","木","土","火","火","土","金","金","土","水"]

# 藏干（本气、中气、余气）—— 子平标准
CANGGAN = {
    "子": ["癸"], "丑": ["己","癸","辛"], "寅": ["甲","丙","戊"], "卯": ["乙"],
    "辰": ["戊","乙","癸"], "巳": ["丙","庚","戊"], "午": ["丁","己"], "未": ["己","丁","乙"],
    "申": ["庚","壬","戊"], "酉": ["辛"], "戌": ["戊","辛","丁"], "亥": ["壬","甲"]
}

# 十神（按五行生克：比/食(我生)/财(我克)/官(克我)/印(生我)，同性偏、异性正）
def shi_shen(day_gan_idx, other_gan_idx):
    day_wx, other_wx = day_gan_idx // 2, other_gan_idx // 2
    day_yang = day_gan_idx % 2 == 0
    other_yang = other_gan_idx % 2 == 0
    if other_wx == day_wx: rel = "比"
    elif other_wx == (day_wx + 1) % 5: rel = "食"   # 我生
    elif other_wx == (day_wx - 1) % 5: rel = "印"   # 生我
    elif other_wx == (day_wx + 2) % 5: rel = "财"   # 我克
    else: rel = "官"                                 # 克我
    names = {
        "比": ["比肩","劫财"], "食": ["食神","伤官"],
        "财": ["偏财","正财"], "官": ["七杀","正官"], "印": ["偏印","正印"]
    }
    return names[rel][0 if day_yang == other_yang else 1]

# 纳音（六十甲子，按旬推）—— 直接查表
NAYIN = ["海中金","炉中火","大林木","路旁土","剑锋金","山头火","涧下水","城头土","白蜡金","杨柳木",
         "泉中水","屋上土","霹雳火","松柏木","长流水","砂石金","山下火","平地木","壁上土","金箔金",
         "覆灯火","天河水","大驿土","钗钏金","桑柘木","大溪水","沙中土","天上火","石榴木","大海水"]

def nayin(yz_idx):
    return NAYIN[yz_idx % 30]


# 长生十二宫：日干 → {地支: 阶段}
CS_STAGES = ["长生","沐浴","冠带","临官","帝旺","衰","病","死","墓","绝","胎","养"]
def chang_sheng_table():
    tbl = {}
    # 阳干：长生位 甲亥 丙寅 戊寅 庚巳 壬申，顺行
    yang_start = {"甲":9, "丙":2, "戊":2, "庚":5, "壬":10}  # 地支索引
    # 阴干：长生位 乙午 丁酉 己酉 辛子 癸卯，逆行
    yin_start = {"乙":6, "丁":9, "己":9, "辛":1, "癸":3}
    for g in Gan:
        stages = {}
        if g in yang_start:
            idx = yang_start[g]
            for k in range(12):
                stages[Zhi[(idx + k) % 12]] = CS_STAGES[k]
        else:
            idx = yin_start[g]
            for k in range(12):
                stages[Zhi[(idx - k) % 12]] = CS_STAGES[k]
        tbl[g] = stages
    return tbl
CS_TABLE = chang_sheng_table()

# 神煞：天乙贵人
TIANREN = {
    "甲": ["丑","未"], "乙": ["子","申"], "丙": ["亥","酉"], "丁": ["亥","酉"],
    "戊": ["丑","未"], "己": ["子","申"], "庚": ["丑","未"], "辛": ["寅","午"],
    "壬": ["卯","巳"], "癸": ["卯","巳"]
}

# 羊刃（阳干）
YANGREN = {"甲":"卯","丙":"午","戊":"午","庚":"酉","壬":"子"}

# 驿马（三合局冲位）
YIMA = {"寅":"申","申":"寅","巳":"亥","亥":"巳","子":"午","午":"子","卯":"酉","酉":"卯","辰":"戌","戌":"辰","丑":"未","未":"丑"}

# 魁罡（日柱）
KUIGANG = {"庚辰","庚戌","壬辰","戊戌"}

# 华盖（三合局墓库）
HUAGAI = {"寅":"戌","午":"戌","戌":"戌","申":"辰","子":"辰","辰":"辰","巳":"丑","酉":"丑","丑":"丑","亥":"未","卯":"未","未":"未"}

# 空亡（旬首推算）
XUN = ["甲子","甲戌","甲申","甲午","甲辰","甲寅"]

def xunkong(day_gz_idx):
    """日柱旬空：甲子旬中戌亥空，甲戌旬中申酉空..."""
    xun_idx = day_gz_idx // 10
    kong = []
    if xun_idx == 0: kong = ["戌","亥"]
    elif xun_idx == 1: kong = ["申","酉"]
    elif xun_idx == 2: kong = ["午","未"]
    elif xun_idx == 3: kong = ["辰","巳"]
    elif xun_idx == 4: kong = ["寅","卯"]
    elif xun_idx == 5: kong = ["子","丑"]
    return kong

def eot_min(N):
    B = 2 * math.pi * (N - 81) / 364.0
    return 9.87 * math.sin(2*B) - 7.53 * math.cos(B) - 1.5 * math.sin(B)

def wudun(day_gan_idx, zhi_name):
    """五鼠遁时柱：甲己日起丙子，乙庚日起戊子..."""
    start_map = {0:0, 5:0, 1:2, 6:2, 2:4, 7:4, 3:6, 8:6, 4:8, 9:8}
    start = start_map[day_gan_idx]
    return Gan[(start + ZI[zhi_name]) % 10] + zhi_name

def dayun_gz(year_gan_idx, year_is_yang, sex_male, day_gz_idx):
    """大运：阳男阴女顺行、阴男阳女逆行，从月柱起"""
    forward = (year_is_yang and sex_male) or (not year_is_yang and not sex_male)
    month_gz_idx = day_gz_idx  # placeholder, actual is month pillar
    return forward

# ===================== 五运六气（毛小妹《五运六气体质学》思路）=====================
WX_ORDER = ["木", "火", "土", "金", "水"]
WX_ORG = {
    "木": {"zang": "肝", "fu": "胆", "short": "肝·胆·筋·目", "tip": "疏肝：规律作息、少动怒，散步/八段锦舒展筋脉"},
    "火": {"zang": "心", "fu": "小肠", "short": "心·小肠·血脉·舌", "tip": "护心：避免过劳熬夜，留意心悸、胸闷、血压波动"},
    "土": {"zang": "脾", "fu": "胃", "short": "脾·胃·肌肉·口", "tip": "健脾：定时定量、忌过饱生冷，小米/山药/南瓜等温和养胃"},
    "金": {"zang": "肺", "fu": "大肠", "short": "肺·大肠·皮毛·鼻", "tip": "护肺：防寒保暖、避开烟尘，咽鼻干燥及时润燥"},
    "水": {"zang": "肾", "fu": "膀胱", "short": "肾·膀胱·骨·耳", "tip": "护肾：早睡不熬夜、腰足保暖，节制劳累"},
}
WX_SYMPTOMS = {
    "木": "眩晕、胁胀、目干涩、筋急、情绪波动",
    "火": "心悸、胸闷、失眠多梦、血压波动",
    "土": "腹胀、纳差、便溏或大便黏滞、身重乏力",
    "金": "咽干干咳、鼻塞、皮肤干、大便偏干",
    "水": "腰膝酸软、畏寒、夜尿多、易水肿",
}
# 天干 → (五行, 太过/不及, 毛氏体质名)
TG_YUN = {
    "甲": ("土", "太过", "强土型"), "乙": ("金", "不及", "弱金型"),
    "丙": ("水", "太过", "强水型"), "丁": ("木", "不及", "弱木型"),
    "戊": ("火", "太过", "强火型"), "己": ("土", "不及", "弱土型"),
    "庚": ("金", "太过", "强金型"), "辛": ("水", "不及", "弱水型"),
    "壬": ("木", "太过", "强木型"), "癸": ("火", "不及", "弱火型"),
}
# 地支 → (司天, 在泉)
ZHI_QI = {
    "子": ("少阴君火", "阳明燥金"), "午": ("少阴君火", "阳明燥金"),
    "丑": ("太阴湿土", "太阳寒水"), "未": ("太阴湿土", "太阳寒水"),
    "寅": ("少阳相火", "厥阴风木"), "申": ("少阳相火", "厥阴风木"),
    "卯": ("阳明燥金", "少阴君火"), "酉": ("阳明燥金", "少阴君火"),
    "辰": ("太阳寒水", "太阴湿土"), "戌": ("太阳寒水", "太阴湿土"),
    "巳": ("厥阴风木", "少阳相火"), "亥": ("厥阴风木", "少阳相火"),
}
QI_WX = {"少阴君火": "火", "少阳相火": "火", "阳明燥金": "金",
         "太阴湿土": "土", "太阳寒水": "水", "厥阴风木": "木"}
QI_XING = {"少阴君火": "热", "少阳相火": "火", "阳明燥金": "燥",
           "太阴湿土": "湿", "太阳寒水": "寒", "厥阴风木": "风"}
# 客气先后次序：厥阴→少阴→太阴→少阳→阳明→太阳（循环）
QI_SEQ = ["厥阴风木", "少阴君火", "太阴湿土", "少阳相火", "阳明燥金", "太阳寒水"]
# 主气：初之气→终之气
ZHU_QI = ["厥阴风木", "少阴君火", "少阳相火", "太阴湿土", "阳明燥金", "太阳寒水"]
# 病性（毛氏归纳：子午卯酉燥热，寅申巳亥风火，辰戌丑未寒湿）
BING_XING = {
    "子": "燥热", "午": "燥热", "卯": "燥热", "酉": "燥热",
    "寅": "风火", "申": "风火", "巳": "风火", "亥": "风火",
    "辰": "寒湿", "戌": "寒湿", "丑": "寒湿", "未": "寒湿",
}
# 太乙天符（运与司天同气、年支又与运同气）：同气极盛，实际近于太过
TAIYI = {"戊午": "火", "乙酉": "金", "己丑": "土", "己未": "土"}
TYPE_DESC = {
    "强土型": "湿气偏重：易困倦身重、腹胀、痰湿、体重易增；土克水，肾水受制，也需留意水湿代谢。",
    "弱土型": "脾胃运化偏弱：易纳差、腹胀、便溏、乏力、肌肉松软，气血生化不足。",
    "弱金型": "肺·大肠·皮毛偏弱：皮肤易干燥、易感冒咳喘鼻塞、津液不足则便干，又易被火所伤而“上火”。",
    "强金型": "燥气偏盛：皮肤干燥、干咳少痰、大便偏干；金克木，肝木易受制（胁胀、筋急、目干）。",
    "弱水型": "肾气偏弱：腰膝酸软、畏寒、耳鸣、易疲劳；水不制火则易见虚火上浮。",
    "强水型": "寒水偏盛：畏寒、易水肿、腰痛；水克火，心阳易受抑（心悸、胸闷）。",
    "强木型": "肝气偏旺：易眩晕、胁胀、情绪急躁；木克土，脾胃是其短板（纳差、腹胀）。",
    "弱木型": "肝血偏弱：筋脉拘紧、目干涩、易疲劳或情绪低落；木弱则金气易乘（呼吸系统、皮肤）。",
    "弱火型": "心阳偏弱：心悸气短、畏寒肢冷、易胸闷胸痛、循环不畅；遇寒湿之年更需当心。",
    "强火型": "火气偏盛：怕热喜冷饮、口干、大便偏干、易头痛、血压易波动；火克金，肺金受灼则干咳咽干。",
}
ADVICE_XING = {
    "寒湿": ["忌生冷寒凉：少喝冷饮、少吃瓜果生食",
            "温运脾阳：生姜、陈皮、山药、小米粥等温和饮食",
            "腰腹与足部保暖，少处湿冷环境",
            "适度运动出微汗，助阳化湿"],
    "燥热": ["少辛辣煎炸烧烤，戒烟酒",
            "润燥养阴：梨、百合、银耳等日常饮食",
            "室内保持湿度，少量多次温水",
            "早睡养阴，防咽干、便秘、皮肤干"],
    "风火": ["少熬夜、少动怒，情绪平和",
            "少酒少辛辣，饮食清淡",
            "留意血压波动、头痛眩晕、失眠",
            "规律作息，散步/八段锦等舒缓运动"],
}
JQ_STEP = {2: 1, 6: 2, 10: 3, 14: 4, 18: 5, 22: 6}  # 大寒/春分/小满/大暑/秋分/小雪 → 初~终之气
QI_STEP_NAME = ["初之气", "二之气", "三之气", "四之气", "五之气", "终之气"]


def wx_rel(a, b):
    """以 a 为参照看 b：同气 / 生我 / 我生 / 我克 / 克我"""
    ia, ib = WX_ORDER.index(a), WX_ORDER.index(b)
    if ia == ib:
        return "同气"
    if (ia + 1) % 5 == ib:
        return "我生"
    if (ia - 1) % 5 == ib:
        return "生我"
    if (ia + 2) % 5 == ib:
        return "我克"
    return "克我"


def qi_effect(state, rel):
    """六气对岁运的扶抑：返回 (分值, 说明)。正=助其偏/扶其弱，负=抑其偏/伤其弱"""
    if state == "太过":
        m = {
            "同气": (2.0, "同气相扶，偏性更盛"),
            "生我": (1.5, "母气相生，偏性更盛"),
            "我生": (-1.5, "我生泄气，略减其盛"),
            "我克": (-0.5, "所克者当其锐，本气仍盛"),
            "克我": (-2.0, "得气之抑，趋于平气"),
        }
    else:
        m = {
            "同气": (2.0, "同气相助，成平气"),
            "生我": (1.5, "母气相生，得扶"),
            "我生": (1.0, "子气泄我，但能制克我者"),
            "我克": (-1.5, "所胜反侮，雪上加霜"),
            "克我": (-2.0, "克上加克，最为受害"),
        }
    return m[rel]


def yunqi_one(gz):
    """单个干支年的五运六气格局（不含个人叠加）"""
    gan, zhi = gz[0], gz[1]
    wx, state, typ = TG_YUN[gan]
    sitian, zaiquan = ZHI_QI[zhi]
    s_wx, q_wx = QI_WX[sitian], QI_WX[zaiquan]
    i = WX_ORDER.index(wx)
    wo_ke, ke_wo = WX_ORDER[(i + 2) % 5], WX_ORDER[(i + 3) % 5]

    if state == "太过":
        tri = [
            {"role": "本脏", "wx": wx, "tag": "偏盛", "org": WX_ORG[wx]["short"]},
            {"role": "所胜", "wx": wo_ke, "tag": "被乘（短板）", "org": WX_ORG[wo_ke]["short"]},
            {"role": "所不胜", "wx": ke_wo, "tag": "被薄", "org": WX_ORG[ke_wo]["short"]},
        ]
        weak_wx = [wo_ke, ke_wo]
    else:
        tri = [
            {"role": "本脏", "wx": wx, "tag": "偏弱（短板）", "org": WX_ORG[wx]["short"]},
            {"role": "所不胜", "wx": ke_wo, "tag": "来乘", "org": WX_ORG[ke_wo]["short"]},
            {"role": "所胜", "wx": wo_ke, "tag": "反侮", "org": WX_ORG[wo_ke]["short"]},
        ]
        weak_wx = [wx, ke_wo, wo_ke]

    # 六气扶抑：司天权重 1.0（上半年），在泉权重 0.5（下半年）
    d_s, t_s = qi_effect(state, wx_rel(wx, s_wx))
    d_q, t_q = qi_effect(state, wx_rel(wx, q_wx))
    score = (2.0 if state == "太过" else -2.0) + d_s + 0.5 * d_q
    score = max(-5.0, min(5.0, score))

    taiyi = gz in TAIYI
    if taiyi:
        if state == "不及":
            level = "同气极盛（太乙天符），实际近于太过"
            score = abs(score)
        else:
            level = "同气极盛（太乙天符），偏性更甚"
    elif state == "太过":
        if score <= 0.5:
            level = "近平气（得六气之抑）"
        elif score <= 2.0:
            level = "偏盛"
        else:
            level = "明显偏盛"
    else:
        if score >= -1.0:
            level = "近平气（六气扶助，短板较轻）"
        elif score >= -3.0:
            level = "偏弱（中等）"
        else:
            level = "明显偏弱（受害较重）"

    # 流年压力脏腑（岁运 + 司天在泉 所主）
    if state == "太过":
        press_wx = [wo_ke, ke_wo]
    else:
        press_wx = [wx, ke_wo, wo_ke]
    for x in (s_wx, q_wx):
        if x not in press_wx:
            press_wx.append(x)

    return {
        "gz": gz,
        "suiyun": {"wx": wx, "state": state, "label": wx + "运" + state,
                   "type": typ, "gen": gan, "zhi": zhi},
        "sitian": {"qi": sitian, "wx": s_wx, "xing": QI_XING[sitian]},
        "zaiquan": {"qi": zaiquan, "wx": q_wx, "xing": QI_XING[zaiquan]},
        "bixing": BING_XING[zhi],
        "triangle": tri,
        "weak_wx": weak_wx,
        "balance": {"score": round(score, 1), "level": level,
                    "sitian_note": t_s, "zaiquan_note": t_q, "taiyi": taiyi},
        "pressure_wx": press_wx,
        "desc": TYPE_DESC[typ],
    }


def year_gz_of(year):
    k = (year - 4) % 60
    return Gan[k % 10] + Zhi[k % 12]


def sheng_qiwei(y, m, d, hh, mm, sitian_qi):
    """出生时刻所处气位：主气/客气加临（以节气为界，边界日按钟表时间近似）"""
    try:
        t = sxtwl.Time()
        t.Y, t.M, t.D, t.h, t.m, t.s = y, m, d, hh, mm, 0
        jd = sxtwl.toJD(t)
        items = []
        for yy in (y - 1, y, y + 1):
            for q in sxtwl.getJieQiByYear(yy):
                items.append((q.jd, q.jqIndex))
        items.sort()
        prev = None
        for j, idx in items:
            if j <= jd:
                if idx in JQ_STEP:
                    prev = idx
            else:
                break
        if prev is None:
            return None
        step = JQ_STEP[prev]
        zhu = ZHU_QI[step - 1]
        s = QI_SEQ.index(sitian_qi)
        ke = QI_SEQ[(s + step - 3) % 6]
        rel = wx_rel(QI_WX[ke], QI_WX[zhu])
        rel_txt = {
            "同气": "同气相得",
            "我克": "客胜主（顺）",
            "克我": "主胜客（逆）",
            "我生": "客生主（相得）",
            "生我": "主生客（相得）",
        }[rel]
        return {"step": step, "name": QI_STEP_NAME[step - 1], "zhu": zhu,
                "ke": ke, "relation": rel_txt}
    except Exception:
        return None


def build_yunqi(birth_gz, y, m, d, hh, mm, cur_year=None):
    """个人五运六气分析：先天禀赋（出生年）+ 出生气位 + 当年（流年）叠加"""
    birth = yunqi_one(birth_gz)
    b_birth = birth["balance"]
    birth["qiwei"] = sheng_qiwei(y, m, d, hh, mm, birth["sitian"]["qi"])

    cy = cur_year or datetime.now().year
    cur_gz = year_gz_of(cy)
    cur = yunqi_one(cur_gz)
    # 先天短板 ∩ 流年压力 → 今年重点
    weak = birth["weak_wx"]
    press = cur["pressure_wx"]
    focus = [x for x in weak if x in press]
    if not focus:
        focus = [x for x in weak[:1]] or []
    cur["pressure_org"] = [WX_ORG[x]["short"] for x in press]
    cur["focus_wx"] = focus
    cur["focus_org"] = [WX_ORG[x]["short"] for x in focus]
    cur["focus_symptoms"] = [WX_SYMPTOMS[x] for x in focus]

    # 调护建议：当年病性为主 + 重点脏腑各一条（去重限量）
    adv = list(ADVICE_XING[cur["bixing"]])
    for x in focus:
        tip = WX_ORG[x]["tip"]
        if tip not in adv and len(adv) < 6:
            adv.append(tip)
    cur["advice"] = adv
    return {"birth": birth, "current": cur, "cur_year": cy,
            "cur_year_gz": cur_gz}


def main():
    if len(sys.argv) < 5:
        print(json.dumps({"error": "用法: bazi_json.py YYYY-MM-DD HH:MM 经度 sex"}))
        return
    solar_str, clock_str, lon, sex = sys.argv[1], sys.argv[2], float(sys.argv[3]), sys.argv[4]
    y, m, d = [int(x) for x in solar_str.split("-")]
    hh, mm = [int(x) for x in clock_str.split(":")]
    by, bm, bd, bhh, bmm = y, m, d, hh, mm  # 出生时刻快照（后面循环变量 d 会被覆盖）
    sex_male = sex == "male"

    N = date(y, m, d).timetuple().tm_yday
    lm = (lon - 120) * 4
    em = eot_min(N)
    ts = hh * 60 + mm + lm + em
    # 归一化到当天 0-1440
    ts_norm = ts % 1440
    zhi_idx = int(((ts_norm / 60) + 1) % 24 // 2)
    zhi_name = Zhi[zhi_idx]

    day = sxtwl.fromSolar(y, m, d)
    yg = day.getYearGZ(True)
    mg = day.getMonthGZ()
    dg = day.getDayGZ()
    yc = Gan[yg.tg] + Zhi[yg.dz]
    mc = Gan[mg.tg] + Zhi[mg.dz]
    dc = Gan[dg.tg] + Zhi[dg.dz]
    hc = wudun(dg.tg, zhi_name)

    day_gz_idx = (yg.tg * 10 + dg.tg) if False else 0  # 日柱在60甲子的位置
    # 计算 day_gz_idx：从甲子起
    # 甲子=0, 乙丑=1 ... 癸亥=59
    # 年柱、日柱的天干地支转 index
    def gz_to_idx(gz):
        g, z = GI[gz[0]], ZI[gz[1]]
        # 找到 60 甲子中满足 g%10==gan_idx%10 且 z%12==zhi_idx%12 的
        for k in range(60):
            if k % 10 == g and k % 12 == z:
                return k
        return 0
    dc_idx = gz_to_idx(dc)

    # 真太阳时时刻
    zhen = "%02d:%02d" % (int(ts_norm)//60, int(ts_norm)%60)
    # 压线检测：距时辰边界 ≤25 分钟
    start_min = ((zhi_idx * 2 - 1) % 24) * 60  # 该时辰起点分钟
    # 子时特殊
    if zhi_idx == 0: start_min = 23 * 60
    elif zhi_idx == 1: start_min = 1 * 60
    else: start_min = (zhi_idx * 2 - 1) * 60
    dist = min(abs(ts_norm - start_min), abs(start_min + 120 - ts_norm))
    tight = dist <= 25

    out = {
        "solar": solar_str,
        "time": clock_str,
        "lon": lon,
        "sex": "男" if sex_male else "女",
        "lm_min": round(lm, 1),
        "eot_min": round(em, 1),
        "zhen": zhen,
        "shichen": zhi_name + "时",
        "tight": tight,
        "pillars": {
            "year": yc, "month": mc, "day": dc, "hour": hc
        },
        # 十神（对日主）
        "shi_shen": {
            "year": shi_shen(dg.tg, yg.tg),
            "month": shi_shen(dg.tg, mg.tg),
            "hour": shi_shen(dg.tg, GI[hc[0]])
        },
        # 藏干
        "canggan": {
            "year": CANGGAN[yc[1]], "month": CANGGAN[mc[1]],
            "day": CANGGAN[dc[1]], "hour": CANGGAN[hc[1]]
        },
        "nayin": {
            "year": nayin(gz_to_idx(yc)), "month": nayin(gz_to_idx(mc)),
            "day": nayin(dc_idx), "hour": nayin(gz_to_idx(hc))
        },
        # 神煞
        "shensha": {
            "tianren": [], "yangren": None, "yima": None,
            "kuigang": dc in KUIGANG, "huagai": None, "kongwang": xunkong(dc_idx)
        }
    }

    # 大运：阳男阴女顺行、阴男阳女逆行，从月柱起
    year_yang = yg.tg % 2 == 0  # 甲0丙2戊4庚6壬8 为阳
    forward = (year_yang and sex_male) or (not year_yang and not sex_male)
    # 起运数 = 出生距下一节(顺)或上一节(逆)的天数÷3，用 sxtwl 获取节气
    dayun_list = []
    mg_idx = gz_to_idx(mc)
    for i in range(1, 9):  # 8步大运
        if forward:
            k = (mg_idx + i) % 60
        else:
            k = (mg_idx - i) % 60
        gz = None
        for kk in range(60):
            if kk % 10 == k % 10 and kk % 12 == k % 12:
                gz = Gan[kk % 10] + Zhi[kk % 12]
                break
        if gz is None:
            gz = Gan[k % 10] + Zhi[k % 12]
        qs = i * 10 - 10  # 起运岁数简化：每运10年，第i运起始 = (i-1)*10
        dayun_list.append({"gz": gz, "start": qs, "end": qs + 9})
    # 大运对应农历起始年份（第i运起始年 = 出生年 + 起运岁数）
    birth_year = y
    for i, d in enumerate(dayun_list):
        d["year"] = birth_year + d["start"]
    out["dayun"] = {
        "forward": forward,
        "qiyun_shi": 1,
        "list": dayun_list
    }
    # 长生十二宫：四柱地支对日干的阶段
    cs_day = CS_TABLE[Gan[dg.tg]]
    out["changsheng"] = {
        "year": cs_day.get(yc[1], ""), "month": cs_day.get(mc[1], ""),
        "day": cs_day.get(dc[1], ""), "hour": cs_day.get(hc[1], "")
    }
    # 每柱空亡（以该柱干支定旬）
    out["kongwang_each"] = {
        "year": xunkong(gz_to_idx(yc)), "month": xunkong(gz_to_idx(mc)),
        "day": xunkong(dc_idx), "hour": xunkong(gz_to_idx(hc))
    }
    # 流年网格：每个大运对应10个流年干支
    def liunian_list(start_year, yun_gz):
        """从大运干支起始，返回10个流年干支（流年天干从大运天干起）"""
        arr = []
        g0 = GI[yun_gz[0]]
        z0 = ZI[yun_gz[1]]
        for i in range(10):
            arr.append(Gan[(g0 + i) % 10] + Zhi[(z0 + i) % 12])
        return arr
    out["liunian"] = [{"yun": d["gz"], "start_year": birth_year + d["start"],
                       "list": liunian_list(birth_year + d["start"], d["gz"])} for d in dayun_list]

    # 神煞计算
    # 天乙贵人：四柱地支
    zhis = [yc[1], mc[1], dc[1], hc[1]]
    day_gan_char = Gan[dg.tg]
    out["shensha"]["tianren"] = [z for z in zhis if z in TIANREN[day_gan_char]]
    # 羊刃（阳干日主）
    day_gan_char = Gan[dg.tg]
    if day_gan_char in YANGREN:
        out["shensha"]["yangren"] = YANGREN[day_gan_char] if YANGREN[day_gan_char] in zhis else None
    # 驿马（年支或日支查）
    yima = YIMA.get(yc[1]) or YIMA.get(dc[1])
    out["shensha"]["yima"] = yima if yima in zhis else None
    # 华盖
    hg = HUAGAI.get(yc[1]) or HUAGAI.get(dc[1])
    out["shensha"]["huagai"] = hg if hg in zhis else None

    # 五运六气（毛小妹思路）：先天体质 + 流年叠加
    out["yunqi"] = build_yunqi(yc, by, bm, bd, bhh, bmm)

    print(json.dumps(out, ensure_ascii=False))

if __name__ == "__main__":
    main()
