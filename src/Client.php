<?php
/**
 * Cliente HTTP del servicio Chompix.
 *
 * Solo wp_remote_*() con verificación TLS (code-http-004). Nunca se instancia sin clave
 * (sec-consent-012): Plugin::boot() no registra nada que llame aquí si falta la clave.
 *
 * @package Chompix
 */

namespace Chompix;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Cliente del servicio.
 */
final class Client {

	/**
	 * Base del servicio, sin barra final.
	 *
	 * @var string
	 */
	private $endpoint;

	/**
	 * Clave de API.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Tiempo máximo de una conversión (el servicio corta a los 60 s con 504).
	 */
	const CONVERT_TIMEOUT = 45;

	/**
	 * Constructor.
	 *
	 * @param string $endpoint Base del servicio.
	 * @param string $api_key  Clave de API.
	 */
	public function __construct( $endpoint, $api_key ) {
		$this->endpoint = untrailingslashit( $endpoint );
		$this->api_key  = $api_key;
	}

	/**
	 * S6.5: pide una clave gratuita. La única llamada sin clave: la lanza el administrador con el
	 * botón «Get a free API key» y solo envía el correo y el idioma. La clave llega por correo.
	 *
	 * @param string $endpoint Base del servicio.
	 * @param string $email    Correo al que se envía la clave.
	 * @param string $locale   Idioma del correo (el del administrador).
	 * @return true|WP_Error
	 */
	public static function signup( $endpoint, $email, $locale ) {
		$response = wp_remote_post(
			untrailingslashit( $endpoint ) . '/v1/signup',
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type' => 'application/json',
					'User-Agent'   => self::user_agent(),
				),
				'body'    => wp_json_encode(
					array(
						'email'  => $email,
						'locale' => $locale,
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'chompix_http_error', __( 'Could not connect to the Chompix service.', 'chompix' ), $response->get_error_message() );
		}
		switch ( (int) wp_remote_retrieve_response_code( $response ) ) {
			case 202:
				return true;
			case 400:
				return new WP_Error( 'chompix_invalid_email', __( 'That email address does not look valid.', 'chompix' ) );
			case 429:
				return new WP_Error( 'chompix_rate_limited', __( 'Too many requests. Wait an hour and try again, or check your inbox: the key may already be there.', 'chompix' ) );
			case 502:
				return new WP_Error( 'chompix_mail_failed', __( 'We could not send the email. Try again in a few minutes.', 'chompix' ) );
			default:
				/* translators: %d: HTTP status code. */
				return new WP_Error( 'chompix_http_error', sprintf( __( 'The service responded with an error (%d).', 'chompix' ), (int) wp_remote_retrieve_response_code( $response ) ) );
		}
	}

	/**
	 * Comprueba la clave y devuelve la cuenta y su consumo (solo para mostrarlos: la cuota
	 * se aplica en el servidor, arch-quota-006).
	 *
	 * @return array{ok:bool,account:array<string,string>,quota:array<string,mixed>}|WP_Error
	 */
	public function ping() {
		$response = wp_remote_get(
			$this->endpoint . '/v1/ping',
			array(
				'timeout' => 10,
				'headers' => $this->auth_headers(),
			)
		);
		$error    = $this->error_from( $response );
		if ( $error ) {
			return $error;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['ok'] ) || ! isset( $data['account'], $data['quota'] ) ) {
			return new WP_Error( 'chompix_invalid_response', __( 'The service responded with an unexpected format.', 'chompix' ) );
		}
		return $data;
	}

	/**
	 * Convierte una imagen.
	 *
	 * @param string                                   $path  Ruta del fichero original.
	 * @param array<int,array<string,mixed>>           $sizes     Tamaños del sitio (ver SizePayload).
	 * @param array{json:string,logo:string|null}|null $watermark Marca de agua (E5) o null.
	 * @return array<string,mixed>|WP_Error Manifiesto del servicio.
	 */
	public function convert( $path, array $sizes, $watermark = null ) {
		$fields = array( 'sizes' => (string) wp_json_encode( $sizes ) );
		$files  = $this->watermark_parts( $watermark, $fields );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		$original = $this->file_part( 'file', $path );
		if ( is_wp_error( $original ) ) {
			return $original;
		}
		$files[]  = $original;
		$response = $this->post_multipart( '/v1/convert', $fields, $files, self::CONVERT_TIMEOUT );
		$error    = $this->error_from( $response );
		if ( $error ) {
			return $error;
		}

		$manifest = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $manifest ) || ! isset( $manifest['outputs'] ) || ! is_array( $manifest['outputs'] ) ) {
			return new WP_Error( 'chompix_invalid_response', __( 'The service responded with an unexpected format.', 'chompix' ) );
		}
		return $manifest;
	}

	/**
	 * Vista previa de la marca de agua sobre la foto de muestra del servicio (no cobra crédito).
	 *
	 * @param array{json:string,logo:string|null}|null $watermark Marca (WatermarkConfig::payload).
	 * @return string|WP_Error JPEG.
	 */
	public function preview( $watermark ) {
		if ( null === $watermark ) {
			return new WP_Error( 'chompix_no_watermark', __( 'Turn on the watermark and, if you use a logo, choose a PNG image.', 'chompix' ) );
		}
		$fields = array();
		$files  = $this->watermark_parts( $watermark, $fields );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		$response = $this->post_multipart( '/v1/preview', $fields, $files, 20 );
		$error    = $this->error_from( $response );
		return $error ? $error : wp_remote_retrieve_body( $response );
	}

	/**
	 * Campos y ficheros de la marca de agua (E5). Añade `watermark` a $fields.
	 *
	 * @param array{json:string,logo:string|null}|null $watermark Marca o null.
	 * @param array<string,string>                     $fields    Campos (por referencia).
	 * @return array<int,array{0:string,1:string,2:string,3:string}>|WP_Error
	 */
	private function watermark_parts( $watermark, array &$fields ) {
		if ( null === $watermark ) {
			return array();
		}
		$fields['watermark'] = $watermark['json'];
		if ( null === $watermark['logo'] ) {
			return array();
		}
		$logo = $this->file_part( 'watermark_image', $watermark['logo'] );
		return is_wp_error( $logo ) ? $logo : array( $logo );
	}

	/**
	 * Un fichero local como parte del multipart.
	 *
	 * @param string $field Campo.
	 * @param string $path  Ruta local (uploads).
	 * @return array{0:string,1:string,2:string,3:string}|WP_Error
	 */
	private function file_part( $field, $path ) {
		// Lectura de un fichero local de /uploads; no es una URL remota.
		$data = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $data ) {
			return new WP_Error( 'chompix_read_error', __( 'The original image could not be read.', 'chompix' ) );
		}
		$filetype = wp_check_filetype( $path );
		return array( $field, wp_basename( $path ), $filetype['type'] ? $filetype['type'] : 'application/octet-stream', $data );
	}

	/**
	 * POST multipart al servicio.
	 *
	 * @param string                                                $route   Ruta.
	 * @param array<string,string>                                  $fields  Campos.
	 * @param array<int,array{0:string,1:string,2:string,3:string}> $files   Ficheros.
	 * @param int                                                   $timeout Segundos.
	 * @return array<string,mixed>|WP_Error
	 */
	private function post_multipart( $route, array $fields, array $files, $timeout ) {
		$boundary = Multipart::boundary();
		return wp_remote_post(
			$this->endpoint . $route,
			array(
				'timeout' => $timeout,
				'headers' => array_merge(
					$this->auth_headers(),
					array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary )
				),
				'body'    => Multipart::build_files( $boundary, $fields, $files ),
			)
		);
	}

	/**
	 * Descarga una salida del manifiesto. Solo desde el propio servicio: una URL de otro
	 * origen en el manifiesto se rechaza (evita que el sitio descargue de terceros).
	 *
	 * @param string $url URL de un solo uso.
	 * @return string|WP_Error Binario.
	 */
	public function download( $url ) {
		if ( ! $this->own_url( $url, '/v1/files/' ) ) {
			return new WP_Error( 'chompix_invalid_response', __( 'The service returned an invalid download URL.', 'chompix' ) );
		}
		$response = wp_remote_get( $url, array( 'timeout' => 30 ) );
		$error    = $this->error_from( $response );
		return $error ? $error : wp_remote_retrieve_body( $response );
	}

	/**
	 * ¿La URL es del propio servicio? Vale el endpoint configurado y el de por defecto: el servicio
	 * firma las descargas con su dirección pública, que puede no ser el alias guardado en Ajustes.
	 *
	 * @param string $url   URL devuelta por el servicio.
	 * @param string $route Prefijo de la ruta, con barras.
	 * @return bool
	 */
	private function own_url( $url, $route ) {
		foreach ( array_unique( array( $this->endpoint, untrailingslashit( CHOMPIX_DEFAULT_ENDPOINT ) ) ) as $base ) {
			if ( 0 === strpos( $url, $base . $route ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Descarga el paquete de salidas (ADR-004) directo a un fichero, sin cargarlo en memoria.
	 *
	 * @param string $url  URL del paquete, del propio servicio.
	 * @param string $path Fichero de destino.
	 * @return true|WP_Error
	 */
	public function download_to_file( $url, $path ) {
		if ( ! $this->own_url( $url, '/v1/bundles/' ) ) {
			return new WP_Error( 'chompix_invalid_response', __( 'The service returned an invalid download URL.', 'chompix' ) );
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout'  => 60,
				'stream'   => true,
				'filename' => $path,
			)
		);
		$error    = $this->error_from( $response );
		return $error ? $error : true;
	}

	/**
	 * Cabeceras de autenticación.
	 *
	 * @return array<string,string>
	 */
	private function auth_headers() {
		return array(
			'Authorization' => 'Bearer ' . $this->api_key,
			'User-Agent'    => self::user_agent(),
		);
	}

	/**
	 * User-Agent propio: Cloudflare responde 403 (1010) a los clientes sin uno reconocible.
	 *
	 * @return string
	 */
	private static function user_agent() {
		return 'Chompix/' . CHOMPIX_VERSION . '; ' . home_url();
	}

	/**
	 * E4: registra (o reactiva) la conversión masiva del sitio. El servidor avisará a $callback.
	 *
	 * @param string $callback URL del endpoint de avisos del sitio.
	 * @param string $secret   Secreto con el que el servidor firma los avisos.
	 * @return array<string,mixed>|WP_Error
	 */
	public function bulk_start( $callback, $secret ) {
		return $this->json(
			'POST',
			'/v1/bulk',
			array(
				'callback' => $callback,
				'secret'   => $secret,
			)
		);
	}

	/**
	 * E4: para la conversión masiva del sitio.
	 *
	 * @param string $callback URL del endpoint de avisos del sitio.
	 * @return array<string,mixed>|WP_Error
	 */
	public function bulk_cancel( $callback ) {
		return $this->json( 'POST', '/v1/bulk/cancel', array( 'callback' => $callback ) );
	}

	/**
	 * E4: lotes de la cuenta según el servidor.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public function bulk_status() {
		return $this->json( 'GET', '/v1/bulk', null );
	}

	/**
	 * Petición JSON a la API. Acepta 200 y 202; los 4xx de la API llevan su código en «error».
	 *
	 * @param string                   $method GET o POST.
	 * @param string                   $route  Ruta.
	 * @param array<string,mixed>|null $body   Cuerpo.
	 * @return array<string,mixed>|WP_Error
	 */
	private function json( $method, $route, $body ) {
		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => $this->auth_headers() + array( 'Content-Type' => 'application/json' ),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$response = wp_remote_request( $this->endpoint . $route, $args );
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$data     = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		if ( in_array( $code, array( 200, 202 ), true ) && is_array( $data ) ) {
			return $data;
		}
		if ( in_array( $code, array( 422, 429 ), true ) && is_array( $data ) && isset( $data['error'] ) ) {
			/* translators: %s: error code from the service. */
			return new WP_Error( 'chompix_bulk_' . sanitize_key( (string) $data['error'] ), sprintf( __( 'The service rejected the request (%s).', 'chompix' ), (string) $data['error'] ) );
		}
		$error = $this->error_from( $response );
		return $error ? $error : new WP_Error( 'chompix_invalid_response', __( 'The service responded with an unexpected format.', 'chompix' ) );
	}

	/**
	 * Traduce una respuesta de error a un WP_Error con código estable.
	 *
	 * @param array<string,mixed>|WP_Error $response Respuesta de wp_remote_*().
	 * @return WP_Error|null Null si la respuesta es un 200.
	 */
	private function error_from( $response ) {
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'chompix_http_error', __( 'Could not connect to the Chompix service.', 'chompix' ), $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return null;
		}
		switch ( $code ) {
			case 402:
				$body  = json_decode( wp_remote_retrieve_body( $response ), true );
				$reset = is_array( $body ) && isset( $body['reset_at'] ) ? strtotime( (string) $body['reset_at'] ) : false;
				return new WP_Error(
					'chompix_quota_exceeded',
					$reset
						/* translators: %s: renewal date. */
						? sprintf( __( 'You have reached your plan\'s photo limit for this period. It renews on %s.', 'chompix' ), wp_date( (string) get_option( 'date_format' ), $reset ) )
						: __( 'You have reached your plan\'s photo limit for this period.', 'chompix' )
				);
			case 401:
				return new WP_Error( 'chompix_unauthorized', __( 'The API key is not valid.', 'chompix' ) );
			case 503:
				return new WP_Error( 'chompix_busy', __( 'The service is busy. Try again later.', 'chompix' ), (int) wp_remote_retrieve_header( $response, 'retry-after' ) );
			case 504:
				return new WP_Error( 'chompix_timeout', __( 'The conversion took too long. Try again later.', 'chompix' ) );
			case 415:
				return new WP_Error( 'chompix_unsupported', __( 'This image format is not converted (only JPEG, PNG and WebP).', 'chompix' ) );
			case 413:
			case 422:
				return new WP_Error( 'chompix_too_large', __( 'The image exceeds the maximum size the service accepts.', 'chompix' ) );
			default:
				/* translators: %d: HTTP status code. */
				return new WP_Error( 'chompix_http_error', sprintf( __( 'The service responded with an error (%d).', 'chompix' ), $code ) );
		}
	}
}
