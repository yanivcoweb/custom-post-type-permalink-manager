<?php
/**
 * Plugin Name: Custom Post Type Permalink Manager
 * Plugin URI: https://coweb.co.il
 * Description: Customize permalink structure for post types and taxonomies with separate base paths and dynamic placeholders (%category%, %year%, etc.)
 * Version: 2.2.2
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
define('CPTPM_VERSION', '2.2.2');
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
        add_filter('register_taxonomy_args', array($this, 'modify_taxonomy_args'), 10, 2);
        add_filter('post_type_link', array($this, 'custom_post_type_permalink'), 10, 2);
        add_filter('post_link', array($this, 'custom_post_permalink'), 10, 2); // For regular posts
        add_filter('term_link', array($this, 'custom_taxonomy_term_link'), 10, 3); // For taxonomy terms
        add_filter('wpseo_breadcrumb_links', array($this, 'custom_yoast_breadcrumb_links'));
        
        // Add rewrite rules for page-based archives and custom permalinks
        add_action('init', array($this, 'add_page_rewrite_rules'), 20);
        add_action('init', array($this, 'add_custom_rewrite_rules'), 20);
        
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
            'base_path' => '', // Legacy global base path for backward compatibility
            'post_types' => array(),
            'taxonomies' => array(),
            'archive_labels' => array()
        ));
    }
    
    /**
     * Get base path for a specific post type
     */
    private function get_base_path_for_post_type($post_type) {
        $settings = $this->get_settings();
        
        // Check if post type has its own base path
        if (isset($settings['post_types'][$post_type]['base_path']) && !empty($settings['post_types'][$post_type]['base_path'])) {
            return $settings['post_types'][$post_type]['base_path'];
        }
        
        // Fall back to global base path for backward compatibility
        return isset($settings['base_path']) ? $settings['base_path'] : '';
    }
    
    /**
     * Replace permalink placeholders with actual values
     * Supports: %category%, %post_type%, %year%, %month%, %day%
     */
    private function replace_permalink_placeholders($slug, $post) {
        // Replace %category% with the primary category slug
        // For custom post types, automatically find the appropriate taxonomy
        if (strpos($slug, '%category%') !== false) {
            $taxonomy = $this->get_primary_taxonomy_for_post_type($post->post_type);
            $category_slug = $this->get_primary_term_slug($post, $taxonomy);
            $slug = str_replace('%category%', $category_slug, $slug);
        }
        
        // Replace %post_type% with the post type name
        if (strpos($slug, '%post_type%') !== false) {
            $slug = str_replace('%post_type%', $post->post_type, $slug);
        }
        
        // Replace date placeholders
        if (strpos($slug, '%year%') !== false) {
            $slug = str_replace('%year%', get_the_date('Y', $post), $slug);
        }
        if (strpos($slug, '%month%') !== false) {
            $slug = str_replace('%month%', get_the_date('m', $post), $slug);
        }
        if (strpos($slug, '%day%') !== false) {
            $slug = str_replace('%day%', get_the_date('d', $post), $slug);
        }
        
        // Support for custom taxonomies (e.g., %newsroom_categories%)
        if (preg_match_all('/%([a-z_]+)%/', $slug, $matches)) {
            foreach ($matches[1] as $taxonomy) {
                if ($taxonomy !== 'category' && $taxonomy !== 'post_type' && 
                    $taxonomy !== 'year' && $taxonomy !== 'month' && $taxonomy !== 'day' &&
                    taxonomy_exists($taxonomy)) {
                    $term_slug = $this->get_primary_term_slug($post, $taxonomy);
                    $slug = str_replace('%' . $taxonomy . '%', $term_slug, $slug);
                }
            }
        }
        
        return $slug;
    }
    
    /**
     * Get the primary taxonomy for a post type
     * Returns 'category' for regular posts, or the first public taxonomy for custom post types
     */
    private function get_primary_taxonomy_for_post_type($post_type) {
        // For regular posts, use 'category'
        if ($post_type === 'post') {
            return 'category';
        }
        
        // Get all taxonomies associated with this post type
        $taxonomies = get_object_taxonomies($post_type, 'objects');
        
        if (empty($taxonomies)) {
            return 'category'; // Fallback
        }
        
        // First, look for hierarchical (category-like) taxonomies
        foreach ($taxonomies as $taxonomy) {
            if ($taxonomy->public && $taxonomy->hierarchical && !in_array($taxonomy->name, array('post_tag', 'post_format'))) {
                return $taxonomy->name;
            }
        }
        
        // If no hierarchical taxonomy found, use the first public taxonomy
        foreach ($taxonomies as $taxonomy) {
            if ($taxonomy->public && !in_array($taxonomy->name, array('post_tag', 'post_format'))) {
                return $taxonomy->name;
            }
        }
        
        // Fallback to category
        return 'category';
    }
    
    /**
     * Get the primary term slug for a post (or first term if no primary)
     */
    private function get_primary_term_slug($post, $taxonomy) {
        // Ensure we have a valid post object with an ID
        if (!is_object($post) || !isset($post->ID) || !$post->ID) {
            return 'uncategorized';
        }
        
        // Try to get Yoast primary term if available
        if (class_exists('WPSEO_Primary_Term')) {
            $primary_term = new WPSEO_Primary_Term($taxonomy, $post->ID);
            $primary_term_id = $primary_term->get_primary_term();
            if ($primary_term_id) {
                $term = get_term($primary_term_id, $taxonomy);
                if ($term && !is_wp_error($term)) {
                    return $term->slug;
                }
            }
        }
        
        // Get the first term from the specified taxonomy
        $terms = get_the_terms($post->ID, $taxonomy);
        if ($terms && !is_wp_error($terms) && !empty($terms)) {
            // Sort by term_order if available (for manually ordered terms)
            if (isset($terms[0]->term_order)) {
                usort($terms, function($a, $b) {
                    return $a->term_order - $b->term_order;
                });
            }
            $first_term = reset($terms);
            return $first_term->slug;
        }
        
        // If no terms found in the specified taxonomy, try to find ANY term from ANY taxonomy
        // This is a fallback to prevent 'uncategorized' when the post has terms in other taxonomies
        $all_taxonomies = get_object_taxonomies($post->post_type);
        foreach ($all_taxonomies as $tax) {
            if ($tax === $taxonomy) continue; // Already tried this one
            $terms = get_the_terms($post->ID, $tax);
            if ($terms && !is_wp_error($terms) && !empty($terms)) {
                $first_term = reset($terms);
                return $first_term->slug;
            }
        }
        
        // Return 'uncategorized' only if truly no terms found
        return 'uncategorized';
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
        
        // Keep legacy global base_path for backward compatibility
        if (isset($input['base_path'])) {
            $sanitized['base_path'] = sanitize_text_field($input['base_path']);
        }
        
        // Get existing settings to preserve previously enabled post types
        $existing_settings = $this->get_settings();
        
        if (isset($input['post_types']) && is_array($input['post_types'])) {
            $sanitized['post_types'] = array();
            foreach ($input['post_types'] as $post_type => $config) {
                $is_enabled = isset($config['enabled']) && $config['enabled'] == 1;
                $was_previously_enabled = isset($existing_settings['post_types'][$post_type]['enabled']) && $existing_settings['post_types'][$post_type]['enabled'] == 1;
                
                // Only save configuration for enabled post types or previously enabled ones
                // This prevents all post types from being saved when only one is enabled
                if ($is_enabled || $was_previously_enabled) {
                    $sanitized['post_types'][sanitize_text_field($post_type)] = array(
                        'enabled' => $is_enabled ? 1 : 0,
                        'base_path' => isset($config['base_path']) ? sanitize_text_field($config['base_path']) : '',
                        'slug' => isset($config['slug']) ? $this->sanitize_slug_field($config['slug']) : '',
                        'archive_label' => isset($config['archive_label']) ? sanitize_text_field($config['archive_label']) : '',
                        'page_slug' => isset($config['page_slug']) ? sanitize_text_field($config['page_slug']) : ''
                    );
                }
            }
        }
        
        // Sanitize taxonomies configuration
        if (isset($input['taxonomies']) && is_array($input['taxonomies'])) {
            $sanitized['taxonomies'] = array();
            foreach ($input['taxonomies'] as $taxonomy => $config) {
                $is_enabled = isset($config['enabled']) && $config['enabled'] == 1;
                $was_previously_enabled = isset($existing_settings['taxonomies'][$taxonomy]['enabled']) && $existing_settings['taxonomies'][$taxonomy]['enabled'] == 1;
                
                // Only save configuration for enabled taxonomies or previously enabled ones
                if ($is_enabled || $was_previously_enabled) {
                    $sanitized['taxonomies'][sanitize_text_field($taxonomy)] = array(
                        'enabled' => $is_enabled ? 1 : 0,
                        'base_path' => isset($config['base_path']) ? sanitize_text_field($config['base_path']) : '',
                        'slug' => isset($config['slug']) ? $this->sanitize_slug_field($config['slug']) : '',
                        'archive_label' => isset($config['archive_label']) ? sanitize_text_field($config['archive_label']) : ''
                    );
                }
            }
        }
        
        // Flush rewrite rules after saving
        add_option('cptpm_flush_rewrite_rules', true);
        
        return $sanitized;
    }
    
    /**
     * Sanitize slug field while preserving placeholder patterns
     */
    private function sanitize_slug_field($slug) {
        // First, unslash to handle WordPress escaping
        $slug = wp_unslash($slug);
        
        // Remove any HTML tags
        $slug = wp_strip_all_tags($slug);
        
        // Preserve placeholders by temporarily replacing them
        $placeholders = array(
            '%category%' => '___CATEGORY___',
            '%post_type%' => '___POSTTYPE___',
            '%year%' => '___YEAR___',
            '%month%' => '___MONTH___',
            '%day%' => '___DAY___'
        );
        
        // Also preserve custom taxonomy placeholders (e.g., %newsroom_categories%)
        if (preg_match_all('/%([a-z_]+)%/', $slug, $matches)) {
            foreach ($matches[0] as $match) {
                $placeholder_key = strtoupper(str_replace('%', '', $match));
                $placeholders[$match] = '___' . $placeholder_key . '___';
            }
        }
        
        // Replace placeholders with safe tokens
        $slug = str_replace(array_keys($placeholders), array_values($placeholders), $slug);
        
        // Sanitize the slug
        $slug = sanitize_text_field($slug);
        
        // Restore placeholders
        $slug = str_replace(array_values($placeholders), array_keys($placeholders), $slug);
        
        return $slug;
    }
    
    /**
     * Render options page
     */
    public function render_options_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        
        $settings = $this->get_settings();
        $global_base_path = isset($settings['base_path']) ? $settings['base_path'] : '';
        
        // Get all registered post types including regular posts
        $post_types = get_post_types(array('public' => true), 'objects');
        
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
                                <label for="base_path"><?php _e('Global Base Path (Legacy)', 'cpt-permalink-manager'); ?></label>
                            </th>
                            <td>
                                <input type="text" id="base_path" name="cptpm_settings[base_path]" value="<?php echo esc_attr($global_base_path); ?>" class="regular-text" />
                                <p class="description"><?php _e('Legacy global base path (optional). Each post type now has its own base path below. Leave blank if not using legacy settings.', 'cpt-permalink-manager'); ?></p>
                            </td>
                        </tr>
                    </tbody>
                </table>
                
                <h2><?php _e('Post Types Configuration', 'cpt-permalink-manager'); ?></h2>
                <p><?php _e('Configure URL structure for each post type (including regular posts):', 'cpt-permalink-manager'); ?></p>
                
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th style="width: 30px;"><?php _e('Enable', 'cpt-permalink-manager'); ?></th>
                            <th><?php _e('Post Type', 'cpt-permalink-manager'); ?></th>
                            <th><?php _e('Base Path', 'cpt-permalink-manager'); ?></th>
                            <th><?php _e('URL Slug', 'cpt-permalink-manager'); ?></th>
                            <th><?php _e('Archive Label', 'cpt-permalink-manager'); ?></th>
                            <th><?php _e('Page Slug', 'cpt-permalink-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($post_types)) : ?>
                            <tr>
                                <td colspan="6"><?php _e('No post types found.', 'cpt-permalink-manager'); ?></td>
                            </tr>
                        <?php else : ?>
                            <?php foreach ($post_types as $post_type) : 
                                $post_type_name = $post_type->name;
                                $enabled = isset($settings['post_types'][$post_type_name]['enabled']) ? $settings['post_types'][$post_type_name]['enabled'] : 0;
                                $base_path = isset($settings['post_types'][$post_type_name]['base_path']) ? $settings['post_types'][$post_type_name]['base_path'] : '';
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
                                        <input type="text" name="cptpm_settings[post_types][<?php echo esc_attr($post_type_name); ?>][base_path]" value="<?php echo esc_attr($base_path); ?>" class="regular-text" placeholder="<?php echo esc_attr($global_base_path); ?>" />
                                        <p class="description"><?php _e('Base path for this post type (e.g., "newsroom", "blog")', 'cpt-permalink-manager'); ?></p>
                                    </td>
                                    <td>
                                        <input type="text" name="cptpm_settings[post_types][<?php echo esc_attr($post_type_name); ?>][slug]" value="<?php echo esc_attr($slug); ?>" class="regular-text" />
                                        <?php 
                                        $preview_base = $base_path ? $base_path : ($global_base_path ? $global_base_path : '');
                                        $preview_url = $preview_base ? $preview_base . '/' . $slug : $slug;
                                        ?>
                                        <p class="description"><?php echo esc_html($preview_url); ?>/post-name/</p>
                                        <p class="description"><strong><?php _e('URL Slug:', 'cpt-permalink-manager'); ?></strong> <?php _e('The slug used in the URL path. Supports placeholders like %category%, %year%, etc. (e.g., "events", "%category%", "%year%/%month%")', 'cpt-permalink-manager'); ?></p>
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
                
                <h2><?php _e('Taxonomy Configuration', 'cpt-permalink-manager'); ?></h2>
                <p><?php _e('Configure URL structure for each taxonomy (including categories and tags):', 'cpt-permalink-manager'); ?></p>
                
                <?php
                // Get all registered taxonomies
                $taxonomies = get_taxonomies(array('public' => true), 'objects');
                ?>
                
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th style="width: 30px;"><?php _e('Enable', 'cpt-permalink-manager'); ?></th>
                            <th><?php _e('Taxonomy', 'cpt-permalink-manager'); ?></th>
                            <th><?php _e('Base Path', 'cpt-permalink-manager'); ?></th>
                            <th><?php _e('URL Slug', 'cpt-permalink-manager'); ?></th>
                            <th><?php _e('Archive Label', 'cpt-permalink-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($taxonomies)) : ?>
                            <tr>
                                <td colspan="5"><?php _e('No taxonomies found.', 'cpt-permalink-manager'); ?></td>
                            </tr>
                        <?php else : ?>
                            <?php foreach ($taxonomies as $taxonomy) : 
                                $taxonomy_name = $taxonomy->name;
                                $enabled = isset($settings['taxonomies'][$taxonomy_name]['enabled']) ? $settings['taxonomies'][$taxonomy_name]['enabled'] : 0;
                                $base_path = isset($settings['taxonomies'][$taxonomy_name]['base_path']) ? $settings['taxonomies'][$taxonomy_name]['base_path'] : '';
                                
                                // Safely get default slug from taxonomy rewrite settings
                                $default_slug = $taxonomy_name;
                                if (isset($taxonomy->rewrite) && is_array($taxonomy->rewrite) && isset($taxonomy->rewrite['slug'])) {
                                    $default_slug = $taxonomy->rewrite['slug'];
                                }
                                $slug = isset($settings['taxonomies'][$taxonomy_name]['slug']) ? $settings['taxonomies'][$taxonomy_name]['slug'] : $default_slug;
                                
                                $archive_label = isset($settings['taxonomies'][$taxonomy_name]['archive_label']) ? $settings['taxonomies'][$taxonomy_name]['archive_label'] : $taxonomy->labels->name;
                            ?>
                                <tr>
                                    <td>
                                        <input type="checkbox" name="cptpm_settings[taxonomies][<?php echo esc_attr($taxonomy_name); ?>][enabled]" value="1" <?php checked($enabled, 1); ?> />
                                    </td>
                                    <td>
                                        <strong><?php echo esc_html($taxonomy->labels->name); ?></strong><br>
                                        <code><?php echo esc_html($taxonomy_name); ?></code>
                                    </td>
                                    <td>
                                        <input type="text" name="cptpm_settings[taxonomies][<?php echo esc_attr($taxonomy_name); ?>][base_path]" value="<?php echo esc_attr($base_path); ?>" class="regular-text" placeholder="<?php echo esc_attr($global_base_path); ?>" />
                                        <p class="description"><?php _e('Base path for this taxonomy (e.g., "topics", "tags")', 'cpt-permalink-manager'); ?></p>
                                    </td>
                                    <td>
                                        <input type="text" name="cptpm_settings[taxonomies][<?php echo esc_attr($taxonomy_name); ?>][slug]" value="<?php echo esc_attr($slug); ?>" class="regular-text" />
                                        <?php 
                                        $preview_base = $base_path ? $base_path : ($global_base_path ? $global_base_path : '');
                                        $preview_url = $preview_base ? $preview_base . '/' . $slug : $slug;
                                        ?>
                                        <p class="description"><?php echo esc_html($preview_url); ?>/term-name/</p>
                                        <p class="description"><strong><?php _e('URL Slug:', 'cpt-permalink-manager'); ?></strong> <?php _e('The slug used in the URL path for taxonomy terms (e.g., "categories", "topics")', 'cpt-permalink-manager'); ?></p>
                                    </td>
                                    <td>
                                        <input type="text" name="cptpm_settings[taxonomies][<?php echo esc_attr($taxonomy_name); ?>][archive_label]" value="<?php echo esc_attr($archive_label); ?>" class="regular-text" />
                                        <p class="description"><?php _e('Label used in breadcrumbs', 'cpt-permalink-manager'); ?></p>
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
                
                <h3><?php _e('Post Types Configuration', 'cpt-permalink-manager'); ?></h3>
                <ol>
                    <li><?php _e('Enable the post types you want to modify', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Enter a base path for each post type (e.g., "newsroom", "blog")', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Configure the URL slug for each post type (supports placeholders - see below)', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Set the archive label for breadcrumbs', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Enter the page slug to use for archive pages (e.g., "newsroom")', 'cpt-permalink-manager'); ?></li>
                </ol>
                
                <h3><?php _e('Taxonomy Configuration', 'cpt-permalink-manager'); ?></h3>
                <ol>
                    <li><?php _e('Enable the taxonomies you want to modify (categories, tags, custom taxonomies)', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Enter a base path for each taxonomy (e.g., "topics", "tags")', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Configure the URL slug for each taxonomy (e.g., "category", "tag")', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Set the archive label for breadcrumbs', 'cpt-permalink-manager'); ?></li>
                </ol>
                
                <p><strong><?php _e('Important:', 'cpt-permalink-manager'); ?></strong></p>
                <ol>
                    <li><?php _e('Click "Save Changes" - rewrite rules will be flushed automatically', 'cpt-permalink-manager'); ?></li>
                    <li><?php _e('Go to Settings → Permalinks and click "Save Changes" to ensure rewrite rules are updated', 'cpt-permalink-manager'); ?></li>
                </ol>
                
                <h3><?php _e('URL Slug Placeholders', 'cpt-permalink-manager'); ?></h3>
                <p><?php _e('You can use the following placeholders in the URL Slug field to create dynamic URLs:', 'cpt-permalink-manager'); ?></p>
                <ul>
                    <li><code>%category%</code> - <?php _e('Smart category detection: uses "category" for regular posts, and automatically finds the primary taxonomy for custom post types (e.g., newsroom_categories for newsroom posts)', 'cpt-permalink-manager'); ?></li>
                    <li><code>%year%</code> - <?php _e('4-digit year (e.g., 2024)', 'cpt-permalink-manager'); ?></li>
                    <li><code>%month%</code> - <?php _e('2-digit month (e.g., 01-12)', 'cpt-permalink-manager'); ?></li>
                    <li><code>%day%</code> - <?php _e('2-digit day (e.g., 01-31)', 'cpt-permalink-manager'); ?></li>
                    <li><code>%post_type%</code> - <?php _e('The post type name', 'cpt-permalink-manager'); ?></li>
                    <li><code>%taxonomy_name%</code> - <?php _e('Specify an exact taxonomy (e.g., %newsroom_categories% or %product_categories%)', 'cpt-permalink-manager'); ?></li>
                </ul>
                
                <h3><?php _e('Post Type URL Structure Examples', 'cpt-permalink-manager'); ?></h3>
                <ul>
                    <li><strong><?php _e('Static Path:', 'cpt-permalink-manager'); ?></strong> <?php _e('Slug: "articles" → /blog/articles/post-name/', 'cpt-permalink-manager'); ?></li>
                    <li><strong><?php _e('With Category:', 'cpt-permalink-manager'); ?></strong> <?php _e('Slug: "%category%" → /blog/technology/post-name/', 'cpt-permalink-manager'); ?></li>
                    <li><strong><?php _e('With Date:', 'cpt-permalink-manager'); ?></strong> <?php _e('Slug: "%year%/%month%" → /blog/2024/01/post-name/', 'cpt-permalink-manager'); ?></li>
                    <li><strong><?php _e('Combined:', 'cpt-permalink-manager'); ?></strong> <?php _e('Slug: "%category%/%year%" → /blog/technology/2024/post-name/', 'cpt-permalink-manager'); ?></li>
                    <li><strong><?php _e('Custom Taxonomy:', 'cpt-permalink-manager'); ?></strong> <?php _e('Slug: "%newsroom_categories%" → /newsroom/press-releases/post-name/', 'cpt-permalink-manager'); ?></li>
                </ul>
                
                <h3><?php _e('Taxonomy URL Structure Examples', 'cpt-permalink-manager'); ?></h3>
                <ul>
                    <li><strong><?php _e('Category with base path:', 'cpt-permalink-manager'); ?></strong> <?php _e('Base path: "blog", Slug: "category" → /blog/category/term-name/', 'cpt-permalink-manager'); ?></li>
                    <li><strong><?php _e('Tags without base path:', 'cpt-permalink-manager'); ?></strong> <?php _e('Slug: "tag" → /tag/term-name/', 'cpt-permalink-manager'); ?></li>
                    <li><strong><?php _e('Custom taxonomy:', 'cpt-permalink-manager'); ?></strong> <?php _e('Base path: "newsroom", Slug: "topics" → /newsroom/topics/term-name/', 'cpt-permalink-manager'); ?></li>
                </ul>
                
                <p><strong><?php _e('Note:', 'cpt-permalink-manager'); ?></strong> <?php _e('If a post doesn\'t have a category or taxonomy term assigned, "uncategorized" will be used in the URL.', 'cpt-permalink-manager'); ?></p>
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
        
        $base_path = $this->get_base_path_for_post_type($post_type);
        $slug = isset($settings['post_types'][$post_type]['slug']) ? $settings['post_types'][$post_type]['slug'] : str_replace('_', '-', $post_type);
        
        // Build the rewrite slug
        $rewrite_slug = $base_path ? $base_path . '/' . $slug : $slug;
        
        $args['rewrite'] = array(
            'slug' => $rewrite_slug,
            'with_front' => false,
        );
        
        // Disable archive - we'll use pages instead
        $args['has_archive'] = false;
        
        return $args;
    }
    
    /**
     * Modify taxonomy arguments
     */
    public function modify_taxonomy_args($args, $taxonomy) {
        $settings = $this->get_settings();
        
        if (!isset($settings['taxonomies'][$taxonomy]['enabled']) || !$settings['taxonomies'][$taxonomy]['enabled']) {
            return $args;
        }
        
        $base_path = isset($settings['taxonomies'][$taxonomy]['base_path']) ? $settings['taxonomies'][$taxonomy]['base_path'] : '';
        $slug = isset($settings['taxonomies'][$taxonomy]['slug']) ? $settings['taxonomies'][$taxonomy]['slug'] : $taxonomy;
        
        // Build the rewrite slug
        $rewrite_slug = $base_path ? $base_path . '/' . $slug : $slug;
        
        // Ensure rewrite is set and is an array
        if (!isset($args['rewrite']) || !is_array($args['rewrite'])) {
            $args['rewrite'] = array();
        }
        
        $args['rewrite']['slug'] = $rewrite_slug;
        $args['rewrite']['with_front'] = false;
        
        return $args;
    }
    
    /**
     * Custom taxonomy term link
     */
    public function custom_taxonomy_term_link($term_link, $term, $taxonomy) {
        $settings = $this->get_settings();
        
        if (!isset($settings['taxonomies'][$taxonomy]['enabled']) || !$settings['taxonomies'][$taxonomy]['enabled']) {
            return $term_link;
        }
        
        $base_path = isset($settings['taxonomies'][$taxonomy]['base_path']) ? $settings['taxonomies'][$taxonomy]['base_path'] : '';
        $slug = isset($settings['taxonomies'][$taxonomy]['slug']) ? $settings['taxonomies'][$taxonomy]['slug'] : $taxonomy;
        
        // Build the term link
        $term_slug = is_object($term) ? $term->slug : $term;
        $permalink_parts = array_filter(array($base_path, $slug, $term_slug));
        $term_link = home_url(implode('/', $permalink_parts) . '/');
        
        return $term_link;
    }
    
    /**
     * Custom post type permalink
     */
    public function custom_post_type_permalink($post_link, $post) {
        $settings = $this->get_settings();
        
        if (!isset($settings['post_types'][$post->post_type]['enabled']) || !$settings['post_types'][$post->post_type]['enabled']) {
            return $post_link;
        }
        
        $base_path = $this->get_base_path_for_post_type($post->post_type);
        $slug = isset($settings['post_types'][$post->post_type]['slug']) ? $settings['post_types'][$post->post_type]['slug'] : str_replace('_', '-', $post->post_type);
        
        // Replace placeholders in slug (e.g., %category%, %year%, etc.)
        $slug = $this->replace_permalink_placeholders($slug, $post);
        
        // Build the permalink
        $permalink_parts = array_filter(array($base_path, $slug, $post->post_name));
        $post_link = home_url(implode('/', $permalink_parts) . '/');
        
        return $post_link;
    }
    
    /**
     * Custom post permalink (for regular posts)
     */
    public function custom_post_permalink($post_link, $post) {
        $settings = $this->get_settings();
        
        // Check if regular posts are enabled
        if (!isset($settings['post_types']['post']['enabled']) || !$settings['post_types']['post']['enabled']) {
            return $post_link;
        }
        
        $base_path = $this->get_base_path_for_post_type('post');
        $slug = isset($settings['post_types']['post']['slug']) ? $settings['post_types']['post']['slug'] : 'blog';
        
        // Replace placeholders in slug (e.g., %category%, %year%, etc.)
        $slug = $this->replace_permalink_placeholders($slug, $post);
        
        // Build the permalink
        $permalink_parts = array_filter(array($base_path, $slug, $post->post_name));
        $post_link = home_url(implode('/', $permalink_parts) . '/');
        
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
        
        // Get current post type
        $post_type = get_post_type();
        
        // Check if this post type is enabled
        if (!isset($settings['post_types'][$post_type]['enabled']) || !$settings['post_types'][$post_type]['enabled']) {
            return $links;
        }
        
        $base_path = $this->get_base_path_for_post_type($post_type);
        $slug = isset($settings['post_types'][$post_type]['slug']) ? $settings['post_types'][$post_type]['slug'] : str_replace('_', '-', $post_type);
        $archive_label = isset($settings['post_types'][$post_type]['archive_label']) ? $settings['post_types'][$post_type]['archive_label'] : ucfirst(str_replace('_', ' ', $post_type));
        
        // Build archive URL
        $archive_url_parts = array_filter(array($base_path, $slug));
        $archive_url = home_url(implode('/', $archive_url_parts) . '/');
        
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
                // Check for new archive URLs - be flexible about base path
                elseif (($base_path && strpos($url, $base_path . '/' . $slug . '/') !== false && !$is_single) ||
                        ($base_path && strpos($url, $base_path . '/' . $slug) !== false && strpos($url, $base_path . '/' . $slug . '/') === false) ||
                        (!$base_path && strpos($url, '/' . $slug . '/') !== false && !$is_single)) {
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
        
        // Add base path (e.g., Newsroom) if base_path exists and not already there
        if ($base_path) {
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
     * Add custom rewrite rules for post types and taxonomies
     */
    public function add_custom_rewrite_rules() {
        $settings = $this->get_settings();
        
        // Post types rewrite rules
        if (isset($settings['post_types']) && is_array($settings['post_types'])) {
            foreach ($settings['post_types'] as $post_type => $config) {
                if (isset($config['enabled']) && $config['enabled']) {
                    $base_path = $this->get_base_path_for_post_type($post_type);
                    $slug = isset($config['slug']) ? $config['slug'] : str_replace('_', '-', $post_type);
                    
                    // Check if slug contains placeholders
                    $has_placeholders = (strpos($slug, '%') !== false);
                    
                    if ($has_placeholders) {
                        // Handle dynamic URLs with placeholders like %category%
                        $url_pattern = $base_path ? preg_quote($base_path, '/') . '/' : '';
                        
                        // Replace placeholders with regex patterns
                        $slug_pattern = preg_quote($slug, '/');
                        $slug_pattern = str_replace('%category%', '([^/]+)', $slug_pattern);
                        $slug_pattern = str_replace('%year%', '([0-9]{4})', $slug_pattern);
                        $slug_pattern = str_replace('%month%', '([0-9]{2})', $slug_pattern);
                        $slug_pattern = str_replace('%day%', '([0-9]{2})', $slug_pattern);
                        $slug_pattern = str_replace('%post_type%', '([^/]+)', $slug_pattern);
                        
                        // Support custom taxonomies (e.g., %newsroom_categories%)
                        $slug_pattern = preg_replace('/%([a-z_]+)%/', '([^/]+)', $slug_pattern);
                        
                        $url_pattern .= $slug_pattern;
                        
                        // Add rewrite rule with dynamic pattern
                        if ($post_type === 'post') {
                            add_rewrite_rule(
                                '^' . $url_pattern . '/([^/]+)/?$',
                                'index.php?name=$matches[' . (substr_count($slug_pattern, '(') + 1) . ']',
                                'top'
                            );
                        } else {
                            add_rewrite_rule(
                                '^' . $url_pattern . '/([^/]+)/?$',
                                'index.php?post_type=' . $post_type . '&name=$matches[' . (substr_count($slug_pattern, '(') + 1) . ']',
                                'top'
                            );
                        }
                    } else {
                        // Handle static URLs without placeholders
                        $url_parts = array_filter(array($base_path, $slug));
                        if (empty($url_parts)) {
                            continue; // Skip if no URL parts
                        }
                        $url_pattern = implode('/', $url_parts);
                        
                        // Add rewrite rule for individual posts
                        if ($post_type === 'post') {
                            add_rewrite_rule(
                                '^' . preg_quote($url_pattern, '/') . '/([^/]+)/?$',
                                'index.php?name=$matches[1]',
                                'top'
                            );
                        } else {
                            add_rewrite_rule(
                                '^' . preg_quote($url_pattern, '/') . '/([^/]+)/?$',
                                'index.php?post_type=' . $post_type . '&name=$matches[1]',
                                'top'
                            );
                        }
                    }
                }
            }
        }
        
        // Taxonomies rewrite rules
        if (isset($settings['taxonomies']) && is_array($settings['taxonomies'])) {
            foreach ($settings['taxonomies'] as $taxonomy => $config) {
                if (isset($config['enabled']) && $config['enabled']) {
                    $base_path = isset($config['base_path']) ? $config['base_path'] : '';
                    $slug = isset($config['slug']) ? $config['slug'] : $taxonomy;
                    
                    // Build URL pattern
                    $url_parts = array_filter(array($base_path, $slug));
                    if (empty($url_parts)) {
                        continue; // Skip if no URL parts
                    }
                    $url_pattern = implode('/', $url_parts);
                    
                    // Add rewrite rule for taxonomy terms
                    add_rewrite_rule(
                        '^' . preg_quote($url_pattern, '/') . '/([^/]+)/?$',
                        'index.php?' . $taxonomy . '=$matches[1]',
                        'top'
                    );
                    
                    // Add rewrite rule for paginated taxonomy archives
                    add_rewrite_rule(
                        '^' . preg_quote($url_pattern, '/') . '/([^/]+)/page/?([0-9]{1,})/?$',
                        'index.php?' . $taxonomy . '=$matches[1]&paged=$matches[2]',
                        'top'
                    );
                }
            }
        }
    }
    
    /**
     * Add rewrite rules to map archive URLs to pages
     */
    public function add_page_rewrite_rules() {
        $settings = $this->get_settings();
        
        // Post types archive pages
        if (isset($settings['post_types']) && is_array($settings['post_types'])) {
            foreach ($settings['post_types'] as $post_type => $config) {
                if (isset($config['enabled']) && $config['enabled'] && !empty($config['page_slug'])) {
                    $base_path = $this->get_base_path_for_post_type($post_type);
                    $slug = isset($config['slug']) ? $config['slug'] : str_replace('_', '-', $post_type);
                    
                    // Build archive URL
                    $archive_url_parts = array_filter(array($base_path, $slug));
                    if (empty($archive_url_parts)) {
                        continue; // Skip if no URL parts
                    }
                    $archive_url = implode('/', $archive_url_parts);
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
        
        // Note: Taxonomy terms should display their own archive pages, not redirect to a custom page
        // Unlike post types which have a single archive, each taxonomy term has its own archive
        // Therefore, we don't redirect taxonomy term archives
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

