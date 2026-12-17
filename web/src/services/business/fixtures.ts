import type { Article, DemoState } from './types';
export const DEMO_START = Date.parse('2026-12-03T17:55:00+08:00');
export const MINUTE = 60000;
export const exampleWord = { name: '示例稿件.docx', size: 28400 };
export const exampleCover = { name: '封面.png', size: 8200 };
const importReviewMessage = '草稿已保留，待人工确认。源 Word 第 3 个非空段落未完整匹配。请到公众号草稿箱按完整标题和保存时间预览。';
export const sampleParagraphs = [
  '这里是示例稿件的第一段，用于查看标题和正文之间的间距。',
  '第二段用于演示正文换行。可以调整窗口宽度，比较不同屏幕下的排版效果。',
  '第三段用于演示多段文字的预览效果。',
  '本文为演示预置正文。上传 Word 后，这里仍展示示例排版，不代表已经解析或核验真实文件，也不代表公众号最终排版。',
];
export const articlePath = (id: number, accountId: number) =>
  `/business/articles/${id}?account=${accountId}`;
export const bodyPath = (id: number, accountId: number) =>
  `/business/articles/${id}/body?account=${accountId}`;
export function createFixtures(): DemoState {
  const article = (
    id: number,
    title: string,
    state: Article['state'],
    overrides: Partial<Article> = {},
  ): Article => ({
    id,
    accountId: 1,
    title,
    state,
    source: '示例客户端 A · 模拟交稿',
    word: { ...exampleWord },
    cover: { ...exampleCover },
    revision: 1,
    target: 'draft',
    waitMinutes: 15,
    deliveryAt: DEMO_START + 15 * MINUTE,
    paused: state === 'paused',
    action: 'import',
    uploadedAt: DEMO_START,
    fault: 'normal',
    retries: 0,
    checks: 0,
    logs: [{ at: DEMO_START, text: '系统收稿成功，等待预览与交付。' }],
    metrics: [],
    ...overrides,
  });
  return {
    now: DEMO_START,
    selectedAccountId: 1,
    nextId: 20,
    requests: {},
    workerOnline: true,
    notificationFailure: false,
    accounts: [
      {
        id: 1,
        name: '示例账号 A',
        initials: 'A',
        description: '用于演示文章交付与预览',
        instructions: '',
        waitMinutes: 15,
        target: 'draft',
        paused: false,
        loggedIn: true,
        metrics: [],
      },
      {
        id: 2,
        name: '示例账号 B',
        initials: 'B',
        description: '另一个独立公众号，用于验证账号隔离',
        instructions: '',
        waitMinutes: 20,
        target: 'draft',
        paused: false,
        loggedIn: true,
        metrics: [],
      },
    ],
    articles: [
      article(1, '示例稿件：预览与交付', 'waiting'),
      article(2, '示例稿件：保存草稿', 'draft', {
        uploadedAt: DEMO_START - 47 * MINUTE,
        draftId: 'demo-draft-2',
        draftedAt: DEMO_START - 30 * MINUTE,
        startedAt: DEMO_START - 32 * MINUTE,
        deliveryAt: DEMO_START - 32 * MINUTE,
      }),
      article(3, '示例稿件：预览与交付', 'published', {
        target: 'publish',
        draftId: 'demo-draft-3',
        platformId: 'demo-published-3',
        bodyUrl: bodyPath(3, 1),
        uploadedAt: DEMO_START - 24 * 60 * MINUTE,
        startedAt: DEMO_START - 23 * 60 * MINUTE,
        draftedAt: DEMO_START - 23 * 60 * MINUTE + MINUTE,
        publishedAt: DEMO_START - 23 * 60 * MINUTE + 2 * MINUTE,
        deliveryAt: DEMO_START - 23 * 60 * MINUTE,
        metrics: [
          { at: DEMO_START - 60 * MINUTE, readers: 1286, likes: 46, shares: 23, favorites: 35 },
        ],
      }),
      article(4, '示例稿件：暂停交付', 'paused'),
      article(5, '示例稿件：结果待确认', 'attention', {
        uploadedAt: DEMO_START - 25 * MINUTE,
        deliveryAt: DEMO_START - 10 * MINUTE,
        target: 'publish',
        action: 'publish',
        unknown: 'publish',
        checks: 3,
        startedAt: DEMO_START - 10 * MINUTE,
        submittedAt: DEMO_START - 8 * MINUTE,
        draftedAt: DEMO_START - 9 * MINUTE,
        draftId: 'demo-draft-5',
        reason: '尚未确认是否发表成功。请人工核对，必要时在公众号发表后同步。',
      }),
      article(6, '示例稿件：历史同步', 'published', {
        source: '平台历史 · 模拟同步',
        word: undefined,
        cover: undefined,
        uploadedAt: undefined,
        target: 'publish',
        platformId: 'demo-history-1',
        bodyUrl: bodyPath(6, 1),
        publishedAt: DEMO_START - 48 * 60 * MINUTE,
        logs: [{ at: DEMO_START, text: '按平台身份同步的历史文章，没有系统交稿记录。' }],
      }),
      article(7, '示例稿件：账号隔离', 'waiting', {
        accountId: 2,
        waitMinutes: 20,
        deliveryAt: DEMO_START + 20 * MINUTE,
        source: '人工 · 模拟上传',
      }),
      article(8, '正文有差异，先看公众号草稿', 'attention', {
        target: 'publish', importReview: true, reason: importReviewMessage, draftId: 'demo-draft-8',
        deliveryAt: DEMO_START - 3 * MINUTE, startedAt: DEMO_START - 3 * MINUTE,
        submittedAt: DEMO_START - 2 * MINUTE, draftedAt: DEMO_START - MINUTE,
      }),
    ],
    notices: [
      {
        key: 'issue:8:1:import_review_required', accountId: 1, articleId: 8, at: DEMO_START,
        title: '文章需要处理', text: `正文有差异，先看公众号草稿\n${importReviewMessage}`,
        href: articlePath(8, 1), status: 'delivered', attempts: 1,
      },
      {
        key: 'preview:1:1',
        accountId: 1,
        articleId: 1,
        at: DEMO_START,
        title: '新稿待预览',
        text: '示例账号 A\n示例稿件：预览与交付\n计划：12月3日 18:10 开始保存到公众号草稿',
        href: articlePath(1, 1),
        status: 'delivered',
        attempts: 1,
      },
    ],
    reviews: [
      {
        id: 1,
        accountId: 1,
        title: '示例复盘：交付记录',
        content:
          '这条记录关联两篇模拟稿件，可用于演示复盘和文章之间的跳转。',
        articleIds: [3, 6],
        at: DEMO_START - 30 * MINUTE,
        source: '示例客户端 A',
      },
    ],
    clients: [
      {
        id: 1,
        accountId: 1,
        name: '示例客户端 A',
        active: true,
        lastAt: DEMO_START,
        lastDeliveryAt: DEMO_START,
      },
      { id: 2, accountId: 2, name: '示例客户端 B', active: true },
    ],
    platform: [
      {
        id: 'demo-published-3',
        accountId: 1,
        articleId: 3,
        title: '示例稿件：预览与交付',
        publishedAt: DEMO_START - 23 * 60 * MINUTE + 2 * MINUTE,
        bodyUrl: bodyPath(3, 1),
      },
      {
        id: 'demo-history-1',
        accountId: 1,
        articleId: 6,
        title: '示例稿件：历史同步',
        publishedAt: DEMO_START - 48 * 60 * MINUTE,
        bodyUrl: bodyPath(6, 1),
      },
      {
        id: 'demo-history-2',
        accountId: 1,
        title: '示例稿件：历史记录二',
        publishedAt: DEMO_START - 3 * 24 * 60 * MINUTE,
      },
      {
        id: 'demo-history-3',
        accountId: 2,
        title: '另一个账号的历史文章',
        publishedAt: DEMO_START - 24 * 60 * MINUTE,
      },
    ],
    experience: {
      content:
        '## 接入准备\n\n首次接入先读取绑定公众号和最新规范，确认实际账号与可用能力。\n\n## 交稿注意\n\n收稿成功不等于已经发表，报告结果前先查询事实。\n\n## 异常处理\n\n正文页出现验证码时，如实说明未核验，不断言排版正常。\n\n## AI 交接\n\n只记录通用对接经验，不在这里存放账号私有信息或凭据。',
      at: DEMO_START,
      source: '初始化示例',
    },
  };
}
