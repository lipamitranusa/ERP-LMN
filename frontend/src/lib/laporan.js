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
