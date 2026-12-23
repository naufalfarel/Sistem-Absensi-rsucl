import type { LeaveQuota, LeaveRequest } from '../services/api';

export function leaveCalendar(quota: LeaveQuota | null, fallbackCountAll: boolean) {
  const holidays = new Set(quota?.holiday_dates);
  const assigned = new Set(quota?.assigned_dates);
  const countAll = quota?.count_all_dates ?? fallbackCountAll;
  const key = (day: Date) => day.toISOString().slice(0, 10);
  const included = (day: Date) => countAll || assigned.has(key(day)) || (day.getUTCDay() !== 0 && !holidays.has(key(day)));

  function dates(start: string, end: string) {
    const result: string[] = [];
    const last = new Date(end);
    for (const day = new Date(start); day <= last; day.setUTCDate(day.getUTCDate() + 1)) {
      if (included(day)) result.push(key(day));
    }
    return result;
  }

  function maxEnd(start: string, limit: number) {
    const day = new Date(start);
    if (limit <= 0 || Number.isNaN(day.getTime())) return '';
    while (true) {
      if (included(day) && --limit === 0) return key(day);
      day.setUTCDate(day.getUTCDate() + 1);
    }
  }

  function exceedsBalance(selected: string[]) {
    if (!quota) return false;
    return selected.filter(d => d >= quota.period_start && (!quota.period_end || d <= quota.period_end)).length > quota.remaining;
  }

  return { dates, maxEnd, countAll, exceedsBalance };
}

export function leaveRange(req: LeaveRequest, format: (date: string) => string) {
  const end = req.actual_end_date || req.end_date;
  const range = end && end !== req.start_date ? format(req.start_date) + ' – ' + format(end) : format(req.start_date);
  const dates = req.effective_dates;
  const detail = dates && dates.length <= 4 && end !== req.start_date && dates.length
    ? ' · Dihitung ' + dates.map(format).join(', ') : '';
  return range + ' (' + req.days + ' hari efektif)' + detail;
}
