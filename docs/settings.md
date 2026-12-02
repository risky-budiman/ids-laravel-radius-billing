# Pengaturan

> **Lokasi Menu:** `Pengaturan & Keamanan` (khusus administrator)

| Menu | Isi |
|---|---|
| **Kelola Staf** | Akun staf, role, penanda "juga sales", nonaktifkan & reset sesi (lihat `docs/users.md`). |
| **Hak Akses per Role** | Tabel fitur × role (Penuh / Lihat / Sebagian) yang **bisa diubah**: per fitur atau per aksi, dengan tombol kembali ke bawaan (lihat `docs/users.md`). |
| **Pengaturan Aplikasi** | Identitas perusahaan (nama, alamat, kontak, logo — tampil di invoice, laporan, BA, halaman login & WhatsApp), **modul tambahan** (menu & perhitungan modul hanya muncul bila diaktifkan), **notifikasi tiket ke grup WhatsApp** (ID grup per jenis tiket). |
| **Invoice & Portal** | Format & nomor invoice, NPWP, catatan kaki invoice, **portal pelanggan** dan **login OTP portal**. |
| **Pengaturan Isolir** | Isolir lewat RADIUS (grup & IP isolir, mode rentang/pool), masa tenggang, dismantle otomatis, skrip MikroTik, daftar pelanggan terisolir (lihat `docs/billing.md`). |
| **Fitur Opsional** | Denda keterlambatan, gabung invoice, stop tagihan isolir, kunci sesi & persetujuan kas — semua nonaktif bawaan (lihat `docs/billing.md` › Fitur Opsional). |
| **Pengaturan Instalasi** | Berita Acara instalasi & invoice biaya instalasi (batas bayar sebelum isolir). |
| **Data Master** | Wilayah, STO, STB, ODC, ODP (dipakai kode pelanggan & lokasi). |
| **Integrasi** | Payment Gateway, WhatsApp Gateway, Server GenieACS (dengan login NBI), Bot NOC (peringatan OLT/ONU). |
| **Template / Broadcast / Riwayat Pesan** | Template WhatsApp (tagihan, pengingat, isolir, OTP, …), kirim broadcast, riwayat pengiriman (pesan gagal menampilkan jadwal kirim ulang otomatis; lihat di bawah). |
| **Log Aktivitas** | Siapa mengubah apa & kapan (nilai lama → baru; data rahasia disamarkan). **Masa simpan log** di halaman yang sama (lihat di bawah). |
| **Sistem & Log** | Log server dan pembaruan sistem. |
| **Catatan Rilis** | Perubahan per versi, disusun otomatis dari riwayat rilis (`CHANGELOG.md`); tidak ada isian manual. Administrator hanya bisa menghapus entri yatim yang tidak ada di riwayat rilis (mis. sisa penomoran lama). |
| **Backup & Restore** | Backup database harian (02:30) dan unduh/pulihkan. Simpan salinan di luar server. |

## Pajak & Tutup Buku

- **PPN**: `Keuangan › Pusat Pajak PPN` — tarif & mode (per pelanggan atau global).
- **Tutup Buku**: `Keuangan › Laporan Keuangan › Tutup Buku` — transaksi sebelum tanggal tutup buku tidak bisa ditambah, diubah atau dihapus.

## Kirim Ulang Otomatis WhatsApp

Pesan WhatsApp yang gagal (gateway mati, semua gateway menolak, belum ada gateway aktif) **dikirim ulang otomatis** 10 menit, 30 menit, lalu tiap 2 jam setelah gagal, maksimal **3 kali** per pesan, dan hanya untuk pesan yang umurnya **di bawah 6 jam** (pesan yang lebih tua bisa sudah tidak relevan). Ketiganya diatur di `Integrasi › WhatsApp › Proteksi Anti-Ban` (centang *Kirim ulang otomatis pesan yang gagal*). Kode OTP portal tidak pernah dikirim ulang (kodenya kedaluwarsa 5 menit dan riwayat hanya menyimpan versi tersamar).

Di **Riwayat Pesan**, pesan gagal menampilkan *Kirim ulang otomatis HH:MM* atau *Gagal N× · tidak dicoba lagi*; tombol kirim ulang manual tetap ada. Dijalankan scheduler tiap 10 menit (`php artisan whatsapp:retry-failed`, maks. 30 pesan per putaran dengan jeda anti-ban).

## Backup ke Google Drive

Backup database harian (02:30) disimpan di server dan, bila diatur, disalin ke **Google Drive** (keputusan 02/12). Salinan di Drive dirotasi dengan aturan yang sama seperti di server (`BACKUP_KEEP_DAILY` harian terbaru + file pertama tiap bulan selama `BACKUP_KEEP_MONTHLY` bulan). Aplikasi hanya bisa melihat file & folder yang dibuatnya sendiri (izin `drive.file`), tidak isi Drive lainnya.

**Sekali pasang (administrator, lewat SSH):**
1. [Google Cloud Console](https://console.cloud.google.com/) → buat project → *APIs & Services › Library* → aktifkan **Google Drive API**.
2. *OAuth consent screen*: tipe **External**, isi nama aplikasi, tambahkan akun Google pemilik Drive di **Test users**, lalu **Publish app** (status *In production*). Selama masih *Testing*, izin kedaluwarsa setelah 7 hari dan backup berhenti tersalin.
3. *Credentials › Create credentials › OAuth client ID* → tipe **Desktop app**. Isi `.env`: `BACKUP_GDRIVE_CLIENT_ID=…` dan `BACKUP_GDRIVE_CLIENT_SECRET=…`, lalu `php artisan config:cache`.
4. `php artisan backup:google-drive` → buka tautan yang muncul, masuk dengan akun pemilik Drive, setujui (abaikan peringatan *Google hasn't verified this app* → *Continue*).
5. Browser dialihkan ke `http://localhost/?code=…` (halaman gagal dimuat, itu normal). Salin URL lengkapnya, lalu `php artisan backup:google-drive "<URL>"`.
6. Tambahkan dua baris yang ditampilkan ke `.env` (`BACKUP_REMOTE_DISK=google` dan `BACKUP_GDRIVE_REFRESH_TOKEN=…`), `php artisan config:cache`.
7. Uji: `php artisan backup:google-drive --test`, lalu `php artisan app:backup-database`. Folder **radius-billing - db** muncul di Drive berisi file `.sql.gz`.

Bila salinan gagal (izin dicabut, kata sandi Google diganti), halaman **Backup & Restore** menampilkan *Backup terakhir GAGAL* dengan pesannya; ulangi langkah 4–6. Untuk memakai folder tertentu, isi `BACKUP_GDRIVE_FOLDER_ID` dengan ID folder yang dibuat aplikasi ini.

## Masa Simpan Log

> `Pengaturan & Keamanan › Log Aktivitas › Masa simpan log` (administrator)

Bawaan **semua log disimpan selamanya**. Bila tabel log sudah terlalu besar, atur masa simpan; log yang melewati batas dihapus otomatis setiap hari pukul **03:45** (`logs:prune`, setelah backup harian), sedikit demi sedikit agar tabel tidak terkunci.

| Log | Pilihan | Batas minimum |
|---|---|---|
| Log aktivitas **keuangan** — invoice, pembayaran, jurnal, kas & bank, COA, pajak, gateway, komisi, pengaturan | selamanya / 5 / 7 / 10 tahun | tidak bisa kurang dari **5 tahun** |
| Log aktivitas **keamanan** — login/logout, akun & role staf, hak akses, backup, ekspor/impor data | mengikuti log operasional | minimal **1 tahun** |
| Log aktivitas **operasional** lainnya | selamanya / 90 / 180 / 365 / 730 hari | — |
| Log WhatsApp, log login PPPoE (RADIUS, menu Log Autentikasi), notifikasi staf yang **sudah dibaca** | selamanya / 30–365 hari | notifikasi yang belum dibaca tidak dihapus |

**Pratinjau** menghitung berapa baris yang akan dihapus tanpa menyimpan. Penghapusan tidak bisa dibatalkan (backup harian tetap menyimpan salinannya); setiap perubahan setelan dan setiap penghapusan tercatat di Log Aktivitas (`logs_retention_updated`, `logs_pruned`). Cek manual: `php artisan logs:prune --dry-run`.

---
*Keamanan: kredensial (gateway, OLT, GenieACS, SNMP) disimpan terenkripsi dan tidak pernah ditampilkan lagi setelah disimpan. Jangan mengganti `APP_KEY` di server — kredensial terenkripsi tidak akan terbaca.*
