# Shopee Auto Affiliate Linker

Plugin WordPress untuk [gwigwi.com](https://gwigwi.com): menautkan nama produk di artikel ke link affiliate Shopee secara otomatis, plus generator artikel AI, pelacakan klik, saran produk, dan bookmarklet pengambil data listing.

## Pasang pertama kali

1. Buka tab **Releases**, unduh `shopee-auto-linker.zip`.
2. WordPress → Plugins → Add New → Upload Plugin → pilih zip → Activate.
3. Di halaman Plugins, klik **Aktifkan pembaruan otomatis** pada baris plugin ini (opsional).

Setelah itu, versi baru muncul di WordPress seperti plugin biasa (Dashboard → Updates).

## Merilis versi baru (otomatis)

Setiap **push ke `main`** otomatis menjadi rilis baru:

1. GitHub Actions menentukan versi. Kalau `Version:` di `shopee-auto-linker.php` lebih tinggi dari rilis terakhir, versi itu yang dipakai. Kalau tidak, angka terakhir dinaikkan 1 (misal `1.8.0` → `1.8.1`).
2. Versi final ditulis ke dalam `shopee-auto-linker.zip`, lalu Release diterbitkan dengan tag `vX.Y.Z`.
3. GitHub memanggil webhook situs, sehingga WordPress langsung mengecek update dan memasangnya bila *pembaruan otomatis* aktif.

Naikkan `Version:` secara manual hanya untuk perubahan besar (misal `1.9.0` atau `2.0.0`). Untuk melewati rilis pada satu commit, tulis `[skip release]` di pesan commit. Perubahan yang hanya menyentuh `README.md` atau `.gitignore` tidak memicu rilis.

### Webhook (update instan)

Isi dua *repository secret* di GitHub (Settings → Secrets and variables → Actions). Nilainya ada di WordPress → **Shopee Linker → Update Plugin**:

| Secret | Isi |
|---|---|
| `WP_UPDATE_URL` | `https://situs-kamu/wp-json/sal/v1/github-update` |
| `WP_UPDATE_SECRET` | Secret yang ditampilkan di halaman Update Plugin |

Tanpa secret ini, rilis tetap terbit dan WordPress menemukan update sendiri dalam beberapa jam.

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
