export const MAX_PROFILE_IMAGE_BYTES = 2 * 1024 * 1024; // 2 MB
export const MAX_RAW_IMAGE_INPUT_BYTES = 25 * 1024 * 1024; // 25 MB batas aman pembacaan browser
export const DEFAULT_AVATAR_MAX_DIMENSION = 800; // px
export const DEFAULT_TARGET_COMPRESSED_BYTES = Math.floor(1.5 * 1024 * 1024); // ~1.5 MB agar aman Base64 +33%
export const DEFAULT_SKIP_COMPRESSION_BYTES = 400 * 1024; // 400 KB

const SAFE_DIRECT_TYPES = new Set(['image/jpeg', 'image/jpg', 'image/png']);
const SUPPORTED_EXTENSIONS = new Set(['jpg', 'jpeg', 'png', 'webp', 'bmp', 'gif']);

export interface CompressImageOptions {
  maxBytes?: number;
  targetBytes?: number;
  maxDimension?: number;
  maxInputBytes?: number;
  skipCompressionThresholdBytes?: number;
}

export interface CompressedImageResult {
  dataUrl: string;
  originalBytes: number;
  compressedBytes: number;
  wasCompressed: boolean;
  width: number;
  height: number;
}

/**
 * Mengecek apakah file merupakan gambar raster yang aman & didukung.
 */
export function isSupportedImageFile(file: { type?: string; name?: string }): boolean {
  const mime = (file.type || '').toLowerCase().trim();
  if (mime === 'image/svg+xml') return false;
  if (mime.startsWith('image/')) return true;

  const fileName = (file.name || '').toLowerCase().trim();
  const extMatch = /\.([a-z0-9]+)$/.exec(fileName);
  return extMatch ? SUPPORTED_EXTENSIONS.has(extMatch[1]) : false;
}

/**
 * Menghitung ukuran dimensi target proporsional tanpa memperbesar gambar kecil.
 */
export function calculateTargetDimensions(
  width: number,
  height: number,
  maxDimension: number,
): { width: number; height: number } {
  const safeW = Math.max(1, Math.round(width));
  const safeH = Math.max(1, Math.round(height));
  const largestSide = Math.max(safeW, safeH);

  if (largestSide <= maxDimension) {
    return { width: safeW, height: safeH };
  }

  const ratio = maxDimension / largestSide;
  return {
    width: Math.max(1, Math.round(safeW * ratio)),
    height: Math.max(1, Math.round(safeH * ratio)),
  };
}

/**
 * Menghitung estimasi ukuran biner (dalam byte) dari Data URL Base64.
 */
export function estimateDataUrlDecodedBytes(dataUrl: string): number {
  const commaIdx = dataUrl.indexOf(',');
  if (commaIdx === -1) return 0;

  const base64 = dataUrl.slice(commaIdx + 1).replace(/\s+/g, '');
  if (!base64) return 0;

  let padding = 0;
  if (base64.endsWith('==')) padding = 2;
  else if (base64.endsWith('=')) padding = 1;

  return Math.max(0, Math.floor((base64.length * 3) / 4) - padding);
}

/**
 * Memformat ukuran byte ke satuan KB atau MB untuk umpan balik UI.
 */
export function formatBytesLabel(bytes: number): string {
  if (bytes < 1024 * 1024) {
    return `${Math.max(1, Math.round(bytes / 1024))} KB`;
  }
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

function readFileAsDataUrl(file: File): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => {
      if (typeof reader.result === 'string') {
        resolve(reader.result);
      } else {
        reject(new Error('Gagal membaca file foto.'));
      }
    };
    reader.onerror = () => reject(new Error('Gagal membaca file foto.'));
    reader.readAsDataURL(file);
  });
}

function loadHtmlImage(file: File): Promise<HTMLImageElement> {
  return new Promise((resolve, reject) => {
    const objectUrl = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => {
      URL.revokeObjectURL(objectUrl);
      resolve(img);
    };
    img.onerror = () => {
      URL.revokeObjectURL(objectUrl);
      reject(new Error('Gagal memuat gambar. Pastikan file berupa foto JPG, JPEG, PNG, atau WEBP yang valid.'));
    };
    img.src = objectUrl;
  });
}

/**
 * Mengompres foto profil secara otomatis di browser (resize + JPEG compression)
 * agar ukuran akhir selalu di bawah batas 2 MB dan siap diunggah ke backend.
 */
export async function compressImageToDataUrl(
  file: File,
  options: CompressImageOptions = {},
): Promise<CompressedImageResult> {
  const maxBytes = options.maxBytes ?? MAX_PROFILE_IMAGE_BYTES;
  const targetBytes = Math.min(maxBytes, options.targetBytes ?? DEFAULT_TARGET_COMPRESSED_BYTES);
  const maxDimension = options.maxDimension ?? DEFAULT_AVATAR_MAX_DIMENSION;
  const maxInputBytes = options.maxInputBytes ?? MAX_RAW_IMAGE_INPUT_BYTES;
  const skipCompressionThresholdBytes =
    options.skipCompressionThresholdBytes ?? DEFAULT_SKIP_COMPRESSION_BYTES;

  if (!isSupportedImageFile(file)) {
    throw new Error('Format foto tidak didukung. Gunakan file gambar JPG, JPEG, PNG, atau WEBP.');
  }

  if (file.size > maxInputBytes) {
    throw new Error(
      `Ukuran file terlalu besar (${formatBytesLabel(file.size)}). Maksimal file yang dapat diproses adalah ${Math.round(maxInputBytes / (1024 * 1024))} MB.`,
    );
  }

  const img = await loadHtmlImage(file);
  const mime = (file.type || '').toLowerCase();

  // Jika gambar sudah ringan (<= 400 KB), berdimensi kecil, dan format JPG/PNG asli, pertahankan kualitas aslinya.
  if (
    SAFE_DIRECT_TYPES.has(mime) &&
    file.size <= skipCompressionThresholdBytes &&
    img.naturalWidth <= maxDimension &&
    img.naturalHeight <= maxDimension
  ) {
    const rawDataUrl = await readFileAsDataUrl(file);
    const decodedBytes = estimateDataUrlDecodedBytes(rawDataUrl);
    if (decodedBytes <= maxBytes) {
      return {
        dataUrl: rawDataUrl,
        originalBytes: file.size,
        compressedBytes: decodedBytes,
        wasCompressed: false,
        width: img.naturalWidth,
        height: img.naturalHeight,
      };
    }
  }

  const dimensionSteps = Array.from(
    new Set([maxDimension, Math.min(maxDimension, 640), 480, 360]),
  ).filter(d => d > 0);
  const qualitySteps = [0.85, 0.75, 0.65, 0.52, 0.38];

  const canvas = document.createElement('canvas');
  const ctx = canvas.getContext('2d');
  if (!ctx) {
    throw new Error('Browser tidak mendukung pemrosesan gambar kanvas.');
  }

  let bestDataUrl = '';
  let bestBytes = Infinity;
  let bestWidth = img.naturalWidth;
  let bestHeight = img.naturalHeight;

  for (const dim of dimensionSteps) {
    const target = calculateTargetDimensions(img.naturalWidth, img.naturalHeight, dim);
    canvas.width = target.width;
    canvas.height = target.height;

    // Isi latar putih agar gambar PNG transparan tidak berubah menjadi hitam saat diekspor ke JPEG
    ctx.fillStyle = '#FFFFFF';
    ctx.fillRect(0, 0, target.width, target.height);
    ctx.drawImage(img, 0, 0, target.width, target.height);

    for (const quality of qualitySteps) {
      const candidate = canvas.toDataURL('image/jpeg', quality);
      const candidateBytes = estimateDataUrlDecodedBytes(candidate);

      if (candidateBytes < bestBytes) {
        bestDataUrl = candidate;
        bestBytes = candidateBytes;
        bestWidth = target.width;
        bestHeight = target.height;
      }

      if (candidateBytes <= targetBytes) {
        return {
          dataUrl: candidate,
          originalBytes: file.size,
          compressedBytes: candidateBytes,
          wasCompressed: true,
          width: target.width,
          height: target.height,
        };
      }
    }
  }

  if (!bestDataUrl || bestBytes > maxBytes) {
    throw new Error('Ukuran foto setelah dikompres masih melebihi batas maksimal 2 MB. Silakan pilih foto lain.');
  }

  return {
    dataUrl: bestDataUrl,
    originalBytes: file.size,
    compressedBytes: bestBytes,
    wasCompressed: true,
    width: bestWidth,
    height: bestHeight,
  };
}
