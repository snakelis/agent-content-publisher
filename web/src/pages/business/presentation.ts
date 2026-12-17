import type { Account, Article, ArticleState } from '../../services/business/types';

export const statusItems = [
  { key: 'waiting', label: '等待提交公众号', symbol: '◷', hint: '按本篇时间开始交付' },
  { key: 'paused', label: '已暂停', symbol: 'Ⅱ', hint: '恢复后沿用原时间' },
  { key: 'running', label: '执行中', symbol: '↻', hint: '稿件锁定，确认执行结果' },
  { key: 'draft', label: '公众号草稿', symbol: '▤', hint: '存稿完成，可继续发表' },
  { key: 'published', label: '已发表', symbol: '✓', hint: '正文与概览可直接查看' },
  { key: 'attention', label: '需要处理', symbol: '!', hint: '查看原因和适用下一步' },
] as const;

export const displayState = (article: Article, account: Account): ArticleState =>
  article.state === 'waiting' && account.paused ? 'paused' : article.state;

export const matchesFilter = (article: Article, account: Account, filter: string) =>
  filter === 'all' || displayState(article, account) === filter;

export function nextAction(article: Article, account: Account): string {
  if (article.reason) return article.reason;
  switch (displayState(article, account)) {
    case 'waiting':
      return article.target === 'draft' ? '到点保存公众号草稿' : '到点存稿并正式发表';
    case 'paused':
      return account.paused ? '账号已暂停，前往账号页恢复' : '本篇已暂停，恢复后按原时间执行';
    case 'running':
      if (article.executionStatus === 'queued') return '已排队，等待执行器接手';
      return article.action === 'publish'
        ? '正在确认发表结果，请勿重复提交'
        : '正在导入稿件并确认保存结果';
    case 'draft':
      return account.paused && article.target === 'publish'
        ? '账号已暂停，恢复后继续计划发表'
        : article.target === 'publish'
          ? '已安排发表，等待本篇计划时间'
          : '存草稿目标已完成，可发表或同步结果';
    case 'published':
      return '可查看正文，按需采集与复盘';
    case 'attention':
      return '查看详情，根据实际原因处理';
  }
}

export function primaryTime(article: Article): { label: string; at?: number; date?: string } {
  if (article.importReview) return { label: '草稿保存', at: article.draftedAt };
  if (article.state === 'published') return { label: '实际发表', at: article.publishedAt, date: article.publishedDate };
  if (article.state === 'draft')
    return article.target === 'publish'
      ? { label: '计划发表', at: article.deliveryAt }
      : { label: '草稿保存', at: article.draftedAt };
  if (article.state === 'running') return { label: '开始执行', at: article.startedAt };
  return { label: '计划开始', at: article.word ? article.deliveryAt : undefined };
}
