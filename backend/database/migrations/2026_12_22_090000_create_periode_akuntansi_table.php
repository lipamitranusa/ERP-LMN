<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master periode akuntansi — registri periode buku per lembaga.
 *
 * Satu baris = satu bulan buku pada satu lembaga. Tabel ini adalah
 * *master*: kemunculannya, rentang tanggalnya, dan apakah periode itu
 * boleh dipakai untuk pencatatan.
 *
 * Status "tertutup" TIDAK disimpan di sini. Penutupan periode tetap
 * dicatat di `periode_tutup` (satu sumber kebenaran untuk pembekuan
 * angka), supaya penambahan master ini tidak mengubah perilaku proteksi
 * akuntansi yang sudah berjalan di produksi.
 *
 * Kolom `status` di tabel ini hanya menyatakan apakah periode itu
 * *terdaftar* (`terdaftar`) atau *dinonaktifkan* (`nonaktif`). Periode
 * nonaktif ditolak untuk pencatatan jurnal baru; baris yang tidak ada
 * sama sekali tidak membatasi apa pun (fail-open), sehingga periode lama
 * yang belum dimasterkan tetap bisa dipakai.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('periode_akuntansi')) {
            return;
        }

        Schema::create('periode_akuntansi', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lembaga_id')->nullable()->index();
            $table->unsignedSmallInteger('tahun');
            $table->unsignedTinyInteger('bulan');
            $table->date('tanggal_mulai');
            $table->date('tanggal_selesai');
            $table->string('status', 20)->default('terdaftar');
            $table->text('catatan')->nullable();
            $table->uuid('dibuat_oleh')->nullable();
            $table->timestamps();

            $table->unique(['lembaga_id', 'tahun', 'bulan'], 'uniq_periode_akuntansi_lembaga_tahun_bulan');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('periode_akuntansi');
    }
};
