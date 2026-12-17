<?php
/**
 * Cuerpo multipart/form-data para wp_remote_post().
 *
 * WordPress no construye multipart por sí mismo; hacerlo a mano evita depender de cURL
 * directamente (code-http-004) y de extensiones del hosting.
 *
 * @package Chompix
 */

namespace Chompix;

defined( 'ABSPATH' ) || exit;

/**
 * Construcción de cuerpos multipart.
 */
final class Multipart {

	/**
	 * Límite aleatorio para separar las partes.
	 *
	 * @return string
	 */
	public static function boundary() {
		return 'chompix-' . bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Construye el cuerpo. Los campos van antes que el fichero: el servidor valida
	 * los tamaños antes de recibir la imagen.
	 *
	 * @param string               $boundary     Límite.
	 * @param array<string,string> $fields       Campos de texto.
	 * @param string               $file_field   Nombre del campo del fichero.
	 * @param string               $filename     Nombre del fichero.
	 * @param string               $content_type Tipo MIME declarado.
	 * @param string               $data         Contenido binario.
	 * @return string
	 */
	public static function build( $boundary, array $fields, $file_field, $filename, $content_type, $data ) {
		return self::build_files( $boundary, $fields, array( array( $file_field, $filename, $content_type, $data ) ) );
	}

	/**
	 * Varios ficheros, en el orden dado, después de los campos.
	 *
	 * @param string                                                $boundary Límite.
	 * @param array<string,string>                                  $fields   Campos de texto.
	 * @param array<int,array{0:string,1:string,2:string,3:string}> $files Campo, nombre, tipo y contenido.
	 * @return string
	 */
	public static function build_files( $boundary, array $fields, array $files ) {
		$body = '';
		foreach ( $fields as $name => $value ) {
			$body .= "--{$boundary}\r\n"
				. 'Content-Disposition: form-data; name="' . self::clean( $name ) . "\"\r\n\r\n"
				. $value . "\r\n";
		}
		foreach ( $files as $file ) {
			list( $field, $filename, $content_type, $data ) = $file;
			$body .= "--{$boundary}\r\n"
				. 'Content-Disposition: form-data; name="' . self::clean( $field ) . '"; filename="' . self::clean( $filename ) . "\"\r\n"
				. 'Content-Type: ' . self::clean( $content_type ) . "\r\n\r\n"
				. $data . "\r\n";
		}
		return $body . "--{$boundary}--\r\n";
	}

	/**
	 * Quita comillas y saltos de línea que romperían la cabecera de la parte.
	 *
	 * @param string $value Valor.
	 * @return string
	 */
	private static function clean( $value ) {
		return str_replace( array( '"', "\r", "\n" ), '', (string) $value );
	}
}
