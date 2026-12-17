<?php
/**
 * Auditoría del sitio (RF-09): reglas sobre hechos ya recogidos.
 *
 * Clase pura. Los hechos los recoge SiteFacts en solo lectura. Las firmas salen del
 * código GPL de cada plugin (ver s3.5-design.md), no de suposiciones.
 *
 * @package Chompix
 */

namespace Chompix;

defined( 'ABSPATH' ) || exit;

/**
 * Evaluación de la auditoría.
 */
final class Audit {

	/**
	 * Firmas de otros conversores. `suffix`: nombran las variantes como nosotros (foto.jpg.webp).
	 */
	const SIGNATURES = array(
		'imagify'              => array(
			'name'      => 'Imagify',
			'slug'      => 'imagify',
			'options'   => array( 'imagify_settings' ),
			'meta_keys' => array( '_imagify_data', '_imagify_status' ),
			'htaccess'  => array( 'BEGIN Imagify' ),
			'dirs'      => array( 'backup' ),
			'suffix'    => true,
		),
		'ewww'                 => array(
			'name'      => 'EWWW Image Optimizer',
			'slug'      => 'ewww-image-optimizer',
			'options'   => array( 'ewww_image_optimizer_webp' ),
			'meta_keys' => array(),
			'htaccess'  => array( 'BEGIN EWWWIO' ),
			'dirs'      => array(),
			'suffix'    => true,
		),
		'converter-for-media'  => array(
			'name'      => 'Converter for Media',
			'slug'      => 'webp-converter-for-media',
			'options'   => array( 'webpc_settings' ),
			'meta_keys' => array(),
			'htaccess'  => array( 'BEGIN Converter for Media' ),
			'dirs'      => array( 'uploads-webpc' ),
			'suffix'    => false,
		),
		'webp-express'         => array(
			'name'      => 'WebP Express',
			'slug'      => 'webp-express',
			'options'   => array( 'webp-express-alter-html' ),
			'meta_keys' => array(),
			'htaccess'  => array( 'BEGIN WebP Express' ),
			'dirs'      => array( 'webp-express' ),
			'suffix'    => false,
		),
		'shortpixel'           => array(
			'name'      => 'ShortPixel',
			'slug'      => 'shortpixel-image-optimiser',
			'options'   => array( 'wp-short-pixel-activation-date' ),
			'meta_keys' => array( '_shortpixel_meta', '_shortpixel_status' ),
			'htaccess'  => array( 'BEGIN ShortPixelWebp' ),
			'dirs'      => array(),
			'suffix'    => false,
		),
		'smush'                => array(
			'name'      => 'Smush',
			'slug'      => 'wp-smushit',
			'options'   => array( 'wp-smush-settings' ),
			'meta_keys' => array( 'wp-smpro-smush-data' ),
			'htaccess'  => array( 'BEGIN SMUSH-WEBP' ),
			'dirs'      => array( 'smush-webp', 'smush-avif' ),
			'suffix'    => false,
		),
		'optimole'             => array(
			'name'      => 'Optimole',
			'slug'      => 'optimole-wp',
			'options'   => array(),
			'meta_keys' => array(),
			'htaccess'  => array(),
			'dirs'      => array(),
			'suffix'    => false,
		),
		'modern-image-formats' => array(
			'name'      => 'Modern Image Formats',
			'slug'      => 'webp-uploads',
			'options'   => array( 'perflab_modern_image_format' ),
			'meta_keys' => array(),
			'htaccess'  => array(),
			'dirs'      => array(),
			'suffix'    => false,
		),
	);

	/**
	 * Evalúa los hechos.
	 *
	 * @param array<string,mixed> $facts Hechos de SiteFacts::collect().
	 * @return array<int,array{id:string,level:string,title:string,detail:string}>
	 */
	public static function evaluate( array $facts ) {
		$findings = array();
		foreach ( self::SIGNATURES as $id => $sig ) {
			$finding = self::evaluate_plugin( $id, $sig, $facts );
			if ( null !== $finding ) {
				$findings[] = $finding;
			}
		}

		if ( (int) $facts['foreign_files'] > 0 ) {
			$findings[] = self::finding(
				'foreign-files',
				'warning',
				__( 'There are WebP/AVIF versions that Chompix did not create', 'chompix' ),
				sprintf(
					/* translators: %d: number of files. */
					_n(
						'We found %d .webp or .avif file next to your images that another plugin left behind. Chompix does not modify or serve it: that image keeps its previous version until you delete the file.',
						'We found %d .webp or .avif files next to your images that another plugin left behind. Chompix does not modify or serve them: those images keep their previous version until you delete those files.',
						(int) $facts['foreign_files'],
						'chompix'
					),
					(int) $facts['foreign_files']
				)
			);
		}
		if ( ! empty( $facts['editor_converts'] ) ) {
			$findings[] = self::finding(
				'editor-output-format',
				'warning',
				__( 'WordPress is already set up to save your images in another format', 'chompix' ),
				__( 'A plugin or your theme uses the image_editor_output_format filter, so WordPress generates the sizes in WebP or AVIF on its own. Chompix still works, but you should turn that option off to avoid converting twice.', 'chompix' )
			);
		}
		if ( 'nginx' === $facts['server'] ) {
			$findings[] = self::finding(
				'nginx',
				'ok',
				__( 'Nginx server', 'chompix' ),
				__( 'Nginx does not read .htaccess files. The <picture> delivery mode works without touching the server configuration.', 'chompix' )
			);
		}

		if ( ! $findings ) {
			$findings[] = self::finding(
				'clean',
				'ok',
				__( 'No conflicts', 'chompix' ),
				__( 'We found no other image converters, active or past.', 'chompix' )
			);
		}
		return $findings;
	}

	/**
	 * ¿Hay reglas de reescritura de imágenes de otro plugin en .htaccess? (S3.6 no escribe encima.)
	 *
	 * @param array<string,mixed> $facts Hechos.
	 * @return bool
	 */
	public static function blocks_rewrite( array $facts ) {
		foreach ( self::SIGNATURES as $sig ) {
			foreach ( $sig['htaccess'] as $marker ) {
				if ( false !== strpos( (string) $facts['htaccess'], $marker ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Hallazgo de un plugin concreto, o null si no deja rastro.
	 *
	 * @param string              $id    Identificador.
	 * @param array<string,mixed> $sig   Firma.
	 * @param array<string,mixed> $facts Hechos.
	 * @return array{id:string,level:string,title:string,detail:string}|null
	 */
	private static function evaluate_plugin( $id, array $sig, array $facts ) {
		$state  = isset( $facts['plugins'][ $sig['slug'] ] ) ? $facts['plugins'][ $sig['slug'] ] : null;
		$traces = array();
		foreach ( $sig['options'] as $option ) {
			if ( in_array( $option, $facts['options'], true ) ) {
				/* translators: %s: option name. */
				$traces[] = sprintf( __( 'option %s', 'chompix' ), $option );
			}
		}
		foreach ( $sig['meta_keys'] as $key ) {
			if ( in_array( $key, $facts['meta_keys'], true ) ) {
				/* translators: %s: post meta key. */
				$traces[] = sprintf( __( 'metadata %s', 'chompix' ), $key );
			}
		}
		foreach ( $sig['dirs'] as $dir ) {
			if ( in_array( $dir, $facts['dirs'], true ) ) {
				/* translators: %s: folder name. */
				$traces[] = sprintf( __( 'folder %s', 'chompix' ), $dir );
			}
		}
		$rules = false;
		foreach ( $sig['htaccess'] as $marker ) {
			$rules = $rules || false !== strpos( (string) $facts['htaccess'], $marker );
		}
		if ( $rules ) {
			$traces[] = __( 'rules in .htaccess', 'chompix' );
		}

		if ( 'active' === $state || $rules ) {
			$detail = 'active' === $state
				/* translators: %s: plugin name. */
				? sprintf( __( '%s is active and also converts or serves your images. Using both at once duplicates the work and can serve different versions of the same image. We recommend deactivating one of them.', 'chompix' ), $sig['name'] )
				/* translators: %s: plugin name. */
				: sprintf( __( 'Your .htaccess file still has rules from %s that rewrite images. Chompix leaves them alone and will only use the <picture> mode. If you no longer use that plugin, ask your hosting provider to remove those rules.', 'chompix' ), $sig['name'] );
			if ( $sig['suffix'] ) {
				$detail .= ' ' . __( 'This plugin names its files the same way as Chompix (photo.jpg.webp); Chompix never overwrites a file it did not create.', 'chompix' );
			}
			/* translators: %s: plugin name. */
			return self::finding( $id, 'conflict', sprintf( __( '%s may conflict with Chompix', 'chompix' ), $sig['name'] ), $detail );
		}

		if ( 'inactive' === $state || $traces ) {
			if ( 'inactive' === $state ) {
				array_unshift( $traces, __( 'installed but not active', 'chompix' ) );
			}
			return self::finding(
				$id,
				'warning',
				/* translators: %s: plugin name. */
				sprintf( __( 'Leftovers from %s', 'chompix' ), $sig['name'] ),
				/* translators: 1: plugin name, 2: list of leftovers. */
				sprintf( __( '%1$s was installed on this site (%2$s). Chompix does not delete anything from other plugins and does not overwrite their files.', 'chompix' ), $sig['name'], implode( ', ', $traces ) )
			);
		}
		return null;
	}

	/**
	 * Construye un hallazgo.
	 *
	 * @param string $id     Identificador.
	 * @param string $level  ok | warning | conflict.
	 * @param string $title  Título.
	 * @param string $detail Detalle.
	 * @return array{id:string,level:string,title:string,detail:string}
	 */
	private static function finding( $id, $level, $title, $detail ) {
		return array(
			'id'     => $id,
			'level'  => $level,
			'title'  => $title,
			'detail' => $detail,
		);
	}
}
