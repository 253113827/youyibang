<!-- 用途：有医帮 API 契约文档，供联调/验收/二次开发参考。所有接口均需登录（PHP session cookie），未登录返回 401。 -->

# 有医帮 API 契约

## 通用约定

- 入口：`https://youyibang.com/api.php?act=<操作名>`（**参数名是 `act`，不是 `action`**）
- 认证：登录后 PHP session cookie；未登录所有接口返回 `401 {"error":"未登录"}`
- 越权：操作不属于当前登录用户的医案返回 `403 {"error":"无权访问该医案"}`；医案不存在返回 `404 {"error":"医案不存在"}`
- 错误统一：`{"error":"<原因>"}` + 对应 HTTP 状态码（400/401/403/404/502）
- 成功统一：响应 JSON 额外含 `"ok": true`

## 登录

不在 api.php。走页面表单：

- `POST /login.php`，字段 `username` / `password`（admin / youyibang2026），成功 302 → `/index.php`。

## 建案

不在 api.php。走页面表单：

- `POST /index.php`，字段 `patient_name`（必填）/ `gender`（男|女|未知）/ `age` / `chief_complaint`
- 成功 302 → `/case.php?id=<新医案ID>`，医案归属当前登录用户（cases.user_id）。

## 操作列表（act）

| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `poll` | GET | `case_id` `last_msg` `last_img` `rec_ver` | `{"messages":[{id,role,content,created_at}],"images":[{id,path,type,ai_result,created_at}],"record":{"content_md","ver"}|null,"preset":["问题文本"...],"ok":true}`（按性别过滤后的问题列表，增量） |
| `send` | POST | `case_id` `text`（消息正文，可空）`preset_index`（可选，预设题序号，非下标语义见 poll 返回顺序） | `{"user_id":<消息id>,"reply":"<AI回复>","ok":true}` |
| `upload` | POST multipart | `case_id` `type`（面色\|舌苔\|化验单\|其他）`files[]`（多文件；须为真实图片，getimagesize 校验，扩展名白名单 jpg/jpeg/png/gif/webp/heic） | `{"images":[{id,path,type}],"ok":true}`；非图片 → `400 {"error":"非有效图片文件"}` |
| `ai_image` | POST | `id`（images.id） | `{"id":<id>,"ai_result":"<Markdown>","ok":true}` |
> **注意：电子签名功能已于 2026-11-11 移除，EMR 归档不再要求签名。** 原 `sign` / `revoke_sign` 接口已删除（请求返回 404）；`records.is_signed` 列与 `signatures` 表保留但不再读写。EMR 哈希链（content_hash/prev_hash）防篡改能力原样保留。

| `record` | POST | `case_id` | `{"content_md":"<Markdown病案>","ok":true}` |
| `record_save` | POST | `case_id` `content_md` | `{"ver":<unix时间戳>,"ok":true}` |
| `ask` | POST | `case_id` `q` | `{"reply":"<回答>","ok":true}` |
| `validate` | GET/POST | `case_id` | `{"parsed":{chief_complaint,present_illness,tongue,pulse,syndrome,drugs:[{name,dose,raw}],pregnant},"errors":["<阻断项>"],"warnings":["<提示项>"],"archived":bool,"ok":true}`；无草稿 → 404。仅作提示面板，不阻断任何操作 |
| `commit_emr` | POST | `case_id` | `{"emr_id","content_hash":"<SHA256(content_md|prev_hash)>","prev_hash","ok":true}`。追加式落库（代码中不存在 UPDATE/DELETE 路径），首条 prev_hash=`EMR_SEED`（config.php 种子 `youyibang-emr-genesis-2026`） |
| `verify_emr` | GET | `case_id` | `{"valid":bool,"broken_at":<首个被篡改记录id,0=完整>,"total":<归档总数>,"ok":true}`（重算全表哈希链） |
| `export` | GET | `case_id` | A4 打印友好 HTML（抬头/患者信息/病历全文/处方表/归档时间戳/EMR content_hash/prev_hash/免责声明），浏览器 window.print() 出 PDF；合规版式另走 `export_ofd` 导出 OFD-H 单文档包 |

### 规则引擎（rules.php）

`validate_record(parse_record(病历md))` 返回：
- **errors（阻断项，仅提示）**：病历解析失败（缺主诉/辨证/处方结构）、主诉缺失、辨证缺失、处方为空、药缺剂量、剂量 ≤0 或 >500g。
- **warnings（提示）**：现病史缺失、舌象/脉象未采集、十八反/十九畏配伍禁忌（完整禁忌对表，炮制品归一：炙甘草→甘草、法半夏→半夏等）、药典剂量上限（细辛≤3g 等 20 代表药）、妊娠禁忌药（病历含妊娠字样时）。

### 前端新增

- case.php：🎤 语音输入（Web Speech API `webkitSpeechRecognition` zh-CN，不支持自动隐藏）；✅ 规则校验面板（红阻断/黄警告，仅提示）；🗄 归档（不再要求签名）/🔐 验证哈希链/🖨 导出按钮与"已归档"状态。（电子签名板已于 2026-11-11 移除）

### 数据表新增

- `records` 加列 `is_signed`/`archived`；新表 `emr_records`（追加式哈希链，无任何 UPDATE/DELETE 代码路径）。`signatures` 表保留但自 2026-11-11 起代码不再读写。见 db.sql。

## 示例

```bash
# 登录
curl -c /tmp/c.txt -d 'username=admin&password=youyibang2026' https://youyibang.com/login.php

# 建案
curl -b /tmp/c.txt -d 'patient_name=张某&gender=男&age=35&chief_complaint=咳嗽三天' https://youyibang.com/index.php

# 发消息
curl -b /tmp/c.txt -d 'case_id=1&text=患者怕冷无汗' 'https://youyibang.com/api.php?act=send'
# → {"user_id":8,"reply":"...","ok":true}

# 轮询增量
curl -b /tmp/c.txt 'https://youyibang.com/api.php?act=poll&case_id=1&last_msg=0&last_img=0&rec_ver=0'

# 上传图片（伪装文件会被拒）
curl -b /tmp/c.txt -F 'case_id=1' -F 'type=舌苔' -F 'files[]=@/tmp/t.png' 'https://youyibang.com/api.php?act=upload'
```

## 越权语义

所有按 `case_id` 操作的 act（poll/send/upload/record/record_save/ask）及 `ai_image`（按图片反查所属医案）都先校验 `cases.user_id` 与当前登录用户一致；不一致返回 `403 {"error":"无权访问该医案"}`，医案不存在返回 404。前端收到 401 会跳转登录页。

## v2 接诊工作台升级（2026-11-11）

### 变更接口
- `save_opd`：新增可选 POST 字段 `tcm_checklist`（JSON：`{"selected":{"寒热:畏寒":true,...}}`），存 `opd_records.tcm_checklist`（新增 JSON 列，db.sql 条件 ALTER，已上服务器执行）；非法 JSON 存 NULL 不阻断。
- `get_opd`：`record` 自然回传 `tcm_checklist`（SELECT *），前端据此回显勾选状态。
- `ai_dx`：提示词与返回增加结构化字段 `associated_symptoms`（伴随症状数组，前端渲染为可点击 chip 写入现病史）与 `physical_findings`（查体）；置信度胶囊色：较可能绿/可能黄/需警惕红；`red_flags` 前端显示 🚩 转诊指征。
- `update_patient`（新增）：POST `patient_id,name,gender,age,phone,allergy`；归属校验 = 患者须存在于当前医生任一 visit；非本人患者 403「无权修改该患者」。

### 新增前端资源
- `assets/speech.js`：公共语音转文字（webkitSpeechRecognition zh-CN，continuous+interim，结果插光标处）；不支持环境（iOS<14.5 Safari 等）自动隐藏 🎤；reception 各文本区均挂载。
- `reception.php`：中医四诊勾选面板（服务端渲染 68 chip/14 行/4 组，一键插入病历）；黄色高亮编辑区(.editzone)；体格检查体温/血压/心率三内联框；处方三 tab（西药频次下拉/剂量±步进+单位/开药量+单位盒瓶袋；输液溶媒/滴速；中药剂量g/炮制/特殊煎法）；患者条保存(蓝)/取消/打印按钮组+编辑档案；取消=重载 get_opd。

### 验收证据
- php -l api.php/reception.php 通过；服务器备份目录 `_backup_ui_0438/`。
- E2E（e2e_v2.sh 留档）：全链路 PASS，详见回传报告。测试数据已清零（patients/visits/opd/rx/tpl=0，diag_dict=36202）。

## v3 语音问诊升级（2026-11-11）

### 新增接口：act=organize_transcript
- POST `transcript`（必填，口语转写全文）、`visit_id` 或 `case_id`（可选，传了就做归属校验 check_visit/check_owner）、`target`（可选，主诉/现病史，整理侧重）。
- 成功：`{"ok":true,"chief_complaint":"","present_illness":"","tcm_summary":""}`（三段已去语气词/寒暄，缺项为"未提及"，末尾含"本整理由 AI 生成，请医生核对"由模型生成于 present_illness/tcm_summary 文本内）。
- 上游离线降级：HTTP 200 `{"ok":false,"note":"AI 整理暂不可用（上游模型离线）。已插入原始转写，恢复后可重新整理","raw":"<原始转写>"}`——前端将 `raw` 标注【原始转写 待整理】后插入现病史末尾，不丢数据；AI 返回非 JSON 同样走 raw 兜底。
- 录音音频不上传，只传转写文本；转写文本随病历 save_opd 持久化。

### 新增前端资源
- `assets/recorder.js`：`Recorder.mount(el, {compact, onFinal, onInterim, onStop})`。三态按钮（空闲🎤/录音中红⏹+脉冲/处理中）、mm:ss 计时器、声波纹 canvas（getUserMedia+AnalyserNode 真波形优先，失败降级随识别事件跳动的伪波形）；SpeechRecognition continuous+interim，onend 自动 restart；显示"已识别 X 字"。不支持 SpeechRecognition 的环境返回 null（页面回退 speech.js 隐藏按钮逻辑）。音频只留本地。
- `reception.php`：中栏表单顶部「语音问诊」横条（录音组件+转写全文可编辑框+【整理成病历】按钮+预览确认弹窗 mOrg：主诉→f_cc、现病史→f_pi、四诊摘要→体格检查，均追加不覆盖）。
- `case.php`：问诊输入框旁紧凑版录音组件，final 转写追加进 msgInput；不支持时回退旧版隐藏按钮。

### 文案统一
全站"AI 服务暂时不可用/请稍后重试"类提示统一为："AI 服务暂不可用（上游模型离线中，数据已保留；恢复后功能自动生效）"（api.php send/record/ask/ai_dx/ai_rx_review 降级分支与 reception.php 前端兜底文案）。降级行为本身不变。

## 收费结算基础（2026-11-29）

阶段一第 1 项。数据表 `charge_orders` / `charge_items` / `cashier_days`，`visits.pay_status`（unpaid|paid|refunded）。迁移脚本 `sql/migrate_charge.sql`（可重复执行）。前端页面 `charge.php`。

### 金额口径（服务端重算，不信任前端传入）
- 挂号费：`visits.reg_fee`
- 中药：`每克价 × 克数 × 剂数`（剂数取 `prescriptions.doses`）
- 西药/输液：`单价 × 数量`
- 检查/治疗：`单价 × 次数`
- `save_opd` 同步按分类写回 `visits.herb_fee/drug_fee/treat_fee`，`total_fee` = 挂号 + 三类合计。

### 接口
| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `charge_queue` | GET | `date`（YYYY-MM-DD） | `{"rows":[{id,status,pay_status,reg_fee,total_fee,name,gender,age,phone,...}],"cnt":{unpaid,paid,refunded},"amt":{...}}`；仅含当日已接诊（in_visit/done）就诊 |
| `charge_preview` | GET/POST | `visit_id` | `{"patient":{...},"items":[{kind,ref_id,name,spec,qty,unit_price,amount}],"total":<应收>,"order":<该就诊最新单据或null>}`；不落库 |
| `charge_create` | POST | `visit_id` | `{"order_id","order_no","total","created":bool}`；同就诊已有待收费单则按当前处方重算覆盖（`created:false`），已收款拒绝 |
| `charge_pay` | POST | `order_id` `pay_method`（cash\|wechat\|alipay\|card\|insurance\|other）`paid`（实收） | `{"order_id","order_no","total","paid","change","pay_method_cn","paid_at"}`；行锁防重复收款，实收<应收拒绝，找零服务端计算 |
| `charge_refund` | POST | `order_id` `reason` | `{"order_id","order_no","refund_amount","reason"}`；仅整单全额退，仅已收款单 |
| `charge_void` | POST | `order_id` | `{"order_id","order_no","status":"void"}`；仅待收费单，作废后可重新建单 |
| `charge_get` | GET | `order_id` | `{"order":{...含患者与就诊字段},"items":[...]}` |
| `charge_list` | GET | `date` `status`（可选）`kw`（患者姓名/手机/单号）`limit`≤200 | `{"rows":[...],"sum":{pending,paid,refunded,void}}`；按建单日 |
| `cashier_day` | GET/POST | `date` | `{"orders_cnt","amount","by_method":{method:{cnt,amount}},"refund_cnt","refund_amount","pending_cnt","pending_amount","net_amount","closed":<关账记录或null>}` |
| `cashier_close` | POST | `date` | 同上 + `closed_at`；写入 `cashier_days`，重复关账覆盖当日数字 |

### 日结口径（审计要求）
收款按 `paid_at` 归日，**包含当日已退费的单**（钱确实收过，发生过即记）；退费按 `refund_at` 归日单列；`net_amount = 收款 − 退费`；待收费按建单日统计。关账后可补收款并重新关账。

## 药品库存台账（2026-11-29）

阶段一第 2 项。数据表 `stock_batches`（批次：批号/供应商/进价/效期/remain）、`stock_moves`（流水：type 含 in|dispense|dispense_return|use|loss|adjust|return_supplier，前后库存留痕）；`drug_dict` 增 `min_stock`，`stock` 由 INT 改 DECIMAL(10,2)。迁移脚本 `sql/migrate_stock.sql`。前端页面 `stock.php`。

### 规则
- 库存唯一变更入口是流水：`stock_in`（建批次+in）/`stock_out`（use|loss|return_supplier）/`stock_adjust`（盘点）以及发药侧 `dispense`/`dispense_return`。`stock_drug_save` 只改主数据，**不改库存**。
- 扣减一律按效期先到期先出：`ORDER BY (expire_date IS NULL) DESC, expire_date ASC, id ASC FOR UPDATE`（期初结转批次效期为空，排最后）。
- 任何导致库存为负的操作整体回滚并拒绝，不允许半截扣减。
- 盘亏走批次扣减，盘盈自动建「盘盈」批次（效期空、进价 0）。

### 接口
| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `stock_list` | GET | `kw`（名称/规格/厂家）`alert=1`（仅预警）`unpriced=1`（仅未定价）`limit`≤300 | `{"rows":[{id,name,spec,manufacturer,type,unit,price,stock,min_stock,batch_cnt,near_expire,alerts:[...],unpriced:bool}],"cnt":{total,low,out,near,expired,unpriced}}`；预警计数按全量匹配统计，不受 limit 影响；`unpriced` 按价格≤0 判定，单列不进 `alerts`（预警是库存/效期口径） |
| `stock_check` | GET | —（挂 `stock_edit`） | `{"ok":bool,"cnt":{ledger,chain,batch,neg},"ledger":[{id,name,stock,move_sum}],"chain":[{id,drug_id,name,type,qty,before_stock,prev_after,prev_id}],"batch":[{id,name,type,stock,batch_remain}],"neg":[{id,name,stock}],"scope":"四类口径"}`；总账=流水合计、流水 before/after 必须首尾相接、批次勾稽只含非饮片（饮片口径不同）、负数不该出现 |
| `stock_drug_save` | POST | `id`（0=新增）`name`(必填)`spec` `manufacturer` `type`(western\|chinese) `unit` `price` `min_stock` | `{"id","created"\|"updated"}` |
| `stock_in` | POST | `drug_id` `qty`(>0) `batch_no` `supplier` `cost_price` `expire_date`(YYYY-MM-DD，可空) `note` | `{"batch_id","drug_id","qty","stock"}`；效期格式错/数量≤0 拒绝 |
| `stock_out` | POST | `drug_id` `qty`(>0) `type`(use\|loss\|return_supplier) `note` | `{"drug_id","qty":<负>,"stock","batches":[{batch_id,qty}]}`；超量拒绝并报当前库存 |
| `stock_adjust` | POST | `drug_id` `qty_actual`(≥0) `note` | `{"drug_id","delta","before","after"}`；delta=0 返回「账实一致」 |
| `stock_batches` | GET | `drug_id` | `{"rows":[{id,batch_no,supplier,qty,remain,cost_price,expire_date,in_at,operator}]}` |
| `stock_moves` | GET | `drug_id` `date` `type` `limit`≤300 | `{"rows":[{...流水字段,name,unit}]}` |
| `stock_alerts` | GET | `days`（近效期天数，默认 90） | `{"days","low":[],"out":[],"expired":[],"near":[]}` |

### 预警口径
`缺货`（stock≤0）/`低库存`（min_stock>0 且 stock≤min_stock）/`已过期`（有 remain 批次效期已过）/`近效期N天`（效期在 N 天内）。

### 上线数据
现有 50 种药品按上线时库存做成「期初结转」批次（batch_no=`期初结转`，remain 合计 22970）+ 50 条 `in` 流水，作为正式基线，非测试数据。

## 发药与退药（2026-11-29）

阶段一第 3 项。数据表 `dispense_orders`（status pending|issued|returned）、`dispense_items`（含 `batch_json` 记录实际扣减批次，退药按此回补）。迁移脚本 `sql/migrate_dispense.sql`。前端页面 `dispense.php`。

### 规则
- **先收款再发药**：`dispense_issue` 前置校验最新收费单 `status='paid'`，未收费直接拒绝。
- 应发量按处方展开：中药 `每剂量 × 剂数`，西药/输液 `单价数量项 × 1`。药品名与 `drug_dict` 精确匹配，匹配不到标 `matched:false` 并阻断发药。
- 发药逐味走 `stock_take_batches` + `stock_op('dispense')`，扣减批次写入 `dispense_items.batch_json`；任一味失败整体回滚。
- 退药按 `batch_json` 回补对应批次 `remain` + `stock_op('dispense_return')`，置 `returned_qty=qty`；重复发药/重复退药均拒绝。

### 接口
| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `dispense_queue` | GET | `date` | `{"rows":[{id,name,gender,age,phone,charge_no,charge_total,disp_id,disp_status,rx_cnt}]}`；仅当日已收款就诊 |
| `dispense_preview` | GET/POST | `visit_id` | `{"patient":{...},"items":[{name,spec,qty,unit,stock,enough,matched}],"charge":{...},"dispense":{...},"paid":bool}` |
| `dispense_issue` | POST | `visit_id` | `{"order_id","items":<项数>}`；未收费/已发过/药品未建档/库存不足均拒绝 |
| `dispense_return` | POST | `order_id` `reason` | `{"order_id","status":"returned","items":<回补项数>}`；仅 issued 单 |
| `dispense_list` | GET | `date` `status`（issued\|returned）`limit`≤200 | `{"rows":[{id,visit_id,patient_id,status,issued_at,returned_at,operator,name,gender,age,phone,item_cnt}]}` |
| `dispense_get` | GET | `order_id` | `{"order":{...},"items":[{name,spec,qty,unit,returned_qty,batch_json}]}` |

## 三单联动核销（2026-11-29）

阶段一第 4 项。只读稽核，不改任何数据。后端函数 `reconcile_of($vid)`，前端页面 `reconcile.php`。

### 差异判定口径
`未收费`（有处方无已收款单）/`收费单状态「x」`（非 paid）/`已收费未发药`/`已发药未收费`/`金额不一致（已收 X / 当前应收 Y）`（收费单 total 与按当前处方重算的应收不等）/`无处方却发药`。

### 接口
| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `reconcile_day` | GET | `date` | `{"rows":[<有差异就诊的核销对象>],"cnt":{visits,diff,paid_no_dispense,amount_mismatch,unpaid}}`；`visits` 为当日有处方/收费/发药任一记录的就诊数，`rows` 只含有差异的 |
| `reconcile_visit` | GET/POST | `visit_id` | `{"reconcile":{...},"charge_items":[...],"dispense_items":[...]}`；三单逐项对照 |

### 已知局限
「金额不一致」按当前处方重算比对；医生收费后又改方（再改回）时，收费单只存当时金额、不存处方快照版本，历史中间态不可追溯。

## 病历与处方模板体系（2026-11-29，阶段二第 1 项）

数据表 `opd_templates`（一份模板 = 病历要点 + 处方 + 辅助检查 + 治疗项目 + 分类 + 使用次数），迁移脚本 `sql/migrate_template.sql`。前端 `reception.php` 模板选择弹窗。

### 设计取舍
- **应用模板只填表单，不写库**：医生可核对修改后再点保存，避免覆盖正在编辑的内容；误操作可用「取消」还原。
- 存模板时优先用前端当前表单值（含未保存编辑），空项回落到该就诊已存病历/处方，保证存出来的模板是完整的一份。
- 旧 `rx_templates`/`get_templates`/`save_rx_template` 保留兼容，新链路走 `opd_templates`。

### 接口
| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `tpl_list` | GET | `category` `kw` | `{"rows":[{id,name,category,chief_complaint,diagnosis,rx_cnt,aux_cnt,trt_cnt,use_cnt,updated_at}],"categories":[{category,c}]}`；按使用次数降序 |
| `tpl_get` | GET | `id` | `{"template":{...全文，rx_items/aux/treatments/inspection 已解析},"repriced":N,"unpriced":["药名"]}`；取用时 `use_cnt+1`。**模板存的是方子不是价快照**：西药/输液条目按 `drug_id`（没有则按药名）回查 `drug_dict` 重取价与规格；字典里标价 0 或查不到字典的进 `unpriced` 由页面提示，不静默按 0 收；中药/外治不覆盖（中药按克计价走 `herb_price_batch`，外治是手法项目） |
| `tpl_save` | POST | `id`(0=新增) `name`(必填) `category` + 病历字段 + `rx_items/aux/treatments/inspection` + `visit_id`(回落来源) | `{"id","created"\|"updated"}` |
| `tpl_del` | POST | `id` | `{"id","deleted":true}`；仅本人模板，不存在返回 404 |
| `rx_last` | GET | `patient_id` `exclude_visit_id` | `{"visit_id","registered_at","groups":{type:{items,doses}}}`；取该患者最近一次（排除本次）有处方的就诊 |

### 验收对应
「一个常见病从模板到成稿不超过 3 次点击」= 点「选择模板」→ 点模板行 → 点「保存」，实测成立；「复诊可一键复用上次处方」= 顶部「复用上次处方」按钮，取上一次处方一键填入（已有处方时二次确认替换）。

## 处方审核规则库（2026-11-29，阶段二第 2 项）

数据表 `rx_rules`（code 唯一 / kind / level / 术语表 / 用量上限 / 条件），迁移脚本 `sql/migrate_rx_rules.sql`，内置 32 条规则：十八反 3 条、十九畏 9 条、用量上限 16 条（10 条硬拦 + 6 条提示）、妊娠禁忌 2 条、特殊人群 2 条。前端 `reception.php` 处方区规则提示条。

### 优先级
**规则库 > AI 审方**。硬规则（level=block）命中时 `save_opd` 直接拒绝保存，AI 审方只做补充提示；两者冲突时以规则为准。理由：配伍禁忌与用量上限是药典级硬约束，不依赖模型判断。

### 匹配口径
- 药名按术语包含匹配，覆盖炮制前缀（如「制附子」「法半夏」「炒苦杏仁」）；术语表已列常见别名（黑顺片/白附片/醋甘遂等）。
- 用量上限比较对象是中药 `qty`（每剂克数）。一剂一日，故与药典每日用量上限直接比较。
- 妊娠判定不新增患者表字段：女性 + 诊断含「孕/妊娠/怀/胎/产前/产后」即视为妊娠期，另支持显式 `pregnant=1`。
- 规则只作用于中药处方条目；西药/输液不参与（无十八反概念）。

### 接口
| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `rx_review` | POST/GET | `items`(JSON 处方条目) `age` `gender` `diagnosis` `pregnant`(可选) | `{"hits":[{code,kind,level,title,detail}],"block_cnt","warn_cnt","pregnant"}`；只读，不落库 |

`save_opd` 在写入前对 `rx_items` 再跑一次同一套规则，有 block 项即返回 `{"error":"处方审核未通过：…"}` 且不写任何数据（实测拦截后 prescriptions/opd_records 均未变动）。

### 验收对应
「规则命中必拦截并给出依据」= 拦截 + 标题与依据（出处/药典剂量/具体克数）同时给出；「AI 与规则冲突时有明确优先级」= 规则优先，见上。

## 权限矩阵与操作审计（2026-11-30，阶段二第 5 项）

数据表 `audit_logs`（uid/username/role/action/target_type/target_id/visit_id/patient_id/summary/before_json/after_json/diff_json/ip/created_at），`users` 增加 `role/real_name/active/last_login_at`。迁移脚本 `sql/migrate_audit.sql`（MySQL 5.7 无 `ADD COLUMN IF NOT EXISTS`，用 `information_schema` 计数 + `PREPARE/EXECUTE` 实现可重复执行）。页面 `audit.php`。

### 角色矩阵（代码内定义，不依赖数据库配置）
| 角色 | 能力 |
| --- | --- |
| admin | `*` |
| doctor | `opd_edit` `tpl_manage` `audit_view` |
| cashier | `charge_pay` `charge_refund` `charge_void` `cashier_close` `audit_view` |
| pharmacy | `dispense` `stock_edit` `drug_master` `audit_view` |
| assistant | `patient_edit` |

矩阵写在 `perm_matrix()` 而非数据库，避免误改配置把管理员锁在门外；旧会话没有 `role` 时按 admin 兜底，升级不锁死现有账号。

### 权限闸门
`require_perm($cap)` 置于动作入口，越权直接返回 `{"error":"无权限：当前角色不能<能力名>"}` + HTTP 403，**不进入任何写库逻辑**。已覆盖 12 个写动作：`save_opd` `tpl_save` `tpl_del` `charge_pay` `charge_refund` `charge_void` `cashier_close` `stock_drug_save` `stock_in` `stock_out` `stock_adjust` `dispense_issue` `dispense_return`。读取类动作 `audit_list` `audit_get` `audit_meta` 要求 `audit_view`。

闸门顺序：先 `check_visit`（就诊归属）再 `require_perm`（角色能力）。即同一角色访问他人就诊返回「无权访问该就诊」，跨角色访问自己就诊返回「无权限：当前角色不能…」，两种拒绝语义可区分。

### 审计留痕
`audit_write()` 在动作完成后写入，全部包裹 try/catch——审计失败不阻断业务本身。留痕点 11 处：`opd_save` `charge_pay` `charge_refund` `charge_void` `cashier_close` `stock_in` `stock_out` `stock_adjust` `dispense_issue` `dispense_return` `tpl_save` `tpl_del`。

差异口径（`audit_diff`）：
- 病历按字段展开为 `record.<字段>`，前后值为该字段原文；
- 处方按「类型+药名」为键逐味展开为 `rx.<类型>|<药名>`，带 `kind` 标记 `add`/`del`/`mod`，值格式化为「药名 克数@单价」；剂数行单列为 `_doses`；
- 其余标量字段直接比对。比对前做值等价归一（去空白、数值统一两位小数、数组按键序规范化），避免键序/`0` 与 `0.00` 造成假阳性。

### 接口
| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `perm_info` | GET | — | `{"user":{uid,username,role,real_name},"caps":[...],"labels":{...},"matrix":{...}}` |
| `audit_list` | GET | `from` `to` `action` `target_type` `uid` `visit_id` `patient_id` `kw` `limit`(≤500) | `{"rows":[{id,created_at,uid,username,role,action,target_type,target_id,visit_id,patient_id,summary,ip,patient_name,gender,age,registered_at,has_diff}],"cnt"}` |
| `audit_get` | GET | `id` | `{"log":{...原字段, before_json/after_json/diff_json 已解析}}` |
| `audit_meta` | GET | — | `{"actions":[{action,c}],"users":[{uid,username,role,c}],"target_types":[{target_type,c}]}` |

### 验收对应
「每个关键动作可追溯操作人/时间/前后值」= `audit_logs` 全字段 + 页面详情弹窗（中文字段名 + 原始键名、类型标签、改动前红底/改动后绿底）；「越权操作被拦截」= 12 个写动作前置闸门实测 403；「审计可按人/按时间/按动作检索」= `audit_list` 四类筛选 + 关键字。

实测记录（2026-11-30）：`save_opd` 改 2 味药量 + 删 1 味 + 改医嘱，落库 `diff_json` 4 条且 kind 分别为 mod/mod/mod/del；`test_cashier`(cashier) 对自有就诊 `save_opd` → 403「无权限：当前角色不能病历处方编辑」，`charge_pay` → 通过闸门（404 单据不存在）；`test_doctor`(doctor) 对自有就诊 `save_opd` → 200 且留痕，`charge_pay` → 403。

### 已知边界
- `users` 表初始 0 行，登录长期走 `config.php` 常量账号；本次新增 `test_cashier`/`test_doctor` 两个测试账号用于验证多角色链路，正式使用需在 `users` 建真实账号并分配角色。
- 审计日志不做归档/清理策略，量大后需按 `created_at` 分区或定期导出。

## 叫号排队台（2026-11-30，阶段二第 3 项）

`appointments` 扩展 `call_cnt`/`noshow_cnt`/`requeue_cnt`/`noshow_at`/`priority`/`queue_note` 与队列索引，迁移脚本 `sql/migrate_queue.sql`（幂等）。前端：`reception.php` 叫号台面板；屏显页面 `board.php`。

### 队列口径
- 次序 = 时段（上午/下午）+ `queue_no` + `id`。`priority` 只作「加急」标记，**不参与排序**：加急通过「置顶」把号序换到该时段最前实现，避免优先级与号序两套口径互相打架。
- 过号不改 `queue_no`：状态置 `noshow` 并记 `noshow_at`/`noshow_cnt`，仍留在队列中可见，可「重新排队」拿到该时段末尾新号（`requeue_cnt+1`），符合门诊过号后重排的实际做法。
- 叫号超时判定：`called` 且 `called_at` 距今 ≥ 10 分钟 → `suggest_noshow=1`，**只提示不自动过号**（患者可能只是走开，自动过号会误伤）。

### 接口
| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `appt_admin_list` | GET | `date` | `{"list":[{...预约字段, elapsed_min, suggest_noshow, name_mask}],"timeout_min":10}` |
| `appt_call` | POST | `id` | `{"called","repeat","call_cnt","speak"}`；pending→called，called 再点即重复叫号（`call_cnt+1`），`speak` 为播报文本「请 N 号 姓名 到诊室就诊」 |
| `appt_reorder` | POST | `id` `dir`(up/down/top/bottom) | `{"id","dir","queue_no"}`；只在同日期同时段活跃号（pending/called/noshow）之间交换号序，置顶打加急标记 |
| `appt_requeue` | POST | `id` | `{"id","queue_no","requeue_cnt","noshow_cnt"}`；过号/取消/待诊/叫号中均可重排到该时段末尾 |
| `appt_queue_board` | GET | — | 公开接口：`{"now","next","queue":[{queue_no,name(脱敏),time_period,status,priority,elapsed_min}],"stats","updated_at"}` |

`appt_call`/`appt_reorder`/`appt_requeue` 需 `queue_manage`（admin/doctor/assistant），并写审计留痕。

### 屏显（board.php）
挂诊室外电视/平板，公开访问、无需登录。每 8 秒轮询 `appt_queue_board`；当前叫号大字、下一位、候诊队列、当日统计。姓名一律脱敏（保留姓，其余 ●）——大屏公开可见，不暴露全名；页面不含任何病情信息。

语音播报：浏览器要求一次用户交互后才允许发声，故顶部提供「开启播报」按钮；开启后仅在「当前叫号」变化时念一次（不随轮询重复念）。叫号台内另有「语音播报」开关，状态存 localStorage，播报文本取自服务端 `speak` 字段，前端不重复拼装。

### 验收对应
「叫号可调序/重新排队/语音播报/屏显/过号规则」五项均落地并实测：调序上移把 74 号换成 1 号、置顶把 75 号换成 1 号且加急标记生效；73 号过号后 `noshow_cnt=1`，重新排队拿到 4 号；把 75 号 `called_at` 回拨 15 分钟后 `elapsed_min=15`、`suggest_noshow=1`；`cashier` 角色调序被 403 拦截；对 noshow 号叫号、非法调序方向、已在最前再上移均返回明确错误。

### 已知边界
- 过号不自动发生，需人工点「过号」；如后续要自动，应在 `appt_admin_list` 之外加定时任务，且需保留人工覆盖能力。
- 屏显为轮询而非推送，8 秒延迟可接受；若要秒级同步需上 SSE/WebSocket。

## 患者标签与家庭档案（2026-11-30，阶段二第 4 项）

新增 `patient_tags`（标签字典）、`patient_tag_links`（患者-标签关联）、`patient_family`（家庭关系），迁移脚本 `sql/migrate_tags_family.sql`（幂等，内置 12 条初始标签：慢病/人群/安全/服务/价值/家庭/来源/复诊分类）。前端：`patient_profile.php` 标签管理弹窗、`family.php` 家庭档案页。

### 设计口径
- **标签用字典 + 关联表，不用逗号串**：串无法统计、无法去重、改名要全表扫。`patients.tags` 保留为展示缓存，打标/去标后由关联表整体重写（`tag_sync_cache`），两边不会分叉。
- **家庭关系单条记录**：一条 `patient_family` 表示「甲 的 某关系 是 乙」，查询时双向取并对反向记录做关系映射（甲的父亲是乙 ⇒ 乙的子女含甲）。这样家庭树不用存两份对称记录，也不会出现两边关系不一致。
- 家庭合计：成员就诊次数与 `total_fee` 直接求和，成员按 `patient_id` 去重（同一人不会因双向关系被计两次）。

### 接口
| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `tag_list` | GET | `kw` `category` | `{"rows":[{id,name,category,color,note,patient_cnt}],"categories":[{category,c}]}` |
| `tag_save` | POST | `id`(0=新建) `name` `category` `color` `note` | `{"id","created"\|"updated"}`；同名拒绝 |
| `tag_del` | POST | `id` | `{"id","unlinked"}`；连带清关联 |
| `tag_set` | POST | `patient_id` `tag_id` `on`(1/0) | `{"patient_id","tags":[...]}`；幂等，写关联并重写展示缓存 |
| `tag_of` | GET | `patient_id` | `{"patient_id","tags":[...]}` |
| `tag_stats` | GET | — | `{"rows":[{name,category,patient_cnt,visit_cnt,revenue}]}` |
| `family_get` | GET | `patient_id` | `{"self":{...},"members":[{patient_id,name,relation,visit_cnt,total_fee,...}],"family_stats":{member_cnt,visit_cnt,total_fee}}`；成员含反向关系 |
| `family_link` | POST | `patient_id` `member_id` `relation`(配偶/父/母/子/女/兄弟姐妹/其他) `is_primary` `note` | `{"patient_id","member_id","relation"}` |
| `family_unlink` | POST | `patient_id` `member_id` | `{"deleted"}`；双向都清 |

### 验收对应
「患者可打标签并按标签筛诊/统计」= 标签管理弹窗勾选即写库、`tag_stats` 出人数/就诊/消费；「家庭档案可聚合一家人的就诊与消费」= `family_get` 双向关系与家庭合计（实测 41 号视角 父 吴妍妍 + 配偶 曾丽惠，家庭合计 22 次就诊 / ¥13792.09；368 号视角自动显示「配偶 唐敏」；30 号视角自动显示「子女 唐敏」）。

### 已知边界
- 家庭关系不建「家庭」实体（无家庭 ID），同一人多重关系靠记录组合表达；跨家庭（如再婚家庭）需靠备注区分。
- 标签不参与处方规则判断（规则库只认药名与剂量），「药物过敏」标签目前是提示性质，不做开方硬拦。

## 打印中心（2026-11-30，阶段二第 6 项）

页面 `print.php`：按患者或按日期列出就诊 → 勾选单据 → 预览/打印/批量打印。单据版式由服务端渲染，前端只负责选择与预览。

### 单据与版式
| act | 单据 | 版式 | 说明 |
| --- | --- | --- | --- |
| `print_opd` | 病历 / 处方笺 | A4 | 已有：四诊、处方逐味、检查照片与 AI 分析附件页；**外治处方单列一套列头（治疗项目/穴位或部位/手法/次数/金额）**——原先套西药列头，穴位与手法根本没印；外治处方另附**穴位人体示意图**（正/背面两栏，按字典 `map_pos` 标点位，配逐穴定位清单，并标明示意性与未定位穴位） |
| `print_charge` | 收款收据 | A5 | 收费明细（挂号费单列）+ 应收/实收/找零 + 支付方式/收款人/时间/单据状态 |
| `print_dispense` | 发药单 / 用药指导 | A4 | 药品明细与用法用量 + 注意事项 + 过敏史，**不含金额** |
| `print_label` | 药袋标签 | 90×50mm | 一药一框：药名、患者、数量、用法、频次、就诊号 |
| `print_reg` | 挂号条 / 排队号 | 80×60mm | 号位大字 + 科室/医生/时段/挂号时间 |
| `print_batch_list` | 当日可打印清单 | — | `{"date","rows":[{id,name,registered_at,status,total_fee,rx_cnt}]}` |

### 口径
- 金额一律服务端按库内数据重算：处方 `price×qty×剂数`、挂号费取 `visits.reg_fee`、实收取 `charge_orders.paid`。不信任前端传值，保证打印数与收费/发药台账一致。
- 收据金额口径与 `charge_build_items` 对齐（挂号费 + 药品 + 检查 + 治疗），中药按剂数放大。
- 每张单据自带 `window.print()` 按钮，`@media print` 下隐藏，可直接另存 PDF；页尺寸由 `@page` 指定（A4/A5/小票）。

### 验收对应
「单据可打印且版式符合门诊习惯」= 五种单据全部实测出图（收据含明细与实收找零、药袋标签一药一框、挂号条号位大字）；「批量打印」= 勾选多张后逐窗打开并触发打印，弹窗数超过 2 张时先提示（浏览器会拦多窗口）。

### 已知边界
- 批量打印依赖浏览器弹窗许可，被拦截时需手动放行；未做服务端合并 PDF（需要额外 PDF 库，当前走浏览器另存）。
- 药袋标签按「每味一框」生成，中药一方十几味会打出十几张；如需按袋（剂数）合并，可后续加「按袋」模式。

## 业绩报表（2026-11-30，阶段二第 7 项）

页面 `report.php`：区间选择（快捷近7/30/90天、本月、上月、本年）+ 医生下钻 + CSV 导出。所有数字由服务端计算，页面不重算金额。

### 接口
| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `report_perf` | GET | `from` `to`（Y-m-d，非法回退近30天） `doctor_id`（0=全院） `scope`（`all` 显式放大医生视角） | 见下 |
| `report_export` | GET | 同上 | `text/csv` 附件（UTF-8 BOM，Excel 兼容），医生行 + 区间合计 |

`report_perf` 返回字段：
- `summary`：`visits/patients/revenue/net_revenue/refund_cnt/refund_fee/avg_fee/reg/herb/treat/drug/first_cnt/revisit_cnt/revisit_rate/new_patients/charge_cnt/charge_paid`
- `compare`：7 个指标的本期/基期/变化率（`visits/revenue/net_revenue/avg_fee/revisit_rate/new_patients/charge_paid`），基期为同长度前推区间
- `by_doctor`：医生维度（人次/患者/收入/占比/客单/各项费用/初复诊/复诊率）
- `item_book`：记账口径项目构成；`item_charged`：收费明细口径（仅 `charge_orders.status='paid'` 且 `paid_at` 在区间）
- `by_tag`：标签人群贡献；`heat`：星期×小时稀疏数组；`revisit_gap`：初诊后复诊间隔桶 + `revisit_gap_avg_days`；`daily`：按日趋势

### 口径
- **收入** = `visits.total_fee` 区间合计（记账口径，含未收款）；**净收入** = 收入 − `pay_status='refunded'` 的合计。两者与收款台账不是同一口径，页面并列标注。
- **收费明细口径**只统计已收款单据，与记账口径不等价；两栏同时呈现，不允许互相替代。
- **医生名**：唯一实现在 `lib/labels.php`（`labels_doctor_map()`/`labels_doctor()`），口径为真名优先、没填真名用账号名、都没有才回退「医生#id」；`users` 无 id=1 时 `doctor_id=1` 用 `ADMIN_USER` 兜底。报表、日报、提成、病历打印（`export_ofd`/`print_opd`）、接诊页历史一律调用这一份，不再各处手写。
- **复诊周期**：区间内初诊 → 同患者下一次就诊的时间差，按 ≤3/4-7/8-15/16-30/31-90/91-180/>180 天与「未复诊」分桶（MySQL 5.7 无窗口函数，用同患者自连接实现）。
- **环比**：基期为同长度前推区间；基期为 0 时变化率返回 `null`（前端显示「基期无数据」，不报 ∞）。
- **权限**：新增 `report_view`（admin 全有、doctor/cashier 有）。`doctor` 角色默认 `scope=mine` 只看本人业绩，需显式传 `scope=all` 才看全院；医生视角下「新增患者」「已收款金额」为全院口径，`scope_note` 明确提示。

### 验收对应
「可按医生/项目/时间多维看业绩」= `report_perf` 实测 2026-09-01~2026-11-11：全院 499 人次 / ¥245,037.83 / 净收入 ¥244,947.83（扣 1 笔 ¥90 退款）；三名医生分布 487/6/6 人次、占比 99%/0.5%/0.4%；项目记账口径中药 66.8%、挂号 33.1%；收费明细口径中药 ¥140、挂号 ¥20、西药 ¥10；标签人群高价值 ¥6,835.06、慢病管理 ¥5,954.77；复诊间隔均值 9.5 天；环比人次 −1.8%、收入 −38.7%、客单 −37.5%。
「医生只能看自己」= `test_doctor` 登录默认返回 `scope=doctor`、仅 6 人次 / ¥1,345，传 `scope=all` 才放大到全院。
「可导出」= `report_export` 输出 BOM CSV，医生行与合计行齐全，且随视角收窄。
边界：非法日期回退近 30 天、`from>to` 自动纠正、不存在 `doctor_id` 返回全 0 空结果不报错、空区间不报错。

### 已知边界
- 收费明细口径依赖 `charge_items` 单价录入，历史单据存在 `unit_price=0` 的行（如早期中药明细），会低估该口径金额；记账口径不受影响。
- 时段热力按 `registered_at` 挂号时间，非实际接诊时间；排班参考意义有限，接诊时长需另取 `finished_at`。
- 未做同比（去年同期）与目标值对比；环比基期为前推区间，跨月长度不一致时按天数对齐。
- CSV 仅含医生维度与合计，标签/项目/时段维度未导出（避免多表塞一个文件），需要时可另加 `dim` 参数分表导出。

## 拼音简拼检索（2026-11-30，路线图项）

患者检索支持拼音首字母简拼（如 `lcx` → 李晨曦），用于前台快速定位患者。字典离线生成、随仓库分发，不依赖任何在线服务或 PHP 扩展。

### 数据与文件
| 文件 | 作用 |
| --- | --- |
| `data/pinyin_abbr.json` | 汉字→首字母分组字典，23 组 / 20894 字 / 62KB（GBK 全集 + `pypinyin` 离线生成） |
| `lib/pinyin.php` | `py_map()` 加载字典并静态缓存汉字→字母映射；`py_abbr()` 取首字母（字母数字保留转小写、其余跳过、上限 32 字符） |
| `sql/migrate_pinyin.sql` | `patients` 加 `py_abbr VARCHAR(32)` + `idx_py_abbr`（information_schema 计数 + PREPARE 幂等，MySQL 5.7 无 `ADD COLUMN IF NOT EXISTS`） |
| `scripts/backfill_pinyin.php` | 存量回填，幂等：已是正确值不重复写，输出 `total/changed/skipped` |

### 写入路径（必须同步简拼）
| 入口 | act / 位置 | 处理 |
| --- | --- | --- |
| 接诊新建 | `api.php` 接诊建档 | INSERT 时写入 `py_abbr` |
| 预约侧新建 | `api.php` 预约建档 | INSERT 时写入 `py_abbr` |
| 后台患者管理 | `api.php` `patient_admin_save` | INSERT 写入；UPDATE 分支加 `py_abbr=?`，**改名后同步重算** |
| 本地过滤 | `charge.php` | 前端过滤串加入 `x.py_abbr` |

改名同步是硬要求：不同步会让搜旧简拼仍命中、搜新简拼搜不到。

### 检索行为
- `patient_list` 的 `q` 在原有 `name/phone/id_card/archive_no/member_card` 之外，**仅当查询串含拉丁字母**时追加 `py_abbr LIKE '%<小写字母数字>%'`。纯中文/纯数字查询不触发该条件，避免误命中。
- `charge_queue`、`dispense_queue` 返回行补 `py_abbr` 字段，供收费/药房页本地过滤。
- `patients.php`、`reception.php` 搜索框 placeholder 追加「拼音简拼」提示。

### 姓氏多音字
姓氏读音与常用读音不同，必须按姓氏读音取首字母，字典内置覆盖表：曾`z`、解`x`、单`s`、仇`q`、查`z`、区`o`、句`g`、种`c`、万`m`、乐`y`、繁`p`、折`s`、尉`y`、祭`z`、隗`w`、郇`x`、乜`n`、覃`q`。回填实测 `曾丽惠→zlh`。

### 验收对应
「患者可按拼音简拼检索」= 实测 `lcx`→2 条李晨曦、`zlh`→曾丽惠/张丽红（姓氏覆盖生效）、`lc`→8 条、`tm`→唐敏、`李`→24 条（中文检索不受影响）、`138`→42 条（手机号检索不受影响）；新建患者 `测试简拼甲` 写入 `csjpj` 并搜 `csjp` 命中；改名为 `测试简拼乙` 后简拼变 `csjpy`，搜 `csj`/`csjpy` 命中、搜旧值 `csjpj` 返回 0 条（改名同步生效）。存量 396 条全部回填成功。

### 已知边界
- **子串匹配、不支持跳字**：`csjpy` 用 `csjy` 搜不到（中间夹了 `p`），属前缀子串匹配的预期行为，非缺陷。
- 字典覆盖 GBK 20894/21791 字，未覆盖的为符号与生僻标点，`py_abbr()` 直接跳过、不写占位符；这类名字只能靠中文或手机号检索。
- 多音字仅对**姓氏位置**做人工覆盖；名字中间字的多音字按常用读音取首字母（如「乐」在名中取 `y`，作姓取 `y` 亦一致，但「行」「重」等仍按常用音）。
- 简拼字段长度上限 32，超长姓名截断；简拼检索走 `LIKE '%...%'`，`idx_py_abbr` 仅在纯前缀匹配时可用，当前数据量（396 条）无性能问题。

## AI 诊疗接口在线验证（2026-11-30，路线图项）

LLM 上游恢复后对 `ai_dx`、`ai_rx_review` 做端到端在线验证，并修正了一处 `pass` 口径缺陷。

### 上游状态
| 端点 | 结果 |
| --- | --- |
| `http://127.0.0.1:18771/v1` | **可用**（SSH 反向隧道 → 局域网网关 :1314），当前生产首选 |
| `http://127.0.0.1:18770/v1` | 不可用（旧隧道端口，目标机离线） |
| `http://beiheng.heiyu.space:1314/v1` | 本次探测无响应 |

模型为思考型（先输出 `reasoning_content`），`llm_chat` 已设 `max_tokens=4096` 并传 `chat_template_kwargs.enable_thinking=false`；token 预算充足，正文不会被思考链吃掉。

### ai_dx 实测（visit 43）
- **西医模式**：返回 5 条以内鉴别诊断，首条「抑郁障碍（F32.9）」，含 ICD-10 编码、诊断依据、不符点、伴随症状词组、建议检查（PHQ-9/GAD-7、血常规、甲功、心电图）、转诊红线（自杀观念/自伤/木僵）。次条「贫血（D64.9）」依据既往贫血体质与面色白、舌淡、脉细弱。
- **中医模式**：首条「心脾两虚证」，辨证依据含舌脉（面色白、舌色淡白、脉沉细弱）并引《中医诊断学》《中医内科学》；方剂「归脾汤加减」，`formula_source` 标注《方剂学》新世纪教材／《正体类要》；`against` 指出脉兼弦、畏寒肢冷偏阳虚，单用气血两虚解释不完全。
- 两模式均严格输出 JSON 本体、无 markdown 包裹，`disclaimer` 原样保留。

### ai_rx_review 实测与缺陷修复
构造临时处方（患者 86 青霉素过敏 + 阿莫西林胶囊 + 甘草 + 海藻）后实测：

- 规则引擎命中 2 条：`阿莫西林胶囊 与患者青霉素过敏史可能交叉过敏`（β-内酰胺类交叉反应）、`【十八反】处方含配伍禁忌：甘草 反 海藻`。两条均正确，规则层工作正常。
- AI 层原始返回 `pass:false`、原样保留 2 条规则命中（`source=rule_engine`）、`checked_scope:"已审查 3 条处方"`。代码按设计跳过 `source=rule_engine` 的重复项，故 `aiWarnings` 为空——这是预期的去重，不是解析失败。

**修复的缺陷**：原 `pass` 口径为「无 critical 命中且无 AI 警告」，只拦 critical。过敏交叉、十八反这类命中是 `high` 级，于是 `pass` 仍为 `true`，前端显示「✅ 审查通过」同时列出两条警示，临床上是误导；且 AI 明确返回的 `pass:false` 被服务端整个丢弃。

改为：

```php
$blocking = array_filter(array_merge($alerts, $aiWarnings),
    fn($a) => in_array((string)($a['severity'] ?? ''), ['critical', 'high'], true));
ok(['pass' => empty($blocking) && $aiPass !== false, ...]);
```

即存在 `critical` 或 `high` 命中即不放行，AI 判 `false` 时同样不放行；同时把此前被丢弃的 `checked_scope` 透出，前端在标题旁显示「N 条须处理」与审查条数。

### 验收对应
- 「AI 辅助诊断可用」= `ai_dx` 西医/中医两模式均返回结构化鉴别诊断，含 ICD-10 与方剂出处，非空非占位。
- 「处方安全审查可用」= `ai_rx_review` 规则引擎命中过敏交叉与十八反；修复后同一处方返回 `pass=false`、`checked_scope="已审查 3 条处方"`、2 条 `high` 警告。
- 「不误报」= 干净处方（visit 20，12 味中药，无禁忌、过敏史为「暂无」）返回 `pass=true`、`warnings=0`、`checked_scope="已审查 12 条处方"`。

### 已知边界
- AI 层与规则层共用 `source` 字段去重：规则命中不重复出现在 AI 警告里，因此「AI 是否独立发现问题」在规则已覆盖时看不出来；如需评估 AI 独立命中率，应另跑一次不带 `ruleJson` 的对照。
- `ai_rx_review` 无缓存，每次调用都走上游（`ai_dx` 有文件缓存）。审查属低频操作，暂不加缓存。
- 思考型模型的 `reasoning_content` 不计入正文，但会消耗 token；若上游网关不认 `enable_thinking=false`，长 prompt 下仍可能触及 4096 上限。
- 测试用的临时处方已删除，`prescriptions` 回归 10 行基线。

## 牙科牙位图（FDI）（2026-11-30，路线图项）

接诊页 `reception.php` 新增「🦷 牙科牙位图（FDI 编号）」折叠面板，按 FDI 编号记录牙位状态，随病历保存并可在历史就诊回读。

### 牙位与状态
- 牙位按 FDI 编号：恒牙右上 18-11、左上 21-28、右下 48-41、左下 31-38（32 颗）；乳牙右上 55-51、左上 61-65、右下 85-81、左下 71-75（20 颗，乳牙列没有第三磨牙）。图面视角为「面对患者」，故患者右侧在图的左侧。
- 两套牙列共用同一份 `teeth` 映射，按牙位号区分（≥51 即乳牙）；一次只显示一套，切换只换图不换数据，切换按钮上标各自已标记颗数。
- 状态取值仅限 8 种：`caries` 龋齿、`missing` 缺失、`filled` 充填、`crown` 冠修复、`rct` 根管、`extracted` 拔除、`mobile` 松动、`impacted` 阻生。未标记即视为无异常，不写 `normal` 占位。
- 交互：点牙位选中 → 工具条选状态；点已选牙位取消选中；「清除」移除该牙位标记；「清空牙位」清空全部。

### 数据与接口
| 项 | 说明 |
| --- | --- |
| 字段 | `opd_records.dental_chart` JSON，格式 `{"teeth":{"16":"missing","26":"caries"}}` |
| 迁移 | `sql/migrate_dental.sql`（information_schema 判断 + PREPARE 幂等，MySQL 5.7 无 `ADD COLUMN IF NOT EXISTS`） |
| 写入 | `save_opd` 接收 `dental_chart`；**服务端校验**：键须匹配 `^([1-4][1-8]\|[5-8][1-5])$`（恒牙 32 颗或乳牙 20 颗）、值须在 8 种状态内，脏键脏值直接丢弃，全空则存 `NULL` |
| 读取 | `get_opd`（接诊页实际路径，`SELECT *` 自动含新字段）、`patient_visit_detail`、`patient_profile` 的就诊列表、`opd_snapshot`（审计留痕）均返回该字段 |
| 摘要 | 「同步到现病史」把「牙位 46（恒）龋齿；51（乳）龋齿」写入现病史 `【牙位】` 段，替换式幂等（多次点击/保存不重复）；牙位文字带牙列标记，52 这类号本身不辨牙列 |
| 打印 | `print_opd` 按实际标记的牙列出表：只标乳牙就只出乳牙表（5 列），两套都有则两表并列，合计分开报恒牙/乳牙颗数 |

不存展示文本、只存编号→状态映射，便于后续按状态统计（缺牙数、龋齿数）与导出。

### 验收对应
「牙科牙位图可记录」= 新建测试患者 425 / 就诊 6527，保存 8 颗牙位覆盖全部 8 种状态（`11 crown`、`18 filled`、`25 extracted`、`28 impacted`、`36 rct`、`38 mobile`、`46 caries`、`47 missing`），`get_opd` 回读 8 颗完整一致。
「再次编辑可覆盖」= 二次保存改为 3 颗（46 由 caries 改 rct、47 保留、新增 17），回读为 `{"17":"caries","46":"rct","47":"missing"}`，旧标记不残留。
「可清空」= 提交空 `teeth` 后回读 `null`。
「脏数据不写坏」= 提交含 `999`（非法牙位）与 `bogus`（非法状态）的图，仅保留合法项。
「乳牙可记录」= 提交 `{"51":"caries","85":"filled","11":"crown","99":"caries","56":"caries"}`，回读 `11/51/85` 三条（乳牙号放行、脏号 `99`/`56` 仍被丢弃）；接诊页乳牙视图 55-51/61-65/85-81/71-75 排列正常，打印件出现「乳牙列（FDI 51-85，共 2 颗）」独立表。
验证后清理，基线回归 `opd_records` 2704 / `patients` 396 / `visits` 3254。

### 已知边界
- 牙位图为标记式（每颗一个主状态），不替代牙周探诊记录（探诊深度/出血点/附着丧失不在图上）。
- 每颗牙位只能记一个主状态，同一颗牙「龋 + 松动」并存时只能取其一；需要并存时应改多值结构（当前未做）。
- 打印件出的是**牙位表**（按标记牙列出表），不是牙弓图形；需要图形化牙弓时应另做 SVG，当前未做。
- 牙位图随病历保存，属接诊工作台功能，未做独立页面；患者档案侧只透出原始 JSON，未渲染图形。

## OFD-H 病历版式文档导出（2026-11-30，路线图项）

依据 GB/T 48666-2026《电子病历版式文档技术要求》（行业简称 OFD-H，2027-04-01 实施），底层格式 GB/T 33190-2016（OFD）。接诊页新增「📄 OFD-H」按钮，按就诊导出单文档 OFD 包。

### 包结构（实测生成）
```
OFD.xml                                 主入口，DocInfo/CustomDatas 标注 DocType=OFD-H
Doc_0/Document.xml                      文档结构 + 页面列表 + 附件登记
Doc_0/PublicRes.xml                     字体资源（SimSun/SimHei，引用系统字体）
Doc_0/DocumentRes.xml                   文档级资源（当前无图片）
Doc_0/Pages/Page_0/Content.xml          页面内容流（文字对象）
Doc_0/Pages/Page_0/Page.xml             页面区域定义
Doc_0/Pages/Page_N/...                  多页按此结构递增
Doc_0/Attachments/emr_data.xml          机读信息（17 个结构化字段）
Signatures.xml                          签名索引（阅读器从这里找签名）
Signatures/Signature_0.xml              国密签名（References 摘要清单 + SM2 SignedValue）
```

### 接口
| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `export_ofd` | GET | `visit_id` | `application/ofd` 附件下载（`EMR_<vid>_<时间>.ofd`，包内带签名） |
| `ofd_verify` | POST multipart | `file`（.ofd） | `{ok:true, verified:bool, reason, files, signer, signed_at, sm2_id, bad[]}`；**签名无效不是接口错误**，仍 HTTP 200 + `verified:false`，`bad` 列出被改动的文件 |

### 版式内容（人读）
标题「门诊病历（OFD-H）」+ 类型标识行 + 医疗机构/就诊号/挂号时间/患者/建档号/联系电话/过敏史 + 主诉 + 现病史 + 体格检查 + 诊断 + 牙位记录（FDI）+ 处方逐条 + 接诊医生与归档时间 + 内容哈希（SHA-256 前 16 位）+ 国密签名说明行 + 免责声明。

### 机读信息
`Attachments/emr_data.xml` 以独立命名空间 `urn:youyibang:emr:1.0` 承载 17 个字段：`visit_id/patient_id/patient_name/gender/age/archive_no/allergy/registered_at/chief_complaint/present_illness/physical_exam/diagnosis/dental_chart/prescriptions/content_hash/doc_type/standard`。人读与机读同包，符合标准「兼顾人读与机读」要求。

### 国密签名（2026-12-03 补齐）

此前只写「国密签名：待接入」，包内没有可校验凭证——文件交出去后改一个字也没人证得了。现按 GB/T 33190 的签名组织方式补齐：

| 项 | 口径 |
| --- | --- |
| 摘要 | 对内容文件（`OFD.xml`、`Doc_*/Document.xml`、各页 `Content.xml`/`Page.xml`、资源与附件）逐个算 SM3，写进 `References` 的 `DigestValue` |
| 签名 | 被签载荷 `canonical = "SM2ID=<id>\nPUB=<公钥hex>\n" + 逐行 "URI|SM3摘要\n"`，`SignedValue` = SM2(canonical) 的 DER 后 base64 |
| ID | 默认 `1234567812345678`（GB/T 32918 附录 A）。openssl CLI 的 `dgst` 路径用空 ID，两者不互认；`ofd_verify` 先按包内声明 ID 验，验不过再用空 ID 兜底并报出实际用的 ID |
| 公钥 | 写进 `SignedInfo/CustomDatas` 且纳入被签载荷——只放 XML 里会被"换公钥+换签名"绕过 |
| 密钥 | `/www/backup/yyb_keys/ofd_sign.key`（0640 root:www、站点根之外）；首次部署用 root 跑 `php scripts/ofd_key_init.php` 生成（密钥已存在则不重建）；可用 `OFD_KEY_FILE` 覆盖 |
| 失败策略 | 签名失败则整份导出失败（不降级成无签名包） |

实现不依赖 openssl 扩展：`lib/sm3.php`（标准向量自检）、`lib/sm2.php`（bcmath，Jacobian 坐标）。正确性用双向交叉验证证明：空 ID 口径下 openssl CLI 验我们的签名 `Verified OK`、我们验 openssl CLI 的签名通过、篡改消息被拒。

实测（线上）：visit 42 导出 7645 字节包，`ofd_verify` 回 `verified:true`（覆盖 9 个文件）；改 `Doc_0/Pages/Page_0/Content.xml` 一个字节 → `verified:false` 且 `bad` 精确指到该文件；只换公钥不动内容 → 同样被拒。

### 关键实现约束
- **文字对象 ID 必须文档内唯一**：按页号分段编号（页号×1000+序号），避免跨页重复导致严格阅读器拒收。
- **换行必须先按行拆分再切宽**：`TextCode` 内的换行符在部分阅读器中不产生换行，整段塞进一个文字对象会挤压重叠。`ofd_wrap()` 先按 `\r\n|\r|\n` 分段，再按 `170mm/字号` 切分。
- **行距取 1.7 倍字号**：低于 1.5 倍相邻文字对象会互相压叠，高于 2 倍版面松散。
- **类型标识策略**：`DocType` 保持 `OFD` 以兼容既有阅读器，OFD-H 类型在 `DocInfo/CustomDatas` 中以 `CustomData Name="DocType">OFD-H` 声明，同时标注 `Standard=GB/T 48666-2026`。
- 坐标单位毫米，A4 版面 210×297、边距 20mm，超出页面自动分页。

### 验收对应
「可导出 OFD-H 版式文档」= 实测导出就诊 43：9 个包内文件、2 页、40 个文字对象，**0 个重复 ID、0 个越界对象、0 个含换行符的文字对象**，全部 XML 经 DOMDocument 解析合法；机读附件 17 字段齐全，`doc_type=OFD-H`、`standard=GB/T 48666-2026`、`content_hash` 完整。
版面目检（按包内真实坐标渲染两页）：标题与类型标识行、患者信息、主诉/现病史/体格检查/诊断/牙位/处方各段独立成行无重叠，第 2 页承接处方续行（6-10 条 + 共 7 剂）并输出签名区、哈希、免责声明。

### 已知边界
- **字体未嵌入**：`PublicRes` 引用系统字体 SimSun/SimHei，未做 TTF 字形子集嵌入。阅读器缺该字体时字形会回退，版面可能与预期有差异；完全自包含需后续嵌入字体子集。
- **国密签名未接**：标准要求 SM2/SM3 签名签章，当前仅在版式中留「国密签名：待接入」占位，文件本身未带签名；签名验证能力需后续补齐。
- **未做线性化与特殊压缩**：走普通 zip deflate，`OFD.xml` 作为首个条目写入（满足基本线性化要求），未做标准里的数据压缩组织优化。
- 未支持医学影像/音视频附件（标准允许整合，当前只带结构化 XML 附件）；牙位图与四诊以文字摘要进版式，未做图形化绘制。
- 未在国产 OFD 阅读器（数科/福昕）实测：服务器无 GUI，验证依据为包结构、XML 合法性、ID 唯一性、坐标越界检查与按真实坐标的本地渲染目检；阅读器实机验收待后续补。

---

## 账号管理（仅管理员）

上线前置项：此前新增账号只能手工写 SQL，密码还得自己算 bcrypt，实际运维不可用。本节为账号自助管理接口。

### 权限
三个接口统一走 `require_perm('user_manage')`。权限矩阵中仅 `admin`（`['*']`）持有该能力，其余角色调用返回 403「无权限：当前角色不能账号管理」。
`perm_labels()` 已登记 `user_manage => 账号管理`，报错文案与权限页展示一致。

### 接口
| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `user_list` | GET | — | `users[]`（id/username/real_name/role/active/created_at/last_login_at）+ `roles[]` + `builtin_admin` + `me` |
| `user_save` | POST | `id`(0=新建)、`username`、`real_name`、`role`、`active`、`password` | `{id, created}` |
| `user_reset_pw` | POST | `id`、`password` | `{id}` |

### 校验规则
- 用户名：`^[A-Za-z0-9_.-]{3,50}$`，唯一性以 `users.username` 唯一索引为准，重复即拒（「账号「xxx」已存在」）。
- 密码：BCRYPT，长度 ≥ 8；新建账号必须给初始密码，编辑时留空表示不改。
- 角色：仅 `admin/doctor/cashier/pharmacy/assistant` 五值，其余拒绝。
- **防锁死三校验**（把管理员锁在门外是账号管理最典型的翻车方式）：
  - 不能停用当前登录的账号（`id === me.uid && !active`）；
  - 不能把当前登录的管理员降级为其他角色；
  - 不能把最后一个启用中的管理员降级或停用（`SELECT COUNT(*) FROM users WHERE role='admin' AND active=1` ≤ 1 即拒）。
- 只停用不删除：`audit_logs` 记录的是账号 ID 与名称，删除会让历史操作失去归属对象；停用即可阻止登录。

### 审计留痕
`user_create` / `user_update` / `user_reset_pw` 三类 action，`target_type=user`，`target_id` 为账号 ID；`user_update` 带 `before/after`（username/role/active/real_name 四字段），summary 写明角色变更方向与是否重置密码。密码本身不入审计（只记「重置密码」事实）。

### 内置管理员例外
`config.php` 里的 `ADMIN_USER` 常量账号不写入 `users` 表，因此不出现在列表里，密码由配置文件控制——避免改库把自己锁在外面。页面已注明此点，防止运维误以为账号丢了。

### 前端（users.php）
admin-only 页面：账号表格（角色/状态着色 pill、当前登录标记）、新增/编辑弹窗、重置密码 prompt。其他角色访问只显示门禁提示不渲染表格。
移动端 ≤760px 转卡片布局（每行字段带标签、操作按钮固定在卡片底部）——若沿用横向滚动，「操作」列会被挤出 500px 视口，编辑入口看不见。
其余各页导航已按 `$_SESSION['role'] === 'admin'` 条件渲染「账号管理」入口，非管理员看不到该链接。

### 验收对应
- `user_list` 返回账号与五角色表；医生账号调用返回 403，同时 `patient_list` 正常（说明是按能力而非按页面封禁）。
- 新建 `dr_test2`（doctor）成功；重名、非法用户名、密码 <8、非法角色四种情况均被拒且文案明确。
- 新账号可登录（302 → index.php），`user_list` 被拒；重置密码后新密码可登录、旧密码返回 200 停在登录页。
- 防锁死三项实测均被拦：停用自己 / 降级自己 / 停用最后一个管理员。
- 审计落 5 条（3 条 `user_create`、1 条 `user_update`、1 条 `user_reset_pw`），summary 与 target_id 正确。
- 测试账号清理后 `users` 回归 2 条基线、`audit_logs` 回归 16 条。

### 已知边界
- 无删除接口：账号只能停用。确有录入错误时需手工 SQL 清理（当前测试账号即如此处理）。
- 无「强制下线」：停用账号只阻止后续登录，已登录会话在 cookie 有效期内仍可操作（会话里存的是角色快照）。
- 无密码复杂度策略（大小写/符号/字典）：只校验长度 ≥ 8。
- 无账号自助改密：普通角色无法自行改密码，需管理员重置。

---

## 会话复核（停用/降级即时生效）

账号管理页的「停用」「改角色」如果只影响下一次登录，等于没管住：被停用的人手上的 cookie 还在有效期内，照常开单、改病历；被降级的管理员也照常持管理员权限。所以 `need_login()` 之后统一走一次会话复核。

### 实现
`config.php`（不进仓库，模板见 `config.example.php`）：
```
need_login()  →  登录态存在则调用 session_revalidate()
session_revalidate():
  1. 会话用户名等于 ADMIN_USER 常量 → 内置管理员，跳过（不在 users 表，无从复核）
  2. 按 uid 查 users(id) → username/role/active
  3. 查无此账号 或 active=0 → 清空会话 + session_destroy
       API: HTTP 401 {"error":"账号已停用，请重新登录"}
       页面: 302 → login.php?off=1（登录页显示「账号已停用或已失效，请重新登录」）
  4. 复核通过 → 用库里的 role/username 覆盖会话（角色变更即时生效）
  5. 库异常（Throwable）→ 直接放行，不因数据库抖动把人挡在门外
```

### 代价与取舍
- 每请求一次 `users` 主键查询（`WHERE id=?`，走 PRIMARY）。页面请求频率低，代价可忽略；换取的是权限变更的即时性。
- 没有引入「会话版本号/失效时间戳」机制：那需要在 users 表加列并在每次改权限时递增，改动面更大。按 uid 回查是最小改动下能拿到同等效果的做法。
- 未做单点登录（同一账号多设备并发）：复核只保证「库里的状态是唯一事实来源」，不限制并发会话数。

### 验收对应
- 医生会话在线时，管理员把该账号停用：同一 cookie 调 API 立刻 `401 账号已停用，请重新登录`，开页面立刻 `302 → login.php?off=1`，登录页提示文案正确。
- 医生会话在线时，管理员把角色由 doctor 改成 cashier：同一 cookie 调 `charge_pay` 由「无权限：当前角色不能收款」变为通过权限（报业务错「收费单不存在」）。
- 内置管理员（admin 常量账号）不受复核影响，正常登录与操作。
- 恢复启用后重新登录，一切回到基线。

---

## 自助改密（我的账号）

普通角色此前改密码只能找管理员重置，实际运维中管理员经常不在场。`account.php` 提供自助改密。

### 接口
| act | 方法 | 入参 | 返回 |
| --- | --- | --- | --- |
| `user_change_pw` | POST | `current_password`、`new_password` | `{username}` |

### 校验规则
- **必须验证当前密码**：只凭会话就能改密码的话，会话被劫持（或别人电脑没退出）时可以直接换掉密码把原主挡在门外。
- 新密码 ≥ 8 位、不得与当前密码相同。
- 内置管理员调用直接拒绝并提示「内置管理员的密码由配置文件控制，请修改 config.php 的 ADMIN_PASS」——它不在 users 表，改库无效，不说清楚只会让人反复试。
- 审计 `user_chpwd`（`target_type=user`，`target_id=本人 uid`）。密码本身不入审计，只记「自助修改密码」这一事实。

### 页面
`account.php`：显示当前账号与角色，三个输入框（当前密码/新密码/确认），前端先做长度与一致性校验再提交。内置管理员访问时表单不渲染，只显示「密码由 config.php 控制」的说明。
各页导航已加「我的账号」入口（与「退出」并列），所有登录角色可见。

### 验收对应
- 当前密码错误 → 「当前密码不正确」；新密码 3 位 → 「新密码至少 8 位」；正常改密 → 新密码可登录（302 → index.php）、旧密码停在登录页（200）。
- 内置管理员调用 → 配置常量提示。
- 审计落 `user_chpwd` 记录。

### 已知边界
- 改密不会踢掉其他设备上的既有会话（会话里存的是角色快照，不存密码）。要强制全端下线，得配合停用/重新启用或后续补会话版本号机制。
- 没有密码找回（邮件/短信）：忘了只能找管理员重置。
- 没有密码复杂度策略（大小写/符号/字典），只校验长度 ≥ 8。

---

## 数据导出中心

此前只有业绩报表能导 CSV，就诊/患者/处方/收费/审计都没有出口——数据进得来出不去，换系统、报数、年度归档只能手抄。本节补齐五类导出。

### 接口
| act | 权限 | 入参 | 返回 |
| --- | --- | --- | --- |
| `export_visits` | `export_data` | `from`/`to`（可留空） | CSV 附件 |
| `export_rx_items` | `export_data` | 同上 | CSV 附件 |
| `export_patients` | `export_data` | — | CSV 附件（全量未删除患者） |
| `export_charge` | `export_data` | `from`/`to` | CSV 附件 |
| `export_audit` | `audit_view` | `from`/`to` | CSV 附件 |

### 权限设计
新增能力 `export_data`，授予 doctor/cashier/pharmacy/assistant（admin 走 `*`）。审计日志单独按 `audit_view` 判定——前台没有审计查看权，导出页上那张卡片会置灰。
**矩阵不再写在 api.php 里**：抽到 `lib/perm.php`（`perm_matrix()`/`perm_labels()`/`current_user()`/`can()`），api.php 与页面共用同一份。原先页面要按能力渲染按钮只能复制矩阵，两处必然漂移；`require_perm()` 仍在 api.php（它依赖 `fail()`）。

### CSV 口径
- UTF-8 BOM + CRLF、逐格加引号、内部引号双写：双击用 Excel 打开不乱码、不串列。
- 一次性拼好整串再输出，并给 `Content-Length`，浏览器能显示进度而不是未知大小。
- 不落服务器磁盘：每次请求即时生成直接下发，不占空间、不产生堆积文件。
- 文件名带区间（如 `visits_2026-11-01_2026-11-30.csv`），全量导出为 `visits_all_all.csv`。

### 字段
- 就诊明细 18 列：就诊号/挂号时间/患者ID/姓名/性别/年龄/电话/建档号/接诊医生/就诊类型/状态/挂号费/中药费/治疗费/西药费/合计/支付状态/诊断（诊断取自 `opd_records`，经 `strip_ai_note()` 去掉正文里的 AI 标注行）。
- 处方逐味 14 列：处方ID/就诊号/患者ID/姓名/开方时间/处方类型/剂数/处方金额/药味/炮制/数量/单位/单价/备注。**空药名照原样输出一行，不跳过**——导出是审计底稿，行数必须与库里逐味条目一一对应；跳过空行会让「处方有几味」对不上账。
- 患者档案 18 列：建档号/姓名/性别/年龄/出生日期/电话/身份证/地址/过敏史/既往史/家族史/标签/会员等级/初诊/末诊/建档时间/拼音简拼（`is_deleted=0`）。
- 收费流水 14 列：单号/就诊号/患者/应收/实收/找零/状态/支付方式/操作员/支付时间/退款时间/退款原因/开单时间。
- 审计日志 10 列：时间/操作人/角色/动作/对象类型/对象ID/就诊号/患者ID/摘要/IP。

### 验收对应
- 就诊明细：区间 2026-11-01~11-30 导出，CSV 解析得 **205 条数据行，与库内同区间计数 205 完全一致**（`wc -l` 显示 218 行是因为 7 条诊断文本含换行——引号包裹正确，CSV 解析器按 205 条读出）。
- 处方逐味：**91 条数据行，与库内 `SUM(JSON_LENGTH(items))` = 91 一致**；1 条空药名行保留。
- 患者档案 392 条 = 库内未删除患者数；收费流水 1 条；审计日志 18 条 = 库内条数。
- 权限：未登录 → 401；前台可导就诊但导审计返回 403「无权限：当前角色不能审计查看」，导出页上审计卡片置灰（1 张置灰）；收费员导出页 0 张置灰。
- 回归：抽走矩阵后原有判定未变——医生调 `charge_pay` 仍 403、调 `user_list` 仍 403、`report_export` 正常；收费员 `report_export` 正常；管理员 `user_list` 正常。

### 已知边界
- **导出已改流式**（2026-11-30）：原「全量取回 + 内存拼串」在 10 万行口径下会撞 128M 上限直接 fatal，现已逐行输出 + 无缓冲查询，详见「导出改流式」章节。
- 患者档案不做脱敏：身份证明文导出（导出用途本身明确，且受 `export_data` 权限约束）。
- 单表导出，不做多表关联打包（没有 xlsx 多 sheet）；需要多表合并只能分次下载后在 Excel 里拼。
- 无导出审计留痕：下载行为本身不写 `audit_logs`（避免高频下载把审计表刷满），如需追溯得另加。

---

## 打印件中的牙位图（FDI）

此前牙位图只存在于接诊页表单与 OFD-H 的文字摘要里，A4 病历打印件上完全看不到——牙科患者拿走的纸质病历缺了最关键的图形记录。本节把它补进 `print_opd`。

### 版式
`病历` 段之后、处方段之前插入「牙位记录（FDI）」表格：四行按口腔记录习惯排列（右上 18→11、左上 21→28、右下 48→41、左下 31→38），每格印牙位号，已记录状态的牙位在号下叠印标记字（龋/缺/补/冠/根管/拔/松动/阻生），未记录的只印牙位号——一眼能区分「这颗没查」与「这颗正常」。表尾给标记对照与「共记录 N 颗牙位」。

### 关键取舍
- **用字符标记而非颜色**：诊室实际打印多为黑白激光，靠颜色区分状态印出来全变灰，字符标记才能落地。
- **不做 8→1 的数字表头**：右半侧牙位号从 8 递减到 1、左半侧从 1 递增到 8，一条固定表头必然对其中一侧是错的（21 是中切牙却会被读成第 8 位）。牙位号自带位置信息，表头只留跨列说明「牙位（FDI 编号）」。
- **空数据不出空表**：`dental_chart` 为 NULL 或 `teeth` 为空时整段不渲染，避免打印件上出现一张空表格。
- 状态字取自接诊页同一套枚举（caries/missing/filled/crown/rct/extracted/mobile/impacted），不做二次映射，避免两处口径漂移。

### 验收对应
- 就诊 43 临时写入 7 个牙位（17 龋 / 11 补 / 26 冠 / 47 缺 / 46 根管 / 31 松动 / 38 阻生），`print_opd` 渲染后逐格核对：标记落在对应牙位格内、无重叠、四象限完整、表尾计数「共记录 7 颗牙位」正确。
- 就诊 42（无牙位数据）渲染：牙位区块 0 处出现，版面与改动前一致。
- 验后把就诊 43 的 `dental_chart` 复位为 NULL，`opd_records` 回归 2704 行、含牙位记录 0 行。

### 已知边界
- 只覆盖恒牙 32 颗；乳牙（51-85）未建模，儿童牙科打印件上不会出现乳牙牙位。
- 每颗牙只记一个主状态（接诊页同样限制），无法同时表达「已充填且根管治疗后」这类复合情况。
- 图形是表格化牙位格，不是牙弓曲线图；牙位排列按象限分组，未按真实牙弓弧度绘制。
- 打印件只呈现，不回写：纸质件上的手写修改不会回流数据库。

## 患者历史面板（接诊页右栏 tab）

接诊页右栏「患者历史」tab 此前是死页：`#ptHist` 里写死一句「（先选择患者）」，选中患者后从不填充，`patient_visits` 接口只被用来算角标数字，面板本身没有任何数据来源。

### 实现
`reception.php` 新增 `HIST`（`{pid, rows}`）、`renderPtHist()`、`loadPtHist()`，并与角标 `tabHistN` 共用同一次 `patient_visits&patient_id=` 请求——面板内容与角标计数必须同源，否则会出现「角标写 3 条、面板列 2 条」这类对不上账的情况。

面板每条渲染就诊时间（`registered_at` 前 16 位）、状态（`VISIT_ST`：待诊/就诊中/已诊）、诊断或主诉摘要；当前正在接诊的那条加「本次」绿标与浅绿底色。点击任一条调 `openVisit(vid)` 切到那次病历。接入点：`rTab()`（切到 hist 时拉数据）、`openVisit()`（切换后同步刷新面板与角标）、`finishVisit()`（就诊结束后状态变化需反映）、`delPatient()`（患者删除后回落空态）。

### 空态与边界
- 未选患者：`（先选择患者）`，`HIST` 复位为 `{pid:0, rows:null}`，避免残留上一位患者的历史。
- 有患者但无就诊记录：`该患者暂无就诊记录。`，角标归 0。
- 接口失败：按空列表处理并渲染，不把异常抛到 UI；面板不阻塞接诊主流程。

### 验收对应
用无头浏览器把真实接口 JSON 灌成桩，跑三个场景：
- 选就诊 43（患者 42 林燕华）后点历史 tab：面板渲染 3 条（2026-11-22 09:42 已诊、2026-11-13 09:14 已诊·脾虚营亏证、2026-11-13 16:54 就诊中·情绪抑郁…），当前那条带「本次」绿标与 `#f0faf5` 高亮，角标 3 与面板一致。
- 点第一条（6493）切换：`CUR.visit` 变为 6493，面板仍渲染 3 条，「本次」标记跟随到 6493，原 43 不再带标记。
- 空态 / 零记录态 / 切走再切回：分别得「（先选择患者）」「该患者暂无就诊记录。」、切回后 3 条且标记正确，无脏状态残留。

### 已知边界
- 面板只读：不能在历史列表里直接改病历，切换后仍需在中间栏编辑保存。
- 列表不分页，取 `patient_visits` 默认条数；复诊极多的患者（数百次）会一次全渲染，未做虚拟滚动。
- 就诊状态文案是固定三态映射，库内出现新状态值会原样显示英文枚举值。

## 移动端视图互斥（队列 / 接诊 / AI·历史）

`@media (max-width:900px)` 原本只写了「切到 queue 显示左栏、切到 dx 显示右栏」，`.col.mid` 却始终 `display:block`。结果是手机切到「AI/历史」后，整页接诊表单仍占满上方，右栏（智能诊断 / 患者历史 / 录音档案）被顶到页面最底部——患者历史在手机上等于够不着，不是样式问题而是功能不可达。

### 修正
补 `body[data-view="queue"] .col.mid { display:none }` 与 `body[data-view="dx"] .col.mid { display:none }`，让三个视图真正互斥：queue→仅左栏、mid→仅中栏、dx→仅右栏。

### 验收对应
500×900 视口读计算样式：queue 视图 `left=block / mid=none / right=none` 且队列条目 2 条正常渲染；mid 视图 `mid=block / right=none`；dx 视图 `right=block / mid=none`，患者历史面板顶距 256px、高 197px，首屏内直接可见并列出 3 条记录。桌面（1400×900）不受影响，媒体查询未命中。

## AI 结果缓存与命中率对照

缓存本身早就有了（同参数 15 分钟内复用，避免医生重复点「重新生成」时又跑一遍慢模型），但它一直是个黑盒：没人知道省了多少次调用、哪类生成在反复烧钱、缓存里是否躺着一堆再也不会被复用的条目。本节把命中率摆出来做对照，同时修掉实现上的三个隐患。

### 实现位置变更（关键）
`ai_cache_get`/`ai_cache_set` 原先只写在线上 `config.php`（被 gitignore），而仓库里的 `config.example.php` **根本没有这两个函数**——照 example 部署一套新环境，`ai_dx` 第一次调用就是 `Call to undefined function`，AI 整条链路 500。实现已移到 `lib/aicache.php`（进版本库），`config.php` 与 `config.example.php` 只留 `require`。

### 口径修正
- **`_cached` 只在真命中时出现**：原先 `ai_cache_set` 就写死 `$data['_cached']=true`，首次生成（确实跑了 LLM）也被标成 cached，客户端无法区分「新生成」与「复用」。现在 `ai_cache_get` 命中才加该标记，`ai_cache_set` 落盘前摘掉运行时字段。
- **命中附 `_cache_age`（秒）**：医生能看出这条结论是几分钟前的，避免把十分钟前的辨证当成刚生成的。
- **每次 get 记一次 hit 或 miss**：miss 次数即真实 LLM 调用次数，命中率 = hit/(hit+miss)，不再靠猜。
- 落盘改为临时文件 + `rename` 原子替换，并发读不会读到半截 JSON；统计文件用 `flock` 串行化读改写，避免并发接诊时互相覆盖计数。

### 接口
- `ai_cache_stats&days=N`（`report_view`，N 限 1-14，统计文件本身只留 14 天）：返回 hit/miss/命中率、按业务动作（aidx/trt/org）与按日的分布、缓存条目数、已过期条目数、最老条目年龄、TTL、目录可写性。
- `ai_cache_purge`（仅 admin，`can('*')`）：删条目、保留统计计数、写审计 `ai_cache_purge`。
- 页面：`report.php` 底部「AI 生成与缓存命中率」卡片，四个指标（命中率/缓存复用/实际生成/缓存条目与过期）+ 按动作明细表 + 管理员可见的「清理缓存」按钮。

### 验收对应
- 首次生成（中医辨证，就诊 43）：响应无 `_cached`，4 条鉴别诊断；再发同参数请求：`_cached=true`、`_cache_age=9`，秒回，统计 hit=1/miss=1、命中率 50%、entries=1。
- 换参数（西医模式）两次：miss 与 hit 各 +1，统计升至 hit=2/miss=3、命中率 40%、entries=1。
- TTL 失效：把缓存文件 mtime 改到 16 分钟前，再调同参数 → 判为 miss、条目被删、重新生成写入新条目，`stale_entries` 归 0。
- 权限：医生可读统计（`report_view`），`ai_cache_purge` 被拒（`无权限：仅管理员可清理缓存`，400）；未登录 401；管理员清理返回 `purged=1`、entries 归 0，审计落 `ai_cache_purge`（id 39，summary「清理 AI 结果缓存 1 条」）。
- 页面：管理员页有「清理缓存」按钮、医生页无（按钮元素 0 处），两种角色卡片数据一致；桌面与 500px 窄屏渲染无溢出、按钮未遮挡内容。

### 已知边界
- 缓存键是输入内容的 md5，**改一个字就是另一条缓存**：同一位患者病历被反复微调时命中率会偏低，属预期而非缺陷。
- TTL 固定 900 秒，不做「内容变更即失效」；医生改了主诉又改回去，仍可能吃到旧结论（`_cache_age` 用于提示）。
- 统计是文件计数，不是数据库表：多台机器各自一份，跨机汇总需另做；单机重装/清临时目录会丢统计。
- 缓存放在 `sys_get_temp_dir()`，系统清理临时目录时会整批消失（只影响命中率，不影响正确性）。
- 命中率只反映「重复生成被省下」，不代表 AI 结论质量；质量口径仍看医生是否采纳。

## 会话版本号（改密/重置/强制下线即时踢掉其他设备）

上一轮做了「会话复核」，账号被停用或降级能即时生效；但**改密码不会踢人**——别人手里拿着旧 cookie 的会话照样能一直用到自己过期，等于密码改了没生效。本节补上这条缺口。

### 数据与口径
- `users.session_ver`（`sql/migrate_session_ver.sql`，幂等迁移）：登录时把库里的值写进会话 `$_SESSION['sver']`；每次会话复核比对，不一致即判该会话过期。
- 递增时机：自助改密、管理员重置密码、强制下线。三者都意味着「登录态要重来」。
- **操作者自己的会话要保住**：改密/重置/踢自己之后立刻把新的 `session_ver` 写回本会话，否则操作完自己也被踢出去，等于自己给自己找麻烦。
- 内置管理员（`ADMIN_USER`，不在 `users` 表）恒为 0，不受影响——改库不该把兜底账号锁死。

### 被踢的原因必须说清楚
会话被销毁后，下一次请求的会话是空的，`need_login()` 会在进入复核前就跳登录页，`off` 参数根本带不上——用户只看到「请登录」，会以为是自己掉线。所以复核在销毁前落一个一次性 cookie `yyb_off`（120 秒，HttpOnly/SameSite=Lax），登录页读完即清：`1`=账号停用或已失效，`2`=账号密码已变更。

### 接口
- `user_kick`（`user_manage`，仅管理员）：递增目标账号 `session_ver`，不改密码也能收回登录态；写审计 `user_kick`。
- 账号管理页每行新增「强制下线」（红字，桌面表格与手机卡片都在操作行内）。

### 验收对应
- 同一医生两份会话（d1/d2）：d1 自助改密后自己仍可用，d2 调接口得 `401 账号密码已变更，请重新登录`、开页面 302；登录页带 cookie 显示该文案，读完 cookie 即清。
- 管理员重置该账号密码：旧会话同样被踢；重置后新密码登录正常，**不会被连环踢**（登录即同步 sver=3）。
- 管理员强制下线：`{"id":3,"ok":true}`，旧会话 302 + `Set-Cookie: yyb_off=2; Max-Age=120`，登录页显示密码变更文案；审计落 `user_kick`（id 42）。
- 停用路径回归：停用收费员后开页面得 `302 login.php?off=1` 与 `yyb_off=1`，登录页显示停用文案；恢复启用后正常。
- 内置管理员全程不受影响（`user_list` 正常）。
- 页面：桌面与 500px 窄屏操作行均为「编辑/重置密码/强制下线」三项，未溢出。

### 已知边界
- 会话版本号是「一刀切作废」，不区分设备：改密会把所有其他设备（包括平板、前台机）一起踢掉，需要各自重新登录。
- 递增计数没有上限，也不做清理；长期运营后 `session_ver` 只是个大整数，不影响判断（只做等值比对）。
- 旧会话（本机制上线前签发的 cookie）没有 `sver` 字段，按 0 处理；若该账号 `session_ver` 已 >0，这些旧会话会在下次请求时被要求重新登录一次。
- 不记录「哪台设备被踢」，审计只记操作者与目标账号。

## 导出改流式（十万级不再撞内存上限）

导出原先的实现是「`fetchAll()` 全量取回 → 逐行拼成一个字符串 → 一次性 echo」，等于同时扛**结果集数组**与**等长拼串缓冲**两份内存。当前量级（数千就诊）看不出来，但数据量上去就会撞生产 `memory_limit`（128M）直接 500——导出是「全库归档」场景，正好是最容易长大的一条链路。

### 改造
- 五个导出（就诊/处方逐味/患者/收费/审计）全部改为：`csv_stream_start()` 发头 → `while ($r = $st->fetch())` 逐行 `csv_stream_row()` 输出 → `csv_stream_end()`。内存占用只与单行大小有关。
- 配合 `export_unbuffered()`（`PDO::MYSQL_ATTR_USE_BUFFERED_QUERY=false`）：PDO 默认把整个结果集拉到客户端内存，无缓冲后由 MySQL 侧逐行送。**注意无缓冲期间同一连接不能再跑别的查询**，所以循环里要用的映射（如医生名 `doctor_names()`）必须提前取好——代码里已按此顺序排列。
- 关掉所有缓冲层（`ob_end_clean()` + `zlib.output_compression=0`）并发 `X-Accel-Buffering: no`：否则 fpm/nginx 的压缩与缓冲会把「流式」变回「攒完再发」，流式就白做了。响应因此**不带 `Content-Length`**（客户端无从预知大小，这本身就是流式的可验证特征）。
- 转义口径抽成单点 `csv_cell_line()`，新旧两条通道共用；报表导出（行数很少）也改为走 `csv_send()`，不再自己写第二份转义——两处转义必然漂移，改一处漏一处就出脏 CSV。

### 验收对应
- **逐字节一致**：改造前后各导出一次全量，五个文件 `cmp` 全部 IDENTICAL（就诊 3256 行/598634 字节、处方逐味 92 行、患者 394 行、收费 2 行、审计 25 行），报表导出 291 字节同样 IDENTICAL。行数口径用 csv 解析器核，不用 `wc -l`（字段内换行会骗数）。
- **区间导出仍可用**：`from=2026-11-20&to=2026-11-22` 得 55 行，首末时间落在区间内。
- **流式特征**：响应头无 `Content-Length`；实测 TTFB 0.505s / 总时长 12.2s——客户端在服务端还没算完时就开始收数据，全量缓冲的实现 TTFB 会≈总时长。
- **内存对照（CLI 探针，生产 128M 上限）**：真实 3255 行，新实现峰值 2.0MB、旧实现 8.0MB；造 10 万行临时表后，新实现 100905 行 / 8.0MB / 0.44s 通过，旧实现 `Allowed memory size of 134217728 bytes exhausted` 直接 fatal。
- 权限未变：五个导出仍分别走 `export_data` / `audit_view`；未登录 401。

### 已知边界
- 无缓冲查询期间同一连接不能执行其它语句：后续若在导出循环里加「查药名/查患者备注」之类的补充查询，必须改成循环前批量取，否则会报 `Cannot execute queries while other unbuffered queries are active`。
- 客户端断线（用户取消下载）时 PHP 要到下次 `flush()` 才察觉，期间仍会继续跑查询；未做 `connection_aborted()` 提前退出。
- 未做分卷/断点续传：十万级单文件几十 MB，浏览器一次下载完；再大（百万级）需要按区间切片导出。
- 流式导出不带 `Content-Length`，部分老客户端（少数下载器）无法显示进度百分比。
- 导出行为本身仍不写审计（谁在什么时候导了什么，库里没有记录），见「数据导出中心」的已知边界。

## 客户自动分析与随访（客户维护闭环）

此前客户维度只有两个静态视图：`analytics.php` 的「沉睡患者列表」与 `report.php` 的「初诊后复诊周期分布」。两者都是**看**，没有**做**——没有任务、没有触达动作、没有记录、没有闭环，客户维护全靠医生记忆。这一节补的是从「谁该维护」到「今天打哪个电话」的完整链路。

### 分层口径（唯一来源 `lib/followup.php`）

六层全部由聚合 SQL 直接算出，不把患者明细拉到 PHP 里循环（患者上万时后者会拖垮请求）。每层的判定依据：

| 分层 | 判定 | 为什么单独分 |
|---|---|---|
| `lost` 已流失 | ≥180 天未就诊 | 行业经验阈值，唤醒成本最高 |
| `risk` 流失预警 | 90-179 天未就诊 | 仍在窗口内，投入产出比最高 |
| `due` 复诊到期 | 按个人历史复诊间隔推算应复诊日已过 | 最容易挽回——他本来就是要来的 |
| `chronic` 慢病失访 | 慢病标签 **或** 历史诊断命中慢病病种，且 ≥30 天未复诊 | 漏诊风险最高 |
| `no_return` 首诊未复购 | 仅 1 次就诊且已 30-179 天 | 首诊满意度或疗效存疑 |
| `vip_lost` 高价值流失 | 累计消费 ≥ 全院患者均值 2 倍且 ≥90 天未就诊 | 丢一个顶十个 |

`due` 层的复诊周期算法：`(末次就诊 - 首次就诊) / (就诊次数 - 1)`，即该患者的个人平均复诊间隔。只对 ≥2 次就诊、周期 ≥3 天的患者判定——同一天多次挂号会把周期算成 0，不加这道闸就会把当天来的人全标成「到期」。

`chronic` 层必须双通道：**只靠标签会得到 0 人的空层**（线上实测就是 0，因为标签要人工打，实际没人打）。加诊断关键词通道（`opd_records.diagnosis REGEXP '高血压|糖尿病|…'`）后该层才有真实人数。这条是「自动分析」与「人工标注」的分界——只靠标签就不叫自动。

### 任务与闭环

- `followup_tasks` 用 `open_key`（`患者id-分层`）唯一索引做幂等去重：写入时置键，关闭时置 NULL（唯一索引对 NULL 不生效，所以已关闭任务不阻塞后续再次生成）。重复点「生成」只会 `ON DUPLICATE KEY UPDATE updated_at`，不会堆出重复任务。
- `followup_logs` 逐条留痕：方式（电话/微信/短信/到店/其他）、结果（已联系/未接/空号/已预约/已到诊/拒绝/其他）、备注、约定日期、操作人。
- 到诊自动闭环：`visit_start` 新建就诊时调 `fu_close_on_arrive()`，把该患者所有未关闭任务置 `arrived` 并写一条 `auto=1` 的「到店→已到诊」记录。闭环失败不影响接诊（try/catch）。
- 状态推进由触达结果决定：已到诊/拒绝/空号 → 闭环；已预约 → `booked`；其余 → `contacted`，并把应随访日推到约定日期，避免明天又出现在「逾期」里。

### 接口

| act | 权限 | 说明 |
|---|---|---|
| `followup_stats` | `followup_view` | KPI：未关闭/逾期/近 7 日触达/到诊转化率/触达覆盖率 |
| `followup_layers` | `followup_view` | 六层人数 + 示例名单 |
| `followup_rows` | `followup_view` | 单层名单分页，并标注每行是否已有未关闭任务 |
| `followup_list` | `followup_view` | 任务列表（状态/分层/关键词筛选） |
| `followup_patient` | `followup_view` | 某患者的任务与触达历史 |
| `followup_scan` | `followup_edit` | 按层生成任务（幂等），写审计 `followup_scan` |
| `followup_log` | `followup_edit` | 记录触达，写审计 `followup_log` |
| `followup_close` | `followup_edit` | 关闭任务（closed/lost/arrived），写审计 `followup_close` |

权限矩阵（`lib/perm.php`）：`followup_view` 给 doctor/cashier/assistant；`followup_edit` 给 doctor/assistant。收费员只能看、不能生成——随访是医生与医助的活。

### 验收对应
- 分层实测（线上真实数据）：已流失 202、流失预警 76、复诊到期 118、慢病失访 3（加诊断通道前为 0）、首诊未复购 36、高价值流失 27。
- 幂等：首次生成 462 条（created=462/skipped=0）；立刻再点一次 created=0/skipped=462，无一重复。
- 状态机：`已联系` → `contacted`（不闭环，open 不变）；`已到诊` → `arrived` 且 `closed=true`（open 462→461）；已关闭任务再记录被拒（400「该任务已关闭，不能再记录触达」）。
- 到诊闭环：对患者 51 调 `visit_start` 后，其未关闭任务 open=0、arrived=1，并写入 `method=到店 / result=已到诊 / auto=1` 的自动记录。
- 权限边界：医生可看可生成；收费员可看，生成被拒 403「无权限：当前角色不能随访任务生成与触达记录」；未登录 401。
- 页面渲染：管理员与医生可见「一键生成全部任务」，收费员 `CAN_EDIT=false` 且按钮元素 0 处。

### 已知边界
- 分层只按就诊记录与诊断算，不看消费频次、来源渠道、疗效反馈；`vip_lost` 的「高价值」是消费均值倍数，不区分毛利。
- 触达只做「记录」，不发消息：没有短信/微信模板的实际发送，电话与微信都要人工去打，系统只负责记住结果。
- 一个患者可同时落在多层（如 `risk` 与 `due` 与 `vip_lost`），会生成多条任务；页面上按任务逐条处理，不做「一人一单」合并。
- `open_key` 由 PHP 维护，不走数据库生成列：绕过接口直接改库（如手工 UPDATE status）可能留下脏 open_key。
- 闭环只挂在 `visit_start` 新建就诊这条路径；直接改库插入 visits、或走 HIS 导入的到诊不会自动闭环。
- 分层 SQL 每次请求实时算，不做物化表；患者数上万后单次 `followup_layers` 会变慢，届时应改为定时预计算落表。

## 代煎与快递（2026-11-30）

饮片处方收款后进入代煎流水线：浸泡 → 煎制 → 包装 → 待取/待发 → 发货 → 完成，全程留痕并支持快递登记。
状态机、代煎费、发货校验的唯一来源是 `lib/decoction.php`，接口与页面只引用不另写。

### 状态链与规则
| 状态 | 中文 | 允许的下一步 |
|---|---|---|
| `pending` | 待煎 | `soaking`、`cancelled` |
| `soaking` | 浸泡 | `decocting`、`cancelled` |
| `decocting` | 煎制 | `packing`、`cancelled` |
| `packing` | 包装 | `ready`、`cancelled` |
| `ready` | 待取/待发 | `shipped`、`done`、`cancelled` |
| `shipped` | 已发货 | `done` |
| `done` / `cancelled` | 已完成 / 已作废 | 终态，不可再流转 |

- 不允许跳级：跳级会让留痕断链，客户问「煎到哪一步」时答不上；非法流转返回 400 并列出下一步可选值。
- 快递单（`express_required=1`）到 `shipped` 必须填快递公司、单号、收件人、电话、地址，缺一项即拒——包裹发出去追不回来。
- `shipped` 之后不能作废（先确认客户收到改为 `done`）；任意非终态可作废，作废必须填原因。
- 一次就诊只能有一张生效代煎单（`uk_visit` 唯一键）；作废后重开沿用原单号（复活原记录，状态回待煎）。

### 接口
| act | 权限 | 说明 |
|---|---|---|
| `decoction_candidates` | `decoction_view` | 可开单的就诊（已收款 + 有饮片处方 + 无生效代煎单），含付数建议与代煎单价 |
| `decoction_stats` | `decoction_view` | KPI：待煎/煎制中/待取待发/已发货/今日完成/今日代煎费 |
| `decoction_list` | `decoction_view` | 流水列表（状态/快递/关键词筛选） |
| `decoction_get` | `decoction_view` | 单张详情 + 饮片明细 + 流转留痕 + 可选下一步 |
| `decoction_print` | `decoction_view` | 打印数据（药房联 + 客户联） |
| `decoction_save` | `decoction_edit` | 开代煎单（未收款拒；重复开单 409），写审计 `decoction_save` |
| `decoction_update` | `decoction_edit` | 改付数/煎法/费用，仅待煎与浸泡阶段可改，写审计 |
| `decoction_set_status` | `decoction_edit` | 状态流转（含发货校验），写审计 `decoction_status` |
| `decoction_cancel` | `decoction_edit` | 作废（需原因），写审计 `decoction_cancel` |

权限矩阵：`decoction_view` 给 doctor/cashier/pharmacy/assistant；`decoction_edit` 给 cashier/pharmacy。医生只读——煎药与发货是药房和收费台的活。

### 验收对应（线上实测）
- 开单：付数 7 × 单价 3.00 = 21.00 元，`fee` 与单价×付数一致；未收款就诊被拒「未收款，不能开代煎单」；同一就诊重复开单 409。
- 跳级：待煎 → 煎制 被拒，返回「下一步只能是：浸泡、已作废」。
- 全链：待煎→浸泡→煎制→包装→待取/待发→已发货→已完成，7 条留痕（含操作人、前后状态、备注）与 7 条审计一一对应。
- 发货校验：待取/待发 → 已发货 缺快递公司被拒；补齐后通过，`express_co/express_no/receiver/address` 落库。
- 终态保护：已发货作废被拒「已发货需先确认客户已收到」；已完成无可用下一步。
- 作废重开：作废（原因入库）后重开沿用原单号、状态回待煎、作废原因清空、旧快递信息清空。
- 权限：医生读 200、写 403；匿名读 401。

### 已知边界
- 代煎费是「付数 × 单价」的一口价，不含加急加价、贴数分装、快递费；需要时手工改 `fee`（页面允许覆盖）。
- 快递只登记单号，不调物流接口查轨迹；客户问「到哪了」仍需人工查单号。
- 打印为浏览器打印（`window.print`），不生成 PDF/OFD 文件；两联同页，需按纸张自行裁切。
- 饮片明细直接读处方 JSON 快照，处方后续修改不会回写已开的代煎单（煎药以开单时处方为准）。
- 代煎单不做收费联动：代煎费目前只记录在代煎单上，未并入 `charge_orders` 明细（后续接入收费时需补一条计费项）。

## 会员储值/积分/卡项（2026-11-30）

储值余额、积分、卡项是诊所「锁客」的现金流工具，也是最容易算错账的地方：一笔钱进来、一笔钱出去，
余额必须能和流水逐笔对上。本模块把口径全部收到 `lib/member.php`，接口与页面只引用不另写；
每笔变动都锁行 + 写账本（含变动后余额/积分），任何时点都能复算，不靠「相信界面」。

### 规则与口径
- 一人一卡（`uk_patient`），卡号 `M` + 6 位患者号，全局唯一（`uk_cardno`）。
- 等级按**累计充值**自动升，只升不降：0 普通 / 1000 银卡 / 5000 金卡 / 20000 钻石。
  充值后按累计值重算等级，退卡不降级——降级会让客户觉得「钱还在，身份没了」。
- 积分比例 `member_points_rate`（默认 1 分/元）、积分折现 `member_points_value`（默认 100 分 = 1 元）均可在 `appt_settings` 调。
- 消费先扣余额；余额不足直接拒（不产生负余额、不允许欠款）。
- 积分兑换按 `points_value` 折算成余额入账，积分扣减与余额增加在同一事务内。
- 手工调整必须填原因，调整后余额/积分不得为负；空调整（金额与积分都没变）直接拒，避免刷出无意义流水。
- 冻结/注销：冻结后一切余额变动被拒；注销要求余额为 0（先退完钱再销卡）。
- 卡项：购买生成订单（含有效期、总次数），核销逐次留痕；次数用尽置 `used`，过期置 `expired` 并拒核销。

### 接口
| act | 权限 | 说明 |
|---|---|---|
| `member_stats` | `member_view` | KPI：卡数/余额合计/积分合计/今日充值/今日储值消费/生效卡项 |
| `member_search` | `member_view` | 按姓名/电话/卡号搜索；空关键词返回全部患者（有卡排前，未开卡也能直接开） |
| `member_get` | `member_view` | 会员详情：卡信息 + 患者档案 + 卡项订单 + 流水 |
| `member_pkg_list` | `member_view` | 可用卡项定义 |
| `member_open` | `member_edit` | 开卡（幂等：已开卡返回原卡），写审计 `member_open` |
| `member_recharge` | `member_edit` | 充值（事务+锁行+累计充值+自动升级），写审计 `member_recharge` |
| `member_consume` | `member_edit` | 储值消费（返积分），写审计 `member_consume` |
| `member_redeem` | `member_edit` | 积分兑换成余额，写审计 `member_redeem` |
| `member_adjust` | `member_edit` | 手工调整（必填原因），写审计 `member_adjust` |
| `member_status` | `member_edit` | 冻结/解冻/注销，写审计 `member_status` |
| `member_pkg_buy` | `member_edit` | 购买卡项，写审计 `member_pkg_buy` |
| `member_pkg_use` | `member_edit` | 卡项核销，写审计 `member_pkg_use` |
| `member_trend` | `member_view` | 按月趋势：`months`(1-36，默认 12) → `{months:[{month,recharge,consume,recharge_cnt,consume_cnt,net_out}],sum_recharge,sum_consume,ratio}`；骨架按月补齐，缺月补 0 |
| `member_dormant` | `member_view` | 沉睡名单：`days`(默认 90) `limit`(默认 200) → `{rows:[{card_no,balance,pkg_left,pkg_value,last_consume,days_gap,reason}],cnt,balance,all_balance,pkg_times,pkg_value,share,days}`；`days_gap=null` 表示从未消费，`reason` 为 `balance`/`pkg`/`both` |
| `member_pkg_exposure` | `member_view` | 卡项未核销负债：`soon_days`(1-180，默认 30) → `{orders,patients,times,value,expiring,expiring_times,expired_times,expired_value,soon_days,swept,list}`；`swept` 为本次惰性流转的过期卡项张数；`list` 为 30 天内到期的逐条明细 |

权限矩阵：`member_view` 给 doctor/cashier/pharmacy/assistant；`member_edit` 只给 cashier。
钱的事只在收费台动，医生和药房看得见但不能改。

### 验收对应（线上实测）
- 开卡：`M000042` 生成，重复开卡返回原卡不报错。
- 自动升级：充 500 → normal；再充 600（累计 1100）→ **silver**。
- 消费返积分：消费 120 → 余额 980、积分 120，与 `points_rate` 一致。
- 超支拒绝：消费 9999 → 400「余额不足：当前 980.00 元，本次需 9,999.00 元」。
- 积分兑换：兑换 100 分 → 余额 981、积分 20（100 分抵 1 元）。
- 卡项：购买 880 元 10 次卡 → `valid_until 2027-11-30`；核销 1 次 → `times_used=1`。
- 空调整拒绝：金额与积分都没变 → 400。
- 调整冲正：-5 → 余额 96.00，流水记 `balance_after`。
- 冻结：冻结后充值被拒；解冻恢复；带余额注销 → 400「注销前需先退完余额（当前 96.00 元）」。
- **账本复算**：`card_bal 96.00 = log_sum 96.00`、`card_pts 20 = log_pts 20`，10 条流水（open/recharge×2/consume×2/points_earn/points_redeem/adjust/freeze/unfreeze）逐笔可复算。
- 权限：医生读 200、写 403；匿名 401；会员页收费员/医生均 200。
- 审计：10 条记录齐全，动作名与流水一一对应。

### 已知边界
- 储值消费不写 `charge_orders`：目前只冲会员卡余额，不生成收费单明细（后续接收费时需补一条支付方式 `balance` 的联动）。
  支付方式枚举已含 `balance`（`lib/pay.php`），接口层已就绪，差收费单落库那一步。
- 卡项不自动排班：核销是人工点一次，不绑定预约/执行单，也不按疗程自动提醒。
- 积分无有效期、无过期清零任务；兑换比例全店统一，不按卡项单独设。
- 退款（退充值）未做：目前只能靠负向调整冲正，没有「原路退回」记录。
- 会员价/折扣未做：卡项与储值只影响支付方式，不改变处方定价。

## 理疗预约与执行单（2026-11-30）

理疗和门诊不是一回事：门诊是「几点几分看诊」，理疗是「按项目时长占人占床」，还要按次划扣疗程卡。
所以预约单独一张表（不混进门诊叫号），执行单单独一套账（次数必须能逐笔复算）。
时长计算、排期冲突、次数锁行、撤销复算的唯一来源是 `lib/therapy.php`，接口与页面只引用不另写。

### 项目字典口径
理疗项目**不另建字典表**，直接用 `procedure_dict` 里 `therapy=1` 的行（`type='treat'` 的治疗类项目）。
补了三个字段：`duration_min`（单次占用时长，排期用）、`course_times`（默认疗程次数）、`therapy`（是否可开执行单）。
迁移脚本把治疗类项目默认标记为可开单，但**排除牙科（补牙/洗牙）**——牙椅项目不该跑到理疗排期里。

### 预约规则
- 结束时间由「开始 + 项目时长」算出（`therapy_end_time`），跨零点直接拒（跨零点说明排期表本身乱了）。
- 排期冲突：同一执行人在重叠时段已有未取消/未未到店的预约即拒，返回冲突的那一条（时间与项目名）。
  判定用「开始<他结束 且 结束>他开始」，落到分钟数比较，不用字符串比时间。
- 状态链：已预约 → 已到店 → 理疗中 → 已完成；已预约可转未到店/已取消；终态不可再改期。
- 改期同样做冲突检测（排除自己这张单），已完成/未到店/已取消的预约不能改期。

### 执行单规则
- 执行单 = 疗程卡：总次数 + 有效期 + 金额快照；开单写留痕 `create`。
- 划扣：锁行（`FOR UPDATE`）→ 校验状态/有效期/剩余次数 → 序号自增 → 写留痕 `execute`（记 `used_after`）→ 回填预约状态为已完成。
  两个理疗师同时点划扣不加锁就会把 10 次用成 11 次，所以锁行是必须的。
- 撤销：只能撤「最新一次有效执行」，必须写原因。撤销留痕与原执行同序号（空号不复用），
  已用次数回落，状态从「已用完」回「生效中」。撤中间那次会让序号与次数对不上账，因此不允许跳撤。
- 作废：已执行过次数的单不能直接作废（次数已经用掉了，作废会让留痕凭空消失），需先撤销。
- 过期：`valid_until < CURDATE()` 惰性置 `expired`（查询时顺手判，不依赖 cron），过期后划扣被拒。
- 账目可复算：有效执行次数 = 执行留痕中未被撤销的条数，必须等于订单 `used_times`；
  `therapy_order_get` 直接返回 `valid_exec` 与 `ledger_ok`，对不上就在界面上标红。

### 接口
| act | 权限 | 说明 |
|---|---|---|
| `therapy_dict` | `therapy_view` | 可开单项目（含时长/价格）与预约状态表 |
| `acupoint_list` | `therapy_view` | 穴位字典（标准穴位：归经/定位/主治要点/常用手法，含经外奇穴与阿是穴）；可选 `q` 按名称/代码/归经模糊查。外治处方选穴提示用，**仍允许自由填写** |
| `therapy_stats` | `therapy_view` | KPI：已预约/已到店/理疗中/今日完成/今日划扣次数/生效执行单/剩≤2 次待续 |
| `therapy_slot_suggest` | `therapy_view` | 排期时段建议（按当天未取消的预约算冲突，08:00~20:00 以 15 分钟步长给前 6 个空档，另返回当天已排清单）；参数 `date`/`procedure_id`（取字典时长）/`therapist`（留空=全院）。**只算时间冲突**，不含床位/器械数量与患者到达时间，给的是起点不是定论 |
| `therapy_opd_pending` | `therapy_view` | 待排期的外治处方（近 30 天 `type='external'` 处方逐条目与理疗预约比对，已排期的不列出；按 `procedure_dict` 名称包含关系预选 `procedure_id`，**仅提示**，时间与执行人由人定） |
| `therapy_appt_list` | `therapy_view` | 按天排期（含状态中文与可用下一步） |
| `therapy_appt_save` | `therapy_edit` | 新增预约 / 改期（含冲突检测），写审计 |
| `therapy_appt_set_status` | `therapy_edit` | 预约状态流转，写审计 |
| `therapy_order_list` | `therapy_view` | 按天执行单（当天有划扣或当天开单的），含今日执行次数 |
| `therapy_patient_orders` | `therapy_view` | 患者名下执行单列表 |
| `therapy_order_get` | `therapy_view` | 详情 + 全部留痕 + 账目一致性判定 |
| `therapy_order_create` | `therapy_edit` | 开执行单，写审计 |
| `therapy_execute` | `therapy_edit` | 划扣一次（可关联预约），写审计 |
| `therapy_revoke` | `therapy_edit` | 撤销最后一次（需原因），写审计 |
| `therapy_void` | `therapy_edit` | 作废（已执行过则拒），写审计 |

权限矩阵：`therapy_view` 给 doctor/cashier/pharmacy/assistant；`therapy_edit` 给 cashier/assistant。
医生只读——排期与划扣是护士/理疗师的活。当前角色集里没有独立「理疗师」，由 assistant（医助）承担；
将来加角色只需在 `lib/perm.php` 里给 therapist 授权，业务代码不用改。

### 验收对应（线上实测）
- 排期冲突：张护士 09:00~09:45 已有针灸，另一单 09:30 同人 → 400「排期冲突：张护士 在 09:00~09:45 已有「针灸治疗」」；换李护士 09:30 通过。
- 时长计算：针灸治疗 45 分钟 → 09:00 起算出 09:45；拔罐 30 分钟 → 11:00 起算出 11:30。
- 跳级：已预约 → 已完成 被拒「下一步只能是：已到店、未到店、已取消」。
- 全链：已预约→已到店→理疗中→（划扣后）已完成，预约与执行单双向关联（`order_id` 回填）。
- 划扣：开 5 次单 → 划扣 1/5、2/5；次数用尽自动置「已用完」；第 6 次被拒「次数已用完（5/5）」。
- 撤销：无原因被拒「撤销要写原因」；带原因撤销第 2 次 → 已用回到 1/5；再划扣序号为 3（空号不复用）。
- 账目复算：`used_times 2 = valid_exec 2`，`ledger_ok=true`；留痕 5 条（开单/划扣×3/撤销）逐笔可复算。
- 作废保护：已执行 2 次的单作废被拒「已执行 2 次，不能直接作废」。
- 过期：把有效期改到昨天后划扣被拒「执行单已过期」；列表状态自动置「已过期」。
- 改期：改到冲突时段被拒；改到 11:00 通过；已完成预约改期被拒。
- 权限：医生读 200、写 403；匿名 401；理疗页收费员/医生均 200。
- 审计：13 条记录（预约创建×2/状态×2/开单×2/划扣×6/撤销×1）与留痕一一对应。

### 已知边界
- 不排床/不排房间：冲突只按「执行人 + 时段」判，不区分治疗床与诊室；多床诊所需要人工避让。
- 不做自动排班/候补：预约冲突即拒，不自动顺延到下一个空档。
- 执行单与收费不联动：开单金额只是快照，不生成 `charge_orders` 明细；收费员需另行收费（或走会员卡项）。
- 剩余次数提醒只做「页面标注 + 划扣后提示剩≤2 次」，不主动推送（短信/微信通道未接）。
- 不做理疗执行率报表：ABC 有「治疗理疗执行率」运营指标，本系统暂只在当日 KPI 体现，未进月度报表。
- 撤销无二次确认窗口期：撤销后原序号留空号，历史留痕可查，但不可「恢复」那次执行。

## 药品追溯码采集（2026-11-30）

医保/药监检查要按批次拿出「码级」记录：这批药从哪来、发到谁手上。漏采或重复采，上报就对不上账，
检查时直接算违规。所以这块的口径是硬的，全部落在 `lib/trace.php`：一码只能采一次、批次数量是上限、
码与药品必须匹配、上报要留痕。

### 采集规则
- 归一化：去分隔符、统一大写；长度 8~64 位（不硬判 20 位，否则老码整批采不进去）。
- 查重：同一枚码只能采一次（库层 `uk_code` 唯一键 + 业务层先查一遍给明确提示「已采过，药品/批次是…」）。
- 批次上限：该批次入库件数就是应采上限，采超了拒——码扫错或批次填错都会让账虚增，宁可拒。
- 码与药品匹配：码上的批次必须属于所选药品的入库批次，扫错药当场拦（这是检查里最常见的问题）。
- 件装大码：外箱码长度是 20 的整数倍时按 20 位一段切开，一次入库整箱小盒码；不是整数倍就当单码，宁可少切不可切错。
- 拆零码记忆：记住上次的药品/批次，连扫拆零码时不用反复选（存 `appt_settings`）。
- 连扫：一次提交多枚（换行/逗号/分号分隔），单枚失败不中断整批，失败明细摊在页面上让操作员处理。

### 上报规则
- 上报把码推给「码上放心」；适配点集中在 `trace_push_upstream()`，接入时只替换这一个函数。
- 当前为台账式上报（按码格式合法视为成功），保证流程可跑、账可对，`trace_reports` 留痕（条数/成功/失败/操作人）。
- 已上报的码不能重复上报；上报失败可重报（状态置 `failed` 并记失败原因）。

### 统计口径
- 应采 = 期间入库批次的件数，**只算西药/中成药**（`drug_dict.type='western'`）。饮片按克散装称重，
  没有一盒一码的概念，算进应采会让采集率永远趋近 0，反而看不出真问题。
- 实采 = 期间采集码数；上报率 = 已上报 / 已采集；待上报 = 已采 - 已上报 - 失败。

### 接口
| act | 权限 | 说明 |
|---|---|---|
| `trace_stats` | `trace_view` | 应采/实采/采集率/已上报/待上报/失败/上报率 |
| `trace_list` | `trace_view` | 台账（区间 + 状态 + 码/药品/批次关键词） |
| `trace_recall` | `trace_view` | 拆零码记忆（上次的药品/批次） |
| `trace_collect` | `trace_edit` | 采集（支持多枚/大码解析），写审计 |
| `trace_report` | `trace_edit` | 上报选中码，写审计与上报留痕 |

权限矩阵：`trace_view` 给 doctor/cashier/pharmacy/assistant；`trace_edit` 给 cashier/pharmacy。
医生只读——采码是药房和收费台的活。

### 验收对应（线上实测）
- 采集：`81234567890123456701` 入库环节采集成功，落库含药品名/规格/批次/环节/操作人。
- 查重拦截：同码再采 → 「重复采集：该码已采过（药品 阿莫西林胶囊，批次 TEST20261130）」。
- 批次上限：批次入库 2 件，采到第 3 枚 → 「超出批次数量：批次 TEST20261130 入库 2 件，已采 2 枚」。
- 码药不匹配：用药品 #2 采该批次 → 「批次不属于该药品：TEST20261130（药品 #2）」。
- 大码解析：40 位码 → 切成 2 枚 20 位小码，两枚都入库。
- 连扫混合：新码 + 重复码一起提交 → 1 成 1 败，成功的不回滚，失败明细可回看。
- 上报：2 条上报成功，`trace_reports` 留痕（cnt 2 / ok 2 / fail 0）；重复上报已上报的 → 400「选中的码都已上报过」。
- 统计：上报后 `reported` 由 0 → 2、`report_rate` 28.6%（口径按已上报/已采）。
- 权限：医生读 200、写 403；匿名 401；追溯页收费员/医生均 200。
- 审计：6 条采集 + 1 条上报，与台账一一对应。

### 已知边界
- 未真正对接「码上放心」：上报是台账式，接密钥时只改 `trace_push_upstream()` 一处（其余流程不变）。
- 采集靠扫码枪键盘输入，不支持摄像头扫码（手机端要拍照扫码需另接 H5 扫码 SDK）。
- 大码解析按「20 位一段」的编码规律切分，遇到不规则箱码需手工逐枚扫。
- 未做「收费/发药自动触发采集」：目前是独立采集页，收费与发药流程里没有强绑（可后续在收费/发药成功时提示采码）。
- 应采只算西药/中成药；中草药饮片、材料类不计入（口径已写在统计函数里，报表引用同一份）。
- 无重报失败自动重试队列：失败需人工勾选重报。

## 医保合规（2026-12-01）

定点机构最怕两件事：**该报的报不了**（品种没对码、超限价），**报了被拒付或处罚**（目录外品种、
重复收费、金额对不上）。这两件事不能靠人记，必须在结算前用硬规则拦。所以这块的口径全部落在
`lib/insurance.php`：对码一对一、结算前合规扫描、结算金额取扫描结果、上报留痕、日对账逐单列差异。

### 对码规则（贯标）
- 一对一**双向**唯一：一个品种只能对一条医保码（`uk_kind_ref`），一条码也只能对一个品种（`uk_code`）。
  双向都锁，是因为只锁一边时两个品种能抢同一条码，结算时串账。
- 品种口径与收费明细的 `kind` 对齐：饮片存 `herb`、西药/中成药存 `drug`、治疗存 `treat`、检查存 `exam`。
  口径错一个字（比如饮片存成 `drug`）会导致「明明对好码了，自查清单里还显示未对码」，对码率永远补不满。
- 编码格式：4~30 位数字/字母/连字符，统一转大写；自费比例 0~1（0.2 = 自费 20%）；限价 0 表示不限价。

### 结算前合规扫描（分级）
| 级别 | 触发条件 | 处置 |
|---|---|---|
| block | 品种未对码 / 目录停用 / 单价超目录限价 / 明细合计≠收费单总额 | 拒绝医保结算，不允许带病上报 |
| warn | 同一品种在本单重复出现 / 全自费品种（自费比例 100%） | 允许结算，页面标黄提示拒付风险 |

规则写死在代码里而不是配置表：医保规则是国家定的，不是每家诊所自己改的；唯一可调参数（限价、自费比例）
落在目录行上。

### 结算与上报规则
- 一张收费单只能结算一次（`uk_order`），重复结算会让医保台账翻倍。
- 结算金额**取扫描结果**，不取前端传值——前端传的数字可以被改，扫描结果是算出来的。
- 医保支付金额为 0 时拒结算（没有可报的钱，建结算只会制造噪音）。
- 上报适配点集中在 `ins_push_upstream()`，接各省医保平台时只替换这一个函数（签名与返回结构不变）。
- 上报失败可重报：状态置 `failed` 并记失败原因，重报成功后再置 `settled`；每次上报（成功或失败）都写
  `insurance_report_logs` 留痕。

### 日对账口径
- 应收 = 当天「已收费且支付方式为医保」的收费单合计；已结算 = 当天结算记录合计；已上报 = 已结算完成合计。
- 差异分三类并**逐单列出**：未结算（收了钱没建结算）、金额不一致（结算金额≠收费单金额）、未上报（结算了没报）。
  只给合计不给明细，稽核时说不清是哪一单。

### 接口
| act | 权限 | 说明 |
|---|---|---|
| `ins_stats` | `ins_view` | 结算单数/医保支付/自费/待上报/失败/已对码/未对码药品 |
| `ins_catalog_list` | `ins_view` | 对码台账 + 未对码品种自查清单 |
| `ins_catalog_save` | `ins_edit` | 保存对码（一码一品双向校验），写审计 |
| `ins_check` | `ins_view` | 单张收费单合规扫描（block/warn 分级明细） |
| `ins_settle` | `ins_edit` | 建结算（先扫描，有 block 即拒；金额取扫描结果），写审计 |
| `ins_report` | `ins_edit` | 上报结算（失败可重报），写审计与上报留痕 |
| `ins_day` | `ins_view` | 当日结算清单 |
| `ins_reconcile` | `ins_view` | 日对账（三类差异逐单列出） |

权限矩阵：`ins_view` 给 doctor/cashier/pharmacy/assistant；`ins_edit` 只给 cashier（对码与上报是收费台的活）。

### 验收对应（线上实测）
- 对码：丹参 herb#49 → H001（限价 0.20）成功；党参抢同一码 H001 → 「该医保编码已对到别的品种（herb #49）」；
  非法码 `心电!` → 「医保编码格式不对（4~30 位数字/字母）」。
- 未对码清单口径：60 个品种按 herb 20 / drug 30 / exam 6 / treat 4 正确分类（饮片不再被算成 drug）。
- 合规扫描：合规单 block 0 warn 0 医保 2.90；未对码单 block 1；超限价单（限价 30、本次 35）block 1；
  明细合计 1.30 与总额 2.00 不一致 block 1；重复收费单 warn 1（block 0）。
- 结算拦截：未对码/超限价/总额不符三单均被拒并给出首条拦截原因；合规单建成 pending；重复结算 →
  「该收费单已结算过，不能重复结算」。
- 上报：上报成功回填结算流水号 `YB20261130000001`；已结算再报 → 「已结算完成，无需再报」；不存在结算 → 400。
- 上报失败与重报：金额不平（医保 1.30 + 自费 0.00 ≠ 总额 9.99）→ 状态 failed 并记原因；修正后重报成功，
  留痕两条（失败 1 / 成功 1）。
- 日对账：三类差异全部识别（未结算 3 单、金额不一致 1 单、未上报 1 单），合计与逐单明细一致。
- 权限：医生读 200、写 403；匿名 401。
- 审计：对码 4 条 + 结算 3 条 + 上报 3 条，与台账一一对应。

### 已知边界
- 未真正对接各省医保平台：上报是按「金额平即可上报」的适配点，接密钥时只改 `ins_push_upstream()`。
- 目录限价按「单价」比对，不按「整单合计」；医保对某些项目限的是整单金额，接入时需按当地规则调整。
- 自费比例按品种固定比例，未做「按人群/病种差异化自费」（如儿童、慢病报销比例不同）。
- 未做医保目录自动同步：目录靠人工对码，国家目录更新后需批量导入（当前只有单条保存接口）。
- 未做「结算后收费单退费联动」：退费后医保结算记录不会自动冲销，需人工处理。
- 日对账只覆盖「支付方式=医保」的收费单；混合支付（医保+现金）目前记一种支付方式，不做拆分。

## 处方审核与审方台账（2026-12-01）

对标 ABC 的「AI 处方审核」，本项目走**确定性规则库**而不是模型推断：同一张方子任何时候跑出来都是同一个结论，
医生能复核，出了事能追溯到条文（`rx_rules` 表里每条规则都带出处）。规则库已含 32 条：
十八反 3 组、十九畏 9 组、用量上限 16 条（附子/川乌/草乌/半夏/天南星/细辛/甘遂/芫花/大戟/马钱子等）、
妊娠禁忌 2 条、特殊人群 2 条。本轮补的是它真正缺的三件事。

### 补充规则（本轮新增）
| 规则 | 级别 | 说明 |
|---|---|---|
| 特殊煎法缺失 | warn | 附子/川乌/草乌/半夏须先煎、薄荷/砂仁/大黄须后下、阿胶须烊化、人参须另煎；`prep`/`decoct` 未注明即提示。附子不先煎有乌头碱中毒风险，所以单独加重措辞 |
| 过敏史冲突 | block | 患者 `patients.allergy` 原先只在患者页展示、开方时不参与判定；现在药材名命中过敏史即拦 |
| 重复用药 | warn | 同一味药开两遍：按一次计价患者质疑、按两次计价医保质疑 |
| 剂量缺失 | block | 剂量为 0 或缺失，无法调配与计价 |
| 单位异常 | warn | 饮片单位应为 g |

### 留痕（本轮新增）
- 每次保存（**含被拦下的那次**）写一行 `rx_check_logs`：就诊、患者、味数、拦截项数、提示项数、拦截项明细（JSON）、操作人。
- 为什么被拦的也要留：事后只看到「保存失败」看不到被哪条规则挡住，等于没有证据。
- 留痕目的不是拦人，而是回答「当时系统提示过吗、医生看到没有」。

### 分级口径
- `block` = 拦保存（配伍禁忌、用量超限、过敏冲突、剂量缺失）；`warn` = 提示不拦（煎法、重复、单位、妊娠慎用、特殊人群）。
- 十八反有公认例外（海藻玉壶汤里甘草配海藻），所以 `block` 项也是「拦下并要求医生确认」，不是永久禁止。

### 接口
| act | 权限 | 说明 |
|---|---|---|
| `rx_review` | 登录 | 处方预检（只读），返回命中项与分级计数 |
| `rx_logs` | `audit_view` | 审方留痕查询（区间 + 统计） |
| `rx_stats` | `audit_view` | 留痕统计（审核次数/拦截项/提示项/有拦截的就诊/规则库条数） |

保存入口 `save_opd` 内置同一套校验：命中 `block` 即拒保存并给出首条原因，同时先写留痕再返回失败。

### 验收对应（线上实测）
- 十八反：附子 + 法半夏 → block「同方出现 附子 与 法半夏｜《儒门事亲》十八反」，并附带「法半夏应先煎」提示。
- 用量超限：附子 20g → block「每剂 20g，超出上限 15g｜药典 3–15g，须先煎」。
- 煎法缺失：附子 10g 未注先煎 → warn；薄荷未注后下 → warn。
- 重复用药：丹参×2 → warn「在方中出现 2 次」。
- 过敏冲突：过敏史「丹参、青霉素过敏」+ 方含丹参 → block「丹参 出现在患者过敏史中」。
- 保存链路：含丹参的方两次被拒并各留痕一条（stop 1）；不含丹参的合规方保存成功（总额 2.20），留痕 stop 0。
- 台账：`rx_stats` cnt 3 / stops 2 / bad 2 / rules 32，与 `rx_logs` 三行一一对应。
- 权限：医生与收费员读 200（audit_view 两者都有）、匿名 401。
- 页面：审方台账桌面与窄屏均正常（窄屏导航换行、明细列隐藏）。

### 已知边界
- 妊娠判定靠「诊断含孕产字样」或前端显式传 `pregnant=1`，患者档案没有独立的妊娠字段；历史患者不会自动变孕。
- 规则匹配用「药名包含术语」，术语表已覆盖常见炮制前缀与别名（白芍/赤芍/芍药、天花粉/瓜蒌等）；
  极冷僻别名（如「西芎」指川芎）不在表内，会漏判。
- 剂量口径按「每剂克数」与药典单日上限比较；一剂分多次服用或代煎浓缩的，需人工判断。
- 儿童/高龄只提示不折算剂量（折算规则各家不同，系统不替医生拍板）。
- 煎法规则只看 `prep`/`decoct` 文本是否含关键词，不解析「先煎 30 分钟」这类细节。
- 未做西药相互作用（仅中药配伍）；西药相互作用需要药品知识库，当前只有中药规则。
- 留痕 `detail` 只存 block 项（warn 项多，全存会把日志刷满）；需要完整 warn 明细时得改存储口径。

## 外治处方（2026-12-01）

ABC 的处方分四类（西药/中药/输液/外治），本项目原先只有三类，针灸推拿只能塞在「治疗项目」里，
没有处方形态、打不出处方笺。本轮给 `prescriptions.type` 加 `external` 一档。

### 字段与口径
- 条目字段：`name`（治疗项目，如针灸/艾灸/拔罐/推拿/刮痧/贴敷）、`point`（穴位或部位）、
  `method`（六型：针/灸/罐/痧/推/贴）、`times`（次数）、`price`、`qty`。
- `times` 与 `qty` 同步写：合计沿用同一套「单价×数量」计价口径，避免外治另起一套算法对不上。
- 计费归属：外治计入**治疗费**（`visits.treat_fee`），不计药费。原实现把所有非中药都算药费，
  会把治疗收入算进药品收入，进销存与业绩口径都会偏。
- 发药隔离：`dispense_build` 跳过 `external` 处方。外治没有实物药品，进了发药单只会被标
  `matched=false`，把整张发药单卡住。
- 收费明细：外治按 `treat` 类别进收费单（`charge_items.kind='treat'`），必须计费——它没有药品，
  但确实是收入。

### 验收对应（线上实测）
- 保存：针灸（中脘、足三里，针，3 次 × 40 元）→ 处方行 `type=external`、`total=120.00`，
  `visits.treat_fee=120.00`、`total_fee=120.00`（药费/中药费均为 0）。
- 收费预览：明细 `treat | 针灸 | 120`，总额 120。
- 发药预览：`items: []`——外治被正确排除，不会卡住发药。
- 界面：接诊页处方区出现四个入口（西药/输液/外治/中药），外治表为「项目/穴位部位/手法/次数/单价/金额」，
  且不带药品搜索框（外治不是药，搜药会误导）。

### 已知边界
- 穴位是自由文本，没有内置穴位字典与定位校验（ABC 有 898 个标准穴位）；医生手打或从模板带。
- 未与理疗排期联动：外治处方不自动生成 `therapy_appointments`，仍需在理疗页另排期。
- 打印件（处方笺）沿用既有模板，外治条目按「项目 + 次数」输出，不含穴位图。
- 手法只有六型粗分类，不含补泻/留针时长等细节参数。
- 外治不参与库存扣减，也不参与代煎。

## 电子病历规范合规（2026-12-01）

ABC 对标原文要求「完全符合卫健委电子病历系统规范（建立、记录、修改、使用、保存、管理）」。
本项目原先只做了「保存」这一步：归档时写一条哈希链（`emr_records`），另外四件是缺的——

- **修改不留痕**：`record_save` 直接覆盖 `records.content_md`，改了什么、谁改的、什么时候改的，全丢；
- **归档后仍可改**：`archived=1` 只是页面把按钮置灰，接口照样覆盖，哈希链与当前记录就对不上；
- **签名没落地**：`records.is_signed` 没有任何代码写，`signatures` 表建了却一直空着；
- **使用无留痕**：谁看过、谁导出过、谁签名，事后查不到。

本轮把四件补齐，口径收在 `lib/emr.php`。

### 留痕与锁定规则
- 每次保存草稿都追加一条版本进 `emr_records`（`kind='draft'`，含操作人账号快照与说明），
  归档记 `kind='commit'`。全表一条哈希链（`content_hash=SHA256(内容|上一条hash)`），
  读尾行用 `SELECT … FOR UPDATE` 串行化——并发保存各自读到同一个 prev 会让链分叉，
  事后校验必然报「被篡改」，实际只是抢写。
- 归档即锁定：`record_save` 对已归档病历直接拒绝；重复归档也拒绝（重复归档会白占一条链）。
- 解锁修订必须写原因（`emr_reopen`）。卫健委的口径不是「归档后永不可改」，而是「改动必须留痕」，
  所以给一个显式解锁动作，记谁解的、为什么，改完再归档，链上就能看到完整修订轨迹。
- 电子签名签的是「病历全文 + 时间戳 + 签名人」的哈希（`SHA256(内容|签名时间|uid)`），签完即锁。
  校验快照由服务端自己跑一遍规则生成，不取前端传值——签名要证明的正是「签名那一刻病历是合规的」。
- 撤销签名不删记录，只置 `revoked=1`（删了就丢了「曾经签过」的证据），撤销必须写原因。
- 使用留痕写 `emr_access_logs`：查看/导出/校验/保存/归档/签名/撤销/解锁，**被拒的动作也留痕**
  （`ok=0`）——否则事后只看到「改不动」，看不出是被归档锁还是被签名锁。
- 链校验报两种篡改：改内容（hash 对不上）、改链接（prev_hash 不接）；只报第一条断点，
  链断了之后所有条目都不可信，报一堆没有意义。

### 接口
| act | 方法 | 说明 | 权限 |
|---|---|---|---|
| `record_save` | POST | 保存草稿（入链留痕；归档/签名后拒改） | 病案归属 |
| `commit_emr` | POST | 归档（入链并锁定） | 病案归属 |
| `verify_emr` | GET | 哈希链校验（`case_id` 可核该病历版本数） | 病案归属 |
| `emr_state` | GET | 合规状态：归档/签名/版本数/锁原因/最近留痕 | 病案归属 |
| `emr_versions` | GET | 版本列表 + 签名记录 | 病案归属 |
| `emr_sign` | POST | 电子签名（服务端生成校验快照） | `emr_sign` |
| `emr_revoke_sign` | POST | 撤销签名（原因必填） | `emr_sign` |
| `emr_reopen` | POST | 解锁修订（原因必填） | `emr_sign` |
| `export` | GET | A4 打印版（写一条 export 留痕） | 病案归属 |

### 验收对应（线上实测）
- 修改留痕：`record_save` 返回 `emr_id`；`emr_versions` 逐条给出 `kind=draft/commit`、操作人、
  说明、hash 与 prev_hash；首条 `prev_hash` 为 `EMR_SEED` 种子。
- 归档锁定：归档后 `record_save` → `{"error":"病历已归档，不能直接修改（先解锁修订，会留痕）"}`（400）；
  重复归档 → `{"error":"该病历已归档，无需重复归档（修订请先解锁）"}`（400）。
- 解锁修订：不填原因 → 400「解锁修订必须写明原因」；填原因后 200，之后可继续保存。
- 签名：`emr_sign` 返回签名哈希与签名时间；签名后再保存 → 400「病历已签名，不能直接修改」；
  重复签名 → 400「该病历已签名，如需重签请先撤销原签名」。
- 撤销签名：不填原因 → 400；填原因后 `revoked=1`、`is_signed=0`，之后可保存。
- 链校验：8 条版本链完整 → `{"valid":true,"total":8}`；直接把第 13 条的 `content_md` 加两个字，
  校验 → `{"valid":false,"broken_at":13,"reason":"内容被改：hash 与内容不符"}`；还原后恢复 `valid:true`。
- 锁提示：归档且签名时 → 「病历已归档且已签名：先撤销签名，再解锁修订（两步都会留痕）」，
  避免点了「解锁修订」才被告知解不了。
- 权限：收费员 `emr_sign` → 403「无权限：当前角色不能电子签名与归档解锁」；匿名 → 401。
- 界面：病案整理页出现合规面板（状态标签、版本条数、最近版本与哈希、锁原因、使用留痕折叠列表），
  按钮按状态置灰（已签名时「电子签名」灰、已归档时「解锁修订」灰）。

### 已知边界
- 签名只做哈希留痕，不含国密 SM2 数字签名与证书链；`sign_path`（签名图片）只存路径，不做图章合成。
- 哈希链是**全表单链**而非按病历分链：一处断链全校验失败，定位靠 `broken_case` 字段。
- 归档后不改原记录而是解锁再改，因此同一病历可能出现多条 `commit` 版本（这正是修订轨迹，不是重复）。
- 病历「使用留痕」只覆盖病案页（`case.php`）的动作；门诊病历页（`reception.php`）的保存走 `audit_logs`，
  两套留痕并存，尚未统一成一张表。
- 签名后仍允许导出与校验（只锁内容，不锁读取），符合规范但页面上没有单独的「只读」态提示。

## 卫健监管上报（2026-12-01）

ABC 对标原文：「全国卫健诊所化监管平台免费对接」。本轮做的是可对接的完整链路：
按监管口径算指标、建批次上报并留痕、事后对账；真实平台对接只需替换一个适配点函数。

### 指标口径（14 项，写死在 `lib/reg.php`）
门诊人次/初诊/复诊、处方张数（西药/中药/输液/外治分列）、医疗收入（挂号/中药/西成药/治疗分列）、
医保结算人次与支付金额。口径取舍：

- 处方按**就诊日期**归属，不按处方创建时间——否则补录的处方会算到补录那天去；
- 缺日补 0：监管平台要连续日序列，跳日会被当成漏报，补 0 是必须的而不是偷懒；
- 医保结算与医疗收入分两条线统计，便于比对基金支出与自费比例。

### 上报规则
- 同区间只允许一条批次（`uk_range`）；已上报成功的区间不许重报（否则平台收到两份月报）。
- 上报前两道硬校验：① 批次不得跨自然月（月报按自然月汇总，跨月整批会被拒收）；
  ② 指标不得为负，**逐日查**——某天红冲没冲干净、当天收入为负，合计照样是正的，
  只查合计就会把带病数据报上去，事后再被平台打回，等于白报一次。
- 失败的批次复用原记录重报，指标按本次重算结果刷新（修正后的数才是要报的数）；
  失败原因逐条留痕到 `reg_report_logs`，便于追问平台拒收理由。
- 对账：上报时的指标快照与现库重算逐日逐项比，差异指到「哪一天哪一项」。

### 接口
| act | 方法 | 说明 | 权限 |
|---|---|---|---|
| `reg_metrics` | GET | 区间逐日指标 + 合计 | `reg_view` |
| `reg_report` | POST | 建批次并上报（失败留痕，可重报） | `reg_edit` |
| `reg_list` | GET | 批次台账 | `reg_view` |
| `reg_recon` | GET | 批次对账（`id`） | `reg_view` |
| `reg_stats` | GET | 批次统计（按报告期归属，不按建批次时间） | `reg_view` |

### 验收对应（线上实测）
- 指标核算：2026-11 全月 30 天逐日返回；合计 `visits=207 / first=14 / revisit=167 / rx=10 /
  income=84306.47 / income_reg=30090 / income_herb=55796.47`，与直接对库的独立核算逐项一致。
- 跨月拒收：2026-11-30~2026-12-01 → 400「跨自然月批次…月报须按自然月分别上报」，批次置 `failed` 并留痕。
- 单月上报：2026-11-01~2026-11-30 → 200，回执 `JG202611-YYB-CLINIC-001-C1575F`，批次 `reported`。
- 重复上报：同区间再报 → 400「该区间已上报成功（回执 …），如数据有变请新建批次或按新口径重报」。
- 负指标拒收：人为插入一条 `total_fee=-5` 的就诊（2026-10-15），报该日 → 400
  「指标为负（2026-10-15）：医疗收入=-5，先修正红冲再报」；修正为 0 后同批次重报 → 200，
  回执 `JG202610-YYB-CLINIC-001-BF5B96`（复用原批次、指标刷新，未新增批次）。
- 对账：删掉该测试就诊后再对账 → `diff_cnt=4`，逐条给出「门诊人次 上报1≠现库0」「初诊人次 上报1≠现库0」
  及合计差异两项。
- 统计：`reg_stats` 按报告期归属（把区间选成 2026-10 → `cnt=2/reported=2`，即使批次是 12-01 才建的）。
- 权限：收费员 `reg_stats` 200、`reg_report` 403「无权限：当前角色不能卫健监管上报提交」；匿名 401。
- 界面：三 tab（本月上报/上报批次/批次对账）；默认区间取**上一个自然月**（月报报的是上月，
  默认取当月会让人一进来看到一片 0）；指标表 14 列带横向滚动提示；批次表含回执号、失败原因、
  对账与重报入口；`?tab=recon&id=N` 可直链打开某批次对账。

### 已知边界
- 上报适配点 `reg_push_upstream()` 是本地实现，未接真实平台接口；接真实平台时只换这一个函数
  （签名与返回结构不变）。
- 机构代码取 `REG_ORG_CODE` 常量（默认 `YYB-CLINIC-001`），未做成按门店配置。
- 只做月报口径；季报/年报由月报汇总，未单独建批次类型。
- 指标口径覆盖监管最常问的 14 项，不含药品占比、抗菌药物使用率、次均费用等衍生指标（可后续加）。
- 批次不跨月是硬规则：跨月区间会直接拒收而不是自动拆成两个批次（避免「悄悄替我拆了」的账对不上）。

## 药品知识库（2026-12-01）

ABC 有 20 万+ 说明书库。本项目原先只有药品字典的「名称/规格/价格/库存」，
开方时看不到适应症、禁忌、相互作用——全靠医生记忆，记错就出事。
本轮补的是「开方那一刻能查到」的链路，而不是一个好看的空壳。

### 数据口径
- 一个品种（名称+规格）一条（`uk_name_spec`）：说明书是按规格写的，同成分不同规格禁忌可能不同，
  合并成一条会误导（例如缓释片与普通片的用法用量根本不同）。
- 内置种子 17 条高频品种，内容按说明书核心字段写（含附子先煎与十八反、薄荷后下、
  复方甘草片成瘾性等真实要点），不编造。真实规模靠 CSV 批量导入扩充，
  页面明说「未覆盖 N 个品种」而不是假装自己有 20 万条。
- 种子导入幂等：已存在的条目**跳过而不覆盖**（人工维护过的内容不能被种子冲掉）。

### 规则
- 适应症/功能主治必填——这是说明书的核心，空着等于没有说明书。
- 检索同时匹配名称、适应症、禁忌：医生常记得「治什么」，记不清确切品名。
- 按名称取说明书时，同名多规格会给出候选清单并标明「该规格未维护」，
  避免看到的是别的规格的禁忌。
- CSV 导入缺列整批拒（不猜列序），坏行逐行报错并给行号，好行照常入库。

### 接口
| act | 方法 | 说明 | 权限 |
|---|---|---|---|
| `kb_search` | GET | 按关键词/类别检索（`kw`/`cat`/`limit`） | `kb_view` |
| `kb_get` | GET | 单条说明书（`id`） | `kb_view` |
| `kb_by_name` | GET | 按药名取说明书（`name`，可选 `spec` 精确命中） | `kb_view` |
| `kb_save` | POST | 新增/更新（name+spec 唯一 upsert） | `kb_edit` |
| `kb_seed` | POST | 导入内置种子（幂等） | `kb_edit` |
| `kb_import` | POST | CSV 批量导入（`csv`） | `kb_edit` |
| `kb_stats` | GET | 条目统计 + 未覆盖品种清单 | `kb_view` |

### 验收对应（线上实测）
- 种子导入：首次 `inserted=17 / skipped=0`；第二次 `inserted=0 / skipped=17`（幂等，不覆盖人工维护）。
- 检索：`kw=附子` 命中饮片条目（含十八反禁忌）；`kw=高血压` 命中氨氯地平片（按适应症命中，
  说明「记不清品名也能查到」）；`kw=孕妇` 命中 4 条（按禁忌命中）；`kw=十八反` 命中附子。
- 按名取说明书：`name=阿莫西林胶囊&spec=0.25g×24粒` → `spec_exact=true`；
  传未维护的规格 → `spec_exact=false` 并退回同名最新一条（页面标红提示）；
  不存在的药 → `hit=null / specs=[]`。
- 维护：新增 → `id=18`；同 name+spec 再存 → 仍 `id=18`（upsert 未重复建条）；
  同名不同规格 → `id=19`（是两条，不是覆盖）；适应症为空 → 400「适应症/功能主治不能为空」；
  类别不识别 → 400「类别不识别：nonsense」。
- CSV：去掉 `contraindications` 列 → 400「CSV 缺列：contraindications」（整批拒）；
  三行中含一行适应症为空 → `imported=2 / bad_cnt=1`，坏行报「第 3 行：适应症/功能主治不能为空」；
  同批再导一次 → 条数不变（21 条，未重复）。
- 权限：收费员 `kb_search` 200、`kb_save` 403「无权限：当前角色不能药品说明书维护与导入」；
  医生 `kb_save` 403（医生只读，药师维护）；匿名 401。
- 界面：知识库页 KPI（条目/启用/字典品种/未覆盖/类别分布）、检索、说明书详情、
  未覆盖清单带「补录」直达、CSV 导入框与列头提示；接诊页处方行药名旁 📖 直接查说明书，
  禁忌与相互作用单独标红块，无条目时给「补录」链接；`kb.php?kw=`/`?id=` 支持深链。

### 已知边界
- 说明书内容来自内置种子与人工/CSV 录入，未接药监局数据库；接真实数据源只需换成
  `kb_import_csv()` 的上游（字段与唯一键不变）。
- 检索是 `LIKE` 匹配，不是全文索引：数据量上万后需要改全文检索（`ngram` 或外部索引）。
- 未做「同名不同厂家」的疗效差异提示，只按规格区分。
- 开方时只提示，不强制拦截：禁忌冲突仍由审方规则（`rx_check`）兜底，两套口径尚未合并。

## 连锁多门店（2026-12-01）

ABC 有「连锁门店/多机构」一档：总部看各店数据、各店接诊收费互不串。
本项目原先只有 `visits.clinic_name/clinic_id` 两个从 HIS 导入时顺手写进去的字段——
没有门店档案表，也没有任何代码按门店过滤，多店数据全混在一起，等于没有多店。

### 数据口径
- 门店档案含编码（唯一）、全称/简称、直营/加盟、执业许可证号、机构代码、地址、负责人、开业日期、营业状态。
  编码唯一是硬约束：监管上报与医保对账都按编码区分门店，编码重了账就串了。
- 历史数据按原样保留归属：导入数据里带着外部门店 id（HIS 的门店编号）与门店名，迁移时按原 id 补建门店档案，
  不一律塞到本店——否则别的门店几千条历史就诊会被"搬"到本店，按门店过滤时串店。
- 历史患者没有建档门店信息，按「最近一次就诊的门店」归属（唯一能推断的依据）；不推的话所有患者都挂本店，按门店查患者等于没过滤。
- 收入口径与业绩报表一致：`visits.total_fee` 且只算 `done`，不按收费单求和（两套口径会打架）。

### 规则
- 切换门店受归属限制：非管理员只能切到自己归属的门店；管理员（总部视角）可切任意营业门店。
- 归属门店即使已关店，本人仍可切回去看历史——否则店一关，这个人连历史都看不了。
- 门店编码格式限定字母/数字/横线 2~20 位；名称必填；类型与状态必须是字典值。

### 接口
| act | 方法 | 说明 | 权限 |
|---|---|---|---|
| `clinic_list` | GET | 门店档案 + 当前门店 + 人员归属 + 各店经营概览 | `clinic_view` |
| `clinic_get` | GET | 单店档案（`id`） | `clinic_view` |
| `clinic_save` | POST | 新增/编辑门店（编码唯一） | `clinic_edit` |
| `clinic_switch` | POST | 切换当前门店（`id`） | `clinic_view` |
| `clinic_stats` | GET | 各店 患者/今日接诊/本月/上月 收入 | `clinic_view` |
| `clinic_overview` | GET | 区间跨店对比（`from`/`to`） | `clinic_view` |
| `clinic_assign` | POST | 人员归属门店（`uid`/`clinic_id`） | `clinic_edit` |

### 隔离范围
- 接诊队列（今日/历史）、患者查询按当前门店过滤；新建患者写入建档门店、新建就诊写入就诊门店。
- `patient_list` 传 `all_clinics=1` 可跨店看（仅 admin 生效，避免店员误看别店客户）。

### 验收对应（线上实测）
- 门店档案：迁移后本店 `YYB-001`，以及按原 id 补建的 `HIS-0007`（厦门湖里片仔癀宏仁中医门诊部，3229 条历史就诊保留原归属）。
- 编码校验：重复编码 → 400「门店编码已被占用：YYB-002」；`中文编码` → 400「只允许字母/数字/横线，2~20 位」；名称空 → 400。
- 切换：admin 切到新建门店 200；门店置关店后 admin 再切 → 400「已关店，总部视角不切过去」；
  非 admin 切别店 → 400「只能切到自己归属的门店（当前归属 8）」；切自己归属的门店（即使关店）→ 200。
- 归属：`clinic_assign` 后人员表即时反映归属门店。
- 隔离：当前门店=新建空店 → `queue` 今日/历史均为 0；切回总店 → 历史 3 条；
  `patient_list` 当前门店 12 人、`all_clinics=1` 393 人（总店 12 / 湖里店 381）。
- 汇总：`clinic_stats` 给出各店 患者/上月接诊/上月收入（总店 4 人·¥10、湖里店 180 人·¥84296.47，合计 184·¥84306.47）；
  `clinic_overview` 2026-11 区间 新增患者 31 / 接诊 207 / 收入 84306.47，与卫健监管上报的合计口径逐项一致。
- 权限：收费员 `clinic_list` 200、`clinic_save` 403「无权限：当前角色不能门店档案与人员归属维护」；匿名 401。
- 界面：门店档案表（编码/类型/状态/人员/患者/今日/本月/上月/最近就诊/切换/编辑）、跨门店对比（默认取上一个自然月并自动加载）、
  人员归属下拉；列多时提示可横向滚动。

### 已知边界
- 只做了「按门店隔离就诊与患者」，统计页/业绩页仍是全量汇总（未按当前门店切）——总部视角有用，
  单店视角会觉得数字比队列大，这一点在文档里明说而不是藏起来。
- 一个人只能属于一家店（跨店兼职按主店算），没有「一人多店」授权表。
- 门店级配置（挂号费、药品价格、模板）尚未按门店分开，仍是全站一套。
- 医保/监管的机构代码已按门店存字段，但上报适配点仍用全局常量 `REG_ORG_CODE`，未按当前门店取。

## 业务事件回调与开放 API（2026-12-01）

ABC 有「业务事件回调（webhook）」和「第三方接口/密钥」两档能力，本项目原先只有网页会话接口 `api.php`：
外部系统（HIS、ERP、短信、对账平台）想拿数据只能靠人工导出，业务发生了也推不出去。
本项补齐两件事：**业务结果主动推给第三方**（`lib/webhook.php` + `webhook.php`）、**第三方用密钥只读拉数据**（`openapi.php`）。

### 数据口径
- 订阅表 `webhook_subs`：事件名、回调地址、签名密钥、启停、备注、操作人。
- 投递表 `webhook_deliveries`：事件、完整载荷、状态（pending/retry/ok/failed）、HTTP 码、响应片段、尝试次数、下次重试时间。
  留痕不删是硬要求——"到底推没推出去、对方回了什么"必须可查，否则出问题只能靠猜。
- 密钥表 `api_keys`：只存 `prefix`（明文可见，用于定位是哪把钥匙）与 `sha256(secret)`。
  **明文不落库**：创建时返回一次，之后只能看到前缀；丢了只能吊销重建。
- 事件载荷按业务事实给最小必要字段（患者姓名/性别/年龄/手机/建档号、就诊号/医生/费用构成、收费单号/金额/支付方式），
  不带身份证等敏感项——第三方要再加字段就开新路由，不做"一把塞满"。

### 规则
- 签名：`X-YYB-Signature: sha256=<HMAC-SHA256(secret, 原始body)>`，第三方按同一算法验签即可确认来源与完整性。
- 投递超时 5 秒；失败按指数退避重试（60·2^(n-1) 秒），累计 5 次后置 `failed` 不再重试，避免对挂掉的接收端无限打。
- 订阅删除连带删投递留痕：口径统一，不留"订阅没了但投递记录还挂着一个不存在的地址"。
- 孤儿投递（订阅已删但队列里还有）就地置 `failed` 并写明原因，不让一条脏数据炸掉整轮投递。
- 事件名必须是字典值（`*` 表示全部）；回调地址必须是 http/https；密钥范围必须是字典值，至少给一个。

### 事件清单（`webhook_events()`）
| 事件 | 触发点 | 载荷要点 |
|---|---|---|
| `patient.created` | 建档成功提交后 | 患者 id/姓名/性别/年龄/手机/建档号/门店 |
| `visit.finished` | 就诊完成（`finish_visit`） | 就诊 id/患者/医生/费用构成/完成时间 |
| `charge.paid` | 收费成功（`charge_pay`） | 收费单号/就诊/患者/金额/支付方式 |
| `charge.refunded` | 退费（`charge_refund`） | 收费单号/退款金额/原因 |
| `dispense.done` | 发药完成（`dispense_issue`） | 发药单/就诊/患者/项数 |
| `stock.changed` | 入库/出库/盘点调整（`stock_in`/`stock_out`/`stock_adjust`） | 药品 id/动作(in/out/adjust)/数量或差额/结存 |
| `emr.committed` | 病历归档（`commit_emr`） | 医案 id/版本 id/内容哈希/操作人 |
| `report.daily` | 经营日报生成（定时推送） | 日期/日报正文/指标/待办 |
| `mkt.batch` | 营销触达批次 | 批次 id/渠道/人数/逐条消息 |
| `appt.changed` | 新建预约（`appt_book`）/叫号（`appt_call`）/候诊状态变更（`appt_set_status`） | 预约 id/动作(create/called/status)/号序/日期/医生/状态 |
| `member.changed` | 会员记账点（开卡/充值/消费/兑换/调整/套餐买卖） | 患者 id/卡号/类型/金额/积分变动/余额/积分/等级 |

事件挂载统一走 `webhook_emit_safe()` 单点：回调是旁路，**推不出去不能影响业务本身**，第三方接收端挂了也不能让收费/接诊失败。
此前四个调用点各自抄一句 `try{...}catch(Throwable){}`——同一句保证抄了四遍，新增调用点漏写一次就会把投递异常抛进业务，已收进单点。

### 接口（`api.php`）
| act | 方法 | 说明 | 权限 |
|---|---|---|---|
| `webhook_stats` | GET | 订阅/投递/密钥汇总 + 列表 | `webhook_view` |
| `webhook_sub_save` | POST | 新增/编辑订阅（`event`/`url`/`active`/`note`） | `webhook_edit` |
| `webhook_sub_delete` | POST | 删订阅（连带删投递留痕） | `webhook_edit` |
| `webhook_deliver` | POST | 立即重投某条投递（`id`） | `webhook_edit` |
| `webhook_drain` | POST | 跑一轮待投递队列（重试到期项） | `webhook_edit` |
| `webhook_key_create` | POST | 新建密钥（`name`/`scopes`），返回明文一次 | `webhook_edit` |
| `webhook_key_revoke` | POST | 吊销密钥（`id`） | `webhook_edit` |

### 开放 API 路由（`openapi.php`，只读）
密钥取 `Authorization: Bearer yyb_<prefix>_<secret>` 或 `X-Api-Key`；路由按 `scopes` 判权，没这个范围一律 403。

| 路由 | 范围 | 说明 |
|---|---|---|
| `patients.list` | patients | 患者列表（`kw` 模糊于姓名/手机/建档号，`limit`≤200） |
| `patients.get` | patients | 单个患者（`id`） |
| `visits.list` | visits | 按就诊日期区间（`from`/`to`，默认本月至今） |
| `visits.get` | visits | 单个就诊 + 处方（`id`） |
| `drugs.list` | drugs | 药品字典（`kw` 模糊于药名/规格/厂家） |
| `stock.list` | stock | 库存与缺货/低库存状态 |
| `charges.list` | charges | 收费单区间查询 |
| `stats.daily` | stats | 单日就诊人次/收入/新增患者（与监管、业绩同口径） |

调用示例：

```
curl -H "Authorization: Bearer yyb_k820d20_<secret>" \
     "https://youyibang.com/openapi.php?r=patients.list&limit=20"
```

### 部署注意（踩过的坑）
`openapi.php` 的 401/404 是 **JSON 错误体**，不能被 nginx 的 `error_page 404 /404.html` 顶掉。
站点配置里必须给它单独一段 `location ~ ^/openapi\.php$ { fastcgi_intercept_errors off; ... }`（与 `api.php` 同样处理），
否则客户端拿到的是 HTML 404 页面，解析 JSON 直接崩。

### 验收对应（线上实测）
- 订阅：创建 `patient.created → https://youyibang.com/login.php`（密钥自动生成）200；
  非法事件名 → 400「事件不识别：foo.bar」；非法地址 → 400；改地址后立即生效。
- 触发：建档事件真实触发 2 条投递并留痕；失败端（404/401）记录 HTTP 码与响应片段、写入退避时间；
  地址改为公开页后投递成功 `http 200`、状态 `ok`。
- 队列：`webhook_drain` 遇到订阅已删的孤儿投递不再抛异常（就地置 `failed` 并写「订阅已删除，无法投递」），
  一轮结果 `ok=0 bad=2 fail_cnt=2 pend=0`。
- 密钥：创建返回明文一次（`yyb_k820d20_662e…`，范围 patients,visits,stats）；吊销后立即 401「密钥不存在或已吊销」；
  `call_cnt`/`last_used_at` 随调用累加（实测 14 次）。
- 开放 API：`patients.list`/`visits.list`/`stats.daily` 200；`drugs.list` 无范围 → 403「没有「drugs」范围的访问权」；
  全范围密钥下 `drugs.list`（kw=片 命中 3 条）/`stock.list`/`charges.list` 200；
  无密钥 → 401「缺少密钥」；格式错 → 401「密钥格式不正确」；不识别路由 → 404；资源不存在 → 404 JSON。
- 界面：订阅表/投递留痕/密钥表三块，密钥明文只在创建弹层显示一次；操作按钮不折行（「吊销」曾竖排成两行，已修）。

### 已知边界
- 只做只读开放 API。写操作仍走网页/`api.php`，避免外部系统把库改乱——不做"看着能写其实半套"的东西。
- 投递是同步直连，没有消息队列：接收端慢会拖住当次请求（已限 5 秒超时）。量大时再加异步队列。
- 事件共 11 个，全部有触发点（此前 `stock.changed`/`dispense.done`/`emr.committed` 是「声明了却从不触发」的死事件，已补齐；本轮又补 `appt.changed`/`member.changed`）。`member.changed` 挂在会员记账点一处——那是全部余额/积分变动的唯一通道，挂一处就全覆盖，不必在七个动作里各挂一遍。
- 退药不另发事件：`dispense.done` 的口径是「药发到手」，退药是反向动作，避免对方系统重复扣账。
- 开放 API 不按门店切（全店口径），连锁场景下第三方拿到的是全部门店数据；要按店筛需另加 `clinic_id` 参数。
- 密钥没有过期时间，也没有 IP 白名单；吊销是唯一收回手段。

## 经营日报推送（2026-12-01）

ABC 有「经营日报/日报推送」：每天固定时间把昨日经营结果送到店长/管理层手机上，不用登录后台翻报表。
本项目原先只有"进页面看报表"（业绩报表、门诊数据分析），没人主动看就等于没有——数据躺在库里没人读。

### 口径（与业绩报表同一份实现）
- 全部数字来自 `lib/report.php` 的 `report_agg_pdo()`：日报、业绩报表、开放 API 日统计共用一份，
  不允许各处再写一份公式（否则同一张库算出三个收入数字，对账时没人解释得清差在哪）。
- 收入按 `visits.total_fee`；退款单列 `refund_fee`，净收入=收入-退款；人均=收入/人次；复诊率=复诊/人次。
- **费用构成只统计已完成就诊（status='done'）**：未完成就诊的挂号费还没结算，算进去会出现
  「挂号费比总收入还高」这种自相矛盾的数——管理层第一眼就会怀疑算错了。
- 人次按全部就诊计（当天确实来过），同时给「已完成/未完成」两个数，让"27 人次里有 2 个没走完"可解释。
- 医生榜按当日收入排序取前 5；医生名走 `lib/labels.php` 的唯一实现（真名→账号名→医生#id）；
  内置管理员（`ADMIN_USER`，不在 users 表）用常量兜底，否则会显示成「医生#1」。

### 生成与留档
- 每天一份，`date` 唯一键：同日重生成覆盖同一份，不堆重复记录（补录病历后重算不会产生两条同日期报）。
- 留档落的是生成时刻的完整载荷（`payload` JSON）+ 纯文本摘要（`text`）：
  之后库里有修正（补录、退费），也能从载荷看出"当时报的是多少"，不和今天的数字混淆。
- 未来日期不允许生成（生成出来一片 0 会被当成"没生意"）。

### 推送与定时
- 推送走已有的 webhook 通道（事件 `report.daily`），不另造一套推送协议：订阅方在「对接」页把事件选
  `report.daily`（或全部事件）即可收到日报正文，签名与重试策略与其它事件一致。
- 推送结果写回日报行（`pushed_at`/`push_ok`/`push_msg`）：「以为推了其实没推」是最容易出事的地方。
- 定时用 crontab 每 10 分钟探一次（`scripts/daily_report.php`），只在「到了配置的推送时间且昨日日报还没推过」
  时才动作——这样推送时间改配置就生效，不用改 crontab，也不会每 10 分钟重复推。
- 没有任何启用订阅时，日报照常生成留档，推送结果记「没有启用中的 report.daily 订阅，未推送」。

### 接口（`api.php`）
| act | 方法 | 说明 | 权限 |
|---|---|---|---|
| `daily_list` | GET | 日报留档列表（含关键指标与推送状态）+ 定时配置 | `daily_view` |
| `daily_get` | GET | 单日日报全文（`date`） | `daily_view` |
| `daily_build` | POST | 生成/重生成某日日报（`date`，默认昨日） | `daily_push` |
| `daily_push` | POST | 推送某日日报（`date`） | `daily_push` |
| `daily_setting_save` | POST | 定时配置（`on`/`time`/`note`） | `daily_push` |
| `daily_stats` | GET | 留档数/已推送数/最近日期 + 当前定时状态 | `daily_view` |

页面 `daily.php`：留档列表（日期/接诊/收入/净收入/新增/推送状态/生成人，可查看全文与重发）、定时配置块。
定时脚本 `scripts/daily_report.php`：`--force` 忽略时间判断强制生成推送、`--date=YYYY-MM-DD` 指定日期、
`--no-push` 只留档不推送；crontab 用 `flock -xn` 防重入。

### 验收对应（线上实测）
- 生成：2026-11-30（接诊 2 / 收入 0 / 新增 1）、2026-11-15（接诊 27，其中已完成 25、未完成 2；收入 3600.00，
  费用构成合计 3600.00 与收入一致）、2026-11-20（接诊 23 / 收入 19752.30）；非法日期 → 400「日期格式应为 YYYY-MM-DD」；
  未来日期 → 400「不能生成未来日期的日报」。
- 口径一致：同一天 `daily_get` 的 metrics 与 `report_perf` 的 summary 逐项相同（visits/revenue/reg/new_patients/charge_paid）。
- 推送：建 `report.daily` 订阅（地址为公开页）后推送 → `投递 1 条：成功 1 / 失败 0`，日报行 `push_ok=1`；
  删除订阅后再推 → `subs=0`、记「没有启用中的 report.daily 订阅，未推送」；未生成的日期推送 → 404「先生成」。
- 定时：`php scripts/daily_report.php` 在未到点时报 `skip：未到推送时间（08:30）` 且退出码 0；
  `--force` 强制生成并推送；`--date=... --no-push` 只留档。crontab 已装（每 10 分钟 + flock）。
- 配置校验：`time=8:30` → 400「推送时间格式应为 HH:MM」；`25:00` → 400「超出范围」；合法值保存后 `daily_stats` 的
  `due` 给出「未到推送时间（08:30）」。
- 权限：收费员 `daily_list` 200、`daily_build`/`daily_setting_save` 403「无权限：当前角色不能经营日报生成与推送配置」；
  匿名 401；收费员可打开 `daily.php` 页面（只读）。
- 界面：KPI（留档数/已推送/最近日期/推送时间/定时状态）、留档表（数字右对齐）、详情弹层正文逐行完整、配置块。

### 已知边界
- 推送渠道只有 webhook（站内不弹窗、不发短信、不直连微信）：短信/微信要接第三方网关，先由订阅方转投。
- 日报内容是固定结构（人次/收入/构成/医生榜/库存/待办），不支持按角色定制不同版本。
- 日报不按门店切（连锁场景是全院口径），与开放 API 的边界一致。
- 定时依赖系统 crontab：若 crontab 被清空，日报不会自动生成（页面手动生成仍可用）。
- 费用构成与收入在个别历史行上仍有 ¥20 级别的差（导入数据里 `total_fee` 与分项之和不相等），
  这是源数据问题，日报不修正原始数据，只在口径上保证"未完成就诊不参与构成"。

---

## AI 舌诊与检验结构化

ABC 门诊系统里有「AI 舌诊」和「检验结构化」两档能力。本项目原先对应的是：接诊页两个自由文本输入框（舌质/舌苔）+ 化验单当图片存一句 AI 文本。结果是——**照片在，结构不在**：没法按舌象检索、没法统计哪类舌象多、没法判读哪项检验异常、医生写完还得手抄一遍到病历。

这一项把两条链路补成结构化，口径是「AI 给候选、医生做决定、结果进病历」：

| 环节 | 舌诊 | 检验 |
|---|---|---|
| 录入 | 拍照上传 → 视觉模型出结构化舌象 | 按项目逐项录数值/定性结果（字典下拉带参考区间） |
| 结构化 | 6 个字典字段 + 特征要点 + 证型倾向 + 把握度 | 项目编码/名称/值/单位/参考区间快照/异常档 |
| 医生确认 | 每个字段可改，AI 原始输出留痕（`ai_raw`） | 保存前即时预览判读结果，可逐项改 |
| 落库 | `tongue_dx` | `lab_results` |
| 进病历 | 只写 `opd_records.inspection.tongue_body/tongue_coat`（合并，不覆盖已有面色等） | 追加 `opd_records.notes` 的【检验】段（重写不堆段） |

### 舌象字段字典与"只给倾向"口径

`lib/tongue.php` 的 `tongue_dict()` 是唯一字典（页面下拉、提示词可取值、解析归一三处共用一份，避免三份各写一套）：

| 字段 | 可取值 |
|---|---|
| `tongue_body` 舌质 | 淡红 / 淡白 / 红 / 红绛 / 绛 / 紫暗 / 青紫 / 淡紫 |
| `tongue_coat` 舌苔 | 薄白 / 白 / 白腻 / 白厚 / 黄 / 黄腻 / 黄燥 / 灰黑 / 少苔 / 无苔 / 剥落 / 花剥 |
| `coat_color` 苔色 | 白 / 黄 / 灰 / 黑 / 灰黑 |
| `tongue_shape` 舌形 | 正常 / 胖大 / 齿痕 / 瘦薄 / 裂纹 / 点刺 / 瘀斑 |
| `moisture` 润燥 | 润 / 燥 / 滑 / 干 |
| `vessels` 舌下络脉 | 正常 / 迂曲 / 紫暗怒张 / 细络 |

三条口径，都是为了不让 AI 越界：

1. **证型只给"倾向"**：`syndrome` 一律写「××（倾向）」，配 `syndrome_reason`（依据）与 `confidence`（只能是 较可能/可能/需结合四诊）。舌诊是四诊之一，单凭舌象定证型不成立，所以不给结论。
2. **字典外的值原样保留**：医生/AI 写「淡紫胖大」不在字典里，不悄悄丢掉，而是存原描述并在 `unknown_fields` 里标出来——让医生知道这项没归一，而不是被系统悄悄改了。
3. **规则表兜底但不抢戏**：AI 没给证型时，用 `tongue_hints()` 的舌象→证型对应关系套一个（依据取自《中医诊断学》常见舌象描述，不做引申）。规则只作提示，命中即标「（倾向）」，把握度固定「需结合四诊」。

`tongue_parse()` 的边界处理：取最外层 JSON（模型偶尔会包 markdown 代码块或前后加话）、剥「舌质淡白」这类字段名前缀、字典外值记 `unknown_fields`、无 JSON 抛错由接口转 502。CLI 单测覆盖 5 个边界（前缀剥离 / 字典外值 / 规则兜底 / 无 JSON / 空证型），全部按预期。

### 检验判读四档与危急值

`lab_items` 是项目字典（21 项种子，覆盖血常规/生化/血脂/血糖/炎症/内分泌/电解质），每项带参考区间与危急值。`lab_flag()` 判定顺序固定：**危急低 → 危急高 → 偏低 → 偏高 → 正常**，先撞危急值就不再往下判——因为危急值的意义是"要不要马上处理"，不能被"偏高"盖住。

| flag | 页面 | 摘要 |
|---|---|---|
| `crit_low` / `crit_high` | 行标红 | 【危急】置顶 |
| `low` / `high` | 行标黄 | 列在异常段 |
| `normal` | 正常 | 不进摘要（摘要要能一眼看完） |

几条刻意的取舍：

- **参考区间落快照**（`lab_results.ref_text`）：字典以后调整了，历史记录仍能解释当初为什么判异常。
- **定性项目不做数值判定**：阴性/阳性这类（尿蛋白等）按"阳性=high"处理，原文存 `value_text`，不假装能算区间。
- **字典外项目不拒整批**：允许录字典里没有的项目（按名称存、无区间判读），但在返回里标 `unknown`，让医生知道这项没做区间判断。
- **摘要进病历是追加而非覆盖**：`lab_adopt()` 先用正则把旧的【检验】段整段删掉再写新的，反复写入段落数恒为 1，不会堆成一堆重复段落。

### 接口（`api.php`）
| act | 方法 | 说明 | 权限 |
|---|---|---|---|
| `tongue_stats` | GET | 统计（记录数/已采纳/有证型）+ 字典 + 规则表 + 记录列表（`visit_id`/`patient_id`） | `tongue_view` |
| `tongue_analyze` | POST | 上传舌象照片（`photo`）→ 结构化结果（不落库，前端让医生确认） | `tongue_edit` |
| `tongue_save` | POST | 保存舌诊记录（以提交字段为准，`ai_raw` 留原始输出） | `tongue_edit` |
| `tongue_adopt` | POST | 写入病历（`id`，只合并 `inspection.tongue_body/tongue_coat`） | `tongue_edit` |
| `lab_stats` | GET | 统计 + 类别 + 项目字典 + 结果列表 + 摘要 | `lab_view` |
| `lab_save` | POST | 保存检验（`items` 为 JSON 数组，逐项判读） | `lab_edit` |
| `lab_delete` | POST | 删单条结果（`id`） | `lab_edit` |
| `lab_adopt` | POST | 摘要写入病历（`visit_id`，追加【检验】段） | `lab_edit` |

页面 `tongue.php`（拍照识别 → 医生确认 → 保存 → 写入病历，深链 `?visit=`/`?patient=`）、`lab.php`（录入 + 即时预览判读 + 结果表危急行标红 + 摘要写入病历，深链 `?visit=`/`?patient=`）。迁移 `sql/migrate_tongue_lab.sql`（三表 + 21 条 `lab_items` 种子）。

### 验收对应（线上实测）
- 舌诊识别：真实舌象照片 → 返回完整结构化（淡红 / 白腻 / 白 / 胖大 / 润 / 正常 + 「脾虚湿盛（倾向）」+ `unknown_fields` 为空 + 免责声明），保存后记录落库、`tongue_adopt` 写入 `opd_records.inspection` 为 `{"tongue_body":"淡红","tongue_coat":"白腻"}`。
- 检验判读：录 5 项（WBC 12.3 → high、HGB 90 → low、PLT 20 → crit_low、NEUT 55 → normal、尿蛋白"阳性" → high 且 `unknown=[尿蛋白]`），摘要危急置顶、`crit=[血小板]`；`lab_adopt` 写入 notes 后重复写入段落数仍为 1。
- 参数校验：空 items → 400「至少录一项检验结果」；坏日期 → 400「检验日期格式应为 YYYY-MM-DD」；无就诊无患者 → 400「必须挂到就诊或患者上」。
- 权限：收费员 `tongue_stats`/`lab_stats` 200、`tongue_save`/`lab_save` 403、匿名 401；两页可打开（只读）。
- 界面：舌诊页记录列表正常；检验页表单紧凑（修掉了全局 `input{width:100%}` 把「检验单/日期」拉成整行挤掉同排控件的问题）、默认项为 WBC、数值去尾零、危急行标红。
- 基线：`db.sql`/`sql/schema_baseline.sql` 追加三表到 65 表，`verify.sh` 阈值 65 + 关键表 + 冒烟 `tongue_stats`/`lab_stats` 200，本地与线上均 PASS。

### 已知边界
- 舌诊证型只给倾向，不给诊断结论：需要医生结合望闻问切自行定证。
- 检验字典只有 21 项，且区间是成人通用值：没有按性别/年龄分层（儿童、孕妇区间不同），区间差异大的项目只在 `ref_text` 里写明适用范围。
- 定性项目不做数值判定（阳性即 high），不区分 +/++/+++ 的强弱。
- 舌诊/检验都不按门店切（连锁场景是全院口径），与开放 API、经营日报的边界一致。
- 视觉识别依赖 `$LLM_ENDPOINTS` 配置的模型；模型不可用时不阻塞医生——照片照存，页面提示可先手工填写，回头再识别。

---

## 营销触达（人群筛选 / 批量触达 / 到店归因）

ABC 门诊系统里有「会员营销 / 短信群发 / 客户关怀」一档：选人群、批量发消息、看到店转化。本项目原先只有**逐条随访任务**（一个个打电话、一条条记结果），没有批量触达，也没有"发出去之后有没有人回来"的账。

这一项补三件：人群筛选与预估 → 活动批量触达（多渠道队列 + 逐人留痕）→ 触达后到店归因。

### 人群筛选口径

人群一律用**聚合 SQL** 算（`mkt_audience_sql()`），不把患者明细拉进 PHP 循环——上万患者时后者会把请求拖垮。可筛条件：

| 条件 | 说明 |
|---|---|
| 性别 / 年龄区间 | 年龄按能转数字的记录算（`age` 是 varchar，存"32岁"这类不参与年龄筛选） |
| 会员等级 / 标签 | 标签按模糊匹配 |
| 就诊次数区间 | 含 0 次（从未就诊的人也能筛出来，不用 INNER JOIN 悄悄丢掉） |
| 累计消费区间 | 全部就诊合计 |
| 未就诊天数区间 | 末次就诊距今；只对有就诊记录的人有意义 |
| 仅限有手机号 | 短信/微信渠道的必要条件 |

**预览**（`mkt_preview`）先给命中人数和前 5 人的**逐人渲染正文**——发出去之前能看到到底发给谁、写的是什么，而不是只看到一个"预计 182 人"。

### 渠道与"不假装直连网关"

| 渠道 | 落地方式 | 状态流转 |
|---|---|---|
| 站内信 | 立即送达，患者用**自助查询三要素**能看到（`patient_query.php` 的"诊所消息"卡片，读到即记已读） | queued → sent |
| 短信 / 微信 | 落**待发队列**；出口是导出 CSV 交服务商，或走 webhook 事件 `mkt.batch` 整批推给网关订阅方 | queued → sent（记明"导出交付服务商"/"已推送网关订阅方"） |
| 电话回访 | 生成名单供人工打，打完由页面标记 | queued → sent |

没有直连短信/微信网关，就不假装自己发了：消息停在待发队列，导出或推送之后才标已发，并在目标行写清楚**是怎么发出去的**。无手机号的短信目标直接记 skipped 并写明原因，不让它永远卡在待发里。

### 到店归因

`mkt_attr()` 只认**触达之后**的就诊：对每条已发消息，找 `sent_at` 之后 30 天内该患者的最早就诊，记到店时间、就诊号与消费。触达前的消费不算活动效果——否则老客户的历史消费会把 ROI 撑爆。

状态口径一处细节：到店后目标状态变 `arrived`，而"已发"统计必须含 `arrived`（到店是已发之后的状态）。最初只统计 `status='sent'`，导致归因之后已发数凭空变少、站内信也从患者端消失——已修。

### 自动关怀规则

`mkt_rules` 三条内置规则，可在页面开关、改天数/渠道/文案：

| 规则 | 默认 | 口径 |
|---|---|---|
| 生日关怀 | 提前 7 天、站内信 | 按出生日期月日匹配"今天+N 天"；估算生日（历史导入按年龄推的）也发——库里 371 个生日全是估算值，排除掉就一个都发不出去 |
| 沉睡唤醒 | 90 天、短信 | 90 天未就诊视为需要唤醒 |
| 流失挽回 | 180 天、短信 | 180 天未就诊视为流失，挽回成本最高 |

同一天同一规则不重复生成（按"规则+日期"去重），cron 重跑不会堆活动。自动活动重新执行时**回规则取人**，而不是拿 `audience_json` 当筛选条件——否则生日活动点一次"重跑"会把所有有生日的患者都算进来。

定时脚本 `scripts/mkt_auto.php`（`--dry` 只看不落库、`--kind=` 只跑一条），crontab 每天 09:10 + `flock -xn` 防重入。

### 接口（`api.php`）
| act | 方法 | 说明 | 权限 |
|---|---|---|---|
| `mkt_stats` | GET | 统计（活动/已发/待发/到店率/触达消费）+ 活动列表 + 规则 + 渠道 | `mkt_view` |
| `mkt_preview` | POST | 人群预估（`audience` JSON + `template`）→ 人数 + 样例正文 | `mkt_view` |
| `mkt_save` | POST | 建/改活动草稿（已发过的活动只允许改名与成本） | `mkt_edit` |
| `mkt_run` | POST | 执行：按条件取人 → 逐人渲染落目标（重复执行不翻倍） | `mkt_edit` |
| `mkt_get` | GET | 活动详情 + 目标名单（逐人正文/状态/到店） | `mkt_view` |
| `mkt_cancel` | POST | 取消活动（待发一并作废，已发不动） | `mkt_edit` |
| `mkt_export` | GET | 导出待发队列 CSV（导出即标记已发并写明交付服务商） | `mkt_view` |
| `mkt_push` | POST | 走 webhook `mkt.batch` 整批推网关（无订阅则保持待发，不谎报） | `mkt_edit` |
| `mkt_attr` | POST | 到店归因（默认 30 天窗口） | `mkt_edit` |
| `mkt_rule_save` | POST | 自动关怀规则保存 | `mkt_edit` |
| `mkt_auto` | POST | 立即跑自动关怀（按规则生成并执行） | `mkt_edit` |

页面 `mkt.php`：KPI（活动/已发/待发/到店率/触达消费/近 30 天触达）+ 新建活动（人群网格 + 模板变量 + 预览）+ 活动列表（执行/导出/推网关/归因/取消）+ 详情弹层 + 自动规则配置。患者端 `patient_query.php` 新增"诊所消息"卡片（三要素验证后可见，支持 `?name=&phone=&id_card=` 深链直查）。迁移 `sql/migrate_mkt.sql`（三表 + 3 条规则种子）。

### 验收对应（线上实测）
- 人群：`has_phone=1` → 391 人；`gap_min=90&gap_max=365` → 182 人；空条件 → 393 人；样例正文按模板逐人渲染（"雷婕您好…"）。
- 参数校验：空活动名 → 「活动名称不能为空」；无人命中 → 「按当前条件一个人都没筛到」；坏渠道 → 「渠道不识别：fax」；负成本 → 「触达成本不能为负」；规则坏 kind/天数 900/坏渠道/空文案 各报对应错误。
- 执行：站内信活动 182 条即时送达；**重复执行 made=0、skipped_dup=182**（名单不翻倍、不抛异常）。
- 短信队列：执行后 182 条 queued；无订阅时 `mkt_push` → `subs=0 pushed=0`（保持待发，不谎报）；`mkt_export` 返回 182 行 CSV（含 BOM，Excel 直开不乱码），导出后标记已发并记「导出 CSV 交付服务商」。
- 网关推送：建 `mkt.batch` 订阅后 `mkt_push` → `subs=1 pushed=182`，目标标记「已推送网关订阅方」。
- 归因：对 `gap 1-30` 的 71 条已发消息（发送时间回填到 11-15）→ 到店 55 人、消费 23565.07；对 `gap 90+` 的 182 条 → 到店 0（这些人本就 90 天没来，逻辑自洽）。
- 自动关怀：生日规则（改 31 天以匹配库里 01-01 的占位生日）→ 371 条站内信即时送达；流失挽回 201 条、沉睡唤醒 277 条落待发；**再跑一次全部返回「今天已生成过，跳过」**。
- 取消：`mkt_cancel` 后 201 条待发转 skipped，`mkt_run` 再执行报「活动已取消，不能再执行」。
- 患者端：`patient_query.php?name=…&phone=…&id_card=…` 深链直查 → 显示「诊所消息（1 条）」含活动名/发送时间/正文，下方就诊记录正常；读到即记已读。
- 权限：收费员 `mkt_stats`/`mkt_preview` 200；匿名 401「未登录」；页面 200。
- 定时：`scripts/mkt_auto.php --dry` 输出三条规则命中数；正式执行幂等（今日已生成则跳过），退出码 0。
- 界面：KPI、人群网格（修掉了原来"最多"输入框被挤到下一行、复选框与输入框错位的塌陷）、活动列表状态中文化（不再出现 running/canceled 英文枚举）、规则文案框完整显示。
- 基线：三表追加到 68 表，`verify.sh` 阈值 68 + 关键表 + 冒烟 `mkt_stats` 200，本地与线上均 PASS。

### 已知边界
- 没有直连短信/微信网关：短信/微信停在待发队列，靠导出 CSV 或 webhook 网关订阅方交付（站内信才是真正"立即送达"的渠道）。
- 归因窗口固定 30 天且只认最早就诊一次：同一患者多次回诊只算第一次，不累加。
- 人群筛选不按门店切（连锁场景是全院口径），与开放 API、经营日报一致。
- 生日规则依赖 `birthdate`：历史导入的生日多为按年龄推的占位值（库里 371 条全是 01-01），所以默认 7 天常常命中 0 人；真实生日录入后才有意义。
- 触达成本是手填的（短信按条、站内信记 0），不自动从服务商账单回填。

## 业绩提成（规则 / 月度核算 / 审核发放，2026-12-01）

ABC 有「业绩提成」一档：按项目/人员设提成比例（含阶梯），按月核算到人、审核后发放。本项目此前只有业绩报表（收入多少），没有"这笔收入里谁该拿多少"——提成靠 Excel 手算，人和钱的对应关系不在系统里。

### 口径（与业绩报表同源，可逐项对账）

- **基数来源**：提成基数与业绩报表同一来源——`visits` 中已完成就诊（`status='done'`）的费用构成 `reg_fee/herb_fee/drug_fee/treat_fee`。这样提成基数合计能和报表收入逐项对上，不会出现"报表 8.4 万、提成基数 9.1 万"这种没人解释得清的事。
- **医生计提**：按就诊归属医生（`visits.doctor_id`）归集，姓名走 `dr_doctor_names()`（`users` 表无 name 列、内置管理员不在表里，统一兜底）。
- **收费员计提**：按收费单（`charge_orders.operator`）实收金额归集，`person_id` 记 0（收费单只记了名字，没有 uid）。
- **退费冲减**：就诊 `pay_status='refunded'` 的费用记入冲减、从原归属人身上扣；收费单 `status='refunded'` 同理。明细里基数是"毛额 − 冲减"后的净额，冲减单独留一列，便于对账。
- **阶梯取档**：`tier_json` 按"同一人在本期间该项目上的毛额基数"取档（如中药费单月 5.5 万 → 取 10% 档）；配了阶梯优先于固定比例，没配才用 `rate`。
- **期间口径**：`comm_period_range()` 给 `[月初, 下月初)` 左闭右开区间，与报表、日报一致。

### 状态机

`draft`（待审核）→ `reviewed`（已审核）→ `paid`（已发放），另有 `void`（作废）。

- 不允许跳步：`draft` 直接 `paid` 会被拒（「发放前必须先审核」）。
- 已 `paid` 的期间默认拒绝重算（「重算会改掉已发出去的钱」），确需重算必须带 `force=1`；重算会把状态打回 `draft` 并要求重新审核。
- 重算先删该期间明细再重建（同一期间只有一份结算单，`uk_period` 唯一键，不堆重复）。

### 接口

| 接口 | 方法 | 说明 | 权限 |
|---|---|---|---|
| `comm_stats` | GET | KPI + 结算单列表 + 规则 + 类别字典 | `comm_view` |
| `comm_rules` | GET | 规则列表 | `comm_view` |
| `comm_rule_save` | POST | 新增/修改规则（比例、阶梯、启用、说明） | `comm_edit` |
| `comm_calc` | POST | 按期间核算（`period=YYYY-MM`，`force=1` 允许覆盖已发放） | `comm_edit` |
| `comm_list` | GET | 结算单列表 | `comm_view` |
| `comm_get` | GET | 结算单 + 逐人逐项目明细 | `comm_view` |
| `comm_status` | POST | 状态流转（`to=reviewed/paid/void`） | `comm_edit` |
| `comm_export` | GET | 导出明细 CSV（含 BOM，Excel 直开不乱码） | `comm_view` |

权限：医生可看可改；收费员/药房/前台只读；前台助理可写。页面 `comm.php`：KPI（结算单/待审核/已审核/已发放/累计提成/启用规则）+ 月度核算（期间 + 已发放也重算开关）+ 结算单列表（明细/导出/审核/发放/作废）+ 规则表（比例、阶梯 JSON、启用、说明可改）+ 明细弹层（按人聚合逐项目）。支持 `comm.php?period=2026-11` 深链直接打开该期间明细。迁移 `sql/migrate_comm.sql`（`comm_rules`/`comm_settlements`/`comm_details` 三表 + 5 条种子规则）。

### 验收对应（线上实测）

- 核算 2026-11：基数 84336.47、提成 7006.35、2 人 3 条明细。逐项：中药费 55796.47 → **阶梯取 10%** → 5579.65（62 笔）；挂号费 28530 × 5% → 1426.50（145 笔）；收费员整单实收 10 × 2% → 0.20（1 笔）。明细合计与结算单一致。
- 退费冲减（造一笔 2040.81 的中药费就诊标记 `refunded` 验证后还原）：中药项基数 53755.66 / 冲减 2040.81 / 金额 5375.57，挂号项冲减 200，合计基数 82095.66 / 冲减 2240.81 / 金额 6792.27——逐项与手算吻合；还原后退回 84336.47 / 7006.35。
- 状态机：`draft→paid` 被拒「发放前必须先审核（当前 待审核）」；`draft→reviewed→paid` 通过并记 `reviewed_at/paid_at`；已 `paid` 再核算被拒；带 `force=1` 允许并打回 `draft`。
- 规则校验 6 例：比例 101 →「比例应在 0-100 之间」；阶梯倒序 →「阶梯起点必须递增」；坏 kind →「项目类别不识别」；坏 role →「计提角色只能是 doctor/cashier」；坏 JSON →「阶梯必须是 JSON 数组」；合法保存 200。
- 导出：`comm_export` 返回 `text/csv` 附件、含 BOM（`efbbbf`）、中文表头、3 行明细，金额与接口一致。
- 权限：收费员 `comm_stats` 200 / `comm_calc` 403「当前角色不能提成规则维护与月度核算/审核发放」；匿名 401「未登录」。
- 界面：KPI、核算块、结算单列表（状态中文化，不出现 draft/reviewed 英文枚举）、规则表、明细弹层均目检正常；修掉两处布局问题——阶梯 JSON 与说明输入框过窄导致内容截断（加宽到 340/320px 并给说明加悬停全文）、新增规则行的下拉框占满整行（固定宽度后紧凑成一行）。
- 基线：三表追加到 71 表，`verify.sh` 阈值 71 + 关键表 + 冒烟 `comm_stats` 200，本地与线上均 PASS。

### 已知边界

- **收费员提成早期为 0**：历史数据几乎没有收费单（2026-11 之前只有 1 张 10 元），所以收费员项长期是 0.2 这种量级，属数据现状不是算错。收费单补录后才会有意义。
- **就诊几乎全挂 uid=1**：库里已完成就诊的 `doctor_id` 绝大多数是 1（内置管理员），所以医生提成实际上全归到 admin 名下；多医生真实排班后才会分散到人。
- **不按门店切**：连锁场景下是全院口径，与业绩报表、开放 API、经营日报一致；要按门店拆需要给提成加门店维度。
- **阶梯按项目毛额而非人合计**：同一人多个项目各自取档，不按"该人当月总业绩"合并取档（避免中药费被挂号费拉高档次）。要合并取档需改 `comm_calc` 的取档基数。
- **收费员按名字归集**：`person_id=0`，同名收费员会被合并；收费单补 uid 后才能真正按人。
- **不自动发放**：`paid` 只是状态标记，不打款、不生成银行代发文件；发放凭证靠线下/后续对接。
- **规则保存的字段语义**：`active`/`note` 是可选字段，未传时保留原值（修复过一次"只改比例把规则停用"的误伤：原实现 `(int)!empty($d['active'])` 会把未传的 active 写成 0，导致整项提成消失）。`kind/role/rate` 为必填语义。

## 微诊所微信端（患者自助门户，2026-12-01）

ABC 的「微诊所」是让患者在微信里自助：查自己的就诊记录、处方、诊所消息、预约。本项目原先只有网页版 `patient_query.php`——患者每次都要手动输姓名+电话+身份证三要素，输错一个就查不到，实际没人愿意反复填。

微信端的核心不是"再做一个网页"，而是**不用反复填三要素**：诊所在患者档案里生成一条带凭证的链接，患者点一次（或存进微信收藏）即可长期进自己的记录。

### 凭证机制与安全

- 库里只存 `sha256(明文)`，明文只在生成时返回一次（与 `api_keys` 同一套思路）；列表页永远拿不到明文。
- 凭证是 24 字节随机（48 hex），不含患者 id，猜不出来。
- 有效期可配（30/180/365 天，上限 365，服务端 clamp）；过期即失效，撤销即时生效。
- 每次使用记 `last_used_at/use_cnt`，诊所能看到"这条链接最近用过没有、用了几次"。
- **只授权读自己的记录**，不授权改任何东西。
- 患者端页面把 `?t=` 凭证落到 localStorage 后立刻用 `history.replaceState` 从地址栏抹掉，避免转发链接时把凭证带得到处跑。

### 接口

| 接口 | 方法 | 说明 | 权限 |
|---|---|---|---|
| `wx_login` | POST | 三要素（姓名/电话/身份证）验证通过当场发凭证 | 公开（患者无诊所账号） |
| `wx_my` | POST | 凭凭证读自己的就诊记录（365 天）/处方/消息/预约 | 公开（凭证即身份） |
| `wx_token_make` | POST | 诊所端给患者生成链接（`patient_id`/`days`/`label`） | `wx_token` |
| `wx_token_list` | GET | 该患者的凭证列表（不含明文） | `wx_token` |
| `wx_token_revoke` | POST | 撤销（即时生效） | `wx_token` |
| `wx_stats` | GET | 凭证总数/有效/撤销/近 7 天活跃/涉及患者数 | `wx_token` |

权限 `wx_token`（患者微信端链接发放与撤销）给医生、收费员、药房、前台助理。页面 `wx.php`（移动优先 H5，纯静态 + 接口驱动）：未绑定时三要素绑定卡；已绑定时患者卡片（姓名/性别/年龄/手机脱敏/会员等级/最近就诊 + 就诊次数/消息数/预约数 + 有效期）+ 三个页签（就诊记录/诊所消息/我的预约），支持 `?t=<凭证>` 与 `?tab=msg|appt` 深链。诊所端入口在患者档案页「📱 微信端（患者自助）」卡片（生成/复制/预览/撤销 + 凭证表格）。迁移 `sql/migrate_wx.sql`（`wx_tokens`）。

### 验收对应（线上实测）

- 三要素绑定：邱兰花（64 次就诊）→ 拿到 48 hex 凭证、有效期 180 天、患者摘要正确（手机脱敏 `134****1592`、会员等级「普通」、最近就诊 2026-11-22 09:58）。
- 凭凭证读：`wx_my` 返回 60 条就诊（365 天窗口内，诊断/处方按历史数据实况展示）、消息、预约、有效期说明。
- 凭证失效分因报错：空凭证「缺少访问凭证」、乱凭证「访问凭证无效」、撤销后「该链接已被诊所停用」、过期后「该链接已过期」——四种提示各自对应，患者端能给出不同引导。
- 诊所端生成：`days=999` 被 clamp 成 365；`patient_id` 不存在报「患者不存在或已删除」；撤销后重复撤销报「该链接不存在或已停用」。
- 站内信：给该患者落一条 inbox 渠道消息后，`wx_my` 可见，**第二次读显示已读**（读到即记 `read_at`，患者能看到读没读过）。
- 权限：匿名 `wx_token_list` 401、`wx_login`/`wx_my` 200；收费员 `wx_token_list`/`wx_token_make` 200。
- 界面：绑定页、我的页（患者卡片/指标/有效期/三个页签）、消息页签、预约页签空态、患者档案页凭证卡片均目检正常；修掉两处布局——凭证卡片底部下拉被浏览器默认撑成整行（强制 `width:auto`）、备注框被挤到按钮下方（改为按钮同行 + 备注独立一行）。
- 基线：`wx_tokens` 追加到 72 表，`verify.sh` 阈值 72 + 关键表 + 冒烟 `wx_stats` 200，本地与线上均 PASS。
- 顺带统一：患者就诊摘要/站内信/姓名脱敏/AI 标注去除抽到 `lib/patient_view.php` 单点实现，`patient_self_query` 与微信端共用同一份（原先只网页版有，微信端再写一份必然漂移）。

### 已知边界

- **没有真实公众号/小程序对接**：凭证是"链接 + 本地存储"，靠诊所把链接发给患者（短信/微信手动转发/打印小票二维码位置），不是服务号关注即绑定。要真正对接需要 appid/secret 与网页授权，属于外部凭证依赖。
- **不做二维码**：项目无 vendor（纯 PHP），不引外部库，先给"复制链接"；诊所可自行把链接转成二维码贴在小票上。
- **只读**：患者端不能改任何东西（不能改电话、不能取消预约），取消预约仍走原预约页。
- **同人多条档案只挂最新一条**：历史重复建档（同一身份证多条 patient 记录）时凭证只挂最新那条，避免把同名的另一个人记录混进来。
- **不显示费用金额**：患者端给诊断/处方/医嘱，不给金额（金额口径在收费端，患者看到差异容易追问）。
- **微信 UA 提示是软的**：只判断 `MicroMessenger` 给一条收藏提示，不是微信也能用（普通浏览器打开一样能看）。
- **凭证无自动续期**：过期后要诊所重新发，不做静默续期（避免"链接永久有效"带来的撤销语义模糊）。

## 移动端全角色工作台（2026-12-01）

ABC 的移动端是按角色给「手机上最常干的那几件事」。本项目此前只有接诊页做了手机自适应，收费/药房/前台在手机上要自己找入口、还要在桌面宽表格里翻，等于「能用但不好用」。本项补一层按角色的移动工作台：进来就看到今天该干的活有几件、一键直达，底部固定两个 tab。

### 待办口径（按角色，全部按"今天"算）

| 角色 | 待办项 | 口径 |
|---|---|---|
| 医生 | 待诊 / 就诊中 / 已完成 | 只统计自己名下（`doctor_id`），不串别人病人 |
| 收费员 | 待收费 / 今日实收 | 全院当日；待收费=就诊 `in_visit/done` 且 `unpaid`，实收=当日 `paid` 收费单 |
| 药房 | 待发药 / 库存告警 | 已收费未发药（`charge_orders.status='paid'` 且无 `issued` 发药单）；告警口径与 `stock_alerts` 一致（`stock<=0` 记缺货、`min_stock>0` 且 `stock<=min_stock` 记低库存） |
| 前台助理 | 今日预约 / 候诊中 / 今日建档 | 当日预约（排除已取消）、已叫号/就诊中、当日新建患者 |
| 管理员 | 十项全看 | 上述各项并集 |

原则是不做第二套统计：能直接算的直接算，能复用函数的复用（库存告警与库存页同一口径）。已删除患者一律排除（`patients.is_deleted=0`），否则会把软删病人的待诊算进去。

### 页面与权限

- `m.php`（移动工作台）：顶部身份条（账号/角色/日期）、「今天的活」卡片、常用功能九宫格、底部工作台/我的两个 tab；`?tab=mine` 深链直接打开「我的」（方便收藏到手机桌面）。
- `lib/mobile.php`：`m_todo()`/`m_modules()`/`m_role_cn()` 单点实现，页面只渲染不统计。
- 模块九宫格按权限矩阵 `can()` 过滤，没权限的入口不显示（避免「菜单有、点进去被弹回」）。实测各角色可见模块数：管理员 21、医生 18、收费员 17、前台 12、药房 11。
- 登录即可进，不需要额外能力位；页面只读，不写任何业务数据（点入口去对应页面干活）。
- 导航 `nav.php` 增「📱移动端」入口（放在工作台之后，窄屏也不被溢出遮挡）。

### 界面取舍（0 值项折叠）

初版把十项待办全铺开，管理员全 0 时十张 0 卡把「常用功能」推到屏外，手机上第一屏全是 0，等于没信息。改为：有数的项铺开（红色高亮），0 值项收进「暂无待办的项目（N）」折叠区，展开仍可逐项核对——不藏信息，只是不占首屏。

### 顺带修正（全站导航与工具条）

- **入口可见性**：26 个入口在 1400px 下装不满，原先靠 `overflow-x:auto` 横向滚动——鼠标滚轮不横滚，右侧「审方台账/卫健监管/导出」等于看不见（只有拖动滚动条才发现）。改为换行铺开，入口全可见。
- **sticky 工具条自适应**：导航换行后高度不固定，页面里写死 `top:46px` 的 sticky 工具条会压住导航。导航脚本把实际高度写进 CSS 变量 `--navh`，各页 sticky 改为 `top:var(--navh,46px)`；接诊页窄屏视图切换条改为随内容流排布（原先写死 `top:44px`，换行后压住导航顶部入口点不到）。
- **工具条被撑宽**：日期/搜索框受全局 input 规则影响被撑成整行，把同行筛选按钮挤成竖排单字（收费页「待收费/已收费/已退费/全部」变成一列字，认不出）。统一给 `max-width:180px;width:auto` + 按钮 `flex:none;white-space:nowrap`。

### 验收对应（线上实测）

- 造数（当天）：2 条就诊（1 条 `waiting`、1 条 `done` 未收费）、1 张 `paid` 收费单 88.00、1 条当日预约、1 个当日新建患者。
- 五角色页面数字与 SQL 逐项一致：管理员待诊 2 / 已完成 2 / 待收费 2 ¥246.90 / 今日实收 2 ¥176.00 / 待发药 2 / 今日预约 1 / 今日建档 1；收费员只出待收费与实收（数字同管理员）；药房只出待发药 2 与库存告警；前台只出预约/候诊/建档；医生只出自己名下三项（`doctor_id=3`）。
- 角色过滤：管理员 21 个模块、医生 18、收费员 17、前台 12、药房 11，与权限矩阵一致；无英文枚举、无越权入口。
- 界面：五角色截图目检通过（有数项红色高亮、金额显示、0 值折叠区、九宫格整齐、底部 tab 高亮正确）；`?tab=mine` 深链正常；桌面导航换行后 26 个入口全可见、收费/发药/库存工具条控件不再竖排；接诊页 500px 窄屏导航与视图切换条不重叠。
- 清理：删测试就诊 4 条与 2 张测试收费单、1 条测试预约、1 个测试患者，页面数字归零；`verify.sh` 本地与线上 PASS（无新表，阈值不变）。

### 已知边界

- **只读工作台**：页面本身不写数据，所有动作跳回业务页；不做「手机上直接收款/发药」的二次实现（避免两套逻辑漂移）。
- **不按门店切**：待办是全院口径，多门店场景下不区分当前门店（与桌面收费/药房页现状一致）。
- **无推送与消息中心**：待办是"打开页面时算一次"，没有未读角标、没有 Web Push；手机上不会主动提醒。
- **无离线能力**：未做 PWA，断网打开是空白；也未做下拉刷新（刷新即重算）。
- **库存告警算全院**：不区分药房/库房，也不按品种分类。
- **医生待诊依赖 `doctor_id` 归属**：历史数据里就诊几乎全挂 `uid=1`（管理员），医生登录看到的待诊可能偏少——这是历史数据归属问题，不是本页口径问题。
- **导航换行是取舍**：手机上导航占 3-4 行（约 150px），换来入口全部可见；未做汉堡折叠菜单（需改 DOM 结构，影响 26 个页面，留待后续）。

## 等保（网络安全等级保护 2.0 二级技术要求，2026-12-01）

系统此前只有**业务审计**（`audit_logs`，回答"谁改了病历/谁收了钱"），**安全事件**这一层是空的：谁在什么时候登录失败、从哪个 IP 试的、试几次被锁、口令多久没换、会话闲置多久该退、备份有没有，一概查不到。等保测评第一眼看的就是这几项（身份鉴别 + 访问控制 + 安全审计 + 入侵防范 + 备份恢复）。本项把技术层面补齐，并把自评清单落到页面上——**满足就是满足、部分就是部分，不把"部分满足"写成"满足"糊弄测评**。

### 安全基线（可配置，不写死在代码里）

`sec_config` 存 8 项，改一次不用发版；`lib/sec.php` 的 `sec_defaults()` 给默认值兜底，库里没配也能跑。保存时按范围收敛（`sec_cfg_save`），越界直接报错不落库：

| 键 | 默认 | 范围 | 含义 |
|---|---|---|---|
| `pw_min_len` | 8 | 6~32 | 口令最小长度 |
| `pw_classes` | 3 | 1~4 | 至少几类字符（大写/小写/数字/符号） |
| `pw_expire_days` | 90 | 0~365 | 口令有效期（0=不过期） |
| `pw_history_n` | 5 | 0~20 | 不得重复使用的历史口令条数（0=不校验） |
| `login_fail_max` | 5 | 1~20 | 窗口内失败几次锁定 |
| `login_lock_min` | 15 | 1~1440 | 锁定时长（分钟） |
| `idle_timeout_min` | 30 | 0~720 | 会话闲置超时（0=不超时） |
| `audit_keep_days` | 180 | 30~3650 | 登录审计留存天数（等保二级要求≥6 个月） |

### 口令策略（五道校验，四个改密入口共用一份）

`sec_pw_check()` 依次校验：长度 → 字符类数 → 弱口令黑名单（14 个门诊最常见口令，含本站自己的 `youyibang2026`）→ 不得包含账号名（账号名≥3 位才判，避免短账号名误伤）→ 历史口令不得重复（比对最近 N 条 `pw_history` 的 hash）+ 不得与当前口令相同。`user_save`/`user_reset_pw`/`user_change_pw` 三个入口统一走这一份，管理员重置也受同一策略约束——**不存在"管理员设的弱口令能过、自己改的过不了"这种双口径**。

历史口令只存 `password_hash` 的 hash（不存明文），校验用 `password_verify` 逐条比对；`sec_pw_remember()` 只保留最近 20 条，避免无限增长。改密成功同时写 `users.password_changed_at=NOW()`，口令有效期靠这一列判定（`sec_pw_expired()`），过期时安全中心顶部出黄色提醒条并给出改密入口。

### 登录失败处理与锁定

`sec_login_blocked()` 按**窗口内失败次数**算（`login_lock_min` 分钟内达到 `login_fail_max` 即锁），不按累计次数——否则一次误输攒着，半年后还会莫名被锁。锁定期间不再计数，直接提示「登录失败次数过多，请 N 分钟后再试」；解锁起点取窗口内最早那条失败记录，锁满 `login_lock_min` 分钟自动解。

登录审计（`login_logs`）**失败也记账号不存在的情况**（`username` 照记、`uid=0`），否则猜账号的扫描器在日志里什么都留不下。失败原因分因：密码错误 / 账号不存在 / 已停用 / 被锁定。内置管理员（`admin`，不在 users 表）密码错记「密码错误/uid=1/role=admin」，不误记成"账号不存在"——审计里看起来像账号被删会误导排查。

### 会话闲置超时

`sec_idle_check()` 每次请求刷新 `$_SESSION['last_touch']`，超过 `idle_timeout_min` 即判闲置；由 `config.php` 的 `session_revalidate()` 调用并踢人（`kick_reason(3)` → 清会话 → API 401 / 页面 302 跳登录页 `?off=3`，文案「长时间未操作，会话已退出，请重新登录」）。外面包了 try/catch，安全模块自身出错不打断业务。

踢人时先写一条安全事件再销毁会话：`sec_event(db(), 'sec_idle_logout', '会话闲置 N 分钟，已退出')` 落 `audit_logs`（动作名前缀 `sec_`，审计页可筛）。原先只写会话不写审计，事后只能看到「人走了」，看不出为什么走——等保要求审计覆盖会话结束这类安全事件。

### 等保自评清单（16 项，按实况给结论）

`sec_selfcheck()` 按二级技术要求分 6 组给 16 项结论，每项带**证据指向**（哪个函数/哪张表）与**差距**，评分按"满足 1 分 + 部分满足 0.5 分"折算百分制（不四舍五入到整数骗高分）。实测结论分布：满足 11 项、部分满足 5 项、未满足 0 项（得分 84）。部分满足的都是**环境/制度层面**而非代码层面：

| 分组 | 部分满足项 | 差距 |
|---|---|---|
| 安全审计 | 审计记录防篡改 | 审计表只增不改、病历有哈希链，但表本身无签名/无异地日志，DBA 可直接改库 |
| 入侵防范 | 最小化服务与端口 | 对外仅 80/443/22，但 SSH 端口未改、未限制来源 IP、面板端口未收敛 |
| 入侵防范 | 漏洞与补丁 | 版本现行、PDO 预处理，但无自动化补丁与漏洞扫描 |
| 数据完整性 | 存储保密 | 口令/凭证/密钥只存 hash，业务数据明文入库（依赖库账号与磁盘权限） |
| 安全管理制度 | 制度与记录 | docs/ 与 git 留痕齐全，缺正式的安全管理制度文件（测评要纸质/PDF） |

**口径校准（2026-12-01 实测后修正）**：初版自评把「鉴别信息传输保密」和「传输加密」写成部分满足，依据是「未强制跳转、未下发 HSTS」——这是照假设写的，没实测。实测 `http://youyibang.com/login.php` 得 301 跳 `https://`（ACME 校验路径放行）、`https://` 响应头带 `strict-transport-security: max-age=31536000`，两项都已在位，遂改判满足。同理「会话超时退出未单独记审计」这条差距也已补上：闲置踢人现在写一条 `sec_idle_logout` 安全事件（见下）。自评结论必须按实测给，不按「应该做了」给。

### 数据备份（每日全量 + 完整性校验 + 留存）

`scripts/backup_db.sh`：`mysqldump --single-transaction --routines --triggers --no-tablespaces` → gzip → sha256 → **完整性校验**（解压到临时文件后 `grep CREATE TABLE` 逐表检查 6 张关键表 + 查尾标 `Dump completed`）→ 留存 14 天 → 日志。`--verify` 子命令可复核最近一份，`--list` 列留存清单。crontab 每日 03:20 跑。

校验为什么不用 `gunzip | head -400`：dump 前部是注释/变量/tablespace，看不到表结构，会误报"缺关键表"。必须解压后 grep。

安全中心页面显示最近备份的时间/大小/新鲜度（36 小时内算新鲜）、sha256 与是否校验过——**"备份存在"和"备份可用"是两件事**，页面上分开呈现。宝塔的 `/www/backup/database` 是 700 权限 PHP 读不到，标"存在但不可读"作次要参考；本系统的 `/www/backup/yyb` 是 755 可读。

恢复演练（`--restore-drill`，安全中心可一键跑）：把最近一份备份真的导一遍，跑完清场。两条路径运行时探测——**能建库就走独立库**（`CREATE DATABASE yyb_drill_<ts>` → 原样导入 → 比对 → `DROP`），这才是「独立实例起库」，不碰生产库也不改表名；**无建库权限才回落同库改名**（dump 里表名统一加 `drill_` 前缀，只改行首的 `CREATE TABLE`/`INSERT INTO`/`LOCK TABLES`/`DROP TABLE IF EXISTS`/`/*!40000 ALTER TABLE`，列名与索引名在反引号里但不在行首不会被动到；导回同库既不覆盖生产表又走了一遍「建表 + 灌数据」，跑完按 `information_schema` 生成 DROP 逐表清场，成败都清）。站点账号只有 `youyibang`.*，补 `GRANT CREATE,DROP ON *.*` 需要 root 而 root 密码拿不到，故线上实走回落模式——授权补上后脚本无需改动即走独立库。

**比对基准是「备份文件自己声明的结构」，不是「当前生产库」**。备份是几小时前的快照，期间门诊在跑（新患者/新就诊/新表/新药品），拿当前生产库去比必然有差异，那不是恢复失败而是业务在动——原实现就是这么判的，实测报出「生产 76 / 演练 75」「drug_dict 53 / 50」两项 FAIL。更坏的后果是报告习惯性 FAIL，几次之后就没人看了。改法：结构基准取 `grep -c '^CREATE TABLE'` 于备份原文；数据基准取「备份里有 `INSERT INTO` 就必须恢复出非零行」，备份里本来没数据的表报 `SKIP` 不算失败；生产当前行数只作参考输出并标注「不参与判定」。改后实测全 PASS：备份声明 75 张表全部建出，patients 397 / visits 3256 / opd_records 2705 / charge_orders 1 / users 2 / emr_records 8 / prescriptions 10 / drug_dict 50 均已恢复出数据，演练后无残留。

页面「立即备份」按钮走 `sec_backup_now()`：宝塔 `disable_functions` 禁了 `shell_exec/popen/proc_open/system/passthru`，但**没禁 `exec`**——所以先试 `exec`，回退 `shell_exec`，两个都禁用时明确报"无法调用（cron 备份不受影响）"，不假装成功。判定成功不看脚本输出（成功时脚本只写日志不打印），而是看"最近备份文件是否在 120 秒内更新"。

### 接口（`api.php?act=`）

| act | 方法 | 权限 | 说明 |
|---|---|---|---|
| `sec_stats` | GET | `sec_view` | 概览：今日成功/失败、近 7 天趋势、锁定中账号、当前来源限速状态（`ip_lock`：blocked/fails/left_sec/ip）、口令过期人数、审计存量与留存期、自评汇总、备份状态、异地副本状态（含 `encrypted`/`cipher`/`enc_sha256`） |
| `sec_exposure` | GET | `sec_view` | 端口暴露面盘点：全部监听端口 + 绑定地址 + 占用进程 + 分级判定（public/local/panel/unknown）+ 采集时间；同时返回补丁状态（待更新包数/采集时间/示例包名） |
| `sec_selfcheck` | GET | `sec_view` | 16 项自评清单（分组/条款/结论/证据/差距）+ 汇总评分 |
| `sec_policy` | GET | `sec_view` | 当前安全基线 |
| `sec_policy_save` | POST | `sec_edit` | 保存基线（越界报「「键名」需在 lo~hi 之间」），写业务审计 |
| `sec_login_list` | GET | `sec_view` | 登录审计查询（账号模糊/结果/日期区间，上限 500 条） |
| `sec_login_export` | GET | `sec_view` | 流式 CSV（含 BOM、中文表头） |
| `sec_purge` | POST | `sec_edit` | 按留存期清理登录日志（**只删登录日志，业务审计不删**），返回删除条数并留痕 |
| `sec_backup_now` | POST | `sec_edit` | 页面内触发一次全量备份，返回是否成功/文件/输出尾行 |
| `sec_restore_drill` | POST | `sec_edit` | 页面内跑恢复演练（`--restore-drill`），返回逐行输出；不通过时带 `lines` 说明哪项不一致 |

权限：`lib/perm.php` 加 `sec_view`（管理员、医生）、`sec_edit`（仅管理员）。导航「安全中心」按 `sec_view` 闸门，放在审计之后。

### 实测（线上，2026-12-01）

- 迁移：`login_logs`/`sec_config`/`pw_history` 三表建成、`users` 加 `password_changed_at`、存量账号按 `created_at` 回填、8 条基线种子落库。
- 登录审计：成功/失败分因正确（管理员密码错记「密码错误」、不存在账号记「账号不存在」、已停用分因）；`ghost_probe` 连错 5 次，第 6 次被锁并提示「请 15 分钟后再试」。
- 口令策略六例全报对应错误：弱口令（`12345678`）/含账号名/仅 2 类/合规通过/新旧相同/历史重复；管理员重置同走策略。
- 口令过期：把 `test_cashier` 改密时间回填 100 天前，`sec_stats` 出 `pw_expired=1`，安全中心顶部提醒条正确。
- 日志清理：`sec_purge` 删掉 1 条 200 天前日志，业务审计 87 条不动。
- 导出：CSV 含 BOM 与中文表头，内容与查询一致。
- 权限：收费员 `sec_stats` 403、`sec_policy_save` 403。
- 越界：`pw_min_len=4` 报「「pw_min_len」需在 6~32 之间」。
- 会话超时：把 `idle_timeout_min` 临时改 1，70 秒后 API 返回 401「长时间未操作，请重新登录」、页面 302 跳 `login.php`；`audit_logs` 落一条 `sec_idle_logout`「会话闲置 1 分钟，已退出」（uid/账号/角色/IP 齐全）；测完恢复 30 分钟。
- 传输层：`http://` 请求得 301 跳 `https://`（`/.well-known/` 放行给 ACME）；`https://` 响应头含 `strict-transport-security: max-age=31536000`。
- 恢复演练：`--restore-drill` 通过（备份声明 75 张表全部建出、8 张关键表均恢复出数据、已清场，`information_schema` 无残留 `drill_` 表）；页面一键演练同样通过，收费员调用返回 403。比对基准已从「当前生产库」改为「备份自身声明」——原口径会把正常演练判成 FAIL。
- 备份：root 与 www 两种身份均成功（928KB、校验通过、sha256 生成）；`--verify` 通过；页面「立即备份」成功；crontab 每日 03:20。
- 界面：安全中心桌面/移动截图目检通过（修掉移动版表格被截断、卡片化后行粘连、自评表分组列在卡片化后出现空白标签行三处）。

### 已知边界

- **锁定按用户名不按 IP**：同一 IP 换账号猜不受限；也意味着攻击者可用不同用户名绕过锁定（但每个账号仍受限）。
- **HSTS 未带 includeSubDomains/preload**：跳转与 HSTS 都在位（实测），但子域 `a.youyibang.com` 与「首次访问」仍可能明文一次。
- **审计表无签名、无异地日志**：只增不改 + 病历哈希链 + 链尾锚；DBA 直接改库要靠异地链锚比对（异地副本回执里留存第 N 行哈希，服务器侧比对同一行）才能抓到「连锚一起改/整段重算」；未接第三方异地日志服务。
- **演练是「同库改名导回」**：站点账号无建库权限，验的是「备份能恢复成可查询的数据」，不是「能起一个独立实例」；要独立实例起库得先用 root 建库。
- **备份单机本地**：`/www/backup/yyb` 与站点同机，机器挂了备份一起没；异地副本靠运营者电脑拉取（落地即加密），无对象存储副本。
- **副本加密只覆盖本机那份**：服务器侧备份仍为明文（与数据库同机、恢复演练直接读）；密钥只在运营者电脑（不在备份目录内），密钥丢了副本就打不开，无托管与恢复码；`sec_stats` 对没带加密字段的老回执按明文报，不猜。
- **清理需 cron 触发**：`sec_purge` 不自动跑时登录日志只增不减（留存期是"可清理"而非"自动清理"）。
- **会话超时退出未单独记审计**：踢人只写会话，不写一条"因闲置退出"的安全事件。
- **口令策略只管本系统账号**：SSH/MySQL/面板账号不在其内。
- **端口与补丁数据来自 cron 采集，不是实时**：`scripts/port_scan.sh` 每 10 分钟、`scripts/patch_scan.sh` 每日一次，页面只读状态文件（不在 PHP 里读 `/proc`——站点 open_basedir 不含它且该配置归面板管；也不在 PHP 里跑 `ss`——www 用户看不到进程名）。页面显示采集时间，端口超过 30 分钟未更新报"已过期"。
- **端口判定依赖静态清单**：`sec_port_known()` 里没有的端口会显示"未知服务"，绑全接口记 warn——这是有意的，让人去补清单而不是默默放过。
- **面板与穿透端口未收敛**：8888（宝塔面板）、888（phpMyAdmin）与 frps 那串（7000/7500/8080/8015/8443/2222/2223/2224/19170）仍公网可达，标"需知情"；SSH 端口仍是 22、来源 IP 未限。
- **补丁只采集不自动装**：滚动发行版自动升级可能动到 PHP/MySQL，待更新数（实测 216 个）由人决定装不装。
- **自评是技术自评**：不替代测评机构的现场测评；制度文件（纸质/PDF）仍缺。

## 金额公式单点与一致性自检（2026-12-01）

金额公式统一到 `lib/fee.php`（单条金额含中药剂数、检查治疗按次数、就诊合计、净额、分类口径），接诊保存、处方落库、收费单、收据、处方笺、日结、报表、提成一律调用，不再各写一份。详见 `docs/architecture.md` 第九章。

### 接口

| 动作 | 权限 | 说明 |
|---|---|---|
| `fee_selfcheck` | `report_view` | 库内金额一致性自检：就诊合计与费用构成不符的行数（`visit_mismatch`）、处方表金额与「单价×数量×剂数」重算不符的行数（`rx_mismatch`），附前 20 条明细；`ok` 为真表示无错账 |
| `charge_check` | `report_view` | 收费单快照自检（收款侧）：应收≠明细合计的收费单数（`order_mismatch`，含 `no_items` 标记的无明细裸单）、明细金额≠单价×数量的行数（`item_mismatch`）、已收单 `paid−change_amt≠total` 的行数（`paid_mismatch`），各附前 20 条明细；未收单不查第三项；`ok` 为真表示快照自洽 |
| `appt_check` | `report_view` | 预约与就诊联动自检：就诊已完成但预约仍挂在待诊/叫号/就诊中（`mismatch_cnt`，即联动漏了）、预约日期已过仍挂叫号/就诊中（`dangling_cnt`，跨零点完成那类落在这里）、状态已变但没有 `visit_id` 的旧数据（`unlinked_cnt`）、挂号日期已过就诊仍未完成（`stale_visit_cnt`）。第 ④ 类另给 `stale` 分档明细：`{cnt, bucket:{d1_7,d8_30,d30p}, closeable, voidable, ambiguous, unpaid_reg, rows}`——按病历/处方/已结算收费单三样判据分成「可补完成」「可作废」「判不了」三档，并给出未结算挂号费合计。带 `fix=1` 时先做保守修复（只把「关联就诊确实已完成」的标成完成，一次就诊只修一条预约）再返回修复后的自检结果，`fixed` 为修复条数，修复量大于 0 时写一条 `appt_fix` 审计 |
| `sec_headers_check` | `sec_view` | 安全响应头自检：读本次响应真正发出的头（`headers_list`），逐条比对 `nosniff`/`SAMEORIGIN`/`same-origin`/CSP `default-src 'self'` 的期望口径，返回每组样本的期望/实际/通过与 `sent_count`；`ok` 为真表示四个头都在且口径未退化 |

返回示例（修复后）：

```json
{"visit_mismatch":0,"visit_rows":[],"rx_mismatch":0,"rx_rows":[],"ok":true}
```

自检口径：只查「已有实际费用（`herb_fee+drug_fee+treat_fee>0`）」的就诊。只有挂号费、还没接诊的就诊 `total_fee=0` 属正常（挂号费未结算），不算不一致。

### 修复脚本

```bash
php scripts/repair_fee.php            # dry-run，只报要动哪几行
php scripts/repair_fee.php --apply    # 写库
```

修三类：① 处方表 `total` 与重算不符；② 就诊 `total_fee` 与费用构成不符且已有费用；③ 费用构成全 0 但处方有金额（历史遗留：费用回写功能上线前保存的就诊）。

### 实测

- 造例（中药 7 剂 + 西药 + 输液 + 外治 + 检查 + 治疗）：库内 `total_fee` 574.20、处方表合计 299.20、收费单应收 574.20、收据应收合计 574.20、接诊页合计 564.20（不含挂号费，与接口 `total` 同口径）——六个位置同一数字。改前该例的接诊页合计 560.60、中药小计 0.60（漏乘剂数），收据合计 309.20（漏检查费/治疗费）。
- 自检发现并修复 1 例历史错账（处方 #25：存 104.46，应为 731.22）；修复后自检 `ok=true`，11 月报表收入 84306.47 → 85047.69、提成基数 84336.47 → 85067.69。
- `verify.sh` 线上冒烟新增「金额一致性自检」项，实测 PASS。

### 已知边界

- **自检只覆盖 `visits` 与 `prescriptions`**：收费单 `charge_items` 的逐行金额是建单时按同一公式生成的快照，不随处方变更回溯（改处方后旧单仍是旧金额，需作废重建单）；自检不比对已建单据，避免把"按当时处方开的单"误判成错账。
- **历史错账只修不改口径**：修复脚本只把金额改成公式结果，不推断业务意图（例如某单原本是减免、优惠，仍会被"改回"全额）。修复前先 dry-run 看清单。
- **报表收入与费用构成列求和存在 10 元级差异**：来自「挂号费已收但未接诊保存」的历史行（`total_fee=0`、`reg_fee=10`）。报表收入按 `total_fee` 求和、费用构成按列求和，这类行两边各差 10；属已知口径，不修——修了会把未结算的挂号费算进收入。

## 时钟源单一口径（2026-12-01）

同一张表里 PHP 写的 `date()` 与 SQL 写的 `NOW()`/`CURRENT_TIMESTAMP` 原先各取各的时钟源：PHP 固定 `Asia/Shanghai`，MySQL 取服务器 OS 时区。OS 时区一旦不是 +08，同一笔业务就会一半记 +08 一半记 UTC，差 8 小时且不报错。现已在 `config.php` 的 `db()` 里钉住会话时区为 `+08:00`（`lib/clock.php`），让两边同源。详见 `docs/architecture.md` 第十章。

### 接口

| 动作 | 权限 | 说明 |
|---|---|---|
| `clock_check` | `sec_view` | 时钟源自检：返回 `php_now`、`sql_now`、`sql_session_tz`、`skew_seconds`、`pinned`、`ok`。`ok` 要求 skew 为 0 且会话时区为 `+08:00` |

返回示例（实测）：

```json
{"php_tz":"Asia/Shanghai","php_now":"2026-12-01 13:27:08","sql_now":"2026-12-01 13:27:08",
 "sql_session_tz":"+08:00","skew_seconds":0,"pinned":true,"error":"","ok":true}
```

反证（另开会话设 `+00:00`、不钉时区）：`skew_seconds=-28800`——这项检查确实能抓到 8 小时错位，不是恒返回 0。

### 已知边界

- **钉会话不钉全局**：只影响本系统连接；面板/命令行连同一个库仍是各自时区。
- **只钉时区不钉时钟**：服务器自身时间漂移（NTP 失效）不在本口径内。
- **历史行不回溯**：钉之前写入的行按当时会话时区存储，值不变。

## 响应封装（2026-12-01 统一）

`api.php` 与 `import.php` 的 JSON 响应统一由 `lib/respond.php` 输出，形状固定：

| 情形 | 形状 |
|---|---|
| 失败 | `{"ok":false,"error":"原因"}` + HTTP 状态码 |
| 成功 | `{"ok":true, ...业务字段}` |

改前 `api.php` 的失败只回 `{"error":"..."}`（无 `ok` 字段），`import.php` 回 `{"ok":false,...}`，前端按哪个字段判取决于入口。现两个入口一致；给失败补 `ok:false` 是向后兼容的（按 `j.ok` 判的客户端原本就得到假值）。

例外：自检类接口（`fee_selfcheck`、`clock_check`）的 `ok` 表示「检查是否通过」，`ok:false` 时 HTTP 仍是 200——接口正常返回、检查未通过。打印类接口（`print_*`）输出 HTML，不走 JSON 封装。

## 建档号生成单点（2026-12-01）

建档号（病历号）规则原先在实时建档、表格导入、HIS 历史导入三处各写一份。现统一到 `lib/archive.php`：`OPD` + 患者主键补零到 6 位，三处共用 `archive_assign()`。

| 动作 | 权限 | 说明 |
|---|---|---|
| `archive_check` | `patient_view` | 建档号自检：返回 `empty`（空号）、`duplicate`（重号）、`odd_cnt`/`odd_rows`（与规则不符）、`ok` |
| `csv_guard_check` | `sec_view` | CSV 公式注入防护自检：返回 `policy_ok`（15 组固定样本是否全部命中策略）、`cases`（每组样本的期望/实际/通过）、`risky_patients_cols`（患者姓名/地址/过敏史里以危险字符开头的格数）、`risky_audit_rows`（审计摘要里非纯数字的危险开头行数）、`ok` |

实测：`{"empty":0,"duplicate":0,"odd_cnt":0,"odd_rows":[],"ok":true}`（存量 397 例全部与规则一致）。

`csv_guard_check` 实测：`policy_ok=true`，7 组必须加前缀的样本（`=1+1`/`+86 138`/`-青霉素`/`@朝阳区`/制表符/回车/`=`/`-`）全部命中，8 组必须原样的样本（`-12.50`/`0.00`/`35`/`张三`/空串/`"引号"`/` 55 `）全部保留。反证：摘掉数字白名单后 `policy_ok=false` 且唯一失败样本是 `-12.50`。

`risky_patients_cols` 的判据**在 PHP 侧按解密后的值算**，不是 SQL `LIKE`：`name`/`address`/`allergy` 三列已是密文，密文以 `enc:v1:` 开头，`SUM(address LIKE '=%' OR …)` 永远不命中、会**静默归零**（看上去"没有风险"，其实只是"看不见"）。判据用的就是导出时真正执行的那份规则（`csv_cell_guard`），不是另写一套近似规则——否则"检查通过"与"导出加前缀"会各说各话。实测：把某患者姓名改成 `@测试`，计数由 0 变 1；改回后归 0。

已知边界：自检只报不改——异形号可能是人工指定或外部系统对接留下的，改之前要问过业务。

## CSV 导出通道（2026-12-01 统一）

导出统一走 `csv_cell_line()` 一份转义实现（逐格加引号 + 双引号转义），一次性输出用 `csv_send()`、全库归档用 `csv_stream_start/row/end()`。营销触达、提成明细、登录审计三处原先各用 `fputcsv()`（只在必要时加引号），与其它导出字节口径不一致，已改为走同一通道。

公式注入防护挂在同一转义点内（`csv_cell_guard()`）：以 `=`/`+`/`-`/`@`/制表符/回车开头的格前缀单引号，纯数字（含负号小数）原样保留。八个导出因此全部覆盖，不存在单独某一路漏防。

实测：八个导出（`export_visits`/`export_rx_items`/`export_patients`/`export_charge`/`export_audit`/`sec_login_export`/`comm_export`/`mkt_export`）均为 UTF-8 BOM 开头、逐格引号格式一致；正文含逗号时仍被完整引号包裹；危险开头值全部带前缀、数字未被误判成文本（全通道扫描「引号内单引号+数字」为 0 处）。

已知边界：导出未做 Excel 公式注入防护（单元格以 `=`/`+`/`-` 开头会被当公式），要加需在 `csv_cell_line()` 里统一加前缀。

## 审计日志哈希链（2026-12-01）

### 接口

`api.php?act=audit_chain_check`（权限 `sec_view`）返回审计链完整性：

```
{"total":100,"broken_cnt":0,"broken_rows":[],"tampered_cnt":0,"tampered_rows":[],
 "empty_hash":0,"empty_rows":[],"head_trimmed":false,
 "tail_torn":false,"anchor_last_id":124,"tail_id":124,"anchor_stale":false,
 "sig_ok":100,"sig_bad_cnt":0,"sig_bad_rows":[],"sig_legacy":0,
 "sig_key":true,"sig_key_fp":"0e745a1b","sig_key_fp_saved":"0e745a1b","sig_key_swap":false,
 "ok":true}
```

- `broken_cnt/broken_rows`：断链（`prev_hash` 与上一条行哈希不接，或指向不存在的哈希），明细给 `id/expect_prev/stored_prev`
- `tampered_cnt/tampered_rows`：内容被改（行哈希重算对不上），明细给 `id/created_at/action`
- `empty_hash/empty_rows`：未回填哈希的行
- `head_trimmed`：链头被留存期清理（合法，不影响 `ok`）
- `tail_torn`：尾部被截断（锚比实际链尾更靠后）——哈希链本身查不出删最后一行，靠链尾锚发现
- `anchor_last_id`/`tail_id`：锚记录的链尾与实际链尾，用于核对截断范围
- `anchor_stale`：锚未对齐（锚为 0 或落后于链尾）=保护降级，不算数据损坏，不影响 `ok`
- `sig_ok`/`sig_bad_cnt`/`sig_bad_rows`：行签名（HMAC-SHA256，密钥在库外文件）核验通过/不符的行数，不符明细给 `id/created_at/action`
- `sig_legacy`：签名功能上线前的老行（无签名，合法，不当篡改）
- `sig_key`/`sig_key_fp`/`sig_key_fp_saved`：当前密钥指纹与建档时指纹（8 位），用于区分「换钥」与「被改」
- `sig_key_swap`：换过密钥（签名不符占全部已签名行，或指纹与建档不符）
- `ok`：断链、篡改、空哈希、尾部截断、**签名不符**五项全 0 才为真（`sig_legacy` 与 `sig_key_swap` 不影响 `ok`，但 `sig_key_swap` 会让 `sig_bad` 计数上升）

### 写入侧

`audit_write()` 写 `prev_hash`/`row_hash` 双哈希 + `row_sig` 行签名（HMAC-SHA256，密钥来自 `/www/backup/yyb_keys/audit.key`，站点根之外、0640 + 属组 www；取不到密钥时 `row_sig` 留空=降级为未签名行，不挡业务）。口径为 `sha256('v1|uid|username|role|action|target_type|target_id|visit_id|patient_id|summary|before_json|after_json|diff_json|ip|created_at' . '|' . prevHash)`，首条以 `sha256(EMR_SEED.':audit-chain')` 起链。唯一实现 `lib/audit.php`。

### 脚本

- `sql/migrate_audit_chain.sql`：加两列与索引，`information_schema` 判断 + `PREPARE/EXECUTE` 幂等。**先跑迁移再部署带链代码**。
- `sql/migrate_audit_anchor.sql`：建链尾锚表 `audit_chain_anchor`（单行），幂等。
- `scripts/backfill_audit_chain.php`：存量回填，默认 dry-run 只读，`--apply` 才写；只补空不修错，复跑补 0 条；无论是否需要回填都会把锚对齐到当前链尾。
- `sql/migrate_audit_sig.sql`：加 `row_sig` 列与密钥指纹表 `audit_key_meta`，`information_schema` 判断幂等。
- `scripts/audit_sign_backfill.php`：存量行补签，默认 dry-run，`--apply` 才写；只补空不重签（重签会把「改了行但没改签名」悄悄抹平）。

### 实测

回填 98 行后 `ok=true`；真实写入新行 `prev_hash` 接上上一条 `row_hash`，且锚随写入推进到新 id；反证改内容报 `tampered_cnt=1`、删中间行报 `broken_cnt=1`、删链头报 `head_trimmed=true` 且 `ok` 不变、删最后一行报 `tail_torn=true` 且 `broken_cnt=0`、整表清空报 `tail_torn=true`、锚落后报 `anchor_stale=true`，各自恢复后回 `ok=true`。`verify.sh` 第 11 组静态检查 + 线上冒烟「审计链完整性自检」「链尾锚已对齐」。

### 已知边界

- 删掉**最后一行**已由链尾锚覆盖（`tail_torn`）；残留风险只剩「连锚一起改」——锚与审计表在同一台库，有库权限者可同时改两者，要防得靠异地备份比对。
- 不防有库权限的人把整段历史行哈希重算一遍（链仍自洽）——这一层由行签名补上：密钥在库外，重算哈希也签不出对得上的 `row_sig`（实测改行并重算哈希：链 `tampered=0`，签名 `sig_bad=1 ok=false`）。
- 签名防的是「改库的人」，不防「拿到 root 的人」（root 能读密钥文件）；也不防删行（删行靠 `broken` 与链尾锚）。密钥丢了老行签不上，自检报 `sig_legacy` 而不是篡改。
- 自检只报不改：断链/篡改是事实陈述，修不修、怎么修由人定。

## 预约与就诊联动（2026-12-01）

### 原实现的问题

`finish_visit` 标记预约完成时按「手机号 + `visit_date = CURDATE()`」匹配，既没读 `appt_walkin` 接诊时写回的 `visit_id`，日期取的又是「今天」。三个后果：

1. **跨零点**：23:50 挂号、00:10 点完成，`CURDATE()` 已是次日、预约日期是昨天，条件永远不成立——预约悬在「就诊中」，横幅一直显示有人正在就诊，预约完成率也算错。
2. **同手机号一天两条预约**：按手机号更新会把没接诊的那条也标成完成。
3. **旧数据**：`visit_id` 是后加的列，加之前接诊的预约没有关联，靠关联认不出来。

### 改法

1. 先按 `visit_id` 精确标记——那是「这一条预约」的凭据。
2. 只有当这条就诊**根本没有关联预约**（`SELECT COUNT(*) FROM appointments WHERE visit_id=?` 为 0，患者直接挂号没走预约）才回退按手机号匹配，且日期取 `DATE(v.registered_at)`（就诊自己的挂号日期）而不是 `CURDATE()`。这道闸必须有：光靠「回退段只挑 `visit_id IS NULL` 的」拦不住——同手机号没关联的那条照样会被带走。

### 自检与修复

`api.php?act=appt_check`（权限 `report_view`）返回四类：`mismatch_cnt`（就诊已完成但预约未完成＝联动漏了）、`dangling_cnt`（日期已过仍挂叫号/就诊中）、`unlinked_cnt`（状态已变但没有 `visit_id` 的旧数据）、`stale_visit_cnt`（挂号日期已过就诊仍未完成，只报不修）。`fix=1` 先做保守修复再返回修复后的自检结果：只把「关联就诊确实已完成」的标完成；旧数据按「同手机号 + 就诊日期＝预约日期」唯一对上一条已完成就诊时才修，同一 (手机号,日期) 只修一条（一次就诊只对应一条预约）；修复量大于 0 写一条 `appt_fix` 审计。

### 实测（线上）

- 旧口径反证：`visit_id=6546` 的就诊按 `visit_date=CURDATE()` 匹配预约数为 **0**——这就是原实现漏联动的直接证据。
- 跨零点：构造 2026-11-30 23:50 挂号的就诊，当天 12-01 17:28 完成 → 关联预约（id 78）变 `done`；同手机号同日另一条未关联预约（id 79）仍 `pending`（闸生效）。
- 无关联回退：2026-11-29 23:40 挂号、无关联预约的就诊完成后 → 该日预约（id 80）按挂号日期匹配成功变 `done`。
- 真实存量：11-13 三条就诊早已完成、预约却悬了 18 天（id 51/52/54）被修复，并补写 `visit_id`；剩余 4 条（id 3/22/74/75）关联的就诊确实没完成，只报不修——不把没点完成的强行标完成。
- `verify.sh` 第 14 组静态检查（先按 visit_id 标记／不得再用 `CURDATE()`／回退取挂号日期／必须有「无关联才回退」闸／自检与修复唯一实现／修复只动已完成就诊）+ 线上冒烟「预约联动自检」。本地与线上均 `RESULT: PASS（0 项失败）`。

### 已知边界

- 就诊本身挂起（挂号日期已过、就诊仍未完成，实测 23 条）只报不修——是患者没看完还是没人点完成，得人看。
- 存量旧数据的修复靠「同手机号 + 日期 + 已完成就诊」推断，没有原始凭据；一条就诊最多认领一条预约。

## 患者重复建档合并（2026-12-01 晚）

### 接口

| act | 方法 | 权限 | 参数 | 返回 |
| --- | --- | --- | --- | --- |
| `patient_dup_scan` | GET | `patient_view` | `limit`（默认 200，上限 500） | `groups[]`（`key_type`/`key`/`confidence`/`ids`/`patients[]`/`note`）+ `stats` + `ref_tables` |
| `patient_merge` | POST | `patient_edit` | `keep_id`（保留）、`merge_id`（被并） | `keep_id`/`src_id`/`moved{表:条数}`/`conflicts{表:条数}`/`filled[]`/`allergy_appended`/`sealed_card`/`before`/`after` |

`confidence` 只有两档：`high`（姓名+手机完全相同，或身份证相同）与 `mid`（同名异号）。同号异名不进候选——线上 337 个手机号里有 39 个是一家人共用的，按号合会把一家人合成一个人。

### 合并口径

- 改挂 22 张带 `patient_id` 的业务表（清单单一实现在 `lib/merge.php` 的 `patient_ref_tables()`）。
- **审计日志不改写**：`audit_logs.patient_id` 进了行哈希（`audit_row_hash`），改一下整条链就判错。合并另写一条 `action=patient_merge` 审计，前后值 + 改了哪些表。
- 唯一键冲突（`member_cards`/`mkt_targets`/`patient_family`/`patient_tag_links`）先删源档案里"目标已有"的行再改挂；会员卡两边都有时不合并卡，源卡封存并在 `sealed_card` 报出来。
- 档案资料只做"目标为空才补"；过敏史两边都有内容且不同时两份都留。首末就诊时间取并集。
- 源档案软删除、note 写「已并入 #目标ID」——已软删的不能再并一次（幂等闸门）。
- 全程一个事务，出错整体回滚。

### 错误返回

`缺少档案 ID` / `保留档案与被并档案是同一个，不用合并` / `保留档案 #X 不存在` / `被并档案 #X 不存在` / `被并档案 #X 已软删除，先恢复再合并`。

### 页面入口

`patients.php` 的「🔍 重复档案」按钮；深链接 `patients.php?dup=1` 直接打开面板。每组勾选保留哪份后点「合并到所选档案」，确认框写明改挂范围与"审计日志不动"的理由。

### 实测（线上）

- 扫描：硬重复 1 组（身份证相同、姓名不同）、待确认 4 组（同名异号），与直接查库结果一致。
- 合并：`moved={visits:1,followup_tasks:1,patient_tag_links:1}`、`conflicts={patient_tag_links:1}`；过敏史追加；`sealed_card=null`；二次合并被拒。
- 审计链 `ok=true broken=0`；清理后 37 号就诊数回到 60，测试档案 0 残留。
- `verify.sh` 第 20 组十项静态检查，在线组顺延为 21/22/23。本地与线上均 `RESULT: PASS（0 项失败）`。

### 已知边界

- 不自动合并：硬重复在真实数据里是 0，"看起来一样"不等于"是同一个人"；同名异号到底是换号还是撞名，程序判断不了。
- 姓名错字、换号没留旧号、身份证为空的人找不出来，只能人工搜。
- 新增带 `patient_id` 的表必须同步 `patient_ref_tables()`，否则那张表的记录会留在被并档案上。
- 审计不改写，所以按 `patient_id` 查审计时合并前的记录仍挂在被并档案 id 上，查"这个人全部审计"要查两个 id。
- 恢复源档案只适用于"合错了要拆回来"，拆回来需要手工改挂，没有自动反向合并。

## 病历正文存储加密（2026-12-02）

病历正文在库里是密文（`records.content_md` / `emr_records.content_md`，AES-256-GCM，前缀 `enc:v1:`）。接口口径不变——**对外一律返回明文**，解密在服务端完成，调用方不需要知道存储形态：

- `act=poll` 的 `record.content_md`：明文；密钥取不到时返回占位 `［密文无法解密］`（不返回空串，避免被当成"病历被清空"）
- `act=validate` / `act=export` / `act=ask` / `act=record`：均按明文解析与展示
- `act=emr_versions` 的 `len` 是**明文**字数；解不开时给 `-1`（不是 0，0 会被误读成"空病历"）
- `act=verify_emr`：先解密再算哈希（链口径仍是明文），新增 `undecryptable` 计数；解不开的行只核链接、跳过内容哈希，`reason` 会写成"链完整，但有 N 条版本解不开（密钥问题，不是篡改）"

写入侧：`act=record_save`（走 `emr_save_draft`）与 `act=record`（AI 生成）都落密文；`content_hash` 仍按明文计算，所以加密不改变链口径。密钥文件 `/www/backup/yyb_keys/data.key`（站点根之外、0640 + 属组 www）。存量迁移 `scripts/crypt_backfill.php`（默认 dry-run，`--apply` 才写，幂等）。

## 门诊病历自由文本存储加密（2026-12-02）

`opd_records` 的主诉、现病史、过敏史、体格检查、诊断、医嘱六列在库里同样是密文（同一套 AES-256-GCM、同一把密钥）。接口口径仍然不变——**对外一律返回明文**：

- `act=get_opd`、`act=patient_visit_detail`、`act=patient_visits`、`act=patient_profile`、`act=print_opd`、`act=print_dispense`、`act=export_ofd`、`act=queue`、`act=patient_hist`：读点逐处解密，调用方拿到的是原文
- 解不开时给占位 `［密文无法解密］`（不给空串，空串会被当成"医生没写"）
- `act=analytics_overview` 与 `act=patient_profile` 的 `diagnosis` 病种统计：**聚合在服务端 PHP 里做**（密文没法 `GROUP BY`），返回结构不变（`d`/`c`/`f`），口径与原 SQL 式子一致（取第一行、取"（"之前、trim）；解不开的行跳过，不参与分组
- `act=followup_layers` 的「慢病失访」人群：改筛派生列 `dx_chronic`（写入时按明文诊断算的 0/1），不再对诊断做 `REGEXP`——密文里搜关键词永远搜不到，人群会静默变空

写入侧：`act=save_opd`、HIS 导入、CSV 导入都走 `clinical_enc_fields()`，同时写派生列 `dx_chronic`；**派生列必须与诊断同一次写入**，改诊断而派生列不跟，人群口径会悄悄偏。导入查重指纹按明文计算（拿密文算会对不上，同一行会被重复入库）。存量迁移 `scripts/clinical_backfill.php`（`--dry-run` 预演，幂等，只迁明文）。

边界：JSON 列（望诊/检查/治疗/四诊勾选/牙位图）仍是明文——它们要被 `json_decode` 消费；处方明细与患者标识（姓名/手机号/身份证）也仍明文。

## 手机号存储加密与盲索引（2026-12-03）

`patients.phone` 与 `patients.contact_phone` 在库里是密文（同一套 AES-256-GCM）。接口口径不变——**对外一律返回明文**：解密在取数层单点完成（`lib/fetch_decrypt.php` 按列名白名单在 `fetch()`/`fetchAll()` 时解密），所以 `patient_list`、`patient_get`、`patient_profile`、`patient_visits`、`followup_list`、`charge_list`、`decoction_list`、`member_search`、`queue`、`wx_my`、开放 API `patients.list`/`patients.get` 等所有读点拿到的都是原文，调用方不需要知道存储形态。

### 检索口径（关键）

手机号不能再用 `LIKE` 比密文，所以检索走盲索引，**对外语义不变**：

- `act=patient_list&q=138`、`act=member_search&kw=138`、`act=followup_list&kw=138`、`act=charge_list&kw=138`、`act=decoction_list&kw=138`、`r=patients.list&kw=138`：仍然返回"号码里含 138 的人"，前缀/尾号/中间段都能搜；实现上是 `phone_idx` 子串盲索引（HMAC）查出的患者 id 清单，再与姓名/建档号/身份证等条件做 OR
- 查询串里**没有数字**时，电话这一路不参与匹配（不影响其他字段的匹配结果）
- 1~2 位数字（如 `13`）走全表解密过滤——索引里不存这么短的串（存了几乎人人命中，白占空间）
- 超过 11 位（带国家码 `8613800138000`）同样走全表解密过滤

### 等值口径

三要素匹配不再比明文：`act=wx_login`、`act=patient_self_query` 的 `name+phone+id_card` 改按整号盲索引列 `phone_h` 比对；导入查重（`lib/importer.php`、`scripts/import_his.php`）与预约对档（`lib/appt.php`）同理。

### 写入侧

`act=create_patient`、`act=patient_admin_save`、`act=patient_ext_save`、`act=patient_update`、HIS/CSV 导入、合并补录都走 `phone_fields()`（号码密文 + `phone_h` 同一次写入）并 `phone_index_sync()` 重建子串索引。**号码与索引必须同次写入**：只写号码不写索引，检索按新号搜不到（不报错，表现为"改完号还搜旧号"）。

存量迁移 `scripts/phone_backfill.php`（`--dry-run` 预演、幂等、只迁明文）。迁移脚本用 `phone AS phone_raw` 别名取原始存储值——取数层会顺手解密，不起别名就分不清"已是密文"和"还是明文"。

### 边界

- 姓名与身份证已于同日加密（见下节「姓名与证件号存储加密」）；简拼检索仍走 `py_abbr`（拼音库只有简拼，这一列明文）
- 预约表 `appointments.phone`、营销名单 `mkt_targets.phone` 是加密副本（各自独立加密，不是主档明文）
- 盲索引只泄露"哪些患者共用同一段数字"，不泄露号码本身
- 密钥丢失 = 手机号列全部变成占位 `［密文无法解密］`（与病历同一风险）

## 病历结构化列存储加密（2026-12-03）

`opd_records` 的望诊 `inspection`、检查 `auxiliary_exam`、治疗 `treatments`、四诊勾选 `tcm_checklist`、牙位图 `dental_chart` 五列在库里是密文（同一套 AES-256-GCM）。**接口口径不变，对外一律返回明文 JSON**：

- `act=get_opd`、`act=patient_visit_detail` 的 `record` 里，这五列仍是**可直接 `JSON.parse` 的明文 JSON 串**（不是数组、不是对象）——与加密前形态完全一致，前端不需要改动
- `act=print_opd`、`act=print_dispense`、`act=export_ofd`、患者端视图（`patient_query.php` / `wx.php` 共用 `lib/patient_view.php`）展示的也是明文
- 解密在业务读点完成（`clinical_dec_row()` / `clinical_dec_json()`），**不在取数层白名单**：这五列是整份取、由业务代码解码，不像手机号那样被多处 SQL 做检索

### 写入侧

`act=save_opd` 把五列同一趟过 `clinical_enc_fields()` 加密后落库；`tongue_adopt`（舌诊采纳）先解回明文 JSON 再合并舌质/舌苔、写回时重新加密——**不解密就写回会把整份望诊覆盖成空对象**（`json_decode` 拿到密文失败 → `?: []` → 面色、舌质全丢）。

非法 JSON 在写入前就被挡掉（给 NULL，不写坏列）；空值给 NULL 而不是 `"{}"`/`"[]"`，保持"没填"与"填了个空对象"的区别。

### 迁移与类型

四列原先是 MySQL `json` 类型，`json` 列校验内容合法性，**密文不是合法 JSON，写不进去**（报 `Invalid JSON text`）。所以加密的前提是先把列类型换成 `text`：`sql/migrate_clinical_json.sql`（幂等，按 `information_schema.DATA_TYPE` 判断）。

存量明文行由 `scripts/clinical_backfill.php` 迁移（`--dry-run` 预演、幂等、只迁明文、自动完成类型变更）。

### 边界

- 姓名/身份证已于同日加密（见下节「姓名与证件号存储加密」）
- 加密后这五列不能做库内检索（当前没有"按望诊/牙位检索"的需求）
- 解不开时返回 `{"_error":"［密文无法解密］"}`——**是能解码的占位对象**，页面不会崩；但望诊/牙位会"看着是空的"，这是有意的（让人知道是密钥问题，不是医生没录）
- `opd_templates` 的同名列是医生模板，保持明文

## 处方明细存储加密（2026-12-03）

`prescriptions.items` 在库里是密文（同一套 AES-256-GCM），**接口口径不变，对外一律返回明文**。这一列与第四十七章的五列有一个关键区别：它的解密放在**取数层白名单**（`lib/fetch_decrypt.php`），不在业务读点。

为什么区别对待：`items` 有二十余处消费点（收费构造、发药单、代煎单、门诊打印件、OFD 导出、患者端、模板套用、历史处方、处方 CSV、收费重算、修复脚本），逐个加解密的失败模式是"漏一处就把密文流给用户"，而且**不报错**——只表现为"这张处方是空的"或"金额算成 0"。放取数层，覆盖按构造保证：任何走 PDO 的取数（含 `$pdo->query()`，实测同样走 `ATTR_STATEMENT_CLASS`）都必然解密。

### 读侧口径

- `act=get_opd`、`act=patient_visit_detail`、`act=print_opd`、`act=print_dispense`、`act=charge_preview`、`act=export_ofd`、`act=export_rx_items`、`act=decoction_get`、`act=decoction_print`、`act=patient_visits`、`act=patient_profile` 返回的都是明文药名
- 形态与加密前完全一致：`items` 仍是**可直接 `JSON.parse` 的明文 JSON 串**（不是数组），前端不需要改动
- 解不开时返回 `[{"name":"［密文无法解密］","qty":0,"price":0}]`——**是能解码的占位数组**，页面不崩、收费不多算（qty/price 为 0）；但处方会"看着是一味假药"，这是有意的（让人知道是密钥问题，不是医生没开药）

### 写入侧

`act=save_opd` 的处方 INSERT 过 `rx_items_enc()`：合法 JSON 数组规范化后加密，空/非法给 NULL，已密文幂等返回。

**取数层会顺手解密，所以谁把取出的明文直接写回去，库里就留一条明文行。** 任何直接写 `prescriptions.items` 的代码必须过加密单点。存量明文由 `scripts/rx_backfill.php` 迁移（`--dry-run` 预演、幂等、只迁明文、自动完成类型变更、核对金额合计不变）；脚本必须用别名取原始值（`items AS items_raw`），否则取数层已解密，判 `crypt_is_enc()` 永远为假。

### SQL 侧的重要变化（会静默坏功能）

**加密列不许在 SQL 里做内容判断。** `items` 换成密文列后，`enc:v1:…` 不是合法 JSON，`JSON_LENGTH()` 对它返回 **NULL**——`IS NOT NULL AND JSON_LENGTH(items)>0` 整体变 NULL，**有药的处方被判成没药**。表现是代煎候选单空白、开代煎单回"该就诊没有饮片处方"，不报错、不写日志。

判断"这张处方有没有药"改走单点：

```php
function rx_items_has_sql(string $col = 'items'): string {
    return "{$col} IS NOT NULL AND {$col} <> '' AND {$col} <> '[]'";
}
```

`decoction_candidates`（`act=decoction_candidates`）与 `decoction_save` 两处都引它。`JSON_LENGTH`/`JSON_EXTRACT`/`LIKE`/`LENGTH`/排序在加密列上一律失效，只能判"空/非空"。

### 迁移与类型

`items` 原先是 MySQL `json` 类型，密文不是合法 JSON 写不进去（报 `Invalid JSON text`）。`sql/migrate_rx_crypt.sql` 幂等把它换成 `text`（按 `information_schema.DATA_TYPE` 判断）。

### 不加密的同名列

`rx_templates.items`（医生自己的常用方）与 `member_packages.items`（卡项说明文本）**不加密**——不是患者数据。三张表同名列不同义，解密按"带 `enc:v1:` 前缀才解"判断，明文原样返回，不会被误伤。

### 边界

- 姓名/身份证仍明文
- `doses` 与 `total` 保持明文：`total` 要参与 `SUM` 汇总（工作汇总/日报/收费统计），加密会让 SQL 聚合失效；金额本身不泄露病情
- 加密后 `items` 不能做库内检索（"开过黄芪的患者有多少"需搬 PHP 聚合或落药名盲索引）
- 绕过 `rx_items_enc()` 手写 SQL 会留明文行（`crypt_status()` 的 `rx_plain` 会报出来，回填脚本跑一次可修）
- 密钥丢 = 全占位假药行

## 审计记录防篡改：库外锚点与内容禁改（2026-12-03）

审计链与行签名解决的是"事后查得出"，这一项补"当场/就地"两层。

### 库外锚点（`act=sec_stats` 的 `audit_anchor` 字段）

链尾哈希写成站点根之外的签名文件（`/www/backup/yyb_keys/audit_anchor.json`，HMAC-SHA256，密钥同 `audit.key`），并与库内锚、实际链尾三方比对。`sec_stats` 返回：

```json
{"audit_anchor": {"ok": true, "state": "ok", "msg": "库外锚点与库内锚、实际链尾三方一致（第 166 行，140 行记录，锚定于 …）",
                  "file": {"last_id": 166, "rows": 140, "ts": "…"},
                  "db": {"last_id": 166, "last_hash": "…"},
                  "tail": {"last_id": 166, "last_hash": "…"}}}
```

三种结论**分开报**，不要把"保护降级"和"被改了"混成一个红叉：

| `ok` | 含义 | 典型 `state` |
| --- | --- | --- |
| `true` | 三方一致 | `ok` |
| `false` | 有篡改迹象 | `file_ahead`（尾部被截）、`sig_bad`（文件被改/换钥）、`hash_mismatch`、`db_behind`/`db_ahead`（连锚一起改） |
| `null` | 无法比对（保护降级） | `no_file`、`unsigned`、`file_behind`（有写入但没锚定） |

安全中心 KPI「审计库外锚点」显示状态与锚定信息；巡检台账「审计库外锚点」项每日自动核对。

### CLI

```bash
php scripts/audit_anchor.php --write           # 初始化/校准锚点（写入路径也会自动锚定）
php scripts/audit_anchor.php --verify          # 核对三方（退出码 0 一致 / 1 不一致 / 2 无法比对）
php scripts/audit_anchor.php --verify --json   # 机器可读
php scripts/audit_anchor.php --sync            # 把库内锚对齐到实际链尾后再写库外锚
php scripts/audit_anchor.php --write-if-stale  # 只在"锚落后"时补写（cron 用；不一致不补，留着让人看见）
```

### 内容禁改

`audit_logs` 的内容列（`uid/username/role/action/target_*/visit_id/patient_id/summary/before_json/after_json/diff_json/ip/created_at`）在数据库层**拒绝 UPDATE**，报 `ERROR 1644 … audit_logs 只增不改`。放行的只有 `prev_hash/row_hash/row_sig`（链与签名维护列，回填脚本要用）。要改历史事实必须显式 `SET @yyb_audit_allow=1`。

迁移：`sql/migrate_audit_immutable.sql`（幂等，`DROP TRIGGER IF EXISTS` 后重建）。**必须用 mysql 客户端跑**（触发器体含 `DELIMITER` 与 `BEGIN…END`，PDO 不认），且需要 `log_bin_trust_function_creators=1`（MySQL 开 binlog 时建触发器要求，已在 `/etc/my.cnf` 配置）。

### 边界

- 文件与密钥仍同机，root 两个都改仍能瞒；彻底解决要独立日志服务器（等保三级建议，二级非必需）
- 内容禁改是"拒绝改"不是"改不了"：有 UPDATE 权限的人都能显式放行；恶意篡改仍由链+签名+库外锚兜
- 锚点文件"落后"是常态（网页写入没锚上时），属保护降级，cron 每日补写

### 补丁与漏洞口径（`act=sec_stats` 的 `patch` 字段）

补丁状态由 cron 每日采集（`scripts/patch_scan.sh` → `/www/backup/yyb/patch_state.json`，站点根之外），页面只读文件。字段：

```json
{"patch": {"scanned": true, "at": "2026-12-03 07:30:18", "os": "CentOS Stream 9",
  "total": 0, "samples": [], "core_total": 0, "core": [],
  "updateinfo": 0,
  "cve_pkgs": 0, "cve_total": 0, "cve_samples": [], "sec_pkgs": [],
  "biz": {"php": "8.2.33", "nginx": "1.30.4", "mysql": "5.7.44", "panel": "11.8.0"},
  "note": "安全补丁已打齐（未发现未打 CVE；全库待更新 0 个功能更新）"}}
```

- `updateinfo`：仓库有没有安全公告元数据。**0 = 没有**（本机仓库是 OpenCloudOS 9 镜像，`repodata` 不带 updateinfo）。此时 `dnf check-update --security` 恒报"无安全更新"，是缺数据不是真干净——**不要拿它的结论当判定**。
- `cve_total` / `cve_pkgs`：**未打 CVE** 的个数与分布包数。口径是 RPM changelog 差集（可更新版 changelog 的 CVE 集合减已装版的），只读包自带记录，不需要 updateinfo、不需要联网漏洞库。全量扫全部待更新包，不设"安全敏感包"白名单（白名单会漏报：实测白名单外的 `mysql-common`/`rsyslog`/`bind-libs` 各有 1~6 个未打 CVE）。
- `sec_pkgs`：明细，每项 `{"n":包名,"i":已装版本,"a":可更新版本,"cve":个数,"cves":[…]}`。同一 CVE 会在多个子包（固件包、vim 子包）里重复出现，`cve_total` 按唯一号计数，两者不相等是正常的。
- `biz`：业务组件的**真实二进制版本**。这四个不在 dnf 体系内（宝塔源码编译，`rpm -q php nginx` 报未安装），dnf 计数永远不含它们；升级路径是面板/源码，不是 `dnf`。
- 采集失败不写假数据：保留上一份状态并在 `/var/log/yyb_patch.log` 记 FAIL，页面按"过期"处理。

判定口径：`ok=true` 仅当 `cve_total=0` 且采集未过期——**不再按"待更新总数为 0"判**（滚动发行版永远有功能更新，按总数判会永远"部分满足"，那个结论没有信息量）。

**已知边界**：changelog 只覆盖厂商写明的 CVE，没写进变更记录的漏洞看不到（没有联网 CVE 库比对、没有扫描器，等保二级不强制）；内核新版本装完要重启才生效；PHP 8.2 上游安全支持到 2026-12-31、MySQL 5.7 上游 2023-10 已停更，到期只能升大版本；仍然不自动装（本机是 OpenCloudOS 9.6 滚动更新的发行版，`dnf upgrade` 可能连带动到 PHP/MySQL），cron 只报不装，装不装由人在窗口里定。

## 姓名与证件号存储加密（2026-12-03）

`patients.name`、`patients.id_card`、`patients.contact_name`（紧急联系人姓名）在库里都是密文（同一套 AES-256-GCM）。**接口口径不变，对外一律返回明文**：解密在取数层白名单（`lib/fetch_decrypt.php`）完成，列名白名单含 `name`、`id_card` 与 join 别名 `patient_name`，所以 `patient_list`、`patient_get`、`patient_profile`、`patient_visits`、`followup_list`、`charge_list`、`decoction_list`、`member_search`、`queue`、`wx_my`、开放 API 等所有读点拿到的都是原文。

### 检索口径（关键，语义不变但实现换了）

姓名/证件号不能再用 `LIKE` 比密文（密文里没有原文片段，一条都命中不了），所以走盲索引，**对外语义不变**：

- `act=patient_list&q=李`、`act=followup_list&kw=李`、`act=charge_list&kw=李`、`act=decoction_list&kw=李`、`act=member_search&kw=李`、`r=patients.list&kw=李`：仍然返回"姓名里含这个片段的人"；全名、单字（常只输一个姓）、中间片段都能搜——实现上是 `name_idx` 子串盲索引（HMAC，1~6 字全部子串、单字也索引）查出的患者 id 清单，再与其他条件做 OR
- 证件号同理（`id_idx`，4~18 位数字子串）：`330102`（地区码）、`9999`（后四位）都能搜；**3 位以下的片段走全表解密过滤**（索引不存这么短的串）
- 超过 6 字的查询串走全表解密过滤（索引只索引前 6 字，少数民族长名的情况）
- 空查询串时这一路不参与匹配（不影响其他字段的匹配结果）
- **排序**：`act=patient_list&sort=name` 改为按 `py_abbr`（拼音简拼）排，同简拼按 id 兜底。密文排序等于随机序，而拼音库只有简拼、没有全拼，所以是"按简拼序"不是"按拼音序"

### 等值口径

- 三要素匹配（`act=wx_login`、`act=patient_self_query`）改按 `name_h=? AND phone_h=? AND id_h=?`（整值盲索引）比对——`WHERE name=?` 对密文永不命中，患者自助查询会永远回"未查询到匹配记录"
- 导入查重（`lib/importer.php`、`scripts/import_his.php`）的 `WHERE name=?` 改 `name_h=?`
- 重复建档扫描（`act=patient_dup_scan`）改按 `name_h`/`id_h` 分组：按密文分组会把同一个人拆成 N 组（AES-GCM 每次 IV 不同，同一个名字每行密文都不一样）。`id_card<>''` 判空改 `id_h<>''`（密文永远非空，判断恒真）

### 写入侧

`act=create_patient`、`act=update_patient`、`act=patient_admin_save`、`act=patient_ext_save`、`act=appt_walkin`（预约转接诊建档）、HIS/CSV 导入、合并补录都走 `name_fields()` / `id_fields()`（密文 + 整值盲索引同一次写入）并 `name_index_sync()` / `id_index_sync()` 重建子串索引。**密文与索引必须同次写入**：只写密文不写索引，检索按新名搜不到（不报错，表现为"改完名字还搜旧名"）；改名时索引先删后插，旧子串必须清掉。

取数层会顺手解密，所以**读出来是明文、写回去也必须是密文**——谁把 `patient_get` 拿到的明文直接 `UPDATE` 回去，库里就留一条明文（页面上看不出来）。

### 迁移与列宽

`sql/migrate_name_crypt.sql`（幂等）+ `db.sql` v9 块：`name varchar(50)→varchar(255)`、`id_card varchar(20)→varchar(255)`、`contact_name varchar(50)→varchar(255)`，加 `name_h`/`id_h`（char(32)）与 `name_idx`/`id_idx` 表。**加密不是改值，是换长度**：密文约 60~90 字符，原列宽装不下，不改长度写入直接报 `Data too long for column 'name'`。

存量迁移 `scripts/name_backfill.php`（`--dry-run` 预演、`--check` 自检、幂等、只迁明文），用 `name AS name_raw` 别名取原始存储值（取数层会顺手解密，不起别名就分不清密文与明文）。对账脚本 `scripts/t_name_sem.php`：拿全表解密过滤当真值，逐例比对盲索引检索结果（59 例，任何一例不一致即退出码 1）。

### 不加密的同名列

`drug_dict.name`、`patient_tags.name`、`clinics.name`、`disease.name`、`appointments.name`、`cases.patient_name`（姓名快照）、`rx_templates.name` 都是明文，靠"带不带 `enc:v1:` 前缀"区分——明文原样返回，不会被误伤。

### 边界

- 预约/叫号表（`appointments`）的姓名与号码已于 2026-12-03 加密（整值盲索引撑等值比对）
- 患者档案自由文本（过敏史/既往史/家族史/血压/职业/住址/备注）与代煎收件信息已于 2026-12-04 加密，见下节「患者档案自由文本与代煎收件加密」
- 盲索引只泄露"哪些患者共用同一段字符/同一段号码"，不泄露原文
- 密钥丢失 = 姓名/证件号列全部变成占位 `［姓名密文无法解密］` / `［证件号密文无法解密］`（与病历同一风险）
- 索引是重建式维护：绕过 `name_fields()` 手写 SQL 会留下"密文新、索引旧"的错位，`scripts/name_backfill.php --check` 与巡检「加密覆盖面」能查出来

## 密钥可读性诊断（2026-12-03）

加密字段在页面上能不能读出来，取决于**当前进程读不读得到密钥**，而不是"密钥文件存不存在"。这两种情况在代码层面长得很像（都是 `is_file()` false 或读不到），在症状上却完全不同：前者是"从没建过、首次使用会生成"，后者是"文件内容完好、只是这个进程进不去"——后者会让全站加密字段一起变成「［密文无法解密］」，而接口 200、加密统计数字全绿。

### 为什么不能只看 `crypt_ready()`

`crypt_ready()` 返回布尔值，只答"能不能用"。读不到时它返回 false，看不出原因。而且它有一个更隐蔽的盲点：**它反映的是调用进程的权限**。`verify.sh` 的线上段与 cron 巡检都以 root 跑，root 读什么都成功，所以它们永远看到"密钥正常"——而真正做解密的是 php-fpm 的 www。

### 诊断口径

`lib/crypt.php` 的 `crypt_key_perm()` 返回四选一的 `verdict`：

| verdict | 含义 | 典型修法 |
|---|---|---|
| `ok` | 目标用户读得到 | — |
| `dir_blocked` | 文件在，但目录缺 x 位，目标用户穿不过去 | 目录 `0711`（可穿越、不可列） |
| `file_blocked` | 目录穿得过、文件在，但文件读不到 | 文件 `0640` + 属组 web 用户组 |
| `missing` | 目录穿得过、文件确实不存在 | 首次使用会自动生成 |

**判定顺序是先判目录穿越性再判文件。** root 能 `stat` 到任何文件，所以"按 www 视角"时若用 stat 的成败去猜，会把 `dir_blocked` 误判成 `ok`。正确做法是按目标用户的 uid/gid 算穿越性（属主位 / other-x / 组 x 逐一比），穿不过就直接报 `dir_blocked`。

**要能换用户视角。** 函数带 `asUid/asGid` 参数；`crypt_key_perm_web()` 是封装版，自动取 `www` 的 uid/gid。巡检、`verify.sh` 线上段、安全中心 KPI 都走封装版，于是 cron 里的巡检也能替 web 进程回答"你读不读得到"。

### 接口与页面

- `act=sec_stats` 的 `crypt.key_perm` 字段返回 `path/dir/dir_mode/file_mode/dir_owner/file_owner/readable/verdict/hint`，**不含密钥内容**
- 安全中心「密钥可读性」KPI 按 `verdict` 显示：非 `ok` 一律 `danger`，并把路径、目录位、文件位、属主与修法一起显示出来
- 巡检「加密覆盖面」项按 web 视角判，非 `ok` 报 `bad`（此前按巡检自身视角判，root 永远 ok，等于没判）

### 修复

`scripts/fix_key_perm.sh`：三条约束缺一个就解不开——目录 `0711`、文件 `0640` + 属组 `www`、属主仍是 `root`。带 `--check`（只检查，不合规退出码 1）与幂等修复模式，修完按 web 视角自验。

**注意脚本自身的坑**：`stat -c '%a'` 输出八进制串（`640`），直接 `$(( fmode & 040 ))` 会按十进制算（640 & 32 = 0），把每个文件都判成"缺组读位"。必须 `$(( 8#$fmode & 040 ))`。

### 边界

- 密钥与库同机：防"拿到库的人"不防 root
- 诊断只报"谁读不到、该改什么"，不报"谁改的"——权限变更的追根靠 `stat` 的 ctime 与宝塔操作日志
- `missing` 与 `dir_blocked` 在 `stat` 层面长得一样，区分完全依赖穿越性计算；如果目标用户不存在（非宝塔环境），封装版退回当前进程视角

## 预约/叫号表加密（2026-12-03）

`appointments` 的 `name`/`phone`/`id_card` 三列改为 AES-256-GCM 密文入库，配套三列整值盲索引 `name_h`/`phone_h`/`id_h`。**这张表不建子串索引表**——预约侧没有模糊检索需求，全部查询都是等值。

### 为什么这张表也加密

前几轮的取舍是"当日工作单，加密会拖垮排队等值比对"，留了明文。实测它并没有当日清理：48 条预约最早一条在三周前，姓名与号码长期在库。病历、处方、姓名、号码都锁上之后，这张表成了唯一还敞着的副本。

### 等值口径（四个动作必须走盲索引）

| 动作 | 条件 |
|---|---|
| `appt_book`（网上预约去重） | `name_h=? AND phone_h=? AND visit_date=?` |
| `appt_import_commit`（批量导入去重） | 同上 |
| `appt_admin_book`（代录预约去重） | 同上 |
| `appt_mine` / `wx_appts`（查历史/我的预约） | `name_h=? AND phone_h=?` |

**为什么必须两列一起比**：盲索引是确定性 HMAC，同名的两个人 `name_h` 完全一样（实测两条测试预约的 `name_h` 都是 `e70ac565…`）。只比 `name_h` 会把同名不同人判成重复预约；只比 `phone_h` 会把一号多人的家庭号判成同一人。

### 写入侧

`name_fields()`/`phone_fields()`/`id_fields()` 返回 `['密文本体', '整值索引']` 成对字段，**必须在同一条 INSERT/UPDATE 里写入**。分两次写会出现"名字改了、索引还是旧名"的错位：检索按旧名命中、页面显示新名，看起来像"改不了"。

空值口径：空串加密后仍是空串、索引也是空串（`name_h('') === ''`），与加密前的空值语义一致。

### 读侧

零改动。取数层 `lib/fetch_decrypt.php` 的白名单已含 `name`/`phone`/`id_card`，同一份密文在这张表里同样自动解密——预约列表、叫号台、大屏、短信提醒、患者端全部照旧。

**但读侧不报错不等于写侧没错。** 页面显示正常只能证明"读得出来"，证明不了"比得上"——验收必须逐点实测四个比对动作。

### 迁移与列宽

`sql/migrate_appt_crypt.sql`：三条 `MODIFY` 到 `varchar(255)`（原 `varchar(50)/varchar(20)/varchar(20)` 装不下 71/59/71 字符的密文，不做这步写入直接报 `Data too long`），三个索引列与三个索引走 `information_schema` 判断、可重复执行。

存量回填 `scripts/appt_backfill.php`：`--dry-run` 只报数、`--check` 自检、密文原样保留不重算、解不开跳过并报数。别名取原始值（`name AS name_raw`）才能分辨"已是密文"与"仍是明文"。

### 边界

- 这张表没有 `patient_id`，靠姓名+电话匹配档案；同名同号不同人会被当成同一人（历史设计，加密未改变）
- 索引是确定性哈希：看得出"两条是不是同一人"，看不出是谁——盲索引的固有代价
- 微信端 `wx_appts()` 从 `patients` 读的是明文、比的是密文表，必须先转索引；`wx.php` 顶部已显式 `require_once` 姓名/号码两个库（此前靠 `api.php` 的加载顺序，单独引用会撞 undefined function）

## 营销名单加密（2026-12-03）

`mkt_targets` 的 `name`/`phone`/`content` 三列改为 AES-256-GCM 密文入库。**这张表不建盲索引**——判重键是 `(campaign_id, patient_id)`，没有一处 SQL 拿这三列做等值或 `LIKE` 检索。

### 为什么正文也要加密

正文是按模板渲染后的整段话，模板里的 `{姓名}` 渲染出来就是真名（"某某您好，您已 251 天没来调理了"）。只加密 `name` 列而不加密 `content`，库里照样写着这个人叫什么——**加密了列，没加密那句话**。

### 写入侧

三处写入（手动建活动、自动活动回规则、跳过行）统一走 `name_enc()`/`phone_enc()`/`crypt_enc()`。跳过行（无号码无法发送）同样加密：`skipped` 的行留在名单里，"没号码"不改变"他是谁"。

### 读侧

零改动，只把 `content` 加进取数层白名单。`messages.content` 是 AI 对话文本、不带密文前缀，走同一个白名单是空操作。加白名单列之前必须盘同名列——否则下一次"某个明文列突然变占位符"的故障找不到原因。

### 迁移与列宽

`sql/migrate_mkt_crypt.sql`：`name`/`phone` 到 `varchar(255)`、`content` 到 `text`。正文 600 字的密文 base64 后约 840 字符，`varchar(600)` 装不下——同一项里同时撞上"换长度"和"换类型"两种。

存量回填 `scripts/mkt_backfill.php`（`--dry-run`/`--check`、密文原样保留、解不开跳过报数）。

### 顺带修掉的一个隐藏故障

`mkt_audience_sql()` 里 `"cnt $op ?"` 配 `$op = 'cnt>='`，拼出 `cnt cnt>= ?`——按就诊次数/消费金额筛选人群时直接 500（`SQLSTATE[42000]`）。这个错从功能上线起就在，只是那两个输入框一直空着、空着就不拼这段 SQL。**"从来没被填过"的条件等于从来没被测试过。**

### 边界

- 正文解密后仍含姓名（内容本身如此）
- 代煎收件信息（`receiver`/`receiver_phone`/`address`）仍明文：`receiver` 参与 `LIKE` 检索，加密它要建子串索引，而该表只有 1 条数据

## 会员卡项全生命周期（2026-12-02）

补齐会员工作台的"出口"动作。金额与状态判定全在 `lib/member.php`，接口只做参数校验、审计与错误翻译。

### 新增动作

| act | 权限 | 参数 | 说明 |
| --- | --- | --- | --- |
| `member_refund` | member_edit | patient_id, amount, method, note | 余额退款。记 `kind=refund` + 支付方式；累计充值不回退、累计消费不动 |
| `member_pkg_refund` | member_edit | order_id, note | 卡项退卡。按购买快照价 × 剩余次数比例退款回余额，回冲累计消费，置 `refunded`，写 `PKGR{id}` 流水 |
| `member_pkg_extend` | member_edit | order_id, days, note | 卡项延期。起算点 `max(原有效期, 今天)`，剩余次数>0 时过期卡复活为 `active`，写 `PKGE{id}` 流水 |
| `member_pkg_save` | member_edit | id(0=新增), name, price, items, times, valid_days, active | 卡项字典维护。缺键取原值，只影响之后购买 |
| `member_export` | member_view | patient_id(可空) | CSV 流水导出。单卡带卡号/患者/电话；不带 patient_id 导出近 1 年全量（上限 2 万行） |

### 口径

- **退款金额只能服务端算。** 用购买时快照价 `member_package_orders.price`，不用字典现价；按剩余次数比例 `floor(price×remain/total×100)/100`，向下取整到分。
- **退卡要回冲累计消费。** 购买时整笔计入 `total_consume`，退款后按退款额回冲，否则累计消费永远大于实际消耗。
- **注销是结清动作。** `member_status` 的 `closed` 要求余额为 0 **且** 无生效卡项；顺序是先退余额、再退卡项、最后注销。
- **过期卡不退**，剩余次数作废（特殊处理走 `member_adjust` 并在备注写明）。
- **改价不改已购**：已购订单存名称/价格/次数快照，字典改价只影响之后购买。
- **导出必须自带关联列**：单卡导出同样 join `member_cards`/`patients`，否则卡号/患者/电话三列全空。

## 会员台账与规则设置（2026-12-02）

### 新增动作

| act | 权限 | 参数 | 说明 |
| --- | --- | --- | --- |
| `member_list` | member_view | kw, level, status, bmin, bmax, sort, page, size | 台账筛选/排序/分页。`status=none` 表示未开卡；`sort` 走白名单（balance/points/recharge/consume/recent/id），非法值回退默认 |
| `member_setting_save` | member_edit | points_rate, points_value | 积分规则。只影响之后的消费与兑换，已发出的积分不重算 |
| `member_remark` | member_edit | patient_id, remark | 会员备注（≤200 字），审计记 before/after |

### 口径

- **合计只统计当前筛选结果**，不是全库。
- **关键词匹配复用盲索引**（`member_kw_filter`）：姓名/号码加密后 LIKE 失效，卡号仍走 LIKE。
- **规则改动不追溯**：返积分比例与折算比例只作用于之后的动作。

## 会员卡维护（2026-12-02）

| act | 权限 | 参数 | 说明 |
| --- | --- | --- | --- |
| `member_level_set` | member_edit | patient_id, level, note | 等级手工调整。必须写原因；只进审计不写流水 |
| `member_reissue` | member_edit | patient_id, note | 挂失补卡。生成 `M{pid}R{n}` 新号、旧号作废，不动余额/积分/卡项 |
| `member_pkg_uses` | member_view | order_id | 卡项核销明细（时间、核销后已用次数、操作人、备注） |

### 口径

- **等级只升不降**：充值自动判定低于当前等级时保留当前等级，人工调高的等级不会被充值降回去。
- **核销明细与次数更新同事务**：分开写会出现"次数扣了明细没留"。
- **补卡只换号**：一人一卡唯一键下不能新增行；新号逐号查重，旧号释放。
- **等级变动不写流水**：流水是钱账，等级不动钱；历史看审计。

## 患者档案自由文本与代煎收件加密（2026-12-04）

`patients` 的过敏史 `allergy`、既往史 `past_history`、家族史 `family_history`、血压 `blood_pressure`、职业 `occupation`、住址 `address`、备注 `note`，以及 `decoction_orders` 的收件人 `receiver`、收件号码 `receiver_phone`、收件地址 `address`、备注 `remark`、作废原因 `cancel_reason`，共十二列改为 AES-256-GCM 密文入库。**接口口径不变**：所有读点经取数层白名单自动解密，对外一律返回明文，前端零改动。

**这批列不建盲索引**：它们不参与任何 `LIKE`/`ORDER BY`/`GROUP BY`/聚合，加密不改变任何查询语义。这是与手机号/姓名那批最大的不同——那批加密必须先解决"加密后那批 SQL 全失效"，这批没有这个前提。

写入侧口径：建档、`patient_admin_save`、`patient_ext_save`、`update_patient`、并档补录（`merge.php`）、代煎开单/改单/发货/作废全部过 `crypt_enc()`；一次写七列的那处用 `crypt_text_fields()` 按列名整批加密（位置参数里逐个调用，错位不报错、漏一个就留一条明文）。空串不加密（`crypt_enc('')` 返回 `''`），所以"清空该字段"照旧可用。

### 列宽

密文长度 = 7 + base64(28 + 明文字节)，原宽度装不下。迁移脚本 `sql/migrate_free_text_crypt.sql` 按"该列原宽度全填满"的最坏情况加宽：

| 列 | 原宽 | 现宽 |
| --- | --- | --- |
| `patients.allergy` / `note` | 500 | 768 |
| `patients.past_history` / `family_history` | 1000 | 1400 |
| `patients.blood_pressure` | 20 | 96 |
| `patients.occupation` | 50 | 128 |
| `patients.address` | 200 | 400 |
| `decoction_orders.receiver` / `receiver_phone` | 40 / 20 | 128 |
| `decoction_orders.address` / `cancel_reason` | 255 / 200 | 400 |
| `decoction_orders.remark` | 500 | 768 |

不做这一步，写入直接报 `Data too long for column`——实测第一轮迁移 12 列里有 4 列（最窄的四列）全部失败。

### 存量迁移

`scripts/free_text_backfill.php`（`--apply` 写入，默认 dry-run，幂等、逐行单列 UPDATE）。**不要整行重写**：整行重写会把同一行里别的列（已解密的号码/姓名）一起写回去，那些列有自己的密文，一不留神就变回明文。迁完脚本会复核"剩余明文行数"并据此返回退出码。

### 边界

- **不配盲索引**，因此也不支持"按过敏史筛人群""按住址筛片区"这类 SQL 侧过滤：要么在 PHP 侧解密后过滤，要么另建索引。
- **加密后不许再对这些列做 SQL 运算**。目前唯一一处是 `csv_guard_check` 的风险计数，已改成 PHP 侧按解密后的值算（见上）。
- **未加密的自由文本**：`patient_family`（家庭成员）、`followup_logs.note`（随访记录）、`therapy_logs`、`insurance_settlements` 等表仍是明文。
- 密钥丢失 = 这十二列全部变成占位 `［密文无法解密］`（与病历同一风险）。

## 会员维度消费/充值趋势与沉睡会员分析（2026-12-04）

会员页此前只回答"此刻"：这张卡余额多少、上次什么时候来。新增两个接口回答经营方向问题——预收款是在进来还是在出去、谁卡里还有钱却很久不露面。

### `member_trend`
- 权限 `member_view`；`months` 取 1–36，默认 12。
- 月份骨架由 PHP 按当前年月往前推生成（键 `YYYY-MM`），SQL 只做按月聚合，返回后按骨架逐月填充——**缺月补 0**，不会因为某月没有流水就跳过（跳过会把"空了半年"画成"连续两个月"）。
- 不用 SQL 递归 CTE：线上跑 MySQL 5.7，`WITH RECURSIVE` 不一定可用；PHP 生成骨架不依赖数据库版本。
- 口径：`recharge` 取 `amount` 原值，`consume` 取 `-amount`（消费流水记负数）；`net_out = consume - recharge`，正数表示该月在吃存量；`ratio = sum_consume / sum_recharge`，由汇总算，不逐月四舍五入后再除。
- 线上实测（测试卡造数）：2026-06 充值 500、2026-05 消费 100、2026-09 充值 1000、2026-10 消费 200、2026-11 充值 300 → 逐月返回值与之一致，汇总 1800/300、比值 16.7%；其余月份为 0 且出现在骨架里。

### `member_dormant`
- 权限 `member_view`；`days` 默认 90（1–3650），`limit` 默认 200（1–500）。
- 只取 `status='active' AND is_deleted=0`，且**确有"已付未取"**（`balance>0` 或存在未过期、还有剩余次数的 `active` 卡项）：冻结/注销是已处置状态，不算沉睡；余额和次数都没有的卡也不欠客户什么。
- `last_consume` 取 `kind='consume'` 里**排除 `ref LIKE 'PKG%'`** 的最大时间：买卡项那条 consume 是从余额扣款，不是到店消费——不排除的话，一年没来只买了张卡的人会被判成刚消费过。
- 从未消费的卡也算沉睡，返回 `days_gap = null`——页面显示"从未消费"，**不能显示成 0 天**（0 天会被读成"刚来过"）。
- 名单按余额 + 卡项折算价值降序，附 `balance`（沉睡余额合计）、`all_balance`（正常卡余额合计）、`share`（占比）、`pkg_times`/`pkg_value`（未核销次数与折算金额）、`reason`（`balance`/`pkg`/`both`，页面据此显示"有余额/有次数/余额+次数"）。
- **只看 `balance` 与卡项次数，不看 `points`**：积分不构成预收款负债，并进金额会让"沉淀了多少钱"失去意义。
- 线上实测（造数）：旧口径（未排除 `PKG` 流水）`cnt=0`——三张测试卡全被买卡流水判成刚消费过；修复后 `cnt=5`，`reason` 覆盖 `both`(余额 20+9 次)/`pkg`(余额 0+5 次)/`balance`(余额 300)，`pkg_times=28`、`pkg_value=2544`，`days_gap` 全为 `null`。

### `member_pkg_exposure`
- 权限 `member_view`；`soon_days` 取 1–180，默认 30。
- 三档分开报：可用（`active` 且未过期，`valid_until` 为空视为长期有效）、`soon_days` 天内到期且还有次数、已过期未用完（`status='expired'` 且 `times_total>times_used`）。
- 折算金额按 `price/times_total × 剩余次数`，是估值不是退款承诺——只用于排序与估量级。
- 已过期未用完的次数单列一档而不并进"未核销"：那部分已经作废，叫醒他也做不了了，但要说得出浪费了多少。
- 线上实测（造数）：`orders=4`、`patients=4`、`times=28`、`value=2544`、`expiring=4`、`expiring_times=28`、`expired_times=4`、`expired_value=384`，与造数逐项吻合。

### 边界
- 趋势只到月粒度；日粒度需按 `member_logs.created_at` 另查（365 根柱子反而看不出方向）。
- 沉睡口径已扩到"余额或未核销次数"（第六十四章），过期未用完的次数不计入 `pkg_left`——那部分在 `member_pkg_exposure` 里单列。
- `member_logs` 已有 `(kind,created_at)` 与 `(card_id,created_at)` 索引，月级聚合与最近消费查询都有覆盖。

## 患者隐私剩余四列加密（2026-12-04）

第六十二章。随访记录内容、随访任务原因、家属备注、会员流水备注——四列此前全为明文，合计 469 行。接口口径不变：写入时加密入库，读出时由取数层解密，调用方拿到的仍是原文。

### 列宽对照（不做迁移会报 `Data too long for column`）
| 列 | 原宽 | 现宽 |
|---|---|---|
| `followup_logs.note` | 500 | 2560 |
| `member_logs.note` | 500 | 2560 |
| `followup_tasks.reason` | 200 | 512 |
| `patient_family.note` | 100 | 1024 |

迁移脚本 `sql/migrate_residual_text_crypt.sql`，建库脚本 `db.sql` 已同步。`family_link` 的备注输入侧加了 200 字截断（原来无上限，1024 也装不下任意长文本）。

### 写点（六处，全部加密）
- `followup_log`、`followup_close`：随访记录备注。
- `fu_close_on_arrive`：到诊自动闭环备注。
- `fu_scan`：随访任务原因（`fu_reason()` 的输出）。
- `family_link`：家属备注。
- `member_write_log` 与开卡：会员流水备注（含硬编码的"开卡"）。

### 读点
- `family_get` → `members[].note` 明文。
- `followup_list` / `followup_patient` → `reason`、`note` 明文。
- `member_get` → `logs[].note` 明文。

取数层白名单按列名加 `reason`（`note` 已在列），同名明文列（`import_rows.reason`）靠 `enc:v1:` 前缀区分，原样返回不误伤。

### 边界
- `relation`（配偶/父/母…）不加密：枚举值要做等值比较与反向映射，加密会把逻辑废掉，且"有个父亲"本身泄露的信息远小于备注。
- `cases.patient_name`/`cases.chief_complaint` 仍是明文：早期演示模块（`index.php`/`case.php`）的表，与正式病历不是同一套，已不在主流程上。
- `audit_logs.summary` 保持明文：审计摘要要能被人读、被外部核对，这是设计取舍。

## 自评证据与覆盖面一致性检查（2026-12-04）

第六十三章。等保自评清单是手写文案、覆盖面是库里实况，两者原先没有任何机制绑定——加密推进一批、文案忘了改，就永久落后，测评时变成"证据与实况不符"。

### `sec_evidence_check`
- 权限 `sec_view`。返回 `{ok, missing[], checked, covered}`。
- 判据：对"已经全密文"的批次逐一核对中文标签是否出现在自评"存储保密"那一条的 `ev`+`gap` 文本里；桶级数字取自 `crypt_status()`，自由文本那批按 `crypt_text_cols()` 逐表算。
- 只有"该批 `plain=0` 且 `enc>0`"才要求点名——还没做完的批次不要求说做了。
- `sec_stats.evidence` 同时下发同一份结果，安全中心与验收脚本共用判据。
- 支持传入文案做反证（PHP 侧 `sec_evidence_check($text)`）：删掉标签必须立刻报缺项，证明检查在真比对而非恒绿。

### 口径与边界
- 按批次对账，不按关键词猜：判据是"这一批在库里是否已全覆盖"，不是"文案里有没有出现某几个字"。
- 文案要点名到表（随访记录/随访原因/家属备注/会员流水备注），否则测评问一句就答不上。
- 剩余明文必须写清是哪几类：`cases` 表（早期演示模块）、`import_rows.reason`（系统文案）、`audit_logs.summary`（设计上要能被人读）。
- 只对账"存储保密"：端口/补丁/备份三条都有实时数据驱动，脱节直接体现在数字上。
- 不校验定性判断：检查只看有没有点名，说得对不对仍要人看。

## 卡项未核销负债与沉睡口径扩到次数（2026-12-04）

第六十四章。第六十一章做沉睡会员时口径写死为"余额 > 0"，把"钱已付、服务未取"的另一半负债漏在名单外；扩口径后又暴露出买卡项被记成到店消费的故障。

### 沉睡口径变更（`member_dormant`）
- 入选条件由 `balance>0` 扩为 `balance>0` **或** 存在未过期、还有剩余次数的 `active` 卡项（SQL 用 `EXISTS`，不 `JOIN`，避免一张卡多张卡项时行数翻倍）。
- `last_consume` 子查询加 `AND (l.ref IS NULL OR l.ref NOT LIKE 'PKG%')`：`member_pkg_buy()` 写的是 `kind='consume'` + `ref='PKG'+订单id`，那是从余额扣款、不是到店消费。
- 新增返回字段 `pkg_left`、`pkg_value`、`reason`，页面据此显示"未核销次数"与"为何在名单"两列。
- 排序由"余额降序"改为"余额 + 卡项折算价值降序"。

### 为什么"买卡项"会污染最近消费
`member_pkg_buy()` 复用 `consume` 流水类型（新增类型要改 enum 和一串统计口径，当时选了复用），区分只能靠 `ref` 前缀。**复用的代价是每个"最近消费"判据都要记得排除它**——这次就是漏了一处，症状表现为沉睡名单永远偏少，接口和页面都不报错。

### 页面
- 会员页新增「🎫 卡项未核销负债」卡片（四个 KPI：未核销次数、折算金额、`soon_days` 天内到期、已过期未用完 + 到期明细表）。
- 沉睡名单加"未核销次数""为何在名单"两列。
- 修了两处样式缺陷：`#pkgBox` 原先用 `.row`/`.tag`，但 `.row` 只在 `.modal` 作用域内定义、`.tag` 根本没有定义——四个数字挤成一行连写。改用页面既有的 `.kpis/.kpi`，并补 `.tag` 样式。

### 边界
- "到店消费"与"卡项核销"未区分：`member_pkg_use()` 核销时也写 `consume`，目前算到店（人确实来了）；若出现线上核销，口径要跟着改。
- `ref` 前缀是唯一区分手段，属隐式约定不是约束；当前库里 `ref` 只由系统写入，风险为零。
- 沉睡名单的折算价值不含过期卡项，与卡项负债卡片口径不同，**不能相加当总负债**。

## 卡项过期惰性流转（2026-12-04）

第六十五章。第六十四章的过期档按 `status='expired'` 筛，而这个状态原先只有一个写点——`member_pkg_use()` 撞上过期卡项时的副作用。于是过期卡项只要没人碰就永远停在 `active`：负债总览少报、页面显示"生效"、退卡还能按未过期退钱。

### `member_pkg_expire_lazy`
- 新增函数（非接口），在四个入口先跑一次：`member_pkg_orders()`（打开会员卡）、`member_pkg_use()`（核销）、`member_pkg_refund()`（退卡）、`member_pkg_extend()`（延期）。流转在 `beginTransaction()` 之前，不进调用方事务。
- 语句：`UPDATE member_package_orders SET status='expired' WHERE status='active' AND valid_until IS NOT NULL AND valid_until < CURDATE()`。
- 索引 `idx_status_until(status,valid_until)`（`sql/migrate_pkg_expire_index.sql`），原 `idx_patient(patient_id,status)` 的组合顺序用不上这条查询。

### `member_pkg_exposure` 口径变更
- 过期档不再按 `status='expired'` 筛，改为按有效期与剩余次数：`times_total>times_used AND status IN ('active','expired') AND valid_until<CURDATE()`——流转是让状态追上事实，统计口径不能反过来依赖它。
- 返回新增 `swept`：本次流转的卡项张数，便于验收。

### 退卡口径
- `member_pkg_refund()` 除 `status='expired'` 外，再按 `valid_until < today` 判一次：制度写的是"过期不退"，不能因为状态字段没跟上就退出去。

### 实测
- 造一张 `valid_until=2026-11-30`、`status='active'`、`1/5` 已用的卡项 → `member_pkg_exposure` 返回 `swept=1`、`expired_times=4`、`expired_value=384`，库内状态变 `expired`（流转前该档为 0）。
- 该卡退卡 → 报"卡项已过期，按制度不退"。
- 延期 30 天 → 有效期 2027-01-02、状态回到 `active`，再退卡成功（`status='refunded'`、余额 +384.00）。
- 强制改回 `status='active'` + 过去有效期 → 过期档 SQL 仍报 4 次，证明口径独立于流转。

### 边界
- 只流转 `active`；`used`/`refunded` 不参与。
- `valid_until IS NULL` 视为长期有效，不流转。
- 批量流转不逐条写审计，追溯用 `updated_at`。

## 过期预约惰性流转（2026-12-04）

第六十六章。理疗预约的 `booked → no_show` 原先只有柜台点「未到店」才会写。没人点，昨天的预约永远停在 `booked`：当日统计里「已预约」虚高、「未到店」永远 0，爽约这个事实一次都记不上。

### `therapy_appt_expire_lazy`
- 新增函数（非接口），在两个读入口先跑：`therapy_appts_of_day()`（翻排期）、`therapy_stats()`（当日统计）。
- 语句：`UPDATE therapy_appointments SET status='no_show' WHERE status='booked' AND appt_date < CURDATE()`。
- **只判跨天**：今天的预约时间过了也算在等（患者可能迟到），不按 `appt_time` 判。
- 索引 `idx_status_date(status,appt_date)`（`sql/migrate_appt_expire_index.sql`）：原 `idx_date(appt_date,status)` 前导列是范围条件，扫描范围随历史预约增长。

### `therapy_stats` 口径变更
- 新增 `no_show_rate`：`no_show / (arrived + in_progress + done + no_show)`，另下发 `due_total`。
- **取消不计入分母**：提前说过的取消与"约了不来"是两件事。
- 页面只在过去日期显示「未到店」与「爽约率」：今天的 0% 会被读成"没人爽约"，其实是"还没到判定的时候"。

### 状态机变更
- `therapy_appt_flow()` 补 `'no_show' => ['arrived']`：自动流转会在跨天时把 `booked` 记成 `no_show`，它认不出"其实来了但没人点"。没有这条出口，一次误判就钉死（`therapy_appt_terminal()` 含 `no_show`，改期也被挡）。
- 页面无需改动：排期按钮按 `next` 渲染，加了这条后 `no_show` 行自动出现「已到店」。

### 页面
- 理疗页支持 `?day=YYYY-MM-DD` 指定查看日期（翻昨天的爽约记录、给截图固定落点）。

### 实测
- 造昨天与今天各一条 `booked` 预约 → `therapy_stats(昨天)` 返回 `booked=0`、`no_show=1`、`no_show_rate=1`；`therapy_stats(今天)` 的 `booked` 仍为 1、`no_show=0`；库内两条状态分别为 `no_show` 与 `booked`。
- 页面 `?day=2026-12-02` 打开：KPI 出现「未到店 1」与「爽约率 100.0%（该来 1 人）」。

### 边界
- 到店但没人点「到店」的会被判爽约——流程问题，靠 `no_show → arrived` 纠正。
- 跨天未结束的 `in_progress` 不自动 `done`（那是执行单的账）。
- 首次上线若库里有几年未处理的 `booked`，会被一次性全判成爽约，上线前应先看一眼历史数据。

## 门诊预约惰性流转与到诊率（2026-12-04）

第六十七章。`appointments.status` 的 `pending → noshow` 原先只有柜台点「过号」才会写。真实库里 48 条预约中有 12 条过去日期仍停在 `pending`——爽约一次都没记下来，到诊率没有分子，患者端也一直显示"待诊"。

### `appt_expire_lazy`
- 新增函数（非接口，位于 `lib/appt.php`），在两个入口先跑：`appt_admin_list`（叫号台翻任意日期）、`appt_mine`（患者查自己的预约）。
- 语句：`UPDATE appointments SET status='noshow', noshow_at=NOW() WHERE visit_date<CURDATE() AND status IN ('pending','called')`。
- **不写 `noshow_cnt`**：那列是"过号次数"（叫了没应、重新排队时累加），待诊患者没被叫过，给他记一次会让"今日过号 N 次"失去意义。只写状态与 `noshow_at`（判定时间，不是爽约时间）。
- 索引不需要补：`appointments` 已有 `idx_status(status)`，`status IN (...)` 走等值前缀再过滤日期即可（与第六十六章的 `therapy_appointments` 情况不同，那张表原索引前导列是范围条件）。

### `appt_admin_list` 新增 `day_stats`
- `{total, pending, called, in_visit, done, noshow, cancelled, arrived, due, show_rate, is_past}`。
- 口径：到诊 = `in_visit + done`（真的来了）；爽约 = `noshow`；**取消不进分母**；**叫号中（called）两边都不算**（人可能正走进来，也可能走开了）。
- `is_past` 供页面判断：过去日期才显示到诊率。

### 页面
- 叫号台加当日到诊条：过去日期显示「共 N 条预约 · 已到诊 N · 已完成 N · 过号 N · 到诊率 x%（该来 N 人；取消 N 条不计入）」，今天只显示待诊/叫号中。
- 支持 `?day=YYYY-MM-DD` 指定日期。

### 实测
- 造昨天与今天各一条 `pending` → `appt_expire_lazy()` 后昨天变 `noshow`、今天仍 `pending`、昨天那条 `noshow_cnt` 仍为 0。
- 真实数据：`appt_admin_list&date=2026-11-13` 返回 `total=44, done=8, in_visit=1, noshow=12, cancelled=23, arrived=9, due=21, show_rate=0.4286`；"过去日期仍 pending"残留 12 → 0。
- 页面 `?day=2026-11-13` 目检到诊条显示「到诊率 42.9%（该来 21 人；取消 23 条不计入）」。

### 边界
- 到店但没人点「到店」的会被判爽约——流程问题；`appointments` 的 `noshow` 暂无纠正通道（只能重新排队），当前不扩大改动面。
- 不处理跨天的 `in_visit`（那是病历完整性，不是爽约）。
- 批量流转会改动真实数据：若库里有多年 `pending`，上线前先看一眼，别把"历史导入没跑完"的数据判成爽约。

---

## 第六十八章　挂起就诊：判据分化与两条收口通道

### `appt_check` 第 ④ 类升级为分档判据

`stale` 子对象：`{cnt, rows, bucket:{d1_7,d8_30,d30p}, closeable, voidable, ambiguous, unpaid_reg}`。逐条带 `has_record/has_rx/paid_order/pay_status` 与判决 `closeable/voidable/ambiguous`。

判据是库里的三张表，不是人的主观判断：

- **可补完成**（`closeable`）：有病历或处方＝医生确实看过，缺的只是那一下点击。
- **可作废**（`voidable`）：病历、处方、已结算收费单三样全空，且挂号费未收款。
- **判不了**（`ambiguous`）：收了钱却没写病历——补完成无凭据、作废会抹掉已收的钱，留给人。

线上实测：`cnt=22, bucket={d1_7:3,d8_30:19,d30p:0}, closeable=7, voidable=15, ambiguous=0, unpaid_reg=1540.00`。

### `visit_close_stale`（`POST`，权限 `opd_edit`）

参数 `ids`（逗号分隔的就诊 id）。只收 `closeable` 那批，走与 `finish_visit` 相同的预约联动（`visit_done_sync_appts`），返回 `{closed, skipped}`；`skipped` 逐条给理由（"没有病历或处方，补完成无凭据（该作废）"）。`closed>0` 写一条 `visit_close` 审计。

### `visit_void`（`POST`，权限 `opd_edit`）

参数 `visit_id` + `reason`（**必填**）。三道闸全过才作废：无诊疗事实、无已结算收费单、挂号费未收款；否则返回错误说明该走哪条路（"有病历/处方，应补完成"／"已结算或已收款，作废会抹掉已收的钱"）。成功后就诊变 `cancelled`，返回 `{void, reason, reg_fee}`，写一条 `visit_void` 审计（摘要含放弃的挂号费金额）。

### `appt_admin_list` 挂惰性收口

`visit_stale_sweep($pdo)`：跨天 ≥14 天的按判据自动分两路——有诊疗事实的补完成、三样全空且未结算的作废、判不了的原地不动。返回 `stale_swept: {closed, voided, seen}`。**惰性收口是事实修正，不写审计**；写审计的是上面两条人工动作。

### 口径变化

- `visits.status` 枚举加 `cancelled`（作废）。作废既不算完成也不算未完成。
- `report_agg` 的 `unfinished_visits` 改为显式 `SUM(status IN ('waiting','in_visit'))`，不再用"总数 − 已完成"减；新增 `cancelled_visits`。三项相加等于 `visits`（人次仍按全部挂号计——作废的挂号也是人到了店里）。线上 2026-11 全月复算：`visits=206, done=191, unfinished=3, cancelled=12`。
- `patient_visits_brief` 排除 `cancelled`：一条没有诊断、没有处方的记录，患者看了只会困惑。患者端标签为「未就诊」。
- **末次就诊口径不改**：`MAX(registered_at)` 仍取全部就诊——作废的就诊日期仍是"人来了店里"的日子，沉睡/流失判定问的是"多久没来店"。刻意不改，不是漏改。

### 验收

- `scripts/t_stale.php`（造三条跨天挂起就诊：有处方／三样全空／有已结算收费单）→ sweep 后分别 `done`/`cancelled`/`waiting`（`ambiguous=1`），再跑一次 `closed=0, voided=0`，跑完自清理，输出 `OK`。
- 线上收口：`{closed:7, voided:12, seen:19}`，残留 `waiting` 3 条、`cancelled` 12 条、跨天 `in_visit` 0 条，挂起未结算挂号费 1540.00 → 410.00；作废的 12 条三样仍全空。
- 页面 `?stale=1` 目检面板：分档汇总、未结算金额、逐条判据与按钮均正确。

---

## 第六十九章　透明解密与 SQL 等值比较

### 加密列的匹配口径

`config.php` 的 `db()` 装了透明解密层（`YybDecryptStatement`），PHP 侧读到的 `name`/`phone`/`id_card` 是明文，但 SQL 侧 `WHERE name=?`、`WHERE phone=?` 比的是库里的密文（AES-GCM 每次 IV 不同）——**永远不命中**。

规则：

- 等值匹配一律走盲索引：`name_h`、`phone_h`、`id_h`，并加 `<> ''` 闸（空串对空串会让所有空值互相命中）。
- 模糊检索走子串索引 `phone_idx`；排序分组走盲索引。
- 不拿密文列的值去喂 `phone_h()`（哈希的是密文串，算出来的索引与患者表存的不是同一个值）。
- 匹配不上时不要静默降级成占位——降级要能区分"本来就没有"与"查不到"。

线上对照：`a.phone = p.phone` 命中 0、`a.phone_h = p.phone_h` 命中 67；`a.name = p.name` 命中 0、`a.name_h = p.name_h` 命中 44。

### 受影响的三处（已修）

- `print_reg`（挂号条号位）：改按 `name_h` 匹配当日预约，`print_visit_base()` 补取 `p.name_h`。修前 `visit_id=6412` 打出「6412 号」（就诊 id），修后打出「17 号」（预约号位）。
- `appt_fix` 旧数据段：`a.phone = p.phone` → `a.phone_h = p.phone_h`。修前悬空预约永远修不上（`fixed=0` 看着像没有可修的）。
- `visit_done_sync_appts` 回退段：同上。修前"患者直接挂号、没走预约"时，完成就诊带不走当天同号预约。

### 行为验证

`scripts/t_phone_h.php`：造「同号同日、就诊已完成、预约没关联」的旧数据（患者与预约各自 `phone_fields()` 生成，密文必然不同），跑 `appt_fix` 与 `visit_done_sync_appts` 回退段期望都修上，反向对照密文等值必须命中 0，重复执行幂等，跑完自清理。输出 `OK`。

---

## 第七十章　库存两本账与批次可用量

### 判据变化（重要）

库存可用量不再按 `drug_dict.stock`（总账）判，改按**未过期批次余量**判。原因是扣减扣的是批次：判据与扣减必须指向同一份数据，否则两本账不一致时会出现「药在药柜、系统说库存不足」。

- `dispense_build()` 的 `enough` 改为按批次可用量；新增 `avail`（可发量）、`expired`（已过期量）两个字段，`stock` 仍返回总账供对账。
- `stock_out` 预检、`stock_list` 的缺货/低库存、`stock_alerts` 的缺货/低库存，全部改按可发量判；`stock_alerts` 另给 `expired_qty`。
- **过期批次不参与可用量与扣减**（`stock_take_batches` 只扣 `expire_date IS NULL OR expire_date>=CURDATE()` 的批次）。有效批次不足时错误信息写明「另有 N 已过期，不可发」。

线上实测：柴胡/香附/益母草总账 0、批次实物各 300 → 修前 `enough=false`（拒发），修后 `avail=300 / enough=true`；`stock_alerts` 假缺货 3 个消失，只剩 2 个真正为空的西药。

### `stock_check` 覆盖饮片

批次勾稽去掉 `type <> 'chinese'` 排除条件。原口径「饮片期初批次与总账不同口径」本身就是缺陷——口径不同意味着两本账不一致，而不一致正是发药被拒的根因。`scope` 文案同步改为「批次勾稽含饮片（两本账必须相等）」。

### `scripts/stock_ledger_fix.php`

把「批次实物合计」与「总账/流水合计」的差额补成 `adjust` 流水（`ref_type='ledger_fix'`，`before/after` 首尾相接）并更新总账，使三本账相等。`--dry` 只报不动手；幂等（第二次 `OK`）。线上一次补齐 11 个药品、差额 2301。

### 页面

- 库存页概览三栏并排：可发量 / 总账库存 / 已过期；列表在两者不等时用小字标出总账。
- 发药页「当前库存」改为「可发量」，有过期量时标注。**显示必须与判据一致**，否则会出现「库存 0 / 状态可发」的自相矛盾行。

### 行为验证

`scripts/t_stock.php`：造临时药品 + 过期批次 100 + 有效批次 50 → 可用量 `valid=50/expired=100`；扣 30 只动有效批次；再要 40 报「有效批次不足…另有 100 已过期」；跑完自清理。输出 `OK`。

## 第七十一章　引用完整性（孤儿行扫描与无归属清理）

### `ref_check`

`GET/POST api.php?act=ref_check`，权限 `patient_view`。返回：

- `scan`：`{cnt, tables:{表:{引用列:条数}}, samples:{表.列:[id...]}, whitelisted:{表:条数}}`。`cnt` 是业务孤儿总数（不含白名单）；`whitelisted` 单独报数——挡住不等于看不见。
- `missing` / `have` / `clean`：改挂清单漏项（`patient_ref_missing()` 用库结构反查），`clean=true` 表示无漏项。
- `purgeable`：`{dry, tables:{表:条数}, total}`，可清理的无归属记录（只含正文类表，有钱在里面的只报不删）。
- `whitelist`：白名单每张表的理由（给页面显示，理由必须写出来）。

### `ref_purge`

`GET/POST api.php?act=ref_purge`，权限 `patient_edit`。删除无归属记录（`opd_records`/`tongue_dx`/`visit_images`/`visit_recordings` 这类只有 `visit_id` 一条父链的正文表），写审计 `ref_purge`（含条数与按表分布）。收费/发药/处方与留痕类不在此列。

### 判据口径

- **挂空引用不是 NULL**：`ref_visit_unlinked_sql($alias)` 给出 `(alias.visit_id IS NULL OR NOT EXISTS (...))`，所有「没关联就诊」型判据必须用它。按 `IS NULL` 写会永久漏掉挂空引用，而且不报错。
- **挂空关联清成 NULL**：`ref_unlink_ghost_visit($pdo, $dry)`，只动可空列（`appointments.visit_id`）；`patient_id` 是 NOT NULL，靠改挂/清理解决。
- **改挂清单由库结构校验**：`patient_ref_missing($pdo)` 返回 `{missing, ok, have}`；新增带 `patient_id` 的表而没进清单，这里当场报出来。

### 页面

患者页「🧹 引用完整性」面板：业务孤儿（表/引用列/条数/样本）、设计内挂空（表/条数/理由）、改挂清单覆盖与漏项、无归属记录清理按钮。

### 行为验证

`scripts/t_refs.php`：合并改挂核销记录与就诊、挂空预约被 `appt_fix` 看见并修上、挂空病历被扫描报出且可清理、跑完自清理。输出 `OK`。

## 第七十二章　接口鉴权覆盖面

### `auth_matrix`

`GET/POST api.php?act=auth_matrix`，权限 `sec_view`。返回：

- `total`：解析到的分支总数（按源码 `case '...'` 切块，随源码变化）。
- `exempt`：`{分支: 理由}`，免角色闸的例外（公开接口 + 声明例外）。
- `missing`：`{分支: 写操作}`，有写操作却没有任何角色闸且未声明例外——这就是漏鉴权。
- `ok`：`missing` 为空即 true。
- `public`：公开接口清单（与登录闸同源）。

### 口径

- **登录闸不等于角色闸**：`need_login()` 只保证已登录；角色闸（`require_perm`/`check_owner`/`check_visit`）才决定谁能写。
- **例外必须写理由**：`api_auth_exempt()` 逐条声明，理由分四类——公开（三要素/签名/令牌自证）、自证（验证当前密码）、按 uid 限定（只读写自己那行）、协作类（多角色都要做，权限在别处管）。
- **公开清单单一实现**：`api_public_acts()` 唯一一份，登录闸与自检都读它。
- **自检由源码驱动**：不写死分支清单；新增写分支而没加鉴权，`missing` 里立刻出现。

### 页面

安全页「接口鉴权覆盖」卡片：分支总数、例外条数与理由、漏鉴权条数（红色），底部写明四种例外形态与「登录闸只保证已登录」。

### 行为验证

`scripts/t_auth.php`：现有源码漏鉴权必须为 0；反向对照喂假源码（无鉴权写分支必须被报出、有 `require_perm` 的分支与公开接口不得误报、纯读分支不报）；登录闸必须读同一份公开清单。输出 `OK`。

## 第七十三章　药材价格与饮片档案

### `herb_price_batch`

`POST api.php`，参数 `supplier`（可空）、`names`（JSON 数组，最多 300 味）。返回：

- `prices`：`{药名: 单价}`，兼容旧调用；
- `meta`：`{药名: {src, supplier, norm, matched}}`——**价从哪本账来**。`src` 取值：`quote`（指定供应商报价）、`quote_any`（他行最新报价）、`dict`（院内字典价）、`none`（未定价，此时不进 `prices`）；
- `none`：取不到价的药名清单。

口径：`supplier` 为空按字典价兜底、兜不到退他行最新报价；指定供应商先按该家报价。取不到价报 `none` 而不是 0 元——「未定价」与「0 元」是两件事。

### `herb_price_list`

`GET api.php?act=herb_price_list&kw=&supplier=&page=&per=`。返回报价行（含 `archived` 是否已建饮片档案）与供应商清单。原先报价表只有一个批量取价接口，548 味在页面上看不见。

### `herb_price_save`

`POST api.php`，权限 `drug_master`。参数 `supplier`/`name`/`price`/`unit`，按 `supplier+name` 定位，无则新增。改价留审计，不改已有处方（处方存的是开方当时的快照）。

### `herb_archive_sync`

`POST/GET api.php?act=herb_archive_sync&dry=1&scope=rx`，权限 `drug_master`。返回 `will_create`/`created`/`exist`/`price_diff`/`diff_cnt`。`scope=rx`（默认）只补「方上用药 + 归一化命中名」，`scope=all` 按整张报价表补。`dry` 默认 1（只看不写）。**价差不自动覆盖字典价**——字典价可能是院内定价，静默改写等于偷偷涨价。

### `herb_ledger`

`GET api.php?act=herb_ledger&sample=N`。数据级自检：

- `zero`/`line`/`rx_cnt`：中药条目 0 元数、条目总数、处方数；
- `no_archive`：按名称（含降级）也挂不上档案的条目数——这是发不出去的原因；
- `stored_null`：条目里 `drug_id` 列为空的数量——存量历史痕迹，补建不会回头改历史行；
- `blank`/`no_doses`：空名条目、缺剂数处方；
- `only_quote`/`only_dict`：有价无药、有药无价。

### 口径

- **判据、取价、扣减指向同一份数据**：中药售价按报价取，发药按档案匹配，两处都走 `lib/herb.php`，不许各处再写一份。
- **取不到价是「未定价」，不是 0 元**：必须回报 `src=none` 并在页面上点名。
- **已带价不覆盖**：手工改过的价不能被批量取价冲掉。
- **降级要标记**：炮制前缀/别名只在原名取不到价时使用，`norm=true` 且记 `matched`。

### 页面

- **库存页「药材报价」**：548 味报价分页、逐行「已建档/未建档」、改价、补建档案（默认方上用药）、自检行（0 元/无档案/未回填列/空名/缺剂数 + 两本账覆盖差）。
- **接诊页中药表头**：价格来源三态（默认字典价兜底 / 不计价 / 供应商报价），未定价条目红字点名，保存后弹窗列出未定价、无档案、缺剂数。
- **发药页**：降级匹配标出「按「X」建档」，不可发项给出补档去处（库存页药材报价）。

## 第七十四章　费用合计口径

### `fee_total_fix`

`GET/POST api.php?act=fee_total_fix&dry=1&limit=0`，权限 `report_view`。把「合计小于构成和」的就诊按构成重算合计。返回：

- `dry`：是否预检（默认 1，只看不写）；
- `cnt`：本次涉及条数；
- `rows`：`{id, status, stored（存值）, calc（算出值）}`；
- `before_sum`/`after_sum`/`delta`：真跑时的前后合计与增量。

口径：**只补不削**——`total_fee > 构成和` 的行不动（构成被清空时削合计等于把已收款改小）。只处理 `status IN ('done','in_visit')`：waiting 挂号未结算、cancelled 挂号退费，合计 0 都是正确值。真跑写审计（条数与增加金额）。

### `fee_selfcheck`（扩项）

新增 `reg_gt_total` 与 `reg_rows`：`status IN ('done','in_visit') AND reg_fee > total_fee + 0.01`。这是原先「只有挂号费的行豁免」那条口径盖住的一类——三处建就诊不写合计，造出的正是「只有挂号费」形态，被豁免整整齐齐挡在门外。`ok` 改为 `visit_mismatch===0 && rx_mismatch===0 && reg_gt_total===0`。

### `set_reg_fee`（改口径）

改走 `fee_visit_apply()`，改挂号费同时按构成重算合计，返回 `before`/`total_fee`，写审计「挂号费改为 X，合计 A→B」。原先只 `UPDATE reg_fee` 一列，改价后合计停在旧值。

### 建就诊口径

建档即接诊（`patient_create`）、复诊挂号（`visit_start`）、预约到诊开单（`appt_arrive`）三处 INSERT 后一律调 `fee_visit_apply($pdo,$vid,$regFee)`——建就诊即写合计。原先三处都不写 `total_fee`，挂号费在合计里消失。

### 页面

- **对账页「费用合计自检」卡片**：两类不一致计数（构成不符 / 合计小于挂号费）、逐条明细（存值、算出值、差额）、`dry` 预检与真修两个按钮。

## 第七十五章　接诊保存的费用构成判据

### `save_opd`（改口径）

保存病历/处方时，费用构成是否改写由 `fee_opd_parts()` 判，响应新增：

- `fee_src`：`{herb|treat: posted|cleared|kept}`——这一列是按提交值重算、明确清空，还是保留原值；
- `fee_kept`：本次按原值保留的列（`herb`/`drug`/`treat`）；
- `rx_cleared`：是否「本来有处方行、这次提交为空」的明确清空。

口径：

- **提交了条目** → 按条目重算；
- **提交为空且库里有处方行** → 用户明确清空，归零；
- **提交为空且库里没有处方行** → 保留原值（没有明细可依据，不许静默归零）；
- **没提交某个分类** → 该分类不动。`isset($_POST['rx_items'])` 区分「提交空」与「没提交」，两者语义不同：前者是清空，后者是不动。

判据取写之前的库状态（处方行数、检查/治疗明细），因为处方行与病历都是先写后算的。

合计仍走 `fee_visit_apply()`——本次把 `save_opd` 里自拼的 `UPDATE visits SET total_fee=...` 一并收口，api.php 内已无直写 `total_fee`。

### 页面

接诊页保存成功后按 `fee_kept`/`rx_cleared` 提示「本次未提交中药费，按原值保留」或「处方已清空，中药/西药费按 0 计」——保存成功不等于费用被重算过。

## 第七十六章　入口清单与依赖声明

### `import.php?act=upload`（实测口径）

上传「医生看诊信息统计表」这类流水表，响应 `result` 含：

- `batch_id` / `filename` / `rows_total` / `rows_new` / `rows_dup` / `rows_invalid`；
- `fee_new`：本次新增数据带入的费用合计（按构成列相加）；
- `new_patients` / `matched_patients`：新建档案数与匹配到的既有档案数；
- `extra_fields`：识别不了的列（原样存进 `extra_json`，不丢）；
- `invalid_rows`：整行留档的异常行（缺姓名/缺日期等），带 `row_no`、`reason`、`preview`；
- `mapping` / `headers`：字段识别结果。

口径：一行原始数据都不丢——异常行留档可回看，识别不了的列进额外字段；查重按「姓名+日期+金额+诊断」指纹，加密列走盲索引（`name_h`）比对。

依赖：`lib/importer.php` 必须引 `name.php`（`name_h`/`name_fields`/`name_index_sync`）与 `phone.php`。缺任何一行，上传会在**执行到那一行**时报 `Call to undefined function`，而不是在加载时报错。

### `herb_archive_sync`（本次补档实测）

`dry=1` 只报 `will_create`，`dry=0` 真建并返回 `created`。本次补建「杜仲」「泽泻」两味（报价表有价、字典无档案），补后 `herb_archive_sync&dry=1&scope=rx` 的 `will_create` 为 0。

### 自检脚本

- `scripts/t_deps.php`：函数依赖闭包自检。扫根目录页面 + `lib/` + `scripts/`，解析 require 传递闭包，报出"调用了但引不到定义"的函数。`T_DEPS_ROOT` 环境变量可指向别的目录（`verify.sh` 用它跑反向对照）。退出码 0=齐全，1=有缺。
- `scripts/audit_anchor.php --write-if-stale`：只在「锚点落后/无文件」时补写，截尾与签名不符不补。

### 导航清单

`nav.php` 的 `$navItems` 是入口的单一清单。凡挂 `nav.php` 的页面必须在清单里有自己，例外只有三类且必须写理由（`account.php` 右侧独立链接、`patient_profile.php` 与 `appointment_admin.php` 子页面）。`verify.sh` 第 63 组做覆盖检查。

## 第七十七章　会员两本账

### `api.php?act=member_selfcheck`

预检，只读。响应：

- `cards` / `pkg_orders`：参与对账的卡数与卡项订单数；
- 六类差异计数：`bal_lt_ledger`（余额低于流水累计）/`bal_gt_ledger`（高于）/`pts_lt_ledger`/`pts_gt_ledger`/`pkg_lt_uses`（次数低于明细条数）/`pkg_gt_uses`（高于）；
- `snap_diff`：最后一条 `member_logs.balance_after` 与卡上余额不符的卡数——抓「绕过流水改余额」；
- `bal_delta`/`pts_delta`/`pkg_delta`：少记一侧的差额合计（只统计可补的一侧）；
- `rows`/`pkg_rows`/`snap_rows`：逐条明细（`card_id`/`card_no`/`stored`/`calc`/`diff`、`order_id`/`times_used`/`uses`/`diff`），默认抽样 20 条，`sample` 参数可改；
- `mismatch`：六类差异合计；`ok`：`mismatch===0 && snap_diff===0`。

口径：差额按「账本算出 − 卡上存的」算方向。`ok=false` 说明两本账分叉，不是数据有错。

### `api.php?act=member_recon_fix`

修复，`POST`。参数 `dry`（默认 `1`，**不显式传 0 就不动库**）、`limit`（0=不限）。响应：

- `fixed`：本次（或 dry 预览）可补的卡数与单数（`bal`/`pts`/`pkg`）；
- `delta`：补的差额合计；
- `skipped`/`skip_rows`：**多记一侧**的条目数与前 20 条，带 `why`（「卡上的数比明细多，只报不动」/「次数比明细多，明细丢了，只报不动」）；
- `before`：修复前的 `mismatch`/`snap_diff`。

口径：**只补不削**。补的方向是把卡上的数校正到账本算出的数，再写一条 0 元变动 + 快照的 `adjust` 流水（`member_write_log`），不是给账本再加一笔差额——差额不是新发生的钱。真跑（`dry=0`）且有可补项时写审计 `member_recon_fix`。

### 权限

两个分支都挂 `report_view`：对账读的是全店的钱。

### 自检脚本

`scripts/t_member_recon.php`：造六种情形（少记补到相等、多记不动、快照不符可揭出、幂等收敛、造数自清理），输出 `OK`/`FAIL`。线上可直接跑。

## 第七十八章　会员累计充值/累计消费与等级

### `api.php?act=member_selfcheck`（第七十七章接口的扩展）

第七十七章的四类差异之外新增：

- `rec_lt_ledger` / `rec_gt_ledger`：累计充值低于/高于账本充值合计（`member_logs.kind='recharge'` 之和）；
- `cons_lt_ledger` / `cons_gt_ledger`：累计消费低于/高于账本消费净额（`kind IN ('consume','pkg_refund')` 的 `-amount` 之和，按写入端的 `max(0,…)` 截断到不小于 0）；
- `rec_delta` / `cons_delta`：少记一侧的差额合计；
- `acc_rows`：逐条明细（`rec_stored`/`rec_calc`/`rec_diff`、`cons_stored`/`cons_calc`/`cons_diff`、`level`/`lvl_calc`）；
- `lvl_diff`：等级与「按累计充值算出的等级」不符的卡数。**单列提示，不计入 `mismatch`、也不影响 `ok`**——等级允许人工调整（`member_level_set` 可升可降），代码判不了是漏升还是人工降级。

`mismatch` 含累计字段四类；`ok` 仍为 `mismatch===0 && snap_diff===0`。

### `api.php?act=member_recon_fix`

响应 `fixed`/`delta` 新增 `rec`/`cons` 两项。规则：

- 只补不削：累计充值/累计消费比账本多的进 `skipped`，`why=累计充值/累计消费比账本多，只报不动`；
- 等级只在**本次累计充值被校正**时按只升不降跟着升（`member_level_for(账本累计)` 与当前等级取大者）；累计没被改时等级不动；
- 补记写 0 元变动 `adjust` 流水（备注写明累计充值/累计消费校正前后值与等级）；
- 真跑且有任何一项补记时写审计 `member_recon_fix`，摘要含累计充值/累计消费的张数与金额。

### 自检脚本

`scripts/t_member_recon.php` 扩到十种情形（余额/积分/次数/快照 + 累计充值少记与多记、累计消费少记与多记、等级提示），输出 `OK`/`FAIL`。

## 第七十九章　提成结算单合计对明细

### `api.php?act=comm_selfcheck`

预检，只读，挂 `comm_view`。响应：

- `settlements`：结算单总数；
- `open_bad` / `paid_bad`：未发放（draft/reviewed）/已发放（paid）结算单中合计与明细不符的张数；
- `detail_bad`：明细自身 `amount ≠ basis×rate/100` 的条数；
- `rows`：逐张明细（`period`/`status`/`paid_at`、`stored` 与 `calc` 的 basis/refund/amount/detail/person、`diff`）；
- `detail_rows`：逐条明细错（`detail_id`/`person_name`/`kind`/`basis`/`rate`/`stored`/`calc`）；
- `ok`：三类全 0。

口径：合计是明细的汇总结果，差额按「明细算出 − 存的值」算。`detail_bad` 单列——明细错比合计错更根本。

### `api.php?act=comm_recon_fix`

修复，挂 `comm_edit`，参数 `dry`（默认 `1`）。响应 `fixed`（重算张数）、`skipped`/`skip_rows`（已发放的，带理由）、`before`（三类计数）。

口径：**未发放的按明细算出值双向重算**（合计由明细算出，第七十四章同一条口径）；**已发放的只报不动**（钱已按那个数发出去，合计是既成事实）。真跑且有重算时写审计 `comm_recon_fix`。

### 审计（本次补齐）

- `comm_calc`：提成核算（期间、明细条数、合计）；
- `comm_status`：状态流转（从什么到什么，发放时带金额）；
- `comm_recalc_paid`：**已发放期间被 `force` 重算**时写，摘要含原合计/原基数/原冲减/原明细条数与发放时间，以及新合计——重算会清掉 `paid_at`，原值只能靠这条记录留痕。

### 自检脚本

`scripts/t_comm.php`：造 `2099-01` 未发放结算单，验合计不符报出、预检不写库、重算收敛、明细金额错单列、已发放只报不动、幂等，输出 `OK`/`FAIL`，造数自清理。

## 第八十章　理疗执行次数对留痕

### `api.php?act=therapy_selfcheck`

预检，只读，挂 `therapy_view`。响应：

- `orders`：执行单总数；
- `cnt_lt_trace` / `cnt_gt_trace`：次数少于/多于留痕净次数的张数；
- `snap_diff`：最后一条留痕的 `used_after` 与卡上次数不符的张数（抓「绕过留痕改次数」）；
- `seq_bad`：同一 `seq` 出现多条 `execute` 的条数（撤销后序号被复用，留痕自身坏了）；
- `delta`：少记一侧的合计差额（次）；
- `rows`：逐张差异（`order_id`/`patient_id`/`procedure_name`/`total_times`/`times_used`/`net_exec`/`all_exec`/`revokes`/`status`/`diff`，快照不符时另带 `last_after`/`last_action`）；
- `seq_rows`：逐条序号重复（`order_id`/`seq`/`n`）；
- `ok`：四类全 0。

口径：净次数按「`execute` 且同 seq 无 `revoke`」算；差额按「留痕净次数 − 卡上次数」算方向。

### `api.php?act=therapy_recon_fix`

修复，挂 `therapy_edit`，参数 `dry`（默认 `1`）。响应 `fixed`（补记张数）、`delta`（补的次）、`skipped`/`skip_rows`（只报不动的，带理由）、`before`（四类计数）。

口径：**只补不削**——`diff>0` 的补到留痕净次数，`diff<=0` 的只报不动（留痕少的一侧判不了是撤销还是被删）；**序号重复的执行单跳过**（净次数不可信）；补记只改 `used_times` 与状态，状态不覆盖 `void`/`expired`；**不往 `therapy_logs` 里塞假动作**（`action` 枚举没有 `adjust`），修正靠审计留痕。真跑且有补记时写审计 `therapy_recon_fix`。

### 自检脚本

`scripts/t_therapy.php`：造四种情形（次数少记补到留痕净次数且留痕条数不变、次数多记只报不动、序号重复只报不动、幂等收敛），输出 `OK`/`FAIL`，造数在 `finally` 自清理。

## 第八十一章　收费单自检与修复

### `api.php?act=charge_check`

预检，只读，挂 `report_view`。响应：

- `order_mismatch` / `order_rows`：应收与明细合计不符（两种形状都报：有明细但合计不符**含应收 0**、无明细却应收>0）；行含 `order_no`/`visit_id`/`status`/`total`/`items_sum`/`diff`/`no_items`；
- `item_mismatch` / `item_rows`：明细金额 ≠ 单价×数量；行含 `qty`/`unit_price`/`amount`/`calc`；
- `paid_mismatch` / `paid_rows`：已收单 `paid−change_amt ≠ total`；行含 `paid`/`change_amt`/`diff`；
- `stamp_mismatch` / `stamp_rows`：已收款/已退费单缺 `paid_at`（日报按 `paid_at` 归日，缺了这笔钱不进任何一天）；
- `refund_stamp_mismatch` / `refund_stamp_rows`：已退费单缺 `refund_at`（退费扣不回来）；
- `ok`：五类全 0。

### `api.php?act=charge_recon_fix`

修复，挂 `charge_void`，参数 `dry`（默认 `1`）。响应 `fixed`（重算张数）、`delta`（合计差额）、`skipped`/`skip_rows`（只报不动的，带理由）、`before`（五类计数）。

口径：**只重算未收款单的应收**（未收款单的应收是报价，按明细算出；已收款/已退费的应收是收款凭据，改了会破坏「实收−找零=应收」）；明细金额错不动（凭据）；缺时间戳不动（时间不能猜）。补记前在事务里复核状态仍是 `pending`。真跑且有重算时写审计 `charge_recon_fix`。

### 自检脚本

`scripts/t_charge.php`：直接插库造六种情形（未收款应收≠明细、已收款应收≠明细、明细金额错、实收−找零≠应收、缺收款时间、缺退费时间、应收 0 但有明细），验五类报出、预检不写库、只动未收款单、明细与时间戳不动、收敛与幂等，输出 `OK`/`FAIL`，造数在 `finally` 自清理。

## 第八十二章　AI 端点配置

端点管理接口，全部挂 `require_perm('user_manage')`，变更写审计 `ai_endpoint_*`。

| act | 参数 | 返回 | 说明 |
|-----|------|------|------|
| `ai_endpoint_list` | — | `rows[]{id,sort,base,api_key,model,note,enabled,in_use}` | 清单；`in_use` 标当前生效（启用的最小 sort） |
| `ai_endpoint_get` | `id` | `row` | 单条（编辑回填） |
| `ai_endpoint_save` | `id?` `sort` `base` `api_key` `model` `note` | `ok` | 新增/更新；新增不传 `id` |
| `ai_endpoint_toggle` | `id` `en` | `ok` | 启停切换（不删行） |
| `ai_endpoint_del` | `id` | `ok` | 删除 |
| `ai_endpoint_test` | `id?` | `rows[]{ok,ms,sample,err}` `all_ok` | 测连通：发真实 5-token 请求；传 `id` 测单条、不传测全部 |

端点数据读 `ai_endpoints` 表（`sort,id` 排序、`enabled=1` 参与切换）；表空回退 `config.php` 的 `$LLM_ENDPOINTS`。`llm_chat()` 经 `llm_endpoints()` 取清单，切换顺序即 `sort` 升序——**排在前面的先被打爆，也先被依赖**。

## 第八十三章　五运六气体质分析（毛小妹思路）

`act=bazi_paipan` 的返回 `pan.yunqi`：先天禀赋 + 出生气位 + 流年叠加，供排盘弹窗的「五运六气 · 体质与身体情况」卡片渲染。

- `yunqi.birth`：`gz` 出生年干支（立春分界，同八字年柱）；`suiyun`（`wx`/`state` 太过不及/`label`/`type` 毛氏十型）；`sitian`/`zaiquan`（六气名+五行+性）；`bixing` 病性（子午卯酉燥热、寅申巳亥风火、辰戌丑未寒湿）；`triangle` 平衡三角（本脏/所胜/所不胜，按太过不及标 偏盛/偏弱/被乘/被薄/来乘/反侮）；`balance`（`score` 六气扶抑分、`level` 分级、`sitian_note`/`zaiquan_note`、`taiyi` 太乙天符标记）；`qiwei` 出生时刻气位（`name` 初~终之气、`zhu` 主气、`ke` 客气、`relation` 客主加临）。
- `yunqi.current`：当年（流年）同结构，另加 `focus_wx`/`focus_org`（先天短板 ∩ 流年压力脏腑）、`focus_symptoms`、`advice` 调护条目。
- 规则来源：岁运按天干五合化运定太过不及；司天在泉按地支；六气对岁运的扶抑按「同者盛之、异者衰之」打分（司天权重 1、在泉 0.5）；乙酉/戊午/己丑/己未为太乙天符按同气极盛处理；出生气位由 sxtwl 节气（大寒/春分/小满/大暑/秋分/小雪）定位。
- 边界：运气推演只作体质调护参考，不构成诊断；分数与分级是经验模型，非经典原文定量。

## 第八十四章　五运六气测算记录（保存 / 自动读取 / 历史）

排盘弹窗的出生信息与测算结果按患者留档，`wuyun_records` 表（`sql/migrate_wuyun.sql`、`db.sql` v14）。

- `act=wuyun_save`（POST，`require_perm('patient_edit')`）：入参 `patient_id`、`birth`（YYYY-MM-DD，按 `cal` 历法）、`cal`（`lunar`/`solar`）、`hour_idx`（0~12，空=未知）、`place`、`solar`（换算后公历日）、`clock`（HH:MM）、`lon`、`sex`、`pan`（排盘结果 JSON 字符串）。成功返回 `{ok:true,id}`。校验：日期/时间格式、患者存在、`pan.pillars` 存在、递归拒绝含 `<`/`>` 的字符串（快照会回填 innerHTML，防注入）、体积 ≤ 256KB。
- `act=wuyun_list&patient_id=`：返回该患者测算记录元数据（按 id 倒序，最多 60 条），不含 `pan` 大字段（`id,birth,cal,hour_idx,place,solar,clock,lon,sex,uid,uname,created_at`）。
- `act=wuyun_get&id=&patient_id=`：返回 `record`（同列表字段）与 `pan`（入库快照，原样回渲染，不重算——流年盘以测算当日为准）。
- 前端：点击「开始测算」成功后 `wySaveRecord()` 落库并刷新历史；`openWuyun()` 打开即 `wyLoadHist(true)`，有历史则自动回填出生信息并渲染最近一条；历史卡片点击 `wyOpenHist(id)` 回看旧记录（未绑定患者 id 时不保存）。
- `act=wuyun_del`（POST，`require_perm('patient_edit')`）：入参 `patient_id`、`id`；按 `id AND patient_id` 删除单条历史（不能跨患者删），返回 `{ok:true,id}`；不存在或非本人患者返回 404。前端 ✕ 按钮二次确认后调用；删除的是当前查看记录时自动打开剩余最新一条，删空则提示重新测算。
- 历史卡片交互：超过 5 条折叠为「展开全部（N 条）/收起」；每行勾选框最多选 2 条，「对比所选（n/2）」点亮后可对比，`wyDoCompare()` 并行取两条快照，`_wyCmpRows()` 抽出 15 个关键项（记录时间/测算人/出生信息/公历排盘/性别/四柱/十神/先天岁运/司天在泉/病性/六气扶抑/流年岁运/司天在泉/病性/重点脏腑）并排展示，差异项黄色高亮。注意勾选框必须显式定宽（全局 `input{width:100%}` 会把复选框撑满整行）。

## 第八十五章　五运六气详细测算（施宣赫【太素八部】· 一甲子逐年）

弹窗「开始测算」旁的「📜 五运六气详细测算」按钮调用 `act=xiaming_detail`（POST，只读不落库；历史仍只存「开始测算」的排盘快照）。

- 入参：`solar`（公历 YYYY-MM-DD，前端先把农历换算成公历）、`time`（HH:MM）、`lon`、`sex`；返回 `{ok:true, detail:{...}}`，由 `api/xiaming_json.py` 生成（约 0.1–0.3s、约 90KB JSON）。
- `detail.base`：四柱（`pillars` 键 year/month/day/hour）、十神、藏干、纳音、长生、空亡、性别、真太阳时、出生年。
- `detail.eight`：太素八部八段白话（看日主十干 → 明坐下十神 → 定日主旺衰 → 取喜忌用神 → 辩命主格局 → 查神煞与六亲 → 排大运走势 → 推一甲子流年），每段带出处 `ref`（太素八部页码）。
- `detail.wangshuai` / `yongshen`：月令旺相休囚死 5/4/3/2/1 数值法（日支 +1），同党＝印+比劫 对 异党＝官杀+财+食伤；用神按调候为急＞扶抑＞通关，给用/喜/忌五行与十神口径。`geju`：月令本气定格局 + 官杀混杂、伤官见官、七杀/比劫/财多提示。
- `detail.liuqin`：父亲（偏财）、母亲（正印）、兄弟姐妹（比肩/劫财）、配偶与子女（男命正财/正官/七杀；女命正官/七杀/食伤），每条给出星是否显、次数、喜忌与相处白话。
- `detail.health`：五行强弱排序、偏旺偏弱脏腑、逐行喜忌提示、调护 tip、先天五运六气（复用 `build_yunqi`）。
- `detail.dayun`：8 步大运，含十神、吉凶分级、白话总述、健康、家人、与原局合冲刑害、神煞提示；0–9/10–17 岁用少年口吻。
- `detail.years`：出生年起 60 年（一甲子）逐年：`year/age/gz/dayun_gz/shishen/jixiong/key/tags/rels/event/health/family/is_current`；按大运 10 年一组折叠（默认展开含今年的组）；关键年＝岁运并临、天克地冲日柱、冲夫妻宫/子女宫/父母宫、伏吟日柱、天乙贵人等，前端顶部汇总「关键年份」。
- 口径：全部大白话、不绝对化；健康仅调护提醒不构成诊断；大运起运沿用简化口径（每 10 年一运）；断语出处标页码（施宣赫【太素八部】p21–29 / p39–44 / p52–66 / p67–79 / p86–99 / p113 / p139）。
