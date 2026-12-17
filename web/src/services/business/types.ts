export type ArticleState = 'waiting' | 'paused' | 'running' | 'draft' | 'published' | 'attention';
export type Target = 'draft' | 'publish';
export type Fault =
  'normal' | 'editor_timeout' | 'save_unknown' | 'publish_unknown' | 'captcha' | 'login' | 'import_error';
export interface Asset {
  name: string;
  size: number;
  preview?: string;
  damaged?: boolean;
  file?: File;
  downloadUrl?: string;
}
export interface Metrics {
  at: number;
  readers: number | null;
  likes: number | null;
  shares: number | null;
  favorites: number | null;
  values?: Record<string, number | null>;
  periodLabel?: string;
  error?: string;
}
export interface Account {
  id: number;
  name: string;
  initials: string;
  description: string;
  instructions: string;
  waitMinutes: number;
  target: Target;
  paused: boolean;
  loggedIn: boolean;
  loginStatus?: string;
  loginError?: string;
  loginCheckedAt?: string;
  metrics: Metrics[];
  revision?: number;
  platformIdentifier?: string;
  qrUrl?: string;
}
export interface ExecutionRecord {
  id: number; kind: string; kind_label: string; status: string; status_label: string;
  article_id?: number; article_title?: string; article_href?: string;
  created_at: string; updated_at: string; error?: string; error_code?: string; href: string;
}
export interface Article {
  id: number;
  accountId: number;
  title: string;
  source: string;
  word?: Asset;
  cover?: Asset;
  revision: number;
  target: Target;
  waitMinutes: number;
  deliveryAt: number;
  state: ArticleState;
  paused: boolean;
  action: 'import' | 'publish';
  uploadedAt?: number;
  startedAt?: number;
  submittedAt?: number;
  draftedAt?: number;
  publishedAt?: number;
  draftId?: string;
  platformId?: string;
  bodyUrl?: string;
  fault: Fault;
  reason?: string;
  importReview?: boolean;
  retryAt?: number;
  retries: number;
  checks: number;
  unknown?: 'save' | 'publish';
  deletedAt?: number;
  logs: {
    at: number;
    text: string;
  }[];
  metrics: Metrics[];
  sameTitle?: { id: number; title: string; publishedAt?: number; publishedDate?: string; bodyUrl?: string };
  stateLabel?: string;
  allowedActions?: string[];
  executionStatus?: string;
  previewHtml?: string;
  previewWarnings?: string[];
  publishedDate?: string;
  historical?: boolean;
}
export interface Notice {
  key: string;
  accountId: number;
  articleId?: number;
  at: number;
  title: string;
  text: string;
  href: string;
  status: 'delivered' | 'failed' | 'cancelled' | 'queued';
  attempts: number;
}
export interface Review {
  id: number;
  accountId: number;
  title: string;
  content: string;
  articleIds: number[];
  at: number;
  source: string;
  revision?: number;
}
export interface Client {
  id: number;
  accountId: number;
  name: string;
  active: boolean;
  lastAt?: number;
  lastDeliveryAt?: number;
  error?: string;
  kind?: 'agent' | 'worker';
  expiresAt?: number;
}
export interface PlatformArticle {
  id: string;
  accountId: number;
  articleId?: number;
  draftId?: string;
  title: string;
  publishedAt: number;
  bodyUrl?: string;
}
export interface DemoState {
  now: number;
  selectedAccountId: number;
  accounts: Account[];
  articles: Article[];
  notices: Notice[];
  reviews: Review[];
  clients: Client[];
  platform: PlatformArticle[];
  experience: {
    content: string;
    at: number;
    source: string;
  };
  workerOnline: boolean;
  notificationFailure: boolean;
  requests: Record<string, number>;
  nextId: number;
  loaded?: boolean;
  error?: string;
  issuedToken?: { token: string; name: string };
  schedulerSeenAt?: string;
  workerRevision?: string;
  apiRevision?: string;
  externalExecution?: boolean;
  experienceRevision?: number;
  articlePagination?: { current_page: number; total?: number; per_page: number };
  articleCounts?: Record<string, number>;
  articleQuery?: { page: number; state?: string; search?: string };
  operations?: ExecutionRecord[];
  operationTotal?: number;
  recentOperationIds?: number[];
  refreshing?: boolean;
}
export interface UploadInput {
  title: string;
  word: Asset;
  cover: Asset;
  target?: Target;
  deliveryAt?: number;
  waitMinutes?: number;
  clientId?: number;
  requestId?: string;
}
export type ArticlePatch = Partial<
  Pick<Article, 'title' | 'cover' | 'target' | 'deliveryAt' | 'waitMinutes'>
>;
