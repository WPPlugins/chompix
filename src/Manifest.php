<?php
/**
 * Manifiesto del servicio → ficheros que se escriben en el sitio.
 *
 * Clase pura. No confía en el servidor a ciegas: solo acepta salidas de tamaños que el
 * sitio tiene y con sus mismas dimensiones (D3 del diseño de E3).
 *
 * @package Chompix
 */

namespace Chompix;

defined( 'ABSPATH' ) || exit;

/**
 * Planificación de escrituras a partir del manifiesto.
 */
final class Manifest {

	const FORMATS = array( 'avif', 'webp' );

	/**
	 * S5.4: el respaldo con marca va en el formato del original. Extensiones de fichero que admite cada uno.
	 */
	const FALLBACK_EXTENSIONS = array(
		'jpeg' => array( 'jpg', 'jpeg', 'jpe' ),
		'png'  => array( 'png' ),
		'webp' => array( 'webp' ),
	);

	/**
	 * Decide qué salidas se escriben y dónde (`<fichero>.<formato>`, junto al original, D4).
	 *
	 * @param array<string,mixed> $manifest Respuesta de /v1/convert.
	 * @param array<string,mixed> $metadata _wp_attachment_metadata del adjunto.
	 * @return array{writes:array<int,array{size:string,format:string,url:string,bytes:int,offset:int|null,file:string}>,skipped:array<int,array{size:string,format:string,reason:string}>,bundle:array{url:string,bytes:int}|null}
	 */
	public static function plan( array $manifest, array $metadata ) {
		$writes  = array();
		$skipped = array();
		$dir     = dirname( (string) $metadata['file'] );
		$prefix  = ( '.' === $dir || '' === $dir ) ? '' : $dir . '/';
		$targets = array(
			'full' => array(
				'file'   => self::basename( (string) $metadata['file'] ),
				'width'  => (int) $metadata['width'],
				'height' => (int) $metadata['height'],
			),
		);
		foreach ( isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array() as $name => $size ) {
			$targets[ $name ] = $size;
		}

		foreach ( isset( $manifest['outputs'] ) && is_array( $manifest['outputs'] ) ? $manifest['outputs'] : array() as $out ) {
			if ( ! self::valid_output( $out ) ) {
				continue;
			}
			$target = isset( $targets[ $out['size'] ] ) ? $targets[ $out['size'] ] : null;
			if ( null === $target ) {
				$skipped[] = self::skip( $out, 'unknown_size' );
				continue;
			}
			if ( (int) $target['width'] !== $out['width'] || (int) $target['height'] !== $out['height'] ) {
				$skipped[] = self::skip( $out, 'dimension_mismatch' );
				continue;
			}
			$name   = self::basename( (string) $target['file'] );
			$suffix = '.' . $out['format'];
			if ( self::is_fallback( $out ) ) {
				// «foto-300x200.jpg» → «foto-300x200.jpg.wm.jpg», solo si el formato es el del fichero.
				$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
				if ( ! in_array( $ext, self::FALLBACK_EXTENSIONS[ $out['format'] ], true ) ) {
					$skipped[] = self::skip( $out, 'format_mismatch' );
					continue;
				}
				$suffix = '.wm.' . pathinfo( $name, PATHINFO_EXTENSION );
			}
			$writes[] = array(
				'size'   => $out['size'],
				'format' => self::is_fallback( $out ) ? 'fallback' : $out['format'],
				'url'    => $out['url'],
				'bytes'  => $out['bytes'],
				'offset' => isset( $out['offset'] ) && is_int( $out['offset'] ) ? $out['offset'] : null,
				'file'   => $prefix . $name . $suffix,
			);
		}

		foreach ( isset( $manifest['skipped'] ) && is_array( $manifest['skipped'] ) ? $manifest['skipped'] : array() as $skip ) {
			if ( is_array( $skip ) && isset( $skip['size'], $skip['format'], $skip['reason'] ) ) {
				$skipped[] = array(
					'size'   => (string) $skip['size'],
					'format' => (string) $skip['format'],
					'reason' => (string) $skip['reason'],
				);
			}
		}

		return array(
			'writes'  => $writes,
			'skipped' => $skipped,
			'bundle'  => self::bundle( $manifest, $writes ),
		);
	}

	/**
	 * Paquete de descarga (ADR-004), solo si es coherente: cada escritura con un offset
	 * que cabe dentro de los bytes del paquete.
	 *
	 * @param array<string,mixed>            $manifest Manifiesto.
	 * @param array<int,array<string,mixed>> $writes   Escrituras planificadas.
	 * @return array{url:string,bytes:int}|null
	 */
	private static function bundle( array $manifest, array $writes ) {
		$bundle = isset( $manifest['bundle'] ) && is_array( $manifest['bundle'] ) ? $manifest['bundle'] : null;
		if ( null === $bundle || ! isset( $bundle['url'], $bundle['bytes'] ) || ! is_string( $bundle['url'] ) || ! is_int( $bundle['bytes'] ) ) {
			return null;
		}
		foreach ( $writes as $write ) {
			if ( null === $write['offset'] || $write['offset'] < 0 || $write['offset'] + $write['bytes'] > $bundle['bytes'] ) {
				return null;
			}
		}
		return array(
			'url'   => $bundle['url'],
			'bytes' => $bundle['bytes'],
		);
	}

	/**
	 * ¿Tiene la salida la forma esperada?
	 *
	 * @param mixed $out Elemento de outputs.
	 * @return bool
	 */
	private static function valid_output( $out ) {
		return is_array( $out )
			&& isset( $out['size'], $out['format'], $out['width'], $out['height'], $out['bytes'], $out['url'] )
			&& is_string( $out['size'] )
			&& ( self::is_fallback( $out )
				? isset( self::FALLBACK_EXTENSIONS[ $out['format'] ] )
				: in_array( $out['format'], self::FORMATS, true ) )
			&& is_int( $out['width'] ) && is_int( $out['height'] ) && is_int( $out['bytes'] )
			&& is_string( $out['url'] );
	}

	/**
	 * ¿Es el respaldo con marca (S5.4)? Sin `kind`, una salida es una variante (servicio anterior).
	 *
	 * @param array<string,mixed> $out Salida.
	 * @return bool
	 */
	private static function is_fallback( array $out ) {
		return isset( $out['kind'] ) && 'fallback' === $out['kind'] && is_string( $out['format'] );
	}

	/**
	 * Nombre del fichero sin directorio. Usa wp_basename() (segura con nombres multibyte)
	 * cuando existe; basename() fuera de WordPress, en los tests unitarios.
	 *
	 * @param string $path Ruta.
	 * @return string
	 */
	private static function basename( $path ) {
		return function_exists( 'wp_basename' ) ? wp_basename( $path ) : basename( $path );
	}

	/**
	 * Entrada de descarte.
	 *
	 * @param array<string,mixed> $out    Salida.
	 * @param string              $reason Motivo.
	 * @return array{size:string,format:string,reason:string}
	 */
	private static function skip( array $out, $reason ) {
		return array(
			'size'   => $out['size'],
			'format' => $out['format'],
			'reason' => $reason,
		);
	}
}
