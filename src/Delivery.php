<?php
/**
 * Entrega por <picture> en el front (S3.3).
 *
 * Filtros oficiales y, para lo que no pasa por ellos (widgets de constructores), un buffer de la
 * página completa (S3.7). Solo se ofrecen las variantes que el plugin registró en `_chompix`:
 * un .avif suelto de otro plugin no se sirve (RF-09).
 *
 * @package Chompix
 */

namespace Chompix;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks de entrega.
 */
final class Delivery {

	/**
	 * Registra los filtros. Solo con clave (Plugin::boot).
	 */
	public static function register() {
		add_filter( 'wp_content_img_tag', array( __CLASS__, 'content_img' ), 20, 3 );
		add_filter( 'wp_get_attachment_image', array( __CLASS__, 'attachment_image' ), 20, 2 );
		// Tarde, para quedar dentro del buffer de las cachés de página (WP Rocket, LiteSpeed Cache):
		// guardan ya el HTML con los <picture>.
		add_action( 'template_redirect', array( __CLASS__, 'start_page_buffer' ), 1000 );
	}

	/**
	 * Retira los filtros (tests).
	 */
	public static function unregister() {
		remove_filter( 'wp_content_img_tag', array( __CLASS__, 'content_img' ), 20 );
		remove_filter( 'wp_get_attachment_image', array( __CLASS__, 'attachment_image' ), 20 );
		remove_action( 'template_redirect', array( __CLASS__, 'start_page_buffer' ), 1000 );
	}

	/**
	 * Imágenes del contenido (the_content, widgets, bloques).
	 *
	 * @param string $html          <img>.
	 * @param string $context       Contexto.
	 * @param int    $attachment_id ID del adjunto, 0 si WordPress no lo identificó.
	 * @return string
	 */
	public static function content_img( $html, $context, $attachment_id ) {
		return self::wrap( $html, (int) $attachment_id );
	}

	/**
	 * Imágenes de wp_get_attachment_image() (imagen destacada, galerías, temas).
	 *
	 * @param string $html          <img>.
	 * @param int    $attachment_id ID del adjunto.
	 * @return string
	 */
	public static function attachment_image( $html, $attachment_id ) {
		return self::wrap( $html, (int) $attachment_id );
	}

	/**
	 * Parámetros de la vista previa de los constructores: ahí no se toca el HTML.
	 */
	const BUILDER_PREVIEW = array( 'elementor-preview', 'et_fb', 'fl_builder', 'bricks', 'ct_builder', 'tve', 'vc_editable', 'brizy-edit-iframe' );

	/**
	 * Empieza el buffer de la página (S3.7) si hace falta.
	 */
	public static function start_page_buffer() {
		if ( self::skip_context() || self::builder_preview() ) {
			return;
		}
		$rewrite = Rewrite::status();
		if ( null !== $rewrite && 'active' === $rewrite['status'] ) {
			return; // La misma URL ya cubre todas las imágenes.
		}
		/**
		 * Permite desactivar el <picture> de página completa.
		 *
		 * @param bool $enabled true por defecto.
		 */
		if ( ! apply_filters( 'chompix_page_filter', true ) ) {
			return;
		}
		ob_start( array( __CLASS__, 'filter_page' ) );
	}

	/**
	 * Callback del buffer: solo HTML.
	 *
	 * @param string $html Página.
	 * @return string
	 */
	public static function filter_page( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<img' ) ) {
			return $html;
		}
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) && false === stripos( $header, 'text/html' ) ) {
				return $html;
			}
		}
		return PageFilter::apply( $html, array( __CLASS__, 'resolve' ) );
	}

	/**
	 * URLs de la página → variantes, con una consulta a postmeta para toda la página.
	 *
	 * @param array<int,string> $urls URLs de imagen.
	 * @return array<string,array<string,array<int,string>>>
	 */
	public static function resolve( array $urls ) {
		global $wpdb;
		$base       = preg_replace( '#^https?:#i', '', trailingslashit( wp_get_upload_dir()['baseurl'] ) );
		$candidates = array();
		foreach ( $urls as $url ) {
			$path = preg_replace( '#^https?:#i', '', explode( '?', $url, 2 )[0] );
			if ( 0 !== strpos( $path, $base ) ) {
				continue;
			}
			$rel                = rawurldecode( substr( $path, strlen( $base ) ) );
			$original           = preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $rel );
			$candidates[ $url ] = array_unique( array( $rel, $original, preg_replace( '/(\.[a-z0-9]+)$/i', '-scaled$1', $original ) ) );
		}
		if ( ! $candidates ) {
			return array();
		}
		$files        = array_values( array_unique( array_merge( ...array_values( $candidates ) ) ) );
		$placeholders = implode( ',', array_fill( 0, count( $files ), '%s' ) );
		// Una consulta por página, solo en el front y solo si hay imágenes de la biblioteca.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN ($placeholders)", $files ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders son %s generados arriba.
		$ids  = array();
		foreach ( $rows as $row ) {
			$ids[ $row->meta_value ] = (int) $row->post_id;
		}
		if ( ! $ids ) {
			return array();
		}
		update_meta_cache( 'post', array_values( $ids ) );
		$found = array();
		$cache = array();
		foreach ( $candidates as $url => $files_of_url ) {
			foreach ( $files_of_url as $file ) {
				if ( ! isset( $ids[ $file ] ) ) {
					continue;
				}
				$id = $ids[ $file ];
				if ( ! isset( $cache[ $id ] ) ) {
					$cache[ $id ] = self::available( $id );
				}
				if ( $cache[ $id ]['avif'] || $cache[ $id ]['webp'] || $cache[ $id ]['fallback'] ) {
					$found[ $url ] = $cache[ $id ];
				}
				break;
			}
		}
		return $found;
	}

	/**
	 * ¿Vista previa de un constructor (Elementor, Divi, Beaver, Bricks, Oxygen…)?
	 *
	 * @return bool
	 */
	private static function builder_preview() {
		foreach ( self::BUILDER_PREVIEW as $param ) {
			if ( isset( $_GET[ $param ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo se comprueba si existe, no se usa el valor.
				return true;
			}
		}
		return is_customize_preview();
	}

	/**
	 * Variantes disponibles del adjunto, por formato: nombres de los ficheros originales.
	 *
	 * @param int $attachment_id ID.
	 * @return array<string,array<int,string>>
	 */
	public static function available( $attachment_id ) {
		$state     = get_post_meta( $attachment_id, Converter::META, true );
		$available = array(
			'avif'     => array(),
			'webp'     => array(),
			'fallback' => array(),
		);
		if ( ! is_array( $state ) || ! isset( $state['status'] ) || 'done' !== $state['status'] || empty( $state['outputs'] ) ) {
			return $available;
		}
		foreach ( $state['outputs'] as $formats ) {
			foreach ( (array) $formats as $format => $output ) {
				if ( ! isset( $available[ $format ], $output['file'] ) ) {
					continue;
				}
				// «foto-300x200.jpg.avif» → «foto-300x200.jpg»; respaldo «foto-300x200.jpg.wm.jpg» → igual (S5.4).
				$original               = 'fallback' === $format
					? preg_replace( '/\.wm\.[^.\/]+$/', '', $output['file'] )
					: substr( $output['file'], 0, -strlen( '.' . $format ) );
				$available[ $format ][] = wp_basename( $original );
			}
		}
		return $available;
	}

	/**
	 * Envuelve si procede.
	 *
	 * @param string $html          <img>.
	 * @param int    $attachment_id ID.
	 * @return string
	 */
	private static function wrap( $html, $attachment_id ) {
		if ( $attachment_id <= 0 || self::skip_context() ) {
			return $html;
		}
		return Picture::wrap( $html, self::available( $attachment_id ) );
	}

	/**
	 * Escritorio, feeds, API REST y AMP reciben el HTML intacto.
	 *
	 * @return bool
	 */
	private static function skip_context() {
		return ( is_admin() && ! wp_doing_ajax() )
			|| is_feed()
			|| wp_is_json_request()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( function_exists( 'amp_is_request' ) && amp_is_request() );
	}
}
