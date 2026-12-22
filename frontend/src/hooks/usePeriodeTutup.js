import { useApi } from "@/hooks/useApi";

/**
 * Status penutupan periode untuk satu tanggal.
 *
 * Form pencatatan memakainya untuk memberi tahu lebih awal bila tanggal
 * yang dipilih berada di periode yang sudah ditutup — jadi pengguna tidak
 * baru tahu setelah menekan tombol simpan.
 */
export function usePeriodeTutupStatus(tanggal) {
  const { data, isLoading } = useApi(
    ["tutup-buku-status", tanggal || ""],
    tanggal ? `/keuangan/tutup-buku/status?tanggal=${tanggal}` : null,
    { enabled: Boolean(tanggal), staleTime: 60_000 }
  );

  const status = data?.data || null;

  return {
    status,
    isLoading,
    tertutup: Boolean(status?.tertutup),
  };
}
