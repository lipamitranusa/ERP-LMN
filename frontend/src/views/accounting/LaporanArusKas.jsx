import React, { useState } from "react";
import { useApi } from "@/hooks/useApi";
import { Card } from "@/components/ui/card";
import ExportLaporanButtons from "@/components/ExportLaporanButtons";
import { cn } from "@/lib/utils";
import LaporanPeriodeFilter from "./LaporanPeriodeFilter";
import PeriodeTutupBanner from "./PeriodeTutupBanner";
import { formatRp, periodeLabel } from "@/lib/laporan";

const AKTIVITAS = [
  { key: "operasi", label: "Arus Kas dari Aktivitas Operasi" },
  { key: "investasi", label: "Arus Kas dari Aktivitas Investasi" },
  { key: "pendanaan", label: "Arus Kas dari Aktivitas Pendanaan" },
];

function BarisArus({ rows, arah }) {
  if (!rows || rows.length === 0) {
    return (
      <tr>
        <td colSpan={3} className="text-muted-foreground py-2 pl-6 text-sm italic">
          Tidak ada arus kas {arah === "masuk" ? "masuk" : "keluar"}.
        </td>
      </tr>
    );
  }

  return rows.map((r, i) => (
    <tr key={`${r.kode}-${i}`}>
      <td className="font-mono text-[13px]" style={{ width: "90px" }}>{r.kode || "—"}</td>
      <td className="text-[13px]">{r.nama}</td>
      <td className="text-[13px] text-right font-mono">
        {arah === "masuk" ? formatRp(r.jumlah) : `(${formatRp(r.jumlah)})`}
      </td>
    </tr>
  ));
}

function BagianAktivitas({ judul, data }) {
  const kosong = (data.masuk?.length ?? 0) === 0 && (data.keluar?.length ?? 0) === 0;

  return (
    <React.Fragment>
      <tr className="bg-muted">
        <td colSpan={3} className="text-[12px] font-semibold text-muted-foreground">
          {judul}
        </td>
      </tr>
      {kosong ? (
        <tr>
          <td colSpan={3} className="text-muted-foreground py-2 pl-6 text-sm italic">
            Tidak ada arus kas pada aktivitas ini.
          </td>
        </tr>
      ) : (
        <>
          <tr>
            <td />
            <td className="text-[13px] font-semibold text-muted-foreground">Kas masuk</td>
            <td className="text-[13px] text-right font-mono">{formatRp(data.total_masuk)}</td>
          </tr>
          <BarisArus rows={data.masuk} arah="masuk" />
          <tr>
            <td />
            <td className="text-[13px] font-semibold text-muted-foreground">Kas keluar</td>
            <td className="text-[13px] text-right font-mono">({formatRp(data.total_keluar)})</td>
          </tr>
          <BarisArus rows={data.keluar} arah="keluar" />
        </>
      )}
      <tr className="bg-slate-50 dark:bg-slate-800/50 font-semibold">
        <td />
        <td className="text-[13px]">Arus kas bersih — {judul.replace("Arus Kas dari ", "")}</td>
        <td className="text-[13px] text-right font-mono">{formatRp(data.net)}</td>
      </tr>
    </React.Fragment>
  );
}

const SUMBER_KAS = {
  tenant_eksplisit: "Akun kas/bank dari penunjuk eksplisit lembaga.",
  kode_warisan: "Sebagian akun kas/bank masih memakai konvensi kode warisan.",
  tidak_ada: "Belum ada akun kas/bank yang terpetakan untuk lembaga ini.",
};

function KlasifikasiKas({ data }) {
  if (!data) return null;

  const keterbatasan = data.keterbatasan ?? [];
  const ditolak = data.akun_ditolak ?? [];

  if (keterbatasan.length === 0 && ditolak.length === 0 && data.sumber === "tenant_eksplisit") {
    return null;
  }

  return (
    <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg p-4 space-y-2">
      <div className="text-[11px] font-semibold text-muted-foreground uppercase">
        Asal akun kas &amp; bank yang dihitung
      </div>
      <p className="text-[13px] text-muted-foreground">
        {SUMBER_KAS[data.sumber] ?? "Asal klasifikasi kas/bank belum diketahui."}
      </p>
      {keterbatasan.map((catatan) => (
        <p key={catatan} className="text-[12px] text-muted-foreground">
          • {catatan}
        </p>
      ))}
    </div>
  );
}

export default function LaporanArusKas() {
  const now = new Date();
  const [filter, setFilter] = useState({ tahun: now.getFullYear(), bulan: "" });

  const qs = `/keuangan/laporan/arus-kas?tahun=${filter.tahun}${filter.bulan ? "&bulan=" + filter.bulan : ""}`;
  const { data, isLoading, refetch } = useApi(["laporan-arus-kas", filter.tahun, filter.bulan], qs);
  const laporan = data?.data;

  const naik = (laporan?.kenaikan_kas ?? 0) >= 0;
  const saldo = laporan?.kas_akhir ?? 0;
  const saldoPositif = saldo >= 0;

  return (
    <div className="space-y-5">
      <div className="page-header">
        <h1 className="page-title">Arus Kas</h1>
        <p className="page-subtitle">
          Pergerakan kas &amp; bank menurut aktivitas — {periodeLabel(laporan?.periode)}
        </p>
      </div>

      <LaporanPeriodeFilter
        filter={filter}
        onChange={setFilter}
        onTerapkan={refetch}
        loading={isLoading}
        extra={
          <ExportLaporanButtons
            jenis="arus-kas"
            params={{ tahun: filter.tahun, bulan: filter.bulan }}
            disabled={isLoading}
          />
        }
      />

      <PeriodeTutupBanner periode={laporan?.periode} />

      {isLoading ? (
        <div className="p-10 text-center text-muted-foreground">Memuat arus kas...</div>
      ) : !laporan ? (
        <div className="p-10 text-center text-muted-foreground">Data tidak tersedia.</div>
      ) : (
        <>
          <div className="grid grid-cols-1 sm:grid-cols-4 gap-3">
            <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg p-4">
              <div className="text-[11px] font-semibold text-muted-foreground uppercase mb-1">Saldo Kas Awal</div>
              <div className="text-[20px] font-bold text-foreground">{formatRp(laporan.kas_awal)}</div>
            </div>
            <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg p-4">
              <div className="text-[11px] font-semibold text-muted-foreground uppercase mb-1">Kas Masuk</div>
              <div className="text-[20px] font-bold text-green-700 dark:text-green-400">
                {formatRp(laporan.total_masuk)}
              </div>
            </div>
            <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg p-4">
              <div className="text-[11px] font-semibold text-muted-foreground uppercase mb-1">Kas Keluar</div>
              <div className="text-[20px] font-bold text-red-700 dark:text-red-400">
                {formatRp(laporan.total_keluar)}
              </div>
            </div>
            <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg p-4">
              <div className="text-[11px] font-semibold text-muted-foreground uppercase mb-1">Saldo Kas Akhir</div>
              <div className={cn(
                "text-[20px] font-bold",
                saldoPositif ? "text-foreground" : "text-red-700 dark:text-red-400"
              )}>
                {formatRp(saldo)}
              </div>
              <div className="text-[11px] text-muted-foreground mt-1">
                {naik ? "Kenaikan" : "Penurunan"} kas {formatRp(Math.abs(laporan.kenaikan_kas))}
              </div>
            </div>
          </div>

          <Card className="p-0 overflow-hidden">
            <div className="table-container rounded-none border-0">
              <table className="data-table">
                <thead>
                  <tr>
                    <th style={{ width: "90px" }}>Kode</th>
                    <th>Keterangan</th>
                    <th style={{ textAlign: "right", width: "180px" }}>Jumlah</th>
                  </tr>
                </thead>
                <tbody>
                  {AKTIVITAS.map(a => {
                    const data = laporan.aktivitas[a.key] || { masuk: [], keluar: [], total_masuk: 0, total_keluar: 0, net: 0 };
                    return <BagianAktivitas key={a.key} judul={a.label} data={data} />;
                  })}

                  {laporan.tanpa_klasifikasi.total_masuk > 0 || laporan.tanpa_klasifikasi.total_keluar > 0 ? (
                    <>
                      <tr className="bg-muted">
                        <td colSpan={3} className="text-[12px] font-semibold text-muted-foreground">
                          Tanpa Klasifikasi
                        </td>
                      </tr>
                      <BarisArus rows={laporan.tanpa_klasifikasi.masuk} arah="masuk" />
                      <BarisArus rows={laporan.tanpa_klasifikasi.keluar} arah="keluar" />
                    </>
                  ) : null}
                </tbody>
                <tfoot>
                  <tr className="bg-muted font-semibold">
                    <td colSpan={2} className="text-[13px]">Kenaikan / (Penurunan) Kas Bersih</td>
                    <td className={cn(
                      "text-[13px] text-right font-mono",
                      naik ? "text-green-700 dark:text-green-400" : "text-red-700 dark:text-red-400"
                    )}>
                      {formatRp(laporan.kenaikan_kas)}
                    </td>
                  </tr>
                  <tr className="bg-muted font-bold">
                    <td colSpan={2} className="text-[13px]">Saldo Kas &amp; Bank Akhir Periode</td>
                    <td className="text-[13px] text-right font-mono">{formatRp(laporan.kas_akhir)}</td>
                  </tr>
                </tfoot>
              </table>
            </div>
          </Card>

          <div className={cn(
            "flex items-center gap-2 px-4 py-3 rounded-lg border text-[13px]",
            Math.abs(laporan.selisih) < 0.01
              ? "bg-green-50 border-green-200 text-green-800 dark:bg-green-950/40 dark:border-green-900 dark:text-green-300"
              : "bg-red-50 border-red-200 text-red-800 dark:bg-red-950/40 dark:border-red-900 dark:text-red-300"
          )}>
            <span className="font-semibold">
              {Math.abs(laporan.selisih) < 0.01 ? "Arus kas sesuai buku besar." : "Arus kas tidak sesuai buku besar."}
            </span>
            <span className="text-muted-foreground">
              Selisih dengan saldo kas tercatat: {formatRp(laporan.selisih)}
            </span>
          </div>

          <KlasifikasiKas data={laporan.klasifikasi_kas} />
        </>
      )}
    </div>
  );
}
