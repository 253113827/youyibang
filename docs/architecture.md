# 有医帮（youyibang.com）架构设计 — 主控留档

## 一、系统定位
医生 AI 助理站：预设问诊 → 拍照（面色/舌苔/化验单）→ 大模型解析 → 生成结构化病案与推荐诊断/参考方剂。手机与电脑通过同一医案页轮询同步。

## 二、技术栈
- 后端：PHP 7.4+（宝塔自带，PDO/MySQLi 预处理），无框架，单入口按 action 路由（api.php）
- 数据库：MySQL（youyibang / xiaomao），UTF8MB4
- 前端：原生 HTML5 + JS，移动端优先；拍照 `<input capture="environment">`
- 大模型：OpenAI 兼容 `http://beiheng.heiyu.space:1314/v1`（用户确认：仅此外网端点；10.0.0.128:19170 为用户局域网地址，服务器不可用，已从 config 移除），Key `ollama`，模型 `glm-5.3-flash`，支持 reasoning，上下文 1M
- OCR：不做专门引擎，视觉大模型直接解析图片 base64

## 三、数据表
- users（单医生账号 admin）
- cases：患者基本信息 + 状态
- messages：问诊对话（role: doctor/patient/ai/system）
- images：照片路径 + 类型（面/舌/化验单/其他）+ ai_result
- records：AI 生成的病案（Markdown），医生可编辑

## 四、同步机制
医案详情页 `setInterval` 每 3 秒 GET `api.php?action=sync&case_id=N&after_id=M` 增量拉取新消息/图片/解析结果/病案版本，前端增量渲染。手机上传后电脑 3 秒内可见。

## 五、AI 链路
1. 问诊：预设十问序列 + 自由追问；AI 可基于对话上下文生成追问建议
2. 图片解析：按图片类型选用提示词（见 docs/prompts.md），base64 走 vision
3. 病案生成：全部对话 + 图片解析结果一次输入 → 结构化 Markdown 病历（主诉/现病史/四诊/辅查/辨证/治法/方剂含剂量煎服法/医嘱）
4. 流式输出：PHP cURL → SSE 透传（X-Accel-Buffering: no）

## 六、安全与合规
- session 登录、PDO 预处理、上传文件白名单校验、config.php 600
- **会话复核**（`need_login()` → `session_revalidate()`）：每次请求按 uid 回查 `users` 表，`active=0` 立即踢下线、角色以库为准。会话里存的是登录瞬间的角色快照，不回源核对的话，账号管理页上的「停用/降级」只对下一次登录生效——被停用的人照样能干活，被降级的管理员照样持管理员权限。内置管理员（`ADMIN_USER` 常量账号）不在 users 表，跳过复核；库异常不打断业务。
- **会话版本号**（`users.session_ver`）：登录把库值写进会话，复核时等值比对；改密/重置密码/强制下线递增即作废该账号所有其他会话。没有这条，改完密码别人的旧 cookie 还能用到自己过期，等于密码改了没生效。被踢原因用一次性 cookie（`yyb_off`）递到登录页——会话销毁后下一次请求会话是空的，`need_login()` 在复核前就跳转，查询串参数带不上。
- **权限矩阵唯一来源**：`lib/perm.php` 定义 `perm_matrix()/perm_labels()/current_user()/can()`，api.php 与页面共用；`require_perm()` 留在 api.php（依赖 `fail()`）。矩阵写在两处必然漂移，页面按能力渲染按钮时尤其危险。
- **账号体系**：内置管理员走 config.php 常量（改库也锁不死自己）；其余账号存 users 表，BCRYPT 密码、五角色权限矩阵、只停用不删除（保住审计归属）。管理员可在「账号管理」页增改停用与重置密码，普通角色可在「我的账号」页自助改密（须验证当前密码）。
- 页脚免责声明：AI 产出仅供参考，不构成医疗建议，不具备医疗器械资质

## 七、部署
宝塔站点根目录（服务器上确认），代码 rsync 上传，SQL 导入建表，服务器上实测大模型连通后写入 config.php（双地址故障切换）。

### 页面层访问控制（2026-11-30 补齐）

导航栏按权限隐藏入口只是「不给看」，不是「不让进」——用户直接敲 URL、或用浏览器历史、或从外部链接跳进来，页面照样打开，页面里的按钮照样能点，直到点下去才被接口层 403。这是典型的两层不一致：**接口有校验、页面没有**。

实测缺口：`charge.php`、`dispense.php`、`stock.php`、`audit.php`、`reconcile.php`、`family.php`、`reception.php`、`appointment_admin.php` 八个页面此前只有 `need_login()`，任何登录用户直接输 URL 就能进。

统一修法：每个业务页面在 `need_login()` 之后加一道能力守卫，不通过就跳 `index.php`。守卫条件按页面主能力取，取不到就拒绝（白名单式，不是黑名单式）：

| 页面 | 守卫能力 |
|---|---|
| `charge.php` 收费台 | `charge_pay` 或 `report_view` |
| `dispense.php` 发药台 | `dispense` |
| `stock.php` 库存台账 | `stock_edit` 或 `drug_master` |
| `audit.php` 审计 | `audit_view` |
| `reconcile.php` 三单核销 | `cashier_close` 或 `report_view` |
| `family.php` 家庭档案 | `patient_edit` |
| `reception.php` 接诊台 | `opd_edit` 或 `queue_manage` |
| `appointment_admin.php` 预约管理 | `queue_manage` |

配套的两处矩阵调整：
- `cashier` 补 `queue_manage`——小诊所收费员普遍兼前台，不给就会在预约管理页被拦。
- `doctor` 补 `patient_edit`——医生改患者档案（`update_patient`/`create_patient` 等）原先**完全没校验**，而矩阵里医生又没有这个能力，等于「谁都能改、医生反而不算有资格」。11 个患者写接口现已统一挂 `patient_edit`。

预约类接口同样补了权限：`appt_admin_book`/`appt_set_status`/`appt_slots_set`/`appt_import_commit`/`appt_remind_list` 五个此前无校验，现统一 `queue_manage`。公开白名单里的 `appt_book`/`appt_mine`/`appt_now`/`appt_doctors`/`appt_slots_view`/`appt_queue_board` 保持公开（患者端要用）。

验收（线上实测，角色 test_cashier / test_doctor）：
- 收费员：`charge.php` 200、`audit.php` 200、`reception.php` 200、`appointment_admin.php` 200、`reconcile.php` 200、`followup.php` 200；`dispense.php` 302、`stock.php` 302、`family.php` 302。
- 医生：`charge.php` 200、`audit.php` 200、`appointment_admin.php` 200、`reception.php` 200、`family.php` 200；`dispense.php` 302、`stock.php` 302。
- 接口：`appt_remind_list` 收费员 200、未登录 401；公开的 `appt_doctors` 未登录仍 200。

已知边界：守卫只到「页面能不能进」，页面内单个按钮的可用性仍靠前端按 `can()` 渲染 + 接口层二次校验；页面级守卫不做参数级（例如收费员能进收费台，但作废按钮要 `charge_void`，他点了仍会被接口拒）。这是有意分层——页面守卫拦「不该来的人」，接口校验拦「不该做的事」。

## 八、文案与枚举单点（2026-12-01）

同一批枚举此前在各页各写一份，已经出现口径漂移——不是"看起来不整齐"，而是同一件事在两页显示成两个词，收费员和患者对不上：

| 枚举 | 漂移实况（改前） | 后果 |
|---|---|---|
| 角色名 | `audit.php` 写「收费」，其余五处写「收费员」；`lib/mobile.php` 又写「接诊医生/前台助理」 | 同一人在审计里叫「收费」、在账号页叫「收费员」、在手机上叫「前台助理」 |
| 就诊状态 | 接诊页与接口「已诊」，患者端 `wx.php`「已完成」 | 患者看到的和收费员看到的不一致 |
| 预约状态 | `appointment.php` 带 emoji「🔔 已叫号」，管理页不带 | 同一状态两种写法 |
| 提成结算状态 | `comm.php` 自写一份 | 与后端状态机词表分开维护 |

统一到 `lib/labels.php`：`labels_role_map()/labels_role()`、`labels_visit_map()/labels_visit()`、`labels_visit_patient_map()`、`labels_appt_map()/labels_appt()`、`labels_charge_map()`、`labels_dispense_map()`、`labels_comm_map()`，外加 `labels_js()` 把 map 转成可嵌进 `<script>` 的 JSON。页面与接口一律调用，不再手写字面量。

口径说明（有意保留的两处差异，不是漏改）：
- **患者端就诊状态用 `labels_visit_patient_map()`**：`done` 显示「已完成」而非「已诊」——「已诊」是内部术语，患者看不懂。
- **预约的「待诊」与就诊的「待诊」同词不同对象**：预约侧指"已约未到"，就诊侧指"已挂号未接诊"，各自在自己的对象上保持一致，不硬合并成一个词。

验收（线上实测）：`audit.php`/`users.php`/`sec.php` 注入 `ROLE_CN = {"admin":"管理员","doctor":"医生","cashier":"收费员","pharmacy":"药房","assistant":"前台"}`；`reception.php` 注入 `VISIT_ST`（`done`=已诊）与 `APPT_ST`；`appointment.php`/`appointment_admin.php` 注入同一份 `stCn`；`comm.php` 注入 `ROLE_CN` 与 `ST_CN`（待审核/已审核/已发放/已作废）。截图目检审计页角色列、账号页角色列、提成页规则表与结算状态均为中文完整词，无英文枚举、无半截写法。

踩坑记录：
- `comm.php` 引入位置假设错了——按 `require_once lib/perm.php` 去找锚点，而该页用的是 `require lib/perm.php` + `require lib/comm.php`，补丁没插进去，页面报 `Call to undefined function labels_role()`（HTTP 仍 200，Fatal error 在响应体里）。**引入要按文件实际的那行找锚点，不能按"通常写法"猜**；改完必须真请求一次看响应体，不能只看状态码。
- 内联 JS 里 `const VISIT_ST` 声明在文件后段、使用在前段函数里：同一 `<script>` 块内运行时已初始化，不触 TDZ；但**跨 `<script>` 块用 `const` 会在前一块报未定义**，所以映射统一注入到首个脚本块。

## 九、金额公式单点（2026-12-01）

同一笔钱原先有六份算法，各自写在自己的地方。这不是"重复代码"，是同一张库能算出两个收入数字——收费员按页面合计收钱、库里记另一个数，退费和对账都打架。

| 位置 | 改前算法 | 漂移后果 |
|---|---|---|
| 接诊保存（`opd_save`） | 单价×数量，中药再×剂数，分类写回 `visits` 三列 | 基准口径（此处是对的） |
| 处方落库（同一段） | 又算一遍每张处方 `total` | 与上一处两份式子并存 |
| 收费单构造（`charge_build_items`） | 再算一遍，且输液单列一类 | 第三份 |
| 接诊页前端 `calcTotals` | 单价×数量，**漏了中药剂数** | 7 剂方的页面合计只有实际的 1/7 |
| 处方笺打印合计 | 单价×数量，**漏了中药剂数** | 打印合计比实际少一个剂数倍 |
| 收款收据合计 | 只加处方行 + 挂号费，**漏检查费/治疗费** | 实测一例：应收 574.20，收据印 309.20，按收据收钱少收 265 |
| 日结净额 / 报表净收入 / 提成冲减 | 三处各写 `收款−退费`，一处允许负数一处不允许 | 退多了提成会算成倒扣 |

统一到 `lib/fee.php`：`fee_line_amount()`（单条金额，中药乘剂数）、`fee_times_amount()`（检查/治疗按次数）、`fee_rx_total()`（整方合计）、`fee_compose()`（费用构成与逐行明细）、`fee_visit_total()`（就诊合计＝挂号费＋费用构成）、`fee_net()`（净额，可选下限 0）、`fee_kind_visit()/fee_kind_order()`（分类口径）、`fee_selfcheck()`（库内一致性自检）。

口径说明（有意保留的差异，不是漏改）：
- **费用构成口径 vs 单据口径**：`visits` 只有 `herb/drug/treat` 三列，输液并入西药费；收费单明细可以细分到「输液费」，因为收费员要看得出输液收了多少钱。报表汇总时再并回西药费——两者不冲突，但必须写明，否则会被读成"输液费在报表里丢了"。
- **检查费并入治疗费**：`visits` 没有独立检查费列，报表四类即 `reg/herb/treat/drug`；单据明细仍分开显示「检查费/治疗费」。
- **只有挂号费、未接诊的就诊 `total_fee=0` 属正常**：挂号费还没结算，把它算进收入会带回「挂号费比总收入还高」的怪数字。自检因此只查「已有实际费用」的行。

自检与修复：
- `api.php?act=fee_selfcheck`（需 `report_view`）：返回 `visit_mismatch`（就诊合计与费用构成不符的行数）、`rx_mismatch`（处方表金额与重算不符的行数）与明细；`ok` 为真才算过。已并入 `verify.sh` 线上冒烟第 9 组，每次上线自检一次。
- `scripts/repair_fee.php`：默认 dry-run 只报要动哪几行，`--apply` 才写库。修三类——处方表金额、就诊合计、费用构成全 0 但处方有金额的历史行。

验收（线上实测）：
- 造一例多类型就诊（中药 7 剂 + 西药 + 输液 + 外治 + 检查 + 治疗），四处金额完全一致：库内 `total_fee` 574.20（`herb` 4.20 / `drug` 55.00 / `treat` 505.00）、处方表合计 299.20、收费单应收 574.20、收据应收合计 574.20；接诊页「合计金额 ¥564.20」（不含挂号费，与接口返回的 `total` 同一口径）、中药小计 ¥4.20、每行 ¥2.10（×7 剂）。
- 处方笺打印：中药行 2.10 ×7 剂、外治处方标题为中文（原先是英文枚举 `external`）、合计金额 ¥564.20 与分项小计 299.20+25+240 对得上。
- 自检：修复前 `rx_mismatch=1`（处方 #25 存 104.46，重算 731.22——7 剂方存成 1 剂的钱）；修复后 `ok=true`。修复连带纠正了该就诊的费用构成（`herb` 731.22、`total_fee` 741.22），11 月报表收入由 84306.47 修正为 85047.69，提成基数由 84336.47 修正为 85067.69。
- 回归：提成重算 2026-11 前后一致（`basis_total` 84336.47 / `amount_total` 7006.35 → 修复后 85067.69 / 7079.47，差额全部来自那一例修复），说明公式抽成一份没有改动任何既有数字。
- `verify.sh` 本地与线上均 PASS（线上含金额一致性自检项）。

踩坑记录：
- 前端与后端各算一遍时，**漏乘剂数**这类错误不会报错、不会崩，只是数字小一截——只有拿"页面合计"和"库里合计"逐例对比才会发现。所以这次验收不是看代码，是造一例 7 剂方去比对六个位置的数字。
- 打印页的合计最容易漏项：收据只按处方行求和，检查费/治疗费在 `opd_records` 里，不在 `prescriptions` 里，两处取数来源不同就会漏。修法是让收据直接取 `charge_build_items()`，与收费台同源，而不是"再补一段求和"。

## 十、时钟源单一口径（2026-12-01）

同一张表里既有 PHP 写的 `date('Y-m-d H:i:s')`，也有 SQL 写的 `NOW()`/`CURRENT_TIMESTAMP` 默认值。两边时钟源不同：PHP 固定 `Asia/Shanghai`，MySQL 取的是服务器 OS 时区（`SYSTEM`）。

只要 OS 时区不是 +08（换机器、装系统时选了 UTC、云厂商镜像默认 UTC 都是常见情形），同一笔业务就会一半记 +08、一半记 UTC，差 8 小时——跨天取数、日结关账、会话闲置超时、报表区间全部按错的那一半算，**而且不会报错**，只有把两列时间对着看才发现。

修法：连接建立后把会话时区钉死为 `+08:00`（`lib/clock.php` 的 `clock_pin()`，在 `config.php` 的 `db()` 里调用），让 `NOW()`/`CURRENT_TIMESTAMP` 与 PHP 同源。表里全是 `datetime`（不是 `timestamp`），钉会话时区不会回溯改写历史值的解释方式，无迁移风险。

口径说明：
- **钉时区而不是把 PHP 改成 UTC**：全系统时间显示都是北京时间，改 PHP 会牵连所有页面与打印件；钉 SQL 侧改动面最小。
- **钉时区而不是禁用 `NOW()`**：`NOW()` 用在几十处默认值与更新语句里，全改 PHP 反而引入新的一致性风险；同源之后混用是安全的。

自检：`api.php?act=clock_check`（需 `sec_view`）返回 `php_now`/`sql_now`/`sql_session_tz`/`skew_seconds`/`pinned`/`ok`。`ok` 要求 `skew_seconds=0` **且** `sql_session_tz='+08:00'`——只看 skew 不够，OS 时区恰好是 +08 时"没钉"也一样是 0，必须看会话时区才能证明钉的动作真的生效。已并入 `verify.sh` 线上冒烟。

验收（线上实测）：
- 钉后：`sql_session_tz` `+08:00`、`skew_seconds` 0、`pinned` true。
- 反证：另开一个不钉时区、会话设 `+00:00` 的连接，`sql_now` 与 PHP 差 `-28800` 秒（8 小时）——证明这项检查能真的抓到错位，不是永远返回 0。
- 默认值链路：建档后 `patients.created_at`（走 `CURRENT_TIMESTAMP` 默认值）与 PHP 当前时间一致。

已知边界：
- **钉的是会话，不是全局**：只影响本系统连接；面板/命令行/其他应用连同一个库仍是各自时区。
- **只钉时区，不钉时钟**：服务器本身时间漂移（NTP 失效）不在本口径内，那是运维层的事。
- **历史行不回溯**：钉之前写入的行按当时会话时区存的，值不变；若历史上有过 UTC 写入，需按业务判断是否纠正，脚本不自动改。

## 十一、JSON 响应封装单点（2026-12-01）

`api.php` 与 `import.php` 原先各写一份响应封装，而且两份**形状不一样**：`api.php` 的失败只回 `{"error":"..."}`，`import.php` 的失败回 `{"ok":false,"error":"..."}`。前端有的按 `j.error` 判、有的按 `j.ok` 判——同一套系统里"失败"长什么样，取决于你打的是哪个入口；写新页面时得先猜这个接口属于哪一类，猜错就把失败读成成功。

统一到 `lib/respond.php`（`fail()` / `ok()`），两个入口都引这一份：

| 情形 | 统一形状 |
|---|---|
| 失败 | `{"ok":false,"error":"原因"}` + HTTP 状态码 |
| 成功 | `{"ok":true, ...业务字段}` |

口径说明：
- **给失败补 `ok:false` 是向后兼容的**：按 `j.ok` 判的客户端本来就会得到假值（字段不存在也是假值），按 `j.error` 判的客户端仍能读到原因。不会把失败读成成功。
- **`ok()` 不强行覆盖业务字段里的 `ok`**：自检类接口（`fee_selfcheck`/`clock_check`）的 `ok` 是「检查是否通过」而不是「接口是否成功」，覆盖成 true 会把"没通过"伪装成"通过"。这类接口因此是 HTTP 200 + `ok:false`——接口正常返回、检查未通过。
- **打印类接口不走这里**：`print_*` 直接输出 HTML，不返回 JSON。

验收（线上实测）：`api.php?act=charge_preview&visit_id=999999` 与 `import.php?act=batch&id=0` 现在都返回 `{"ok":false,"error":"..."}`，状态码分别为 404/400；成功响应形状不变（`queue`、`import.php?act=history`）。导入页与收费页截图目检正常渲染，导入历史批次正常加载。

已知边界：
- **只统一了 JSON 入口**：`wx.php`/`m.php` 等页面型入口走 HTML 或各自的极简 JSON，不在此口径内。
- **不改变状态码语义**：仍由调用方给码（400/401/403/404/500），封装只保证形状一致。

## 十二、建档号生成单点（2026-12-01）

同一个编号规则原先在三处各写一遍：实时建档（`api.php`）、表格导入（`lib/importer.php`）、HIS 历史导入（`scripts/import_his.php`）。三份写法一旦有人改其中一份（补前缀、改位数、加校验位），同一天进来的患者就会出现两种格式的病历号——打印件、对账、医保上报都对不上，而且改完不报错。

统一到 `lib/archive.php`：`archive_no($pid)`（规则：`OPD` + 主键补零到 6 位）、`archive_assign($pdo,$pid,$extra)`（写入并返回编号，`$extra` 只允许 `birthdate`/`birthdate_est` 两列，列名白名单防拼 SQL）、`archive_check($pdo)`（空号/重号/与规则不符自检）。

口径说明：
- **用患者主键而不是流水号**：主键唯一且不可变，重号不可能发生；流水号要额外维护计数表，导入失败回滚时计数不回滚就会漏号。
- **补到 6 位、不截断**：这是历史数据的实际格式（`OPD000001…`）；患者数破百万时自然变长，不吃高位。
- **导入侧顺带写出生日期**：`archive_assign` 的 `$extra` 把建档号与出生日期放进同一条 UPDATE，少一次往返，也不会出现"编号写了、出生日期没写"的半成品。

验收（线上实测）：`archive_check` 返回 `empty=0/duplicate=0/odd_cnt=0/ok=true`（397 例存量全部与规则一致）；实时建档返回 `archive_no=OPD000433` 且库内一致；导入侧路径用 CLI 直调 `archive_assign` 验证 `archive_no=OPD000434` 且 `birthdate/birthdate_est` 一并写入。已并入 `verify.sh` 线上冒烟。

已知边界：
- **只统一生成，不统一补号**：`archive_check` 报出异形号只提示不改——异形号可能是人工指定或外部系统对接留下的，改之前要问过业务。
- **编号不含门店/年份**：连锁多门店共用一套编号空间，靠主键全局唯一；若要按门店分段得先定规则再迁移。

## 十三、CSV 导出通道单点（2026-12-01）

导出有两条通道：一次性拼串（`csv_send`，小结果集）与流式逐行（`csv_stream_start/row/end`，全库归档）。两者共用同一份逐格转义 `csv_cell_line()`（逐格加引号 + 双引号转义），这条原本就是对的。

问题在另外三处：营销触达导出、提成明细导出、登录审计导出各写了一份 `fputcsv()`。`fputcsv` 只在**必要时**加引号（含逗号/引号/换行才加），而统一通道逐格都加引号——同一批数据出来是两套字节。注释里写着"新旧两条导出通道共用同一份实现，否则新旧文件对不上账（审计底稿要能逐字节比对）"，但三处 fputcsv 正好破坏了这条。

改法：三处改为走 `csv_stream_*`，与其余导出同一份转义；顺带把登录审计导出里自写的角色映射换成 `labels_role_map()`。

验收（线上实测）：六个导出全部返回 UTF-8 BOM（`efbbbf`）开头、逐格引号格式一致——`export_visits`/`export_rx_items`/`export_patients`/`export_charge`/`export_audit`/`sec_login_export`，外加 `comm_export`（提成明细）与 `mkt_export`（营销名单，正文含逗号时仍被完整引号包裹）。

已知边界：
- **`csv_send` 与 `csv_stream_*` 仍是两套输出方式**：前者带 `Content-Length`（浏览器显示进度），后者不带（边查边发）。这是有意分层，不是漂移——转义实现是同一份，字节口径一致。
- **导出不含 Excel 公式注入防护**：单元格以 `=`/`+`/`-` 开头时 Excel 会当公式算。当前导出字段以数字与中文为主，暂未处理；要加得在 `csv_cell_line()` 里统一加前缀。

## 十四、死资产处置与入口补齐（2026-12-01）

一致性不只是"同一件事写法一样"，还包括"功能到底有没有入口"。本轮清了两类：

**① 死页面**：`reception_old_ui.php`（778 行，旧版接诊 UI）已从仓库删除。它不被任何页面引用（唯一的痕迹是自己 `$NAV_CURRENT` 指向自己），却仍在仓库里让人误以为"接诊页有两版"。要对照旧版 UI 时用 `git show 8357cee:reception_old_ui.php`。它同时也是旧模板接口 `save_rx_template`/`get_templates`（只存处方 items 的那套 `rx_templates`）的**唯一**调用方——这两个接口保留但标注为"旧接口，仅兼容"，新代码一律用 `tpl_*`（`opd_templates` 完整模板：病历要点+处方+检查+治疗）。

**② 藏起来的页面**：`print.php`（打印中心）、`reconcile.php`（三单核销）、`users.php`（账号管理）三个页面功能完整、权限守卫也齐，但**没有任何导航入口**——只能靠直接输 URL 才进得去，等于做了功能没人找得到。已补进 `nav.php`（入口仍单点，不在页面里各写一份）：

| 页面 | 闸门 | 与页面守卫的关系 |
|---|---|---|
| `print.php` | `null`（所有登录角色） | 页面本身只要求登录，闸门与守卫一致 |
| `reconcile.php` | `['cashier_close','report_view']` | 与页面守卫完全一致（日结或报表任一） |
| `users.php` | `user_manage` | 仅管理员；非管理员即使直连也只会看到"仅管理员可管理账号"提示 |

验收（线上实测）：管理员导航条出现「打印中心/三单核销/账号管理」三项；医生会话只出现前两项（无 `user_manage`），收费员会话同样只出现前两项且 `reconcile.php` 可进（有 `cashier_close`）；三页状态码 200/200/200。

同时把这条做成可重跑的检查：`verify.sh` 新增"无孤立页面"项——除白名单（登录/退出/配置/接口/跳转壳/开发工具）外，每个页面都必须**要么在 `nav.php` 里、要么被别的页面链接到**。这项检查正是靠它发现了上述三页（以及服务器上一份不在仓库里的 `import_his.php` 运维脚本，已列白名单）。

已知边界：
- **孤立检查按文件名匹配**：链接写成变量拼接（如 `href="<?= $f ?>"`）的页面会被误判为孤立，只能进白名单。
- **`rx_templates` 只标注不迁移**：那 1 条旧模板数据仍在表里，迁移到 `opd_templates` 需要人判断"哪几味药算一个完整模板"，脚本不猜。
- **`m_reception.php` 保留**：它只是跳转壳（旧链接兼容），删了会让收藏夹里的旧地址 404。
