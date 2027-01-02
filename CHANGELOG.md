# Changelog

## 2.4.3 - 2027-01-02

### Security
- 加固出站 HTTP 与 SSRF 防护：修复 `HttpClient` 的 `redirection` 参数拼写错误，新增覆盖 IPv4/IPv6、IPv4-mapped IPv6、本地/元数据地址及 DNS A/AAAA 解析的公网地址校验；AI、GSC、Bing 请求均禁用自动重定向并设置响应体上限。
- AI 错误处理脱敏 API Key / `Bearer` / `sk-*` 凭据；`OpenAiResponsesProvider` 使用独立密钥键名 `openai_responses_api_key` 并避免重复拼接 `/v1/responses`。
- 移除 Google OAuth 回调中的全局 `state` 回退，改为严格按用户隔离的 OAuth `state` 与结果 Transient；回调越权返回 HTTP 403 并保留原始 OAuth `code`。
- 收紧 REST 权限与参数边界：阻止 Author 修改孤立问题或指派他人、校验 `ignored_until` 时间格式、在 `GET /reports/summary?export=1` 强制校验 `citeoryx_export_data`、限制 `data_retention_days` 为 `1..3650` 并钳制分页上限。
- 前端新增统一 `csvExport` 公式注入防护与 `safeHttpUrl` / `safeGoogleAuthUrl` 协议过滤，覆盖内容资产、问题、规划、优化器、集成 OAuth 与修订比较链接。

### Fixed
- 修复 Rank Math（数组 robots 与现代 schema meta）、AIOSEO（v4 `aioseo_posts` 表读取与 v3 回退）、Yoast（三态 `noindex` 与 schema meta）和 SEOPress（显式 `yes` 与忽略 `none`）只读适配器。
- 升级 `CITEORYX_DB_VERSION` 至 `2026072205` 并修正 `SchemaManager` 的 `dbDelta` 建表语句与 `(content_id, issue_code)` 复合索引。
- 修复 `BlockParser` 多行链接与短代码字数统计、`ContentScanner` 相对 URL 解析与增量保留外链状态码、`LinkChecker` 仅在 400/403/405/501 回退 GET 及批内去重。
- 修复 `MetricsRepository` 为原子 `ON DUPLICATE KEY UPDATE`、UTC 窗口与 SQL `GROUP BY` 聚合；`GoogleSearchConsole` 新增精确页级汇总 `get_page_totals()`，`BingWebmasterTools` 补齐日期窗口过滤。
- 修复 `HealthScorer` 接入 28 天搜索表现权重（20%）及零值日期/忽略状态处理；`RevisionDraftService` 改为对持久化修订字段计算哈希防止 KSES 误判。
- 修复 `Scheduler` 与 `AiAnalysisQueue` 并发批次锁、取消中断检查及僵死任务超时回收；修复 `Privacy` 导出结构与擦除范围，并补齐 Multisite 激活、缓存隔离与卸载清理。
- 修复前端 `PlanningCalendar` 操作锁遗漏 `return`、`Dashboard` / `Issues` / `Reports` / `Integrations` / `AiAnalysisPanel` 竞态与轮询熔断、`reportPdf` 异步编码挂起及 782px 响应式样式。

### Changed
- 升级后台入口至 React 18 `createRoot`（保留兼容回退），注册 `wp_set_script_translations()`，统一中文化状态/严重度/分类标签并移除 AI 表单硬编码示例域名。
- 补齐 `SeoPluginAdaptersTest` 及多项 PHPUnit / Jest 回归测试；修正 `bin/build-release.ps1` 打包 `languages/` 文件与同步全部项目技术文档。

## 2.4.2 - 2026-12-27

### Fixed
- 修复 `BlockParser::word_count()` 使用 `str_word_count()` 导致中文/CJK 文章字数为 0、进而引发薄内容误报与评分失真的问题；同时支持 Gutenberg 与原始 HTML 块中的标题解析。
- 修正 `IssueEngine` 标题结构规则：改为检测正文重复 H1 及长文缺失 H2，消除对标准 WordPress 文章（主题将文章标题渲染为 H1）的批量误报；优化器推荐标题同步调整为“优化标题层级结构”。
- 修复扫描顺序导致的内链 `target_content_id` 缺失与假孤立页（`CX_LINK_ORPHANED`）问题，扫描到目标文章时自动回填既有内链关联。
- 新增 `wp_trash_post` 与 `before_delete_post` 生命周期清理，文章移入回收站或删除时同步清理库存、问题、链接与指标记录。
- 修复僵死扫描任务永久阻塞后续扫描的问题：`ScanRunRepository::find_running()` 自动超时回收 30 分钟无进展的任务，并新增 `POST /scans/{id}/cancel` 取消端点；扫描批次改用不可变 post ID 游标并记录单篇分析异常日志。
- 修复 `Deactivator::deactivate()` 未清除带参数 WP-Cron/Action Scheduler 任务及遗漏 `citeoryx_run_ai_analysis` 的问题；`Activator::activate()` 重激活时不再覆写用户已设置的卸载偏好。
- 补齐 `uninstall.php` 清理清单：新增 `citeoryx_ai_enabled`、`citeoryx_ai_timeout`、动态 AI 锁选项、动态 Transient、Revision postmeta 及直接卸载时的计划任务清理。
- 修复 `KeyStore` 加密密钥选项被设为 `autoload = true` 的问题，并将 OpenSSL 回退路径升级为 AES-256-GCM 认证加密（保持对旧 CBC 密文的兼容解密）。
- 修复 `GoogleOAuth` state Transient 未按用户隔离的问题，并改用 `wp_safe_remote_post` 且在刷新 Token 时保留轮换后的 `refresh_token`。
- 修复 `App.js` 中 `hashchange` 监听 `useEffect` 缺少依赖数组导致的重复绑定，以及 `Scheduler::recalc_health_batch()` 尾批多调度一次空批次的问题。

### Changed
- 实装 `HealthScorer` 的问题扣分逻辑（断链、孤立页、外部 canonical、标题结构、证据缺失），在尚未导入搜索指标时自动归一化有效维度权重并输出动态置信度；补全 `AiReadinessScorer` 的 `structure_extract` 评分与动态置信度。
- 将 `IssueEngine::resolve_missing()` 中的直接 `$wpdb` 写入迁入 `IssueRepository::resolve_missing()`，严格遵循 Repository 数据访问边界。
- 整理项目目录结构：归拢技术文档与复盘案例至 `docs/` 与 `docs/references/`，迁移 Playwright E2E 至 `tests/e2e/`，将发布构建与校验脚本纳入受版本控制的 `bin/build-release.ps1` 与 `bin/verify-release.ps1`，并将测试缓存与诊断产物统一输出至 `.cache/`。
- 补齐 `readme.txt` 外部服务声明，测试兼容版本更新为 WordPress 7.0。

## 2.4.1 - 2026-10-16

### Fixed
- 增量扫描以入队时间更新水位，包含同秒修改；存在失败项目时保留旧水位，避免扫描期间修改及失败文章被后续扫描跳过。
- 修改文章 slug 后按文章 ID 更新原库存记录，保留复核状态和关联数据，避免重复入库。
- 变更检测按固定时间窗口和文章 ID 游标分批续接，避免超过 100 篇修改或同秒修改时漏扫，调度失败时保留待处理窗口。
- 问题状态更新后刷新当前页，末页清空时自动返回有效页，避免旧页覆盖与分页入口丢失。
- 后台响应 hash 跳转和浏览器历史导航，普通页签切换不重复挂载。

### Changed
- 插件首页（Visit plugin site）改为 GitHub 仓库地址。

## 2.4.0 - 2026-10-13

### Added
- 新增 WordPress 核心版本与 `wordpress-develop` 测试 tag 的独立解析器及回归测试
- 新增项目一致性检查，自动校验发布版本并阻止覆盖率与临时输出进入 Git
- 新增 Onboarding 表单验证状态传递的前端回归测试
- 新增可切换 `cli` / `tests-cli` 的 Playwright 环境目标，并在 WordPress 6.6.7 与 7.0.4 完成真实后台旅程验证
- 新增扫描任务创建与首次进度轮询的真实 Playwright 后台旅程
- 新增问题列表查看、解决和状态筛选的真实 Playwright 后台旅程
- 新增优化器规则建议、字段差异预览、安全创建 Revision、审核发布、重新扫描验证及 7/28 天效果展示的真实 Playwright 后台旅程
- 新增 AI 深度分析任务创建、后台轮询和结构化结果展示的 Playwright 旅程，外部提供商响应使用确定性浏览器 mock
- 新增总览与报告聚合响应的 5 分钟版本化缓存，并由内容、问题、扫描、指标及 SEO 插件状态写入统一触发合并失效

### Removed
- 删除 5 份一次性过程总结文档（`UPGRADE-REPORT.md`、`UPGRADE-SUMMARY.md`、`FORM-VALIDATION-SUMMARY.md`、`UI-UX-OPTIMIZATION-SUMMARY.md`、`RELEASE-2.3.1.md`），共 1477 行；结论已由 CHANGELOG 与 `dev-progress.md` 承载
- 删除 `BaseController::verify_nonce()` 死代码，该方法自引入起零调用（WordPress REST 对 cookie 认证已强制校验 nonce）

### Changed
- 确立 `CLAUDE.md` 为 AI 助手文档的唯一事实源，`AI-GUIDELINES.md` 精简为共享上下文，不再维护第四份完整副本
- 修正 `AI-GUIDELINES.md`、`.cursorrules`、`.github/copilot-instructions.md`、`CONTRIBUTING.md` 中与代码不符的命名规范、表名、REST schema 与集成目录结论
- 合并 `references/` 中记录同一 Sub2API Responses 协议问题的两份案例笔记
- 扫描任务的 `config_json` 游标写入移入 `ScanRunRepository::update_config()`，`Scheduler` 不再直接操作 `$wpdb`
- `Scheduler` 改为注入 `ContentRepository`，健康分重算批次不再在方法内自行实例化仓储
- 更新 `SECURITY.md` 支持版本表至 2.3.x
- 统一架构、测试和发布文档中的目录及 2.3.1 版本信息
- 固定 PHP 与 Shell 脚本使用 LF 换行，并关闭 wp-env 中的 WordPress 自动升级
- 将 E2E 使用的 wp-env 固定版本从 11.11.0 升至 11.16.0，修复 Debian bullseye 基础镜像 apt 404 导致的 CI 失败
- Playwright 全局准备现在会幂等激活 Citeoryx，不再依赖人工环境状态
- 内容资产、问题与机会列表固定使用每页 20 条的服务端分页；优化器内容选择器改为可翻页加载，不再一次请求 100 条内容

### Fixed
- 修复 WordPress 最新主版本省略 `.0` 时，PHP CI 错误请求不存在的 `wordpress-develop` tag 并返回 404 的问题
- 修复 Onboarding 已生成字段错误但未传递到站点画像表单的问题
- 修复现有 JavaScript 与 CSS 代码规范错误
- 修复 Windows Node.js 无法通过 `execFileSync` 直接执行 `npx.cmd` 的问题
- 修复 Optimizer 测试依赖缺失及日历测试使用过期固定日期的问题
- 修复解决问题后快速切换状态时，较早的列表响应覆盖当前筛选结果的问题
- 修复内容资产和规划页快速翻页或切换筛选时，较早响应可能覆盖最新结果的问题
- 修复优化分析进行中切换内容时，较早响应可能回填到当前选择的问题
- 修复扫描失败后 Dashboard 自动刷新会清除后端失败原因的问题
- 修复 GSC/Bing 连接验证期间仍可断开，导致较早验证结果污染断开状态的问题
- 修复内容日历复核写入与刷新期间仍可重复复核或手动刷新，造成请求交错的问题
- 修复 AI 状态使用固定间隔轮询时慢请求相互重叠，增加负载并可能乱序更新的问题
- 修复优化闭环刷新期间切换内容后，旧修订面板响应可能恢复先前内容的问题
- 修复创建 Revision、刷新闭环状态与重新扫描验证可并发执行，导致较早响应覆盖新工作流状态的问题
- 修复 GSC/Bing 操作后的状态刷新会卸载 AI 设置表单并丢失尚未保存字段的问题

## 2.3.1 - 2026-07-30

### Added
- 新增统一的日志类 `Logger`，规范化调试输出
- Dashboard、Inventory、Issues 添加友好的空状态提示
- 添加移动端响应式优化（支持 782px 和 600px 断点）
- Onboarding 表单添加字段级实时验证和错误提示

### Changed
- 调试日志统一使用 `Logger` 类，支持结构化上下文
- 优化前端构建产物（84KB JS + 9.73KB CSS）
- 改进空列表显示，提供清晰的操作引导
- 表单验证在用户输入时提供即时反馈

### Fixed
- 清理同步冲突文件 `SearchIntegrationHealth.sync-conflict-*.php`
- 规范化 4 处 `error_log()` 调用
- 修复表格和分页组件在条件渲染时的布局问题

### Development
- 统一 AI 工具开发文档（CLAUDE.md、.cursorrules、copilot-instructions.md）
- 新增通用 AI 开发指南 `AI-GUIDELINES.md`

## 2.3.0 - 2026-07-25

### Added
- 已验证的 Revision 新增发布后 7/28 天搜索效果对比，按 Google Search Console 与 Bing 来源独立展示点击、展示、CTR 和平均排名变化，并标识数据收集状态。

## 2.2.4 - 2026-07-25

### Added
- 规则优化建议新增可展开的证据面板，显示问题引擎记录的计数、URL、标题结构与 robots 指令等白名单证据。
- 优化器新增基于本地标题与焦点关键词的内链建议，排除已链接及非公开目标，并提供建议锚文本和相关度依据。
- Revision 工作流新增待审核、已应用未发布、发布待扫描、已验证和偏离提案状态，并可在优化器中触发发布后扫描验证。

## 2.2.3 - 2026-07-24

### Changed
- AI 设置移动到集成页顶部，Sub2API / OpenAI Responses（Codex）入口前置；当 Sub2API 根地址误填在普通兼容模式时可一键切换协议。

### Fixed
- Responses 请求显式使用非流式模式，并兼容 `response.completed` 封装、SSE 文本增量和常见第三方返回结构。
- AI 连接测试现在区分 HTML 控制面板、空响应、无效 JSON、HTTP 错误和无文本协议响应，同时只展示安全错误字段。

## 2.2.2 - 2026-07-24

### Fixed
- 集成页全局通知现在独占双栏布局的一整行，不再被相邻 Google 卡片拉伸成大块红色区域。
- 当 Sub2API 服务根地址误填在普通 OpenAI 兼容模式时，设置页会明确提示改用 OpenAI Responses API，不自动改写用户 URL。

## 2.2.1 - 2026-07-24

### Added
- AI 设置新增独立启用状态和 10-180 秒请求超时，保存值会实际应用到提供商 HTTP 请求。
- AI 设置展示官方固定端点、加密密钥状态、数据发送范围说明和内容优化器快捷入口。

### Changed
- AI 设置按服务商/模型、端点/API Key 的两列结构重排，并拆分为独立表单、标题状态和操作组件。
- 禁用 AI 时保留已保存的服务商、模型、兼容 URL 和加密密钥；连接测试仍可验证已保存配置。

### Fixed
- 优化器现在区分“AI 已关闭”和“提供商未配置”，不再把主动关闭误报为配置缺失。
- 旧版客户端未提交 `enabled` 字段时，选择非 `none` 服务商仍会默认启用，避免升级后行为倒退。

## 2.2.0 - 2026-07-24

### Added
- 内容优化器新增 AI 深度分析工作流，展示引用潜力、置信度、优势、薄弱点和结构化改进建议。
- 新增短期 AI 任务状态与最近任务恢复，用户刷新或返回页面后可继续查看 `queued`、`running`、`completed`、`failed` 状态。

### Changed
- AI 内容分析从同步双请求改为 Action Scheduler / WordPress Cron 后台任务，同一用户与同一内容的活动任务自动复用，避免重复调用上游 API。
- 优化器拆分为页面控制、规则结果、AI 任务和 AI 结果组件，并在宽屏使用双栏工作区；现有规则评分和 Revision 审核流程保持不变。
- OpenAI、Anthropic 及兼容提供商现在可解析代码块或简短说明包裹的 JSON 对象。

### Security
- AI 任务结果按发起用户和内容隔离，REST 响应不暴露内部用户 ID、API Key、上游响应正文或异常详情。

## 2.1.7 - 2026-07-23

### Added
- 新增 OpenAI Responses API（Sub2API / Codex）模式：填写服务根地址后按 Responses 协议请求 `/v1/responses`，使用 `input` 请求体与 `store: false`。

### Fixed
- AI 连接测试失败时返回安全的 HTTP 状态或网络错误，不再仅显示无法定位的泛化提示。

## 2.1.6 - 2026-07-23

### Fixed
- OpenAI / Anthropic 兼容 API 现在原样使用用户填写的完整 HTTPS 请求 URL，不再自动追加 `/chat/completions` 或 `/messages`。
- 自定义请求 URL 允许查询参数，同时继续拒绝 URL 用户信息和片段，并使用 WordPress 安全 HTTP 客户端。

## 2.1.5 - 2026-07-22

### Fixed
- “测试连接”按钮现在只依据服务端确认的活动提供商与已保存 Key 启用，不再被浏览器自动填充或表单显示值错误禁用。
- API Key 输入框声明为新密码字段，降低浏览器和密码管理器复用登录凭据的概率。

## 2.1.4 - 2026-07-22

### Fixed
- 修复 AI 设置保存后状态接口把提供商对象传给字符串参数引发的 `TypeError`，保存完成后“测试连接”按钮现在可以正常启用。

## 2.1.3 - 2026-07-22

### Fixed
- AI 提供商设置新增“测试连接”按钮，使用已保存的 API Key、模型和端点发送最小请求，并明确显示成功或失败结果。
- 有未保存的提供商、Key、模型或端点变更时禁用连接测试，避免误把旧配置的测试结果当作当前输入结果。

## 2.1.2 - 2026-07-22

### Added
- 新增 Anthropic Messages API 适配器，以及 OpenAI / Anthropic 协议兼容第三方 API 的自定义 HTTPS 基础地址和模型配置。
- AI 集成页新增 Anthropic 与两种兼容模式，集成卡片改为响应式双栏布局，AI 配置卡片全宽显示。

### Security
- 自定义 AI API 地址仅接受无查询参数的 HTTPS 基础地址，调用统一走 WordPress 安全 HTTP 客户端；密钥继续加密存储且不返回给浏览器。

## 2.1.1 - 2026-07-22

### Fixed
- 空站点画像在 Settings REST 响应中固定为对象，避免首次引导被前端契约校验拒绝。
- 修复 WordPress TabPanel 的初始页属性，使 `#/reports` 深链接正确打开报告页。
- 修复 PHP 8.4 WPCS 检查中的 `SearchSchedulerTest` 关联数组格式错误。

## 2.1.0 - 2026-07-21

### Added
- 新增基于 WordPress 原生定时文章的发布计划、按站点审查周期计算的过期内容提醒及复核完成操作。
- 新增基于本地 Google/Bing 查询快照的主题机会发现、分页 REST 端点与后台内容规划页。
- 新增 Bing Webmaster Tools API Key 集成、连接验证、站点与页面查询统计读取。
- 新增 Google / Bing 搜索表现定时分批导入、本地历史快照、连接健康状态与连续失败告警。
- 新增项目级 WPCS 规则集并将编码规范检查升级为 CI 阻断条件；数据库表名统一使用 `%i` 标识符占位符。
- 补齐首次站点画像：核心内容类型、主要语言/地区、更新节奏、风险等级与默认审查周期。
- Settings REST 响应新增 `profile_complete` 和由 WordPress 实际公开内容类型生成的 `profile_options`。
- 新增 Settings REST 契约测试，覆盖完整保存和无效请求不写入。
- 全量与增量扫描改为持久化后台批次任务，支持 Action Scheduler / WordPress Cron、进度轮询和重复触发去重。
- 根据问题与健康分生成内容资产状态，恢复总览统计和筛选能力。
- 扫描器现在按主机解析绝对/协议相对链接，并排除 `mailto:`、`tel:` 等非 HTTP 链接。
- 新增站点汇总报告 REST 端点和后台报告页，展示内容评分、状态分布、待处理问题与最近扫描，并支持安全 CSV 导出。
- 新增浏览器端 A4 PDF 报告导出，支持中文、自动分页、续表标题、页眉页脚与页码。
- 新增可配置的每周邮件周报、测试发送端点和发送状态记录，按站点时区调度并防止同一 ISO 周重复发送。
- 新增扫描完成后的严重问题邮件汇总，覆盖 `critical`/`high` 待处理问题，并按问题集合去重。
- 新增基于 wp-env 的 Playwright E2E，覆盖首次引导、后台导航和 PDF 报告下载，并在 CI 保留失败诊断产物。
- 优化工作台新增标题、摘要、正文的字段级差异预览，以及带权限、并发校验和幂等保护的 WordPress Revision 创建流程；父内容不会被修改或发布。

### Fixed
- 首次设置接口不再因可选的周报状态读取失败而整体返回 500，后台也不再直接显示服务器 HTML 错误页。
- 修正 Composer PSR-4 namespace 前缀，确保生成 `vendor` 后仍能自动加载插件类。
- 外链检查改为不可变 ID 游标，避免达到批次大小后永久续排；HEAD 失败时会使用 GET 复核。
- 初始设置加载失败时不再被误判为“尚未完成画像”，页面现在显示原始错误和重试操作。
- 设置接口不再接受缺失、非法枚举、失效内容类型或字符串布尔值后静默保存。
- 首次设置保存成功后直接采用服务端响应切换页面，避免二次 GET 失败导致停留在引导页。
- 修复 Action Scheduler 单篇扫描未注册执行 Hook、外链域名被误判为不安全、问题记录重复插入和后台子菜单导航失效。
- 卸载时清理加密凭据、运行选项和插件权限；停用时清除全部 Cron / Action Scheduler 任务。
- 队列调度失败会将扫描任务标记为 `failed`，REST 列表和问题更新接口拒绝数组型非法输入。
- 修复指标聚合空结果告警，并让条件消失时的 `in_progress` 问题正确转为已解决。
- 固定与 `@wordpress/scripts@27` 兼容的 TypeScript 5.4.x，恢复 JS lint；优化器不再引用不存在的 `Badge` 组件。
- 后台菜单现在只展示已实现页面，所有子菜单都渲染 React 容器，并与实际标签页 slug 保持一致。
- Author 和 Contributor 仅能访问本人创建的内容；问题、优化建议与 AI 请求增加对象级权限校验，后台标签和导出操作同步按能力隐藏。

## 2.0.1 - 2026-07-20

### Fixed
- 修复 onboarding 页面保存站点画像时 `main_region` 字段触发的 PHP 8 TypeError（`Cannot access offset of type string on string`）。
- `SettingsController` 现在会对 `profile` 和 `settings` 参数先做 `is_array` 校验，再进入 sanitize。

## 2.0.0 - 2026-07-13

### Added
- 初始版本：Citeoryx 品牌升级。
- 内容资产盘点与本地扫描。
- SEO 插件兼容层（Rank Math / Yoast / AIOSEO / SEOPress）。
- 内部链接图谱、孤儿页检测、失效链接占位。
- 内容健康评分与 AI 可发现性准备度评分。
- 问题与机会引擎（Noindex、Canonical、内容过时、薄内容、缺失 H1、作者不明、证据缺失等）。
- REST API（Dashboard、Content、Issues、Scans、Settings）。
- React 管理后台（总览、内容资产、问题、设置）。
- Action Scheduler / Cron 集成。
- 隐私导出与擦除支持。
- 加密的 API Key 存储。
- 安全的外部 HTTP 请求封装。
