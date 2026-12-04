<?php
/**
 * The template for displaying 404 pages (not found)
 */

get_header();
?>

<div class="error-404">
    <div class="container">
        <div class="error-content">
            <h1>404</h1>
            <h2>Oops! Blanket Not Found</h2>
            <p>We cannot find the blanket you are looking for, please return to the home page</p>
            <a href="<?php echo esc_url(home_url('/')); ?>" class="btn btn-primary">Return Home</a>
        </div>
    </div>
</div>

<?php
get_footer(); 