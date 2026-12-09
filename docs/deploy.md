# Checklist Deploy & Operasional Server

Untuk Admin IT. Jalankan berurutan setiap kali memasang versi baru di server produksi.

## 1. Sebelum Deploy

- [ ] **Backup database** dan simpan salinannya di luar server: **Google Drive** (`BACKUP_REMOTE_DISK=google`, langkah di `docs/settings.md` › *Backup ke Google Drive*) atau disk lain (`BACKUP_REMOTE_DISK` / `BACKUP_REMOTE_PATH`).
- [ ] Catat versi yang sedang berjalan (pojok kanan bawah aplikasi, mis. `v1.5.164`).
- [ ] **Update dari versi lama (mis. v1.5.65)** — baca dulu bagian *Update dari Versi Lama* di bawah.

## 2. Pasang Versi Baru

```bash
git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
npm ci && npm run build
php artisan optimize:clear && php artisan optimize
```

- [ ] **Jangan mengganti `APP_KEY`** — semua kredensial (OLT, GenieACS, gateway, SNMP) tersimpan terenkripsi dengan kunci ini.
- [ ] `.env`: `APP_LOCALE=id`, `APP_ENV=production`, `APP_DEBUG=false`, `TRUSTED_PROXIES` (bila di belakang proxy/Cloudflare), `WA_GATEWAY_URL` & `WA_GATEWAY_KEY`.
- [ ] Paket SNMP untuk OLT: `sudo apt install -y php8.3-snmp snmp`.

## 3. Proses Latar Belakang (wajib)

| Proses | Cara | Kegunaan |
|---|---|---|
| **Jadwal** | cron tiap menit: `* * * * * cd /path/app && php artisan schedule:run >> /dev/null 2>&1` | Billing 00:01, pengingat 09:00, backup 02:30, SLA tiket, masa tenggang aktivasi, sinkron pemakaian, NOC, **impor pelanggan besar** (antrean `imports`), **Alpa otomatis** absensi 23:55, **kirim ulang WhatsApp gagal** tiap 10 menit. |
| **Worker antrean** | supervisor: `php artisan queue:work --sleep=3 --tries=3 --max-time=3600` | Pembuatan invoice & isolir dari billing harian, pesan WhatsApp (tagihan, tiket ke grup), pindai OLT, catatan Pekerjaan di OLT. |

> **Sebelum menyalakan worker pertama kali** (keputusan 02/12: hapus job lama, lalu jalankan):
> 1. `php artisan queue:prune-stale` — laporan job yang lebih tua dari 24 jam per jenis (pesan WhatsApp, tiket ke grup, pindai OLT). Ubah batas dengan `--hours=48`.
> 2. `php artisan queue:prune-stale --apply` — hapus job basi itu saja; job yang baru dibuat (< 24 jam) tetap diproses. Jangan pakai `queue:clear` (menghapus semuanya).
> 3. Pasang worker dengan supervisor, lalu cek `sudo supervisorctl status` = `RUNNING`.

Contoh `/etc/supervisor/conf.d/radius-worker.conf` (ganti `/path/app` dan user web server):

```ini
[program:radius-worker]
command=php /path/app/artisan queue:work --queue=default --sleep=3 --tries=3 --max-time=3600
directory=/path/app
user=www-data
numprocs=1
autostart=true
autorestart=true
stopwaitsecs=3600
redirect_stderr=true
stdout_logfile=/path/app/storage/logs/worker.log
```

Antrean `imports` (impor pelanggan besar) sengaja tidak diambil worker ini: sudah dijalankan jadwal dengan `--tries=1` agar impor tidak terulang. Lalu `sudo supervisorctl reread && sudo supervisorctl update`. Setiap deploy: `php artisan queue:restart` agar worker memuat kode baru.

## 4. Setelah Deploy

- [ ] `php artisan app:process-billing --dry-run` — pastikan daftar yang akan ditagih/diisolir masuk akal **sebelum** billing harian berikutnya.
- [ ] Buka Dashboard, Pelanggan, Invoice, Data OLT & GenieACS — tidak ada error.
- [ ] **Catatan Rilis** menampilkan versi baru.

## 5. Sekali Saja (bila belum)

- [ ] **Pemulihan bug form edit lama**: `php artisan customers:recover-edit-bug` (laporan), periksa, lalu `--apply` — lihat `docs/troubleshooting.md`.
- [ ] **OTP portal**: uji kirim kode lewat gateway produksi sebelum mengaktifkannya (`Invoice & Portal`).
- [ ] **OLT HSGQ**: isi *Akses web OLT* di Ubah OLT agar allow/reboot/ubah ONU tersedia; ganti community SNMP bawaan dan batasi SNMP ke IP server billing.
- [ ] **GenieACS**: pasang login NBI lewat nginx + batasi IP (contoh di `docs/network.md`), lalu isi di `Integrasi › Server GenieACS` dan klik **Tes**.
- [ ] **Bot NOC**: pemantauan otomatis berjalan tiap **15 menit** setelah migrasi v1.18.0 (kecuali interval pernah diatur). Cek `Integrasi › Bot NOC` = 15 menit dan isi Telegram/WhatsApp NOC agar peringatan terkirim.
- [ ] **Fitur Opsional** (denda keterlambatan, gabung invoice, stop tagihan isolir, kunci sesi): semua **nonaktif** setelah update; aktifkan seperlunya di `Pengaturan & Keamanan › Fitur Opsional` (lihat `docs/billing.md`). Kunci sesi butuh scheduler (`schedule:run` tiap menit) yang memang sudah wajib.
- [ ] **Data perusahaan**: NPWP & catatan kaki invoice di `Invoice & Portal`.
- [ ] **Penautan ONU**: NOC Center › Sinkron ONU, lalu periksa *Penautan ONU* (usulan) agar pelanggan lama tertaut ke OLT.
- [ ] **Kepegawaian (v1.10.0)**: buat akun role *HR*, isi `Pengaturan HR` (jadwal, lokasi kantor, hari libur, tarif BPJS, akun jurnal) lalu `Data Karyawan`. Sebelum data karyawan diisi, Alpa otomatis tidak menandai siapa pun. Data HR ikut modul backup *Kepegawaian & Penggajian*; foto absen & lampiran cuti tersimpan di `storage/app/private` (tidak ikut backup aplikasi) — ikutkan dalam backup server.
- [ ] **Sebelum & sesudah deploy**: `php artisan finance:health-check --json > hc-sebelum.json` (sebelum `git pull`), lalu ulangi sesudah migrasi/perbaikan dan bandingkan — laba bersih & aset harus sama, jurnal tidak seimbang harus 0.
- [ ] **Moota**: isi *Webhook secret* Moota di `Integrasi › Payment Gateway` (sama dengan secret di dashboard Moota). Tanpa ini webhook ditolak (`Gateway not configured`) sehingga pembayaran transfer & payout gateway tidak tercocokkan otomatis. Cek: `curl -X POST https://<domain>/webhooks/moota -d "{}"` harus menjawab *Invalid signature*, bukan *Gateway not configured*.
- [ ] **nginx**: sembunyikan versi server (`server_tokens off;` di blok `http` `/etc/nginx/nginx.conf`, lalu `nginx -t && systemctl reload nginx`). Header keamanan (HSTS, X-Frame-Options, nosniff, Referrer-Policy) sudah dikirim aplikasi sejak v1.14.1.
- [ ] **Payment gateway (v1.13.0)**: buka `Keuangan › Payment Gateway`, isi tarif biaya per metode (Midtrans/Duitku; Xendit memakai biaya asli), petakan `bank_id` Moota ke rekening, lalu **Sesuaikan saldo** tiap gateway ke saldo asli di dashboard. Jalankan juga `php artisan finance:fix-transfer-journals` (laporan) lalu `--apply` untuk transfer lama yang tercatat sebagai pendapatan/beban.
- [ ] **Jalur kabel (opsional)**: isi server OSRM di `Peta Pelanggan › Pengaturan jalur` bila ingin tombol *Ikuti jalan*; tanpa itu jalur digambar manual.

## Update dari Versi Lama (mis. v1.5.65 → versi terbaru)

Versi lama tidak pernah mengisolir pelanggan yang menunggak (bug), webhook pembayaran belum diverifikasi, dan belum ada pengingat WhatsApp. Data transaksi lama **tidak** diubah, tetapi perilaku billing, isolir, pembayaran & WhatsApp berubah begitu versi baru berjalan. Pakai SSH (bukan menu Pembaruan Sistem versi lama, yang tidak menjalankan `npm run build`), pada pagi/siang hari kerja.

**Sebelum** — backup database, `.env` dan `storage/app`; catat commit lama (`git log -1 --oneline`); cek `php -m | grep -i snmp`, `which mysqldump ping`, `node -v`, `upload_max_filesize` ≥ 10M; jalankan query pengecekan:

```sql
SELECT status, COUNT(*) FROM invoices GROUP BY status;            -- hanya unpaid / paid / overdue
SHOW TABLES LIKE 'bank_mutations';                                  -- harus kosong
SELECT code FROM chart_of_accounts WHERE code IN ('1104','1105','1106','1202','2101','2102','4199','5105','5106');  -- 9 baris
SELECT COUNT(*), FROM_UNIXTIME(MIN(created_at)) FROM jobs;          -- job lama yang menumpuk
```

**Pasang** — `php artisan down --retry=60` → langkah 2 di atas (pull, composer, `migrate --force` = 28 migrasi, `npm ci && npm run build`, `.env`, `optimize`, `storage:link`, reload PHP-FPM) → `php artisan up`.

Migrasi yang mengisi/mengubah data lama: template invoice bawaan yang belum diubah diganti template baru; tiket selesai, pelanggan dicabut/terisolir diberi tanggalnya dari riwayat; kredensial OLT dienkripsi (`APP_KEY`); kolom telnet OLT dihapus; **isolir otomatis = nonaktif** (server sudah berisi pelanggan); template WA "Gangguan Teratasi"; akun COA **1290 Akumulasi Penyusutan**.

**Hari itu juga (sebelum 00:01 & 09:00):**

1. Cek halaman utama tanpa error, versi tampil benar, `storage/logs/laravel.log` bersih.
2. *Pengaturan Isolir › Isolir otomatis* = **Nonaktif**; `php artisan app:process-billing --dry-run`.
3. *Integrasi*: kredensial webhook Moota (Webhook Secret Token / api_token), Midtrans, Xendit, Duitku terisi; **satu pembayaran percobaan**. Transfer Moota yang tidak jelas kini menunggu di *Keuangan › Mutasi Bank*.
4. Pengingat tagihan WA H-3 / H-1 / hari H mulai 09:00 — periksa *Template Pesan › Pengingat Tagihan*.
5. Antrean: buang job basi (`php artisan queue:prune-stale`, lalu `--apply`) **sebelum** worker berjalan; bila `QUEUE_CONNECTION` = `database`/`redis`, worker (supervisor, bagian 3) wajib hidup.
6. Uji login satu staf per role; aktifkan 2FA di akun Administrator.

**Minggu pertama (bertahap):** aktifkan isolir otomatis setelah daftar penunggak dibereskan (+ mode isolir & skrip MikroTik, masa tenggang); sesuaikan *Hak Akses per Role*; OLT HSGQ (akses web), Sinkron ONU + *Penautan ONU*; Bot NOC (OLT/ONU/router); GenieACS NBI; rekonsiliasi bank; penyusutan (akun akumulasi ke 1290, lalu aktifkan); opsional: dismantle otomatis, BA instalasi, masa simpan log, backup luar server, OSRM peta; NPWP; `customers:recover-edit-bug`. Wajibkan 2FA per role **setelah** semua staf memakai aplikasi Admin-Portal versi 09/12/2026 atau lebih baru (versi itu sudah mendukung kode 2FA).

**Yang dirasakan pengguna:** tampilan baru & menu mengikuti hak akses role; Arus Kas periode lama tampil berbeda (perbaikan hitung ganda & klasifikasi, jurnal tidak berubah); Rekening Koran memberi peringatan selisih saldo tersimpan; pelanggan menerima pengingat tagihan, dan setelah isolir otomatis aktif benar-benar terisolir lewat RADIUS.

**Kembali ke versi lama** hanya dengan memulihkan backup database (migrasi mengenkripsi kredensial OLT & menghapus kolom telnet): `php artisan down` → `git checkout <commit lama>` → composer & `npm run build` → `mysql … < backup.sql` → `optimize` → `php artisan up`. Transaksi setelah update ikut hilang — catat dulu.

## Bila Ada Masalah

- Halaman error 500: `storage/logs/laravel.log` atau `Pengaturan & Keamanan › Sistem & Log`.
- Kembali ke versi sebelumnya: `git checkout <versi-lama>` lalu ulangi langkah 2 (migrasi baru tidak di-rollback otomatis — pulihkan dari backup bila perlu).

## Penomoran Versi & Catatan Rilis

Versi berbentuk **MAYOR.MINOR.PATCH** (mis. `1.9.0`) dan naik otomatis di setiap commit (hook git, pasang dengan `php artisan app:install-hooks` di mesin developer) sesuai jenis commit:

| Pesan commit | Naik | Contoh |
|---|---|---|
| `feat: …` (fitur baru) | MINOR | 1.8.0 → 1.9.0 |
| `fix:`, `docs:`, `style:`, `refactor:`, `test:`, lainnya | PATCH | 1.9.0 → 1.9.1 |
| `feat!: …` / `BREAKING CHANGE:` di isi pesan | MAYOR | 1.9.1 → 2.0.0 |
| tag `#major` / `#minor` / `#patch` di judul commit | sesuai tag | — |

Sebelum v1.5.186 semua commit hanya menaikkan PATCH. **Catatan Rilis** disusun otomatis dari riwayat commit (`CHANGELOG.md`) dan disinkronkan ke halaman saat dibuka; tidak perlu diisi manual.

### Pembaruan dari web & CSS (mulai v1.23.3)

Menu **Pembaruan Sistem** tidak menjalankan `npm run build`. Selain perubahan dependensi/aset, menu itu kini juga menolak update yang menambah **kelas Tailwind baru** di tampilan Blade yang belum ada di CSS server (`public/build`), dan menyebutkan beberapa kelasnya. Tanpa pemeriksaan ini, warna dan tata letak baru tidak muncul (contoh: titik warna role Finance di Kelola Staf). Jalankan `./update.sh` lewat SSH untuk update semacam itu.

