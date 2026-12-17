<?php
/**
 * Entrega por reescritura en el servidor (S3.6).
 *
 * La misma URL de la imagen devuelve el AVIF o el WebP que creó Chompix cuando el navegador
 * lo acepta. Cubre lo que <picture> no alcanza: fondos CSS y widgets de constructores que no
 * pasan por los filtros de WordPress. Las reglas solo se quedan si una prueba contra el propio
 * sitio demuestra que funcionan; si no, se borran y sigue el <picture> de siempre.
 *
 * @package Chompix
 */

namespace Chompix;

defined( 'ABSPATH' ) || exit;

/**
 * Reglas, prueba y estado de la reescritura.
 */
final class Rewrite {

	const MARKER = 'Chompix';
	const STATUS = 'chompix_rewrite';
	const PROBE  = 'chompix-probe';

	/**
	 * Extensiones de los originales que se reescriben.
	 */
	const SOURCE = 'jpe?g|jpe|png';

	/**
	 * Líneas del bloque de uploads/.htaccess (Apache y LiteSpeed).
	 *
	 * @param string $base Ruta URL de la carpeta de subidas, sin barra final («/wp-content/uploads»).
	 * @return array<int,string>
	 */
	public static function rules( $base ) {
		$base = self::url_path( $base );
		$src  = self::SOURCE;
		return array(
			'# Same URL, AVIF or WebP when the browser accepts it and Chompix created the file.',
			'<IfModule mod_mime.c>',
			'AddType image/avif .avif',
			'AddType image/webp .webp',
			'</IfModule>',
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteCond %{HTTP_ACCEPT} image/avif',
			'RewriteCond %{REQUEST_FILENAME}.avif -f',
			"RewriteRule ^(.+\\.(?:{$src}|webp))$ {$base}/\$1.avif [NC,T=image/avif,E=CHOMPIX:1,L]",
			'RewriteCond %{HTTP_ACCEPT} image/webp',
			'RewriteCond %{REQUEST_FILENAME}.webp -f',
			"RewriteRule ^(.+\\.(?:{$src}))$ {$base}/\$1.webp [NC,T=image/webp,E=CHOMPIX:1,L]",
			'RewriteCond %{REQUEST_FILENAME}.wm.$2 -f',
			"RewriteRule ^(.+)\\.({$src}|webp)$ {$base}/\$1.\$2.wm.\$2 [NC,E=CHOMPIX:1,L]",
			'</IfModule>',
			'<IfModule mod_headers.c>',
			'<FilesMatch "(?i)\.(jpe?g|jpe|png|webp|avif)$">',
			'Header merge Vary Accept',
			'Header merge Cache-Control private',
			'</FilesMatch>',
			'</IfModule>',
		);
	}

	/**
	 * Fragmento para nginx, que no lee .htaccess. Lo pega quien administra el servidor.
	 *
	 * @param string $base Ruta URL de la carpeta de subidas.
	 * @return string
	 */
	public static function nginx( $base ) {
		$base = self::url_path( $base );
		$src  = self::SOURCE;
		return "location ~* ^{$base}/.+\\.(?<chompix_ext>{$src}|webp)$ {\n"
			. "    add_header Vary Accept;\n"
			. "    add_header Cache-Control private;\n"
			. "    set \$chompix_avif \".chompix-none\";\n"
			. "    set \$chompix_webp \".chompix-none\";\n"
			. "    if (\$http_accept ~* \"image/avif\") { set \$chompix_avif \".avif\"; }\n"
			. "    if (\$http_accept ~* \"image/webp\") { set \$chompix_webp \".webp\"; }\n"
			. "    try_files \$uri\$chompix_avif \$uri\$chompix_webp \$uri.wm.\$chompix_ext \$uri =404;\n"
			. "}\n";
	}

	/**
	 * Quita el bloque de Chompix de un .htaccess y deja el resto igual.
	 *
	 * @param string $content Contenido.
	 * @return string
	 */
	public static function strip( $content ) {
		$marker = preg_quote( self::MARKER, '/' );
		// insert_with_markers() deja líneas en blanco alrededor del bloque: también se van.
		if ( ! preg_match( "/^(.*?)\\n*# BEGIN {$marker}\\n.*?# END {$marker}\\n*(.*)$/s", $content, $m ) ) {
			return $content;
		}
		$before = rtrim( $m[1], "\n" );
		if ( '' === $before ) {
			return $m[2];
		}
		return $before . "\n" . ( '' === $m[2] ? '' : "\n" . $m[2] );
	}

	/**
	 * Decide a partir de las tres peticiones de prueba.
	 *
	 * @param array<string,array<string,mixed>> $probes avif|webp|plain => {code, bytes, headers} o {error}.
	 * @param array<string,int>                 $sizes  Bytes de los ficheros de prueba: avif, webp, jpeg.
	 * @return array{status:string,detail:string}
	 */
	public static function verdict( array $probes, array $sizes ) {
		$expected = array(
			'avif'  => array( $sizes['avif'], 'AVIF' ),
			'webp'  => array( $sizes['webp'], 'WebP' ),
			'plain' => array( $sizes['jpeg'], 'JPEG' ),
		);
		foreach ( $expected as $probe => $want ) {
			$response = isset( $probes[ $probe ] ) ? $probes[ $probe ] : array( 'error' => 'no response' );
			if ( isset( $response['error'] ) ) {
				/* translators: %s: error message. */
				return self::result( 'failed', sprintf( __( 'Your site did not answer the test request: %s', 'chompix' ), $response['error'] ) );
			}
			$headers = isset( $response['headers'] ) ? array_change_key_case( (array) $response['headers'] ) : array();
			if ( isset( $headers['cf-ray'] ) || ( isset( $headers['server'] ) && false !== stripos( (string) $headers['server'], 'cloudflare' ) ) ) {
				return self::result( 'cdn', __( 'Your site is behind Cloudflare, which would cache one format for everyone. Images keep being delivered with <picture>, which is safe with any CDN.', 'chompix' ) );
			}
			if ( 200 !== (int) $response['code'] || $want[0] !== (int) $response['bytes'] ) {
				/* translators: %s: image format (AVIF, WebP or JPEG). */
				return self::result( 'failed', sprintf( __( 'The server did not return the %s test image. It probably does not read .htaccess files (nginx) or rewriting is disabled.', 'chompix' ), $want[1] ) );
			}
			if ( 'plain' !== $probe && ! preg_match( '/(^|,)\s*accept\s*(,|$)/i', isset( $headers['vary'] ) ? (string) $headers['vary'] : '' ) ) {
				return self::result( 'failed', __( 'The server does not send the Vary: Accept header, so a cache could serve the wrong format.', 'chompix' ) );
			}
		}
		return self::result( 'active', __( 'Every image on your site, including CSS backgrounds, is delivered as AVIF or WebP from the same URL.', 'chompix' ) );
	}

	/**
	 * Escribe las reglas, las prueba contra el propio sitio y las deja solo si funcionan.
	 *
	 * @return array{status:string,detail:string}
	 */
	public static function refresh() {
		$facts = SiteFacts::collect();
		if ( 'off' === Settings::get()['rewrite'] ) {
			$result = self::result( 'off', __( 'Turned off in the settings. Images are delivered with <picture>.', 'chompix' ) );
		} elseif ( Audit::blocks_rewrite( $facts ) || (int) $facts['foreign_files'] > 0 ) {
			$result = self::result( 'blocked', __( 'Another image plugin has rules or files of its own. Chompix does not add server rules so it never serves files it did not create; images are delivered with <picture>.', 'chompix' ) );
		} else {
			$result = self::install_and_probe();
		}
		if ( 'active' !== $result['status'] ) {
			self::remove();
		}
		update_option(
			self::STATUS,
			$result + array(
				'checked' => time(),
				'version' => CHOMPIX_VERSION,
			),
			false
		);
		return $result;
	}

	/**
	 * Estado guardado de la última comprobación.
	 *
	 * @return array{status:string,detail:string,checked:int,version:string}|null
	 */
	public static function status() {
		$status = get_option( self::STATUS, null );
		return is_array( $status ) && isset( $status['status'] ) ? $status : null;
	}

	/**
	 * Tras actualizar el plugin, las reglas activas se reescriben con la versión nueva.
	 */
	public static function maybe_upgrade() {
		$status = self::status();
		if ( null !== $status && 'active' === $status['status'] && CHOMPIX_VERSION !== $status['version'] ) {
			self::refresh();
		}
	}

	/**
	 * Quita el bloque de Chompix del .htaccess de uploads (desactivar, desinstalar, prueba fallida).
	 */
	public static function remove() {
		$file = self::htaccess_file();
		if ( ! is_file( $file ) || ! wp_is_writable( $file ) ) {
			return;
		}
		$content = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === strpos( $content, '# BEGIN ' . self::MARKER ) ) {
			return;
		}
		$stripped = self::strip( $content );
		if ( '' === trim( $stripped ) ) {
			wp_delete_file( $file );
			return;
		}
		file_put_contents( $file, $stripped ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Borra los ficheros de prueba (desinstalar).
	 */
	public static function remove_probe() {
		$dir = trailingslashit( wp_get_upload_dir()['basedir'] ) . self::PROBE;
		foreach ( (array) glob( $dir . '/probe.jpg*' ) as $file ) {
			wp_delete_file( $file );
		}
		if ( is_dir( $dir ) ) {
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	/**
	 * Escribe el bloque y lanza las tres peticiones de prueba.
	 *
	 * @return array{status:string,detail:string}
	 */
	private static function install_and_probe() {
		$uploads = wp_get_upload_dir();
		$sizes   = self::copy_probe( $uploads['basedir'] );
		if ( null === $sizes ) {
			return self::result( 'failed', __( 'Chompix could not copy its test image to the uploads folder.', 'chompix' ) );
		}
		$file = self::htaccess_file();
		if ( is_file( $file ) ? ! wp_is_writable( $file ) : ! wp_is_writable( dirname( $file ) ) ) {
			return self::result( 'failed', __( 'The .htaccess file of the uploads folder is not writable.', 'chompix' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		$base = (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
		if ( ! insert_with_markers( $file, self::MARKER, self::rules( $base ) ) ) {
			return self::result( 'failed', __( 'The .htaccess file of the uploads folder is not writable.', 'chompix' ) );
		}
		$url    = add_query_arg( 'chompix', (string) time(), trailingslashit( $uploads['baseurl'] ) . self::PROBE . '/probe.jpg' );
		$probes = array(
			'avif'  => self::fetch( $url, 'image/avif,image/webp,image/*,*/*;q=0.8' ),
			'webp'  => self::fetch( $url, 'image/webp,image/*,*/*;q=0.8' ),
			'plain' => self::fetch( $url, 'image/png,image/*;q=0.8,*/*;q=0.5' ),
		);
		return self::verdict( $probes, $sizes );
	}

	/**
	 * Copia las imágenes de prueba a uploads/chompix-probe y devuelve sus tamaños.
	 *
	 * @param string $basedir Carpeta de subidas.
	 * @return array<string,int>|null
	 */
	private static function copy_probe( $basedir ) {
		$dir = trailingslashit( $basedir ) . self::PROBE;
		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}
		$sizes = array();
		foreach ( array(
			'jpeg' => 'probe.jpg',
			'avif' => 'probe.jpg.avif',
			'webp' => 'probe.jpg.webp',
		) as $format => $name ) {
			$source = dirname( CHOMPIX_FILE ) . '/assets/probe/' . $name;
			if ( ! copy( $source, $dir . '/' . $name ) ) {
				return null;
			}
			$sizes[ $format ] = (int) filesize( $source );
		}
		return $sizes;
	}

	/**
	 * Petición de prueba al propio sitio.
	 *
	 * @param string $url    URL de la imagen de prueba.
	 * @param string $accept Cabecera Accept de un navegador.
	 * @return array<string,mixed>
	 */
	private static function fetch( $url, $accept ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'   => 10,
				'headers'   => array( 'Accept' => $accept ),
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro de WordPress.
			)
		);
		if ( is_wp_error( $response ) ) {
			return array( 'error' => $response->get_error_message() );
		}
		$headers = array();
		foreach ( array( 'content-type', 'vary', 'cf-ray', 'server' ) as $name ) {
			$value = wp_remote_retrieve_header( $response, $name );
			if ( '' !== $value && array() !== $value ) {
				$headers[ $name ] = is_array( $value ) ? implode( ', ', $value ) : $value;
			}
		}
		return array(
			'code'    => (int) wp_remote_retrieve_response_code( $response ),
			'bytes'   => strlen( wp_remote_retrieve_body( $response ) ),
			'headers' => $headers,
		);
	}

	/**
	 * Ruta del .htaccess de uploads.
	 *
	 * @return string
	 */
	private static function htaccess_file() {
		return trailingslashit( wp_get_upload_dir()['basedir'] ) . '.htaccess';
	}

	/**
	 * Ruta URL segura dentro de una directiva: sin barra final y con espacios y comillas codificados.
	 *
	 * @param string $base Ruta.
	 * @return string
	 */
	private static function url_path( $base ) {
		return str_replace( array( ' ', '"', "'" ), array( '%20', '%22', '%27' ), rtrim( $base, '/' ) );
	}

	/**
	 * Resultado.
	 *
	 * @param string $status Estado.
	 * @param string $detail Explicación.
	 * @return array{status:string,detail:string}
	 */
	private static function result( $status, $detail ) {
		return array(
			'status' => $status,
			'detail' => $detail,
		);
	}
}
