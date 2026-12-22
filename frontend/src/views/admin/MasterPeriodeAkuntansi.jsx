import React, { useState } from "react";
import { useApi, useMutateKeys } from "@/hooks/useApi";
import { useAuth } from "@/hooks/useAuth";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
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

/**
 * Master Periode Akuntansi — registri periode buku per lemma.
 *
 * Master ini mendaftarkan periode mana saja yang dikenali sistem beserta
 * rentang tanggalnya. Periode berstatus nonaktif ditolak untuk
 * pencatatan; periode yang belum terdaftar tetap boleh dipakai.
 *
 * Status "Tertutup" di halaman ini adalah status pembekuan angka dari
 * Tutup Buku — dibacanya, tidak diubah dari sini.
 */
export default function MasterPeriodeAkuntansi() {
  const { menuActions } = useAuth();
  const canTambah = menuActions?.some(a => a.modul === "Master Data" && a.action === "Tambah");
  const canUbah = menuActions?.some(a => a.modul === "Master Data" && a.action === "Ubah");
  const canHapus = menuActions?.some(a => a.modul === "Master Data" && a.action === "Hapus");

  const [tahun, setTahun] = useState(new Date().getFullYear());
  const [pesan, setPesan] = useState(null);
  const [target, setTarget] = useState(null);
  const [form, setForm] = useState({
    tanggal_mulai: "",
    tanggal_selesai: "",
    status: "terdaftar",
    catatan: "",
  });

  const { data, isLoading, refetch } = useApi(
    ["master-periode-akuntansi", tahun],
    `/master/periode-akuntansi?tahun=${tahun}`
  );

  const daftar = data?.data?.bulan || [];
  const ringkasan = data?.data?.ringkasan;

  // Tahun yang sudah terdaftar di master selalu ikut ditampilkan, walau sudah
  // keluar dari rentang tahun default — daftar master tidak boleh hilang.
  const tahunTerdaftar = data?.data?.tahun_terdaftar || [];
  const tahunSekarang = new Date().getFullYear();
  const tahunOptions = Array.from(
    new Set([
      // Tahun berjalan dan 5 tahun ke depan.
      ...Array.from({ length: 6 }, (_, i) => tahunSekarang + i),
      ...tahunTerdaftar,
      tahun,
    ])
  ).sort((a, b) => a - b);

  const mutate = useMutateKeys([["master-periode-akuntansi"]], {
    onSuccess: (r) => {
      setTarget(null);
      setPesan({ tipe: "sukses", teks: r?.message || "Periode berhasil disimpan." });
      refetch();
    },
    onError: (e) => setPesan({ tipe: "error", teks: e.message }),
  });

  function openEdit(b) {
    setTarget(b);
    setForm({
      tanggal_mulai: b.tanggal_mulai || "",
      tanggal_selesai: b.tanggal_selesai || "",
      status: b.status || "terdaftar",
      catatan: b.catatan || "",
    });
    setPesan(null);
  }

  function simpan() {
    if (!target) return;
    const body = target.id
      ? {
          tanggal_mulai: form.tanggal_mulai || null,
          tanggal_selesai: form.tanggal_selesai || null,
          status: form.status,
          catatan: form.catatan || null,
        }
      : {
          tahun,
          bulan: target.bulan,
          tanggal_mulai: form.tanggal_mulai || null,
          tanggal_selesai: form.tanggal_selesai || null,
          status: form.status,
          catatan: form.catatan || null,
        };

    mutate.mutate({
      path: target.id
        ? `/master/periode-akuntansi/${target.id}`
        : "/master/periode-akuntansi",
      method: target.id ? "PUT" : "POST",
      body,
    });
  }

  function daftarkanTahun() {
    mutate.mutate({
      path: "/master/periode-akuntansi/generate",
      method: "POST",
      body: { tahun },
    });
  }

  function hapus(b) {
    if (!confirm(`Hapus ${b.label} dari master periode akuntansi?`)) return;
    mutate.mutate({
      path: `/master/periode-akuntansi/${b.id}`,
      method: "DELETE",
    });
  }

  return (
    <div className="space-y-5">
      <div className="page-header">
        <h1 className="page-title">Master Periode Akuntansi</h1>
        <p className="page-subtitle">
          Daftar periode buku yang dikenali sistem, beserta rentang tanggal dan status pakainya.
        </p>
      </div>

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
              {tahunOptions.map(t => (
                <option key={t} value={t}>
                  {t}{tahunTerdaftar.includes(t) ? " (terdaftar)" : ""}
                </option>
              ))}
            </select>
          </div>
          {canTambah && (
            <Button variant="outline" onClick={daftarkanTahun}>
              Daftarkan Semua Bulan {tahun}
            </Button>
          )}
          {ringkasan && (
            <div className="text-[13px] text-muted-foreground pb-2">
              {ringkasan.terdaftar} dari 12 bulan terdaftar
              {ringkasan.nonaktif > 0 && ` · ${ringkasan.nonaktif} nonaktif`}
              {ringkasan.tertutup > 0 && ` · ${ringkasan.tertutup} tertutup`}
            </div>
          )}
        </div>
      </Card>

      <Card className="p-0 overflow-hidden">
        <div className="table-container rounded-none border-0">
          <table className="data-table">
            <thead>
              <tr>
                <th style={{ width: "160px" }}>Periode</th>
                <th style={{ width: "130px" }}>Terdaftar</th>
                <th style={{ width: "150px" }}>Status Master</th>
                <th style={{ width: "150px" }}>Status Tutup</th>
                <th style={{ width: "210px" }}>Rentang Tanggal</th>
                <th style={{ width: "90px", textAlign: "right" }}>Jurnal</th>
                <th style={{ width: "170px" }}>Aksi</th>
              </tr>
            </thead>
            <tbody>
              {isLoading ? (
                <tr><td colSpan={7} className="p-8 text-center text-muted-foreground">Memuat data...</td></tr>
              ) : daftar.length === 0 ? (
                <tr><td colSpan={7} className="p-8 text-center text-muted-foreground">Data tidak tersedia.</td></tr>
              ) : daftar.map(b => (
                <tr key={b.bulan}>
                  <td className="text-[13px] font-medium">{b.label}</td>
                  <td>
                    {b.terdaftar ? (
                      <Badge variant="success">Ya</Badge>
                    ) : (
                      <Badge variant="secondary">Belum</Badge>
                    )}
                  </td>
                  <td>
                    {!b.terdaftar ? (
                      <span className="text-[12px] text-muted-foreground">—</span>
                    ) : b.status === "nonaktif" ? (
                      <Badge variant="danger">Nonaktif</Badge>
                    ) : (
                      <Badge variant="info">Terdaftar</Badge>
                    )}
                  </td>
                  <td>
                    {b.tertutup ? (
                      <Badge variant="success">Tertutup</Badge>
                    ) : (
                      <Badge variant="secondary">Terbuka</Badge>
                    )}
                  </td>
                  <td className="text-[12px] text-muted-foreground font-mono">
                    {b.tanggal_mulai} — {b.tanggal_selesai}
                  </td>
                  <td className="text-[13px] text-right font-mono">{b.jumlah_jurnal}</td>
                  <td>
                    <div className="flex items-center gap-1">
                      {b.terdaftar && canUbah && (
                        <Button variant="ghost" size="sm" className="h-7 px-2 text-xs" onClick={() => openEdit(b)}>
                          Ubah
                        </Button>
                      )}
                      {b.terdaftar && canHapus && !b.tertutup && (
                        <Button variant="ghost" size="sm" className="h-7 px-2 text-xs text-red-500" onClick={() => hapus(b)}>
                          Hapus
                        </Button>
                      )}
                      {!b.terdaftar && canTambah && (
                        <Button variant="ghost" size="sm" className="h-7 px-2 text-xs" onClick={() => {
                          setTarget({ ...b, id: null });
                          setForm({
                            tanggal_mulai: b.tanggal_mulai,
                            tanggal_selesai: b.tanggal_selesai,
                            status: "terdaftar",
                            catatan: "",
                          });
                        }}>
                          Daftarkan
                        </Button>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>

      <div className="text-[12px] text-muted-foreground">
        Periode nonaktif ditolak untuk pencatatan jurnal baru. Periode yang belum terdaftar tetap
        boleh dipakai — master ini menambah daftar, bukan membatasi periode lama. Penutupan periode
        tetap dilakukan lewat halaman Tutup Buku.
      </div>

      <Dialog open={!!target} onOpenChange={v => { if (!v) setTarget(null); }}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>{target?.id ? "Ubah" : "Daftarkan"} {target?.label}</DialogTitle>
            <DialogDescription>
              Rentang tanggal dipakai sebagai acuan periode. Periode tertutup tidak bisa diubah atau
              dihapus dari master.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-4">
            <div className="grid grid-cols-2 gap-4">
              <div className="space-y-2">
                <Label htmlFor="pa-mulai">Tanggal Mulai</Label>
                <Input
                  id="pa-mulai"
                  type="date"
                  value={form.tanggal_mulai}
                  onChange={e => setForm(f => ({ ...f, tanggal_mulai: e.target.value }))}
                />
              </div>
              <div className="space-y-2">
                <Label htmlFor="pa-selesai">Tanggal Selesai</Label>
                <Input
                  id="pa-selesai"
                  type="date"
                  value={form.tanggal_selesai}
                  onChange={e => setForm(f => ({ ...f, tanggal_selesai: e.target.value }))}
                />
              </div>
            </div>

            <div className="space-y-2">
              <Label htmlFor="pa-status">Status Master</Label>
              <select
                id="pa-status"
                className="form-input"
                value={form.status}
                onChange={e => setForm(f => ({ ...f, status: e.target.value }))}
              >
                <option value="terdaftar">Terdaftar</option>
                <option value="nonaktif">Nonaktif</option>
              </select>
            </div>

            <div className="space-y-2">
              <Label htmlFor="pa-catatan">Catatan</Label>
              <Textarea
                id="pa-catatan"
                rows={3}
                value={form.catatan}
                onChange={e => setForm(f => ({ ...f, catatan: e.target.value }))}
              />
            </div>
          </div>

          <DialogFooter>
            <Button variant="outline" onClick={() => setTarget(null)}>Batal</Button>
            <Button onClick={simpan} disabled={mutate.isLoading}>Simpan</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
