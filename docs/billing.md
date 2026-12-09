# Penagihan, Isolir & Piutang

> **Lokasi Menu:** `Tagihan & Status › Invoice`, `Piutang`, `Desain Invoice` · pengaturan: `Pengaturan & Keamanan › Pengaturan Isolir`, `Invoice & Portal`

## Siklus Penagihan Otomatis

Setiap hari pukul **00:01** server menjalankan `app:process-billing`:

1. **Terbitkan invoice** untuk pelanggan yang tanggal tagih berikutnya sudah tiba. Hanya pelanggan **Aktif** dan **Terisolir** yang ditagih; *menunggu dismantle*, *dicabut* dan *batal* tidak.
2. **Isolir** pelanggan yang invoice langganannya belum lunas melewati **masa tenggang** (lihat *Isolir*).

> Kedua langkah dijalankan lewat **antrean (queue)** — server produksi wajib menjalankan worker antrean (lihat `docs/deploy.md`). Tanpa worker, invoice dan isolir tidak diproses.

**Pengingat WhatsApp** dikirim pukul 09:00 sebelum jatuh tempo (bawaan **H-3, H-1 dan hari H**, diatur lewat setting `invoice_reminder_days`). Pengingat hanya dikirim bila template *invoice_reminder* aktif, dan sekali per hari pengingat per invoice.

## Status Invoice

| Status | Arti |
|---|---|
| **Belum lunas** (`unpaid`) | Tagihan berjalan; masuk Piutang & dasar isolir. |
| **Lunas** (`paid`) | Sudah dibayar (manual, payment gateway, atau mutasi bank otomatis). |
| **Dihapusbukukan** (`written_off`) | Piutang macet yang dihapus buku; keluar dari piutang, portal, pengingat & dasar isolir. |
| **Digabung** (`merged`) | Hanya bila fitur opsional *Gabung invoice* aktif: tunggakan yang nominalnya sudah dipindah ke invoice berikutnya (lihat *Fitur Opsional*). |

Invoice lunas tidak bisa diubah. Nomor `INV-INST…` = invoice biaya instalasi, `INV-BOOST…` = pembelian booster/add-on.

## Mencatat Pembayaran

- **Manual** (tunai/transfer): buka invoice → **Bayar**, pilih rekening Kas & Bank penerima. Jurnal penerimaan dibuat otomatis.
- **Massal**: centang beberapa invoice → **Bayar**.
- **Payment gateway**: lunas otomatis lewat webhook.
- **Mutasi bank (Moota)**: transfer masuk dicocokkan otomatis ke invoice (nomor invoice di berita transfer, atau nominal yang unik). Yang ragu menunggu dicocokkan manual di `Keuangan › Mutasi Bank` — sistem tidak pernah menebak.

Pelanggan **terisolir** otomatis dibuka kembali saat invoice dilunasi **dan tidak ada tunggakan langganan lain yang lewat jatuh tempo** (grup paket dipulihkan & sesi diputus agar IP normal). Pelanggan yang sudah dicabut/batal tidak dihidupkan lagi oleh pelunasan; pembelian booster tidak mengubah status langganan.

## Isolir

> `Pengaturan & Keamanan › Pengaturan Isolir`

- Pelanggan terisolir dipindah ke **grup RADIUS ISOLIR** dan mendapat **IP isolir** (mode *rentang*: satu IP per pelanggan dari rentang yang Anda atur; mode *pool*: IP dari pool MikroTik). Halaman isolir menampilkan pemberitahuan tagihan.
- **Isolir otomatis** (sakelar aktif/nonaktif): menahan *semua* isolir otomatis — tunggakan langganan, prabayar renewal yang masa aktifnya habis, dan batas bayar instalasi — termasuk job isolir yang sudah antre. Isolir manual tetap bisa. Kartu ini menampilkan jumlah & daftar pelanggan yang memenuhi syarat isolir saat ini, sehingga bisa diperiksa sebelum diaktifkan. Mengubahnya tercatat di Log Aktivitas. Instalasi baru: aktif. **Update dari versi lama yang sudah berisi pelanggan: dimulai nonaktif** (versi sebelum v1.5.104 tidak pernah mengisolir penunggak karena bug, sehingga update akan mengisolir semua penunggak sekaligus).
- Saat job isolir benar-benar dijalankan, tunggakan dicek ulang: pelanggan yang sudah membayar selagi job antre tidak diisolir.
- **Masa tenggang**: berapa hari setelah jatuh tempo pelanggan yang belum bayar diisolir.
- **Skrip MikroTik** dibuat otomatis dari data sistem (address list, redirect ke halaman isolir).
- **Pengajuan dismantle otomatis** (bawaan *mati*): pelanggan terisolir lebih dari N hari (bawaan 60) diubah menjadi *menunggu dismantle* — tagihan berhenti dan tiket penarikan perangkat dibuat.

## Biaya Instalasi

> `Pengaturan & Keamanan › Pengaturan Instalasi`

Setiap aktivasi dengan biaya instalasi menerbitkan **invoice instalasi**. Dibayar di lokasi (tunai/transfer) → langsung lunas. Belum dibayar → internet tetap aktif sampai **batas bayar**, lalu diisolir otomatis. Aktivasi juga membuat **Berita Acara (BA) Instalasi** bernomor yang ditandatangani pelanggan di HP teknisi atau lewat tautan WhatsApp.

## Piutang

> `Tagihan & Status › Piutang`

- **Umur piutang** per tanggal (belum jatuh tempo, 1–30, 31–60, 61–90, > 90 hari) dan **per pelanggan**, diurutkan dari yang paling lama menunggak.
- **Akan diisolir pada run billing berikutnya**: daftar pelanggan yang akan terisolir pukul 00:01.
- Pembelian booster yang belum dibayar tidak dihitung (itu checkout yang ditinggalkan, bukan tagihan).

### Hapus buku (write-off)

Administrator/admin dapat menghapusbukukan invoice macet (wajib alasan). Karena pendapatan baru diakui saat dibayar, write-off hanya membalik jurnal penagihan (Debit Pendapatan Ditangguhkan 2102 / Kredit Piutang 1104) — **laba rugi tidak berubah**. Bila pelanggan ternyata membayar, write-off dibatalkan otomatis lalu pembayaran dicatat seperti biasa.

## Fitur Opsional

> **Lokasi Menu:** `Pengaturan & Keamanan › Fitur Opsional` (administrator). Semua **nonaktif bawaan** — update aplikasi tidak mengubah tagihan atau login pelanggan sampai diaktifkan. Setiap aktif/nonaktif tercatat di Log Aktivitas.

| Fitur | Saat aktif | Catatan |
|---|---|---|
| **Denda keterlambatan** | Billing harian (00:01) menambah denda **sekali** per invoice langganan yang belum dibayar *N* hari setelah jatuh tempo: nominal tetap atau persen (maks. 50%) dari tagihan invoice itu sendiri (tunggakan yang digabung tidak ikut dihitung, agar tidak terkena denda ganda). | Hanya invoice yang jatuh temponya **sejak fitur diaktifkan** (tunggakan lama tidak didenda). PPN tidak dikenakan pada denda. Link bayar lama dibuat ulang dengan nominal baru. Rincian *Denda keterlambatan* tampil di invoice. |
| **Gabung invoice** | Saat invoice langganan baru terbit, tunggakan langganan lama yang belum dibayar dipindah ke invoice baru (*Tunggakan sebelumnya*); invoice lama berstatus **Digabung**. | Jatuh tempo invoice gabungan = yang **paling awal**, jadi waktu isolir tidak mundur. Lunas → semua tunggakan ikut lunas. Invoice lama yang dibayar terpisah (link lama) otomatis dikeluarkan dari gabungan. Membatalkan pembayaran / menghapus invoice gabungan mengembalikan tunggakan. Invoice berstatus Digabung tidak bisa diubah langsung; portal pelanggan diarahkan ke invoice gabungannya. Instalasi & booster tidak digabung. |
| **Stop tagihan isolir** | Invoice periode tertentu tidak diterbitkan bila pelanggan **terisolir sejak sebelum periode itu dimulai**; jadwal tetap maju. | Pelanggan yang diisolir di tengah periode tetap ditagih untuk pemakaiannya. Prabayar *renewal* tidak terpengaruh. Tercatat di Log Aktivitas (`billing_skipped_suspended`). |
| **Kunci sesi** | Setelah admin **Kick** / **Force close** di Pengguna Online (web & aplikasi), login PPPoE pelanggan ditolak selama *N* menit (1–1440). | Lihat `docs/network.md` › Kunci sesi. |
| **Persetujuan kas** | Ubah/hapus transaksi Kas & Bank **diajukan** dengan alasan dan baru berlaku setelah **administrator lain** menyetujui. | Butuh minimal 2 Administrator aktif. Lihat `docs/accounting.md` › Persetujuan kas. |

**Aplikasi mobile (API):** daftar tagihan pelanggan tidak menampilkan invoice berstatus Digabung (sudah terwakili di invoice penampungnya); membayar invoice Digabung dijawab 422 dengan `merged_into`. API admin menolak *tandai lunas* invoice Digabung (lunas massal melewatinya). Detail invoice di kedua API memuat `status_label`, `late_fee`, `carried_over_amount` dan `merged_into`.

Cek dulu dampaknya dengan `php artisan app:process-billing --dry-run` (menampilkan invoice yang akan didenda tanpa mengubah data).

## PPN

PPN dikenakan per pelanggan (centang *Kenakan PPN* di data pelanggan) atau global, diatur di `Keuangan › Pusat Pajak PPN`. Nomor & format invoice serta NPWP diatur di **Invoice & Portal**.

## Portal Pelanggan

Pelanggan melihat tagihan, membayar, membeli booster dan melapor gangguan di portal. Login portal memakai **kode OTP WhatsApp** (bila diaktifkan di Invoice & Portal): 6 digit, berlaku 5 menit, maksimal 5 kali salah, kirim ulang paling cepat 60 detik. Uji pengiriman OTP lewat gateway produksi sebelum mengaktifkannya. Aplikasi pelanggan (Android) mendukung OTP mulai versi 09/12/2026: setelah ID Pelanggan + No. HP, aplikasi meminta kode dari WhatsApp (ada tombol *Kirim ulang kode* dan *Ubah ID / No. HP*). Pastikan pelanggan sudah memakai versi aplikasi ini sebelum OTP diaktifkan, karena versi lama tidak bisa login saat OTP aktif.
