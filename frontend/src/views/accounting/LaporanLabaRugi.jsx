import React, { useState } from "react";
import { useApi } from "@/hooks/useApi";
import { Card } from "@/components/ui/card";
import ExportLaporanButtons from "@/components/ExportLaporanButtons";
import { cn } from "@/lib/utils";
import LaporanPeriodeFilter from "./LaporanPeriodeFilter";
import PeriodeTutupBanner from "./PeriodeTutupBanner";
import { formatRp, periodeLabel } from "@/lib/laporan";

export default function LaporanLabaRugi() {
  const now = new Date();
  const [filter, setFilter] = useState({ tahun: now.getFullYear(), bulan: "" });

  const qs = `/keuangan/laporan/laba-rugi?tahun=${filter.tahun}${filter.bulan ? "&bulan=" + filter.bulan : ""}`;
  const { data, isLoading, refetch } = useApi(["laporan-laba-rugi", filter.tahun, filter.bulan], qs);
  const laporan = data?.data;

  const laba = laporan?.laba_rugi_periode ?? 0;
  const isLaba = laba >= 0;

  return (
    <div className="space-y-5">
      <div className="page-header">
        <h1 className="page-title">Laba Rugi</h1>
        <p className="page-subtitle">
          Pendapatan dikurangi beban — {periodeLabel(laporan?.periode)}
        </p>
      </div>

      <LaporanPeriodeFilter
        filter={filter}
        onChange={setFilter}
        onTerapkan={refetch}
        loading={isLoading}
        extra={
          <ExportLaporanButtons
            jenis="laba-rugi"
            params={{ tahun: filter.tahun, bulan: filter.bulan }}
            disabled={isLoading}
          />
        }
      />

      <PeriodeTutupBanner periode={laporan?.periode} />

      {isLoading ? (
        <div className="p-10 text-center text-muted-foreground">Memuat laba rugi...</div>
      ) : !laporan ? (
        <div className="p-10 text-center text-muted-foreground">Data tidak tersedia.</div>
      ) : (
        <>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg p-4">
              <div className="text-[11px] font-semibold text-muted-foreground uppercase mb-1">Pendapatan Periode</div>
              <div className="text-[22px] font-bold text-green-700 dark:text-green-400">
                {formatRp(laporan.pendapatan.total_periode)}
              </div>
            </div>
            <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg p-4">
              <div className="text-[11px] font-semibold text-muted-foreground uppercase mb-1">Beban Periode</div>
              <div className="text-[22px] font-bold text-red-700 dark:text-red-400">
                {formatRp(laporan.beban.total_periode)}
              </div>
            </div>
            <div className={cn(
              "bg-white dark:bg-slate-900 border rounded-lg p-4",
              isLaba ? "border-green-200 dark:border-green-900" : "border-red-200 dark:border-red-900"
            )}>
              <div className="text-[11px] font-semibold text-muted-foreground uppercase mb-1">
                Laba / (Rugi) Periode
              </div>
              <div className={cn(
                "text-[22px] font-bold",
                isLaba ? "text-green-700 dark:text-green-400" : "text-red-700 dark:text-red-400"
              )}>
                {formatRp(laba)}
              </div>
            </div>
          </div>

          <Card className="p-0 overflow-hidden">
            <div className="table-container rounded-none border-0">
              <table className="data-table">
                <thead>
                  <tr>
                    <th style={{ width: "90px" }}>Kode</th>
                    <th>Nama Akun</th>
                    <th style={{ textAlign: "right", width: "180px" }}>
                      Periode ({periodeLabel(laporan.periode)})
                    </th>
                    <th style={{ textAlign: "right", width: "180px" }}>
                      Akumulasi s.d. {laporan.periode.sampai}
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr className="bg-muted">
                    <td colSpan={4} className="text-[12px] font-semibold text-muted-foreground">Pendapatan</td>
                  </tr>
                  {(laporan.pendapatan.items || []).map(i => (
                    <tr key={i.id}>
                      <td className="font-mono text-[13px] font-semibold">{i.kode}</td>
                      <td className="text-[13px]">{i.nama}</td>
                      <td className="text-[13px] text-right font-mono">{formatRp(i.nilai_periode)}</td>
                      <td className="text-[13px] text-right font-mono">{formatRp(i.nilai_ytd)}</td>
                    </tr>
                  ))}
                  {laporan.pendapatan.items.length === 0 && (
                    <tr>
                      <td colSpan={4} className="text-center text-muted-foreground py-4 text-sm">
                        Tidak ada pendapatan pada periode ini.
                      </td>
                    </tr>
                  )}
                  <tr className="bg-muted font-semibold">
                    <td colSpan={2} className="text-[13px]">Total Pendapatan</td>
                    <td className="text-[13px] text-right font-mono">{formatRp(laporan.pendapatan.total_periode)}</td>
                    <td className="text-[13px] text-right font-mono">{formatRp(laporan.pendapatan.total_ytd)}</td>
                  </tr>

                  <tr className="bg-muted">
                    <td colSpan={4} className="text-[12px] font-semibold text-muted-foreground">Beban</td>
                  </tr>
                  {(laporan.beban.items || []).map(i => (
                    <tr key={i.id}>
                      <td className="font-mono text-[13px] font-semibold">{i.kode}</td>
                      <td className="text-[13px]">{i.nama}</td>
                      <td className="text-[13px] text-right font-mono">{formatRp(i.nilai_periode)}</td>
                      <td className="text-[13px] text-right font-mono">{formatRp(i.nilai_ytd)}</td>
                    </tr>
                  ))}
                  {laporan.beban.items.length === 0 && (
                    <tr>
                      <td colSpan={4} className="text-center text-muted-foreground py-4 text-sm">
                        Tidak ada beban pada periode ini.
                      </td>
                    </tr>
                  )}
                  <tr className="bg-muted font-semibold">
                    <td colSpan={2} className="text-[13px]">Total Beban</td>
                    <td className="text-[13px] text-right font-mono">{formatRp(laporan.beban.total_periode)}</td>
                    <td className="text-[13px] text-right font-mono">{formatRp(laporan.beban.total_ytd)}</td>
                  </tr>
                </tbody>
                <tfoot>
                  <tr className="bg-muted font-bold">
                    <td colSpan={2} className="text-[13px]">
                      Laba / (Rugi) {isLaba ? "Bersih" : "Bersih"}
                    </td>
                    <td className={cn(
                      "text-[13px] text-right font-mono",
                      isLaba ? "text-green-700 dark:text-green-400" : "text-red-700 dark:text-red-400"
                    )}>
                      {formatRp(laba)}
                    </td>
                    <td className={cn(
                      "text-[13px] text-right font-mono",
                      laporan.laba_rugi_ytd >= 0 ? "text-green-700 dark:text-green-400" : "text-red-700 dark:text-red-400"
                    )}>
                      {formatRp(laporan.laba_rugi_ytd)}
                    </td>
                  </tr>
                </tfoot>
              </table>
            </div>
          </Card>
        </>
      )}
    </div>
  );
}
