import { useState, useMemo } from "react";
import {
  AlertTriangle,
  Building2,
  Calendar,
  CalendarRange,
  CheckCircle2,
  ChevronDown,
  ChevronUp,
  RotateCcw,
  RefreshCw,
  Search,
  UserX,
  X,
} from "lucide-react";
import type {
  AlphaDepartmentSummary,
  AlphaLeaderboardEmployee,
  AlphaSummary,
} from "../../../services/api";
import { INDO_MONTHS } from "./MonthYearDeptFilter";

export interface AlphaPeriodControls {
  mode: "daily" | "monthly" | "range";
  dateFrom?: string;
  dateTo?: string;
  month: number; // 0 = Semua Bulan, 1..12 = Jan..Des
  year: number;
  onSelectDaily: () => void;
  onSelectMonthly: (month: number, year: number) => void;
  onSelectQuickDays: (days: 7 | 30) => void;
  onSelectRange: (from: string, to: string) => void;
}

export function getMonthDateBounds(
  year: number,
  month: number,
): { from: string; to: string } {
  if (month <= 0) {
    return { from: `${year}-01-01`, to: `${year}-12-31` };
  }
  const mm = String(month).padStart(2, "0");
  const lastDay = new Date(year, month, 0).getDate();
  return {
    from: `${year}-${mm}-01`,
    to: `${year}-${mm}-${String(lastDay).padStart(2, "0")}`,
  };
}

export function getRollingDaysFromDate(
  endDateStr: string,
  days: number,
): string {
  const parts = endDateStr.split("-").map(Number);
  const d =
    parts.length === 3 && !parts.some(Number.isNaN)
      ? new Date(parts[0], parts[1] - 1, parts[2])
      : new Date();
  d.setDate(d.getDate() - Math.max(0, days - 1));
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, "0");
  const day = String(d.getDate()).padStart(2, "0");
  return `${y}-${m}-${day}`;
}

interface AlphaLeaderboardPanelProps {
  alphaSummary: AlphaSummary | null;
  loading?: boolean;
  errorMsg?: string | null;
  onRefresh?: () => void;
  modeLabel: string;
  isDailyMode?: boolean;
  onSwitchToMonthly?: () => void;
  periodControls?: AlphaPeriodControls;
  activeDepartmentId?: string | number | "";
  activeDepartmentLabel?: string;
  activeSearch?: string;
  onSelectEmployee?: (emp: AlphaLeaderboardEmployee) => void;
  onSelectDepartment?: (dept: AlphaDepartmentSummary) => void;
  onResetAlphaFilters?: () => void;
}

const SHORT_MONTHS = [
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

function formatShortDate(dateStr: string): string {
  const parts = dateStr.split("-");
  if (parts.length !== 3) return dateStr;
  const day = parseInt(parts[2], 10);
  const monthIdx = parseInt(parts[1], 10) - 1;
  const monthName = SHORT_MONTHS[monthIdx] ?? parts[1];
  return `${day} ${monthName}`;
}

function getInitials(name: string): string {
  const words = name.trim().split(/\s+/).filter(Boolean);
  if (words.length === 0) return "?";
  if (words.length === 1) return words[0].charAt(0).toUpperCase();
  return (words[0].charAt(0) + words[1].charAt(0)).toUpperCase();
}

export function AlphaLeaderboardPanel({
  alphaSummary,
  loading = false,
  errorMsg = null,
  onRefresh,
  modeLabel,
  isDailyMode = false,
  onSwitchToMonthly,
  periodControls,
  activeDepartmentId = "",
  activeDepartmentLabel,
  activeSearch = "",
  onSelectEmployee,
  onSelectDepartment,
  onResetAlphaFilters,
}: AlphaLeaderboardPanelProps) {
  const [expanded, setExpanded] = useState(true);
  const [showAllEmployees, setShowAllEmployees] = useState(false);
  const [showAllDepartments, setShowAllDepartments] = useState(false);
  const [localQuery, setLocalQuery] = useState("");
  const [failedImages, setFailedImages] = useState<Record<number, boolean>>({});

  const topEmployees = alphaSummary?.top_employees ?? [];
  const topDepartments = alphaSummary?.top_departments ?? [];
  const totalAlpha = alphaSummary?.total_alpha ?? 0;
  const affectedEmployees = alphaSummary?.affected_employees ?? 0;
  const affectedDepartments = alphaSummary?.affected_departments ?? 0;

  const filteredEmployees = useMemo(() => {
    const q = localQuery.trim().toLowerCase();
    if (!q) return topEmployees;
    return topEmployees.filter(
      (e) =>
        e.name.toLowerCase().includes(q) ||
        e.nik_ktp.toLowerCase().includes(q) ||
        e.department.toLowerCase().includes(q),
    );
  }, [topEmployees, localQuery]);

  const displayedEmployees = showAllEmployees
    ? filteredEmployees
    : filteredEmployees.slice(0, 5);

  const displayedDepartments = showAllDepartments
    ? topDepartments
    : topDepartments.slice(0, 6);

  const maxEmpAlpha = Math.max(
    1,
    ...topEmployees.map((e) => e.alpha_count),
  );
  const maxDeptAlpha = Math.max(
    1,
    ...topDepartments.map((d) => d.alpha_count),
  );

  const hasActiveScopeFilter =
    Boolean(activeDepartmentId) || Boolean(activeSearch.trim());

  const rankBadgeStyle = (rank: number) => {
    if (rank === 1) {
      return "bg-rose-600 text-white shadow-sm";
    }
    if (rank === 2) {
      return "bg-rose-100 text-rose-700 border border-rose-200";
    }
    if (rank === 3) {
      return "bg-amber-100 text-amber-800 border border-amber-200";
    }
    return "bg-gray-100 text-gray-600";
  };

  return (
    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-3.5 sm:p-4 space-y-3 overflow-hidden">
      {/* Header Bar */}
      <div className="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
        <div className="flex items-start gap-2.5 min-w-0 w-full lg:flex-1">
          <div className="w-8 h-8 rounded-xl bg-rose-50 text-rose-600 border border-rose-100 flex items-center justify-center flex-shrink-0 mt-0.5">
            <UserX size={15} />
          </div>
          <div className="min-w-0 flex-1">
            <div className="flex flex-wrap items-center gap-1.5">
              <h3 className="text-[13px] font-bold text-gray-900">
                Peringkat Alpha Terbanyak
              </h3>
              <span className="px-2 py-0.5 rounded-full bg-gray-100 text-gray-600 text-[10.5px] font-semibold max-w-full truncate">
                {modeLabel}
              </span>
              {activeDepartmentLabel && (
                <span className="px-2 py-0.5 rounded-full bg-rose-50 text-rose-700 border border-rose-200 text-[10.5px] font-semibold max-w-full truncate">
                  Unit: {activeDepartmentLabel}
                </span>
              )}
              {activeSearch.trim() !== "" && (
                <span className="px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200 text-[10.5px] font-semibold max-w-full truncate">
                  Akun: &ldquo;{activeSearch.trim()}&rdquo;
                </span>
              )}
            </div>
            <p className="text-[11px] text-gray-500 mt-1 leading-relaxed break-words">
              {totalAlpha === 0 ? (
                "Tidak ada catatan alpha pada periode dan filter yang aktif."
              ) : (
                <>
                  <span className="font-semibold text-rose-600">
                    {totalAlpha} total alpha
                  </span>{" "}
                  dari {affectedEmployees} pegawai di {affectedDepartments} unit
                  bagian
                  {topEmployees[0] && (
                    <>
                      {" "}
                      · Tertinggi:{" "}
                      <span className="font-semibold text-gray-800">
                        {topEmployees[0].name}
                      </span>{" "}
                      ({topEmployees[0].alpha_count}x)
                    </>
                  )}
                </>
              )}
            </p>
          </div>
        </div>

        {/* Summary Pills & Action Controls */}
        <div className="flex flex-wrap items-center gap-1.5 sm:gap-2 w-full lg:w-auto lg:justify-end">
          <span className="px-2.5 py-1 rounded-xl bg-rose-50 text-rose-700 text-[11px] font-bold">
            {totalAlpha} Alpha
          </span>
          <span className="px-2.5 py-1 rounded-xl bg-amber-50 text-amber-800 text-[11px] font-semibold">
            {affectedEmployees} Pegawai
          </span>
          <span className="px-2.5 py-1 rounded-xl bg-gray-100 text-gray-700 text-[11px] font-semibold">
            {affectedDepartments} Unit
          </span>

          {isDailyMode && onSwitchToMonthly && (
            <button
              type="button"
              onClick={onSwitchToMonthly}
              className="flex items-center gap-1.5 px-3 py-1 rounded-xl bg-rose-600 text-white hover:bg-rose-700 text-[11px] font-semibold shadow-sm transition-colors cursor-pointer"
              title="Pindah ke mode rentang tanggal bulan ini untuk melihat akumulasi alpha terbanyak"
            >
              <CalendarRange size={12} />
              Lihat Akumulasi Bulan Ini
            </button>
          )}

          {hasActiveScopeFilter && onResetAlphaFilters && (
            <button
              type="button"
              onClick={onResetAlphaFilters}
              className="flex items-center gap-1 px-2.5 py-1 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 text-[11px] font-semibold transition-colors cursor-pointer"
            >
              <RotateCcw size={11} />
              Reset Filter
            </button>
          )}

          <button
            type="button"
            aria-expanded={expanded}
            onClick={() => setExpanded((prev) => !prev)}
            className="flex items-center gap-1 px-3 py-1 rounded-xl border border-gray-200 bg-white hover:bg-gray-50 text-gray-700 text-[11px] font-semibold transition-colors cursor-pointer"
          >
            {expanded ? (
              <>
                <ChevronUp size={13} />
                Perkecil
              </>
            ) : (
              <>
                <ChevronDown size={13} />
                Perbesar
              </>
            )}
          </button>

          {onRefresh && (
            <button
              type="button"
              onClick={onRefresh}
              disabled={loading}
              className="flex items-center gap-1 px-2.5 py-1 rounded-xl border border-gray-200 bg-white hover:bg-gray-50 text-gray-600 text-[11px] font-semibold transition-colors cursor-pointer disabled:opacity-50"
              title="Muat ulang data peringkat alpha"
            >
              <RefreshCw size={12} className={loading ? "animate-spin text-rose-600" : ""} />
              <span className="hidden sm:inline">{loading ? "Memuat..." : "Muat Ulang"}</span>
            </button>
          )}
        </div>
      </div>

      {/* Expandable Body */}
      {expanded && (
        <div className="pt-3 border-t border-gray-100 space-y-3">
          {periodControls && (() => {
            const currentYear = new Date().getFullYear();
            const years = Array.from({ length: 5 }, (_, idx) => currentYear - 2 + idx);
            if (!years.includes(periodControls.year)) {
              years.push(periodControls.year);
              years.sort((a, b) => a - b);
            }

            return (
              <div className="flex flex-wrap items-center justify-between gap-2.5 p-2.5 rounded-xl bg-gray-50/80 border border-gray-100">
                <div className="flex flex-wrap items-center gap-1.5">
                  <span className="text-[10.5px] font-bold text-gray-500 uppercase tracking-wide mr-1">
                    Periode:
                  </span>
                  <button
                    type="button"
                    onClick={periodControls.onSelectDaily}
                    className={`px-2.5 py-1 rounded-lg text-[11px] font-semibold transition-colors cursor-pointer ${
                      periodControls.mode === "daily"
                        ? "bg-rose-600 text-white shadow-xs"
                        : "bg-white border border-gray-200 text-gray-700 hover:bg-gray-50"
                    }`}
                  >
                    Harian
                  </button>
                  <button
                    type="button"
                    onClick={() =>
                      periodControls.onSelectMonthly(
                        periodControls.month,
                        periodControls.year,
                      )
                    }
                    className={`px-2.5 py-1 rounded-lg text-[11px] font-semibold transition-colors cursor-pointer ${
                      periodControls.mode === "monthly"
                        ? "bg-rose-600 text-white shadow-xs"
                        : "bg-white border border-gray-200 text-gray-700 hover:bg-gray-50"
                    }`}
                  >
                    Bulanan (1 Bulan)
                  </button>
                  <button
                    type="button"
                    onClick={() => periodControls.onSelectQuickDays(7)}
                    className="px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-white border border-gray-200 text-gray-700 hover:bg-gray-50 transition-colors cursor-pointer"
                  >
                    7 Hari
                  </button>
                  <button
                    type="button"
                    onClick={() => periodControls.onSelectQuickDays(30)}
                    className="px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-white border border-gray-200 text-gray-700 hover:bg-gray-50 transition-colors cursor-pointer"
                  >
                    30 Hari
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      const bounds = getMonthDateBounds(
                        periodControls.year,
                        periodControls.month,
                      );
                      periodControls.onSelectRange(
                        periodControls.dateFrom || bounds.from,
                        periodControls.dateTo || bounds.to,
                      );
                    }}
                    className={`px-2.5 py-1 rounded-lg text-[11px] font-semibold transition-colors cursor-pointer ${
                      periodControls.mode === "range"
                        ? "bg-rose-600 text-white shadow-xs"
                        : "bg-white border border-gray-200 text-gray-700 hover:bg-gray-50"
                    }`}
                  >
                    Rentang Waktu
                  </button>
                </div>

                {/* Picker Kontekstual untuk Mode Bulanan atau Rentang Waktu */}
                {periodControls.mode === "monthly" && (
                  <div className="flex flex-wrap items-center gap-2">
                    <select
                      value={periodControls.month}
                      onChange={(e) =>
                        periodControls.onSelectMonthly(
                          Number(e.target.value),
                          periodControls.year,
                        )
                      }
                      aria-label="Pilih bulan peringkat alpha"
                      className="px-2.5 py-1 rounded-lg border border-gray-200 bg-white text-[11px] font-semibold text-gray-700 focus:outline-none focus:border-rose-400 cursor-pointer"
                    >
                      <option value={0}>Semua Bulan ({periodControls.year})</option>
                      {INDO_MONTHS.map((name, idx) => (
                        <option key={name} value={idx + 1}>
                          {name}
                        </option>
                      ))}
                    </select>
                    <select
                      value={periodControls.year}
                      onChange={(e) =>
                        periodControls.onSelectMonthly(
                          periodControls.month,
                          Number(e.target.value),
                        )
                      }
                      aria-label="Pilih tahun peringkat alpha"
                      className="px-2.5 py-1 rounded-lg border border-gray-200 bg-white text-[11px] font-semibold text-gray-700 focus:outline-none focus:border-rose-400 cursor-pointer"
                    >
                      {years.map((y) => (
                        <option key={y} value={y}>
                          {y}
                        </option>
                      ))}
                    </select>
                  </div>
                )}

                {periodControls.mode === "range" && (
                  <div className="flex flex-wrap items-center gap-1.5 bg-white px-2.5 py-1 rounded-lg border border-gray-200">
                    <Calendar size={12} className="text-gray-400" />
                    <input
                      type="date"
                      value={periodControls.dateFrom || ""}
                      onChange={(e) => {
                        const nextFrom = e.target.value;
                        const currentTo = periodControls.dateTo || nextFrom;
                        periodControls.onSelectRange(
                          nextFrom,
                          currentTo < nextFrom ? nextFrom : currentTo,
                        );
                      }}
                      className="text-[11px] font-semibold text-gray-700 bg-transparent focus:outline-none cursor-pointer"
                    />
                    <span className="text-[11px] text-gray-400 font-semibold">
                      s/d
                    </span>
                    <input
                      type="date"
                      value={periodControls.dateTo || ""}
                      onChange={(e) => {
                        const nextTo = e.target.value;
                        const currentFrom = periodControls.dateFrom || nextTo;
                        periodControls.onSelectRange(
                          currentFrom > nextTo ? nextTo : currentFrom,
                          nextTo,
                        );
                      }}
                      className="text-[11px] font-semibold text-gray-700 bg-transparent focus:outline-none cursor-pointer"
                    />
                  </div>
                )}
              </div>
            );
          })()}

          {errorMsg ? (
            <div className="flex flex-wrap items-center justify-between gap-3 py-4 px-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-800">
              <div className="flex items-center gap-2 text-[11.5px] font-semibold">
                <AlertTriangle size={15} className="text-rose-600 flex-shrink-0" />
                <span>{errorMsg}</span>
              </div>
              {onRefresh && (
                <button
                  type="button"
                  onClick={onRefresh}
                  className="px-3 py-1 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-[11px] font-semibold cursor-pointer"
                >
                  Coba Lagi
                </button>
              )}
            </div>
          ) : loading && !alphaSummary ? (
            <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 animate-pulse">
              <div className="lg:col-span-7 space-y-2">
                {[1, 2, 3].map((i) => (
                  <div key={i} className="h-16 bg-gray-100 rounded-xl" />
                ))}
              </div>
              <div className="lg:col-span-5 space-y-2">
                {[1, 2, 3].map((i) => (
                  <div key={i} className="h-14 bg-gray-100 rounded-xl" />
                ))}
              </div>
            </div>
          ) : totalAlpha === 0 ? (
            <div className={`flex flex-wrap items-center justify-between gap-3 py-4 px-4 rounded-xl bg-emerald-50/50 border border-dashed border-emerald-200 transition-opacity ${loading ? "opacity-60" : ""}`}>
              <div className="flex items-center gap-2.5">
                <CheckCircle2
                  size={18}
                  className="text-emerald-600 flex-shrink-0"
                />
                <div>
                  <p className="text-[12px] font-bold text-emerald-900">
                    Tidak ada pegawai alpha pada periode ini
                  </p>
                  <p className="text-[11px] text-emerald-700">
                    {isDailyMode
                      ? "Pada mode Harian, angka maksimal 1 hari. Gunakan Akumulasi Bulan Ini untuk melihat peringkat alpha selama sebulan."
                      : "Coba ubah rentang tanggal atau reset filter unit/pencarian bila ingin memeriksa periode lain."}
                  </p>
                </div>
              </div>
              {isDailyMode && onSwitchToMonthly && (
                <button
                  type="button"
                  onClick={onSwitchToMonthly}
                  className="flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-white border border-emerald-200 hover:bg-emerald-50 text-emerald-800 text-[11px] font-semibold transition-colors cursor-pointer"
                >
                  <CalendarRange size={12} />
                  Buka Akumulasi Bulan Ini
                </button>
              )}
            </div>
          ) : (
            <div className={`grid grid-cols-1 lg:grid-cols-12 gap-4 items-start transition-opacity ${loading ? "opacity-60" : ""}`}>
              {/* Left Column: Employee / Account Leaderboard */}
              <div className="lg:col-span-7 space-y-2.5">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="flex items-center gap-1.5">
                    <AlertTriangle size={13} className="text-rose-500" />
                    <h4 className="text-[12px] font-bold text-gray-800">
                      Akun / Pegawai Alpha Terbanyak
                    </h4>
                    <span className="text-[10.5px] font-semibold text-gray-400">
                      ({filteredEmployees.length} akun)
                    </span>
                  </div>

                  {topEmployees.length > 4 && (
                    <div className="relative w-full sm:w-56">
                      <Search
                        size={12}
                        className="text-gray-400 absolute left-2.5 top-1/2 -translate-y-1/2"
                      />
                      <input
                        type="text"
                        value={localQuery}
                        onChange={(e) => {
                          setLocalQuery(e.target.value);
                          setShowAllEmployees(false);
                        }}
                        placeholder="Cari di peringkat alpha..."
                        className="w-full pl-7 pr-7 py-1 rounded-lg border border-gray-200 bg-gray-50/70 text-[11px] text-gray-700 focus:outline-none focus:border-rose-400 focus:bg-white"
                      />
                      {localQuery && (
                        <button
                          type="button"
                          onClick={() => setLocalQuery("")}
                          className="absolute right-2 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600"
                          aria-label="Hapus pencarian peringkat"
                        >
                          <X size={11} />
                        </button>
                      )}
                    </div>
                  )}
                </div>

                {displayedEmployees.length === 0 ? (
                  <div className="py-5 px-4 rounded-xl bg-gray-50 border border-dashed border-gray-200 text-center text-[11.5px] text-gray-400">
                    Tidak ada akun alpha yang cocok dengan &ldquo;{localQuery}
                    &rdquo;.
                  </div>
                ) : (
                  <div className="space-y-2">
                    {displayedEmployees.map((emp, idx) => {
                      const rank = topEmployees.findIndex(
                        (item) => item.employee_id === emp.employee_id,
                      ) + 1;
                      const barPct = Math.max(
                        8,
                        Math.round((emp.alpha_count / maxEmpAlpha) * 100),
                      );
                      const hasPhoto =
                        Boolean(emp.profile_picture) &&
                        !failedImages[emp.employee_id];
                      const visibleDates = emp.alpha_dates.slice(0, 5);
                      const extraDates =
                        emp.alpha_dates.length - visibleDates.length;

                      return (
                        <button
                          key={emp.employee_id}
                          type="button"
                          onClick={() => onSelectEmployee?.(emp)}
                          disabled={!onSelectEmployee}
                          className={`w-full text-left p-3 rounded-xl border transition-all space-y-2 ${
                            idx === 0 && !localQuery
                              ? "border-rose-200 bg-rose-50/35 hover:border-rose-300 hover:bg-rose-50/60"
                              : "border-gray-100 bg-gray-50/50 hover:border-rose-200 hover:bg-rose-50/30"
                          } ${onSelectEmployee ? "cursor-pointer" : "cursor-default"}`}
                        >
                          {/* Baris Identitas Utama: Rank + Avatar + Nama + Jumlah Alpha */}
                          <div className="flex items-center justify-between gap-2">
                            <div className="flex items-center gap-2 min-w-0 flex-1">
                              <span
                                className={`w-6 h-6 rounded-lg text-[11px] font-extrabold flex items-center justify-center flex-shrink-0 ${rankBadgeStyle(rank)}`}
                              >
                                #{rank}
                              </span>

                              <div className="w-8 h-8 rounded-xl bg-rose-100/70 text-rose-700 flex items-center justify-center flex-shrink-0 overflow-hidden border border-white shadow-xs">
                                {hasPhoto ? (
                                  <img
                                    src={emp.profile_picture!}
                                    alt={emp.name}
                                    className="w-full h-full object-cover"
                                    onError={() =>
                                      setFailedImages((prev) => ({
                                        ...prev,
                                        [emp.employee_id]: true,
                                      }))
                                    }
                                  />
                                ) : (
                                  <span className="text-[10.5px] font-bold">
                                    {getInitials(emp.name)}
                                  </span>
                                )}
                              </div>

                              <p className="text-[12px] font-bold text-gray-900 leading-snug line-clamp-2 break-words min-w-0">
                                {emp.name}
                              </p>
                            </div>

                            <span className="inline-flex items-center px-2 py-0.5 rounded-lg bg-rose-100 text-rose-700 text-[11.5px] sm:text-[12px] font-extrabold flex-shrink-0">
                              {emp.alpha_count}x Alpha
                            </span>
                          </div>

                          {/* Unit Kerja, Jabatan & NIK dengan lebar penuh agar tidak terjepit di HP */}
                          <div className="flex flex-wrap items-center gap-1.5">
                            <span className="px-1.5 py-0.5 rounded bg-white border border-gray-200/80 text-[10px] font-semibold text-gray-700">
                              {emp.department}
                            </span>
                            {emp.position && (
                              <span className="text-[10px] text-gray-500">
                                {emp.position}
                              </span>
                            )}
                            <span className="text-[10px] font-mono text-gray-400 break-all">
                              {emp.nik_ktp}
                            </span>
                          </div>

                          {/* Proportional Progress Bar */}
                          <div className="h-1.5 w-full rounded-full bg-gray-200/70 overflow-hidden">
                            <div
                              className={`h-full rounded-full transition-all ${
                                rank === 1
                                  ? "bg-rose-600"
                                  : rank <= 3
                                    ? "bg-rose-500"
                                    : "bg-rose-400"
                              }`}
                              style={{ width: `${barPct}%` }}
                            />
                          </div>

                          {/* Context Counts + Alpha Dates */}
                          <div className="flex flex-wrap items-center justify-between gap-1.5">
                            <div className="flex flex-wrap items-center gap-1">
                              {visibleDates.map((d) => (
                                <span
                                  key={d}
                                  className="px-1.5 py-0.5 rounded bg-white border border-rose-100 text-rose-700 text-[9.5px] font-semibold"
                                >
                                  {formatShortDate(d)}
                                </span>
                              ))}
                              {extraDates > 0 && (
                                <span className="px-1.5 py-0.5 rounded bg-rose-50 text-rose-600 text-[9.5px] font-semibold">
                                  +{extraDates} tgl
                                </span>
                              )}
                            </div>

                            <div className="flex flex-wrap items-center gap-1.5 text-[9.5px] font-semibold text-gray-500">
                              {emp.hadir_count > 0 && (
                                <span className="text-emerald-700">
                                  Hadir: {emp.hadir_count}
                                </span>
                              )}
                              {emp.terlambat_count > 0 && (
                                <span className="text-amber-700">
                                  Telat: {emp.terlambat_count}
                                </span>
                              )}
                              {emp.cuti_count > 0 && (
                                <span className="text-purple-700">
                                  Cuti: {emp.cuti_count}
                                </span>
                              )}
                              {onSelectEmployee && (
                                <span className="text-rose-600 hidden sm:inline">
                                  · Klik filter riwayat →
                                </span>
                              )}
                            </div>
                          </div>
                        </button>
                      );
                    })}
                  </div>
                )}

                {filteredEmployees.length > 5 && (
                  <button
                    type="button"
                    onClick={() => setShowAllEmployees((prev) => !prev)}
                    className="w-full py-1.5 rounded-xl border border-gray-200 bg-white hover:bg-gray-50 text-[11px] font-semibold text-gray-600 transition-colors cursor-pointer"
                  >
                    {showAllEmployees
                      ? "Tampilkan Top 5 Saja"
                      : `Tampilkan Semua (${filteredEmployees.length} Akun)`}
                  </button>
                )}
              </div>

              {/* Right Column: Unit Bagian Leaderboard */}
              <div className="lg:col-span-5 space-y-2.5">
                <div className="flex items-center justify-between gap-2">
                  <div className="flex items-center gap-1.5">
                    <Building2 size={13} className="text-amber-600" />
                    <h4 className="text-[12px] font-bold text-gray-800">
                      Unit Bagian Alpha Terbanyak
                    </h4>
                  </div>
                  <span className="text-[10.5px] font-semibold text-gray-400">
                    {topDepartments.length} unit
                  </span>
                </div>

                <div className="space-y-2">
                  {displayedDepartments.map((dept, idx) => {
                    const barPct = Math.max(
                      8,
                      Math.round((dept.alpha_count / maxDeptAlpha) * 100),
                    );
                    const sharePct =
                      totalAlpha > 0
                        ? Math.round((dept.alpha_count / totalAlpha) * 100)
                        : 0;
                    const isDeptActive =
                      dept.department_id !== null &&
                      String(activeDepartmentId) === String(dept.department_id);
                    const clickable =
                      Boolean(onSelectDepartment) &&
                      dept.department_id !== null;

                    return (
                      <button
                        key={`${dept.department_id ?? dept.department}-${idx}`}
                        type="button"
                        disabled={!clickable}
                        onClick={() => clickable && onSelectDepartment?.(dept)}
                        className={`w-full text-left p-3 rounded-xl border transition-all ${
                          isDeptActive
                            ? "border-rose-400 bg-rose-50/55 ring-2 ring-rose-100"
                            : "border-gray-100 bg-gray-50/60 hover:border-rose-200 hover:bg-rose-50/30"
                        } ${clickable ? "cursor-pointer" : "cursor-default"}`}
                      >
                        <div className="flex items-start justify-between gap-2">
                          <div className="min-w-0 flex items-center gap-2">
                            <span
                              className={`w-5 h-5 rounded-md text-[10px] font-extrabold flex items-center justify-center flex-shrink-0 ${rankBadgeStyle(idx + 1)}`}
                            >
                              {idx + 1}
                            </span>
                            <div className="min-w-0">
                              <p className="text-[12px] font-bold text-gray-900 truncate">
                                {dept.department}
                              </p>
                              <p className="text-[10px] text-gray-500">
                                {dept.employee_count} pegawai alpha · {sharePct}
                                % dari total
                              </p>
                            </div>
                          </div>

                          <span className="px-2 py-0.5 rounded-lg bg-rose-100 text-rose-700 text-[11px] font-extrabold flex-shrink-0">
                            {dept.alpha_count}x
                          </span>
                        </div>

                        <div className="h-1.5 w-full rounded-full bg-gray-200/70 overflow-hidden mt-2">
                          <div
                            className={`h-full rounded-full transition-all ${
                              idx === 0
                                ? "bg-rose-600"
                                : idx <= 2
                                  ? "bg-amber-500"
                                  : "bg-rose-400"
                            }`}
                            style={{ width: `${barPct}%` }}
                          />
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-1.5 mt-1.5 text-[10px]">
                          <span className="text-gray-600 break-words min-w-0">
                            Tertinggi:{" "}
                            <span className="font-semibold text-gray-800">
                              {dept.top_employee_name}
                            </span>{" "}
                            ({dept.top_employee_alpha}x)
                          </span>
                          {clickable && (
                            <span className="text-rose-600 font-semibold flex-shrink-0">
                              {isDeptActive ? "Sedang difilter" : "Filter unit →"}
                            </span>
                          )}
                        </div>
                      </button>
                    );
                  })}
                </div>

                {topDepartments.length > 6 && (
                  <button
                    type="button"
                    onClick={() => setShowAllDepartments((prev) => !prev)}
                    className="w-full py-1.5 rounded-xl border border-gray-200 bg-white hover:bg-gray-50 text-[11px] font-semibold text-gray-600 transition-colors cursor-pointer"
                  >
                    {showAllDepartments
                      ? "Tampilkan 6 Unit Teratas"
                      : `Lihat Semua (${topDepartments.length} Unit)`}
                  </button>
                )}
              </div>
            </div>
          )}
        </div>
      )}
    </div>
  );
}
