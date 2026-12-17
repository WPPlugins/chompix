<?php
/**
 * Recogida de hechos para la auditoría (RF-09). Solo lectura: no escribe, no borra, no llama a la red.
 *
 * @package Chompix
 */

namespace Chompix;

defined( 'ABSPATH' ) || exit;

/**
 * Hechos del sitio.
 */
final class SiteFacts {

	/**
	 * Adjuntos que se revisan en busca de variantes ajenas.
	 */
	const SAMPLE = 50;

	/**
	 * Recoge los hechos que evalúa Audit.
	 *
	 * @return array<string,mixed>
	 */
	public static function collect() {
		return array(
			'plugins'         => self::plugins(),
			'options'         => self::options(),
			'meta_keys'       => self::meta_keys(),
			'htaccess'        => self::htaccess(),
			'dirs'            => self::dirs(),
			'foreign_files'   => self::foreign_files(),
			'editor_converts' => self::editor_converts(),
			'server'          => self::server(),
		);
	}

	/**
	 * Plugins de las firmas instalados: slug => active|inactive.
	 *
	 * @return array<string,string>
	 */
	private static function plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$slugs = array_column( Audit::SIGNATURES, 'slug' );
		$found = array();
		foreach ( array_keys( get_plugins() ) as $file ) {
			$slug = dirname( $file );
			if ( in_array( $slug, $slugs, true ) ) {
				$found[ $slug ] = is_plugin_active( $file ) ? 'active' : 'inactive';
			}
		}
		return $found;
	}

	/**
	 * Opciones de las firmas que existen.
	 *
	 * @return array<int,string>
	 */
	private static function options() {
		$found = array();
		foreach ( Audit::SIGNATURES as $sig ) {
			foreach ( $sig['options'] as $option ) {
				if ( null !== get_option( $option, null ) ) {
					$found[] = $option;
				}
			}
		}
		return $found;
	}

	/**
	 * Claves de metadatos de las firmas presentes en algún adjunto.
	 *
	 * @return array<int,string>
	 */
	private static function meta_keys() {
		global $wpdb;
		$keys = array();
		foreach ( Audit::SIGNATURES as $sig ) {
			$keys = array_merge( $keys, $sig['meta_keys'] );
		}
		if ( ! $keys ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// Consulta de solo lectura, una vez, al abrir los ajustes o con wp chompix doctor.
		return $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key IN ($placeholders)", $keys ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders son %s generados arriba.
	}

	/**
	 * Contenido de los .htaccess que afectan a las imágenes: raíz y uploads.
	 *
	 * @return string
	 */
	private static function htaccess() {
		$content = '';
		foreach ( array( ABSPATH . '.htaccess', trailingslashit( wp_get_upload_dir()['basedir'] ) . '.htaccess', WP_CONTENT_DIR . '/.htaccess' ) as $file ) {
			if ( is_readable( $file ) ) {
				$content .= file_get_contents( $file ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			}
		}
		return $content;
	}

	/**
	 * Carpetas de las firmas que existen (en uploads o en wp-content).
	 *
	 * @return array<int,string>
	 */
	private static function dirs() {
		$uploads = trailingslashit( wp_get_upload_dir()['basedir'] );
		$found   = array();
		foreach ( Audit::SIGNATURES as $sig ) {
			foreach ( $sig['dirs'] as $dir ) {
				if ( is_dir( $uploads . $dir ) || is_dir( WP_CONTENT_DIR . '/' . $dir ) ) {
					$found[] = $dir;
				}
			}
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * Variantes .webp/.avif junto a las imágenes que Chompix no registró (muestra reciente).
	 *
	 * @return int
	 */
	private static function foreign_files() {
		$ids   = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => 'image',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => self::SAMPLE,
				'no_found_rows'  => true,
			)
		);
		$base  = trailingslashit( wp_get_upload_dir()['basedir'] );
		$count = 0;
		foreach ( $ids as $id ) {
			$meta = wp_get_attachment_metadata( $id );
			if ( ! is_array( $meta ) || empty( $meta['file'] ) ) {
				continue;
			}
			$own = Converter::own_files( $id );
			$dir = trailingslashit( dirname( $meta['file'] ) );
			$dir = './' === $dir ? '' : $dir;
			$rel = array( $meta['file'] );
			foreach ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array() as $size ) {
				if ( isset( $size['file'] ) ) {
					$rel[] = $dir . $size['file'];
				}
			}
			foreach ( $rel as $file ) {
				foreach ( array( 'webp', 'avif' ) as $format ) {
					if ( ! isset( $own[ "{$file}.{$format}" ] ) && file_exists( $base . "{$file}.{$format}" ) ) {
						++$count;
					}
				}
			}
		}
		return $count;
	}

	/**
	 * ¿Genera WordPress ya los tamaños en WebP/AVIF por su cuenta? (Otras conversiones, como HEIC → JPEG, no cuentan.)
	 *
	 * @return bool
	 */
	private static function editor_converts() {
		// Se lee el filtro del núcleo, no se define uno propio.
		$map = apply_filters( 'image_editor_output_format', array(), 'foto.jpg', 'image/jpeg' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		foreach ( (array) $map as $target ) {
			if ( in_array( $target, array( 'image/webp', 'image/avif' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Servidor web: nginx | apache | other.
	 *
	 * @return string
	 */
	public static function server() {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		if ( false !== strpos( $software, 'nginx' ) ) {
			return 'nginx';
		}
		if ( false !== strpos( $software, 'apache' ) || false !== strpos( $software, 'litespeed' ) ) {
			return 'apache';
		}
		return 'other';
	}
}
