# Manajemen Pengguna & Hak Akses

> **Lokasi Menu:** `Sistem > Pengguna` (khusus **Administrator**)

Keamanan sistem bergantung pada pengelolaan akun staf dan hak aksesnya.

## Peran Pengguna (Roles)

| Role | Ringkasan akses |
|---|---|
| **Administrator** | Akses penuh: pengaturan aplikasi, pengguna, NAS, log, NOC & OLT (termasuk tambah/ubah/hapus OLT). |
| **Admin** | Operasional & keuangan: pelanggan, tagihan, keuangan, impor/ekspor pelanggan, menyetujui pengajuan ganti paket. Tidak bisa mengubah pengaturan aplikasi & akun staf. |
| **Teknisi** | Aktivasi (wizard), dismantle, tiket, NOC & pemantauan OLT (tanpa mengubah konfigurasi OLT). Di data pelanggan hanya mengubah kontak & wilayah/STO/STB; ganti paket lewat pengajuan. |
| **Kasir** | Penerimaan pembayaran & setoran kas. |
| **Sales** | Mendaftarkan pelanggan baru. Hanya melihat pelanggan referalnya sendiri. Di data pelanggan hanya mengubah kontak; ganti paket lewat pengajuan; tidak melihat password PPPoE. |
| **Customer Service (CS)** | Tiket, mendaftarkan pelanggan baru, ubah kontak pelanggan, reset FUP & putus sesi, melihat tagihan & status; ganti paket hanya lewat **pengajuan** yang disetujui admin. Bisa memakai aplikasi staf (pelanggan, tiket, absensi). |
| **HR / Personalia** | Data karyawan, rekap & koreksi absensi, persetujuan cuti/izin/lembur, menyusun draf gaji, pengaturan HR. Menyetujui & membayar gaji bawaannya administrator. Tidak mengakses data pelanggan & keuangan. |
| **Finance / Akuntan** | Akuntansi (jurnal, tutup buku, pajak, laporan), Kas & Bank, mutasi & rekonsiliasi bank, gateway, piutang, KPI, aset & penyusutan, komisi sales. Ubah/hapus transaksi Kas & Bank hanya bisa **diajukan** bila *Persetujuan kas* aktif. Invoice hanya **lihat** & **hapus buku**; tidak menerima pembayaran dan tidak mengakses data pelanggan. Bagan akun (COA) & pengaturan tetap administrator. |
| **Supervisor Teknisi / NOC** | Semua hak **Teknisi**, ditambah **Rekap Tiket** (kinerja tim). Ikut menerima notifikasi tiket baru. |
| **Manajemen (lihat saja)** | Hanya **melihat**: dashboard lengkap (termasuk keuangan), KPI, laporan keuangan, piutang, rekap tiket, pelanggan, tiket, invoice, kas & bank. Semua form simpan/ubah/hapus ditolak. |
| **Partner / Mitra** | Hanya halaman mitranya sendiri: pelanggan yang dibawa, komisi, saldo & pengajuan penarikan, serta profil. |

Dasbor, data keuangan dan Log Aktivitas hanya tampil untuk role yang berhak (lihat *Dasbor*).

Semua role internal (bukan Mitra) memakai menu **Kepegawaian**: Absensi Saya, Cuti & Izin, Lembur dan Slip Gaji — lihat *Kepegawaian*.

### Hak Akses per Role (bisa diatur administrator)

Menu **Pengaturan & Keamanan › Hak Akses per Role** (khusus administrator) menampilkan tabel fitur × role: **Penuh** (semua halaman & aksi), **Lihat** (hanya halaman baca), **Sebagian**, atau **—**.

**Mengubah akses:**
- Klik sel fitur sebuah role lalu pilih **Penuh**, **Lihat saja** (halaman baca; form tambah/ubah & simpan ditolak) atau **Tidak ada**.
- Klik nama fitur untuk membuka rincian, lalu atur **per aksi** (✓ Boleh / · Tidak).
- Sel yang diubah dari bawaan diberi **titik biru**; pilih **Kembalikan ke bawaan** di sel itu, atau **Kembalikan semua ke bawaan** di kanan atas.

Perubahan langsung berlaku untuk menu sidebar, tombol di halaman dan pemeriksaan di server (pengguna terkait cukup memuat ulang halaman). Setiap perubahan tercatat di Log Aktivitas (`role_permissions_updated`).

Role **Finance**, **Supervisor** dan **Manajemen** punya bawaan sendiri (lihat tabel peran) yang tetap bisa ditambah/dikurangi di sini; bawaannya tidak pernah melebihi hak role Admin, dan Manajemen hanya mendapat halaman baca.

**Pengaman:** role **Administrator** selalu penuh; fitur bertanda 🔒 — **Kelola Staf, Hak Akses, Backup & Restore, Pembaruan sistem** — selalu khusus administrator dan tidak bisa diberikan ke role lain. Beberapa aksi punya pemeriksaan tambahan di dalam halaman (mis. kolom pelanggan khusus administrator), dan aplikasi mobile (API) memakai aturan bawaan.

## Panduan Singkat per Role

**Administrator** — pemilik sistem
- Harian: cek Dashboard, Piutang (*akan diisolir*), Rekap Tiket, peringatan NOC.
- Mengatur staf & hak akses, Pengaturan Aplikasi/Isolir/Instalasi/Invoice & Portal, Integrasi (gateway, WhatsApp, GenieACS, Bot NOC), OLT (tambah/ubah/hapus), Backup.
- Menyetujui pengajuan ganti paket, hapus buku piutang macet, tutup buku.

**Admin** — operasional & keuangan
- Daftarkan & ubah pelanggan, invoice & pembayaran (manual/massal), cocokkan Mutasi Bank yang menunggu, impor/ekspor pelanggan.
- Kas & Bank, jurnal, laporan keuangan, KPI; menyetujui pengajuan ganti paket.

**Teknisi** — lapangan & jaringan
- Ambil tiket (*Tiket*), jalankan **wizard aktivasi** (pilih ONU dari OLT, modem & material, BA instalasi) dan **dismantle**.
- Pantau NOC, OLT (port, ONU, *Pekerjaan di OLT*, allow/reboot ONU HSGQ) dan modem di GenieACS (sinkron, Wi-Fi, PPPoE).
- Di data pelanggan hanya mengubah kontak & lokasi; ganti paket lewat pengajuan.

**Kasir** — penerimaan uang
- Terima pembayaran invoice, lalu **Setoran Kasir** ke rekening; lihat Piutang.

**Sales** — pendaftaran
- Daftarkan pelanggan baru, pantau *Referal Saya* dan *Dompet & Mutasi* komisi.
- Hanya melihat pelanggan **referalnya sendiri**: daftar, peta, pencarian, detail, tiket dan aplikasi staf. Pelanggan sales lain tidak muncul, dan membukanya lewat tautan menampilkan "tidak ditemukan".
- Pelanggan yang didaftarkan akun Sales otomatis menjadi referalnya dan berstatus Menunggu aktivasi (Sales tidak bisa langsung mengaktifkan). Tarif komisi tetap diatur admin.
- Batasan ini hanya untuk akun ber-role Sales. Staf lain yang ditandai **+ Sales** tetap melihat semua pelanggan.

**Customer Service (CS)** — layanan pelanggan
- Tiket & keluhan, ubah kontak pelanggan, lihat tagihan & status, ajukan ganti paket (disetujui admin).
- **Daftarkan pelanggan baru**: pelanggan yang didaftarkan CS selalu berstatus Menunggu aktivasi (aktivasi tetap lewat wizard teknisi/admin).
- **Reset FUP** di halaman detail pelanggan dan **Disconnect** sesi di Pengguna Online untuk keluhan lambat / tidak bisa konek. *Tutup Paksa* sesi tetap khusus admin & teknisi.
- **Aplikasi staf**: menu pelanggan (lihat, daftar, ubah kontak, reset FUP) dan tiket, selain absensi & cuti.
- Tetap tidak bisa: edit data tagihan/teknis pelanggan, aksi massal status, aktivasi, tandai lunas.

**HR / Personalia** — kepegawaian
- Harian: Rekap Absensi (siapa belum absen/terlambat), Persetujuan cuti/izin/lembur.
- Bulanan: Penggajian › buat & periksa draf, lalu minta administrator menyetujui & membayar.
- Pinjaman karyawan: setujui nominal & cicilan; pencairan dan pembayaran tunai oleh administrator.

**Finance / Akuntan** — pembukuan
- Harian: cocokkan Mutasi Bank & Rekonsiliasi, catat pemasukan/pengeluaran di Kas & Bank, pantau Piutang.
- Bulanan: periksa laporan Laba Rugi/Neraca/Arus Kas, pajak, penyusutan aset, lalu **tutup buku**.
- Hapus buku invoice macet. Pembayaran invoice tetap diterima kasir/admin.

**Supervisor Teknisi / NOC** — koordinator lapangan
- Semua pekerjaan teknisi (tiket, aktivasi, dismantle, NOC, OLT, GenieACS) plus **Rekap Tiket** untuk memantau beban & kinerja tim.

**Manajemen (lihat saja)** — direksi/pemilik
- Dashboard lengkap, KPI, laporan keuangan & piutang, rekap tiket. Tidak bisa mengubah data apa pun.

**Mitra** — hanya halaman mitranya (pelanggan yang dibawa, komisi, penarikan).

Rincian akses tiap halaman & aksi: **Hak Akses per Role**.

## Akun Mitra (Partner / Reseller)

Admin membuat akun mitra di **Manajemen > Mitra & Reseller** (menu muncul bila modul mitra diaktifkan di pengaturan), lengkap dengan besaran komisi (persen atau nominal tetap) dan rekening bank.

Setelah login, mitra langsung masuk ke **halaman mitranya** (bukan dasbor staf):
- Daftar pelanggan yang terhubung ke mitra tersebut dan riwayat komisi.
- Saldo komisi; tombol **Ajukan Penarikan** (minimal Rp 10.000, maksimal sebesar saldo).
- **Riwayat penarikan** dan **Profil** (ganti password).

Mitra tidak bisa membuka halaman mitra lain, daftar pelanggan, tagihan maupun menu staf lainnya. Pengajuan penarikan diproses admin (setujui, tandai dibayar dari rekening kas/bank, atau tolak).

## Membuat & Mengubah Akun Staf

**Kelola Staf** (administrator) menampilkan ringkasan (total staf, online sekarang, berapa yang sudah 2FA, role yang wajib 2FA), **kebijakan keamanan login**, dan daftar staf dengan filter per role, status (aktif / nonaktif / tanpa 2FA) dan pencarian nama/email. Per staf: peran, status, keamanan login, **aktivitas** (online sekarang atau kapan terakhir aktif, dan kapan terakhir masuk dari log login). Aksi: **Ubah**, dan menu ⋮ — nonaktifkan/aktifkan, keluarkan dari semua perangkat, reset verifikasi 2 langkah, hapus akun. Akun portal pelanggan tidak ikut terdaftar. Kolom Status & keamanan digabung dan tombol Ubah berupa ikon pensil, agar kolom aksi (Ubah, ⋮) tidak terpotong di layar laptop. Tidak ada halaman detail staf: alamat `/admin/users/{id}` diarahkan ke halaman **Ubah**. Form tambah/ubah menampilkan keterangan setiap role, termasuk Finance, Supervisor dan Manajemen; pilihan *juga sales* tersedia untuk Administrator, Admin, Teknisi, Kasir, CS, HR, Finance dan Supervisor.

**Aplikasi staf** (Pengaturan › Staf, mulai v1.23.4): daftar hanya berisi akun staf (bukan pelanggan) dengan role, label **+ Sales** dan **2FA**. Ketuk staf untuk **Ubah** (nama, email, role, telepon, password baru opsional, juga sales), **Keluarkan dari semua perangkat** atau **Hapus**; sakelar mengaktifkan/menonaktifkan akun. Aturannya sama dengan web (dijalankan oleh layanan yang sama), dan alasan penolakan, mis. administrator aktif terakhir, ditampilkan di aplikasi.

Buka **Kelola Staf > Tambah staf**:
- Gunakan email aktif; password minimal **8 karakter** (berlaku juga untuk API aplikasi staf).
- Pilih role sesuai tanggung jawab. Role yang tersedia sama di web dan API.

Aturan saat mengubah akun:
- **Mengedit administrator lain tidak mengubah role-nya** kecuali Anda memilih role lain (dulu tersimpan sebagai Admin).
- **Role akun sendiri tidak bisa diubah**, dan akun sendiri tidak bisa dinonaktifkan atau dihapus.
- **Administrator aktif terakhir** tidak bisa diturunkan, dinonaktifkan atau dihapus.
- Perubahan role tercatat di **Log Aktivitas** (`user_role_changed`).

### Penanda "Juga Sales"

Sakelar **Aktifkan Fungsi Sales** memberi staf internal (administrator, admin, teknisi, kasir, CS, HR, finance, supervisor) akses sales tambahan: dashboard sales, tambah pelanggan, dan bisa dipilih sebagai referal yang mendapat komisi. Akun seperti ini ditandai label **+ Sales** di daftar staf. Penanda diabaikan untuk role Sales (sudah otomatis) dan **Mitra**.

Penanda ini hanya **menambah** akses, tidak mengurangi hak role asli. Batasan khusus sales (tidak boleh menjalankan wizard aktivasi atau mengubah status pelanggan lewat aksi massal) hanya berlaku untuk akun ber-role **Sales**. Admin/administrator **+ Sales** tetap bisa mengaktivasi, mengisolir, membatalkan registrasi dan menghapus pelanggan.

### Menghapus Akun

Akun yang **sudah punya riwayat** — tiket, balasan tiket, komisi, jurnal, transaksi kas, mutasi gudang, pelanggan referal, Log Aktivitas, dll. — **tidak bisa dihapus**. Sistem menampilkan riwayat yang ditemukan; **nonaktifkan** akun tersebut. Hanya akun yang belum pernah dipakai (mis. salah buat) yang bisa dihapus, dan penghapusannya tercatat (`user_deleted`).

## Verifikasi Dua Langkah (2FA)

Selain password, masuk memerlukan **kode 6 digit** dari aplikasi authenticator di HP (Google Authenticator, Authy, Microsoft Authenticator). Akun tetap aman walau password bocor.

**Mengaktifkan (setiap staf, di Profil › Verifikasi dua langkah):**
1. Klik **Aktifkan verifikasi dua langkah**, lalu pindai **QR code** dengan aplikasi authenticator (atau ketik kode manualnya).
2. Masukkan kode 6 digit dari aplikasi → **Aktifkan**.
3. Simpan **8 kode cadangan** yang tampil (sekali saja). Masing-masing berlaku sekali untuk masuk bila HP hilang. Kode cadangan baru bisa dibuat kapan saja (dengan password); kode lama tidak berlaku lagi.

**Saat masuk:** setelah password benar, halaman meminta kode 6 digit (atau *HP hilang? Pakai kode cadangan*). Akun belum dianggap masuk sebelum kode benar. Kode berlaku ±30 detik dan **tidak bisa dipakai dua kali**; 5 kode salah → tunggu 1 menit; halaman kode berlaku 10 menit. Kode salah & pemakaian kode cadangan tercatat di Log Aktivitas.

**Percayai perangkat ini (30 hari):** di halaman kode ada centang *Percayai perangkat ini selama 30 hari*. Bila dicentang, perangkat/browser itu **tidak diminta kode 6 digit lagi** selama 30 hari (password tetap diminta bila sesi habis; centang juga **Ingat saya** di halaman login agar jarang perlu login). Perangkat lain tetap diminta kode.
- Jangan dicentang di komputer bersama / milik orang lain.
- Tanda perangkat tepercaya otomatis **tidak berlaku** bila: password diganti, 2FA dinonaktifkan/direset, lewat 30 hari, atau dicabut.
- **Profil › Verifikasi dua langkah › Cabut semua perangkat tepercaya** (dengan password): semua perangkat, termasuk yang sedang dipakai, diminta kode lagi saat masuk berikutnya. Lakukan bila HP/laptop hilang.
- Tombol **Reset sesi** administrator (Kelola Staf) juga mencabut *Ingat saya* dan semua perangkat tepercaya staf itu.
- Tercatat di Log Aktivitas: perangkat ditandai tepercaya, dan pencabutan.

**Administrator (Kelola Staf):**
- **Wajib untuk role** — centang role yang wajib 2FA (bawaan: tidak ada). Semua role staf internal bisa diwajibkan, termasuk Finance, Supervisor dan Manajemen. Staf role itu yang belum mengaktifkan hanya bisa membuka **Profil** sampai mengaktifkannya, dan tidak bisa menonaktifkannya sendiri.
- Lencana **2FA** / **2FA belum** di daftar staf; tombol **2FA** mereset verifikasi staf yang kehilangan HP & kode cadangan (staf itu lalu mengaktifkan ulang).

**Aplikasi mobile staf:** login API (`POST /api/v1/admin/login`) untuk akun ber-2FA menjawab **202** `{"two_factor_required": true}` bila belum mengirim kode; kirim ulang dengan field `code` (kode 6 digit atau kode cadangan). Kode salah → 422. Akun tanpa 2FA tidak berubah. Perbarui aplikasi mobile sebelum mewajibkan 2FA untuk role yang memakai aplikasi. **Aplikasi Admin-Portal versi 09/12/2026** sudah mendukungnya: setelah email & password, aplikasi meminta *Kode 6 digit / kode cadangan* (tombol *Ganti akun / batal* untuk kembali).

**Hak akses aplikasi Admin-Portal = hak akses web** (mulai 09/12/2026). Setiap endpoint API aplikasi memeriksa halaman web yang setara, jadi aturan role, hak role baru (Finance, Supervisor, Manajemen lihat saja), penanda *juga sales*, dan pengecualian di **Hak Akses per Role** berlaku sama di web dan aplikasi. Aplikasi mengambil ulang hak akses tiap kali dibuka: perubahan di Hak Akses per Role langsung terlihat tanpa login ulang. Tombol aksi (tambah, ubah, hapus, bayar, kick, reboot, tutup buku, dll.) juga hanya tampil bila halaman/aksi web setaranya boleh.

Menu bawaan per role (tanpa pengecualian):

| Role | Menu aplikasi |
| --- | --- |
| Administrator | semua, termasuk Pengaturan & Staff dan server GenieACS |
| Admin | Pelanggan, Paket, Tagihan, Tiket, Online Users, Gudang, Keuangan, Akuntansi (tanpa NOC & GenieACS, sama dengan web) |
| Teknisi, Supervisor | Pelanggan, Paket, Tiket, NOC & OLT, GenieACS, Online Users, Gudang, Keuangan (kas milik sendiri) |
| Kasir | Paket, Tagihan, Keuangan |
| Sales | Pelanggan, Paket, Tiket |
| CS | Pelanggan, Paket, Tagihan (lihat & kirim WA), Tiket, Online Users |
| HR | Paket (+ persetujuan di Absensi & Cuti) |
| Finance | Paket, Tagihan (lihat), Keuangan, Akuntansi |
| Manajemen | lihat saja: Pelanggan, Paket, Tagihan, Tiket, Online Users, Keuangan, Akuntansi |
| Mitra | Dashboard |

Semua staf kecuali mitra juga punya **Dashboard** dan **Absensi & Cuti**. Staf bertanda *juga sales* mendapat menu Pelanggan & Tiket. Aplikasi versi lama (sebelum 09/12/2026) tetap berjalan, tetapi menunya belum mengikuti Hak Akses per Role; server tetap menolak aksi yang tidak diizinkan.

Bila aksi di aplikasi ditolak server, aplikasi kini menampilkan alasan dari server (mis. "Kategori wajib diisi.", "Akun ini tidak punya akses ke fitur ini."), bukan sekadar "Gagal". Sama dengan web, menambah barang gudang dari aplikasi wajib memilih kategori, dan tiket aktivasi ditutup lewat Wizard Aktivasi (tombol Tutup Tiket disembunyikan).

Tambah staf dari aplikasi kini menampilkan semua role yang dikenal sistem (dulu pilihan *customer_service* selalu ditolak).

Secret disimpan terenkripsi (APP_KEY — jangan diganti), kode cadangan hanya sebagai hash; keduanya tidak pernah tertulis di Log Aktivitas.

## Keamanan Data

- **Log Aktivitas**: administrator memantau perubahan penting (keuangan, pengaturan, OLT, role) di menu **Log Aktivitas**.
- **Verifikasi dua langkah**: lihat bagian di atas; disarankan wajib untuk Administrator & Admin.
- **Blokir akses**: bila staf berhenti bekerja, **nonaktifkan** akunnya daripada menghapus, agar riwayat transaksi tetap terjaga. Tombol **Reset sesi** mengeluarkan akun dari semua perangkat (termasuk *Ingat saya* dan perangkat tepercaya 2FA).

---
*Peringatan: jangan membagikan satu akun Administrator ke lebih dari satu orang — buat akun terpisah agar setiap perubahan bisa ditelusuri.*
