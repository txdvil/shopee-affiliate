<?php
/**
 * Pelacakan klik link affiliate Shopee.
 *
 * Link tetap mengarah langsung ke Shopee (tanpa redirect/cloaking).
 * Klik dicatat lewat navigator.sendBeacon ke REST endpoint.
 * IP tidak disimpan: hanya hash harian (untuk menghitung klik unik).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SAL_Tracking {

	const DB_VERSION = 2;
	const OPT        = 'sal_track_settings';
	const SLUG       = 'shopee-auto-linker-stats';
	const CRON       = 'sal_track_cleanup';

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'sal_clicks';
	}

	public static function init() {
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_install' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'rest' ) );
		add_action( 'wp_footer', array( __CLASS__, 'footer_script' ), 99 );
		add_action( self::CRON, array( __CLASS__, 'cleanup' ) );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'menu' ), 15 );
			add_action( 'admin_post_sal_track_save', array( __CLASS__, 'save_settings' ) );
			add_action( 'admin_post_sal_track_reset', array( __CLASS__, 'reset' ) );
			add_action( 'admin_post_sal_track_export', array( __CLASS__, 'export' ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Instalasi                                                          */
	/* ------------------------------------------------------------------ */

	public static function maybe_install() {
		if ( (int) get_option( 'sal_track_db', 0 ) >= self::DB_VERSION ) {
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
			}
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			clicked_at datetime NOT NULL,
			rule_id varchar(20) NOT NULL DEFAULT '',
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			url varchar(255) NOT NULL DEFAULT '',
			visitor char(16) NOT NULL DEFAULT '',
			device varchar(8) NOT NULL DEFAULT '',
			src varchar(8) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY clicked_at (clicked_at),
			KEY rule_id (rule_id),
			KEY post_id (post_id)
		) {$charset};" );
		update_option( 'sal_track_db', self::DB_VERSION, false );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	public static function uninstall() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() ); // phpcs:ignore
		delete_option( 'sal_track_db' );
		delete_option( self::OPT );
		wp_clear_scheduled_hook( self::CRON );
	}

	public static function defaults() {
		return array(
			'enabled'       => 1,
			'exclude_staff' => 1,
			'retention'     => 365,
		);
	}

	public static function settings() {
		$s = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
	}

	public static function cleanup() {
		global $wpdb;
		$days = max( 30, (int) self::settings()['retention'] );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE clicked_at < %s', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore
	}

	/* ------------------------------------------------------------------ */
	/* Frontend: pencatat klik                                            */
	/* ------------------------------------------------------------------ */

	public static function footer_script() {
		$s = self::settings();
		if ( empty( $s['enabled'] ) || is_admin() || is_feed() ) {
			return;
		}
		if ( ! empty( $s['exclude_staff'] ) && current_user_can( 'edit_posts' ) ) {
			return;
		}
		$endpoint = rest_url( 'sal/v1/click' );
		$post_id  = is_singular() ? (int) get_queried_object_id() : 0;
		?>
<script id="sal-track">
(function(){var E=<?php echo wp_json_encode( $endpoint ); ?>,P=<?php echo (int) $post_id; ?>,R=/(^|\.)(shopee\.co\.id|shope\.ee|shp\.ee)$/i;
function h(e){var a=e.target&&e.target.closest?e.target.closest('a[href]'):null;if(!a)return;var u;try{u=new URL(a.href,location.href);}catch(x){return;}
if(!a.hasAttribute('data-sal')&&!R.test(u.hostname))return;if(e.type==='auxclick'&&e.button!==1)return;
var d=new URLSearchParams();d.append('r',a.getAttribute('data-sal')||'');d.append('p',P);d.append('u',a.href.slice(0,255));d.append('s',a.getAttribute('data-sal-src')||'');
if(navigator.sendBeacon){navigator.sendBeacon(E,d);}else{try{fetch(E,{method:'POST',body:d,keepalive:true,credentials:'omit'});}catch(x){}}}
document.addEventListener('click',h,true);document.addEventListener('auxclick',h,true);})();
</script>
		<?php
	}

	public static function rest() {
		register_rest_route( 'sal/v1', '/click', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'record' ),
			'permission_callback' => '__return_true',
		) );
	}

	private static function is_bot( $ua ) {
		return '' === $ua || (bool) preg_match( '/bot|crawl|spider|slurp|facebookexternalhit|preview|headless|lighthouse|python|curl|wget/i', $ua );
	}

	public static function record( WP_REST_Request $req ) {
		$s = self::settings();
		if ( empty( $s['enabled'] ) ) {
			return new WP_REST_Response( null, 204 );
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 400 ) : '';
		if ( self::is_bot( $ua ) ) {
			return new WP_REST_Response( null, 204 );
		}

		$rid     = sanitize_key( (string) $req->get_param( 'r' ) );
		$post_id = absint( $req->get_param( 'p' ) );
		$url     = esc_url_raw( substr( (string) $req->get_param( 'u' ), 0, 255 ), array( 'http', 'https' ) );
		$src     = preg_replace( '/[^a-z\-]/', '', strtolower( substr( (string) $req->get_param( 's' ), 0, 8 ) ) );

		// Cocokkan ke produk di daftar (via id atau URL).
		$rule = null;
		foreach ( SAL_Plugin::rules() as $r ) {
			if ( ( $rid && $r['id'] === $rid ) || ( ! $rid && $url && untrailingslashit( $r['url'] ) === untrailingslashit( $url ) ) ) {
				$rule = $r;
				break;
			}
		}
		if ( ! $rule ) {
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( ! preg_match( '/(^|\.)(shopee\.co\.id|shope\.ee|shp\.ee)$/', $host ) ) {
				return new WP_REST_Response( null, 204 );
			}
		}
		if ( $post_id && ! get_post_status( $post_id ) ) {
			$post_id = 0;
		}

		$ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$visitor = substr( hash( 'sha256', $ip . '|' . $ua . '|' . gmdate( 'Y-m-d' ) . '|' . wp_salt( 'auth' ) ), 0, 16 );

		// Abaikan klik dobel dari pengunjung yang sama dalam 10 detik.
		$lock = 'sal_c_' . md5( $visitor . ( $rule ? $rule['id'] : $url ) );
		if ( get_transient( $lock ) ) {
			return new WP_REST_Response( null, 204 );
		}
		set_transient( $lock, 1, 10 );

		global $wpdb;
		$wpdb->insert( self::table(), array( // phpcs:ignore
			'clicked_at' => current_time( 'mysql', true ),
			'rule_id'    => $rule ? $rule['id'] : '',
			'post_id'    => $post_id,
			'url'        => $rule ? $rule['url'] : $url,
			'visitor'    => $visitor,
			'device'     => preg_match( '/Mobi|Android|iPhone|iPad/i', $ua ) ? 'mobile' : 'desktop',
			'src'        => $src,
		) );

		return new WP_REST_Response( null, 204 );
	}

	/* ------------------------------------------------------------------ */
	/* Data statistik                                                     */
	/* ------------------------------------------------------------------ */

	private static function since( $days ) {
		return gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	}

	public static function total( $days ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE clicked_at >= %s', self::since( $days ) ) ); // phpcs:ignore
	}

	public static function stats( $days ) {
		global $wpdb;
		$t     = self::table();
		$since = self::since( $days );
		$off   = (int) round( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS );

		// phpcs:disable
		$totals = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) clicks, COUNT(DISTINCT visitor) uniq, SUM(device='mobile') mobile, SUM(src LIKE 'card%') cards FROM {$t} WHERE clicked_at >= %s", $since ), ARRAY_A );
		$daily  = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(DATE_ADD(clicked_at, INTERVAL %d SECOND)) d, COUNT(*) c FROM {$t} WHERE clicked_at >= %s GROUP BY d ORDER BY d", $off, $since ), ARRAY_A );
		$prods  = $wpdb->get_results( $wpdb->prepare( "SELECT rule_id, MAX(url) url, COUNT(*) c, COUNT(DISTINCT visitor) u FROM {$t} WHERE clicked_at >= %s GROUP BY rule_id, IF(rule_id='', url, '') ORDER BY c DESC LIMIT 30", $since ), ARRAY_A );
		$posts  = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, COUNT(*) c, COUNT(DISTINCT visitor) u, COUNT(DISTINCT rule_id) p FROM {$t} WHERE clicked_at >= %s GROUP BY post_id ORDER BY c DESC LIMIT 30", $since ), ARRAY_A );
		// phpcs:enable

		return compact( 'totals', 'daily', 'prods', 'posts' );
	}

	public static function rule_clicks( $days ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT rule_id, COUNT(*) c FROM ' . self::table() . " WHERE clicked_at >= %s AND rule_id <> '' GROUP BY rule_id", self::since( $days ) ), ARRAY_A ); // phpcs:ignore
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['rule_id'] ] = (int) $r['c'];
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                              */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		add_submenu_page( SAL_Plugin::SLUG, 'Statistik Klik', 'Statistik Klik', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( $action );
	}

	public static function save_settings() {
		self::guard( 'sal_track_save' );
		update_option( self::OPT, array(
			'enabled'       => empty( $_POST['enabled'] ) ? 0 : 1,
			'exclude_staff' => empty( $_POST['exclude_staff'] ) ? 0 : 1,
			'retention'     => isset( $_POST['retention'] ) ? max( 30, min( 1095, (int) $_POST['retention'] ) ) : 365,
		), false );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&saved=1' ) );
		exit;
	}

	public static function reset() {
		self::guard( 'sal_track_reset' );
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . self::table() ); // phpcs:ignore
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&reset=1' ) );
		exit;
	}

	public static function export() {
		self::guard( 'sal_track_export' );
		global $wpdb;
		$days = isset( $_GET['days'] ) ? max( 1, min( 1095, (int) $_GET['days'] ) ) : 30;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT clicked_at, rule_id, post_id, url, device FROM ' . self::table() . ' WHERE clicked_at >= %s ORDER BY clicked_at DESC', self::since( $days ) ), ARRAY_A ); // phpcs:ignore
		$names = self::rule_names();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=klik-shopee-' . gmdate( 'Ymd' ) . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( 'waktu', 'produk', 'artikel', 'url', 'perangkat' ), ',', '"', '\\' );
		foreach ( (array) $rows as $r ) {
			fputcsv( $out, array(
				get_date_from_gmt( $r['clicked_at'] ),
				isset( $names[ $r['rule_id'] ] ) ? $names[ $r['rule_id'] ] : '(di luar daftar)',
				$r['post_id'] ? get_the_title( $r['post_id'] ) : '(bukan artikel)',
				$r['url'],
				$r['device'],
			), ',', '"', '\\' );
		}
		fclose( $out );
		exit;
	}

	private static function rule_names() {
		$n = array();
		foreach ( SAL_Plugin::rules() as $r ) {
			$k            = SAL_Plugin::split_keywords( $r['keywords'] );
			$n[ $r['id'] ] = $k ? $k[0] : $r['keywords'];
		}
		return $n;
	}

	private static function chart( array $daily, $days ) {
		$map = array();
		foreach ( $daily as $d ) {
			$map[ $d['d'] ] = (int) $d['c'];
		}
		$series = array();
		$today  = current_time( 'timestamp' );
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$k          = gmdate( 'Y-m-d', $today - $i * DAY_IN_SECONDS );
			$series[ $k ] = isset( $map[ $k ] ) ? $map[ $k ] : 0;
		}
		$max = max( 1, max( $series ) );
		$w   = 760;
		$h   = 160;
		$bw  = $w / count( $series );
		$svg = '<svg viewBox="0 0 ' . $w . ' ' . ( $h + 22 ) . '" width="100%" role="img" aria-label="Klik per hari" style="max-width:100%">';
		$svg .= '<line x1="0" y1="' . $h . '" x2="' . $w . '" y2="' . $h . '" stroke="#dcdcde"/>';
		$i    = 0;
		$step = max( 1, (int) ceil( count( $series ) / 8 ) );
		foreach ( $series as $day => $c ) {
			$bh   = $c ? max( 2, round( $c / $max * ( $h - 14 ) ) ) : 0;
			$x    = round( $i * $bw + 1, 1 );
			$svg .= '<rect x="' . $x . '" y="' . ( $h - $bh ) . '" width="' . max( 1, round( $bw - 2, 1 ) ) . '" height="' . $bh . '" rx="2" fill="#ee4d2d"><title>' . esc_html( date_i18n( 'j M', strtotime( $day ) ) . ': ' . $c . ' klik' ) . '</title></rect>';
			if ( 0 === $i % $step ) {
				$svg .= '<text x="' . ( $x + $bw / 2 ) . '" y="' . ( $h + 16 ) . '" font-size="11" text-anchor="middle" fill="#757575">' . esc_html( date_i18n( 'j M', strtotime( $day ) ) ) . '</text>';
			}
			$i++;
		}
		$svg .= '<text x="2" y="11" font-size="11" fill="#757575">' . $max . '</text></svg>';
		return $svg;
	}

	public static function render() {
		$days  = isset( $_GET['days'] ) ? max( 1, min( 365, (int) $_GET['days'] ) ) : 30;
		$s     = self::settings();
		$st    = self::stats( $days );
		$names = self::rule_names();
		$base  = admin_url( 'admin.php?page=' . self::SLUG );
		$tot   = $st['totals'];
		$clk   = (int) $tot['clicks'];
		?>
		<div class="wrap">
			<h1>Statistik Klik Shopee</h1>
			<?php if ( ! empty( $_GET['saved'] ) ) : ?><div class="notice notice-success is-dismissible"><p>Pengaturan disimpan.</p></div><?php endif; ?>
			<?php if ( ! empty( $_GET['reset'] ) ) : ?><div class="notice notice-success is-dismissible"><p>Semua data klik sudah dihapus.</p></div><?php endif; ?>
			<?php if ( empty( $s['enabled'] ) ) : ?><div class="notice notice-warning"><p>Pelacakan sedang <strong>nonaktif</strong>.</p></div><?php endif; ?>

			<style>
				.sal-kpis{display:grid;grid-template-columns:repeat(5,minmax(130px,1fr));gap:12px;margin:14px 0}
				.sal-kpi{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:12px 14px}
				.sal-kpi b{display:block;font-size:24px;line-height:1.2;margin-top:2px}
				.sal-kpi span{color:#646970;font-size:12px}
				.sal-box{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:14px 16px;margin-bottom:16px}
				.sal-two{display:grid;grid-template-columns:1fr 1fr;gap:16px}
				.sal-bar{background:#fcebe7;border-radius:3px;height:6px;margin-top:4px}
				.sal-bar i{display:block;height:6px;background:#ee4d2d;border-radius:3px}
				.sal-box table td,.sal-box table th{vertical-align:top}
				@media(max-width:1100px){.sal-two{grid-template-columns:1fr}.sal-kpis{grid-template-columns:repeat(2,1fr)}}
			</style>

			<p>
				<?php foreach ( array( 7 => '7 hari', 30 => '30 hari', 90 => '90 hari', 365 => '1 tahun' ) as $d => $label ) : ?>
					<a href="<?php echo esc_url( $base . '&days=' . $d ); ?>" class="button <?php echo $d === $days ? 'button-primary' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
				<a class="button" style="margin-left:8px" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sal_track_export&days=' . $days ), 'sal_track_export' ) ); ?>">Export CSV</a>
			</p>

			<div class="sal-kpis">
				<div class="sal-kpi"><span>Total klik</span><b><?php echo number_format_i18n( $clk ); ?></b></div>
				<div class="sal-kpi"><span>Klik unik (per hari)</span><b><?php echo number_format_i18n( (int) $tot['uniq'] ); ?></b></div>
				<div class="sal-kpi"><span>Rata-rata per hari</span><b><?php echo number_format_i18n( $clk / $days, 1 ); ?></b></div>
				<div class="sal-kpi"><span>Dari HP</span><b><?php echo $clk ? round( (int) $tot['mobile'] / $clk * 100 ) : 0; ?>%</b></div>
				<div class="sal-kpi"><span>Dari kartu produk</span><b><?php echo $clk ? round( (int) $tot['cards'] / $clk * 100 ) : 0; ?>%</b></div>
			</div>

			<div class="sal-box">
				<h2 style="margin-top:0">Klik per hari</h2>
				<?php echo self::chart( $st['daily'], $days ); // phpcs:ignore ?>
			</div>

			<div class="sal-two">
				<div class="sal-box">
					<h2 style="margin-top:0">Produk paling banyak diklik</h2>
					<?php if ( ! $st['prods'] ) : ?><p>Belum ada klik.</p><?php else : $top = (int) $st['prods'][0]['c']; ?>
					<table class="widefat striped"><thead><tr><th>Produk</th><th style="width:70px">Klik</th><th style="width:70px">Unik</th></tr></thead><tbody>
					<?php foreach ( $st['prods'] as $p ) :
						$name = isset( $names[ $p['rule_id'] ] ) ? $names[ $p['rule_id'] ] : '';
						?>
						<tr>
							<td>
								<?php if ( $name ) : ?><strong><?php echo esc_html( $name ); ?></strong><?php else : ?><em>Link di luar daftar</em><?php endif; ?>
								<br><a href="<?php echo esc_url( $p['url'] ); ?>" target="_blank" rel="noopener" style="color:#757575;font-size:12px"><?php echo esc_html( preg_replace( '~^https?://~', '', $p['url'] ) ); ?></a>
								<div class="sal-bar"><i style="width:<?php echo round( (int) $p['c'] / max( 1, $top ) * 100 ); ?>%"></i></div>
							</td>
							<td><?php echo number_format_i18n( (int) $p['c'] ); ?></td>
							<td><?php echo number_format_i18n( (int) $p['u'] ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
					<?php endif; ?>
				</div>

				<div class="sal-box">
					<h2 style="margin-top:0">Artikel yang paling banyak menghasilkan klik</h2>
					<?php if ( ! $st['posts'] ) : ?><p>Belum ada klik.</p><?php else : $top = (int) $st['posts'][0]['c']; ?>
					<table class="widefat striped"><thead><tr><th>Artikel</th><th style="width:70px">Klik</th><th style="width:70px">Produk</th></tr></thead><tbody>
					<?php foreach ( $st['posts'] as $p ) : $pid = (int) $p['post_id']; ?>
						<tr>
							<td>
								<?php if ( $pid ) : ?>
									<a href="<?php echo esc_url( get_permalink( $pid ) ); ?>" target="_blank"><strong><?php echo esc_html( get_the_title( $pid ) ); ?></strong></a>
									<a href="<?php echo esc_url( get_edit_post_link( $pid ) ); ?>" style="font-size:12px;margin-left:6px">edit</a>
								<?php else : ?><em>Halaman lain (beranda, arsip, dll.)</em><?php endif; ?>
								<div class="sal-bar"><i style="width:<?php echo round( (int) $p['c'] / max( 1, $top ) * 100 ); ?>%"></i></div>
							</td>
							<td><?php echo number_format_i18n( (int) $p['c'] ); ?></td>
							<td><?php echo number_format_i18n( (int) $p['p'] ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
					<?php endif; ?>
				</div>
			</div>

			<div class="sal-box">
				<h2 style="margin-top:0">Pengaturan pelacakan</h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'sal_track_save' ); ?>
					<input type="hidden" name="action" value="sal_track_save">
					<p><label><input type="checkbox" name="enabled" value="1" <?php checked( $s['enabled'] ); ?>> Aktifkan pelacakan klik</label></p>
					<p><label><input type="checkbox" name="exclude_staff" value="1" <?php checked( $s['exclude_staff'] ); ?>> Jangan hitung klik dari admin, editor, dan penulis yang sedang login</label></p>
					<p><label>Simpan data selama <input type="number" name="retention" min="30" max="1095" value="<?php echo esc_attr( $s['retention'] ); ?>" class="small-text"> hari</label></p>
					<p class="description">Link Shopee tidak diubah atau dialihkan. Klik dicatat di latar belakang. Alamat IP pengunjung tidak disimpan, hanya kode acak harian untuk menghitung klik unik. Klik dari bot dan klik dobel dalam 10 detik diabaikan.</p>
					<?php submit_button( 'Simpan', 'primary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:10px" onsubmit="return confirm('Hapus SEMUA data klik? Tindakan ini tidak bisa dibatalkan.')">
					<?php wp_nonce_field( 'sal_track_reset' ); ?>
					<input type="hidden" name="action" value="sal_track_reset">
					<button class="button-link" style="color:#b32d2e">Hapus semua data klik</button>
				</form>
			</div>
		</div>
		<?php
	}
}

SAL_Tracking::init();
