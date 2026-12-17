"""公众号时间与账号概览解析。"""
import re
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
SHANGHAI = ZoneInfo("Asia/Shanghai")

def published_time(text, now=None):
    """只接受平台展示的分钟精度；缺时间、歧义或未来时间不能冒充实际时间。"""
    now = (now or datetime.now(SHANGHAI)).astimezone(SHANGHAI)
    text = re.sub(r'\s+', ' ', text.strip())
    match = re.fullmatch(r'(?:(\d{4})[-年/])?(\d{1,2})[-月/](\d{1,2})日? (\d{1,2}):(\d{2})', text)
    if match:
        year, month, day, hour, minute = match.groups()
        value = datetime(int(year or now.year), int(month), int(day), int(hour), int(minute), tzinfo=SHANGHAI)
        if not year and value > now:
            value = value.replace(year=value.year - 1)
    else:
        match = re.fullmatch(r'(今天|昨天|前天|星期[一二三四五六日天]|周[一二三四五六日天])?\s*(\d{1,2}):(\d{2})', text)
        if not match:
            raise ValueError('platform publication time missing')
        label, hour, minute = match.groups()
        days = {'今天': 0, '昨天': 1, '前天': 2, None: 0}.get(label)
        if days is None:
            weekday = '一二三四五六日'.index(label[-1].replace('天', '日'))
            days = (now.weekday() - weekday) % 7
        value = (now - timedelta(days=days)).replace(hour=int(hour), minute=int(minute), second=0, microsecond=0)
    if value > now:
        raise ValueError('future publication time')
    return value.isoformat()


def home_data(text, name, now=None):
    now = (now or datetime.now(SHANGHAI)).astimezone(SHANGHAI)
    data = {'account_name': name, 'source': 'wechat_backend', 'missing': {}}
    labels = {'followers': '总用户数', 'original_articles': '原创内容', 'yesterday_reads': '昨日阅读(人)',
              'yesterday_shares': '昨日分享(人)', 'yesterday_new_followers': '昨日新增关注(人)'}
    for key, label in labels.items():
        match = re.search(r'(?:^|\n)\s*' + re.escape(label) + r'\s*\n\s*([\d,]+)\s*(?:\n|$)', text)
        if match:
            data[key] = int(match.group(1).replace(',', ''))
        else:
            data['missing'][key] = '公众号首页未提供可确认的该项数值'
    match = re.search(r'数据统计时间[：:]?\s*(?:(\d{4})年)?(\d{1,2})月(\d{1,2})日', text)
    if match:
        year, month, day = match.groups()
        date = now.date().replace(year=int(year or now.year), month=int(month), day=int(day))
        if not year and date > now.date():
            date = date.replace(year=date.year - 1)
        data['data_date'] = date.isoformat()
    else:
        data['missing']['data_date'] = '首页未显示明确的数据统计日期'
        # 日期未知时不能把带“昨日”的卡片当作当前昨日数据。
        for key in labels:
            if key.startswith('yesterday_'):
                data.pop(key, None)
                data['missing'][key] = '未确认首页指标的数据日期'
    return data
