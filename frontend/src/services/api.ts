/**
 * API Client — Sistem Absensi RSUCL
 *
 * Lapisan akses ke backend Laravel (http://localhost:8000/api)
 * Autentikasi: Bearer Token (Laravel Sanctum)
 * Token disimpan di localStorage dengan key "rsucl_token"
 */

/**
 * Mendapatkan URL dasar API dari environment variables.
 * Jika VITE_API_URL dikonfigurasi kosong, atau berjalan di domain VPS / dev proxy,
 * akan mengembalikan path relatif ("") agar request always same-origin.
 */
export const getApiUrl = () => {
  const envVal = import.meta.env.VITE_API_URL;
  if (envVal === "") return ""; // Path relatif untuk dukungan proxy
  if (envVal) return envVal.replace(/\/api\/?$/, "");
  if (typeof window !== "undefined") {
    const { hostname, port } = window.location;
    const isLocalHost = hostname === "localhost" || hostname === "127.0.0.1";
    if (!isLocalHost || ["5173", "5174", "8000", "80", "443", ""].includes(port)) {
      return "";
    }
  }
  return "http://localhost:8000";
};
const BASE_URL = getApiUrl() + "/api";
const TOKEN_KEY = "rsucl_token";

// ── Helper Token ─────────────────────────────────────────────────────

/**
 * Mengambil token autentikasi yang tersimpan di localStorage / Cookie (Fallback iOS Safari).
 */
export function getToken(): string | null {
  try {
    let token = localStorage.getItem(TOKEN_KEY);
    if (token) return token;

    // Fallback pencarian token di document.cookie (Khusus iPhone / iOS Safari yang menghapus localStorage)
    const match = document.cookie.match(new RegExp('(?:^|; )' + TOKEN_KEY.replace(/([\.$?*|{}\(\)\[\]\\\/\+^])/g, '\\$1') + '=([^;]*)'));
    if (match) {
      token = decodeURIComponent(match[1]);
      if (token) {
        // Restore ke localStorage agar sinkron kembali
        localStorage.setItem(TOKEN_KEY, token);
        return token;
      }
    }
  } catch (e) {
    console.warn('Error reading auth token:', e);
  }
  return null;
}

/**
 * Menyimpan token autentikasi baru ke localStorage & persistent Cookie (1 tahun).
 *
 * @param token JWT/Sanctum Token dari backend
 */
export function setToken(token: string): void {
  try {
    localStorage.setItem(TOKEN_KEY, token);
    // Simpan juga ke cookie berumur 1 tahun (365 hari) agar tidak terhapus saat Safari iOS ditutup
    document.cookie = `${TOKEN_KEY}=${encodeURIComponent(token)}; path=/; max-age=31536000; SameSite=Lax`;
  } catch (e) {
    console.warn('Error setting auth token:', e);
  }
}

/**
 * Menghapus token autentikasi dari localStorage & Cookie (misal saat logout).
 */
export function clearToken(): void {
  try {
    localStorage.removeItem(TOKEN_KEY);
    document.cookie = `${TOKEN_KEY}=; path=/; max-age=0; SameSite=Lax`;
  } catch (e) {
    console.warn('Error clearing auth token:', e);
  }
}

// ── Wrapper Fetch Utama ───────────────────────────────────────────────

/**
 * Fungsi pembungkus (wrapper) fetch API global untuk melakukan request HTTP.
 * Secara otomatis menambahkan header Content-Type, Accept, dan token Authorization Bearer.
 *
 * @param method HTTP Method (GET, POST, PUT, DELETE)
 * @param path Endpoint API (dimulai dengan '/')
 * @param body Data yang akan dikirim dalam request body
 * @returns Response JSON bertipe T
 */
async function request<T = unknown>(
  method: string,
  path: string,
  body?: unknown,
): Promise<T> {
  const headers: Record<string, string> = {
    Accept: "application/json",
  };
  if (!(body instanceof FormData)) {
    headers["Content-Type"] = "application/json";
  }
  const token = getToken();
  if (token) headers["Authorization"] = `Bearer ${token}`;

  const res = await fetch(`${BASE_URL}${path}`, {
    method,
    headers,
    body:
      body instanceof FormData ? body : body ? JSON.stringify(body) : undefined,
    credentials: "include",
  });

  const json = await res
    .json()
    .catch(() => ({ success: false, message: "Respons tidak valid." }));

  if (!res.ok) {
    // Jika 401 Unauthenticated: token expired / tidak valid (sering terjadi di mobile)
    // Bersihkan sesi lokal dan picu event agar aplikasi redirect ke halaman login
    if (res.status === 401) {
      clearToken();
      localStorage.removeItem("auth_user");
      localStorage.removeItem("admin_active_tab");
      localStorage.removeItem("pj_active_tab");
      localStorage.removeItem("employee_active_tab");
      // Dispatch event global agar AuthContext / komponen bisa menanganinya
      window.dispatchEvent(new CustomEvent("auth:unauthorized"));
    }
    const message =
      (json as { message?: string }).message ?? `HTTP ${res.status}`;
    throw new ApiError(res.status, message, json);
  }

  return json as T;
}

/**
 * Objek shortcut untuk memanggil fungsi request berdasarkan method HTTP.
 */
export const api = {
  get: <T>(path: string) => request<T>("GET", path),
  post: <T>(path: string, body: unknown) => request<T>("POST", path, body),
  put: <T>(path: string, body: unknown) => request<T>("PUT", path, body),
  delete: <T>(path: string) => request<T>("DELETE", path),
};

/**
 * Custom Exception untuk menampung error respon dari Laravel API.
 */
export class ApiError extends Error {
  constructor(
    public readonly status: number, // Kode status HTTP (misal: 401, 422, 500)
    message: string, // Pesan error
    public readonly data?: unknown, // Detail payload response error
  ) {
    super(message);
    this.name = "ApiError";
  }
}

// ZIP foto dari server tidak memakai komentar. Pastikan header dan penutup EOCD
// lengkap sebelum menutup file atau mengaktifkan unduhan Blob.
function checkPhotoZip(header: DataView, footer: DataView) {
  if (header.byteLength < 4 || footer.byteLength < 22 ||
      header.getUint32(0, true) !== 0x04034b50 ||
      footer.getUint32(0, true) !== 0x06054b50 || footer.getUint16(10, true) === 0) {
    throw new Error("ZIP foto tidak lengkap. Unduh ulang atau pilih satu unit kerja.");
  }
}

async function savePhotoZip(body: ReadableStream<Uint8Array>, handle: FileSystemFileHandle) {
  const header = new Uint8Array(4);
  const footer = new Uint8Array(22);
  let received = 0;
  const verify = new TransformStream<Uint8Array, Uint8Array>({
    transform(chunk, controller) {
      if (received < header.length) {
        header.set(chunk.subarray(0, header.length - received), received);
      }
      // Potongan terakhir bisa lebih pendek dari 22 byte.
      const tail = chunk.subarray(-footer.length);
      footer.copyWithin(0, tail.length);
      footer.set(tail, footer.length - tail.length);
      received += chunk.length;
      controller.enqueue(chunk);
    },
    flush() {
      checkPhotoZip(new DataView(header.buffer), new DataView(footer.buffer));
    },
  });

  // pipeTo membatalkan penulisan jika koneksi putus atau validasi gagal.
  const file = await handle.createWritable();
  await body.pipeThrough(verify).pipeTo(file);
}

/**
 * Mengunduh file terproteksi Bearer Token dari backend (Blob stream) dengan parsing Content-Disposition.
 */
async function downloadProtectedFile(
  path: string,
  fallbackFilename: string,
  defaultErrorMsg: string,
  acceptHeader = "application/json, */*",
): Promise<void> {
  const token = getToken();
  const headers: Record<string, string> = {
    Accept: acceptHeader,
  };
  if (token) headers["Authorization"] = `Bearer ${token}`;

  const isPhotoZip = path.split("?")[0] === "/reports/employee-photos/export-zip";
  let destination: FileSystemFileHandle | undefined;
  if (isPhotoZip && "showSaveFilePicker" in window && typeof window.showSaveFilePicker === "function"
      && window.top === window && typeof TransformStream !== "undefined") {
    try {
      destination = await window.showSaveFilePicker({
        suggestedName: fallbackFilename,
        types: [{ description: "ZIP Foto Pegawai", accept: { "application/zip": [".zip"] } }],
      });
    } catch (error) {
      if (error instanceof DOMException && error.name === "AbortError") return;
      // Jika dialog tidak tersedia, gunakan unduhan standar browser.
    }
  }
  const downloadFailed = (error: unknown): never => {
    if (!isPhotoZip) throw error;
    throw new Error("Unduhan ZIP foto terputus. Periksa koneksi dan coba lagi. Jika masih gagal, pilih satu unit kerja.");
  };
  const response = await fetch(`${BASE_URL}${path}`, {
    method: "GET",
    headers,
    credentials: "include",
  }).catch(downloadFailed);

  if (!response.ok) {
    let msg = defaultErrorMsg;
    try {
      const errJson = await response.json();
      if (errJson?.message) msg = errJson.message;
    } catch {
      // Ignore non-JSON error body
    }
    if (isPhotoZip && response.status === 401) msg = "Sesi berakhir. Silakan masuk kembali.";
    if (isPhotoZip && response.status >= 500) msg = "Server gagal menyiapkan ZIP foto. Coba pilih satu unit kerja.";
    throw new Error(isPhotoZip ? `${msg} (HTTP ${response.status})` : msg);
  }

  let filename = fallbackFilename;
  const disposition = response.headers.get("content-disposition");
  if (disposition) {
    const utf8Match = disposition.match(/filename\*=UTF-8''([^;]+)/i);
    const plainMatch = disposition.match(/filename="?([^";]+)"?/i);
    if (utf8Match?.[1]) {
      filename = decodeURIComponent(utf8Match[1].trim());
    } else if (plainMatch?.[1]) {
      filename = plainMatch[1].trim();
    }
  }

  if (destination && response.body) {
    try {
      await savePhotoZip(response.body, destination);
      return;
    } catch (error) {
      if (error instanceof TypeError) downloadFailed(error);
      if (error instanceof DOMException) {
        throw new Error("ZIP tidak dapat disimpan. Periksa ruang kosong dan izin folder, lalu coba lagi.");
      }
      throw error;
    }
  }

  const blob = await response.blob().catch(downloadFailed);
  if (isPhotoZip) {
    checkPhotoZip(
      new DataView(await blob.slice(0, 4).arrayBuffer()),
      new DataView(await blob.slice(-22).arrayBuffer()),
    );
  }
  const url = window.URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = filename;
  link.style.display = "none";
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  setTimeout(() => window.URL.revokeObjectURL(url), 5000);
}

// ─────────────────────────────────────────────────────────────────────
// Auth (Autentikasi)
// ─────────────────────────────────────────────────────────────────────

/**
 * Interface data profil pengguna yang terautentikasi (Admin/Karyawan).
 */
export interface AuthUser {
  id: number;
  name: string;
  email: string;
  role: "admin" | "employee" | "pj_bagian" | "super_admin";
  nik_ktp: string;
  username: string;
  pj_bagian_department_id?: number;
  pj_bagian_department?: string;
  can_edit_own_schedule?: boolean;
  count_sunday_work?: boolean;
  employee_id?: number;
  department?: string;
  count_sunday_in_leave?: boolean;
  position?: string;
  phone?: string;
  gender?: string;
  join_date?: string;
  profile_picture?: string | null;
  vehicles?: {
    motor_plate_1?: string | null;
    motor_plate_2?: string | null;
    car_plate_1?: string | null;
    car_plate_2?: string | null;
  };
  social_media?: {
    instagram?: string | null;
    facebook?: string | null;
    tiktok?: string | null;
  };
  faskes_tk?: string | null;
  faskes_location?: string | null;
  nip?: string | null; // Nomor Induk Pegawai
}

/**
 * Layanan API terkait Autentikasi.
 */
export const authApi = {
  // Melakukan login
  login: (username: string, password: string) =>
    api.post<{ success: boolean; data: { token: string; user: AuthUser } }>(
      "/login",
      { username, password },
    ),
  // Mengambil informasi sesi aktif
  me: () => api.get<{ success: boolean; data: AuthUser }>("/me"),
  // Melakukan keluar sistem
  logout: () => api.post<{ success: boolean; message: string }>("/logout", {}),
  // Mengajukan reset password mandiri
  forgotPassword: (data: {
    username: string;
    nik_ktp: string;
    email: string;
    password?: string;
  }) =>
    api.post<{ success: boolean; message: string }>("/forgot-password", data),
};

/**
 * Layanan API terkait Pembaruan Profil Mandiri.
 */
export const profileApi = {
  // Update data diri oleh user aktif
  update: (data: {
    name?: string;
    email?: string;
    username?: string;
    phone?: string;
    gender?: string;
    instagram?: string | null;
    facebook?: string | null;
    tiktok?: string | null;
    faskes_tk?: string | null;
    faskes_location?: string | null;
    password?: string;
    old_password?: string;
    profile_picture?: string | null;
  }) =>
    api.put<{ success: boolean; message: string; data: AuthUser }>(
      "/profile",
      data,
    ),
  // Update data kendaraan milik sendiri oleh karyawan
  updateVehicles: (data: {
    motor_plate_1?: string | null;
    motor_plate_2?: string | null;
    car_plate_1?: string | null;
    car_plate_2?: string | null;
  }) =>
    api.put<{ success: boolean; message: string; data: any }>(
      "/profile/vehicles",
      data,
    ),
};

export interface ResignationRequest {
  id: number;
  employee_id: number;
  request_date: string;
  effective_date: string;
  notice_days: number;
  reason: string;
  attachment_url: string | null;
  posisi: string | null;
  unit_kerja: string | null;
  status: 'pending' | 'approved' | 'rejected';
  reviewed_by: number | null;
  reviewed_at: string | null;
  admin_note: string | null;
  pj_status: 'pending' | 'approved' | 'rejected';
  pj_reviewed_by: number | null;
  pj_reviewed_at: string | null;
  pj_note: string | null;
  created_at: string;
  updated_at: string;
  /** null = diajukan sendiri oleh karyawan; isi = dicatat langsung oleh admin */
  recorded_by: number | null;
  /** Direktur penandatangan surat: 'pt_director' = Amir Hidayat | 'rs_director' = dr. Meri Lidiawati */
  director_type: 'pt_director' | 'rs_director' | null;
  employee?: {
    id: number;
    user_id?: number;
    nik_ktp: string;
    status?: 'active' | 'inactive';
    user?: {
      id?: number;
      name: string;
      email: string;
      profile_picture_url?: string;
    };
    department?: {
      name: string;
    };
    position?: {
      name: string;
    } | string;
  };
  reviewer?: {
    name: string;
  };
  pj_reviewer?: {
    name: string;
  };
}

// ─────────────────────────────────────────────────────────────────────
// Karyawan (khusus admin)
// ─────────────────────────────────────────────────────────────────────

/**
 * Interface data kepegawaian Karyawan.
 */
export interface Employee {
  id: number;
  user_id: number;
  name: string;
  email: string;
  nik_ktp: string;
  nip?: string;
  username: string;
  role?: string;
  department: string;
  department_id: number;
  position: string;
  position_id: number;
  phone?: string;
  gender?: string;
  join_date?: string;
  status: "active" | "inactive";
  custom_leave_quota?: number | null;
  today_attendance?: {
    check_in: string;
    check_out: string;
    status: string;
  } | null;
  vehicles?: {
    motor_plate_1?: string | null;
    motor_plate_2?: string | null;
    car_plate_1?: string | null;
    car_plate_2?: string | null;
  };
  social_media?: {
    instagram?: string | null;
    facebook?: string | null;
    tiktok?: string | null;
  };
  motor_plate_1?: string | null;
  motor_plate_2?: string | null;
  car_plate_1?: string | null;
  car_plate_2?: string | null;
  faskes_tk?: string | null;
  faskes_location?: string | null;
  profile_picture?: string | null;
  disciplinary_sanctions?: Array<{
    id: number;
    type: 'teguran' | 'sp1' | 'sp2' | 'phk';
    attachment_url: string | null;
    chronology_url: string | null;
    admin_note: string | null;
    created_at: string;
  }>;
}

/**
 * Layanan CRUD data karyawan oleh admin.
 */
export const employeeApi = {
  list: () => api.get<{ success: boolean; data: Employee[] }>("/employees"),
  show: (id: number) =>
    api.get<{ success: boolean; data: Employee }>(`/employees/${id}`),
  create: (data: Partial<Employee> & { password: string }) =>
    api.post<{ success: boolean; data: Employee }>("/employees", data),
  update: (id: number, data: Partial<Employee> & { password?: string }) =>
    api.put<{ success: boolean; data: Employee }>(`/employees/${id}`, data),
  delete: (id: number) =>
    api.delete<{ success: boolean; message: string }>(`/employees/${id}`),
  // Mengambil data penunjang form (departemen dan jabatan)
  meta: () =>
    api.get<{
      success: boolean;
      data: {
        departments: { id: number; name: string }[];
        positions: { id: number; name: string }[];
      };
    }>("/employees/meta"),
};

// ─────────────────────────────────────────────────────────────────────
// Departemen (khusus admin)
// ─────────────────────────────────────────────────────────────────────

/**
 * Interface data Unit kerja rumah sakit.
 */
export interface DepartmentModel {
  id: number;
  name: string;
  count_sunday_in_leave?: boolean;
  employees_count?: number;
  created_at?: string;
  updated_at?: string;
}

/**
 * Layanan CRUD departemen oleh admin.
 */
export const departmentApi = {
  list: () =>
    api.get<{ success: boolean; data: DepartmentModel[] }>("/departments"),
  show: (id: number) =>
    api.get<{ success: boolean; data: DepartmentModel }>(`/departments/${id}`),
  create: (data: { name: string; count_sunday_in_leave?: boolean }) =>
    api.post<{ success: boolean; data: DepartmentModel }>("/departments", data),
  update: (id: number, data: { name?: string; count_sunday_in_leave?: boolean }) =>
    api.put<{ success: boolean; data: DepartmentModel }>(
      `/departments/${id}`,
      data,
    ),
  delete: (id: number) =>
    api.delete<{ success: boolean; message: string }>(`/departments/${id}`),
};

// ─────────────────────────────────────────────────────────────────────
// Absensi
// ─────────────────────────────────────────────────────────────────────

/**
 * Interface rekaman absensi harian karyawan.
 */
export interface AttendanceRecord {
  id: number;
  date: string;
  check_in: string | null;
  check_out: string | null;
  status:
    | "hadir"
    | "telat"
    | "izin"
    | "sakit"
    | "cuti"
    | "cuti_khusus"
    | "alpha"
    | "belum_hadir"
    | "tidak_ada_shift";
  display_status?: string | null;
  checkin_punctuality?: "tepat_waktu" | "toleransi" | "terlambat" | null;
  effective_checkin_time?: string | null;
  duration_min: number | null;
  latitude: number | null;
  longitude: number | null;
  accuracy: number | null;
  is_within_geofence: boolean;
  note: string | null;
  checkin_location_note?: string | null;
  checkout_location_note?: string | null;
  employee?: {
    id: number;
    user_id?: number;
    name: string;
    nik_ktp: string;
    department: string;
    profile_picture?: string | null;
  };
  image_check_in?: string | null;
  image_check_out?: string | null;

  // New photo and GPS columns
  checkin_photo_url?: string | null;
  checkout_photo_url?: string | null;
  checkin_latitude?: number | null;
  checkin_longitude?: number | null;
  checkout_latitude?: number | null;
  checkout_longitude?: number | null;
  checkin_distance_meters?: number | null;
  checkout_distance_meters?: number | null;

  schedule_id?: number | null;
  shift_name?: string | null;
  shift_type?: "normal" | "dinas_luar";
  shift_start_time?: string | null;
  shift_end_time?: string | null;
  is_dinas_luar?: boolean;
  dinas_reason?: string | null;

  // Pulang Cepat (Early Checkout)
  is_early_checkout?: boolean;
  early_checkout_reason?: string | null;
  early_checkout_status?: "pending" | "approved" | "rejected" | null;
  early_checkout_admin_note?: string | null;

  // Lembur (Overtime)
  is_overtime?: boolean;
  overtime_minutes?: number | null;
  overtime_note?: string | null;
  overtime_status?: "pending" | "approved" | "rejected" | null;
  overtime_admin_note?: string | null;
  overtime_reviewed_by?: string | null;

  // New Overtime System
  jam_pulang_normal?: string | null;
  is_lembur?: boolean;
  durasi_lembur_menit?: number | null;
  keterangan_lembur?: string | null;
  status_approval_lembur?: "pending" | "disetujui" | "ditolak" | null;

  // Holiday Work
  is_holiday_work?: boolean;
  holiday?: string | null;
  is_shift_ongoing?: boolean;

  row_type?: "daily" | "leave_period";
  start_date?: string;
  end_date?: string;
  days?: number;
}

export interface ScheduleAvailabilityItem {
  key: string;
  schedule_id: number | null;
  name: string;
  start_time: string | null;
  end_time: string | null;
  shift_type: "normal" | "dinas_luar" | string;
  scheduled_employees: number;
  bisa_absen: number;
  checked_in: number;
  belum_hadir: number;
  alpha: number;
  cuti: number;
}

export interface ScheduleAvailabilitySummary {
  mode: "daily" | "range";
  date?: string | null;
  date_from?: string | null;
  date_to?: string | null;
  total_pegawai_aktif: number;
  terjadwal: number;
  cuti_terjadwal?: number;
  bisa_absen: number;
  libur_atau_tanpa_jadwal: number;
  schedule_count: number;
  schedules: ScheduleAvailabilityItem[];
}

export interface AlphaLeaderboardEmployee {
  employee_id: number;
  name: string;
  nik_ktp: string;
  department_id: number | null;
  department: string;
  position?: string | null;
  profile_picture?: string | null;
  alpha_count: number;
  hadir_count: number;
  terlambat_count: number;
  cuti_count: number;
  alpha_dates: string[];
}

export interface AlphaDepartmentSummary {
  department_id: number | null;
  department: string;
  alpha_count: number;
  employee_count: number;
  top_employee_name: string;
  top_employee_alpha: number;
}

export interface AlphaSummary {
  total_alpha: number;
  affected_employees: number;
  affected_departments: number;
  top_employees: AlphaLeaderboardEmployee[];
  top_departments: AlphaDepartmentSummary[];
}

/**
 * Hasil reverse geocoding koordinat GPS menjadi nama wilayah administratif.
 */
export interface ReverseGeocodeResult {
  area_name: string;
  full_address?: string;
  road?: string | null;
  village?: string | null;
  district?: string | null;
  city?: string | null;
}

/**
 * Layanan absensi masuk & pulang serta riwayat absensi.
 */
export const attendanceApi = {
  // Cek absensi hari ini milik user aktif
  today: () =>
    api.get<{
      success: boolean;
      data: AttendanceRecord | null;
      active_shift?: {
        id: number;
        name: string;
        start_time: string;
        end_time: string;
        color?: string;
      } | null;
      active_leave?: { type: "cuti" | "izin" | "sakit"; reason: string } | null;
      holiday?: { name: string; is_assigned: boolean } | null;
      is_exempt_from_gps?: boolean;
      dinas_reason?: string | null;
      today_shifts?: any[];
      records?: any[];
    }>("/attendance/today"),
  // Ambil semua daftar hadir hari ini (untuk dashboard admin)
  allToday: () =>
    api.get<{ success: boolean; data: AttendanceRecord[] }>(
      "/attendance/all-today",
    ),
  // Ambil riwayat absensi bulanan user aktif
  history: (month?: number, year?: number) =>
    api.get<{ success: boolean; data: AttendanceRecord[] }>(
      "/attendance/history" +
        (month && year ? `?month=${month}&year=${year}` : ""),
    ),
  // Mengirim absensi masuk beserta parameter geolokasi, foto wajah, dan catatan lokasi
  checkIn: (
    lat?: number,
    lng?: number,
    accuracy?: number,
    photo?: File | Blob,
    locationNote?: string,
    locationTimestamp?: number,
  ) => {
    const formData = new FormData();
    if (lat !== undefined && lat !== null)
      formData.append("latitude", String(lat));
    if (lng !== undefined && lng !== null)
      formData.append("longitude", String(lng));
    if (accuracy !== undefined && accuracy !== null)
      formData.append("accuracy", String(accuracy));
    if (locationTimestamp !== undefined && locationTimestamp !== null)
      formData.append("location_timestamp", String(locationTimestamp));
    if (photo) formData.append("photo", photo);
    if (locationNote) formData.append("location_note", locationNote);
    return api.post<{
      success: boolean;
      message: string;
      data: AttendanceRecord;
    }>("/attendance/check-in", formData);
  },
  // Mengirim absensi pulang beserta parameter geolokasi, foto wajah, catatan lokasi, alasan pulang cepat, dan catatan lembur
  checkOut: (
    lat?: number,
    lng?: number,
    accuracy?: number,
    photo?: File | Blob,
    locationNote?: string,
    earlyCheckoutReason?: string,
    overtimeNote?: string,
    keteranganLembur?: string,
    locationTimestamp?: number,
  ) => {
    const formData = new FormData();
    if (lat !== undefined && lat !== null)
      formData.append("latitude", String(lat));
    if (lng !== undefined && lng !== null)
      formData.append("longitude", String(lng));
    if (accuracy !== undefined && accuracy !== null)
      formData.append("accuracy", String(accuracy));
    if (locationTimestamp !== undefined && locationTimestamp !== null)
      formData.append("location_timestamp", String(locationTimestamp));
    if (photo) formData.append("photo", photo);
    if (locationNote) formData.append("location_note", locationNote);
    if (earlyCheckoutReason)
      formData.append("early_checkout_reason", earlyCheckoutReason);
    if (overtimeNote) formData.append("overtime_note", overtimeNote);
    if (keteranganLembur)
      formData.append("keterangan_lembur", keteranganLembur);
    return api.post<{
      success: boolean;
      message: string;
      data: AttendanceRecord;
      is_early_checkout?: boolean;
      is_overtime?: boolean;
      overtime_minutes?: number;
    }>("/attendance/check-out", formData);
  },
  // Ambil daftar pulang cepat untuk admin
  earlyCheckouts: (status?: string, month?: number, year?: number) => {
    let query = "";
    const params: string[] = [];
    if (status) params.push(`status=${status}`);
    if (month) params.push(`month=${month}`);
    if (year) params.push(`year=${year}`);
    if (params.length > 0) query = "?" + params.join("&");
    return api.get<{ success: boolean; data: AttendanceRecord[] }>(
      `/attendance/early-checkouts${query}`,
    );
  },
  // Setujui pulang cepat
  approveEarlyCheckout: (id: number, adminNote?: string) =>
    api.put<{ success: boolean; data: AttendanceRecord }>(
      `/attendance/${id}/early-checkout/approve`,
      { admin_note: adminNote },
    ),
  // Tolak pulang cepat
  rejectEarlyCheckout: (id: number, adminNote: string) =>
    api.put<{ success: boolean; data: AttendanceRecord }>(
      `/attendance/${id}/early-checkout/reject`,
      { admin_note: adminNote },
    ),
  // Memperbarui catatan lembur setelah check-out berhasil
  updateOvertimeNote: (overtimeNote: string) =>
    api.put<{ success: boolean; message: string; data: AttendanceRecord }>(
      "/attendance/overtime-note",
      { overtime_note: overtimeNote },
    ),
  // Ambil daftar lembur untuk admin (legacy wrapper)
  overtimeList: (status?: string, month?: number, year?: number) => {
    let query = "";
    const params: string[] = [];
    if (status) params.push(`status=${status}`);
    if (month) params.push(`month=${month}`);
    if (year) params.push(`year=${year}`);
    if (params.length > 0) query = "?" + params.join("&");
    return api.get<{ success: boolean; data: AttendanceRecord[] }>(
      `/attendance/overtimes${query}`,
    );
  },
  // Ambil daftar lembur terpaginasi (admin)
  overtimes: (params: {
    status?: string;
    date_from?: string;
    date_to?: string;
    search?: string;
    department_id?: string;
    page?: number;
    per_page?: number;
  }) => {
    const query = new URLSearchParams();
    if (params.status) query.append("status", params.status);
    if (params.date_from) query.append("date_from", params.date_from);
    if (params.date_to) query.append("date_to", params.date_to);
    if (params.search) query.append("search", params.search);
    if (params.department_id)
      query.append("department_id", params.department_id);
    if (params.page) query.append("page", String(params.page));
    if (params.per_page) query.append("per_page", String(params.per_page));
    return api.get<{
      success: boolean;
      data: AttendanceRecord[];
      meta?: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
      };
    }>(`/attendance/overtimes?${query.toString()}`);
  },
  // Ambil ringkasan statistik lembur (admin)
  overtimesSummary: (params: {
    status?: string;
    date_from?: string;
    date_to?: string;
    search?: string;
    department_id?: string;
  }) => {
    const query = new URLSearchParams();
    if (params.status) query.append("status", params.status);
    if (params.date_from) query.append("date_from", params.date_from);
    if (params.date_to) query.append("date_to", params.date_to);
    if (params.search) query.append("search", params.search);
    if (params.department_id)
      query.append("department_id", params.department_id);
    return api.get<{
      success: boolean;
      data: {
        pending: number;
        approved: number;
        rejected: number;
        total_minutes: number;
        total_hours: number;
      };
    }>(`/attendance/overtimes/summary?${query.toString()}`);
  },
  // Setujui lembur
  approveOvertime: (id: number, adminNote?: string) =>
    api.put<{ success: boolean; data: AttendanceRecord }>(
      `/attendance/${id}/overtime/approve`,
      { overtime_admin_note: adminNote },
    ),
  // Tolak lembur
  rejectOvertime: (id: number, adminNote: string) =>
    api.put<{ success: boolean; data: AttendanceRecord }>(
      `/attendance/${id}/overtime/reject`,
      { overtime_admin_note: adminNote },
    ),

  historyAdmin: (params: {
    date?: string;
    date_from?: string;
    date_to?: string;
    search?: string;
    department_id?: string;
    schedule_id?: number | string;
    shift_name?: string;
    status?: string[];
    page?: number;
    per_page?: number;
  }) => {
    const query = new URLSearchParams();
    if (params.date) query.append("date", params.date);
    if (params.date_from) query.append("date_from", params.date_from);
    if (params.date_to) query.append("date_to", params.date_to);
    if (params.search) query.append("search", params.search);
    if (params.department_id)
      query.append("department_id", params.department_id);
    if (params.schedule_id !== undefined && params.schedule_id !== "")
      query.append("schedule_id", String(params.schedule_id));
    if (params.shift_name) query.append("shift_name", params.shift_name);
    if (params.page) query.append("page", String(params.page));
    if (params.per_page) query.append("per_page", String(params.per_page));
    if (params.status && params.status.length > 0) {
      params.status.forEach((s) => query.append("status[]", s));
    }
    return api.get<{
      success: boolean;
      data: AttendanceRecord[];
      meta?: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
      };
    }>(`/attendance?${query.toString()}`);
  },

  statusSummary: (params: {
    date?: string;
    date_from?: string;
    date_to?: string;
    search?: string;
    department_id?: string;
  }) => {
    const query = new URLSearchParams();
    if (params.date) query.append("date", params.date);
    if (params.date_from) query.append("date_from", params.date_from);
    if (params.date_to) query.append("date_to", params.date_to);
    if (params.search) query.append("search", params.search);
    if (params.department_id)
      query.append("department_id", params.department_id);
    return api.get<{
      success: boolean;
      data: {
        semua?: number;
        hadir: number;
        terlambat: number;
        alpha: number;
        belum_hadir?: number;
        cuti: number;
        tidak_lengkap: number;
        schedule_summary?: ScheduleAvailabilitySummary;
        alpha_summary?: AlphaSummary;
      };
    }>(`/attendance/status-summary?${query.toString()}`);
  },

  locationName: (lat: number, lng: number) =>
    api.get<{ success: boolean; data: ReverseGeocodeResult | null }>(
      `/attendance/location-name?lat=${encodeURIComponent(String(lat))}&lng=${encodeURIComponent(String(lng))}`,
    ),
};

// ─────────────────────────────────────────────────────────────────────
// Pengajuan Cuti/Izin
// ─────────────────────────────────────────────────────────────────────

/**
 * Interface data pengajuan cuti, izin, atau sakit karyawan.
 */
export interface LeaveRequest {
  id: number;
  type: "cuti" | "izin" | "sakit" | "cuti_khusus";
  special_leave_category_id?: number;
  special_leave_category?: { id: number; name: string } | null;
  special_leave_category_other?: string | null;
  start_date: string;
  end_date: string;
  days: number;
  reason: string;
  posisi?: string | null;
  unit_kerja?: string | null;
  substitute_name?: string | null;
  alamat_cuti?: string | null;
  attachment_url?: string | null;
  status: "pending" | "approved" | "rejected" | "cancelled";
  admin_note?: string;
  reviewed_at?: string;
  pj_status: "pending" | "approved" | "rejected";
  pj_note?: string | null;
  pj_reviewed_at?: string | null;
  pj_reviewer?: { name: string } | null;
  actual_end_date?: string | null;
  effective_end_date?: string | null;
  effective_dates?: string[];
  shortened_reason?: string | null;
  shortened_at?: string | null;
  cancellation_reason?: string | null;
  cancelled_at?: string | null;
  created_at: string;
  employee: {
    id: number;
    user_id?: number;
    name: string;
    nik_ktp: string;
    department: string;
    phone?: string | null;
    quota_info?: LeaveQuota | null;
  };
  reviewer?: { name: string } | null;
}

/**
 * Interface data kuota cuti tahunan karyawan.
 */
export interface LeaveQuota {
  employee_id: number;
  employee_name?: string;
  nik_ktp?: string | null;
  nip?: string | null;
  role?: "employee" | "pj_bagian" | string;
  is_pj?: boolean;
  department_id?: number | null;
  department?: string | null;
  position?: string | null;
  pj_departments?: Array<{ id: number; name: string }>;
  is_custom_quota?: boolean;
  profile_picture?: string | null;
  sakit_days?: number;
  cuti_khusus_days?: number;
  quota: number; // Total hari kuota per tahun
  used: number; // Hari cuti yang sudah DISETUJUI (approved)
  pending: number; // Hari cuti yang masih MENUNGGU persetujuan
  remaining: number; // Sisa hari yang masih BISA diajukan (quota - committed)
  holiday_dates?: string[];
  assigned_dates?: string[];
  count_all_dates?: boolean;
  period_end?: string;
  period_start: string; // Tanggal mulai periode berjalan (YYYY-MM-DD)
  period_label: string; // Label periode (contoh: "1 April 2026 – 31 Maret 2027")
}

export interface LeaveQuotaMeta {
  period_start: string;
  period_label: string;
  default_quota: number;
}

/**
 * Layanan pengajuan ketidakhadiran dan peninjauan oleh admin.
 */
export const leaveApi = {
  // Ambil daftar seluruh pengajuan cuti (admin melihat semua, karyawan melihat miliknya)
  list: (params?: { personal?: string }) =>
    api.get<{ success: boolean; data: LeaveRequest[] }>(
      "/leave-requests" +
        (params?.personal ? `?personal=${params.personal}` : ""),
    ),
  // Kirim pengajuan cuti/izin/sakit baru beserta lampiran file base64 atau FormData
  create: (
    data:
      | FormData
      | {
          type: string;
          start_date: string;
          end_date: string;
          reason: string;
          attachment?: string | null;
        },
  ) =>
    api.post<{ success: boolean; message: string; data: LeaveRequest }>(
      "/leave-requests",
      data,
    ),
  // Admin menyetujui pengajuan cuti
  approve: (id: number, admin_note?: string) =>
    api.put<{ success: boolean; data: LeaveRequest }>(
      `/leave-requests/${id}/approve`,
      { admin_note },
    ),
  // Admin menolak pengajuan cuti
  reject: (id: number, admin_note?: string) =>
    api.put<{ success: boolean; data: LeaveRequest }>(
      `/leave-requests/${id}/reject`,
      { admin_note },
    ),
  // Menghapus pengajuan cuti
  delete: (id: number) =>
    api.delete<{ success: boolean }>(`/leave-requests/${id}`),
  // Menghapus semua pengajuan cuti yang sudah ditinjau (approved/rejected)
  deleteAllProcessed: () =>
    api.delete<{ success: boolean }>("/leave-requests/all-processed"),
  // Mengambil info kuota cuti tahunan (karyawan: milik sendiri; admin: semua atau ?employee_id=X)
  quota: (employeeId?: number) =>
    api.get<{
      success: boolean;
      data: LeaveQuota | LeaveQuota[];
      meta?: LeaveQuotaMeta;
    }>(
      "/leave-requests/quota" +
        (employeeId ? `?employee_id=${employeeId}` : ""),
    ),
  // Karyawan membatalkan pengajuan miliknya sendiri (hanya yang masih pending)
  cancel: (id: number) =>
    api.delete<{ success: boolean; message: string }>(
      `/leave-requests/${id}/cancel`,
    ),
  // Admin membatalkan pengajuan cuti (approved atau pending)
  cancelAdmin: (id: number, cancellation_reason: string) =>
    api.put<{ success: boolean; data: LeaveRequest }>(
      `/leave-requests/${id}/cancel`,
      { cancellation_reason },
    ),
  // Admin mengedit tanggal & detail pengajuan cuti
  editAdmin: (
    id: number,
    type: Exclude<LeaveRequest["type"], "izin">,
    start_date: string,
    end_date: string,
    admin_note?: string,
  ) =>
    api.put<{ success: boolean; data: LeaveRequest }>(
      `/leave-requests/${id}/edit-admin`,
      { type, start_date, end_date, admin_note },
    ),
  // Admin mempersingkat pengajuan cuti (approved)
  shortenAdmin: (
    id: number,
    actual_end_date: string,
    shortened_reason: string,
  ) =>
    api.put<{ success: boolean; data: LeaveRequest }>(
      `/leave-requests/${id}/shorten`,
      { actual_end_date, shortened_reason },
    ),
  // Admin mendeteksi kemungkinan pegawai kembali lebih awal
  possibleEarlyReturns: () =>
    api.get<{
      success: boolean;
      data: Array<{ leave_request: LeaveRequest; detected_dates: string[] }>;
    }>("/leave-requests/possible-early-returns"),
};

export interface SpecialLeaveCategory {
  id: number;
  name: string;
  is_active: boolean;
  created_at?: string;
  updated_at?: string;
}

export const specialLeaveApi = {
  listActive: () =>
    api.get<{ success: boolean; data: SpecialLeaveCategory[] }>(
      "/special-leave-categories",
    ),
  create: (name: string) =>
    api.post<{ success: boolean; message: string; data: SpecialLeaveCategory }>(
      "/special-leave-categories",
      { name },
    ),
  update: (id: number, name: string, is_active: boolean) =>
    api.put<{ success: boolean; message: string; data: SpecialLeaveCategory }>(
      `/special-leave-categories/${id}`,
      { name, is_active },
    ),
  delete: (id: number) =>
    api.delete<{ success: boolean; message: string }>(
      `/special-leave-categories/${id}`,
    ),
};

// ─────────────────────────────────────────────────────────────────────
// Notifikasi
// ─────────────────────────────────────────────────────────────────────

/**
 * Interface notifikasi sistem absensi.
 */
export interface AppNotification {
  id: number;
  title: string;
  body: string;
  type: string;
  is_read: boolean;
  read_at: string | null;
  data?: Record<string, unknown>;
  created_at: string;
}

/**
 * Layanan notifikasi aplikasi.
 */
export const notificationApi = {
  // List notifikasi milik user aktif
  list: () =>
    api.get<{
      success: boolean;
      data: { notifications: AppNotification[]; unread_count: number };
    }>("/notifications"),
  // Tandai satu notifikasi sudah dibaca
  markRead: (id: number) =>
    api.put<{ success: boolean }>(`/notifications/${id}/read`, {}),
  // Tandai seluruh notifikasi sudah dibaca
  markAllRead: () =>
    api.put<{ success: boolean }>("/notifications/read-all", {}),
  // Hapus satu notifikasi
  delete: (id: number) =>
    api.delete<{ success: boolean }>(`/notifications/${id}`),
  // Hapus semua notifikasi yang sudah dibaca
  deleteAllRead: () =>
    api.delete<{ success: boolean }>("/notifications/delete-read"),
};

// ─────────────────────────────────────────────────────────────────────
// Laporan (admin)
// ─────────────────────────────────────────────────────────────────────

/**
 * Interface ringkasan data statistik/laporan absensi (dashboard admin).
 */
export interface ReportSummary {
  total_employees: number;
  today: {
    hadir: number;
    telat: number;
    alpha: number;
    cuti: number;
    belum: number;
  };
  this_month: { hadir: number; telat: number; alpha: number; cuti: number };
  trends: { presence: number; late: number; alpha: number; cuti: number };
  pending_leave: number;
  daily_chart: { date: string; label: string; hadir: number; alpha: number }[];
  monthly_trend: {
    bulan: string;
    hadir: number;
    terlambat: number;
    alpha: number;
    cuti: number;
  }[];
  composition: { name: string; value: number; color: string }[];
  weekly_late: { hari: string; count: number }[];
  dept_attendance: { dept: string; persen: number }[];

  // Pulang Cepat & Lembur
  early_checkout_summary?: {
    total: number;
    pending: number;
    approved: number;
    rejected: number;
  };
  overtime_summary?: {
    total_incidents: number;
    total_minutes: number;
  };
  diligence_ranking?: {
    daily: {
      rank: number;
      employee_id: number;
      name: string;
      department: string;
      check_in: string;
    }[];
    monthly: {
      rank: number;
      employee_id: number;
      name: string;
      department: string;
      hadir_count: number;
      telat_count: number;
      alpha_count: number;
      punctuality_rate: number;
    }[];
  };
}

/**
 * Interface rekaman rekap bulanan per karyawan untuk diekspor ke Excel.
 */
export interface MonthlyRekapRecord {
  nik_ktp: string;
  name: string;
  department: string;
  hadir: number;
  telat: number;
  izin: number;
  sakit: number;
  cuti: number;
  alpha: number;
  duration_min: number;

  // Pulang Cepat & Lembur
  early_checkout_count?: number;
  overtime_minutes?: number;

  // Kerja Hari Libur
  holiday_work_days?: number;
}

/**
 * Layanan penarikan laporan absensi dan rekapitulasi ekspor.
 */
export const reportApi = {
  // Ringkasan data untuk grafik dashboard admin (opsional: filter bulan/tahun)
  summary: (month?: number, year?: number) => {
    const params = new URLSearchParams();
    if (month !== undefined) params.append("month", String(month));
    if (year !== undefined) params.append("year", String(year));
    const qs = params.toString() ? `?${params.toString()}` : "";
    return api.get<{ success: boolean; data: ReportSummary }>(
      `/reports/summary${qs}`,
    );
  },
  // Rekapitulasi bulanan absensi seluruh karyawan
  monthlyRekap: (month: number, year: number, dateFrom?: string, dateTo?: string) => {
    const params = new URLSearchParams({ month: String(month), year: String(year) });
    if (dateFrom && dateTo) {
      params.set("date_from", dateFrom);
      params.set("date_to", dateTo);
    }
    return api.get<{ success: boolean; data: MonthlyRekapRecord[] }>(
      `/reports/monthly-rekap?${params.toString()}`,
    );
  },
  // Laporan keterlambatan & potongan Rupiah per menit
  lateness: (month: number, year: number, department?: string) => {
    const params = new URLSearchParams({ month: String(month), year: String(year) });
    if (department && department !== "all") params.append("department", department);
    return api.get<{
      success: boolean;
      data: {
        month: number;
        year: number;
        rate_per_minute: number;
        grand_total_late_mins: number;
        grand_total_deduction: number;
        records: Array<{
          employee_id: number;
          nik_ktp: string;
          name: string;
          department: string;
          position: string;
          total_late_days: number;
          total_late_minutes: number;
          rate_per_minute: number;
          total_deduction: number;
          details: Array<{
            attendance_id: number | null;
            date: string;
            shift_name: string;
            shift_start: string;
            check_in: string;
            late_minutes: number;
            deduction: number;
          }>;
        }>;
      };
    }>(`/reports/lateness?${params.toString()}`);
  },
  // Mengunduh file ekspor binary (.xlsx / .zip) dari backend secara aman di local maupun VPS
  downloadExport: (
    path: string,
    fallbackFilename: string,
    defaultErrorMsg: string,
    acceptHeader = "application/json, application/vnd.openxmlformats-officedocument.spreadsheetml.sheet, application/zip, */*",
  ) => {
    return downloadProtectedFile(
      path,
      fallbackFilename,
      defaultErrorMsg,
      acceptHeader,
    );
  },
};

// ─────────────────────────────────────────────────────────────────────
// Pengaturan (admin)
// ─────────────────────────────────────────────────────────────────────

/**
 * Interface konfigurasi parameter absensi (geofence, jam kerja, dsb).
 */
export interface AppSettings {
  system_active: "0" | "1"; // Status aktifasi sistem absensi
  checkin_open: string; // Jam mulai absen masuk
  late_limit: string; // Jam batas terlambat
  close_checkin: string; // Durasi toleransi check-in ditutup (menit)
  break_start: string; // Mulai istirahat
  break_end: string; // Selesai istirahat
  checkout_open: string; // Jam mulai absen pulang (Hari Kerja)
  checkout_close: string; // Jam akhir absen pulang (Hari Kerja)
  sat_checkout_open: string; // Jam mulai absen pulang (Sabtu)
  sat_checkout_close: string; // Jam akhir absen pulang (Sabtu)
  gps_radius: string; // Radius geofence (meter)
  hospital_lat: string; // Koordinat latitude RSUCL
  hospital_lng: string; // Koordinat longitude RSUCL
  hospital_latitude?: string;
  hospital_longitude?: string;
  attendance_radius_meters?: string;
  logo_url?: string; // URL logo kustom rumah sakit
  notif_email?: "0" | "1"; // Kirim notifikasi via email
  notif_late?: "0" | "1"; // Kirim notifikasi jika terlambat
  notif_leave?: "0" | "1"; // Kirim notifikasi pengajuan cuti
  notif_system?: "0" | "1"; // Kirim notifikasi broadcast sistem
  // Kuota Cuti Tahunan
  leave_reset_month?: string; // Bulan reset kuota (1-12)
  leave_reset_day?: string; // Tanggal reset kuota (1-31)
  annual_leave_quota_days?: string; // Jumlah hari kuota per tahun

  // Toleransi Pulang Cepat & Lembur
  enable_gps_validation?: "0" | "1";
  gps_geofence_mode?: "strict" | "tolerant";
  gps_max_accuracy_meters?: string;
  gps_max_age_seconds?: string;
  early_checkout_grace_minutes?: string;
  overtime_grace_minutes?: string;
  checkin_tolerance_minutes?: string;
  early_checkin_window_minutes?: string;
  late_fee_per_minute?: string;
  enable_overtime_feature?: "0" | "1"; // Aktifkan fitur lembur
}

/**
 * Layanan membaca dan memperbarui konfigurasi sistem absensi.
 */
export const settingApi = {
  // Mengambil konfigurasi aktif
  get: () => api.get<{ success: boolean; data: AppSettings }>("/settings"),
  // Memperbarui pengaturan
  update: (data: Partial<AppSettings>) =>
    api.put<{ success: boolean; message: string }>("/settings", data),
};

// ─────────────────────────────────────────────────────────────────────
// Jadwal (admin)
// ─────────────────────────────────────────────────────────────────────

/**
 * Interface jadwal shift kerja.
 */
export interface ShiftSchedule {
  id: number;
  parent_id?: number | null;
  name: string;
  start_time: string;
  end_time: string;
  checkin_window_end_time?: string | null;
  color: string;
  icon: string;
  shift_type?: "normal" | "dinas_luar";
  employees_count?: number;
  owner_department_id?: number | null;
  owner_department_name?: string | null;
  created_by?: number | null;
  created_by_name?: string | null;
  updated_by?: number | null;
  updated_by_name?: string | null;
  status?: "pending" | "approved" | "rejected" | "pending_delete";
  admin_note?: string | null;
  proposed_by?: number | null;
  proposed_by_name?: string | null;
  children?: ShiftSchedule[];
  employees?: Array<{

    id: number;
    nik_ktp: string;
    phone: string;
    gender: string;
    department?: { name: string };
    user?: { name: string; email: string; username: string };
    pivot?: { day_of_week?: string };
  }>;
}

/**
 * Interface pemetaan jadwal mingguan per karyawan.
 */
export interface EmployeeWeeklySchedule {
  employee_id: number;
  name: string;
  role?: string;
  schedules: Record<
    string,
    {
      id: number;
      name: string;
      color: string;
      icon: string;
    }
  >;
}

/**
 * Interface detail shift kerja yang berlaku untuk user aktif hari ini.
 */
export interface MyShiftSchedule {
  id: number;
  name: string;
  start_time: string; // "HH:mm:ss" atau "HH:mm"
  end_time: string;
  checkin_window_end_time?: string | null;
  color: string;
  icon?: string;
  shift_type?: "normal" | "dinas_luar";
}

/**
 * Interface pemetaan jadwal bulanan per karyawan (sistem kalender tanggal spesifik).
 * Kunci pada `dates` adalah string tanggal format YYYY-MM-DD.
 */
export interface EmployeeMonthlySchedule {
  employee_id: number;
  name: string;
  department?: number;
  role?: string;
  pj_department_name?: string | null;
  count_sunday_work?: boolean; // Apakah hari Minggu dihitung kerja
  dates: Record<
    string,
    {
      schedule_id: number;
      name: string;
      color: string;
      icon: string;
      shift_type?: string;
      start_time?: string | null;
      end_time?: string | null;
      all_shifts?: Array<{
        schedule_id: number;
        name: string;
        color: string;
        icon: string;
        shift_type?: string;
        start_time?: string | null;
        end_time?: string | null;
      }>;
    }
  >;
}

/**
 * Layanan CRUD shift kerja dan pengaturan plot jadwal mingguan karyawan.
 */
export const scheduleApi = {
  // Ambil daftar semua master shift (opsional: filter department_id)
  list: (departmentId?: number) => {
    let path = "/schedules";
    if (departmentId) path += `?department_id=${departmentId}`;
    return api.get<{ success: boolean; data: ShiftSchedule[] }>(path);
  },
  // Buat shift kerja baru
  create: (data: Omit<ShiftSchedule, "id" | "employees_count">) =>
    api.post<{ success: boolean; data: ShiftSchedule }>("/schedules", data),
  // Edit shift kerja
  update: (
    id: number,
    data: Partial<Omit<ShiftSchedule, "id" | "employees_count">>,
  ) =>
    api.put<{ success: boolean; data: ShiftSchedule }>(
      `/schedules/${id}`,
      data,
    ),
  // Hapus shift kerja
  delete: (id: number) =>
    api.delete<{ success: boolean; message: string }>(`/schedules/${id}`),
  // Ambil tabel penugasan jadwal mingguan semua karyawan (legacy Senin-Minggu)
  getEmployeeSchedules: () =>
    api.get<{ success: boolean; data: EmployeeWeeklySchedule[] }>(
      "/employee-schedules",
    ),
  // Tugaskan shift tertentu ke karyawan untuk hari tertentu (legacy day_of_week)
  assignEmployeeSchedule: (
    employee_id: number,
    day_of_week: string,
    schedule_id: number | null,
  ) =>
    api.post<{ success: boolean; message: string }>(
      "/employee-schedules/assign",
      { employee_id, day_of_week, schedule_id },
    ),
  // Tugaskan shift ke seluruh departemen sekaligus (legacy)
  assignDepartmentSchedule: (
    department_id: number,
    day_of_week: string,
    schedule_id: number | null,
  ) =>
    api.post<{ success: boolean; message: string }>(
      "/employee-schedules/assign-department",
      { department_id, day_of_week, schedule_id },
    ),
  // Tugaskan Shift Dadakan / On-Call
  assignEmergencyShift: (data: {
    employee_id: number;
    schedule_id: number;
    work_date: string;
    note?: string;
  }) =>
    api.post<{ success: boolean; message: string; schedule: any }>(
      "/employee-schedules/assign-emergency",
      data,
    ),
  // Ambil info shift kerja yang berlaku untuk diri sendiri hari ini
  mySchedule: () =>
    api.get<{
      success: boolean;
      data: MyShiftSchedule | null;
      saturday_shift?: MyShiftSchedule | null;
      day: string;
      source?: "date_specific" | "weekly";
    }>("/my-schedule"),

  // ── KALENDER BULANAN (tanggal spesifik) ────────────────────────────────
  // Ambil jadwal shift per-tanggal seluruh karyawan dalam satu bulan
  getMonthlySchedule: (year: number, month: number, departmentId?: number) => {
    let path = `/employee-schedules/monthly?year=${year}&month=${month}`;
    if (departmentId) path += `&department_id=${departmentId}`;
    return api.get<{
      success: boolean;
      year: number;
      month: number;
      days: number;
      holidays?: string[];
      data: EmployeeMonthlySchedule[];
    }>(path);
  },
  // Tugaskan shift ke satu karyawan untuk satu tanggal spesifik (bisa 1 atau banyak shift)
  assignByDate: (
    employee_id: number,
    work_date: string,
    schedule_id?: number | null,
    schedule_ids?: number[] | null,
  ) =>
    api.post<{ success: boolean; message: string }>(
      "/employee-schedules/assign-date",
      { employee_id, work_date, schedule_id, schedule_ids },
    ),
  // Tugaskan shift ke banyak karyawan & banyak tanggal sekaligus (bisa multi-shift)
  assignBulkByDate: (
    assignments: Array<{
      employee_id: number;
      work_date: string;
      schedule_id?: number | null;
      schedule_ids?: number[] | null;
    }>,
  ) =>
    api.post<{ success: boolean; message: string }>(
      "/employee-schedules/assign-bulk-date",
      { assignments }
    ),
  approve: (id: number) =>
    api.put<{ success: boolean; message: string }>(`/schedules/${id}/approve`, {}),

  reject: (id: number, adminNote: string) =>
    api.put<{ success: boolean; message: string }>(`/schedules/${id}/reject`, { admin_note: adminNote }),
  getNote: (departmentId: number, year: number, month: number) =>
    api.get<{ success: boolean; note: string }>(`/schedule-notes?department_id=${departmentId}&year=${year}&month=${month}`),
  saveNote: (departmentId: number, year: number, month: number, note: string) =>
    api.post<{ success: boolean; message: string; note: string }>(`/schedule-notes`, { department_id: departmentId, year, month, note }),
};


// ─────────────────────────────────────────────────────────────────────
// Kalender Libur & Penugasan Kerja Hari Libur (holidays)
// ─────────────────────────────────────────────────────────────────────

/**
 * Interface data Hari Libur Nasional.
 */
export interface Holiday {
  id: number;
  date: string; // YYYY-MM-DD
  name: string;
  assignments_count?: number;
}

/**
 * Interface data penugasan kerja pada hari libur.
 */
export interface HolidayWorkAssignment {
  id: number;
  employee_id: number;
  employee_name: string;
  nik_ktp: string;
  department: string;
  position: string;
  note?: string | null;
  assigned_by_name?: string | null;
  created_at: string;
}

/**
 * Layanan API CRUD Hari Libur dan Penugasan Kerja Hari Libur.
 */
export const holidayApi = {
  // Ambil daftar hari libur (bisa difilter tahun)
  list: (year?: number) =>
    api.get<{ success: boolean; data: Holiday[] }>(
      "/holidays" + (year ? `?year=${year}` : ""),
    ),
  // Tambah hari libur baru (admin)
  create: (data: { date: string; name: string }) =>
    api.post<{ success: boolean; message: string; data: Holiday }>(
      "/holidays",
      data,
    ),
  // Sinkronisasi otomatis dari internet (admin)
  sync: (year: number) =>
    api.post<{ success: boolean; message: string }>("/holidays/sync", { year }),
  // Edit hari libur (admin)
  update: (id: number, data: { date: string; name: string }) =>
    api.put<{ success: boolean; message: string; data: Holiday }>(
      `/holidays/${id}`,
      data,
    ),
  // Hapus hari libur (admin)
  delete: (id: number) =>
    api.delete<{ success: boolean; message: string }>(
      `/holidays/${id}`,
    ),
  // Ambil daftar penugasan kerja hari libur tertentu (admin)
  listAssignments: (holidayId: number) =>
    api.get<{ success: boolean; data: HolidayWorkAssignment[] }>(
      `/holidays/${holidayId}/work-assignments`,
    ),
  // Tambah penugasan kerja hari libur (admin)
  assign: (holidayId: number, employeeIds: number[], note?: string) =>
    api.post<{ success: boolean; message: string; data: any }>(
      `/holidays/${holidayId}/work-assignments`,
      {
        employee_ids: employeeIds,
        note,
      },
    ),
  // Hapus penugasan kerja hari libur (admin)
  unassign: (holidayId: number, employeeId: number) =>
    api.delete<{ success: boolean; message: string }>(
      `/holidays/${holidayId}/work-assignments/${employeeId}`,
    ),
};

// ─────────────────────────────────────────────────────────────────────
// Super Admin (Direktur RSUCL - Kelola Akun Admin)
// ─────────────────────────────────────────────────────────────────────

export const adminManagementApi = {
  list: () =>
    api.get<{ success: boolean; data: AuthUser[] }>("/super-admin/admins"),
  create: (data: {
    name: string;
    username: string;
    email: string;
    password?: string;
    nik_ktp?: string;
    role?: string;
  }) =>
    api.post<{ success: boolean; message: string; data: AuthUser }>(
      "/super-admin/admins",
      data,
    ),
  update: (
    id: number,
    data: {
      name: string;
      username: string;
      email: string;
      password?: string;
      nik_ktp?: string;
      role?: string;
    },
  ) =>
    api.put<{ success: boolean; message: string; data: AuthUser }>(
      `/super-admin/admins/${id}`,
      data,
    ),
  delete: (id: number) =>
    api.delete<{ success: boolean; message: string }>(
      `/super-admin/admins/${id}`,
    ),
};

export const holidayExtraApi = {
  // Ambil daftar penugasan kerja hari libur tertentu (admin)
  listAssignments: (holidayId: number) =>
    api.get<{ success: boolean; data: HolidayWorkAssignment[] }>(
      `/holidays/${holidayId}/work-assignments`,
    ),
  // Tambah penugasan kerja hari libur (admin)
  assign: (holidayId: number, employeeIds: number[], note?: string) =>
    api.post<{ success: boolean; message: string; data: any }>(
      `/holidays/${holidayId}/work-assignments`,
      {
        employee_ids: employeeIds,
        note,
      },
    ),
  // Hapus penugasan kerja hari libur (admin)
  unassign: (holidayId: number, employeeId: number) =>
    api.delete<{ success: boolean; message: string }>(
      `/holidays/${holidayId}/work-assignments/${employeeId}`,
    ),
};

// ─────────────────────────────────────────────────────────────────────
// Pengajuan Lembur (Overtime Requests)
// ─────────────────────────────────────────────────────────────────────
export interface OvertimeRequest {
  id: number;
  employee_id: number;
  employee?: {
    id: number;
    user_id?: number;
    name: string;
    nik_ktp: string;
    department?: string;
  } | null;
  date: string;
  reason: string;
  photo_url: string | null;
  location_note: string;
  status: "pending" | "approved" | "rejected";
  admin_note: string | null;
  reviewed_by: number | null;
  reviewed_at: string | null;
  pj_status: "pending" | "approved" | "rejected";
  pj_note?: string | null;
  pj_reviewed_at?: string | null;
  pj_reviewer?: { name: string } | null;
  created_at: string | null;
  updated_at: string | null;
  system_checkout_data?: {
    check_in: string | null;
    check_out: string | null;
    is_overtime: boolean;
    overtime_minutes: number;
  } | null;
  unit_kerja?: string;
  start_time?: string;
  end_time?: string;
  overtime_day_type?: "workday" | "holiday";
  tasks?: string;
}

export const overtimeApi = {
  list: (params: {
    status?: string;
    date_from?: string;
    date_to?: string;
    department_id?: string;
    search?: string;
    page?: number;
    per_page?: number;
    personal?: string;
  }) => {
    const query = new URLSearchParams();
    if (params.status) query.append("status", params.status);
    if (params.date_from) query.append("date_from", params.date_from);
    if (params.date_to) query.append("date_to", params.date_to);
    if (params.department_id)
      query.append("department_id", params.department_id);
    if (params.search) query.append("search", params.search);
    if (params.page) query.append("page", params.page.toString());
    if (params.per_page) query.append("per_page", params.per_page.toString());
    if (params.personal) query.append("personal", params.personal);

    return api.get<{
      success: boolean;
      data: OvertimeRequest[];
      meta?: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
      };
    }>(`/overtime-requests?${query.toString()}`);
  },

  create: (formData: FormData) => {
    return api.post<{
      success: boolean;
      message: string;
      data: OvertimeRequest;
    }>("/overtime-requests", formData);
  },

  show: (id: number) => {
    return api.get<{
      success: boolean;
      data: OvertimeRequest;
    }>(`/overtime-requests/${id}`);
  },

  overtimesSummary: (params?: {
    date_from?: string;
    date_to?: string;
    department_id?: string;
    search?: string;
  }) => {
    const query = new URLSearchParams();
    if (params?.date_from) query.append("date_from", params.date_from);
    if (params?.date_to) query.append("date_to", params.date_to);
    if (params?.department_id)
      query.append("department_id", params.department_id);
    if (params?.search) query.append("search", params.search);

    return api.get<{
      success: boolean;
      data: {
        pending: number;
        draft: number;
        approved: number;
        rejected: number;
        total_minutes: number;
        total_hours: number;
      };
    }>(`/overtime-requests/summary?${query.toString()}`);
  },

  approve: (id: number, adminNote?: string) => {
    return api.put<{
      success: boolean;
      message: string;
      data: OvertimeRequest;
    }>(`/overtime-requests/${id}/approve`, { admin_note: adminNote });
  },

  reject: (id: number, adminNote: string) => {
    return api.put<{
      success: boolean;
      message: string;
      data: OvertimeRequest;
    }>(`/overtime-requests/${id}/reject`, { admin_note: adminNote });
  },

  cancel: (id: number) => {
    return api.delete<{ success: boolean; message: string }>(
      `/overtime-requests/${id}/cancel`,
    );
  },

  delete: (id: number) => {
    return api.delete<{ success: boolean; message: string }>(
      `/overtime-requests/${id}`,
    );
  },
};

// ─────────────────────────────────────────────────────────────────────
// Usulan Shift (Shift Proposals)
// ─────────────────────────────────────────────────────────────────────
export interface ShiftProposal {
  id: number;
  employee: {
    id: number;
    user_id?: number;
    name: string;
    nik_ktp: string;
    department: string;
  };
  schedule: {
    id: number;
    name: string;
    start_time: string;
    end_time: string;
  } | null;
  day_of_week: string;
  proposed_by: { id: number; name: string } | null;
  status: "pending" | "approved" | "rejected";
  admin_note?: string | null;
  reviewed_by: { id: number; name: string } | null;
  reviewed_at?: string | null;
  created_at: string;
}

export const shiftProposalApi = {
  list: (params?: { status?: string; department_id?: string }) => {
    const query = new URLSearchParams();
    if (params?.status) query.append("status", params.status);
    if (params?.department_id)
      query.append("department_id", params.department_id);
    return api.get<{ success: boolean; data: ShiftProposal[] }>(
      `/shift-assignment-proposals?${query.toString()}`,
    );
  },

  create: (data: {
    employee_id: number;
    schedule_id: number | null;
    day_of_week: string;
  }) => {
    return api.post<{ success: boolean; message: string; data: ShiftProposal }>(
      "/shift-assignment-proposals",
      data,
    );
  },

  approve: (id: number, adminNote?: string) => {
    return api.put<{ success: boolean; message: string; data: ShiftProposal }>(
      `/shift-assignment-proposals/${id}/approve`,
      { admin_note: adminNote },
    );
  },

  reject: (id: number, adminNote: string) => {
    return api.put<{ success: boolean; message: string; data: ShiftProposal }>(
      `/shift-assignment-proposals/${id}/reject`,
      { admin_note: adminNote },
    );
  },
};

// ─────────────────────────────────────────────────────────────────────
// Pengelolaan PJ Bagian (Admin Only)
// ─────────────────────────────────────────────────────────────────────
export interface PjBagianUser {
  user_id: number;
  employee_id?: number;
  name: string;
  nik_ktp: string;
  nip?: string | null; // Nomor Induk Pegawai
  email: string;
  username: string;
  profile_picture?: string | null;
  position?: string;
  pj_bagian_department_id: number;
  pj_bagian_department: string;
  pj_departments?: { id: number; name: string }[];
  can_edit_own_schedule: boolean;
  count_sunday_work?: boolean;
}

export const pjBagianApi = {
  list: () => {
    return api.get<{ success: boolean; data: PjBagianUser[] }>(
      "/employees/pj-bagian",
    );
  },

  assign: (employeeId: number, departmentIds: number[], canEditOwnSchedule: boolean = false, countSundayWork: boolean = false) => {
    return api.put<{ success: boolean; message: string; data: any }>(
      `/employees/${employeeId}/assign-pj-bagian`,
      { department_ids: departmentIds, can_edit_own_schedule: canEditOwnSchedule, count_sunday_work: countSundayWork },
    );
  },
  revoke: (employeeId: number) => {
    return api.put<{ success: boolean; message: string }>(
      `/employees/${employeeId}/revoke-pj-bagian`,
      {},
    );
  },
};

// ─────────────────────────────────────────────────────────────────────
// Pengajuan Surat Tugas (Assignment Letters)
// ─────────────────────────────────────────────────────────────────────
export interface AssignedEmployee {
  employee_id?: number | null;
  user_id?: number | null;
  nik_ktp?: string | null;
  role?: string | null;
  name: string;
  unit_kerja?: string | null;
  jabatan?: string | null;
}

export interface AssignableUser {
  user_id: number;
  employee_id: number | null;
  name: string;
  role: string;
  nik_ktp?: string | null;
  unit_kerja?: string | null;
  jabatan?: string | null;
}

export interface AssignmentLetter {
  id: number;
  employee_id: number | null;
  user_id?: number | null;
  source?: "employee_request" | "admin_assignment";
  director_type?: "rs_director" | "pt_director" | null;
  letter_number?: string | null;
  letter_number_seq?: number | null;
  letter_date?: string | null;
  title: string;
  issuing_institution: string;
  purpose: string;
  travel_purpose?: string | null;
  travel_date?: string | null;
  travel_time?: string | null;
  travel_place?: string | null;
  assigned_employees?: AssignedEmployee[];
  assigned_user_ids?: number[];
  start_date: string;
  end_date: string;
  document_url: string | null;
  attendance_proof_url?: string | null;
  activity_notes?: string | null;
  status: "pending" | "approved" | "completed" | "rejected";
  admin_note: string | null;
  reviewed_by: string | null;
  reviewed_at: string | null;
  created_at: string | null;
  user?: {
    id: number;
    name: string;
    nik_ktp?: string | null;
    role?: string;
  } | null;
  employee?: {
    id: number;
    user_id?: number;
    name: string;
    nik_ktp: string;
    department?: string;
    position?: string;
    profile_picture?: string | null;
  } | null;
}

export const assignmentLetterApi = {
  assignableUsers: () => {
    return api.get<{
      success: boolean;
      data: AssignableUser[];
    }>("/assignment-letters/assignable-users");
  },

  list: (params?: {
    status?: string;
    start_date?: string;
    end_date?: string;
    department_id?: string;
    user_id?: number;
    search?: string;
    page?: number;
    per_page?: number;
    personal?: boolean;
  }) => {
    const query = new URLSearchParams();
    if (params?.status) query.append("status", params.status);
    if (params?.start_date) query.append("start_date", params.start_date);
    if (params?.end_date) query.append("end_date", params.end_date);
    if (params?.department_id)
      query.append("department_id", params.department_id);
    if (params?.user_id) query.append("user_id", params.user_id.toString());
    if (params?.search) query.append("search", params.search);
    if (params?.page) query.append("page", params.page.toString());
    if (params?.per_page) query.append("per_page", params.per_page.toString());
    if (params?.personal) query.append("personal", "1");

    return api.get<{
      success: boolean;
      data: AssignmentLetter[];
      meta?: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
      };
    }>(`/assignment-letters?${query.toString()}`);
  },

  create: (formData: FormData) => {
    return api.post<{
      success: boolean;
      message: string;
      data: AssignmentLetter;
    }>("/assignment-letters", formData);
  },

  createByAdmin: (payload: {
    employee_id?: number | null;
    user_id?: number | null;
    director_type: "rs_director" | "pt_director";
    letter_number_seq: number;
    letter_date: string;
    title: string;
    issuing_institution?: string;
    purpose?: string;
    travel_purpose: string;
    travel_date: string;
    travel_time: string;
    travel_place: string;
    assigned_employees: AssignedEmployee[];
    start_date?: string;
    end_date?: string;
    admin_note?: string;
    document?: File | null;
  }) => {
    if (payload.document) {
      const formData = new FormData();
      if (payload.employee_id != null) {
        formData.append("employee_id", String(payload.employee_id));
      }
      if (payload.user_id != null) {
        formData.append("user_id", String(payload.user_id));
      }
      formData.append("director_type", payload.director_type);
      formData.append("letter_number_seq", String(payload.letter_number_seq));
      formData.append("letter_date", payload.letter_date);
      formData.append("title", payload.title);
      if (payload.issuing_institution) {
        formData.append("issuing_institution", payload.issuing_institution);
      }
      if (payload.purpose) {
        formData.append("purpose", payload.purpose);
      }
      formData.append("travel_purpose", payload.travel_purpose);
      formData.append("travel_date", payload.travel_date);
      formData.append("travel_time", payload.travel_time);
      formData.append("travel_place", payload.travel_place);
      if (payload.start_date) formData.append("start_date", payload.start_date);
      if (payload.end_date) formData.append("end_date", payload.end_date);
      if (payload.admin_note) formData.append("admin_note", payload.admin_note);
      formData.append("document", payload.document);

      payload.assigned_employees.forEach((emp, idx) => {
        formData.append(`assigned_employees[${idx}][name]`, emp.name);
        if (emp.unit_kerja) {
          formData.append(`assigned_employees[${idx}][unit_kerja]`, emp.unit_kerja);
        }
        if (emp.jabatan) {
          formData.append(`assigned_employees[${idx}][jabatan]`, emp.jabatan);
        }
        if (emp.employee_id != null) {
          formData.append(
            `assigned_employees[${idx}][employee_id]`,
            String(emp.employee_id),
          );
        }
        if (emp.user_id != null) {
          formData.append(
            `assigned_employees[${idx}][user_id]`,
            String(emp.user_id),
          );
        }
      });

      return api.post<{
        success: boolean;
        message: string;
        data: AssignmentLetter;
      }>("/assignment-letters/admin-create", formData);
    }

    const { document: _doc, ...jsonPayload } = payload;
    return api.post<{
      success: boolean;
      message: string;
      data: AssignmentLetter;
    }>("/assignment-letters/admin-create", jsonPayload);
  },

  show: (id: number) => {
    return api.get<{
      success: boolean;
      data: AssignmentLetter;
    }>(`/assignment-letters/${id}`);
  },

  downloadFile: (id: number, fallbackFilename = `Surat_Tugas_${id}.html`) => {
    return downloadProtectedFile(
      `/assignment-letters/${id}/download`,
      fallbackFilename,
      "Gagal mengunduh file surat tugas.",
    );
  },

  approve: (id: number, adminNote?: string, documentFile?: File | null) => {
    if (documentFile) {
      const formData = new FormData();
      formData.append("document", documentFile);
      if (adminNote) formData.append("admin_note", adminNote);
      return api.post<{
        success: boolean;
        message: string;
        data: AssignmentLetter;
      }>(`/assignment-letters/${id}/approve`, formData);
    }
    return api.put<{
      success: boolean;
      message: string;
      data: AssignmentLetter;
    }>(`/assignment-letters/${id}/approve`, {
      status: "approved",
      admin_note: adminNote,
    });
  },

  reject: (id: number, adminNote: string) => {
    return api.put<{
      success: boolean;
      message: string;
      data: AssignmentLetter;
    }>(`/assignment-letters/${id}/reject`, {
      status: "rejected",
      admin_note: adminNote,
    });
  },

  uploadReport: (id: number, formData: FormData) => {
    return api.post<{
      success: boolean;
      message: string;
      data: AssignmentLetter;
    }>(`/assignment-letters/${id}/upload-report`, formData);
  },

  cancel: (id: number) => {
    return api.delete<{ success: boolean; message: string }>(
      `/assignment-letters/${id}/cancel`,
    );
  },

  delete: (id: number) => {
    return api.delete<{ success: boolean; message: string }>(
      `/assignment-letters/${id}`,
    );
  },
};

// ─────────────────────────────────────────────────────────────────────
// Onboarding / Registrasi Pegawai Baru
// ─────────────────────────────────────────────────────────────────────
export interface EmployeeRegistration {
  id: number;
  registration_number: string;
  name: string;
  nik_ktp: string;
  email: string;
  profile_picture?: string | null;
  phone: string;
  gender: "Laki-laki" | "Perempuan";
  department_id?: number | null;
  position_id?: number | null;
  status: "pending" | "revision_required" | "approved" | "rejected";
  admin_note?: string | null;
  temp_password_encrypted?: string | null;
  user_id?: number | null;
  employee_id?: number | null;
  motor_plate_1?: string | null;
  motor_plate_2?: string | null;
  car_plate_1?: string | null;
  car_plate_2?: string | null;
  instagram?: string | null;
  facebook?: string | null;
  tiktok?: string | null;
  faskes_tk?: string | null;
  faskes_location?: string | null;
  created_at: string;
  updated_at: string;
  department?: { id: number; name: string };
  position?: { id: number; name: string };
  user?: { id: number; username: string; name: string };
}

export const employeeRegistrationApi = {
  getMeta: () => {
    return api.get<{
      success: boolean;
      data: {
        departments: { id: number; name: string }[];
        positions: { id: number; name: string }[];
      };
    }>("/public/employee-registrations/meta");
  },

  submit: (data: {
    name: string;
    nik_ktp: string;
    email: string;
    phone: string;
    gender: string;
    department_id?: number | null;
    position_id?: number | null;
    motor_plate_1?: string | null;
    motor_plate_2?: string | null;
    car_plate_1?: string | null;
    car_plate_2?: string | null;
    instagram?: string | null;
    facebook?: string | null;
    tiktok?: string | null;
    profile_picture?: string | null;
  }) => {
    return api.post<{
      success: boolean;
      message: string;
      data: {
        registration_number: string;
        name: string;
        created_at: string;
      };
    }>("/public/employee-registrations", data);
  },

  checkStatus: (data: {
    registration_number: string;
    nik?: string;
    phone?: string;
  }) => {
    return api.post<{
      success: boolean;
      data: {
        registration_number: string;
        name: string;
        status: "pending" | "revision_required" | "approved" | "rejected";
        admin_note?: string | null;
        created_at?: string;
        updated_at?: string;
        employee_code?: string;
        username?: string;
        department?: string;
        position?: string;
        temp_password?: string | null;
        password_note?: string;
      };
    }>("/public/employee-registrations/check-status", data);
  },

  forgotReference: (data: { nik_ktp: string; phone: string }) => {
    return api.post<{
      success: boolean;
      data: Array<{
        registration_number: string;
        name: string;
        status: "pending" | "revision_required" | "approved" | "rejected";
        created_at: string;
      }>;
    }>("/public/employee-registrations/forgot-reference", data);
  },

  update: (
    regNumber: string,
    data: {
      name: string;
      nik_ktp: string;
      email: string;
      phone: string;
      gender: string;
      department_id?: number | null;
      position_id?: number | null;
      motor_plate_1?: string | null;
      motor_plate_2?: string | null;
      car_plate_1?: string | null;
      car_plate_2?: string | null;
      instagram?: string | null;
      facebook?: string | null;
      tiktok?: string | null;
      profile_picture?: string | null;
    },
  ) => {
    return api.put<{
      success: boolean;
      message: string;
      data: {
        registration_number: string;
        name: string;
        created_at: string;
      };
    }>(`/public/employee-registrations/${regNumber}`, data);
  },

  list: (params?: { status?: string; search?: string }) => {
    const query = new URLSearchParams();
    if (params?.status) query.append("status", params.status);
    if (params?.search) query.append("search", params.search);
    return api.get<{
      success: boolean;
      data: EmployeeRegistration[];
      summary?: {
        pending: number;
        revision_required: number;
        approved: number;
        rejected: number;
        total: number;
      };
    }>(`/employee-registrations?${query.toString()}`);
  },

  show: (id: number) => {
    return api.get<{ success: boolean; data: EmployeeRegistration }>(
      `/employee-registrations/${id}`,
    );
  },

  approve: (id: number, adminNote?: string) => {
    return api.put<{
      success: boolean;
      message: string;
      data: {
        registration_id: number;
        username: string;
        temp_password: string;
        user_id: number;
        employee_id: number;
      };
    }>(`/employee-registrations/${id}/approve`, { admin_note: adminNote });
  },

  reject: (id: number, adminNote: string) => {
    return api.put<{
      success: boolean;
      message: string;
      data: EmployeeRegistration;
    }>(`/employee-registrations/${id}/reject`, { admin_note: adminNote });
  },

  requestRevision: (id: number, adminNote: string) => {
    return api.put<{
      success: boolean;
      message: string;
      data: EmployeeRegistration;
    }>(`/employee-registrations/${id}/revision`, { admin_note: adminNote });
  },

  revertApproval: (id: number, adminNote: string) => {
    return api.put<{
      success: boolean;
      message: string;
      data: EmployeeRegistration;
    }>(`/employee-registrations/${id}/revert-approval`, { admin_note: adminNote });
  },

  delete: (id: number) => {
    return api.delete<{ success: boolean; message: string }>(
      `/employee-registrations/${id}`,
    );
  },
};

export const resignationApi = {
  list: (params?: { personal?: boolean; status?: string; department_id?: number; search?: string; page?: number; per_page?: number }) => {
    const query = new URLSearchParams();
    if (params?.personal) query.append('personal', '1');
    if (params?.status) query.append('status', params.status);
    if (params?.department_id) query.append('department_id', String(params.department_id));
    if (params?.search) query.append('search', params.search);
    if (params?.page) query.append('page', String(params.page));
    if (params?.per_page) query.append('per_page', String(params.per_page));
    return api.get<{
      success: boolean;
      data: ResignationRequest[];
      meta?: { current_page: number; last_page: number; per_page: number; total: number };
    }>(`/resignation-requests?${query.toString()}`);
  },

  create: (formData: FormData) => {
    return api.post<{
      success: boolean;
      message: string;
      data: ResignationRequest;
    }>('/resignation-requests', formData);
  },

  cancel: (id: number) => {
    return api.delete<{
      success: boolean;
      message: string;
    }>(`/resignation-requests/${id}/cancel`);
  },

  review: (id: number, status: 'approved' | 'rejected', adminNote?: string) => {
    return api.put<{
      success: boolean;
      message: string;
      data: ResignationRequest;
    }>(`/resignation-requests/${id}/review`, { status, admin_note: adminNote });
  },

  pjReview: (id: number, status: 'approved' | 'rejected', pjNote?: string) => {
    return api.put<{
      success: boolean;
      message: string;
      data: ResignationRequest;
    }>(`/resignation-requests/${id}/pj-review`, { status, pj_note: pjNote });
  },

  delete: (id: number) => {
    return api.delete<{
      success: boolean;
      message: string;
    }>(`/resignation-requests/${id}`);
  },

  deactivateAccount: (id: number) => {
    return api.put<{
      success: boolean;
      message: string;
      data: { employee_id: number; account_status: 'inactive' };
    }>(`/resignation-requests/${id}/deactivate-account`, {});
  },

  /**
   * Admin/Super Admin mencatat pengunduran diri karyawan secara langsung.
   * Record langsung berstatus approved dan karyawan mendapat notifikasi.
   */
  adminRecord: (formData: FormData) => {
    return api.post<{
      success: boolean;
      message: string;
      data: ResignationRequest;
    }>('/resignation-requests/admin-record', formData);
  },

  /**
   * Admin/Super Admin mengubah tanggal pengajuan / tanggal efektif pengunduran diri
   * jika ada kekeliruan input dari pegawai.
   */
  updateDates: (id: number, payload: { effective_date: string; request_date?: string }) => {
    return api.put<{
      success: boolean;
      message: string;
      data: ResignationRequest;
    }>(`/resignation-requests/${id}/dates`, payload);
  },
};

export interface DisciplinarySanction {
  id: number;
  employee_id: number;
  type: 'teguran' | 'sp1' | 'sp2' | 'phk';
  attachment_url: string | null;
  chronology_url: string | null;
  admin_note: string | null;
  created_by: number | null;
  created_at: string;
  updated_at: string;
  employee?: {
    id: number;
    nik_ktp: string;
    user?: {
      name: string;
      email: string;
    };
    department?: {
      name: string;
    };
  };
  creator?: {
    name: string;
  };
}

export const disciplinarySanctionApi = {
  list: (params?: { personal?: boolean; type?: string; department_id?: number; search?: string; page?: number; per_page?: number }) => {
    const query = new URLSearchParams();
    if (params?.personal) query.append('personal', '1');
    if (params?.type) query.append('type', params.type);
    if (params?.department_id) query.append('department_id', String(params.department_id));
    if (params?.search) query.append('search', params.search);
    if (params?.page) query.append('page', String(params.page));
    if (params?.per_page) query.append('per_page', String(params.per_page));
    return api.get<{
      success: boolean;
      data: DisciplinarySanction[];
      meta?: { current_page: number; last_page: number; per_page: number; total: number };
    }>(`/disciplinary-sanctions?${query.toString()}`);
  },

  create: (formData: FormData) => {
    return api.post<{
      success: boolean;
      message: string;
      data: DisciplinarySanction[];
    }>('/disciplinary-sanctions', formData);
  },

  delete: (id: number) => {
    return api.delete<{
      success: boolean;
      message: string;
    }>(`/disciplinary-sanctions/${id}`);
  },
};
