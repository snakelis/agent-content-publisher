import dayjs from 'dayjs';
import type { Role } from '../types';

export const formatDateTime = (value?: string | null): string => {
  if (!value) {
    return '-';
  }

  return dayjs(value).format('YYYY-MM-DD HH:mm:ss');
};

export const roleNames = (roles?: Role[]): string[] => roles?.map((role) => role.name) ?? [];
