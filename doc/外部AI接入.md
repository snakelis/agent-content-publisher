# 外部AI接入

HTTP、MCP 和后台共用同一套业务规则。本文按需查询接入与接口，不是首次必读全文；唯一运营规则见[产品与流程](产品与流程.md)。开发与执行器协议见[系统架构](系统架构.md)。

## 一句话接入的目标

复制一段短指令，让 AI 使用已有私密凭据，自行发现最新规范和实际绑定公众号。默认复制不附全文、经验或测试实例名称；完整资料下载供人工查阅。演示模式只能分析离线示例，不能声称真实连接。

## 模板：完整接入指令

```text
{{mode_notice}}
请接入我的内容工作台：{{system_url}}，预期公众号：{{account_name}}。使用私下配置的独立令牌，不回显密钥；已有配置直接复用，缺失时报告。HTTP 使用 Authorization: Bearer 与 Accept: application/json。
先 GET {{system_url}}/api/v1/agent/bootstrap，确认 lightweight-1、实际绑定公众号和权限；从 document_catalog 只读取 required=true 的运营规则，记录 required_version。其他文档按需读章节，经验先按返回入口读摘要，再读取相关片段；用实际账号 ID 读取 /api/v1/agent/accounts/{account}/context 核对写作说明与默认值。与预期公众号不符就停止。
MCP 已配置时可用 {{system_url}}/api/v1/agent/mcp：先 publisher_bootstrap，再用 publisher_read_document、publisher_read_experience（summary=true）和 publisher_read_context 读取同样资料。
首次接入只读验证，报告真实版本、账号、权限、平台准备情况和缺口；之后沿用我的授权。选题、篇数、排期、写稿和真实定时任务由你管理，系统从成稿交付后按单篇配置推进。收稿不等于草稿保存或发表，按真实结果回报；正文自查由你负责，采集按需触发。不把一次接通当持续运行。
```

## 首次配置与接入回执

管理员在运维为每个 AI 签发绑定一个公众号的独立令牌，私下配置 PUBLISHER_BASE_URL、PUBLISHER_TOKEN；MCP 则配置远程地址与 Bearer 请求头。实例名称只是凭据标签，实际身份由认证返回，不能照抄页面上的测试实例。后台 Cookie 和公众号扫码不是内容 AI 认证。

回执包括：实际 contract_version、required_version、已读资料、绑定账号与时区、允许能力、platform 中的登录／执行器／真实执行开关、自己的定时能力和配置缺口。接口权限不等于平台当前可执行。401、403、HTML、网络失败如实区分；不回显令牌、不为接通测试自动交稿或发表。

## 首次读取

bootstrap 返回 document_catalog（id/title/version/required/url），只读必读 rules；documents 路径保留兼容。required_version 只覆盖必读规范，rules_version 仍覆盖全部文档，单份 version 独立。操作前刷新实际文章、账号状态；仅变更的必读规范需要重读。

context 默认仅含本号配置、最近 5 篇文章和 3 份复盘摘要；更多内容按 links 分页读取，不把首次接入变成历史下载。经验先 GET /experience?summary=1 获得 revision、字符数及 next；需要时按 next 分片读取，每片默认 2000 字符。维护经验前读取完整现有内容与最新 revision，不用片段覆盖全文。

按需查询 GET /documents/{id}?outline=1 获取章节，再用 section=章节原名读取对应段；例如 integration 的“交付与后续操作的实际调用”。不为调用一个接口再读全部架构。

## 正式服务接通后的最小连接检查

以下命令仅使用秘密配置，不输出令牌。成功信封的数据在 data；示例只读。

```bash
curl --fail-with-body --silent --show-error -H "Authorization: Bearer ${PUBLISHER_TOKEN}" -H 'Accept: application/json' "${PUBLISHER_BASE_URL}/api/v1/agent/bootstrap"
```

## 交付与后续操作的实际调用

以下路径相对 /api/v1/agent；A=accounts/{bootstrap.account.id}，B=A/articles/{article.id}。写操作统一带 Idempotency-Key UUID；更新带最新 expected_revision；相同意图网络重试保持同键。时间是带时区的 ISO 8601，日期范围 YYYY-MM-DD。成功信封见 data，分页见 meta.pagination，202 只代表接受，按 operation.href 查询最终结果。原稿材料限制和时间规则以运营规范为准。

| 请求 | 参数／用途 | MCP |
|---|---|---|
| POST A/articles | multipart title、word、cover；可选 target、delivery_at、wait_minutes | publisher_submit_article |
| GET A/articles | page/per_page（最多100）、search、state、source；结果不夹带事件全文 | publisher_list_articles |
| GET B；GET B/preview | 当前身份、状态、allowed_actions；正文预览 | publisher_get_article；publisher_read_preview |
| POST B/settings | expected_revision，局部 title/cover/目标/时间/等待时长 | publisher_update_article |
| POST B/manuscript | multipart expected_revision、word，可选其余字段；原记录重交 | publisher_resubmit_manuscript |
| POST B/actions | expected_revision、action；仅 pause/resume/deliver/publish/sync_publication/retry，按需加 delivery_at/body_url | publisher_article_action |
| DELETE B | expected_revision；系统删除与平台人工删除分别处理 | publisher_delete_article |
| POST A/collections | scope=articles 配 article_ids，或 scope=account | publisher_collect |
| GET B/metrics；GET A/metrics | 成功数据、失败历史及统计口径，读取不触发采集 | publisher_get_metrics（scope=articles/account） |
| GET A/operations；GET A/operations/{id} | 分页执行记录，可筛 kind/status；本次状态、时间与错误 | publisher_list_operations；publisher_get_operation |
| POST A/history-sync | from/to，显式日期范围 | publisher_sync_history |
| GET A/reviews；POST/PUT A/reviews/{id} | title/content/article_ids；更新带 expected_revision | publisher_list_reviews；publisher_save_review |
| POST A/settings | expected_revision、instructions/paused/defaults，须用户明确要求 | publisher_update_account |
| GET/PUT experience | 完整经验读取／更新 content、expected_revision；只写通用经验 | publisher_read_experience；publisher_update_experience |

交稿及账号设置不接受原创声明、赞赏及其附属参数。旧客户端须移除 `original`、`author`、`originality_category`、`appreciation`、`appreciation_account`，包括账号 `defaults` 内的旧字段，即使原值为 `false` 或空值。

HTTP 上传示例（仅在用户要求交稿时执行）：

```bash
curl --fail-with-body --silent --show-error -H "Authorization: Bearer ${PUBLISHER_TOKEN}" -H 'Accept: application/json' -H "Idempotency-Key: ${PUBLISHER_REQUEST_ID}" --form-string 'title=文章标题' -F "word=@${PUBLISHER_WORD_FILE}" -F "cover=@${PUBLISHER_COVER_FILE}" "${PUBLISHER_BASE_URL}/api/v1/agent/accounts/${PUBLISHER_ACCOUNT_ID}/articles"
```

MCP 文件传 name/content_base64 对象，实际 article_id 和 operation_id 使用服务回执；账号从令牌绑定，不传其他账号。publisher_get_article 的 events_page 读取事件；publisher_get_metrics 用 scope 选择账号或文章；复盘传 review_id 时读取／更新单份。文件下载用 publisher_read_asset，kind=word/cover。完整参数需要时查架构相关章节，不假装已配置 MCP。

## 你负责的内容

运营安排、选题、DOCX 和封面制作、定时任务在 AI 自己环境。每天篇数、时刻由用户需求决定，不强制固定篇数或巡检频率。没有定时能力须如实报告，系统不监控未交稿或替你补题。

## 交稿与用户反馈

Word 应由成熟 DOCX 工具生成，正文图片嵌入文档；系统能预览不证明微信转换兼容。响应中的 id/revision/delivery_at/links.preview 应保存。用户反馈后先读实际允许动作，不把聊天反馈当作后端已暂停；不能在执行开始后修改旧稿。具体时间和删除规则只维护在运营规范。

## 结果、异常和内容自查

遵循真实状态和错误，不把 queued、unknown、202 当完成；只在允许安全重试时操作。metrics_identity_missing 表示统计入口所需文章标识未取得，不能说登录错号或数据为0。发表后自查由外部 AI 根据正式链接处理；验证码和无法读取如实记未核验。系统不会因此自动删除或重发。

**遇到 `issue.code=settings_failed` 时**，执行器未能确认原创声明和赞赏均已关闭或不可用。这不是交稿缺少参数，也不能据此断言某个开关已开启。不要重交 Word、补传开关或自动连续重试。

1. 用 `GET B` 或 `publisher_get_article` 读取原文章。根据 `execution.kind` 区分存稿（`draft`）和发表（`publish`），报告实际停在哪一步及是否已有 `platform.draft_id`，不要把收稿当成发表。
2. 请管理员核对公众号编辑器。若页面已明确关闭或不可用仍被拦截，请运维检查执行器版本及脱敏诊断。不要索取登录凭据或完整页面。
3. 问题处理后，只有用户授权、`execution.phase=not_submitted`、`issue.retryable=true` 且 `allowed_actions` 包含 `retry` 时，才对**原文章**用最新 `expected_revision` 调用 `POST B/actions` 或 `publisher_article_action`，指定 `action=retry`。已有草稿沿用原草稿。结果未知时只读核对，不重新提交。

## 数据与复盘

文章、账号概览按需采集；执行进度与失败从 operation 或执行记录读取，不改变文章状态。成功数据和最近失败分别保留。统计范围必须沿用平台口径，不把区间阅读冒充累计。复盘维护在账号，实际调整仍由 AI 执行。

## 接入经验和交接

共享经验可由 AI 维护，保留已验证方法，合并重复与过时内容，不能写账号私有资料和凭据，也不改变权限。账号写作说明留在账号。换 AI 时先读最新规范、经验与账号，再按需要接手外部安排。

## 运营与交接模板

以下模板按需使用，不属于首次必读。外部定时任务实际位置、真实任务ID和下一次运行应据实填写。

## 模板：账号与运营要求

```text
绑定公众号：
定位、读者与目标：
内容方向、风格及不适用内容：
账号写作说明来源与最近读取时间：
近期文章与复盘参考：
用户授权和当前特殊要求：
```

账号长期写作说明集中维护，不在多处复制互相矛盾的规则。调整共享设置先有用户明确指令。

## 模板：选题与生产安排

```text
选题与来源：
选择理由与时效：
与近期内容的关系：
备选题及替换条件：
计划篇数与周期（可调整）：
每篇开写安排：
每篇交付目标与时间：
外部定时任务实际位置、配置与最近执行依据：
漏跑检查与补救约定：
```

篇数和时间均为账号当前安排。选题、备选和未成稿进度由 AI 自己持久保存；只有实际配置过才能声称已有定时任务。

## 模板：逐篇交稿与结果记录

```text
标题：
Word 与封面准备位置：
正文图片及来源核对：
交付目标和明确选项：
本次指定时间（不指定则系统计算）：
系统收稿结果、文章标识与预览入口：
最终草稿／发表结果与依据：
正文自查结果及未核验项：
异常原因、采取操作和需要用户做什么：
```

不需要为系统恢复选题、领任务、版本和系列篇序字段。稿件完整不代表平台排版无误，无法访问正文不代表内容通过。

## 模板：采集与复盘

```text
本次用户要求的采集范围与时间：
数据的实际采集时间与口径：
观察、证据和不确定项：
对写稿、标题封面、排版或时间安排的建议：
已保存的系统复盘记录及关联文章：
外部 AI 实际完成的调整：
尚未实施的建议：
```

不默认建立自动采集策略。保存报告与实际修改账号说明或外部定时任务是不同事实。

## 模板：AI 交接

```text
系统接入入口与规则版本：
绑定公众号及当前资料来源：
系统中可读的文章、指标、复盘与共享经验：
旧 AI 环境中的未交稿选题和备选：
未来排期与当前未完成写作：
实际定时任务配置、迁移方法及停旧启新结果：
临时用户要求和未完成事项：
需要管理员另行配置的凭据：
```

交接后先确认实际账号和能力，不把旧 AI 导出的未来计划误认为系统内已有任务，不公开传递凭据。
