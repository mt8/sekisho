<?php
/**
 * Attribution: which plugin, theme or core file caused a report (§8.2).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Review;

defined( 'ABSPATH' ) || exit;

/**
 * Attributor. A same-origin source file under the plugins or themes directory or
 * `wp-includes/` is shown as the component it belongs to.
 */
class Attributor {

	/**
	 * Path of the plugins directory.
	 *
	 * @var string
	 */
	private $plugins_path;

	/**
	 * Path of the themes directory.
	 *
	 * @var string
	 */
	private $themes_path;

	/**
	 * Path of wp-includes.
	 *
	 * @var string
	 */
	private $includes_path;

	/**
	 * Name lookup: callable( string $type, string $slug ): string.
	 *
	 * @var callable|null
	 */
	private $namer;

	/**
	 * Constructor.
	 *
	 * @param string|null   $plugins_path  URL path of the plugins directory.
	 * @param string|null   $themes_path   URL path of the themes directory.
	 * @param string|null   $includes_path URL path of wp-includes.
	 * @param callable|null $namer         Name lookup.
	 */
	public function __construct( $plugins_path = null, $themes_path = null, $includes_path = null, $namer = null ) {
		$this->plugins_path  = null !== $plugins_path ? $plugins_path : self::url_path( plugins_url() );
		$this->themes_path   = null !== $themes_path ? $themes_path : self::url_path( get_theme_root_uri() );
		$this->includes_path = null !== $includes_path ? $includes_path : self::url_path( includes_url() );
		$this->namer         = $namer;
	}

	/**
	 * Path part of a URL, with a trailing slash.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function url_path( $url ) {
		$path = wp_parse_url( (string) $url, PHP_URL_PATH );
		return rtrim( is_string( $path ) ? $path : '', '/' ) . '/';
	}

	/**
	 * Attributes a source file.
	 *
	 * @param string $source_file Same-origin path (other origins are not attributed).
	 * @return array|null {type: plugin|theme|core, slug, name}.
	 */
	public function attribute( $source_file ) {
		$file = (string) $source_file;
		if ( '' === $file || '/' !== $file[0] ) {
			return null;
		}
		$map = array(
			'plugin' => rtrim( $this->plugins_path, '/' ) . '/',
			'theme'  => rtrim( $this->themes_path, '/' ) . '/',
		);
		foreach ( $map as $type => $prefix ) {
			if ( 0 === strpos( $file, $prefix ) ) {
				$rest = substr( $file, strlen( $prefix ) );
				$slug = (string) strtok( $rest, '/' );
				if ( '' === $slug || strlen( $rest ) === strlen( $slug ) ) {
					continue;
				}
				return array(
					'type' => $type,
					'slug' => $slug,
					'name' => $this->name( $type, $slug ),
				);
			}
		}
		if ( 0 === strpos( $file, rtrim( $this->includes_path, '/' ) . '/' ) ) {
			return array(
				'type' => 'core',
				'slug' => 'wordpress',
				'name' => __( 'WordPress core', 'sekisho' ),
			);
		}
		return null;
	}

	/**
	 * Display name of a component.
	 *
	 * @param string $type plugin|theme.
	 * @param string $slug Directory.
	 * @return string
	 */
	private function name( $type, $slug ) {
		if ( $this->namer ) {
			return (string) call_user_func( $this->namer, $type, $slug );
		}
		if ( 'theme' === $type && function_exists( 'wp_get_theme' ) ) {
			$theme = wp_get_theme( $slug );
			return $theme->exists() ? (string) $theme->get( 'Name' ) : $slug;
		}
		if ( 'plugin' === $type ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$plugins = get_plugins( '/' . $slug );
			foreach ( $plugins as $data ) {
				if ( ! empty( $data['Name'] ) ) {
					return (string) $data['Name'];
				}
			}
		}
		return $slug;
	}
}
