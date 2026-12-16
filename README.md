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

**Classai Router (atau router Claude lain):** di Pengaturan AI pilih penyedia **Anthropic (Claude)**, isi **Base URL (Claude)** dengan `https://router.classai.id`, lalu pakai API key dan nama model dari router itu. Bisa juga lewat penyedia OpenAI dengan Base URL `https://router.classai.id/v1`. Lewat router, opsi **Riset internet** dimatikan otomatis (hanya tersedia lewat API resmi atau Gemini).

Profil menentukan deskripsi website untuk AI, gaya penulisan, jenis artikel, sumber riset, dan cara **Saran Produk** mendeteksi produk (daftar merek, kata pemicu seperti "album" atau "sunscreen", dan wajib/tidaknya nomor model). Semuanya bisa ditimpa per website.

Selain merek dan kata pemicu, Saran Produk juga mendeteksi **produk umum** tanpa merek: kata benda barang (±200 bawaan: gelas, tas, sepatu, sunscreen, kabel data, payung, dll.) plus 1–2 kata penjelas sesudahnya. Contoh: "gelas kaca", "tas ransel kulit", "kabel data type c". Kata sambung dan kata promosi (yang, untuk, murah, terbaik) tidak ikut. Daftar barang bisa diedit atau dimatikan di **Saran Produk → Pengaturan deteksi**.

## Kartu produk di artikel

Menu **Shopee Linker → Kartu Produk**. Menampilkan produk dari daftar Anda di dalam artikel:

- **Kartu di tengah**: kartu tunggal (A) atau strip ringkas (C), setelah paragraf ke-N (bawaan 3, hanya untuk artikel minimal 5 paragraf).
- **Rekomendasi** (B): 3 produk sebelum judul *Kesimpulan / Penutup / Akhir kata*, atau di akhir artikel. Di HP tampil sebagai baris geser.

Produk yang disebut di artikel didahulukan. Kalau kurang, diambil dari produk yang sering muncul di artikel lain dengan kategori yang sama, lalu acak (berganti tiap hari, yang punya gambar didahulukan). Gambar, judul, dan harga dari Detail Produk. Klik tercatat di Statistik Klik, termasuk persentase klik yang berasal dari kartu.

Shortcode untuk posisi manual: `[shopee_card]`, `[shopee_card produk="Gelas Kaca"]`, `[shopee_card gaya="c" produk="..."]`, `[shopee_card gaya="b" jumlah="4" judul="..."]`. Kartu bisa disembunyikan per artikel lewat kotak *Shopee Auto Linker* di editor.

## Konektor Claude (MCP)

Menu **Shopee Linker → Konektor Claude**. Menghubungkan plugin ke Claude supaya Anda bisa bertanya dan memberi perintah lewat chat.

1. Centang **Aktifkan**, Simpan, lalu **Salin alamat** (bentuknya `https://situsanda/wp-json/sal/v1/mcp/<kunci>`).
2. Di claude.ai: **Settings → Connectors → Add custom connector**, beri nama (mis. *Shopee Linker gwigwi*), tempel alamatnya. Tidak perlu OAuth.
3. Ulangi untuk tiap website.

Alat yang tersedia: `ringkasan_situs`, `daftar_produk`, `detail_produk`, `statistik_klik`, `saran_produk`, `artikel_menyebut_produk`, `artikel_tanpa_produk`, `antrean_produk`, dan (kalau *Boleh mengubah data* dicentang) `simpan_produk`, `ubah_status_produk`, `simpan_dari_antrean`, `abaikan_saran`. Alat yang mengubah data selalu menampilkan pratinjau nilai lama dan baru dulu, dan baru dijalankan setelah Anda setuju.

Alamatnya berisi kunci rahasia; kalau tersebar, klik **Buat alamat baru**. Claude menghubungi website dari server Anthropic, jadi website harus publik lewat HTTPS. Pemeriksaan bot Anti Scraper Guard otomatis dilewati untuk alamat ini.

## Integrasi ekstensi Chrome Cari Komisi

Ekstensi [Cari Komisi](https://github.com/txdvil/cari-komisi) (v0.2.0+) membuat link affiliate resmi dengan login Shopee Affiliate di browser Anda, lalu mengirimnya langsung ke plugin ini. Tidak perlu lagi bolak-balik ke halaman Link Khusus.

**Hubungkan (sekali per situs):** buka **Shopee Linker → Cari Komisi**, klik **Salin kode**, lalu tempel di ekstensi (tab **WordPress** → **Tambah situs**). Satu ekstensi bisa terhubung ke beberapa situs.

**Yang bisa dilakukan dari ekstensi:**
- **Tombol WP** di tabel riset: beri nama produk, lalu **Simpan jadi produk** atau **Masukkan antrean**.
- **Kirim ke antrean WP** untuk banyak produk sekaligus. Namanya diisi nanti di **Shopee Linker → Cari Komisi** (angka merah di menu = jumlah antrean).
- **Di halaman produk shopee.co.id**: panel *Kirim ke WordPress* mengirim link + judul, harga, gambar, spesifikasi, dan deskripsi listing (dipakai generator artikel AI).
- **+WP** di kartu produk hasil pencarian Shopee: langsung masuk antrean situs bawaan.
- **Tab Saran Produk**: menampilkan nama produk yang sering disebut di artikel tapi belum punya link. **Cari di Shopee** menampilkan listing berkomisi terbaik, **Pakai ini** langsung menyimpannya sebagai produk, sehingga artikel lama ikut ter-link.

Link dibuat dengan **Tag ke 1** = tag situs (misalnya `gwigwiweb`, diatur di Detail Produk → Pengaturan bookmarklet). Listing yang sudah pernah dikirim dikenali lewat ID-nya: link lamanya diganti, bukan dibuat produk baru. Tabel riset menandai listing yang sudah ada di situs Anda (✓ produk, ⏳ antrean).

Endpoint REST (`/wp-json/sal/v1/ext/*`) hanya menerima permintaan dengan header `X-SAL-Key`. Kalau kode pernah tersebar, klik **Buat kunci baru** lalu tempel ulang di ekstensi. Anti Scraper Guard tidak memblokir endpoint ini (yang diblokir hanya `/wp/v2/*`).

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
| `includes/class-sal-mcp.php` | Konektor Claude (server MCP, Streamable HTTP) |
| `includes/class-sal-cards.php` | Kartu produk di tengah/akhir artikel, shortcode `[shopee_card]` |
| `includes/class-sal-ext.php` | Integrasi ekstensi Cari Komisi: REST, kode pairing, Antrean |
