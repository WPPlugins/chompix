<?php
/**
 * <picture> de página completa (S3.7).
 *
 * Clase pura. Recibe el HTML de la página y un resolutor que, con todas las URLs de imagen a la
 * vez, dice qué variantes tiene cada una. Envuelve cada <img> que no esté ya en un <picture>
 * ni dentro de <script>, <style>, <textarea>, <noscript> o un comentario.
 *
 * @package Chompix
 */

namespace Chompix;

defined( 'ABSPATH' ) || exit;

/**
 * Filtro del HTML completo.
 */
final class PageFilter {

	/**
	 * Zonas que no se tocan.
	 */
	const PROTECTED = '~(<!--.*?-->|<(script|style|textarea|noscript|picture|template)\b.*?</\2\s*>)~is';

	/**
	 * Una <img> completa; los atributos entre comillas pueden contener «>».
	 */
	const IMG = '~<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~i';

	/**
	 * Envuelve las <img> de la página.
	 *
	 * @param string   $html     Página.
	 * @param callable $resolver Recibe todas las URLs (array<int,string>) y devuelve las variantes por URL.
	 * @return string
	 */
	public static function apply( $html, callable $resolver ) {
		// Trozos alternos: libre, protegido, libre, protegido… (los pares se pueden tocar).
		$parts     = array();
		$from      = 0;
		$protected = preg_match_all( self::PROTECTED, $html, $zones, PREG_OFFSET_CAPTURE );
		if ( false === $protected ) {
			return $html; // PCRE falló (p. ej. límite de backtracking): sin zonas fiables no se toca nada.
		}
		if ( $protected ) {
			foreach ( $zones[0] as $zone ) {
				$parts[] = substr( $html, $from, $zone[1] - $from );
				$parts[] = $zone[0];
				$from    = $zone[1] + strlen( $zone[0] );
			}
		}
		$parts[] = substr( $html, $from );

		$free = array();
		$urls = array();
		for ( $i = 0, $n = count( $parts ); $i < $n; $i += 2 ) {
			$free[] = $i;
			if ( preg_match_all( self::IMG, $parts[ $i ], $matches ) ) {
				foreach ( $matches[0] as $img ) {
					$urls = array_merge( $urls, self::urls( $img ) );
				}
			}
		}
		$urls = array_values( array_unique( $urls ) );
		if ( ! $urls ) {
			return $html;
		}
		$found = $resolver( $urls );
		if ( ! $found ) {
			return $html;
		}
		foreach ( $free as $i ) {
			$replaced = preg_replace_callback(
				self::IMG,
				static function ( $m ) use ( $found ) {
					// Fuera de un <picture>, la marca es de una <img> a la que otro filtro le quitó el
					// <picture> (Elementor pasa su widget de imagen por kses): se quita y se envuelve de nuevo.
					$img = str_replace( ' ' . Picture::MARK, '', $m[0] );
					foreach ( self::urls( $img ) as $url ) {
						if ( isset( $found[ $url ] ) ) {
							return Picture::wrap( $img, $found[ $url ] );
						}
					}
					return $m[0];
				},
				$parts[ $i ]
			);
			if ( null !== $replaced ) { // Si PCRE falla, el trozo se queda como estaba en vez de vaciarse.
				$parts[ $i ] = $replaced;
			}
		}
		return implode( '', $parts );
	}

	/**
	 * URLs de src y srcset de una <img>, decodificadas.
	 *
	 * @param string $img Etiqueta.
	 * @return array<int,string>
	 */
	private static function urls( $img ) {
		$urls = array();
		if ( preg_match_all( '/\s(src|srcset)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $img, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$value = html_entity_decode( isset( $match[3] ) && '' !== $match[3] ? $match[3] : $match[2], ENT_QUOTES, 'UTF-8' );
				if ( 'src' === strtolower( $match[1] ) ) {
					$urls[] = trim( $value );
					continue;
				}
				foreach ( preg_split( '/,\s+/', trim( $value ) ) as $item ) {
					$urls[] = preg_split( '/\s+/', trim( $item ), 2 )[0];
				}
			}
		}
		return array_values( array_filter( $urls ) );
	}
}
