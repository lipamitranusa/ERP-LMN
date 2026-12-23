import React, { useState } from "react";
import { useApi } from "@/hooks/useApi";
import { Card } from "@/components/ui/card";
import ExportLaporanButtons from "@/components/ExportLaporanButtons";
import { cn } from "@/lib/utils";
import { formatRp, periodeLabel } from "@/lib/laporan";
import LaporanPeriodeFilter from "./LaporanPeriodeFilter";

/**
 * Rekonsiliasi antar-laporan.
 *
 * Semua angka dan status berasal dari API — halaman ini tidak
 * menghitung ulang apa pun. Selisih yang tidak nol ditampilkan apa
 * adanya; tidak ada pembulatan atau jurnal penyeimbang.
 */
export default function RekonsiliasiLaporan() {
  const [filter, setFilter] = useState({
    tahun: new Date().getFullYear(),
    bulan: String(new Date().getMonth() + 1).padStart(2, "0"),
  });
  const [terpakai, setTerpakai] = useState(filter);

  const qs = `/keuangan/laporan/rekonsiliasi?tahun=${terpakai.tahun}&bulan=${terpakai.bulan}`;
  const { data, isLoading } = useApi(["laporan-rekonsiliasi", terpakai.tahun, terpakai.bulan], qs);
  const hasil = data?.data;

  return (
    <div className="space-y-5">
      <div className="page-header">
        <h1 className="page-title">Rekonsiliasi Laporan</h1>
        <p className="page-subtitle">
          Neraca saldo, neraca, laba rugi, dan arus kas diperiksa satu sama lain
          {hasil?.periode ? ` — periode ${periodeLabel(hasil.periode)}` : ""}.
        </p>
      </div>

      <LaporanPeriodeFilter
        filter={filter}
        onChange={setFilter}
        onTerapkan={() => setTerpakai(filter)}
        loading={isLoading}
        extra={
          <ExportLaporanButtons
            jenis="rekonsiliasi"
            params={{ tahun: terpakai.tahun, bulan: terpakai.bulan }}
            disabled={isLoading}
          />
        }
      />

      {isLoading ? (
        <div className="p-10 text-center text-muted-foreground">Memuat rekonsiliasi...</div>
      ) : !hasil ? (
        <div className="p-10 text-center text-muted-foreground">Data tidak tersedia.</div>
      ) : (
        <>
          <Card className="p-0 overflow-hidden">
            <div className="table-container rounded-none border-0">
              <table className="data-table">
                <thead>
                  <tr>
                    <th>Pemeriksaan</th>
                    <th style={{ textAlign: "right", width: "170px" }}>Selisih</th>
                    <th style={{ width: "130px" }}>Status</th>
                    <th>Ketentuan</th>
                  </tr>
                </thead>
                <tbody>
                  {(hasil.cek || []).map(c => (
                    <tr key={c.kode}>
                      <td className="text-[13px] font-medium">{c.label}</td>
                      <td className="text-[13px] text-right font-mono">{formatRp(c.selisih)}</td>
                      <td>
                        <span
                          className={cn(
                            "text-[12px] font-semibold px-2 py-0.5 rounded",
                            c.status === "seimbang"
                              ? "bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-300"
                              : "bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300"
                          )}
                        >
                          {c.status === "seimbang" ? "Seimbang" : "Selisih"}
                        </span>
                      </td>
                      <td className="text-[12px] text-muted-foreground">{c.ketentuan}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </Card>

          <div
            className={cn(
              "px-4 py-3 rounded-lg border text-[13px]",
              hasil.lengkap
                ? "bg-green-50 border-green-200 text-green-800 dark:bg-green-950/40 dark:border-green-900 dark:text-green-300"
                : "bg-red-50 border-red-200 text-red-800 dark:bg-red-950/40 dark:border-red-900 dark:text-red-300"
            )}
          >
            {hasil.lengkap
              ? "Seluruh pemeriksaan lolos — laporan konsisten satu sama lain."
              : "Ada pemeriksaan yang tidak lolos. Selisih dilaporkan apa adanya."}
          </div>

          {(hasil.akun_tidak_cocok || []).length > 0 && (
            <Card className="p-0 overflow-hidden">
              <div className="px-5 py-3 border-b border-slate-200 dark:border-slate-700">
                <h2 className="text-sm font-semibold">Akun yang tidak cocok</h2>
              </div>
              <div className="table-container rounded-none border-0">
                <table className="data-table">
                  <thead>
                    <tr>
                      <th style={{ width: "90px" }}>Kode</th>
                      <th style={{ textAlign: "right" }}>Saldo Neraca Saldo</th>
                      <th style={{ textAlign: "right" }}>Saldo Neraca</th>
                      <th style={{ textAlign: "right" }}>Selisih</th>
                    </tr>
                  </thead>
                  <tbody>
                    {hasil.akun_tidak_cocok.map(a => (
                      <tr key={a.kode}>
                        <td className="font-mono text-[13px] font-semibold">{a.kode}</td>
                        <td className="text-[13px] text-right font-mono">{formatRp(a.saldo_neraca_saldo)}</td>
                        <td className="text-[13px] text-right font-mono">{formatRp(a.saldo_neraca)}</td>
                        <td className="text-[13px] text-right font-mono">{formatRp(a.selisih)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </Card>
          )}

          {(hasil.peringatan || []).length > 0 && (
            <Card className="p-4">
              <h3 className="text-sm font-semibold">Peringatan</h3>
              <ul className="mt-2 space-y-1 text-[13px] text-muted-foreground">
                {hasil.peringatan.map((p, i) => (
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
