import application from '../src/business/application';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { defineConfig } from '@umijs/max';
import defaultSettings from './defaultSettings';
import proxy from './proxy';
import routes from './routes';

const { UMI_ENV = 'dev' } = process.env;

export default defineConfig({
  outputPath: process.env.UMI_APP_DEMO === '1' ? 'dist-demo' : 'dist',
  define: {
    'process.env.UMI_APP_DEMO': process.env.UMI_APP_DEMO === '1' ? '1' : '0',
    PUBLISHER_DOCS: process.env.UMI_APP_DEMO === '1' ? {
      rules: readFileSync(resolve(__dirname, '../../doc/产品与流程.md'), 'utf8'),
      integration: readFileSync(resolve(__dirname, '../../doc/外部AI接入.md'), 'utf8'),
      architecture: readFileSync(resolve(__dirname, '../../doc/系统架构.md'), 'utf8'),
    } : null,
  },
  hash: true,
  esbuildMinifyIIFE: true,
  routes,
  npmClient: 'pnpm',
  proxy: proxy[UMI_ENV as keyof typeof proxy],
  fastRefresh: true,
  model: {},
  initialState: {},
  access: {},
  request: {},
  layout: {
    locale: false,
    ...defaultSettings,
  },
  locale: {
    default: 'zh-CN',
    antd: true,
    baseNavigator: false,
  },
  antd: {
    appConfig: {},
    configProvider: {
      theme: {
        token: {
          borderRadius: 10,
          borderRadiusLG: 16,
          colorPrimary: application.colorPrimary,
          colorPrimaryHover: '#4338ca',
          colorBgLayout: '#f8fafc',
          colorText: '#0f172a',
          colorTextSecondary: '#475569',
          colorTextTertiary: '#64748b',
          colorBorder: 'rgba(15, 23, 42, 0.11)',
          colorBorderSecondary: 'rgba(15, 23, 42, 0.07)',
          fontFamily:
            '-apple-system, BlinkMacSystemFont, "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif',
          controlHeight: 34,
        },
      },
    },
  },
  title: application.title,
  ignoreMomentLocale: true,
});
