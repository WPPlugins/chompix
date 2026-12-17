<?php
/**
 * <img> → <picture> con fuentes AVIF y WebP (S3.3, D6).
 *
 * Clase pura: recibe el HTML de una <img> y los ficheros que tienen variante, y devuelve
 * el HTML final. La URL de cada variante es la URL original más «.avif» o «.webp», así que
 * conserva dominio, CDN y parámetros.
 *
 * @package Chompix
 */

namespace Chompix;

defined( 'ABSPATH' ) || exit;

/**
 * Construcción del <picture>.
 */
final class Picture {

	/**
	 * Orden de las fuentes: el navegador usa la primera que admite.
	 */
	const FORMATS = array( 'avif', 'webp' );

	/**
	 * Marca de una <img> ya envuelta.
	 */
	const MARK = 'data-chompix="1"';

	/**
	 * Envuelve una <img> en <picture>. Si no hay nada que ofrecer, la devuelve sin tocar.
	 *
	 * @param string                          $img       HTML de una sola <img>.
	 * @param array<string,array<int,string>> $available Por formato, nombres de fichero con variante.
	 * @return string
	 */
	public static function wrap( $img, array $available ) {
		if ( 0 !== stripos( ltrim( $img ), '<img' ) ) {
			return $img; // Ya envuelta u otra etiqueta.
		}
		// Los temas de bloques pasan wp_content_img_tag dos veces y la segunda solo llega la <img>,
		// sin el <picture>: la marca evita un <picture> dentro de otro.
		if ( false !== strpos( $img, self::MARK ) ) {
			return $img;
		}
		$attrs = self::attributes( $img );
		if ( ! isset( $attrs['src'] ) ) {
			return $img;
		}
		$candidates = isset( $attrs['srcset'] ) && '' !== trim( $attrs['srcset'] )
			? self::parse_srcset( $attrs['srcset'] )
			: array( array( $attrs['src'], '' ) );

		$sources = '';
		foreach ( self::FORMATS as $format ) {
			$names = isset( $available[ $format ] ) ? array_flip( $available[ $format ] ) : array();
			$set   = array();
			foreach ( $candidates as $candidate ) {
				list( $url, $descriptor ) = $candidate;
				if ( isset( $names[ self::filename( $url ) ] ) ) {
					$set[] = trim( self::variant( $url, $format ) . ' ' . $descriptor );
				}
			}
			if ( ! $set ) {
				continue;
			}
			$sources .= '<source type="image/' . $format . '" srcset="' . self::esc( implode( ', ', $set ) ) . '"'
				. ( isset( $attrs['sizes'] ) ? ' sizes="' . self::esc( $attrs['sizes'] ) . '"' : '' )
				. ' />';
		}

		$img = self::with_fallback( $img, $attrs, isset( $available['fallback'] ) ? $available['fallback'] : array() );
		if ( '' === $sources ) {
			return $img;
		}
		$marked = preg_replace( '/^(\s*<img)\b/i', '$1 ' . self::MARK, $img, 1 );
		return '<picture class="chompix-picture">' . $sources . $marked . '</picture>';
	}

	/**
	 * Atributos src, srcset y sizes de la etiqueta, ya decodificados.
	 *
	 * @param string $img HTML.
	 * @return array<string,string>
	 */
	private static function attributes( $img ) {
		$tag_end = self::tag_end( $img );
		$tag     = false === $tag_end ? $img : substr( $img, 0, $tag_end );
		$attrs   = array();
		if ( preg_match_all( '/\s(src|srcset|sizes)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$value                            = isset( $match[3] ) && '' !== $match[3] ? $match[3] : $match[2];
				$attrs[ strtolower( $match[1] ) ] = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
			}
		}
		return $attrs;
	}

	/**
	 * Posición del «>» que cierra la etiqueta, sin contar los que van dentro de un atributo entre comillas.
	 *
	 * @param string $img HTML.
	 * @return int|false
	 */
	private static function tag_end( $img ) {
		return preg_match( '/^\s*<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*/i', $img, $m ) && isset( $img[ strlen( $m[0] ) ] )
			? strlen( $m[0] )
			: false;
	}

	/**
	 * Candidatos de un srcset: [url, descriptor].
	 *
	 * @param string $srcset Valor del atributo.
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function parse_srcset( $srcset ) {
		$candidates = array();
		foreach ( preg_split( '/,\s+/', trim( $srcset ) ) as $item ) {
			$parts        = preg_split( '/\s+/', trim( $item ), 2 );
			$candidates[] = array( $parts[0], isset( $parts[1] ) ? $parts[1] : '' );
		}
		return $candidates;
	}

	/**
	 * Nombre del fichero de una URL, sin consulta y decodificado.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function filename( $url ) {
		$path  = explode( '?', $url, 2 )[0];
		$slash = strrpos( $path, '/' );
		return rawurldecode( false === $slash ? $path : substr( $path, $slash + 1 ) );
	}

	/**
	 * S5.4: el src y el srcset de la <img> apuntan al respaldo con marca («foto.jpg.wm.jpg») de los
	 * ficheros que lo tienen. El resto de candidatos y atributos quedan igual.
	 *
	 * @param string               $img       HTML de la <img>.
	 * @param array<string,string> $attrs     Atributos ya leídos.
	 * @param array<int,string>    $fallbacks Nombres de fichero con respaldo.
	 * @return string
	 */
	private static function with_fallback( $img, array $attrs, array $fallbacks ) {
		if ( ! $fallbacks ) {
			return $img;
		}
		$names  = array_flip( $fallbacks );
		$swap   = static function ( $url ) use ( $names ) {
			$name = self::filename( $url );
			return isset( $names[ $name ] ) ? self::variant( $url, 'wm.' . pathinfo( $name, PATHINFO_EXTENSION ) ) : $url;
		};
		$values = array( 'src' => $swap( $attrs['src'] ) );
		if ( isset( $attrs['srcset'] ) && '' !== trim( $attrs['srcset'] ) ) {
			$set = array();
			foreach ( self::parse_srcset( $attrs['srcset'] ) as $candidate ) {
				$set[] = trim( $swap( $candidate[0] ) . ' ' . $candidate[1] );
			}
			$values['srcset'] = implode( ', ', $set );
		}
		$tag_end = self::tag_end( $img );
		$tag     = false === $tag_end ? $img : substr( $img, 0, $tag_end );
		$tag     = preg_replace_callback(
			'/(\s)(src|srcset)(\s*=\s*)(?:"[^"]*"|\'[^\']*\')/i',
			static function ( $m ) use ( $values ) {
				$key = strtolower( $m[2] );
				return isset( $values[ $key ] ) ? $m[1] . $m[2] . $m[3] . '"' . self::esc( $values[ $key ] ) . '"' : $m[0];
			},
			$tag
		);
		return false === $tag_end ? $tag : $tag . substr( $img, $tag_end );
	}

	/**
	 * URL de la variante: la original más «.formato», antes de la consulta.
	 *
	 * @param string $url    URL original.
	 * @param string $format Formato.
	 * @return string
	 */
	private static function variant( $url, $format ) {
		$parts = explode( '?', $url, 2 );
		return $parts[0] . '.' . $format . ( isset( $parts[1] ) ? '?' . $parts[1] : '' );
	}

	/**
	 * Escapado de atributo (equivale a esc_attr, disponible también fuera de WordPress).
	 *
	 * @param string $value Valor.
	 * @return string
	 */
	private static function esc( $value ) {
		return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
	}
}
