<?php
/**
 * Tamaños del sitio → campo `sizes` del servicio (D2 del diseño de E3).
 *
 * Clase pura: no toca WordPress, se prueba con PHPUnit.
 *
 * @package Chompix
 */

namespace Chompix;

defined( 'ABSPATH' ) || exit;

/**
 * Construcción del campo `sizes`.
 */
final class SizePayload {

	/**
	 * Solo los tamaños que WordPress generó para esta imagen, con la geometría registrada
	 * (el servicio la reproduce) y los bytes reales del derivado (regla de descarte).
	 *
	 * @param array<string,array{width:int,height:int,crop:mixed}> $registered wp_get_registered_image_subsizes().
	 * @param array<string,array<string,mixed>>                    $generated  $metadata['sizes'].
	 * @param array<string,int>                                    $bytes      Bytes de cada derivado en disco.
	 * @return array<int,array<string,mixed>>
	 */
	public static function build( array $registered, array $generated, array $bytes ) {
		$payload = array();
		foreach ( array_keys( $generated ) as $name ) {
			if ( ! isset( $registered[ $name ] ) ) {
				continue;
			}
			$size = array(
				'name'   => (string) $name,
				'width'  => (int) $registered[ $name ]['width'],
				'height' => (int) $registered[ $name ]['height'],
				'crop'   => self::crop( $registered[ $name ]['crop'] ),
			);
			if ( isset( $bytes[ $name ] ) && (int) $bytes[ $name ] > 0 ) {
				$size['bytes'] = (int) $bytes[ $name ];
			}
			$payload[] = $size;
		}
		return $payload;
	}

	/**
	 * Recorte con la misma lectura que image_resize_dimensions(): en un array, cada eje
	 * con un valor no válido se centra.
	 *
	 * @param mixed $crop Recorte registrado.
	 * @return bool|array{0:string,1:string}
	 */
	private static function crop( $crop ) {
		if ( ! is_array( $crop ) ) {
			return (bool) $crop;
		}
		$values = array_values( $crop );
		$x      = isset( $values[0] ) && in_array( $values[0], array( 'left', 'center', 'right' ), true ) ? $values[0] : 'center';
		$y      = isset( $values[1] ) && in_array( $values[1], array( 'top', 'center', 'bottom' ), true ) ? $values[1] : 'center';
		return ( 'center' === $x && 'center' === $y ) ? true : array( $x, $y );
	}
}
