<?php
/**
 * The template for displaying the footer
 */
?>

    <footer class="site-footer">
        <div class="container">
            <div class="footer-content">
                <div class="footer-widget footer-about">
                    <h3>About Us</h3>
                    <p>At Cian's Cozy Comfort, we're dedicated to bringing you the finest quality blankets and throws. Each piece is carefully selected to ensure maximum comfort and style for your home.</p>
                    <div class="footer-contact">
                        <p><i class="dashicons dashicons-phone"></i> +353 1 234 5678</p>
                        <p><i class="dashicons dashicons-email"></i> info@cianscozycomfort.ie</p>
                        <p><i class="dashicons dashicons-location"></i> Dublin, Ireland</p>
                    </div>
                </div>

                <div class="footer-widget footer-links">
                    <h3>Quick Links</h3>
                    <ul>
                        <li><a href="<?php echo home_url('/shop'); ?>">Shop</a></li>
                        <li><a href="<?php echo home_url('/about'); ?>">About Us</a></li>
                        <li><a href="<?php echo home_url('/contact'); ?>">Contact</a></li>
                        <li><a href="<?php echo home_url('/shipping-policy'); ?>">Shipping Policy</a></li>
                        <li><a href="<?php echo home_url('/returns'); ?>">Returns & Exchanges</a></li>
                    </ul>
                </div>

                <div class="footer-widget footer-categories">
                    <h3>Categories</h3>
                    <ul>
                        <?php
                        $categories = get_terms('product_cat', array('hide_empty' => true, 'parent' => 0));
                        if ($categories) :
                            foreach ($categories as $category) : ?>
                                <li><a href="<?php echo get_term_link($category); ?>"><?php echo $category->name; ?></a></li>
                            <?php endforeach;
                        endif;
                        ?>
                    </ul>
                </div>

                <div class="footer-widget footer-newsletter">
                    <h3>Newsletter</h3>
                    <p>Subscribe to receive updates, access to exclusive deals, and more.</p>
                    <form class="newsletter-form" action="#" method="post">
                        <input type="email" placeholder="Enter your email" required>
                        <button type="submit" class="btn-subscribe">Subscribe</button>
                    </form>
                    <div class="footer-social">
                        <a href="#" class="social-link"><i class="dashicons dashicons-facebook-alt"></i></a>
                        <a href="#" class="social-link"><i class="dashicons dashicons-instagram"></i></a>
                        <a href="#" class="social-link"><i class="dashicons dashicons-twitter"></i></a>
                    </div>
                </div>
            </div>

            <div class="footer-bottom">
                <div class="copyright">
                    <p>&copy; <?php echo date('Y'); ?> Cian's Cozy Comfort. All rights reserved.</p>
                </div>
                <div class="payment-methods">
                    <img src="<?php echo get_template_directory_uri(); ?>/assets/images/payment-methods.svg" alt="Payment Methods" width="300" height="32">
                </div>
            </div>
        </div>
    </footer>

    <?php wp_footer(); ?>
</body>
</html> 