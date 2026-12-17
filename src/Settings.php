<?php
/**
 * Ajustes del plugin: clave de API, servicio y modo de entrega.
 *
 * @package Chompix
 */

namespace Chompix;

defined( 'ABSPATH' ) || exit;

/**
 * Página «Ajustes → Chompix».
 */
final class Settings {

	const OPTION = 'chompix_settings';
	const PAGE   = 'chompix';
	const NOTICE = 'chompix_notice';

	/**
	 * Caché del resumen de cuota (evita una llamada al servicio en cada visita a Ajustes).
	 */
	const QUOTA_CACHE = 'chompix_quota';

	/**
	 * Ajustes con sus valores por defecto.
	 *
	 * @return array{api_key:string,endpoint:string,delivery:string,rewrite:string}
	 */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'api_key'  => '',
				'endpoint' => CHOMPIX_DEFAULT_ENDPOINT,
				'delivery' => 'picture',
				'rewrite'  => 'auto',
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/**
	 * Dominio del sitio: texto por defecto de la marca de agua.
	 *
	 * @return string
	 */
	public static function host() {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * Configuración de la marca de agua con sus valores por defecto (E5).
	 *
	 * @return array<string,mixed>
	 */
	public static function watermark() {
		$saved = self::get();
		return array_merge(
			WatermarkConfig::defaults( self::host() ),
			isset( $saved['watermark'] ) && is_array( $saved['watermark'] ) ? $saved['watermark'] : array()
		);
	}

	/**
	 * Lo que se envía al servicio para un adjunto, o null si no lleva marca: desactivada,
	 * excluido por carpeta o tipo, o es el propio logo.
	 *
	 * @param int                 $attachment_id ID del adjunto (0 = vista previa).
	 * @param array<string,mixed> $config        Configuración (por defecto, la guardada).
	 * @return array{json:string,logo:string|null}|null
	 */
	public static function watermark_payload( $attachment_id, $config = null ) {
		$config = null === $config ? self::watermark() : $config;
		if ( $attachment_id > 0 ) {
			$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
			if ( (int) $config['logo_id'] === $attachment_id
				|| WatermarkConfig::excluded( $config, $file, (string) get_post_mime_type( $attachment_id ) ) ) {
				return null;
			}
		}
		$logo = null;
		if ( 'image' === $config['type'] && $config['logo_id'] > 0 && 'image/png' === get_post_mime_type( $config['logo_id'] ) ) {
			$path = get_attached_file( $config['logo_id'] );
			$logo = $path && file_exists( $path ) ? $path : null;
		}
		return WatermarkConfig::payload( $config, $logo );
	}

	/**
	 * ¿Hay clave? Sin ella el plugin no hace ninguna llamada saliente (sec-consent-012).
	 *
	 * @return bool
	 */
	public static function has_key() {
		return '' !== self::get()['api_key'];
	}

	/**
	 * Cliente configurado, o null sin clave.
	 *
	 * @return Client|null
	 */
	public static function client() {
		$settings = self::get();
		return '' === $settings['api_key'] ? null : new Client( $settings['endpoint'], $settings['api_key'] );
	}

	/**
	 * Resumen del plan y del consumo para mostrarlo. Solo informativo: el plugin no decide nada
	 * según el plan (arch-quota-006).
	 *
	 * @return string
	 */
	public static function quota_summary() {
		// En caché van los datos, no el texto: cada usuario puede tener su idioma (S8.1).
		$ping = get_transient( self::QUOTA_CACHE );
		if ( ! is_array( $ping ) ) {
			$client = self::client();
			if ( null === $client ) {
				return '';
			}
			$ping = $client->ping();
			if ( is_wp_error( $ping ) ) {
				return $ping->get_error_message(); // No se guarda en caché: que el siguiente intento vuelva a preguntar.
			}
			set_transient( self::QUOTA_CACHE, $ping, 5 * MINUTE_IN_SECONDS );
		}
		$quota = $ping['quota'];
		$reset = wp_date( (string) get_option( 'date_format' ), (int) strtotime( (string) $quota['reset_at'] ) );
		$usage = null === $quota['limit']
			/* translators: %d: photos converted. */
			? sprintf( __( '%d photos converted this period, no limit', 'chompix' ), (int) $quota['used'] )
			/* translators: 1: photos converted, 2: limit, 3: renewal date. */
			: sprintf( __( '%1$d of %2$d photos this period · renews on %3$s', 'chompix' ), (int) $quota['used'], (int) $quota['limit'], $reset );
		/* translators: 1: plan name, 2: usage. */
		return sprintf( __( '%1$s plan · %2$s', 'chompix' ), self::plan_label( (string) $ping['account']['plan'], (string) $ping['account']['plan_name'] ), $usage );
	}

	/**
	 * Nombre del plan en el idioma del sitio. El servicio no sabe ese idioma, así que se traduce
	 * por id; un plan que el plugin aún no conoce sale con el nombre que manda el servicio.
	 *
	 * @param string $id       Id del plan.
	 * @param string $fallback Nombre que devuelve el servicio.
	 * @return string
	 */
	public static function plan_label( $id, $fallback ) {
		$labels = array(
			'free'         => __( 'Free', 'chompix' ),
			'starter'      => __( 'Starter', 'chompix' ),
			'growth'       => __( 'Growth', 'chompix' ),
			'pro'          => __( 'Pro', 'chompix' ),
			'starter_year' => __( 'Starter yearly', 'chompix' ),
			'growth_year'  => __( 'Growth yearly', 'chompix' ),
			'pro_year'     => __( 'Pro yearly', 'chompix' ),
			'internal'     => __( 'Internal', 'chompix' ),
		);
		return isset( $labels[ $id ] ) ? $labels[ $id ] : $fallback;
	}

	/**
	 * Registra la página y el guardado.
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_action( 'admin_post_chompix_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_chompix_signup', array( __CLASS__, 'handle_signup' ) );
		add_action( 'admin_post_chompix_bulk', array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_chompix_rewrite', array( __CLASS__, 'handle_rewrite' ) );
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'after_save' ) );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'after_save' ) );
		add_action( 'admin_init', array( Rewrite::class, 'maybe_upgrade' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CHOMPIX_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_chompix_preview', array( __CLASS__, 'ajax_preview' ) );
	}

	/**
	 * Scripts de la página de ajustes: selector de logo de la biblioteca y vista previa.
	 *
	 * @param string $hook Pantalla actual.
	 */
	public static function enqueue( $hook ) {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_script( 'chompix-admin', plugins_url( 'assets/admin.js', CHOMPIX_FILE ), array( 'jquery' ), CHOMPIX_VERSION, true );
		wp_localize_script(
			'chompix-admin',
			'chompixAdmin',
			array(
				'nonce'       => wp_create_nonce( 'chompix_preview' ),
				'chooseLogo'  => __( 'Choose the logo (PNG with transparency)', 'chompix' ),
				'useLogo'     => __( 'Use this logo', 'chompix' ),
				'previewing'  => __( 'Generating preview…', 'chompix' ),
				'previewFail' => __( 'The preview could not be generated.', 'chompix' ),
			)
		);
	}

	/**
	 * Vista previa por AJAX con los valores del formulario aún sin guardar.
	 */
	public static function ajax_preview() {
		check_ajax_referer( 'chompix_preview' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'chompix' ) ), 403 );
		}
		$client = self::client();
		if ( null === $client ) {
			wp_send_json_error( array( 'message' => __( 'Save your API key first.', 'chompix' ) ) );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- lo sanea WatermarkConfig::sanitize().
		$input             = isset( $_POST['watermark'] ) ? wp_unslash( $_POST['watermark'] ) : array();
		$config            = WatermarkConfig::sanitize( $input, self::host() );
		$config['enabled'] = true;
		$jpeg              = $client->preview( self::watermark_payload( 0, $config ) );
		if ( is_wp_error( $jpeg ) ) {
			wp_send_json_error( array( 'message' => $jpeg->get_error_message() ) );
		}
		// La imagen no se guarda: va como data URI y se descarta.
		wp_send_json_success( array( 'image' => 'data:image/jpeg;base64,' . base64_encode( $jpeg ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Enlace «Ajustes» en la lista de plugins.
	 *
	 * @param array<int|string,string> $links Enlaces.
	 * @return array<int|string,string>
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'chompix' ) . '</a>' );
		return $links;
	}

	/**
	 * Añade la página.
	 */
	public static function add_page() {
		add_options_page( 'Chompix', 'Chompix', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * Registra la opción con su saneado.
	 */
	public static function register_setting() {
		register_setting(
			self::PAGE,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Sanea lo que llega del formulario.
	 *
	 * @param mixed $input Valores enviados.
	 * @return array{api_key:string,endpoint:string,delivery:string,rewrite:string}
	 */
	public static function sanitize( $input ) {
		$current = self::get();
		$input   = is_array( $input ) ? $input : array();

		$endpoint = isset( $input['endpoint'] ) ? esc_url_raw( trim( (string) $input['endpoint'] ) ) : $current['endpoint'];
		// Solo HTTPS, salvo en un WordPress local de desarrollo.
		if ( 0 !== strpos( $endpoint, 'https://' ) && 'local' !== wp_get_environment_type() ) {
			add_settings_error( self::OPTION, 'endpoint', __( 'The service address must start with https://.', 'chompix' ) );
			$endpoint = $current['endpoint'];
		}

		return array(
			'api_key'   => isset( $input['api_key'] ) ? sanitize_text_field( trim( (string) $input['api_key'] ) ) : $current['api_key'],
			'endpoint'  => '' !== $endpoint ? untrailingslashit( $endpoint ) : CHOMPIX_DEFAULT_ENDPOINT,
			'delivery'  => 'picture',
			'rewrite'   => self::sanitize_rewrite( $input, $current ),
			'watermark' => isset( $input['watermark'] )
				? WatermarkConfig::sanitize( $input['watermark'], self::host() )
				: self::watermark(),
		);
	}

	/**
	 * Casilla de la reescritura: desmarcada no llega, así que solo cuenta si se envió el formulario.
	 *
	 * @param array<string,mixed> $input   Valores enviados.
	 * @param array<string,mixed> $current Ajustes actuales.
	 * @return string auto|off
	 */
	private static function sanitize_rewrite( array $input, array $current ) {
		if ( isset( $input['rewrite'] ) ) {
			return 'off' === $input['rewrite'] ? 'off' : 'auto';
		}
		return isset( $input['rewrite_sent'] ) ? 'off' : $current['rewrite'];
	}

	/**
	 * Botón «Probar conexión».
	 */
	public static function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'chompix' ) );
		}
		check_admin_referer( 'chompix_test' );

		delete_transient( self::QUOTA_CACHE );
		$client = self::client();
		$result = $client ? $client->ping() : new \WP_Error( 'chompix_no_key', __( 'Save your API key first.', 'chompix' ) );
		set_transient(
			self::NOTICE . '_' . get_current_user_id(),
			is_wp_error( $result )
				? array(
					'type'    => 'error',
					'message' => $result->get_error_message(),
				)
				: array(
					'type'    => 'success',
					'message' => __( 'Connected. Chompix is ready to convert your images.', 'chompix' ),
				),
			60
		);
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Botón «Get a free API key» (S6.5): el servicio manda la clave al correo indicado.
	 */
	public static function handle_signup() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'chompix' ) );
		}
		check_admin_referer( 'chompix_signup' );

		$email  = isset( $_POST['chompix_email'] ) ? sanitize_email( wp_unslash( $_POST['chompix_email'] ) ) : '';
		$result = is_email( $email )
			? Client::signup( self::get()['endpoint'], $email, get_user_locale() )
			: new \WP_Error( 'chompix_invalid_email', __( 'That email address does not look valid.', 'chompix' ) );
		set_transient(
			self::NOTICE . '_' . get_current_user_id(),
			is_wp_error( $result )
				? array(
					'type'    => 'error',
					'message' => $result->get_error_message(),
				)
				: array(
					'type'    => 'success',
					/* translators: %s: email address. */
					'message' => sprintf( __( 'Done. We sent your API key to %s. Paste it below and save.', 'chompix' ), $email ),
				),
			60
		);
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Botones de la biblioteca (S4.3): convertir o reanudar, pausar y reintentar las fallidas.
	 */
	public static function handle_bulk() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'chompix' ) );
		}
		check_admin_referer( 'chompix_bulk' );

		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		if ( 'cancel' === $op ) {
			$result  = Bulk::cancel();
			$message = __( 'Paused. Images already converted stay converted.', 'chompix' );
		} else {
			$reset   = 'retry' === $op ? Bulk::reset_failed() : 0;
			$result  = Bulk::start();
			$message = 'retry' === $op
				/* translators: %d: images that will be converted again. */
				? sprintf( __( 'Failed images sent to convert again: %d. Reload this page to follow the progress.', 'chompix' ), $reset )
				: __( 'Converting your library in the background. You can close this page; reload it to follow the progress.', 'chompix' );
		}
		set_transient(
			self::NOTICE . '_' . get_current_user_id(),
			is_wp_error( $result )
				? array(
					'type'    => 'error',
					'message' => $result->get_error_message(),
				)
				: array(
					'type'    => 'success',
					'message' => $message,
				),
			60
		);
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Al guardar los ajustes con clave, se vuelve a comprobar la reescritura (S3.6).
	 */
	public static function after_save() {
		// Con otra clave u otro servicio, el plan y el estado del lote guardados ya no valen.
		delete_transient( self::QUOTA_CACHE );
		delete_transient( Bulk::STATUS_CACHE );
		if ( self::has_key() ) {
			Rewrite::refresh();
		}
	}

	/**
	 * Botón «Comprobar de nuevo» de la entrega.
	 */
	public static function handle_rewrite() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'chompix' ) );
		}
		check_admin_referer( 'chompix_rewrite' );
		$result = Rewrite::refresh();
		set_transient(
			self::NOTICE . '_' . get_current_user_id(),
			array(
				'type'    => 'active' === $result['status'] ? 'success' : 'info',
				'message' => $result['detail'],
			),
			60
		);
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Pinta la página.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings   = self::get();
		$notice_key = self::NOTICE . '_' . get_current_user_id();
		$notice     = get_transient( $notice_key );
		delete_transient( $notice_key );
		?>
		<div class="wrap">
			<h1>Chompix</h1>
			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>
			<?php settings_errors( self::OPTION ); ?>

			<?php if ( '' !== $settings['api_key'] ) : ?>
				<p><strong><?php echo esc_html( self::quota_summary() ); ?></strong></p>
			<?php endif; ?>

			<?php if ( '' === $settings['api_key'] ) : ?>
				<div class="notice notice-info"><p><?php esc_html_e( 'Add your API key to start converting. Until there is a key, the plugin does not connect to any server.', 'chompix' ); ?></p></div>
				<?php self::render_signup(); ?>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="chompix_api_key"><?php esc_html_e( 'API key', 'chompix' ); ?></label></th>
						<td>
							<input type="password" id="chompix_api_key" name="<?php echo esc_attr( self::OPTION ); ?>[api_key]" value="<?php echo esc_attr( $settings['api_key'] ); ?>" class="regular-text" autocomplete="off" spellcheck="false" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="chompix_endpoint"><?php esc_html_e( 'Service', 'chompix' ); ?></label></th>
						<td>
							<input type="url" id="chompix_endpoint" name="<?php echo esc_attr( self::OPTION ); ?>[endpoint]" value="<?php echo esc_attr( $settings['endpoint'] ); ?>" class="regular-text code" />
							<p class="description"><?php esc_html_e( 'Leave it as is unless Chompix support gives you a different address.', 'chompix' ); ?></p>
						</td>
					</tr>
				</table>
				<p class="description">
					<?php esc_html_e( 'By saving your key you agree that the images you upload to the media library are sent to Chompix servers to be converted to AVIF and WebP. The originals are deleted as soon as the conversion finishes, and the converted copies as soon as your site downloads them, within 24 hours at most.', 'chompix' ); ?>
				</p>
				<?php self::render_delivery( $settings ); ?>
				<?php self::render_watermark(); ?>
				<?php submit_button( __( 'Save changes', 'chompix' ) ); ?>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="chompix_test" />
				<?php wp_nonce_field( 'chompix_test' ); ?>
				<?php submit_button( __( 'Test connection', 'chompix' ), 'secondary', 'chompix-test', false, '' === $settings['api_key'] ? array( 'disabled' => 'disabled' ) : array() ); ?>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="chompix_rewrite" />
				<?php wp_nonce_field( 'chompix_rewrite' ); ?>
				<?php submit_button( __( 'Check delivery again', 'chompix' ), 'secondary', 'chompix-rewrite', false, '' === $settings['api_key'] ? array( 'disabled' => 'disabled' ) : array() ); ?>
			</form>

			<?php if ( '' !== $settings['api_key'] ) : ?>
				<?php self::render_library(); ?>
			<?php endif; ?>

			<?php self::render_audit(); ?>
		</div>
		<?php
	}

	/**
	 * Sección «Library» (S4.3): recuento, estado del lote en el servicio y sus botones.
	 * Sin JavaScript: el progreso se ve al recargar.
	 */
	private static function render_library() {
		$counts = Bulk::counts();
		$site   = ( $counts['pending'] > 0 || $counts['error'] > 0 ) ? Bulk::site_status() : null;
		$status = is_array( $site ) && isset( $site['status'] ) ? (string) $site['status'] : '';
		$labels = array(
			'active'    => __( 'Converting in the background…', 'chompix' ),
			'done'      => __( 'Finished.', 'chompix' ),
			'quota'     => __( 'Paused: your plan\'s photo limit for this period was reached. It resumes when the plan renews, or click Resume after upgrading.', 'chompix' ),
			'failed'    => __( 'Stopped.', 'chompix' ),
			'cancelled' => __( 'Paused.', 'chompix' ),
		);
		$button = static function ( $op, $label, $type = 'secondary' ) {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
				<input type="hidden" name="action" value="chompix_bulk" />
				<input type="hidden" name="op" value="<?php echo esc_attr( $op ); ?>" />
				<?php wp_nonce_field( 'chompix_bulk' ); ?>
				<?php submit_button( $label, $type, 'chompix-bulk-' . $op, false ); ?>
			</form>
			<?php
		};
		?>
		<h2><?php esc_html_e( 'Library', 'chompix' ); ?></h2>
		<p>
			<?php
			printf(
				/* translators: 1: images in the library, 2: converted, 3: pending, 4: failed. */
				esc_html__( '%1$d images · %2$d converted · %3$d pending · %4$d failed', 'chompix' ),
				(int) $counts['total'],
				(int) $counts['done'],
				(int) $counts['pending'],
				(int) $counts['error']
			);
			?>
		</p>
		<?php if ( '' !== $status ) : ?>
			<p><strong><?php echo esc_html( isset( $labels[ $status ] ) ? $labels[ $status ] : $status ); ?></strong></p>
		<?php endif; ?>
		<?php if ( 'failed' === $status && ! empty( $site['last_error'] ) ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php
				printf(
					/* translators: %s: technical error code, e.g. http_403 or timeout. */
					esc_html__( 'The Chompix service could not reach your site (%s). Make sure the WordPress REST API answers from the internet: a firewall, a security plugin or a maintenance mode can block it. Then click Resume.', 'chompix' ),
					esc_html( (string) $site['last_error'] )
				);
				?>
			</p></div>
		<?php endif; ?>
		<?php if ( $counts['pending'] > 0 || $counts['error'] > 0 ) : ?>
			<p>
				<?php
				if ( 'active' === $status ) {
					$button( 'cancel', __( 'Pause', 'chompix' ) );
				} elseif ( $counts['pending'] > 0 ) {
					$button( 'start', '' === $status ? __( 'Convert the whole library', 'chompix' ) : __( 'Resume', 'chompix' ), 'primary' );
				}
				if ( $counts['error'] > 0 && 'active' !== $status ) {
					$button( 'retry', __( 'Retry failed', 'chompix' ) );
				}
				?>
			</p>
			<p class="description"><?php esc_html_e( 'Our service converts the images that were already in your library in small batches, so your hosting stays responsive. Each image uses one credit of your plan.', 'chompix' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Alta gratuita (S6.5), solo sin clave. Formulario propio: no se guarda con los ajustes.
	 */
	private static function render_signup() {
		?>
		<h2><?php esc_html_e( 'No API key yet?', 'chompix' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="chompix_signup" />
			<?php wp_nonce_field( 'chompix_signup' ); ?>
			<p>
				<label for="chompix_email"><?php esc_html_e( 'Email', 'chompix' ); ?></label>
				<input type="email" id="chompix_email" name="chompix_email" value="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>" class="regular-text" required />
				<?php submit_button( __( 'Get a free API key', 'chompix' ), 'primary', 'chompix-signup', false ); ?>
			</p>
			<p class="description">
				<?php
				printf(
					/* translators: %d: photos per month on the free plan. */
					esc_html__( 'The free plan converts %d photos a month. We send this email address to Chompix to create your account and email you the key; nothing else is sent until you save the key.', 'chompix' ),
					60
				);
				?>
				<a href="https://chompix.top/privacy" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy policy', 'chompix' ); ?></a>
			</p>
		</form>
		<?php
	}

	/**
	 * Sección «Marca de agua» (E5). Va dentro del formulario de ajustes: se guarda con él.
	 */
	private static function render_watermark() {
		$wm      = self::watermark();
		$name    = static function ( $key ) {
			return self::OPTION . '[watermark][' . $key . ']';
		};
		$anchors = array(
			'top-left'     => __( 'Top left', 'chompix' ),
			'top'          => __( 'Top center', 'chompix' ),
			'top-right'    => __( 'Top right', 'chompix' ),
			'left'         => __( 'Center left', 'chompix' ),
			'center'       => __( 'Center', 'chompix' ),
			'right'        => __( 'Center right', 'chompix' ),
			'bottom-left'  => __( 'Bottom left', 'chompix' ),
			'bottom'       => __( 'Bottom center', 'chompix' ),
			'bottom-right' => __( 'Bottom right', 'chompix' ),
		);
		$logo    = $wm['logo_id'] > 0 ? wp_get_attachment_image_url( (int) $wm['logo_id'], 'thumbnail' ) : '';
		?>
		<h2><?php esc_html_e( 'Watermark', 'chompix' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Stamp your logo or a text on the AVIF and WebP versions of your images. It is applied on our servers; your original files are not modified.', 'chompix' ); ?></p>
		<table class="form-table" role="presentation" id="chompix-watermark">
			<tr>
				<th scope="row"><?php esc_html_e( 'Enable', 'chompix' ); ?></th>
				<td><label><input type="checkbox" name="<?php echo esc_attr( $name( 'enabled' ) ); ?>" value="1" <?php checked( $wm['enabled'] ); ?> /> <?php esc_html_e( 'Add a watermark to new images', 'chompix' ); ?></label></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Type', 'chompix' ); ?></th>
				<td>
					<label><input type="radio" name="<?php echo esc_attr( $name( 'type' ) ); ?>" value="text" <?php checked( $wm['type'], 'text' ); ?> /> <?php esc_html_e( 'Text', 'chompix' ); ?></label>&nbsp;&nbsp;
					<label><input type="radio" name="<?php echo esc_attr( $name( 'type' ) ); ?>" value="image" <?php checked( $wm['type'], 'image' ); ?> /> <?php esc_html_e( 'Logo (PNG)', 'chompix' ); ?></label>
				</td>
			</tr>
			<tr class="chompix-wm-text">
				<th scope="row"><label for="chompix-wm-text"><?php esc_html_e( 'Text', 'chompix' ); ?></label></th>
				<td>
					<input type="text" id="chompix-wm-text" class="regular-text" maxlength="100" name="<?php echo esc_attr( $name( 'text' ) ); ?>" value="<?php echo esc_attr( $wm['text'] ); ?>" />
					<select name="<?php echo esc_attr( $name( 'font' ) ); ?>">
						<?php
						foreach ( array(
							'sans'  => 'Sans',
							'serif' => 'Serif',
							'mono'  => 'Mono',
						) as $font => $label ) :
							?>
							<option value="<?php echo esc_attr( $font ); ?>" <?php selected( $wm['font'], $font ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<input type="color" name="<?php echo esc_attr( $name( 'color' ) ); ?>" value="<?php echo esc_attr( $wm['color'] ); ?>" />
					<input type="hidden" name="<?php echo esc_attr( $name( 'shadow' ) ); ?>" value="0" />
					<label><input type="checkbox" name="<?php echo esc_attr( $name( 'shadow' ) ); ?>" value="1" <?php checked( $wm['shadow'] ); ?> /> <?php esc_html_e( 'Shadow', 'chompix' ); ?></label>
				</td>
			</tr>
			<tr class="chompix-wm-image">
				<th scope="row"><?php esc_html_e( 'Logo', 'chompix' ); ?></th>
				<td>
					<input type="hidden" id="chompix-wm-logo" name="<?php echo esc_attr( $name( 'logo_id' ) ); ?>" value="<?php echo esc_attr( (string) $wm['logo_id'] ); ?>" />
					<img id="chompix-wm-logo-thumb" src="<?php echo esc_url( (string) $logo ); ?>" alt="" style="max-height:60px;vertical-align:middle;<?php echo $logo ? '' : 'display:none'; ?>" />
					<button type="button" class="button" id="chompix-wm-logo-choose"><?php esc_html_e( 'Choose logo', 'chompix' ); ?></button>
					<p class="description"><?php esc_html_e( 'PNG with a transparent background, 2000 px at most. That logo never gets a watermark.', 'chompix' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="chompix-wm-anchor"><?php esc_html_e( 'Position', 'chompix' ); ?></label></th>
				<td>
					<select id="chompix-wm-anchor" name="<?php echo esc_attr( $name( 'anchor' ) ); ?>">
						<?php foreach ( $anchors as $anchor => $label ) : ?>
							<option value="<?php echo esc_attr( $anchor ); ?>" <?php selected( $wm['anchor'], $anchor ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<?php
			foreach (
				array(
					'opacity' => array( __( 'Opacity', 'chompix' ), 0.05, 1 ),
					'scale'   => array( __( 'Size (relative to the image width)', 'chompix' ), 0.05, 0.5 ),
					'margin'  => array( __( 'Margin (relative to the image width)', 'chompix' ), 0, 0.2 ),
				) as $key => $range
			) :
				?>
				<tr>
					<th scope="row"><?php echo esc_html( $range[0] ); ?></th>
					<td>
						<input type="range" class="chompix-wm-range" min="<?php echo esc_attr( (string) $range[1] ); ?>" max="<?php echo esc_attr( (string) $range[2] ); ?>" step="0.01" name="<?php echo esc_attr( $name( $key ) ); ?>" value="<?php echo esc_attr( (string) $wm[ $key ] ); ?>" />
						<output><?php echo esc_html( (string) round( $wm[ $key ] * 100 ) ); ?> %</output>
					</td>
				</tr>
			<?php endforeach; ?>
			<tr>
				<th scope="row"><label for="chompix-wm-min"><?php esc_html_e( 'Minimum size', 'chompix' ); ?></label></th>
				<td>
					<?php esc_html_e( 'Do not watermark images narrower than', 'chompix' ); ?>
					<input type="number" id="chompix-wm-min" min="0" max="10000" step="10" class="small-text" name="<?php echo esc_attr( $name( 'min_width' ) ); ?>" value="<?php echo esc_attr( (string) $wm['min_width'] ); ?>" />
					<?php esc_html_e( 'px (keeps thumbnails clean).', 'chompix' ); ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="chompix-wm-dirs"><?php esc_html_e( 'Exclude', 'chompix' ); ?></label></th>
				<td>
					<textarea id="chompix-wm-dirs" rows="3" class="large-text code" name="<?php echo esc_attr( $name( 'exclude_dirs' ) ); ?>" placeholder="2026/09/privado"><?php echo esc_textarea( implode( "\n", (array) $wm['exclude_dirs'] ) ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Folders inside uploads that get no watermark, one per line.', 'chompix' ); ?></p>
					<?php
					foreach ( array(
						'image/jpeg' => 'JPEG',
						'image/png'  => 'PNG',
						'image/webp' => 'WebP',
					) as $mime => $label ) :
						?>
						<label><input type="checkbox" name="<?php echo esc_attr( $name( 'exclude_mimes' ) ); ?>[]" value="<?php echo esc_attr( $mime ); ?>" <?php checked( in_array( $mime, (array) $wm['exclude_mimes'], true ) ); ?> /> <?php echo esc_html( sprintf( /* translators: %s: image format. */ __( 'Do not watermark %s', 'chompix' ), $label ) ); ?></label>&nbsp;&nbsp;
					<?php endforeach; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Preview', 'chompix' ); ?></th>
				<td>
					<button type="button" class="button" id="chompix-wm-preview"><?php esc_html_e( 'Show preview', 'chompix' ); ?></button>
					<span id="chompix-wm-preview-status" role="status"></span>
					<p><img id="chompix-wm-preview-img" alt="" style="display:none;max-width:100%;height:auto;border:1px solid #c3c4c7" /></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Sección «Entrega» (S3.6): estado de la reescritura en el servidor. Va dentro del formulario.
	 *
	 * @param array<string,string> $settings Ajustes.
	 */
	private static function render_delivery( array $settings ) {
		$status = Rewrite::status();
		$labels = array(
			'active'  => __( 'Active', 'chompix' ),
			'failed'  => __( 'Not available on this server', 'chompix' ),
			'cdn'     => __( 'CDN detected', 'chompix' ),
			'blocked' => __( 'Paused because of another image plugin', 'chompix' ),
			'off'     => __( 'Off', 'chompix' ),
		);
		$base   = (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH );
		?>
		<h2><?php esc_html_e( 'Delivery', 'chompix' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Chompix always wraps your images in <picture>, which works on any server and any CDN. When the server allows it, it also delivers AVIF or WebP from the same image URL, which covers CSS backgrounds and page-builder widgets too.', 'chompix' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Same-URL delivery', 'chompix' ); ?></th>
				<td>
					<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[rewrite]" value="auto" <?php checked( 'off' !== $settings['rewrite'] ); ?> /> <?php esc_html_e( 'Use server rules when they work on this site (recommended)', 'chompix' ); ?></label>
					<input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[rewrite_sent]" value="1" />
					<?php if ( null !== $status ) : ?>
						<p><strong><?php echo esc_html( isset( $labels[ $status['status'] ] ) ? $labels[ $status['status'] ] : $status['status'] ); ?>.</strong> <?php echo esc_html( $status['detail'] ); ?></p>
					<?php endif; ?>
					<?php if ( null !== $status && 'failed' === $status['status'] && 'nginx' === SiteFacts::server() ) : ?>
						<p><?php esc_html_e( 'On nginx, ask your hosting provider to add this block to the site configuration, then check again:', 'chompix' ); ?></p>
						<textarea class="large-text code" rows="9" readonly><?php echo esc_textarea( Rewrite::nginx( $base ) ); ?></textarea>
					<?php endif; ?>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Revisión del sitio (RF-09). Solo lectura; se recalcula cada vez que se abre la página.
	 */
	private static function render_audit() {
		$icons = array(
			'ok'       => array( 'dashicons-yes-alt', '#00a32a' ),
			'warning'  => array( 'dashicons-warning', '#dba617' ),
			'conflict' => array( 'dashicons-dismiss', '#d63638' ),
		);
		?>
		<h2><?php esc_html_e( 'Site check', 'chompix' ); ?></h2>
		<p class="description"><?php esc_html_e( 'We look for other image plugins, active or previously installed, to avoid conflicts with them. Chompix never deletes or modifies what other plugins left behind.', 'chompix' ); ?></p>
		<table class="widefat striped" role="presentation" style="max-width:60em">
			<tbody>
			<?php foreach ( Audit::evaluate( SiteFacts::collect() ) as $finding ) : ?>
				<tr>
					<td style="width:2em"><span class="dashicons <?php echo esc_attr( $icons[ $finding['level'] ][0] ); ?>" style="color:<?php echo esc_attr( $icons[ $finding['level'] ][1] ); ?>"></span></td>
					<td><strong><?php echo esc_html( $finding['title'] ); ?></strong><br /><?php echo esc_html( $finding['detail'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
