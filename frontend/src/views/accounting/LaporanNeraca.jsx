import React, { useState } from "react";
import { useApi } from "@/hooks/useApi";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import ExportLaporanButtons from "@/components/ExportLaporanButtons";
import { cn } from "@/lib/utils";
import { formatRp } from "@/lib/laporan";

function tanggalHariIni() {
  const now = new Date();
  const bulan = String(now.getMonth() + 1).padStart(2, "0");
  const hari = String(now.getDate()).padStart(2, "0");
  return `${now.getFullYear()}-${bulan}-${hari}`;
}

/**
 * Laporan neraca (posisi keuangan).
 *
 * Seluruh angka diambil apa adanya dari API. Halaman ini tidak
 * menghitung ulang apa pun — nilai total, selisih, dan status
 * kelengkapan berasal dari server.
 */
export default function LaporanNeraca() {
  const [tanggal, setTanggal] = useState(tanggalHariIni());
  const [tanggalAktif, setTanggalAktif] = useState(tanggalHariIni());

  const qs = `/keuangan/laporan/neraca?tanggal=${tanggalAktif}`;
  const { data, isLoading } = useApi(["laporan-neraca", tanggalAktif], qs);
  const laporan = data?.data;

  const aset = laporan?.aset?.items || [];
  const kewajiban = laporan?.kewajiban?.items || [];
  const modal = laporan?.ekuitas?.items || [];

  const barisAkun = (items) =>
    items.map(a => (
      <tr key={a.id}>
        <td className="font-mono text-[13px] font-semibold">{a.kode}</td>
        <td className="text-[13px]">
          {a.nama}
          {!a.is_aktif && (
            <span className="ml-2 text-[11px] text-muted-foreground">(nonaktif)</span>
          )}
        </td>
        <td className="text-[13px] text-right font-mono">{formatRp(a.saldo)}</td>
      </tr>
    ));

  const barisKelompok = (label) => (
    <tr>
      <td colSpan={3} className="text-[12px] font-semibold uppercase tracking-wide text-muted-foreground pt-4">
        {label}
      </td>
    </tr>
  );

  const totalBaris = (label, nilai, kuat = false) => (
    <tr className={cn("bg-muted", kuat && "font-semibold")}>
      <td colSpan={2} className="text-[13px]">{label}</td>
      <td className="text-[13px] text-right font-mono">{formatRp(nilai)}</td>
    </tr>
  );

  return (
    <div className="space-y-5">
      <div className="page-header">
        <h1 className="page-title">Neraca</h1>
        <p className="page-subtitle">
          Posisi keuangan per {laporan?.as_of ? new Date(laporan.as_of).toLocaleDateString("id-ID") : "-"}
        </p>
      </div>

      <Card className="p-5">
        <div className="flex gap-3 items-end flex-wrap">
          <div>
            <label htmlFor="neraca-tanggal" className="form-label">Tanggal acuan</label>
            <input
              id="neraca-tanggal"
              type="date"
              className="form-input"
              value={tanggal}
              onChange={e => setTanggal(e.target.value)}
            />
          </div>
          <Button onClick={() => setTanggalAktif(tanggal)}>Tampilkan</Button>
          <ExportLaporanButtons
            jenis="neraca"
            params={{ tanggal: tanggalAktif }}
            disabled={isLoading}
            className="ml-auto"
          />
        </div>
      </Card>

      {isLoading ? (
        <div className="p-10 text-center text-muted-foreground">Memuat neraca...</div>
      ) : !laporan ? (
        <div className="p-10 text-center text-muted-foreground">Data tidak tersedia.</div>
      ) : (
        <>
          <div className="grid gap-5 lg:grid-cols-2">
            <Card className="p-0 overflow-hidden">
              <div className="px-5 py-3 border-b border-slate-200 dark:border-slate-700">
                <h2 className="text-sm font-semibold">Aktiva</h2>
              </div>
              <div className="table-container rounded-none border-0">
                <table className="data-table">
                  <thead>
                    <tr>
                      <th style={{ width: "90px" }}>Kode</th>
                      <th>Nama Akun</th>
                      <th style={{ textAlign: "right", width: "160px" }}>Saldo</th>
                    </tr>
                  </thead>
                  <tbody>
                    {barisAkun(aset)}
                    {aset.length === 0 && (
                      <tr>
                        <td colSpan={3} className="text-center text-muted-foreground py-6 text-sm">
                          Tidak ada aset pada tanggal acuan ini.
                        </td>
                      </tr>
                    )}
                  </tbody>
                  <tfoot>{totalBaris("Total Aktiva", laporan.total_aset, true)}</tfoot>
                </table>
              </div>
            </Card>

            <Card className="p-0 overflow-hidden">
              <div className="px-5 py-3 border-b border-slate-200 dark:border-slate-700">
                <h2 className="text-sm font-semibold">Kewajiban</h2>
              </div>
              <div className="table-container rounded-none border-0">
                <table className="data-table">
                  <thead>
                    <tr>
                      <th style={{ width: "90px" }}>Kode</th>
                      <th>Nama Akun</th>
                      <th style={{ textAlign: "right", width: "160px" }}>Saldo</th>
                    </tr>
                  </thead>
                  <tbody>
                    {barisAkun(kewajiban)}
                    {kewajiban.length === 0 && (
                      <tr>
                        <td colSpan={3} className="text-center text-muted-foreground py-6 text-sm">
                          Tidak ada kewajiban pada tanggal acuan ini.
                        </td>
                      </tr>
                    )}
                  </tbody>
                  <tfoot>{totalBaris("Total Kewajiban", laporan.total_kewajiban, true)}</tfoot>
                </table>
              </div>
            </Card>
          </div>

          <Card className="p-0 overflow-hidden">
            <div className="px-5 py-3 border-b border-slate-200 dark:border-slate-700">
              <h2 className="text-sm font-semibold">Ekuitas</h2>
            </div>
            <div className="table-container rounded-none border-0">
              <table className="data-table">
                <thead>
                  <tr>
                    <th style={{ width: "90px" }}>Kode</th>
                    <th>Nama Akun</th>
                    <th style={{ textAlign: "right", width: "160px" }}>Saldo</th>
                  </tr>
                </thead>
                <tbody>
                  {modal.length > 0 && barisKelompok("Akun Modal")}
                  {barisAkun(modal)}
                  {(laporan.ekuitas?.akun_nominal || []).length > 0 &&
                    barisKelompok("Akun Nominal (Pendapatan & Beban) — saldo-nya masuk ke laba/rugi berjalan")}
                  {barisAkun(laporan.ekuitas?.akun_nominal || [])}
                </tbody>
                <tfoot>
                  {totalBaris("Modal", laporan.ekuitas?.modal)}
                  {totalBaris("Laba/Rugi Tahun Berjalan", laporan.ekuitas?.laba_rugi_berjalan)}
                  {totalBaris("Hasil Tahun Sebelumnya Belum Ditutup", laporan.ekuitas?.hasil_sebelum_tahun_berjalan)}
                  {totalBaris("Total Ekuitas", laporan.total_ekuitas, true)}
                </tfoot>
              </table>
            </div>
          </Card>

          <div
            className={cn(
              "flex flex-wrap items-center gap-2 px-4 py-3 rounded-lg border text-[13px]",
              laporan.lengkap
                ? "bg-green-50 border-green-200 text-green-800 dark:bg-green-950/40 dark:border-green-900 dark:text-green-300"
                : "bg-red-50 border-red-200 text-red-800 dark:bg-red-950/40 dark:border-red-900 dark:text-red-300"
            )}
          >
            <span className="font-semibold">
              {laporan.lengkap ? "Neraca seimbang dan lengkap." : "Neraca belum lengkap."}
            </span>
            <span className="text-muted-foreground">
              Selisih (Aktiva − Kewajiban − Ekuitas): {formatRp(laporan.selisih)}
            </span>
          </div>

          {(laporan.akun_tidak_terpetakan || []).length > 0 && (
            <Card className="p-4 border-red-200 dark:border-red-900">
              <h3 className="text-sm font-semibold text-red-700 dark:text-red-300">
                Akun yang belum bisa dipetakan
              </h3>
              <ul className="mt-2 space-y-1 text-[13px]">
                {laporan.akun_tidak_terpetakan.map(a => (
                  <li key={a.coa_id}>
                    {a.kode ? `${a.kode} — ` : ""}{a.nama} ({a.alasan})
                  </li>
                ))}
              </ul>
            </Card>
          )}

          {(laporan.peringatan || []).length > 0 && (
            <Card className="p-4">
              <h3 className="text-sm font-semibold">Peringatan</h3>
              <ul className="mt-2 space-y-1 text-[13px] text-muted-foreground">
                {laporan.peringatan.map((p, i) => (
                  <li key={i}>{p}</li>
                ))}
              </ul>
            </Card>
          )}

          {(laporan.keterbatasan || []).length > 0 && (
            <Card className="p-4">
              <h3 className="text-sm font-semibold">Keterbatasan</h3>
              <ul className="mt-2 space-y-1 text-[13px] text-muted-foreground">
                {laporan.keterbatasan.map((p, i) => (
                  <li key={i}>{p}</li>
                ))}
              </ul>
            </Card>
          )}
        </>
      )}
    </div>
  );
}
