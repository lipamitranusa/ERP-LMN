<?php

namespace App\Providers;

use App\Models\AkunPengguna;
use App\Models\BuktiPembayaran;
use App\Models\CatatanRevisi;
use App\Models\ChecklistValidasi;
use App\Models\DokumenPermohonan;
use App\Models\HistoriAntrianPenugasan;
use App\Models\Invoice;
use App\Models\Laporan;
use App\Models\LaporanKendala;
use App\Models\LaporanPengerjaan;
use App\Models\LaporanVerifikasi;
use App\Models\LedgerEntry;
use App\Models\MenuAction;
use App\Models\NotifikasiTagihan;
use App\Models\Penugasan;
use App\Models\Pks;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Models\RolePrivilege;
use App\Models\SiklusAkreditasi;
use App\Models\SuratTugas;
use App\Models\TenagaAhli;
use App\Models\VerifikasiItem;
use App\Services\AuditService;
use App\Services\Keuangan\CustomerCreditRollbackGuard;
use App\Services\Keuangan\JurnalRollbackGuard;
use App\Services\Keuangan\TaxProvenanceRollbackGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AuditService::class, function ($app) {
            return new AuditService($app->make(Request::class));
        });
    }

    public function boot(): void
    {
        // Penjaga rollback migrasi penomoran jurnal (Batch B.1).
        //
        // `migrate:rollback` dan `migrate:reset` membongkar skema mulai
        // dari migrasi terbaru. Bila penomoran jurnal sudah dipakai,
        // rollback seperti itu akan meninggalkan skema setengah bongkar.
        // Penjaga ini menolak rollback **sebelum** satu pun `down()`
        // berjalan — sehingga tidak ada perubahan skema yang terjadi
        // ketika rollback ditolak.
        Event::listen(MigrationsStarted::class, function (MigrationsStarted $event): void {
            if ($event->method !== 'down') {
                return;
            }

            JurnalRollbackGuard::jagaPerintahRollback($event->options);

            // Penjaga yang sama untuk fondasi customer credit (Batch
            // C.1B-M). M-7 dan M-12 adalah satu unit skema; keduanya
            // diblokir bila sudah ada bukti keuangan.
            CustomerCreditRollbackGuard::jagaPerintahRollback($event->options);

            // Penjaga fondasi provenance pajak (Batch C.3B). M-15 dan M-16
            // adalah satu unit skema; M-15 membongkar kolom provenance
            // yang sudah tercatat dan memulihkan NOT NULL, sehingga
            // ditolak bila ada kewajiban pajak yang sudah membawa
            // provenance.
            TaxProvenanceRollbackGuard::jagaPerintahRollback($event->options);
        });

        // ── Perf safety net: throw kalau ada lazy load di non-production ──
        // Mengubah N+1 yang tidak terlihat menjadi exception yang langsung
        // menunjuk ke controller/model yang harus di-fix dengan with()/withCount().
        // Di production di-skip agar tidak menambah overhead runtime.
        Model::preventLazyLoading(! app()->isProduction());

        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by(strtolower((string) $request->input('login')).'|'.$request->ip()));
        // UUID route model binding
        Route::model('akun', AkunPengguna::class);
        Route::model('role', Role::class);
        Route::model('menuAction', MenuAction::class);
        Route::model('rolePrivilege', RolePrivilege::class);
        Route::model('siklus', SiklusAkreditasi::class);
        Route::model('dokumen', DokumenPermohonan::class);
        Route::model('catatan', CatatanRevisi::class);
        Route::model('checklist', ChecklistValidasi::class);
        Route::model('penugasan', Penugasan::class);
        Route::model('surat', SuratTugas::class);
        Route::model('kendala', LaporanKendala::class);
        Route::model('tenagaAhli', TenagaAhli::class);
        Route::model('histori', HistoriAntrianPenugasan::class);
        Route::model('laporan', LaporanPengerjaan::class);
        Route::model('laporanVerifikasi', LaporanVerifikasi::class);
        Route::model('verifikasiItem', VerifikasiItem::class);
        Route::model('notifikasiTagihan', NotifikasiTagihan::class);
        Route::model('pks', Pks::class);
        Route::model('invoice', Invoice::class);
        Route::model('bukti', BuktiPembayaran::class);
        Route::model('refund', RefundRequest::class);

        // Morph map untuk audit trail
        Relation::morphMap([
            'AkunPengguna' => AkunPengguna::class,
            'Role' => Role::class,
            'SiklusAkreditasi' => SiklusAkreditasi::class,
            'DokumenPermohonan' => DokumenPermohonan::class,
            'ChecklistValidasi' => ChecklistValidasi::class,
            'CatatanRevisi' => CatatanRevisi::class,
            'Penugasan' => Penugasan::class,
            'SuratTugas' => SuratTugas::class,
            'LaporanKendala' => LaporanKendala::class,
            'HistoriAntrianPenugasan' => HistoriAntrianPenugasan::class,
            'TenagaAhli' => TenagaAhli::class,
            'Laporan' => Laporan::class,
            'LaporanVerifikasi' => LaporanVerifikasi::class,
            'VerifikasiItem' => VerifikasiItem::class,
            'NotifikasiTagihan' => NotifikasiTagihan::class,
            'Pks' => Pks::class,
            'Invoice' => Invoice::class,
            'BuktiPembayaran' => BuktiPembayaran::class,
            'RefundRequest' => RefundRequest::class,
            'LedgerEntry' => LedgerEntry::class,
        ]);
    }
}
