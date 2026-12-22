import React, { useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { useLembaga } from "@/contexts/LembagaContext";
import { useApi, useMutateKeys } from "@/hooks/useApi";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Card } from "@/components/ui/card";

const path = "/sdm/konfigurasi-penugasan";
const queryKey = "batas-penugasan";

function SettingsForm({ tenant }) {
  const client = useQueryClient();
  const query = useApi(queryKey, path, { retry: false });
  const [draft, setDraft] = useState({});
  const save = useMutateKeys([queryKey], {
    onSuccess(result) {
      client.setQueryData([queryKey, tenant], result);
      setDraft({});
    },
  });

  if (query.isLoading) return <p role="status">Memuat batas penugasan...</p>;
  if (query.isError) return <p role="alert">{query.error.message}</p>;
  const values = Object.fromEntries(query.data.data.map(row => [row.kunci, row.nilai]));
  const settings = { ...values, ...draft };
  function change(key, value) {
    save.reset();
    setDraft(previous => ({ ...previous, [key]: value }));
  }
  function submit(event) {
    event.preventDefault();
    if (localStorage.getItem("lembaga_id") !== tenant) return;
    save.mutate({ path, method: "PUT", body: draft });
  }

  return (
    <Card className="p-4">
      <form onSubmit={submit} className="space-y-3">
        <h2 className="font-semibold">Batas penugasan per periode</h2>
        <fieldset disabled={save.isLoading} className="flex flex-wrap items-end gap-4">
          <label className="flex items-center gap-2">
            <input type="checkbox" checked={settings.batas_periode_aktif === "1"}
              onChange={e => change("batas_periode_aktif", e.target.checked ? "1" : "0")} />
            Aktifkan batas
          </label>
          <label className="text-sm">Jumlah maksimal
            <Input type="number" min="1" max="20" required value={settings.batas_periode_nilai}
              onChange={e => change("batas_periode_nilai", e.target.value)} />
          </label>
          <Button type="submit" disabled={!Object.keys(draft).length || save.isLoading}>Simpan</Button>
        </fieldset>
        {save.isError && <p role="alert">{save.error.message}</p>}
        {save.isSuccess && <p role="status">Pengaturan tersimpan.</p>}
      </form>
    </Card>
  );
}

export default function BatasPenugasan() {
  const { lembagaId } = useLembaga();
  return lembagaId ? <SettingsForm key={lembagaId} tenant={lembagaId} /> : <p>Pilih lembaga terlebih dahulu.</p>;
}
