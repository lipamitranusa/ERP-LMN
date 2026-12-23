import React, { useState } from "react";
import { useApi } from "@/hooks/useApi";
import { Card } from "@/components/ui/card";
import ExportLaporanButtons from "@/components/ExportLaporanButtons";
import { cn } from "@/lib/utils";
import LaporanPeriodeFilter from "./LaporanPeriodeFilter";
import PeriodeTutupBanner from "./PeriodeTutupBanner";
import { formatRp, periodeLabel } from "@/lib/laporan";

const JENIS_LABEL = {
  aktiva_lancar: "Aktiva Lancar",
  aktiva_tetap: "Aktiva Tetap",
  kewajiban_lancar: "Kewajiban Lancar",
  kewajiban_jangka_panjang: "Kewajiban Jangka Panjang",
  modal: "Modal",
  pendapatan: "Pendapatan",
  pendapatan_lain: "Pendapatan Lain",
  beban: "Beban",
  beban_lain: "Beban Lain",
};

const URUTAN_JENIS = [
  "aktiva_lancar",
  "aktiva_tetap",
  "kewajiban_lancar",
  "kewajiban_jangka_panjang",
  "modal",
  "pendapatan",
  "pendapatan_lain",
  "beban",
  "beban_lain",
];

export default function LaporanNeracaSaldo() {
  const now = new Date();
  const [filter, setFilter] = useState({ tahun: now.getFullYear(), bulan: "" });

  const qs = `/keuangan/laporan/neraca-saldo?tahun=${filter.tahun}${filter.bulan ? "&bulan=" + filter.bulan : ""}`;
  const { data, isLoading, refetch } = useApi(["laporan-neraca-saldo", filter.tahun, filter.bulan], qs);
  const laporan = data?.data;

  const akun = laporan?.akun || [];

  const grouped = URUTAN_JENIS
    .map(jenis => ({
      jenis,
      label: JENIS_LABEL[jenis] || jenis,
      items: akun.filter(a => a.jenis === jenis),
    }))
    .filter(g => g.items.length > 0);

  const t = laporan?.total || {};

  return (
    <div className="space-y-5">
      <div className="page-header">
        <h1 className="page-title">Neraca Saldo</h1>
        <p className="page-subtitle">
          Saldo tiap akun perkiraan — {periodeLabel(laporan?.periode)}
        </p>
      </div>

      <LaporanPeriodeFilter
        filter={filter}
        onChange={setFilter}
        onTerapkan={refetch}
        loading={isLoading}
        extra={
          <ExportLaporanButtons
            jenis="neraca-saldo"
            params={{ tahun: filter.tahun, bulan: filter.bulan }}
            disabled={isLoading}
          />
        }
      />

      <PeriodeTutupBanner periode={laporan?.periode} />

      {isLoading ? (
        <div className="p-10 text-center text-muted-foreground">Memuat neraca saldo...</div>
      ) : !laporan ? (
        <div className="p-10 text-center text-muted-foreground">Data tidak tersedia.</div>
      ) : (
        <>
          <Card className="p-0 overflow-hidden">
            <div className="table-container rounded-none border-0">
              <table className="data-table">
                <thead>
                  <tr>
                    <th style={{ width: "80px" }}>Kode</th>
                    <th>Nama Akun</th>
                    <th style={{ textAlign: "right", width: "140px" }}>Saldo Awal Debit</th>
                    <th style={{ textAlign: "right", width: "140px" }}>Saldo Awal Kredit</th>
                    <th style={{ textAlign: "right", width: "130px" }}>Mutasi Debit</th>
                    <th style={{ textAlign: "right", width: "130px" }}>Mutasi Kredit</th>
                    <th style={{ textAlign: "right", width: "140px" }}>Saldo Akhir Debit</th>
                    <th style={{ textAlign: "right", width: "140px" }}>Saldo Akhir Kredit</th>
                  </tr>
                </thead>
                <tbody>
                  {grouped.map(g => (
                    <React.Fragment key={g.jenis}>
                      <tr className="bg-muted">
                        <td colSpan={8} className="text-[12px] font-semibold text-muted-foreground">
                          {g.label}
                        </td>
                      </tr>
                      {g.items.map(a => (
                        <tr key={a.id}>
                          <td className="font-mono text-[13px] font-semibold">{a.kode}</td>
                          <td className="text-[13px]">{a.nama}</td>
                          <td className="text-[13px] text-right font-mono">{formatRp(a.saldo_awal_debit)}</td>
                          <td className="text-[13px] text-right font-mono">{formatRp(a.saldo_awal_kredit)}</td>
                          <td className="text-[13px] text-right font-mono">{formatRp(a.mutasi_debit)}</td>
                          <td className="text-[13px] text-right font-mono">{formatRp(a.mutasi_kredit)}</td>
                          <td className="text-[13px] text-right font-mono font-semibold">{formatRp(a.saldo_akhir_debit)}</td>
                          <td className="text-[13px] text-right font-mono font-semibold">{formatRp(a.saldo_akhir_kredit)}</td>
                        </tr>
                      ))}
                    </React.Fragment>
                  ))}
                  {grouped.length === 0 && (
                    <tr>
                      <td colSpan={8} className="text-center text-muted-foreground py-6 text-sm">
                        Tidak ada akun dengan saldo pada periode ini.
                      </td>
                    </tr>
                  )}
                </tbody>
                <tfoot>
                  <tr className="bg-muted font-semibold">
                    <td colSpan={2} className="text-[13px]">Total</td>
                    <td className="text-[13px] text-right font-mono">{formatRp(t.saldo_awal_debit)}</td>
                    <td className="text-[13px] text-right font-mono">{formatRp(t.saldo_awal_kredit)}</td>
                    <td className="text-[13px] text-right font-mono">{formatRp(t.mutasi_debit)}</td>
                    <td className="text-[13px] text-right font-mono">{formatRp(t.mutasi_kredit)}</td>
                    <td className="text-[13px] text-right font-mono">{formatRp(t.saldo_akhir_debit)}</td>
                    <td className="text-[13px] text-right font-mono">{formatRp(t.saldo_akhir_kredit)}</td>
                  </tr>
                </tfoot>
              </table>
            </div>
          </Card>

          <div className={cn(
            "flex items-center gap-2 px-4 py-3 rounded-lg border text-[13px]",
            laporan.seimbang
              ? "bg-green-50 border-green-200 text-green-800 dark:bg-green-950/40 dark:border-green-900 dark:text-green-300"
              : "bg-red-50 border-red-200 text-red-800 dark:bg-red-950/40 dark:border-red-900 dark:text-red-300"
          )}>
            <span className="font-semibold">
              {laporan.seimbang ? "Neraca seimbang." : "Neraca tidak seimbang."}
            </span>
            <span className="text-muted-foreground">
              Selisih total debit dan kredit: {formatRp(laporan.selisih)}
            </span>
          </div>
        </>
      )}
    </div>
  );
}
