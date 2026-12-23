import { AttendanceCorrections } from './AttendanceCorrections';
import { ClockAlert } from 'lucide-react';
import { useState, useEffect } from 'react';
import { Home, MapPin, History, Bell, User, LogOut, Menu, X, BookOpen, Clock, FileText, Calendar, ShieldAlert } from 'lucide-react';
import { useAuth } from '../../context/AuthContext';
import logoImg from '../../imports/fa46c1c7-c01d-47c1-9cb0-9ab5874c3cfd_130x130.jpeg';
import { DashboardHome } from './DashboardHome';
import { AttendancePage } from './AttendancePage';
import { HistoryPage } from './HistoryPage';
import { NotificationsPage } from './NotificationsPage';
import { ProfilePage } from './ProfilePage';
import { GuidePage } from './GuidePage';
import { OvertimeRequestPage } from './OvertimeRequestPage';
import { LeaveRequestPage } from './LeaveRequestPage';
import AssignmentLetterPage from './AssignmentLetterPage';
import { EmployeeSchedulePage } from './EmployeeSchedulePage';
import { ResignationRequestPage } from './ResignationRequestPage';
import { DisciplinaryPage } from './DisciplinaryPage';
import { ErrorBoundary } from './ui/ErrorBoundary';
import { notificationApi, settingApi } from '../../services/api';

// Tipe union untuk mendefinisikan tab navigasi yang valid pada dashboard karyawan
type Tab = 'corrections' | 'dashboard' | 'attendance' | 'history' | 'notifications' | 'profile' | 'guide' | 'overtime' | 'leave' | 'assignment' | 'schedule' | 'resignation' | 'disciplinary';

/**
 * Interface properti untuk komponen EmployeeApp.
 */
interface EmployeeAppProps {
  // Callback untuk logout
  onLogout: () => void;
  // Objek data profil karyawan yang sedang login
  employee?: { name: string; pos: string; dept: string; nik_ktp: string; username: string } | null;
}

/**
 * Layang Utama Panel Karyawan (EmployeeApp) — Sistem Absensi RSUCL
 * 
 * Mengelola sidebar navigasi desktop, menu hamburger mobile, bottom navbar mobile,
 * polling notifikasi berkala, serta melakukan rendering dinamis halaman/tab yang dipilih.
 */
export function EmployeeApp({ onLogout }: EmployeeAppProps) {
  const { user, logoUrl } = useAuth();
  
  // State untuk melacak tab aktif
  const [activeTab, setActiveTab] = useState<Tab>(() => {
    return (localStorage.getItem("employee_active_tab") as Tab) || 'dashboard';
  });

  useEffect(() => {
    localStorage.setItem("employee_active_tab", activeTab);
  }, [activeTab]);
  
  // State drawer sidebar pada tampilan mobile
  const [sidebarOpen, setSidebarOpen] = useState(false);
  
  // State jam realtime untuk di mobile top-bar
  const [time, setTime] = useState(new Date());
  
  // State jumlah notifikasi belum dibaca (untuk diletakkan di badge)
  const [unreadNotifications, setUnreadNotifications] = useState(0);
  
  // State pembantu untuk mengarahkan rute profil langsung membuka modal cuti
  const [profileInitialSection, setProfileInitialSection] = useState<'profile' | 'leave' | undefined>(undefined);
  const [profileInitialOpenModal, setProfileInitialOpenModal] = useState<boolean | undefined>(undefined);

  /**
   * Mengubah tab navigasi aktif sekaligus membersihkan state bypass profil jika ada.
   */
  const handleTabChange = (tab: Tab) => {
    setProfileInitialSection(undefined);
    setProfileInitialOpenModal(undefined);
    setActiveTab(tab);
  };

  /**
   * Mengambil jumlah notifikasi yang belum dibaca dari API Laravel.
   */
  const fetchUnreadCount = async () => {
    try {
      const res = await notificationApi.list();
      if (res.success) {
        setUnreadNotifications(res.data.unread_count);
      }
    } catch (err) {
      console.error('Error fetching unread count:', err);
    }
  };

  const [enableOvertime, setEnableOvertime] = useState(true);

  useEffect(() => {
    settingApi.get().then(res => {
      if (res.success && res.data.enable_overtime_feature !== undefined) {
        setEnableOvertime(String(res.data.enable_overtime_feature) === '1');
      }
    });
  }, []);

  // Efek polling untuk sinkronisasi notifikasi belum dibaca setiap 20 detik
  useEffect(() => {
    fetchUnreadCount();
    const interval = setInterval(fetchUnreadCount, 20000);
    return () => clearInterval(interval);
  }, []);

  // Efek interval penunjuk jam menit di top-bar mobile
  useEffect(() => {
    const t = setInterval(() => setTime(new Date()), 1000);
    return () => clearInterval(t);
  }, []);

  // Item Navigasi Menu Utama
  const mainNavItems: { id: Tab; icon: typeof Home; label: string; badge?: number }[] = [
    { id: 'dashboard',     icon: Home,     label: 'Beranda' },
    { id: 'attendance',    icon: MapPin,   label: 'Absen' },
    { id: 'history',       icon: History,  label: 'Riwayat Absen' },
    { id: 'schedule',      icon: Calendar, label: 'Jadwal Shift' },
    { id: 'notifications', icon: Bell,     label: 'Notifikasi', badge: unreadNotifications },
    { id: 'disciplinary',  icon: ShieldAlert, label: 'Sanksi Disiplin' },
    { id: 'profile',       icon: User,     label: 'Profil Saya' },
    { id: 'guide',         icon: BookOpen, label: 'Panduan App' },
  ];

  // Item Navigasi Menu Pengajuan
  const proposalNavItems: { id: Tab; icon: typeof Home; label: string; badge?: number }[] = [
    { id: 'corrections', icon: ClockAlert, label: 'Lupa Absen' },
    { id: 'leave',      icon: FileText,   label: 'Pengajuan Cuti & Sakit' },
    ...(enableOvertime ? [{ id: 'overtime' as Tab,   icon: Clock as any,      label: 'Pengajuan Lembur' }] : []),
    { id: 'assignment', icon: FileText,   label: 'Pengajuan Surat Tugas' },
    { id: 'resignation',icon: ShieldAlert as any, label: 'Pengajuan Resign' },
  ];

  const timeStr = time.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });

  const renderPage = () => {
    switch (activeTab) {
      case 'corrections': return <AttendanceCorrections key="personal" mode="personal" />;
      case 'dashboard': 
        return (
          <DashboardHome 
            onNavigate={(tab) => {
              if (tab === 'profile-leave') {
                handleTabChange('leave');
              } else {
                handleTabChange(tab as Tab);
              }
            }} 
          />
        );
      case 'attendance': return <ErrorBoundary><AttendancePage /></ErrorBoundary>;
      case 'history': return <HistoryPage onCorrection={() => handleTabChange('corrections')} />;
      case 'schedule': return <EmployeeSchedulePage />;
      case 'leave': return <LeaveRequestPage onBack={() => handleTabChange('dashboard')} />;
      case 'overtime': return <OvertimeRequestPage />;
      case 'assignment': return <AssignmentLetterPage />;
      case 'resignation': return <ResignationRequestPage user={{ id: user?.id || 0, name: user?.name || 'Staf', username: user?.username || '', nik_ktp: user?.nik_ktp || '', department: user?.department, position: user?.position, role: user?.role }} onBack={() => handleTabChange('dashboard')} />;
      case 'notifications': return <NotificationsPage onUpdateCount={fetchUnreadCount} onNavigate={(tab) => handleTabChange(tab as Tab)} userRole="employee" />;
      case 'profile': 
        return (
          <ProfilePage 
            onLogout={onLogout} 
            initialSection={profileInitialSection}
            initialOpenModal={profileInitialOpenModal}
            onNavigateToLeave={() => handleTabChange('leave')}
            onResetInitials={() => {
              setProfileInitialSection(undefined);
              setProfileInitialOpenModal(undefined);
            }}
          />
        );
      case 'guide': return <GuidePage />;
      case 'disciplinary': return <DisciplinaryPage />;
    }
  };

  const SidebarContent = ({ mobile }: { mobile?: boolean }) => (
    <div className="app-sidebar flex flex-col h-full bg-white">
      {/* Logo */}
      <div className="px-5 pt-5 pb-4 border-b border-gray-100">
        <div className="flex items-center gap-3">
          {logoUrl !== 'none' && (
            <div className="w-9 h-9 rounded-xl bg-white flex items-center justify-center border border-gray-100 shadow-sm flex-shrink-0 overflow-hidden">
              <img src={logoUrl || logoImg} alt="Logo RSUCL" className="w-8 h-8 object-contain" />
            </div>
          )}
          <div>
            <p className="text-[13px] font-bold text-gray-900 leading-tight">RSUCL Pegawai</p>
            <p className="text-[10px] text-gray-400 font-medium">Sistem Absensi Digital</p>
          </div>
        </div>
      </div>

      {/* Navigation Groups */}
      <nav className="flex-1 p-3 space-y-4 overflow-y-auto">
        {/* Group 1: Menu Utama */}
        <div className="space-y-0.5">
          <p className="text-[10px] font-extrabold text-gray-400 uppercase tracking-wider px-3 mb-1.5 mt-0.5">Menu Utama</p>
          {mainNavItems.map(item => {
            const isActive = activeTab === item.id;
            return (
              <button
                key={item.id}
                aria-current={isActive ? "page" : undefined}
                onClick={() => { handleTabChange(item.id); if (mobile) setSidebarOpen(false); }}
                className={`w-full flex items-center justify-between px-3 py-2.5 rounded-xl text-[12.5px] transition-all ${
                  isActive
                    ? 'bg-[#16A34A] text-white font-semibold shadow-sm shadow-green-200'
                    : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900 font-medium'
                }`}
              >
                <div className="flex items-center gap-2.5">
                  <item.icon size={16} />
                  <span>{item.label}</span>
                </div>
                {item.badge !== undefined && item.badge > 0 ? (
                  <span className={`text-[10px] font-bold min-w-[18px] min-h-[18px] px-1 rounded-full flex items-center justify-center ${
                    isActive ? 'bg-white/30 text-white' : 'bg-red-100 text-red-600'
                  }`}>
                    {item.badge}
                  </span>
                ) : null}
              </button>
            );
          })}
        </div>

        {/* Group 2: Menu Pengajuan */}
        <div className="space-y-0.5 pt-3 border-t border-gray-100">
          <p className="text-[10px] font-extrabold text-gray-400 uppercase tracking-wider px-3 mb-1.5">Menu Pengajuan</p>
          {proposalNavItems.map(item => {
            const isActive = activeTab === item.id;
            return (
              <button
                key={item.id}
                aria-current={isActive ? "page" : undefined}
                onClick={() => { handleTabChange(item.id); if (mobile) setSidebarOpen(false); }}
                className={`w-full flex items-center justify-between px-3 py-2.5 rounded-xl text-[12.5px] transition-all ${
                  isActive
                    ? 'bg-[#16A34A] text-white font-semibold shadow-sm shadow-green-200'
                    : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900 font-medium'
                }`}
              >
                <div className="flex items-center gap-2.5">
                  <item.icon size={16} />
                  <span>{item.label}</span>
                </div>
                {item.badge !== undefined && item.badge > 0 ? (
                  <span className={`text-[10px] font-bold min-w-[18px] min-h-[18px] px-1 rounded-full flex items-center justify-center ${
                    isActive ? 'bg-white/30 text-white' : 'bg-red-100 text-red-600'
                  }`}>
                    {item.badge}
                  </span>
                ) : null}
              </button>
            );
          })}
        </div>
      </nav>

      {/* Profile Card & Logout (Bottom) */}
      <div className="p-3 border-t border-gray-100 bg-white flex-shrink-0">
        <div className="flex items-center gap-2.5 p-2 rounded-xl hover:bg-gray-50 transition-colors">
          <button
            onClick={() => { handleTabChange('profile'); if (mobile) setSidebarOpen(false); }}
            className="flex items-center gap-2.5 flex-1 min-w-0 text-left focus:outline-none"
          >
            <div className="w-8 h-8 rounded-xl bg-[#16A34A] flex items-center justify-center flex-shrink-0 overflow-hidden shadow-xs">
              {user?.profile_picture ? (
                <img src={user.profile_picture} alt={user.name} className="w-full h-full object-cover" />
              ) : (
                <span className="text-white text-[11px] font-bold">
                  {user?.name?.replace(/^(dr\.|Ns\.|Dr\.)\s*/i, '').charAt(0) || 'U'}
                </span>
              )}
            </div>
            <div className="flex-1 min-w-0">
              <p className="text-[12px] font-semibold text-gray-900 truncate">{user?.name || 'Karyawan'}</p>
              <p className="text-[10px] text-gray-400 truncate">{user?.position || 'Staf'} · {typeof user?.department === 'object' && user?.department !== null ? (user.department as any).name : (user?.department || 'RSUCL')}</p>
            </div>
          </button>
          <button onClick={onLogout} className="text-gray-400 hover:text-red-500 transition-colors flex-shrink-0 p-1" title="Keluar">
            <LogOut size={15} />
          </button>
        </div>
      </div>
    </div>
  );

  const allNavItems = [...mainNavItems, ...proposalNavItems];

  return (
    <div className="rs-app flex h-screen overflow-hidden" style={{ fontFamily: "'Inter', sans-serif" }}>
      {/* Desktop Sidebar */}
      <div className="hidden md:flex w-60 flex-shrink-0 h-full border-r border-gray-100 shadow-sm">
        <div className="w-full">
          <SidebarContent />
        </div>
      </div>

      {/* Mobile Sidebar Overlay */}
      {sidebarOpen && (
        <div className="md:hidden fixed inset-0 z-[9999] flex">
          <div className="absolute inset-0 bg-black/40 backdrop-blur-sm" onClick={() => setSidebarOpen(false)} />
          <div className="relative w-72 h-full shadow-2xl">
            <SidebarContent mobile />
            <button
              onClick={() => setSidebarOpen(false)}
              aria-label="Tutup menu"
              className="app-icon-button absolute top-3 right-3 bg-gray-100 flex items-center justify-center"
            >
              <X size={14} className="text-gray-500" />
            </button>
          </div>
        </div>
      )}

      {/* Main area */}
      <div className="flex-1 flex flex-col min-w-0 overflow-hidden">
        {/* Mobile top bar */}
        <div className="app-header md:hidden bg-white border-b flex items-center justify-between flex-shrink-0">
          <div className="flex items-center gap-2.5">
            <button
              onClick={() => setSidebarOpen(true)}
              aria-label="Buka menu" aria-expanded={sidebarOpen}
              className="app-icon-button bg-gray-100 flex items-center justify-center"
            >
              <Menu size={16} className="text-gray-600" />
            </button>
            <div className="flex items-center gap-2">
              {logoUrl !== 'none' && (
                <div className="w-7 h-7 rounded-lg bg-white border border-gray-100 shadow-sm flex items-center justify-center overflow-hidden">
                  <img src={logoUrl || logoImg} alt="Logo RSUCL" className="w-6 h-6 object-contain" />
                </div>
              )}
              <p className="text-[14px] font-semibold text-gray-900">
                {allNavItems.find(n => n.id === activeTab)?.label}
              </p>
            </div>
          </div>
          <div className="flex items-center gap-2">
            <p className="hidden sm:block text-[12px] font-mono text-gray-500">{timeStr}</p>
            <div className="relative">
              <button
                onClick={() => setActiveTab('notifications')}
                aria-label="Notifikasi"
                className="app-icon-button flex items-center justify-center"
              >
                <Bell size={14} className="text-gray-500" />
              </button>
              {unreadNotifications > 0 && (
                <span className="absolute -top-0.5 -right-0.5 w-3.5 h-3.5 rounded-full bg-red-500 text-white text-[8px] font-bold flex items-center justify-center">
                  {unreadNotifications}
                </span>
              )}
            </div>
          </div>
        </div>

        {/* Page content */}
        <div className="app-main employee-main flex-1 overflow-y-auto pb-20 md:pb-0">
          {renderPage()}
        </div>

        {/* Bottom Nav (mobile) */}
        <div className="app-bottom-nav md:hidden fixed bottom-0 left-0 right-0 bg-white border-t border-gray-200 z-40">
          <div className="flex items-center justify-around px-2 py-1.5 pb-safe">
            {[
              { id: 'dashboard',  icon: Home,     label: 'Beranda' },
              { id: 'attendance', icon: MapPin,   label: 'Absensi' },
              { id: 'leave',      icon: FileText, label: 'Cuti' },
              { id: 'overtime',   icon: Clock,    label: 'Lembur' },
              { id: 'profile',    icon: User,     label: 'Profil' },
            ].map(item => (
              <button
                key={item.id}
                aria-current={activeTab === item.id ? "page" : undefined}
                onClick={() => handleTabChange(item.id as Tab)}
                className={`flex flex-col items-center gap-0.5 px-3 py-1.5 rounded-xl transition-all relative ${
                  activeTab === item.id ? 'text-[#16A34A]' : 'text-gray-400'
                }`}
              >
                <div className={`p-1.5 rounded-xl transition-all ${activeTab === item.id ? 'bg-green-50' : ''}`}>
                  <item.icon size={18} strokeWidth={activeTab === item.id ? 2.5 : 1.8} />
                </div>
                <span className={`text-[10px] font-medium ${activeTab === item.id ? 'text-[#16A34A]' : 'text-gray-400'}`}>
                  {item.label}
                </span>
              </button>
            ))}
          </div>
        </div>
      </div>
    </div>
  );
}
