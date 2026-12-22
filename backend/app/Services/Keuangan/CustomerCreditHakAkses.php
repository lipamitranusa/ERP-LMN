<?php

namespace App\Services\Keuangan;

/**
 * Definisi peran dan izin customer credit.
 *
 * Mekanisme hak akses proyek ini **sudah ada** dan tidak dikarang ulang:
 *
 *   `menu_actions(modul, action)`  →  nama izin
 *   `role_privileges(role_id, menu_action_id, diizinkan)`  →  hibah izin ke peran
 *   `akun_pengguna.role_id`  →  peran yang dipegang akun
 *
 * Jadi "izin granular" di sini bukan tabel permission baru, melainkan baris
 * `menu_actions` + `role_privileges` pada mekanisme yang sama dengan modul
 * lain (`Kontrak & Invoicing`, `Ledger/Keuangan`, dst).
 *
 * Pemisahan tugas (PO):
 *
 *   - **Finance Staff** — mengajukan dan mengeksekusi permintaan yang sudah
 *     disetujui.
 *   - **Finance Manager** — menyetujui atau menolak. Tidak mengeksekusi.
 *
 * Pemohon tidak boleh menyetujui permintaannya sendiri. Aturan itu ditegakkan
 * di lapisan servis (`CustomerCreditOtorisasi::assertBukanPemohon`), bukan
 * hanya di middleware — karena satu akun bisa memegang izin gabungan, dan
 * gabungan izin tidak boleh memutar balik pemisahan tugas.
 */
final class CustomerCreditHakAkses
{
    /** Modul tempat semua izin customer credit berada. */
    public const MODUL = 'Customer Credit';

    // ── Izin (dipetakan ke `menu_actions.action`) ───────────────────────

    /** Melihat saldo, reservasi, dan permintaan. */
    public const AKSI_LIHAT = 'Lihat';

    /** Mengajukan permintaan reservasi. */
    public const AKSI_AJUKAN = 'Ajukan';

    /** Menyetujui permintaan milik orang lain. */
    public const AKSI_SETUJUI = 'Setujui';

    /** Menolak permintaan milik orang lain. */
    public const AKSI_TOLAK = 'Tolak';

    /** Mengeksekusi permintaan yang sudah disetujui. */
    public const AKSI_EKSEKUSI = 'Eksekusi';

    /** Menjalankan rekonsiliasi. */
    public const AKSI_REKONSILIASI = 'Rekonsiliasi';

    /** Melihat jejak audit. */
    public const AKSI_AUDIT = 'Audit';

    /** Seluruh izin yang sah. */
    public const SEMUA_AKSI = [
        self::AKSI_LIHAT,
        self::AKSI_AJUKAN,
        self::AKSI_SETUJUI,
        self::AKSI_TOLAK,
        self::AKSI_EKSEKUSI,
        self::AKSI_REKONSILIASI,
        self::AKSI_AUDIT,
    ];

    // ── Peran ────────────────────────────────────────────────────────────

    /** Peran petugas keuangan. */
    public const PERAN_STAFF = 'Finance Staff';

    /** Peran manajer keuangan. */
    public const PERAN_MANAGER = 'Finance Manager';

    /**
     * Izin per peran.
     *
     * Manager **tidak** memegang `Eksekusi` secara bawaan: pemisahan tugas
     * mengharuskan eksekusi dilakukan pihak berbeda dari pemberi
     * persetujuan.
     *
     * @var array<string, array<int, string>>
     */
    public const IZIN_PERAN = [
        self::PERAN_STAFF => [
            self::AKSI_LIHAT,
            self::AKSI_AJUKAN,
            self::AKSI_EKSEKUSI,
            self::AKSI_REKONSILIASI,
        ],
        self::PERAN_MANAGER => [
            self::AKSI_LIHAT,
            self::AKSI_AJUKAN,
            self::AKSI_SETUJUI,
            self::AKSI_TOLAK,
            self::AKSI_REKONSILIASI,
            self::AKSI_AUDIT,
        ],
    ];

    /**
     * Izin yang hanya boleh dipakai setelah ada persetujuan orang lain.
     *
     * @var array<int, string>
     */
    public const IZIN_KEPUTUSAN = [
        self::AKSI_SETUJUI,
        self::AKSI_TOLAK,
    ];

    /**
     * Daftar peran yang boleh dibuat.
     *
     * @return array<int, string>
     */
    public static function daftarPeran(): array
    {
        return array_keys(self::IZIN_PERAN);
    }
}
