<?php
/**
 * The page around a single course on block themes: the theme's header and footer, the course title and the course
 * landing page (course.php, through the content). Classic themes use their own single template instead.
 *
 * Override by copying to your-theme/profilepress/lms/course-page.php
 */

if ( ! defined('ABSPATH')) {
    exit;
}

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
    <main id="main" class="ppress-lms-archive wp-block-group has-global-padding is-layout-constrained">
        <?php while (have_posts()) : the_post(); ?>
            <header class="ppress-lms-archive-header alignwide">
                <h1 class="ppress-lms-archive-title"><?php the_title(); ?></h1>
            </header>
            <?php the_content(); ?>
        <?php endwhile; ?>
    </main>
    <?php echo $footer; ?>
</div>
<?php wp_footer(); ?>
</body>
</html>
