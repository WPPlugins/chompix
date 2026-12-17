<?php
/**
 * Conversión masiva de la biblioteca (E4, ADR-006).
 *
 * El servicio lleva el ritmo: avisa al endpoint firmado del sitio y, en cada aviso, el sitio
 * convierte unas cuantas imágenes pendientes con el mismo Converter de la subida (~20 s como
 * máximo) y responde cuántas quedan. Sin wp-cron y sin navegador abierto.
 *
 * @package Chompix
 */

namespace Chompix;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Endpoint de avisos, tandas de conversión y recuento de la biblioteca.
 */
final class Bulk {

	const OPTION = 'chompix_bulk';
	const LOCK   = 'chompix_bulk_lock';
	const ROUTE  = 'chompix/v1';
	const SKEW   = 300; // Segundos de margen para la marca de tiempo del aviso.
	const BUDGET = 20;  // Segundos de conversión por aviso.
	const BATCH  = 25;  // Imágenes como mucho por aviso.
	const TTL    = 90;  // Caducidad del candado si un aviso muere a medias.

	/**
	 * Caché del estado del lote según el servicio (S4.3): Ajustes pregunta como mucho cada 30 s.
	 */
	const STATUS_CACHE = 'chompix_bulk_status';

	/**
	 * Registra el endpoint. Solo se llama con clave (Plugin::boot).
	 */
	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Retira el hook (tests).
	 */
	public static function unregister() {
		remove_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Ruta de avisos.
	 */
	public static function routes() {
		register_rest_route(
			self::ROUTE,
			'/tick',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'tick' ),
				'permission_callback' => array( __CLASS__, 'authorized' ),
			)
		);
	}

	/**
	 * URL del endpoint que se registra en el servicio.
	 *
	 * @return string
	 */
	public static function callback() {
		return rest_url( self::ROUTE . '/tick' );
	}

	/**
	 * Comprueba la firma del aviso. Sin lote guardado deja pasar: tick() responde «cancelled»
	 * y el servicio cierra el lote. Con lote, sin firma válida, 401 sin detalle.
	 *
	 * @param WP_REST_Request $request Petición.
	 * @return bool|WP_Error
	 */
	public static function authorized( WP_REST_Request $request ) {
		$secret = self::secret();
		if ( '' === $secret ) {
			return true;
		}
		$ok = self::verify(
			$secret,
			(string) $request->get_header( 'x-chompix-timestamp' ),
			(string) $request->get_header( 'x-chompix-signature' ),
			$request->get_body(),
			time()
		);
		return $ok ? true : new WP_Error( 'chompix_unauthorized', 'Unauthorized', array( 'status' => 401 ) );
	}

	/**
	 * Firma HMAC-SHA256(secreto, "marca.cuerpo") en hex, con la marca dentro de la ventana.
	 *
	 * @param string $secret    Secreto del lote.
	 * @param string $timestamp Marca de tiempo Unix del aviso.
	 * @param string $signature Firma recibida.
	 * @param string $body      Cuerpo crudo.
	 * @param int    $now       Hora actual.
	 * @return bool
	 */
	public static function verify( $secret, $timestamp, $signature, $body, $now ) {
		if ( '' === $secret || '' === $signature || ! preg_match( '/^[0-9]{1,12}$/', $timestamp ) ) {
			return false;
		}
		if ( abs( $now - (int) $timestamp ) > self::SKEW ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', $timestamp . '.' . $body, $secret ), strtolower( $signature ) );
	}

	/**
	 * Informe que recibe el servicio tras cada tanda.
	 *
	 * @param bool $quota     Se agotó la cuota.
	 * @param int  $remaining Imágenes pendientes.
	 * @param int  $converted Convertidas en esta tanda.
	 * @param int  $failed    Con error en esta tanda.
	 * @return array{status:string,remaining:int,converted:int,failed:int}
	 */
	public static function report( $quota, $remaining, $converted, $failed ) {
		if ( $quota ) {
			$status = 'quota';
		} elseif ( 0 === $remaining ) {
			$status = 'done';
		} else {
			$status = 'continue';
		}
		return array(
			'status'    => $status,
			'remaining' => $remaining,
			'converted' => $converted,
			'failed'    => $failed,
		);
	}

	/**
	 * Un aviso del servicio: convierte una tanda y responde cuántas quedan.
	 *
	 * @return WP_REST_Response
	 */
	public static function tick() {
		if ( '' === self::secret() || ! Settings::has_key() ) {
			return new WP_REST_Response( array_merge( self::report( false, 0, 0, 0 ), array( 'status' => 'cancelled' ) ) );
		}
		if ( ! self::lock() ) {
			// Otro aviso sigue convirtiendo: no se solapan.
			return new WP_REST_Response( self::report( false, max( 1, self::pending_count() ), 0, 0 ) );
		}
		ignore_user_abort( true ); // Si el servicio corta, la tanda termina y el candado se suelta.
		try {
			$result = self::run( self::BUDGET, self::BATCH );
		} finally {
			delete_option( self::LOCK );
		}
		return new WP_REST_Response( self::report( $result['quota'], self::pending_count(), $result['converted'], $result['failed'] ) );
	}

	/**
	 * Convierte pendientes hasta agotar el tiempo, el lote o la cuota.
	 *
	 * @param int $budget Segundos.
	 * @param int $limit  Imágenes como mucho.
	 * @return array{converted:int,failed:int,quota:bool}
	 */
	public static function run( $budget, $limit ) {
		$deadline  = microtime( true ) + $budget;
		$converted = 0;
		$failed    = 0;
		foreach ( self::pending_ids( $limit ) as $id ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			$metadata = wp_get_attachment_metadata( $id );
			if ( ! is_array( $metadata ) || empty( $metadata['file'] ) ) {
				// Sin metadatos no hay nada que convertir; se marca para no volver a intentarlo.
				update_post_meta(
					$id,
					Converter::META,
					array(
						'v'      => 1,
						'status' => 'skipped',
						'reason' => 'no_metadata',
						'at'     => time(),
					)
				);
				continue;
			}
			Converter::on_metadata( $metadata, $id ); // Atrapa cualquier excepción y la deja en _chompix.
			$state = get_post_meta( $id, Converter::META, true );
			if ( is_array( $state ) && isset( $state['status'] ) && 'done' === $state['status'] ) {
				++$converted;
			} elseif ( is_array( $state ) && isset( $state['error']['code'] ) && 'chompix_quota_exceeded' === $state['error']['code'] ) {
				Converter::forget( $id ); // Sigue pendiente para cuando haya cuota.
				return array(
					'converted' => $converted,
					'failed'    => $failed,
					'quota'     => true,
				);
			} elseif ( ! is_array( $state ) || ! isset( $state['status'] ) || 'skipped' !== $state['status'] ) {
				++$failed;
			}
		}
		return array(
			'converted' => $converted,
			'failed'    => $failed,
			'quota'     => false,
		);
	}

	/**
	 * Arranca (o reanuda) la conversión masiva en el servicio con un secreto nuevo.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public static function start() {
		$client = Settings::client();
		if ( null === $client ) {
			return new WP_Error( 'chompix_no_key', __( 'The API key is missing (Settings → Chompix).', 'chompix' ) );
		}
		$secret = wp_generate_password( 48, false );
		update_option( self::OPTION, array( 'secret' => $secret ), false );
		delete_transient( self::STATUS_CACHE );
		return $client->bulk_start( self::callback(), $secret );
	}

	/**
	 * Para la conversión masiva: el servicio deja de avisar y, por si llega un aviso en vuelo,
	 * sin secreto el sitio responde «cancelled».
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public static function cancel() {
		delete_option( self::OPTION );
		delete_transient( self::STATUS_CACHE );
		$client = Settings::client();
		if ( null === $client ) {
			return new WP_Error( 'chompix_no_key', __( 'The API key is missing (Settings → Chompix).', 'chompix' ) );
		}
		return $client->bulk_cancel( self::callback() );
	}

	/**
	 * Lote de este sitio según el servicio (S4.3), o null si no hay o no se pudo preguntar.
	 * Guarda la respuesta 30 s, también la fallida: un servicio caído no frena cada visita a Ajustes.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function site_status() {
		$cached = get_transient( self::STATUS_CACHE );
		if ( false === $cached ) {
			$client = Settings::client();
			$result = null === $client ? null : $client->bulk_status();
			$cached = array( 'site' => null );
			if ( is_array( $result ) && isset( $result['sites'] ) && is_array( $result['sites'] ) ) {
				foreach ( $result['sites'] as $site ) {
					if ( is_array( $site ) && isset( $site['callback'] ) && self::callback() === $site['callback'] ) {
						$cached['site'] = $site;
					}
				}
			}
			set_transient( self::STATUS_CACHE, $cached, 30 );
		}
		return is_array( $cached ) && is_array( $cached['site'] ) ? $cached['site'] : null;
	}

	/**
	 * «Retry failed» (S4.3): las imágenes con error vuelven a pendientes. Las descartadas no.
	 *
	 * @return int Cuántas.
	 */
	public static function reset_failed() {
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
				Converter::META,
				'%s:6:"status";s:5:"error";%'
			)
		);
		foreach ( $ids as $id ) {
			Converter::forget( (int) $id );
		}
		return count( $ids );
	}

	/**
	 * Estado de la biblioteca: imágenes convertibles, convertidas, con error y pendientes.
	 *
	 * @return array{total:int,done:int,error:int,pending:int}
	 */
	public static function counts() {
		global $wpdb;
		list( $jpeg, $png, $webp ) = Converter::MIMES;

		// Consulta literal dentro de prepare(): un recuento propio que ninguna API de WordPress da.
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) AS total,
					SUM( m.meta_id IS NULL ) AS pending,
					SUM( m.meta_value LIKE %s ) AS done,
					SUM( m.meta_value LIKE %s ) AS error
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.post_type = 'attachment' AND p.post_mime_type IN ( %s, %s, %s )",
				'%s:6:"status";s:4:"done";%',
				'%s:6:"status";s:5:"error";%',
				Converter::META,
				$jpeg,
				$png,
				$webp
			),
			ARRAY_A
		);
		return array(
			'total'   => (int) ( $row['total'] ?? 0 ),
			'done'    => (int) ( $row['done'] ?? 0 ),
			'error'   => (int) ( $row['error'] ?? 0 ),
			'pending' => (int) ( $row['pending'] ?? 0 ),
		);
	}

	/**
	 * Imágenes pendientes (sin `_chompix`).
	 *
	 * @return int
	 */
	public static function pending_count() {
		return self::counts()['pending'];
	}

	/**
	 * IDs pendientes, las más recientes primero (son las que más se ven).
	 *
	 * @param int $limit Cuántas.
	 * @return array<int,int>
	 */
	public static function pending_ids( $limit ) {
		global $wpdb;
		list( $jpeg, $png, $webp ) = Converter::MIMES;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.post_type = 'attachment' AND p.post_mime_type IN ( %s, %s, %s ) AND m.meta_id IS NULL
				ORDER BY p.ID DESC LIMIT %d",
				Converter::META,
				$jpeg,
				$png,
				$webp,
				(int) $limit
			)
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Secreto del lote guardado, o cadena vacía.
	 *
	 * @return string
	 */
	private static function secret() {
		$state = get_option( self::OPTION );
		return is_array( $state ) && isset( $state['secret'] ) && is_string( $state['secret'] ) ? $state['secret'] : '';
	}

	/**
	 * Toma el candado de forma atómica (add_option falla si ya existe). Un candado caducado
	 * se libera una vez.
	 *
	 * @return bool
	 */
	private static function lock() {
		if ( add_option( self::LOCK, time() + self::TTL, '', false ) ) {
			return true;
		}
		$until = (int) get_option( self::LOCK, 0 );
		if ( $until > time() ) {
			return false;
		}
		delete_option( self::LOCK );
		return add_option( self::LOCK, time() + self::TTL, '', false );
	}
}
