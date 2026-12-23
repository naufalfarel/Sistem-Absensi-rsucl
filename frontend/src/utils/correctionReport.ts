import ExcelJS from 'exceljs';
import logo from '../imports/rsucl_wide_logo.png';
import type { Correction } from '../services/corrections';

type Entry = { row: Correction; status: string; type: string; used: Correction[] };
type Column = [label: string, width: number, format?: string];

const statusColors = {
  approved: ['D1FAE5', '065F46'],
  pending_hr: ['FEF9C3', '92400E'],
  rejected: ['FEE2E2', '991B1B'],
};
const dayFormat = '[$-421]ddd, dd mmm yyyy';
const timestampFormat = '[$-421]dd mmm yyyy hh:mm';
const timeFormat = 'hh:mm:ss';
const dateLabel = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
const timeValue = (time: string | null) => time ? Date.parse('1970-01-01T' + time + 'Z') / 86400000 : null;
// Excel has no time zone. Shift dates are already local, while API timestamps are instants.
const wib = (timestamp: string | null) => timestamp ? new Date(Date.parse(timestamp) + 7 * 3600000) : null;
const solid = (rgb: string): ExcelJS.Fill => ({ type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF' + rgb } });
const line: Partial<ExcelJS.Border> = { style: 'thin', color: { argb: 'FF85948C' } };

async function reportLogo(book: ExcelJS.Workbook, url: string | null) {
  for (const src of new Set([url, logo])) {
    if (!src || src === 'none') continue;
    try {
      const image = new Image();
      image.crossOrigin = 'anonymous';
      image.src = src;
      await image.decode();
      const scale = Math.min(150 / image.naturalWidth, 60 / image.naturalHeight);
      const width = Math.round(image.naturalWidth * scale);
      const height = Math.round(image.naturalHeight * scale);
      const canvas = document.createElement('canvas');
      canvas.width = width * 3;
      canvas.height = height * 3;
      canvas.getContext('2d')!.drawImage(image, 0, 0, canvas.width, canvas.height);
      const id = book.addImage({ base64: canvas.toDataURL('image/png'), extension: 'png' });
      return { id, width, height };
    } catch {
      // Fall back to the bundled logo or the hospital initials.
    }
  }
}

export async function downloadCorrections(entries: Entry[], period: string, suffix: string, logoUrl: string | null) {
  const book = new ExcelJS.Workbook();
  book.creator = 'RSUCL';
  const mark = await reportLogo(book, logoUrl);
  const counts = { pending_hr: 0, approved: 0, rejected: 0 };
  for (const { row } of entries) counts[row.status]++;
  const summary = [entries.length + ' pengajuan', counts.pending_hr + ' menunggu',
    counts.approved + ' disetujui', counts.rejected + ' ditolak'].join('     •     ');

  function table(name: string, title: string, columns: Column[], values: (item: Entry) => ExcelJS.CellValue[]) {
    const sheet = book.addWorksheet(name, {
      views: [{ state: 'frozen', ySplit: 6, xSplit: 2, showGridLines: false }],
      pageSetup: {
        paperSize: 9, orientation: 'landscape', fitToPage: true, fitToWidth: 1, fitToHeight: 0,
        printTitlesRow: '1:6', horizontalCentered: true,
        margins: { left: 0.3, right: 0.3, top: 0.4, bottom: 0.5, header: 0.2, footer: 0.2 },
      },
      headerFooter: { oddFooter: '&LRSUCL    •    ' + name + '&RHalaman &P dari &N' },
    });
    const last = columns.length;
    columns.forEach(([,width], i) => { sheet.getColumn(i + 1).width = width; });
    sheet.mergeCells('A1:B3');
    if (mark) {
      sheet.addImage(mark.id, { tl: { col: 0.15, row: 0.25 }, ext: { width: mark.width, height: mark.height } });
    } else {
      sheet.getCell('A1').value = 'RSUCL';
      sheet.getCell('A1').font = { bold: true, size: 15, color: { argb: 'FF16A34A' } };
    }
    [title, 'RUMAH SAKIT UMUM CEMPAKA LIMA', period + '    •    Waktu Indonesia Barat (WIB)'].forEach((text, i) => {
      sheet.mergeCells(i+1, 3, i+1, last);
      const cell = sheet.getCell(i+1, 3);
      cell.value = text;
      cell.font = { name: 'Calibri', bold: i < 2, size: i ? 10 : 14, color: { argb: i ? 'FF374151' : 'FF111827' } };
      cell.alignment = { horizontal: 'right', vertical: 'middle', indent: 1 };
      sheet.getRow(i+1).height = i ? 17 : 23;
    });
    sheet.getRow(4).height = 4;
    sheet.mergeCells(5, 1, 5, last);
    const band = sheet.getCell('A5');
    band.value = summary;
    band.font = { name: 'Calibri', size: 10, bold: true, color: { argb: 'FF1F2937' } };
    band.fill = solid('E5E7EB');
    band.border = { top: { style: 'medium' } };
    band.alignment = { vertical: 'middle', indent: 1, horizontal: 'left' };
    sheet.getRow(5).height = 24;
    const header = sheet.getRow(6);
    header.height = 37;
    header.values = columns.map(([label]) => label);
    header.eachCell(cell => {
      cell.fill = solid('16A34A');
      cell.font = { name: 'Calibri', size: 10, bold: true, color: { argb: 'FFFFFFFF' } };
      cell.alignment = { horizontal: 'center', vertical: 'middle', wrapText: true };
      cell.border = { top: line, bottom: line, left: line, right: line };
    });
    sheet.autoFilter = { from: {row: 6, column: 1}, to: {row: entries.length + 6, column: last} };
    entries.forEach((entry, i) => {
      const row = sheet.addRow([i + 1, entry.row.employee?.user?.name || 'Pegawai', ...values(entry)]);
      let lines = 1;
      columns.forEach(([label, width, format], j) => {
        const cell = row.getCell(j + 1);
        const status = label === 'Status';
        const [background, color] = statusColors[entry.row.status];
        const left = !status && !format && typeof cell.value === 'string';
        cell.font = { name: 'Calibri', size: 10, bold: status || j === 1, color: { argb: 'FF' + (status ? color : '1F2937') } };
        cell.alignment = { horizontal: left ? 'left' : 'center', vertical: 'middle', wrapText: true, indent: left ? 1 : 0 };
        cell.fill = solid(status ? background : i % 2 ? 'F5F8F6' : 'FFFFFF');
        cell.border = { top: line, bottom: line, left: line, right: line };
        if (format) cell.numFmt = format;
        if (left) {
          const count = String(cell.value).split('\n').reduce((n, part) =>
            n + Math.max(1, Math.ceil(part.length / ((width - 3) * 0.8))), 0);
          lines = Math.max(lines, count);
        }
      });
      row.height = Math.min(405, Math.max(28, lines * 16 + 10));
    });
  }

  const identity: Column[] = [['No.', 8], ['Pegawai', 29]];
  table('Lupa Absen', 'REKAP PENGAJUAN LUPA ABSEN', [
    ...identity, ['Unit', 23], ['Tanggal shift', 23, dayFormat], ['Jadwal shift', 25],
    ['Jenis', 23], ['Status', 16], ['Masuk final', 14, timeFormat], ['Pulang final', 14, timeFormat],
    ['Kuota bulanan', 14, '0"/3"'], ['Tanggal pemakaian kuota', 24],
  ], ({ row, type, used, status }) => {
    const nextDay = row.shift_start.slice(0,10) !== row.shift_end.slice(0,10);
    const shift = row.shift_name + '\n' + row.shift_start.slice(11,16) + ' – ' + row.shift_end.slice(11,16)
      + (nextDay ? '\nPulang ' + dateLabel.format(new Date(row.shift_end.slice(0,10))) : '');
    return [row.department?.name ?? 'Tanpa unit', new Date(row.work_date), shift, type, status,
      timeValue(row.approved_in), timeValue(row.approved_out), used.length,
      used.map(item => dateLabel.format(new Date(item.work_date))).join('\n') || '—'];
  });
  table('Rincian', 'RINCIAN KOREKSI ABSENSI', [
    ...identity, ['Tanggal shift', 23, dayFormat], ['Diajukan pada', 24, timestampFormat],
    ['Masuk tercatat', 14, timeFormat], ['Pulang tercatat', 14, timeFormat],
    ['Usulan masuk', 14, timeFormat], ['Usulan pulang', 14, timeFormat],
    ['Status', 16], ['Diproses pada', 24, timestampFormat], ['Pemeriksa', 21], ['Alasan pengajuan', 38], ['Catatan pemeriksa', 38],
  ], ({ row, status }) => [
    new Date(row.work_date), wib(row.created_at), timeValue(row.original_in), timeValue(row.original_out),
    timeValue(row.requested_in), timeValue(row.requested_out), status, wib(row.hr_at), row.hr?.name ?? null, row.reason, row.hr_note,
  ]);

  const data = await book.xlsx.writeBuffer();
  const url = URL.createObjectURL(new Blob([data], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
  const link = document.createElement('a');
  link.href = url;
  link.download = 'Rekap_Lupa_Absen_RSUCL_' + (suffix || 'Semua_Periode') + '.xlsx';
  document.body.append(link);
  link.click();
  link.remove();
  window.setTimeout(() => URL.revokeObjectURL(url), 30000);
}
