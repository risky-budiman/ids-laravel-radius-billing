# Kepegawaian: Absensi, Cuti & Penggajian

> **Lokasi Menu:** `Kepegawaian` — *Absensi Saya, Cuti & Izin, Lembur, Slip Gaji* (semua karyawan internal) dan *Kelola HR* (role **HR** & **Administrator**).

Modul ini mencatat kehadiran karyawan, pengajuan cuti/izin/sakit/dinas & lembur yang disetujui HR, lalu menghitung gaji bulanan lengkap dengan potongan absensi, lembur, komisi sales, BPJS, PPh 21 dan jurnal akuntansi otomatis.

## Persiapan (sekali, oleh HR / administrator)

1. **Akun staf** — setiap karyawan butuh akun di `Kelola Staf`. Role baru **HR / Personalia** untuk petugas HR.
2. **Pengaturan HR › Jadwal kerja** — jam masuk/pulang, toleransi terlambat (menit) dan hari kerja. Bawaan: Senin–Sabtu 08:00–17:00, toleransi 10 menit.
3. **Pengaturan HR › Lokasi kantor** — titik koordinat & radius (meter). Ambil koordinat dari Google Maps (klik kanan titik → salin angka).
4. **Pengaturan HR › Hari libur** — tanggal merah & cuti bersama (tidak dihitung hari kerja, tidak ditandai alpa, tidak memotong kuota cuti).
5. **Kelola HR › Data Karyawan** — klik **Atur** per karyawan: jabatan, tanggal masuk, jadwal, **mode absen**, gaji pokok, tunjangan, BPJS, status PTKP. Rekening tujuan gaji diambil dari profil staf.
6. **Pengaturan HR › Aturan & BPJS/PPh** — potongan terlambat/alpa, cara hitung lembur, tarif BPJS, PPh 21 dan akun jurnal.

| Mode absen | Untuk | Aturan |
|---|---|---|
| **Wajib di radius kantor** | staf kantor (admin, kasir, CS, HR) | Absen ditolak bila di luar radius semua lokasi kantor aktif. |
| **Bebas lokasi (lapangan)** | teknisi, sales | Boleh di mana saja; lokasi & jarak ke kantor tetap dicatat. |

## Absen Masuk & Pulang

Bisa dari **aplikasi Admin Portal** atau web (**Kepegawaian › Absensi Saya**):

1. Izinkan akses **lokasi** (dan **kamera** bila selfie wajib).
2. Tunggu lokasi terbaca — halaman menampilkan jarak ke kantor terdekat.
3. Ambil foto selfie, lalu tekan **Absen masuk** / **Absen pulang**.

- Jam yang dipakai adalah **jam server**, bukan jam HP.
- **Terlambat** = menit setelah jam masuk bila melewati toleransi (mis. masuk 08:20, jadwal 08:00, toleransi 10 → telat 20 menit). **Pulang cepat** dicatat bila absen pulang sebelum jam pulang.
- Ditolak bila: lokasi tidak terbaca, akurasi GPS lebih buruk dari ±300 m, aplikasi melaporkan **lokasi palsu** (mock location), tanpa selfie (bila wajib), di luar radius (mode kantor), atau sudah absen.
- Foto disimpan privat — hanya karyawan itu dan HR yang bisa membukanya.
- **Shift malam**: jadwal yang jam pulangnya lebih awal dari jam masuk (mis. 22:00–06:00) dianggap pulang keesokan hari. Absen pulang setelah tengah malam menutup absensi tanggal masuk (maks. 20 jam), dan koreksi manual 22:00–06:10 dicatat pulang esok harinya.
- **Alpa otomatis**: setiap hari pukul 23:55, karyawan aktif yang tidak absen & tidak cuti pada hari kerjanya ditandai *Alpa* (bisa dimatikan di Pengaturan HR). Manual: `php artisan hr:mark-absent --date=2026-12-01`.

## Cuti, Izin, Sakit & Dinas Luar

Karyawan mengajukan di **Cuti & Izin** (atau aplikasi): jenis, tanggal, alasan, lampiran (wajib untuk jenis tertentu, mis. surat dokter).

- Jumlah hari dihitung dari **hari kerja** saja (tanpa hari libur & hari non-kerja jadwal).
- **Kuota** (mis. Cuti Tahunan 12 hari) dikurangi pengajuan yang menunggu & disetujui di tahun itu.
- Tidak bisa tumpang tindih dengan pengajuan lain; paling lama 3 bulan; paling jauh 30 hari ke belakang.
- HR & administrator mendapat notifikasi, lalu memutuskan di **Kelola HR › Persetujuan**. Saat disetujui, absensi hari-hari itu terisi otomatis (Cuti/Sakit/Izin/Dinas luar). Penolakan wajib diberi alasan.
- HR **tidak bisa memutuskan pengajuannya sendiri** — harus HR lain atau administrator.
- Cuti yang sudah disetujui bisa dibatalkan HR; absensi yang terisi otomatis ikut dihapus.

Jenis bawaan (ubah di **Pengaturan HR › Jenis cuti/izin**):

| Jenis | Dicatat sebagai | Dibayar | Kuota | Lampiran |
|---|---|---|---|---|
| Cuti Tahunan (CT) | Cuti | Ya | 12 hari | — |
| Sakit (SKT) | Sakit | Ya | — | Wajib |
| Izin (IZN) | Izin | **Tidak** (dipotong seperti alpa) | — | — |
| Dinas Luar (DL) | Dinas luar (dihitung hadir) | Ya | — | — |
| Cuti Khusus (CK) | Cuti | Ya | — | Wajib |

## Lembur

Karyawan mengajukan di **Lembur**: tanggal, jam mulai–selesai, pekerjaan. HR menyetujui (boleh mengurangi menit yang dibayar) atau menolak. Lembur yang disetujui dibayar di gaji bulan tanggal lemburnya.

Perhitungan (Pengaturan HR):
- **Kepmenakertrans 102/2004** (bawaan): upah per jam = (gaji pokok + tunjangan tetap) ÷ 173. Hari kerja: jam pertama 1,5×, jam berikutnya 2×. Hari istirahat/libur: 8 jam pertama 2× (7 jam bila jadwal 6 hari kerja), jam berikutnya 3×, selanjutnya 4×.
- **Flat**: jam × tarif per jam (tarif di Data Karyawan, atau tarif bawaan).

## Rekap Absensi (HR)

**Kelola HR › Rekap Absensi**:
- **Harian** — ringkasan hadir/terlambat/cuti/alpa/belum absen, jam, lokasi (tautan Google Maps), jarak, sumber (app/web/manual) dan foto. Tombol **Ubah** untuk koreksi.
- **Rekap bulanan** — per karyawan: hari kerja, hadir, terlambat (kali & menit), cuti/izin/sakit, alpa, lupa absen pulang. **Unduh CSV**.
- Klik nama karyawan untuk riwayat sebulan dan form **Isi / koreksi manual** (wajib alasan; tercatat di Log Aktivitas).

## Penggajian

**Kelola HR › Penggajian** → pilih bulan → **Buat penggajian**. Slip dihitung untuk karyawan yang *ikut penggajian* dan bekerja di bulan itu.

| Baris | Perhitungan |
|---|---|
| Gaji pokok & tunjangan tetap | Penuh; diprorata (hari kerja dijalani ÷ hari kerja bulan itu) bila masuk/berhenti di tengah bulan. |
| Tunjangan per hari | Nominal × jumlah hari **hadir** (termasuk dinas luar). |
| Lembur | Lembur yang disetujui di bulan itu. |
| Komisi sales | Saldo komisi yang belum dicairkan (bila diaktifkan). |
| Potongan terlambat | Per kali atau per menit × nominal (bawaan: tidak dipotong). |
| Potongan alpa / izin tidak dibayar | (gaji pokok + tunjangan tetap) ÷ hari kerja × jumlah hari. |
| BPJS karyawan | Kesehatan 1% (batas upah Rp12 jt), JHT 2%, JP 1% (batas upah JP Rp11.086.300 sejak iuran Maret 2026; naik tiap Maret — ubah di Pengaturan HR). |
| BPJS perusahaan | Kesehatan 4%, JHT 3,7%, JP 2%, JKK 0,24%, JKM 0,3% — dicatat di slip sebagai "ditanggung perusahaan". |
| PPh 21 | Lihat di bawah. |
| Cicilan pinjaman karyawan | Otomatis dari pinjaman yang berjalan (lihat *Pinjaman Karyawan*). |
| Potongan tetap lain | Dari komponen potongan di Data Karyawan. |

Penggajian bulan berjalan menampilkan peringatan: hari hadir, alpa & tunjangan harian baru dihitung sampai hari itu — **Hitung ulang** setelah akhir bulan. Draf bisa diperiksa per karyawan (**Rincian**), ditambah **baris manual** (bonus, THR, kasbon, potongan lain) dan **Hitung ulang** kapan saja — baris manual tetap dipertahankan.

### PPh 21 (PP 58/2023)

- **Januari–November**: Tarif Efektif Rata-rata (TER) bulanan × penghasilan bruto. Kategori TER dari status PTKP: **A** = TK/0, TK/1, K/0 · **B** = TK/2, TK/3, K/1, K/2 · **C** = K/3.
- **Bruto** = pendapatan kena pajak − potongan absensi + premi BPJS Kesehatan, JKK & JKM yang dibayar perusahaan.
- **Desember** (atau bulan terakhir karyawan berhenti): PPh setahun dengan tarif Pasal 17 (5%/15%/25%/30%/35%) setelah biaya jabatan 5% (maks. Rp500.000/bulan), iuran JHT+JP karyawan dan PTKP, dikurangi PPh yang sudah dipotong Januari–November. Hasil negatif = lebih potong, dikembalikan di slip.
- Perhitungan memakai slip yang sudah **disetujui** di tahun itu — jadi penggajian dibuat & disetujui berurutan setiap bulan.
- Tabel TER & PTKP mengikuti peraturan yang berlaku saat modul dibuat; periksa bila ada perubahan peraturan. PPh 21 bisa dimatikan di Pengaturan HR.

### Setujui, Bayar & Jurnal

Bawaan: **HR** menyusun draf; **Administrator** menyetujui & membayar (bisa diberikan ke HR lewat *Hak Akses per Role*, fitur *Kepegawaian*).

1. **Setujui & jurnal** — dibuat jurnal `PAYROLL-YYYY-MM` bertanggal akhir bulan gaji (atau hari ini bila bulan belum selesai):

   | Akun | Debit | Kredit |
   |---|---|---|
   | Beban Gaji (pendapatan − potongan absensi, tanpa komisi) | ✓ | |
   | 2105 Hutang Insentif Sales (komisi yang ikut dibayar) | ✓ | |
   | Beban BPJS Perusahaan | ✓ | |
   | Utang BPJS (karyawan + perusahaan) | | ✓ |
   | Utang PPh 21 | | ✓ |
   | Piutang Karyawan (kasbon & potongan lain) | | ✓ |
   | Utang Gaji (gaji bersih) | | ✓ |

   Karyawan mendapat notifikasi dan bisa melihat slipnya. Komisi sales yang ikut dibayar tercatat sebagai pencairan (saldo komisi berkurang).
2. **Tandai dibayar** — pilih rekening & tanggal: jurnal `PAYROLL-PAY-YYYY-MM` (Dr Utang Gaji / Cr Kas-Bank) dan saldo rekening berkurang (mutasi "Pembayaran gaji"). Transfer ke tiap karyawan tetap dilakukan di bank — unduh **daftar transfer (CSV)** berisi nama, rekening & gaji bersih.
   Pembayaran ditolak bila saldo rekening kurang dari total gaji bersih. Mutasi kas "Pembayaran gaji" terkunci — tidak bisa diubah/dihapus di Kas & Bank agar jurnal gaji tetap sama dengan saldo.
3. Salah sebelum dibayar? **Kembalikan ke draf** — jurnal akrual & pencairan komisinya dihapus.

Setoran BPJS & PPh 21 ke negara dicatat sebagai pengeluaran biasa di Kas & Bank dengan kategori akun Utang BPJS / Utang PPh 21.

Akun jurnal dibuat otomatis saat update (dipakai akun sejenis yang sudah ada): **5102 Beban Gaji**, **5121 Beban BPJS Perusahaan**, **2106 Utang Gaji**, **2107 Utang BPJS**, **2108 Utang PPh 21**, **1107 Piutang Karyawan (Kasbon)** — bisa diganti di Pengaturan HR. Periode yang sudah **tutup buku** tidak bisa dijurnal.

## Pinjaman Karyawan (Kasbon)

**Kepegawaian › Pinjaman Saya** (karyawan) dan **Kelola HR › Pinjaman Karyawan** (HR). Pinjaman dicicil otomatis dari gaji tiap bulan sampai lunas, dan bisa dilunasi lebih cepat secara tunai.

| Tahap | Siapa | Yang terjadi |
|---|---|---|
| 1. Pengajuan | Karyawan (web/aplikasi) atau HR atas nama karyawan | Nominal, lama cicilan (1–36 bulan), keperluan. Perkiraan cicilan = nominal ÷ bulan, dibulatkan ke atas ke ribuan. Hanya satu pengajuan yang menunggu per karyawan. |
| 2. Persetujuan | HR (bukan untuk pinjamannya sendiri) | Menetapkan nominal, **cicilan per bulan** dan **gaji bulan pertama yang dipotong**; halaman menghitung jumlah potongan, cicilan terakhir dan persentase cicilan dari gaji pokok. Penolakan wajib alasan. |
| 3. Pencairan | Administrator (bisa diberikan ke HR lewat Hak Akses per Role) | Pilih rekening & tanggal; saldo rekening berkurang. Jurnal `LOAN-PJ-…`: **Dr Piutang Karyawan (1107) / Cr Kas-Bank**. Ditolak bila saldo kurang. |
| 4. Cicilan dari gaji | Otomatis saat penggajian | Slip memuat baris *Cicilan pinjaman PJ-… ke-n (sisa setelah ini Rp …)* sebesar **cicilan atau sisa, mana yang lebih kecil**. Bila gaji bersih tidak cukup, potongan dikurangi sampai gaji bersih Rp0 (tidak minus) dan ditandai "dikurangi". Saat gaji **disetujui**, potongan dicatat sebagai pembayaran pinjaman (bagian jurnal gaji: Cr Piutang Karyawan). |
| 5. Bayar tunai / transfer | Administrator | Kapan saja, maksimal sebesar sisa: jurnal **Dr Kas-Bank / Cr Piutang Karyawan**, saldo rekening bertambah. |
| 6. Lunas | Otomatis | Saat sisa = 0 status menjadi **Lunas** dan karyawan mendapat notifikasi. |

**Perhitungan yang ditampilkan** di halaman pinjaman (karyawan & HR):
- **Sisa = pokok − total semua pembayaran** (potong gaji + tunai), lengkap dengan bilah progres.
- **Riwayat**: pencairan lalu setiap pembayaran, dengan sisa pinjaman setelah masing-masing.
- **Rencana cicilan sampai lunas**: mulai bulan potongan berikutnya, cicilan per bulan dan sisa setelahnya; cicilan terakhir menyesuaikan sisa; ditutup tanda **LUNAS** dan perkiraan bulan lunas.

Contoh: pinjaman Rp2.500.000, cicilan Rp1.000.000 mulai gaji November → potong gaji Nov Rp1.000.000 (sisa Rp1.500.000) → bayar tunai Rp500.000 (sisa Rp1.000.000) → potong gaji Des Rp1.000.000 → **Lunas**.

Lainnya:
- **Ubah cicilan** atau **tunda potongan gaji** sementara dari halaman pinjaman (berlaku untuk penggajian yang dihitung sesudahnya; draf yang ada → Hitung ulang).
- Gaji yang **dikembalikan ke draf** membatalkan pembayaran dari gaji itu; pinjaman yang sempat lunas kembali berjalan.
- Pembayaran tunai ditolak selama ada **draf** penggajian yang sudah memuat cicilan pinjaman itu (setujui atau hitung ulang drafnya dulu) agar tidak terpotong dua kali.
- Mutasi kas pencairan & pembayaran pinjaman terkunci di Kas & Bank.
- **Gaji tidak bisa disetujui** bila potongan pinjaman di drafnya melebihi sisa pinjaman saat ini (mis. draf bulan lain sudah disetujui lebih dulu) — klik **Hitung ulang** dulu, agar tidak terpotong dua kali.
- **Karyawan berhenti kerja**: bila tanggal berhenti jatuh di bulan gaji itu, **seluruh sisa** pinjaman ditagih di gaji terakhir (sebatas gaji bersihnya, termasuk pinjaman yang ditunda/belum mulai); kekurangannya dicatat sebagai pembayaran tunai. Halaman Data Karyawan menampilkan peringatan bila masih ada pinjaman berjalan.
- Pinjaman yang belum dicairkan bisa dibatalkan (karyawan saat masih menunggu; HR sampai sebelum pencairan).

## Slip Gaji Karyawan

**Kepegawaian › Slip Gaji** (atau aplikasi) menampilkan slip setelah gaji disetujui: kehadiran, pendapatan, potongan, gaji bersih dan BPJS yang ditanggung perusahaan. Tombol **Cetak / simpan PDF** memakai fitur cetak browser.

## API Aplikasi Admin Portal

Di aplikasi Android menu **Absensi & Cuti** (semua role internal; CS & HR langsung membuka menu ini): tab *Absen* (tombol Absen Masuk/Pulang membuka kamera selfie lalu mengambil lokasi GPS — izinkan lokasi & kamera), *Cuti & Izin* (bisa memotret lampiran), *Lembur*, *Pinjaman* (ajukan, sisa, riwayat & rencana cicilan), *Slip Gaji*, dan *Persetujuan* khusus HR. Lokasi diambil dari GPS bawaan HP (tanpa Google Play Services); lokasi palsu ditolak server.

Jam boleh diketik `08:00`, `08.00` atau `8:00` (form web & aplikasi diseragamkan ke JJ:MM).

Semua di bawah `/api/v1/admin/hr` dengan token staf (bukan mitra):

| Metode & path | Kegunaan |
|---|---|
| `GET /me` | Data karyawan, jadwal, absensi hari ini, `can_check_in`/`can_check_out`, lokasi kantor, jenis cuti & sisa kuota, `is_hr` |
| `POST /attendance/check-in`, `/attendance/check-out` | multipart: `latitude`, `longitude`, `accuracy`, `is_mocked`, `photo` (gambar ≤ 4 MB). Gagal aturan → 422 + `message` |
| `GET /attendance?month=YYYY-MM` | Riwayat absensi |
| `GET/POST /leaves`, `POST /leaves/{id}/cancel` | Pengajuan cuti/izin (`leave_type_id`, `start_date`, `end_date`, `reason`, `attachment`) |
| `GET/POST /overtime`, `POST /overtime/{id}/cancel` | Pengajuan lembur (`date`, `start_time`, `end_time` HH:MM, `reason`) |
| `GET /payslips`, `GET /payslips/{id}` | Slip gaji yang sudah disetujui |
| `GET/POST /loans`, `POST /loans/{id}/cancel` | Pinjaman saya (pokok, dibayar, sisa, riwayat, `schedule` rencana cicilan); ajukan: `amount`, `tenor`, `reason` |
| `GET /approvals`, `POST /approvals/leaves/{id}`, `POST /approvals/overtime/{id}`, `POST /approvals/loans/{id}` | Khusus HR: `decision` = approve/reject, `note` (wajib saat menolak), `minutes` (lembur); pinjaman: `amount`, `installment`, `start_period` (opsional, bawaan = yang diajukan & bulan ini) |

Role CS & HR kini juga bisa login ke aplikasi (untuk absensi).
