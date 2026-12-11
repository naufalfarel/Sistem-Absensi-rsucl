import { useState, useEffect } from 'react';
import { UserPlus, ArrowLeft, CheckCircle2, Copy, Check, FileText, Building2, User, Mail, Phone, ShieldCheck, AlertCircle, Search, Instagram, Facebook, Car, Plus, Camera } from 'lucide-react';
import { employeeRegistrationApi } from '../../services/api';
import { useAuth } from '../../context/AuthContext';
import { compressImageToDataUrl, formatBytesLabel } from '../../utils/imageCompression';
import logoImg from '../../imports/fa46c1c7-c01d-47c1-9cb0-9ab5874c3cfd_130x130.jpeg';

interface RegistrationPageProps {
  onBack?: () => void;
  onGoToCheckStatus?: (regNumber?: string) => void;
  initialData?: any;
  onClearInitialData?: () => void;
}

export function EmployeeRegistrationPage({ onBack, onGoToCheckStatus, initialData, onClearInitialData }: RegistrationPageProps) {
  const { logoUrl } = useAuth();

  const isEditMode = !!initialData;

  // Meta options
  const [departments, setDepartments] = useState<{ id: number; name: string }[]>([]);
  const [positions, setPositions] = useState<{ id: number; name: string }[]>([]);
  const [metaLoading, setMetaLoading] = useState(true);

  // Form State - prefill if initialData is provided (edit mode)
  const [form, setForm] = useState({
    name: initialData?.name || '',
    nik_ktp: initialData?.nik_ktp || '',
    email: initialData?.email || '',
    profile_picture: initialData?.profile_picture || '',
    phone: initialData?.phone || '',
    gender: initialData?.gender || 'Laki-laki',
    department_id: initialData?.department_id ? String(initialData.department_id) : '',
    position_id: initialData?.position_id ? String(initialData.position_id) : '',
    motor_plate_1: initialData?.motor_plate_1 || '',
    motor_plate_2: initialData?.motor_plate_2 || '',
    car_plate_1: initialData?.car_plate_1 || '',
    car_plate_2: initialData?.car_plate_2 || '',
    instagram: initialData?.instagram || '',
    facebook: initialData?.facebook || '',
    tiktok: initialData?.tiktok || '',
    faskes_tk: initialData?.faskes_tk || '',
    faskes_location: initialData?.faskes_location || '',
  });

  const [photoProcessing, setPhotoProcessing] = useState(false);
  const [photoInfo, setPhotoInfo] = useState<string | null>(null);

  const handlePhotoChange = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;

    setPhotoError(null);
    setErrorMsg(null);
    setPhotoInfo(null);
    setPhotoProcessing(true);

    try {
      const result = await compressImageToDataUrl(file);
      setForm(prev => ({ ...prev, profile_picture: result.dataUrl }));
      setPhotoInfo(
        result.wasCompressed
          ? `Dikompres otomatis (${formatBytesLabel(result.originalBytes)} → ${formatBytesLabel(result.compressedBytes)})`
          : `Ukuran foto ${formatBytesLabel(result.compressedBytes)}`,
      );
    } catch (err: any) {
      setPhotoError(err?.message ?? 'Gagal memproses foto profil. Silakan pilih foto lain di bawah 2MB.');
    } finally {
      e.target.value = '';
      setPhotoProcessing(false);
    }
  };

  const handleRemovePhoto = () => {
    setForm(prev => ({ ...prev, profile_picture: '' }));
    setPhotoError(null);
    setPhotoInfo(null);
  };

  const [submitting, setSubmitting] = useState(false);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);
  const [photoError, setPhotoError] = useState<string | null>(null);
  const [successData, setSuccessData] = useState<any>(null);
  const [copiedReg, setCopiedReg] = useState(false);

  // Form hanya bisa diisi setelah foto valid diupload
  const photoReady = !!form.profile_picture;

  useEffect(() => {
    const loadMeta = async () => {
      try {
        const res = await employeeRegistrationApi.getMeta();
        if (res.success) {
          setDepartments(res.data.departments);
          setPositions(res.data.positions);
        }
      } catch (err) {
        console.error(err);
      } finally {
        setMetaLoading(false);
      }
    };
    loadMeta();
  }, []);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!form.name.trim() || !form.nik_ktp.trim() || !form.email.trim() || !form.phone.trim()) {
      setErrorMsg('Nama Lengkap, NIK KTP, Email, dan Nomor HP wajib diisi.');
      return;
    }
    if (!form.department_id) {
      setErrorMsg('Departemen / Bagian Unit Kerja wajib dipilih.');
      return;
    }
    if (!form.position_id) {
      setErrorMsg('Posisi wajib dipilih.');
      return;
    }
    if (!form.profile_picture) {
      setErrorMsg('Foto profil belum diunggah. Silakan unggah foto terlebih dahulu.');
      window.scrollTo({ top: 0, behavior: 'smooth' });
      return;
    }

    setSubmitting(true);
    setErrorMsg(null);

    try {
      const payload = {
        name: form.name.trim(),
        nik_ktp: form.nik_ktp.trim(),
        email: form.email.trim(),
        phone: form.phone.trim(),
        gender: form.gender,
        department_id: form.department_id ? Number(form.department_id) : null,
        position_id: form.position_id ? Number(form.position_id) : null,
        motor_plate_1: form.motor_plate_1.trim() || null,
        motor_plate_2: form.motor_plate_2.trim() || null,
        car_plate_1: form.car_plate_1.trim() || null,
        car_plate_2: form.car_plate_2.trim() || null,
        instagram: form.instagram.trim() || null,
        facebook: form.facebook.trim() || null,
        tiktok: form.tiktok.trim() || null,
        faskes_tk: form.faskes_tk || null,
        faskes_location: form.faskes_location.trim() || null,
        profile_picture: form.profile_picture || null,
      };

      const res = isEditMode
        ? await employeeRegistrationApi.update(initialData.registration_number, payload)
        : await employeeRegistrationApi.submit(payload);

      if (res.success) {
        setSuccessData(res.data);
      }
    } catch (err: any) {
      const msg = err?.data?.message ?? err?.message ?? 'Gagal mengirim formulir pendaftaran.';
      setErrorMsg(msg);
    } finally {
      setSubmitting(false);
    }
  };

  const copyRegNumber = (regNum: string) => {
    navigator.clipboard.writeText(regNum);
    setCopiedReg(true);
    setTimeout(() => setCopiedReg(false), 2000);
  };

  return (
    <div className="min-h-screen bg-[#F5F7FA] flex flex-col items-center justify-center p-4 sm:p-6" style={{ fontFamily: "'Inter', sans-serif" }}>
      <div className="w-full max-w-2xl bg-white rounded-3xl border border-gray-100 shadow-xl overflow-hidden animate-fade-in">
        
        {/* Top Header */}
        <div className="bg-gradient-to-r from-[#16A34A] to-[#0B7A36] px-6 py-6 text-white relative">
          <div className="flex items-center justify-between gap-4">
            <div className="flex items-center gap-3">
              {onBack && (
                <button
                  type="button"
                  onClick={onBack}
                  className="w-8 h-8 rounded-xl bg-white/20 hover:bg-white/30 flex items-center justify-center text-white transition-colors cursor-pointer mr-1"
                  title="Kembali"
                >
                  <ArrowLeft size={16} />
                </button>
              )}
              {logoUrl !== 'none' && (
                <div className="w-10 h-10 rounded-xl bg-white flex items-center justify-center shadow-md overflow-hidden flex-shrink-0">
                  <img src={logoUrl || logoImg} alt="Logo RSUCL" className="w-9 h-9 object-contain" />
                </div>
              )}
              <div>
                <h1 className="text-[16px] font-bold leading-tight">
                  {isEditMode ? 'Formulir Revisi Data Pendaftaran' : 'Formulir Onboarding Pegawai Baru'}
                </h1>
                <p className="text-[11px] text-white/80 mt-0.5">Rumah Sakit Umum Cempaka Lima</p>
              </div>
            </div>

            {onGoToCheckStatus && !isEditMode && (
              <button
                type="button"
                onClick={() => onGoToCheckStatus()}
                className="px-3 py-1.5 bg-white/20 hover:bg-white/30 text-white rounded-xl text-[11px] font-bold border border-white/30 transition-all cursor-pointer flex items-center gap-1.5"
              >
                <Search size={12} /> Cek Status
              </button>
            )}
          </div>
        </div>

        {/* Content Area */}
        <div className="p-6 sm:p-8">
          {!successData ? (
            <form onSubmit={handleSubmit} className="space-y-5 text-left">
              {/* Panduan Pendaftaran Akun Pegawai Baru (Pre-login) */}
              <div className="bg-slate-900 text-white p-4.5 rounded-2xl text-[12px] leading-relaxed font-normal space-y-3">
                <div className="flex items-center gap-2 border-b border-slate-800 pb-2.5">
                  <UserPlus size={16} className="text-emerald-400 flex-shrink-0" />
                  <p className="font-bold text-white text-[13px]">
                    {isEditMode ? 'Panduan Revisi Data Pengajuan Anda' : 'Panduan Pendaftaran & Alur Akun Pegawai Baru'}
                  </p>
                </div>
                
                {isEditMode ? (
                  <p className="text-[11px] text-slate-300">
                    Anda sedang berada dalam <strong>mode revisi</strong> untuk nomor pengajuan <strong>{initialData.registration_number}</strong>. Silakan perbarui data di bawah (misalnya mengganti berkas foto, membetulkan NIK/No HP, dll.) berdasarkan catatan perbaikan dari admin RSUCL, lalu klik <strong>"Kirim Perbaikan Data"</strong> di bagian bawah.
                  </p>
                ) : (
                  <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5 text-[11px] text-slate-300">
                    <div className="bg-slate-800/80 p-2.5 rounded-xl border border-slate-700/60">
                      <span className="font-bold text-emerald-400 block mb-0.5">1. Isi Data Wajib & Tambahan</span>
                      Lengkapi data wajib seperti <strong>Foto Profil, Nama, NIK, Email, No HP, Departemen, & Posisi</strong>. Bagian Sosial Media & Data Kendaraan boleh dikosongkan jika tidak ada.
                    </div>
                    <div className="bg-slate-800/80 p-2.5 rounded-xl border border-slate-700/60">
                      <span className="font-bold text-emerald-400 block mb-0.5">2. Simpan Nomor Referensi</span>
                      Setelah mengirim formulir pendaftaran, pastikan Anda <strong>menyalin & menyimpan Nomor Referensi Pendaftaran</strong> unik yang diterbitkan oleh sistem.
                    </div>
                    <div className="bg-slate-800/80 p-2.5 rounded-xl border border-slate-700/60">
                      <span className="font-bold text-emerald-400 block mb-0.5">3. Pantau & Dapatkan Password</span>
                      Lakukan pengecekan berkala di menu <strong>Cek Status</strong> menggunakan NIK & Nomor Referensi. Setelah disetujui oleh Admin, akun aktif dan password login Anda akan tampil.
                    </div>
                  </div>
                )}
              </div>

              {errorMsg && (
                <div className="flex items-start gap-2.5 p-3.5 bg-red-50 border border-red-100 rounded-2xl text-red-600 text-[12px] font-semibold animate-fade-in">
                  <AlertCircle size={16} className="text-red-500 flex-shrink-0 mt-0.5" />
                  <span>{errorMsg}</span>
                </div>
              )}

              <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                {/* Foto Profil */}
                <div className={`md:col-span-2 flex flex-col items-center justify-center p-5 rounded-2xl mb-2 border-2 transition-all ${
                  form.profile_picture
                    ? 'bg-emerald-50/50 border-emerald-200'
                    : photoError
                    ? 'bg-red-50 border-red-300'
                    : 'bg-gray-50 border-dashed border-gray-300'
                }`}>
                  <span className="block text-[11px] font-bold text-gray-700 uppercase tracking-wider mb-3 self-start">
                    Foto Profil <span className="text-red-500">*</span>
                    <span className="text-[10px] font-normal text-gray-400 normal-case ml-2">Wajib diisi sebelum melanjutkan</span>
                  </span>

                  <div className="relative group flex flex-col items-center">
                    <div className={`w-24 h-24 rounded-full overflow-hidden border-4 shadow-md bg-gray-100 flex items-center justify-center relative transition-all ${
                      form.profile_picture ? 'border-emerald-400' : photoError ? 'border-red-300' : 'border-gray-300'
                    }`}>
                      {form.profile_picture ? (
                        <img src={form.profile_picture} alt="Preview Foto" className="w-full h-full object-cover" />
                      ) : (
                        <User size={36} className={photoError ? 'text-red-300' : 'text-gray-300'} />
                      )}
                    </div>
                    <label className={`absolute bottom-0 right-0 w-8 h-8 rounded-full text-white flex items-center justify-center shadow-md cursor-pointer transition-all active:scale-95 ${
                      form.profile_picture
                        ? 'bg-emerald-500 hover:bg-emerald-600'
                        : 'bg-[#16A34A] hover:bg-[#0d9240] animate-pulse'
                    }`}>
                      <Plus size={16} />
                      <input
                        type="file"
                        accept="image/jpeg,image/jpg,image/png,image/webp"
                        onChange={handlePhotoChange}
                        className="hidden"
                      />
                    </label>
                  </div>

                  {/* Status pesan di bawah foto */}
                  {photoProcessing ? (
                    <p className="mt-3 text-[11px] text-emerald-700 font-bold">Mengompres foto secara otomatis...</p>
                  ) : form.profile_picture ? (
                    <div className="mt-3 flex flex-col items-center gap-1">
                      <p className="text-[11px] text-emerald-600 font-bold">✓ Foto berhasil diunggah</p>
                      {photoInfo && (
                        <p className="text-[10px] text-gray-500">{photoInfo}</p>
                      )}
                      <button
                        type="button"
                        onClick={handleRemovePhoto}
                        className="text-[10.5px] text-gray-400 hover:text-red-500 underline transition-colors cursor-pointer"
                      >
                        Ganti foto
                      </button>
                    </div>
                  ) : photoError ? (
                    <div className="mt-3 text-center">
                      <p className="text-[12px] text-red-600 font-bold">{photoError}</p>
                      <p className="text-[11px] text-red-500 mt-0.5">Silakan unggah ulang foto lain (maks. 2MB).</p>
                      <label className="mt-2 inline-flex items-center gap-1.5 px-3 py-1.5 bg-red-500 hover:bg-red-600 text-white rounded-lg text-[11px] font-bold cursor-pointer transition-colors">
                        <Plus size={12} /> Pilih Foto Lain
                        <input type="file" accept="image/jpeg,image/jpg,image/png,image/webp" onChange={handlePhotoChange} className="hidden" />
                      </label>
                    </div>
                  ) : (
                    <div className="mt-3 text-center">
                      <p className="text-[11.5px] text-gray-500 font-medium">Klik tombol <span className="font-bold text-[#16A34A]">+</span> untuk mengunggah foto</p>
                      <p className="text-[10px] text-gray-400 mt-0.5">Format: JPG, JPEG, PNG, WEBP · Otomatis dikompres (Maks. 2MB)</p>
                    </div>
                  )}
                </div>

                {/* Nama Lengkap */}
                <div className="md:col-span-2 space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Nama Lengkap (Sesuai KTP) <span className="text-red-500">*</span>
                  </label>
                  <div className="relative">
                    <User size={15} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
                    <input
                      type="text"
                      required
                      placeholder="Contoh: Ahmad Fauzi, S.Kep / Dr. Rina Kusumawati"
                      value={form.name}
                      onChange={(e) => setForm({ ...form, name: e.target.value })}
                      className="w-full pl-10 pr-4 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 font-semibold text-gray-800 transition-all"
                    />
                  </div>
                </div>

                {/* NIK KTP */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    NIK KTP <span className="text-red-500">*</span>
                  </label>
                  <div className="relative">
                    <ShieldCheck size={15} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
                    <input
                      type="text"
                      required
                      maxLength={20}
                      placeholder="16 digit angka NIK KTP"
                      value={form.nik_ktp}
                      onChange={(e) => setForm({ ...form, nik_ktp: e.target.value })}
                      className="w-full pl-10 pr-4 py-2.5 border border-gray-200 rounded-xl text-[13px] font-mono bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-bold transition-all"
                    />
                  </div>
                </div>

                {/* Email */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Alamat Email Terdaftar <span className="text-red-500">*</span>
                  </label>
                  <div className="relative">
                    <Mail size={15} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
                    <input
                      type="email"
                      required
                      placeholder="nama@email.com"
                      value={form.email}
                      onChange={(e) => setForm({ ...form, email: e.target.value })}
                      className="w-full pl-10 pr-4 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-medium transition-all"
                    />
                  </div>
                </div>

                {/* Phone */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Nomor HP / WhatsApp <span className="text-red-500">*</span>
                  </label>
                  <div className="relative">
                    <Phone size={15} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
                    <input
                      type="text"
                      required
                      placeholder="08xxxxxxxxxx"
                      value={form.phone}
                      onChange={(e) => setForm({ ...form, phone: e.target.value })}
                      className="w-full pl-10 pr-4 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-medium transition-all"
                    />
                  </div>
                </div>

                {/* Gender */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Jenis Kelamin <span className="text-red-500">*</span>
                  </label>
                  <select
                    value={form.gender}
                    onChange={(e) => setForm({ ...form, gender: e.target.value })}
                    className="w-full px-3.5 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-bold transition-all cursor-pointer"
                  >
                    <option value="Laki-laki">Laki-laki</option>
                    <option value="Perempuan">Perempuan</option>
                  </select>
                </div>

                 {/* Department */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Departemen / Bagian Unit Kerja <span className="text-red-500">*</span>
                  </label>
                  <select
                    value={form.department_id}
                    onChange={(e) => setForm({ ...form, department_id: e.target.value })}
                    className="w-full px-3.5 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-bold transition-all cursor-pointer"
                  >
                    <option value="">Pilih Departemen</option>
                    {departments.map((d) => (
                      <option key={d.id} value={d.id}>{d.name}</option>
                    ))}
                  </select>
                </div>

                {/* Position */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Posisi <span className="text-red-500">*</span>
                  </label>
                  <select
                    value={form.position_id}
                    onChange={(e) => setForm({ ...form, position_id: e.target.value })}
                    className="w-full px-3.5 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-bold transition-all cursor-pointer"
                  >
                    <option value="">Pilih Posisi</option>
                    {positions.map((p) => (
                      <option key={p.id} value={p.id}>{p.name}</option>
                    ))}
                  </select>
                </div>

                {/* Sosial Media Section */}
                <div className="md:col-span-2 pt-3 border-t border-gray-100">
                  <p className="text-[12.5px] font-bold text-gray-700 uppercase tracking-wider border-l-2 border-[#16A34A] pl-2 mb-3">Sosial Media</p>
                </div>

                {/* Instagram */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Instagram
                  </label>
                  <div className="relative">
                    <span className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 font-semibold text-[13px]">@</span>
                    <input
                      type="text"
                      placeholder="username"
                      value={form.instagram}
                      onChange={(e) => setForm({ ...form, instagram: e.target.value })}
                      className="w-full pl-8 pr-4 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-medium transition-all"
                    />
                  </div>
                </div>

                {/* Facebook */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Facebook
                  </label>
                  <div className="relative">
                    <Facebook size={15} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
                    <input
                      type="text"
                      placeholder="nama.pengguna"
                      value={form.facebook}
                      onChange={(e) => setForm({ ...form, facebook: e.target.value })}
                      className="w-full pl-10 pr-4 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-medium transition-all"
                    />
                  </div>
                </div>

                {/* TikTok */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    TikTok
                  </label>
                  <div className="relative">
                    <span className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 font-semibold text-[13px]">@</span>
                    <input
                      type="text"
                      placeholder="username"
                      value={form.tiktok}
                      onChange={(e) => setForm({ ...form, tiktok: e.target.value })}
                      className="w-full pl-8 pr-4 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-medium transition-all"
                    />
                  </div>
                </div>


                {/* Faskes Section */}
                <div className="md:col-span-2 pt-3 border-t border-gray-100">
                  <p className="text-[12.5px] font-bold text-gray-700 uppercase tracking-wider border-l-2 border-[#16A34A] pl-2 mb-3">Fasilitas Kesehatan</p>
                </div>

                {/* Faskes Tingkat */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Faskes Tingkat 1/2/3
                  </label>
                  <select
                    value={form.faskes_tk}
                    onChange={(e) => setForm({ ...form, faskes_tk: e.target.value })}
                    className="w-full px-3.5 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-bold transition-all cursor-pointer"
                  >
                    <option value="">-- Pilih --</option>
                    <option value="Tingkat 1">Tingkat 1</option>
                    <option value="Tingkat 2">Tingkat 2</option>
                    <option value="Tingkat 3">Tingkat 3</option>
                  </select>
                </div>

                {/* Lokasi Faskes */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Lokasi Faskes
                  </label>
                  <div className="relative">
                    <Building2 size={15} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
                    <input
                      type="text"
                      placeholder="Nama / Lokasi Klinik atau RS Faskes"
                      value={form.faskes_location}
                      onChange={(e) => setForm({ ...form, faskes_location: e.target.value })}
                      className="w-full pl-10 pr-4 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-medium transition-all"
                    />
                  </div>
                </div>

                {/* Blank space for alignment */}
                <div className="hidden md:block"></div>

                {/* Data Kendaraan Section */}
                <div className="md:col-span-2 pt-3 border-t border-gray-100">
                  <p className="text-[12.5px] font-bold text-gray-700 uppercase tracking-wider border-l-2 border-[#16A34A] pl-2 mb-1">Data Kendaraan Staf</p>
                  <p className="text-[11px] text-gray-400 mb-3">Masukkan plat nomor kendaraan Anda (maksimal 2 motor dan 2 mobil).</p>
                </div>

                {/* Motor 1 */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Motor 1
                  </label>
                  <div className="relative">
                    <Car size={15} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
                    <input
                      type="text"
                      placeholder="Contoh: BL 1234 AA"
                      maxLength={15}
                      value={form.motor_plate_1}
                      onChange={(e) => setForm({ ...form, motor_plate_1: e.target.value })}
                      className="w-full pl-10 pr-4 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-medium transition-all"
                    />
                  </div>
                </div>

                {/* Motor 2 */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Motor 2
                  </label>
                  <div className="relative">
                    <Car size={15} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
                    <input
                      type="text"
                      placeholder="Contoh: BL 5678 BB"
                      maxLength={15}
                      value={form.motor_plate_2}
                      onChange={(e) => setForm({ ...form, motor_plate_2: e.target.value })}
                      className="w-full pl-10 pr-4 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-medium transition-all"
                    />
                  </div>
                </div>

                {/* Mobil 1 */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Mobil 1
                  </label>
                  <div className="relative">
                    <Car size={15} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
                    <input
                      type="text"
                      placeholder="Contoh: B 9999 XX"
                      maxLength={15}
                      value={form.car_plate_1}
                      onChange={(e) => setForm({ ...form, car_plate_1: e.target.value })}
                      className="w-full pl-10 pr-4 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-medium transition-all"
                    />
                  </div>
                </div>

                {/* Mobil 2 */}
                <div className="space-y-1.5">
                  <label className="block text-[11.5px] font-bold text-gray-700 uppercase tracking-wider">
                    Mobil 2
                  </label>
                  <div className="relative">
                    <Car size={15} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
                    <input
                      type="text"
                      placeholder="Contoh: B 8888 YY"
                      maxLength={15}
                      value={form.car_plate_2}
                      onChange={(e) => setForm({ ...form, car_plate_2: e.target.value })}
                      className="w-full pl-10 pr-4 py-2.5 border border-gray-200 rounded-xl text-[13px] bg-gray-50 focus:outline-none focus:border-[#16A34A] focus:bg-white focus:ring-2 focus:ring-[#16A34A]/15 text-gray-800 font-medium transition-all"
                    />
                  </div>
                </div>
              </div>{/* end foto grid item */}

              {/* Sisa form — hanya bisa diisi setelah foto diunggah */}
              <div className={`relative transition-all duration-300 ${ !photoReady ? 'pointer-events-none' : '' }`}>
                {/* Overlay blur jika foto belum ada */}
                {!photoReady && (
                  <div className="absolute inset-0 z-10 rounded-2xl bg-white/80 backdrop-blur-[2px] flex flex-col items-center justify-center gap-2">
                    <div className="bg-white border border-gray-200 shadow-md rounded-2xl px-5 py-4 text-center">
                      <p className="text-[13px] font-bold text-gray-700">Unggah foto profil terlebih dahulu</p>
                      <p className="text-[11.5px] text-gray-400 mt-1">Form akan terbuka setelah foto berhasil diunggah</p>
                      <label className="mt-3 inline-flex items-center gap-1.5 px-4 py-2 bg-[#16A34A] hover:bg-[#0d9240] text-white rounded-xl text-[12px] font-bold cursor-pointer transition-colors">
                        <Plus size={13} /> Unggah Foto
                        <input type="file" accept="image/jpeg,image/jpg,image/png" onChange={handlePhotoChange} className="hidden" />
                      </label>
                    </div>
                  </div>
                )}

                {/* placeholder agar overlay punya tinggi minimum */}
                <div className="min-h-[200px]" />
              </div>{/* end form body wrapper */}


              <div className="pt-3 flex gap-3">
                {onBack && (
                  <button
                    type="button"
                    onClick={onBack}
                    className="flex-1 py-3 border border-gray-200 text-gray-600 font-bold rounded-xl text-[13px] hover:bg-gray-50 transition-colors cursor-pointer"
                  >
                    Batal
                  </button>
                )}
                <button
                  type="submit"
                  disabled={submitting || !photoReady}
                  className="flex-1 py-3 bg-[#16A34A] hover:bg-[#0d9240] text-white font-bold rounded-xl text-[13px] shadow-md shadow-green-200 transition-all disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-2 cursor-pointer active:scale-98"
                >
                  {submitting ? (
                    <>
                      <span className="w-4 h-4 border-2 border-white/30 border-t-white rounded-full animate-spin" />
                      <span>{isEditMode ? 'Mengirim Perbaikan...' : 'Mengirim Pengajuan...'}</span>
                    </>
                  ) : !photoReady ? (
                    'Unggah foto dulu untuk melanjutkan'
                  ) : (
                    isEditMode ? 'Kirim Perbaikan Data' : 'Kirim Formulir Pendaftaran'
                  )}
                </button>
              </div>
            </form>
          ) : (
            <div className="space-y-6 text-center animate-fade-in">
              <div className="w-16 h-16 bg-emerald-50 text-[#16A34A] rounded-full flex items-center justify-center mx-auto border-2 border-emerald-100 shadow-sm">
                <CheckCircle2 size={32} />
              </div>

              <div>
                <h2 className="text-[18px] font-bold text-gray-900">
                  {isEditMode ? 'Revisi Pengajuan Berhasil Terkirim!' : 'Pengajuan Berhasil Dikirim!'}
                </h2>
                <p className="text-[12.5px] text-gray-500 mt-1 max-w-md mx-auto">
                  Terima kasih, <strong>{successData.name}</strong>. {isEditMode ? 'Perbaikan data Anda telah tersimpan dan status kembali Pending untuk segera diverifikasi ulang oleh admin.' : 'Formulir onboarding pegawai Anda telah masuk ke dalam draf antrean admin RSUCL.'}
                </p>
              </div>

              {/* Reference Box */}
              <div className="bg-gradient-to-br from-slate-900 to-slate-800 text-white p-5 rounded-2xl space-y-3.5 shadow-lg max-w-md mx-auto">
                <div className="space-y-1">
                  <p className="text-[10px] font-bold text-slate-400 uppercase tracking-wider">
                    Nomor Referensi Pendaftaran Anda
                  </p>
                  <div className="flex items-center justify-between bg-slate-950/70 p-3.5 rounded-xl border border-slate-700">
                    <span className="font-mono text-xl font-bold tracking-wider text-emerald-400">
                      {successData.registration_number}
                    </span>
                    <button
                      type="button"
                      onClick={() => copyRegNumber(successData.registration_number)}
                      className="flex items-center gap-1.5 px-3 py-1.5 bg-[#16A34A] hover:bg-[#0d9240] text-white rounded-lg text-[11px] font-bold transition-all cursor-pointer active:scale-95"
                    >
                      {copiedReg ? <Check size={13} /> : <Copy size={13} />}
                      <span>{copiedReg ? 'Tersalin' : 'Salin'}</span>
                    </button>
                  </div>
                </div>

                {/* Warning box mencolok agar tidak lupa ss / simpan */}
                <div className="bg-amber-500/15 border border-amber-500/30 p-3 rounded-xl text-left text-amber-200 text-[10.5px] leading-relaxed">
                  <strong>PENTING / HARAP DIINGAT:</strong> Silakan screenshot layar ini atau catat/salin Nomor Referensi di atas. Jika Anda kehilangan nomor referensi ini, Anda <strong>tidak akan bisa</strong> mengecek status persetujuan atau melihat password akun Anda nantinya!
                </div>
              </div>

              <div className="pt-2 flex flex-col sm:flex-row gap-3 justify-center max-w-md mx-auto">
                {onGoToCheckStatus && (
                  <button
                    type="button"
                    onClick={() => onGoToCheckStatus(successData.registration_number)}
                    className="flex-1 py-3 bg-[#16A34A] hover:bg-[#0d9240] text-white font-bold rounded-xl text-[13px] shadow-sm transition-all cursor-pointer active:scale-98 flex items-center justify-center gap-2"
                  >
                    <Search size={15} /> Cek Status Pengajuan Ini
                  </button>
                )}
              </div>
            </div>
          )}
        </div>

      </div>
    </div>
  );
}
