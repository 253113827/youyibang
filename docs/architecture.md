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
