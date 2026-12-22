# Manual ERP Akreditasi Faskes — LIPA MITRA NUSA

Panduan penggunaan Sistem ERP Akreditasi Faskes, dari pendaftaran Faskes
hingga pelaporan keuangan. Setiap menu dilampirkan tangkapan layar nyata
dari aplikasi.

> Versi: 1.0 · Terakhir diperbarui: 5 November 2026
> Untuk kebutuhan bisnis & spesifikasi, lihat [../prd.md](../prd.md).

---

## Cara membaca manual ini

Manual dibagi menjadi delapan bab yang mengikuti urutan kerja nyata di
lembaga, bukan urutan alfabet:
| Bab | Isi | Untuk siapa |
|-----|-----|-------------|
| [01 — Pendaftaran & Portal Faskes](01-pendaftaran.md) | Login, status pengajuan, unggah dokumen, kontrak, tagihan | Staf Faskes |
| [02 — Operasional Internal](02-operasional.md) | Validasi dokumen, kontrak & invoicing, verifikasi bayar, penugasan | Admin Lembaga, Divisi SDM |
| [03 — Surveior & Verifikator](03-surveior.md) | Penugasan saya, laporan kendala, laporan pengerjaan | Surveior, Verifikator |
| [04 — Rekomendasi](04-rekomendasi.md) | Workspace rekomendator, riwayat siklus | Rekomendator |
| [05 — Keuangan](05-keuangan.md) | Piutang, AP honor, pajak, rekonsiliasi | Direktur/Keuangan |
| [06 — Akuntansi & Laporan Keuangan](06-akuntansi.md) | COA, jurnal, buku besar, settlement, neraca saldo, laba rugi, arus kas, tutup buku | Direktur/Keuangan, Administrator |
| [07 — Master Data](07-master-data.md) | Lembaga, jenis faskes, faskes, tenaga ahli, biaya, akun, template | Administrator |
| [08 — Pengaturan & Hak Akses](08-pengaturan.md) | Payment gateway, mail, WhatsApp, role, privilege, audit | Administrator |

Ada pula **[00 — Alur Siklus Akreditasi](00-alur-siklus.md)** yang
menjelaskan tujuh tahap dari pendaftaran sampai tuntas, dan **[09 — Glosarium & Pertanyaan Umum](09-glosarium.md)**.

---

## Gatekeeper: yang perlu Anda tahu sebelum mulai

Sistem memakai *gatekeeper* — tiap tahap hanya bisa dibuka setelah
syarat sebelumnya terpenuhi. Ini bukan kendala, tapi cara sistem menjaga
proses tetap berurutan.

Tujuh tahap siklus:

1. **Pendaftaran** — Faskes mengirim permohonan
2. **Validasi** — Admin memeriksa kelengkapan dokumen
3. **Kontrak** — PKS terbit, menunggu tanda tangan Faskes
4. **Pembayaran** — Invoice terbit dan Faskes membayar
5. **Survei** — Surat tugas terbit, Surveior bekerja di lokasi
6. **Verifikasi** — Verifikator & Rekomendator menilai
7. **Selesai** — Siklus tuntas dan invoice lunas

Posisi Anda saat ini selalu terlihat di **Siklus Stepper** di bagian atas
halaman. Untuk penjelasan lengkap, lihat
[00 — Alur Siklus Akreditasi](00-alur-siklus.md).

---

## Peran pengguna

Menu yang Anda lihat bergantung pada peran akun Anda:

| Peran | Ruang lingkup utama |
|-------|----------------------|
| Administrator | Seluruh modul, termasuk Master Data & Pengaturan |
| Admin Lembaga | Validasi dokumen, kontrak, penugasan, master data |
| Surveior | Penugasan sendiri, laporan pengerjaan, kendala |
| Verifikator | Penugasan verifikasi, penilaian verifikasi |
| Rekomendator | Workspace rekomendasi, persetujuan rekomendasi |
| Divisi SDM | Pendaftaran, penugasan tenaga ahli |
| Direktur/Keuangan | Piutang, AP honor, pajak, akuntansi, laporan |
| Faskes | Portal Faskes: dokumen, kontrak, tagihan |

Matriks lengkap ada di [08 — Pengaturan & Hak Akses](08-pengaturan.md).

---

## Tangkapan layar

Seluruh gambar diambil dari aplikasi yang berjalan dengan data contoh,
dalam tema terang, ukuran 1440 × 900 piksel. Berkas gambar berada di
folder `images/` dan mengikuti penamaan:

```
images/<bab>/<urutan>-<nama-menu>.png
```

Contoh: `images/06-akuntansi/01-dasbor-akuntansi.png`

---

## Membuat ulang tangkapan layar

Berkas gambar dapat dibuat ulang dari sumber yang sama:

```sh
# Backend & frontend harus berjalan
cd backend && php artisan serve
cd frontend && npm run dev

# Dari root repo
node scripts/capture-docs.mjs            # semua layar
node scripts/capture-docs.mjs 06-akuntansi  # hanya satu bab
node scripts/capture-docs.mjs --list      # cetak daftar layar
```

Skrip memakai Chrome headless lewat Chrome DevTools Protocol — tidak
menambah dependensi npm.

Laporan hasil tangkapan layar (route, peran, heading, error konsol) ada di
`.capture-report.json`. Catatan faktual hasil analisis kode tiap bab ada di
`.notes/`, dipakai sebagai sumber kebenaran saat memperbarui bab.

---

## Memeriksa dokumen

Tiga skrip di `scripts/` menjaga agar bab-bab ini tetap konsisten:

```sh
node scripts/check-doc-structure.mjs docs/manual  # tiap layar punya capture + sub-bagian
node scripts/check-doc-links.mjs docs/manual       # tautan gambar & anchor antar-bab
node scripts/check-docs-clean.mjs docs/manual      # karakter/kata asing yang tersisip
```

---

## Manual dalam satu berkas

Sepuluh bab dan seluruh 63 tangkapan layar juga tersedia sebagai satu
berkas, siap dibagikan ke pengguna yang lebih liking membaca PDF atau
mengedit di Word:

| Berkas | Isi |
|---------|-----|
| [ERP-Akreditasi-Faskes-Manual.pdf](ERP-Akreditasi-Faskes-Manual.pdf) | 138 halaman, daftar isi otomatis dengan nomor halaman, 63 tangkapan layar tertanam |
| [ERP-Akreditasi-Faskes-Manual.docx](ERP-Akreditasi-Faskes-Manual.docx) | Berkas sama dalam format Word, dapat diedit |

Keduanya dibuat ulang dengan:

```sh
# 1. Gabungkan seluruh bab menjadi satu HTML + salin aset gambar
node scripts/build-manual.mjs

# 2. Ekspor ke DOCX dan PDF lewat Microsoft Word (Windows)
powershell -File scripts/export-manual-word.ps1
```

Langkah 1 menulis ke `docs/manual/.build/` (folder ini diabaikan git):
`manual.html` untuk pratinjau, `manual-word.html` untuk impor Word, dan
`word-manifest.json` berisi daftar gambar yang disisipkan.

Langkah 2 membuka `manual-word.html` di Word, menyisipkan tiap gambar
sebagai gambar tertanam (bukan tautan ke file), menambahkan daftar isi
otomatis, lalu menyimpan hasilnya sebagai `.docx` dan mengekspor `.pdf`.

Untuk memeriksa beberapa halaman PDF sebagai gambar:

```sh
powershell -File scripts/pdf-preview.ps1 -Pdf docs/manual/ERP-Akreditasi-Faskes-Manual.pdf -Pages 1,2,3
```

Hasilnya ditulis ke `docs/manual/.build/preview/`.

---

## Diagram alur

Empat diagram alur dibuat sebagai SVG parametrik lalu dirender ke PNG
(3200 × 1800) memakai Chrome headless:

| Diagram | Isi |
|---------|-----|
| [alur-siklus.svg](diagrams/alur-siklus.svg) | Tujuh tahap siklus akreditasi + legenda "yang mengunci apa" |
| [alur-pendaftaran.svg](diagrams/alur-pendaftaran.svg) | Delapan langkah pendaftaran sampai selesai, dengan percabangan dokumen tidak lengkap |
| [alur-keuangan.svg](diagrams/alur-keuangan.svg) | Pengakuan pendapatan (jurnal akrual), pelunasan (jurnal kas & settlement), dan alur honor tenaga ahli |
| [alur-survei.svg](diagrams/alur-survei.svg) | Alur survei, verifikasi, dan rekomendasi beserta peran yang terlibat |

Bisa dibuat ulang dengan:

```sh
node scripts/build-diagrams.mjs
```

Skrip ini menulis `docs/manual/diagrams/<slug>.svg` dan `.png`; folder
`.chrome-profile` di dalamnya adalah profil Chrome sementara dan tidak
di-commit.

---

## Presentasi

Manual juga tersedia sebagai deck PowerPoint:

| Berkas | Isi |
|---------|-----|
| [ERP-Akreditasi-Faskes-Presentasi.pptx](ERP-Akreditasi-Faskes-Presentasi.pptx) | 92 slide: sampul, daftar isi, 4 diagram alur, pembuka tiap bab, dan tiap layar aplikasi dengan tangkapan layar |

Deck dibangun dua tahap:

```sh
# 1. Kumpulkan isi bab menjadi manifest slide
node scripts/build-deck-manifest.mjs    # -> docs/manual/.build/deck.json

# 2. Susun .pptx lewat Microsoft PowerPoint (Windows)
powershell -File scripts/export-deck.ps1
```

Manifest diambil langsung dari bab Markdown, jadi isi slide selalu
sejajar dengan manual — tidak ada duplikasi teks yang harus disinkronkan
manual.

---

## Dokumen lain di repo ini

| Dokumen | Isi |
|---------|-----|
| [../prd.md](../prd.md) | Product Requirements Document |
| [../faskes-flow-pendaftaran.md](../faskes-flow-pendaftaran.md) | Spesifikasi tampilan layar pendaftaran |
| [../permission-system.md](../permission-system.md) | Detail teknis kontrol akses |
| [../design-tokens.md](../design-tokens.md) | Token desain (warna, tipografi, komponen) |
| [../sitemap-per-role.md](../sitemap-per-role.md) | Definisi menu per peran |
| [../deployment-hostinger.md](../deployment-hostinger.md) | Panduan deployment |
