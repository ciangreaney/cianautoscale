<?php
if (!defined('ABSPATH')) exit;

get_header();
?>

<main>
    <h1>Test Page</h1>
    <?php
    if (have_posts()) :
        while (have_posts()) : the_post();
            the_title();
        endwhile;
    else :
        echo '<p>No posts found</p>';
    endif;
    ?>
</main>

<?php
get_footer(); 