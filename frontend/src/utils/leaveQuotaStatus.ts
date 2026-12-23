import type { LeaveQuota } from '../services/api';

export const quotaLabels = {
  available: 'Aman',
  low: 'Hampir Habis',
  waiting: 'Menunggu ACC',
  empty: 'Habis',
  over: 'Melebihi Kuota',
} as const;

export type QuotaStatus = keyof typeof quotaLabels;

export function quotaSummary(item: Pick<LeaveQuota, 'quota' | 'used' | 'pending' | 'remaining'>) {
  const actual = item.quota - item.used;
  const pendingExcess = Math.max(0, item.pending - Math.max(0, actual));
  let status: QuotaStatus;
  if (actual < 0) status = 'over';
  else if (actual === 0) status = 'empty';
  else if (item.remaining === 0 && item.pending > 0) status = 'waiting';
  else if (item.remaining <= 3) status = 'low';
  else status = 'available';
  return { actual, pendingExcess, status, label: quotaLabels[status] };
}
