<?php
/**
 * Plugin Name: CAM Tarifas
 * Description: Editor de tarifas del cotizador de Carga Aérea y Marítima (CAM). Publica las tarifas en /wp-json/cam/v1/tarifas para que la calculadora las use.
 * Version: 1.1.0
 * Author: Colombia System Tech
 * Text Domain: cam-tarifas
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CAM_TARIFAS_OPTION', 'cam_tarifas' );

/** Nombres de los destinos (los códigos deben coincidir con la calculadora). */
function cam_tarifas_nombres() {
	return array(
		'GT' => 'Guatemala',
		'CO' => 'Colombia',
		'CR' => 'Costa Rica',
		'EC' => 'Ecuador',
		'SV' => 'El Salvador',
		'US' => 'Estados Unidos',
		'MX' => 'México',
		'PR' => 'Puerto Rico',
	);
}

/** Valores iniciales: los mismos que trae la calculadora. */
function cam_tarifas_default() {
	$json = file_get_contents( __DIR__ . '/tarifas-default.json' );
	$data = json_decode( $json, true );
	return is_array( $data ) ? $data : array( 'divisorVol' => 166, 'pesoMax' => 110, 'destinos' => array() );
}

/** Tarifas vigentes: las guardadas en WordPress o, si no hay, las iniciales. */
function cam_tarifas_get() {
	$saved = get_option( CAM_TARIFAS_OPTION );
	if ( is_array( $saved ) && ! empty( $saved['destinos'] ) ) {
		return $saved;
	}
	return cam_tarifas_default();
}

/* ------------------------------------------------------------------ */
/* API pública para la calculadora                                     */
/* ------------------------------------------------------------------ */
add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'cam/v1',
			'/tarifas',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => function () {
					$res = new WP_REST_Response( cam_tarifas_get() );
					$res->header( 'Cache-Control', 'no-cache, must-revalidate' );
					$res->header( 'Access-Control-Allow-Origin', '*' );
					return $res;
				},
			)
		);
	}
);

/* ------------------------------------------------------------------ */
/* Conversión formulario <-> estructura                                */
/* ------------------------------------------------------------------ */
function cam_tarifas_num( $v ) {
	$v = str_replace( ',', '.', trim( (string) $v ) );
	return is_numeric( $v ) ? (float) $v : null;
}

/** Convierte "15:115, 30:205" en [[15,115],[30,205]]. */
function cam_tarifas_bandas_from_text( $text ) {
	$out = array();
	foreach ( preg_split( '/[\n;,]+/', (string) $text ) as $par ) {
		$p = array_map( 'trim', explode( ':', $par ) );
		if ( count( $p ) === 2 ) {
			$h = cam_tarifas_num( $p[0] );
			$v = cam_tarifas_num( $p[1] );
			if ( $h > 0 && null !== $v ) {
				$out[] = array( $h, $v );
			}
		}
	}
	usort(
		$out,
		function ( $a, $b ) {
			return $a[0] <=> $b[0];
		}
	);
	return $out;
}

function cam_tarifas_bandas_to_text( $bandas ) {
	$p = array();
	foreach ( (array) $bandas as $b ) {
		$p[] = $b[0] . ':' . $b[1];
	}
	return implode( ', ', $p );
}

/** Construye la estructura de tarifas a partir de $_POST['cam']. */
function cam_tarifas_from_post( $post, $actual ) {
	$out = array(
		'divisorVol' => cam_tarifas_num( $post['divisorVol'] ?? '' ) ?: $actual['divisorVol'],
		'pesoMax'    => cam_tarifas_num( $post['pesoMax'] ?? '' ) ?: $actual['pesoMax'],
		'destinos'   => array(),
	);
	$errores = array();
	foreach ( cam_tarifas_nombres() as $cod => $nombre ) {
		$p = isset( $post['d'][ $cod ] ) ? (array) $post['d'][ $cod ] : array();
		$d = array();

		// Flete
		if ( ( $p['flete_tipo'] ?? 'porLb' ) === 'bandas' ) {
			$bandas = cam_tarifas_bandas_from_text( $p['bandas'] ?? '' );
			if ( ! $bandas ) {
				$errores[] = $nombre . ': escribe las bandas de peso (ej. 15:115, 30:205).';
				$d['flete'] = $actual['destinos'][ $cod ]['flete'] ?? array( 'porLb' => 1 );
			} else {
				$d['flete'] = array( 'bandas' => $bandas );
			}
		} else {
			$por = cam_tarifas_num( $p['porLb'] ?? '' );
			if ( ! ( $por > 0 ) ) {
				$errores[] = $nombre . ': el flete por libra debe ser mayor que 0.';
				$d['flete'] = $actual['destinos'][ $cod ]['flete'] ?? array( 'porLb' => 1 );
			} else {
				$d['flete'] = array( 'porLb' => $por );
				$min        = cam_tarifas_num( $p['minimo'] ?? '' );
				if ( $min > 0 ) {
					$d['flete']['minimo'] = $min;
				}
			}
		}

		// Cargos
		$d['cargos'] = array();
		foreach ( (array) ( $p['cargos'] ?? array() ) as $c ) {
			$n = sanitize_text_field( $c['n'] ?? '' );
			$v = cam_tarifas_num( $c['v'] ?? '' );
			if ( '' === $n || null === $v ) {
				continue;
			}
			$tipo = in_array( $c['tipo'] ?? '', array( 'fijo', 'pctDecl', 'porLb' ), true ) ? $c['tipo'] : 'fijo';
			$row  = array( 'n' => $n, 'tipo' => $tipo, 'v' => $v );
			$min  = cam_tarifas_num( $c['min'] ?? '' );
			if ( 'porLb' === $tipo && $min > 0 ) {
				$row['min'] = $min;
			}
			$d['cargos'][] = $row;
		}

		// Impuesto
		$it = $p['imp_tipo'] ?? 'ninguno';
		if ( 'dai' === $it ) {
			$d['impuesto'] = array(
				'n'    => sanitize_text_field( $p['imp_n'] ?? 'DAI + IVA' ) ?: 'DAI + IVA',
				'tipo' => 'dai',
				'iva'  => cam_tarifas_num( $p['imp_iva'] ?? '' ) ?? 12,
			);
		} elseif ( 'pct' === $it ) {
			$imp = array(
				'n'   => sanitize_text_field( $p['imp_n'] ?? 'Impuesto' ) ?: 'Impuesto',
				'pct' => cam_tarifas_num( $p['imp_pct'] ?? '' ) ?? 0,
			);
			$pf = cam_tarifas_num( $p['imp_pctFlete'] ?? '' );
			if ( $pf > 0 ) {
				$imp['pctFlete'] = $pf;
			}
			$desde = cam_tarifas_num( $p['imp_desde'] ?? '' );
			if ( $desde > 0 ) {
				$imp['desde'] = $desde;
			}
			$d['impuesto'] = $imp;
		} else {
			$d['impuesto'] = null;
		}

		// Otros
		foreach ( array( 'ivaServicio', 'tc', 'pesoMin', 'pesoMax', 'declMin', 'declMax' ) as $k ) {
			$v = cam_tarifas_num( $p[ $k ] ?? '' );
			if ( $v > 0 ) {
				$d[ $k ] = $v;
			}
		}
		$moneda = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) ( $p['moneda'] ?? '' ) ) );
		if ( $moneda && ! empty( $d['tc'] ) ) {
			$d['moneda'] = substr( $moneda, 0, 3 );
		} else {
			unset( $d['tc'] );
		}
		$wa = preg_replace( '/\D/', '', (string) ( $p['whatsapp'] ?? '' ) );
		if ( $wa ) {
			$d['whatsapp'] = $wa;
		}
		$out['destinos'][ $cod ] = $d;
	}
	return array( $out, $errores );
}

/* ------------------------------------------------------------------ */
/* Pantalla de administración                                          */
/* ------------------------------------------------------------------ */
add_action(
	'admin_menu',
	function () {
		add_menu_page( 'Tarifas CAM', 'Tarifas CAM', 'manage_options', 'cam-tarifas', 'cam_tarifas_page', 'dashicons-airplane', 58 );
	}
);

add_action(
	'admin_post_cam_tarifas_guardar',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Sin permiso.' );
		}
		check_admin_referer( 'cam_tarifas_guardar' );
		$post = isset( $_POST['cam'] ) ? wp_unslash( $_POST['cam'] ) : array();
		list( $nuevo, $errores ) = cam_tarifas_from_post( $post, cam_tarifas_get() );
		update_option( CAM_TARIFAS_OPTION, $nuevo, false );
		update_option( 'cam_tarifas_actualizado', current_time( 'mysql' ), false );
		set_transient( 'cam_tarifas_msg', $errores ? array( 'warning', $errores ) : array( 'success', array( 'Tarifas guardadas. La calculadora ya usa los nuevos valores.' ) ), 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=cam-tarifas' ) );
		exit;
	}
);

add_action(
	'admin_post_cam_tarifas_restaurar',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Sin permiso.' );
		}
		check_admin_referer( 'cam_tarifas_restaurar' );
		delete_option( CAM_TARIFAS_OPTION );
		set_transient( 'cam_tarifas_msg', array( 'success', array( 'Se restauraron las tarifas iniciales.' ) ), 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=cam-tarifas' ) );
		exit;
	}
);

function cam_tarifas_field( $name, $value, $label, $attrs = '' ) {
	printf(
		'<label class="cam-f"><span>%s</span><input type="text" name="%s" value="%s" %s></label>',
		esc_html( $label ),
		esc_attr( $name ),
		esc_attr( null === $value ? '' : $value ),
		$attrs // phpcs:ignore WordPress.Security.EscapeOutput
	);
}

function cam_tarifas_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$t   = cam_tarifas_get();
	$msg = get_transient( 'cam_tarifas_msg' );
	delete_transient( 'cam_tarifas_msg' );
	$upd = get_option( 'cam_tarifas_actualizado' );
	?>
	<div class="wrap cam-wrap">
		<h1>Tarifas del cotizador CAM</h1>
		<p>Estos valores los usa la calculadora de la web. Al guardar, el cambio se aplica de inmediato para los clientes.
			<?php if ( $upd ) : ?>Última actualización: <strong><?php echo esc_html( $upd ); ?></strong>.<?php endif; ?></p>
		<?php if ( $msg ) : ?>
			<div class="notice notice-<?php echo esc_attr( $msg[0] ); ?> is-dismissible"><?php foreach ( $msg[1] as $m ) : ?><p><?php echo esc_html( $m ); ?></p><?php endforeach; ?></div>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cam_tarifas_guardar">
			<?php wp_nonce_field( 'cam_tarifas_guardar' ); ?>

			<div class="cam-card">
				<h2>General</h2>
				<div class="cam-grid">
					<?php
					cam_tarifas_field( 'cam[divisorVol]', $t['divisorVol'], 'Divisor peso volumétrico (pulgadas³ por lb)' );
					cam_tarifas_field( 'cam[pesoMax]', $t['pesoMax'], 'Peso máximo por caja (lb)' );
					?>
				</div>
			</div>

			<?php
			foreach ( cam_tarifas_nombres() as $cod => $nombre ) :
				$d      = $t['destinos'][ $cod ] ?? array( 'flete' => array( 'porLb' => '' ), 'cargos' => array() );
				$f      = $d['flete'] ?? array();
				$bandas = ! empty( $f['bandas'] );
				$imp    = $d['impuesto'] ?? null;
				$it     = ! $imp ? 'ninguno' : ( ( $imp['tipo'] ?? '' ) === 'dai' ? 'dai' : 'pct' );
				$pre    = 'cam[d][' . $cod . ']';
				$cargos = array_values( (array) ( $d['cargos'] ?? array() ) );
				for ( $i = 0; $i < 2; $i++ ) {
					$cargos[] = array( 'n' => '', 'tipo' => 'fijo', 'v' => '' );
				}
				?>
				<details class="cam-card" <?php echo 'GT' === $cod ? 'open' : ''; ?>>
					<summary><h2><?php echo esc_html( $nombre ); ?> <small>(<?php echo esc_html( $cod ); ?>)</small></h2>
						<span class="cam-resumen"><?php echo esc_html( $bandas ? 'Por bandas: ' . cam_tarifas_bandas_to_text( $f['bandas'] ) : '$' . ( $f['porLb'] ?? '' ) . '/lb' ); ?></span></summary>

					<h3>Flete</h3>
					<div class="cam-grid">
						<label class="cam-f"><span>Cómo se cobra</span>
							<select name="<?php echo esc_attr( $pre ); ?>[flete_tipo]">
								<option value="porLb" <?php selected( ! $bandas ); ?>>Precio por libra</option>
								<option value="bandas" <?php selected( $bandas ); ?>>Precio por bandas de peso</option>
							</select></label>
						<?php
						cam_tarifas_field( $pre . '[porLb]', $f['porLb'] ?? '', 'Flete por libra (US$)' );
						cam_tarifas_field( $pre . '[minimo]', $f['minimo'] ?? '', 'Flete mínimo (US$, opcional)' );
						cam_tarifas_field( $pre . '[bandas]', $bandas ? cam_tarifas_bandas_to_text( $f['bandas'] ) : '', 'Bandas: hasta lb:precio (ej. 15:115, 30:205)' );
						?>
					</div>

					<h3>Cargos adicionales</h3>
					<p class="description">Fijo = US$ por envío · % del declarado = porcentaje sobre el valor declarado · Por libra = US$ por libra real (con mínimo opcional). Deja el nombre vacío para quitar un cargo.</p>
					<table class="widefat cam-cargos"><thead><tr><th>Nombre</th><th>Tipo</th><th>Valor</th><th>Mínimo (solo por libra)</th></tr></thead><tbody>
					<?php foreach ( $cargos as $i => $c ) : $cp = $pre . '[cargos][' . $i . ']'; ?>
						<tr>
							<td><input type="text" name="<?php echo esc_attr( $cp ); ?>[n]" value="<?php echo esc_attr( $c['n'] ); ?>"></td>
							<td><select name="<?php echo esc_attr( $cp ); ?>[tipo]">
								<option value="fijo" <?php selected( $c['tipo'], 'fijo' ); ?>>Fijo por envío (US$)</option>
								<option value="pctDecl" <?php selected( $c['tipo'], 'pctDecl' ); ?>>% del valor declarado</option>
								<option value="porLb" <?php selected( $c['tipo'], 'porLb' ); ?>>Por libra (US$)</option>
							</select></td>
							<td><input type="text" name="<?php echo esc_attr( $cp ); ?>[v]" value="<?php echo esc_attr( $c['v'] ); ?>"></td>
							<td><input type="text" name="<?php echo esc_attr( $cp ); ?>[min]" value="<?php echo esc_attr( $c['min'] ?? '' ); ?>"></td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>

					<h3>Impuestos</h3>
					<div class="cam-grid">
						<label class="cam-f"><span>Tipo de impuesto</span>
							<select name="<?php echo esc_attr( $pre ); ?>[imp_tipo]">
								<option value="ninguno" <?php selected( $it, 'ninguno' ); ?>>Sin impuesto</option>
								<option value="pct" <?php selected( $it, 'pct' ); ?>>Porcentaje del valor declarado</option>
								<option value="dai" <?php selected( $it, 'dai' ); ?>>DAI por artículo + IVA (Guatemala)</option>
							</select></label>
						<?php
						cam_tarifas_field( $pre . '[imp_n]', $imp['n'] ?? '', 'Nombre del impuesto' );
						cam_tarifas_field( $pre . '[imp_pct]', $imp['pct'] ?? '', '% sobre el valor declarado' );
						cam_tarifas_field( $pre . '[imp_pctFlete]', $imp['pctFlete'] ?? '', '% adicional sobre el flete (opcional)' );
						cam_tarifas_field( $pre . '[imp_desde]', $imp['desde'] ?? '', 'Se cobra si el declarado supera (US$, opcional)' );
						cam_tarifas_field( $pre . '[imp_iva]', $imp['iva'] ?? '', 'IVA % (solo DAI + IVA)' );
						cam_tarifas_field( $pre . '[ivaServicio]', $d['ivaServicio'] ?? '', 'IVA sobre servicios % (opcional)' );
						?>
					</div>

					<h3>Moneda, límites y agente</h3>
					<div class="cam-grid">
						<?php
						cam_tarifas_field( $pre . '[moneda]', $d['moneda'] ?? '', 'Moneda local (ej. GTQ)' );
						cam_tarifas_field( $pre . '[tc]', $d['tc'] ?? '', 'Tipo de cambio (1 USD = ...)' );
						cam_tarifas_field( $pre . '[pesoMin]', $d['pesoMin'] ?? '', 'Peso mínimo (lb, opcional)' );
						cam_tarifas_field( $pre . '[pesoMax]', $d['pesoMax'] ?? '', 'Peso máximo (lb, opcional; si no, el general)' );
						cam_tarifas_field( $pre . '[declMin]', $d['declMin'] ?? '', 'Valor declarado mínimo (US$, opcional)' );
						cam_tarifas_field( $pre . '[declMax]', $d['declMax'] ?? '', 'Valor declarado máximo (US$, opcional)' );
						cam_tarifas_field( $pre . '[whatsapp]', $d['whatsapp'] ?? '', 'WhatsApp del agente (con código de país)' );
						?>
					</div>
				</details>
			<?php endforeach; ?>

			<p class="submit"><button type="submit" class="button button-primary button-hero">Guardar tarifas</button></p>
		</form>

		<div class="cam-card">
			<h2>Copia de seguridad</h2>
			<p class="description">Estas son las tarifas vigentes en formato JSON. Puedes guardarlas como respaldo.</p>
			<textarea readonly rows="6" class="large-text code" onclick="this.select()"><?php echo esc_textarea( wp_json_encode( $t, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) ); ?></textarea>
			<p>URL que usa la calculadora: <code><?php echo esc_html( rest_url( 'cam/v1/tarifas' ) ); ?></code></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('¿Restaurar las tarifas iniciales? Se perderán los cambios guardados.');">
				<input type="hidden" name="action" value="cam_tarifas_restaurar">
				<?php wp_nonce_field( 'cam_tarifas_restaurar' ); ?>
				<button type="submit" class="button">Restaurar tarifas iniciales</button>
			</form>
		</div>
	</div>
	<style>
		.cam-wrap .cam-card{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:16px 20px;margin:16px 0;max-width:1100px}
		.cam-wrap details.cam-card summary{cursor:pointer;display:flex;justify-content:space-between;align-items:center;gap:12px;list-style:none}
		.cam-wrap details.cam-card summary h2{margin:0}
		.cam-wrap .cam-resumen{color:#2642FE;font-weight:600}
		.cam-wrap h3{margin:18px 0 8px;font-size:14px;text-transform:uppercase;letter-spacing:.06em;color:#2642FE}
		.cam-wrap .cam-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px 16px}
		.cam-wrap .cam-f{display:flex;flex-direction:column;gap:4px;font-weight:600}
		.cam-wrap .cam-f input,.cam-wrap .cam-f select{width:100%}
		.cam-wrap .cam-cargos input,.cam-wrap .cam-cargos select{width:100%}
	</style>
	<?php
}
