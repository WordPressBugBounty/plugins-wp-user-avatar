<?php
/**
 * Shown in place of a lesson the student can't access yet.
 *
 * @var array $access
 * @var \ProfilePress\Core\LMS\Course $course
 * @var int $user_id
 */

use ProfilePress\Core\LMS\Access;
use ProfilePress\Core\LMS\Frontend;

if ( ! defined('ABSPATH')) {
    exit;
}

$lock = Frontend::lock_message($access, $course, $user_id);

// a Content Protection rule's restricted message is shown as configured in the rule.
if ( ! empty($lock['html'])) {
    echo '<div class="ppress-lms-locked ppress-lms-locked-protected">' . $lock['html'] . '</div>';

    return;
}
?>
<div class="ppress-lms-locked">
    <div class="ppress-lms-locked-icon"><?php echo Frontend::icon(in_array($access['reason'], [Access::LOCK_DRIP, Access::LOCK_NOT_STARTED], true) ? 'clock' : 'lock', 28); ?></div>
    <h2 class="ppress-lms-h2"><?php echo esc_html($lock['title']); ?></h2>
    <p><?php echo wp_kses_post($lock['message']); ?></p>

    <?php if ( ! empty($lock['cta']['price'])) : ?>
        <p class="ppress-lms-price">
            <span class="ppress-lms-price-amount"><?php echo wp_kses_post($lock['cta']['price']); ?></span>
            <?php if ( ! empty($lock['cta']['billing'])) : ?>
                <span class="ppress-lms-price-billing"><?php echo esc_html($lock['cta']['billing']); ?></span>
            <?php endif; ?>
        </p>
    <?php endif; ?>

    <div class="ppress-lms-locked-actions">
        <?php if ( ! empty($lock['cta']['url'])) : ?>
            <a class="ppress-lms-btn ppress-lms-btn-primary ppress-lms-btn-lg" href="<?php echo esc_url($lock['cta']['url']); ?>"><?php echo esc_html($lock['cta']['label']); ?></a>
        <?php endif; ?>
        <a class="ppress-lms-btn ppress-lms-btn-ghost ppress-lms-btn-lg" href="<?php echo esc_url($course->get_permalink()); ?>"><?php esc_html_e('View course', 'wp-user-avatar'); ?></a>
    </div>
</div>
