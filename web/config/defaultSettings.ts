import application from '../src/business/application';
import type { ProLayoutProps } from '@ant-design/pro-components';

const Settings: ProLayoutProps & { logo?: string | false } = {
  navTheme: 'light',
  colorPrimary: application.colorPrimary,
  layout: 'side',
  contentWidth: 'Fluid',
  fixedHeader: false,
  fixSiderbar: true,
  colorWeak: false,
  title: application.title,
  logo: application.logo,
  iconfontUrl: '',
  siderWidth: 204,
};

export default Settings;
