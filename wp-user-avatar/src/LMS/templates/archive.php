<?php
/**
 * Course archive (/courses/) and course category pages: the catalog with search and filters.
 *
 * Override by copying to your-theme/profilepress/lms/archive.php
 *
 * @var string $title
 * @var string $description
 * @var string $catalog catalog HTML.
 */

if ( ! defined('ABSPATH')) {
    exit;
}

$is_block_theme = function_exists('wp_is_block_theme') && wp_is_block_theme();

if ($is_block_theme) {
    // render the template parts first so their styles are enqueued before wp_head(), as core's block templates do.
    $header = do_blocks('<!-- wp:template-part {"slug":"header","tagName":"header"} /-->');
    $footer = do_blocks('<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->');
    ?><!DOCTYPE html>
    <html <?php language_attributes(); ?>>
    <head>
        <meta charset="<?php bloginfo('charset'); ?>">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <?php wp_head(); ?>
    </head>
    <body <?php body_class(); ?>>
    <?php wp_body_open(); ?>
    <div class="wp-site-blocks">
    <?php echo $header; ?>
    <?php
} else {
    get_header();
}
?>
    <main id="main" class="ppress-lms-archive<?php echo $is_block_theme ? ' wp-block-group has-global-padding is-layout-constrained' : ''; ?>">
        <header class="ppress-lms-archive-header alignwide">
            <h1 class="ppress-lms-archive-title"><?php echo esc_html($title); ?></h1>
            <?php if ($description) : ?>
                <div class="ppress-lms-archive-description"><?php echo wp_kses_post($description); ?></div>
            <?php endif; ?>
        </header>
        <?php echo $catalog; ?>
    </main>
<?php
if ($is_block_theme) {
    echo $footer;
    ?>
    </div>
    <?php wp_footer(); ?>
    </body>
    </html>
    <?php
} else {
    get_footer();
}
