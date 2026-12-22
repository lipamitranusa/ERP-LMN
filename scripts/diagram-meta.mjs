// Data langkah untuk diagram alur.
//
// Dipakai dua tempat: scripts/build-diagrams.mjs (menggambar SVG) dan
// scripts/build-deck-docx.mjs (menyusun halaman flowchart DOCX). Satu sumber
// data supaya teks di gambar dan teks di dokumen selalu sama.
export const SIKLUS_STAGES = [
  { n: "1", name: "Pendaftaran", who: "Faskes", desc: "Mengisi formulir, memilih lembaga, menentukan tanggal survei." },
  { n: "2", name: "Validasi", who: "Admin Lembaga", desc: "Memeriksa kelengkapan dokumen dan menandatangani." },
  { n: "3", name: "Kontrak", who: "Faskes & Admin", desc: "PKS terbit, Faskes mengunggah PKS bertanda tangan." },
  { n: "4", name: "Pembayaran", who: "Faskes", desc: "Invoice terbit, Faskes bayar lewat VA/QRIS atau transfer." },
  { n: "5", name: "Survei", who: "Surveior", desc: "Surat tugas terbit, survei dilakukan di lokasi Faskes." },
  { n: "6", name: "Verifikasi", who: "Verifikator & Rekomendator", desc: "Penilaian lapangan, rekomendasi dan persetujuan." },
  { n: "7", name: "Selesai", who: "Sistem", desc: "Siklus tuntas dan invoice lunas; riwayat pengajuan aktif." },
];

export const PENDAFTARAN_STEPS = [
  { t: "Ajukan permohonan", s: "Isi data faskes, pilih lembaga, tentukan tanggal survei", who: "Faskes", tone: "faskes" },
  { t: "Unggah dokumen", s: "Surat permohonan, self assessment, screenshot DFO, dokumen pendukung", who: "Faskes", tone: "faskes" },
  { t: "Validasi dokumen", s: "Admin memakai checklist berkas", who: "Admin Lembaga", tone: "internal", decision: "Lengkap?" },
  { t: "Tandatangani PKS", s: "Unduh draf PKS, cetak bila perlu, unggah hasil bertanda tangan", who: "Faskes", tone: "faskes" },
  { t: "Bayar invoice", s: "Virtual account, QRIS, atau unggah bukti transfer", who: "Faskes", tone: "faskes" },
  { t: "Verifikasi pembayaran", s: "Admin mencocokkan bukti dengan invoice", who: "Admin Lembaga", tone: "internal" },
  { t: "Survei & rekomendasi", s: "Surat tugas terbit, survei, verifikasi, persetujuan", who: "Tim survei", tone: "internal" },
  { t: "Selesai", s: "Siklus tuntas, invoice lunas, riwayat pengajuan aktif", who: "Sistem", tone: "done" },
];

export const KEUANGAN_PENDAPATAN = [
  { t: "PKS ditandatangani", s: "Faskes mengunggah PKS", tone: "plain" },
  { t: "Invoice terbit", s: "Piutang Usaha bertambah", tone: "plain" },
  { t: "Jurnal akrual", s: "Pendapatan diakui saat invoice terbit", tone: "amber" },
  { t: "Piutang tercatat", s: "Saldo piutang naik di buku besar", tone: "green" },
];

export const KEUANGAN_PELUNASAN = [
  { t: "Faskes membayar", s: "VA, QRIS, atau transfer", tone: "plain" },
  { t: "Bukti transfer", s: "diunggah Faskes", tone: "plain" },
  { t: "Verifikasi bayar", s: "Admin mencocokkan bukti", tone: "plain" },
  { t: "Jurnal kas masuk", s: "Kas masuk + settlement COA", tone: "amber" },
  { t: "Piutang lunas", s: "Invoice lunas, siklus tuntas", tone: "green" },
];

export const HONOR_STEPS = ["Honor terakru", "Tagihan honor", "Verifikasi & bayar", "Potong pajak", "Buku besar & laporan"];

export const SURVEI_ROWS = [
  { t: "Surat tugas terbit", s: "Admin memilih Surveior/Verifikator dan menjadwalkan survei.", who: "Admin Lembaga", tone: "admin" },
  { t: "Survei di lokasi Faskes", s: "Surveior memeriksa kesesuaian dengan standar akreditasi.", who: "Surveior", tone: "faskes" },
  { t: "Laporan pengerjaan", s: "Surveior mengirim laporan hasil pengerjaan lapangan.", who: "Surveior", tone: "faskes" },
  { t: "Verifikasi", s: "Verifikator menilai kesesuaian dan kelengkapan laporan.", who: "Verifikator", tone: "admin" },
  { t: "Rekomendasi", s: "Rekomendator menyusun dan menyetujui rekomendasi.", who: "Rekomendator", tone: "admin" },
  { t: "Siklus tuntas", s: "Tahap 7 tercapai; invoice dilunasi agar status akhir “Selesai”.", who: "Sistem", tone: "done" },
];

/**
 * Metadata diagram untuk dokumen DOCX: judul, kalimat pengantar, dan
 * kelompok langkah. `slug` menentukan nama berkas gambar.
 */
export const DIAGRAM_META = [
  {
    slug: "alur-siklus",
    title: "Alur siklus akreditasi",
    heading: "Tujuh tahap siklus akreditasi",
    subtitle:
      "Setiap tahap hanya terbuka setelah syarat sebelumnya terpenuhi — inilah gatekeeper sistem.",
    groups: [
      {
        title: "Tujuh tahap",
        items: SIKLUS_STAGES.map((s) => ({
          no: s.n,
          title: s.name,
          detail: s.desc,
          actor: s.who,
        })),
      },
      {
        title: "Yang mengunci apa",
        items: [
          { no: "2", title: "Validasi butuh berkas lengkap", detail: "", actor: "" },
          { no: "3", title: "Kontrak butuh PKS ditandatangani Faskes", detail: "", actor: "" },
          { no: "4", title: "Pembayaran butuh invoice lunas", detail: "", actor: "" },
          { no: "7", title: "Selesai = tahapan 7 + invoice lunas", detail: "", actor: "" },
        ],
      },
    ],
  },
  {
    slug: "alur-pendaftaran",
    title: "Alur pendaftaran",
    heading: "Alur pendaftaran sampai selesai",
    subtitle:
      "Sudut pandang Faskes: delapan langkah, dengan satu jalur perbaikan kalau dokumen belum lengkap.",
    groups: [
      {
        title: "Langkah Faskes",
        items: PENDAFTARAN_STEPS.map((s, i) => ({
          no: String(i + 1),
          title: s.t,
          detail: s.s,
          actor: s.who,
        })),
      },
      {
        title: "Cabang pemulangan",
        items: [
          {
            no: "↩",
            title: "Perlu perbaikan",
            detail: "Dokumen dikembalikan ke Faskes untuk diperbaiki dan diunggah ulang.",
            actor: "Faskes",
          },
        ],
      },
    ],
  },
  {
    slug: "alur-keuangan",
    title: "Alur keuangan",
    heading: "Alur keuangan & akuntansi",
    subtitle:
      "Pendapatan diakui saat invoice terbit; pelunasan dicatat terpisah pada settlement.",
    groups: [
      {
        title: "Pengakuan pendapatan — jurnal akrual",
        items: KEUANGAN_PENDAPATAN.map((b, i) => ({
          no: String(i + 1),
          title: b.t,
          detail: b.s,
          actor: "",
        })),
      },
      {
        title: "Pelunasan — jurnal kas & settlement",
        items: KEUANGAN_PELUNASAN.map((b, i) => ({
          no: String(i + 1),
          title: b.t,
          detail: b.s,
          actor: "",
        })),
      },
      {
        title: "Alur honor tenaga ahli",
        items: HONOR_STEPS.map((h, i) => ({
          no: String(i + 1),
          title: h,
          detail:
            i === 0
              ? "Honor diakui saat workload terakru."
              : i === 4
                ? "Dibayar setelah verifikasi dan dipotong pajak sebelum dibayarkan."
                : "",
          actor: "",
        })),
      },
    ],
  },
  {
    slug: "alur-survei",
    title: "Alur survei",
    heading: "Alur survei, verifikasi & rekomendasi",
    subtitle: "Dari surat tugas sampai rekomendasi disetujui oleh Rekomendator.",
    groups: [
      {
        title: "Langkah Internal",
        items: SURVEI_ROWS.map((r, i) => ({
          no: String(i + 1),
          title: r.t,
          detail: r.s,
          actor: r.who,
        })),
      },
      {
        title: "Cabang",
        items: [
          {
            no: "↗",
            title: "Lapor kendala",
            detail: "Kendala lapangan dicatat terpisah dari laporan pengerjaan.",
            actor: "Surveior",
          },
        ],
      },
    ],
  },
];
