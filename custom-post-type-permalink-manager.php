<?php
/**
 * Plugin Name: Custom Post Type Permalink Manager
 * Plugin URI: https://coweb.co.il
 * Description: Customize permalink structure for custom post types with a newsroom-like path structure
 * Version: 1.0.0
 * Author: Yaniv Sasson
 * Author URI: https://yanivsasson.com
 * License: GPL v2 or later
 * Text Domain: cpt-permalink-manager
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('CPTPM_VERSION', '1.0.0');
define('CPTPM_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('CPTPM_PLUGIN_URL', plugin_dir_url(__FILE__));

class Custom_Post_Type_Permalink_Manager {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('plugins_loaded', array($this, 'init'));
    }
    
    public function init() {
        // Load plugin textdomain
        load_plugin_textdomain('cpt-permalink-manager', false, dirname(plugin_basename(__FILE__)) . '/languages');
        
        // Admin functionality
        if (is_admin()) {
            add_action('admin_menu', array($this, 'add_admin_menu'));
            add_action('admin_init', array($this, 'register_settings'));
        }
        
        // Frontend functionality
        add_filter('register_post_type_args', array($this, 'modify_post_type_args'), 10, 2);
        add_filter('post_type_link', array($this, 'custom_post_type_permalink'), 10, 2);
        add_filter('wpseo_breadcrumb_links', array($this, 'custom_yoast_breadcrumb_links'));
        
        // Add rewrite rules for page-based archives
        add_action('init', array($this, 'add_page_rewrite_rules'), 20);
        
        // Intercept archive queries and load pages instead
        add_action('template_redirect', array($this, 'redirect_archives_to_pages'));
        
        // Add custom query var
        add_filter('query_vars', array($this, 'add_query_vars'));
        
        // Flush rewrite rules on activation
        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));
    }
    
    /**
     * Get plugin settings
     */
    private function get_settings() {
        // Get settings from database, with empty defaults (values should come from options page)
        return get_option('cptpm_settings', array(
            'base_path' => '',
            'post_types' => array(),
            'archive_labels' => array()
        ));
    }
    
    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_options_page(
            __('CPT Permalink Manager', 'cpt-permalink-manager'),
            __('CPT Permalinks', 'cpt-permalink-manager'),
            'manage_options',
            'cpt-permalink-manager',
            array($this, 'render_options_page')
        );
    }
    
    /**
     * Register settings
     */
    public function register_settings() {
        register_setting('cptpm_settings_group', 'cptpm_settings', array($this, 'sanitize_settings'));
    }
    
    /**
     * Sanitize settings
     */
    public function sanitize_settings($input) {
        $sanitized = array();
        
        if (isset($input['base_path'])) {
            $sanitized['base_path'] = sanitize_text_field($input['base_path']);
        }
        
        if (isset($input['post_types']) && is_array($input['post_types'])) {
            $sanitized['post_types'] = array();
            foreach ($input['post_types'] as $post_type => $config) {
                $sanitized['post_types'][sanitize_text_field($post_type)] = array(
                    'enabled' => isset($config['enabled']) ? 1 : 0,
                    'slug' => sanitize_text_field($config['slug']),
                    'archive_label' => sanitize_text_field($config['archive_label']),
                    'page_slug' => isset($config['page_slug']) ? sanitize_text_field($config['page_slug']) : ''
                );
            }
        }
        
        // Flush rewrite rules after saving
        add_option('cptpm_flush_rewrite_rules', true);
        
        return $sanitized;
    }
    
    /**
     * Render options page
     */
    public function render_options_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        
        $settings = $this->get_settings();
        $base_path = isset($settings['base_path']) ? $settings['base_path'] : 'newsroom';
        
        // Get all registered post types
        $post_types = get_post_types(array('public' => true, '_builtin' => false), 'objects');
        
        // Check if we need to flush rewrite rules
        if (get_option('cptpm_flush_rewrite_rules')) {
            flush_rewrite_rules();
            delete_option('cptpm_flush_rewrite_rules');
            echo '<div class="notice notice-success is-dismissible"><p>' . __('Rewrite rules flushed successfully!', 'cpt-permalink-manager') . '</p></div>';
        }
        ?>
        <div class="wrap">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
            
            <form action="options.php" method="post">
                <?php
                settings_fields('cptpm_settings_group');
                ?>
                
                <table class="form-table" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row">
                                <label for="base_path"><?php _e('Base Path', 'cpt-permalink-manager'); ?></label>
                            </th>
                            <td>
                                <input type="text" id="base_path" name="cptpm_settings[base_path]" value="<?php echo esc_attr($base_path); ?>" class="regular-text" />
                                <p class="description"><?php _e('Base path for custom post type URLs (e.g., "newsroom" will create URLs like: /newsroom/press-releases/post-name/)', 'cpt-permalink-manager'); ?></p>
                            </td>
                        </tr>
                    </tbody>
                </table>
                
                <h2><?php _e('Custom Post Types', 'cpt-permalink-manager'); ?></h2>
                <p><?php _e('Select which custom post types to modify and configure their URL structure:', 'cpt-permalink-manager'); ?></p>
                
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th style="width: 30px;"><?php _e('Enable', 'cpt-permalink-manager'); ?></th>
                            <th><?php _e('Post Type', 'cpt-permalink-manager'); ?></th>
                            <th><?php _e('URL Slug', 'cpt-permalink-manager'); ?></th>
                            <th><?php _e('Archive Label', 'cpt-permalink-manager'); ?></th>
                            <th><?php _e('Page Slug', 'cpt-permalink-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($post_types)) : ?>
                            <tr>
                                <td colspan="5"><?php _e('No custom post types found.', 'cpt-permalink-manager'); ?></td>
                            </tr>
                        <?php else : ?>
                            <?php foreach ($post_types as $post_type) : 
                                $post_type_name = $post_type->name;
                                $enabled = isset($settings['post_types'][$post_type_name]['enabled']) ? $settings['post_types'][$post_type_name]['enabled'] : 0;
                                $slug = isset($settings['post_types'][$post_type_name]['slug']) ? $settings['post_types'][$post_type_name]['slug'] : str_replace('_', '-', $post_type_name);
                                $archive_label = isset($settings['post_types'][$post_type_name]['archive_label']) ? $settings['post_types'][$post_type_name]['archive_label'] : $post_type->labels->name;
                                $page_slug = isset($settings['post_types'][$post_type_name]['page_slug']) ? $settings['post_types'][$post_type_name]['page_slug'] : '';
                            ?>
                                <tr>
                                    <td>
                                        <input type="checkbox" name="cptpm_settings[post_types][<?php echo esc_attr($post_type_name); ?>][enabled]" value="1" <?php checked($enabled, 1); ?> />
                                    </td>
                                    <td>
                                        <strong><?php echo esc_html($post_type->labels->name); ?></strong><br>
                                        <code><?php echo esc_html($post_type_name); ?></code>
                                    </td>
                                    <td>
                                        <input type="text" name="cptpm_settings[post_types][<?php echo esc_attr($post_type_name); ?>][slug]" value="<?php echo esc_attr($slug); ?>" class="regular-text" />
                                        <p class="description"><?php echo esc_html($base_path ? $base_path . '/' : ''); ?><strong><?php echo esc_html($slug); ?></strong>/post-name/</p>
                                        <p class="description"><strong><?php _e('URL Slug:', 'cpt-permalink-manager'); ?></strong> <?php _e('The slug used in the URL path (e.g., "events", "in-the-media")', 'cpt-permalink-manager'); ?></p>
                                    </td>
                                    <td>
                                        <input type="text" name="cptpm_settings[post_types][<?php echo esc_attr($post_type_name); ?>][archive_label]" value="<?php echo esc_attr($archive_label); ?>" class="regular-text" />
                                        <p class="description"><?php _e('Label used in breadcrumbs', 'cpt-permalink-manager'); ?></p>
                                    </td>
                                    <td>
                                        <input type="text" name="cptpm_settings[post_types][<?php echo esc_attr($post_type_name); ?>][page_slug]" value="<?php echo esc_attr($page_slug); ?>" class="regular-text" />
                                        <p class="description"><strong><?php _e('Page Slug:', 'cpt-permalink-manager'); ?></strong> <?php _e('The WordPress page slug that will be loaded when someone visits the archive URL. This is the page that contains your archive content (e.g., "newsroom")', 'cpt-permalink-manager'); ?></p>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
                
                <?php submit_button(); ?>
            </form>
            
            <div class="card" style="max-width: 800px; margin-top: 20px;">
                <h2><?php _e('How to Use', 'cpt-permalink-manager'); ?></h2>
                <ol>
                    <li><?php _e('Enter a base path (e.g., "newsroom")', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Enable the custom post types you want to modify', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Configure the URL slug for each post type', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Set the archive label for breadcrumbs', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Enter the page slug to use for archive pages (e.g., "newsroom")', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Click "Save Changes" - rewrite rules will be flushed automatically', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Go to Settings → Permalinks and click "Save Changes" to ensure rewrite rules are updated', 'cpt-permalink-manager'); ?></li>
                </ol>
            </div>
        </div>
        <?php
    }
    
    /**
     * Modify post type arguments
     */
    public function modify_post_type_args($args, $post_type) {
        $settings = $this->get_settings();
        
        if (!isset($settings['post_types'][$post_type]['enabled']) || !$settings['post_types'][$post_type]['enabled']) {
            return $args;
        }
        
        $base_path = isset($settings['base_path']) ? $settings['base_path'] : 'newsroom';
        $slug = isset($settings['post_types'][$post_type]['slug']) ? $settings['post_types'][$post_type]['slug'] : str_replace('_', '-', $post_type);
        
        $args['rewrite'] = array(
            'slug' => $base_path . '/' . $slug,
            'with_front' => false,
        );
        
        // Disable archive - we'll use pages instead
        $args['has_archive'] = false;
        
        return $args;
    }
    
    /**
     * Custom post type permalink
     */
    public function custom_post_type_permalink($post_link, $post) {
        $settings = $this->get_settings();
        
        if (!isset($settings['post_types'][$post->post_type]['enabled']) || !$settings['post_types'][$post->post_type]['enabled']) {
            return $post_link;
        }
        
        $base_path = isset($settings['base_path']) ? $settings['base_path'] : 'newsroom';
        $slug = isset($settings['post_types'][$post->post_type]['slug']) ? $settings['post_types'][$post->post_type]['slug'] : str_replace('_', '-', $post->post_type);
        
        $post_link = home_url($base_path . '/' . $slug . '/' . $post->post_name . '/');
        
        return $post_link;
    }
    
    /**
     * Custom Yoast breadcrumb links
     */
    public function custom_yoast_breadcrumb_links($links) {
        if (!is_array($links) || empty($links)) {
            return $links;
        }
        
        $settings = $this->get_settings();
        $base_path = isset($settings['base_path']) ? $settings['base_path'] : 'newsroom';
        
        // Get current post type
        $post_type = get_post_type();
        
        // Check if this post type is enabled
        if (!isset($settings['post_types'][$post_type]['enabled']) || !$settings['post_types'][$post_type]['enabled']) {
            return $links;
        }
        
        $slug = isset($settings['post_types'][$post_type]['slug']) ? $settings['post_types'][$post_type]['slug'] : str_replace('_', '-', $post_type);
        $archive_label = isset($settings['post_types'][$post_type]['archive_label']) ? $settings['post_types'][$post_type]['archive_label'] : ucfirst(str_replace('_', ' ', $post_type));
        $archive_url = home_url($base_path . '/' . $slug . '/');
        
        $new_links = array();
        $archive_found = false;
        $post_link = null;
        $is_single = is_singular($post_type);
        
        foreach ($links as $index => $link) {
            // Keep the Home link as is
            if ($index === 0) {
                $new_links[] = $link;
                continue;
            }
            
            // If this is the last link and we're on a single post, it's the post title - save it
            if ($is_single && $index === count($links) - 1) {
                $post_link = $link;
                continue;
            }
            
            // Check if this is an archive link (old or new)
            $is_archive_link = false;
            if (isset($link['url'])) {
                $url = trailingslashit($link['url']);
                
                // Check for old archive URLs
                if (strpos($url, '/' . $post_type . '/') !== false || 
                    strpos($url, '/' . $post_type) !== false ||
                    strpos($url, '/news/') !== false) {
                    $is_archive_link = true;
                }
                // Check for new archive URLs
                elseif ((strpos($url, $base_path . '/' . $slug . '/') !== false && !$is_single) ||
                        (strpos($url, $base_path . '/' . $slug) !== false && strpos($url, $base_path . '/' . $slug . '/') === false)) {
                    $is_archive_link = true;
                }
            }
            
            // Skip archive links - we'll add new ones
            if ($is_archive_link) {
                $archive_found = true;
                continue;
            }
            
            // Add other links
            $new_links[] = $link;
        }
        
        // Add base path (e.g., Newsroom) if not already there
        $has_base_path = false;
        foreach ($new_links as $link) {
            if (isset($link['url']) && strpos($link['url'], $base_path) !== false && 
                strpos($link['url'], $base_path . '/' . $slug) === false) {
                $has_base_path = true;
                break;
            }
        }
        
        if (!$has_base_path) {
            // Insert base path right after Home
            $home_link = array_shift($new_links);
            $new_links = array_merge(
                array($home_link),
                array(array(
                    'url' => home_url($base_path . '/'),
                    'text' => ucfirst($base_path)
                )),
                $new_links
            );
        }
        
        // Add archive link if we found one or if we're on a single post
        if ($archive_found || $is_single) {
            $new_links[] = array(
                'url' => $archive_url,
                'text' => $archive_label
            );
        }
        
        // Always add the post title if we're on a single post
        if ($is_single && $post_link) {
            $new_links[] = $post_link;
        }
        
        return $new_links;
    }
    
    /**
     * Add rewrite rules to map archive URLs to pages
     */
    public function add_page_rewrite_rules() {
        $settings = $this->get_settings();
        $base_path = isset($settings['base_path']) ? $settings['base_path'] : '';
        
        // Only proceed if base_path is set
        if (empty($base_path)) {
            return;
        }
        
        if (isset($settings['post_types']) && is_array($settings['post_types'])) {
            foreach ($settings['post_types'] as $post_type => $config) {
                if (isset($config['enabled']) && $config['enabled'] && !empty($config['page_slug'])) {
                    $slug = isset($config['slug']) ? $config['slug'] : str_replace('_', '-', $post_type);
                    $archive_url = $base_path . '/' . $slug;
                    $page_slug = $config['page_slug'];
                    
                    // Verify the page exists before adding rewrite rule
                    $page = get_page_by_path($page_slug);
                    if (!$page) {
                        continue; // Skip if page doesn't exist
                    }
                    
                    // Add rewrite rule to map archive URL to page (use 'top' priority to ensure it's checked first)
                    // The pattern uses ^ to match from the start and /?$ to optionally match trailing slash
                    add_rewrite_rule(
                        '^' . preg_quote($archive_url, '/') . '/?$',
                        'index.php?pagename=' . $page_slug . '&cptpm_archive=' . $post_type,
                        'top'
                    );
                }
            }
        }
    }
    
    /**
     * Add custom query vars
     */
    public function add_query_vars($vars) {
        $vars[] = 'cptpm_archive';
        return $vars;
    }
    
    /**
     * Redirect archive queries to pages
     */
    public function redirect_archives_to_pages() {
        // Handle the custom query var from rewrite rules first
        $cptpm_archive = get_query_var('cptpm_archive');
        if ($cptpm_archive && is_page()) {
            // The page is already loaded via rewrite rule
            // The rewrite rule should have handled this, so we're good
            return;
        }
        
        // Check if this is a post type archive query that wasn't caught by rewrite rules
        if (is_post_type_archive()) {
            $post_type = get_query_var('post_type');
            
            // Handle array case (sometimes post_type is an array)
            if (is_array($post_type)) {
                $post_type = reset($post_type);
            }
            
            $settings = $this->get_settings();
            
            // Check if this post type is enabled and should use a page
            if (isset($settings['post_types'][$post_type]['enabled']) && $settings['post_types'][$post_type]['enabled']) {
                $page_slug = isset($settings['post_types'][$post_type]['page_slug']) ? $settings['post_types'][$post_type]['page_slug'] : '';
                
                if (!empty($page_slug)) {
                    // Find the page by slug
                    $page = get_page_by_path($page_slug);
                    
                    if ($page) {
                        // Redirect to the page URL
                        wp_redirect(get_permalink($page->ID), 301);
                        exit;
                    }
                }
            }
        }
    }
    
    /**
     * Plugin activation
     */
    public function activate() {
        flush_rewrite_rules();
    }
    
    /**
     * Plugin deactivation
     */
    public function deactivate() {
        flush_rewrite_rules();
    }
}

// Initialize the plugin
Custom_Post_Type_Permalink_Manager::get_instance();

