<?php
/**
 * Comandos WP-CLI.
 *
 * @package Chompix
 */

namespace Chompix;

use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Converts images with Chompix.
 */
final class Cli {

	/**
	 * Registra el comando `wp chompix`.
	 */
	public static function register() {
		WP_CLI::add_command( 'chompix', __CLASS__ );
	}

	/**
	 * Converts (or converts again) images from the media library.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment IDs.
	 *
	 * [--failed]
	 * : Every image whose conversion failed.
	 *
	 * [--all]
	 * : Every image not converted yet, here and now (without the service's bulk conversion).
	 *
	 * ## EXAMPLES
	 *
	 *     wp chompix convert 123 124
	 *     wp chompix convert --failed
	 *     wp chompix convert --all
	 *
	 * @param array<int,string>    $args       IDs.
	 * @param array<string,string> $assoc_args Opciones.
	 */
	public function convert( $args, $assoc_args ) {
		if ( ! Settings::has_key() ) {
			WP_CLI::error( __( 'The API key is missing (Settings → Chompix).', 'chompix' ) );
		}
		if ( isset( $assoc_args['all'] ) ) {
			self::convert_all();
			return;
		}
		$ids = array_map( 'intval', $args );
		if ( isset( $assoc_args['failed'] ) ) {
			$ids = array_merge( $ids, self::failed_ids() );
		}
		if ( ! $ids ) {
			WP_CLI::error( __( 'Give attachment IDs or --failed.', 'chompix' ) );
		}

		$done = 0;
		foreach ( array_unique( $ids ) as $id ) {
			$metadata = wp_get_attachment_metadata( $id );
			if ( ! is_array( $metadata ) || empty( $metadata['file'] ) ) {
				/* translators: %d: attachment ID. */
				WP_CLI::warning( sprintf( __( '%d: not an image with metadata.', 'chompix' ), $id ) );
				continue;
			}
			Converter::convert( $id, $metadata );
			$state = get_post_meta( $id, Converter::META, true );
			if ( is_array( $state ) && isset( $state['status'] ) && 'done' === $state['status'] ) {
				++$done;
				/* translators: %d: attachment ID. */
				WP_CLI::log( sprintf( __( '%d: converted.', 'chompix' ), $id ) );
			} else {
				$code = is_array( $state ) && isset( $state['error']['code'] ) ? $state['error']['code'] : ( is_array( $state ) && isset( $state['status'] ) ? $state['status'] : __( 'no status', 'chompix' ) );
				WP_CLI::warning( "{$id}: {$code}" );
			}
		}
		/* translators: 1: images converted, 2: images requested. */
		WP_CLI::success( sprintf( __( '%1$d of %2$d converted.', 'chompix' ), $done, count( array_unique( $ids ) ) ) );
	}

	/**
	 * Starts, cancels or shows the bulk conversion run by the Chompix service.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : start, cancel or status.
	 * ---
	 * options:
	 *   - start
	 *   - cancel
	 *   - status
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp chompix bulk start
	 *     wp chompix bulk status
	 *
	 * @param array<int,string>    $args       Acción.
	 * @param array<string,string> $assoc_args Sin uso.
	 */
	public function bulk( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- firma exigida por WP-CLI.
		if ( ! Settings::has_key() ) {
			WP_CLI::error( __( 'The API key is missing (Settings → Chompix).', 'chompix' ) );
		}
		$action = $args[0];
		if ( 'start' === $action ) {
			$result = Bulk::start();
		} elseif ( 'cancel' === $action ) {
			$result = Bulk::cancel();
		} else {
			$result = Settings::client()->bulk_status();
		}
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		$counts = Bulk::counts();
		/* translators: 1: images, 2: converted, 3: with errors, 4: pending. */
		WP_CLI::log( sprintf( __( 'Library: %1$d images, %2$d converted, %3$d with errors, %4$d pending.', 'chompix' ), $counts['total'], $counts['done'], $counts['error'], $counts['pending'] ) );
		foreach ( isset( $result['sites'] ) && is_array( $result['sites'] ) ? $result['sites'] : array( $result ) as $site ) {
			if ( isset( $site['callback'], $site['status'] ) ) {
				WP_CLI::log( sprintf( '%s: %s', $site['callback'], $site['status'] ) );
			}
		}
		WP_CLI::success( 'status' === $action ? __( 'Done.', 'chompix' ) : __( 'The service has the request.', 'chompix' ) );
	}

	/**
	 * Checks the site for other image converters, active or past.
	 * Read only: it changes nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp chompix doctor
	 *
	 * @param array<int,string>    $args       Sin uso.
	 * @param array<string,string> $assoc_args Sin uso.
	 */
	public function doctor( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- firma exigida por WP-CLI.
		$facts    = SiteFacts::collect();
		$findings = Audit::evaluate( $facts );
		$labels   = array(
			'ok'       => 'OK',
			'warning'  => __( 'WARNING', 'chompix' ),
			'conflict' => __( 'CONFLICT', 'chompix' ),
		);
		foreach ( $findings as $finding ) {
			WP_CLI::log( sprintf( '[%s] %s', $labels[ $finding['level'] ], $finding['title'] ) );
			WP_CLI::log( '    ' . $finding['detail'] );
		}
		if ( Audit::blocks_rewrite( $facts ) ) {
			WP_CLI::log( __( 'Delivery through server rules is disabled: another plugin has rules in .htaccess.', 'chompix' ) );
		}
		$conflicts = count( wp_list_filter( $findings, array( 'level' => 'conflict' ) ) );
		if ( $conflicts > 0 ) {
			/* translators: %d: number of conflicts. */
			WP_CLI::warning( sprintf( _n( '%d conflict.', '%d conflicts.', $conflicts, 'chompix' ), $conflicts ) );
		} else {
			WP_CLI::success( __( 'No conflicts found.', 'chompix' ) );
		}
	}

	/**
	 * Comprueba la entrega por reescritura en el servidor y deja las reglas solo si funcionan.
	 *
	 * ## EXAMPLES
	 *
	 *     wp chompix rewrite
	 *
	 * @param array<int,string>    $args       Sin uso.
	 * @param array<string,string> $assoc_args Sin uso.
	 */
	public function rewrite( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- firma exigida por WP-CLI.
		$result = Rewrite::refresh();
		WP_CLI::log( $result['detail'] );
		if ( 'active' === $result['status'] ) {
			WP_CLI::success( __( 'Same-URL delivery is active.', 'chompix' ) );
		} else {
			/* translators: %s: status code (failed, cdn, blocked, off). */
			WP_CLI::warning( sprintf( __( 'Same-URL delivery is not active (%s). Images are delivered with <picture>.', 'chompix' ), $result['status'] ) );
		}
	}

	/**
	 * Convierte en local todo lo pendiente, por tandas, hasta terminar o agotar la cuota.
	 */
	private static function convert_all() {
		$converted = 0;
		$failed    = 0;
		$pending   = Bulk::pending_count();
		do {
			$before     = $pending;
			$result     = Bulk::run( 60, Bulk::BATCH );
			$converted += $result['converted'];
			$failed    += $result['failed'];
			$pending    = Bulk::pending_count();
			/* translators: 1: converted, 2: with errors, 3: pending. */
			WP_CLI::log( sprintf( __( '%1$d converted, %2$d with errors, %3$d pending.', 'chompix' ), $converted, $failed, $pending ) );
			if ( $result['quota'] ) {
				WP_CLI::error( __( 'The image quota is used up. The remaining images will be converted when there is quota again.', 'chompix' ) );
			}
		} while ( $pending > 0 && $pending < $before ); // Si no baja, algo falla al marcar el estado: no girar en vacío.
		if ( $pending > 0 ) {
			/* translators: %d: pending images. */
			WP_CLI::error( sprintf( __( '%d images are still pending and no progress is being made.', 'chompix' ), $pending ) );
		}
		WP_CLI::success( __( 'No images left to convert.', 'chompix' ) );
	}

	/**
	 * Adjuntos con la conversión en error.
	 *
	 * @return array<int,int>
	 */
	private static function failed_ids() {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'meta_key'       => Converter::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'no_found_rows'  => true,
			)
		);
		return array_values(
			array_filter(
				$ids,
				static function ( $id ) {
					$state = get_post_meta( $id, Converter::META, true );
					return is_array( $state ) && isset( $state['status'] ) && 'error' === $state['status'];
				}
			)
		);
	}
}
