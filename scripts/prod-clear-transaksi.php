<?php

/**
 * Pembersihan data transaksi di server produksi.
 *
 * Dipakai lewat: CLEAR_MODE=report|backup|clear php artisan tinker --execute='require ".../prod-clear-transaksi.php";'
 *
 * Tabel transaksi (dikosongkan) dan tabel master/konfigurasi (dipertahankan)
 * didefinisikan di bawah. Delete dilakukan berurutan anak -> induk supaya
 * foreign key tidak menolak.
 */

// ── Daftar tabel ──────────────────────────────────────────────────────────

$transaksi = [
    // Urutan hapus: child -> parent, mengikuti peta foreign key produksi.
    'hutang_pajak',                // -> ledger_entries, pembayaran_honor, akun_pengguna, lembaga
    'pembayaran_honor_detail',     // -> ledger_entries, pembayaran_honor
    'pembayaran_honor',            // -> akun_pengguna
    'refund_requests',             // -> invoice, ledger_entries, akun_pengguna
    'customer_credit_mutation',    // -> customer_credit, jurnal_umum, lembaga
    'customer_credit_reservation', // -> customer_credit, invoice, lembaga
    'notifikasi_tagihan',          // -> penugasan, siklus_akreditasi
    'bukti_pembayaran',            // -> invoice
    'invoice_items',               // -> invoice, biaya_per_jenis_faskes
    'ledger_entries',              // -> invoice, konfigurasi_pajak, tenaga_ahli, siklus_akreditasi
    'invoice',                     // -> pks, siklus_akreditasi, akun_pengguna
    'jurnal_umum_detail',          // -> coa, jurnal_umum
    'jurnal_umum',                 // -> lembaga
    'jurnal_nomor_urut',           // -> lembaga (pencacah nomor jurnal, direset)
    'verifikasi_items',            // -> laporan_verifikasi
    'laporan_verifikasi',          // -> laporan, penugasan, akun_pengguna
    'laporan_pengerjaan',          // -> penugasan
    'laporan_kendala',             // -> penugasan, tenaga_ahli, akun_pengguna
    'laporan',                     // -> penugasan
    'histori_pergantian_penugasan', // -> penugasan, siklus_akreditasi, tenaga_ahli
    'histori_antrian_penugasan',   // -> tenaga_ahli, akun_pengguna
    'surat_tugas',                 // -> penugasan, akun_pengguna
    'penugasan',                   // -> siklus_akreditasi, tenaga_ahli
    'dokumen_permohonan',          // -> siklus_akreditasi, akun_pengguna
    'checklist_validasi',          // -> siklus_akreditasi, akun_pengguna
    'catatan_revisi',              // -> siklus_akreditasi, akun_pengguna
    'pks',                         // -> siklus_akreditasi, akun_pengguna
    'siklus_akreditasi',           // -> faskes, lembaga
];

$master = [
    'lembaga',
    'faskes',
    'jenis_faskes',
    'coa',
    'kategori_jurnal',
    'tenaga_ahli',
    'master_biaya_tenaga_ahli',
    'biaya_per_jenis_faskes',
    'pks_templates',
    'konfigurasi_pajak',
    'konfigurasi_penugasan',
    'periode_akuntansi',
    'periode_tutup',
    'customer_credit',
    'notifikasi_template',
    'roles',
    'role_privileges',
    'menu_actions',
    'akun_pengguna',
    'akun_pengguna_lembaga',
    'mail_settings',
    'payment_settings',
    'whatsapp_settings',
];

// Kolom yang menyimpan path file R2 milik transaksi. File R2 dihapus HANYA
// kalau path-nya benar-benar dirujuk baris yang dihapus — bukan massal per
// prefix modul, supaya logo lembaga & file lain tetap aman.
$pathKolom = [
    'bukti_pembayaran' => ['path_bukti'],
    'dokumen_permohonan' => ['path_file'],
    'hutang_pajak' => ['path_bukti_setor'],
    'jurnal_umum' => ['path_lampiran'],
    'laporan_pengerjaan' => ['path_file'],
    'pembayaran_honor' => ['path_bukti_transfer'],
    'pks' => ['path_docx', 'path_lampiran_pdf', 'path_pdf', 'path_signed_pdf', 'path_tanda_tangan'],
    'surat_tugas' => ['path_pdf'],
];

/**
 * Kumpulkan path R2 yang dirujuk baris pada tabel transaksi.
 */
function kumpulkanPathR2(array $pathKolom): array
{
    $paths = [];

    foreach ($pathKolom as $tabel => $kolom) {
        foreach ($kolom as $c) {
            try {
                $rows = DB::table($tabel)->whereNotNull($c)->pluck($c);
            } catch (Throwable $e) {
                continue;
            }
            foreach ($rows as $p) {
                if (is_string($p) && $p !== '') {
                    $paths[$p] = true;
                }
            }
        }
    }

    return array_keys($paths);
}

$mode = getenv('CLEAR_MODE') ?: 'report';
$stamp = date('Ymd-His');
// Backup disimpan di luar repo server supaya tidak ikut ter-commit.
$backupDir = getenv('BACKUP_DIR') ?: (getenv('HOME').'/backup-transaksi-'.$stamp);

function hitung(string $tabel): int
{
    try {
        return (int) DB::table($tabel)->count();
    } catch (Throwable $e) {
        return -1;
    }
}

// ── report ────────────────────────────────────────────────────────────────

if ($mode === 'report') {
    echo "TABEL TRANSAKSI (akan dikosongkan)\n";
    foreach ($transaksi as $t) {
        printf("  %-32s %d\n", $t, hitung($t));
    }
    echo "\nTABEL MASTER/KONFIGURASI (dipertahankan)\n";
    foreach ($master as $t) {
        printf("  %-32s %d\n", $t, hitung($t));
    }

    exit(0);
}

// ── backup ────────────────────────────────────────────────────────────────

if ($mode === 'backup') {
    if (! is_dir($backupDir)) {
        mkdir($backupDir, 0755, true);
    }

    $total = 0;
    foreach ($transaksi as $t) {
        $rows = DB::table($t)->get();
        file_put_contents(
            $backupDir.'/'.$t.'.json',
            json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        $total += $rows->count();
        printf("  backup %-32s %d baris\n", $t, $rows->count());
    }

    // Salinan file R2 yang dirujuk baris transaksi ke backup lokal server.
    $r2Dir = $backupDir.'/r2';
    $fileCount = 0;
    try {
        foreach (kumpulkanPathR2($pathKolom) as $f) {
            if (! Storage::disk('r2')->exists($f)) {
                continue;
            }
            $target = $r2Dir.'/'.$f;
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0755, true);
            }
            file_put_contents($target, Storage::disk('r2')->get($f));
            $fileCount++;
        }
        echo "  backup R2: {$fileCount} file\n";
    } catch (Throwable $e) {
        echo '  backup R2 GAGAL: '.$e->getMessage()."\n";
    }

    file_put_contents($backupDir.'/MANIFEST.json', json_encode([
        'stamp' => $stamp,
        'transaksi' => $transaksi,
        'master' => $master,
        'path_r2_dihapus' => kumpulkanPathR2($pathKolom),
        'jumlah_baris' => $total,
        'jumlah_file_r2' => $fileCount,
    ], JSON_PRETTY_PRINT));

    echo "\nBACKUP SELESAI: {$backupDir} (baris: {$total}, file R2: {$fileCount})\n";

    exit(0);
}

// ── clear ─────────────────────────────────────────────────────────────────

if ($mode !== 'clear') {
    fwrite(STDERR, "mode tidak dikenal: {$mode}\n");

    exit(1);
}

$sebelum = [];
foreach ($transaksi as $t) {
    $sebelum[$t] = hitung($t);
}

// Path R2 yang dirujuk baris yang akan dihapus — dikumpulkan SEBELUM delete.
$pathTerhapus = kumpulkanPathR2($pathKolom);
echo 'file R2 yang dirujuk baris transaksi: '.count($pathTerhapus)."\n";

DB::transaction(function () use ($transaksi) {
    foreach ($transaksi as $t) {
        $n = DB::table($t)->delete();
        printf("  hapus %-32s %d baris\n", $t, $n);
    }
});

echo "\nHapus file R2 yang dirujuk baris yang dihapus\n";
$fileHapus = 0;

if (getenv('CLEAR_R2') !== '1') {
    echo "  DITAHAN: hapus file R2 butuh CLEAR_R2=1 (bucket erp-attachments)\n";
} else {
    try {
        foreach (array_chunk($pathTerhapus, 25) as $chunk) {
            $ok = Storage::disk('r2')->delete($chunk);
            $fileHapus += count($chunk);
            if ($ok === false) {
                echo '  PERINGATAN: sebagian file R2 gagal dihapus'."\n";
            }
        }
        echo "  hapus file R2: {$fileHapus}\n";
    } catch (Throwable $e) {
        echo '  HAPUS R2 GAGAL: '.$e->getMessage()."\n";
    }
}

echo "\nVERIFIKASI\n";
foreach ($transaksi as $t) {
    $sisa = hitung($t);
    $status = $sisa === 0 ? 'OK' : 'PERIKSA';
    printf("  %-32s sebelum=%-5d sesudah=%-5d %s\n", $t, $sebelum[$t], $sisa, $status);
}

echo "\nMASTER (harus utuh)\n";
foreach ($master as $t) {
    printf("  %-32s %d\n", $t, hitung($t));
}
