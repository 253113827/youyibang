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

## 验证记录

截图归档于 `stage2-shots/`：
- `mobile_charge_queue.png`：收费台窄屏队列视图，底部三键（队列/详情/日结）完整，队列金额红色右对齐，导航不截断。
- `mobile_charge_detail.png`：点击队列后自动切详情，就诊信息卡、应收明细表（项目/规格/数量/单价/金额）完整可读，无列挤压。
- `mobile_dispense_detail.png`：药房详情视图，应发清单五列完整，底部切换条「今日发药」键名正确。
- `mobile_report.png`：业绩报表窄屏，KPI 两列、导航横排、医生榜表格横向可滚动。

样式生效性用无头浏览器读计算样式核验：`body` 字号 15px、`table.ptable` 在窄屏为 `display:block`（横向滚动容器）、`.navbar` 为 `overflow-x:auto`。

## 已知边界

- **无头浏览器最小视口 500px**：Chrome headless 的 `--window-size` 低于 500 时实际视口仍为 500，截图会按 500 布局后再裁到目标宽度。因此验证以 500×900 为准，真实 390px 手机同属 <760 断点，单栏与自适应宽度表现一致，但未在真机 390px 上逐页复核。
- 宽表格采用「横向滚动」而非「卡片化重排」：列多时需左右滑动才能看全，未做 `data-label` 卡片化（会牵动各页渲染函数）。
- 打印页 `print.php` 的预览 iframe 按固定页宽渲染，手机上需横向滚动查看，未做缩放适配。
- 未做 PWA（离线缓存、添加到主屏、全屏启动）；未做手势返回与下拉刷新。
- iOS 输入框统一 16px 是为规避聚焦缩放，个别紧凑表单在窄屏会略微变高。
