import React from "react";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";

const BULAN = [
  "Januari", "Februari", "Maret", "April", "Mei", "Juni",
  "Juli", "Agustus", "September", "Oktober", "November", "Desember",
];

/**
 * Filter periode (tahun + bulan) untuk halaman laporan keuangan.
 * Bulan kosong = satu tahun penuh.
 */
export default function LaporanPeriodeFilter({ filter, onChange, onTerapkan, loading, extra }) {
  const tahunOptions = Array.from({ length: 5 }, (_, i) => new Date().getFullYear() + 1 - 4 + i);

  return (
    <Card className="p-5">
      <div className="flex gap-3 items-end flex-wrap">
        <div>
          <label className="form-label">Tahun</label>
          <select
            className="form-input"
            value={filter.tahun}
            onChange={e => onChange({ ...filter, tahun: parseInt(e.target.value) })}
          >
            {tahunOptions.map(t => <option key={t} value={t}>{t}</option>)}
          </select>
        </div>
        <div>
          <label className="form-label">Bulan</label>
          <select
            className="form-input"
            value={filter.bulan}
            onChange={e => onChange({ ...filter, bulan: e.target.value })}
          >
            <option value="">Semua Bulan</option>
            {BULAN.map((b, i) => <option key={i + 1} value={String(i + 1).padStart(2, "0")}>{b}</option>)}
          </select>
        </div>
        {extra}
        {onTerapkan && (
          <Button onClick={onTerapkan} disabled={loading}>
            {loading ? "Memuat..." : "Tampilkan"}
          </Button>
        )}
      </div>
    </Card>
  );
}
