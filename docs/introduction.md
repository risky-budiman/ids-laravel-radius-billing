# Pendahuluan ISP Management System

Selamat datang di ekosistem **Radius Billing**, solusi manajemen ISP terpadu yang dirancang untuk efisiensi, skalabilitas, dan transparansi keuangan. Sistem ini mengintegrasikan manajemen pelanggan, otomasi penagihan, kontrol jaringan radius, dan akuntansi profesional dalam satu platform yang elegan.

## Filosofi Sistem

Aplikasi ini dibangun dengan tiga pilar utama:
1. **Otomasi**: Mengurangi beban kerja manual melalui siklus billing dan manajemen status isolir otomatis.
2. **Integritas Data**: Memastikan setiap transaksi keuangan tercatat dalam jurnal akuntansi yang akurat.
3. **User Experience**: Memberikan antarmuka yang modern dan premium untuk memudahkan admin, staf billing, maupun teknisi lapangan.

## Struktur Panduan

Menu dokumentasi dikelompokkan sesuai alur kerja:

| Kelompok | Isi |
|---|---|
| **Mulai** | Pendahuluan & Dashboard |
| **Pelanggan & Layanan** | Pelanggan, paket broadband, penagihan & isolir, tiket |
| **Keuangan** | Akuntansi (bagan akun, kas & bank, tutup buku) dan laporan |
| **Operasional** | Jaringan (Radius, OLT, GenieACS), gudang & aset, pengguna & hak akses, pengaturan |
| **Teknis & Server** | Troubleshooting, deploy & server, API aplikasi mobile |

### Cara memakai dokumentasi

- **Cari**: tekan `/` atau `Ctrl K` (Mac: `⌘ K`) dari halaman mana pun, ketik topik (mis. *isolir*, *GenieACS*, *tutup buku*). Hasil mencakup judul halaman dan subjudul; pilih dengan `↑ ↓` lalu `Enter`.
- **Di halaman ini** (kanan, atau tombol lipat di layar kecil) menampilkan subjudul halaman dan menandai bagian yang sedang dibaca.
- Arahkan kursor ke subjudul lalu klik **#** untuk mendapat tautan langsung ke bagian itu (berguna untuk dibagikan ke rekan).
- Tombol **Sebelumnya / Berikutnya** di bawah halaman mengikuti urutan menu; ikon bulan/matahari mengganti tema terang/gelap.

## Navigasi Halaman (Pagination)

Semua daftar panjang (pelanggan, invoice, tiket, log, jurnal, inventaris, perangkat GenieACS, dll.) memakai navigasi halaman yang sama:
- ringkasan **"Menampilkan 51–100 dari 573 data"**;
- tombol **Sebelumnya / Berikutnya** dan nomor halaman ringkas (halaman pertama, sekitar halaman aktif, terakhir; sisanya "…");
- di ponsel cukup **Hal X / Y** dengan tombol panah;
- bila nomor halaman sudah tidak ada (misalnya setelah filter mempersempit hasil), tampil "Halaman X kosong" dengan tautan ke halaman 1.

## Notifikasi

Ikon **lonceng** di kanan atas menampilkan notifikasi yang ditujukan kepada Anda; angka merah = jumlah **belum dibaca** yang sebenarnya.

| Jenis | Penerima |
|---|---|
| **Tiket baru** | Administrator, admin & teknisi yang aktif |
| **Balasan pelanggan** pada tiket | Teknisi yang ditugaskan; bila belum ditugaskan, administrator/admin/teknisi aktif |

Balasan beruntun pada tiket yang sama tidak menumpuk: notifikasi lama tiket itu yang **belum dibaca** diganti dengan yang terbaru (yang sudah dibaca tetap tersimpan).
| **Purchase order baru** | Administrator, admin & kasir yang aktif |

- Panel dibagi **Hari ini / Kemarin / 7 hari terakhir / Lebih lama**, dengan tab **Semua** dan **Belum dibaca**. Klik notifikasi untuk membukanya (otomatis ditandai dibaca); arahkan kursor untuk **tandai dibaca** atau **hapus**.
- **Lihat semua notifikasi** membuka halaman Notifikasi (`/admin/notifications`): daftar lengkap per halaman, tandai semua dibaca, dan **hapus yang sudah dibaca**.
- Notifikasi baru masuk seketika lewat WebSocket (Reverb) dengan bunyi & toast; bila WebSocket tidak tersambung, jumlahnya tetap diperbarui otomatis setiap 60 detik saat tab aktif.
- Notifikasi desktop: klik **Izinkan** pada pop-up, atau **Aktifkan** di panel lonceng setelah pop-up ditutup.

## Dukungan Sistem

Jika Anda menemui kendala yang tidak tercakup dalam panduan ini, silakan merujuk ke bab **Troubleshooting** atau hubungi tim administrator IT perusahaan Anda.

---
*Mulai langkah Anda dengan memahami ringkasan data di halaman **Dashboard**.*
