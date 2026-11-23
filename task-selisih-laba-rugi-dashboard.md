# Task: Perbaiki selisih Total Beban (Laba Rugi) vs Pengeluaran (Dashboard)

**Aplikasi:** my.ids.net.id (PT Infra Digital Solusindo)
**Periode temuan:** November 2026
**Prioritas:** Tinggi (angka laporan manajemen tidak konsisten)

## Latar belakang

| | November 2026 |
|---|---|
| Total Beban – Laporan Laba Rugi | Rp 35.125.353 |
| Pengeluaran – Dashboard | Rp 34.333.143 |
| Selisih | Rp 792.210 |

Neraca tetap balance karena setiap jurnal sudah seimbang (debit = kredit).
Masalahnya bukan pada keseimbangan jurnal, tetapi pada **akun yang dipakai**:
7 transaksi beban didebit ke akun induk **5000 – BEBAN / PENGELUARAN**.

- Laporan Laba Rugi menjumlahkan semua akun beban, termasuk 5000.
- Dashboard hanya menjumlahkan akun rincian (5101–5202), sehingga akun 5000 tidak ikut.

Akibatnya Laba Bersih juga berbeda: dashboard Rp 6.263.957, Laba Rugi Rp 5.471.747.

## Bagian A – Koreksi data (Tim Keuangan)

Ubah akun debit pada transaksi berikut dari 5000 ke akun rincian yang sesuai
(saran akun perlu dikonfirmasi oleh penanggung jawab keuangan):

| Tanggal | Ref | Keterangan | Jumlah | Saran akun |
|---|---|---|---|---|
| 01/11/2026 | TRX-1208 | service AC pop seibilah | 90.000 | 5106 Beban Maintenance Jaringan |
| 02/11/2026 | TRX-1216 | service kereta operasional | 95.000 | 5105 Beban Operasional Lapangan |
| 04/11/2026 | TRX-1225 | top up saldo operasional team lapangan | 300.000 | 5105 Beban Operasional Lapangan |
| 06/11/2026 | TRX-1235 | WA Business kebutuhan customer | 123.210 | akun biaya operasional/admin (buat baru bila perlu) |
| 11/11/2026 | TRX-1241 | Biaya pengiriman pembelian Kabel DW | 63.000 | 5116 Belanja Material & Aksesoris |
| 13/11/2026 | TRX-1254 | Kwitansi dan 4 pcs materai | 66.000 | akun biaya admin/ATK (buat baru bila perlu) |
| 14/11/2026 | TRX-1255 | Materai, print, lem kebutuhan PKS sewa kantor | 55.000 | 5104 Beban Sewa atau biaya admin/ATK |
| | | **Total** | **792.210** | |

Checklist:
- [ ] Konfirmasi akun tujuan untuk tiap transaksi
- [ ] Tambah akun baru di Bagan Akun bila perlu (mis. 5119 Beban Administrasi & ATK, 5120 Beban Langganan Software)
- [ ] Edit 7 transaksi di atas (atau buat jurnal koreksi JV: Dr akun rincian / Cr 5000)
- [ ] Cek bulan-bulan sebelumnya: Jurnal Umum → Filter Akun "5000 – BEBAN / PENGELUARAN", kosongkan tanggal
- [ ] Verifikasi: Total Beban di Laba Rugi = Pengeluaran di Dashboard, dan saldo akun 5000 = 0

## Bagian B – Pencegahan (Tim Developer aplikasi)

- [x] **Kunci akun induk (header):** akun 1000, 1100, 1200, 2000, 2100, 3000, 4000, 5000
      ditandai sebagai header dan tidak bisa dipilih saat input transaksi kas/bank maupun jurnal manual.
      Validasi di backend juga, bukan hanya di dropdown.
- [x] **Samakan sumber angka:** Dashboard "Pengeluaran" dan "Laba Bersih" memakai query/fungsi
      yang sama dengan laporan Laba Rugi (semua akun tipe Beban pada periode yang sama),
      bukan daftar kode akun yang di-hardcode.
- [x] **Peringatan selisih:** tampilkan notifikasi di dashboard bila ada saldo di akun header
      atau bila angka dashboard ≠ laporan Laba Rugi.
- [x] Uji: input transaksi ke akun 5000 harus ditolak; angka dashboard = laporan untuk beberapa periode.

**Status Bagian B: selesai (2026-11-23).**
- Akun induk = akun yang punya akun rincian (otomatis dari bagan akun). Disembunyikan dari dropdown & ditolak di
  backend (`App\Rules\PostableAccount`) pada Catat Pengeluaran/Pemasukan, Edit transaksi, Jurnal Manual dan
  API `POST /finance/transaction`; API `GET /accounting/coa` memberi `is_header`.
- Satu perhitungan `AccountingService::profitLoss()` dipakai laporan Laba Rugi (web & API), Dashboard dan snapshot
  tutup buku → angka dashboard = laporan.
- Peringatan kuning "Ada transaksi tercatat di akun induk" di Dashboard (semua periode) & laporan Laba Rugi
  (periode tampil), dengan tautan ke Jurnal Umum terfilter akun. Karena sumber angka kini satu, cek
  "dashboard ≠ laporan" tidak diperlukan lagi.
- Edit transaksi lama di akun 5000: akun lama tetap tampil dengan tanda *akun induk, ganti ke akun rincian*
  dan wajib diganti — ini jalur untuk Bagian A.
- Uji: `tests/Feature/HeaderAccountTest.php`.

## Bagian C – SOP input (semua penginput transaksi)

- [ ] Sosialisasi: pilih akun rincian (5101–5202), jangan akun induk 5000.
- [x] Buat daftar padanan keterangan → akun (mis. materai/ATK → Beban Administrasi, ongkir material → 5116).
      → `docs/accounting.md` › *SOP input pengeluaran* (juga tampil di menu Dokumentasi aplikasi).
- [ ] Review mingguan: filter Jurnal Umum per akun 5000; hasil harus kosong.
