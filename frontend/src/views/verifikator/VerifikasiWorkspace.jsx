import React, { useState } from "react";
import { useApi, useMutateKeys } from "@/hooks/useApi";
import { useAuth } from "@/hooks/useAuth";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";

/**
 * Workspace verifikasi (FR-4.2 s/d FR-4.6) untuk Verifikator.
 *
 * Daftar workspace milik tenaga ahli yang login, pengisian per item, dan
 * finalisasi (mengunci hasil verifikasi) setelah semua item terisi.
 */
export default function VerifikasiWorkspace() {
  const { menuActions } = useAuth();
  const bolehUbah = menuActions?.some(a => a.modul === "Verifikasi" && a.action === "Ubah");
  const bolehFinal = menuActions?.some(a => a.modul === "Verifikasi" && a.action === "Final");

  const [terpilih, setTerpilih] = useState(null);
  const [catatanItem, setCatatanItem] = useState({});
  const [nilaiItem, setNilaiItem] = useState({});

  const { data: rawDaftar, isLoading } = useApi("verifikasi-workspace-list", "/verifikasi/workspace");
  const daftar = Array.isArray(rawDaftar?.data) ? rawDaftar.data : [];

  const { data: rawDetail, isLoading: detailLoading } = useApi(
    ["verifikasi-workspace-detail", terpilih?.id],
    terpilih ? `/verifikasi/workspace/${terpilih.id}` : null,
    { enabled: Boolean(terpilih?.id) }
  );
  const detail = rawDetail?.data ?? null;
  const terkunci = Boolean(rawDetail?.meta?.is_locked);

  const { data: rawPreview } = useApi(
    ["verifikasi-preview-final", terpilih?.id],
    terpilih ? `/verifikasi/${terpilih.id}/preview-final` : null,
    { enabled: Boolean(terpilih?.id) }
  );
  const preview = rawPreview ?? null;

  const nilaiMutate = useMutateKeys(
    [["verifikasi-workspace-detail"], ["verifikasi-preview-final"], ["verifikasi-workspace-list"]],
    {
      onSuccess: (d) => {
        if (d?.message) alert(d.message);
      },
      onError: (e) => {
        alert(e?.message || "Gagal menyimpan nilai.");
      },
    }
  );

  const finalMutate = useMutateKeys(
    [["verifikasi-workspace-detail"], ["verifikasi-preview-final"], ["verifikasi-workspace-list"]],
    {
      onSuccess: (d) => {
        alert(d?.message || "Verifikasi difinalisasi.");
        setTerpilih(null);
        setCatatanItem({});
        setNilaiItem({});
      },
      onError: (e) => {
        alert(e?.message || "Gagal memfinalisasi verifikasi.");
      },
    }
  );

  function bukaWorkspace(row) {
    setTerpilih(row);
    setCatatanItem({});
    setNilaiItem({});
  }

  function tutupWorkspace() {
    setTerpilih(null);
    setCatatanItem({});
    setNilaiItem({});
  }

  function simpanNilai(item) {
    const nilai = (nilaiItem[item.id] ?? item.nilai_default ?? "").toString().trim();
    if (!nilai) {
      alert("Nilai belum diisi.");
      return;
    }

    const catatan = (catatanItem[item.id] ?? "").trim();
    const berubah = nilai !== String(item.nilai_default ?? "");

    if (berubah && !catatan) {
      alert("Kolom komentar WAJIB diisi jika nilai diubah.");
      return;
    }

    nilaiMutate.mutate({
      path: `/verifikasi/items/${item.id}/nilai`,
      method: "PUT",
      body: { nilai_final: nilai, catatan: catatan || null },
    });
  }

  function samakanNilai(item) {
    // Nilai lokal langsung dikembalikan ke default supaya kolom input tidak
    // menampilkan nilai lama selagi server memproses.
    setNilaiItem((prev) => ({ ...prev, [item.id]: item.nilai_default ?? "" }));
    nilaiMutate.mutate({
      path: `/verifikasi/items/${item.id}/nilai-sama`,
      method: "PUT",
    });
  }

  function finalisasi() {
    if (!terpilih) return;
    if (!preview?.can_final) {
      alert(
        preview?.alasan_tidak_bisa_final ||
          "Verifikasi belum bisa difinalisasi: masih ada item yang belum terisi."
      );
      return;
    }
    const berubah = preview?.changed_count ?? 0;
    const pesan =
      "Finalisasi hasil verifikasi sekarang? Hasilnya dikunci permanen dan tidak bisa diubah. " +
      (berubah > 0 ? `${berubah} item berubah nilai dari nilai default.` : "");
    if (!confirm(pesan)) return;

    finalMutate.mutate({
      path: `/verifikasi/${terpilih.id}/final`,
      method: "POST",
    });
  }

  const sedangProses = nilaiMutate.isPending || finalMutate.isPending;
  const items = Array.isArray(detail?.items) ? detail.items : [];

  return (
    <div>
      <div style={{ marginBottom: "24px" }}>
        <h2 style={{ margin: 0, fontSize: "18px", fontWeight: "600", color: "#1E293B" }}>
          Workspace Verifikasi
        </h2>
        <p style={{ margin: "4px 0 0", fontSize: "13px", color: "#64748B" }}>
          Verifikasi hasil survei. Semua item harus terisi sebelum verifikasi difinalisasi;
          setelah itu hasilnya dikunci permanen.
        </p>
      </div>

      {isLoading ? (
        <div style={{ padding: "40px", textAlign: "center", color: "#94A3B8" }}>Memuat...</div>
      ) : daftar.length === 0 ? (
        <div className="card" style={{ padding: "48px", textAlign: "center" }}>
          <div style={{ fontSize: "14px", fontWeight: 500, color: "#1E293B" }}>
            Tidak ada workspace verifikasi
          </div>
          <div style={{ fontSize: "12px", color: "#94A3B8", marginTop: "4px" }}>
            Belum ada penugasan verifikasi yang ditugaskan kepada Anda.
          </div>
        </div>
      ) : (
        <div className="card" style={{ padding: 0 }}>
          <div className="table-container" style={{ border: "none", borderRadius: 0 }}>
            <table className="data-table">
              <thead>
                <tr>
                  <th>Status</th>
                  <th>Item Terisi</th>
                  <th>Status Rekomendasi</th>
                  <th>Aksi</th>
                </tr>
              </thead>
              <tbody>
                {daftar.map((row) => (
                  <tr key={row.id}>
                    <td>{row.status_final === "final" ? "Final" : "Draft"}</td>
                    <td>
                      {row.items_terisi} / {row.total_items}
                    </td>
                    <td>{row.status_rekomendasi || "—"}</td>
                    <td>
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => bukaWorkspace(row)}
                      >
                        {row.status_final === "final" ? "Lihat" : "Kerjakan"}
                      </Button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {terpilih ? (
        <div className="card" style={{ marginTop: "24px", padding: "20px" }}>
          <div
            style={{
              display: "flex",
              justifyContent: "space-between",
              alignItems: "center",
              marginBottom: "16px",
            }}
          >
            <div>
              <h3 style={{ margin: 0, fontSize: "15px", fontWeight: 600, color: "#1E293B" }}>
                Detail Verifikasi
              </h3>
              <p style={{ margin: "2px 0 0", fontSize: "12px", color: "#64748B" }}>
                {terpilih.items_terisi} / {terpilih.total_items} item terisi
                {terkunci ? " — hasil sudah final (terkunci)" : ""}
              </p>
            </div>
            <Button type="button" size="sm" variant="outline" onClick={tutupWorkspace}>
              Tutup
            </Button>
          </div>

          {detailLoading ? (
            <div style={{ padding: "24px", textAlign: "center", color: "#94A3B8" }}>
              Memuat detail...
            </div>
          ) : (
            <div className="table-container">
              <table className="data-table">
                <thead>
                  <tr>
                    <th>Elemen</th>
                    <th>Nilai Default</th>
                    <th>Nilai Verifikasi</th>
                    <th>Komentar</th>
                    <th>Aksi</th>
                  </tr>
                </thead>
                <tbody>
                  {items.map((item) => (
                    <tr key={item.id}>
                      <td>
                        <div style={{ fontWeight: 500 }}>{item.nama_elemen}</div>
                        <div style={{ fontSize: "11px", color: "#94A3B8" }}>{item.kode_elemen}</div>
                      </td>
                      <td>{item.nilai_default ?? "—"}</td>
                      <td>
                        {terkunci ? (
                          item.nilai_final ?? "—"
                        ) : (
                          <Input
                            style={{ maxWidth: "160px" }}
                            value={nilaiItem[item.id] ?? item.nilai_final ?? item.nilai_default ?? ""}
                            onChange={(e) =>
                              setNilaiItem((prev) => ({ ...prev, [item.id]: e.target.value }))
                            }
                          />
                        )}
                      </td>
                      <td>
                        {terkunci ? (
                          item.catatan ?? "—"
                        ) : (
                          <Textarea
                            rows={1}
                            style={{ minWidth: "180px" }}
                            value={catatanItem[item.id] ?? item.catatan ?? ""}
                            onChange={(e) =>
                              setCatatanItem((prev) => ({ ...prev, [item.id]: e.target.value }))
                            }
                          />
                        )}
                      </td>
                      <td>
                        {terkunci ? (
                          "—"
                        ) : (
                          <div style={{ display: "flex", gap: "6px" }}>
                            <Button
                              type="button"
                              size="sm"
                              variant="outline"
                              disabled={!bolehUbah || sedangProses}
                              onClick={() => samakanNilai(item)}
                            >
                              Nilai Sama
                            </Button>
                            <Button
                              type="button"
                              size="sm"
                              disabled={!bolehUbah || sedangProses}
                              onClick={() => simpanNilai(item)}
                            >
                              Simpan
                            </Button>
                          </div>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

          {!terkunci ? (
            <div
              style={{
                marginTop: "16px",
                display: "flex",
                justifyContent: "space-between",
                alignItems: "center",
                gap: "12px",
              }}
            >
              <div style={{ fontSize: "12px", color: "#64748B" }}>
                {preview
                  ? preview.can_final
                    ? `${preview.changed_count} item berubah nilai`
                    : preview.alasan_tidak_bisa_final ||
                      `${preview.unfilled_count} item belum terisi · ${preview.changed_count} item berubah nilai`
                  : "Memuat ringkasan..."}
              </div>
              <Button
                type="button"
                disabled={!bolehFinal || sedangProses || !preview?.can_final}
                onClick={finalisasi}
              >
                Finalisasi Verifikasi
              </Button>
            </div>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}
