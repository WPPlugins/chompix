<?php
/**
 * Conversión al subir (S3.2).
 *
 * Nunca rompe una subida (arch-fallback-009): cualquier fallo queda registrado en
 * `_chompix` y WordPress sigue con sus tamaños como si el plugin no existiera.
 * Nunca modifica `_wp_attachment_metadata` (RF-09): el estado propio va en `_chompix`.
 *
 * @package Chompix
 */

namespace Chompix;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Engancha la conversión a la subida y la limpieza al borrado.
 */
final class Converter {

	const META  = '_chompix';
	const MIMES = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * Registra los hooks. Solo se llama con clave (Plugin::boot).
	 */
	public static function register() {
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_metadata' ), 20, 2 );
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete' ) );
	}

	/**
	 * Retira los hooks (tests).
	 */
	public static function unregister() {
		remove_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_metadata' ), 20 );
		remove_action( 'delete_attachment', array( __CLASS__, 'on_delete' ) );
	}

	/**
	 * Tras generar WordPress sus tamaños: convertir. Devuelve los metadatos intactos.
	 *
	 * @param mixed $metadata      Metadatos del adjunto.
	 * @param int   $attachment_id ID.
	 * @return mixed
	 */
	public static function on_metadata( $metadata, $attachment_id ) {
		if ( ! is_array( $metadata ) || empty( $metadata['file'] ) ) {
			return $metadata;
		}
		try {
			self::convert( (int) $attachment_id, $metadata );
		} catch ( \Throwable $e ) {
			self::save_error( (int) $attachment_id, new WP_Error( 'chompix_internal', $e->getMessage() ) );
		}
		return $metadata;
	}

	/**
	 * Convierte un adjunto y guarda las salidas junto a sus ficheros.
	 *
	 * @param int                 $id       ID del adjunto.
	 * @param array<string,mixed> $metadata Metadatos de WordPress.
	 */
	public static function convert( $id, array $metadata ) {
		if ( ! in_array( get_post_mime_type( $id ), self::MIMES, true ) ) {
			update_post_meta(
				$id,
				self::META,
				array(
					'v'      => 1,
					'status' => 'skipped',
					'reason' => 'unsupported_format',
					'at'     => time(),
				)
			);
			return;
		}
		$client = Settings::client();
		if ( null === $client ) {
			return;
		}

		$base     = trailingslashit( wp_get_upload_dir()['basedir'] );
		$original = $base . $metadata['file'];
		$dir      = trailingslashit( dirname( $original ) );
		$sizes    = isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array();
		$bytes    = array();
		foreach ( $sizes as $name => $size ) {
			// WordPress 6.0+ guarda filesize en los metadatos; si falta, se mide.
			$bytes[ $name ] = isset( $size['filesize'] ) ? (int) $size['filesize'] : (int) @filesize( $dir . $size['file'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$own    = self::own_files( $id );
		$source = self::source( $id, $metadata, $base, $original );

		$manifest = $client->convert(
			$source['path'],
			SizePayload::build( wp_get_registered_image_subsizes(), $sizes, $bytes ),
			Settings::watermark_payload( $id ) // E5: null si está desactivada o la imagen está excluida.
		);
		if ( is_wp_error( $manifest ) ) {
			self::save_error( $id, $manifest );
			return;
		}

		$plan    = Manifest::plan( $manifest, $metadata );
		$outputs = array();
		$skipped = $plan['skipped'];

		// ADR-004: con paquete, 1 descarga en vez de una por salida.
		$bundle = null;
		if ( null !== $plan['bundle'] ) {
			$bundle = self::fetch_bundle( $client, $plan['bundle'] );
			if ( is_wp_error( $bundle ) ) {
				self::save_error( $id, $bundle ); // El paquete consumió las salidas: reconvertir más tarde.
				return;
			}
		}

		foreach ( $plan['writes'] as $write ) {
			$reason = null;
			$data   = '';
			// RF-09: un .avif/.webp que no creamos nosotros (Imagify, EWWW…) nunca se sobrescribe.
			if ( file_exists( $base . $write['file'] ) && ! isset( $own[ $write['file'] ] ) ) {
				$reason = 'foreign_file';
			} else {
				$data = null === $bundle ? $client->download( $write['url'] ) : self::slice( $bundle, $write['offset'], $write['bytes'] );
			}
			if ( null !== $reason ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				// Ya decidido.
			} elseif ( is_wp_error( $data ) ) {
				$reason = 'download_failed';
			} elseif ( strlen( $data ) !== $write['bytes'] ) {
				$reason = 'corrupt_download';
			} elseif ( ! self::write( $base, $write['file'], $data ) ) {
				$reason = 'write_failed';
			}
			if ( null !== $reason ) {
				$skipped[] = array(
					'size'   => $write['size'],
					'format' => $write['format'],
					'reason' => $reason,
				);
				continue;
			}
			$outputs[ $write['size'] ][ $write['format'] ] = array(
				'file'  => $write['file'],
				'bytes' => $write['bytes'],
			);
		}
		if ( null !== $bundle ) {
			fclose( $bundle['handle'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			wp_delete_file( $bundle['path'] );
		}
		// Lo propio que esta conversión ya no produce (p. ej. el .wm.jpg tras quitar la marca) se borra:
		// si no, quedaría en disco sin registrar y la desinstalación no lo encontraría.
		$kept = array();
		foreach ( $outputs as $formats ) {
			foreach ( $formats as $output ) {
				$kept[ $output['file'] ] = true;
			}
		}
		foreach ( array_keys( $own ) as $file ) {
			if ( ! isset( $kept[ $file ] ) ) {
				wp_delete_file( $base . $file );
			}
		}

		update_post_meta(
			$id,
			self::META,
			array(
				'v'            => 1,
				'status'       => 'done',
				'at'           => time(),
				'source_bytes' => (int) @filesize( $original ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				'source'       => $source['label'],
				'outputs'      => $outputs,
				'skipped'      => $skipped,
			)
		);
	}

	/**
	 * Ficheros que el plugin registró para el adjunto (ruta relativa => true).
	 *
	 * @param int $id ID del adjunto.
	 * @return array<string,bool>
	 */
	public static function own_files( $id ) {
		$state = get_post_meta( $id, self::META, true );
		$own   = array();
		if ( is_array( $state ) && ! empty( $state['outputs'] ) && is_array( $state['outputs'] ) ) {
			foreach ( $state['outputs'] as $formats ) {
				foreach ( (array) $formats as $output ) {
					if ( isset( $output['file'] ) ) {
						$own[ $output['file'] ] = true;
					}
				}
			}
		}
		return $own;
	}

	/**
	 * Fichero desde el que convertir. Con Imagify, su copia del original verdadero
	 * (uploads/backup/), si tiene las mismas dimensiones: así no se apilan dos compresiones
	 * con pérdida (RF-09, D4 de S3.5). Si Imagify redimensionó el original, no cuadra y se usa el actual.
	 *
	 * @param int                 $id       ID del adjunto.
	 * @param array<string,mixed> $metadata Metadatos.
	 * @param string              $base     Directorio de uploads con barra final.
	 * @param string              $original Ruta del fichero actual.
	 * @return array{path:string,label:string}
	 */
	private static function source( $id, array $metadata, $base, $original ) {
		$current = array(
			'path'  => $original,
			'label' => 'current',
		);
		if ( '' === get_post_meta( $id, '_imagify_data', true ) ) {
			return $current;
		}
		$backup = $base . 'backup/' . $metadata['file'];
		if ( ! file_exists( $backup ) || ! self::inside_uploads( $base, $backup ) ) {
			return $current;
		}
		$size = wp_getimagesize( $backup );
		if ( ! $size || (int) $size[0] !== (int) $metadata['width'] || (int) $size[1] !== (int) $metadata['height'] ) {
			return $current;
		}
		return array(
			'path'  => $backup,
			'label' => 'imagify_backup',
		);
	}

	/**
	 * Al borrar el adjunto, borra sus .avif/.webp. Solo los que el plugin registró.
	 *
	 * @param int $id ID del adjunto.
	 */
	public static function on_delete( $id ) {
		$state = get_post_meta( $id, self::META, true );
		if ( ! is_array( $state ) || empty( $state['outputs'] ) || ! is_array( $state['outputs'] ) ) {
			return;
		}
		$base = trailingslashit( wp_get_upload_dir()['basedir'] );
		foreach ( $state['outputs'] as $formats ) {
			foreach ( (array) $formats as $output ) {
				if ( isset( $output['file'] ) && self::inside_uploads( $base, $base . $output['file'] ) ) {
					wp_delete_file( $base . $output['file'] );
				}
			}
		}
	}

	/**
	 * Descarga el paquete a un temporal y lo abre para leer por trozos.
	 *
	 * @param Client                      $client Cliente.
	 * @param array{url:string,bytes:int} $bundle Paquete del manifiesto.
	 * @return array{handle:resource,path:string}|WP_Error
	 */
	private static function fetch_bundle( Client $client, array $bundle ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$path   = wp_tempnam( 'chompix-bundle' );
		$result = $client->download_to_file( $bundle['url'], $path );
		if ( is_wp_error( $result ) ) {
			wp_delete_file( $path );
			return $result;
		}
		clearstatcache( true, $path );
		if ( filesize( $path ) !== $bundle['bytes'] ) {
			wp_delete_file( $path );
			return new WP_Error( 'chompix_corrupt_download', __( 'The download of the converted images was incomplete. Try again later.', 'chompix' ) );
		}
		// Lectura local de un temporal recién descargado; WP_Filesystem no permite leer por trozos.
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			wp_delete_file( $path );
			return new WP_Error( 'chompix_read_error', __( 'The download could not be read.', 'chompix' ) );
		}
		return array(
			'handle' => $handle,
			'path'   => $path,
		);
	}

	/**
	 * Una salida del paquete.
	 *
	 * @param array{handle:resource,path:string} $bundle Paquete abierto.
	 * @param int|null                           $offset Posición.
	 * @param int                                $bytes  Longitud.
	 * @return string|WP_Error
	 */
	private static function slice( array $bundle, $offset, $bytes ) {
		if ( null === $offset || 0 !== fseek( $bundle['handle'], $offset ) ) {
			return new WP_Error( 'chompix_corrupt_download', 'offset' );
		}
		$data = $bytes > 0 ? fread( $bundle['handle'], $bytes ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		return false === $data ? new WP_Error( 'chompix_read_error', 'fread' ) : $data;
	}

	/**
	 * Escribe una salida dentro de uploads.
	 *
	 * @param string $base     Directorio base de uploads, con barra final.
	 * @param string $relative Ruta relativa.
	 * @param string $data     Contenido.
	 * @return bool
	 */
	private static function write( $base, $relative, $data ) {
		$path = $base . $relative;
		if ( ! self::inside_uploads( $base, $path ) ) {
			return false;
		}
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		return $wp_filesystem && $wp_filesystem->put_contents( $path, $data, FS_CHMOD_FILE );
	}

	/**
	 * ¿Está la ruta dentro de uploads? Se comprueba sobre el directorio real, sin «..».
	 *
	 * @param string $base Directorio de uploads.
	 * @param string $path Ruta a comprobar.
	 * @return bool
	 */
	private static function inside_uploads( $base, $path ) {
		$real_base = realpath( $base );
		$real_dir  = realpath( dirname( $path ) );
		return false !== $real_base && false !== $real_dir
			&& 0 === strpos( wp_normalize_path( $real_dir ) . '/', wp_normalize_path( $real_base ) . '/' );
	}

	/**
	 * Registra un error sin interrumpir nada.
	 *
	 * @param int      $id    ID del adjunto.
	 * @param WP_Error $error Error.
	 */
	private static function save_error( $id, WP_Error $error ) {
		$state = array(
			'v'      => 1,
			'status' => 'error',
			'at'     => time(),
			'error'  => array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
			),
		);
		// Los ficheros de una conversión anterior siguen en disco: si se olvidaran, la siguiente
		// los tomaría por ajenos (foreign_file) y ni el borrado ni la desinstalación los quitarían.
		$previous = get_post_meta( $id, self::META, true );
		if ( is_array( $previous ) && ! empty( $previous['outputs'] ) && is_array( $previous['outputs'] ) ) {
			$state['outputs'] = $previous['outputs'];
		}
		update_post_meta( $id, self::META, $state );
	}

	/**
	 * Olvida el estado del adjunto (vuelve a quedar pendiente) y borra los ficheros que registró.
	 *
	 * @param int $id ID del adjunto.
	 */
	public static function forget( $id ) {
		self::on_delete( $id );
		delete_post_meta( $id, self::META );
	}
}
