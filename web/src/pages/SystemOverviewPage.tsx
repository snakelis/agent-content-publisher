import { Card, Typography } from 'antd';
import application from '../business/application';

export const SystemOverviewPage = () => (
  <Card>
    <Typography.Title level={4}>{application.title}</Typography.Title>
    <Typography.Paragraph>
      从菜单进入「文章」查看稿件与交付结果，或进入「账号」核对当前绑定的公众号。
    </Typography.Paragraph>
    <Typography.Paragraph type="secondary">
      如果没有可用菜单，请联系管理员核对你的访问权限和公众号绑定。
    </Typography.Paragraph>
  </Card>
);

export default SystemOverviewPage;
