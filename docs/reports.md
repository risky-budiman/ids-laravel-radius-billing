# Laporan & KPI

> **Lokasi Menu:** `Keuangan & Akuntansi › KPI Bisnis`, `Laporan Keuangan` (Jurnal Umum, Laba Rugi, Neraca, Arus Kas, Pusat Pajak PPN, Tutup Buku), `Rekening Koran` · `Tagihan & Status › Piutang` · `Manajemen › Rekap Tiket`

## KPI Bisnis (administrator & admin)

| Ukuran | Definisi |
|---|---|
| **MRR** | Jumlah harga paket bulanan (setelah diskon, tanpa PPN) pelanggan yang berlangganan di akhir bulan. Memakai harga paket saat ini. |
| **ARPU** | MRR ÷ jumlah pelanggan berlangganan di akhir bulan. |
| **Churn** | Pelanggan berhenti dalam bulan ÷ pelanggan berlangganan di awal bulan. |
| **Ditagih / Diterima** | Invoice langganan (tanpa booster & instalasi), tanpa PPN; ditagih menurut tanggal terbit, diterima menurut tanggal lunas. |

Pelanggan dihitung berlangganan sejak tanggal aktivasi sampai tanggal berhenti; pelanggan terisolir tetap dihitung karena tetap ditagih. Grafik *MRR per bulan* dan *Pelanggan baru vs berhenti* disertai rincian per bulan.

## Laporan Keuangan

- **Laba Rugi**: pendapatan (diakui saat invoice dibayar) dikurangi beban.
- **Neraca**: Aset = Kewajiban + Ekuitas pada tanggal tertentu. Akun Kas & Bank dikelompokkan di bagian **Kas & Bank** dengan subtotal; di bawah tiap akun tampil nama rekeningnya beserta tautan **Rekening koran** (bila Anda boleh melihat rekening itu) dan **Arus kas** rekening tersebut (awal bulan s.d. tanggal neraca). Neraca sengaja tidak bisa difilter per rekening: tanpa kewajiban & modal seluruh perusahaan, aktiva tidak lagi sama dengan pasiva.
- **Arus Kas** (metode langsung): dihitung dari jurnal akun Kas & Bank (1001 dan turunannya). Setiap penerimaan/pengeluaran diklasifikasikan menurut **akun lawannya**: pendapatan → operasional masuk, beban → operasional keluar, ekuitas/kewajiban → pendanaan. Klasifikasi per kode akun bisa diatur di **Pengaturan klasifikasi** pada laporan; yang tidak masuk mana pun tampil sebagai *lainnya* agar saldo tetap cocok. Penerimaan dari pelanggan termasuk aktivitas operasional.
  - **Pilihan rekening** (mulai v1.26.0), seperti di Rekening Koran: *Semua rekening (gabungan)* atau satu rekening Kas & Bank (nama bank · nama rekening · nomor, dengan kode akunnya), serta akun kas yang belum punya rekening. Untuk satu rekening, uang dari/ke rekening kas/bank lain tampil sebagai **Transfer antar rekening** (masuk, keluar, neto), sehingga saldo awal/akhir sama dengan saldo akun rekening itu. Pada gabungan, transfer antar rekening tidak terlihat karena tidak mengubah total kas.
  - Arus kas dihitung dari jurnal per **akun**. Bila satu akun dipakai beberapa rekening (mis. rekening yang masih terhubung ke akun induk 1001), angkanya gabungan rekening-rekening itu dan halaman memberi keterangan. Hubungkan tiap rekening ke akun rinciannya sendiri agar arus kas per rekening akurat.
  - Ekspor Excel dan API aplikasi (`/api/v1/admin/accounting/cash-flow?account=...`, beserta daftar `accounts`) mengikuti pilihan rekening.
- **Pusat Pajak PPN**: PPN keluaran (dari pelanggan) & masukan (pembelian) per periode, sebagai dasar SPT Masa PPN.
- **Rekening Koran**: mutasi dan saldo per rekening Kas & Bank.
- **Jurnal Umum / Buku Besar**: semua jurnal otomatis & manual, bisa difilter per akun.

**Tata letak laporan** (mulai v1.26.1): judul & periode di kiri, tombol Ekspor/Cetak di kanan, dan filter (rekening, periode, tanggal) di bilah tersendiri di bawahnya, sama di semua laporan. Arus Kas menampilkan ringkasan saldo awal, kas masuk, kas keluar dan saldo akhir; baris rincian bernilai nol ditulis "–". Rekening Koran: mengganti rekening langsung menampilkan laporannya, kolom rekening tidak lagi menempel ke keterangan, dan penjelasan peringatan selisih saldo bisa dibuka/tutup.

**Ekspor Excel** tersedia untuk KPI Bisnis, Buku Besar, Arus Kas, Rekening Koran dan Rekap Tiket (tombol di halaman masing-masing).

## Piutang

Umur piutang & daftar yang akan diisolir — lihat `docs/billing.md` › *Piutang*.

## Rekap Tiket

Kinerja petugas & SLA — lihat `docs/ticketing.md` › *Rekap Tiket*.

## Catatan cetak (mulai v1.26.2)

- Kolom tabel laporan diberi jarak saat dicetak, sehingga kolom Rekening pada Rekening Koran gabungan tidak lagi terpecah per kata.
- Laporan panjang (misalnya Neraca) langsung mulai di halaman 1 dan bersambung ke halaman berikutnya, tidak lagi menyisakan halaman 1 kosong.
- Baris total dicetak sekali di akhir tabel, tidak diulang di setiap halaman.
