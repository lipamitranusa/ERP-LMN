<?php

use App\Services\Keuangan\CustomerCreditRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Batch C.1B-M — M-12: pemetaan akun kendali customer credit per tenant.
 *
 * Satu kolom nullable pada `lembaga`:
 *
 *   `customer_credit_liability_coa_id` → `coa.id` (ON DELETE RESTRICT)
 *
 * Sifat pemetaan:
 *
 * - **Fail-closed.** NULL berarti fitur customer credit belum boleh
 *   dipakai pada tenant itu.
 * - **Tidak ada nilai bawaan.** Tidak ada auto-assignment, tidak ada
 *   fallback ke `2106`, tidak ada lookup hardcode `2108` saat runtime.
 * - **Tidak ada data.** Migrasi ini tidak membuat baris `coa` dan tidak
 *   mengisi pemetaan mana pun. Provisioning COA dan assignment mapping
 *   adalah dua tahap terpisah yang **tidak** diotorisasi pada batch ini.
 *
 * Preseden: `lembaga.default_bank_coa_id` hanya `char(36)` nullable tanpa
 * FK. M-12 sengaja **tidak** menirunya — ia menambahkan FK `restrict`
 * supaya akun kendali yang sudah ditugaskan tidak bisa hilang tanpa
 * reviewed.
 *
 * `down()` memakai `CustomerCreditRollbackGuard` sebagai langkah pertama:
 * bila ada tenant yang sudah memetakan akun kendali, rollback ditolak
 * **sebelum** DDL apa pun dieksekusi.
 */
return new class extends Migration
{
    private const KOLOM = 'customer_credit_liability_coa_id';

    private const NAMA_FK = 'lembaga_customer_credit_liability_coa_id_fk';

    public function up(): void
    {
        if (! Schema::hasColumn('lembaga', self::KOLOM)) {
            Schema::table('lembaga', function (Blueprint $table) {
                $table->uuid(self::KOLOM)->nullable();
            });
        }

        if ($this->constraintAda(self::NAMA_FK)) {
            return;
        }

        DB::statement(
            'ALTER TABLE lembaga ADD CONSTRAINT '.self::NAMA_FK.' '
            .'FOREIGN KEY ('.self::KOLOM.') REFERENCES coa(id) '
            .'ON DELETE RESTRICT ON UPDATE RESTRICT'
        );
    }

    public function down(): void
    {
        // Preflight SEBELUM DDL apa pun: pemetaan akun kendali yang sudah
        // ditugaskan adalah bukti konfigurasi yang tidak boleh hilang.
        CustomerCreditRollbackGuard::assertRollbackAman();

        $this->lepasForeignKey();

        if (Schema::hasColumn('lembaga', self::KOLOM)) {
            Schema::table('lembaga', function (Blueprint $table) {
                $table->dropColumn(self::KOLOM);
            });
        }
    }

    private function lepasForeignKey(): void
    {
        if (! $this->constraintAda(self::NAMA_FK)) {
            return;
        }

        if ($this->isMysql()) {
            DB::statement('ALTER TABLE lembaga DROP FOREIGN KEY '.self::NAMA_FK);

            return;
        }

        DB::statement('ALTER TABLE lembaga DROP CONSTRAINT '.self::NAMA_FK);
    }

    private function constraintAda(string $nama): bool
    {
        if ($this->isMysql()) {
            return (bool) DB::selectOne(
                'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?
                 LIMIT 1',
                ['lembaga', $nama]
            );
        }

        return (bool) DB::selectOne(
            'SELECT 1 FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass',
            [$nama, 'lembaga']
        );
    }

    private function isMysql(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }
};
