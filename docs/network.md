# Integrasi Jaringan & Radius

> **Lokasi Menu:** `Network`

Bagian ini menjelaskan bagaimana sistem Radius Billing berkomunikasi dengan infrastruktur jaringan (Server Radius, MikroTik, dan OLT).

## Konsep Radius Server

Sistem ini bertindak sebagai database pusat untuk Server Radius (FreeRadius).
- Saat pelanggan mencoba terkoneksi, router akan bertanya ke database apakah pelanggan tersebut aktif.
- Jika invoice lunas (Status: Active), maka akses diizinkan.
- Jika invoice menunggak (Status: Isolated), maka akses diblokir atau diarahkan ke halaman isolir.

## Konfigurasi NAS (MikroTik)

Anda dapat menambahkan router di menu **Network > NAS**.
- **Shortname**: Nama pengenal router (contoh: "Core-Olt-01").
- **IP Address**: IP router yang dapat dijangkau oleh server radius.
- **Secret Key**: Kode rahasia yang harus sama antara sistem dan konfigurasi Radius di MikroTik.

## Integrasi OLT (Optical Line Terminal)

Sistem mendukung integrasi ke OLT ZTE (C300, C320, C600) dan HSGQ. Akses ke OLT **hanya lewat SNMP** (telnet tidak dipakai sama sekali):

- **Monitoring Real-Time**: Status perangkat (Uptime, CPU, Temperatur).
- **Auto-Discovery Port PON**: Deteksi otomatis seluruh port PON dan status aktif/kosong tanpa input manual.
- **Data Pelanggan (ONU)**: Menampilkan Serial Number, Nama, Status Online/Offline, dan Daya Optik (Rx Power dalam satuan dBm) secara langsung via SNMP walk.
- **Auto-Scan Modem Baru (Discovery)**: Memindai modem/ONU baru yang belum terkonfigurasi.

### OLT ZTE (C300 / C320)

Data ONU dibaca dari tabel SNMP ZTE `zxAnGponOnuCfgTable` (berindeks *ifIndex.onuId*, mis. `gpon-olt_1/1/1` = 268501248). Tabel SN seluruh OLT dibaca sekali (cepat). Kolom lain dibaca **per port**, hanya sub-tabel `<OID>.<ifIndex>` port itu. Di C320 asli dengan 789 ONU, satu port berisi 118 ONU terbaca ±6 detik; dulu ±30–50 detik karena tiap port membaca seluruh OLT.

ONU yang dinamai `KODE Nama` (mis. `3G0113TU Rubinab`) dicocokkan ke pelanggan lewat kata pertamanya: kode pelanggan atau username tanpa @domain.

| Data | Sumber SNMP | Keterangan |
|---|---|---|
| SN | `.3902.1012.3.28.1.1.5` | 8 byte (vendor + 4 byte heksa), mis. `ZTEGC0A10001` |
| Nama / deskripsi / tipe | `.28.1.1.2` / `.28.1.1.3` / `.28.1.1.1` | Nama ONU dipakai untuk mencocokkan pelanggan (username) |
| Status | `.28.2.1.4` | Kode beda per firmware, dideteksi otomatis dari data (kode terbanyak pada ONU yang punya Rx = working). C320 V2.x: 3 working, 1 LOS, 4 dying gasp, 6 offline. Firmware lama: 4 working, 2 LOS, 5 dying gasp, 7 offline |
| Rx ONU | `.50.12.1.1.10` | dBm = nilai × 0,002 − 30 (4316 → −21,37 dBm); 65535 = tidak terbaca |
| Jarak | `.11.4.1.2` | meter |
| ONU belum terdaftar | `.13.3.1.2` | SN yang sudah terdaftar di OLT tidak pernah ikut |
| Reboot ONU | SET `.50.11.3.1.1.<ifIndex>.<onuId>` = 1 | butuh *write community*; SN di posisi itu dicocokkan dulu |

#### Profil & konfigurasi ZTE

> **Lokasi:** `Data OLT › Kelola (OLT ZTE) › Profil & konfigurasi`

Halaman ini membaca langsung dari OLT lewat SNMP (disimpan 10 menit; **Baca ulang dari OLT** memperbarui):

| Tab | Isi |
|---|---|
| T-CONT | nama profil, tipe DBA (1–5), bandwidth fixed / assured / maksimum |
| Traffic (GEM) | nama profil, CIR & PIR |
| Tipe ONU | nama tipe (`ALL`, `ZTE-F401`, …) dan keterangan port |
| VLAN | VLAN ID & nama |
| Profil VLAN | nama profil, VLAN, prioritas |

Di halaman port, panel **Detail** ONU ZTE menampilkan **Konfigurasi ONU**: T-CONT (+ profil), GEM port (T-CONT, gemport, traffic naik/turun), WAN & VLAN per port. **Baca IP ONU** membaca IP, mask, gateway & MAC yang dipakai ONU (±15 detik, karena OLT menanyakannya langsung ke ONU).

#### Menulis konfigurasi ZTE (bertahap)

Form untuk daftar ONU, profil, tipe ONU, T-CONT, GEM port, VLAN dan WAN PPPoE dibangun bertahap. Setiap langkah diuji dulu di **ONU uji**. Dasar penulisannya sudah aktif (v1.5.186) dengan pengaman berlapis:

| Pengaman | Keterangan |
|---|---|
| Saklar utama | `ZTE_WRITE_ENABLED` di `.env`; bawaan `false` = tidak ada tulis sama sekali |
| Mode uji | `ZTE_WRITE_TEST_ONLY=true` (bawaan). Tulis per ONU hanya ke posisi di `ZTE_WRITE_TEST_ONUS` (format `<id OLT>:<posisi>`, mis. `6:1/1/7:99`). Profil global hanya untuk nama berawalan `UJI-` |
| Cek SN | Sebelum tulis ke ONU, SN di posisi itu harus sama dengan SN yang dimaksud |
| Satu SET | Semua nilai satu langkah dikirim dalam satu permintaan SNMP: diterapkan semua atau tidak sama sekali |
| Baca ulang | Setiap nilai dibaca ulang. Bila tidak cocok, nilai lama dikembalikan |
| Log | `zte_write` / `zte_write_failed` di Log Aktivitas, berisi OID, nilai lama & baru |

**Profil dari aplikasi** (administrator, halaman *Profil & konfigurasi*):

| Profil | Tambah | Ubah | Hapus | Catatan |
|---|---|---|---|---|
| T-CONT | ✔ nama, tipe DBA 1–5, fixed/assured/maks. | ✔ tipe & bandwidth | ✔ | nomor kosong terkecil dipakai; nama tidak bisa diganti |
| Traffic (GEM) | — | ✔ CIR/PIR | ✔ | firmware C320 V2.1 memotong nama profil traffic yang ditulis lewat SNMP jadi 2 huruf, jadi profil baru dibuat lewat CLI |
| Profil VLAN | ✔ nama, VLAN, prioritas | ✔ | ✔ | |

Profil yang masih dipakai T-CONT/GEM ONU tidak bisa dihapus. Isian dicek dulu sebelum dikirim, misalnya tipe 3 butuh assured dan maksimum yang lebih besar dari assured. Di mode uji hanya profil berawalan `UJI-` yang bisa ditulis; profil lain tampil "hanya baca".

**T-CONT & GEM per ONU** (administrator; panel *Detail* ONU di halaman port → *Konfigurasi ONU*):

- ubah profil T-CONT; ubah traffic GEM naik/turun;
- **Tambah layanan**: T-CONT baru + GEM di atasnya (nomor kosong terkecil; alloc-id & gemport diisi OLT). Bila GEM gagal, T-CONT yang baru dibuat dihapus lagi;
- **Hapus** GEM (T-CONT-nya ikut dihapus bila tidak dipakai GEM lain). Layanan di GEM itu terputus.

Setiap aksi didahului cek SN di posisi itu. Diuji di ONU uji 1/1/7:99: ubah profil T-CONT & traffic GEM, lalu tambah dan hapus T-CONT 4 + GEM 4. ONU tetap online, dan potret sesudahnya sama dengan potret awal.

**Service-port OLT (vport → VLAN)** (administrator; panel *Detail* ONU → *Service-port OLT*):

- **Tambah** service-port di vport ONU (nama + VLAN), **Ganti VLAN**, **Hapus**;
- service-port aktif tidak bisa diubah langsung oleh OLT. *Ganti VLAN* menghapus lalu membuat ulang (nama & nomor sama), sehingga layanannya putus beberapa detik. Bila gagal dibuat ulang, service-port lama dipulihkan;
- VLAN harus **sudah ada** di OLT (tab VLAN). Saat uji, menulis VLAN baru membuat OLT membuat VLAN itu sendiri (VLAN 999), padahal tabel VLAN tidak bisa dihapus lewat SNMP;
- user-VLAN = VLAN OLT, seperti pada semua 2.367 service-port yang ada. Penomoran vport baru terverifikasi untuk slot 1.

Panel juga menampilkan **layanan di ONU** (`service … gemport … vlan`) dan **PPPoE di ONU** (username) bila ONU memakainya. Menulis PPPoE ke ONU belum tersedia: ONU uji (Huawei) memakai PPPoE dari router/ACS sehingga tabel PPPoE OLT-nya kosong dan tidak bisa diuji.

**Penyebab putus ONU (ZTE):** halaman port menampilkan penyebab putus terakhir dari OLT (`.28.2.1.7`): 9 = dying gasp (listrik ONU mati), 2 = LOS, 3 = LOSi. Kode lain tampil sebagai "kode N". Waktu putus memakai jam OLT. Bila jam OLT belum diatur (tahun < 2015), waktu ditandai "jam OLT belum diatur"; atur jam/NTP di OLT agar waktunya benar.

**Reboot ONU ZTE:** belum tersedia. Kedua objek reboot di MIB ZTE C320 sudah diuji di ONU uji, dan status ONU dipantau 3 menit:

| Objek MIB | OID | Jawaban OLT | Hasil |
|---|---|---|---|
| `zxGponONTReboot` | `.1012.3.50.11.3.1.1` | genErr | ONU tidak reboot |
| `zxGponOntReboot` | `.1012.3.21.3.1.1` | noAccess | ONU tidak reboot |

`noAccess` biasanya berarti view/ACL SNMP untuk community tulis di OLT tidak mencakup tabel itu. Periksa konfigurasi `snmp-server` (view & community) di OLT. Dulu tombol reboot melapor berhasil padahal tidak terjadi apa-apa. Sekarang tombol itu nonaktif dengan alasan, dan bila dicoba pesan OLT ditampilkan. `ZTE_REBOOT_ENABLED=true` baru diaktifkan setelah reboot terbukti di ONU uji.

Arti kode status (`zxGponOntPhaseState`) sudah dicocokkan dengan MIB ZTE (zxGponService): 0 logging, 1 LOS, 2 syncMib, 3 working, 4 dying gasp, 5 auth failed, 6 offline.

Perintah administrator:

- `php artisan olt:zte-write-test "<OLT>" <posisi> --sn=<SN>`: uji tulis aman. Deskripsi ONU uji diubah lalu dikembalikan. Tanpa `--apply` hanya simulasi.
- `php artisan olt:zte-snapshot "<OLT>" <posisi> --label=<nama> [--diff=<nama lain>]`: potret **hanya baca** semua tabel konfigurasi satu ONU (±840 nilai, ±1 menit). `--diff` menunjukkan nilai yang berubah, untuk memastikan satu langkah tulis tidak mengubah hal lain.

Diuji di OLT ZTE YABE (C320 V2.1.0), ONU uji 1/1/7:99: tulis + baca ulang + pengembalian berhasil, potret sesudah = potret awal (0 perbedaan), ONU tetap online.

Deteksi port PON hanya mengambil antarmuka `gpon-olt_s/s/p` / `gpon_s/s/p`; port uplink (`gei_…`, `xgei_…`) dan antarmuka ONU (`gpon-onu_…:n`) tidak ikut.

> Sebelum v1.5.186 jalur ZTE salah membaca beberapa kolom: sinyal Rx selalu kosong (indeks `.1` di belakang tidak dikenali dan skala salah), nama ONU diambil dari deskripsi, ONU **terdaftar** tampil sebagai "belum terdaftar", SN dari `snmpwalk` berisi spasi, dan reboot dikirim ke kolom tipe ONU.

**Uji lokal tanpa OLT asli:** jalankan `php artisan olt:simulate-zte` (OLT ZTE C320 tiruan, SNMP v2c di `127.0.0.1:1161`, community `public` / tulis `private`). Tambah OLT dengan IP `127.0.0.1`, port SNMP `1161`, tipe *ZTE ZXA10 C320*, lalu **Deteksi ulang port**. Simulator berisi 16 port (port 1 & 2 berisi 6 ONU: online, LOS, dying gasp, offline; nama ONU = username pelanggan di database), satu ONU belum terdaftar, dan mencatat perintah reboot di layar.

### Halaman daftar OLT

> **Lokasi Menu:** `Operasional Jaringan > Data OLT`

- **Ringkasan** di atas: total OLT, OLT online, pelanggan terhubung, dan ONU bersinyal kritis.
- Setiap kartu OLT menampilkan status (**Online** / **Tidak merespons** / **Belum dicek** / **Nonaktif**), tipe & teknologi (EPON/GPON), versi SNMP, jumlah port PON, CPU, suhu, uptime, serta jumlah pelanggan dan ONU online/offline/kritis.
- Status diambil dari hasil pengecekan terakhir (disimpan 5 menit), jadi halaman langsung tampil tanpa menunggu SNMP. **Perbarui status** memeriksa semua OLT saat itu juga; **Tes koneksi** memeriksa satu OLT dan hasilnya tampil di kartunya.
- Angka ONU online/offline/kritis berasal dari pemantauan otomatis atau halaman port; bila belum ada data, tampil `—`.
- Kotak pencarian menyaring OLT berdasarkan nama, IP, lokasi atau tipe.

### Halaman Kelola OLT

Klik **Kelola** pada kartu OLT:
- ringkasan **uptime, CPU, suhu**, ONU online/total (dan offline), pelanggan terhubung & sinyal kritis;
- **kartu per port PON**: jumlah ONU, online, kritis, rata-rata Rx dan bar sebaran sinyal — terisi otomatis dari hasil pindai terakhir; **Pindai semua port** membaca ulang langsung dari OLT (berurutan per port);
- **Cari ONU** (mulai v1.27.0): satu kolom pencarian untuk semua port OLT — MAC/SN (boleh tanpa titik dua, mis. `e868190`), nama, deskripsi, posisi (`1/1/3:12`) atau nama/kode pelanggan; minimal 2 huruf, maks 100 hasil. Memakai hasil baca port yang sama dengan kartu port, jadi tidak membebani OLT. Klik hasil → halaman port dengan pencarian terisi dan detail ONU langsung terbuka bila hasilnya satu;
- **Info perangkat**: tipe, teknologi, IP, versi SNMP; untuk HSGQ dengan akses web: model, firmware & serial number OLT;
- **Tes koneksi**, **Perbarui** (baca status OLT langsung) dan **Ubah** (administrator); *Deteksi ulang port* untuk administrator.

### Pekerjaan di OLT

Sistem hanya membaca OLT lewat SNMP, jadi daftarkan/allow ONU, hapus ONU dan ganti profil T-CONT dikerjakan teknisi langsung di OLT. Setiap kebutuhan itu (dari aktivasi pelanggan, tambah pelanggan, dismantle/hapus pelanggan, ganti paket) dicatat sebagai **pekerjaan** di halaman Kelola OLT:
- badge jumlah pekerjaan muncul di menu **Data OLT** dan di kartu OLT;
- **daftarkan ONU** ditutup otomatis begitu ONU dengan SN/MAC itu terlihat di OLT; **hapus ONU** ditutup otomatis bila ONU sudah tidak ada (hanya bila semua port terbaca). Tombol **Cek di OLT** membaca ulang lewat SNMP;
- **ganti profil** tidak bisa dicek lewat SNMP — tandai **Sudah dikerjakan** (siapa & kapan dicatat) atau **Abaikan**;
- pekerjaan ganda tidak dibuat; "daftarkan" yang masih menunggu otomatis dibatalkan bila ada "hapus" untuk SN yang sama (dan sebaliknya).

### Form tambah/ubah OLT

Satu form untuk tambah & ubah: Identitas (nama, tipe, IP, lokasi, koordinat + Lihat di peta, aktif), SNMP (v1/v2c community atau v3 user/auth/enkripsi) dan Akses web OLT (khusus HSGQ, dengan Tes login web). Kredensial tidak pernah ditampilkan; kosongkan untuk tetap memakai yang tersimpan. Hapus OLT dipisah di bagian bawah halaman ubah.

### Pemantauan otomatis & peringatan NOC

> **Lokasi:** `Pengaturan > Integrasi > NOC Bot` → *Pemantauan otomatis OLT & peringatan*

**Bawaan: setiap 15 menit** sejak v1.18.0 (instalasi yang belum pernah mengatur interval); pilihan lain 5/10/30/60 menit atau Nonaktif. Butuh cron `schedule:run`. Peringatan baru terkirim setelah Telegram/WhatsApp NOC diisi. Saat berjalan:
- status & sinyal semua ONU dibaca per port PON (sama dengan Sinkron ONU) dan grafik riwayat sinyal terisi;
- peringatan dikirim ke **Telegram** dan/atau **WhatsApp** (nomor atau grup) yang diisi di halaman yang sama:
  - **OLT mati** — sekali, lalu **OLT kembali online** saat pulih;
  - **Router/NAS mati** — setiap router di *Router (NAS)* dicek dengan **ping**, lalu koneksi TCP ke port MikroTik (8728 API, 8291 Winbox, 22, 80, 443) bila ICMP diblokir; tanpa username/password router. Peringatan dikirim setelah **2 kali cek gagal berturut-turut** (tidak terpicu satu paket hilang), sekali, berisi jumlah sesi PPPoE yang tercatat aktif di router itu; lalu **kembali online** saat pulih. NAS berupa rentang (mis. `0.0.0.0/0`) dilewati. Status terakhir tampil di halaman **Router (NAS)**; tombol *Cek status sekarang* (administrator) memperbarui tampilan tanpa mengirim peringatan. Pastikan server aplikasi bisa me-ping / menjangkau IP router;
  - **ONU putus** (LOS / dying-gasp / offline) — hanya pelanggan **aktif** yang sebelumnya online;
  - **sinyal kritis** di bawah **-27 dBm**;
  - per pelanggan paling sering **sekali per 6 jam**, digabung dalam **satu pesan per OLT**;
- riwayat sinyal lebih dari 30 hari dibersihkan setiap hari (`noc:prune`).

### NOC Center

> **Lokasi Menu:** `Operasional Jaringan › NOC Center` — Ringkasan Jaringan, Sinyal Optik, ONU Belum Terdaftar (administrator & teknisi)

**Cara kerja:** ONU dibaca **per port PON** (HSGQ & ZTE — jalur yang sama dengan halaman port OLT) lalu dicocokkan ke pelanggan lewat **SN/MAC** (huruf besar/kecil & pemisah tidak berpengaruh). Pelanggan ber-SN yang OLT-nya belum diisi (mis. hasil impor) otomatis ditautkan ke OLT tempat ONU-nya ditemukan; posisi ONU yang berpindah diperbarui. Sebelum v1.5.167 pemantauan memakai tabel SNMP khusus ZTE sehingga untuk OLT HSGQ sinyal, status, peringatan & riwayat tidak pernah terisi.

- **Sinkron ONU** (tombol di Ringkasan & Sinyal Optik): membaca semua ONU semua OLT **langsung** (± beberapa detik per OLT; tanpa antrean). Pemantauan terjadwal (`noc:monitor`) memakai jalur yang sama.
- **Ringkasan Jaringan**:
  - **PPPoE online** = pelanggan **aktif** yang punya sesi (sesi ganda dihitung sekali; pelanggan terisolir yang tersambung disebut terpisah);
  - **ONU online / mati / tidak ada di OLT** dan **sinyal** baik/waspada/kritis — hanya pelanggan berlangganan (aktif & terisolir);
  - kartu per OLT (status, CPU, suhu, uptime, ONU online/total dari pindai terakhir; **Status OLT** membaca ulang CPU/suhu/uptime);
  - daftar **ONU pelanggan aktif bermasalah** dan **sinyal kritis terlemah** (klik untuk riwayat).
- **Sinyal Optik**: semua pelanggan ber-SN, terburuk di atas; filter Kritis / Waspada / Baik / Mati / **Tidak ada di OLT** (SN pelanggan tidak ditemukan saat semua port terbaca — ONU diganti atau SN salah) / Belum terbaca; cari nama/kode/username/SN; filter OLT.
- **Riwayat sinyal** (tombol *Grafik*): grafik Rx 24 jam / 7 hari / 30 hari dengan garis -24 & -27 dBm dan titik **ONU putus**, rata-rata, terlemah/terkuat, jumlah putus, catatan.
- **ONU Belum Terdaftar**: **Pindai sekarang** mencari ONU yang tersambung tapi belum diizinkan — HSGQ lewat web OLT (belum diizinkan & daftar tolak; butuh *Akses web OLT*), ZTE lewat SNMP. Hasil disimpan 5 menit; OLT yang tidak bisa dibaca/tidak didukung diberi keterangan (bukan "0 ONU"). ONU yang SN-nya cocok dengan pelanggan ditautkan; **Allow** langsung dari daftar (HSGQ).

### Gangguan Massal

> **Lokasi:** `NOC Center › Gangguan Massal` (administrator, admin, teknisi). Pintasan: tombol **Laporkan gangguan massal** di halaman port OLT.

Untuk gangguan yang mengenai banyak pelanggan sekaligus (feeder putus, OLT/port mati, ODP rusak):
1. **Laporkan gangguan massal** → pilih cakupan **OLT**, **Port PON** atau **ODP**. Panel kanan menampilkan jumlah & daftar **pelanggan aktif terdampak** sebelum dibuat. Port PON: dari posisi ONU tersimpan + hasil baca port terakhir (MAC/SN atau nama ONU, sama dengan NOC).
2. Isi judul, keterangan, **estimasi perbaikan** (tanggal atau teks bebas, mis. "sore ini") dan prioritas. Centang **Kirim WhatsApp** bila pelanggan perlu diberi tahu (template *Gangguan Massal*, hanya pelanggan aktif bernomor HP, bertahap lewat antrean); bisa juga dikirim/diulang nanti.
3. Sistem membuat **satu tiket induk** (`[Gangguan massal] …`). Tiket gangguan pelanggan terdampak yang sudah terbuka, **dan yang dibuat selama gangguan berlangsung**, otomatis **tertaut** (ada catatan di tiketnya & banner di halaman tiket). Hanya satu gangguan terbuka per cakupan.
4. **Tandai pulih** dengan catatan penyelesaian: tiket induk dan semua tiket pelanggan tertaut diselesaikan sekaligus (grup WA tiket menerima satu ringkasan, bukan per tiket); opsional WhatsApp **"layanan sudah normal"** (template *Gangguan Teratasi*, ditambahkan otomatis oleh migrasi; isi bisa diubah di Template Pesan).

Semua tercatat di Log Aktivitas (`incident_opened`, `incident_resolved`). Durasi gangguan tampil di daftar.

### Menautkan pelanggan lama ke ONU

Pelanggan yang didaftarkan sebelum fitur OLT (atau hasil impor) belum punya **OLT, posisi & MAC ONU**, sehingga sinyal, status & peringatan NOC tidak berjalan untuk mereka. Cara menautkan:

1. **Otomatis saat Sinkron ONU** — bila **nama ONU di OLT = username pelanggan** (tanpa `@domain`) **atau kode pelanggan**. OLT HSGQ umumnya menamai ONU dengan ID PPPoE (mis. `20391582228`), jadi sebagian besar pelanggan tertaut sendiri. Nama yang cocok ke lebih dari satu pelanggan dilewati.
2. **NOC Center › Penautan ONU** — per OLT, tiga kelompok: *Usulan* (MAC sama, nama ONU = username/kode, atau **deskripsi ONU = nama pelanggan** dari web OLT), *Belum tertaut* (cari pelanggan lalu tautkan) dan *Sudah tertaut* (bisa **Lepas**). Tombol **Tautkan semua usulan** sekaligus.
3. **Halaman port OLT › Detail ONU › Tautkan ke pelanggan** — cari nama/kode/username.

Menautkan menyimpan OLT, posisi & MAC ONU di data pelanggan (tercatat `onu_linked` di Log Aktivitas); satu ONU tidak bisa ditautkan ke dua pelanggan. Untuk OLT EPON (HSGQ) identitas ONU adalah **MAC**, bukan SN di label modem (`HWTC…`).

### Halaman port OLT

- **Halaman port** langsung tampil; daftar ONU diambil di latar. Hasil scan disimpan 10 menit; **Sinkron langsung** memindai ulang. Isinya:
  - ringkasan port: total ONU, online, offline, sinyal kritis, rata-rata Rx;
  - tabel ONU: posisi, nama & MAC/SN, **deskripsi**, **pelanggan yang tertaut** (klik untuk membuka data pelanggan), sinyal Rx berwarna (≥ -24 baik, -24 s/d -27 waspada, < -27 dBm kritis), jarak, status;
  - cari (MAC/SN, nama, deskripsi, pelanggan), filter (Online, Offline, Kritis, Tanpa pelanggan), urutkan menurut posisi/sinyal/jarak, pindah port;
  - panel **Detail** per ONU: salin MAC/SN, buka pelanggan, **Reboot ONU**, ubah nama/deskripsi.
- **Ketersediaan aksi ONU:** OLT **ZTE** — reboot lewat SNMP (SN di posisi itu dicocokkan dulu; tercatat `onu_rebooted`). OLT **HSGQ** — SNMP-nya tidak menyediakan reboot, ubah nama/deskripsi maupun deskripsi ONU. Bila login web diisi, halaman port membaca dari **API web OLT**: deskripsi, status Online/Offline yang pasti, alasan & waktu putus terakhir, vendor/tipe, waktu terdaftar, serta Tx, suhu, tegangan & bias ONU (disimpan 10 menit). Dengan login web, aksi ONU HSGQ juga tersedia (lihat *Allow & aksi ONU HSGQ*).

### Allow & aksi ONU HSGQ (API web OLT)

Butuh **Akses web OLT** terisi (Ubah OLT). Format perintah mengikuti aplikasi web OLT HSGQ itu sendiri (firmware IR_V3.3.3ID).
- **Allow ONU** (halaman port → tombol *Allow ONU*): menampilkan ONU yang **menunggu izin** di port itu (tercatat tapi belum diizinkan, atau ada di daftar tolak) — klik *Pilih* — atau ketik MAC dari label ONU. Bila MAC milik pelanggan, nama ONU = kode pelanggan dan deskripsi = nama pelanggan (bisa diganti). ONU yang sudah diizinkan tidak dikirim ulang. ONU biasanya online ±1 menit kemudian.
- **Reboot**, **ubah nama/deskripsi** (nama maks 16 tanpa spasi, deskripsi maks 64) dan **hapus ONU dari OLT** (ketik HAPUS untuk konfirmasi) dari panel detail ONU.
- Sebelum reboot/ubah/hapus, MAC di posisi itu **dicocokkan dulu** di OLT; bila ONU sudah pindah posisi (layar basi) perintah dibatalkan agar tidak mengenai ONU pelanggan lain.
- Di panel **Pekerjaan di OLT**: *Allow sekarang* (pilih port; default dari posisi ONU pelanggan) dan *Hapus dari OLT* (MAC dicari di semua port). Pekerjaan langsung ditutup atas nama pengguna.
- Semua aksi tercatat di Log Aktivitas (`onu_allowed`, `onu_reboot`, `onu_rename`, `onu_delete`, dan `*_failed`).
- **Simpan konfigurasi:** setelah allow, ubah nama/deskripsi, atau hapus ONU berhasil, konfigurasi OLT **otomatis disimpan ke flash** (menu *Save Config* web OLT), supaya tidak hilang saat OLT restart. Reboot ONU tidak mengubah konfigurasi sehingga tidak disimpan. Bila simpan gagal, halaman Kelola OLT menampilkan peringatan "belum tersimpan ke flash" sampai tombol **Simpan konfigurasi** (pojok kanan atas) berhasil. Simpan manual tercatat `olt_config_saved`, gagal simpan `olt_config_save_failed`.
- Ganti profil T-CONT / bandwidth HSGQ belum otomatis.
- Bila OLT tidak merespons SNMP, halaman menampilkan pesan gagal dan **daftar terakhir tetap ditampilkan** — port tidak lagi dianggap kosong dan statusnya tidak diubah.
- Deteksi ulang port PON berjalan dalam satu transaksi: bila gagal di tengah, status port tidak berubah.

### Pekerjaan ONU dikerjakan di OLT (sistem hanya SNMP)

Sistem tidak lagi mengirim perintah telnet ke OLT; form OLT juga tidak punya isian telnet (username/password/enable). Akibatnya:
- **Registrasi ONU** (pelanggan baru), **hapus ONU** (dismantle/hapus pelanggan) dan **ganti profil T-CONT** (ganti paket yang punya profil) **dikerjakan teknisi langsung di OLT**. Sistem mencatat pekerjaannya di **Log Aktivitas** lengkap dengan OLT, posisi/port, SN, VLAN dan profil:
  - `onu_provision_manual` — daftarkan ONU;
  - `onu_delete_manual` — hapus ONU;
  - `onu_profile_manual` — ganti profil T-CONT.
- **Isolir & buka isolir** cukup lewat RADIUS (pelanggan diarahkan ke halaman isolir); ONU tidak perlu di-*shutdown*.
- Kecepatan internet tetap diatur RADIUS/MikroTik; profil T-CONT di OLT hanya batas fisik ONU.

### Daftar ONU OLT HSGQ (EPON) lewat SNMP

Daftar ONU per port PON HSGQ (MAC, nama, Rx power, jarak) dibaca lewat **SNMP**.
- OID dipetakan langsung dari OLT **HSGQ-E04ID** (firmware IR_V3.3.3ID_Rel) dan dicocokkan dengan CLI pada 238 ONU: MAC, nama dan posisi 100% sama, selisih Rx ≤ 0,01 dBm.
- **Status:** ONU dengan nilai optik dianggap *online*, tanpa nilai optik dianggap *offline*. Saat pemetaan dibuat semua ONU sedang online, jadi tampilan ONU yang benar-benar offline perlu dicek sekali (cabut satu ONU uji lalu buka halaman port).
- Deskripsi ONU (mis. nama pelanggan) tidak tersedia di SNMP HSGQ; yang tampil adalah *nama* ONU.
- Model/firmware HSGQ lain mungkin memakai OID berbeda. Bila daftar kosong, laporkan model & firmware-nya.

### Kelola OLT & ONU dari aplikasi staf (mulai v1.24.0)

Di aplikasi Admin Portal, menu **NOC** punya tombol **Kelola OLT & ONU**:
- **Daftar OLT** dengan status, jumlah port dan pelanggan; **Tambah OLT** (administrator), lalu per OLT: **Ubah**, **Hapus**, **Sinkron semua port**.
- Form OLT sama dengan web: tipe, IP, SNMP v1/v2c/v3, akses web HSGQ, keterangan, aktif. Saat mengubah, community/password yang dikosongkan tetap memakai yang lama, dan kredensial tidak pernah dikirim ke aplikasi.
- OLT yang masih dipakai pelanggan tidak bisa dihapus; aplikasi menampilkan alasannya.
- **Port PON → daftar ONU** (sinyal, SN/MAC, pelanggan yang cocok), **Pindai ulang**, **Reboot** dan **Hapus ONU** dengan konfirmasi.
- **Pencarian** (mulai v1.25.0): daftar OLT (nama, IP, tipe); daftar ONU di satu port (MAC/SN dengan atau tanpa titik dua, nama, deskripsi, pelanggan); dan **Cari ONU di semua port** pada detail OLT. Pencarian semua port memakai hasil pindai port terakhir (10 menit); port yang belum dipindai disebutkan.
- **Detail ONU** (ketuk ONU): status, redaman Rx, nama, MAC/SN, posisi, deskripsi, tipe/vendor, jarak, daya Tx, suhu, tegangan, bias, waktu terdaftar, waktu & alasan terakhir putus, dan pelanggannya, sama dengan panel detail di halaman port web. Data Tx/suhu/tegangan/alasan putus hanya ada bila akses web OLT HSGQ diisi. Dari detail: **Ubah nama & deskripsi** (tersimpan di OLT), **Reboot**, **Hapus dari OLT**.
- **ONU menunggu izin** dan **Izinkan** (OLT HSGQ dengan akses web).
- **Penautan ONU**: tab Usulan / Belum / Tertaut, **Tautkan semua usulan**, pilih pelanggan untuk ONU yang belum tertaut, **Lepas** tautan.

Aplikasi memanggil aksi yang sama dengan web (validasi, log aktivitas dan kemampuan per tipe OLT identik), dan tombol hanya tampil bila role punya hak akses web setaranya. Teknisi bisa melihat dan memakai aksi ONU, tetapi tambah/ubah/hapus OLT tetap khusus administrator. Pesan penolakan dari perangkat OLT ikut ditampilkan di aplikasi.

### Hak akses & kredensial OLT

- **Tambah, ubah dan hapus OLT hanya administrator.** Teknisi tetap bisa melihat OLT, tes koneksi, sinkron port dan melihat ONU.
- **Read/write community dan password SNMPv3 disimpan terenkripsi** memakai `APP_KEY`. Jangan mengganti `APP_KEY` di server produksi: kredensial OLT tidak bisa dibaca lagi dan harus diisi ulang.
- Form **Ubah OLT** tidak menampilkan community maupun password SNMPv3. Kosongkan kolomnya untuk tetap memakai nilai lama; isi hanya bila ingin menggantinya.
- **OLT yang masih dipakai pelanggan tidak bisa dihapus.** Pindahkan pelanggan ke OLT lain terlebih dahulu.
- Tambah, ubah dan hapus OLT tercatat di **Log Aktivitas** (`olt_created`, `olt_updated`, `olt_deleted`).

### Memilih ONU dari OLT saat aktivasi

Di **wizard aktivasi** (bagian OLT), setelah memilih *Source OLT* klik **Pilih dari OLT**:
- daftar semua ONU di OLT tersebut dibaca lewat SNMP (posisi, MAC/SN, nama ONU, sinyal) dan bisa dicari;
- klik satu ONU untuk mengisi **SN/MAC** dan **posisi** otomatis (format `1/1/2:5`);
- ONU yang sudah dipakai pelanggan lain ditandai dan tidak bisa dipilih; ONU milik pelanggan yang sedang diaktifkan ditandai *Pelanggan ini*;
- hasil baca disimpan 10 menit (sama dengan halaman port); **Baca ulang** membaca langsung dari OLT.

Dipakai bila ONU sudah di-*allow* di OLT.

### Akses web OLT HSGQ (persiapan registrasi ONU dari aplikasi)

SNMP OLT HSGQ tidak menyediakan registrasi/allow ONU, sehingga registrasi dari aplikasi memakai **API web OLT**. Di **Ubah OLT → Akses web OLT** (tampil untuk tipe HSGQ) isi username & password halaman web OLT, port (bawaan 80) dan HTTPS bila dipakai, lalu klik **Tes login web**. Password disimpan terenkripsi dan tidak ditampilkan lagi.

Saat ini sistem baru **membaca** lewat API web (login, info perangkat, daftar izin ONU). Tombol *Daftarkan/allow ONU* akan ditambahkan setelah format perintahnya dipastikan di OLT asli dengan ONU uji. Hindari salah password berulang: OLT bisa mengunci akun web.

### Data registrasi ONU (untuk dikerjakan di OLT)

- **VLAN** diambil dari isian *VLAN* pada wizard aktivasi (bawaan 100 bila kosong).
- **Profil T-CONT** diambil dari paket pelanggan (*Paket → Profil T-CONT OLT*).
- Nama ONU di OLT sebaiknya memakai ID pelanggan agar mudah dicocokkan.

## Kunci sesi (fitur opsional)

Diaktifkan di `Pengaturan & Keamanan › Fitur Opsional` (bawaan nonaktif). Setelah admin **Kick** (CoA berhasil) atau **Force close** sesi di Pengguna Online — web maupun aplikasi — login PPPoE pelanggan ditolak selama waktu yang diatur, supaya modem tidak langsung tersambung ulang.

- Penolakan memakai atribut standar FreeRADIUS di `radcheck`: `Auth-Type := Reject` (modul `sql` bawaan sudah membacanya). Password pelanggan tidak disentuh.
- Dilepas otomatis oleh `radius:release-session-locks` (terjadwal tiap menit), atau manual lewat **Lepas kunci** di halaman Fitur Opsional. Menonaktifkan fitur melepas semua kunci.
- Log Autentikasi menampilkan alasan **"Dikunci sementara setelah diputus admin"**.
- Isolir, ganti paket & pemutusan otomatis lain **tidak** mengunci login.

## Manajemen Modem Pelanggan (GenieACS / TR-069)

> **Lokasi Menu:** `Operasional Jaringan > GenieACS` (server ACS: `Pengaturan > Integrasi > Server GenieACS`)

- **Daftar modem:** kartu ringkasan **Total / Online / Offline** (klik untuk memfilter; online = inform dalam 15 menit terakhir), kolom modem (model, merek, SN), **pelanggan tertaut** (dicocokkan dari username PPPoE, dengan atau tanpa @domain), IP WAN, sinyal Rx berwarna, status & waktu inform, tag (klik untuk filter), serta **Reboot** cepat dan **Kelola**.
- **Detail modem:** status online, merek & pelanggan di judul; ringkasan inform terakhir, sinyal Rx, IP WAN & waktu aktif; tab **Ringkasan**, **Optik & perangkat terhubung**, **WAN / PPPoE**, **Wi-Fi**. Tombol **Sinkron data** dan **Reboot** (dengan konfirmasi) di kanan atas. Tab *Optik & perangkat terhubung* menampilkan daya Rx/Tx, suhu, bias dan tabel perangkat yang tersambung; tab *WAN / PPPoE* menampilkan semua koneksi WAN lalu form ubah PPPoE, VLAN, layanan, NAT dan port; tab *Wi-Fi* satu kartu per SSID (channel, keamanan, jumlah klien) dengan form nama & password.
- **Ubah Wi-Fi / WAN:** hanya pengaturan yang memang ada di modem yang dikirim (dengan tipe sesuai modem); sisanya dilewati dan disebutkan di pesan. Hasil dilaporkan apa adanya: *sudah diterapkan*, *terkirim, menunggu modem*, atau *modem menolak* beserta alasannya (perintah yang ditolak langsung dihapus agar tidak menahan antrean). Password Wi-Fi dikirim ke parameter passphrase yang ada di modem (Huawei: `PreSharedKey.1.KeyPassphrase`), bukan ke `PreSharedKey.1.PreSharedKey` (khusus kunci heksa 64 karakter — dulu membuat Huawei menolak dengan 9002).
- **Antrean perintah** (tab Optik): perintah *Gagal* ditandai merah dengan alasannya dan bisa **dihapus**; perintah gagal menahan perintah lain untuk modem itu. Setelah **Sinkron data**, halaman memantau antrean dan memuat ulang sendiri begitu selesai.
- **Sinkron data** sebelum v1.5.161 selalu gagal di GenieACS 1.2 ("Invalid parameter path") dan perintahnya tertahan di antrean modem. Sekarang benar; perintah sinkron lama yang gagal dibersihkan otomatis saat Sinkron data ditekan lagi. Aplikasi tidak menunggu modem selesai membaca semua parameter (bisa lebih dari 30 detik): pesan "Modem sedang membaca ulang datanya" berarti perintah sudah di antrean; muat ulang halaman ±1 menit kemudian. Bila GenieACS menahan balasan lebih dari 12 detik (normal untuk modem lambat seperti Huawei HG8546M), aplikasi memeriksa antrean: perintah masih ada = sedang diproses, sudah hilang = selesai. Kejadian ini dicatat di log sebagai *warning* "GenieACS menahan balasan …", bukan error.
- **Hak akses:** daftar & detail modem, refresh, reboot, ubah PPPoE/WiFi dan tag — **administrator & teknisi** (web dan aplikasi staf sama). **Factory reset** dan menambah/mengubah **server ACS** — administrator saja.
- **Pencarian** mencocokkan sebagian teks (tidak peka huruf besar/kecil) pada ID perangkat, SN, tag, username PPPoE (boleh dengan atau tanpa `@domain`) dan IP WAN. Karakter seperti `.` atau `(` dicari apa adanya.
- ID perangkat yang memuat spasi/`%20` (mis. `00259E-ZXHN%20F670L-…`) bisa dibuka.
- **Jejak perubahan:** ubah konfigurasi (`acs_config_updated`, berisi parameter yang diubah; password/kunci WiFi disamarkan), reboot (`acs_rebooted`), factory reset (`acs_factory_reset`) dan ubah tag (`acs_tags_updated`) tercatat di **Log Aktivitas** beserta pelakunya. Ganti WiFi dari **aplikasi pelanggan** juga tercatat (kode pelanggan pada kolom *by_customer*).
- **Aplikasi pelanggan** memakai logika WiFi yang sama dengan halaman admin (parameter per merek: ZTE, Huawei + SaveConfig, TR-181) dan server ACS yang **aktif**.

### Mengamankan NBI GenieACS (disarankan)

NBI GenieACS (port 7557) **tidak punya login bawaan**: siapa pun yang bisa menjangkaunya dapat mengubah WiFi, PPPoE atau me-reboot modem pelanggan. Pasang login & batasi IP lewat nginx, lalu isi **Username/Password NBI** di halaman Server GenieACS (klik **Ubah**, lalu **Tes**):

```nginx
server {
    listen 7558;                       # port NBI yang dipakai aplikasi (URL: http://IP-ACS:7558)
    allow 10.0.0.5;                    # IP server billing
    deny all;
    location / {
        auth_basic "GenieACS NBI";
        auth_basic_user_file /etc/nginx/genieacs-nbi.htpasswd;   # htpasswd -c ... nbi
        proxy_pass http://127.0.0.1:7557;
    }
}
```

Lalu ubah GenieACS agar NBI hanya mendengar di localhost (`GENIEACS_NBI_INTERFACE=127.0.0.1`). Password NBI disimpan terenkripsi, tidak pernah ditampilkan atau dikirim lewat API. Daftar server menandai **Dengan/Tanpa login NBI**; bila GenieACS menolak login, pesan "Login NBI GenieACS ditolak" tampil.

### Kebutuhan Server untuk OLT SNMP
Pastikan paket SNMP terinstall di server Ubuntu/Debian:
```bash
sudo apt install -y php8.3-snmp snmp
```

### Parameter Konfigurasi OLT di Web UI:
1. **IP Address**: IP Management OLT yang dapat dijangkau oleh server billing.
2. **SNMP Port**: Port default `161` (UDP).
3. **SNMP Version**: `v2c`, atau **`v3`** bila OLT mendukungnya (disarankan untuk keamanan — lihat di bawah).
4. **Read Community (RO)**: Community string untuk membaca status (contoh: `public` atau `yabero`).
5. **Write Community (RW)**: Community string untuk perintah modifikasi (contoh: `private` atau `yaberw`).

Community dan password disimpan terenkripsi dan tidak ditampilkan lagi setelah disimpan (lihat *Hak akses & kredensial OLT*).

### SNMPv3 (disarankan)

SNMP v1/v2c mengirim community — termasuk community *write* — **tanpa enkripsi** di jaringan. Dengan **Version 3**, OLT diakses memakai user SNMPv3:
- **Tingkat keamanan**: `authPriv` (autentikasi + enkripsi, disarankan), `authNoPriv`, atau `noAuthNoPriv`.
- **Autentikasi**: SHA, SHA-256 atau MD5. **Enkripsi**: AES-128 atau DES.
- Password autentikasi & enkripsi minimal **8 karakter**, disimpan terenkripsi, dan tidak ditampilkan lagi (kosongkan saat ubah untuk tetap memakai yang lama).
- User yang sama dipakai untuk membaca dan menulis; hak tulisnya diatur di OLT.
- Buat dulu user SNMPv3 di OLT dengan protokol & password yang sama, lalu klik **Tes Koneksi**.

Pesan *Tes Koneksi* dan log tidak lagi menampilkan community string.

---
*Teknis: Pastikan port 1812/1813 UDP (Radius) dan port 161 UDP (SNMP) pada firewall/routing jaringan Anda dapat berkomunikasi dengan lancar.*
