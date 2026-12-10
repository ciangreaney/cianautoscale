<?php
/**
 * Blanket Store Theme Functions
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

// Theme Setup
function blanket_store_setup() {
    // Add theme support
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('custom-logo');
    add_theme_support('woocommerce');
    add_theme_support('html5', array(
        'search-form',
        'comment-form',
        'comment-list',
        'gallery',
        'caption',
    ));

    // Register Navigation Menus
    register_nav_menus(array(
        'primary' => esc_html__('Primary Menu', 'blanket-store'),
        'footer' => esc_html__('Footer Menu', 'blanket-store'),
    ));
}
add_action('after_setup_theme', 'blanket_store_setup');

// Enqueue scripts and styles
function blanket_store_scripts() {
    // Enqueue Google Fonts
    wp_enqueue_style('google-fonts', 'https://fonts.googleapis.com/css2?family=Lora:wght@400;500;600&family=Playfair+Display:wght@400;500;600;700&display=swap', array(), null);
    
    // Enqueue main stylesheet
    wp_enqueue_style('blanket-store-style', get_stylesheet_uri(), array(), '1.0.0');
    
    // Enqueue Dashicons
    wp_enqueue_style('dashicons');
}
add_action('wp_enqueue_scripts', 'blanket_store_scripts');

// Register widget areas
function blanket_store_widgets_init() {
    register_sidebar(array(
        'name'          => esc_html__('Footer Widget 1', 'blanket-store'),
        'id'            => 'footer-1',
        'description'   => esc_html__('Add widgets here.', 'blanket-store'),
        'before_widget' => '<section id="%1$s" class="widget %2$s">',
        'after_widget'  => '</section>',
        'before_title'  => '<h3 class="widget-title">',
        'after_title'   => '</h3>',
    ));

    register_sidebar(array(
        'name'          => esc_html__('Footer Widget 2', 'blanket-store'),
        'id'            => 'footer-2',
        'description'   => esc_html__('Add widgets here.', 'blanket-store'),
        'before_widget' => '<section id="%1$s" class="widget %2$s">',
        'after_widget'  => '</section>',
        'before_title'  => '<h3 class="widget-title">',
        'after_title'   => '</h3>',
    ));

    register_sidebar(array(
        'name'          => esc_html__('Footer Widget 3', 'blanket-store'),
        'id'            => 'footer-3',
        'description'   => esc_html__('Add widgets here.', 'blanket-store'),
        'before_widget' => '<section id="%1$s" class="widget %2$s">',
        'after_widget'  => '</section>',
        'before_title'  => '<h3 class="widget-title">',
        'after_title'   => '</h3>',
    ));
}
add_action('widgets_init', 'blanket_store_widgets_init');

// Set number of products per page on shop page
function blanket_store_products_per_page() {
    return 20; // Show 20 products per page
}
add_filter('loop_shop_per_page', 'blanket_store_products_per_page', 20);

// Ensure proper grid layout for products
function blanket_store_loop_columns() {
    return 4; // Show 4 products per row
}
add_filter('loop_shop_columns', 'blanket_store_loop_columns');

// Force WooCommerce to show all products
function blanket_store_show_all_products($q) {
    if (!is_admin() && $q->is_main_query() && is_post_type_archive('product')) {
        $q->set('posts_per_page', 20);
        $q->set('orderby', 'date');
        $q->set('order', 'DESC');
    }
}
add_action('pre_get_posts', 'blanket_store_show_all_products');

// Add WooCommerce theme support
function blanket_store_woocommerce_support() {
    add_theme_support('woocommerce');
    add_theme_support('wc-product-gallery-zoom');
    add_theme_support('wc-product-gallery-lightbox');
    add_theme_support('wc-product-gallery-slider');
}
add_action('after_setup_theme', 'blanket_store_woocommerce_support');

// Customize WooCommerce "View Cart" text
function blanket_store_change_view_cart_text($translated_text, $text, $domain) {
    if ($domain === 'woocommerce') {
        if ($text === 'View cart') {
            $translated_text = 'Checkout Now';
        }
    }
    return $translated_text;
}
add_filter('gettext', 'blanket_store_change_view_cart_text', 20, 3);

// Customize WooCommerce added to cart message
function blanket_store_custom_add_to_cart_message($message, $products) {
    $count = 0;
    foreach ($products as $product_id => $qty) {
        $count += $qty;
    }
    
    if ($count === 1) {
        return sprintf('Item added to your cart. %s', 
            '<a href="' . wc_get_cart_url() . '" class="button">Checkout Now</a>'
        );
    } else {
        return sprintf('%s items added to your cart. %s', 
            $count,
            '<a href="' . wc_get_cart_url() . '" class="button">Checkout Now</a>'
        );
    }
}
add_filter('wc_add_to_cart_message_html', 'blanket_store_custom_add_to_cart_message', 10, 2);

// Add WooCommerce cart page styling hooks
function blanket_store_woocommerce_cart_hooks() {
    // Remove default WooCommerce wrapper
    remove_action('woocommerce_before_main_content', 'woocommerce_output_content_wrapper', 10);
    remove_action('woocommerce_after_main_content', 'woocommerce_output_content_wrapper_end', 10);

    // Add custom wrapper
    add_action('woocommerce_before_main_content', 'blanket_store_wrapper_start', 10);
    add_action('woocommerce_after_main_content', 'blanket_store_wrapper_end', 10);
}
add_action('after_setup_theme', 'blanket_store_woocommerce_cart_hooks');

// Custom wrapper start
function blanket_store_wrapper_start() {
    echo '<div class="container"><main class="site-main">';
}

// Custom wrapper end
function blanket_store_wrapper_end() {
    echo '</main></div>';
}

// Remove all product meta information and tabs
function blanket_store_remove_product_meta() {
    // Remove meta (categories, tags, etc.)
    remove_action('woocommerce_single_product_summary', 'woocommerce_template_single_meta', 40);
    
    // Remove "Category:", "Tag:", etc. links
    remove_action('woocommerce_after_single_product_summary', 'woocommerce_output_product_data_tabs', 10);
    remove_action('woocommerce_after_single_product', 'woocommerce_output_related_products', 20);
    
    // Remove SKU, categories, tags display
    add_filter('wc_product_sku_enabled', '__return_false');
    add_filter('woocommerce_product_tabs', 'blanket_store_remove_product_tabs', 98);
    
    // Remove archive description
    remove_action('woocommerce_archive_description', 'woocommerce_taxonomy_archive_description', 10);
    remove_action('woocommerce_archive_description', 'woocommerce_product_archive_description', 10);
}
add_action('init', 'blanket_store_remove_product_meta');

// Remove all product tabs
function blanket_store_remove_product_tabs($tabs) {
    unset($tabs['description']);          // Remove description tab
    unset($tabs['reviews']);             // Remove reviews tab
    unset($tabs['additional_information']); // Remove additional information tab
    return $tabs;
}

// Remove breadcrumbs
remove_action('woocommerce_before_main_content', 'woocommerce_breadcrumb', 20);

// Remove related products
remove_action('woocommerce_after_single_product_summary', 'woocommerce_output_related_products', 20);

// Remove category display on single product
remove_action('woocommerce_single_product_summary', 'woocommerce_template_single_meta', 40);

// Remove sidebar, search, archives, and categories from product pages
function blanket_store_remove_sidebar_elements() {
    if (is_product()) {
        remove_action('woocommerce_sidebar', 'woocommerce_get_sidebar', 10);
        remove_action('woocommerce_after_main_content', 'woocommerce_get_sidebar', 10);
        
        // Remove widgets from sidebar
        unregister_sidebar('sidebar-1');
        
        // Remove search form
        add_filter('get_search_form', '__return_false');
    }
}
add_action('wp', 'blanket_store_remove_sidebar_elements');

// Remove archive widgets and elements
function blanket_store_remove_archive_elements() {
    // Remove archive widget
    unregister_widget('WP_Widget_Archives');
    
    // Remove category widget
    unregister_widget('WP_Widget_Categories');
    
    // Remove pages widget
    unregister_widget('WP_Widget_Pages');
    
    // Remove search widget
    unregister_widget('WP_Widget_Search');
}
add_action('widgets_init', 'blanket_store_remove_archive_elements', 99);

// Remove bottom search bar from product pages
function blanket_store_remove_product_search() {
    remove_action('woocommerce_after_single_product', 'get_search_form', 30);
    remove_action('woocommerce_after_single_product_summary', 'get_search_form', 30);
}
add_action('init', 'blanket_store_remove_product_search');

// Disable sidebar on product pages
function blanket_store_disable_sidebar_on_product_pages($is_active_sidebar, $index) {
    if (is_product() && ($index == 'sidebar-1' || $index == 'shop-sidebar')) {
        return false;
    }
    return $is_active_sidebar;
}
add_filter('is_active_sidebar', 'blanket_store_disable_sidebar_on_product_pages', 10, 2);

// Remove all widgets and sidebar content from category pages
function blanket_store_remove_all_widgets_and_sidebar() {
    // Only on product category pages
    if (is_product_category() || is_product_tag() || is_shop()) {
        // Unregister all default WordPress widgets
        unregister_widget('WP_Widget_Pages');
        unregister_widget('WP_Widget_Calendar');
        unregister_widget('WP_Widget_Archives');
        unregister_widget('WP_Widget_Links');
        unregister_widget('WP_Widget_Meta');
        unregister_widget('WP_Widget_Search');
        unregister_widget('WP_Widget_Categories');
        unregister_widget('WP_Widget_Recent_Posts');
        unregister_widget('WP_Widget_Recent_Comments');
        unregister_widget('WP_Widget_RSS');
        unregister_widget('WP_Widget_Tag_Cloud');
        unregister_widget('WP_Nav_Menu_Widget');

        // Unregister all sidebars
        unregister_sidebar('sidebar-1');
        unregister_sidebar('sidebar-2');
        unregister_sidebar('shop-sidebar');
        unregister_sidebar('primary-sidebar');
    }
}
add_action('widgets_init', 'blanket_store_remove_all_widgets_and_sidebar', 99);

// Remove default WordPress pages from navigation on category pages
function blanket_store_remove_default_pages($items, $args) {
    if (is_product_category() || is_product_tag() || is_shop()) {
        return ''; // Return empty for category pages
    }
    return $items;
}
add_filter('wp_nav_menu_items', 'blanket_store_remove_default_pages', 10, 2);

// Remove WooCommerce sidebar from category pages
function blanket_store_remove_wc_sidebar() {
    if (is_product_category() || is_product_tag() || is_shop()) {
        remove_action('woocommerce_sidebar', 'woocommerce_get_sidebar', 10);
        add_filter('is_active_sidebar', '__return_false');
    }
}
add_action('wp', 'blanket_store_remove_wc_sidebar');

// Remove all widget areas from product pages
function blanket_store_remove_widget_areas() {
    if (is_product()) {
        global $wp_registered_sidebars;
        $wp_registered_sidebars = array();
    }
}
add_action('widgets_init', 'blanket_store_remove_widget_areas', 100);

// Clean up single product pages
function blanket_store_clean_product_page() {
    if (is_product()) {
        // Remove meta information
        remove_action('woocommerce_single_product_summary', 'woocommerce_template_single_meta', 40);
        
        // Remove tabs
        add_filter('woocommerce_product_tabs', function($tabs) {
            unset($tabs['description']);
            unset($tabs['additional_information']);
            // Keep reviews tab
            return $tabs;
        }, 98);
        
        // Remove related products
        remove_action('woocommerce_after_single_product_summary', 'woocommerce_output_related_products', 20);
        
        // Remove breadcrumbs
        remove_action('woocommerce_before_main_content', 'woocommerce_breadcrumb', 20);
        
        // Remove sidebar
        remove_action('woocommerce_sidebar', 'woocommerce_get_sidebar', 10);
    }
}
add_action('wp', 'blanket_store_clean_product_page');

// Add custom wrapper to product pages
function blanket_store_product_wrapper_start() {
    if (is_product()) {
        echo '<div class="container product-container"><div class="product-wrapper">';
    }
}
add_action('woocommerce_before_main_content', 'blanket_store_product_wrapper_start', 5);

function blanket_store_product_wrapper_end() {
    if (is_product()) {
        echo '</div></div>';
    }
}
add_action('woocommerce_after_main_content', 'blanket_store_product_wrapper_end', 5);

// Add custom CSS with dynamic image paths
function blanket_store_custom_css() {
    // Get absolute path to theme directory
    $theme_path = get_stylesheet_directory();
    $theme_url = get_stylesheet_directory_uri();
    
    // Debug information
    error_log('Theme Path: ' . $theme_path);
    error_log('Theme URL: ' . $theme_url);
    
    // Check directory structure
    $assets_dir = $theme_path . '/assets';
    $images_dir = $assets_dir . '/images';
    
    error_log('Assets directory exists: ' . (is_dir($assets_dir) ? 'Yes' : 'No'));
    error_log('Images directory exists: ' . (is_dir($images_dir) ? 'Yes' : 'No'));
    
    // Check if images exist and are readable
    $hero_image_path = $images_dir . '/hero-bg.jpg';
    $cta_image_path = $images_dir . '/cta-bg.jpg';
    
    error_log('Hero Image exists: ' . (file_exists($hero_image_path) ? 'Yes' : 'No'));
    error_log('Hero Image readable: ' . (is_readable($hero_image_path) ? 'Yes' : 'No'));
    error_log('CTA Image exists: ' . (file_exists($cta_image_path) ? 'Yes' : 'No'));
    error_log('CTA Image readable: ' . (is_readable($cta_image_path) ? 'Yes' : 'No'));
    
    // Generate URLs
    $hero_image_url = $theme_url . '/assets/images/hero-bg.jpg';
    $cta_image_url = $theme_url . '/assets/images/cta-bg.jpg';
    
    error_log('Hero Image URL: ' . $hero_image_url);
    error_log('CTA Image URL: ' . $cta_image_url);
    ?>
    <style>
        .hero-section {
            background-image: linear-gradient(rgba(0, 0, 0, 0.4), rgba(0, 0, 0, 0.4)), 
                url('<?php echo esc_url($hero_image_url); ?>');
            background-size: cover;
            background-position: center;
        }
        .cta-section {
            background-image: linear-gradient(rgba(0, 0, 0, 0.6), rgba(0, 0, 0, 0.6)), 
                url('<?php echo esc_url($cta_image_url); ?>');
            background-size: cover;
            background-position: center;
        }
    </style>
    <?php
}
add_action('wp_head', 'blanket_store_custom_css');

// Add test bank details
function add_test_bank_details($gateways) {
    if (isset($gateways['bacs'])) {
        $gateways['bacs']->account_details = array(
            array(
                'account_name'   => 'Test Account',
                'account_number' => '12345678',
                'sort_code'     => '12-34-56',
                'bank_name'     => 'Test Bank',
                'iban'          => 'IE12 BOFI 1234 5678',
                'bic'           => 'BOFIIE2D'
            )
        );
    }
    return $gateways;
}
add_filter('woocommerce_available_payment_gateways', 'add_test_bank_details');

// Add test payment notice
function add_test_payment_notice() {
    if (is_checkout()) {
        wc_print_notice(
            'TEST MODE: Use these test card details:<br>
            Card number: 4242 4242 4242 4242<br>
            Expiry: Any future date<br>
            CVC: Any 3 digits<br>
            ZIP: Any 5 digits',
            'notice'
        );
    }
}
add_action('woocommerce_before_checkout_form', 'add_test_payment_notice'); 
//testing
