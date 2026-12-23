import { useState, useEffect, useMemo, useCallback } from 'react';
import {
  AlertTriangle,
  Calendar,
  Clock,
  AlertOctagon,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Download,
  FileText,
  History,
  Plus,
  RefreshCw,
  RotateCcw,
  Search,
  ShieldCheck,
  Users,
  X,
  XCircle,
} from 'lucide-react';
import { quotaSummary, quotaLabels, type QuotaStatus } from '../../../utils/leaveQuotaStatus';
import * as XLSX from 'xlsx';
import {
  DepartmentModel,
  leaveApi,
  LeaveQuota,
  LeaveQuotaMeta,
} from '../../../services/api';

interface LeaveQuotaMonitorPanelProps {
  departments: DepartmentModel[];
  onViewRequestsForEmployee: (searchText: string) => void;
  onAddLeaveForEmployee: (employeeId: number) => void;
  refreshSignal?: number;
}

type RoleFilter = 'all' | 'employee' | 'pj_bagian';
type QuotaStatusFilter = 'all' | QuotaStatus;
type SortKey = 'remaining_asc' | 'used_desc' | 'name_asc' | 'department_asc';

const ITEMS_PER_PAGE = 25;

const badgeStyles = {
  available: { badge: 'bg-green-50 text-green-700 border-green-200', bar: 'bg-green-600' },
  low: { badge: 'bg-amber-50 text-amber-800 border-amber-200', bar: 'bg-amber-500' },
  waiting: { badge: 'bg-indigo-50 text-indigo-700 border-indigo-200', bar: 'bg-indigo-500' },
  empty: { badge: 'bg-red-50 text-red-700 border-red-200', bar: 'bg-red-500' },
  over: { badge: 'bg-rose-100 text-rose-900 border-rose-300', bar: 'bg-rose-800' },
} satisfies Record<QuotaStatus, { badge: string; bar: string }>;

function getInitials(name: string): string {
  const words = name.trim().split(/\s+/).filter(Boolean);
  if (words.length === 0) return '?';
  if (words.length === 1) return words[0].charAt(0).toUpperCase();
  return (words[0].charAt(0) + words[1].charAt(0)).toUpperCase();
}

export function LeaveQuotaMonitorPanel({
  departments,
  onViewRequestsForEmployee,
  onAddLeaveForEmployee,
  refreshSignal = 0,
}: LeaveQuotaMonitorPanelProps) {
  const [items, setItems] = useState<LeaveQuota[]>([]);
  const [meta, setMeta] = useState<LeaveQuotaMeta | null>(null);
  const [loading, setLoading] = useState(true);
  const [errorMsg, setErrorMsg] = useState('');
  const [failedImages, setFailedImages] = useState<Record<number, boolean>>({});

  // Filter & Sorting State
  const [roleFilter, setRoleFilter] = useState<RoleFilter>('all');
  const [statusFilter, setStatusFilter] = useState<QuotaStatusFilter>('all');
  const [deptFilter, setDeptFilter] = useState<string>('');
  const [searchQuery, setSearchQuery] = useState<string>('');
  const [sortBy, setSortBy] = useState<SortKey>('remaining_asc');
  const [page, setPage] = useState<number>(1);

  const loadQuotas = useCallback(async () => {
    setLoading(true);
    setErrorMsg('');
    try {
      const res = await leaveApi.quota();
      if (res.success) {
        setItems(Array.isArray(res.data) ? res.data : []);
        setMeta(res.meta ?? null);
      } else {
        setErrorMsg('Gagal memuat data kuota cuti.');
      }
    } catch (err: any) {
      setErrorMsg(err?.message ?? 'Terjadi kesalahan saat mengambil kuota cuti.');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    loadQuotas();
  }, [loadQuotas, refreshSignal]);

  // Reset pagination whenever filters change
  useEffect(() => {
    setPage(1);
  }, [roleFilter, statusFilter, deptFilter, searchQuery, sortBy]);

  // Scope items by department + search + role BEFORE counting status cards
  const scopedForStatusCards = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    return items.filter((item) => {
      if (roleFilter === 'pj_bagian' && !item.is_pj) return false;
      if (roleFilter === 'employee' && item.is_pj) return false;

      if (deptFilter) {
        const targetDeptId = Number(deptFilter);
        const matchesOwnDept = item.department_id === targetDeptId;
        const matchesPjDept = Boolean(
          item.pj_departments?.some((d) => d.id === targetDeptId),
        );
        if (!matchesOwnDept && !matchesPjDept) return false;
      }

      if (q) {
        const name = (item.employee_name ?? '').toLowerCase();
        const nik = (item.nik_ktp ?? '').toLowerCase();
        const nip = (item.nip ?? '').toLowerCase();
        const dept = (item.department ?? '').toLowerCase();
        const pos = (item.position ?? '').toLowerCase();
        const pjNames = (item.pj_departments ?? [])
          .map((d) => d.name.toLowerCase())
          .join(' ');
        if (
          !name.includes(q) &&
          !nik.includes(q) &&
          !nip.includes(q) &&
          !dept.includes(q) &&
          !pos.includes(q) &&
          !pjNames.includes(q)
        ) {
          return false;
        }
      }

      return true;
    });
  }, [items, roleFilter, deptFilter, searchQuery]);

  // Role counts (ignoring roleFilter so tabs show accurate totals for active dept/search)
  const roleCounts = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    const base = items.filter((item) => {
      if (deptFilter) {
        const targetDeptId = Number(deptFilter);
        const matchesOwn = item.department_id === targetDeptId;
        const matchesPj = Boolean(
          item.pj_departments?.some((d) => d.id === targetDeptId),
        );
        if (!matchesOwn && !matchesPj) return false;
      }
      if (q) {
        const hay = [
          item.employee_name,
          item.nik_ktp,
          item.nip,
          item.department,
          item.position,
          ...(item.pj_departments ?? []).map((d) => d.name),
        ]
          .filter(Boolean)
          .join(' ')
          .toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    const pj = base.filter((i) => i.is_pj).length;
    return {
      all: base.length,
      employee: base.length - pj,
      pj_bagian: pj,
    };
  }, [items, deptFilter, searchQuery]);

  const statusCounts = useMemo(() => {
    const counts: Record<QuotaStatus, number> = { available: 0, low: 0, waiting: 0, empty: 0, over: 0 };
    for (const item of scopedForStatusCards) counts[quotaSummary(item).status]++;
    return { all: scopedForStatusCards.length, ...counts };
  }, [scopedForStatusCards]);

  const filteredAndSorted = useMemo(() => {
    const list =
      statusFilter === 'all'
        ? scopedForStatusCards
        : scopedForStatusCards.filter(
            (i) => quotaSummary(i).status === statusFilter,
          );

    return [...list].sort((a, b) => {
      if (sortBy === 'remaining_asc') {
        if (a.remaining !== b.remaining) return a.remaining - b.remaining;
        if (b.used !== a.used) return b.used - a.used;
      } else if (sortBy === 'used_desc') {
        if (b.used !== a.used) return b.used - a.used;
        if (a.remaining !== b.remaining) return a.remaining - b.remaining;
      } else if (sortBy === 'department_asc') {
        const deptCmp = (a.department ?? '').localeCompare(
          b.department ?? '',
          'id',
        );
        if (deptCmp !== 0) return deptCmp;
        if (Boolean(b.is_pj) !== Boolean(a.is_pj)) {
          return b.is_pj ? 1 : -1;
        }
      }
      return (a.employee_name ?? '').localeCompare(
        b.employee_name ?? '',
        'id',
      );
    });
  }, [scopedForStatusCards, statusFilter, sortBy]);

  const totalPages = Math.max(
    1,
    Math.ceil(filteredAndSorted.length / ITEMS_PER_PAGE),
  );
  const safePage = Math.min(page, totalPages);
  const pageItems = filteredAndSorted.slice(
    (safePage - 1) * ITEMS_PER_PAGE,
    safePage * ITEMS_PER_PAGE,
  );

  const sortedDepartments = useMemo(() => {
    return [...departments].sort((a, b) => a.name.localeCompare(b.name, 'id'));
  }, [departments]);

  const hasActiveFilter =
    roleFilter !== 'all' ||
    statusFilter !== 'all' ||
    deptFilter !== '' ||
    searchQuery.trim() !== '';

  const resetAllFilters = () => {
    setRoleFilter('all');
    setStatusFilter('all');
    setDeptFilter('');
    setSearchQuery('');
    setSortBy('remaining_asc');
    setPage(1);
  };

  const handleExportExcel = () => {
    if (filteredAndSorted.length === 0) return;

    const rows = filteredAndSorted.map((item, idx) => {
      const { actual, pendingExcess, label } = quotaSummary(item);
      return {
        No: idx + 1,
        Nama: item.employee_name ?? '-',
        'NIK KTP': item.nik_ktp ?? '-',
        Peran: item.is_pj ? 'PJ Bagian' : 'Pegawai',
        'Unit Kerja': item.department ?? '-',
        'Unit Diawasi (PJ)': item.is_pj
          ? (item.pj_departments ?? []).map((d) => d.name).join(', ') || '-'
          : '-',
        Jabatan: item.position ?? '-',
        'Kuota Tahunan (Hari)': item.quota,
        'Terpakai / Disetujui (Hari)': item.used,
        'Menunggu Persetujuan (Hari)': item.pending,
        'Sisa Aktual (Hari)': actual,
        'Bisa Diajukan (Hari)': item.remaining,
        'Pengajuan Melebihi Sisa (Hari)': pendingExcess,
        'Status Kuota': label,
        'Izin Sakit (Hari)': item.sakit_days ?? 0,
        'Cuti Khusus (Hari)': item.cuti_khusus_days ?? 0,
        Periode: item.period_label,
      };
    });

    const worksheet = XLSX.utils.json_to_sheet(rows);
    worksheet['!cols'] = [
      { wch: 5 },
      { wch: 28 },
      { wch: 19 },
      { wch: 12 },
      { wch: 24 },
      { wch: 26 },
      { wch: 20 },
      { wch: 23 },
      { wch: 29 },
      { wch: 31 },
      { wch: 22 },
      { wch: 24 },
      { wch: 35 },
      { wch: 20 },
      { wch: 20 },
      { wch: 22 },
      { wch: 36 },
    ];
    const workbook = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(workbook, worksheet, 'Pantau Kuota Cuti');
    const dateTag = new Date().toISOString().slice(0, 10);
    XLSX.writeFile(workbook, `pantau-kuota-cuti-${dateTag}.xlsx`);
  };

  return (
    <div className="space-y-4">
      {/* Info Periode & Tombol Aksi */}
      <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-start gap-2.5">
          <div className="w-8 h-8 rounded-xl bg-green-50 text-[#16A34A] flex items-center justify-center flex-shrink-0 mt-0.5">
            <Calendar size={15} />
          </div>
          <div>
            <div className="flex flex-wrap items-center gap-2">
              <p className="text-[13px] font-bold text-gray-900">
                Periode Kuota Berjalan
              </p>
              {meta?.period_label && (
                <span className="px-2.5 py-0.5 rounded-full bg-green-50 text-[#15803D] border border-green-200 text-[11px] font-semibold">
                  {meta.period_label}
                </span>
              )}
              {meta?.default_quota !== undefined && (
                <span className="px-2 py-0.5 rounded-full bg-gray-100 text-gray-600 text-[10.5px] font-semibold">
                  Standar {meta.default_quota} hari/tahun
                </span>
              )}
            </div>
            <p className="text-[11px] text-gray-500 mt-0.5">
              Kuota tahunan otomatis terhitung dari pengajuan{' '}
              <span className="font-semibold text-gray-700">Cuti & Izin</span>{' '}
              pada periode berjalan. Izin Sakit & Cuti Khusus tidak memotong
              kuota. Sisa aktual hanya memperhitungkan yang disetujui.
              Pengajuan yang menunggu ACC mengurangi jumlah hari yang bisa diajukan.
            </p>
          </div>
        </div>

        <div className="flex items-center gap-2">
          <button
            type="button"
            onClick={loadQuotas}
            disabled={loading}
            className="flex items-center gap-1.5 px-3 py-2 rounded-xl border border-gray-200 bg-white hover:bg-gray-50 text-[11.5px] font-semibold text-gray-700 transition-colors cursor-pointer disabled:opacity-50"
          >
            <RefreshCw size={13} className={loading ? 'animate-spin' : ''} />
            Muat Ulang
          </button>
          <button
            type="button"
            onClick={handleExportExcel}
            disabled={loading || filteredAndSorted.length === 0}
            className="flex items-center gap-1.5 px-3 py-2 rounded-xl bg-[#16A34A] hover:bg-[#0d9240] text-white text-[11.5px] font-semibold transition-colors shadow-xs cursor-pointer disabled:opacity-40"
          >
            <Download size={13} />
            Unduh Excel
          </button>
        </div>
      </div>

      {/* Ringkasan dan filter status */}
      <div className="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
        {[
          {
            key: 'all' as QuotaStatusFilter,
            label: 'Total Pegawai & PJ',
            sub: `${roleCounts.employee} Pegawai · ${roleCounts.pj_bagian} PJ`,
            value: statusCounts.all,
            color: '#2563EB',
            bg: '#EFF6FF',
            icon: Users,
          },
          {
            key: 'available' as QuotaStatusFilter,
            label: quotaLabels.available,
            sub: 'Bisa diajukan ≥ 4 hari',
            value: statusCounts.available,
            color: '#16A34A',
            bg: '#DCFCE7',
            icon: CheckCircle2,
          },
          {
            key: 'low' as QuotaStatusFilter,
            label: quotaLabels.low,
            sub: 'Bisa diajukan 1–3 hari',
            value: statusCounts.low,
            color: '#D97706',
            bg: '#FEF3C7',
            icon: AlertTriangle,
          },
          {
            key: 'waiting' as QuotaStatusFilter,
            label: quotaLabels.waiting,
            sub: 'Seluruh sisa sedang diajukan',
            value: statusCounts.waiting,
            color: '#4F46E5',
            bg: '#EEF2FF',
            icon: Clock,
          },
          {
            key: 'empty' as QuotaStatusFilter,
            label: quotaLabels.empty,
            sub: 'Sisa aktual 0 hari',
            value: statusCounts.empty,
            color: '#DC2626',
            bg: '#FEE2E2',
            icon: XCircle,
          },
          {
            key: 'over' as QuotaStatusFilter,
            label: quotaLabels.over,
            sub: 'Disetujui melebihi hak cuti',
            value: statusCounts.over,
            color: '#9F1239',
            bg: '#FFE4E6',
            icon: AlertOctagon,
          },
        ].map((card) => {
          const isActive = statusFilter === card.key;
          return (
            <button
              key={card.key}
              aria-pressed={isActive}
              type="button"
              onClick={() =>
                setStatusFilter((prev) =>
                  prev === card.key && card.key !== 'all' ? 'all' : card.key,
                )
              }
              className={`bg-white rounded-2xl border p-4 text-left cursor-pointer transition-all hover:shadow-md ${
                isActive ? 'border-2 shadow-md' : 'border-gray-100 shadow-sm'
              }`}
              style={{
                borderLeft: `4px solid ${card.color}`,
                borderColor: isActive ? card.color : undefined,
              }}
            >
              <div className="flex items-center justify-between">
                <p className="text-[22px] font-bold text-gray-900">
                  {card.value}
                </p>
                <div
                  className="w-7 h-7 rounded-lg flex items-center justify-center"
                  style={{ background: card.bg }}
                >
                  <card.icon size={14} style={{ color: card.color }} />
                </div>
              </div>
              <p className="text-[11px] font-semibold text-gray-700 mt-1.5">
                {card.label}
              </p>
              <p className="text-[10px] text-gray-400 mt-0.5">{card.sub}</p>
            </button>
          );
        })}
      </div>

      {/* Toolbar Filter Sederhana */}
      <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-3">
          {/* Segmen Peran: Semua / Pegawai / PJ Bagian */}
          <div className="inline-flex bg-gray-100 p-1 rounded-xl">
            {(
              [
                { id: 'all', label: 'Semua', count: roleCounts.all },
                { id: 'employee', label: 'Pegawai', count: roleCounts.employee },
                {
                  id: 'pj_bagian',
                  label: 'PJ Bagian',
                  count: roleCounts.pj_bagian,
                },
              ] as const
            ).map((r) => (
              <button
                key={r.id}
                type="button"
                onClick={() => setRoleFilter(r.id)}
                className={`px-3 py-1.5 rounded-lg text-[11.5px] font-semibold transition-all cursor-pointer flex items-center gap-1.5 ${
                  roleFilter === r.id
                    ? 'bg-white text-[#16A34A] shadow-xs'
                    : 'text-gray-600 hover:text-gray-900'
                }`}
              >
                <span>{r.label}</span>
                <span
                  className={`px-1.5 py-0.2 rounded-full text-[10px] ${
                    roleFilter === r.id
                      ? 'bg-green-50 text-[#16A34A]'
                      : 'bg-gray-200/70 text-gray-600'
                  }`}
                >
                  {r.count}
                </span>
              </button>
            ))}
          </div>

          {hasActiveFilter && (
            <button
              type="button"
              onClick={resetAllFilters}
              className="flex items-center gap-1 px-2.5 py-1.5 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 text-[11px] font-semibold transition-colors cursor-pointer"
            >
              <RotateCcw size={11} />
              Reset Filter
            </button>
          )}
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
          {/* Unit Kerja */}
          <select
            value={deptFilter}
            onChange={(e) => setDeptFilter(e.target.value)}
            className="w-full px-3 py-2 border border-gray-200 rounded-xl text-[12px] font-semibold text-gray-700 bg-gray-50 focus:bg-white focus:outline-none focus:border-[#16A34A] cursor-pointer"
          >
            <option value="">Semua Unit Bagian</option>
            {sortedDepartments.map((d) => (
              <option key={d.id} value={String(d.id)}>
                {d.name}
              </option>
            ))}
          </select>

          {/* Urutkan */}
          <select
            value={sortBy}
            onChange={(e) => setSortBy(e.target.value as SortKey)}
            className="w-full px-3 py-2 border border-gray-200 rounded-xl text-[12px] font-semibold text-gray-700 bg-gray-50 focus:bg-white focus:outline-none focus:border-[#16A34A] cursor-pointer"
          >
            <option value="remaining_asc">Urutkan: Bisa Diajukan Paling Sedikit</option>
            <option value="used_desc">Urutkan: Terpakai Terbanyak</option>
            <option value="name_asc">Urutkan: Nama (A–Z)</option>
            <option value="department_asc">Urutkan: Unit Bagian (A–Z)</option>
          </select>

          {/* Search */}
          <div className="relative">
            <Search
              size={14}
              className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"
            />
            <input
              type="text"
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder="Cari nama, NIK, atau unit..."
              className="w-full pl-9 pr-8 py-2 border border-gray-200 rounded-xl text-[12px] bg-gray-50 focus:bg-white focus:outline-none focus:border-[#16A34A] font-medium"
            />
            {searchQuery && (
              <button
                type="button"
                onClick={() => setSearchQuery('')}
                className="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 cursor-pointer"
                aria-label="Hapus pencarian kuota"
              >
                <X size={13} />
              </button>
            )}
          </div>
        </div>
      </div>

      {/* Tabel Data Kuota Cuti */}
      <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
        {errorMsg ? (
          <div className="p-8 text-center space-y-2.5">
            <AlertTriangle size={26} className="text-red-500 mx-auto" />
            <p className="text-[12.5px] font-semibold text-red-700">
              {errorMsg}
            </p>
            <button
              type="button"
              onClick={loadQuotas}
              className="px-4 py-1.5 rounded-xl bg-red-50 hover:bg-red-100 text-red-700 text-[11.5px] font-semibold transition-colors cursor-pointer"
            >
              Coba Muat Ulang
            </button>
          </div>
        ) : loading ? (
          <div className="p-5 space-y-2.5 animate-pulse">
            {[1, 2, 3, 4, 5].map((i) => (
              <div key={i} className="h-14 bg-gray-100 rounded-xl" />
            ))}
          </div>
        ) : pageItems.length === 0 ? (
          <div className="p-10 text-center space-y-2">
            <FileText size={28} className="text-gray-200 mx-auto" />
            <p className="text-[13px] font-semibold text-gray-500">
              Tidak ada data pegawai atau PJ yang cocok dengan filter ini.
            </p>
            {hasActiveFilter && (
              <button
                type="button"
                onClick={resetAllFilters}
                className="text-[11.5px] font-semibold text-[#16A34A] hover:underline cursor-pointer"
              >
                Tampilkan Semua Akun
              </button>
            )}
          </div>
        ) : (
          <>
            <div className="overflow-x-auto">
              <table className="w-full text-left border-collapse">
                <thead>
                  <tr className="border-b border-gray-100 bg-gray-50/70 text-[10.5px] font-bold text-gray-500 uppercase tracking-wider">
                    <th className="py-3 px-4">Pegawai / PJ Bagian</th>
                    <th className="py-3 px-4">Unit Bagian & Jabatan</th>
                    <th className="py-3 px-4 min-w-[210px]">Pemakaian Kuota</th>
                    <th className="py-3 px-4 min-w-[155px]">Sisa & Status</th>
                    <th className="py-3 px-4 text-right">Aksi</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-50 text-[12px]">
                  {pageItems.map((item) => {
                    const { status, actual, pendingExcess, label } = quotaSummary(item);
                    const quota = Math.max(0, item.quota);
                    const usedPct =
                      quota > 0
                        ? Math.min(100, Math.round((item.used / quota) * 100))
                        : 100;
                    const pendingPct =
                      quota > 0
                        ? Math.min(
                            100 - usedPct,
                            Math.round((item.pending / quota) * 100),
                          )
                        : 0;
                    const hasPhoto =
                      Boolean(item.profile_picture) &&
                      !failedImages[item.employee_id];
                    const name = item.employee_name ?? '-';

                    const badgeStyle = badgeStyles[status];

                    return (
                      <tr
                        key={item.employee_id}
                        className="hover:bg-gray-50/70 transition-colors"
                      >
                        {/* Pegawai / PJ */}
                        <td className="py-3 px-4">
                          <div className="flex items-start gap-2.5">
                            <div
                              className={`w-9 h-9 rounded-xl flex items-center justify-center flex-shrink-0 overflow-hidden border ${
                                item.is_pj
                                  ? 'bg-indigo-50 border-indigo-200 text-indigo-700'
                                  : 'bg-green-50 border-green-100 text-[#16A34A]'
                              }`}
                            >
                              {hasPhoto ? (
                                <img
                                  src={item.profile_picture!}
                                  alt={name}
                                  className="w-full h-full object-cover"
                                  onError={() =>
                                    setFailedImages((prev) => ({
                                      ...prev,
                                      [item.employee_id]: true,
                                    }))
                                  }
                                />
                              ) : (
                                <span className="text-[11px] font-bold">
                                  {getInitials(name)}
                                </span>
                              )}
                            </div>

                            <div className="min-w-0">
                              <div className="flex flex-wrap items-center gap-1.5">
                                <span className="font-bold text-gray-900">
                                  {name}
                                </span>
                                {item.is_pj ? (
                                  <span className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-md bg-indigo-50 text-indigo-700 border border-indigo-200 text-[9.5px] font-bold">
                                    <ShieldCheck size={10} />
                                    PJ Bagian
                                  </span>
                                ) : (
                                  <span className="px-1.5 py-0.5 rounded-md bg-gray-100 text-gray-600 text-[9.5px] font-semibold">
                                    Pegawai
                                  </span>
                                )}
                              </div>

                              <p className="text-[10.5px] font-mono text-gray-400 mt-0.5">
                                {item.nik_ktp || '-'}
                              </p>

                              {item.is_pj &&
                                item.pj_departments &&
                                item.pj_departments.length > 0 && (
                                  <p className="text-[10px] font-semibold text-indigo-600 mt-0.5">
                                    Memimpin:{' '}
                                    {item.pj_departments
                                      .map((d) => d.name)
                                      .join(', ')}
                                  </p>
                                )}
                            </div>
                          </div>
                        </td>

                        {/* Unit Bagian & Jabatan */}
                        <td className="py-3 px-4">
                          <p className="font-semibold text-gray-800">
                            {item.department || '-'}
                          </p>
                          {item.position && (
                            <p className="text-[10.5px] text-gray-500 mt-0.5">
                              {item.position}
                            </p>
                          )}
                        </td>

                        {/* Progress Bar Pemakaian Kuota */}
                        <td className="py-3 px-4">
                          <div className="space-y-1.5">
                            <div className="flex items-center justify-between text-[11px]">
                              <span className="font-semibold text-gray-700">
                                Disetujui {item.used} / {item.quota} hari
                              </span>
                              {item.is_custom_quota && (
                                <span className="px-1.5 py-0.2 rounded bg-purple-50 text-purple-700 border border-purple-200 text-[9.5px] font-semibold">
                                  Kuota Kustom
                                </span>
                              )}
                            </div>

                            <div className="h-2 w-full rounded-full bg-gray-100 overflow-hidden flex">
                              {usedPct > 0 && (
                                <div
                                  className={`h-full transition-all ${badgeStyle.bar}`}
                                  style={{ width: `${usedPct}%` }}
                                />
                              )}
                              {pendingPct > 0 && (
                                <div
                                  className="h-full bg-amber-300 transition-all"
                                  style={{ width: `${pendingPct}%` }}
                                  title={`${item.pending} hari menunggu ACC`}
                                />
                              )}
                            </div>

                            <div className="flex flex-wrap items-center gap-2 text-[10px] text-gray-500">
                              {item.pending > 0 && (
                                <span className="font-semibold text-amber-700">
                                  Menunggu ACC {item.pending} hari
                                </span>
                              )}
                              {pendingExcess > 0 && (
                                <span className="font-semibold text-rose-800">
                                  Pengajuan melebihi sisa {pendingExcess} hari
                                </span>
                              )}
                              {(item.sakit_days ?? 0) > 0 && (
                                <span>Sakit: {item.sakit_days} hr</span>
                              )}
                              {(item.cuti_khusus_days ?? 0) > 0 && (
                                <span>
                                  Cuti Khusus: {item.cuti_khusus_days} hr
                                </span>
                              )}
                            </div>
                          </div>
                        </td>

                        {/* Sisa & Status */}
                        <td className="py-3 px-4">
                          <div className="flex flex-col items-start gap-1">
                            <span className={actual < 0 ? 'font-bold text-rose-800' : 'font-semibold text-gray-800'}>
                              Sisa aktual {actual} hari
                            </span>
                            <span className="text-[11px] text-gray-600">Bisa diajukan {item.remaining} hari</span>
                            <span className={`px-2 py-0.5 rounded-full text-[10px] font-bold border ${badgeStyle.badge}`}>
                              {label}
                            </span>
                          </div>
                        </td>

                        {/* Aksi Cepat */}
                        <td className="py-3 px-4 text-right">
                          <div className="inline-flex items-center gap-1.5">
                            <button
                              type="button"
                              onClick={() =>
                                onViewRequestsForEmployee(
                                  item.nik_ktp || item.employee_name || '',
                                )
                              }
                              className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-gray-200 bg-white hover:bg-gray-50 text-gray-700 text-[11px] font-semibold transition-colors cursor-pointer"
                              title="Lihat daftar pengajuan cuti pegawai ini"
                            >
                              <History size={12} />
                              Riwayat
                            </button>
                            <button
                              type="button"
                              onClick={() =>
                                onAddLeaveForEmployee(item.employee_id)
                              }
                              className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-green-50 hover:bg-green-100 text-[#15803D] border border-green-200 text-[11px] font-semibold transition-colors cursor-pointer"
                              title="Catat cuti/izin baru untuk pegawai ini"
                            >
                              <Plus size={12} />
                              Catat
                            </button>
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>

            {/* Pagination Footer */}
            <div className="px-4 py-3 border-t border-gray-100 flex flex-wrap items-center justify-between gap-3 text-[11.5px] text-gray-500">
              <span>
                Menampilkan{' '}
                <strong className="text-gray-800">
                  {(safePage - 1) * ITEMS_PER_PAGE + 1}–
                  {Math.min(
                    safePage * ITEMS_PER_PAGE,
                    filteredAndSorted.length,
                  )}
                </strong>{' '}
                dari{' '}
                <strong className="text-gray-800">
                  {filteredAndSorted.length}
                </strong>{' '}
                akun
              </span>

              {totalPages > 1 && (
                <div className="flex items-center gap-1.5">
                  <button
                    type="button"
                    disabled={safePage <= 1}
                    onClick={() => setPage((p) => Math.max(1, p - 1))}
                    className="p-1.5 rounded-lg border border-gray-200 bg-white hover:bg-gray-50 disabled:opacity-40 cursor-pointer"
                    aria-label="Halaman sebelumnya"
                  >
                    <ChevronLeft size={14} />
                  </button>
                  <span className="px-2.5 font-semibold text-gray-700">
                    Hal {safePage} / {totalPages}
                  </span>
                  <button
                    type="button"
                    disabled={safePage >= totalPages}
                    onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
                    className="p-1.5 rounded-lg border border-gray-200 bg-white hover:bg-gray-50 disabled:opacity-40 cursor-pointer"
                    aria-label="Halaman berikutnya"
                  >
                    <ChevronRight size={14} />
                  </button>
                </div>
              )}
            </div>
          </>
        )}
      </div>
    </div>
  );
}
