<?php
if (!defined('ABSPATH')) exit;

get_header();
?>

<main class="site-main">
    <div class="container">
        <?php woocommerce_content(); ?>
    </div>
</main>

<?php
get_footer(); 