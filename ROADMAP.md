# 🚀 OLT Management System Roadmap (Smart OLT Vision)

> **Diperbarui 2026-11-24** — status dicocokkan dengan kode. Semua item selesai; fitur yang mengubah tagihan/login tersedia sebagai **Fitur Opsional** (bawaan nonaktif).

Tujuan utama adalah membangun sistem manajemen ISP yang terintegrasi penuh: OLT Lifecycle, Billing Otomatis, GIS Infrastruktur, dan Enterprise ERP.

---

## 📅 FASE 1: Modul Administrasi Keuangan & Akuntansi (DONE)
*Transformasi billing menjadi sistem keuangan yang komprehensif.*
- [x] **Manajemen Kas & Bank**: Master Rekening, Mutasi, Rekonsiliasi, Saldo Staff, Pengeluaran, dan Kasir.
- [x] **Buku Besar & Jurnal (General Ledger)**: Chart of Accounts (CoA), Jurnal Umum, Auto-Journal dari Billing, Laporan Laba Rugi, dan Neraca.
- [x] **Perpajakan (Taxation)**: Master Pajak, PPN 11%, Pajak Masukan/Keluaran, dan Laporan Pajak Masa.
- [x] **Laporan Finansial**: Buku Besar, Arus Kas, dan Ekspor Laporan (Excel/PDF).
- [x] **Tutup Buku & Kunci Periode**: History penutupan bulanan, Snapshot Laba Rugi/Neraca per periode, dan proteksi transaksi masa lalu.
- [x] **Core Engine**: Non-blocking Telnet Client, ANSI Filtering, dan Smart Data Parsing untuk OLT ZTE.

---

## 🛠️ FASE 2: Integrasi Jaringan Terpusat (SNMP & OLT ZTE)
*Fokus pada otomatisasi perangkat (Zero Touch Provisioning).*
- [x] **Infrastruktur Komunikasi**: Library Telnet/SSH/SNMP (Pure PHP SNMP & phpseclib).
- [x] **Master Data OLT**: Pendaftaran OLT (IP, SNMP Community, Login Credentials).
- [x] **Provisioning Otomatis**: Script pemetaan DBA Profile, T-CONT, Traffic Profile, dan vPort (VLAN binding).
- [x] **Background Job**: Integrasi Horizon agar registrasi ONU berjalan di latar belakang saat klik "Tambah Pelanggan".
- [x] **SNMP Diagnostics**: Deteksi otomatis Unconfigured ONU, Reboot ONT remote, dan pembacaan metrik Redaman (Rx/Tx) real-time.
- [x] **Advanced Management**: Script Deprovisioning (Hapus ONU), Suspend/Resume (Isolir), dan Update Speed Profile.
- [x] **HSGQ Support**: Diagnostik lewat SNMP (sinyal, status, ONU belum terdaftar) + aksi ONU lewat web OLT (allow, reboot, ubah nama). Lihat `docs/network.md`.

---

## 📊 FASE 3: Pemetaan Geospasial & GIS
*Pemetaan aset fisik dan lokasi infrastruktur.*
- [x] **Location Master CRUD**: CRUD Lengkap untuk data Regional, STO, dan STB.
- [x] **Titik Koordinat**: Penambahan Latitude/Longitude pada data pelanggan dan infrastruktur.
- [x] **ODC & ODP Mapping**: Manajemen dan pemetaan Optical Distribution Cabinet & Cabinet.
- [x] **Interactive Maps**: Menampilkan peta sebaran pelanggan & aset via Leaflet/Google Maps.
- [x] **Sync Regional**: Integrasi data infrastruktur fisik dengan master data wilayah.

---

## 🛡️ FASE 4: Enterprise Subscriber Management
*Pengayaan data pelanggan dan dokumentasi aktivasi.*
- [x] **Field Deskripsi Tambahan**: Kolom `description` pada data subscriber untuk catatan kronologi/keterangan detail.
- [x] **Infrastruktur Detail**: Field `odc_id`, `odp_id`, `odp_port`, dan `cable_length` (panjang kabel drop core).
- [x] **Enterprise Connectivity**: Penambahan field `vlan_id` dan `static_ip` untuk pelanggan Corporate/Dedicated.
- [x] **Dokumen KYC**: Upload foto identitas (KTP/NPWP), foto rumah, dan foto modem saat aktivasi.
- [x] **Customer Priority**: Penambahan tipe pelanggan (Personal, Corporate, VIP) untuk SLA penanganan tiket.

---

## 📱 FASE 5: Mobile & Camera Integration (Inventory)
*Alat bantu teknisi lapangan dan efisiensi input data.*
- [x] **Web/Android Camera Access**: Scan Barcode/QR Code langsung dari browser.
- [x] **Scan SN Inventory**: Input data barang masuk/keluar gudang cukup dengan scan Serial Number.
- [x] **OCR SN Modem**: Otomatis membaca angka SN dari foto modem agar teknisi tidak perlu mengetik manual.

---

## 💳 FASE 6: Advanced Billing Automation & Collection (Optional)
> Fitur yang mengubah tagihan tersedia sebagai Fitur Opsional (bawaan nonaktif), diaktifkan sesuai kebutuhan.
*Fitur tambahan untuk kontrol keuangan yang lebih ketat.*
- [x] **Advanced Billing Settings**: `Pengaturan Isolir` & `Invoice & Portal` (masa tenggang, mode isolir, pengingat, PPN).
- [x] **Grace Period**: Penambahan masa tenggang toleransi isolir (H+X dari Due Date).
- [x] **Merge Invoice**: Menggabungkan tagihan menunggak bulan lalu ke dalam invoice bulan ini. Fitur opsional *Gabung invoice* (Pengaturan › Fitur Opsional, bawaan nonaktif).
- [x] **Prorata Lanjutan**: Perhitungan prorata pembayaran pertama (IndiHome Style) & ganti paket tengah bulan.
- [x] **Late Fees**: Denda keterlambatan otomatis (Flat atau Persentase). Fitur opsional *Denda keterlambatan* (flat/persen, sekali per invoice, akun 4104; bawaan nonaktif).
- [x] **Auto-Stop Billing**: Tidak men-generate invoice baru jika pelanggan masih Suspended/Isolir. Fitur opsional *Stop tagihan isolir*: hanya periode di mana pelanggan terisolir penuh (bawaan nonaktif).

---

## 🔄 FASE 7: Refactoring & Perbaikan Logika Sistem
- [x] **Perbaikan Dismantle**: Otomatisasi pembuatan tiket penarikan barang, deprovisioning OLT, dan pembersihan data RADIUS (Kick CoA).
- [x] **Bad Debt Management**: Penanganan invoice yang masih Unpaid saat pelanggan dicabut (Write-Off).
- [x] **Radius Integrity Rule**: Jika CoA gagal, dilarang melakukan force-close/delete session di database jika status user masih online (mencegah data rancu).
- [x] **Session Lock**: User yang di-kick/force close tidak bisa langsung tersambung kembali. Fitur opsional *Kunci sesi*: `Auth-Type := Reject` selama N menit setelah kick/force close (bawaan nonaktif).

---

## 🎫 FASE 8: Helpdesk & Ticketing (Enterprise)
- [x] **Claim/Assign System**: Alur penugasan tiket dari Admin ke Teknisi atau teknisi mengambil tiket dari pool antrean.
- [x] **Ticket Replies**: Sistem komentar/thread di dalam tiket lengkap dengan lampiran foto progres.
- [x] **Logika Aktivasi**: Menutup celah di mana tiket closed tanpa melalui Wizard Activation (mencegah data stok/billing tidak sinkron).
- [x] **WhatsApp Ticket Queue**: Integrasi pengiriman notifikasi tiket baru/update secara otomatis ke Group WhatsApp menggunakan antrean (Queue/Horizon) untuk monitoring real-time.

---

## 🏦 FASE 9: Enterprise ERP & Advanced Finance
- [x] **Auto-Reconciliation**: Integrasi API Mutasi Bank (Moota/Xendit) untuk auto-match pembayaran.
- [x] **Asset Depreciation**: Jurnal penyusutan aset otomatis (metode Straight-Line).
- [x] **Accounts Payable**: Manajemen hutang vendor dan Purchase Order (PO).
- [x] **Commission Engine**: Hitung otomatis komisi reseller/agen.

---

## 📡 FASE 10: NOC Monitoring & Performance
- [x] **Background Polling**: Memindahkan penarikan data sinyal ke background job (SNMP Bulk) untuk menghindari timeout/hang.
- [x] **Telegram/WA Alerts**: Notifikasi otomatis ke tim NOC jika OLT Down atau redaman memburuk.

---

## 🌐 FASE 11: Client Portal & FUP
- [x] **Customer Self-Service**: Portal login pelanggan (via OTP WA/Email) untuk cek tagihan & sisa kuota.
- [x] **Add-on Booster**: Fitur beli paket tambahan untuk reset kuota FUP otomatis.
- [x] **FUP Management**: Data usage tracking dan tombol Reset Manual FUP dari sisi Admin.

---

## 🛡️ Visi Teknis & Workflow
- **Vendor Agnostic**: Dukungan ZTE, HSGQ, Huawei, Nokia, Fiberhome.
- **Workflow Aktivasi**: `Input Subscriber` ➡️ `Scan SN (OCR)` ➡️ `Plot Map` ➡️ `Auto-Config OLT` ➡️ `Internet Aktif`.
- **Workflow Dismantle**: `Request Dismantle` ➡️ `Auto-Ticket` ➡️ `Field Work` ➡️ `No-Onu CLI` ➡️ `Radius Cleanup`.
