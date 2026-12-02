# Troubleshooting (Panduan Masalah Umum)

Berikut adalah daftar masalah yang sering ditemui dan langkah-langkah cepat untuk memperbaikinya.

## 1. Pelanggan Tidak Bisa Login (Internet Mati)
- **Cek Status**: Pastikan status pelanggan di dashboard adalah **Active**.
- **Cek Invoice**: Periksa apakah ada invoice yang belum dibayar melewati jatuh tempo.
- **Cek Radius**: Pastikan server radius berjalan normal dan router dapat berkomunikasi dengan server.

## 2. Invoice Tidak Ter-generate Otomatis
- **Cek Cron Job**: Pastikan penjadwalan (Task Scheduling) di server berjalan. Jalankan perintah `php artisan schedule:run` secara manual untuk mengetes.
- **Cek Due Date**: Pastikan tanggal jatuh tempo pada profil pelanggan sudah diisi.

## 3. Laporan Keuangan Tidak Seimbang (Balance)
- **Pemeriksaan otomatis (hanya membaca):** `php artisan finance:health-check` — jurnal tidak seimbang, laba rugi & neraca semua periode, saldo rekening vs total mutasinya, saldo rekening vs saldo akun COA di jurnal, rekening tanpa akun COA, transfer/saldo awal yang tercatat sebagai pendapatan, saldo di akun induk, transaksi berkategori tanpa jurnal. Tambah `--json > sebelum.json` lalu bandingkan dengan hasil sesudah deploy/perbaikan: **laba bersih, aset & jumlah jurnal tidak seimbang harus tetap** (kecuali perbaikan `--opening` yang memang memindahkan saldo awal dari laba ke modal).
- **Saldo rekening ≠ total mutasi** (health-check: *Saldo ≠ total mutasi*): saldo tersimpan berubah tanpa transaksi. Penyebab yang sudah ditutup: API staf 21–28/08 menambah saldo dua kali untuk transaksi & transfer dari aplikasi; sebelum v1.5.89 (15/11) saldo dihitung baca-lalu-tulis (dua transaksi bersamaan bisa saling menimpa); sebelum v1.18 form *Ubah Rekening* bisa menimpa saldo. Selisih lama **tidak** diperbaiki otomatis. Telusuri dulu: buka **Rekening Koran** rekening itu (peringatan selisih), cocokkan dengan uang fisik/mutasi bank, lalu catat **Pemasukan/Pengeluaran** penyesuaian dengan keterangan jelas setelah disetujui keuangan.
  - Contoh data uji lokal (02/12): Kas Kantor Utama saldo Rp 9.768.159 vs mutasi Rp 9.672.500 (selisih Rp 95.659). Sudah ada di backup 15/11; saldo terakhir berubah 14/11 18:01:50 tanpa transaksi, bersamaan dengan hapus massal 10 invoice (6 lunas) oleh akun uji.
- **Cek Jurnal Manual**: Periksa apakah ada input jurnal manual yang tidak berpasangan (debit/kredit tidak sama).
- **Cek Saldo Awal**: Pastikan saldo awal saat pertama kali setup sudah benar.
- **Pendapatan & beban terlalu besar karena transfer / saldo awal** (sebelum v1.12.2): setiap transfer antar rekening tercatat sebagai pendapatan **4103** dan beban **5106** sebesar nominalnya (laba bersih tetap, tetapi total pendapatan & beban menggelembung), dan saldo awal rekening baru tercatat sebagai pendapatan 4103 (laba ikut naik). Perbaiki:
  ```bash
  php artisan finance:fix-transfer-journals                     # laporan
  php artisan finance:fix-transfer-journals --apply             # transfer → Dr bank tujuan / Cr bank asal (laba tetap; termasuk periode tutup buku)
  php artisan finance:fix-transfer-journals --apply --opening   # + saldo awal → 3100 Modal (laba periode itu turun) — setelah disetujui keuangan
  ```
- **Jurnal Kas & Bank hilang** (log: `Attempted to record bank transaction journal in locked period: TRX-…`): sebelum v1.11.2, mengedit transaksi di periode tutup buku menghapus jurnal lamanya tanpa membuat yang baru, sehingga beban/pendapatan & mutasi akun bank transaksi itu hilang dari laporan. Pulihkan dengan data transaksi saat ini (akun yang sudah dipilih) di periode aslinya:
  ```bash
  php artisan finance:rejournal --from-log            # laporan: ID dari log, status jurnalnya
  php artisan finance:rejournal --from-log --apply    # buat ulang yang hilang (tidak menggandakan yang sudah ada)
  php artisan finance:rejournal 657 1149 --apply      # atau sebutkan ID-nya
  ```
  Setelah itu cek ulang Laba Rugi periode terkait; ringkasan tutup buku yang tersimpan (laba, total aset) tidak ikut berubah — tutup ulang periodenya bila perlu.

## 4. Halaman Blank atau Error 500
- **405 "Alamat ini tidak untuk dibuka langsung"**: alamat khusus POST (mis. `/webhooks/moota`, `/webhooks/midtrans`, `/admin/logout`) dibuka di browser — wajar, tidak ada yang rusak. Untuk mengecek webhook pakai `curl -X POST …` (lihat `docs/deploy.md`). Sebelum v1.14.2 muncul halaman Inggris "Oops! An Error Occurred".
- **Cek Log Aplikasi**: Lihat di menu **System Logs** atau cek file `storage/logs/system.log`.
- **Clear Cache**: Terkadang cache browser atau server perlu dibersihkan. Hubungi Admin IT untuk menjalankan `php artisan optimize:clear`.

## 5. Pelanggan Terdampak Bug Form Edit (sebelum v1.5.117)

Sebelum v1.5.117, setiap simpan di form edit pelanggan:
- memaksa status menjadi aktif/terisolir, sehingga pelanggan **menunggu aktivasi** menjadi terisolir (tidak bisa diaktifkan lewat wizard) dan pelanggan **dicabut/batal** kembali tertagih, bahkan login RADIUS-nya dibuat ulang;
- menghapus **koordinat** pelanggan.

Pemulihan dari Log Aktivitas (dijalankan Admin IT di server):
1. `php artisan customers:recover-edit-bug` — **hanya laporan**: daftar pelanggan yang akan dipulihkan, yang dilewati beserta alasannya, dan invoice belum lunas yang perlu diperiksa.
2. Periksa daftarnya, lalu `php artisan customers:recover-edit-bug --apply`.

Opsi: `--customer=<kode>` (satu pelanggan), `--before="2026-11-15 14:40"` (hanya kejadian sebelum waktu deploy perbaikan), `--skip-status`, `--skip-coordinates`.

Yang dipulihkan: status, aktif/tidak, tanggal isolir & tanggal berhenti asli, dan koordinat. Pelanggan yang kembali **menunggu aktivasi** dilepas dari isolir (aktivasi tetap lewat wizard). Pelanggan **dicabut/batal** dihapus lagi login RADIUS-nya dan sesinya diputus. Pelanggan yang setelah kejadian sudah diubah lagi (misalnya sudah diaktifkan resmi atau koordinat diisi ulang) **dilewati**. Invoice belum lunas yang terbit selama status salah hanya dilaporkan; batalkan atau sesuaikan secara manual. Setiap pemulihan tercatat di Log Aktivitas (`customer_recovered`).

---
*Dukungan Lanjutan: Jika masalah belum teratasi, silakan buat tiket dukungan kepada tim pengembang sistem.*

## 6. Pesan Galat GenieACS & OLT

| Pesan | Arti & langkah |
|---|---|
| *Tidak bisa terhubung ke GenieACS di …* | Server aplikasi tidak bisa membuka alamat NBI (biasanya port 7557). Periksa alamat & port di **Server ACS**, firewall dan routing ke server GenieACS. |
| *GenieACS tidak menjawab dalam N detik* | Server sibuk atau modem sedang diproses. Untuk ubah Wi-Fi/PPPoE ini berarti **perintah sudah masuk antrean** — cek tab Antrean di detail modem. |
| Log `GenieACS Request Exception: cURL error 28 … 12001 milliseconds with 0 bytes received … /tasks?timeout=3000&connection_request` | Dari tombol **Sinkron data** sebelum versi ini: modem merespons, tetapi NBI GenieACS menahan balasan sampai modem selesai membaca semua parameternya (bisa >12 detik, hingga 120 detik). Bukan gangguan — perintahnya tetap jalan. Sekarang dicatat sebagai *warning* "GenieACS menahan balasan …". Bila sinkron memang tidak pernah selesai, cek tab Antrean (fault) dan log `genieacs-cwmp`. |
| *GenieACS meminta login* / *Login NBI GenieACS ditolak* | NBI dilindungi Basic Auth: isi/perbaiki username & password NBI di **Server ACS**. |
| *Data tidak ditemukan di GenieACS (HTTP 404)* | Modem sudah dihapus dari GenieACS atau ID perangkat berubah (ganti modem). Muat ulang daftar perangkat. |
| *GenieACS mengalami galat (HTTP 5xx)* | Galat di server GenieACS; periksa log layanan `genieacs-nbi`. |
| *ONU terbaca (nama ada) tetapi MAC kosong & semua offline* | Terjadi sebelum v1.5.185 di server Linux yang memasang ekstensi `php-snmp`: format OID hasil walk tidak numerik sehingga MAC & Rx tidak cocok. Perbarui ke v1.5.185+ lalu **Sinkron ONU**. Cek cepat: `php artisan noc:monitor` harus menyebut jumlah pelanggan diperbarui > 0 setelah pelanggan ditautkan. |
| *OLT ZTE: sinyal Rx kosong / "LOST", semua ONU tidak online, nama ONU salah, atau semua ONU muncul di "ONU Belum Terdaftar"* | Terjadi sebelum v1.5.186 (kolom MIB ZTE dan kode status C320 V2.x salah dibaca; di C320 V2.1 kode 3 = working). Perbarui, lalu **Pindai semua port** di halaman Kelola OLT. Bila reboot ONU ditolak, periksa *write community* OLT. |
| *Pembacaan SNMP gagal* / *OLT tidak menjawab SNMP* | Periksa IP & port SNMP OLT, community / user SNMPv3, dan ACL SNMP di OLT yang mengizinkan IP server aplikasi. |
| *Web OLT menolak …* / *OLT menolak perintah* | Akses web OLT HSGQ salah atau firmware tidak mendukung perintah itu. Periksa username/password web di pengaturan OLT; hindari mencoba berulang (akun bisa terkunci). |
