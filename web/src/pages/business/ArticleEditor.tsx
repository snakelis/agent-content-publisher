import { publisherApi as demoApi } from '../../services/business/api';
import { UploadOutlined } from '@ant-design/icons';
import { history } from '@umijs/max';
import {
  Alert,
  Button,
  DatePicker,
  Collapse,
  Drawer,
  Form,
  Input,
  InputNumber,
  Radio,
  Select,
  Space,
  Switch,
  Typography,
  Upload,
} from 'antd';
import type { Dayjs } from 'dayjs';
import { useEffect, useState } from 'react';
import { localTime, demoEnabled } from '../../services/business/demo';
import { pickerTime, pickerTimestamp } from '../../services/business/time';
import { exampleCover, exampleWord } from '../../services/business/fixtures';
import type { Account, Article, Asset, Target } from '../../services/business/types';
import { useDemo, useOperation } from './shared';
interface EditorValues {
  title: string;
  target: Target;
  waitMinutes: number;
  at?: Dayjs;
  clientId?: number;
}
export default function ArticleEditor({
  open,
  onClose,
  account,
  article,
  mode = 'upload',
}: {
  open: boolean;
  onClose: () => void;
  account: Account;
  article?: Article;
  mode?: 'upload' | 'patch';
}) {
  const [form] = Form.useForm<EditorValues>();
  const state = useDemo();
  const run = useOperation();
  const [word, setWord] = useState<Asset>();
  const [cover, setCover] = useState<Asset>();
  const [damaged, setDamaged] = useState(false);
  const at = Form.useWatch('at', form);
  const wait = Form.useWatch('waitMinutes', form);
  useEffect(() => {
    if (open) {
      form.setFieldsValue({
        title: article?.title ?? '',
        target: article?.target ?? account.target,
        waitMinutes: article?.waitMinutes ?? account.waitMinutes,
        at: mode === 'patch' && article ? pickerTime(article.deliveryAt) : undefined,
        clientId: undefined,
      });
      setWord(mode === 'patch' ? article?.word : undefined);
      setCover(article?.cover);
      setDamaged(false);
    }
  }, [open, article?.id, account.id, mode, form]);
  const chooseFile = (file: File, kind: 'word' | 'cover') => {
    const asset = { name: file.name, size: file.size, file };
    if (kind === 'word') setWord(asset);
    else {
      const reader = new FileReader();
      reader.onload = () =>
        setCover({
          ...asset,
          preview: typeof reader.result === 'string' ? reader.result : undefined,
        });
      reader.readAsDataURL(file);
    }
    return false;
  };
  const save = async () => {
    try {
      const values = await form.validateFields();
      const saved = await run(
        async () => {
          const patch = {
            title: values.title,
            target: values.target,
            waitMinutes: values.waitMinutes,
            ...(values.at ? { deliveryAt: pickerTimestamp(values.at) } : {}),
            ...(cover ? { cover } : {}),
          };
          if (mode === 'patch' && article) {
            await demoApi.patch(account.id, article.id, patch);
            return article;
          }
          return demoApi.upload(
            account.id,
            {
              ...patch,
              word: word ? { ...word, damaged } : { name: '', size: 0 },
              cover: cover ?? { name: '', size: 0 },
              clientId: values.clientId,
            },
            article?.id,
          );
        },
        mode === 'patch' ? '本篇设置已保存' : '系统收稿成功，预览和实际时间已更新',
      );
      if (saved) {
        onClose();
        history.push(`/business/articles/${saved.id}?account=${account.id}`);
      }
    } catch {
      /* 表单校验在字段处展示。 */
    }
  };
  return (
    <Drawer
      title={mode === 'patch' ? '修改本篇设置' : article ? '重新交付 Word' : '交付一篇新稿'}
      open={open}
      onClose={onClose}
      size="min(600px, 100vw)"
      className="publisher-editor-drawer"
      footer={
        <div className="publisher-editor-footer">
          <Button onClick={onClose}>取消</Button>
          <Button type="primary" onClick={() => void save()}>
            保存{mode === 'upload' ? '并预览' : '设置'}
          </Button>
        </div>
      }
    >
      <Alert
        type="info"
        showIcon
        title={mode === 'patch' ? '局部修改保留原交付时间' : demoEnabled ? '模拟文件收稿，正文使用预置样例' : '上传真实 DOCX，保存后可直接预览'}
        description={
          article && mode === 'upload'
            ? '沿用原记录；上传成功后重新计算时间，解除本篇改稿暂停，账号暂停继续生效。'
            : demoEnabled ? '演示不会上传真实服务器，也不会导入公众号。' : '完整材料保存成功后开始计算本篇交付时间；通知失败不会阻止交付。'
        }
      />
      <Form form={form} layout="vertical" className="publisher-section" requiredMark>
        <Form.Item
          name="title"
          label="文章标题"
          rules={[{ required: true, whitespace: true, message: '请填写标题' }]}
        >
          <Input placeholder="输入文章标题" />
        </Form.Item>
        {mode === 'upload' && (
          <>
            <Form.Item label="Word 正文（.docx）" required>
              <Space orientation="vertical" className="publisher-upload-slot">
                <Upload
                  accept=".docx"
                  beforeUpload={(file) => chooseFile(file, 'word')}
                  showUploadList={false}
                >
                  <Button icon={<UploadOutlined />}>选择 Word</Button>
                </Upload>
                <Typography.Text type="secondary">
                  {word?.name ?? '尚未选择，正文图片应嵌入 Word'}
                </Typography.Text>
              </Space>
            </Form.Item>
          </>
        )}
        <Form.Item label="独立封面" required={mode === 'upload'}>
          <Space orientation="vertical" className="publisher-upload-slot">
            <Upload
              accept="image/png,image/jpeg,image/webp"
              beforeUpload={(file) => chooseFile(file, 'cover')}
              showUploadList={false}
            >
              <Button icon={<UploadOutlined />}>选择封面</Button>
            </Upload>
            <Typography.Text type="secondary">{cover?.name ?? '尚未选择'}</Typography.Text>
          </Space>
        </Form.Item>
        {mode === 'upload' && demoEnabled && (
          <Button
            className="publisher-sample-button"
            onClick={() => {
              setWord({ ...exampleWord });
              setCover({ ...exampleCover });
              setDamaged(false);
              if (!form.getFieldValue('title')) form.setFieldValue('title', '让工具服务于你的一天');
            }}
          >
            填入完整演示稿
          </Button>
        )}
        <Form.Item name="target" label="本篇交付目标">
          <Radio.Group
            options={[
              { value: 'draft', label: '存公众号草稿' },
              { value: 'publish', label: '正式发表（不群发）' },
            ]}
          />
        </Form.Item>
        <div className="publisher-form-row">
          <Form.Item name="waitMinutes" label="本篇等待时长（分钟）" rules={[{ required: true }]}>
            <InputNumber min={0} />
          </Form.Item>
          <Form.Item
            name="at"
            label={mode === 'patch' ? '实际交付时间（北京时间）' : '指定时间（北京时间，可选）'}
          >
            <DatePicker
              showTime
              defaultPickerValue={pickerTime(state.now)}
              format="YYYY-MM-DD HH:mm"
              placeholder="未指定则计算时间"
            />
          </Form.Item>
        </div>
        <Alert
          type="success"
          title={`计划开始：${localTime((at ? pickerTimestamp(at) : undefined) ?? (mode === 'patch' && article ? article.deliveryAt : state.now + (wait ?? 15) * 60000))}`}
          description="这表示开始执行时间，最终发表时间以实际结果为准。账号默认只用于首次赋值。"
        />
        {mode === 'upload' && demoEnabled && (
          <Collapse
            className="publisher-section"
            items={[
              {
                key: 'demo',
                label: '演示设置',
                forceRender: true,
                children: (
                  <>
                    <Form.Item name="clientId" label="交稿来源（模拟入口）">
                      <Select
                        allowClear
                        placeholder="人工上传"
                        options={state.clients
                          .filter((c) => c.accountId === account.id && c.active)
                          .map((c) => ({ value: c.id, label: c.name }))}
                      />
                    </Form.Item>
                    <Form.Item label="异常演示">
                      <Switch checked={damaged} onChange={setDamaged} />{' '}
                      <Typography.Text type="secondary">
                        将本次 Word 标记为损坏（用于验证不覆盖旧稿）
                      </Typography.Text>
                    </Form.Item>
                  </>
                ),
              },
            ]}
          />
        )}
      </Form>
    </Drawer>
  );
}
