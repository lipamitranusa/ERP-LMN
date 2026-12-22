<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\PaymentSetting;
use App\Models\WhatsAppSetting;
use App\Services\AttachmentService;
use App\Services\Notification\WhatsAppChannel;
use App\Services\Payment\MidtransDriver;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\MailFake;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class TestEnvironmentSafetyTest extends TestCase
{
    public function test_remote_adapters_are_isolated_and_local_attachment_replacement_works(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            $index = DB::select("SHOW INDEX FROM konfigurasi_penugasan WHERE Key_name = 'konfigurasi_penugasan_kunci_global_unique'");
            $this->assertCount(2, $index);
            $this->assertSame(0, (int) $index[0]->Non_unique);
            $this->assertSame('kunci', $index[0]->Column_name);
            $this->assertStringContainsString('lembaga_id', $index[1]->Expression);
        } else {
            // PostgreSQL mengekspresikan index parsial yang sama lewat
            // `pg_indexes`; nama index-nya sengaja dibiarkan identik.
            $ada = DB::selectOne(
                "SELECT COUNT(*) AS jml FROM pg_indexes
                 WHERE tablename = 'konfigurasi_penugasan'
                   AND indexname = 'konfigurasi_penugasan_kunci_global_unique'"
            );
            $this->assertSame(1, (int) $ada->jml);
        }

        // Environment uji hanya boleh punya satu koneksi — koneksi yang
        // sedang dipakai. Kalau ada koneksi lain, ada celah untuk
        // menulis ke database yang tidak terisolasi.
        $this->assertSame([$driver], array_keys(config('database.connections')));
        $this->assertSame(['sync'], array_keys(config('queue.connections')));
        $this->assertInstanceOf(MailFake::class, Mail::getFacadeRoot());
        $service = new AttachmentService;
        $old = $service->put('first', 'dokumen', 'qa.pdf');
        $new = $service->put('updated', 'dokumen', 'qa.pdf', $old);
        Storage::disk('r2')->assertMissing($old);
        Storage::disk('r2')->assertExists($new);
        $this->assertSame('updated', Storage::disk('r2')->get($new));
        $this->assertSame('local', config('filesystems.disks.r2.driver'));
        $this->assertTrue($service->delete($new));
        Storage::disk('r2')->assertMissing($new);
        $this->expectException(StrayRequestException::class);
        Http::get('http://127.0.0.1:1/s1-stray-request');
    }

    public function test_second_phpunit_process_stops_in_bootstrap(): void
    {
        $child = new Process([PHP_BINARY, 'vendor/bin/phpunit', '--list-tests'], base_path());

        // Proses anak melakukan boot penuh Laravel lalu enumerasi seluruh
        // test. Batas waktu default Symfony hanya 60 detik, dan itu terlalu
        // rapat ketika suite induk sedang berjalan — test lalu gagal karena
        // beban mesin, bukan karena penjaga lock. Yang diuji di sini adalah
        // perilaku lock, bukan kecepatan boot.
        $child->setTimeout(300.0);

        $child->run();
        $this->assertNotSame(0, $child->getExitCode());
        $this->assertStringContainsString('Another test process owns the isolated database lock', $child->getOutput().$child->getErrorOutput());
    }

    /**
     * Bukti runtime bahwa jalur integrasi eksternal — WhatsApp dan payment
     * gateway — benar-benar tidak dapat menembus ke jaringan nyata.
     *
     * `Http::preventStrayRequests()` melempar sebelum request dikirim, jadi
     * tidak ada kredensial nyata yang dipakai dan tidak ada panggilan keluar.
     *
     * State pengaturan dipaksa di dalam transaksi yang di-rollback, supaya
     * hasilnya tidak bergantung pada sisa data dari test lain.
     */
    public function test_whatsapp_and_payment_gateway_paths_cannot_reach_the_network(): void
    {
        DB::beginTransaction();

        try {
            $this->forceSetting(WhatsAppSetting::class, 'umum', 'driver', 'whatsapp_cloud');
            $this->forceSetting(PaymentSetting::class, 'midtrans', 'server_key', 'qa-server-key-never-sent');

            // WhatsApp Meta Cloud API — kredensial disetel agar cabang "kirim"
            // aktif, bukan fallback log-only.
            config([
                'services.whatsapp.api_url' => 'https://graph.facebook.invalid/v17.0',
                'services.whatsapp.phone_number_id' => '1234567890',
                'services.whatsapp.access_token' => 'qa-token-never-sent',
            ]);

            $channel = app(WhatsAppChannel::class);
            $sent = $channel->send('628123456789', 'QA', 'pesan uji isolasi');

            // Channel menangkap Throwable, jadi bukti isolation-nya adalah
            // hasil dan pesan errornya, bukan exception yang merembes keluar.
            $this->assertFalse($sent, 'WhatsApp tidak boleh dilaporkan terkirim.');
            $this->assertStringContainsString(
                'Attempted request to',
                (string) $channel->getLastError(),
                'Permintaan WhatsApp harus dihentikan guard HTTP sebelum dikirim.'
            );

            // Payment gateway Midtrans — driver dipanggil langsung supaya jalur
            // HTTP-nya pasti dieksekusi, bukan dilewati oleh manager.
            $driver = new MidtransDriver;
            $invoice = new Invoice([
                'nomor_invoice' => 'QA-ISOLATION-001',
                'total_tagihan' => 100_000,
            ]);

            try {
                $driver->createVirtualAccount($invoice);
                $this->fail('Payment gateway harus ditolak oleh guard HTTP, bukan terkirim.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Tidak dapat menghubungi Midtrans', $e->getMessage());
                $this->assertInstanceOf(
                    StrayRequestException::class,
                    $e->getPrevious(),
                    'Penyebabnya harus guard HTTP, bukan kegagalan jaringan.'
                );
            }
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Paksa nilai sebuah pengaturan tanpa bergantung pada data sisa.
     *
     * `value($kunci)` membaca `where(kunci)->first()` tanpa urutan, jadi baris
     * lain dengan kunci sama di kategori lain harus disingkirkan agar hasil
     * bacaan deterministik. Semua perubahan di dalam transaksi yang
     * di-rollback oleh pemanggil.
     */
    private function forceSetting(string $model, string $kategori, string $kunci, string $nilai): void
    {
        $model::query()->where('kunci', $kunci)->where('kategori', '!=', $kategori)->delete();

        $row = $model::query()->where('kunci', $kunci)->where('kategori', $kategori)->first();

        if ($row) {
            $row->forceFill(['nilai' => $nilai])->save();

            return;
        }

        $model::query()->create([
            'kategori' => $kategori,
            'kunci' => $kunci,
            'nilai' => $nilai,
            'label' => $kunci,
            'tipe' => 'text',
        ]);
    }
}
