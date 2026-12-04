<?php
if (!defined('ABSPATH')) exit;

// Add at the very top after the ABSPATH check
ob_start();

function debug_to_console($data) {
    error_log(print_r($data, true));
}

// Add this right after to test if functions.php is being loaded
debug_to_console('Functions.php is loaded');

// Theme Setup
function tshirt_store_setup() {
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('woocommerce');
    add_theme_support('wc-product-gallery-zoom');
    add_theme_support('wc-product-gallery-lightbox');
    add_theme_support('wc-product-gallery-slider');
    add_theme_support('custom-logo');

    // Register menus
    register_nav_menus(array(
        'primary' => __('Primary Menu', 'tshirt-store'),
        'footer' => __('Footer Menu', 'tshirt-store')
    ));
}
add_action('after_setup_theme', 'tshirt_store_setup');

// Enqueue styles and scripts
function tshirt_store_scripts() {
    wp_enqueue_style('tshirt-store-style', get_stylesheet_uri());
    wp_enqueue_style('google-fonts', 'https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&display=swap');
}
add_action('wp_enqueue_scripts', 'tshirt_store_scripts');

// Add WooCommerce support
function tshirt_store_woocommerce_setup() {
    add_theme_support('woocommerce');
    add_theme_support('wc-product-gallery-zoom');
    add_theme_support('wc-product-gallery-lightbox');
    add_theme_support('wc-product-gallery-slider');
}
add_action('after_setup_theme', 'tshirt_store_woocommerce_setup');

// Check if WooCommerce is active
if (!function_exists('is_woocommerce_activated')) {
    function is_woocommerce_activated() {
        return class_exists('WooCommerce');
    }
}

// Add error logging
if (!function_exists('write_log')) {
    function write_log($log) {
        if (true === WP_DEBUG) {
            if (is_array($log) || is_object($log)) {
                error_log(print_r($log, true));
            } else {
                error_log($log);
            }
        }
    }
}

// Add shutdown function to check for buffered content
function check_output() {
    $output = ob_get_contents();
    error_log("Buffered output: " . strlen($output) . " bytes");
    if (empty($output)) {
        error_log("No output was buffered");
    }
}
add_action('shutdown', 'check_output', 0); 