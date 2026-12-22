<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Periode tutup buku — penanda bahwa satu bulan sudah "final".
 *
 * Setelah ditutup, tidak boleh ada jurnal baru (atau hapus jurnal) yang
 * bertanggal di bulan tersebut, sehingga laporan yang sudah dipakai
 * audit tidak berubah diam-diam.
 *
 * Satu baris = satu bulan pada satu lembaga. Baris tidak dihapus saat
 * periode dibuka kembali — statusnya diubah ke "dibuka" supaya riwayat
 * audit tetap terbaca.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('periode_tutup')) {
            return;
        }

        Schema::create('periode_tutup', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lembaga_id')->nullable()->index();
            $table->unsignedSmallInteger('tahun');
            $table->unsignedTinyInteger('bulan');
            $table->string('status', 20)->default('tertutup');
            $table->text('catatan')->nullable();
            $table->uuid('ditutup_oleh')->nullable();
            $table->timestamp('ditutup_pada')->nullable();
            $table->uuid('dibuka_oleh')->nullable();
            $table->timestamp('dibuka_pada')->nullable();
            $table->text('alasan_buka')->nullable();
            $table->timestamps();

            $table->unique(['lembaga_id', 'tahun', 'bulan'], 'uniq_periode_tutup_lembaga_tahun_bulan');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('periode_tutup');
    }
};
