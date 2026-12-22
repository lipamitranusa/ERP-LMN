import React from "react";
import { Lock } from "lucide-react";
import { cn } from "@/lib/utils";

/**
 * Banner penanda bahwa periode laporan sudah ditutup (tutup buku).
 *
 * Laporan dari periode tertutup bersifat final — tidak ada jurnal baru
 * yang boleh masuk ke periode tersebut tanpa membuka kembali periodenya.
 */
export default function PeriodeTutupBanner({ periode }) {
  if (!periode) return null;

  const tertutup = periode.tertutup;
  const sebagian = periode.sebagian_tertutup;

  if (!tertutup && !sebagian) return null;

  return (
    <div className={cn(
      "flex items-center gap-2 px-4 py-3 rounded-lg border text-[13px]",
      tertutup
        ? "bg-blue-50 border-blue-200 text-blue-800 dark:bg-blue-950/40 dark:border-blue-900 dark:text-blue-300"
        : "bg-amber-50 border-amber-200 text-amber-800 dark:bg-amber-950/40 dark:border-amber-900 dark:text-amber-300"
    )}>
      <Lock className="h-4 w-4 shrink-0" />
      <span className="font-semibold">
        {tertutup ? "Periode sudah ditutup." : "Sebagian bulan pada periode ini sudah ditutup."}
      </span>
      <span className="text-muted-foreground">
        {tertutup
          ? "Laporan ini bersifat final — angka tidak dapat berubah tanpa membuka kembali periode."
          : `${periode.jumlah_bulan_tertutup} dari ${periode.jumlah_bulan} bulan pada periode ini sudah ditutup.`}
      </span>
    </div>
  );
}
