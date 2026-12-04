<?php
// Load WordPress
require_once( dirname( __FILE__ ) . '/../../../wp-load.php' );

// Check if WooCommerce is active
if (!class_exists('WooCommerce')) {
    die('WooCommerce must be active to run this script');
}

// Create WooCommerce pages if they don't exist
function create_woocommerce_pages() {
    // Shop page
    if (!get_option('woocommerce_shop_page_id')) {
        $shop_page = array(
            'post_title' => 'Shop',
            'post_content' => '',
            'post_status' => 'publish',
            'post_type' => 'page'
        );
        $shop_page_id = wp_insert_post($shop_page);
        update_option('woocommerce_shop_page_id', $shop_page_id);
        echo "Created Shop page<br>";
    }

    // Cart page
    if (!get_option('woocommerce_cart_page_id')) {
        $cart_page = array(
            'post_title' => 'Cart',
            'post_content' => '[woocommerce_cart]',
            'post_status' => 'publish',
            'post_type' => 'page'
        );
        $cart_page_id = wp_insert_post($cart_page);
        update_option('woocommerce_cart_page_id', $cart_page_id);
        echo "Created Cart page<br>";
    }

    // Checkout page
    if (!get_option('woocommerce_checkout_page_id')) {
        $checkout_page = array(
            'post_title' => 'Checkout',
            'post_content' => '[woocommerce_checkout]',
            'post_status' => 'publish',
            'post_type' => 'page'
        );
        $checkout_page_id = wp_insert_post($checkout_page);
        update_option('woocommerce_checkout_page_id', $checkout_page_id);
        echo "Created Checkout page<br>";
    }

    // My Account page
    if (!get_option('woocommerce_myaccount_page_id')) {
        $account_page = array(
            'post_title' => 'My Account',
            'post_content' => '[woocommerce_my_account]',
            'post_status' => 'publish',
            'post_type' => 'page'
        );
        $account_page_id = wp_insert_post($account_page);
        update_option('woocommerce_myaccount_page_id', $account_page_id);
        echo "Created My Account page<br>";
    }

    // Flush rewrite rules
    flush_rewrite_rules();
    echo "Flushed rewrite rules<br>";

    // Set default WooCommerce options
    update_option('woocommerce_default_catalog_orderby', 'date');
    update_option('woocommerce_catalog_rows', 4);
    update_option('woocommerce_catalog_columns', 4);
    echo "Updated WooCommerce settings<br>";
}

// Run the setup
create_woocommerce_pages();

// Clear all caches
echo "<h2>Clearing caches:</h2>";
wc_delete_product_transients();
wc_delete_shop_order_transients();
delete_transient('wc_products_onsale');
wp_cache_flush();
echo "Caches cleared successfully!"; 