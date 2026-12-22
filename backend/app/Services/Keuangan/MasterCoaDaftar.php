<?php

namespace App\Services\Keuangan;

use App\Models\Coa;
use App\Models\LedgerEntry;

/**
 * Master akun (chart of accounts) — **Daftar Kode Akun LMN**.
 *
 * Sumber: `QA/Daftar-Kode-Akun.xlsx`, sheet `MASTER_AKUN` (59 akun aktif &
 * disetujui). Keterangan pada file menyatakan sumbernya adalah "KODE AKUN
 * pada REKAP TRANSAKSI MANDIRI LMN BULAN OKTOBER 2026.xlsx" — master ini
 * menggantikan master lama (kode 1101-6102) di seluruh lemma.
 *
 * Dua anomali file **dipertahankan apa adanya** (keputusan Product Owner):
 *
 *   - `202` Akumulasi Penyusutan Peralatan — saldo normal **DEBIT**
 *     (kontra-akun penyusutan biasanya kredit, tapi file menandainya debit);
 *   - `311` Pengembalian Kegiatan Webinar — **Kelompok BEBAN** meski
 *     bernomor di blok kewajiban (300-311).
 *
 * Akun dengan kode genap (`110`, `200`, `300`, `400`, `500`, `600`, `700`)
 * adalah **akun kelompok/header** — cuma pengelompokan laporan, bukan
 * pos buku besar. Karena itu kode-kode itu tidak pernah dipakai sebagai
 * fallback when sebuah jenis akun tidak punya akun posting yang cocok.
 */
class MasterCoaDaftar
{
    /** Berkas sumber master. */
    public const SUMBER = 'QA/Daftar-Kode-Akun.xlsx';

    /** Tabel sumber asal menurut keterangan file. */
    public const SUMBER_TAUTAN = 'REKAP TRANSAKSI MANDIRI LMN BULAN OKTOBER 2026.xlsx';

    // ─── Akun kas & bank ──────────────────────────────────────────────────
    public const KODE_KAS_BANK = '111';

    public const KODE_KAS_KECIL = '112';

    // ─── Piutang & pendapatan survei (dipisah per jenis faskes) ──────────
    public const PIUTANG_SURVEI = [
        'puskesmas' => '113',
        'klinik' => '114',
    ];

    public const PENDAPATAN_SURVEI = [
        'puskesmas' => '601',
        'klinik' => '602',
    ];

    // ─── Utang & beban honor (dipisah per peran) ─────────────────────────
    public const UTANG_HONOR = [
        LedgerEntry::TIPE_AP_HONOR_SURVEIOR => '302',
        LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR => '303',
        LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR => '304',
        'ap_honor_narasumber' => '305',
    ];

    public const BEBAN_HONOR = [
        LedgerEntry::TIPE_AP_HONOR_SURVEIOR => '702',
        LedgerEntry::TIPE_AP_HONOR_REKOMENDATOR => '703',
        LedgerEntry::TIPE_AP_HONOR_VERIFIKATOR => '704',
        'ap_honor_narasumber' => '705',
    ];

    // ─── Kewajiban lain ──────────────────────────────────────────────────
    public const UTANG_USAHA = '301';

    public const UTANG_PPN = '308';

    public const UTANG_PPH21 = '309';

    public const UTANG_PPH23 = '310';

    public const PPN_MASUKAN = '120';

    public const UTANG_OPERASIONAL = '307';

    // ─── Akun kelompok (header) — bukan pos buku besar ───────────────────
    public const KODE_HEADER = ['110', '200', '300', '400', '500', '600', '700'];

    /**
     * Akun yang tidak boleh dipakai sebagai fallback jenis.
     *
     * Selain akun kelompok, ini memuat `311` — anomali file yang tercatat
     * pada kelompok BEBAN tanpa pernah menjadi pos buku besar generik.
     */
    public const KODE_NON_POSTING = ['110', '200', '300', '311', '400', '500', '600', '700'];

    /**
     * Seluruh akun master baru.
     *
     * @return array<int, array{kode: string, nama: string, jenis: string, kelompok: string, urutan: int}>
     */
    public static function akun(): array
    {
        return [
            ['kode' => '110', 'nama' => 'Aset Lancar', 'jenis' => Coa::JENIS_AKTIVA_LANCAR, 'kelompok' => 'debit', 'urutan' => 1100],
            ['kode' => '111', 'nama' => 'Kas Bank Mandiri', 'jenis' => Coa::JENIS_AKTIVA_LANCAR, 'kelompok' => 'debit', 'urutan' => 1110],
            ['kode' => '112', 'nama' => 'Kas Kecil', 'jenis' => Coa::JENIS_AKTIVA_LANCAR, 'kelompok' => 'debit', 'urutan' => 1120],
            ['kode' => '113', 'nama' => 'Piutang Usaha Survei Akreditasi Puskesmas', 'jenis' => Coa::JENIS_AKTIVA_LANCAR, 'kelompok' => 'debit', 'urutan' => 1130],
            ['kode' => '114', 'nama' => 'Piutang Usaha Survei Akreditasi Klinik', 'jenis' => Coa::JENIS_AKTIVA_LANCAR, 'kelompok' => 'debit', 'urutan' => 1140],
            ['kode' => '115', 'nama' => 'Persediaan Kain Batik', 'jenis' => Coa::JENIS_AKTIVA_LANCAR, 'kelompok' => 'debit', 'urutan' => 1150],
            ['kode' => '116', 'nama' => 'Persediaan Buku Saku', 'jenis' => Coa::JENIS_AKTIVA_LANCAR, 'kelompok' => 'debit', 'urutan' => 1160],
            ['kode' => '117', 'nama' => 'Persediaan Pin', 'jenis' => Coa::JENIS_AKTIVA_LANCAR, 'kelompok' => 'debit', 'urutan' => 1170],
            ['kode' => '118', 'nama' => 'Persediaan Lanyard', 'jenis' => Coa::JENIS_AKTIVA_LANCAR, 'kelompok' => 'debit', 'urutan' => 1180],
            ['kode' => '119', 'nama' => 'Persediaan Idcard', 'jenis' => Coa::JENIS_AKTIVA_LANCAR, 'kelompok' => 'debit', 'urutan' => 1190],
            ['kode' => '120', 'nama' => 'PPN Masukan', 'jenis' => Coa::JENIS_AKTIVA_LANCAR, 'kelompok' => 'debit', 'urutan' => 1200],
            ['kode' => '121', 'nama' => 'Uang Muka Pajak PPh 25', 'jenis' => Coa::JENIS_AKTIVA_LANCAR, 'kelompok' => 'debit', 'urutan' => 1210],
            ['kode' => '122', 'nama' => 'Piutang Kepada LAMDAKU', 'jenis' => Coa::JENIS_AKTIVA_LANCAR, 'kelompok' => 'debit', 'urutan' => 1220],
            ['kode' => '200', 'nama' => 'Aset Tidak Lancar', 'jenis' => Coa::JENIS_AKTIVA_TETAP, 'kelompok' => 'debit', 'urutan' => 2000],
            ['kode' => '201', 'nama' => 'Peralatan Kantor', 'jenis' => Coa::JENIS_AKTIVA_TETAP, 'kelompok' => 'debit', 'urutan' => 2010],
            ['kode' => '202', 'nama' => 'Akumulasi Penyusutan Peralatan', 'jenis' => Coa::JENIS_AKTIVA_TETAP, 'kelompok' => 'debit', 'urutan' => 2020],
            ['kode' => '203', 'nama' => 'Investasi Jangka Panjang', 'jenis' => Coa::JENIS_AKTIVA_TETAP, 'kelompok' => 'debit', 'urutan' => 2030],
            ['kode' => '300', 'nama' => 'Kewajiban Lancar', 'jenis' => Coa::JENIS_KEWAJIBAN_LANCAR, 'kelompok' => 'kredit', 'urutan' => 3000],
            ['kode' => '301', 'nama' => 'Utang Usaha Jangka Pendek', 'jenis' => Coa::JENIS_KEWAJIBAN_LANCAR, 'kelompok' => 'kredit', 'urutan' => 3010],
            ['kode' => '302', 'nama' => 'Utang Honor Surveior', 'jenis' => Coa::JENIS_KEWAJIBAN_LANCAR, 'kelompok' => 'kredit', 'urutan' => 3020],
            ['kode' => '303', 'nama' => 'Utang Honor Rekomendator', 'jenis' => Coa::JENIS_KEWAJIBAN_LANCAR, 'kelompok' => 'kredit', 'urutan' => 3030],
            ['kode' => '304', 'nama' => 'Utang Honor Verifikator', 'jenis' => Coa::JENIS_KEWAJIBAN_LANCAR, 'kelompok' => 'kredit', 'urutan' => 3040],
            ['kode' => '305', 'nama' => 'Utang Honor Narasumber', 'jenis' => Coa::JENIS_KEWAJIBAN_LANCAR, 'kelompok' => 'kredit', 'urutan' => 3050],
            ['kode' => '306', 'nama' => 'Utang Sewa', 'jenis' => Coa::JENIS_KEWAJIBAN_LANCAR, 'kelompok' => 'kredit', 'urutan' => 3060],
            ['kode' => '307', 'nama' => 'Utang Operasional', 'jenis' => Coa::JENIS_KEWAJIBAN_LANCAR, 'kelompok' => 'kredit', 'urutan' => 3070],
            ['kode' => '308', 'nama' => 'PPN Keluaran', 'jenis' => Coa::JENIS_KEWAJIBAN_LANCAR, 'kelompok' => 'kredit', 'urutan' => 3080],
            ['kode' => '309', 'nama' => 'Utang PPh 21', 'jenis' => Coa::JENIS_KEWAJIBAN_LANCAR, 'kelompok' => 'kredit', 'urutan' => 3090],
            ['kode' => '310', 'nama' => 'Utang PPh 4 (2)', 'jenis' => Coa::JENIS_KEWAJIBAN_LANCAR, 'kelompok' => 'kredit', 'urutan' => 3100],
            ['kode' => '311', 'nama' => 'Pengembalian Kegiatan Webinar', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'kredit', 'urutan' => 7990],
            ['kode' => '400', 'nama' => 'Kewajiban Tidak Lancar', 'jenis' => Coa::JENIS_KEWAJIBAN_JANGKA_PANJANG, 'kelompok' => 'kredit', 'urutan' => 4000],
            ['kode' => '401', 'nama' => 'Utang Usaha Jangka Panjang', 'jenis' => Coa::JENIS_KEWAJIBAN_JANGKA_PANJANG, 'kelompok' => 'kredit', 'urutan' => 4010],
            ['kode' => '402', 'nama' => 'Utang Dividen', 'jenis' => Coa::JENIS_KEWAJIBAN_JANGKA_PANJANG, 'kelompok' => 'kredit', 'urutan' => 4020],
            ['kode' => '500', 'nama' => 'Modal', 'jenis' => Coa::JENIS_MODAL, 'kelompok' => 'kredit', 'urutan' => 5000],
            ['kode' => '501', 'nama' => 'Laba Ditahan', 'jenis' => Coa::JENIS_MODAL, 'kelompok' => 'kredit', 'urutan' => 5010],
            ['kode' => '502', 'nama' => 'Laba Tahun Berjalan', 'jenis' => Coa::JENIS_MODAL, 'kelompok' => 'kredit', 'urutan' => 5020],
            ['kode' => '600', 'nama' => 'Pendapatan', 'jenis' => Coa::JENIS_PENDAPATAN, 'kelompok' => 'kredit', 'urutan' => 6000],
            ['kode' => '601', 'nama' => 'Pendapatan Survei Akreditasi Puskesmas', 'jenis' => Coa::JENIS_PENDAPATAN, 'kelompok' => 'kredit', 'urutan' => 6010],
            ['kode' => '602', 'nama' => 'Pendapatan Survei Akreditasi Klinik', 'jenis' => Coa::JENIS_PENDAPATAN, 'kelompok' => 'kredit', 'urutan' => 6020],
            ['kode' => '603', 'nama' => 'Pendapatan Kegiatan Webinar', 'jenis' => Coa::JENIS_PENDAPATAN, 'kelompok' => 'kredit', 'urutan' => 6030],
            ['kode' => '604', 'nama' => 'Pendapatan Kontribusi Lembaga', 'jenis' => Coa::JENIS_PENDAPATAN, 'kelompok' => 'kredit', 'urutan' => 6040],
            ['kode' => '605', 'nama' => 'Pendapatan Bunga Bank', 'jenis' => Coa::JENIS_PENDAPATAN, 'kelompok' => 'kredit', 'urutan' => 6050],
            ['kode' => '606', 'nama' => 'Penjualan Barang Dagang', 'jenis' => Coa::JENIS_PENDAPATAN, 'kelompok' => 'kredit', 'urutan' => 6060],
            ['kode' => '607', 'nama' => 'Pendapatan Bimbingan', 'jenis' => Coa::JENIS_PENDAPATAN, 'kelompok' => 'kredit', 'urutan' => 6070],
            ['kode' => '608', 'nama' => 'Pendapatan Survei Akreditasi UTD', 'jenis' => Coa::JENIS_PENDAPATAN, 'kelompok' => 'kredit', 'urutan' => 6080],
            ['kode' => '700', 'nama' => 'Beban', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7000],
            ['kode' => '701', 'nama' => 'Gaji', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7010],
            ['kode' => '702', 'nama' => 'Beban Honor Surveior', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7020],
            ['kode' => '703', 'nama' => 'Beban Honor Rekomendator', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7030],
            ['kode' => '704', 'nama' => 'Beban Honor Verifikator', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7040],
            ['kode' => '705', 'nama' => 'Beban Honor Narasumber', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7050],
            ['kode' => '706', 'nama' => 'Beban Operasional', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7060],
            ['kode' => '707', 'nama' => 'Beban Kegiatan Webinar', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7070],
            ['kode' => '708', 'nama' => 'Beban Penyusutan', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7080],
            ['kode' => '709', 'nama' => 'Beban Admin Bank', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7090],
            ['kode' => '710', 'nama' => 'Beban Sewa', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7100],
            ['kode' => '711', 'nama' => 'Harga Pokok Penjualan', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7110],
            ['kode' => '712', 'nama' => 'Beban PPh Final Bunga Bank', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7120],
            ['kode' => '713', 'nama' => 'Beban Transportasi dan Uang Harian', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7130],
            ['kode' => '714', 'nama' => 'Beban Tali Asih', 'jenis' => Coa::JENIS_BEBAN, 'kelompok' => 'debit', 'urutan' => 7140],
        ];
    }

    /**
     * Peta kode akun lama → kode akun baru.
     *
     * `null` berarti pemetaannya bergantung konteks (bukan one-to-one):
     *   - `1105` Piutang Usaha → piutang survei puskesmas/klinik;
     *   - `4101` Pendapatan Survei → pendapatan survei puskesmas/klinik;
     *   - `2107` Utang Honor → utang honor per peran (surveior/rekomendator/
     *     verifikator/narasumber).
     *
     * @return array<string, ?string>
     */
    public static function petaLama(): array
    {
        return [
            '1101' => '112', // Kas → Kas Kecil
            '1102' => '111', // Bank BCA → Kas Bank Mandiri
            '1103' => '111', // Bank Mandiri → Kas Bank Mandiri
            '1104' => '111', // Bank BRI → Kas Bank Mandiri
            '1105' => null, // Piutang Usaha → per jenis faskes
            '1106' => '122', // Piutang Non Usaha → Piutang Kepada LAMDAKU
            '1107' => '120', // PPN Dibayar Dimuka → PPN Masukan
            '1108' => '121', // Uang Muka → Uang Muka Pajak PPh 25
            '1109' => '115', // Persediaan Perlengkapan → Persediaan Kain Batik
            '1201' => '203', // Tanah → Investasi Jangka Panjang
            '1202' => '203', // Bangunan → Investasi Jangka Panjang
            '1203' => '202', // Akumulasi Penyusutan Bangunan → Akumulasi Penyusutan Peralatan
            '1204' => '201', // Kendaraan → Peralatan Kantor
            '1205' => '202', // Akumulasi Penyusutan Kendaraan → Akumulasi Penyusutan Peralatan
            '1206' => '201', // Peralatan Kantor → Peralatan Kantor
            '1207' => '202', // Akumulasi Penyusutan Peralatan → Akumulasi Penyusutan Peralatan
            '2101' => '301', // Utang Usaha → Utang Usaha Jangka Pendek
            '2102' => '309', // Utang PPh 21 → Utang PPh 21
            '2103' => '310', // Utang PPh 23 → Utang PPh 4 (2)
            '2104' => '308', // Utang PPN → PPN Keluaran
            '2105' => '307', // Beban yang Masih Harus Dibayar → Utang Operasional
            '2106' => '307', // Pendapatan Diterima Dimuka → Utang Operasional
            '2107' => null, // Utang Honor → per peran
            '3101' => '500', // Modal Saham → Modal
            '3102' => '501', // Laba Ditahan → Laba Ditahan
            '3103' => '502', // Laba (Rugi) Tahun Berjalan → Laba Tahun Berjalan
            '4101' => null, // Pendapatan Survei → per jenis faskes
            '4102' => '604', // Pendapatan Konsultasi → Pendapatan Kontribusi Lembaga
            '4103' => '607', // Pendapatan Pendidikan & Pelatihan → Pendapatan Bimbingan
            '4104' => '603', // Pendapatan Sertifikasi → Pendapatan Kegiatan Webinar
            '4201' => '605', // Pendapatan Bunga Bank → Pendapatan Bunga Bank
            '4202' => '606', // Pendapatan Lain-Lain → Penjualan Barang Dagang
            '5101' => '702', // Beban Honor Surveior → Beban Honor Surveior
            '5102' => '704', // Beban Honor Verifikator → Beban Honor Verifikator
            '5103' => '703', // Beban Honor Rekomendator → Beban Honor Rekomendator
            '5104' => '706', // Beban PPh 21 Surveior → Beban Operasional
            '5105' => '713', // Beban Transportasi Survei → Beban Transportasi dan Uang Harian
            '5106' => '713', // Beban Penginapan Survei → Beban Transportasi dan Uang Harian
            '5107' => '713', // Beban Makan Survei → Beban Transportasi dan Uang Harian
            '5201' => '701', // Beban Gaji Karyawan → Gaji
            '5202' => '701', // Beban THR & Bonus → Gaji
            '5203' => '706', // Beban BPJS Kesehatan → Beban Operasional
            '5204' => '706', // Beban BPJS Ketenagakerjaan → Beban Operasional
            '5301' => '706', // Beban Listrik & Air → Beban Operasional
            '5302' => '706', // Beban Internet & Telepon → Beban Operasional
            '5303' => '710', // Beban Sewa Kantor → Beban Sewa
            '5304' => '706', // Beban ATK & Perlengkapan → Beban Operasional
            '5305' => '706', // Beban Perbaikan & Pemeliharaan → Beban Operasional
            '5306' => '706', // Beban Hosting & Server → Beban Operasional
            '5307' => '713', // Beban Transportasi Kantor → Beban Transportasi dan Uang Harian
            '5308' => '706', // Beban Marketing & Promosi → Beban Operasional
            '5309' => '706', // Beban Jasa Profesional → Beban Operasional
            '5310' => '706', // Beban Asuransi → Beban Operasional
            '5311' => '708', // Beban Penyusutan → Beban Penyusutan
            '5312' => '709', // Beban Administrasi Bank → Beban Admin Bank
            '5313' => '706', // Beban PPN Tidak Dapat Dikreditkan → Beban Operasional
            '6101' => '706', // Beban Bunga Pinjaman → Beban Operasional
            '6102' => '706', // Beban Lain-Lain → Beban Operasional
        ];
    }

    /**
     * Kode piutang survei untuk jenis faskes tertentu.
     *
     * Jenis faskes yang tidak dikenali memakai akun Puskesmas — kode
     * pertama pada master, sehingga hasilnya deterministik.
     */
    public static function kodePiutangSurvey(?string $namaJenisFaskes): string
    {
        return self::PIUTANG_SURVEI[self::tipeSurvey($namaJenisFaskes)];
    }

    /**
     * Kode pendapatan survei untuk jenis faskes tertentu.
     */
    public static function kodePendapatanSurvey(?string $namaJenisFaskes): string
    {
        return self::PENDAPATAN_SURVEI[self::tipeSurvey($namaJenisFaskes)];
    }

    /**
     * Kode utang honor untuk peran tertentu.
     */
    public static function kodeUtangHonor(string $tipe): string
    {
        return self::UTANG_HONOR[$tipe] ?? '302';
    }

    /**
     * Kode beban honor untuk peran tertentu.
     */
    public static function kodeBebanHonor(string $tipe): string
    {
        return self::BEBAN_HONOR[$tipe] ?? '702';
    }

    /**
     * Jenis faskes → tipe survei (`puskesmas` / `klinik`).
     */
    public static function tipeSurvey(?string $namaJenisFaskes): string
    {
        $nama = mb_strtolower((string) $namaJenisFaskes);

        if (str_contains($nama, 'puskesmas')) {
            return 'puskesmas';
        }

        return 'klinik';
    }
}
