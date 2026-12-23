import React, { useState } from "react";
import { Button } from "@/components/ui/button";
import { useAuth } from "@/hooks/useAuth";
import { unduhLaporan } from "@/lib/laporan";

/**
 * Tombol unduh laporan keuangan (PDF / Excel).
 *
 * Tombol hanya muncul bila pengguna punya aksi "Ekspor" pada modul
 * Ledger/Keuangan — sama dengan gate di backend.
 */
export default function ExportLaporanButtons({ jenis, params = {}, className = "", disabled = false }) {
  const { can } = useAuth();
  const [sibuk, setSibuk] = useState(null);
  const [galat, setGalat] = useState(null);

  if (!can("Ledger/Keuangan", "Ekspor")) return null;

  async function unduh(format) {
    setSibuk(format);
    setGalat(null);
    try {
      await unduhLaporan(jenis, format, params);
    } catch (err) {
      setGalat(err.message || "Gagal mengunduh laporan.");
    } finally {
      setSibuk(null);
    }
  }

  return (
    <div className={className}>
      <div className="flex gap-2 items-center flex-wrap">
        <Button
          variant="outline"
          size="sm"
          onClick={() => unduh("pdf")}
          disabled={disabled || sibuk !== null}
        >
          {sibuk === "pdf" ? "Menyiapkan PDF..." : "Unduh PDF"}
        </Button>
        <Button
          variant="outline"
          size="sm"
          onClick={() => unduh("xlsx")}
          disabled={disabled || sibuk !== null}
        >
          {sibuk === "xlsx" ? "Menyiapkan Excel..." : "Unduh Excel"}
        </Button>
      </div>
      {galat && (
        <p className="mt-2 text-[12px] text-red-600 dark:text-red-400">{galat}</p>
      )}
    </div>
  );
}
