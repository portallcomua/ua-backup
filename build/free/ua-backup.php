<?php
/*
 * Plugin Name: UA Backup
 * Plugin URI: https://uaserver.pp.ua/ua-backup/
 * Description: Просте повне резервне копіювання та перенесення WordPress-сайтів.
 * Version: 2.4.2
 * Author: UAServer
 * Author URI: https://uaserver.pp.ua
 * License: GPLv2 or later
 * Text Domain: ua-backup
 */
defined('ABSPATH') || exit;

define('UAB_VERSION', '2.4.2');
define('UAB_FILE', __FILE__);
define('UAB_DIR', plugin_dir_path(__FILE__));
define('UAB_URL', plugin_dir_url(__FILE__));

require_once UAB_DIR . 'includes/class-ua-backup-engine.php';
require_once UAB_DIR . 'includes/class-ua-backup-i18n.php';
require_once UAB_DIR . 'includes/class-ua-backup-admin.php';


add_action('plugins_loaded', static function () {
    new UA_Backup_Admin();
});

register_activation_hook(__FILE__, static function () {
    $dir = WP_CONTENT_DIR . '/ua-backups';
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    if (is_dir($dir) && !file_exists($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    if (is_dir($dir) && !file_exists($dir . '/index.php')) {
        @file_put_contents($dir . '/index.php', "<?php http_response_code(404); exit;\n");
    }
    if (is_dir($dir) && !file_exists($dir . '/web.config')) {
        @file_put_contents($dir . '/web.config', "<?xml version=\"1.0\" encoding=\"UTF-8\"?><configuration><system.webServer><security><authorization><remove users=\"*\" roles=\"\" verbs=\"\"/><add accessType=\"Deny\" users=\"*\"/></authorization></security></system.webServer></configuration>");
    }
});



/* GitHub updater for the Free edition. */
if (!class_exists('UA_Backup_Free_Updater', false)) {
    final class UA_Backup_Free_Updater {
        const VERSION_URL = 'https://raw.githubusercontent.com/portallcomua/ua-backup/main/version.json';
        const PACKAGE_URL = 'https://github.com/portallcomua/ua-backup/releases/latest/download/ua-backup-free.zip';
        const CACHE_KEY = 'uab_free_github_update_data_242';

        public function __construct() {
            add_filter('pre_set_site_transient_update_plugins', array($this, 'inject_update'));
            add_filter('plugins_api', array($this, 'plugin_information'), 20, 3);
            add_filter('upgrader_source_selection', array($this, 'fix_package_directory'), 10, 4);
            add_filter('auto_update_plugin', array($this, 'enable_automatic_updates'), 10, 2);
        }

        private function remote_data() {
            $cached = get_site_transient(self::CACHE_KEY);
            if (is_array($cached) && !empty($cached['version'])) return $cached;
            $response = wp_remote_get(self::VERSION_URL, array('timeout' => 8, 'redirection' => 3, 'headers' => array('Accept' => 'application/json', 'User-Agent' => 'UA-Backup-Free-Updater')));
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) return is_array($cached) ? $cached : array();
            $data = json_decode((string) wp_remote_retrieve_body($response), true);
            if (!is_array($data) || empty($data['version']) || !preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', (string) $data['version'])) return is_array($cached) ? $cached : array();
            $data['package'] = self::PACKAGE_URL;
            set_site_transient(self::CACHE_KEY, $data, 6 * HOUR_IN_SECONDS);
            return $data;
        }

        public function inject_update($transient) {
            if (!is_object($transient) || empty($transient->checked)) return $transient;
            $plugin = plugin_basename(UAB_FILE);
            $data = $this->remote_data();
            if (empty($data['version'])) return $transient;
            if (version_compare((string) $data['version'], UAB_VERSION, '>')) {
                $transient->response[$plugin] = (object) array(
                    'slug' => 'ua-backup', 'plugin' => $plugin,
                    'new_version' => (string) $data['version'],
                    'url' => 'https://uaserver.pp.ua/ua-backup/',
                    'package' => (string) $data['package'],
                    'tested' => (string) ($data['tested'] ?? ''),
                    'requires_php' => (string) ($data['requires_php'] ?? '7.4'),
                );
            } else {
                unset($transient->response[$plugin]);
            }
            return $transient;
        }

        public function plugin_information($result, $action, $args) {
            if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== 'ua-backup') return $result;
            $data = $this->remote_data();
            if (empty($data['version'])) return $result;
            return (object) array(
                'name' => 'UA Backup', 'slug' => 'ua-backup',
                'version' => (string) $data['version'],
                'author' => '<a href="https://uaserver.pp.ua">UAServer</a>',
                'homepage' => 'https://uaserver.pp.ua/ua-backup/',
                'download_link' => (string) $data['package'],
                'requires' => (string) ($data['requires'] ?? '6.0'),
                'tested' => (string) ($data['tested'] ?? ''),
                'requires_php' => (string) ($data['requires_php'] ?? '7.4'),
                'sections' => array('description' => 'Full WordPress backup and restore.', 'changelog' => (string) ($data['changelog'] ?? 'See the project page for changes.')),
            );
        }

        public function fix_package_directory($source, $remote_source, $upgrader, $hook_extra) {
            if (is_wp_error($source) || empty($hook_extra['plugin']) || $hook_extra['plugin'] !== plugin_basename(UAB_FILE)) return $source;
            $folder = dirname(plugin_basename(UAB_FILE));
            if ($folder === '.' || basename(untrailingslashit($source)) === $folder) return $source;
            $target = trailingslashit(dirname(untrailingslashit($source))) . $folder;
            if (is_dir($target)) return new WP_Error('uab_free_update_folder_exists', 'UA Backup update folder already exists. Please retry.');
            if (!@rename(untrailingslashit($source), $target)) return new WP_Error('uab_free_update_folder_rename', 'Could not prepare the UA Backup update package.');
            return trailingslashit($target);
        }

        public function enable_automatic_updates($update, $item) {
            if (is_object($item) && !empty($item->plugin) && $item->plugin === plugin_basename(UAB_FILE)) return true;
            return $update;
        }
    }
    add_action('plugins_loaded', function() { new UA_Backup_Free_Updater(); }, 30);
}

/* UA Tools shared admin footer and UA Project Manager advertising integration. */
if (!class_exists('UA_Tools_Admin_Promo', false)) {
    final class UA_Tools_Admin_Promo {
        private static $items = array();

        public static function boot($slug, $title, $parent_slug = 'ua-backup') {
            $slug = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$slug));
            if (!$slug || isset(self::$items[$slug])) return;
            self::$items[$slug] = array('title' => trim(strip_tags((string)$title)), 'parent' => $parent_slug);
            add_action('admin_menu', function() use ($slug, $title, $parent_slug) {
                add_submenu_page(
                    $parent_slug,
                    $title . ' — ' . (strpos((string)get_locale(), 'uk') === 0 ? 'Реклама' : 'Promotion'),
                    (strpos((string)get_locale(), 'uk') === 0 ? 'Реклама' : 'Promotion'),
                    'manage_options',
                    'ua-tools-promo-' . $slug,
                    function() use ($slug) { UA_Tools_Admin_Promo::settings_page($slug); }
                );
            }, 99);
            add_action('admin_enqueue_scripts', function($hook) use ($slug) {
                if (strpos((string)$hook, 'ua-tools-promo-' . $slug) === false) return;
                wp_enqueue_media();
                wp_add_inline_script('jquery', "jQuery(function($){var frame;$('#uatp-select-{$slug}').on('click',function(e){e.preventDefault();frame=wp.media({title:'Select banner',button:{text:'Use banner'},multiple:false,library:{type:'image'}});frame.on('select',function(){var a=frame.state().get('selection').first().toJSON();$('#uatp-image-id-{$slug}').val(a.id);$('#uatp-preview-{$slug}').attr('src',a.url).show();});frame.open();});$('#uatp-clear-{$slug}').on('click',function(e){e.preventDefault();$('#uatp-image-id-{$slug}').val('');$('#uatp-preview-{$slug}').hide();});});");
            });
            add_action('admin_footer', function() use ($slug) { UA_Tools_Admin_Promo::render_footer($slug); }, 99);
        }

        private static function option_key($slug) { return 'ua_tools_admin_promo_' . preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$slug)); }

        public static function settings_page($slug) {
            if (!current_user_can('manage_options')) wp_die('Access denied');
            $o = get_option(self::option_key($slug), array());
            $o = wp_parse_args(is_array($o) ? $o : array(), array(
                'enabled' => 0, 'html' => '', 'url' => '', 'image_id' => 0, 'project_id' => 0
            ));
            $uk = strpos((string)get_locale(), 'uk') === 0;
            $save_url = admin_url('options.php');
            echo '<div class="wrap"><h1>' . esc_html(self::$items[$slug]['title']) . ' — ' . esc_html($uk ? 'Налаштування реклами' : 'Advertising settings') . '</h1>';
            echo '<form method="post" action="' . esc_url($save_url) . '">';
            settings_fields('ua_tools_admin_promo_group_' . $slug);
            echo '<input type="hidden" name="' . esc_attr(self::option_key($slug)) . '[enabled]" value="0">';
            echo '<p><label><input type="checkbox" name="' . esc_attr(self::option_key($slug)) . '[enabled]" value="1" ' . checked(!empty($o['enabled']), true, false) . '> ' . esc_html($uk ? 'Показувати блок унизу адмінки' : 'Show the block at the bottom of the admin area') . '</label></p>';
            echo '<h2>' . esc_html($uk ? 'Рекламний блок' : 'Advertising block') . '</h2>';
            echo '<p>' . esc_html($uk ? 'Вкажіть HTML або виберіть банер із медіатеки. Посилання застосовується до банера.' : 'Enter HTML or select a banner from the media library. The URL is used for the banner.') . '</p>';
            echo '<p><label>' . esc_html($uk ? 'HTML-код реклами' : 'Advertisement HTML') . '</label><textarea class="large-text code" rows="6" name="' . esc_attr(self::option_key($slug)) . '[html]">' . esc_textarea($o['html']) . '</textarea></p>';
            echo '<p><label>' . esc_html($uk ? 'URL переходу' : 'Target URL') . '</label><input class="regular-text" type="url" name="' . esc_attr(self::option_key($slug)) . '[url]" value="' . esc_attr($o['url']) . '" placeholder="https://"></p>';
            $image = $o['image_id'] ? wp_get_attachment_image_url((int)$o['image_id'], 'large') : '';
            echo '<input type="hidden" id="uatp-image-id-' . esc_attr($slug) . '" name="' . esc_attr(self::option_key($slug)) . '[image_id]" value="' . absint($o['image_id']) . '">';
            echo '<p><button class="button" id="uatp-select-' . esc_attr($slug) . '">' . esc_html($uk ? 'Вибрати банер із медіатеки' : 'Choose banner from media library') . '</button> <button class="button" id="uatp-clear-' . esc_attr($slug) . '">' . esc_html($uk ? 'Очистити' : 'Clear') . '</button></p>';
            echo '<img id="uatp-preview-' . esc_attr($slug) . '" src="' . esc_url($image ?: '') . '" style="max-width:360px;height:auto;' . ($image ? '' : 'display:none;') . '">';
            echo '<h2>' . esc_html($uk ? 'Зв’язок з UA Project Manager' : 'UA Project Manager connection') . '</h2>';
            echo '<p>' . esc_html($uk ? 'ID проєкту з рекламним блоком у UA Project Manager. Якщо активний блок знайдено, він має пріоритет над локальним банером.' : 'Project ID with an advertising block in UA Project Manager. An active linked block takes priority over the local banner.') . '</p>';
            $projects = class_exists('UAPM_Projects') ? UAPM_Projects::get_all(array('limit' => 200, 'orderby' => 'name', 'order' => 'ASC')) : array();
            if (is_array($projects) && !empty($projects)) {
                echo '<select name="' . esc_attr(self::option_key($slug)) . '[project_id]"><option value="0">' . esc_html($uk ? '— Не вибрано —' : '— Not selected —') . '</option>';
                foreach ($projects as $project) {
                    $pid = absint($project->id ?? 0);
                    if (!$pid) continue;
                    echo '<option value="' . $pid . '" ' . selected(absint($o['project_id']), $pid, false) . '>' . esc_html($project->name ?? ('Project #' . $pid)) . '</option>';
                }
                echo '</select>';
            } else {
                echo '<input type="number" min="0" name="' . esc_attr(self::option_key($slug)) . '[project_id]" value="' . absint($o['project_id']) . '">';
            }
            submit_button($uk ? 'Зберегти' : 'Save');
            echo '</form></div>';
        }

        public static function register_settings() {
            foreach (self::$items as $slug => $item) {
                register_setting('ua_tools_admin_promo_group_' . $slug, self::option_key($slug), array(
                    'type' => 'array',
                    'sanitize_callback' => function($value) {
                        $value = is_array($value) ? $value : array();
                        return array(
                            'enabled' => !empty($value['enabled']) ? 1 : 0,
                            'html' => current_user_can('unfiltered_html') ? (string)($value['html'] ?? '') : wp_kses_post((string)($value['html'] ?? '')),
                            'url' => esc_url_raw($value['url'] ?? ''),
                            'image_id' => absint($value['image_id'] ?? 0),
                            'project_id' => absint($value['project_id'] ?? 0),
                        );
                    },
                    'default' => array()
                ));
            }
        }

        private static function remote_project_ad($slug) {
            $url = 'https://uaserver.pp.ua/wp-json/uapm/v1/ad/' . rawurlencode((string) $slug);
            $response = wp_remote_get($url, array(
                'timeout' => 5,
                'redirection' => 2,
                'headers' => array('Accept' => 'application/json', 'User-Agent' => 'UA-Backup-Admin-Ads/2.4.2')
            ));
            if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) return null;
            $payload = json_decode((string) wp_remote_retrieve_body($response), true);
            if (!is_array($payload) || empty($payload['active']) || empty($payload['html'])) return null;
            return array('banner_html' => wp_kses_post((string) $payload['html']), 'banner_image' => '', 'target_url' => '');
        }

        private static function project_ad($project_id) {
            global $wpdb;
            if (!$project_id) return null;
            $table = $wpdb->prefix . 'uapm_ad_blocks';
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
            if ($exists !== $table) return null;
            $today = current_time('Y-m-d');
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT banner_html,banner_image,target_url,project_ids FROM {$table} WHERE status='active' AND start_date<=%s AND end_date>=%s ORDER BY id DESC LIMIT 50",
                $today, $today
            ), ARRAY_A);
            foreach ((array)$rows as $row) {
                $ids = json_decode((string)$row['project_ids'], true);
                if (is_array($ids) && in_array((int)$project_id, array_map('intval', $ids), true)) return $row;
            }
            return null;
        }

        public static function render_footer($slug) {
            if (!current_user_can('manage_options')) return;
            if (!function_exists('get_current_screen')) return;
            $screen = get_current_screen();
            $parent = self::$items[$slug]['parent'] ?? $slug;
            if (!$screen || false === strpos((string)$screen->id, $parent)) return;
            $o = get_option(self::option_key($slug), array());
            if (empty($o['enabled'])) return;
            $ad = self::remote_project_ad($slug);
            if (!$ad) $ad = self::project_ad(absint($o['project_id'] ?? 0));
            $html = '';
            if ($ad) {
                if (!empty($ad['banner_html'])) {
                    $html = wp_kses_post($ad['banner_html']);
                    if (!empty($ad['target_url']) && stripos($html, '<a ') === false) $html = '<a href="' . esc_url($ad['target_url']) . '" target="_blank" rel="noopener noreferrer">' . $html . '</a>';
                } elseif (!empty($ad['banner_image'])) $html = '<a href="' . esc_url($ad['target_url']) . '" target="_blank" rel="noopener noreferrer"><img src="' . esc_url($ad['banner_image']) . '" alt="" style="max-width:100%;height:auto"></a>';
            }
            if (!$html && !empty($o['html'])) {
                $html = current_user_can('unfiltered_html') ? $o['html'] : wp_kses_post($o['html']);
                if (!empty($o['url']) && stripos($html, '<a ') === false) $html = '<a href="' . esc_url($o['url']) . '" target="_blank" rel="noopener noreferrer">' . $html . '</a>';
            }
            if (!$html && !empty($o['image_id'])) {
                $src = wp_get_attachment_image_url((int)$o['image_id'], 'large');
                if ($src) { $img = '<img src="' . esc_url($src) . '" alt="" style="max-width:100%;height:auto">'; $html = !empty($o['url']) ? '<a href="' . esc_url($o['url']) . '" target="_blank" rel="noopener noreferrer">' . $img . '</a>' : $img; }
            }
            $uk = strpos((string)get_locale(), 'uk') === 0;
            echo '<div class="ua-tools-admin-promo" style="box-sizing:border-box;margin:24px 20px 12px 0;padding:14px 18px;background:#fff;border:1px solid #dcdcde;border-radius:8px;display:flex;align-items:center;justify-content:space-between;gap:18px;flex-wrap:wrap">';
            echo '<a href="https://uaserver.pp.ua" target="_blank" rel="noopener noreferrer" style="font-weight:700;text-decoration:none">' . esc_html($uk ? 'Всі плагіни' : 'All plugins') . '</a>';
            if ($html) echo '<div style="flex:1;min-width:240px;text-align:center">' . $html . '</div>';
            echo '</div>';
        }
    }
    add_action('admin_init', array('UA_Tools_Admin_Promo', 'register_settings'), 20);
}

if (class_exists('UA_Tools_Admin_Promo')) { UA_Tools_Admin_Promo::boot('ua-backup', 'UA Backup', 'ua-backup'); }
