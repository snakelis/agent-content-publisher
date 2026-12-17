import type { defineConfig } from '@umijs/max';

const businessRoutes: Extract<Parameters<typeof defineConfig>[0]['routes'], unknown[]> = [
  { path: '/business/articles', name: '文章', component: './business/ArticlesPage', access: 'canViewBusinessArticles' },
  { path: '/business/articles/:id', name: '稿件预览', component: './business/ArticlesPage', access: 'canViewBusinessArticles', hideInMenu: true },
  { path: '/business/articles/:id/body', name: '演示正文', component: './business/ArticlesPage', access: 'canViewBusinessArticles', hideInMenu: true },
  { path: '/business/accounts', name: '账号', component: './business/AccountPage', access: 'canViewBusinessAccounts' },
  { path: '/business/operations', name: '运维', component: './business/OperationsPage', access: 'canViewBusinessOperations' },
  { path: '/business/process', name: '系统流程', component: './business/ProcessPage', access: 'canViewBusinessProcess' },
];
export default businessRoutes;
