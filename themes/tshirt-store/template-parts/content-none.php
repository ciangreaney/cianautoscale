<?php
if (!defined('ABSPATH')) exit;
?>
<section class="no-results">
    <header class="page-header">
        <h1 class="page-title"><?php esc_html_e('Nothing Found', 'tshirt-store'); ?></h1>
    </header>

    <div class="page-content">
        <?php
        if (is_search()) :
            ?>
            <p><?php esc_html_e('Sorry, but nothing matched your search terms. Please try again with some different keywords.', 'tshirt-store'); ?></p>
            <?php
        else :
            ?>
            <p><?php esc_html_e('It seems we can&rsquo;t find what you&rsquo;re looking for.', 'tshirt-store'); ?></p>
            <?php
        endif;
        ?>
    </div>
</section> 