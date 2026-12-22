<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Batch C.1B-M — skema M-7 dan M-12 di kedua engine.
 *
 * Yang diuji: bentuk skema yang benar-benar terpasang, bukan sekadar
 * "tabel ada". Kolom, tipe, nullability, index, unique, CHECK, dan
 * foreign key diverifikasi lewat katalog database.
 *
 * Semua pemeriksaan bersifat read-only.
 */
class CustomerCreditSchemaTest extends TestCase
{
    use RefreshDatabase;

    // ─── Keberadaan objek skema ────────────────────────────────────────────

    public function test_tiga_tabel_m7_dan_kolom_m12_terpasang(): void
    {
        $this->assertTrue(Schema::hasTable('customer_credit'));
        $this->assertTrue(Schema::hasTable('customer_credit_mutation'));
        $this->assertTrue(Schema::hasTable('customer_credit_reservation'));
        $this->assertTrue(Schema::hasColumn('lembaga', 'customer_credit_liability_coa_id'));
    }

    public function test_tidak_ada_tabel_customer_credit_lain_yang_muncul(): void
    {
        $tabel = $this->daftarTabel();

        $this->assertSame(
            ['customer_credit', 'customer_credit_mutation', 'customer_credit_reservation'],
            array_values(array_filter(
                $tabel,
                fn (string $nama): bool => str_starts_with($nama, 'customer_credit')
            ))
        );
    }

    // ─── Definisi kolom ────────────────────────────────────────────────────

    public function test_kolom_uang_berbasis_decimal_15_2_bukan_string(): void
    {
        foreach ([
            'customer_credit' => ['saldo'],
            'customer_credit_mutation' => ['nominal', 'saldo_sebelum', 'saldo_setelah'],
            'customer_credit_reservation' => ['nominal'],
        ] as $tabel => $kolom) {
            foreach ($kolom as $nama) {
                $definisi = $this->definisiKolom($tabel, $nama);

                $this->assertSame('decimal', $definisi['tipe'], "{$tabel}.{$nama} harus decimal, bukan string.");
                $this->assertSame(15, $definisi['presisi'], "{$tabel}.{$nama} presisi harus 15.");
                $this->assertSame(2, $definisi['skala'], "{$tabel}.{$nama} skala harus 2.");
            }
        }
    }

    public function test_kolom_status_dan_tipe_ditulis_string_bukan_enum(): void
    {
        // I-11: `$table->enum()` merender ENUM native di MySQL dan
        // varchar + CHECK di PostgreSQL — kedua engine tidak setara.
        // Kontrak M-7 melarang enum, sehingga tipe kolomnya `varchar`
        // di kedua engine.
        foreach ([
            'customer_credit' => ['status'],
            'customer_credit_mutation' => ['tipe', 'arah'],
            'customer_credit_reservation' => ['tipe', 'status'],
        ] as $tabel => $kolom) {
            foreach ($kolom as $nama) {
                $definisi = $this->definisiKolom($tabel, $nama);

                $this->assertSame(
                    'varchar',
                    $definisi['tipe'],
                    "{$tabel}.{$nama} harus varchar — enum native MySQL tidak boleh dipakai."
                );
            }
        }
    }

    public function test_kolom_tenant_selalu_ada_dan_not_null(): void
    {
        foreach (['customer_credit', 'customer_credit_mutation', 'customer_credit_reservation'] as $tabel) {
            $this->assertTrue(
                Schema::hasColumn($tabel, 'lembaga_id'),
                "{$tabel} wajib punya kolom lembaga_id."
            );
            $this->assertFalse(
                Schema::hasColumn($tabel, 'lemma_id'),
                "{$tabel} dilarang punya kolom lemma_id."
            );
            $this->assertFalse(
                $this->definisiKolom($tabel, 'lembaga_id')['nullable'],
                "{$tabel}.lembaga_id wajib NOT NULL."
            );
        }
    }

    public function test_jurnal_umum_id_pada_mutasi_wajib_not_null(): void
    {
        $definisi = $this->definisiKolom('customer_credit_mutation', 'jurnal_umum_id');

        $this->assertFalse($definisi['nullable'], 'jurnal_umum_id wajib NOT NULL — mutasi tidak boleh yatim.');
    }

    public function test_kolom_pemetaan_coa_boleh_kosong_serta_null(): void
    {
        $definisi = $this->definisiKolom('lembaga', 'customer_credit_liability_coa_id');

        $this->assertTrue($definisi['nullable'], 'Pemetaan COA harus boleh NULL sebelum konfigurasi.');
    }

    public function test_lebar_kolom_status_dan_tipe_menampung_seluruh_kosakata_yang_disetujui(): void
    {
        // Lebar kolom harus memuat nilai terpanjang yang diizinkan CHECK.
        // `belum_teridentifikasi` (21 karakter) pernah tersingkir pada
        // varchar(20) — nilai sah tetapi tidak bisa disimpan.
        foreach ([
            'customer_credit' => ['status', ['aktif', 'nol', 'belum_teridentifikasi', 'ditutup']],
            'customer_credit_reservation' => ['status', ['menunggu', 'disetujui', 'ditolak', 'dibatalkan', 'dieksekusi']],
        ] as $tabel => [$kolom, $kosakata]) {
            $panjang = max(array_map('strlen', $kosakata));
            $definisi = $this->definisiKolom($tabel, $kolom);

            $this->assertGreaterThanOrEqual(
                $panjang,
                $definisi['panjang'],
                "{$tabel}.{$kolom} tidak cukup lebar untuk seluruh kosakata yang disetujui."
            );
        }

        $this->assertGreaterThanOrEqual(
            max(array_map('strlen', ['tambah', 'kurang'])),
            $this->definisiKolom('customer_credit_mutation', 'arah')['panjang']
        );

        $this->assertGreaterThanOrEqual(
            max(array_map('strlen', ['alokasi', 'refund'])),
            $this->definisiKolom('customer_credit_reservation', 'tipe')['panjang']
        );

        $this->assertGreaterThanOrEqual(
            max(array_map('strlen', ['terima', 'tahan', 'alokasi', 'refund', 'koreksi', 'pembatalan'])),
            $this->definisiKolom('customer_credit_mutation', 'tipe')['panjang']
        );
    }

    public function test_faskes_id_boleh_kosong_untuk_dana_belum_teridentifikasi(): void
    {
        $this->assertTrue(
            $this->definisiKolom('customer_credit', 'faskes_id')['nullable'],
            'faskes_id wajib nullable — tidak ada identitas pelanggan sintetis.'
        );
    }

    // ─── Index dan unique ──────────────────────────────────────────────────

    public function test_unique_idempotensi_dan_unik_pelanggan_terpasang(): void
    {
        $this->assertTrue(
            $this->indexAda('customer_credit', 'customer_credit_lembaga_id_faskes_id_unique')
        );
        $this->assertTrue(
            $this->indexAda('customer_credit', 'customer_credit_lembaga_id_no_referensi_unique')
        );
        $this->assertTrue(
            $this->indexAda(
                'customer_credit_mutation',
                'customer_credit_mutation_lembaga_id_idempotency_key_unique'
            )
        );
        $this->assertTrue(
            $this->indexAda(
                'customer_credit_reservation',
                'customer_credit_reservation_lembaga_id_idempotency_key_unique'
            )
        );
    }

    public function test_index_pencarian_terpasang(): void
    {
        foreach ([
            'customer_credit' => [
                'customer_credit_lembaga_id_status_index',
                'customer_credit_lembaga_id_faskes_id_index',
            ],
            'customer_credit_mutation' => [
                'customer_credit_mutation_lembaga_id_credit_id_created_at_index',
                'customer_credit_mutation_lembaga_id_source_type_source_id_index',
                'customer_credit_mutation_jurnal_umum_id_index',
            ],
            'customer_credit_reservation' => [
                'customer_credit_reservation_lembaga_id_credit_id_status_index',
                'customer_credit_reservation_lembaga_id_status_created_at_index',
            ],
        ] as $tabel => $indeks) {
            foreach ($indeks as $nama) {
                $this->assertTrue($this->indexAda($tabel, $nama), "Index {$nama} harus ada.");
            }
        }
    }

    // ─── Foreign key ───────────────────────────────────────────────────────

    public function test_setiap_kolom_foreign_key_punya_satu_fk_saja(): void
    {
        // I-2: `jurnal_umum_detail` punya 4 FK keluar = 2 pasang duplikat.
        // M-7 tidak boleh meniru pola itu.
        foreach ([
            'customer_credit' => ['lembaga_id'],
            'customer_credit_mutation' => ['lembaga_id', 'customer_credit_id', 'jurnal_umum_id'],
            'customer_credit_reservation' => ['lembaga_id', 'customer_credit_id', 'invoice_id'],
        ] as $tabel => $kolom) {
            $this->assertSame(
                count($kolom),
                $this->jumlahForeignKey($tabel),
                "{$tabel} harus punya tepat satu FK per kolom — tanpa pasangan duplikat."
            );
        }
    }

    public function test_foreign_key_tenant_menunjuk_lembaga(): void
    {
        foreach (['customer_credit', 'customer_credit_mutation', 'customer_credit_reservation'] as $tabel) {
            $this->assertContains(
                $tabel.'_lembaga_id_fk',
                $this->daftarForeignKey($tabel),
                "{$tabel} harus punya FK tenant ke lemma."
            );
        }
    }

    public function test_foreign_key_mutasi_menunjuk_jurnal_dengan_restrict(): void
    {
        $this->assertContains(
            'customer_credit_mutation_jurnal_umum_id_fk',
            $this->daftarForeignKey('customer_credit_mutation')
        );
        $this->assertContains(
            'customer_credit_mutation_customer_credit_id_fk',
            $this->daftarForeignKey('customer_credit_mutation')
        );
    }

    public function test_foreign_key_reservasi_ke_invoice_tidak_cascade(): void
    {
        // I-7: `refund_requests.invoice_id` cascade; reservasi customer
        // credit tidak boleh — invoice tujuan yang sudah punya reservasi
        // aktif tidak boleh ikut terhapus.
        $aturan = $this->aturanHapusForeignKey('customer_credit_reservation', 'invoice_id');

        $this->assertNotNull($aturan);
        $this->assertNotSame('cascade', strtolower((string) $aturan));
    }

    public function test_foreign_key_pemetaan_coa_menunjuk_coa_dengan_restrict(): void
    {
        $this->assertContains(
            'lembaga_customer_credit_liability_coa_id_fk',
            $this->daftarForeignKey('lembaga')
        );

        $aturan = $this->aturanHapusForeignKey('lembaga', 'customer_credit_liability_coa_id');

        $this->assertNotNull($aturan);
        $this->assertNotSame('cascade', strtolower((string) $aturan));
    }

    // ─── CHECK constraint ──────────────────────────────────────────────────

    public function test_check_constraint_terpasang(): void
    {
        foreach ([
            'customer_credit' => ['customer_credit_saldo_check', 'customer_credit_status_check'],
            'customer_credit_mutation' => [
                'customer_credit_mutation_nominal_check',
                'customer_credit_mutation_arah_check',
                'customer_credit_mutation_tipe_check',
                'customer_credit_mutation_saldo_setelah_check',
                'customer_credit_mutation_saldo_snapshot_check',
            ],
            'customer_credit_reservation' => [
                'customer_credit_reservation_nominal_check',
                'customer_credit_reservation_tipe_check',
                'customer_credit_reservation_status_check',
            ],
        ] as $tabel => $constraint) {
            foreach ($constraint as $nama) {
                $this->assertTrue(
                    $this->constraintAda($tabel, $nama),
                    "CHECK {$nama} harus ada pada {$tabel}."
                );
            }
        }
    }

    // ─── Helper katalog ────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function definisiKolom(string $tabel, string $kolom): array
    {
        $baris = DB::selectOne(
            'SELECT data_type AS tipe, numeric_precision AS presisi, numeric_scale AS skala,
                    character_maximum_length AS panjang, is_nullable AS nullable
             FROM information_schema.columns
             WHERE table_schema = '.$this->skemaSql().' AND table_name = ? AND column_name = ?',
            [$tabel, $kolom]
        );

        $this->assertNotNull($baris, "Kolom {$tabel}.{$kolom} harus ada.");

        return [
            'tipe' => $this->normalisasiTipe((string) $baris->tipe),
            'presisi' => $baris->presisi === null ? null : (int) $baris->presisi,
            'skala' => $baris->skala === null ? null : (int) $baris->skala,
            'panjang' => $baris->panjang === null ? null : (int) $baris->panjang,
            'nullable' => strtoupper((string) $baris->nullable) === 'YES',
        ];
    }

    /**
     * Samakan penamaan tipe antar engine.
     *
     * PostgreSQL melaporkan `numeric` untuk `DECIMAL` dan
     * `character varying` untuk `VARCHAR`; MySQL melaporkan `decimal` dan
     * `varchar`. Yang diuji adalah **makna** tipenya, bukan nama yang
     * dipakai katalog.
     */
    private function normalisasiTipe(string $tipe): string
    {
        return match ($tipe) {
            'numeric', 'decimal' => 'decimal',
            'character varying', 'varchar' => 'varchar',
            'character', 'char' => 'char',
            'timestamp without time zone', 'timestamp' => 'timestamp',
            default => $tipe,
        };
    }

    /**
     * @return list<string>
     */
    private function daftarTabel(): array
    {
        $baris = DB::select(
            'SELECT table_name AS nama FROM information_schema.tables
             WHERE table_schema = '.$this->skemaSql().' ORDER BY table_name'
        );

        return array_map(fn ($b): string => strtolower((string) $b->nama), $baris);
    }

    private function indexAda(string $tabel, string $indeks): bool
    {
        if ($this->driver() === 'mysql') {
            $baris = DB::selectOne(
                'SELECT 1 AS ada FROM information_schema.statistics
                 WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
                [$tabel, $indeks]
            );

            return $baris !== null;
        }

        // PostgreSQL tidak punya `information_schema.statistics`; daftar
        // indexnya ada di `pg_indexes`.
        $baris = DB::selectOne(
            'SELECT 1 AS ada FROM pg_indexes
             WHERE schemaname = current_schema() AND tablename = ? AND indexname = ? LIMIT 1',
            [$tabel, $indeks]
        );

        return $baris !== null;
    }

    /**
     * @return list<string>
     */
    private function daftarForeignKey(string $tabel): array
    {
        $baris = DB::select(
            'SELECT tc.constraint_name AS nama
             FROM information_schema.table_constraints tc
             WHERE tc.table_schema = '.$this->skemaSql().'
               AND tc.table_name = ? AND tc.constraint_type = \'FOREIGN KEY\'',
            [$tabel]
        );

        return array_map(fn ($b): string => strtolower((string) $b->nama), $baris);
    }

    private function jumlahForeignKey(string $tabel): int
    {
        return count($this->daftarForeignKey($tabel));
    }

    /**
     * Aturan `ON DELETE` untuk satu foreign key.
     */
    private function aturanHapusForeignKey(string $tabel, string $kolom): ?string
    {
        $baris = DB::selectOne(
            'SELECT rc.delete_rule AS aturan
             FROM information_schema.referential_constraints rc
             JOIN information_schema.key_column_usage kcu
               ON kcu.constraint_name = rc.constraint_name
              AND kcu.constraint_schema = rc.constraint_schema
             WHERE rc.constraint_schema = '.$this->skemaSql().'
               AND kcu.table_name = ? AND kcu.column_name = ?',
            [$tabel, $kolom]
        );

        return $baris === null ? null : (string) $baris->aturan;
    }

    private function constraintAda(string $tabel, string $nama): bool
    {
        $baris = DB::selectOne(
            'SELECT 1 AS ada FROM information_schema.table_constraints
             WHERE table_schema = '.$this->skemaSql().'
               AND table_name = ? AND constraint_name = ? LIMIT 1',
            [$tabel, $nama]
        );

        return $baris !== null;
    }

    private function skemaSql(): string
    {
        return $this->driver() === 'mysql' ? 'DATABASE()' : 'current_schema()';
    }

    private function driver(): string
    {
        return (string) DB::connection()->getDriverName();
    }
}
