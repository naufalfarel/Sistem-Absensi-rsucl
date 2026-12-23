import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Camera, Check, ChevronDown, Clock3, Download, RefreshCw, Search, X } from 'lucide-react';
import { useAuth } from '../../context/AuthContext';
import { corrections, type Correction, type Preview, type ShiftInfo } from '../../services/corrections';

const field = 'block w-full min-w-0 max-w-full min-h-11 mt-1.5 rounded-lg border border-[#cfd9d3] bg-white px-2.5 py-2 text-base sm:text-sm text-[#1b3026] font-normal disabled:bg-[#f4f6f5] disabled:text-[#52645b] placeholder:text-[#76827c]';
const actionStyle = 'inline-flex justify-center items-center gap-2 text-white font-semibold text-sm rounded-lg px-4 min-h-11 disabled:opacity-50';
const primary = actionStyle + ' bg-[#226746] hover:bg-[#194f36]';
const panel = 'min-w-0 rounded-xl bg-white border border-[#dfe6e1]';
const labelStyle = 'block min-w-0 text-[13px] font-semibold';
const hint = 'text-xs leading-relaxed text-[#5b6962]';
const textButton = 'inline-flex items-center justify-center gap-1.5 min-h-10 text-[13px] font-semibold text-[#216845] hover:underline';
const states = {
  pending_hr: ['Menunggu', 'text-[#8b5816] bg-[#fcf4e5]'],
  approved: ['Disetujui', 'text-[#226346] bg-[#eaf4ee]'],
  rejected: ['Ditolak', 'text-[#a23937] bg-[#fbeeed]'],
};
const clock = (value?: string | null) => value?.slice(0, 5) || '—';
const dayLabel = (value: string) => new Date(value.slice(0,10) + 'T00:00:00').toLocaleDateString('id-ID', {day:'numeric',month:'short',year:'numeric'});
const indonesianDate = new Intl.DateTimeFormat('id-ID', { weekday: 'long', day: 'numeric', month: 'short', year: 'numeric' });
const fullDay = (date: string) => indonesianDate.format(new Date(date.slice(0, 10) + 'T00:00:00'));
const stamp = (value: string) => new Date(value).toLocaleString('id-ID', {timeZone:'Asia/Jakarta', day:'numeric',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'});
const shiftLabel = (s: ShiftInfo) => s.shift_name + ' · ' + s.shift_start.slice(11,16) + ' – ' + s.shift_end.slice(11,16) + (s.shift_start.slice(0,10) !== s.shift_end.slice(0,10) ? ' (+1 hari)' : '');
const kind = (s: ShiftInfo) => s.original_in ? 'Lupa pulang' : s.original_out ? 'Lupa masuk' : 'Lupa masuk dan pulang';
const needsBoth = (s: ShiftInfo) => !s.original_in && !s.original_out;
const firstProof = (s: ShiftInfo) => s.original_in ? 'Foto bukti pulang' : 'Foto bukti masuk';
const message = (e: unknown) => e instanceof Error ? e.message : 'Terjadi kesalahan. Silakan coba lagi.';

function Times({ start, end, review = false }: { start: string | null; end: string | null; review?: boolean }) {
  return <div className="grid grid-cols-2 gap-2.5 @sm:gap-4">
    {(['in', 'out'] as const).map(key => {
      const entry = key === 'in';
      const value = entry ? start : end;
      return <div className="space-y-2.5" key={key}>
        <label className={labelStyle}>
          {entry ? 'Jam masuk' : 'Jam pulang'}
          <input type="time" className={field + ' tabular-nums'} name={'check_' + key}
            defaultValue={value?.slice(0,5)} disabled={!review && !!value} required />
        </label>
        {!review && (value ?
          <div className="flex flex-col items-center justify-center min-h-[84px] @sm:min-h-24 gap-1.5 text-center text-xs text-[#5b6962]">
            <Check size={18} className="text-[#28704f]" />Sudah tercatat
          </div> :
          <PhotoInput name={!entry && !start ? 'photo_out' : 'photo'} label={entry ? 'Bukti masuk' : 'Bukti pulang'} />
        )}
      </div>;
    })}
  </div>;
}

function PersonalForm({ onSent, showHistory }: { onSent: () => void; showHistory: () => void }) {
  const today = new Date().toLocaleDateString('sv-SE', {timeZone:'Asia/Jakarta'});
  const [day, setDay] = useState(today);
  const [revision, setRevision] = useState(0);
  const [preview, setPreview] = useState<Preview>();
  const [selected, setSelected] = useState(0);
  const [error, setError] = useState('');
  const [sending, setSending] = useState(false);
  const [success, setSuccess] = useState(false);

  useEffect(() => {
    let active = true;
    setPreview(undefined);
    setError('');
    if (day) corrections.preview(day).then(data => {
      if (!active) return;
      setPreview(data);
      setSelected(data.shifts.find(s => !s.blocked)?.schedule_id ?? data.shifts[0]?.schedule_id ?? 0);
    }).catch(e => { if (active) setError(message(e)); });
    return () => { active = false; };
  }, [day, revision]);

  const shift = preview?.shifts.find(s => s.schedule_id === selected);
  const blocked = preview?.exists ? 'Pengajuan tanggal ini sudah tercatat. Lihat riwayat pengajuan.'
    : preview && preview.used >= preview.limit ? 'Kuota bulan ini sudah habis.'
    : !shift ? 'Tidak ada shift yang bisa dikoreksi pada tanggal ini.' : shift.blocked;

  useEffect(() => {
    if (!shift?.blocked) return;
    const untilEnd = Date.parse(shift.shift_end.replace(' ', 'T') + '+07:00') - Date.now();
    if (untilEnd <= 0 || untilEnd > 86400000) return;
    const timer = window.setTimeout(() => setRevision(r => r + 1), untilEnd + 1000);
    return () => clearTimeout(timer);
  }, [shift]);

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    if (!shift || blocked || sending) return;
    const body = new FormData(e.currentTarget);
    body.set('work_date', day);
    body.set('schedule_id', String(selected));
    for (const key of needsBoth(shift) ? ['photo', 'photo_out'] : ['photo']) {
      const photo = body.get(key);
      if (!(photo instanceof File) || !photo.size) return setError('Lengkapi semua foto bukti.');
      if (photo.size > 5 * 1024 * 1024) return setError('Ukuran maksimal 5 MB per foto.');
    }
    setSending(true); setError('');
    try {
      await corrections.send(body);
      setSuccess(true); setRevision(r => r+1); onSent();
    } catch (err) { setError(message(err)); }
    finally { setSending(false); }
  }

  return <form onSubmit={submit} className={panel + ' @container'}>
    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[#e4e9e6] px-4 @md:px-6 py-1 @sm/page:py-4">
      <h2 className="text-base font-semibold hidden @sm/page:block">Pengajuan baru</h2>
      <button type="button" className={textButton + ' @sm/page:hidden order-last'} onClick={showHistory}>
        Riwayat <ChevronDown size={15}/>
      </button>
      {preview && day && <div className="flex items-center gap-2 text-xs text-[#52645b]">
        <span className="flex gap-1" aria-hidden="true">
          {Array.from({length: preview.limit}, (_, i) => <span key={i}
            className={'h-1.5 w-3 @sm:w-4 rounded-sm ' + (i < preview.used ? 'bg-[#2c7653]' : 'bg-[#dfe7e2]')} />)}
        </span>
        {dayLabel(day).split(' ')[1]} · {preview.used}/{preview.limit} terpakai
      </div>}
    </div>
    <div className="px-4 @md:px-6 py-4 @sm:py-5 space-y-3.5 @sm:space-y-5">
      <div className="space-y-2 @sm:space-y-3">
        <div className="grid gap-2 @sm:gap-3 @sm:grid-cols-2">
          <label className={labelStyle}>Tanggal mulai shift
            <input type="date" required max={today} value={day} disabled={sending} className={field}
              onChange={e => { setDay(e.target.value); setSuccess(false); }} />
          </label>
          {preview && preview.shifts.length > 1 ? <label className={labelStyle}>Jadwal shift
            <select className={field} value={selected} disabled={sending}
              onChange={e => { setSelected(Number(e.target.value)); setError(''); }}>
              {preview.shifts.map(s => <option key={s.schedule_id} value={s.schedule_id}>{shiftLabel(s)}</option>)}
            </select>
          </label> : shift && <div className="flex flex-wrap items-center justify-between gap-x-2 @sm:block">
            <span className={labelStyle}>Jadwal shift</span>
            <div className="text-[13px] tabular-nums @sm:mt-1.5 @sm:flex @sm:items-center @sm:min-h-11 @sm:px-3 @sm:rounded-lg @sm:bg-[#f4f6f5]">
              {shiftLabel(shift)} WIB
            </div>
          </div>}
        </div>
        {day && !preview && !error && <p className={hint}>Memeriksa jadwal…</p>}
        {success && <p role="status" className="text-[#215f43] font-medium">Pengajuan terkirim. Pantau statusnya di riwayat.</p>}
        {shift && !blocked && <div className={'flex items-start gap-2 ' + hint}>
          <Clock3 size={14} className="mt-0.5" />
          <span>Batas pengajuan {dayLabel(shift.deadline)}, 23.59 WIB</span>
        </div>}
        {preview && blocked && !success && <p className="border-l-2 border-amber-500 pl-3 text-[13px] text-amber-900" role="status">{blocked}</p>}
        {((preview && blocked) || (!preview && error)) && <button type="button" className={textButton}
          disabled={sending} onClick={() => setRevision(r => r + 1)}><RefreshCw size={14}/>Perbarui jadwal</button>}
      </div>

      {shift && !blocked && <fieldset disabled={sending} key={day+selected} className="min-w-0 space-y-3.5 @sm:space-y-5 border-t border-[#e4e9e6] pt-3 @sm:pt-4">
        <div className="space-y-2 @sm:space-y-3">
          <div className="flex flex-wrap items-baseline justify-between gap-x-2 gap-y-1">
            <h3 className="text-[15px] font-semibold">{kind(shift)}</h3>
            <span className={hint}>Jam aktual (WIB)</span>
          </div>
          <Times start={shift.original_in} end={shift.original_out} />
          <div className={hint}>
            <p>{needsBoth(shift) ? 'Dua foto berbeda.' : 'Satu foto.'} JPG, PNG, WebP · Maks. 5 MB per foto.</p>
            <p>Hindari foto pasien dan data medis.</p>
          </div>
        </div>
        <label className={labelStyle}>Alasan
          <textarea name="reason" className={field + ' resize-y'} required maxLength={500} rows={2}
            placeholder="Mengapa absensi belum lengkap?" />
        </label>
        <button className={primary+' w-full'} disabled={sending}>{sending ? 'Mengirim…' : 'Kirim pengajuan'}</button>
      </fieldset>}
      {error && <p role="alert" className="text-red-700">{error}</p>}
    </div>
  </form>;
}

function PhotoInput({ name, label }: { name: string; label: string }) {
  const [photo, setPhoto] = useState<File>();
  const [url, setUrl] = useState('');
  const [error, setError] = useState('');
  const input = useRef<HTMLInputElement>(null);

  useEffect(() => {
    if (!photo) return;
    const src = URL.createObjectURL(photo);
    setUrl(src);
    return () => URL.revokeObjectURL(src);
  }, [photo]);

  function choose(file?: File) {
    const problem = file && file.type && !['image/jpeg', 'image/png', 'image/webp'].includes(file.type)
      ? 'Pilih JPG, PNG, atau WebP.'
      : file && file.size > 5 * 1024 * 1024 ? 'Maksimal 5 MB per foto.' : '';
    if ((!file || problem) && input.current) input.current.value = '';
    setError(problem);
    setUrl('');
    setPhoto(problem ? undefined : file);
  }

  return <div className="min-w-0">
    <div className={'relative rounded-lg border ' + (photo ? 'border-[#b8cebf]' :
      'border-dashed border-[#a5bbae] bg-[#f8fbf9] hover:bg-[#eff6f1]')}>
      <label className="flex min-h-[84px] @sm:min-h-24 cursor-pointer flex-col items-center justify-center gap-1 p-2 rounded-lg focus-within:ring-2 focus-within:ring-[#34765a]">
        <input ref={input} aria-label={'Foto ' + label.toLowerCase()} type="file" name={name} required accept="image/jpeg,image/png,image/webp"
          className="sr-only" onChange={e => choose(e.target.files?.[0])} />
        {photo && url ? <img src={url} className="h-12 @sm:h-16 w-full object-contain rounded" alt=""
          onError={() => { choose(); setError('Foto tidak bisa dibuka.'); }} /> : <Camera size={20} strokeWidth={1.7} className="text-[#367252] mb-1" />}
        <span className="text-xs text-center font-semibold">{label}</span>
        <span className="text-xs text-[#216845]">{photo ? 'Ganti foto' : 'Pilih foto'}</span>
      </label>
      {photo && <button type="button" aria-label={'Hapus foto ' + label.toLowerCase()} onClick={() => choose()}
        className="absolute right-0 top-0 grid place-items-center size-10 text-gray-800">
        <span className="rounded-full bg-white border border-gray-200 p-1"><X size={15}/></span>
      </button>}
    </div>
    {error && <p className="mt-1 text-xs text-red-700" role="alert">{error}</p>}
  </div>;
}

function Proof({id, label, second = false}: {id: number; label: string; second?: boolean}) {
  const [url, setUrl] = useState('');
  const [failed, setFailed] = useState(false);
  useEffect(()=>{
    const controller = new AbortController();
    let src = '';
    corrections.photo(id, controller.signal, second).then(blob=>{
      if (!controller.signal.aborted) { src = URL.createObjectURL(blob); setUrl(src); }
    }).catch(()=>{ if (!controller.signal.aborted) setFailed(true); });
    return ()=>{controller.abort(); if(src) URL.revokeObjectURL(src);};
  },[id, second]);
  return <div className="min-w-0">
    <p className="font-semibold mb-2">{label}</p>
    {failed ? <p className="text-red-700">Foto tidak bisa dibuka. Coba buka kembali rincian.</p>
      : url ? <a href={url} target="_blank" rel="noreferrer" className={textButton + ' flex-col w-full'}>
        <img src={url} onError={()=>setFailed(true)} alt={label} className="w-full h-32 @sm:h-40 object-contain bg-[#f4f6f5] rounded-lg mb-2"/>Perbesar foto
      </a> : <p>Memuat foto…</p>}
  </div>;
}
type Mode = 'personal' | 'hr';
const canReview = (mode: Mode, r: Correction) => mode === 'hr' && r.status === 'pending_hr';

function Row({r, mode, update, used}: {used:Correction[]; r:Correction; mode: Mode; update:()=>void}) {
  const [open,setOpen] = useState(false);
  const [action,setAction] = useState<'approve'|'reject'>();
  const [busy,setBusy] = useState(false);
  const [error,setError] = useState('');
  const [label,style] = states[r.status];
  const personal = mode === 'personal';
  async function review(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    if (!action || busy) return;
    const form = new FormData(e.currentTarget);
    const data: Record<string,string> = {action, note: String(form.get('note') || '')};
    if (action === 'approve' && mode === 'hr') {
      for (const key of ['in','out'] as const) {
        const value = String(form.get('check_'+key));
        if (value !== clock(key === 'in' ? r.requested_in : r.requested_out)) data['check_'+key] = value;
      }
    }
    setBusy(true); setError('');
    try { await corrections.review(r.id, data); update(); }
    catch (err) { setError(message(err)); }
    finally { setBusy(false); }
  }

  return <article className="@container border-t border-[#e4e9e6] text-[13px] [overflow-wrap:anywhere]">
    <button type="button" aria-expanded={open}
      className="flex w-full items-center gap-2 @md:gap-4 px-4 py-4 @md:px-6 text-left hover:bg-[#f8faf9]"
      onClick={() => setOpen(v => !v)}>
      <span className={'flex-1 grid gap-x-4 gap-y-2 ' + (!personal ? '@3xl:grid-cols-[1fr_1fr_auto] @3xl:items-center' : '')}>
        <span className="flex flex-wrap gap-x-3 gap-y-1.5 items-center justify-between">
          <span className="text-[14px] font-semibold">
            {personal ? fullDay(r.work_date) : r.employee?.user?.name || 'Pegawai'}
          </span>
          <span className={'rounded px-2 py-1 text-xs font-medium ' + style + (personal ? '' : ' @3xl:hidden')}>{label}</span>
          {!personal && <span className={'w-full ' + hint}>
            {r.by_pj ? 'PJ Bagian · ' : ''}{r.department?.name || 'Tanpa unit'} · {fullDay(r.work_date)}
          </span>}
        </span>
        <span className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 text-[13px] font-normal">
          <span>{kind(r)}</span>
          <span className="tabular-nums font-semibold">{clock(r.approved_in || r.requested_in)} – {clock(r.approved_out || r.requested_out)}</span>
          {!personal && <span className={'w-full ' + hint}>{shiftLabel(r)} WIB · Kuota {used.length}/3</span>}
        </span>
        {!personal && <span className={'hidden @3xl:inline-block rounded px-2 py-1 text-xs font-medium ' + style}>{label}</span>}
        <span className={hint + ' flex flex-wrap gap-x-4 ' + (personal ? '' : '@3xl:col-span-3')}>
          <span>Diajukan {stamp(r.created_at)} WIB</span>
          {r.hr_at && <span>{label} {stamp(r.hr_at)} WIB</span>}
        </span>
      </span>
      <span className="sr-only">{open ? 'Tutup rincian' : canReview(mode,r) ? 'Periksa foto dan pengajuan' : 'Lihat rincian'}</span>
      <ChevronDown size={16} className={'text-[#52645b] ' + (open ? 'rotate-180' : '')} />
    </button>
    {open && <div className="mx-4 @md:mx-6 border-t border-[#e4e9e6] py-4 space-y-4">
      <div className={personal ? 'space-y-4' : 'grid gap-5 @3xl:grid-cols-2 @3xl:gap-8'}>
        <div className="space-y-3">
          <div>
            <p className="font-semibold">{r.shift_name} · Jadwal shift</p>
            <p className={hint}>{dayLabel(r.shift_start)} pukul {r.shift_start.slice(11,16)} – {r.shift_start.slice(0,10) !== r.shift_end.slice(0,10) && dayLabel(r.shift_end) + ' pukul '}{r.shift_end.slice(11,16)} WIB</p>
          </div>
          <table className="w-full text-[13px] text-right">
            <thead className="text-[#5b6962] text-xs">
              <tr><th className="text-left font-medium">Jam (WIB)</th>
                <th className="font-medium py-1.5">Masuk</th><th className="font-medium">Pulang</th></tr>
            </thead>
            <tbody>
              <tr className="border-t border-[#e4e9e6]">
                <th className="text-left font-normal py-2">Tercatat</th>
                <td>{clock(r.original_in)}</td><td>{clock(r.original_out)}</td>
              </tr>
              <tr className="border-t border-[#e4e9e6]">
                <th className="text-left font-normal py-2">Diajukan</th>
                <td>{clock(r.requested_in)}</td><td>{clock(r.requested_out)}</td>
              </tr>
              {r.approved_in && <tr className="border-t border-[#e4e9e6] text-[#226346] font-semibold">
                <th className="text-left py-2">Disetujui</th>
                <td>{clock(r.approved_in)}</td><td>{clock(r.approved_out)}</td>
              </tr>}
            </tbody>
          </table>
          {r.approved_in && <p className="text-xs text-[#226346]">Bebas potongan keterlambatan</p>}
          <div>
            <p className={hint}>Alasan pengajuan</p>
            <p className="mt-1 whitespace-pre-wrap">{r.reason}</p>
          </div>
        </div>
        <div className={r.has_second_photo ? 'grid grid-cols-2 gap-3' : ''}>
          <Proof id={r.id} label={needsBoth(r) && !r.has_second_photo ? 'Foto bukti pengajuan lama' : firstProof(r)} />
          {r.has_second_photo && <Proof id={r.id} label="Foto bukti pulang" second />}
        </div>
      </div>
      <div className="border-t border-[#e4e9e6] pt-3 text-[13px]">
        <p className="font-semibold">Kuota {dayLabel(r.work_date).split(' ').slice(1).join(' ')} · {used.length}/3 terpakai</p>
        {used.map(item => <div key={item.id} className="mt-1 flex flex-wrap justify-between gap-x-2">
          <span>{fullDay(item.work_date)}</span><span>{states[item.status][0]}</span>
        </div>)}
        {r.status === 'rejected' && <p className={hint}>Pengajuan yang ditolak tidak mengurangi kuota.</p>}
      </div>
      {r.hr_at && <div className="border-t border-[#e4e9e6] pt-3">
        <p className={hint}>Diproses oleh {r.hr?.name || 'Administrator'}</p>
        {r.hr_note && <p className="mt-1 whitespace-pre-wrap">{r.hr_note}</p>}
      </div>}
      {canReview(mode,r) && (!action ? <div className="grid grid-cols-2 gap-3 @md:flex @md:justify-end">
        <button className="rounded-lg border border-red-200 text-red-700 text-sm px-5 font-semibold" onClick={() => setAction('reject')}>Tolak</button>
        <button className={primary} onClick={() => setAction('approve')}><Check size={16}/> Setujui</button>
      </div> : <form className="border-t border-[#e4e9e6] pt-4 space-y-4" onSubmit={review}>
        <div className="grid gap-4 @3xl:grid-cols-2 @3xl:gap-8">
          {action === 'approve' && <div className="space-y-2">
            <p className="font-semibold">Jam final (WIB)</p>
            <Times start={r.requested_in} end={r.requested_out} review />
            <p className={hint}>Persetujuan memperbarui absensi dan membebaskan potongan keterlambatan.</p>
          </div>}
          <label className={labelStyle}>{action === 'reject' ? 'Alasan penolakan (wajib)' : 'Catatan persetujuan (opsional)'}
            <textarea className={field} name="note" required={action === 'reject'} maxLength={500} rows={3}/>
          </label>
        </div>
        {error && <p className="text-red-700" role="alert">{error}</p>}
        <div className="flex flex-wrap items-center justify-end gap-3">
          <button type="button" disabled={busy} onClick={() => {setAction(undefined);setError('');}} className={textButton}>Batal</button>
          <button disabled={busy} className={action === 'reject' ? actionStyle + ' bg-red-700 hover:bg-red-800' : primary}>
            {busy ? 'Memproses…' : action === 'reject' ? 'Konfirmasi penolakan' : 'Konfirmasi persetujuan'}
          </button>
        </div>
      </form>)}
    </div>}
  </article>;
}

export function AttendanceCorrections({mode, onUpdate}: {mode:Mode; onUpdate?:()=>void}) {
  const personal = mode === 'personal';
  const [rows,setRows] = useState<Correction[]>([]);
  const [loading,setLoading] = useState(true);
  const [error,setError] = useState('');
  const [filter,setFilter] = useState('all');
  const [query,setQuery] = useState('');
  const { logoUrl } = useAuth();
  const [exporting, setExporting] = useState(false);
  const [month, setMonth] = useState('');
  const [date, setDate] = useState('');
  const [limit,setLimit] = useState(15);
  const [revision,setRevision] = useState(0);
  const [notice,setNotice] = useState('');
  const reload = () => setRevision(v=>v+1);
  useEffect(()=>{
    let active = true;
    setLoading(true); setError('');
    corrections.list(personal).then(res=>{ if(active) setRows(res.data); })
      .catch(e=>{ if(active) setError(message(e)); }).finally(()=>{ if(active) setLoading(false); });
    return ()=>{active=false;};
  },[personal,revision]);
  const pending = rows.filter(r=>canReview(mode,r)).length;
  const months = Array.from(new Set(rows.map(r => r.work_date.slice(0,7)))).sort().reverse();
  const dates = Array.from(new Set(rows.filter(r => r.work_date.startsWith(month)).map(r => r.work_date))).sort().reverse();
  const usage = new Map<string, Correction[]>();
  const bucket = (row: Correction) => row.employee_id + '/' + row.work_date.slice(0, 7);
  for (const row of rows) {
    if (row.status !== 'rejected') usage.set(bucket(row), [...(usage.get(bucket(row)) ?? []), row]);
  }
  for (const items of usage.values()) items.sort((a, b) => a.work_date.localeCompare(b.work_date));
  const filtered = rows.filter(r => r.work_date.startsWith(month) && (!date || r.work_date === date) &&
    (filter === 'all' || filter === r.status) &&
    [r.employee?.user?.name, r.department?.name, r.work_date, fullDay(r.work_date)].join(' ').toLowerCase().includes(query.trim().toLowerCase()))
    .sort((a,b) => Number(canReview(mode,b)) - Number(canReview(mode,a)));

  async function download() {
    setExporting(true);
    setNotice('');
    try {
      const { downloadCorrections } = await import('../../utils/correctionReport');
      const period = date ? fullDay(date) : month ? new Date(month + '-01T00:00:00').toLocaleDateString('id-ID',
        { month: 'long', year: 'numeric' }) : 'Semua periode';
      await downloadCorrections(filtered.map(row => ({
        row, type: kind(row), status: states[row.status][0], used: usage.get(bucket(row)) ?? [],
      })), period, date || month, logoUrl);
    } catch (error) {
      console.error(error);
      setNotice('Ekspor gagal. Coba lagi.');
    } finally {
      setExporting(false);
    }
  }
  const history = useRef<HTMLElement>(null);
  function showHistory() {
    history.current?.focus({ preventScroll: true });
    history.current?.scrollIntoView({ block: 'start' });
  }
  const selectStyle = 'flex-auto @3xl:flex-none max-w-full min-w-0 min-h-10 bg-white text-[13px] rounded-lg border border-[#d6dfd9] px-2';
  return <div className={'mx-auto max-w-[1160px] text-[#203229] text-sm @container/page ' +
    (personal ? '[.employee-main_&]:p-3 md:[.employee-main_&]:p-6 xl:[.employee-main_&]:p-8' : '')}>
    <header className={'flex flex-wrap items-center justify-between gap-3 mb-4 @lg/page:mb-6 ' +
      (personal ? '@max-sm/page:max-md:[.employee-main_&]:hidden' : '')}>
      <div>
        <h1 className="text-[22px] font-semibold tracking-tight">{personal ? 'Lupa Absen' : 'Pengajuan Lupa Absen'}</h1>
        <p className="mt-1 text-[13px] text-[#5b6962]">
          {personal ? 'Lengkapi jam masuk atau pulang yang belum tercatat.' : pending + ' pengajuan menunggu pemeriksaan'}
        </p>
      </div>
      {personal ? <button className="hidden @sm/page:@max-[900px]/page:flex items-center gap-1.5 min-h-10 text-[13px] font-semibold text-[#216845]"
        onClick={showHistory}>
        Riwayat <ChevronDown size={15}/>
      </button> : <button className={primary} onClick={download} disabled={exporting || !filtered.length || loading || !!error}>
        <Download size={16}/>{exporting ? 'Menyiapkan…' : 'Excel'}
      </button>}
    </header>
    <div className={personal ? 'grid items-start gap-5 @min-[900px]/page:grid-cols-[1.14fr_1fr] @min-[900px]/page:gap-6' : ''}>
      {personal && <div className="space-y-2">
        <PersonalForm onSent={reload} showHistory={showHistory}/>
        <details className="px-1 text-[13px] text-[#52645b]">
          <summary className="cursor-pointer py-2.5 font-medium">Aturan pengajuan</summary>
          <ul className="list-disc pl-5 space-y-1 pb-2 leading-relaxed">
            <li>Ajukan setelah shift selesai, paling lambat pukul 23.59 WIB pada hari ketiga setelahnya.</li>
            <li>Maksimal 3 pengajuan per bulan berdasarkan tanggal mulai shift. Pengajuan yang ditolak tidak dihitung.</li>
            <li>Dua foto untuk shift yang sama tetap dihitung sebagai satu pengajuan. Jam yang sudah tercatat hanya bisa diubah oleh admin.</li>
          </ul>
        </details>
      </div>}
      <section ref={history} tabIndex={-1} aria-label={personal ? 'Riwayat pengajuan' : 'Pengajuan pegawai'}
        className={panel + ' @container focus:outline-none'}>
        <div className="flex flex-wrap justify-between items-center gap-x-3 gap-y-1 px-4 @md:px-6 py-2">
          <h2 className="text-base font-semibold">{personal ? 'Riwayat pengajuan' : 'Pengajuan pegawai'}</h2>
          <button aria-label="Muat ulang" title="Muat ulang" className={textButton + ' min-w-10'} onClick={reload}>
            <RefreshCw size={15} className={loading ? 'animate-spin' : ''}/><span className="hidden @sm:inline">Muat ulang</span>
          </button>
        </div>
        <div className="flex flex-wrap items-center gap-2 px-4 @md:px-6 pb-4">
          {!personal && <label className="flex min-w-0 w-full @3xl:w-auto @3xl:flex-1 items-center gap-2 border border-[#d6dfd9] px-3 rounded-lg">
            <Search size={16} className="text-[#61736a]"/>
            <input type="search" placeholder="Cari nama, unit, atau tanggal" aria-label="Cari pengajuan"
              className="min-w-0 w-full min-h-10 text-[13px]" value={query} onChange={e => {setQuery(e.target.value);setLimit(15);}}/>
          </label>}
          <select aria-label="Bulan shift" className={selectStyle} value={month} onChange={e => {setMonth(e.target.value);setDate('');setLimit(15);}}>
            <option value="">Semua bulan</option>
            {months.map(m => <option key={m} value={m}>{dayLabel(m+'-01').split(' ').slice(1).join(' ')}</option>)}
          </select>
          <select aria-label="Tanggal shift" className={selectStyle} value={date} onChange={e => {setDate(e.target.value);setLimit(15);}}>
            <option value="">Semua tanggal</option>
            {dates.map(d => <option key={d} value={d}>{fullDay(d)}</option>)}
          </select>
          <select aria-label="Status pengajuan" value={filter} onChange={e => {setFilter(e.target.value);setLimit(15);}} className={selectStyle}>
            <option value="all">Semua status</option>
            {Object.entries(states).map(([key,[label]]) => <option key={key} value={key}>{label}</option>)}
          </select>
          {personal && !loading && !error && <span className={hint + ' ml-auto'}>{filtered.length} pengajuan</span>}
        </div>
        {notice && <p className="flex justify-between items-center px-4 bg-[#eff5f1] text-[#215f43]" role="status">
          {notice}<button className="grid size-10 place-items-center" aria-label="Tutup" onClick={() => setNotice('')}><X size={16}/></button>
        </p>}
        {loading ? <p className="p-5">Memuat pengajuan…</p> : error ? <p className="p-5 text-red-700" role="alert">{error}</p> :
          !filtered.length ? <div className="border-t border-[#e4e9e6] px-4 py-9 text-center text-[13px] text-[#5b6962]">
            {rows.length ? 'Tidak ada pengajuan yang sesuai.' : 'Belum ada pengajuan lupa absen.'}
          </div> :
          filtered.slice(0,limit).map(r => <Row key={r.id} used={usage.get(bucket(r)) ?? []} r={r} mode={mode}
            update={() => {setNotice('Keputusan berhasil disimpan.'); reload(); onUpdate?.();}} />)}
        {!loading && !error && filtered.length > limit && <button className={textButton + ' w-full border-t border-[#e4e9e6]'}
          onClick={() => setLimit(n => n + 15)}>Tampilkan lebih banyak</button>}
      </section>
    </div>
  </div>;
}
