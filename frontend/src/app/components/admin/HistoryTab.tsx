import { useState, useEffect, useRef } from "react";
import {
  Search,
  Calendar,
  ChevronDown,
  ChevronUp,
  Eye,
  X,
  Filter,
  Clock,
  Users,
} from "lucide-react";
import {
  attendanceApi,
  departmentApi,
  AttendanceRecord,
  DepartmentModel,
  ScheduleAvailabilityItem,
  ScheduleAvailabilitySummary,
  AlphaSummary,
} from "../../../services/api";
import { MonthYearDeptFilter, INDO_MONTHS } from "../ui/MonthYearDeptFilter";
import { AttendanceLocationMap } from "../ui/AttendanceLocationMap";
import {
  AlphaLeaderboardPanel,
  getMonthDateBounds,
  getRollingDaysFromDate,
} from "../ui/AlphaLeaderboardPanel";

const statusConfig: Record<
  string,
  { label: string; color: string; bg: string }
> = {
  hadir: { label: "Hadir", color: "#16A34A", bg: "#DCFCE7" },
  telat: { label: "Terlambat", color: "#D97706", bg: "#FEF3C7" },
  alpha: { label: "Alpha", color: "#DC2626", bg: "#FEE2E2" },
  belum_hadir: { label: "Belum Hadir", color: "#6B7280", bg: "#F3F4F6" },
  izin: { label: "Izin", color: "#2563EB", bg: "#DBEAFE" },
  sakit: { label: "Sakit", color: "#EA580C", bg: "#FFF7ED" },
  cuti: { label: "Cuti", color: "#7C3AED", bg: "#F5F3FF" },
  cuti_khusus: { label: "Cuti Khusus", color: "#7C3AED", bg: "#F5F3FF" },
  tidak_lengkap: { label: "Tidak Lengkap", color: "#4B5563", bg: "#F3F4F6" },
};

/**
 * Komponen Tab Riwayat Admin (HistoryTab) — Sistem Absensi RSUCL
 *
 * Halaman khusus admin untuk meninjau rekaman data kehadiran historis seluruh karyawan RSUCL.
 * Dilengkapi filter pencarian berdasarkan nama/departemen/NIK KTP, filter kategori status absensi,
 * filter dropdown departemen, toggle harian/rentang tanggal fleksibel,
 * serta detail modal pratinjau selfie masuk/pulang.
 */
export function HistoryTab() {
  const getLocalDateString = () => {
    const tzoffset = new Date().getTimezoneOffset() * 60000;
    return new Date(Date.now() - tzoffset).toISOString().slice(0, 10);
  };
  const todayStr = getLocalDateString();

  // State daftar objek rekaman riwayat absensi yang ditarik dari API
  const [records, setRecords] = useState<AttendanceRecord[]>([]);
  const [loading, setLoading] = useState(false);
  const [summaryError, setSummaryError] = useState<string | null>(null);
  const loadSeqRef = useRef(0);
  const [selected, setSelected] = useState<AttendanceRecord | null>(null);

  // State untuk preview pas foto besar
  const [previewPhoto, setPreviewPhoto] = useState<{
    url: string;
    name: string;
  } | null>(null);

  // Filters State
  const [viewMode, setViewMode] = useState<"daily" | "monthly" | "range">("daily");
  const [date, setDate] = useState(todayStr);
  const [dateFrom, setDateFrom] = useState(() => {
    const now = new Date();
    return getMonthDateBounds(now.getFullYear(), now.getMonth() + 1).from;
  });
  const [dateTo, setDateTo] = useState(todayStr);

  const [searchVal, setSearchVal] = useState("");
  const [search, setSearch] = useState("");
  const [departmentId, setDepartmentId] = useState("");
  const [departments, setDepartments] = useState<DepartmentModel[]>([]);
  const [statusFilter, setStatusFilter] = useState<string[]>([]);

  const [filterMonth, setFilterMonth] = useState<number>(
    new Date().getMonth() + 1,
  );
  const [filterYear, setFilterYear] = useState<number>(
    new Date().getFullYear(),
  );

  // Pagination State
  const [page, setPage] = useState(1);
  const [totalPages, setTotalPages] = useState(1);
  const [totalRecords, setTotalRecords] = useState(0);

  // Summary counts
  const [summary, setSummary] = useState({
    semua: 0,
    hadir: 0,
    terlambat: 0,
    alpha: 0,
    belum_hadir: 0,
    cuti: 0,
    tidak_lengkap: 0,
  });
  const [scheduleSummary, setScheduleSummary] =
    useState<ScheduleAvailabilitySummary | null>(null);
  const [alphaSummary, setAlphaSummary] = useState<AlphaSummary | null>(null);
  const [selectedShift, setSelectedShift] =
    useState<ScheduleAvailabilityItem | null>(null);
  const [scheduleExpanded, setScheduleExpanded] = useState(false);
  const [scheduleShowAll, setScheduleShowAll] = useState(false);
  const [scheduleSearch, setScheduleSearch] = useState("");

  // Load departments on mount
  useEffect(() => {
    const fetchDepts = async () => {
      try {
        const res = await departmentApi.list();
        if (res.success) {
          setDepartments(res.data);
        }
      } catch (err) {
        console.error(err);
      }
    };
    fetchDepts();
  }, []);

  const applyMonthlyView = (monthNum: number, yearNum: number) => {
    const bounds = getMonthDateBounds(yearNum, monthNum);
    setFilterMonth(monthNum);
    setFilterYear(yearNum);
    setViewMode("monthly");
    setDateFrom(bounds.from);
    setDateTo(bounds.to);
  };

  // Debounce search value
  useEffect(() => {
    const handler = setTimeout(() => {
      setSearch(searchVal);
      setPage(1);
    }, 400);

    return () => {
      clearTimeout(handler);
    };
  }, [searchVal]);

  // Reset selected shift when date scope or department changes
  useEffect(() => {
    setSelectedShift(null);
    setScheduleSearch("");
  }, [viewMode, date, dateFrom, dateTo, departmentId]);

  // Reset page when other filters change
  useEffect(() => {
    setPage(1);
  }, [viewMode, date, dateFrom, dateTo, departmentId, statusFilter, selectedShift]);

  // Fetch data (dengan request sequence guard & Promise.allSettled agar data lama tidak tertinggal)
  const loadData = async () => {
    const seq = ++loadSeqRef.current;
    setLoading(true);
    setSummaryError(null);
    try {
      const baseParams = {
        search: search || undefined,
        department_id: departmentId || undefined,
      } as any;

      if (viewMode === "daily") {
        baseParams.date = date;
      } else {
        baseParams.date_from = dateFrom;
        baseParams.date_to = dateTo;
      }

      const historyParams = {
        ...baseParams,
        status: statusFilter.length > 0 ? statusFilter : undefined,
        page,
        per_page: 20,
        ...(selectedShift
          ? selectedShift.schedule_id !== null
            ? { schedule_id: selectedShift.schedule_id }
            : { shift_name: selectedShift.name }
          : {}),
      };

      const [summarySettled, recordsSettled] = await Promise.allSettled([
        attendanceApi.statusSummary(baseParams),
        attendanceApi.historyAdmin(historyParams),
      ]);

      if (seq !== loadSeqRef.current) return;

      if (summarySettled.status === "fulfilled" && summarySettled.value.success) {
        const d = summarySettled.value.data;
        const computedSemua =
          d.semua ??
          d.hadir +
            d.terlambat +
            d.alpha +
            (d.belum_hadir ?? 0) +
            d.cuti +
            d.tidak_lengkap;
        setSummary({
          semua: computedSemua,
          hadir: d.hadir,
          terlambat: d.terlambat,
          alpha: d.alpha,
          belum_hadir: d.belum_hadir ?? 0,
          cuti: d.cuti,
          tidak_lengkap: d.tidak_lengkap,
        });
        setScheduleSummary(d.schedule_summary ?? null);
        setAlphaSummary(d.alpha_summary ?? null);
      } else {
        setAlphaSummary(null);
        setSummaryError(
          "Gagal memuat ringkasan & peringkat alpha untuk periode ini. Klik Coba Lagi.",
        );
      }

      if (recordsSettled.status === "fulfilled" && recordsSettled.value.success) {
        setRecords(recordsSettled.value.data);
        if (recordsSettled.value.meta) {
          setTotalPages(recordsSettled.value.meta.last_page);
          setTotalRecords(recordsSettled.value.meta.total);
        }
      }
    } catch (err) {
      if (seq === loadSeqRef.current) {
        console.error(err);
        setAlphaSummary(null);
        setSummaryError("Terjadi gangguan saat memuat data riwayat absensi.");
      }
    } finally {
      if (seq === loadSeqRef.current) {
        setLoading(false);
      }
    }
  };

  useEffect(() => {
    loadData();
  }, [
    viewMode,
    date,
    dateFrom,
    dateTo,
    search,
    departmentId,
    statusFilter,
    selectedShift,
    page,
  ]);

  const getDurationStr = (mins: number | null) => {
    if (!mins) return "--";
    const h = Math.floor(mins / 60);
    const m = mins % 60;
    return `${h}j ${m}m`;
  };

  const formatDate = (dateStr: string) => {
    if (!dateStr) return "";
    const d = new Date(dateStr);
    const months = [
      "Jan",
      "Feb",
      "Mar",
      "Apr",
      "Mei",
      "Jun",
      "Jul",
      "Agu",
      "Sep",
      "Okt",
      "Nov",
      "Des",
    ];
    return `${d.getDate()} ${months[d.getMonth()]} ${d.getFullYear()}`;
  };

  const formatDateRange = (
    startStr?: string,
    endStr?: string,
    daysCount?: number,
  ) => {
    if (!startStr || !endStr) return "";
    const start = new Date(startStr);
    const end = new Date(endStr);
    const months = [
      "Jan",
      "Feb",
      "Mar",
      "Apr",
      "Mei",
      "Jun",
      "Jul",
      "Agu",
      "Sep",
      "Okt",
      "Nov",
      "Des",
    ];
    return `${start.getDate()} ${months[start.getMonth()]} – ${end.getDate()} ${months[end.getMonth()]} ${end.getFullYear()} · ${daysCount || 0} hari`;
  };

  type SummaryCardKey =
    | "all"
    | "hadir"
    | "telat"
    | "tidak_lengkap"
    | "belum_hadir"
    | "alpha"
    | "cuti";

  const handleCardClick = (key: SummaryCardKey) => {
    if (key === "all") {
      setStatusFilter([]);
      return;
    }

    let nextFilter: string[] = [];
    switch (key) {
      case "hadir":
        nextFilter = ["hadir"];
        break;
      case "telat":
        nextFilter = ["telat"];
        break;
      case "tidak_lengkap":
        nextFilter = ["tidak_lengkap"];
        break;
      case "belum_hadir":
        nextFilter = ["belum_hadir"];
        break;
      case "alpha":
        nextFilter = ["alpha"];
        break;
      case "cuti":
        nextFilter = ["izin", "sakit", "cuti", "cuti_khusus"];
        break;
    }

    const isSame = JSON.stringify(statusFilter) === JSON.stringify(nextFilter);
    if (isSame) {
      setStatusFilter([]);
    } else {
      setStatusFilter(nextFilter);
    }
  };

  const isCardActive = (key: SummaryCardKey) => {
    if (key === "all") {
      return statusFilter.length === 0;
    }
    if (statusFilter.length === 0) return false;
    switch (key) {
      case "hadir":
        return statusFilter.includes("hadir") && statusFilter.length === 1;
      case "telat":
        return statusFilter.includes("telat") && statusFilter.length === 1;
      case "tidak_lengkap":
        return (
          statusFilter.includes("tidak_lengkap") && statusFilter.length === 1
        );
      case "belum_hadir":
        return (
          statusFilter.includes("belum_hadir") && statusFilter.length === 1
        );
      case "alpha":
        return statusFilter.includes("alpha") && statusFilter.length === 1;
      case "cuti":
        return (
          statusFilter.includes("cuti") &&
          statusFilter.includes("izin") &&
          statusFilter.length === 4
        );
      default:
        return false;
    }
  };

  return (
    <div className="max-w-6xl mx-auto space-y-5">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div>
          <h2 className="text-[16px] font-bold text-gray-900">
            Riwayat Absensi
          </h2>
          <p className="text-[12px] text-gray-400 mt-0.5">
            Rekap lengkap kehadiran seluruh karyawan
          </p>
        </div>
      </div>

      {/* ── Month, Year & Department Filter ──────────────────────── */}
      <MonthYearDeptFilter
        month={filterMonth}
        year={filterYear}
        deptId={departmentId}
        departments={departments}
        showAllMonthsOption={true}
        onMonthChange={(m) => applyMonthlyView(m, filterYear)}
        onYearChange={(y) => applyMonthlyView(filterMonth, y)}
        onDeptChange={setDepartmentId}
      />

      {/* Summary Cards */}
      <div className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-2.5">
        {(
          [
            {
              key: "all",
              label: "Total Terjadwal",
              sub: "Gabungan kec. tanpa jadwal",
              value: summary.semua,
              color: "#0F766E",
            },
            {
              key: "hadir",
              label: "Hadir Lengkap",
              sub: "Tepat waktu & pulang",
              value: summary.hadir,
              color: "#16A34A",
            },
            {
              key: "telat",
              label: "Terlambat",
              sub: "Telat & sdh pulang",
              value: summary.terlambat,
              color: "#D97706",
            },
            {
              key: "tidak_lengkap",
              label: "Tidak Lengkap",
              sub: "Masuk, blm pulang",
              value: summary.tidak_lengkap || 0,
              color: "#4B5563",
            },
            {
              key: "belum_hadir",
              label: "Belum Hadir",
              sub: "Terjadwal, blm masuk",
              value: summary.belum_hadir || 0,
              color: "#2563EB",
            },
            {
              key: "alpha",
              label: "Alpha",
              sub: "Lewat batas absen",
              value: summary.alpha,
              color: "#DC2626",
            },
            {
              key: "cuti",
              label: "Cuti/Izin/Sakit",
              sub: "Disetujui (termasuk libur)",
              value: summary.cuti,
              color: "#7C3AED",
            },
          ] as Array<{
            key: SummaryCardKey;
            label: string;
            sub: string;
            value: number;
            color: string;
          }>
        ).map((s) => {
          const active = isCardActive(s.key);
          return (
            <div
              key={s.key}
              onClick={() => handleCardClick(s.key)}
              className={`bg-white rounded-2xl border p-3.5 text-center cursor-pointer transition-all hover:shadow-md ${
                active
                  ? "border-[#16A34A] shadow-md ring-2 ring-[#16A34A]/10 scale-[1.02]"
                  : "border-gray-100 shadow-sm"
              }`}
              style={{ borderLeft: `4px solid ${s.color}` }}
            >
              <p className="text-[22px] font-bold text-black">{s.value}</p>
              <p className="text-[11px] font-medium text-gray-600 mt-0.5">
                {s.label}
              </p>
              <p className="text-[9.5px] text-gray-400 mt-0.5 leading-tight">
                {s.sub}
              </p>
            </div>
          );
        })}
      </div>

      {/* Jadwal Tersedia & Kapasitas Absensi (Bisa Diperkecil / Diperbesar) */}
      {scheduleSummary && (() => {
        const checkedInTotal =
          summary.hadir + summary.terlambat + (summary.tidak_lengkap || 0);
        const scheduledLeaveCount =
          scheduleSummary.cuti_terjadwal ??
          Math.max(0, scheduleSummary.terjadwal - scheduleSummary.bisa_absen);
        const offDayLeaveCount = Math.max(0, summary.cuti - scheduledLeaveCount);
        const searchTerm = scheduleSearch.trim().toLowerCase();
        const filteredSchedules = searchTerm
          ? scheduleSummary.schedules.filter((s) => {
              const timeStr =
                s.start_time && s.end_time
                  ? `${s.start_time.substring(0, 5)} ${s.end_time.substring(0, 5)}`
                  : "";
              return (
                s.name.toLowerCase().includes(searchTerm) ||
                timeStr.includes(searchTerm)
              );
            })
          : scheduleSummary.schedules;

        return (
          <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div className="flex items-start gap-2.5 min-w-0 flex-1">
                <div className="w-8 h-8 rounded-xl bg-green-50 text-[#16A34A] flex items-center justify-center flex-shrink-0 mt-0.5">
                  <Users size={15} />
                </div>
                <div className="min-w-0">
                  <div className="flex flex-wrap items-center gap-2">
                    <h3 className="text-[13px] font-bold text-gray-900">
                      {scheduleSummary.mode === "daily"
                        ? `Jadwal Tersedia (${formatDate(scheduleSummary.date || date)})`
                        : "Ringkasan Jadwal Shift (Rentang Tanggal)"}
                    </h3>
                    {selectedShift && (
                      <span className="px-2 py-0.5 rounded-full bg-green-50 text-[#15803D] border border-green-200 text-[10.5px] font-semibold">
                        Shift: {selectedShift.name}
                      </span>
                    )}
                  </div>
                  <p className="text-[11px] text-gray-500 mt-0.5">
                    {scheduleSummary.mode === "daily"
                      ? `${scheduleSummary.schedule_count} jadwal aktif · ${scheduleSummary.terjadwal} terjadwal (${scheduleSummary.bisa_absen} bisa absen${scheduledLeaveCount > 0 ? `, ${scheduledLeaveCount} cuti` : ""}) dari ${scheduleSummary.total_pegawai_aktif} pegawai aktif`
                      : `${scheduleSummary.schedule_count} jadwal shift aktif · ${scheduleSummary.terjadwal} pegawai memiliki riwayat absen/izin dari ${scheduleSummary.total_pegawai_aktif} pegawai aktif`}
                  </p>
                  {scheduleSummary.mode === "daily" && (
                    <p className="text-[10.5px] text-gray-400 mt-0.5">
                      Rincian {scheduleSummary.bisa_absen} bisa absen:{" "}
                      <span className="font-semibold text-gray-600">
                        {checkedInTotal} Sudah Masuk
                      </span>{" "}
                      ({summary.hadir} Hadir Lengkap + {summary.terlambat}{" "}
                      Terlambat + {summary.tidak_lengkap || 0} Tdk Lengkap) +{" "}
                      {summary.belum_hadir || 0} Belum Hadir + {summary.alpha}{" "}
                      Alpha
                      {offDayLeaveCount > 0 &&
                        ` · (+${offDayLeaveCount} cuti di hari libur/off)`}
                      {` · Total gabungan: ${summary.semua}`}
                    </p>
                  )}
                </div>
              </div>

              <div className="flex flex-wrap items-center gap-2 text-[11px] font-semibold">
                <span className="px-2.5 py-1 rounded-full bg-green-50 text-[#15803D] border border-green-100">
                  {scheduleSummary.schedule_count} Jadwal
                </span>
                <span className="px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-100">
                  {scheduleSummary.bisa_absen}{" "}
                  {scheduleSummary.mode === "daily" ? "Bisa Absen" : "Pegawai"}
                </span>
                {scheduleSummary.mode === "daily" &&
                  scheduleSummary.libur_atau_tanpa_jadwal > 0 && (
                    <span className="px-2.5 py-1 rounded-full bg-gray-50 text-gray-600 border border-gray-200">
                      {scheduleSummary.libur_atau_tanpa_jadwal} Libur / Tanpa
                      Jadwal
                    </span>
                  )}
                {selectedShift && (
                  <button
                    type="button"
                    onClick={() => setSelectedShift(null)}
                    className="px-2.5 py-1 rounded-full bg-amber-50 text-amber-700 border border-amber-200 hover:bg-amber-100 transition-colors cursor-pointer flex items-center gap-1"
                  >
                    <X size={11} /> Reset Filter Shift
                  </button>
                )}
                {scheduleSummary.schedules.length > 0 && (
                  <button
                    type="button"
                    onClick={() => setScheduleExpanded((prev) => !prev)}
                    aria-expanded={scheduleExpanded}
                    className="px-2.5 py-1 rounded-full bg-white text-gray-700 border border-gray-200 hover:bg-gray-50 hover:border-gray-300 transition-colors cursor-pointer flex items-center gap-1 shadow-xs"
                  >
                    {scheduleExpanded ? (
                      <>
                        <ChevronUp size={13} /> Perkecil
                      </>
                    ) : (
                      <>
                        <ChevronDown size={13} /> Perbesar (
                        {scheduleSummary.schedule_count})
                      </>
                    )}
                  </button>
                )}
              </div>
            </div>

            {scheduleExpanded && (
              <div className="space-y-2.5 pt-2 border-t border-gray-100">
                {scheduleSummary.schedules.length > 6 && (
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="relative flex-1 min-w-[200px] max-w-sm">
                      <Search
                        size={13}
                        className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"
                      />
                      <input
                        type="text"
                        value={scheduleSearch}
                        onChange={(e) => setScheduleSearch(e.target.value)}
                        placeholder="Cari nama shift atau jam (mis. Pagi, 08:00)..."
                        className="w-full pl-8 pr-7 py-1.5 text-[11.5px] bg-gray-50 border border-gray-200 rounded-xl focus:outline-none focus:bg-white focus:border-[#16A34A]"
                      />
                      {scheduleSearch && (
                        <button
                          type="button"
                          onClick={() => setScheduleSearch("")}
                          className="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 cursor-pointer"
                        >
                          <X size={12} />
                        </button>
                      )}
                    </div>

                    <div className="flex items-center gap-2 text-[11px] text-gray-500">
                      <span>
                        Menampilkan {filteredSchedules.length} dari{" "}
                        {scheduleSummary.schedules.length} jadwal
                      </span>
                      {filteredSchedules.length > 9 && (
                        <button
                          type="button"
                          onClick={() => setScheduleShowAll((prev) => !prev)}
                          className="px-2.5 py-1 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 font-semibold transition-colors cursor-pointer"
                        >
                          {scheduleShowAll ? "Mode Scroll" : "Tampilkan Semua"}
                        </button>
                      )}
                    </div>
                  </div>
                )}

                {filteredSchedules.length > 0 ? (
                  <div
                    className={`grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5 ${
                      !scheduleShowAll && filteredSchedules.length > 9
                        ? "max-h-[340px] overflow-y-auto pr-1"
                        : ""
                    }`}
                  >
                    {filteredSchedules.map((sched) => {
                      const isSelected = selectedShift?.key === sched.key;
                      const timeRange =
                        sched.start_time && sched.end_time
                          ? `${sched.start_time.substring(0, 5)} – ${sched.end_time.substring(0, 5)}`
                          : "Jam fleksibel";

                      return (
                        <button
                          key={sched.key}
                          type="button"
                          onClick={() =>
                            setSelectedShift(isSelected ? null : sched)
                          }
                          className={`text-left p-3 rounded-xl border transition-all cursor-pointer ${
                            isSelected
                              ? "bg-green-50 border-[#16A34A] ring-2 ring-[#16A34A]/15 shadow-xs"
                              : "bg-gray-50/70 border-gray-100 hover:bg-gray-100/70"
                          }`}
                        >
                          <div className="flex items-start justify-between gap-2">
                            <div className="min-w-0">
                              <p className="text-[12.5px] font-bold text-gray-900 truncate">
                                {sched.name}
                              </p>
                              <p className="text-[10.5px] text-gray-500 font-mono flex items-center gap-1 mt-0.5">
                                <Clock size={10} className="text-gray-400" />
                                {timeRange}
                                {sched.shift_type === "dinas_luar" && (
                                  <span className="ml-1 font-sans text-[9.5px] font-bold text-purple-700 bg-purple-100 px-1.5 py-0.2 rounded">
                                    Dinas Luar
                                  </span>
                                )}
                              </p>
                            </div>
                            <div className="text-right flex-shrink-0">
                              <span className="text-[14px] font-extrabold text-[#16A34A]">
                                {sched.scheduled_employees}
                              </span>
                              <span className="text-[10px] text-gray-500 block leading-none">
                                {scheduleSummary.mode === "daily"
                                  ? "orang"
                                  : "pegawai"}
                              </span>
                            </div>
                          </div>

                          {scheduleSummary.mode === "daily" && (
                            <div className="flex flex-wrap gap-1.5 mt-2 pt-2 border-t border-gray-200/60 text-[10px] font-semibold">
                              <span className="px-1.5 py-0.5 rounded bg-emerald-100/70 text-emerald-800">
                                Absen: {sched.checked_in}
                              </span>
                              {sched.belum_hadir > 0 && (
                                <span className="px-1.5 py-0.5 rounded bg-blue-100/80 text-blue-800">
                                  Belum: {sched.belum_hadir}
                                </span>
                              )}
                              {sched.cuti > 0 && (
                                <span className="px-1.5 py-0.5 rounded bg-purple-100/80 text-purple-800">
                                  Cuti/Izin: {sched.cuti}
                                </span>
                              )}
                              {sched.alpha > 0 && (
                                <span className="px-1.5 py-0.5 rounded bg-red-100/80 text-red-700">
                                  Alpha: {sched.alpha}
                                </span>
                              )}
                            </div>
                          )}
                        </button>
                      );
                    })}
                  </div>
                ) : (
                  <div className="text-center py-3 px-4 rounded-xl bg-gray-50 border border-dashed border-gray-200 text-[11.5px] text-gray-400">
                    {scheduleSearch
                      ? `Tidak ada jadwal shift yang cocok dengan "${scheduleSearch}".`
                      : "Tidak ada jadwal shift aktif yang ditugaskan untuk tanggal dan filter yang dipilih."}
                  </div>
                )}
              </div>
            )}
          </div>
        );
      })()}

      {/* Peringkat Alpha Terbanyak (Per Akun & Unit Bagian) */}
      <AlphaLeaderboardPanel
        alphaSummary={alphaSummary}
        loading={loading}
        errorMsg={summaryError}
        onRefresh={loadData}
        modeLabel={
          viewMode === "daily"
            ? `Harian · ${formatDate(date)}`
            : viewMode === "monthly"
              ? filterMonth === 0
                ? `Tahunan · ${filterYear}`
                : `Bulanan · ${INDO_MONTHS[filterMonth - 1]} ${filterYear}`
              : `Rentang · ${formatDate(dateFrom)} – ${formatDate(dateTo)}`
        }
        isDailyMode={viewMode === "daily"}
        onSwitchToMonthly={() => {
          const targetMonth =
            filterMonth > 0 ? filterMonth : new Date().getMonth() + 1;
          applyMonthlyView(targetMonth, filterYear);
        }}
        periodControls={{
          mode: viewMode,
          dateFrom,
          dateTo,
          month: filterMonth,
          year: filterYear,
          onSelectDaily: () => setViewMode("daily"),
          onSelectMonthly: (m, y) => applyMonthlyView(m, y),
          onSelectQuickDays: (days) => {
            setViewMode("range");
            setDateFrom(getRollingDaysFromDate(todayStr, days));
            setDateTo(todayStr);
          },
          onSelectRange: (from, to) => {
            setViewMode("range");
            setDateFrom(from);
            setDateTo(to);
          },
        }}
        activeDepartmentId={departmentId}
        activeDepartmentLabel={
          departments.find((d) => String(d.id) === String(departmentId))?.name
        }
        activeSearch={search}
        onSelectEmployee={(emp) => {
          const nextQuery =
            emp.nik_ktp && emp.nik_ktp !== "-" ? emp.nik_ktp : emp.name;
          setSearchVal(nextQuery);
          setSearch(nextQuery);
          setStatusFilter(["alpha"]);
          setPage(1);
        }}
        onSelectDepartment={(dept) => {
          if (dept.department_id === null) return;
          const nextDept = String(dept.department_id);
          if (departmentId === nextDept) {
            setDepartmentId("");
          } else {
            setDepartmentId(nextDept);
            setStatusFilter(["alpha"]);
          }
          setPage(1);
        }}
        onResetAlphaFilters={() => {
          setSearchVal("");
          setSearch("");
          setDepartmentId("");
          setStatusFilter([]);
          setPage(1);
        }}
      />

      {/* Date Toggle and Picker */}
      <div className="flex flex-wrap gap-3 items-center justify-between">
        <div className="flex gap-2 p-1 bg-white border border-gray-100 rounded-xl shadow-sm">
          <button
            onClick={() => setViewMode("daily")}
            className={`px-4 py-1.5 rounded-lg text-[12px] font-semibold transition-all ${viewMode === "daily" ? "bg-[#16A34A] text-white shadow-sm" : "text-gray-600 hover:bg-gray-50"}`}
          >
            Harian
          </button>
          <button
            onClick={() => applyMonthlyView(filterMonth, filterYear)}
            className={`px-4 py-1.5 rounded-lg text-[12px] font-semibold transition-all ${viewMode === "monthly" ? "bg-[#16A34A] text-white shadow-sm" : "text-gray-600 hover:bg-gray-50"}`}
          >
            Bulanan
          </button>
          <button
            onClick={() => setViewMode("range")}
            className={`px-4 py-1.5 rounded-lg text-[12px] font-semibold transition-all ${viewMode === "range" ? "bg-[#16A34A] text-white shadow-sm" : "text-gray-600 hover:bg-gray-50"}`}
          >
            Rentang Tanggal
          </button>
        </div>

        {viewMode === "daily" ? (
          <div className="flex items-center gap-2 bg-white px-3 py-1.5 rounded-xl border border-gray-100 shadow-sm">
            <Calendar size={13} className="text-gray-400" />
            <input
              type="date"
              value={date}
              onChange={(e) => setDate(e.target.value)}
              className="text-[12px] font-semibold text-gray-700 bg-transparent focus:outline-none cursor-pointer"
            />
          </div>
        ) : (
          <div className="flex items-center gap-3 bg-white px-3 py-1.5 rounded-xl border border-gray-100 shadow-sm">
            <Calendar size={13} className="text-gray-400" />
            <input
              type="date"
              value={dateFrom}
              onChange={(e) => {
                setViewMode("range");
                setDateFrom(e.target.value);
              }}
              className="text-[12px] font-semibold text-gray-700 bg-transparent focus:outline-none cursor-pointer"
            />
            <span className="text-[12px] text-gray-400 font-semibold">s/d</span>
            <input
              type="date"
              value={dateTo}
              onChange={(e) => {
                setViewMode("range");
                setDateTo(e.target.value);
              }}
              className="text-[12px] font-semibold text-gray-700 bg-transparent focus:outline-none cursor-pointer"
            />
          </div>
        )}
      </div>

      {/* Filters Row */}
      <div className="flex flex-wrap gap-3 items-center">
        {/* Status Dropdown */}
        <div className="relative">
          <select
            value={statusFilter.length === 0 ? "all" : statusFilter.join(",")}
            onChange={(e) => {
              const val = e.target.value;
              if (val === "all") {
                setStatusFilter([]);
              } else {
                setStatusFilter(val.split(","));
              }
            }}
            className="appearance-none pl-3 pr-8 py-2 border border-gray-100 rounded-xl text-[12px] bg-white shadow-sm focus:outline-none focus:border-[#16A34A] transition-all text-gray-600 font-semibold cursor-pointer"
          >
            <option value="all">Semua Status (Terjadwal)</option>
            <option value="hadir">Hadir Lengkap</option>
            <option value="telat">Terlambat</option>
            <option value="tidak_lengkap">Tidak Lengkap</option>
            <option value="belum_hadir">Belum Hadir</option>
            <option value="alpha">Alpha</option>
            <option value="alpha,belum_hadir">Alpha & Belum Hadir</option>
            <option value="izin,sakit,cuti,cuti_khusus">
              Cuti / Izin / Sakit
            </option>
          </select>
          <ChevronDown
            size={12}
            className="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"
          />
        </div>

        {/* Search Input */}
        <div className="relative flex-1 min-w-[200px]">
          <Search
            size={14}
            className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400"
          />
          <input
            type="text"
            placeholder="Cari nama atau NIK KTP..."
            value={searchVal}
            onChange={(e) => setSearchVal(e.target.value)}
            className="w-full pl-10 pr-4 py-2 border border-gray-100 rounded-xl text-[13px] bg-white shadow-sm focus:outline-none focus:border-[#16A34A] transition-all placeholder:text-gray-300 font-medium"
          />
          {searchVal && (
            <button
              onClick={() => setSearchVal("")}
              className="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600"
            >
              <X size={14} />
            </button>
          )}
        </div>
      </div>

      {/* Table */}
      <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full">
            <thead>
              <tr className="bg-gray-50/70 border-b border-gray-100">
                {[
                  "Nama",
                  "Unit kerja",
                  "Tanggal",
                  "Shift",
                  "Jam Masuk",
                  "Jam Keluar",
                  "Durasi",
                  "Status",
                  "",
                ].map((h, i) => (
                  <th
                    key={i}
                    className="text-left px-4 py-3 text-[11px] font-semibold text-gray-400 uppercase tracking-wider whitespace-nowrap"
                  >
                    {h}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {loading &&
                records.length === 0 &&
                Array.from({ length: 5 }).map((_, idx) => (
                  <tr
                    key={idx}
                    className="animate-pulse border-b border-gray-50"
                  >
                    <td className="px-4 py-4">
                      <div className="h-4 bg-gray-200 rounded w-28"></div>
                    </td>
                    <td className="px-4 py-4">
                      <div className="h-4 bg-gray-200 rounded w-20"></div>
                    </td>
                    <td className="px-4 py-4">
                      <div className="h-4 bg-gray-200 rounded w-24"></div>
                    </td>
                    <td className="px-4 py-4">
                      <div className="h-4 bg-gray-200 rounded w-16"></div>
                    </td>
                    <td className="px-4 py-4">
                      <div className="h-4 bg-gray-200 rounded w-12"></div>
                    </td>
                    <td className="px-4 py-4">
                      <div className="h-4 bg-gray-200 rounded w-12"></div>
                    </td>
                    <td className="px-4 py-4">
                      <div className="h-4 bg-gray-200 rounded w-12"></div>
                    </td>
                    <td className="px-4 py-4">
                      <div className="h-6 bg-gray-200 rounded-full w-16"></div>
                    </td>
                    <td className="px-4 py-4">
                      <div className="h-7 bg-gray-200 rounded w-7"></div>
                    </td>
                  </tr>
                ))}
              {!loading &&
                records.map((r, i) => {
                  let sc = statusConfig[r.display_status || r.status] ||
                    statusConfig[r.status] || {
                      label: r.status,
                      color: "#6B7280",
                      bg: "#F3F4F6",
                    };
                  if (
                    r.display_status === "tidak_lengkap" &&
                    r.is_shift_ongoing
                  ) {
                    sc = {
                      label:
                        r.status === "telat"
                          ? "Blm Pulang (Telat)"
                          : "Belum Pulang",
                      color: "#0369A1",
                      bg: "#E0F2FE",
                    };
                  } else if (
                    r.display_status === "tidak_lengkap" &&
                    r.status === "telat"
                  ) {
                    sc = {
                      label: "Tdk Lkp (Telat)",
                      color: "#B45309",
                      bg: "#FEF3C7",
                    };
                  } else if (
                    r.display_status !== "tidak_lengkap" &&
                    (r.status === "hadir" || r.status === "telat")
                  ) {
                    if (r.checkin_punctuality === "tepat_waktu") {
                      sc = {
                        label: "Tepat Waktu",
                        color: "#16A34A",
                        bg: "#DCFCE7",
                      };
                    } else if (r.checkin_punctuality === "toleransi") {
                      sc = {
                        label: "Toleransi",
                        color: "#D97706",
                        bg: "#FEF3C7",
                      };
                    } else if (r.checkin_punctuality === "terlambat") {
                      sc = {
                        label: "Terlambat",
                        color: "#DC2626",
                        bg: "#FEE2E2",
                      };
                    }
                  }
                  const isLeavePeriod = r.row_type === "leave_period";
                  return (
                    <tr
                      key={i}
                      className="border-b border-gray-50 hover:bg-gray-50/50 transition-colors"
                    >
                      <td className="px-4 py-3">
                        <div className="flex items-center gap-2.5">
                          <div
                            onClick={() => {
                              if (r.employee?.profile_picture) {
                                setPreviewPhoto({
                                  url: r.employee.profile_picture,
                                  name: r.employee.name,
                                });
                              }
                            }}
                            className={`w-8 h-8 rounded-xl bg-gray-50 flex items-center justify-center flex-shrink-0 overflow-hidden border border-gray-100 ${
                              r.employee?.profile_picture
                                ? "cursor-zoom-in hover:scale-105 active:scale-95 transition-all"
                                : ""
                            }`}
                            style={{ background: sc.bg }}
                          >
                            {r.employee?.profile_picture ? (
                              <img
                                src={r.employee.profile_picture}
                                alt={r.employee.name}
                                className="w-full h-full object-cover"
                              />
                            ) : (
                              <span
                                className="text-[11px] font-bold"
                                style={{ color: sc.color }}
                              >
                                {(r.employee?.name ?? "K")
                                  .replace(/^(dr\.|Ns\.|Dr\.)\s*/i, "")
                                  .charAt(0)}
                              </span>
                            )}
                          </div>
                          <div>
                            <p className="text-[13px] font-medium text-gray-800">
                              {r.employee?.name}
                            </p>
                            <p className="text-[10px] text-gray-400 font-mono mt-0.5">
                              {r.employee?.nik_ktp}
                            </p>
                          </div>
                        </div>
                      </td>
                      <td className="px-4 py-3 text-[12px] text-gray-500">
                        {r.employee?.department || "Umum"}
                      </td>
                      <td className="px-4 py-3 text-[12px] text-gray-600 whitespace-nowrap">
                        <div className="flex items-center gap-1.5">
                          <Calendar size={11} className="text-gray-300" />
                          {isLeavePeriod
                            ? formatDateRange(r.start_date, r.end_date, r.days)
                            : formatDate(r.date)}
                        </div>
                      </td>
                      <td className="px-4 py-3">
                        {isLeavePeriod ? (
                          <span className="text-gray-300">--</span>
                        ) : (
                          <>
                            <span className="text-[11px] font-medium px-2 py-0.5 rounded-full bg-green-50 text-green-700">
                              {r.shift_name || "Reguler"}
                            </span>
                            {r.dinas_reason ? (
                              <span
                                className="block mt-1 text-[9px] font-bold text-purple-600 bg-purple-50 border border-purple-100 rounded-md px-1.5 py-0.5 w-max"
                                title={r.dinas_reason}
                              >
                                {r.dinas_reason}
                              </span>
                            ) : r.shift_type === "dinas_luar" ? (
                              <span className="block mt-1 text-[9px] font-bold text-purple-600 bg-purple-50 border border-purple-100 rounded-md px-1.5 py-0.5 w-max">
                                Dinas Luar
                              </span>
                            ) : null}
                            {r.is_holiday_work && (
                              <span
                                className="block mt-1 text-[9px] font-bold text-red-600 bg-red-50 border border-red-100 rounded-md px-1.5 py-0.5 w-max"
                                title={r.holiday || "Hari Libur"}
                              >
                                Kerja Libur
                              </span>
                            )}
                          </>
                        )}
                      </td>
                      <td className="px-4 py-3 font-mono text-[12px] text-gray-700">
                        {isLeavePeriod ? (
                          <span className="text-gray-300">--</span>
                        ) : r.check_in ? (
                          r.check_in.substring(0, 5)
                        ) : (
                          "--"
                        )}
                      </td>
                      <td className="px-4 py-3 font-mono text-[12px] text-gray-700">
                        {isLeavePeriod ? (
                          <span className="text-gray-300">--</span>
                        ) : r.check_out ? (
                          r.check_out.substring(0, 5)
                        ) : (
                          "--"
                        )}
                      </td>
                      <td className="px-4 py-3 text-[12px] text-gray-600">
                        {isLeavePeriod ? (
                          <span className="text-gray-300">--</span>
                        ) : (
                          getDurationStr(r.duration_min)
                        )}
                      </td>
                      <td className="px-4 py-3">
                        <span
                          className="text-[11px] font-semibold px-2.5 py-0.5 rounded-full uppercase"
                          style={{ color: sc.color, background: sc.bg }}
                        >
                          {sc.label}
                        </span>
                      </td>
                      <td className="px-4 py-3">
                        {!isLeavePeriod ? (
                          <button
                            onClick={() => setSelected(r)}
                            className="w-7 h-7 rounded-lg bg-gray-50 border border-gray-100 flex items-center justify-center hover:bg-gray-100 transition-colors"
                          >
                            <Eye size={13} className="text-gray-400" />
                          </button>
                        ) : (
                          <div className="w-7 h-7" />
                        )}
                      </td>
                    </tr>
                  );
                })}
            </tbody>
          </table>
        </div>

        {records.length === 0 && !loading && (
          <div className="text-center py-8 text-gray-300 text-[12px]">
            <Filter className="mx-auto mb-2 opacity-35" size={24} />
            Tidak ada data riwayat absensi untuk filter yang dipilih.
          </div>
        )}

        <div className="px-5 py-3 border-t border-gray-50 flex flex-wrap items-center justify-between gap-3 bg-gray-50/30">
          <p className="text-[12px] text-gray-400">
            Total: {totalRecords} data
          </p>

          {totalPages > 1 && (
            <div className="flex items-center gap-2">
              <button
                disabled={page <= 1 || loading}
                onClick={() => setPage((p) => Math.max(1, p - 1))}
                className="px-3 py-1 bg-white border border-gray-100 rounded-lg text-[12px] font-semibold text-gray-600 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed transition-all"
              >
                Sebelumnya
              </button>
              <span className="text-[12px] text-gray-500 font-medium">
                Halaman {page} dari {totalPages}
              </span>
              <button
                disabled={page >= totalPages || loading}
                onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
                className="px-3 py-1 bg-white border border-gray-100 rounded-lg text-[12px] font-semibold text-gray-600 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed transition-all"
              >
                Berikutnya
              </button>
            </div>
          )}
        </div>
      </div>

      {/* Detail modal with selfie & GPS location map */}
      {selected && (
        <div className="fixed inset-0 z-50 flex items-center justify-center px-4 py-4">
          <div
            className="absolute inset-0 bg-black/30 backdrop-blur-sm"
            onClick={() => setSelected(null)}
          />
          <div className="relative bg-white rounded-2xl p-6 shadow-2xl w-full max-w-lg max-h-[90vh] overflow-y-auto">
            <button
              onClick={() => setSelected(null)}
              aria-label="Tutup detail absensi"
              className="absolute top-4 right-4 w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 flex items-center justify-center text-gray-500 transition-colors"
            >
              <X size={15} />
            </button>
            <div className="flex items-center gap-3 mb-5">
              <div
                onClick={() => {
                  if (selected.employee?.profile_picture) {
                    setPreviewPhoto({
                      url: selected.employee.profile_picture,
                      name: selected.employee.name,
                    });
                  }
                }}
                className={`w-12 h-12 rounded-2xl flex items-center justify-center overflow-hidden border border-gray-100 ${selected.employee?.profile_picture ? "cursor-zoom-in hover:scale-105 active:scale-95 transition-all" : ""}`}
                style={{
                  background: (
                    statusConfig[selected.status] || { bg: "#F9FAFB" }
                  ).bg,
                }}
              >
                {selected.employee?.profile_picture ? (
                  <img
                    src={selected.employee.profile_picture}
                    alt={selected.employee.name}
                    className="w-full h-full object-cover"
                  />
                ) : (
                  <span
                    className="text-lg font-bold"
                    style={{
                      color: (
                        statusConfig[
                          selected.display_status || selected.status
                        ] || { color: "#6B7280" }
                      ).color,
                    }}
                  >
                    {(selected.employee?.name ?? "K")
                      .replace(/^(dr\.|Ns\.|Dr\.)\s*/i, "")
                      .charAt(0)}
                  </span>
                )}
              </div>
              <div>
                <p className="text-[14px] font-semibold text-gray-900">
                  {selected.employee?.name}
                </p>
                <p className="text-[12px] text-gray-500">
                  {selected.employee?.department || "Umum"}
                </p>
              </div>
            </div>

            <div className="space-y-2.5 bg-gray-50 rounded-xl p-4 mb-5">
              {[
                { l: "Tanggal", v: formatDate(selected.date) },
                {
                  l: "Shift",
                  v:
                    (selected.shift_name || "Reguler") +
                    (selected.dinas_reason
                      ? ` (${selected.dinas_reason})`
                      : selected.shift_type === "dinas_luar"
                        ? " (Dinas Luar)"
                        : " (Normal)"),
                },
                {
                  l: "Jam Masuk",
                  v:
                    (selected.check_in
                      ? selected.check_in.substring(0, 5)
                      : "--") +
                    (selected.checkin_distance_meters !== undefined &&
                    selected.checkin_distance_meters !== null
                      ? ` (${selected.checkin_distance_meters}m dari RSUCL)`
                      : ""),
                },
                {
                  l: "Jam Keluar",
                  v:
                    (selected.check_out
                      ? selected.check_out.substring(0, 5)
                      : "--") +
                    (selected.checkout_distance_meters !== undefined &&
                    selected.checkout_distance_meters !== null
                      ? ` (${selected.checkout_distance_meters}m dari RSUCL)`
                      : ""),
                },
                {
                  l: "Status",
                  v:
                    selected.display_status === "tidak_lengkap"
                      ? "Tidak Lengkap"
                      : (selected.status === "hadir" ||
                            selected.status === "telat") &&
                          selected.checkin_punctuality
                        ? selected.checkin_punctuality === "tepat_waktu"
                          ? "Tepat Waktu"
                          : selected.checkin_punctuality === "toleransi"
                            ? "Toleransi"
                            : "Terlambat"
                        : (
                            statusConfig[selected.status] || {
                              label: selected.status,
                            }
                          ).label,
                },
                ...(selected.note?.startsWith("Koreksi lupa absen #") ? [{ l: "Sumber", v: selected.note }] : []),
                ...(selected.checkin_location_note
                  ? [{ l: "Posisi", v: selected.checkin_location_note }]
                  : []),
                ...(selected.checkout_location_note
                  ? [{ l: "Lokasi Pulang", v: selected.checkout_location_note }]
                  : []),
              ].map(({ l, v }, i) => (
                <div key={i} className="flex justify-between">
                  <span className="text-[12px] text-gray-500">{l}</span>
                  <span className="text-[12px] font-medium text-gray-800 text-right max-w-[180px] break-words">
                    {v}
                  </span>
                </div>
              ))}
            </div>

            {/* Peta Lokasi GPS, Koordinat & Nama Wilayah */}
            <div className="mb-5">
              <AttendanceLocationMap record={selected} />
            </div>

            {/* Selfie Photo display if available */}
            {(selected.checkin_photo_url ||
              selected.image_check_in ||
              selected.checkout_photo_url ||
              selected.image_check_out) && (
              <div className="mb-5 space-y-2.5">
                <p className="text-[11px] font-bold text-gray-400 uppercase tracking-wider">
                  Foto Selfie Absensi
                </p>
                <div className="grid grid-cols-2 gap-2.5">
                  <div className="text-center bg-gray-50 rounded-xl p-2 border border-gray-100 shadow-sm">
                    <p className="text-[9px] font-bold text-gray-400 mb-1.5 uppercase">
                      Selfie Masuk
                    </p>
                    {selected.checkin_photo_url || selected.image_check_in ? (
                      <div
                        onClick={() => {
                          const url = selected.checkin_photo_url || selected.image_check_in;
                          if (url) {
                            setPreviewPhoto({
                              url,
                              name: `Selfie Masuk - ${selected.employee?.name ?? ''}`,
                            });
                          }
                        }}
                        className="cursor-zoom-in hover:scale-105 active:scale-95 transition-all"
                      >
                        <img
                          src={selected.checkin_photo_url || selected.image_check_in || ''}
                          alt="Check In Selfie"
                          className="w-full aspect-square object-cover rounded-lg border border-gray-200 bg-gray-900 animate-fade-in"
                        />
                      </div>
                    ) : (
                      <div className="w-full aspect-square rounded-lg border border-dashed border-gray-200 bg-gray-100/60 flex flex-col items-center justify-center text-gray-300">
                        <span className="text-[10px]">Tidak ada foto</span>
                      </div>
                    )}
                  </div>

                  <div className="text-center bg-gray-50 rounded-xl p-2 border border-gray-100 shadow-sm">
                    <p className="text-[9px] font-bold text-gray-400 mb-1.5 uppercase">
                      Selfie Pulang
                    </p>
                    {selected.checkout_photo_url || selected.image_check_out ? (
                      <div
                        onClick={() => {
                          const url = selected.checkout_photo_url || selected.image_check_out;
                          if (url) {
                            setPreviewPhoto({
                              url,
                              name: `Selfie Pulang - ${selected.employee?.name ?? ''}`,
                            });
                          }
                        }}
                        className="cursor-zoom-in hover:scale-105 active:scale-95 transition-all"
                      >
                        <img
                          src={selected.checkout_photo_url || selected.image_check_out || ''}
                          alt="Check Out Selfie"
                          className="w-full aspect-square object-cover rounded-lg border border-gray-200 bg-gray-900 animate-fade-in"
                        />
                      </div>
                    ) : (
                      <div className="w-full aspect-square rounded-lg border border-dashed border-gray-200 bg-gray-100/60 flex flex-col items-center justify-center text-gray-300">
                        <span className="text-[10px]">Belum Pulang</span>
                      </div>
                    )}
                  </div>
                </div>
              </div>
            )}

            {/* Overtime Info & Action Panel */}
            {selected.is_lembur && (
              <div className="mb-5 p-3.5 bg-blue-50 border border-blue-200 rounded-xl space-y-2 text-left">
                <div className="flex items-center justify-between">
                  <div className="flex items-center gap-1.5 text-blue-600 font-semibold text-[12px]">
                    <Clock size={13} className="text-blue-500" />
                    <span>Lembur (+{selected.durasi_lembur_menit} mnt)</span>
                  </div>
                  <span
                    className={`text-[10px] font-bold px-2 py-0.5 rounded-full ${
                      selected.status_approval_lembur === "disetujui"
                        ? "bg-green-100 text-green-700"
                        : selected.status_approval_lembur === "ditolak"
                          ? "bg-red-100 text-red-650"
                          : "bg-blue-100 text-blue-700"
                    }`}
                  >
                    {selected.status_approval_lembur === "disetujui"
                      ? "Disetujui"
                      : selected.status_approval_lembur === "ditolak"
                        ? "Ditolak"
                        : "Menunggu"}
                  </span>
                </div>
                <p className="text-[11.5px] text-gray-600">
                  <span className="font-semibold">Pekerjaan Lembur:</span>{" "}
                  {selected.keterangan_lembur || "-"}
                </p>
                {selected.status_approval_lembur === "pending" && (
                  <div className="flex gap-2 pt-2 border-t border-blue-200/50 mt-1">
                    <button
                      onClick={async () => {
                        if (!selected.id) return;
                        try {
                          await attendanceApi.approveOvertime(selected.id);
                          alert("Lembur berhasil disetujui.");
                          setSelected(null);
                          loadData();
                        } catch (err: any) {
                          alert(err?.message ?? "Gagal menyetujui lembur.");
                        }
                      }}
                      className="flex-1 py-1.5 bg-green-500 hover:bg-green-600 text-white rounded-lg text-[11px] font-semibold transition-colors"
                    >
                      Setujui
                    </button>
                    <button
                      onClick={async () => {
                        if (!selected.id) return;
                        const reason = window.prompt(
                          "Masukkan alasan penolakan lembur:",
                        );
                        if (reason === null) return;
                        if (!reason.trim()) {
                          alert("Alasan penolakan wajib diisi.");
                          return;
                        }
                        try {
                          await attendanceApi.rejectOvertime(
                            selected.id,
                            reason,
                          );
                          alert("Lembur ditolak.");
                          setSelected(null);
                          loadData();
                        } catch (err: any) {
                          alert(err?.message ?? "Gagal menolak lembur.");
                        }
                      }}
                      className="flex-1 py-1.5 bg-red-50 hover:bg-red-100 border border-red-200 text-red-600 rounded-lg text-[11px] font-semibold transition-colors"
                    >
                      Tolak
                    </button>
                  </div>
                )}
              </div>
            )}

            <button
              onClick={() => setSelected(null)}
              className="w-full py-2.5 bg-gray-100 rounded-xl text-[13px] font-medium text-gray-600 hover:bg-gray-200 transition-colors"
            >
              Tutup
            </button>
          </div>
        </div>
      )}

      {/* ── LIGHTBOX PHOTO PREVIEW MODAL ── */}
      {previewPhoto && (
        <div className="fixed inset-0 z-[100] flex items-center justify-center p-4">
          <div
            className="absolute inset-0 bg-black/60 backdrop-blur-md"
            onClick={() => setPreviewPhoto(null)}
          />
          <div className="relative max-w-sm w-full bg-white rounded-3xl overflow-hidden shadow-2xl animate-fade-in flex flex-col items-center">
            {/* Header/Close button */}
            <div className="absolute top-4 right-4 z-10">
              <button
                onClick={() => setPreviewPhoto(null)}
                className="w-9 h-9 rounded-full bg-black/40 hover:bg-black/60 flex items-center justify-center text-white transition-all focus:outline-none"
              >
                <X size={18} />
              </button>
            </div>
            {/* Image Wrapper */}
            <div className="p-3 w-full bg-gray-50 flex justify-center items-center">
              <img
                src={previewPhoto.url}
                alt={previewPhoto.name}
                className="max-h-[60vh] max-w-full rounded-2xl object-contain shadow-sm border border-gray-100"
              />
            </div>
            {/* Caption */}
            <div className="px-6 py-4.5 bg-white w-full text-center border-t border-gray-50">
              <p className="text-[14px] font-bold text-gray-900 leading-tight">
                {previewPhoto.name}
              </p>
              <p className="text-[11px] text-gray-400 mt-1 font-medium">
                Foto Profil Karyawan RSUCL
              </p>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
