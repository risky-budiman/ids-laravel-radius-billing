# Akuntansi & Keuangan

> **Lokasi Menu:** `Keuangan & Akuntansi` — Kas & Bank, Rekening Koran, Mutasi Bank, KPI Bisnis, Bagan Akun (COA), Laporan Keuangan, Komisi Sales

## Bagan Akun (COA)

Tipe akun: **Aset** (Kas & Bank 1001…, Piutang Pelanggan 1104, Persediaan 1105, PPN Masukan 1106), **Kewajiban** (Pendapatan Ditangguhkan 2102, hutang, PPN Keluaran), **Ekuitas**, **Pendapatan**, **Beban** (mis. material terpasang 5105). Menambah akun hanya administrator.

### Akun induk (header)

Akun yang punya akun rincian di bawahnya — mis. **1000 ASET, 2000 KEWAJIBAN, 3000 EKUITAS, 4000 PENDAPATAN, 5000 BEBAN / PENGELUARAN** — adalah **akun induk**: hanya untuk pengelompokan.

- Akun induk **tidak muncul** di pilihan akun pada Catat Pengeluaran, Catat Pemasukan dan Jurnal Manual, dan **ditolak di server** (web & API `POST /finance/transaction`): *"Akun 5000 – BEBAN / PENGELUARAN adalah akun induk (header). Pilih akun rincian di bawahnya."* API `GET /accounting/coa` menandai akun induk dengan `is_header: true`.
- Akun induk ditentukan otomatis dari struktur bagan akun: begitu sebuah akun diberi akun rincian, ia menjadi induk.
- **Data lama**: transaksi yang terlanjur dicatat ke akun induk tetap dihitung di Laba Rugi dan dashboard, dan memunculkan peringatan kuning **"Ada transaksi tercatat di akun induk"** di Dashboard (semua periode) serta di laporan Laba Rugi (periode tampil), lengkap dengan tautan ke Jurnal Umum terfilter akun tersebut. Perbaiki lewat **Edit transaksi** (akun lama tampil dengan tanda *akun induk, ganti ke akun rincian* dan wajib diganti) atau jurnal koreksi (Dr akun rincian / Cr akun induk). Peringatan hilang bila saldo akun induk sudah bersih.
- Peringatan hanya untuk akun induk Pendapatan/Beban (yang memengaruhi Laba Rugi). Rekening kas/bank yang tertaut ke akun induk aset (mis. 1001 Kas & Bank) tidak diperingatkan, tetapi sebaiknya ditautkan ke akun rincian di pengaturan rekening.

## Kapan Pendapatan Diakui

Sistem memakai **basis kas untuk pendapatan**:

| Kejadian | Jurnal otomatis |
|---|---|
| Invoice terbit | Dr Piutang Pelanggan (1104) / Cr Pendapatan Ditangguhkan (2102) |
| Invoice dibayar | Dr Kas/Bank / Cr Piutang; dan Dr Pendapatan Ditangguhkan / Cr Pendapatan (+ PPN Keluaran) |
| Piutang dihapus buku | Dr Pendapatan Ditangguhkan (2102) / Cr Piutang (1104) — laba rugi tidak berubah |

Jadi Laba Rugi hanya memuat tagihan yang benar-benar dibayar.

### SOP input pengeluaran (pilih akun rincian)

Saat **Catat Pengeluaran**, pilih akun **rincian** (5101 dst.), bukan akun induk 5000 — aplikasi sudah menolaknya, tetapi akun rincian yang salah tetap membuat laporan per jenis beban keliru. Padanan yang dipakai:

| Keterangan transaksi | Akun |
|---|---|
| Tagihan bandwidth / upstream / IP transit | 5101 Beban Bandwidth |
| Gaji, honor, THR, lembur — **bila tidak lewat menu Penggajian** (gaji dari Penggajian dijurnal otomatis; jangan dicatat lagi) | 5102 Beban Gaji |
| Setoran BPJS / PPh 21 dari penggajian | 2107 Utang BPJS / 2108 Utang PPh 21 (melunasi utang, bukan beban baru) |
| Listrik kantor & POP, token listrik | 5103 Beban Listrik |
| Sewa kantor, lahan/tiang POP; materai & biaya dokumen kontrak sewa | 5104 Beban Sewa |
| BBM, top up saldo operasional tim lapangan, service kendaraan operasional, makan/uang jalan lapangan | 5105 Beban Operasional Lapangan |
| Perbaikan jaringan, splicing, service AC/perangkat POP | 5106 Beban Maintenance Jaringan |
| Biaya admin rekening bulanan | 5107 Beban Admin Bank |
| Biaya transfer antarbank | 5108 Beban Transfer Bank |
| Biaya payment gateway | 5109 Beban Payment Gateway |
| Ongkos kirim & belanja material habis pakai (kabel, konektor, aksesoris) | 5116 Belanja Material & Aksesoris — **barang stok gudang** dicatat lewat Purchase Order, bukan pengeluaran |
| Kwitansi, materai (non-kontrak), ATK, cetak/fotokopi | 5119 Beban Administrasi & ATK |
| WhatsApp Business, langganan aplikasi/software, domain & hosting | 5120 Beban Langganan Software |

Akun 5116, 5119 & 5120 tersedia bawaan (ditambahkan migrasi bila belum ada akun beban sejenis; di server yang kodenya sudah terpakai akun lain, dipakai kode kosong berikutnya 5112–5199 — cek namanya di Bagan Akun). Tidak diinput manual (dijurnal otomatis): komisi mitra (5110), komisi sales (5111), penyusutan (5201). Tidak yakin → tanyakan penanggung jawab keuangan sebelum menyimpan; salah akun bisa dibetulkan lewat **Edit transaksi**.

**Memindahkan transaksi lama dari akun induk** (peringatan kuning "Ada transaksi tercatat di akun induk"): buka **Akuntansi › Pindahkan dari Akun Induk** (tombol *Pindahkan sekarang* di peringatan). Semua baris jurnal di akun induk Pendapatan/Beban tampil dalam satu tabel dengan **saran akun rincian** dari keterangannya (mengikuti tabel SOP di atas: BBM → 5105, listrik → 5103, ATK → 5119, dst.); periksa, pilih akun untuk baris tanpa saran, centang, lalu **Pindahkan yang dicentang**. Hanya akun baris jurnal yang berubah — nominal, tanggal dan total laba rugi/neraca tetap — sehingga baris di periode tutup buku juga boleh dipindah tanpa membuka periodenya; kategori transaksi Kas & Bank sumbernya ikut diperbarui dan semuanya tercatat di Log Aktivitas (`header_reclass`). Peringatan hilang begitu saldo akun induk Rp0.

**Review mingguan:** buka Jurnal Umum dengan filter akun *5000 – BEBAN / PENGELUARAN* (kosongkan tanggal) — hasilnya harus kosong. Dashboard dan laporan Laba Rugi juga menampilkan peringatan kuning bila akun induk masih berisi transaksi.

### Pengakuan pendapatan saat invoice dibayar

Jurnal `REV-…`: **Dr Pendapatan Ditangguhkan (2102)** sebesar total invoice, **Dr Diskon Penjualan (4105)** sebesar diskon; **Cr Pendapatan Internet (4101)** (harga sebelum diskon), **Cr PPN (2103)**, dan **Cr Pendapatan Denda Keterlambatan (4104)** bila ada denda. Sebelum versi ini diskon tidak dicatat sehingga jurnal invoice berdiskon tidak seimbang (kredit lebih besar sebesar diskon); invoice yang dibayar setelah update tercatat seimbang.

Fitur opsional (`docs/billing.md` › Fitur Opsional): denda ditambahkan lewat jurnal `FEE-…` (**Dr Piutang 1104 / Cr Pendapatan Ditangguhkan 2102**) dan diakui sebagai 4104 saat dibayar. Pada invoice **gabungan**, jurnal penagihan hanya mencatat tagihan baru (piutang tunggakan sudah tercatat di invoice lamanya); saat dibayar, satu mutasi kas & satu jurnal pembayaran melunasi semuanya, termasuk PPN, diskon & denda tunggakan.

## Jurnal Otomatis Lainnya

- **Barang masuk** (dibayar dari rekening / hutang supplier), **pemasangan modem & material**, **penyusutan aset tetap** — lihat `docs/inventory.md`.
- **Transaksi Kas & Bank**: pemasukan, pengeluaran, transfer antar rekening dan **setoran kasir**.
- **Komisi sales/mitra** & penarikannya.
- **Penggajian**: saat disetujui `PAYROLL-YYYY-MM` (Beban Gaji, Beban BPJS Perusahaan, komisi 2105 / Utang Gaji, Utang BPJS, Utang PPh 21, Piutang Karyawan) dan saat dibayar `PAYROLL-PAY-YYYY-MM` (Utang Gaji / Kas-Bank) — lihat `docs/hr.md`.
- **Pinjaman karyawan**: pencairan `LOAN-PJ-…` (Piutang Karyawan 1107 / Kas-Bank), pembayaran tunai `LOAN-PAY-…` (Kas-Bank / 1107); cicilan potong gaji masuk jurnal `PAYROLL-…`. Saldo 1107 = total sisa pinjaman karyawan (lihat Kelola HR › Pinjaman Karyawan).

Jurnal manual dibuat di **Jurnal Umum** untuk transaksi lain (penyesuaian, biaya yang tidak lewat Kas & Bank).

## Kas & Bank

Pembayaran tunai tanpa rekening dipilih masuk ke rekening **KAS TUNAI**, yang ditautkan ke **1101 Kas Tunai**. Sebelum v1.9.9 rekening ini dibuat tanpa tautan akun sehingga jurnalnya jatuh ke cadangan **1102 Bank BCA** (kas tercatat sebagai saldo bank); update menautkan KAS TUNAI yang belum bertaut ke 1101 tanpa mengubah jurnal lama — minta tim keuangan memeriksa saldo 1102 vs mutasi rekening BCA. Rekening lain yang belum bertaut akun juga jatuh ke 1102: tautkan lewat pengaturan rekening.

- **Kas & Bank**: saldo per rekening; catat pemasukan, pengeluaran & transfer. Kasir menyetor kas yang diterima lewat **Setoran Kasir**.
- **Transfer antar rekening** (transfer, setoran kasir, API aplikasi) dijurnal sekali: **Dr rekening tujuan / Cr rekening asal** — bukan pendapatan/beban. Nominal & tanggal transfer tidak bisa diedit dari satu sisi; hapus lalu buat ulang. **Saldo awal** rekening baru dicatat ke **3100 Modal Pemilik**.
- Transaksi di periode yang sudah **tutup buku** tidak bisa diedit/dihapus (termasuk memindahkan tanggalnya ke periode itu). Untuk memperbaiki akunnya: buka periode di **Tutup Buku**, edit transaksinya, lalu tutup kembali.
- **Persetujuan kas** (fitur opsional, nonaktif bawaan; `Pengaturan › Fitur Opsional`): ubah & hapus transaksi Kas & Bank tidak langsung berlaku. **Administrator** atau **Finance** mengisi perubahan/penghapusan beserta **alasan** (tombol hapus di daftar mutasi membuka form *Ajukan Hapus*); baris itu bertanda **Diajukan**. **Administrator lain** (bukan pengaju) membuka **Keuangan › Persetujuan Kas** (angka di menu = jumlah yang menunggu), membandingkan nilai sekarang vs baru, lalu **Setujui** (saldo & jurnal dikoreksi) atau **Tolak** (dengan catatan). Pemeriksaan tutup buku, gaji, pinjaman & transfer diulang saat disetujui; bila transaksinya sudah berubah setelah diajukan, persetujuan ditolak dan harus diajukan ulang. Satu pengajuan per transaksi; pengaju bisa membatalkannya. Semua tercatat di Log Aktivitas (`cash_change_requested/approved/rejected`). Butuh minimal 2 Administrator aktif. Tanpa fitur ini hanya Administrator yang bisa ubah/hapus, langsung berlaku.
- **Rekening Koran**: mutasi & saldo berjalan per rekening (ekspor Excel).
- **Mutasi Bank (Moota)**: transfer masuk dari bank dicocokkan ke invoice — nomor invoice di berita transfer, atau nominal yang unik, atau nominal sama + kode/nama pelanggan yang hanya cocok ke satu invoice. Bila ragu, mutasi **menunggu dicocokkan manual**; setiap mutasi hanya dipakai sekali.

### Payment Gateway (Midtrans, Xendit, Duitku)

Menu **Keuangan › Payment Gateway** menyamakan saldo gateway di Kas & Bank dengan saldo asli di dashboard gateway.

| Kejadian | Pencatatan otomatis |
|---|---|
| Pelanggan bayar invoice lewat gateway | Rekening MIDTRANS/XENDIT/DUITKU bertambah gross (bertaut akun aset **Saldo Gateway …**, kode 1110–1199; dulu tanpa akun sehingga jatuh ke 1102). Saat pertama ditautkan, saldo lama rekening itu dipindah sekali lewat jurnal `GW-LINK-…` (Dr Saldo Gateway / Cr 1102), jadi 1102 tidak lagi memuat uang gateway. |
| Biaya transaksi (MDR) | Langsung setelah lunas: **Dr 5109 Beban Payment Gateway / Cr Saldo Gateway**. Dihitung dari **tabel tarif per metode** (persen + tetap) yang diisi di halaman ini sesuai kontrak — callback Midtrans/Xendit/Duitku tidak memuat potongan MDR (field `fees` Xendit = biaya yang dibebankan ke pelanggan); bila callback memuat `fees_paid_amount`, nilai asli itu yang dipakai. Selisih kecil dengan potongan asli dirapikan lewat *Sesuaikan saldo*. Metode yang belum punya tarif ditandai kuning — isi tarifnya (biaya transaksi lama tanpa tarif tidak dihitung ulang). |
| Tarif bawaan Midtrans | Sudah terisi dari midtrans.com/pricing (Des 2026), PPN 11% ditambahkan pada tarif yang belum termasuk PPN: QRIS 0,7%, GoPay 2%, ShopeePay 2% (halaman ID menyebut 1,5% — cek kontrak), VA semua bank & Mandiri Bill Rp4.440, kartu 3,219% + Rp2.220, Indomaret/Alfamart Rp5.000, Akulaku 1,887%, Kredivo 2,22%. Pencocokan bertingkat: `bank_transfer:bca` → `bank_transfer` → `*`. Ubah sesuai kontrak. |
| Tarik saldo / settlement ke bank | Form **Tarik saldo**: jumlah diterima di bank + biaya tarik → transfer Saldo Gateway → rekening bank (bukan pendapatan) + biaya ke 5109. |
| Payout terbaca Moota | Rekening Moota harus dipetakan (**Pemetaan rekening Moota**). Payout dikenali dari **nominal**: dana masuk yang **persis sama** dengan total bersih sekelompok pembayaran gateway berurutan yang belum dicairkan dicatat otomatis sebagai tarik saldo dan pembayaran itu ditandai *sudah dicairkan* — tanpa perlu kata MIDTRANS di keterangan (bila ada invoice belum lunas dengan nominal sama, kata MIDTRANS/XENDIT/DUITKU wajib ada). Keterangan yang memuat nama gateway tetap dicatat walau nominal tidak cocok. |
| Laporan Payout dari dashboard | **Impor Laporan Payout** (CSV/Excel): kolom Order ID, gross, bersih/biaya dikenali dari judulnya (bisa diubah di pratinjau). Biaya estimasi dari tarif diganti **biaya asli** per transaksi (selisih dicatat sekali sebagai *Koreksi biaya*), dan bila dicentang payout-nya dicatat ke rekening pilihan untuk pembayaran yang belum tercatat dicairkan. Angka format Indonesia (`200.000`) maupun `200000.00` terbaca benar; order yang tidak ada di aplikasi dilaporkan. Impor ulang tidak menggandakan koreksi maupun payout. |
| Saldo berbeda dengan dashboard | **Sinkron saldo**: Xendit dibaca lewat API (*Cek sekarang*, butuh Secret Key); Midtrans & Duitku diisi dari dashboard. **Sesuaikan saldo** mencatat selisihnya sekali (lebih → 5109, kurang → 4199, atau akun pilihan). Dipakai sekali di awal untuk transaksi lama yang tercatat gross tanpa biaya. |

Pemetaan Moota juga membuat pembayaran invoice yang dicocokkan dari mutasi Moota masuk ke **rekening bank yang benar**; tanpa pemetaan masih ke rekening semu "MOOTA" seperti sebelumnya.

### Rekonsiliasi Bank

> **Lokasi:** `Keuangan › Rekonsiliasi Bank` (administrator & admin)

Mencocokkan mutasi rekening dari bank dengan catatan Kas & Bank, untuk menemukan transaksi yang belum dicatat, salah catat, atau tercatat padahal tidak terjadi.

1. Pilih rekening, unggah **CSV / Excel mutasi** dari internet banking (bank apa pun).
2. **Petakan kolom**: tanggal, keterangan, nominal (satu kolom bertanda +/− atau `CR`/`DB` seperti BCA, atau kolom **Debit & Kredit** terpisah seperti Mandiri), saldo (opsional), format tanggal, tahun (untuk tanggal tanpa tahun). Kolom ditebak otomatis dari judulnya dan **diingat per rekening** untuk import berikutnya. Angka format Indonesia (`1.234.567,00`) dan internasional (`1,234,567.00`) sama-sama terbaca; baris judul, saldo awal & total dilewati. Pratinjau hasil baca tampil sebelum import.
3. Baris yang **sudah pernah diimport dilewati** (aman mengimport file yang tumpang tindih).
4. **Cocok otomatis** 1:1: arah (masuk/keluar) & nominal sama, tanggal selisih paling banyak **3 hari**, yang terdekat dipilih.
5. Halaman rekonsiliasi per periode:
   - **saldo menurut bank** (dari kolom saldo) vs **saldo menurut aplikasi**, dan **selisih saldo akhir**;
   - **Ada di bank, belum tercatat di aplikasi** — *Catat* (form pemasukan/pengeluaran terisi dari mutasi; setelah disimpan klik *Cocokkan otomatis lagi*), *Cocokkan* manual dengan transaksi yang nominal/tanggalnya berbeda, atau *Abaikan* dengan alasan (mis. biaya admin);
   - **Tercatat di aplikasi, tidak ada di mutasi bank** — kemungkinan salah rekening/nominal/tanggal atau tercatat dua kali; periksa di Kas & Bank;
   - daftar yang sudah cocok / diabaikan (bisa dibatalkan) dan riwayat import (bisa dihapus; transaksi Kas & Bank tidak ikut terhapus).

Import, cocok manual & abaikan tercatat di Log Aktivitas. Rekening Koran menautkan ke halaman ini bila saldo tersimpan berbeda dari mutasinya.

## Aset Tetap & Penyusutan

> **Lokasi:** `Inventaris & Aset › Aset Tetap` (penyusutan: administrator & admin)

- **Garis lurus**: (harga perolehan − nilai sisa) ÷ umur manfaat (bulan), **mulai bulan perolehan**; bulan terakhir hanya sisa nilainya. Jurnal tanggal akhir bulan: **Dr akun beban penyusutan (5201) / Cr akun akumulasi penyusutan (1290)**, satu jurnal per aset per bulan (aman dijalankan ulang).
- Kartu **Penyusutan bulanan** menampilkan per aset: nominal per bulan, sisa yang belum disusutkan, dan status bulan terpilih — *Siap dijurnal*, *Sudah dijurnal*, *Dibeli setelah bulan ini*, *Sudah habis disusutkan*, *Aset tidak aktif*, *Periode sudah tutup buku*, atau **Periksa akun** (akun akumulasi sama dengan akun aset / akun beban bukan tipe beban — tidak dijurnal).
- **Jurnal penyusutan [bulan]** menjurnal bulan terpilih sekarang; pilih bulan lain untuk mengejar bulan yang terlewat.
- **Otomatis** (bawaan **nonaktif**): bila diaktifkan, berjalan setiap **hari terakhir bulan pukul 23:00** (`app:calculate-depreciation`; cek manual: `--month=YYYY-MM --dry-run`).
- Akun **1290 Akumulasi Penyusutan Aset Tetap** (kontra aset, saldo kredit mengurangi total aset) ditambahkan otomatis oleh migrasi. Aset lama yang memakai akun lain sebagai akumulasi: ubah ke 1290 di halaman Ubah aset.
- Aktivasi, penjurnalan manual & otomatis tercatat di Log Aktivitas (`depreciation_posted`, `depreciation_auto_enabled/disabled`).

## Laporan

Laba Rugi, Neraca, **Arus Kas** (metode langsung dengan klasifikasi per akun lawan), Buku Besar, Pusat Pajak PPN — lihat `docs/reports.md`.

**Laba Rugi** (web & API), kartu *Laba Rugi Bulan Ini* di Dashboard dan snapshot tutup buku memakai **satu perhitungan yang sama**: semua akun bertipe pendapatan/beban pada periode itu, termasuk akun induk dan akun nonaktif yang masih punya mutasi. Sebelumnya dashboard melewatkan akun induk, sehingga *Pengeluaran* dan *Laba Bersih* bisa berbeda dari laporan (contoh November 2026: selisih Rp 792.210 di akun 5000).

## Tutup Buku

Transaksi sebelum tanggal tutup buku tidak bisa ditambah, diubah atau dihapus oleh siapa pun.

---
*Penting: isi saldo awal Kas & Bank dengan benar saat pertama memakai sistem.*
