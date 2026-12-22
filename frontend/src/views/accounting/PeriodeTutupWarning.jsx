import React from "react";
import { usePeriodeTutupStatus } from "@/hooks/usePeriodeTutup";
import { cn } from "@/lib/utils";

/**
 * Peringatan periode tertutup — muncul di form pencatatan saat tanggal yang
 * dipilih berada di periode yang sudah ditutup.
 *
 * Tidak dirender kalau tanggal belum dipilih atau periodenya masih terbuka.
 */
export default function PeriodeTutupWarning({ tanggal, className }) {
  const { status, isLoading, tertutup } = usePeriodeTutupStatus(tanggal);

  if (isLoading || !tertutup) return null;

  return (
    <div className={cn(
      "flex items-start gap-2 px-3 py-2 rounded-md border text-[12px]",
      "bg-amber-50 border-amber-200 text-amber-800",
      "dark:bg-amber-950/40 dark:border-amber-900 dark:text-amber-300",
      className
    )}>
      <span className="font-semibold shrink-0">Periode {status.label} sudah ditutup.</span>
      <span>
        Jurnal bertanggal di periode ini akan ditolak. Buka kembali periode tersebut di menu
        Tutup Buku bila pencatatan memang diperlukan.
      </span>
    </div>
  );
}
