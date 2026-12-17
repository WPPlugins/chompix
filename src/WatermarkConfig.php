<?php
/**
 * Configuración de la marca de agua (E5): valores por defecto, saneado, exclusiones y lo
 * que se envía al servicio. Clase pura, probada con PHPUnit.
 *
 * @package Chompix
 */

namespace Chompix;

defined( 'ABSPATH' ) || exit;

/**
 * Configuración de la marca de agua.
 */
final class WatermarkConfig {

	const ANCHORS = array( 'top-left', 'top', 'top-right', 'left', 'center', 'right', 'bottom-left', 'bottom', 'bottom-right' );
	const FONTS   = array( 'sans', 'serif', 'mono' );
	const MIMES   = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * Valores por defecto. Desactivada; el texto por defecto es el dominio del sitio.
	 *
	 * @param string $host Dominio del sitio.
	 * @return array<string,mixed>
	 */
	public static function defaults( $host ) {
		return array(
			'enabled'       => false,
			'type'          => 'text',
			'text'          => (string) $host,
			'logo_id'       => 0,
			'font'          => 'sans',
			'color'         => '#FFFFFF',
			'shadow'        => true,
			'anchor'        => 'bottom-right',
			'opacity'       => 0.6,
			'scale'         => 0.2,
			'margin'        => 0.02,
			'min_width'     => 400,
			'exclude_dirs'  => array(),
			'exclude_mimes' => array(),
		);
	}

	/**
	 * Sanea lo que llega del formulario. Lo inválido vuelve al valor por defecto o se acota.
	 *
	 * @param mixed  $input Valores enviados.
	 * @param string $host  Dominio del sitio.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input, $host ) {
		$d     = self::defaults( $host );
		$input = is_array( $input ) ? $input : array();
		$get   = static function ( $key ) use ( $input, $d ) {
			return array_key_exists( $key, $input ) ? $input[ $key ] : $d[ $key ];
		};

		$text = trim( self::strip_tags( (string) $get( 'text' ) ) );
		$dirs = array();
		foreach ( preg_split( '/\R/', is_array( $get( 'exclude_dirs' ) ) ? implode( "\n", $get( 'exclude_dirs' ) ) : (string) $get( 'exclude_dirs' ) ) as $dir ) {
			$dir = trim( str_replace( '\\', '/', $dir ), " /\t" );
			if ( '' !== $dir && false === strpos( $dir, '..' ) ) {
				$dirs[] = $dir;
			}
		}
		$color = (string) $get( 'color' );

		return array(
			'enabled'       => ! empty( $input['enabled'] ),
			'type'          => in_array( $get( 'type' ), array( 'text', 'image' ), true ) ? $get( 'type' ) : $d['type'],
			'text'          => '' === $text ? $d['text'] : substr( $text, 0, 100 ),
			'logo_id'       => max( 0, (int) $get( 'logo_id' ) ),
			'font'          => in_array( $get( 'font' ), self::FONTS, true ) ? $get( 'font' ) : $d['font'],
			'color'         => preg_match( '/^#[0-9A-Fa-f]{6}$/', $color ) ? strtoupper( $color ) : $d['color'],
			'shadow'        => array_key_exists( 'shadow', $input ) ? ! empty( $input['shadow'] ) : $d['shadow'],
			'anchor'        => in_array( $get( 'anchor' ), self::ANCHORS, true ) ? $get( 'anchor' ) : $d['anchor'],
			'opacity'       => self::clamp( $get( 'opacity' ), 0.05, 1.0 ),
			'scale'         => self::clamp( $get( 'scale' ), 0.05, 0.5 ),
			'margin'        => self::clamp( $get( 'margin' ), 0.0, 0.2 ),
			'min_width'     => (int) self::clamp( $get( 'min_width' ), 0, 10000 ),
			'exclude_dirs'  => array_values( array_unique( $dirs ) ),
			'exclude_mimes' => array_values( array_intersect( self::MIMES, (array) $get( 'exclude_mimes' ) ) ),
		);
	}

	/**
	 * Lo que se envía al servicio, o null si la marca está desactivada o le falta el logo.
	 *
	 * @param array<string,mixed> $config    Configuración saneada.
	 * @param string|null         $logo_path Ruta del PNG del logo (modo imagen).
	 * @return array{json:string,logo:string|null}|null
	 */
	public static function payload( array $config, $logo_path ) {
		if ( empty( $config['enabled'] ) || ( 'image' === $config['type'] && ! $logo_path ) ) {
			return null;
		}
		$spec = array( 'type' => $config['type'] );
		if ( 'text' === $config['type'] ) {
			$spec['text'] = $config['text'];
		}
		foreach ( array( 'font', 'color', 'shadow', 'anchor', 'opacity', 'scale', 'margin', 'min_width' ) as $key ) {
			$spec[ $key ] = $config[ $key ];
		}
		return array(
			'json' => (string) json_encode( $spec ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- clase pura, también fuera de WordPress.
			'logo' => 'image' === $config['type'] ? $logo_path : null,
		);
	}

	/**
	 * ¿Queda esta imagen fuera de la marca? Por carpeta (relativa a uploads) o por tipo.
	 *
	 * @param array<string,mixed> $config   Configuración.
	 * @param string              $relative Ruta del original relativa a uploads.
	 * @param string              $mime     Tipo MIME.
	 * @return bool
	 */
	public static function excluded( array $config, $relative, $mime ) {
		if ( in_array( $mime, (array) $config['exclude_mimes'], true ) ) {
			return true;
		}
		foreach ( (array) $config['exclude_dirs'] as $dir ) {
			if ( 0 === strpos( $relative, rtrim( $dir, '/' ) . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Quita etiquetas HTML: wp_strip_all_tags() en WordPress, strip_tags() en los tests unitarios.
	 *
	 * @param string $text Texto.
	 * @return string
	 */
	private static function strip_tags( $text ) {
		return function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
	}

	/**
	 * Número acotado.
	 *
	 * @param mixed $value Valor.
	 * @param float $min   Mínimo.
	 * @param float $max   Máximo.
	 * @return float
	 */
	private static function clamp( $value, $min, $max ) {
		return (float) max( $min, min( $max, is_numeric( $value ) ? (float) $value : $min ) );
	}
}
