<?php
/**
 * The front page template file
 */

get_header();
?>

<div class="hero-section">
    <div class="container">
        <h1>Wrap Yourself in Comfort</h1>
        <p>Discover our collection of premium blankets, crafted for ultimate coziness and style</p>
        <a href="<?php echo get_permalink(wc_get_page_id('shop')); ?>" class="btn btn-primary">Shop Now</a>
    </div>
</div>

<div class="features-section">
    <div class="container">
        <div class="features-grid">
            <div class="feature-item">
                <i class="dashicons dashicons-yes-alt"></i>
                <h3>Premium Quality</h3>
                <p>Handpicked materials for ultimate comfort</p>
            </div>
            <div class="feature-item">
                <i class="dashicons dashicons-car"></i>
                <h3>Free Delivery</h3>
                <p>Free shipping on orders over €50</p>
            </div>
            <div class="feature-item">
                <i class="dashicons dashicons-shield"></i>
                <h3>Satisfaction Guaranteed</h3>
                <p>30-day money-back guarantee</p>
            </div>
        </div>
    </div>
</div>

<div class="categories-section">
    <div class="container">
        <h2>Shop by Category</h2>
        <div class="categories-grid">
            <?php
            $categories = get_terms('product_cat', array('hide_empty' => true, 'parent' => 0));
            
            // Default image URL - replace with your default category image
            $default_image = get_stylesheet_directory_uri() . '/assets/images/default-category.jpg';
            
            foreach ($categories as $category) :
                $thumbnail_id = get_term_meta($category->term_id, 'thumbnail_id', true);
                $image = $thumbnail_id ? wp_get_attachment_url($thumbnail_id) : $default_image;
                $category_link = get_term_link($category);
                ?>
                <a href="<?php echo esc_url($category_link); ?>" class="category-card">
                    <img src="<?php echo esc_url($image); ?>" alt="<?php echo esc_attr($category->name); ?>">
                    <div class="category-content">
                        <h3><?php echo esc_html($category->name); ?></h3>
                        <span class="btn-text">Shop Now →</span>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<div class="featured-products">
    <div class="container">
        <h2>Featured Products</h2>
        <?php
        $args = array(
            'post_type' => 'product',
            'posts_per_page' => 4,
            'tax_query' => array(
                array(
                    'taxonomy' => 'product_visibility',
                    'field'    => 'name',
                    'terms'    => 'featured',
                    'operator' => 'IN',
                ),
            ),
        );
        $featured_query = new WP_Query($args);
        if ($featured_query->have_posts()) :
        ?>
            <div class="products-grid">
                <?php
                while ($featured_query->have_posts()) : $featured_query->the_post();
                    wc_get_template_part('content', 'product');
                endwhile;
                ?>
            </div>
        <?php
        endif;
        wp_reset_postdata();
        ?>
    </div>
</div>

<div class="cta-section">
    <div class="container">
        <div class="cta-content">
            <h2>Join Our Newsletter</h2>
            <p>Subscribe to receive updates, exclusive offers, and cozy inspiration</p>
            <form class="newsletter-form">
                <input type="email" placeholder="Enter your email address">
                <button type="submit" class="btn btn-primary">Subscribe</button>
            </form>
        </div>
    </div>
</div>

<?php
get_footer(); 