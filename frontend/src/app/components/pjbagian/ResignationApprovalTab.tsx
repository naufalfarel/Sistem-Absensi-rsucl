import React, { useState, useEffect } from 'react';
import { CheckCircle2, XCircle, Clock, FileText, ExternalLink, Search, X } from 'lucide-react';
import { resignationApi, ResignationRequest } from '../../../services/api';
import { useAuth } from '../../../context/AuthContext';
import { MonthYearDeptFilter } from '../ui/MonthYearDeptFilter';
import logoImg from '../../../imports/fa46c1c7-c01d-47c1-9cb0-9ab5874c3cfd_130x130.jpeg';

const filterTabs = ['Semua', 'Menunggu', 'Disetujui', 'Ditolak'];

interface ResignationApprovalTabProps {
  user: { id: number; name: string; employee_id?: number; nik_ktp?: string };
  onUpdateCount?: () => void;
}

export function ResignationApprovalTab({ user, onUpdateCount }: ResignationApprovalTabProps) {
  const [requests, setRequests] = useState<ResignationRequest[]>([]);
  const [filter, setFilter] = useState('Menunggu');
  const [searchQuery, setSearchQuery] = useState('');
  const [filterMonth, setFilterMonth] = useState<number>(0);
  const [filterYear, setFilterYear]   = useState<number>(0); // 0 = Semua Tahun (agar pengajuan akhir tahun dengan tanggal efektif tahun berikutnya tetap tampil)
  const [confirmModal, setConfirmModal] = useState<{ id: number; action: 'approve' | 'reject'; name: string } | null>(null);
  const [pjNote, setPjNote] = useState('');
  const [loading, setLoading] = useState(false);
  const { logoUrl } = useAuth();

  const parseLocalDate = (dateStr?: string | null): Date | null => {
    if (!dateStr) return null;
    const clean = dateStr.includes('T') ? dateStr.split('T')[0] : dateStr;
    const parts = clean.split('-');
    if (parts.length === 3) {
      return new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
    }
    const parsed = new Date(dateStr);
    return Number.isNaN(parsed.getTime()) ? null : parsed;
  };

  const loadRequests = async () => {
    setLoading(true);
    try {
      const items: ResignationRequest[] = [];
      let page = 1;
      let lastPage = 1;
      do {
        const res = await resignationApi.list({ page, per_page: 100 });
        if (!res.success) break;
        items.push(...res.data);
        lastPage = Math.max(1, res.meta?.last_page ?? 1);
        page += 1;
      } while (page <= lastPage);
      setRequests(items);
    } catch (err) {
      console.error("Gagal memuat pengajuan resign staf:", err);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    loadRequests();
  }, []);

  const filtered = requests.filter(r => {
    const matchFilter = filter === 'Semua' ||
      (filter === 'Menunggu' && r.pj_status === 'pending' && r.status === 'pending') ||
      (filter === 'Disetujui' && r.pj_status === 'approved') ||
      (filter === 'Ditolak' && r.pj_status === 'rejected');

    const matchSearch = !searchQuery ||
      (r.employee?.user?.name && r.employee.user.name.toLowerCase().includes(searchQuery.toLowerCase())) ||
      (r.employee?.nik_ktp && r.employee.nik_ktp.includes(searchQuery));

    const d = parseLocalDate(r.effective_date);
    if (d) {
      if (filterMonth > 0 && d.getMonth() + 1 !== filterMonth) return false;
      if (filterYear > 0 && d.getFullYear() !== filterYear) return false;
    }
    return matchFilter && matchSearch;
  });

  const pendingCount = requests.filter(r => r.pj_status === 'pending' && r.status === 'pending').length;

  const handleAction = async (id: number, action: 'approve' | 'reject', note?: string) => {
    try {
      const res = await resignationApi.pjReview(id, action === 'approve' ? 'approved' : 'rejected', note);
      if (res.success) {
        setRequests(prev => prev.map(r => r.id === id ? res.data : r));
        if (onUpdateCount) onUpdateCount();
      }
    } catch (err: any) {
      alert(err?.data?.message || err?.message || 'Gagal memproses permohonan.');
    } finally {
      setConfirmModal(null);
      setPjNote('');
    }
  };

  const formatDate = (dateStr: string) => {
    const date = parseLocalDate(dateStr);
    if (!date) return '';
    const months = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
    return `${date.getDate()} ${months[date.getMonth()]} ${date.getFullYear()}`;
  };

  return (
    <div className="space-y-4">
      {/* Header Banner Hijau */}
      <div className="page-banner rounded-2xl p-5 relative overflow-hidden text-left ">
        
        <div className="relative flex items-center justify-between gap-4">
          <div className="flex items-center gap-3.5">
            <div className="w-12 h-12 bg-white rounded-xl flex items-center justify-center p-1.5 shadow-xs flex-shrink-0">
              <img src={logoUrl || logoImg} alt="Logo RSUCL" className="w-full h-full object-contain" />
            </div>
            <div className="text-white">
              <h2 className="text-[16px] font-bold text-white leading-tight">Persetujuan Pengunduran Diri</h2>
              <p className="text-[12px] text-white/80 mt-0.5">Verifikasi permohonan resign staf untuk departemen Anda</p>
            </div>
          </div>
          {pendingCount > 0 ? (
            <span className="text-[11px] font-semibold px-2.5 py-1 rounded-full bg-amber-500 text-white border border-amber-400 flex-shrink-0 animate-pulse">
              {pendingCount} Menunggu
            </span>
          ) : (
            <span className="text-[11px] font-semibold px-2.5 py-1 rounded-full bg-white/20 text-white border border-white/30 flex-shrink-0">
              Selesai
            </span>
          )}
        </div>
      </div>

      {/* ── Month & Year Filter ──────────────────────────────────── */}
      <MonthYearDeptFilter
        month={filterMonth}
        year={filterYear}
        showAllMonthsOption={true}
        showAllYearsOption={true}
        onMonthChange={setFilterMonth}
        onYearChange={setFilterYear}
      />

      {/* Filter tabs & Search Bar */}
      <div className="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3">
        <div className="flex gap-1 bg-[#ffffff] rounded-xl border border-gray-100 p-1 shadow-xs overflow-x-auto">
          {filterTabs.map(f => (
            <button key={f} onClick={() => setFilter(f)}
              className={`px-3 py-1.5 rounded-lg text-[11px] font-semibold transition-all whitespace-nowrap ${f === filter ? 'bg-[#16A34A] text-white shadow-xs' : 'text-gray-500 hover:text-gray-700'}`}>
              {f}
            </button>
          ))}
        </div>

        <div className="relative w-full sm:w-64">
          <Search size={14} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
          <input
            type="text"
            placeholder="Cari nama staf atau NIK..."
            value={searchQuery}
            onChange={e => setSearchQuery(e.target.value)}
            className="w-full pl-9 pr-8 py-1.5 border border-gray-200 rounded-xl text-[12px] bg-white focus:outline-none focus:border-[#16A34A] transition-all font-medium"
          />
          {searchQuery && (
            <button onClick={() => setSearchQuery('')} className="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600">
              <X size={13} />
            </button>
          )}
        </div>
      </div>

      {/* List */}
      <div className="space-y-3">
        {loading && (
          <div className="text-center py-5 text-gray-400 text-[11px]">Memuat data...</div>
        )}
        {filtered.length === 0 && !loading && (
          <div className="text-center py-10 bg-white rounded-2xl border border-gray-100 shadow-xs p-5 w-full">
            <div className="w-12 h-12 bg-gray-50 rounded-2xl flex items-center justify-center mx-auto mb-3.5 border border-gray-100">
              <FileText size={20} className="text-gray-400" />
            </div>
            <p className="text-[13px] font-semibold text-gray-700">Tidak ada pengajuan resign ditemukan</p>
            <p className="text-[11px] text-gray-400 mt-1">Semua permohonan resign staf telah diproses atau tidak ada data.</p>
          </div>
        )}
        {filtered.map(req => {
          const displayStatus = req.status !== 'pending' ? req.status : req.pj_status;
          const isOwnRequest = Boolean(
            (user.employee_id && Number(req.employee_id || req.employee?.id) === Number(user.employee_id)) ||
            (req.employee?.user_id && Number(req.employee.user_id) === Number(user.id)) ||
            (req.employee?.user?.id && Number(req.employee.user.id) === Number(user.id)) ||
            (user.nik_ktp && req.employee?.nik_ktp && req.employee.nik_ktp === user.nik_ktp)
          );

          return (
            <div key={req.id} className={`bg-white rounded-xl border p-4 shadow-xs ${req.pj_status === 'pending' && req.status === 'pending' ? 'border-amber-100' : 'border-gray-100'}`}>
              <div className="flex items-start justify-between gap-3">
                <div className="flex-1 min-w-0">
                  <div className="flex items-center gap-1.5 flex-wrap mb-1">
                    <p className="text-[13px] font-bold text-gray-900">{req.employee?.user?.name}</p>
                    {isOwnRequest && (
                      <span className="text-[9px] font-bold px-1.5 py-0.5 bg-gray-100 text-gray-600 rounded-md">Milik Anda</span>
                    )}
                    <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 border border-slate-200">
                      Notice: {req.notice_days} Hari
                    </span>
                    {req.pj_status === 'pending' && req.status === 'pending' && (
                      <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-amber-50 text-amber-700 border border-amber-200">Menunggu PJ</span>
                    )}
                    {req.pj_status === 'approved' && req.status === 'pending' && (
                      <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-blue-50 text-blue-700 border border-blue-200">Disetujui PJ Bagian</span>
                    )}
                    {req.status === 'approved' && (
                      <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">Disetujui HRD (Final)</span>
                    )}
                    {req.status === 'rejected' && (
                      <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-rose-50 text-rose-700 border border-rose-200">Ditolak</span>
                    )}
                  </div>
                  <p className="text-[11px] text-gray-500 mb-1.5">NIK: {req.employee?.nik_ktp} · Jabatan: {req.posisi}</p>
                  
                  <div className="text-[11px] text-gray-700 space-y-1">
                    <div>Tanggal Efektif Berhenti: <strong className="text-rose-600">{formatDate(req.effective_date)}</strong></div>
                    <div className="bg-gray-50/75 rounded-lg px-2.5 py-1.5 text-[11px] text-gray-650 mt-1">
                      <p className="italic">"{req.reason}"</p>
                    </div>
                  </div>

                  <div className="flex flex-wrap gap-2 mt-2">
                    {req.attachment_url && (
                      <a href={req.attachment_url} target="_blank" rel="noopener noreferrer"
                        className="inline-flex items-center gap-1.5 text-[11.5px] font-bold text-rose-600 hover:text-rose-700 bg-rose-50 px-3 py-1.5 rounded-xl border border-rose-100 transition-all">
                        <FileText size={12} /> Buka Dokumen Resign <ExternalLink size={10} />
                      </a>
                    )}
                  </div>

                  {req.pj_note && (
                    <div className="mt-2 rounded-lg px-2.5 py-1 border bg-slate-50 text-[10px] text-gray-600">
                      Catatan PJ: <span className="font-semibold">{req.pj_note}</span>
                    </div>
                  )}

                  {req.admin_note && (
                    <div className="mt-2 rounded-lg px-2.5 py-1 border bg-slate-50 text-[10px] text-gray-600">
                      Catatan Admin/HRD: <span className="font-semibold">{req.admin_note}</span>
                    </div>
                  )}
                </div>

                {req.pj_status === 'pending' && req.status === 'pending' && (
                  <div className="flex flex-col gap-1.5 flex-shrink-0">
                    <button 
                      onClick={() => setConfirmModal({ id: req.id, action: 'approve', name: req.employee?.user?.name || 'Karyawan' })}
                      disabled={isOwnRequest}
                      className={`flex items-center justify-center gap-1 px-3 py-1.5 bg-[#16A34A] hover:bg-[#0d9240] text-white rounded-lg text-[11px] font-semibold transition-all ${isOwnRequest ? 'opacity-50 cursor-not-allowed' : ''}`}>
                      <CheckCircle2 size={11} /> Setuju
                    </button>
                    <button 
                      onClick={() => setConfirmModal({ id: req.id, action: 'reject', name: req.employee?.user?.name || 'Karyawan' })}
                      disabled={isOwnRequest}
                      className={`flex items-center justify-center gap-1 px-3 py-1.5 bg-red-55 border border-red-100 text-red-650 hover:bg-red-100 rounded-lg text-[11px] font-semibold transition-all ${isOwnRequest ? 'opacity-50 cursor-not-allowed' : ''}`}>
                      <XCircle size={11} /> Tolak
                    </button>
                  </div>
                )}
              </div>
            </div>
          );
        })}
      </div>

      {/* Confirm modal */}
      {confirmModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center px-4">
          <div className="absolute inset-0 bg-black/40 backdrop-blur-xs" onClick={() => { setConfirmModal(null); setPjNote(''); }} />
          <div className="relative bg-white rounded-xl p-5 shadow-xl w-full max-w-xs">
            <h3 className="text-[13px] font-bold text-gray-900 mb-1">
              {confirmModal.action === 'approve' ? 'Setujui Pengunduran Diri?' : 'Tolak Pengunduran Diri?'}
            </h3>
            <p className="text-[11px] text-gray-500 mb-3">
              Permohonan resign dari <strong>{confirmModal.name}</strong> akan diproses.
            </p>
            <div className="mb-3">
              <label className="block text-[10px] font-semibold text-gray-500 mb-1">Catatan PJ (Wajib untuk penolakan)</label>
              <textarea value={pjNote} onChange={e => setPjNote(e.target.value)} rows={2}
                placeholder="Masukkan catatan persetujuan/penolakan..."
                required={confirmModal.action === 'reject'}
                className="w-full px-2.5 py-2 border border-gray-200 rounded-lg text-[11px] bg-gray-50 focus:outline-none focus:border-[#16A34A] transition-all resize-none" />
            </div>
            <div className="flex gap-2">
              <button onClick={() => { setConfirmModal(null); setPjNote(''); }}
                className="flex-1 py-2 border border-gray-200 rounded-lg text-[11px] font-semibold text-gray-600 hover:bg-gray-50">
                Batal
              </button>
              <button onClick={() => handleAction(confirmModal.id, confirmModal.action, pjNote)}
                className={`flex-1 py-2 rounded-lg text-[11px] font-bold text-white ${confirmModal.action === 'approve' ? 'bg-[#16A34A] hover:bg-[#0d9240]' : 'bg-red-500 hover:bg-red-600'}`}>
                {confirmModal.action === 'approve' ? 'Setuju' : 'Tolak'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
