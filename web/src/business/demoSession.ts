import type { CurrentUser } from '../types';
import { businessAccessPermissions } from './access';
import { businessComponents } from './components';

export const demoProfile = (): CurrentUser => ({
  user: { id: 0, name: '演示用户', username: 'demo', email: null },
  roles: [],
  permissions: [
    ...new Set([
      ...Object.values(businessAccessPermissions),
      'business.article.update',
      'business.article.publish',
      'business.article.delete',
      'business.account.update',
      'business.data.collect',
      'business.review.update',
      'business.experience.update',
      'business.connection.manage',
    ]),
  ],
  menus: Object.entries(businessComponents).map(([name, component], index) => ({
    id: index + 100,
    parent_id: null,
    title: component.label,
    name,
    path: component.routePath,
    component: name,
    icon: ['AppstoreOutlined', 'UserOutlined', 'SettingOutlined', 'SafetyCertificateOutlined'][index],
    permission_name: component.permission,
    sort: index,
    is_enabled: true,
    is_visible: true,
  })),
});
