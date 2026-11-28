# Shopee Auto Affiliate Linker

Plugin WordPress untuk [gwigwi.com](https://gwigwi.com), [ryokotomo.com](https://ryokotomo.com), dan [todaykpop.com](https://todaykpop.com): menautkan nama produk di artikel ke link affiliate Shopee secara otomatis, plus generator artikel AI, pelacakan klik, saran produk, dan bookmarklet pengambil data listing.

## Pasang pertama kali

1. Buka tab **Releases**, unduh `shopee-auto-linker.zip`.
2. WordPress → Plugins → Add New → Upload Plugin → pilih zip → Activate.
3. Di halaman Plugins, klik **Aktifkan pembaruan otomatis** pada baris plugin ini (opsional).

Setelah itu, versi baru muncul di WordPress seperti plugin biasa (Dashboard → Updates).

## Pengaturan per website

Setiap website mengatur profilnya sendiri di **Shopee Linker → Generate Artikel → Pengaturan AI**:

| Profil | Cocok untuk | Jenis artikel bawaan |
|---|---|---|
| Gadget & teknologi | gwigwi.com | Review, listicle, perbandingan, buying guide, tips, tutorial, berita |
| Jepang: wisata, kuliner & budaya | ryokotomo.com | Panduan wisata, rekomendasi oleh-oleh, kuliner, budaya, tips perjalanan, review produk Jepang |
| K-Pop & hiburan Korea | todaykpop.com | Berita comeback, rekomendasi album & merchandise, profil idol, panduan fans, drama |
| Umum / kustom | situs lain | Isi deskripsi dan jenis artikel sendiri |

Profil menentukan deskripsi website untuk AI, gaya penulisan, jenis artikel, sumber riset, dan cara **Saran Produk** mendeteksi produk (daftar merek, kata pemicu seperti "album" atau "sunscreen", dan wajib/tidaknya nomor model). Semuanya bisa ditimpa per website.

## Merilis versi baru (otomatis)

Setiap **push ke `main`** otomatis menjadi rilis baru:

1. GitHub Actions menentukan versi. Kalau `Version:` di `shopee-auto-linker.php` lebih tinggi dari rilis terakhir, versi itu yang dipakai. Kalau tidak, angka terakhir dinaikkan 1 (misal `1.8.0` → `1.8.1`).
2. Versi final ditulis ke dalam `shopee-auto-linker.zip`, lalu Release diterbitkan dengan tag `vX.Y.Z`.
3. GitHub memanggil webhook situs, sehingga WordPress langsung mengecek update dan memasangnya bila *pembaruan otomatis* aktif.

Naikkan `Version:` secara manual hanya untuk perubahan besar (misal `1.9.0` atau `2.0.0`). Untuk melewati rilis pada satu commit, tulis `[skip release]` di pesan commit. Perubahan yang hanya menyentuh `README.md` atau `.gitignore` tidak memicu rilis.

### Webhook (update instan)

Buat satu *repository secret* bernama `WP_UPDATE_TARGETS` (Settings → Secrets and variables → Actions), berisi **satu baris per website**:

```
https://gwigwi.com/wp-json/sal/v1/github-update SECRET_GWIGWI
https://ryokotomo.com/wp-json/sal/v1/github-update SECRET_RYOKOTOMO
https://todaykpop.com/wp-json/sal/v1/github-update SECRET_TODAYKPOP
```

Baris siap salin ada di WordPress masing-masing → **Shopee Linker → Update Plugin**. Tanpa secret ini, rilis tetap terbit dan setiap website menemukan update sendiri dalam beberapa jam. Secret lama `WP_UPDATE_URL` + `WP_UPDATE_SECRET` (satu website) masih didukung.

## Struktur

| File | Isi |
|---|---|
| `shopee-auto-linker.php` | Auto-link, daftar produk, import/export CSV |
| `includes/class-sal-niche.php` | Profil per website (gadget, Jepang, K-Pop, umum) |
| `includes/class-sal-ai.php` | Generator ide & artikel AI, riset internet |
| `includes/class-sal-details.php` | Detail listing, bookmarklet, featured image |
| `includes/class-sal-quick.php` | Widget Dashboard "Tambah Link Cepat" |
| `includes/class-sal-tracking.php` | Pelacakan klik & statistik |
| `includes/class-sal-suggest.php` | Saran produk dari artikel + widget Dashboard |
| `includes/class-sal-updater.php` | Update otomatis dari GitHub Releases |
