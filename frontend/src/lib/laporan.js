import { saveBlob, withLembaga } from "@/lib/api";

export function formatRp(n) {
  return `Rp ${Number(n || 0).toLocaleString("id-ID")}`;
}

const BULAN = [
  "Januari", "Februari", "Maret", "April", "Mei", "Juni",
  "Juli", "Agustus", "September", "Oktober", "November", "Desember",
];

export function periodeLabel(periode) {
  if (!periode) return "";
  return periode.bulan
    ? `${BULAN[periode.bulan - 1]} ${periode.tahun}`
    : `Tahun ${periode.tahun}`;
}

/**
 * Unduh laporan keuangan sebagai PDF atau Excel.
 *
 * File diambil lewat fetch (bukan <a href>) karena endpoint berada di
 * bawah auth:sanctum — browser tidak mengirim Authorization header pada
 * navigasi biasa, hasilnya 401.
 *
 * @param {string} jenis  Kode laporan (neraca, neraca-saldo, laba-rugi, ...).
 * @param {"pdf"|"xlsx"} format
 * @param {object} params  Filter yang sama dengan layar (tahun, bulan, tanggal, coa_id).
 * @returns {Promise<string>} Nama file yang diunduh.
 */
export async function unduhLaporan(jenis, format, params = {}) {
  const query = new URLSearchParams();
  Object.entries(params).forEach(([key, value]) => {
    if (value !== null && value !== undefined && value !== "") {
      query.set(key, String(value));
    }
  });
  query.set("format", format);

  const token = localStorage.getItem("token");
  const url = withLembaga(`/api/keuangan/laporan/${jenis}/export?${query.toString()}`);

  const res = await fetch(url, {
    headers: token ? { Authorization: `Bearer ${token}` } : {},
  });

  if (!res.ok) {
    const body = await res.json().catch(() => ({}));
    throw new Error(body.message || `Gagal mengunduh laporan (HTTP ${res.status}).`);
  }

  const blob = await res.blob();
  const filename = namaBerkas(res.headers.get("content-disposition"), jenis, format);
  saveBlob(blob, filename);

  return filename;
}

/**
 * Nama file dari header Content-Disposition, dengan cadangan bila header
 * tidak ada (mis. proxy yang meng strips header).
 */
function namaBerkas(header, jenis, format) {
  const cocok = header && /filename="?([^";]+)"?/i.exec(header);

  if (cocok) return cocok[1];

  const ekstensi = format === "pdf" ? "pdf" : "xlsx";
  return `Laporan-${jenis}.${ekstensi}`;
}
