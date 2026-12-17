import dayjs from 'dayjs';
import type { Dayjs } from 'dayjs';
// DatePicker 编辑北京时间的墙上时间，避免浏览器时区改变实际交付时刻。
export const pickerTime = (at: number): Dayjs =>
  dayjs(new Date(at + 8 * 60 * 60000).toISOString().slice(0, 19));
export const pickerTimestamp = (value: Dayjs): number =>
  Date.parse(`${value.format('YYYY-MM-DDTHH:mm:ss')}+08:00`);
