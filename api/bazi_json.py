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

def main():
    if len(sys.argv) < 5:
        print(json.dumps({"error": "用法: bazi_json.py YYYY-MM-DD HH:MM 经度 sex"}))
        return
    solar_str, clock_str, lon, sex = sys.argv[1], sys.argv[2], float(sys.argv[3]), sys.argv[4]
    y, m, d = [int(x) for x in solar_str.split("-")]
    hh, mm = [int(x) for x in clock_str.split(":")]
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

    print(json.dumps(out, ensure_ascii=False))

if __name__ == "__main__":
    main()
