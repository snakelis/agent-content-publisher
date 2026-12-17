import type { RegisteredComponent } from '../layouts/registeredComponent';

// 页面只从这个静态白名单解析，不接受任意组件路径。
export const businessComponents = {
  BusinessArticleList: { label: '文章', routePath: '/business/articles', permission: 'business.article.view' },
  BusinessAccount: { label: '账号', routePath: '/business/accounts', permission: 'business.account.view' },
  BusinessOperations: { label: '运维', routePath: '/business/operations', permission: 'business.connection.view' },
  BusinessProcess: { label: '系统流程', routePath: '/business/process', permission: 'business.process.view' },
} satisfies Record<string, RegisteredComponent>;
