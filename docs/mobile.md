# 移动端适配（阶段二第 8 项）

## 目标

门诊实际使用场景里，收费、发药、接诊、看报表大量发生在手机/平板上。桌面三栏工作台在窄屏会互相挤压（队列、详情、汇总三栏并排），宽表格会被压成竖排单字，输入框字号过小会触发 iOS 聚焦缩放。本项在不改动桌面布局、不改动业务逻辑的前提下补齐窄屏可用性。

## 策略

| 层级 | 文件 | 作用 |
| --- | --- | --- |
| 通用兜底层 | `assets/mobile.css` | 仅 ≤760px 生效：宽表格横向滚动、输入控件 16px、触控目标最小高度、弹窗限宽限高、导航可滚动 |
| 三栏工作台适配 | `assets/mobile-3col.css` + `assets/mobile-3col.js` | 收费台/药房三栏改单栏 + 底部视图切换条，点队列项自动切详情 |
| 页面既有断点 | 各页内联 `@media` | 保留原有适配（如接诊台 900px 视图切换、报表 900px KPI 两列） |

原则：
- 桌面端零改动。所有新规则都放在媒体查询内，三栏切换脚本以 `matchMedia` 为前置条件。
- 不重写 DOM。三栏切换条由脚本注入，页面原有结构保持，避免影响既有 JS。
- 业务口径不变。适配只涉及布局，金额/权限/流程仍由服务端与原有脚本决定。

## 三栏工作台改造（charge.php / dispense.php）

窄屏下：
- 导航栏隐藏诊所名与未启用模块（`.clinic`/`.mod`），链接缩字号并允许横向滚动。
- 工作台由 `grid-template-columns:280px 1fr 300px` 改为单栏，`body[data-view]` 控制显示哪一栏：`queue`（队列）/`mid`（详情）/`day`（汇总）。
- 底部固定切换条三键，当前视图高亮；键名取自右栏卡片标题（收费页「日结」、药房页「今日发药」），取不到则用「汇总」。
- 点队列项 120ms 后自动切详情；队列首次加载自动选中第一条时，通过 `MutationObserver` 监听详情区填充同样自动切换，省掉二次点击。
- 支付方式表单由两列改单列，合计金额字号下调避免撑破。

## 接入清单

已接入通用兜底层（19 页）：charge、dispense、reception、audit、appointment、appointment_admin、case、family、index、patient_profile、patient_query、patients、print、reconcile、report、stock、upload、login、analytics、board。

其中 charge、dispense 额外接入三栏适配层。

未接入：`import.php`/`presets.php`/`rules.php`（纯 JSON 接口，无 HTML）、`logout.php`（无输出）、`m_reception.php`（跳转壳）、`reception_old_ui.php`（历史备份页）。

## 自带卡片化表格的共存机制（mtcard）

部分页面（`patients.php`、`appointment_admin.php`）本来就带窄屏卡片化布局：页面内 `@media` 把 `thead` 隐藏、`tr` 改块级、`td` 用 `data-l` 属性做「标签 + 值」左右排列。

通用兜底层默认把所有宽表格转成横向滚动容器，其中 `table.ptable > thead { display: table }` 的特异性高于页面自带的 `.ptable thead { display: none }`，会**把已卡片化的表头又拽回来**，结果出现「表头横排被截断、数据行却是卡片」的矛盾画面。

解决方式：这类表格加标记类 `mtcard`，`mobile.css` 在通用规则之后给出同特异性覆盖，恢复卡片化：

| 规则 | 作用 |
| --- | --- |
| `table.mtcard { overflow-x: visible }` | 关掉横向滚动容器 |
| `table.mtcard > thead { display: none }` | 隐藏表头（与卡片化一致） |
| `table.mtcard > tbody { display: block; width: auto }` | tbody 不再被改回 `table` |
| `table.mtcard > tbody > tr > td` | 块级 + flex 左右分布 + `td::before{content:attr(data-l)}` |

**断点必须对齐**：页面自带卡片化多在 ≤640px 生效，而兜底层是 ≤760px。若兜底层只隐藏表头、卡片化仍靠页面规则，641-760px 区间会出现「无表头的横向表格」。因此 `mobile.css` 里把卡片化规则完整实现一遍，覆盖整个 ≤760px 区间，不依赖页面自身断点。

标记名用 `mtcard` 而非 `card`，因为 `mobile.css` 末尾已有 `.card { padding: 12px }`，复用 `card` 会给表格加内边距、破坏行卡片。

## 按角色移动工作台（2026-12-01）

上面这些是「窄屏能看」的兜底；本项补的是「手机上该干什么」——按角色给出今日待办与常用入口。

| 文件 | 作用 |
| --- | --- |
| `lib/mobile.php` | 待办口径与模块清单单点实现（`m_todo()`/`m_modules()`/`m_role_cn()`） |
| `m.php` | 移动工作台页面（身份条 + 今天的活 + 常用功能九宫格 + 底部两 tab） |
| `nav.php` | 增「📱移动端」入口；导航换行铺开 + `--navh` 变量 + 工具条控件宽度上限 |

口径与验收细节见 `docs/api.md`「移动端全角色工作台」章。要点：

- 待办按角色分：医生只看自己名下（`doctor_id`），收费/药房/前台看全院当日，管理员并集；数字与各业务页同源，不做第二套统计。
- 常用功能按 `can()` 过滤，没权限的入口不显示。
- 有数项铺开、0 值项收进折叠区（十张 0 卡会把常用功能推到屏外）。
- 页面只读，动作跳回业务页。

## 导航在宽屏的可见性（2026-12-01 修正）

原先 `.navbar` 是 `height:44px;overflow-x:auto`：26 个入口在 1400px 下装不满，右侧「审方台账/卫健监管/导出」藏在滚动条后，鼠标滚轮不横滚，实际等于看不见。现改为 `flex-wrap:wrap;height:auto`，桌面与手机都换行铺开，入口全可见。

连带修三处：

1. 导航高度不再固定，页面里写死 `top:46px` 的 sticky 工具条（charge/reconcile/audit/stock/dispense/reception）改用 `top:var(--navh,46px)`，由导航脚本写入实际高度，避免压住导航。
2. 接诊页窄屏视图切换条原写死 `top:44px`，换行后会压住导航顶部入口，改为随内容流排布（`position:static`）。
3. 工具条日期/搜索框被全局 input 规则撑成整行，把同行筛选按钮挤成竖排单字，统一 `max-width:180px;width:auto` + 按钮 `flex:none;white-space:nowrap`。

代价：手机上导航占 3-4 行（约 150px）。未做汉堡折叠菜单（需改 DOM 结构、影响 26 个页面），留待后续。

## 验证记录

截图归档于 `.evidence/`（该目录在 `.gitignore` 内，仅留本地，不入库）：

- `10_py_placeholder.png`：患者管理搜索框提示「搜索姓名/电话/身份证/建档号/拼音简拼」完整可见（初版带「（如 lcx）」示例会被输入框宽度截断，已缩短文案、示例移到 `title`）。
- `11_py_lcx_desk.png`：宽屏搜 `lcx` 命中 2 条「李晨曦」，表格版式未受改动影响。
- `12_py_lcx_mobile500.png`：500×900 窄屏，表头已隐藏，患者记录为「姓名→李晨曦 / 性别年龄→女20岁 / 电话→138…」卡片式排列，无截断重叠。
- `13_py_lcx_mobile700.png`：700×900 中间断点（641-760 区间），卡片化同样生效，验证断点对齐修复。
- `14_reception_hist_desk.png`：接诊页右栏「患者历史」面板，选中患者后列出 3 条历次就诊，当前那条带「本次」绿标（1400×900）。
- `15_reception_hist_mobile500.png`：500×900 手机「AI/历史」视图，右栏独占首屏，患者历史面板顶距 256px 直接可见，条目无截断溢出。
- `16_users_kick_desk.png`：账号管理页操作列「编辑/重置密码/强制下线」三项同行，未溢出（1400×900）。
- `17_users_kick_mobile500.png`：500×900 卡片化后操作行三项右对齐完整可见，无被挤出视口。
早期移动端截图（收费台队列/详情、药房详情、报表窄屏）生成于 `/tmp`，未随仓库归档，仅在上轮对话中做过目检。

样式生效性用无头浏览器读计算样式核验：`body` 字号 15px、`table.ptable` 在窄屏为 `display:block`、`table.mtcard > thead` 为 `display:none`、`.navbar` 为 `flex-wrap:wrap;height:auto`（2026-12-01 由横向滚动改为换行铺开，见上一节）。

## 已知边界

- **无头浏览器最小视口 500px**：Chrome headless 的 `--window-size` 低于 500 时实际视口仍为 500，截图会按 500 布局后再裁到目标宽度。因此验证以 500×900 为准，真实 390px 手机同属 <760 断点，单栏与自适应宽度表现一致，但未在真机 390px 上逐页复核。
- 卡片化仅覆盖本来就支持的页面（`patients.php`、`appointment_admin.php`、`users.php`）；其余页面走横向滚动，列多时需左右滑动才能看全。未对全部页面做卡片化，因为会牵动各页渲染函数。
- `users.php` 的卡片化规则内联在页面里（未走 `mobile.css`，该页不加载此文件）：若沿用横向滚动，「操作」列会被挤出 500px 视口，编辑入口不可见，所以改为每行卡片、操作按钮固定在卡片底部。
- 标记 `mtcard` 的表格必须提供 `data-l` 属性，否则卡片左侧标签为空；新增页面若要卡片化需同时补该属性。
- 打印页 `print.php` 的预览 iframe 按固定页宽渲染，手机上需横向滚动查看，未做缩放适配。
- **视图互斥已修正**：`≤900px` 下 `queue`/`dx` 视图会隐藏 `.col.mid`（原先中栏一直显示，切到「AI/历史」时右栏被整页表单顶到最底部，患者历史在手机上够不着）。三视图现在真正互斥：队列→仅左栏、接诊→仅中栏、AI·历史→仅右栏。
- 未做 PWA（离线缓存、添加到主屏、全屏启动）；未做手势返回与下拉刷新。
- iOS 输入框统一 16px 是为规避聚焦缩放，个别紧凑表单在窄屏会略微变高。
