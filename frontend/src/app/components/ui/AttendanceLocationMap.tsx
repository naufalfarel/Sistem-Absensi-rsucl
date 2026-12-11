import { useEffect, useState } from "react";
import { ExternalLink, Loader2, MapPin, Navigation } from "lucide-react";
import {
  Circle,
  MapContainer,
  Marker,
  Popup,
  TileLayer,
  useMap,
} from "react-leaflet";
import L from "leaflet";
import "leaflet/dist/leaflet.css";
import {
  attendanceApi,
  AttendanceRecord,
  ReverseGeocodeResult,
  settingApi,
} from "../../../services/api";

// Perbaiki URL ikon default Leaflet pada bundler Vite agar pin tetap tampil normal
delete (L.Icon.Default.prototype as unknown as Record<string, unknown>)
  ._getIconUrl;
L.Icon.Default.mergeOptions({
  iconRetinaUrl:
    "https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/images/marker-icon-2x.png",
  iconUrl:
    "https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/images/marker-icon.png",
  shadowUrl:
    "https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/images/marker-shadow.png",
});

const hospIcon = L.divIcon({
  html: `<div style="background:#16A34A;border:2px solid #0d9240;border-radius:50% 50% 50% 0;width:28px;height:28px;transform:rotate(-45deg);display:flex;align-items:center;justify-content:center;box-shadow:0 2px 8px rgba(22,163,74,0.5)">
           <span style="transform:rotate(45deg);color:white;font-size:11px;font-weight:bold">RS</span>
         </div>`,
  className: "",
  iconSize: [28, 28],
  iconAnchor: [14, 28],
  popupAnchor: [0, -30],
});

const staffCheckinIcon = L.divIcon({
  html: `<div style="background:#16A34A;border:2px solid #15803D;border-radius:50%;width:24px;height:24px;display:flex;align-items:center;justify-content:center;box-shadow:0 2px 8px rgba(22,163,74,0.5)">
           <div style="width:10px;height:10px;background:white;border-radius:50%"></div>
         </div>`,
  className: "",
  iconSize: [24, 24],
  iconAnchor: [12, 12],
  popupAnchor: [0, -15],
});

const staffCheckoutIcon = L.divIcon({
  html: `<div style="background:#2563EB;border:2px solid #1D4ED8;border-radius:50%;width:24px;height:24px;display:flex;align-items:center;justify-content:center;box-shadow:0 2px 8px rgba(37,99,235,0.5)">
           <div style="width:10px;height:10px;background:white;border-radius:50%"></div>
         </div>`,
  className: "",
  iconSize: [24, 24],
  iconAnchor: [12, 12],
  popupAnchor: [0, -15],
});

interface HospitalGeo {
  lat: number;
  lng: number;
  radius: number;
}

const DEFAULT_HOSPITAL_GEO: HospitalGeo = {
  lat: 5.552740480177099,
  lng: 95.33486560781716,
  radius: 100,
};

let cachedHospitalGeo: HospitalGeo | null = null;
let hospitalGeoPromise: Promise<HospitalGeo> | null = null;

const reverseGeoCache = new Map<string, ReverseGeocodeResult | null>();
const reverseGeoInFlight = new Map<string, Promise<ReverseGeocodeResult | null>>();

/**
 * Mengonversi nilai koordinat (angka atau string desimal dari MySQL) menjadi number valid.
 */
export function toCoordNumber(value: unknown): number | null {
  if (value === null || value === undefined || value === "") {
    return null;
  }
  const num = Number(value);
  return Number.isFinite(num) ? num : null;
}

/**
 * Membangun tautan Google Maps langsung ke titik koordinat pegawai.
 */
export function buildGoogleMapsUrl(lat: number, lng: number): string {
  return `https://www.google.com/maps?q=${lat},${lng}`;
}

async function fetchHospitalGeoOnce(): Promise<HospitalGeo> {
  if (cachedHospitalGeo) {
    return cachedHospitalGeo;
  }
  if (!hospitalGeoPromise) {
    hospitalGeoPromise = settingApi
      .get()
      .then((res) => {
        if (res.success && res.data) {
          const lat = parseFloat(
            res.data.hospital_latitude || res.data.hospital_lat || "",
          );
          const lng = parseFloat(
            res.data.hospital_longitude || res.data.hospital_lng || "",
          );
          const rad = parseFloat(
            res.data.attendance_radius_meters || res.data.gps_radius || "",
          );
          cachedHospitalGeo = {
            lat: Number.isFinite(lat) ? lat : DEFAULT_HOSPITAL_GEO.lat,
            lng: Number.isFinite(lng) ? lng : DEFAULT_HOSPITAL_GEO.lng,
            radius:
              Number.isFinite(rad) && rad > 0
                ? rad
                : DEFAULT_HOSPITAL_GEO.radius,
          };
          return cachedHospitalGeo;
        }
        return DEFAULT_HOSPITAL_GEO;
      })
      .catch(() => DEFAULT_HOSPITAL_GEO);
  }
  return hospitalGeoPromise;
}

async function resolveAreaName(
  lat: number,
  lng: number,
): Promise<ReverseGeocodeResult | null> {
  const key = `${lat.toFixed(4)},${lng.toFixed(4)}`;
  if (reverseGeoCache.has(key)) {
    return reverseGeoCache.get(key) ?? null;
  }

  const existingPromise = reverseGeoInFlight.get(key);
  if (existingPromise) {
    return existingPromise;
  }

  const promise = attendanceApi
    .locationName(lat, lng)
    .then((res) => {
      const value = res.success && res.data?.area_name ? res.data : null;
      if (value) {
        reverseGeoCache.set(key, value);
      }
      return value;
    })
    .catch(() => null)
    .finally(() => {
      reverseGeoInFlight.delete(key);
    });

  reverseGeoInFlight.set(key, promise);
  return promise;
}

function FitMapBounds({
  inLat,
  inLng,
  outLat,
  outLng,
}: {
  inLat: number | null;
  inLng: number | null;
  outLat: number | null;
  outLng: number | null;
}) {
  const map = useMap();

  useEffect(() => {
    const points: Array<[number, number]> = [];
    if (inLat !== null && inLng !== null) points.push([inLat, inLng]);
    if (outLat !== null && outLng !== null) points.push([outLat, outLng]);

    if (points.length >= 2) {
      const lats = points.map((p) => p[0]);
      const lngs = points.map((p) => p[1]);
      const spread =
        Math.max(...lats) -
        Math.min(...lats) +
        (Math.max(...lngs) - Math.min(...lngs));
      if (spread > 0.00015) {
        map.fitBounds(points, { padding: [36, 36], maxZoom: 16 });
        return;
      }
    }
    if (points.length >= 1) {
      map.setView(points[0], 16);
    }
  }, [map, inLat, inLng, outLat, outLng]);

  return null;
}

interface LocationPointRowProps {
  label: string;
  badgeClass: string;
  lat: number;
  lng: number;
  distanceMeters?: number | null;
  areaInfo: ReverseGeocodeResult | null;
  loadingArea: boolean;
}

function LocationPointRow({
  label,
  badgeClass,
  lat,
  lng,
  distanceMeters,
  areaInfo,
  loadingArea,
}: LocationPointRowProps) {
  return (
    <div className="bg-white rounded-xl border border-slate-200 p-2.5 space-y-1.5">
      <div className="flex items-center justify-between gap-2 flex-wrap">
        <span
          className={`text-[10px] font-bold px-2 py-0.5 rounded-full ${badgeClass}`}
        >
          {label}
        </span>
        <a
          href={buildGoogleMapsUrl(lat, lng)}
          target="_blank"
          rel="noopener noreferrer"
          className="inline-flex items-center gap-1 text-[10.5px] font-bold text-[#16A34A] hover:text-[#15803D] hover:underline"
        >
          <ExternalLink size={11} /> Buka Maps
        </a>
      </div>

      <div className="text-[11.5px] font-semibold text-slate-800 flex items-start gap-1.5">
        <Navigation
          size={12}
          className="text-slate-400 shrink-0 mt-0.5"
        />
        {loadingArea ? (
          <span className="inline-flex items-center gap-1 text-slate-400 font-normal">
            <Loader2 size={11} className="animate-spin" /> Mencari nama wilayah...
          </span>
        ) : areaInfo?.area_name ? (
          <span title={areaInfo.full_address || areaInfo.area_name}>
            {areaInfo.area_name}
          </span>
        ) : (
          <span className="text-slate-400 font-normal">
            Nama wilayah tidak tersedia (buka Maps untuk detail)
          </span>
        )}
      </div>

      <div className="flex items-center justify-between text-[10.5px] text-slate-500 font-mono">
        <span>
          {lat.toFixed(6)}, {lng.toFixed(6)}
        </span>
        {distanceMeters !== null && distanceMeters !== undefined && (
          <span className="font-sans font-semibold text-slate-600">
            ~{Math.round(distanceMeters)}m dari RSUCL
          </span>
        )}
      </div>
    </div>
  );
}

interface AttendanceLocationMapProps {
  record: AttendanceRecord;
  hospitalLat?: number;
  hospitalLng?: number;
  hospitalRadius?: number;
}

/**
 * Menampilkan peta interaktif Leaflet, koordinat GPS masuk/pulang, tautan Google Maps,
 * serta nama wilayah hasil reverse-geocoding untuk modal Riwayat Admin & PJ Bagian.
 */
export function AttendanceLocationMap({
  record,
  hospitalLat,
  hospitalLng,
  hospitalRadius,
}: AttendanceLocationMapProps) {
  const [hospGeo, setHospGeo] = useState<HospitalGeo>(() => ({
    lat: hospitalLat ?? cachedHospitalGeo?.lat ?? DEFAULT_HOSPITAL_GEO.lat,
    lng: hospitalLng ?? cachedHospitalGeo?.lng ?? DEFAULT_HOSPITAL_GEO.lng,
    radius:
      hospitalRadius ??
      cachedHospitalGeo?.radius ??
      DEFAULT_HOSPITAL_GEO.radius,
  }));

  const [inArea, setInArea] = useState<ReverseGeocodeResult | null>(null);
  const [outArea, setOutArea] = useState<ReverseGeocodeResult | null>(null);
  const [loadingInArea, setLoadingInArea] = useState(false);
  const [loadingOutArea, setLoadingOutArea] = useState(false);

  const inLat = toCoordNumber(record.checkin_latitude ?? record.latitude);
  const inLng = toCoordNumber(record.checkin_longitude ?? record.longitude);
  const outLat = toCoordNumber(record.checkout_latitude);
  const outLng = toCoordNumber(record.checkout_longitude);

  const hasCheckinGps = inLat !== null && inLng !== null;
  const hasCheckoutGps = outLat !== null && outLng !== null;
  const hasGps = hasCheckinGps || hasCheckoutGps;

  const isSameAsCheckin =
    hasCheckinGps &&
    hasCheckoutGps &&
    Math.abs(outLat - inLat) < 0.0002 &&
    Math.abs(outLng - inLng) < 0.0002;

  useEffect(() => {
    if (
      hospitalLat !== undefined &&
      hospitalLng !== undefined &&
      hospitalRadius !== undefined
    ) {
      setHospGeo({
        lat: hospitalLat,
        lng: hospitalLng,
        radius: hospitalRadius,
      });
      return;
    }

    let cancelled = false;
    fetchHospitalGeoOnce().then((geo) => {
      if (!cancelled) {
        setHospGeo(geo);
      }
    });
    return () => {
      cancelled = true;
    };
  }, [hospitalLat, hospitalLng, hospitalRadius]);

  useEffect(() => {
    let cancelled = false;

    if (hasCheckinGps) {
      const key = `${inLat.toFixed(4)},${inLng.toFixed(4)}`;
      if (reverseGeoCache.has(key)) {
        const cached = reverseGeoCache.get(key) ?? null;
        setInArea(cached);
        if (isSameAsCheckin) {
          setOutArea(cached);
        }
        setLoadingInArea(false);
      } else {
        setInArea(null);
        setLoadingInArea(true);
        resolveAreaName(inLat, inLng)
          .then((res) => {
            if (!cancelled) {
              setInArea(res);
              if (isSameAsCheckin) {
                setOutArea(res);
              }
            }
          })
          .finally(() => {
            if (!cancelled) {
              setLoadingInArea(false);
            }
          });
      }
    } else {
      setInArea(null);
      setLoadingInArea(false);
    }

    if (hasCheckoutGps && !isSameAsCheckin) {
      const key = `${outLat.toFixed(4)},${outLng.toFixed(4)}`;
      if (reverseGeoCache.has(key)) {
        setOutArea(reverseGeoCache.get(key) ?? null);
        setLoadingOutArea(false);
      } else {
        setOutArea(null);
        setLoadingOutArea(true);
        resolveAreaName(outLat, outLng)
          .then((res) => {
            if (!cancelled) {
              setOutArea(res);
            }
          })
          .finally(() => {
            if (!cancelled) {
              setLoadingOutArea(false);
            }
          });
      }
    } else if (!hasCheckoutGps) {
      setOutArea(null);
      setLoadingOutArea(false);
    }

    return () => {
      cancelled = true;
    };
  }, [hasCheckinGps, hasCheckoutGps, inLat, inLng, outLat, outLng, isSameAsCheckin]);

  const activeLat = inLat ?? outLat ?? hospGeo.lat;
  const activeLng = inLng ?? outLng ?? hospGeo.lng;
  const isDinas =
    record.shift_type === "dinas_luar" || Boolean(record.is_dinas_luar);
  const isGeofenceOk = isDinas || record.is_within_geofence;

  const primaryLat = inLat ?? outLat;
  const primaryLng = inLng ?? outLng;
  const primaryDistance =
    record.checkin_distance_meters ?? record.checkout_distance_meters;
  const accuracyNum = toCoordNumber(record.accuracy);

  return (
    <div className="space-y-3 p-4 bg-[#F8FAFC] rounded-2xl border border-slate-200 text-left">
      <div className="flex items-center justify-between gap-2 flex-wrap">
        <p className="text-[11px] font-bold text-slate-700 uppercase tracking-wider flex items-center gap-1.5">
          <MapPin size={14} className="text-[#16A34A]" /> Peta & Lokasi GPS Absensi
        </p>
        {hasGps && (
          <span
            className={`text-[10.5px] font-bold px-2.5 py-0.5 rounded-full border ${
              isDinas
                ? "bg-purple-50 text-purple-700 border-purple-200"
                : isGeofenceOk
                  ? "bg-emerald-50 text-emerald-700 border-emerald-200"
                  : "bg-rose-50 text-rose-700 border-rose-200"
            }`}
          >
            {isDinas
              ? "Dinas Luar (Bebas GPS)"
              : isGeofenceOk
                ? "✓ Dalam Area Geofence"
                : "Di Luar Area Geofence"}
          </span>
        )}
      </div>

      {hasGps ? (
        <>
          <div
            className="rounded-2xl overflow-hidden border border-slate-200 shadow-xs h-48 w-full relative"
            style={{ isolation: "isolate" }}
          >
            <MapContainer
              key={`${record.id ?? "rec"}-${record.date}-${activeLat}-${activeLng}`}
              center={[activeLat, activeLng]}
              zoom={16}
              style={{ height: "100%", width: "100%" }}
              zoomControl={false}
              attributionControl={false}
            >
              <TileLayer url="https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png" />
              <FitMapBounds inLat={inLat} inLng={inLng} outLat={outLat} outLng={outLng} />

              <Circle
                center={[hospGeo.lat, hospGeo.lng]}
                radius={hospGeo.radius}
                pathOptions={{
                  color: isGeofenceOk ? "#16A34A" : "#DC2626",
                  fillColor: isGeofenceOk ? "#16A34A" : "#DC2626",
                  fillOpacity: 0.08,
                  weight: 2,
                  dashArray: "6 4",
                }}
              />

              <Marker position={[hospGeo.lat, hospGeo.lng]} icon={hospIcon}>
                <Popup>
                  <span className="text-[12px] font-bold">
                    RSUCL (Pusat Geofence)
                  </span>
                </Popup>
              </Marker>

              {hasCheckinGps && (
                <Marker position={[inLat, inLng]} icon={staffCheckinIcon}>
                  <Popup>
                    <div className="text-[11.5px] font-sans space-y-0.5">
                      <div>
                        <strong>{record.employee?.name ?? "Pegawai"}</strong>{" "}
                        (Masuk)
                      </div>
                      <div>
                        Jam:{" "}
                        {record.check_in
                          ? `${record.check_in.substring(0, 5)} WIB`
                          : "-"}
                      </div>
                      {inArea?.area_name && (
                        <div className="text-slate-600">{inArea.area_name}</div>
                      )}
                    </div>
                  </Popup>
                </Marker>
              )}

              {hasCheckoutGps && (
                <Marker position={[outLat, outLng]} icon={staffCheckoutIcon}>
                  <Popup>
                    <div className="text-[11.5px] font-sans space-y-0.5">
                      <div>
                        <strong>{record.employee?.name ?? "Pegawai"}</strong>{" "}
                        (Pulang)
                      </div>
                      <div>
                        Jam:{" "}
                        {record.check_out
                          ? `${record.check_out.substring(0, 5)} WIB`
                          : "-"}
                      </div>
                      {(isSameAsCheckin ? inArea?.area_name : outArea?.area_name) && (
                        <div className="text-slate-600">
                          {isSameAsCheckin
                            ? inArea?.area_name
                            : outArea?.area_name}
                        </div>
                      )}
                    </div>
                  </Popup>
                </Marker>
              )}
            </MapContainer>
          </div>

          <div className="space-y-2">
            {hasCheckinGps && (
              <LocationPointRow
                label="Lokasi Masuk (Check-In)"
                badgeClass="bg-emerald-50 text-emerald-700 border border-emerald-200"
                lat={inLat}
                lng={inLng}
                distanceMeters={record.checkin_distance_meters}
                areaInfo={inArea}
                loadingArea={loadingInArea}
              />
            )}

            {hasCheckoutGps && (
              <LocationPointRow
                label="Lokasi Pulang (Check-Out)"
                badgeClass="bg-blue-50 text-blue-700 border border-blue-200"
                lat={outLat}
                lng={outLng}
                distanceMeters={record.checkout_distance_meters}
                areaInfo={isSameAsCheckin ? inArea : outArea}
                loadingArea={isSameAsCheckin ? loadingInArea : loadingOutArea}
              />
            )}
          </div>
        </>
      ) : (
        <div className="p-4 bg-white border border-dashed border-slate-200 rounded-2xl text-center text-slate-400 text-[11.5px]">
          <MapPin size={22} className="mx-auto mb-1 opacity-40 text-slate-400" />
          <span>Koordinat GPS tidak terekam pada absensi ini.</span>
        </div>
      )}

      <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 text-[11px]">
        <div className="bg-white p-2.5 rounded-xl border border-slate-200">
          <span className="text-[9px] text-slate-400 font-bold uppercase block">
            Latitude
          </span>
          <span className="font-bold text-slate-800 font-mono">
            {primaryLat !== null ? `${primaryLat.toFixed(6)}°` : "-"}
          </span>
        </div>
        <div className="bg-white p-2.5 rounded-xl border border-slate-200">
          <span className="text-[9px] text-slate-400 font-bold uppercase block">
            Longitude
          </span>
          <span className="font-bold text-slate-800 font-mono">
            {primaryLng !== null ? `${primaryLng.toFixed(6)}°` : "-"}
          </span>
        </div>
        <div className="bg-white p-2.5 rounded-xl border border-slate-200">
          <span className="text-[9px] text-slate-400 font-bold uppercase block">
            Akurasi GPS
          </span>
          <span className="font-bold text-slate-800 font-mono">
            {accuracyNum !== null ? `±${Math.round(accuracyNum)}m` : "-"}
          </span>
        </div>
        <div className="bg-white p-2.5 rounded-xl border border-slate-200">
          <span className="text-[9px] text-slate-400 font-bold uppercase block">
            Jarak RSUCL
          </span>
          <span className="font-bold text-slate-800 font-mono">
            {primaryDistance !== null && primaryDistance !== undefined
              ? `~${Math.round(primaryDistance)}m`
              : isDinas
                ? "Dinas Luar"
                : "-"}
          </span>
        </div>
      </div>
    </div>
  );
}
