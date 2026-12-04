<?php
if (!defined('ABSPATH')) exit;
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
    <?php wp_body_open(); ?>
    <header class="site-header">
        <div class="container header-content">
            <div class="site-branding">
                <?php
                if (has_custom_logo()) {
                    the_custom_logo();
                } else {
                    echo '<h1><a href="' . esc_url(home_url('/')) . '">' . get_bloginfo('name') . '</a></h1>';
                }
                ?>
            </div>

            <nav class="main-navigation">
                <?php
                wp_nav_menu(array(
                    'theme_location' => 'primary',
                    'menu_class' => 'primary-menu',
                    'fallback_cb' => false
                ));
                ?>
            </nav>

            <?php if (class_exists('WooCommerce')) : ?>
                <div class="cart-icon">
                    <a href="<?php echo wc_get_cart_url(); ?>">
                        <span>Cart</span>
                        <span class="cart-count">(<?php echo WC()->cart->get_cart_contents_count(); ?>)</span>
                    </a>
                </div>
            <?php endif; ?>
        </div>
    </header>
</body>
</html> 