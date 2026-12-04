<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    
    <!-- Open Graph Meta Tags -->
    <meta property="og:title" content="Test Cian's Cozy Comfort - Premium Blankets & Throws">
    <meta property="og:description" content="Discover our collection of premium blankets, crafted for ultimate coziness and style. Free shipping on orders over €50.">
    <meta property="og:image" content="<?php echo get_stylesheet_directory_uri(); ?>/assets/images/social-preview.jpg">
    <meta property="og:url" content="<?php echo esc_url(home_url('/')); ?>">
    <meta property="og:type" content="website">
    
    <!-- Twitter Card Meta Tags -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="Cian's Cozy Comfort - Premium Blankets & Throws">
    <meta name="twitter:description" content="Discover our collection of premium blankets, crafted for ultimate coziness and style. Free shipping on orders over €50.">
    <meta name="twitter:image" content="<?php echo get_stylesheet_directory_uri(); ?>/assets/images/social-preview.jpg">
    
    <?php wp_head(); ?>
    <link href="https://fonts.googleapis.com/css2?family=Lora:wght@400;500;600&family=Playfair+Display:wght@400;500;600;700&display=swap" rel="stylesheet">
</head>
<body <?php body_class(); ?>>
    <?php wp_body_open(); ?>
    
    <!-- Test Site Notice -->
    <div class="test-site-notice">
        <div class="container">
            ⚠️ THIS IS A TEST SITE - DO NOT PLACE REAL ORDERS ⚠️
        </div>
    </div>
    
    <header class="site-header">
        <div class="header-top">
            <div class="container">
                <div class="header-contact">
                    <span><i class="dashicons dashicons-phone"></i> +353 1 234 5678</span>
                    <span><i class="dashicons dashicons-email"></i> info@cianscozycomfort.ie</span>
                </div>
            </div>
        </div>

        <div class="header-main">
            <div class="container header-content">
                <div class="site-branding">
                    <?php
                    if (has_custom_logo()) {
                        the_custom_logo();
                    } else {
                        echo '<h1 class="site-title"><a href="' . esc_url(home_url('/')) . '">Cian\'s Cozy Comfort</a></h1>';
                    }
                    ?>
                </div>

                <div class="header-search">
                    <?php if (class_exists('WooCommerce')) : ?>
                        <form role="search" method="get" class="woocommerce-product-search" action="<?php echo esc_url(home_url('/')); ?>">
                            <input type="search" class="search-field" placeholder="Search products..." value="<?php echo get_search_query(); ?>" name="s" />
                            <button type="submit" class="search-submit">
                                <i class="dashicons dashicons-search"></i>
                            </button>
                            <input type="hidden" name="post_type" value="product" />
                        </form>
                    <?php endif; ?>
                </div>

                <div class="header-actions">
                    <?php if (class_exists('WooCommerce')) : ?>
                        <a href="<?php echo wc_get_page_permalink('myaccount'); ?>" class="account-link">
                            <i class="dashicons dashicons-admin-users"></i>
                            <span class="action-label">Account</span>
                        </a>
                        <a href="<?php echo wc_get_cart_url(); ?>" class="cart-link">
                            <i class="dashicons dashicons-cart"></i>
                            <?php 
                            $cart_count = WC()->cart ? WC()->cart->get_cart_contents_count() : 0;
                            if ($cart_count > 0) : ?>
                                <span class="cart-count"><?php echo $cart_count; ?></span>
                            <?php endif; ?>
                            <span class="action-label">Cart</span>
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <nav class="header-navigation">
            <div class="container">
                <ul class="main-menu">
                    <li><a href="<?php echo home_url(); ?>">Home</a></li>
                    <li><a href="<?php echo home_url('/shop'); ?>">Shop</a></li>
                    <?php
                    $categories = get_terms('product_cat', array('hide_empty' => true, 'parent' => 0));
                    if ($categories) :
                        foreach ($categories as $category) : ?>
                            <li><a href="<?php echo get_term_link($category); ?>"><?php echo $category->name; ?></a></li>
                        <?php endforeach;
                    endif; ?>
                    <li><a href="<?php echo home_url('/contact'); ?>">Contact</a></li>
                </ul>
            </div>
        </nav>
    </header>

    <nav class="category-nav">
        <div class="container">
            <ul class="category-menu">
                <li><a href="<?php echo home_url(); ?>">Home</a></li>
                <li><a href="<?php echo home_url('/shop'); ?>">Store</a></li>
                <li><a href="<?php echo home_url('/contact'); ?>">Contact Page</a></li>
            </ul>
        </div>
    </nav> 