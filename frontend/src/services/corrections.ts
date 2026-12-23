import { api, getApiUrl, getToken } from './api';

export type ShiftInfo = {
  schedule_id: number;
  shift_name: string;
  shift_start: string;
  shift_end: string;
  original_in: string | null;
  original_out: string | null;
};
export type Preview = {
  shifts: (ShiftInfo & { deadline: string; blocked: string | null })[];
  limit: number;
  used: number;
  exists: boolean;
};
export type Correction = ShiftInfo & {
  id: number;
  work_date: string;
  employee_id: number;
  employee: { user: { name: string } };
  department: { name: string } | null;
  by_pj: boolean;
  has_second_photo: boolean;
  reason: string;
  requested_in: string;
  requested_out: string;
  approved_in: string | null;
  approved_out: string | null;
  status: 'pending_hr' | 'approved' | 'rejected';
  hr: { name: string } | null;
  hr_note: string | null;
  created_at: string;
  hr_at: string | null;
};

const path = '/attendance-corrections';
function checked<T extends object>(data: T): T {
  if (!data || ('success' in data && !data.success)) throw new Error('Respons server tidak valid. Muat ulang dan periksa status pengajuan.');
  return data;
}

export const corrections = {
  list: (personal: boolean) => api.get<{data: Correction[]}>(path + (personal ? '?personal=1' : '')).then(checked),
  count: () => api.get<{count: number}>(path + '/count').then(checked),
  preview: (day: string) => api.get<Preview>(path + '/preview?work_date=' + day).then(checked),
  send: (form: FormData) => api.post<{success: boolean}>(path, form).then(checked),
  review: (id: number, body: Record<string, string>) => api.put<{success: boolean}>(path + '/' + id + '/review', body).then(checked),
  photo: async (id: number, signal: AbortSignal, second: boolean) => {
    const res = await fetch(getApiUrl() + '/api' + path + '/' + id + '/photo' + (second ? '?second=1' : ''), {
      headers: { Authorization: 'Bearer ' + getToken(), Accept: 'application/json' },
      credentials: 'include', signal,
    });
    if (!res.ok || !res.headers.get('content-type')?.startsWith('image/')) throw new Error('Foto tidak tersedia.');
    return res.blob();
  },
};
