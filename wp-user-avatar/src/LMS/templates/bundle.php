<?php
/**
 * A course bundle: a membership plan that unlocks several courses.
 *
 * @var \ProfilePress\Core\Membership\Models\Plan\PlanEntity $plan
 * @var \ProfilePress\Core\LMS\Course[] $courses
 * @var int $user_id
 * @var int $columns
 * @var array $savings ['amount', 'percent', 'separate'] or empty
 * @var bool $owned the student already has every course
 * @var string $billing
 */

use ProfilePress\Core\LMS\Frontend;

if ( ! defined('ABSPATH')) {
    exit;
}

$description = $plan->get_description();
?>
<div class="ppress-lms ppress-lms-bundle alignwide">
    <div class="ppress-lms-bundle-summary">
        <div class="ppress-lms-bundle-info">
            <span class="ppress-lms-bundle-eyebrow"><?php echo esc_html(sprintf(_n('Bundle · %d course', 'Bundle · %d courses', count($courses), 'wp-user-avatar'), count($courses))); ?></span>
            <h2 class="ppress-lms-bundle-title"><?php echo esc_html($plan->get_name()); ?></h2>
            <?php if ($description) : ?>
                <div class="ppress-lms-bundle-description"><?php echo wp_kses_post(wpautop($description)); ?></div>
            <?php endif; ?>
        </div>
        <div class="ppress-lms-bundle-buy">
            <div class="ppress-lms-price">
                <span class="ppress-lms-price-amount"><?php echo (float)$plan->get_price() > 0 ? wp_kses_post(ppress_display_amount($plan->get_price())) : esc_html__('Free', 'wp-user-avatar'); ?></span>
                <?php if ($billing) : ?><span class="ppress-lms-price-billing"><?php echo esc_html($billing); ?></span><?php endif; ?>
            </div>
            <?php if ($savings) : ?>
                <p class="ppress-lms-bundle-savings">
                    <span class="ppress-lms-bundle-save"><?php echo esc_html(sprintf(__('Save %d%%', 'wp-user-avatar'), $savings['percent'])); ?></span>
                    <span class="ppress-lms-muted"><?php echo wp_kses_post(sprintf(__('%s if bought separately', 'wp-user-avatar'), '<s>' . ppress_display_amount($savings['separate']) . '</s>')); ?></span>
                </p>
            <?php endif; ?>
            <?php if ($owned) : ?>
                <span class="ppress-lms-btn ppress-lms-btn-block ppress-lms-btn-success"><?php echo Frontend::icon('check', 18); ?> <?php esc_html_e('You have all these courses', 'wp-user-avatar'); ?></span>
            <?php else : ?>
                <a class="ppress-lms-btn ppress-lms-btn-primary ppress-lms-btn-block ppress-lms-btn-lg" href="<?php echo esc_url($plan->get_checkout_url()); ?>"><?php esc_html_e('Get the bundle', 'wp-user-avatar'); ?></a>
            <?php endif; ?>
        </div>
    </div>

    <div class="ppress-lms-course-grid" style="--ppress-lms-columns:<?php echo esc_attr($columns); ?>">
        <?php foreach ($courses as $course) : ?>
            <?php echo Frontend::render('course-card', ['course' => $course, 'user_id' => $user_id, 'show_progress' => false]); ?>
        <?php endforeach; ?>
    </div>
</div>
