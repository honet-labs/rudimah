/**
 * Utilitas pemformatan untuk RUDIMAH
 */

/**
 * Format kuantitas (quantity) item transaksi.
 * Jika bilangan bulat (misal 1 atau 6), tampilkan angka murni tanpa koma/desimal (contoh: "6", "1").
 * Jika memiliki pecahan (misal 2.5 liter bensin), tampilkan dengan koma desimal tanpa angka nol basi di ujung (contoh: "2,5").
 */
export function formatQuantity(value: number | string | null | undefined): string {
  if (value === null || value === undefined || value === '') {
    return '1';
  }
  const num = typeof value === 'number' ? value : parseFloat(String(value));
  if (isNaN(num)) {
    return '1';
  }

  return new Intl.NumberFormat('id-ID', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 4,
  }).format(num);
}

/**
 * Ubah input nominal menjadi bilangan bulat minor (rupiah).
 * Menerima titik sebagai pemisah ribuan dan koma sebagai desimal (format id-ID),
 * lalu membulatkan. Tanpa pembulatan, hasil kali pecahan seperti 2,3 x 50.000
 * menjadi 114999,99999999999 dan ditolak validasi `integer`.
 */
export function toMinorUnit(value: number | string | null | undefined): number {
  if (value === null || value === undefined || value === '') {
    return 0;
  }

  if (typeof value === 'number') {
    return Number.isFinite(value) ? Math.round(value) : 0;
  }

  let text = String(value).trim().replace(/\s|rp/gi, '').replace(/-/g, '');
  if (!text) {
    return 0;
  }

  if (text.includes(',')) {
    text = text.replace(/\./g, '').replace(',', '.');
  } else if (/\.\d{3}$/.test(text)) {
    // "45.000" pada konteks id-ID berarti empat puluh lima ribu, bukan 45 rupiah.
    text = text.replace(/\./g, '');
  }

  const num = Number(text);
  return Number.isFinite(num) ? Math.round(num) : 0;
}

/**
 * Ubah input kuantitas menjadi angka desimal positif. Koma dibaca sebagai desimal.
 */
export function toQuantity(value: number | string | null | undefined): number {
  if (value === null || value === undefined || value === '') {
    return 1;
  }

  const num = typeof value === 'number'
    ? value
    : Number(String(value).trim().replace(/\s/g, '').replace(',', '.'));
  return Number.isFinite(num) && num > 0 ? num : 1;
}
