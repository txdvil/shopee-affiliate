<?php
/**
 * Profil jenis website (niche). Satu plugin dipakai di beberapa website
 * (gwigwi.com, ryokotomo.com, todaykpop.com); profil ini mengatur cara AI
 * menulis, jenis artikel, sumber riset, dan cara Saran Produk mendeteksi produk.
 *
 * Semua isi preset bisa ditimpa per website lewat Pengaturan AI dan halaman Saran Produk.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SAL_Niche {

	public static function presets() {
		return array(
			'gadget' => array(
				'label'     => 'Gadget & teknologi',
				'about'     => 'website review gadget berbahasa Indonesia (HP, laptop, audio, wearable, aksesori)',
				'style'     => 'Santai, akrab, seperti ngobrol dengan teman yang paham gadget. Pakai bahasa Indonesia sehari-hari yang tetap rapi. Langsung ke inti, tanpa basa-basi.',
				'research'  => 'situs resmi brand, GSMArena, media teknologi, dan situs review gadget Indonesia',
				'checks'    => array(
					'Verifikasi spesifikasi utama. Tandai bila deskripsi penjual berbeda atau berlebihan.',
					'Harga resmi atau kisaran harga di Indonesia dan waktu rilis. Sebutkan bulan dan tahun sumbernya.',
					'Kelebihan dan kekurangan yang sering disebut di review atau ulasan pengguna.',
					'Pesaing atau alternatif sekelas, beserta perbedaan utamanya.',
				),
				'default_types' => array( 'review', 'listicle', 'tips' ),
				'types'     => array(
					'review'     => array( 'Review', 'Pembuka singkat yang memancing rasa penasaran, ringkasan spesifikasi (tabel), desain, layar, performa, kamera atau fitur utama (sesuai jenis produk), baterai, kelebihan & kekurangan (daftar), cocok untuk siapa, kesimpulan.' ),
					'listicle'   => array( 'Listicle (Top / daftar rekomendasi)', 'Pembuka, kriteria pemilihan, lalu daftar bernomor (setiap item: H3 berisi nama produk, alasan direkomendasikan, poin plus/minus singkat), tabel ringkas, kesimpulan.' ),
					'comparison' => array( 'Perbandingan (A vs B)', 'Pembuka, tabel perbandingan spesifikasi, perbandingan per aspek (H2/H3), siapa cocok pilih yang mana, kesimpulan.' ),
					'buying'     => array( 'Buying guide (panduan memilih)', 'Pembuka, faktor-faktor penting saat memilih (H2 per faktor), rekomendasi produk sesuai kebutuhan atau budget, kesalahan yang sering terjadi, kesimpulan.' ),
					'evergreen'  => array( 'Evergreen article', 'Penjelasan topik yang tetap relevan lama, dibagi beberapa H2, contoh nyata, rekomendasi produk yang relevan secara wajar, kesimpulan.' ),
					'tips'       => array( 'Tips & trik', 'Pembuka, daftar tips bernomor dengan penjelasan praktis, produk disebut sebagai alat atau solusi bila relevan, kesimpulan.' ),
					'tutorial'   => array( 'Tutorial / cara', 'Pembuka, apa yang dibutuhkan, langkah-langkah bernomor yang jelas, troubleshooting singkat, produk disebut bila relevan, kesimpulan.' ),
					'news'       => array( 'Berita / info rilis & harga', 'Ringkasan informasi utama di paragraf pertama, detail spesifikasi atau fitur, ketersediaan (gunakan [CEK: harga/tanggal] bila tidak ada data), opini singkat, kesimpulan.' ),
				),
				'require_model' => true,
				'brands'    => self::gadget_brands(),
				'triggers'  => array(),
			),

			'jepang' => array(
				'label'     => 'Jepang: wisata, kuliner & budaya',
				'about'     => 'website berbahasa Indonesia tentang Jepang: panduan wisata, kuliner, pop culture, budaya, gaya hidup, dan barang-barang unik dari Jepang',
				'style'     => 'Hangat dan informatif, seperti teman yang sudah sering ke Jepang dan senang berbagi. Bahasa Indonesia santai yang tetap rapi. Istilah Jepang ditulis dengan penjelasan singkat saat pertama muncul.',
				'research'  => 'situs resmi pariwisata Jepang (JNTO dan dinas pariwisata daerah), situs resmi tempat atau brand, media Jepang, dan blog perjalanan terpercaya',
				'checks'    => array(
					'Verifikasi fakta tempat, produk, atau tradisi yang dibahas: lokasi, jam buka, harga tiket, atau isi produk. Tandai bila deskripsi penjual berbeda atau berlebihan.',
					'Harga (dalam yen dan perkiraan rupiah), cara mendapatkan, dan musim terbaik bila relevan. Sebutkan bulan dan tahun sumbernya.',
					'Hal yang sering disukai atau dikeluhkan wisatawan dan pembeli, termasuk tips praktis dari pengalaman orang.',
					'Alternatif serupa (tempat lain, produk lain, atau versi yang bisa dibeli di Indonesia).',
				),
				'default_types' => array( 'guide', 'goods', 'listicle' ),
				'types'     => array(
					'guide'     => array( 'Panduan wisata / destinasi', 'Pembuka yang menggambarkan suasana, info penting (lokasi, akses, jam buka, harga tiket dalam yen; pakai [CEK] bila belum pasti), apa yang bisa dilakukan, tips berkunjung, perlengkapan yang sebaiknya dibawa (produk boleh disebut di sini), kesimpulan.' ),
					'goods'     => array( 'Rekomendasi barang / oleh-oleh Jepang', 'Pembuka, kenapa barang ini populer di Jepang, daftar rekomendasi bernomor (H3 nama produk, rasa atau fungsi, cocok untuk siapa), cara membeli di Indonesia, kesimpulan.' ),
					'listicle'  => array( 'Listicle (daftar menarik)', 'Pembuka, daftar bernomor dengan H3 per item dan penjelasan singkat yang menarik, produk disebut secara wajar bila relevan, kesimpulan.' ),
					'food'      => array( 'Kuliner Jepang', 'Pembuka, asal-usul dan keunikan makanan, rasa dan cara menikmatinya, di mana mencobanya di Jepang, versi instan atau bahan yang bisa dibeli di Indonesia (produk), kesimpulan.' ),
					'culture'   => array( 'Budaya & fakta unik', 'Pembuka yang memancing rasa penasaran, penjelasan budaya atau fakta dengan beberapa H2, contoh nyata, kaitkan dengan barang terkait bila wajar, kesimpulan.' ),
					'tips'      => array( 'Tips persiapan perjalanan', 'Pembuka, daftar tips bernomor yang praktis (dokumen, transportasi, uang, internet, perlengkapan), produk disebut sebagai solusi bila relevan, kesimpulan.' ),
					'review'    => array( 'Review produk Jepang', 'Pembuka, kesan pertama dan kemasan, isi atau spesifikasi, pengalaman pakai atau rasa, kelebihan & kekurangan, harga dan tempat beli, kesimpulan.' ),
					'news'      => array( 'Berita / tren terbaru', 'Ringkasan informasi utama di paragraf pertama, detail (tanggal, lokasi, harga; pakai [CEK] bila tidak ada data), konteks singkat, kesimpulan.' ),
				),
				'require_model' => false,
				'brands'    => array(
					'Royce', 'Tokyo Banana', 'Shiroi Koibito', 'Kit Kat', 'KitKat', 'Pocky', 'Pretz', 'Calbee', 'Jagariko', 'Meiji', 'Morinaga',
					'Glico', 'Lotte', 'Nissin', 'Cup Noodle', 'Ippudo', 'Ichiran', 'Kewpie', 'Kikkoman', 'Itoen', 'Ito En', 'Suntory', 'Yakult',
					'Shiseido', 'Senka', 'Hada Labo', 'Biore', 'Bioré', 'Kose', 'Kosé', 'Canmake', 'Kate', 'Anessa', 'Skin Aqua', 'Melano CC',
					'DHC', 'Kao', 'Rohto', 'Lion', 'Muji', 'Uniqlo', 'Daiso', 'Sanrio', 'Hello Kitty', 'Pokemon', 'Pokémon', 'Gundam', 'Bandai',
					'Tamiya', 'Tomica', 'Studio Ghibli', 'Totoro', 'Nintendo Switch', 'Zojirushi', 'Tiger', 'Thermos', 'Casio', 'G-Shock',
					'Seiko', 'Citizen', 'Pilot', 'Uni-ball', 'Zebra', 'Sakura', 'Kokuyo', 'Tombow', 'Onitsuka Tiger', 'Asics', 'Mizuno',
				),
				'triggers'  => array(
					'snack', 'cokelat', 'coklat', 'matcha', 'mochi', 'ramen instan', 'mi instan', 'teh', 'sake', 'sunscreen', 'skincare',
					'masker', 'serum', 'toner', 'shampoo', 'rice cooker', 'termos', 'botol minum', 'koper', 'tas', 'payung', 'yukata',
					'kimono', 'figure', 'action figure', 'gunpla', 'plushie', 'boneka', 'stationery', 'pulpen', 'jam tangan', 'pocket wifi',
					'adaptor', 'colokan', 'powerbank',
				),
			),

			'kpop' => array(
				'label'     => 'K-Pop & hiburan Korea',
				'about'     => 'blog berita dan hiburan K-Pop berbahasa Indonesia: idol, comeback dan album, drama dan film Korea, variety show',
				'style'     => 'Seru dan akrab seperti sesama fans yang update, tapi tetap rapi dan informatif. Bahasa Indonesia santai; istilah fandom (comeback, bias, lightstick) boleh dipakai tanpa berlebihan.',
				'research'  => 'pengumuman resmi agensi dan akun resmi artis, media hiburan Korea, Soompi, dan situs berita K-Pop terpercaya',
				'checks'    => array(
					'Verifikasi fakta resmi: tanggal rilis atau comeback, tracklist, versi album, isi paket merchandise, jadwal acara. Utamakan pengumuman resmi agensi.',
					'Harga (won dan perkiraan rupiah), versi yang tersedia, dan cara membeli yang resmi di Indonesia. Sebutkan bulan dan tahun sumbernya.',
					'Respons fans atau pencapaian yang tercatat (chart, penjualan), hanya dari sumber yang jelas.',
					'Rilisan atau merchandise lain yang serupa atau berkaitan.',
				),
				'extra_rules' => array(
					'Artikel menyangkut orang nyata: jangan menulis rumor, gosip, kabar kencan, atau dugaan yang tidak dikonfirmasi pihak resmi. Jangan menilai fisik atau kehidupan pribadi idol.',
					'Bedakan merchandise resmi dan tidak resmi; sarankan membeli produk original.',
				),
				'default_types' => array( 'news', 'merch', 'listicle' ),
				'types'     => array(
					'news'     => array( 'Berita comeback / rilis', 'Ringkasan informasi utama di paragraf pertama (siapa, apa, kapan), detail album atau rilisan (versi, tracklist, isi paket; pakai [CEK] bila belum pasti), konteks singkat, cara mendapatkan album original (produk boleh disebut), kesimpulan.' ),
					'merch'    => array( 'Rekomendasi album & merchandise', 'Pembuka, daftar bernomor (H3 nama album atau merchandise, isi paket, versi, cocok untuk siapa), tips membedakan yang original, cara membeli, kesimpulan.' ),
					'listicle' => array( 'Listicle (fakta / daftar menarik)', 'Pembuka yang memancing rasa penasaran, daftar bernomor dengan H3 per item, penjelasan singkat berdasarkan fakta resmi, kaitkan dengan album atau merchandise bila wajar, kesimpulan.' ),
					'profile'  => array( 'Profil & fakta idol / grup', 'Pembuka, profil singkat (debut, agensi, anggota) dari sumber resmi, perjalanan karier dan pencapaian, rilisan penting (produk bisa disebut), kesimpulan.' ),
					'guide'    => array( 'Panduan fans', 'Pembuka, langkah-langkah bernomor yang jelas (misal cara beli album original, cara ikut fansign, persiapan nonton konser), barang yang dibutuhkan (produk), kesimpulan.' ),
					'drama'    => array( 'Drama & film Korea', 'Pembuka, sinopsis tanpa spoiler berlebihan, pemain, hal menarik, tempat menonton resmi, merchandise atau OST terkait bila ada, kesimpulan.' ),
					'tips'     => array( 'Tips fangirling', 'Pembuka, daftar tips bernomor yang praktis, produk disebut sebagai solusi bila relevan (penyimpanan photocard, binder, lightstick), kesimpulan.' ),
				),
				'require_model' => false,
				'brands'    => array(),
				'triggers'  => array(
					'album', 'mini album', 'full album', 'repackage album', 'lightstick', 'light stick', 'official light stick', 'photocard',
					'photobook', "season's greetings", 'seasons greetings', 'merchandise', 'merch', 'binder', 'toploader', 'poster', 'DVD',
					'Blu-ray', 'kit album', 'weverse album', 'fanlight',
				),
			),

			'umum' => array(
				'label'     => 'Umum / kustom',
				'about'     => 'website berbahasa Indonesia',
				'style'     => 'Santai dan informatif, bahasa Indonesia sehari-hari yang tetap rapi.',
				'research'  => 'situs resmi, media terpercaya, dan sumber primer',
				'checks'    => array(
					'Verifikasi fakta utama tentang produk atau topik. Tandai bila deskripsi penjual berbeda atau berlebihan.',
					'Harga dan ketersediaan di Indonesia. Sebutkan bulan dan tahun sumbernya.',
					'Kelebihan dan kekurangan yang sering disebut di ulasan.',
					'Alternatif yang sebanding.',
				),
				'default_types' => array( 'review', 'listicle', 'tips' ),
				'types'     => array(
					'review'    => array( 'Review', 'Pembuka, gambaran produk, fitur utama, pengalaman pakai, kelebihan & kekurangan, cocok untuk siapa, kesimpulan.' ),
					'listicle'  => array( 'Listicle (daftar rekomendasi)', 'Pembuka, kriteria, daftar bernomor dengan H3 per item, kesimpulan.' ),
					'buying'    => array( 'Panduan memilih', 'Pembuka, faktor-faktor penting (H2 per faktor), rekomendasi sesuai kebutuhan, kesimpulan.' ),
					'tips'      => array( 'Tips & trik', 'Pembuka, tips bernomor yang praktis, produk sebagai solusi bila relevan, kesimpulan.' ),
					'tutorial'  => array( 'Tutorial / cara', 'Pembuka, kebutuhan, langkah bernomor, kesimpulan.' ),
					'news'      => array( 'Berita', 'Ringkasan informasi utama, detail, konteks, kesimpulan.' ),
				),
				'require_model' => false,
				'brands'    => array(),
				'triggers'  => array(),
			),
		);
	}

	public static function gadget_brands() {
		return array(
			'Samsung Galaxy', 'Galaxy', 'Samsung', 'Xiaomi', 'Redmi', 'POCO', 'Realme', 'OPPO', 'Reno', 'vivo', 'iQOO',
			'Infinix', 'Tecno', 'itel', 'Nubia', 'RedMagic', 'Red Magic', 'ASUS', 'ROG Phone', 'Zenfone', 'iPhone', 'iPad',
			'Huawei', 'Honor', 'Motorola', 'Moto', 'Nothing Phone', 'OnePlus', 'Pixel', 'Google Pixel', 'Xperia', 'Nokia',
			'Lenovo', 'Legion', 'Advan', 'Axioo', 'Hisense', 'MatePad', 'Galaxy Tab', 'Xiaomi Pad', 'Redmi Pad',
			'MacBook', 'Acer', 'Aspire', 'Nitro', 'Predator', 'Swift', 'Vivobook', 'Zenbook', 'TUF', 'ThinkPad', 'IdeaPad',
			'Yoga', 'Victus', 'Pavilion', 'Dell', 'Inspiron', 'MSI', 'Surface',
			'AirPods', 'Galaxy Buds', 'Redmi Buds', 'Soundcore', 'Anker', 'JBL', 'Sony', 'Edifier', 'QCY', 'Haylou', 'Tozo',
			'Baseus', 'Sennheiser', 'FiiO', 'Snowsky', 'Moondrop', 'KZ', 'CCA', 'Tangzu', 'Truthear', 'Simgot', 'Kiip',
			'Apple Watch', 'Galaxy Watch', 'Xiaomi Band', 'Mi Band', 'Redmi Watch', 'Huawei Band', 'Huawei Watch', 'Garmin',
			'Forerunner', 'Amazfit', 'Huami',
			'Ugreen', 'Vivan', 'Robot', 'Aukey', 'Remax', 'USAMS', 'Orico', 'Vinko', 'Xundd', 'Spigen', 'Belkin', 'Satechi',
			'Sandisk', 'Kingston', 'Lexar', 'WD', 'Seagate', 'TP-Link', 'Mercusys', 'Uneed',
			'GameSir', '8BitDo', 'Nintendo Switch', 'PlayStation', 'PS5', 'Steam Deck', 'Logitech', 'Rexus', 'Fantech', 'Razer',
			'SteelSeries', 'DJI', 'Osmo', 'Insta360', 'GoPro', 'Canon', 'Nikon', 'Fujifilm', 'Lumix',
		);
	}

	/** Niche aktif. Instalasi lama yang sudah memakai AI (gwigwi.com) dianggap "gadget". */
	public static function current_key() {
		$ai = get_option( 'sal_ai_settings', array() );
		if ( is_array( $ai ) && ! empty( $ai['niche'] ) && isset( self::presets()[ $ai['niche'] ] ) ) {
			return $ai['niche'];
		}
		return ( is_array( $ai ) && ! empty( $ai ) ) ? 'gadget' : 'umum';
	}

	public static function preset( $key = null ) {
		$p = self::presets();
		$key = $key ? $key : self::current_key();
		return isset( $p[ $key ] ) ? $p[ $key ] : $p['umum'];
	}

	/** Teks "tentang website": isian pengguna, atau preset. */
	public static function about() {
		$ai = get_option( 'sal_ai_settings', array() );
		$v  = is_array( $ai ) && ! empty( $ai['about'] ) ? trim( $ai['about'] ) : '';
		return $v ? $v : self::preset()['about'];
	}

	/**
	 * Jenis artikel aktif: code => [label, struktur].
	 * Format isian kustom per baris: "kode | Nama jenis | struktur artikel".
	 */
	public static function types() {
		$ai  = get_option( 'sal_ai_settings', array() );
		$raw = is_array( $ai ) && ! empty( $ai['types_custom'] ) ? (string) $ai['types_custom'] : '';
		if ( '' !== trim( $raw ) ) {
			$out = array();
			foreach ( preg_split( '/\R/', $raw ) as $line ) {
				$parts = array_map( 'trim', explode( '|', $line, 3 ) );
				if ( count( $parts ) < 2 || '' === $parts[0] || '' === $parts[1] ) {
					continue;
				}
				$code         = sanitize_key( $parts[0] );
				$out[ $code ] = array( $parts[1], isset( $parts[2] ) && $parts[2] ? $parts[2] : 'Pembuka, isi dengan beberapa H2 yang jelas, produk disebut secara wajar bila relevan, kesimpulan.' );
			}
			if ( $out ) {
				return $out;
			}
		}
		return self::preset()['types'];
	}

	public static function types_as_text( $key ) {
		$lines = array();
		foreach ( self::preset( $key )['types'] as $code => $t ) {
			$lines[] = $code . ' | ' . $t[0] . ' | ' . $t[1];
		}
		return implode( "\n", $lines );
	}

	/* ---------------- Saran Produk ---------------- */

	public static function suggest_settings() {
		$o = get_option( 'sal_suggest_settings', array() );
		$o = is_array( $o ) ? $o : array();
		$p = self::preset();
		return array(
			'brands'        => isset( $o['brands'] ) && '' !== trim( $o['brands'] ) ? self::lines( $o['brands'] ) : $p['brands'],
			'triggers'      => isset( $o['triggers'] ) && '' !== trim( $o['triggers'] ) ? self::lines( $o['triggers'] ) : $p['triggers'],
			'require_model' => isset( $o['require_model'] ) ? (bool) $o['require_model'] : (bool) $p['require_model'],
			'generic'       => isset( $o['generic'] ) && '' !== trim( $o['generic'] ) ? self::lines( $o['generic'] ) : self::generic_products(),
			'generic_on'    => isset( $o['generic_on'] ) ? (bool) $o['generic_on'] : true,
			'custom'        => $o,
		);
	}

	/**
	 * Kata benda barang yang umum dijual di Shopee. Dideteksi sebagai "kata benda + 1-2 kata penjelas"
	 * (gelas kaca, tas ransel kulit, kabel data type c), tanpa perlu merek atau huruf kapital.
	 */
	public static function generic_products() {
		return array(
			// Dapur & rumah
			'gelas', 'cangkir', 'mug', 'piring', 'mangkok', 'mangkuk', 'sendok', 'garpu', 'sumpit', 'pisau', 'talenan', 'panci', 'wajan',
			'teflon', 'spatula', 'rice cooker', 'magic com', 'air fryer', 'blender', 'mixer', 'oven', 'microwave', 'kompor', 'dispenser',
			'teko', 'ketel', 'termos', 'tumbler', 'botol minum', 'kotak makan', 'lunch box', 'toples', 'wadah', 'rak', 'lemari', 'keranjang',
			'ember', 'sapu', 'alat pel', 'vacuum cleaner', 'setrika', 'jemuran', 'gantungan baju', 'hanger', 'sprei', 'bantal', 'guling',
			'selimut', 'handuk', 'karpet', 'gorden', 'tirai', 'lampu', 'kipas angin', 'humidifier', 'diffuser', 'jam dinding', 'cermin',
			'vas bunga', 'pot', 'kursi', 'meja', 'kasur', 'tikar',
			// Fashion
			'tas', 'ransel', 'dompet', 'sepatu', 'sandal', 'sneakers', 'kaos', 'kemeja', 'jaket', 'hoodie', 'sweater', 'cardigan', 'celana',
			'rok', 'dress', 'gamis', 'hijab', 'kerudung', 'topi', 'kacamata', 'jam tangan', 'kaos kaki', 'ikat pinggang', 'gelang', 'kalung',
			'anting', 'cincin', 'jepit rambut', 'piyama', 'syal',
			// Kecantikan & perawatan
			'sunscreen', 'sunblock', 'serum', 'toner', 'moisturizer', 'pelembab', 'facial wash', 'sabun cuci muka', 'masker wajah', 'sheet mask',
			'lip tint', 'lip balm', 'lipstik', 'bedak', 'cushion', 'foundation', 'maskara', 'eyeliner', 'parfum', 'shampoo', 'sampo',
			'conditioner', 'body lotion', 'sabun mandi', 'deodoran', 'sikat gigi', 'pasta gigi', 'catokan', 'hair dryer', 'sisir',
			// Perjalanan
			'koper', 'tas travel', 'bantal leher', 'payung', 'jas hujan', 'tas selempang', 'pouch', 'colokan universal', 'adaptor', 'powerbank',
			'power bank', 'botol lipat',
			// Aksesori gadget & elektronik
			'casing', 'softcase', 'tempered glass', 'anti gores', 'kabel data', 'charger', 'earphone', 'headset', 'headphone', 'speaker',
			'mouse', 'keyboard', 'webcam', 'tripod', 'ring light', 'flashdisk', 'kartu memori', 'memory card', 'hardisk', 'smartwatch',
			'holder hp', 'stand hp', 'stand laptop', 'tas laptop', 'mic', 'mikrofon', 'stop kontak', 'baterai',
			// Hobi, anak, buku
			'mainan', 'boneka', 'puzzle', 'buku', 'novel', 'komik', 'pulpen', 'pensil', 'stiker', 'gantungan kunci', 'figure', 'poster',
			'album foto', 'photocard', 'binder', 'lightstick',
			// Makanan & minuman
			'kopi', 'teh', 'cokelat', 'coklat', 'snack', 'keripik', 'mie instan', 'ramen instan', 'saus', 'bumbu', 'madu', 'susu',
			// Olahraga
			'matras yoga', 'dumbel', 'dumbbell', 'tali skipping', 'helm', 'sarung tangan', 'raket',
		);
	}

	public static function lines( $text ) {
		$out = array();
		foreach ( preg_split( '/[\r\n,]+/', (string) $text ) as $l ) {
			$l = trim( $l );
			if ( '' !== $l ) {
				$out[] = $l;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
