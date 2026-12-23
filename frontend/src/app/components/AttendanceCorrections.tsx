import { useEffect, useState, type FormEvent } from 'react';
import { Camera, Check, ChevronDown, Clock3, Download, RefreshCw, Search, Send, X } from 'lucide-react';
import { corrections, type Correction, type Preview, type ShiftInfo } from '../../services/corrections';

const field = 'block w-full min-w-0 max-w-full mt-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-base sm:text-sm text-gray-900 disabled:bg-gray-100 disabled:text-gray-500 focus:ring-2 focus:ring-green-200';
const primary = 'inline-flex justify-center items-center gap-2 bg-green-600 hover:bg-green-700 text-white font-semibold rounded-xl px-4 min-h-11 disabled:opacity-50';
const panel = 'min-w-0 rounded-2xl bg-white border border-gray-200 p-4 sm:p-5 shadow-sm';
const states = {
  pending_hr: ['Menunggu HRD', 'bg-blue-50 text-blue-800'],
  approved: ['Disetujui', 'bg-green-50 text-green-800'],
  rejected: ['Ditolak', 'bg-red-50 text-red-700'],
};
const clock = (value?: string | null) => value?.slice(0, 5) || '—';
const dayLabel = (value: string) => new Date(value.slice(0,10) + 'T00:00:00').toLocaleDateString('id-ID', {day:'numeric',month:'short',year:'numeric'});
const stamp = (value: string) => new Date(value).toLocaleString('id-ID', {timeZone:'Asia/Jakarta', day:'numeric',month:'short',hour:'2-digit',minute:'2-digit'});
const shiftLabel = (s: ShiftInfo) => s.shift_name + ' · ' + s.shift_start.slice(11,16) + ' – ' + s.shift_end.slice(11,16) + (s.shift_start.slice(0,10) !== s.shift_end.slice(0,10) ? ' (+1 hari)' : '');
const kind = (s: ShiftInfo) => s.original_in ? 'Lupa pulang' : s.original_out ? 'Lupa masuk' : 'Lupa masuk dan pulang';
const message = (e: unknown) => e instanceof Error ? e.message : 'Terjadi kesalahan. Silakan coba lagi.';

function Times({ start, end, review = false }: { start: string | null; end: string | null; review?: boolean }) {
  return <div className="grid grid-cols-2 gap-3">
    {(['in','out'] as const).map(key => {
      const value = key === 'in' ? start : end;
      return <label className="min-w-0 text-xs font-semibold" key={key}>
        {key === 'in' ? 'Jam masuk' : 'Jam pulang'}
        <input type="time" className={field} name={'check_' + key} defaultValue={value?.slice(0,5)} disabled={!review && !!value} required />
        {!review && value && <span className="block mt-1 font-normal text-gray-500">Tercatat di sistem</span>}
      </label>;
    })}
  </div>;
}

function PersonalForm({ onSent }: { onSent: () => void }) {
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
    const photo = body.get('photo');
    if (!(photo instanceof File) || photo.size > 5 * 1024 * 1024) return setError('Ukuran foto maksimal 5 MB.');
    setSending(true); setError('');
    try {
      await corrections.send(body);
      setSuccess(true); setRevision(r => r+1); onSent();
    } catch (err) { setError(message(err)); }
    finally { setSending(false); }
  }

  return <form onSubmit={submit} className={panel + ' space-y-4'}>
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h2 className="font-bold text-base">Ajukan koreksi</h2>
      {preview && day && <span className="rounded-lg bg-green-50 text-green-800 text-xs font-semibold px-3 py-2">
        {dayLabel(day).split(' ').slice(1).join(' ')} · {preview.used} dari {preview.limit} pengajuan
      </span>}
    </div>
    <p className="text-xs text-gray-600 leading-relaxed">Pilih tanggal mulai shift. Pengajuan dibuka saat shift selesai hingga pukul 23.59 WIB pada hari ketiga setelahnya. Maksimal tiga kali per bulan, di luar pengajuan yang ditolak.</p>
    <div className="flex items-end gap-2">
      <label className="min-w-0 flex-1 font-semibold text-xs">Tanggal mulai shift
        <input type="date" required max={today} value={day} disabled={sending} className={field} onChange={e=>{setDay(e.target.value); setSuccess(false);}} />
      </label>
      <button type="button" aria-label="Perbarui jadwal" disabled={sending} onClick={()=>setRevision(r=>r+1)} className="h-11 w-11 rounded-xl border border-gray-200 grid place-items-center"><RefreshCw size={16}/></button>
    </div>
    {success && <p role="status" className="text-green-800 font-semibold">Pengajuan terkirim ke HRD. Pantau statusnya di riwayat.</p>}
    {day && !preview && !error && <p>Memeriksa jadwal…</p>}
    {preview && preview.shifts.length > 1 && <label className="block text-xs font-semibold">Jadwal shift
      <select className={field} value={selected} disabled={sending} onChange={e=>setSelected(Number(e.target.value))}>
        {preview.shifts.map(s=><option key={s.schedule_id} value={s.schedule_id}>{shiftLabel(s)}</option>)}
      </select>
    </label>}
    {shift && <div className="rounded-xl bg-slate-50 px-3 py-3 text-xs leading-relaxed">
      <div className="font-semibold text-slate-800">{shiftLabel(shift)} WIB</div>
      <div className="text-gray-600">Batas pengajuan {dayLabel(shift.deadline)}, 23.59 WIB</div>
    </div>}
    {preview && blocked && !success && <p className="rounded-xl bg-amber-50 text-amber-900 px-3 py-3" role="status">{blocked}</p>}
    {shift && !blocked && <fieldset disabled={sending} key={day+selected} className="min-w-0 space-y-4">
      <div><p className="font-semibold text-green-800">{kind(shift)}</p><p className="mt-1 text-xs text-gray-500">Isi jam aktual dalam WIB. Hanya HRD yang bisa mengubah jam tercatat.</p></div>
      <Times start={shift.original_in} end={shift.original_out}/>
      <label className="block text-xs font-semibold">Alasan
        <textarea name="reason" className={field} required maxLength={500} rows={3} placeholder="Jelaskan mengapa absensi belum lengkap" />
      </label>
      <label className="block text-xs font-semibold"><span className="flex items-center gap-2"><Camera size={16}/> Foto bukti wajib</span>
        <input type="file" name="photo" required accept="image/jpeg,image/png,image/webp" className={field+' file:mr-2 file:rounded-lg file:bg-green-50 file:px-2 file:py-1 file:text-green-800 file:text-xs'} />
        <span className="block mt-1.5 text-xs font-normal text-gray-500">JPG, PNG atau WebP hingga 5 MB. Hindari foto pasien dan data medis.</span>
      </label>
      <button className={primary+' w-full'} disabled={sending}><Send size={16}/>{sending ? 'Mengirim…' : 'Kirim pengajuan'}</button>
    </fieldset>}
    {error && <p role="alert" className="text-red-700">{error}</p>}
  </form>;
}

function Proof({id}: {id: number}) {
  const [url, setUrl] = useState('');
  const [failed, setFailed] = useState(false);
  useEffect(()=>{
    const controller = new AbortController();
    let src = '';
    corrections.photo(id, controller.signal).then(blob=>{
      if (!controller.signal.aborted) { src = URL.createObjectURL(blob); setUrl(src); }
    }).catch(()=>{ if (!controller.signal.aborted) setFailed(true); });
    return ()=>{controller.abort(); if(src) URL.revokeObjectURL(src);};
  },[id]);
  if (failed) return <p className="text-red-700">Foto tidak bisa dibuka. Coba buka kembali rincian.</p>;
  return url ? <a href={url} target="_blank" rel="noreferrer" className="block text-green-800 font-semibold">
    <img src={url} onError={()=>setFailed(true)} alt="Foto bukti kehadiran" className="w-full max-h-64 object-contain bg-slate-50 rounded-xl mb-2"/>Perbesar foto
  </a> : <p>Memuat foto…</p>;
}
type Mode = 'personal' | 'hr';
const canReview = (mode: Mode, r: Correction) => mode === 'hr' && r.status === 'pending_hr';

function Row({r, mode, update, used}: {used:number; r:Correction; mode: Mode; update:()=>void}) {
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

  return <article className={panel + ' text-sm [overflow-wrap:anywhere]'}>
    <button type="button" aria-expanded={open} className="w-full text-left" onClick={()=>setOpen(v=>!v)}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <span className="font-bold">{personal ? dayLabel(r.work_date) : r.employee?.user?.name || 'Pegawai'}</span>
        <span className={'inline-flex items-center gap-1 rounded-full px-2 py-1 text-xs font-semibold '+style}>{label}<ChevronDown size={14} className={open?'rotate-180':''}/></span>
      </div>
      {!personal && <p className="mt-1 text-xs text-gray-500">{r.by_pj?'PJ Bagian · ':''}{r.department?.name || 'Tanpa unit'} · {dayLabel(r.work_date)} · Kuota terpakai {used}/3</p>}
      <p className="mt-2 text-xs text-gray-600">{shiftLabel(r)} WIB</p>
      <div className="flex flex-wrap justify-between gap-2 mt-2 font-medium">
        <span>{kind(r)}</span><span className="font-bold tabular-nums">{clock(r.approved_in || r.requested_in)} – {clock(r.approved_out || r.requested_out)}</span>
      </div>
      <p className="mt-2 text-xs font-semibold text-green-700">{open ? 'Tutup rincian' : canReview(mode,r) ? 'Periksa foto dan pengajuan' : 'Lihat rincian'}</p>
    </button>
    {open && <div className="border-t border-gray-100 space-y-3 mt-4 pt-4 text-[13px]">
      <div className="rounded-xl bg-slate-50 p-3 space-y-1">
        <p>Tercatat sebelumnya · {clock(r.original_in)} – {clock(r.original_out)}</p>
        <p>Diajukan · {clock(r.requested_in)} – {clock(r.requested_out)}</p>
        {r.approved_in && <p className="text-green-800 font-semibold">Disetujui · {clock(r.approved_in)} – {clock(r.approved_out)} · Bebas potongan keterlambatan</p>}
      </div>
      <p className="text-gray-500">Dikirim {stamp(r.created_at)} WIB</p>
      <p className="whitespace-pre-wrap">{r.reason}</p>
      <Proof id={r.id}/>
      {r.hr_at && <p className="border-l-2 border-green-300 pl-3">
        <strong>HRD · {r.hr?.name || 'Administrator'}</strong> · {stamp(r.hr_at)} WIB<br/>{r.hr_note}
      </p>}
      {canReview(mode,r) && (!action ? <div className="grid grid-cols-2 gap-2">
        <button className="rounded-xl border border-red-200 text-red-700 font-semibold" onClick={()=>setAction('reject')}>Tolak</button>
        <button className={primary} onClick={()=>setAction('approve')}><Check size={16}/> Setujui</button>
      </div> : <form className="space-y-3" onSubmit={review}>
        {action==='approve' && mode==='hr' && <>
          <p className="font-semibold">Jam final HRD (WIB)</p>
          <Times start={r.requested_in} end={r.requested_out} review/>
          <p className="text-xs">Konfirmasi akan memperbarui absensi dan membebaskan potongan keterlambatan untuk tanggal ini.</p>
        </>}
        <label className="block">{action==='reject' ? 'Alasan penolakan wajib diisi' : 'Catatan persetujuan (opsional)'}
          <textarea className={field} name="note" required={action==='reject'} maxLength={500} rows={2}/>
        </label>
        {error && <p className="text-red-700" role="alert">{error}</p>}
        <div className="flex flex-wrap gap-2">
          <button type="button" disabled={busy} onClick={()=>{setAction(undefined);setError('');}} className="px-3 min-h-11 border border-gray-200 rounded-xl">Batal</button>
          <button disabled={busy} className={action==='reject'?'min-h-11 px-4 text-white bg-red-600 rounded-xl':primary}>
            {busy?'Memproses…':action==='reject'?'Konfirmasi penolakan':'Konfirmasi persetujuan'}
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
  const [month, setMonth] = useState('');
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
  const usage = new Map<string, number>();
  const bucket = (row: Correction) => row.employee_id + '/' + row.work_date.slice(0,7);
  for (const row of rows) {
    if (row.status !== 'rejected') usage.set(bucket(row), (usage.get(bucket(row)) ?? 0)+1);
  }
  const filtered = rows.filter(r=>r.work_date.startsWith(month) && (filter==='all'||filter===r.status) &&
    [r.employee?.user?.name,r.department?.name,r.work_date].join(' ').toLowerCase().includes(query.trim().toLowerCase()))
    .sort((a,b)=>Number(canReview(mode,b))-Number(canReview(mode,a)));

  async function download() {
    try {
      const XLSX = await import('xlsx');
      const book = XLSX.utils.book_new();
      const sheet = XLSX.utils.json_to_sheet(filtered.map(r=>({
        Pegawai:r.employee?.user?.name, Unit:r.department?.name, Tanggal:r.work_date, Shift:r.shift_name,
        'Pengajuan bulan ini (di luar penolakan)':usage.get(bucket(r)) ?? 0, Jenis:kind(r), 'Masuk awal':r.original_in,'Pulang awal':r.original_out,
        'Usulan masuk':r.requested_in,'Usulan pulang':r.requested_out,Status:states[r.status][0],
        'Masuk final':r.approved_in,'Pulang final':r.approved_out,HRD:r.hr?.name,
      })));
      XLSX.utils.book_append_sheet(book,sheet,'Lupa Absen');
      XLSX.writeFile(book,'Rekap_Lupa_Absen.xlsx');
    } catch { setNotice('Ekspor gagal. Coba lagi.'); }
  }
  return <div className={'mx-auto max-w-6xl text-gray-900 text-sm space-y-4 '+(personal?'p-3 sm:p-5':'')}>
    <header className="flex flex-wrap gap-3 items-center justify-between">
      <div className="flex items-center gap-3">
        <div className="rounded-2xl p-3 bg-green-100 text-green-800"><Clock3 size={22}/></div>
        <div><h1 className="font-bold text-xl">Lupa Absen</h1>
          <p className="text-xs text-gray-600 mt-1">{personal?'Ajukan koreksi ke HRD':'Persetujuan HRD'+' · '+pending+' perlu diperiksa'}</p>
        </div>
      </div>
      {!personal && <button className={primary} onClick={download} disabled={!filtered.length || loading || !!error}><Download size={16}/>Excel</button>}
    </header>
    <div className={personal?'grid gap-5 items-start xl:grid-cols-2':'space-y-4'}>
      {personal && <PersonalForm onSent={reload}/>}
      <section className="min-w-0 space-y-3">
        <div className="flex flex-wrap justify-between items-center gap-2">
          <h2 className="font-bold text-base">{personal?'Riwayat pengajuan':'Pengajuan pegawai'}</h2>
          <button className="flex items-center gap-1.5 text-green-800 text-xs font-semibold min-h-10" onClick={reload}><RefreshCw size={14}/>Muat ulang</button>
        </div>
        <div className="flex flex-wrap gap-2">
          {!personal && <label className="flex min-w-0 flex-auto items-center gap-2 bg-white border border-gray-200 px-3 rounded-xl">
            <Search size={16}/><input type="search" placeholder="Cari nama, unit, atau tanggal" aria-label="Cari pengajuan" className="min-w-0 w-full min-h-11" value={query} onChange={e=>{setQuery(e.target.value);setLimit(15);}}/>
          </label>}
          {!personal && <select aria-label="Bulan shift" className="bg-white border border-gray-200 rounded-xl px-3 min-h-11 max-w-full" value={month} onChange={e=>{setMonth(e.target.value);setLimit(15);}}>
            <option value="">Semua bulan</option>
            {months.map(m=><option key={m} value={m}>{dayLabel(m+'-01').split(' ').slice(1).join(' ')}</option>)}
          </select>}
          <select aria-label="Status pengajuan"  value={filter} onChange={e=>{setFilter(e.target.value);setLimit(15);}} className="bg-white border border-gray-200 rounded-xl px-3 min-h-11 max-w-full">
            <option value="all">Semua status</option>
            {Object.entries(states).map(([key,[label]])=><option key={key} value={key}>{label}</option>)}
          </select>
        </div>
        {notice && <p className="flex justify-between text-green-800" role="status">{notice}<button aria-label="Tutup" onClick={()=>setNotice('')}><X size={16}/></button></p>}
        {loading ? <p>Memuat pengajuan…</p> : error ? <p className="text-red-700" role="alert">{error}</p> :
          !filtered.length ? <div className={panel+' text-gray-500'}>{rows.length?'Tidak ada pengajuan yang sesuai.':'Belum ada pengajuan lupa absen.'}</div> :
          filtered.slice(0,limit).map(r=><Row key={r.id} used={usage.get(bucket(r)) ?? 0} r={r} mode={mode} update={()=>{setNotice('Keputusan berhasil disimpan.');reload();onUpdate?.();}}/>)}
        {!loading && filtered.length>limit && <button className={primary} onClick={()=>setLimit(n=>n+15)}>Tampilkan lebih banyak</button>}
      </section>
    </div>
  </div>;
}
