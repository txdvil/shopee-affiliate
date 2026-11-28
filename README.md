# Shopee Auto Affiliate Linker

Plugin WordPress untuk [gwigwi.com](https://gwigwi.com): menautkan nama produk di artikel ke link affiliate Shopee secara otomatis, plus generator artikel AI, pelacakan klik, saran produk, dan bookmarklet pengambil data listing.

## Pasang pertama kali

1. Buka tab **Releases**, unduh `shopee-auto-linker.zip`.
2. WordPress → Plugins → Add New → Upload Plugin → pilih zip → Activate.
3. Di halaman Plugins, klik **Aktifkan pembaruan otomatis** pada baris plugin ini (opsional).

Setelah itu, versi baru muncul di WordPress seperti plugin biasa (Dashboard → Updates).

## Merilis versi baru

1. Ubah kode, lalu naikkan `Version:` di header `shopee-auto-linker.php` (misal `1.7.0` → `1.7.1`).
2. Commit dan push ke `main`.
3. Buat tag dengan versi yang **sama persis**, lalu push:

   ```bash
   git tag v1.7.1
   git push origin v1.7.1
   ```

4. GitHub Actions membuat `shopee-auto-linker.zip` dan menerbitkan Release. Dalam beberapa jam (atau langsung lewat **Shopee Linker → Update Plugin → Cek update sekarang**), WordPress menampilkan update.

Kalau versi di header tidak sama dengan tag, workflow gagal dan tidak ada rilis yang diterbitkan.

## Struktur

| File | Isi |
|---|---|
| `shopee-auto-linker.php` | Auto-link, daftar produk, import/export CSV |
| `includes/class-sal-ai.php` | Generator ide & artikel AI, riset internet |
| `includes/class-sal-details.php` | Detail listing, bookmarklet, featured image |
| `includes/class-sal-quick.php` | Widget Dashboard "Tambah Link Cepat" |
| `includes/class-sal-tracking.php` | Pelacakan klik & statistik |
| `includes/class-sal-suggest.php` | Saran produk dari artikel + widget Dashboard |
| `includes/class-sal-updater.php` | Update otomatis dari GitHub Releases |
