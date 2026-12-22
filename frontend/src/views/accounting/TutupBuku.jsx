import React, { useState } from "react";
import { useApi, useMutate, useMutateKeys } from "@/hooks/useApi";
import { useAuth } from "@/hooks/useAuth";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Textarea } from "@/components/ui/textarea";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogFooter,
  DialogDescription,
} from "@/components/ui/dialog";
import { cn } from "@/lib/utils";
import { formatRp } from "@/lib/laporan";

/**
 * Tutup Buku — pembekuan angka satu periode.
 *
 * Setelah periode ditutup, jurnal baru maupun penghapusan jurnal pada
 * periode tersebut ditolak, sehingga laporan yang sudah dipakai audit
 * tidak berubah diam-diam.
 */
export default function TutupBuku() {
  const { menuActions } = useAuth();
  const canTutup = menuActions?.some(a => a.modul === "Ledger/Keuangan" && a.action === "Setujui");

  const [tahun, setTahun] = useState(new Date().getFullYear());
  const [pesan, setPesan] = useState(null);
  const [cek, setCek] = useState(null);
  const [target, setTarget] = useState(null);
  const [catatan, setCatatan] = useState("");
  const [alasan, setAlasan] = useState("");

  const { data, isLoading, refetch } = useApi(["tutup-buku", tahun], `/keuangan/tutup-buku?tahun=${tahun}`);
  const daftar = data?.data?.bulan || [];
  const ringkasan = data?.data?.ringkasan;

  const cekMutate = useMutate();

  const tutupMutate = useMutateKeys(["tutup-buku"], {
    onSuccess: (r) => {
      setCek(null);
      setTarget(null);
      setCatatan("");
      setPesan({ tipe: "sukses", teks: r?.message || "Periode berhasil ditutup." });
      refetch();
    },
  });

  const bukaMutate = useMutateKeys(["tutup-buku"], {
    onSuccess: (r) => {
      setTarget(null);
      setAlasan("");
      setPesan({ tipe: "sukses", teks: r?.message || "Periode berhasil dibuka kembali." });
      refetch();
    },
  });

  const tahunOptions = Array.from({ length: 6 }, (_, i) => new Date().getFullYear() + 1 - 5 + i);

  async function bukaCek(bulan) {
    setTarget(bulan);
    setPesan(null);
    setCek(null);
    try {
      const r = await cekMutate.mutateAsync({
        path: `/keuangan/tutup-buku/cek?tahun=${tahun}&bulan=${bulan.bulan}`,
        method: "GET",
      });
      setCek(r?.data ?? null);
    } catch (e) {
      setPesan({ tipe: "error", teks: e.message });
      setTarget(null);
    }
  }

  function tutupPeriode() {
    if (!target) return;
    tutupMutate.mutate({
      path: "/keuangan/tutup-buku",
      method: "POST",
      body: { tahun, bulan: target.bulan, catatan: catatan || null },
    }, {
      onError: (e) => setPesan({ tipe: "error", teks: e.message }),
    });
  }

  function bukaKembali() {
    if (!target || alasan.trim().length < 5) return;
    bukaMutate.mutate({
      path: "/keuangan/tutup-buku/buka",
      method: "POST",
      body: { tahun, bulan: target.bulan, alasan },
    }, {
      onError: (e) => setPesan({ tipe: "error", teks: e.message }),
    });
  }

  return (
    <div className="space-y-5">
      <div className="page-header">
        <h1 className="page-title">Tutup Buku</h1>
        <p className="page-subtitle">
          Bekukan angka periode yang sudah selesai agar laporan yang dipakai audit tidak berubah.
        </p>
      </div>

      {!canTutup && (
        <div className="flex items-center gap-2 px-4 py-3 rounded-lg border text-[13px] bg-slate-50 border-slate-200 text-slate-700 dark:bg-slate-900/40 dark:border-slate-700 dark:text-slate-300">
          <span className="font-semibold">Mode baca saja.</span>
          <span>
            Menutup dan membuka kembali periode membutuhkan hak akses <em>Setujui</em> pada modul
            Keuangan.
          </span>
        </div>
      )}

      {pesan && (
        <div className={cn(
          "flex items-center gap-2 px-4 py-3 rounded-lg border text-[13px]",
          pesan.tipe === "sukses"
            ? "bg-green-50 border-green-200 text-green-800 dark:bg-green-950/40 dark:border-green-900 dark:text-green-300"
            : "bg-red-50 border-red-200 text-red-800 dark:bg-red-950/40 dark:border-red-900 dark:text-red-300"
        )}>
          <span className="font-semibold">{pesan.tipe === "sukses" ? "Berhasil" : "Gagal"}</span>
          <span>{pesan.teks}</span>
        </div>
      )}

      <Card className="p-5">
        <div className="flex gap-3 items-end flex-wrap">
          <div>
            <label className="form-label">Tahun</label>
            <select
              className="form-input"
              value={tahun}
              onChange={e => { setTahun(parseInt(e.target.value)); setPesan(null); }}
            >
              {tahunOptions.map(t => <option key={t} value={t}>{t}</option>)}
            </select>
          </div>
          {ringkasan && (
            <div className="text-[13px] text-muted-foreground pb-2">
              {ringkasan.bulan_tertutup} dari 12 bulan sudah ditutup
            </div>
          )}
        </div>
      </Card>

      <Card className="p-0 overflow-hidden">
        <div className="table-container rounded-none border-0">
          <table className="data-table">
            <thead>
              <tr>
                <th style={{ width: "160px" }}>Bulan</th>
                <th style={{ width: "150px" }}>Status</th>
                <th style={{ width: "90px", textAlign: "right" }}>Jurnal</th>
                <th style={{ textAlign: "right" }}>Total Debit</th>
                <th style={{ textAlign: "right" }}>Total Kredit</th>
                <th style={{ width: "170px" }}>Aksi</th>
              </tr>
            </thead>
            <tbody>
              {isLoading ? (
                <tr><td colSpan={6} className="p-8 text-center text-muted-foreground">Memuat data...</td></tr>
              ) : daftar.length === 0 ? (
                <tr><td colSpan={6} className="p-8 text-center text-muted-foreground">Data tidak tersedia.</td></tr>
              ) : daftar.map(b => (
                <tr key={b.bulan}>
                  <td className="text-[13px] font-medium">{b.label}</td>
                  <td>
                    {b.tertutup ? (
                      <Badge variant="success">Tertutup</Badge>
                    ) : b.berjalan ? (
                      <Badge variant="info">Berjalan</Badge>
                    ) : (
                      <Badge variant="secondary">Terbuka</Badge>
                    )}
                  </td>
                  <td className="text-[13px] text-right font-mono">{b.jumlah_jurnal}</td>
                  <td className="text-[13px] text-right font-mono">{formatRp(b.total_debit)}</td>
                  <td className="text-[13px] text-right font-mono">
                    {formatRp(b.total_kredit)}
                    {!b.seimbang && (
                      <Badge variant="danger" className="ml-2">Tidak seimbang</Badge>
                    )}
                  </td>
                  <td>
                    {!canTutup ? (
                      <span className="text-[12px] text-muted-foreground">Hanya Setujui</span>
                    ) : b.tertutup ? (
                      <Button
                        size="sm"
                        variant="outline"
                        onClick={() => { setTarget(b); setAlasan(""); setCek(null); setPesan(null); }}
                      >
                        Buka Kembali
                      </Button>
                    ) : (
                      <Button
                        size="sm"
                        variant="outline"
                        disabled={b.berjalan}
                        onClick={() => bukaCek(b)}
                      >
                        {b.berjalan ? "Periode berjalan" : "Tutup Periode"}
                      </Button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>

      <div className="text-[12px] text-muted-foreground">
        Menutup periode tidak membuat jurnal penutup — saldo bulan berikutnya otomatis memakai saldo
        kumulatif. Yang berubah adalah pencatatan: jurnal baru pada periode tertutup akan ditolak
        sampai periode dibuka kembali.
      </div>

      {/* Dialog tutup periode */}
      <Dialog open={!!target && !target.tertutup} onOpenChange={v => { if (!v) { setTarget(null); setCek(null); } }}>
        <DialogContent className="max-w-xl max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Tutup Periode {target?.label}</DialogTitle>
            <DialogDescription>
              Pemeriksaan kesiapan periode sebelum angka dibekukan.
            </DialogDescription>
          </DialogHeader>

          {!cek ? (
            <div className="py-6 text-center text-muted-foreground text-[13px]">Memeriksa kesiapan...</div>
          ) : (
            <div className="space-y-4">
              <div className="grid grid-cols-3 gap-3">
                <div className="rounded-lg border border-slate-200 dark:border-slate-700 p-3">
                  <div className="text-[11px] uppercase font-semibold text-muted-foreground">Jurnal</div>
                  <div className="text-[16px] font-bold">{cek.jumlah_jurnal}</div>
                </div>
                <div className="rounded-lg border border-slate-200 dark:border-slate-700 p-3">
                  <div className="text-[11px] uppercase font-semibold text-muted-foreground">Total Debit</div>
                  <div className="text-[16px] font-bold font-mono">{formatRp(cek.total_debit)}</div>
                </div>
                <div className="rounded-lg border border-slate-200 dark:border-slate-700 p-3">
                  <div className="text-[11px] uppercase font-semibold text-muted-foreground">Total Kredit</div>
                  <div className="text-[16px] font-bold font-mono">{formatRp(cek.total_kredit)}</div>
                </div>
              </div>

              {cek.blocker.length > 0 && (
                <div className="rounded-lg border border-red-200 bg-red-50 p-3 dark:bg-red-950/40 dark:border-red-900">
                  <div className="text-[13px] font-semibold text-red-800 dark:text-red-300">Periode belum bisa ditutup</div>
                  <ul className="mt-1 space-y-1">
                    {cek.blocker.map((b, i) => (
                      <li key={i} className="text-[13px] text-red-700 dark:text-red-300">• {b}</li>
                    ))}
                  </ul>
                </div>
              )}

              {cek.peringatan.length > 0 && (
                <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 dark:bg-amber-950/40 dark:border-amber-900">
                  <div className="text-[13px] font-semibold text-amber-800 dark:text-amber-300">Perhatian</div>
                  <ul className="mt-1 space-y-1">
                    {cek.peringatan.map((p, i) => (
                      <li key={i} className="text-[13px] text-amber-700 dark:text-amber-300">• {p}</li>
                    ))}
                  </ul>
                </div>
              )}

              <div>
                <label className="form-label">Catatan (opsional)</label>
                <Textarea
                  value={catatan}
                  onChange={e => setCatatan(e.target.value)}
                  placeholder="Contoh: Closing bulanan, sudah direview %{nama}."
                />
              </div>
            </div>
          )}

          <DialogFooter className="gap-2 sm:gap-0 border-t pt-4">
            <Button variant="outline" onClick={() => { setTarget(null); setCek(null); }}>
              Batal
            </Button>
            <Button
              onClick={tutupPeriode}
              disabled={!cek || !cek.siap_ditutup || tutupMutate.isPending}
            >
              {tutupMutate.isPending ? "Menutup..." : "Tutup Periode"}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Dialog buka kembali */}
      <Dialog open={!!target && !!target.tertutup} onOpenChange={v => { if (!v) setTarget(null); }}>
        <DialogContent className="max-w-lg">
          <DialogHeader>
            <DialogTitle>Buka Kembali Periode {target?.label}</DialogTitle>
            <DialogDescription>
              Setelah dibuka kembali, jurnal baru dan perubahan dapat masuk ke periode ini lagi.
              Alasan wajib dicatat untuk keperluan audit.
            </DialogDescription>
          </DialogHeader>

          <div>
            <label className="form-label">Alasan pembuka kembali</label>
            <Textarea
              value={alasan}
              onChange={e => setAlasan(e.target.value)}
              placeholder="Contoh: Koreksi setelah audit internal — jurnal kurang tanggal 28/10."
            />
            {alasan.trim().length > 0 && alasan.trim().length < 5 && (
              <p className="text-xs text-red-500 mt-1">Alasan minimal 5 karakter.</p>
            )}
          </div>

          <DialogFooter className="gap-2 sm:gap-0 border-t pt-4">
            <Button variant="outline" onClick={() => setTarget(null)}>
              Batal
            </Button>
            <Button
              variant="destructive"
              onClick={bukaKembali}
              disabled={alasan.trim().length < 5 || bukaMutate.isPending}
            >
              {bukaMutate.isPending ? "Membuka..." : "Buka Kembali"}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
