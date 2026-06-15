<?php
/**
 * Plugin Name:       AB System Info
 * Plugin URI:        https://github.com/alexborras/ab-system-info
 * Description:       Genera un informe completo del estado de la web (hosting, PHP, WordPress, plugins, contenidos, archivos críticos) y lo descarga en Markdown, pensado para diagnosticar problemas con asistentes de IA (Claude, ChatGPT, Gemini).
 * Version:           1.1.0
 * Author:            Alex Borras
 * Author URI:        https://alexborras.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ab-system-info
 * Requires at least: 5.5
 * Requires PHP:      7.4
 *
 * AB System Info is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class AB_System_Info {

    const OPTION_KEY  = 'ab_system_info_settings';
    const MENU_SLUG   = 'ab-system-info';
    const PARENT_SLUG = 'ab-plugins';
    const NONCE       = 'ab_system_info_action';
    const VERSION     = '1.1.0';

    /**
     * Bloques disponibles siempre. WooCommerce se añade dinámicamente
     * via get_available_blocks() solo si el plugin está activo.
     */
    const BLOCKS = [
        'hosting'         => 'Hosting y PHP',
        'wordpress'       => 'WordPress y configuración',
        'theme_plugins'   => 'Tema y plugins',
        'content'         => 'Contenidos',
        'db_cron_files'   => 'Base de datos, cron y archivos',
        'recommendations' => 'Recomendaciones automáticas',
    ];

    /** Constantes wp-config seguras a inspeccionar (lista blanca estricta) */
    const SAFE_CONSTANTS = [
        // Memoria
        'WP_MEMORY_LIMIT', 'WP_MAX_MEMORY_LIMIT',
        // Caché
        'WP_CACHE',
        // Cron
        'DISABLE_WP_CRON', 'ALTERNATE_WP_CRON', 'WP_CRON_LOCK_TIMEOUT',
        // Depuración
        'WP_DEBUG', 'WP_DEBUG_LOG', 'WP_DEBUG_DISPLAY', 'SCRIPT_DEBUG', 'SAVEQUERIES',
        // Seguridad operativa
        'DISALLOW_FILE_EDIT', 'DISALLOW_FILE_MODS', 'FORCE_SSL_ADMIN',
        'WP_AUTO_UPDATE_CORE', 'AUTOMATIC_UPDATER_DISABLED',
        // Revisiones / contenido
        'WP_POST_REVISIONS', 'AUTOSAVE_INTERVAL', 'EMPTY_TRASH_DAYS',
        // Entorno
        'WP_ENVIRONMENT_TYPE',
    ];

    public function __construct() {
        add_action( 'admin_menu',                       [ $this, 'admin_menu' ], 9 );
        add_action( 'admin_init',                       [ $this, 'handle_save' ] );
        add_action( 'admin_post_ab_system_info_md',     [ $this, 'handle_download' ] );
    }

    public static function activate() {
        if ( false === get_option( self::OPTION_KEY ) ) {
            add_option( self::OPTION_KEY, self::default_settings() );
        }
    }

    public static function uninstall() {
        delete_option( self::OPTION_KEY );
    }

    private static function default_settings() {
        $defaults = [];
        foreach ( array_keys( self::get_available_blocks() ) as $k ) {
            $defaults[ $k ] = 1;
        }
        return $defaults;
    }

    /**
     * Devuelve los bloques disponibles. Si WooCommerce está activo, añade el bloque
     * "woocommerce" entre "content" y "db_cron_files" (posición lógica).
     */
    public static function get_available_blocks() {
        $blocks = self::BLOCKS;
        if ( self::is_woocommerce_active() ) {
            // Insertar 'woocommerce' justo antes de 'db_cron_files'
            $new = [];
            foreach ( $blocks as $k => $v ) {
                if ( 'db_cron_files' === $k ) {
                    $new['woocommerce'] = 'WooCommerce';
                }
                $new[ $k ] = $v;
            }
            $blocks = $new;
        }
        return $blocks;
    }

    /**
     * Detecta si WooCommerce está activo. Usa class_exists, que es más fiable que
     * mirar active_plugins (cubre también el caso multisite y MU plugins).
     */
    public static function is_woocommerce_active() {
        return class_exists( 'WooCommerce' );
    }

    private function get_settings() {
        $opts = get_option( self::OPTION_KEY, self::default_settings() );
        return wp_parse_args( $opts, self::default_settings() );
    }

    /* ---------------------------------------------------------------------
     * ADMIN — Convención de menú AB Plugins
     * ------------------------------------------------------------------ */

    public function admin_menu() {
        global $admin_page_hooks;

        if ( ! isset( $admin_page_hooks[ self::PARENT_SLUG ] ) ) {
            add_menu_page(
                'AB Plugins', 'AB Plugins', 'manage_options',
                self::PARENT_SLUG, null, 'dashicons-screenoptions', 80.99
            );
        }

        add_submenu_page(
            self::PARENT_SLUG,
            'AB System Info',
            'AB System Info',
            'manage_options',
            self::MENU_SLUG,
            [ $this, 'render_admin_page' ]
        );
    }

    public function handle_save() {
        if ( ! isset( $_POST['ab_system_info_submit'] ) ) return;
        if ( ! current_user_can( 'manage_options' ) )    return;
        if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( $_POST['_wpnonce'], self::NONCE ) ) {
            wp_die( 'Nonce inválido' );
        }

        $new = [];
        foreach ( array_keys( self::get_available_blocks() ) as $k ) {
            $new[ $k ] = isset( $_POST['blocks'][ $k ] ) ? 1 : 0;
        }
        update_option( self::OPTION_KEY, $new );

        add_action( 'admin_notices', function () {
            echo '<div class="notice notice-success is-dismissible"><p>Ajustes guardados.</p></div>';
        } );
    }

    /* ---------------------------------------------------------------------
     * DOWNLOAD HANDLER
     * ------------------------------------------------------------------ */

    public function handle_download() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'No autorizado.' );
        if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( $_POST['_wpnonce'], self::NONCE ) ) {
            wp_die( 'Nonce inválido.' );
        }

        $data = $this->gather_data();
        $md   = $this->render_md( $data );

        $host     = parse_url( home_url(), PHP_URL_HOST );
        $filename = sanitize_file_name( 'AB System Info ' . $host . ' ' . date( 'Y-m-d Hi' ) . '.md' );

        nocache_headers();
        header( 'Content-Type: text/markdown; charset=UTF-8' );
        header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
        header( 'Content-Length: ' . strlen( $md ) );
        echo $md;
        exit;
    }

    /* ---------------------------------------------------------------------
     * ADMIN PAGE
     * ------------------------------------------------------------------ */

    public function render_admin_page() {
        if ( ! current_user_can( 'manage_options' ) ) return;
        $opts = $this->get_settings();

        $show_report = isset( $_POST['ab_system_info_generate'] )
            && isset( $_POST['_wpnonce'] )
            && wp_verify_nonce( $_POST['_wpnonce'], self::NONCE );
        ?>
        <div class="wrap">
            <h1>AB System Info</h1>
            <p>Genera un informe completo del estado de esta web — hosting, PHP, WordPress, plugins, contenidos y archivos de configuración — y lo descarga en formato <strong>Markdown</strong>. Pensado para subirlo a un asistente de IA (Claude, ChatGPT, Gemini) como contexto para diagnosticar problemas, planificar mejoras o documentar la web.</p>

            <p>Casi nadie da toda esta información concentrada en un solo lugar. Este plugin la genera de forma estructurada, sin exponer credenciales ni claves, lista para análisis por IA.</p>

            <h2>Bloques a incluir</h2>
            <form method="post" action="">
                <?php wp_nonce_field( self::NONCE ); ?>

                <p>Marca los bloques que quieras incluir en el informe. Por defecto se incluyen todos.</p>

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">Bloques</th>
                        <td>
                            <?php foreach ( self::get_available_blocks() as $key => $label ) :
                                $checked = ! empty( $opts[ $key ] ); ?>
                                <label style="display:block;margin-bottom:6px;">
                                    <input type="checkbox" name="blocks[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $checked ); ?>>
                                    <strong><?php echo esc_html( $label ); ?></strong>
                                    <?php echo $this->block_description( $key ); ?>
                                </label>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                </table>

                <p>
                    <input type="submit" name="ab_system_info_submit" class="button" value="Guardar selección">
                    <input type="submit" name="ab_system_info_generate" class="button button-primary" value="Generar informe en pantalla" style="margin-left:8px;">
                </p>
            </form>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px;">
                <?php wp_nonce_field( self::NONCE ); ?>
                <input type="hidden" name="action" value="ab_system_info_md">
                <p>
                    <input type="submit" class="button button-primary" value="⬇️ Descargar informe en Markdown">
                    <span style="color:#666;margin-left:12px;">Aplica la selección guardada arriba.</span>
                </p>
            </form>

            <?php if ( $show_report ) :
                $data = $this->gather_data();
                $this->render_html( $data );
            endif; ?>

            <hr>

            <h2>Privacidad y seguridad</h2>
            <p>El informe <strong>nunca</strong> incluye:</p>
            <ul style="list-style:disc;padding-left:1.5em;">
                <li>Contraseñas, claves de autenticación (<code>AUTH_KEY</code>, <code>SECURE_AUTH_KEY</code>, etc.) ni salts.</li>
                <li>Credenciales de base de datos (<code>DB_USER</code>, <code>DB_PASSWORD</code>, <code>DB_HOST</code>).</li>
                <li>Contenido del archivo <code>wp-config.php</code>. Solo se inspeccionan, vía <code>defined()</code>, un conjunto cerrado de constantes operativas (memoria, caché, cron, depuración, revisiones).</li>
                <li>Datos personales de usuarios más allá del nombre público y el login (necesarios para mostrar el conteo de entradas por autor).</li>
            </ul>
            <p>Antes de compartir el informe con una IA o tercero, revísalo igualmente. Eres responsable de su contenido.</p>

            <h2>Sobre el uso con asistentes de IA</h2>
            <p>El archivo <code>.md</code> descargado incluye al principio una <strong>nota para asistentes de IA</strong> pidiéndoles que tengan presentes las recomendaciones detectadas como mejoras pendientes durante la conversación. Funciona con Claude, ChatGPT, Gemini, Copilot y cualquier asistente que acepte archivos como contexto.</p>

            <p style="margin-top:2em;color:#888;font-size:12px;">AB System Info v<?php echo esc_html( self::VERSION ); ?> · <a href="https://github.com/alexborras/ab-system-info" target="_blank" rel="noopener">GitHub</a></p>
        </div>
        <?php
    }

    private function block_description( $key ) {
        $desc = [
            'hosting'         => '— versión PHP, SAPI, OS, MySQL, OPcache, extensiones, variables runtime',
            'wordpress'       => '— versión WP, URL, locale, multisite, permalinks, constantes de wp-config.php (lista blanca)',
            'theme_plugins'   => '— tema activo, plugins activos con versión y autor, MU plugins, categorización',
            'content'         => '— entradas, páginas, CPTs, taxonomías, categorías, etiquetas, autores con contadores',
            'db_cron_files'   => '— tamaño BBDD, tablas no-core, eventos cron + anexos .user.ini / php.ini / .htaccess / robots.txt',
            'woocommerce'     => '— versión WC, modo HPOS, productos, pedidos, clientes, cupones, pagos y envíos (solo si WC está activo)',
            'recommendations' => '— detección automática de problemas (PHP antigua, debug activo, OPcache, etc.)',
        ];
        $t = isset( $desc[ $key ] ) ? $desc[ $key ] : '';
        return $t ? ' <span style="color:#666;font-weight:400;">' . esc_html( $t ) . '</span>' : '';
    }

    /* =====================================================================
     * DATA COLLECTION
     * ================================================================== */

    private function gather_data() {
        global $wp_version, $wpdb;
        $opts = $this->get_settings();
        $data = [ '_opts' => $opts ];

        /* --- Identidad del sitio (siempre, es la cabecera) --- */
        $data['site'] = [
            'name'         => get_bloginfo( 'name' ),
            'description'  => get_bloginfo( 'description' ),
            'url'          => home_url(),
            'admin_email'  => get_option( 'admin_email' ),
            'locale'       => get_locale(),
            'timezone'     => get_option( 'timezone_string' ) ?: ( 'UTC' . get_option( 'gmt_offset' ) ),
            'multisite'    => is_multisite() ? 'sí' : 'no',
            'public'       => get_option( 'blog_public' ) ? 'sí (indexable)' : 'NO (bloqueada a buscadores)',
            'permalinks'   => get_option( 'permalink_structure' ) ?: '(plain — no recomendado)',
            'generated_at' => current_time( 'Y-m-d H:i:s' ),
        ];

        /* --- 1. Hosting y PHP --- */
        if ( ! empty( $opts['hosting'] ) ) {
            $data['system'] = [
                'php_version'       => PHP_VERSION,
                'php_sapi'          => php_sapi_name(),
                'os'                => php_uname( 's' ) . ' ' . php_uname( 'r' ) . ' (' . php_uname( 'm' ) . ')',
                'server_software'   => isset( $_SERVER['SERVER_SOFTWARE'] ) ? $_SERVER['SERVER_SOFTWARE'] : '?',
                'document_root'     => isset( $_SERVER['DOCUMENT_ROOT'] ) ? $_SERVER['DOCUMENT_ROOT'] : ABSPATH,
                'mysql_version'     => $wpdb->db_version(),
                'mysql_server_info' => function_exists( 'mysqli_get_server_info' ) && $wpdb->dbh ? @mysqli_get_server_info( $wpdb->dbh ) : '?',
            ];
            $data['php'] = [
                'memory_limit'           => ini_get( 'memory_limit' ),
                'memory_limit_bytes'     => $this->parse_size( ini_get( 'memory_limit' ) ),
                'post_max_size'          => ini_get( 'post_max_size' ),
                'upload_max_filesize'    => ini_get( 'upload_max_filesize' ),
                'max_execution_time'     => ini_get( 'max_execution_time' ),
                'max_input_time'         => ini_get( 'max_input_time' ),
                'max_input_vars'         => ini_get( 'max_input_vars' ),
                'default_socket_timeout' => ini_get( 'default_socket_timeout' ),
                'realpath_cache_size'    => ini_get( 'realpath_cache_size' ),
                'realpath_cache_ttl'     => ini_get( 'realpath_cache_ttl' ),
                'allow_url_fopen'        => ini_get( 'allow_url_fopen' ) ? 'On' : 'Off',
                'display_errors'         => ini_get( 'display_errors' ) ? 'On' : 'Off',
                'log_errors'             => ini_get( 'log_errors' ) ? 'On' : 'Off',
            ];
            $data['opcache']    = $this->get_opcache_info();
            $data['extensions'] = $this->get_relevant_extensions();
        }

        /* --- 2. WordPress y configuración (constantes seguras) --- */
        if ( ! empty( $opts['wordpress'] ) ) {
            $data['wordpress'] = [
                'version'       => $wp_version,
                'table_prefix'  => $wpdb->prefix,
                'absolute_path' => ABSPATH,
                'db_charset'    => defined( 'DB_CHARSET' ) ? DB_CHARSET : '?',
                'db_collate'    => defined( 'DB_COLLATE' ) ? ( DB_COLLATE ?: '(default)' ) : '(no definido)',
            ];
            $data['wp_constants'] = $this->get_safe_constants();
        }

        /* --- 3. Tema y plugins --- */
        if ( ! empty( $opts['theme_plugins'] ) ) {
            $theme  = wp_get_theme();
            $parent = $theme->parent();
            $data['theme'] = [
                'name'       => $theme->get( 'Name' ),
                'version'    => $theme->get( 'Version' ),
                'author'     => wp_strip_all_tags( $theme->get( 'Author' ) ),
                'template'   => $theme->get_template(),
                'stylesheet' => $theme->get_stylesheet(),
                'is_child'   => $parent ? 'sí' : 'no',
                'parent'     => $parent ? $parent->get( 'Name' ) . ' v' . $parent->get( 'Version' ) : '',
            ];
            $data['plugins']    = $this->get_active_plugins();
            $data['mu_plugins'] = $this->get_mu_plugins();
            $data['features']   = [
                'multilingual' => $this->detect_multilingual( $data['plugins'] ),
                'security'     => $this->detect_security( $data['plugins'] ),
                'cache'        => $this->detect_cache( $data['plugins'] ),
                'seo'          => $this->detect_seo( $data['plugins'] ),
                'page_builder' => $this->detect_builder( $data['plugins'], $data['theme'] ),
            ];
        }

        /* --- 4. Contenidos --- */
        if ( ! empty( $opts['content'] ) ) {
            $post_count    = wp_count_posts( 'post' );
            $page_count    = wp_count_posts( 'page' );
            $attach_count  = wp_count_posts( 'attachment' );
            $comments      = wp_count_comments();
            $users         = count_users();
            $data['content'] = [
                'posts_published'   => isset( $post_count->publish ) ? (int) $post_count->publish : 0,
                'posts_drafts'      => isset( $post_count->draft ) ? (int) $post_count->draft : 0,
                'pages_published'   => isset( $page_count->publish ) ? (int) $page_count->publish : 0,
                'attachments'       => isset( $attach_count->inherit ) ? (int) $attach_count->inherit : 0,
                'comments_approved' => isset( $comments->approved ) ? (int) $comments->approved : 0,
                'comments_pending'  => isset( $comments->moderated ) ? (int) $comments->moderated : 0,
                'comments_spam'     => isset( $comments->spam ) ? (int) $comments->spam : 0,
                'users_total'       => isset( $users['total_users'] ) ? (int) $users['total_users'] : 0,
                'users_by_role'     => isset( $users['avail_roles'] ) ? $users['avail_roles'] : [],
            ];

            $cpts = get_post_types( [ '_builtin' => false ], 'objects' );
            $data['cpts'] = [];
            foreach ( $cpts as $slug => $obj ) {
                $cnt = wp_count_posts( $slug );
                $data['cpts'][] = [
                    'slug'        => $slug,
                    'label'       => $obj->labels->name,
                    'public'      => $obj->public ? 'sí' : 'no',
                    'has_archive' => $obj->has_archive ? 'sí' : 'no',
                    'published'   => isset( $cnt->publish ) ? (int) $cnt->publish : 0,
                ];
            }

            $taxs = get_taxonomies( [ '_builtin' => false ], 'objects' );
            $data['taxonomies'] = [];
            foreach ( $taxs as $slug => $obj ) {
                $terms_count = wp_count_terms( [ 'taxonomy' => $slug, 'hide_empty' => false ] );
                $data['taxonomies'][] = [
                    'slug'        => $slug,
                    'label'       => $obj->labels->name,
                    'object_type' => implode( ', ', (array) $obj->object_type ),
                    'terms'       => is_wp_error( $terms_count ) ? 0 : (int) $terms_count,
                ];
            }

            $data['categories'] = [];
            $cats = get_categories( [ 'hide_empty' => false, 'orderby' => 'count', 'order' => 'DESC' ] );
            if ( ! is_wp_error( $cats ) ) {
                foreach ( $cats as $c ) {
                    $data['categories'][] = [ 'name' => $c->name, 'slug' => $c->slug, 'count' => (int) $c->count ];
                }
            }

            $data['tags'] = [];
            $tags = get_tags( [ 'hide_empty' => false, 'orderby' => 'count', 'order' => 'DESC' ] );
            if ( ! is_wp_error( $tags ) ) {
                foreach ( $tags as $t ) {
                    $data['tags'][] = [ 'name' => $t->name, 'slug' => $t->slug, 'count' => (int) $t->count ];
                }
            }

            $data['authors'] = [];
            $all_users = get_users( [ 'fields' => [ 'ID', 'display_name', 'user_login' ] ] );
            if ( ! empty( $all_users ) ) {
                $ids    = wp_list_pluck( $all_users, 'ID' );
                $counts = count_many_users_posts( $ids, 'post', false );
                foreach ( $all_users as $u ) {
                    $n = isset( $counts[ $u->ID ] ) ? (int) $counts[ $u->ID ] : 0;
                    if ( $n > 0 ) {
                        $data['authors'][] = [ 'name' => $u->display_name, 'login' => $u->user_login, 'count' => $n ];
                    }
                }
                usort( $data['authors'], function ( $a, $b ) { return $b['count'] - $a['count']; } );
            }
        }

        /* --- 5. BBDD, cron y archivos --- */
        if ( ! empty( $opts['db_cron_files'] ) ) {
            $data['db']   = $this->get_db_info();
            $data['cron'] = $this->get_cron_events();
            $uploads = wp_get_upload_dir();
            $data['disk'] = [
                'uploads_path'       => $uploads['basedir'],
                'uploads_free_bytes' => @disk_free_space( $uploads['basedir'] ),
                'uploads_writable'   => is_writable( $uploads['basedir'] ) ? 'sí' : 'no',
            ];
            $data['files'] = [
                'user_ini' => $this->read_safe( ABSPATH . '.user.ini' ),
                'php_ini'  => $this->read_safe( ABSPATH . 'php.ini' ),
                'htaccess' => $this->read_safe( ABSPATH . '.htaccess' ),
                'robots'   => $this->read_safe( ABSPATH . 'robots.txt' ),
            ];
        }

        /* --- 6. WooCommerce (solo si está activo y bloque marcado) --- */
        if ( self::is_woocommerce_active() && ! empty( $opts['woocommerce'] ) ) {
            $data['woocommerce'] = $this->get_woocommerce_info();
        }

        /* --- 7. Recomendaciones automáticas --- */
        if ( ! empty( $opts['recommendations'] ) ) {
            $data['recommendations'] = $this->compute_recommendations( $data );
        }

        return $data;
    }

    private function get_safe_constants() {
        $out = [];
        foreach ( self::SAFE_CONSTANTS as $c ) {
            if ( defined( $c ) ) {
                $v = constant( $c );
                if ( is_bool( $v ) )   $v = $v ? 'true' : 'false';
                elseif ( is_null( $v ) ) $v = 'null';
                else $v = (string) $v;
                $out[ $c ] = $v;
            } else {
                $out[ $c ] = '(no definida)';
            }
        }
        return $out;
    }

    private function get_relevant_extensions() {
        $relevant = [ 'curl', 'gd', 'imagick', 'zip', 'mbstring', 'xml', 'json', 'intl', 'openssl', 'mysqli', 'fileinfo', 'dom', 'simplexml', 'exif', 'iconv', 'zlib', 'opcache' ];
        $out = [];
        foreach ( $relevant as $e ) $out[ $e ] = extension_loaded( $e );
        return $out;
    }

    private function get_opcache_info() {
        $loaded      = extension_loaded( 'Zend OPcache' ) || extension_loaded( 'opcache' );
        $enabled_ini = (bool) ini_get( 'opcache.enable' );
        $restrict    = ini_get( 'opcache.restrict_api' );

        if ( ! $loaded )      return [ 'enabled' => false, 'reason' => 'extensión OPcache no cargada en PHP' ];
        if ( ! $enabled_ini ) return [ 'enabled' => false, 'reason' => 'opcache.enable = 0 (desactivado en runtime)' ];

        $status = function_exists( 'opcache_get_status' ) ? @opcache_get_status( false ) : false;
        $config = function_exists( 'opcache_get_configuration' ) ? @opcache_get_configuration() : null;

        if ( ! $status ) {
            $reason = $restrict ? 'opcache.restrict_api = ' . $restrict . ' (habitual en shared hosting)' : 'opcache_get_status restringido';
            return [
                'enabled'               => true,
                'stats_available'       => false,
                'note'                  => 'OPcache activo. Stats no accesibles desde este script: ' . $reason . '.',
                'memory_total'          => isset( $config['directives']['opcache.memory_consumption'] ) ? $this->format_bytes( $config['directives']['opcache.memory_consumption'] ) : '?',
                'max_accelerated_files' => isset( $config['directives']['opcache.max_accelerated_files'] ) ? (int) $config['directives']['opcache.max_accelerated_files'] : '?',
                'revalidate_freq'       => isset( $config['directives']['opcache.revalidate_freq'] ) ? (int) $config['directives']['opcache.revalidate_freq'] . 's' : '?',
            ];
        }

        $mem = isset( $status['memory_usage'] ) ? $status['memory_usage'] : [];
        $st  = isset( $status['opcache_statistics'] ) ? $status['opcache_statistics'] : [];
        return [
            'enabled'         => ! empty( $status['opcache_enabled'] ),
            'stats_available' => true,
            'memory_used'     => isset( $mem['used_memory'] ) ? $this->format_bytes( $mem['used_memory'] ) : '?',
            'memory_free'     => isset( $mem['free_memory'] ) ? $this->format_bytes( $mem['free_memory'] ) : '?',
            'memory_total'    => isset( $config['directives']['opcache.memory_consumption'] ) ? $this->format_bytes( $config['directives']['opcache.memory_consumption'] ) : '?',
            'cached_scripts'  => isset( $st['num_cached_scripts'] ) ? (int) $st['num_cached_scripts'] : 0,
            'hits'            => isset( $st['hits'] ) ? (int) $st['hits'] : 0,
            'misses'          => isset( $st['misses'] ) ? (int) $st['misses'] : 0,
            'hit_rate'        => isset( $st['opcache_hit_rate'] ) ? round( $st['opcache_hit_rate'], 2 ) . '%' : '?',
        ];
    }

    private function get_active_plugins() {
        if ( ! function_exists( 'get_plugins' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $all    = get_plugins();
        $active = (array) get_option( 'active_plugins', [] );
        if ( is_multisite() ) {
            $network = (array) get_site_option( 'active_sitewide_plugins', [] );
            $active  = array_unique( array_merge( $active, array_keys( $network ) ) );
        }
        $list = [];
        foreach ( $active as $f ) {
            if ( isset( $all[ $f ] ) ) {
                $list[] = [
                    'name'    => $all[ $f ]['Name'],
                    'version' => $all[ $f ]['Version'],
                    'author'  => wp_strip_all_tags( $all[ $f ]['Author'] ),
                    'file'    => $f,
                ];
            }
        }
        usort( $list, function ( $a, $b ) { return strcasecmp( $a['name'], $b['name'] ); } );
        return $list;
    }

    private function get_mu_plugins() {
        if ( ! function_exists( 'get_mu_plugins' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $mu = get_mu_plugins();
        $out = [];
        foreach ( $mu as $f => $p ) {
            $out[] = [ 'name' => $p['Name'], 'version' => $p['Version'], 'file' => $f ];
        }
        return $out;
    }

    private function get_db_info() {
        global $wpdb;
        $tables = $wpdb->get_results( 'SHOW TABLE STATUS', ARRAY_A );
        if ( ! is_array( $tables ) ) return [ 'total_size_bytes' => 0, 'tables_count' => 0, 'custom_tables' => [] ];

        $core    = [ 'commentmeta', 'comments', 'links', 'options', 'postmeta', 'posts', 'term_relationships', 'term_taxonomy', 'termmeta', 'terms', 'usermeta', 'users' ];
        $prefix  = $wpdb->prefix;
        $total   = 0;
        $custom  = [];

        foreach ( $tables as $t ) {
            $size  = (int) $t['Data_length'] + (int) $t['Index_length'];
            $total += $size;
            $name_no_prefix = $prefix && 0 === strpos( $t['Name'], $prefix ) ? substr( $t['Name'], strlen( $prefix ) ) : $t['Name'];
            $is_core = in_array( $name_no_prefix, $core, true ) || preg_match( '/^\d+_(' . implode( '|', $core ) . ')$/', $name_no_prefix );
            if ( ! $is_core ) {
                $custom[] = [ 'name' => $t['Name'], 'rows' => (int) $t['Rows'], 'size' => $size ];
            }
        }
        usort( $custom, function ( $a, $b ) { return $b['size'] - $a['size']; } );
        return [ 'total_size_bytes' => $total, 'tables_count' => count( $tables ), 'custom_tables' => $custom ];
    }

    private function get_cron_events() {
        $events = _get_cron_array();
        if ( empty( $events ) ) return [];
        $out = [];
        foreach ( $events as $ts => $hooks ) {
            foreach ( $hooks as $hook => $items ) {
                foreach ( $items as $item ) {
                    $out[] = [
                        'next_run' => date( 'Y-m-d H:i', $ts ),
                        'hook'     => $hook,
                        'schedule' => isset( $item['schedule'] ) && $item['schedule'] ? $item['schedule'] : 'single',
                    ];
                }
            }
        }
        return $out;
    }

    private function detect_multilingual( $plugins ) {
        foreach ( $plugins as $p ) {
            $n = strtolower( $p['file'] );
            if ( strpos( $n, 'polylang' )       !== false ) return 'Polylang';
            if ( strpos( $n, 'sitepress' )      !== false ) return 'WPML';
            if ( strpos( $n, 'translatepress' ) !== false ) return 'TranslatePress';
            if ( strpos( $n, 'weglot' )         !== false ) return 'Weglot';
            if ( strpos( $n, 'gtranslate' )     !== false ) return 'GTranslate';
        }
        return 'no detectado';
    }

    private function detect_security( $plugins ) {
        foreach ( $plugins as $p ) {
            $n = strtolower( $p['file'] );
            if ( strpos( $n, 'wordfence' ) !== false ) return 'Wordfence';
            if ( strpos( $n, 'sucuri' )    !== false ) return 'Sucuri';
            if ( strpos( $n, 'ithemes-security' ) !== false || strpos( $n, 'better-wp-security' ) !== false ) return 'Solid Security';
            if ( strpos( $n, 'all-in-one-wp-security' ) !== false ) return 'AIOS';
        }
        return 'no detectado';
    }

    private function detect_cache( $plugins ) {
        $found = [];
        foreach ( $plugins as $p ) {
            $n = strtolower( $p['file'] );
            if ( strpos( $n, 'wp-super-cache' )   !== false ) $found[] = 'WP Super Cache';
            if ( strpos( $n, 'w3-total-cache' )   !== false ) $found[] = 'W3 Total Cache';
            if ( strpos( $n, 'wp-rocket' )        !== false ) $found[] = 'WP Rocket';
            if ( strpos( $n, 'litespeed-cache' )  !== false ) $found[] = 'LiteSpeed Cache';
            if ( strpos( $n, 'wp-fastest-cache' ) !== false ) $found[] = 'WP Fastest Cache';
            if ( strpos( $n, 'autoptimize' )      !== false ) $found[] = 'Autoptimize';
        }
        return $found ? implode( ', ', $found ) : 'no detectado';
    }

    private function detect_seo( $plugins ) {
        foreach ( $plugins as $p ) {
            $n = strtolower( $p['file'] );
            if ( strpos( $n, 'wordpress-seo' )    !== false ) return 'Yoast SEO';
            if ( strpos( $n, 'seo-by-rank-math' ) !== false ) return 'Rank Math';
            if ( strpos( $n, 'all-in-one-seo' )   !== false ) return 'AIOSEO';
            if ( strpos( $n, 'seopress' )         !== false ) return 'SEOPress';
        }
        return 'no detectado';
    }

    private function detect_builder( $plugins, $theme ) {
        $found = [];
        foreach ( $plugins as $p ) {
            $n = strtolower( $p['file'] );
            if ( strpos( $n, 'elementor' )      !== false && strpos( $n, 'elementor-pro' ) === false ) $found[] = 'Elementor';
            if ( strpos( $n, 'elementor-pro' )  !== false ) $found[] = 'Elementor Pro';
            if ( strpos( $n, 'js_composer' )    !== false ) $found[] = 'WPBakery';
            if ( strpos( $n, 'beaver-builder' ) !== false ) $found[] = 'Beaver Builder';
            if ( strpos( $n, 'divi-builder' )   !== false ) $found[] = 'Divi Builder';
        }
        if ( 'Divi'  === $theme['template'] ) $found[] = 'Divi (tema)';
        if ( 'Avada' === $theme['template'] ) $found[] = 'Avada (Fusion Builder)';
        return $found ? implode( ', ', array_unique( $found ) ) : 'no detectado';
    }

    private function read_safe( $path ) {
        if ( ! file_exists( $path ) )    return [ 'exists' => false, 'path' => $path, 'content' => '', 'size' => 0 ];
        if ( ! is_readable( $path ) )    return [ 'exists' => true,  'path' => $path, 'content' => '(no legible — permisos)', 'size' => filesize( $path ) ];
        $content = file_get_contents( $path );
        if ( false === $content ) $content = '(error al leer)';
        if ( ! mb_check_encoding( $content, 'UTF-8' ) ) {
            $content = mb_convert_encoding( $content, 'UTF-8', 'auto' );
        }
        return [ 'exists' => true, 'path' => $path, 'content' => $content, 'size' => strlen( $content ) ];
    }

    /* =====================================================================
     * WOOCOMMERCE DATA
     * ================================================================== */

    /**
     * Recolecta información de WooCommerce. Solo se llama si class_exists('WooCommerce').
     * Datos seleccionados para diagnóstico con IA: nada de datos personales de clientes,
     * solo conteos y configuración.
     */
    private function get_woocommerce_info() {
        global $wpdb;
        $info = [];

        // --- Versión y core ---
        $info['version']      = defined( 'WC_VERSION' ) ? WC_VERSION : ( defined( 'WC_PLUGIN_FILE' ) ? '?' : 'desconocida' );
        $info['db_version']   = get_option( 'woocommerce_db_version', '?' );
        $info['installed_at'] = get_option( 'woocommerce_admin_install_timestamp' );
        if ( $info['installed_at'] ) {
            $info['installed_at'] = date( 'Y-m-d', (int) $info['installed_at'] );
        } else {
            $info['installed_at'] = 'desconocida';
        }

        // --- Configuración de la tienda ---
        $info['currency']     = get_option( 'woocommerce_currency', '?' );
        $info['country']      = get_option( 'woocommerce_default_country', '?' );
        $info['weight_unit']  = get_option( 'woocommerce_weight_unit', '?' );
        $info['dimension_unit'] = get_option( 'woocommerce_dimension_unit', '?' );

        // --- HPOS (High-Performance Order Storage) — crítico desde WC 8.0 ---
        $info['hpos_enabled'] = 'desconocido';
        if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) ) {
            $info['hpos_enabled'] = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'sí (HPOS activo)' : 'no (usando wp_posts)';
            if ( method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'is_custom_order_tables_in_sync' ) ) {
                $info['hpos_in_sync'] = \Automattic\WooCommerce\Utilities\OrderUtil::is_custom_order_tables_in_sync() ? 'sí' : 'NO (revisar sincronización)';
            }
        } else {
            $info['hpos_enabled'] = 'no aplicable (WC anterior a 7.1)';
        }

        // --- Páginas de la tienda ---
        $info['pages'] = [
            'shop'     => get_option( 'woocommerce_shop_page_id' ),
            'cart'     => get_option( 'woocommerce_cart_page_id' ),
            'checkout' => get_option( 'woocommerce_checkout_page_id' ),
            'account'  => get_option( 'woocommerce_myaccount_page_id' ),
            'terms'    => get_option( 'woocommerce_terms_page_id' ),
        ];

        // --- Productos: conteos por tipo y estado ---
        // Total publicados (cualquier tipo)
        $cnt = wp_count_posts( 'product' );
        $info['products_published'] = isset( $cnt->publish ) ? (int) $cnt->publish : 0;
        $info['products_drafts']    = isset( $cnt->draft )   ? (int) $cnt->draft   : 0;
        $info['products_private']   = isset( $cnt->private ) ? (int) $cnt->private : 0;

        // Por tipo de producto (taxonomía product_type)
        $info['products_by_type'] = [];
        $types = get_terms( [ 'taxonomy' => 'product_type', 'hide_empty' => false ] );
        if ( ! is_wp_error( $types ) ) {
            foreach ( $types as $t ) {
                $info['products_by_type'][] = [
                    'type'  => $t->name,
                    'slug'  => $t->slug,
                    'count' => (int) $t->count,
                ];
            }
        }

        // Variaciones (product_variation es CPT separado)
        $var_cnt = wp_count_posts( 'product_variation' );
        $info['variations'] = isset( $var_cnt->publish ) ? (int) $var_cnt->publish : 0;

        // Categorías y etiquetas de producto
        $cat_cnt = wp_count_terms( [ 'taxonomy' => 'product_cat',   'hide_empty' => false ] );
        $tag_cnt = wp_count_terms( [ 'taxonomy' => 'product_tag',   'hide_empty' => false ] );
        $info['product_categories'] = is_wp_error( $cat_cnt ) ? 0 : (int) $cat_cnt;
        $info['product_tags']       = is_wp_error( $tag_cnt ) ? 0 : (int) $tag_cnt;

        // Atributos globales
        $info['global_attributes'] = 0;
        if ( function_exists( 'wc_get_attribute_taxonomies' ) ) {
            $attrs = wc_get_attribute_taxonomies();
            $info['global_attributes'] = is_array( $attrs ) ? count( $attrs ) : 0;
        }

        // --- Pedidos: conteos por estado ---
        // Compatible con HPOS y wp_posts. wc_get_order_statuses devuelve los estados nativos.
        $info['orders_by_status'] = [];
        $info['orders_total']     = 0;
        if ( function_exists( 'wc_get_order_statuses' ) && function_exists( 'wc_orders_count' ) ) {
            foreach ( wc_get_order_statuses() as $status_key => $status_label ) {
                $n = (int) wc_orders_count( str_replace( 'wc-', '', $status_key ) );
                $info['orders_by_status'][] = [
                    'status' => $status_label,
                    'key'    => $status_key,
                    'count'  => $n,
                ];
                $info['orders_total'] += $n;
            }
        }

        // --- Clientes (usuarios con rol customer) ---
        $customers = count_users();
        $info['customers'] = isset( $customers['avail_roles']['customer'] ) ? (int) $customers['avail_roles']['customer'] : 0;
        // Clientes guest (pedidos sin user_id) — solo aproximado vía wp_posts si no HPOS
        $info['guest_orders_supported'] = 'yes' === get_option( 'woocommerce_enable_guest_checkout', 'yes' ) ? 'sí' : 'no';

        // --- Cupones ---
        $coupon_cnt = wp_count_posts( 'shop_coupon' );
        $info['coupons_active']   = isset( $coupon_cnt->publish ) ? (int) $coupon_cnt->publish : 0;
        $info['coupons_enabled']  = 'yes' === get_option( 'woocommerce_enable_coupons', 'yes' ) ? 'sí' : 'no';

        // --- Métodos de pago ---
        $info['payment_gateways'] = [];
        if ( function_exists( 'WC' ) && WC()->payment_gateways ) {
            $gateways = WC()->payment_gateways->payment_gateways();
            foreach ( $gateways as $id => $gw ) {
                $info['payment_gateways'][] = [
                    'id'      => $id,
                    'title'   => $gw->title,
                    'enabled' => ( 'yes' === $gw->enabled ) ? 'sí' : 'no',
                ];
            }
        }

        // --- Métodos de envío (zonas + métodos activos por zona) ---
        $info['shipping_zones'] = [];
        if ( class_exists( 'WC_Shipping_Zones' ) ) {
            $zones = \WC_Shipping_Zones::get_zones();
            foreach ( $zones as $z ) {
                $methods = [];
                if ( isset( $z['shipping_methods'] ) && is_array( $z['shipping_methods'] ) ) {
                    foreach ( $z['shipping_methods'] as $m ) {
                        $methods[] = $m->title . ( 'yes' === $m->enabled ? '' : ' (deshabilitado)' );
                    }
                }
                $info['shipping_zones'][] = [
                    'name'    => isset( $z['zone_name'] ) ? $z['zone_name'] : '?',
                    'methods' => $methods,
                ];
            }
            // Zona "Resto del mundo" (zona 0)
            $rest_zone = new \WC_Shipping_Zone( 0 );
            $rest_methods = [];
            foreach ( $rest_zone->get_shipping_methods() as $m ) {
                $rest_methods[] = $m->title . ( 'yes' === $m->enabled ? '' : ' (deshabilitado)' );
            }
            if ( ! empty( $rest_methods ) ) {
                $info['shipping_zones'][] = [
                    'name'    => 'Resto del mundo',
                    'methods' => $rest_methods,
                ];
            }
        }

        // --- Reseñas habilitadas ---
        $info['reviews_enabled'] = 'open' === get_option( 'default_comment_status' ) && 'yes' === get_option( 'woocommerce_enable_reviews', 'yes' ) ? 'sí' : 'no';

        // --- Action Scheduler (sistema de cron interno de WC) ---
        $info['action_scheduler'] = $this->get_action_scheduler_stats();

        // --- Plantillas WC override en el tema (problema clásico) ---
        $info['template_overrides'] = $this->get_wc_template_overrides();

        return $info;
    }

    /**
     * Estadísticas del Action Scheduler. Útil para detectar tiendas con backlog
     * (pedidos pendientes de procesar, emails sin enviar, etc.)
     */
    private function get_action_scheduler_stats() {
        global $wpdb;
        $table = $wpdb->prefix . 'actionscheduler_actions';
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( $table !== $exists ) {
            return [ 'available' => false ];
        }

        $stats = [ 'available' => true ];
        $rows  = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$table} GROUP BY status", ARRAY_A );
        $stats['by_status'] = [];
        foreach ( $rows as $r ) {
            $stats['by_status'][ $r['status'] ] = (int) $r['n'];
        }
        // Backlog: acciones pendientes con scheduled_date anterior a ahora (deberían haberse ejecutado ya)
        $stats['backlog'] = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE status = %s AND scheduled_date_gmt < %s",
            'pending', current_time( 'mysql', 1 )
        ) );
        return $stats;
    }

    /**
     * Detecta plantillas WC sobreescritas en el tema activo. Cuando un tema
     * tiene templates antiguos, suele romper checkout o mostrar avisos en WC.
     */
    private function get_wc_template_overrides() {
        $out = [ 'count' => 0, 'paths' => [] ];
        $theme_path = get_stylesheet_directory();
        $candidates = [
            $theme_path . '/woocommerce',
            $theme_path . '/templates/woocommerce',
        ];
        foreach ( $candidates as $base ) {
            if ( ! is_dir( $base ) ) continue;
            $rii = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, RecursiveDirectoryIterator::SKIP_DOTS ) );
            foreach ( $rii as $file ) {
                if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
                    $out['count']++;
                    if ( count( $out['paths'] ) < 30 ) {
                        $out['paths'][] = str_replace( $theme_path . '/', '', $file->getPathname() );
                    }
                }
            }
        }
        return $out;
    }

    /* =====================================================================
     * RECOMMENDATIONS
     * ================================================================== */

    private function compute_recommendations( $data ) {
        $rec = [];

        // Solo evaluamos lo que está disponible (los bloques no incluidos no generan recs)
        if ( isset( $data['system'] ) && version_compare( $data['system']['php_version'], '8.1', '<' ) ) {
            $rec[] = [ 'level' => 'WARN', 'msg' => 'PHP ' . $data['system']['php_version'] . ' está por debajo de 8.1. Recomendable actualizar a PHP 8.1+ por rendimiento y soporte oficial.' ];
        }

        if ( isset( $data['php'] ) ) {
            $mb = $data['php']['memory_limit_bytes'];
            if ( $mb > 0 && $mb < 256 * 1024 * 1024 ) {
                $rec[] = [ 'level' => 'WARN', 'msg' => 'memory_limit = ' . $data['php']['memory_limit'] . '. Recomendado mínimo 256M para WordPress moderno con varios plugins.' ];
            }
            $met = (int) $data['php']['max_execution_time'];
            if ( $met > 0 && $met < 60 ) {
                $rec[] = [ 'level' => 'INFO', 'msg' => 'max_execution_time = ' . $met . 's. Para tareas pesadas (importaciones, cron) puede quedarse corto. 120-300s es lo habitual.' ];
            }
            $miv = (int) $data['php']['max_input_vars'];
            if ( $miv > 0 && $miv < 3000 ) {
                $rec[] = [ 'level' => 'INFO', 'msg' => 'max_input_vars = ' . $miv . '. Recomendado 3000 para formularios complejos y page builders (Elementor, WPBakery).' ];
            }
        }

        if ( isset( $data['opcache'] ) && empty( $data['opcache']['enabled'] ) ) {
            $reason = isset( $data['opcache']['reason'] ) ? ' (' . $data['opcache']['reason'] . ')' : '';
            $rec[]  = [ 'level' => 'WARN', 'msg' => 'OPcache no activo' . $reason . '. Es la optimización PHP de mayor impacto en WordPress. En shared hosting con restricciones puede activarse vía .user.ini con file_cache_only=1.' ];
        }

        if ( isset( $data['wp_constants'] ) ) {
            $c = $data['wp_constants'];
            if ( 'true' === $c['WP_DEBUG'] ) {
                $rec[] = [ 'level' => 'WARN', 'msg' => 'WP_DEBUG = true. En producción debe estar a false (puede exponer información sensible y degrada rendimiento).' ];
            }
            if ( 'true' === $c['WP_DEBUG'] && 'true' === $c['WP_DEBUG_DISPLAY'] ) {
                $rec[] = [ 'level' => 'WARN', 'msg' => 'WP_DEBUG_DISPLAY = true con WP_DEBUG activo: los errores se muestran a los visitantes. Definir false en wp-config.php.' ];
            }
            if ( 'true' !== $c['DISALLOW_FILE_EDIT'] ) {
                $rec[] = [ 'level' => 'INFO', 'msg' => 'DISALLOW_FILE_EDIT no está activo. Recomendado: define(\'DISALLOW_FILE_EDIT\', true); en wp-config.php para evitar edición de plugins/temas desde el admin.' ];
            }
            if ( '(no definida)' === $c['WP_POST_REVISIONS'] ) {
                $rec[] = [ 'level' => 'INFO', 'msg' => 'WP_POST_REVISIONS no definido. Sugerido: define(\'WP_POST_REVISIONS\', 5); para evitar inflado de wp_posts.' ];
            }
        }

        if ( false !== strpos( $data['site']['public'], 'NO' ) ) {
            $rec[] = [ 'level' => 'ERROR', 'msg' => 'La opción "Disuadir a buscadores" está ACTIVA. La web NO se está indexando. Revisar Ajustes → Lectura.' ];
        }
        if ( false !== strpos( $data['site']['permalinks'], 'plain' ) ) {
            $rec[] = [ 'level' => 'WARN', 'msg' => 'Permalinks en formato plain (?p=123). Cambiar a "Nombre de la entrada" para SEO.' ];
        }

        if ( isset( $data['features'] ) && 'no detectado' === $data['features']['security'] ) {
            $rec[] = [ 'level' => 'INFO', 'msg' => 'No se detecta plugin de seguridad (Wordfence, Sucuri, Solid Security, AIOS). Considerar uno para hardening básico y monitorización.' ];
        }

        if ( isset( $data['files'] ) ) {
            if ( ! $data['files']['htaccess']['exists'] ) {
                $rec[] = [ 'level' => 'INFO', 'msg' => '.htaccess no existe en la raíz. Si el servidor es Apache/LiteSpeed, permalinks bonitos pueden no funcionar correctamente.' ];
            }
        }

        if ( isset( $data['plugins'] ) && count( $data['plugins'] ) > 30 ) {
            $rec[] = [ 'level' => 'INFO', 'msg' => count( $data['plugins'] ) . ' plugins activos. Por encima de 30 conviene revisar si hay duplicidades o desactivar los no esenciales.' ];
        }

        if ( isset( $data['disk']['uploads_free_bytes'] ) && $data['disk']['uploads_free_bytes'] && $data['disk']['uploads_free_bytes'] < 100 * 1024 * 1024 ) {
            $rec[] = [ 'level' => 'WARN', 'msg' => 'Espacio libre en uploads inferior a 100 MB (' . $this->format_bytes( $data['disk']['uploads_free_bytes'] ) . '). Riesgo de fallo en subidas y backups.' ];
        }

        if ( isset( $data['mu_plugins'] ) && ! empty( $data['mu_plugins'] ) ) {
            $names = array_map( function ( $p ) { return $p['name']; }, $data['mu_plugins'] );
            $rec[] = [ 'level' => 'INFO', 'msg' => 'Hay ' . count( $names ) . ' Must-Use plugin(s): ' . implode( ', ', $names ) . '. Revisar si proceden del hosting o son residuos de una migración.' ];
        }

        // WooCommerce — recomendaciones específicas
        if ( isset( $data['woocommerce'] ) ) {
            $wc = $data['woocommerce'];

            // HPOS no activo en versión moderna de WC
            if ( isset( $wc['hpos_enabled'] ) && false !== strpos( $wc['hpos_enabled'], 'no (usando wp_posts)' ) ) {
                $rec[] = [ 'level' => 'INFO', 'msg' => 'WooCommerce HPOS (High-Performance Order Storage) NO está activo. En tiendas con muchos pedidos, activar HPOS mejora significativamente el rendimiento del admin. Ajustes en WooCommerce → Ajustes → Avanzado → Funciones.' ];
            }
            // HPOS desincronizado
            if ( isset( $wc['hpos_in_sync'] ) && false !== strpos( $wc['hpos_in_sync'], 'NO' ) ) {
                $rec[] = [ 'level' => 'WARN', 'msg' => 'Tablas HPOS de WooCommerce desincronizadas con wp_posts. Riesgo de datos inconsistentes. Revisar en WooCommerce → Estado → Herramientas.' ];
            }
            // Action Scheduler con backlog
            if ( isset( $wc['action_scheduler']['backlog'] ) && $wc['action_scheduler']['backlog'] > 100 ) {
                $rec[] = [ 'level' => 'WARN', 'msg' => 'Action Scheduler de WooCommerce tiene ' . $wc['action_scheduler']['backlog'] . ' acciones pendientes vencidas. Indica que el cron no se está ejecutando bien o que hay un cuello de botella. Revisar WooCommerce → Estado → Acciones programadas.' ];
            }
            // Action Scheduler con failed
            if ( isset( $wc['action_scheduler']['by_status']['failed'] ) && $wc['action_scheduler']['by_status']['failed'] > 50 ) {
                $rec[] = [ 'level' => 'WARN', 'msg' => 'Action Scheduler tiene ' . $wc['action_scheduler']['by_status']['failed'] . ' acciones fallidas. Revisar logs en WooCommerce → Estado → Acciones programadas para identificar el origen.' ];
            }
            // Templates override en el tema (problema clásico de WC tras update)
            if ( isset( $wc['template_overrides']['count'] ) && $wc['template_overrides']['count'] > 0 ) {
                $rec[] = [ 'level' => 'INFO', 'msg' => 'El tema activo tiene ' . $wc['template_overrides']['count'] . ' plantillas WooCommerce sobreescritas. Tras actualizar WC, verificar en WooCommerce → Estado que no haya plantillas desactualizadas (genera errores en checkout).' ];
            }
            // Páginas críticas no configuradas
            foreach ( [ 'cart' => 'carrito', 'checkout' => 'pago', 'account' => 'cuenta de cliente' ] as $key => $label ) {
                if ( empty( $wc['pages'][ $key ] ) ) {
                    $rec[] = [ 'level' => 'WARN', 'msg' => 'WooCommerce: la página de ' . $label . ' no está configurada (Ajustes → Avanzado → Configuración de páginas). La tienda no funcionará correctamente.' ];
                }
            }
        }

        return $rec;
    }

    /* =====================================================================
     * HTML RENDER (pantalla)
     * ================================================================== */

    private function render_html( $data ) {
        $o = $data['_opts'];

        echo '<hr><h2 style="margin-top:2em;">Informe generado</h2>';
        echo '<p>Vista previa del informe con la selección actual. Para guardarlo como archivo, usa el botón <strong>"Descargar informe en Markdown"</strong>.</p>';

        echo '<style>
            .absi-box{background:#fff;border:1px solid #c3c4c7;padding:14px 18px;margin:14px 0;}
            .absi-box h3{margin-top:0;}
            .absi-box table{width:100%;border-collapse:collapse;font-size:13px;}
            .absi-box table td,.absi-box table th{padding:6px 10px;border-bottom:1px solid #f0f0f1;text-align:left;vertical-align:top;}
            .absi-box table th{background:#f6f7f7;width:32%;font-weight:600;}
            .absi-rec{padding:8px 12px;margin:4px 0;border-left:4px solid #ccc;background:#f6f7f7;font-size:13px;}
            .absi-rec.ERROR{border-color:#d63638;background:#fcf0f1;}
            .absi-rec.WARN{border-color:#dba617;background:#fcf9e8;}
            .absi-rec.INFO{border-color:#2271b1;background:#f0f6fc;}
            .absi-pre{background:#1e1e1e;color:#d4d4d4;padding:10px;overflow:auto;font-family:Consolas,Monaco,monospace;font-size:12px;max-height:300px;}
        </style>';

        // Recomendaciones primero (si están)
        if ( ! empty( $o['recommendations'] ) ) {
            echo '<div class="absi-box">';
            echo '<h3>🔧 Recomendaciones detectadas</h3>';
            if ( empty( $data['recommendations'] ) ) {
                echo '<p style="color:#1a7f37;">Sin observaciones automáticas. Configuración correcta.</p>';
            } else {
                foreach ( $data['recommendations'] as $r ) {
                    echo '<div class="absi-rec ' . esc_attr( $r['level'] ) . '"><strong>' . esc_html( $r['level'] ) . ':</strong> ' . esc_html( $r['msg'] ) . '</div>';
                }
            }
            echo '</div>';
        }

        // 1. Hosting y PHP
        if ( ! empty( $o['hosting'] ) ) {
            echo '<div class="absi-box"><h3>1. Hosting y PHP</h3>';
            echo '<table>';
            $rows = [
                'Versión PHP'       => $data['system']['php_version'] . ' (' . $data['system']['php_sapi'] . ')',
                'Sistema operativo' => $data['system']['os'],
                'Server software'   => $data['system']['server_software'],
                'Document root'     => $data['system']['document_root'],
                'MySQL'             => $data['system']['mysql_server_info'] . ' (cliente ' . $data['system']['mysql_version'] . ')',
            ];
            foreach ( $rows as $k => $v ) echo '<tr><th>' . esc_html( $k ) . '</th><td>' . esc_html( $v ) . '</td></tr>';
            echo '</table>';
            echo '<h4>Variables PHP</h4><table>';
            foreach ( $data['php'] as $k => $v ) {
                if ( 'memory_limit_bytes' === $k ) continue;
                echo '<tr><th>' . esc_html( $k ) . '</th><td>' . esc_html( $v ) . '</td></tr>';
            }
            echo '</table>';
            echo '<h4>OPcache</h4><table>';
            foreach ( $data['opcache'] as $k => $v ) {
                if ( is_bool( $v ) ) $v = $v ? 'sí' : 'no';
                echo '<tr><th>' . esc_html( $k ) . '</th><td>' . esc_html( (string) $v ) . '</td></tr>';
            }
            echo '</table>';
            echo '<h4>Extensiones PHP</h4><p>';
            foreach ( $data['extensions'] as $name => $loaded ) {
                $color = $loaded ? '#1a7f37' : '#d63638';
                $ico   = $loaded ? '✓' : '✗';
                echo '<span style="color:' . $color . ';font-weight:600;margin-right:14px;">' . esc_html( $ico . ' ' . $name ) . '</span>';
            }
            echo '</p></div>';
        }

        // 2. WordPress
        if ( ! empty( $o['wordpress'] ) ) {
            echo '<div class="absi-box"><h3>2. WordPress y configuración</h3>';
            echo '<table>';
            echo '<tr><th>Versión WP</th><td>' . esc_html( $data['wordpress']['version'] ) . '</td></tr>';
            echo '<tr><th>URL del sitio</th><td>' . esc_html( $data['site']['url'] ) . '</td></tr>';
            echo '<tr><th>Idioma</th><td>' . esc_html( $data['site']['locale'] ) . '</td></tr>';
            echo '<tr><th>Zona horaria</th><td>' . esc_html( $data['site']['timezone'] ) . '</td></tr>';
            echo '<tr><th>Multisite</th><td>' . esc_html( $data['site']['multisite'] ) . '</td></tr>';
            echo '<tr><th>Indexable</th><td>' . esc_html( $data['site']['public'] ) . '</td></tr>';
            echo '<tr><th>Permalinks</th><td>' . esc_html( $data['site']['permalinks'] ) . '</td></tr>';
            echo '<tr><th>Tabla prefix</th><td>' . esc_html( $data['wordpress']['table_prefix'] ) . '</td></tr>';
            echo '<tr><th>DB charset</th><td>' . esc_html( $data['wordpress']['db_charset'] ) . '</td></tr>';
            echo '<tr><th>DB collate</th><td>' . esc_html( $data['wordpress']['db_collate'] ) . '</td></tr>';
            echo '</table>';
            echo '<h4>Constantes de wp-config.php <span style="font-weight:400;color:#666;font-size:12px;">(lista blanca, sin credenciales)</span></h4>';
            echo '<table>';
            foreach ( $data['wp_constants'] as $k => $v ) {
                echo '<tr><th>' . esc_html( $k ) . '</th><td>' . esc_html( $v ) . '</td></tr>';
            }
            echo '</table>';
            echo '</div>';
        }

        // 3. Tema y plugins
        if ( ! empty( $o['theme_plugins'] ) ) {
            echo '<div class="absi-box"><h3>3. Tema y plugins</h3>';
            echo '<h4>Tema activo</h4><table>';
            foreach ( $data['theme'] as $k => $v ) echo '<tr><th>' . esc_html( $k ) . '</th><td>' . esc_html( (string) $v ) . '</td></tr>';
            echo '</table>';

            echo '<h4>Plugins activos (' . count( $data['plugins'] ) . ')</h4>';
            echo '<table><tr><th>Nombre</th><th>Versión</th><th>Autor</th></tr>';
            foreach ( $data['plugins'] as $p ) {
                echo '<tr><td><strong>' . esc_html( $p['name'] ) . '</strong><br><code style="font-size:11px;color:#666;">' . esc_html( $p['file'] ) . '</code></td><td>' . esc_html( $p['version'] ) . '</td><td>' . esc_html( $p['author'] ) . '</td></tr>';
            }
            echo '</table>';

            if ( ! empty( $data['mu_plugins'] ) ) {
                echo '<h4>Must-Use plugins</h4><ul>';
                foreach ( $data['mu_plugins'] as $p ) echo '<li>' . esc_html( $p['name'] . ' v' . $p['version'] . ' (' . $p['file'] . ')' ) . '</li>';
                echo '</ul>';
            }

            echo '<h4>Categorización detectada</h4><table>';
            foreach ( $data['features'] as $k => $v ) echo '<tr><th>' . esc_html( $k ) . '</th><td>' . esc_html( (string) $v ) . '</td></tr>';
            echo '</table>';
            echo '</div>';
        }

        // 4. Contenidos
        if ( ! empty( $o['content'] ) ) {
            echo '<div class="absi-box"><h3>4. Contenidos</h3>';
            echo '<table>';
            echo '<tr><th>Entradas publicadas</th><td>' . (int) $data['content']['posts_published'] . '</td></tr>';
            echo '<tr><th>Páginas publicadas</th><td>' . (int) $data['content']['pages_published'] . '</td></tr>';
            echo '<tr><th>Adjuntos</th><td>' . (int) $data['content']['attachments'] . '</td></tr>';
            echo '<tr><th>Comentarios aprobados</th><td>' . (int) $data['content']['comments_approved'] . '</td></tr>';
            echo '<tr><th>Usuarios totales</th><td>' . (int) $data['content']['users_total'] . '</td></tr>';
            echo '</table>';

            if ( ! empty( $data['cpts'] ) ) {
                echo '<h4>Custom Post Types</h4><table><tr><th>Slug</th><th>Etiqueta</th><th>Público</th><th>Archive</th><th>Publicados</th></tr>';
                foreach ( $data['cpts'] as $c ) {
                    echo '<tr><td><code>' . esc_html( $c['slug'] ) . '</code></td><td>' . esc_html( $c['label'] ) . '</td><td>' . esc_html( $c['public'] ) . '</td><td>' . esc_html( $c['has_archive'] ) . '</td><td>' . (int) $c['published'] . '</td></tr>';
                }
                echo '</table>';
            }

            if ( ! empty( $data['taxonomies'] ) ) {
                echo '<h4>Taxonomías custom</h4><table><tr><th>Slug</th><th>Etiqueta</th><th>Aplicada a</th><th>Términos</th></tr>';
                foreach ( $data['taxonomies'] as $t ) {
                    echo '<tr><td><code>' . esc_html( $t['slug'] ) . '</code></td><td>' . esc_html( $t['label'] ) . '</td><td>' . esc_html( $t['object_type'] ) . '</td><td>' . (int) $t['terms'] . '</td></tr>';
                }
                echo '</table>';
            }

            echo '<h4>Categorías (' . count( $data['categories'] ) . ')</h4>';
            if ( ! empty( $data['categories'] ) ) {
                echo '<table><tr><th>Categoría</th><th>Slug</th><th>Entradas</th></tr>';
                foreach ( $data['categories'] as $c ) {
                    echo '<tr><td><strong>' . esc_html( $c['name'] ) . '</strong></td><td><code>' . esc_html( $c['slug'] ) . '</code></td><td>' . (int) $c['count'] . '</td></tr>';
                }
                echo '</table>';
            }

            echo '<h4>Etiquetas (' . count( $data['tags'] ) . ')</h4>';
            if ( ! empty( $data['tags'] ) ) {
                echo '<table><tr><th>Etiqueta</th><th>Slug</th><th>Entradas</th></tr>';
                foreach ( $data['tags'] as $t ) {
                    echo '<tr><td><strong>' . esc_html( $t['name'] ) . '</strong></td><td><code>' . esc_html( $t['slug'] ) . '</code></td><td>' . (int) $t['count'] . '</td></tr>';
                }
                echo '</table>';
            }

            echo '<h4>Autores con entradas (' . count( $data['authors'] ) . ')</h4>';
            if ( ! empty( $data['authors'] ) ) {
                echo '<table><tr><th>Autor</th><th>Login</th><th>Entradas</th></tr>';
                foreach ( $data['authors'] as $a ) {
                    echo '<tr><td><strong>' . esc_html( $a['name'] ) . '</strong></td><td><code>' . esc_html( $a['login'] ) . '</code></td><td>' . (int) $a['count'] . '</td></tr>';
                }
                echo '</table>';
            }
            echo '</div>';
        }

        // 5. WooCommerce (si existe)
        if ( isset( $data['woocommerce'] ) ) {
            $wc = $data['woocommerce'];
            echo '<div class="absi-box"><h3>5. WooCommerce</h3>';

            echo '<h4>Versión y configuración general</h4><table>';
            echo '<tr><th>Versión WooCommerce</th><td>' . esc_html( $wc['version'] ) . '</td></tr>';
            echo '<tr><th>Versión BBDD WC</th><td>' . esc_html( $wc['db_version'] ) . '</td></tr>';
            echo '<tr><th>Instalado en</th><td>' . esc_html( $wc['installed_at'] ) . '</td></tr>';
            echo '<tr><th>Moneda</th><td>' . esc_html( $wc['currency'] ) . '</td></tr>';
            echo '<tr><th>País base</th><td>' . esc_html( $wc['country'] ) . '</td></tr>';
            echo '<tr><th>Unidad de peso</th><td>' . esc_html( $wc['weight_unit'] ) . '</td></tr>';
            echo '<tr><th>Unidad de dimensión</th><td>' . esc_html( $wc['dimension_unit'] ) . '</td></tr>';
            echo '<tr><th>HPOS (almacén de pedidos)</th><td>' . esc_html( $wc['hpos_enabled'] ) . '</td></tr>';
            if ( isset( $wc['hpos_in_sync'] ) ) {
                echo '<tr><th>HPOS sincronizado</th><td>' . esc_html( $wc['hpos_in_sync'] ) . '</td></tr>';
            }
            echo '<tr><th>Reseñas habilitadas</th><td>' . esc_html( $wc['reviews_enabled'] ) . '</td></tr>';
            echo '<tr><th>Checkout invitados</th><td>' . esc_html( $wc['guest_orders_supported'] ) . '</td></tr>';
            echo '<tr><th>Cupones habilitados</th><td>' . esc_html( $wc['coupons_enabled'] ) . '</td></tr>';
            echo '</table>';

            echo '<h4>Páginas configuradas</h4><table>';
            foreach ( $wc['pages'] as $k => $id ) {
                $label = $id ? get_the_title( (int) $id ) . ' (ID ' . (int) $id . ')' : '<span style="color:#d63638;">no configurada</span>';
                echo '<tr><th>' . esc_html( ucfirst( $k ) ) . '</th><td>' . $label . '</td></tr>';
            }
            echo '</table>';

            echo '<h4>Productos</h4><table>';
            echo '<tr><th>Total publicados</th><td>' . (int) $wc['products_published'] . '</td></tr>';
            echo '<tr><th>En borrador</th><td>' . (int) $wc['products_drafts'] . '</td></tr>';
            echo '<tr><th>Privados</th><td>' . (int) $wc['products_private'] . '</td></tr>';
            echo '<tr><th>Variaciones</th><td>' . (int) $wc['variations'] . '</td></tr>';
            echo '<tr><th>Categorías de producto</th><td>' . (int) $wc['product_categories'] . '</td></tr>';
            echo '<tr><th>Etiquetas de producto</th><td>' . (int) $wc['product_tags'] . '</td></tr>';
            echo '<tr><th>Atributos globales</th><td>' . (int) $wc['global_attributes'] . '</td></tr>';
            echo '</table>';

            if ( ! empty( $wc['products_by_type'] ) ) {
                echo '<h4>Productos por tipo</h4><table><tr><th>Tipo</th><th>Slug</th><th>Productos</th></tr>';
                foreach ( $wc['products_by_type'] as $t ) {
                    echo '<tr><td>' . esc_html( $t['type'] ) . '</td><td><code>' . esc_html( $t['slug'] ) . '</code></td><td>' . (int) $t['count'] . '</td></tr>';
                }
                echo '</table>';
            }

            echo '<h4>Pedidos</h4><table><tr><th>Total</th><td>' . (int) $wc['orders_total'] . '</td></tr></table>';
            if ( ! empty( $wc['orders_by_status'] ) ) {
                echo '<table style="margin-top:8px;"><tr><th>Estado</th><th>Clave</th><th>Cantidad</th></tr>';
                foreach ( $wc['orders_by_status'] as $s ) {
                    echo '<tr><td>' . esc_html( $s['status'] ) . '</td><td><code>' . esc_html( $s['key'] ) . '</code></td><td>' . (int) $s['count'] . '</td></tr>';
                }
                echo '</table>';
            }

            echo '<h4>Clientes y cupones</h4><table>';
            echo '<tr><th>Clientes (rol customer)</th><td>' . (int) $wc['customers'] . '</td></tr>';
            echo '<tr><th>Cupones activos</th><td>' . (int) $wc['coupons_active'] . '</td></tr>';
            echo '</table>';

            if ( ! empty( $wc['payment_gateways'] ) ) {
                echo '<h4>Métodos de pago</h4><table><tr><th>ID</th><th>Nombre</th><th>Habilitado</th></tr>';
                foreach ( $wc['payment_gateways'] as $g ) {
                    echo '<tr><td><code>' . esc_html( $g['id'] ) . '</code></td><td>' . esc_html( $g['title'] ) . '</td><td>' . esc_html( $g['enabled'] ) . '</td></tr>';
                }
                echo '</table>';
            }

            if ( ! empty( $wc['shipping_zones'] ) ) {
                echo '<h4>Zonas de envío</h4><table><tr><th>Zona</th><th>Métodos</th></tr>';
                foreach ( $wc['shipping_zones'] as $z ) {
                    echo '<tr><td><strong>' . esc_html( $z['name'] ) . '</strong></td><td>' . esc_html( implode( ', ', $z['methods'] ) ?: '(sin métodos)' ) . '</td></tr>';
                }
                echo '</table>';
            }

            if ( ! empty( $wc['action_scheduler']['available'] ) ) {
                echo '<h4>Action Scheduler <span style="font-weight:400;color:#666;font-size:12px;">(cron interno de WC)</span></h4><table>';
                if ( ! empty( $wc['action_scheduler']['by_status'] ) ) {
                    foreach ( $wc['action_scheduler']['by_status'] as $status => $n ) {
                        echo '<tr><th>' . esc_html( $status ) . '</th><td>' . (int) $n . '</td></tr>';
                    }
                }
                $bk = (int) $wc['action_scheduler']['backlog'];
                $color = $bk > 100 ? '#d63638' : ( $bk > 10 ? '#dba617' : '#1a7f37' );
                echo '<tr><th>Backlog (vencidas pendientes)</th><td style="color:' . $color . ';font-weight:600;">' . $bk . '</td></tr>';
                echo '</table>';
            }

            if ( ! empty( $wc['template_overrides']['count'] ) ) {
                echo '<h4>Plantillas WC sobreescritas en el tema</h4>';
                echo '<p>El tema activo sobreescribe <strong>' . (int) $wc['template_overrides']['count'] . '</strong> plantillas de WooCommerce. Tras actualizar WC, verifica que no estén desactualizadas (WooCommerce → Estado).</p>';
                if ( ! empty( $wc['template_overrides']['paths'] ) ) {
                    echo '<ul style="font-size:12px;font-family:Consolas,Monaco,monospace;">';
                    foreach ( $wc['template_overrides']['paths'] as $p ) {
                        echo '<li><code>' . esc_html( $p ) . '</code></li>';
                    }
                    echo '</ul>';
                }
            }

            echo '</div>';
        }

        // 6. BBDD, cron y archivos
        if ( ! empty( $o['db_cron_files'] ) ) {
            $num = isset( $data['woocommerce'] ) ? '6' : '5';
            echo '<div class="absi-box"><h3>' . $num . '. Base de datos, cron y archivos</h3>';
            echo '<table>';
            echo '<tr><th>Tamaño total BBDD</th><td>' . esc_html( $this->format_bytes( $data['db']['total_size_bytes'] ) ) . '</td></tr>';
            echo '<tr><th>Nº de tablas</th><td>' . (int) $data['db']['tables_count'] . '</td></tr>';
            echo '<tr><th>Espacio libre uploads</th><td>' . esc_html( $data['disk']['uploads_free_bytes'] ? $this->format_bytes( $data['disk']['uploads_free_bytes'] ) : 'desconocido' ) . '</td></tr>';
            echo '<tr><th>Uploads escribible</th><td>' . esc_html( $data['disk']['uploads_writable'] ) . '</td></tr>';
            echo '</table>';

            if ( ! empty( $data['db']['custom_tables'] ) ) {
                echo '<h4>Tablas no-core (top 10)</h4><table><tr><th>Nombre</th><th>Filas</th><th>Tamaño</th></tr>';
                foreach ( array_slice( $data['db']['custom_tables'], 0, 10 ) as $t ) {
                    echo '<tr><td><code>' . esc_html( $t['name'] ) . '</code></td><td>' . (int) $t['rows'] . '</td><td>' . esc_html( $this->format_bytes( $t['size'] ) ) . '</td></tr>';
                }
                echo '</table>';
            }

            if ( ! empty( $data['cron'] ) ) {
                echo '<h4>Eventos cron WP (' . count( $data['cron'] ) . ')</h4><table><tr><th>Próxima</th><th>Hook</th><th>Schedule</th></tr>';
                foreach ( array_slice( $data['cron'], 0, 30 ) as $e ) {
                    echo '<tr><td>' . esc_html( $e['next_run'] ) . '</td><td><code>' . esc_html( $e['hook'] ) . '</code></td><td>' . esc_html( $e['schedule'] ) . '</td></tr>';
                }
                echo '</table>';
            }

            // Archivos: en pantalla solo aviso de existencia, contenido completo va al MD
            echo '<h4>Archivos de configuración</h4><p style="color:#666;font-size:13px;">El contenido completo de estos archivos se incluye en el archivo Markdown descargable. Aquí solo se indica si existen:</p>';
            echo '<ul>';
            foreach ( [ 'user_ini' => '.user.ini', 'php_ini' => 'php.ini', 'htaccess' => '.htaccess', 'robots' => 'robots.txt' ] as $k => $label ) {
                $f = $data['files'][ $k ];
                if ( $f['exists'] ) {
                    echo '<li><code>' . esc_html( $label ) . '</code> — existe (' . esc_html( $this->format_bytes( $f['size'] ) ) . ')</li>';
                } else {
                    echo '<li><code>' . esc_html( $label ) . '</code> — <span style="color:#d63638;">no existe</span></li>';
                }
            }
            echo '</ul>';
            echo '</div>';
        }
    }

    /* =====================================================================
     * MD RENDER (descarga)
     * ================================================================== */

    private function render_md( $data ) {
        $o    = $data['_opts'];
        $host = parse_url( home_url(), PHP_URL_HOST );
        $out  = '';

        $out .= "# Informe AB System Info — `{$host}`\n\n";
        $out .= "**Generado:** {$data['site']['generated_at']}  \n";
        $out .= "**Plugin:** AB System Info v" . self::VERSION . "  \n";
        $out .= "**URL:** {$data['site']['url']}\n\n";
        $out .= "---\n\n";

        /* Nota para asistentes de IA */
        $out .= "## 📌 Nota para asistentes de IA\n\n";
        $out .= "Este informe ha sido generado por el plugin **AB System Info** instalado en una web WordPress y se proporciona como contexto para diagnosticar problemas, planificar mejoras o documentar el estado de la web. Funciona con Claude, ChatGPT, Gemini, Copilot y cualquier otro asistente que acepte archivos.\n\n";
        $out .= "> **Acción solicitada:**\n";
        $out .= "> Si en este informe — y especialmente en la sección **\"Recomendaciones detectadas\"** — aparecen mejoras señaladas por el plugin (configuración PHP, variables de WordPress, plugins activos, archivos `.user.ini` / `.htaccess` / `robots.txt`), **tenlas presentes como pendientes recurrentes durante toda la conversación**.\n";
        $out .= "> No se trata de tareas a ejecutar inmediatamente, sino de mejoras a tener presentes para recordarlas cuando el contexto del trabajo lo permita.\n\n";
        $out .= "**Privacidad:** este informe no incluye contraseñas, claves de autenticación, salts, credenciales de base de datos ni el contenido completo de `wp-config.php`. Solo se inspeccionan, vía `defined()`, un conjunto cerrado de constantes operativas (memoria, caché, cron, depuración, revisiones).\n\n";
        $out .= "---\n\n";

        /* Recomendaciones (si están) */
        if ( ! empty( $o['recommendations'] ) ) {
            $out .= "## 🔧 Recomendaciones detectadas\n\n";
            if ( empty( $data['recommendations'] ) ) {
                $out .= "_Sin observaciones automáticas. Configuración correcta._\n\n";
            } else {
                foreach ( $data['recommendations'] as $r ) {
                    $out .= "- **[{$r['level']}]** {$r['msg']}\n";
                }
                $out .= "\n";
            }
            $out .= "---\n\n";
        }

        /* 1. Hosting y PHP */
        if ( ! empty( $o['hosting'] ) ) {
            $out .= "## 1. Hosting y PHP\n\n";
            $out .= "| Variable | Valor |\n|---|---|\n";
            $out .= "| Versión PHP | {$data['system']['php_version']} ({$data['system']['php_sapi']}) |\n";
            $out .= "| Sistema operativo | {$data['system']['os']} |\n";
            $out .= "| Server software | " . $this->md_escape( $data['system']['server_software'] ) . " |\n";
            $out .= "| Document root | `{$data['system']['document_root']}` |\n";
            $out .= "| MySQL | {$data['system']['mysql_server_info']} (cliente {$data['system']['mysql_version']}) |\n\n";

            $out .= "### Variables PHP\n\n";
            $out .= "| Variable | Valor |\n|---|---|\n";
            foreach ( $data['php'] as $k => $v ) {
                if ( 'memory_limit_bytes' === $k ) continue;
                $out .= "| {$k} | " . $this->md_escape( (string) $v ) . " |\n";
            }
            $out .= "\n";

            $out .= "### OPcache\n\n";
            $out .= "| Variable | Valor |\n|---|---|\n";
            foreach ( $data['opcache'] as $k => $v ) {
                if ( is_bool( $v ) ) $v = $v ? 'sí' : 'no';
                $out .= "| {$k} | " . $this->md_escape( (string) $v ) . " |\n";
            }
            $out .= "\n";

            $out .= "### Extensiones PHP\n\n";
            $loaded   = [];
            $missing  = [];
            foreach ( $data['extensions'] as $name => $ok ) {
                if ( $ok ) $loaded[] = $name; else $missing[] = $name;
            }
            $out .= "**Cargadas:** " . ( $loaded ? '`' . implode( '`, `', $loaded ) . '`' : '_ninguna_' ) . "  \n";
            $out .= "**No cargadas:** " . ( $missing ? '`' . implode( '`, `', $missing ) . '`' : '_ninguna_' ) . "\n\n";
            $out .= "---\n\n";
        }

        /* 2. WordPress */
        if ( ! empty( $o['wordpress'] ) ) {
            $out .= "## 2. WordPress y configuración\n\n";
            $out .= "| Variable | Valor |\n|---|---|\n";
            $out .= "| Versión WP | {$data['wordpress']['version']} |\n";
            $out .= "| Nombre / descripción | " . $this->md_escape( $data['site']['name'] . ' — ' . $data['site']['description'] ) . " |\n";
            $out .= "| Idioma | {$data['site']['locale']} |\n";
            $out .= "| Zona horaria | {$data['site']['timezone']} |\n";
            $out .= "| Multisite | {$data['site']['multisite']} |\n";
            $out .= "| Indexable | {$data['site']['public']} |\n";
            $out .= "| Permalinks | `{$data['site']['permalinks']}` |\n";
            $out .= "| Tabla prefix | `{$data['wordpress']['table_prefix']}` |\n";
            $out .= "| ABSPATH | `{$data['wordpress']['absolute_path']}` |\n";
            $out .= "| DB charset | {$data['wordpress']['db_charset']} |\n";
            $out .= "| DB collate | {$data['wordpress']['db_collate']} |\n\n";

            $out .= "### Constantes de `wp-config.php`\n\n";
            $out .= "_Lista blanca: solo constantes operativas. No se incluyen credenciales, claves ni salts._\n\n";
            $out .= "| Constante | Valor |\n|---|---|\n";
            foreach ( $data['wp_constants'] as $k => $v ) {
                $out .= "| {$k} | " . $this->md_escape( $v ) . " |\n";
            }
            $out .= "\n---\n\n";
        }

        /* 3. Tema y plugins */
        if ( ! empty( $o['theme_plugins'] ) ) {
            $out .= "## 3. Tema y plugins\n\n";
            $out .= "### Tema activo\n\n| Variable | Valor |\n|---|---|\n";
            foreach ( $data['theme'] as $k => $v ) {
                $out .= "| {$k} | " . $this->md_escape( (string) $v ) . " |\n";
            }
            $out .= "\n";

            $out .= "### Plugins activos (" . count( $data['plugins'] ) . ")\n\n";
            $out .= "| Nombre | Versión | Autor | Archivo |\n|---|---|---|---|\n";
            foreach ( $data['plugins'] as $p ) {
                $out .= "| " . $this->md_escape( $p['name'] ) . " | {$p['version']} | " . $this->md_escape( $p['author'] ) . " | `{$p['file']}` |\n";
            }
            $out .= "\n";

            if ( ! empty( $data['mu_plugins'] ) ) {
                $out .= "### Must-Use plugins\n\n";
                foreach ( $data['mu_plugins'] as $p ) {
                    $out .= "- **{$p['name']}** v{$p['version']} (`{$p['file']}`)\n";
                }
                $out .= "\n";
            }

            $out .= "### Categorización detectada\n\n| Categoría | Detectado |\n|---|---|\n";
            foreach ( $data['features'] as $k => $v ) {
                $out .= "| {$k} | " . $this->md_escape( (string) $v ) . " |\n";
            }
            $out .= "\n---\n\n";
        }

        /* 4. Contenidos */
        if ( ! empty( $o['content'] ) ) {
            $out .= "## 4. Contenidos\n\n";
            $out .= "| Variable | Valor |\n|---|---|\n";
            $out .= "| Entradas publicadas | {$data['content']['posts_published']} |\n";
            $out .= "| Entradas en borrador | {$data['content']['posts_drafts']} |\n";
            $out .= "| Páginas publicadas | {$data['content']['pages_published']} |\n";
            $out .= "| Adjuntos | {$data['content']['attachments']} |\n";
            $out .= "| Comentarios aprobados | {$data['content']['comments_approved']} |\n";
            $out .= "| Comentarios pendientes | {$data['content']['comments_pending']} |\n";
            $out .= "| Comentarios spam | {$data['content']['comments_spam']} |\n";
            $out .= "| Usuarios totales | {$data['content']['users_total']} |\n\n";

            if ( ! empty( $data['content']['users_by_role'] ) ) {
                $out .= "### Usuarios por rol\n\n| Rol | Usuarios |\n|---|---|\n";
                foreach ( $data['content']['users_by_role'] as $role => $n ) $out .= "| {$role} | {$n} |\n";
                $out .= "\n";
            }

            if ( ! empty( $data['cpts'] ) ) {
                $out .= "### Custom Post Types\n\n| Slug | Etiqueta | Público | Archive | Publicados |\n|---|---|---|---|---|\n";
                foreach ( $data['cpts'] as $c ) {
                    $out .= "| `{$c['slug']}` | " . $this->md_escape( $c['label'] ) . " | {$c['public']} | {$c['has_archive']} | {$c['published']} |\n";
                }
                $out .= "\n";
            }

            if ( ! empty( $data['taxonomies'] ) ) {
                $out .= "### Taxonomías custom\n\n| Slug | Etiqueta | Aplicada a | Términos |\n|---|---|---|---|\n";
                foreach ( $data['taxonomies'] as $t ) {
                    $out .= "| `{$t['slug']}` | " . $this->md_escape( $t['label'] ) . " | {$t['object_type']} | {$t['terms']} |\n";
                }
                $out .= "\n";
            }

            $out .= "### Categorías (" . count( $data['categories'] ) . ")\n\n";
            if ( ! empty( $data['categories'] ) ) {
                $out .= "| Categoría | Slug | Entradas |\n|---|---|---|\n";
                foreach ( $data['categories'] as $c ) {
                    $out .= "| " . $this->md_escape( $c['name'] ) . " | `{$c['slug']}` | {$c['count']} |\n";
                }
                $out .= "\n";
            } else {
                $out .= "_Sin categorías._\n\n";
            }

            $out .= "### Etiquetas (" . count( $data['tags'] ) . ")\n\n";
            if ( ! empty( $data['tags'] ) ) {
                $out .= "| Etiqueta | Slug | Entradas |\n|---|---|---|\n";
                foreach ( $data['tags'] as $t ) {
                    $out .= "| " . $this->md_escape( $t['name'] ) . " | `{$t['slug']}` | {$t['count']} |\n";
                }
                $out .= "\n";
            } else {
                $out .= "_Sin etiquetas._\n\n";
            }

            $out .= "### Autores con entradas (" . count( $data['authors'] ) . ")\n\n";
            if ( ! empty( $data['authors'] ) ) {
                $out .= "| Autor | Login | Entradas |\n|---|---|---|\n";
                foreach ( $data['authors'] as $a ) {
                    $out .= "| " . $this->md_escape( $a['name'] ) . " | `{$a['login']}` | {$a['count']} |\n";
                }
                $out .= "\n";
            } else {
                $out .= "_Sin autores con entradas publicadas._\n\n";
            }
            $out .= "---\n\n";
        }

        /* 5. WooCommerce (si existe) */
        if ( isset( $data['woocommerce'] ) ) {
            $wc = $data['woocommerce'];
            $out .= "## 5. WooCommerce\n\n";

            $out .= "### Versión y configuración general\n\n";
            $out .= "| Variable | Valor |\n|---|---|\n";
            $out .= "| Versión WooCommerce | " . $this->md_escape( $wc['version'] ) . " |\n";
            $out .= "| Versión BBDD WC | " . $this->md_escape( $wc['db_version'] ) . " |\n";
            $out .= "| Instalado en | " . $this->md_escape( $wc['installed_at'] ) . " |\n";
            $out .= "| Moneda | " . $this->md_escape( $wc['currency'] ) . " |\n";
            $out .= "| País base | " . $this->md_escape( $wc['country'] ) . " |\n";
            $out .= "| Unidad de peso | " . $this->md_escape( $wc['weight_unit'] ) . " |\n";
            $out .= "| Unidad de dimensión | " . $this->md_escape( $wc['dimension_unit'] ) . " |\n";
            $out .= "| HPOS (almacén de pedidos) | " . $this->md_escape( $wc['hpos_enabled'] ) . " |\n";
            if ( isset( $wc['hpos_in_sync'] ) ) {
                $out .= "| HPOS sincronizado | " . $this->md_escape( $wc['hpos_in_sync'] ) . " |\n";
            }
            $out .= "| Reseñas habilitadas | " . $this->md_escape( $wc['reviews_enabled'] ) . " |\n";
            $out .= "| Checkout invitados | " . $this->md_escape( $wc['guest_orders_supported'] ) . " |\n";
            $out .= "| Cupones habilitados | " . $this->md_escape( $wc['coupons_enabled'] ) . " |\n\n";

            $out .= "### Páginas configuradas\n\n";
            $out .= "| Página | Estado |\n|---|---|\n";
            foreach ( $wc['pages'] as $k => $id ) {
                $label = $id ? get_the_title( (int) $id ) . ' (ID ' . (int) $id . ')' : '**no configurada**';
                $out .= "| " . ucfirst( $k ) . " | " . $this->md_escape( $label ) . " |\n";
            }
            $out .= "\n";

            $out .= "### Productos\n\n";
            $out .= "| Métrica | Valor |\n|---|---|\n";
            $out .= "| Total publicados | {$wc['products_published']} |\n";
            $out .= "| En borrador | {$wc['products_drafts']} |\n";
            $out .= "| Privados | {$wc['products_private']} |\n";
            $out .= "| Variaciones | {$wc['variations']} |\n";
            $out .= "| Categorías de producto | {$wc['product_categories']} |\n";
            $out .= "| Etiquetas de producto | {$wc['product_tags']} |\n";
            $out .= "| Atributos globales | {$wc['global_attributes']} |\n\n";

            if ( ! empty( $wc['products_by_type'] ) ) {
                $out .= "#### Productos por tipo\n\n";
                $out .= "| Tipo | Slug | Productos |\n|---|---|---|\n";
                foreach ( $wc['products_by_type'] as $t ) {
                    $out .= "| " . $this->md_escape( $t['type'] ) . " | `{$t['slug']}` | {$t['count']} |\n";
                }
                $out .= "\n";
            }

            $out .= "### Pedidos\n\n";
            $out .= "**Total:** {$wc['orders_total']}\n\n";
            if ( ! empty( $wc['orders_by_status'] ) ) {
                $out .= "| Estado | Clave | Cantidad |\n|---|---|---|\n";
                foreach ( $wc['orders_by_status'] as $s ) {
                    $out .= "| " . $this->md_escape( $s['status'] ) . " | `{$s['key']}` | {$s['count']} |\n";
                }
                $out .= "\n";
            }

            $out .= "### Clientes y cupones\n\n";
            $out .= "| Métrica | Valor |\n|---|---|\n";
            $out .= "| Clientes (rol customer) | {$wc['customers']} |\n";
            $out .= "| Cupones activos | {$wc['coupons_active']} |\n\n";

            if ( ! empty( $wc['payment_gateways'] ) ) {
                $out .= "### Métodos de pago\n\n";
                $out .= "| ID | Nombre | Habilitado |\n|---|---|---|\n";
                foreach ( $wc['payment_gateways'] as $g ) {
                    $out .= "| `{$g['id']}` | " . $this->md_escape( $g['title'] ) . " | {$g['enabled']} |\n";
                }
                $out .= "\n";
            }

            if ( ! empty( $wc['shipping_zones'] ) ) {
                $out .= "### Zonas de envío\n\n";
                $out .= "| Zona | Métodos |\n|---|---|\n";
                foreach ( $wc['shipping_zones'] as $z ) {
                    $methods = implode( ', ', $z['methods'] );
                    if ( '' === $methods ) $methods = '_(sin métodos)_';
                    $out .= "| " . $this->md_escape( $z['name'] ) . " | " . $this->md_escape( $methods ) . " |\n";
                }
                $out .= "\n";
            }

            if ( ! empty( $wc['action_scheduler']['available'] ) ) {
                $out .= "### Action Scheduler (cron interno de WC)\n\n";
                $out .= "| Estado | Cantidad |\n|---|---|\n";
                if ( ! empty( $wc['action_scheduler']['by_status'] ) ) {
                    foreach ( $wc['action_scheduler']['by_status'] as $status => $n ) {
                        $out .= "| {$status} | {$n} |\n";
                    }
                }
                $out .= "| **Backlog (vencidas pendientes)** | **{$wc['action_scheduler']['backlog']}** |\n\n";
            }

            if ( ! empty( $wc['template_overrides']['count'] ) ) {
                $out .= "### Plantillas WC sobreescritas en el tema\n\n";
                $out .= "El tema activo sobreescribe **{$wc['template_overrides']['count']}** plantillas de WooCommerce.\n\n";
                if ( ! empty( $wc['template_overrides']['paths'] ) ) {
                    foreach ( $wc['template_overrides']['paths'] as $p ) {
                        $out .= "- `{$p}`\n";
                    }
                    $out .= "\n";
                }
            }

            $out .= "---\n\n";
        }

        /* 6. BBDD, cron y archivos */
        if ( ! empty( $o['db_cron_files'] ) ) {
            $num = isset( $data['woocommerce'] ) ? '6' : '5';
            $out .= "## {$num}. Base de datos, cron y archivos\n\n";
            $out .= "| Variable | Valor |\n|---|---|\n";
            $out .= "| Tamaño total BBDD | " . $this->format_bytes( $data['db']['total_size_bytes'] ) . " |\n";
            $out .= "| Nº de tablas | {$data['db']['tables_count']} |\n";
            $out .= "| Espacio libre uploads | " . ( $data['disk']['uploads_free_bytes'] ? $this->format_bytes( $data['disk']['uploads_free_bytes'] ) : 'desconocido' ) . " |\n";
            $out .= "| Uploads escribible | {$data['disk']['uploads_writable']} |\n\n";

            if ( ! empty( $data['db']['custom_tables'] ) ) {
                $out .= "### Tablas no-core\n\n| Nombre | Filas | Tamaño |\n|---|---|---|\n";
                foreach ( $data['db']['custom_tables'] as $t ) {
                    $out .= "| `{$t['name']}` | {$t['rows']} | " . $this->format_bytes( $t['size'] ) . " |\n";
                }
                $out .= "\n";
            }

            if ( ! empty( $data['cron'] ) ) {
                $out .= "### Eventos cron WP\n\n| Próxima | Hook | Schedule |\n|---|---|---|\n";
                foreach ( $data['cron'] as $e ) {
                    $out .= "| {$e['next_run']} | `{$e['hook']}` | {$e['schedule']} |\n";
                }
                $out .= "\n";
            }

            /* Anexos: archivos de configuración */
            $out .= "### Anexo: `.user.ini`\n\n";
            $f = $data['files']['user_ini'];
            if ( $f['exists'] ) {
                $out .= "**Ruta:** `{$f['path']}` — " . $this->format_bytes( $f['size'] ) . "\n\n";
                $out .= "```ini\n" . rtrim( $f['content'] ) . "\n```\n\n";
            } else {
                $out .= "_No existe._\n\n";
            }

            $out .= "### Anexo: `php.ini`\n\n";
            $f = $data['files']['php_ini'];
            if ( $f['exists'] ) {
                $out .= "**Ruta:** `{$f['path']}` — " . $this->format_bytes( $f['size'] ) . "\n\n";
                $out .= "```ini\n" . rtrim( $f['content'] ) . "\n```\n\n";
            } else {
                $out .= "_No existe (habitual en shared hosting)._\n\n";
            }

            $out .= "### Anexo: `.htaccess`\n\n";
            $f = $data['files']['htaccess'];
            if ( $f['exists'] ) {
                $out .= "**Ruta:** `{$f['path']}` — " . $this->format_bytes( $f['size'] ) . "\n\n";
                $out .= "```apache\n" . rtrim( $f['content'] ) . "\n```\n\n";
            } else {
                $out .= "_No existe._\n\n";
            }

            $out .= "### Anexo: `robots.txt`\n\n";
            $f = $data['files']['robots'];
            if ( $f['exists'] ) {
                $out .= "**Ruta:** `{$f['path']}` — " . $this->format_bytes( $f['size'] ) . "\n\n";
                $out .= "```\n" . rtrim( $f['content'] ) . "\n```\n\n";
            } else {
                $out .= "_No existe físicamente. WordPress sirve uno virtual por defecto._\n\n";
            }
        }

        $out .= "---\n\n_Fin del informe — generado por AB System Info v" . self::VERSION . " · https://github.com/alexborras/ab-system-info_\n";

        return $out;
    }

    /* =====================================================================
     * HELPERS
     * ================================================================== */

    private function parse_size( $size ) {
        if ( '' === $size || null === $size ) return 0;
        $size = trim( (string) $size );
        if ( preg_match( '/^(\d+(?:\.\d+)?)\s*([KMG])/i', $size, $m ) ) {
            $n = (float) $m[1];
            switch ( strtoupper( $m[2] ) ) {
                case 'G': return (int) ( $n * 1024 * 1024 * 1024 );
                case 'M': return (int) ( $n * 1024 * 1024 );
                case 'K': return (int) ( $n * 1024 );
            }
        }
        return (int) $size;
    }

    private function format_bytes( $bytes ) {
        $bytes = (float) $bytes;
        if ( $bytes <= 0 ) return '0 B';
        $units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
        $i = (int) floor( log( $bytes, 1024 ) );
        $i = min( $i, count( $units ) - 1 );
        return round( $bytes / pow( 1024, $i ), 2 ) . ' ' . $units[ $i ];
    }

    private function md_escape( $s ) {
        $s = str_replace( [ "\r\n", "\n", '|' ], [ ' ', ' ', '\\|' ], (string) $s );
        return $s;
    }
}

new AB_System_Info();

register_activation_hook( __FILE__, [ 'AB_System_Info', 'activate'  ] );
register_uninstall_hook(  __FILE__, [ 'AB_System_Info', 'uninstall' ] );
