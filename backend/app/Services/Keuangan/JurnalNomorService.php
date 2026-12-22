<?php

namespace App\Services\Keuangan;

use App\Exceptions\JurnalKodePenomoranException;
use App\Exceptions\JurnalKonteksLembagaException;
use App\Exceptions\JurnalNomorException;
use App\Models\Lembaga;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Generator nomor jurnal terpusat (Batch B).
 *
 * Format yang disetujui: `PREFIX/KODE_LEMBAGA/YYYY/MM/NNNN`.
 *
 * Nomor dibuat dari counter persisten di tabel `jurnal_nomor_urut` dengan
 * partisi (lembaga_id, prefix, tahun, bulan). Alokasi counter bersifat
 * atomik dan dilakukan di dalam transaksi yang sama dengan penyimpanan
 * jurnal, sehingga:
 *
 * - Transaksi yang rollback penuh mengembalikan counter (nomor provisional
 *   yang tidak pernah dikomit tidak dianggap "issued").
 * - Nomor yang sudah dikomit tidak akan dipakai ulang: penghapusan jurnal
 *   tidak pernah menurunkan counter.
 */
class JurnalNomorService
{
    /**
     * Lebar minimum bagian urutan pada nomor jurnal.
     */
    public const LEBAR_MINIMUM = 4;

    /**
     * Batas panjang kolom `jurnal_umum.nomor`.
     */
    public const PANJANG_MAKSIMAL_NOMOR = 50;

    /**
     * Nomor urut maksimum sebelum counter dianggap melimpah.
     */
    private const URUTAN_MAKSIMAL = 999999999999999999;

    /**
     * Buat nomor jurnal baru.
     *
     * @param  string  $lembagaId  Tenant pemilik jurnal (wajib eksplisit).
     * @param  string  $prefix  Prefix dari registry `JurnalNomorPrefix`.
     * @param  CarbonInterface  $tanggal  Tanggal posting efektif jurnal.
     */
    public function generate(string $lembagaId, string $prefix, CarbonInterface $tanggal): string
    {
        $prefix = JurnalNomorPrefix::normalisasi($prefix);

        if (! JurnalNomorPrefix::valid($prefix)) {
            throw new JurnalNomorException("Prefix jurnal tidak dikenal: {$prefix}.");
        }

        $this->assertSkemaSiap();

        $lembaga = Lembaga::withoutGlobalScope('lembaga')->find($lembagaId);

        if (! $lembaga instanceof Lembaga) {
            throw new JurnalKonteksLembagaException('Lembaga penomoran jurnal tidak valid.');
        }

        $kode = $lembaga->kode_penomoran_jurnal;

        if (! is_string($kode) || trim($kode) === '') {
            throw new JurnalKodePenomoranException(
                "Kode penomoran jurnal untuk lembaga {$lembaga->id} belum dikonfigurasi. Jurnal baru ditolak sampai kode tersedia."
            );
        }

        $tahun = (int) $tanggal->year;
        $bulan = (int) $tanggal->month;
        $urut = $this->alokasiUrutan($lembaga->id, $prefix, $tahun, $bulan);

        $nomor = sprintf(
            '%s/%s/%04d/%02d/%s',
            $prefix,
            $kode,
            $tahun,
            $bulan,
            str_pad((string) $urut, self::LEBAR_MINIMUM, '0', STR_PAD_LEFT)
        );

        if (strlen($nomor) > self::PANJANG_MAKSIMAL_NOMOR) {
            throw new JurnalNomorException(
                "Nomor jurnal sepanjang {$nomor} melebihi batas kolom nomor ({self::PANJANG_MAKSIMAL_NOMOR} karakter)."
            );
        }

        return $nomor;
    }

    /**
     * Pastikan skema penomoran sudah siap sebelum nomor diterbitkan.
     *
     * Aplikasi baru bisa berjalan di atas skema lama. Tanpa pemeriksaan ini
     * kegagalan muncul sebagai galat SQL yang membingungkan (tabel counter
     * belum ada) atau sebagai "kode belum dikonfigurasi" padahal kolomnya
     * memang belum ada. Keduanya menutup aktivasi numbering baru dengan
     * pesan yang menyesatkan.
     */
    private function assertSkemaSiap(): void
    {
        if (! Schema::hasTable('jurnal_nomor_urut')) {
            throw new JurnalNomorException(
                'Skema penomoran jurnal belum siap: tabel jurnal_nomor_urut belum ada. '
                .'Jurnal baru ditolak sampai migrasi tahap counter dijalankan.'
            );
        }

        if (! Schema::hasColumn('lembaga', 'kode_penomoran_jurnal')) {
            throw new JurnalNomorException(
                'Skema penomoran jurnal belum siap: kolom lembaga.kode_penomoran_jurnal belum ada. '
                .'Jurnal baru ditolak sampai migrasi tahap kode tenant dijalankan.'
            );
        }
    }

    /**
     * Alokasikan urutan berikutnya untuk satu partisi sekuens.
     */
    private function alokasiUrutan(string $lembagaId, string $prefix, int $tahun, int $bulan): int
    {
        if ($tahun < 1900 || $tahun > 9999) {
            throw new JurnalNomorException("Tahun penomoran jurnal tidak valid: {$tahun}.");
        }

        if ($bulan < 1 || $bulan > 12) {
            throw new JurnalNomorException("Bulan penomoran jurnal tidak valid: {$bulan}.");
        }

        $alokasi = fn (): int => $this->incrementCounter($lembagaId, $prefix, $tahun, $bulan);

        // Alokasi mengikuti transaksi pemanggil bila ada (preferred model:
        // counter dan jurnal dikomit/rollback bersama). Bila dipanggil
        // tanpa transaksi, alokasi dibungkus transaksi sendiri.
        if (DB::transactionLevel() > 0) {
            return $alokasi();
        }

        return DB::transaction($alokasi, 3);
    }

    /**
     * Naikkan counter partisi secara atomik dan kembalikan nilai barunya.
     *
     * PostgreSQL: satu statement `INSERT ... ON CONFLICT DO UPDATE ...
     * RETURNING` — aman ketika baris counter belum ada maupun sudah ada.
     *
     * MySQL: `INSERT ... ON DUPLICATE KEY UPDATE` menambah counter secara
     * atomik dan mengunci baris; nilai yang dialokasikan diambil dengan
     * locking read pada koneksi yang sama.
     */
    private function incrementCounter(string $lembagaId, string $prefix, int $tahun, int $bulan): int
    {
        $driver = DB::connection()->getDriverName();
        $id = (string) Str::uuid();
        $now = now();

        if ($driver === 'pgsql') {
            $row = DB::selectOne(
                'INSERT INTO jurnal_nomor_urut (id, lembaga_id, prefix, tahun, bulan, nomor_urut, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, 1, ?, ?)
                 ON CONFLICT (lembaga_id, prefix, tahun, bulan)
                 DO UPDATE SET nomor_urut = jurnal_nomor_urut.nomor_urut + 1, updated_at = ?
                 RETURNING nomor_urut',
                [$id, $lembagaId, $prefix, $tahun, $bulan, $now, $now, $now]
            );
        } elseif ($driver === 'mysql') {
            DB::statement(
                'INSERT INTO jurnal_nomor_urut (id, lembaga_id, prefix, tahun, bulan, nomor_urut, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, 1, ?, ?)
                 ON DUPLICATE KEY UPDATE nomor_urut = nomor_urut + 1, updated_at = ?',
                [$id, $lembagaId, $prefix, $tahun, $bulan, $now, $now, $now]
            );

            $row = DB::selectOne(
                'SELECT nomor_urut FROM jurnal_nomor_urut
                 WHERE lembaga_id = ? AND prefix = ? AND tahun = ? AND bulan = ?
                 FOR UPDATE',
                [$lembagaId, $prefix, $tahun, $bulan]
            );
        } else {
            throw new JurnalNomorException("Driver database tidak didukung untuk penomoran jurnal: {$driver}.");
        }

        if (! $row || ! isset($row->nomor_urut)) {
            throw new JurnalNomorException('Gagal mengalokasikan urutan nomor jurnal.');
        }

        $urut = (int) $row->nomor_urut;

        if ($urut < 1 || $urut > self::URUTAN_MAKSIMAL) {
            throw new JurnalNomorException("Urutan nomor jurnal tidak valid: {$urut}.");
        }

        return $urut;
    }
}
