<?php
/**
 * Course builder screen.
 *
 * @var \ProfilePress\Core\LMS\Course $course
 * @var array $plans
 * @var array $billing_options
 */

use ProfilePress\Core\LMS\Course;
use ProfilePress\Core\LMS\PostTypes;
use ProfilePress\Core\LMS\Progress;
use ProfilePress\Core\LMS\Repository;

if ( ! defined('ABSPATH')) {
    exit;
}

$status       = $course->post->post_status;
$access       = $course->get_access_type();
$course_plans = $course->get_plan_ids();
$thumbnail_id = get_post_thumbnail_id($course->get_id());
$categories   = get_terms(['taxonomy' => PostTypes::COURSE_CATEGORY, 'hide_empty' => false]);
$course_cats  = wp_get_object_terms($course->get_id(), PostTypes::COURSE_CATEGORY, ['fields' => 'ids']);
$can_publish  = current_user_can('publish_post', $course->get_id());
// only site managers can make a live paid course free (see Ajax::save_course()).
$access_locked = $status == 'publish' && $access == Course::ACCESS_PAID && ! current_user_can(PostTypes::manage_capability());
$active_tab   = in_array(ppressGET_var('tab'), ['curriculum', 'details', 'pricing', 'students'], true) ? ppressGET_var('tab') : 'curriculum';

// whose students the Students tab manages: the course itself, unless a module points it at another course.
$students_course = apply_filters('ppress_lms_builder_students_course', $course);

$status_label = $status == 'publish' ? esc_html__('Published', 'wp-user-avatar') : ($status == 'pending' ? esc_html__('Pending review', 'wp-user-avatar') : esc_html__('Draft', 'wp-user-avatar'));
$status_label = apply_filters('ppress_lms_builder_status_label', $status_label, $course);

$search         = sanitize_text_field(ppressGET_var('student_search', ''));
$students_page  = max(1, absint(ppressGET_var('student_page', 1)));
$students_limit = 50;
$enrollments    = Repository::get_course_enrollments($students_course->get_id(), $students_limit + 1, ($students_page - 1) * $students_limit, $search);
$has_next_page  = count($enrollments) > $students_limit;
$enrollments    = array_slice($enrollments, 0, $students_limit);
?>
<div class="ppress-lms-builder" id="ppress-lms-builder" data-course-id="<?php echo esc_attr($course->get_id()); ?>"
     data-label-publish="<?php echo $can_publish ? esc_attr__('Publish', 'wp-user-avatar') : esc_attr__('Submit for review', 'wp-user-avatar'); ?>"
     data-label-save="<?php esc_attr_e('Save', 'wp-user-avatar'); ?>"
     data-label-save-draft="<?php esc_attr_e('Save draft', 'wp-user-avatar'); ?>"
     data-label-unpublish="<?php esc_attr_e('Unpublish', 'wp-user-avatar'); ?>">

    <div class="plb-topbar">
        <a class="plb-back" href="<?php echo esc_url(PPRESS_LMS_COURSES_SETTINGS_PAGE); ?>">
            <span class="dashicons dashicons-arrow-left-alt2"></span>
            <span class="screen-reader-text"><?php esc_html_e('All courses', 'wp-user-avatar'); ?></span>
        </a>
        <div class="plb-title-wrap">
            <label for="plb-course-title" class="screen-reader-text"><?php esc_html_e('Course title', 'wp-user-avatar'); ?></label>
            <input type="text" id="plb-course-title" class="plb-title-input" name="title" form="plb-course-form" value="<?php echo esc_attr($course->post->post_title); ?>" placeholder="<?php esc_attr_e('Course title', 'wp-user-avatar'); ?>" autocomplete="off">
            <span class="plb-status-pill plb-status-<?php echo esc_attr($status); ?>" data-plb-status-pill data-published="<?php esc_attr_e('Published', 'wp-user-avatar'); ?>" data-draft="<?php esc_attr_e('Draft', 'wp-user-avatar'); ?>" data-pending="<?php esc_attr_e('Pending review', 'wp-user-avatar'); ?>"><?php echo esc_html($status_label); ?></span>
        </div>
        <div class="plb-topbar-actions">
            <span class="plb-save-state" data-plb-save-state aria-live="polite"></span>
            <?php do_action('ppress_lms_builder_topbar_actions', $course); ?>
            <a class="button plb-preview-btn" href="<?php echo esc_url($status == 'publish' ? $course->get_permalink() : get_preview_post_link($course->post)); ?>" target="_blank" data-plb-preview>
                <span class="dashicons dashicons-visibility"></span> <?php esc_html_e('Preview', 'wp-user-avatar'); ?>
            </a>
            <?php if ( ! apply_filters('ppress_lms_builder_show_status_buttons', true, $course)) : ?>
                <?php do_action('ppress_lms_builder_status_buttons', $course); ?>
            <?php elseif ($status == 'publish') : ?>
                <?php if (apply_filters('ppress_lms_builder_can_unpublish', true, $course)) : ?>
                    <button type="submit" form="plb-course-form" class="button" name="status" value="draft" data-plb-status-btn="draft"><?php esc_html_e('Unpublish', 'wp-user-avatar'); ?></button>
                <?php endif; ?>
                <button type="submit" form="plb-course-form" class="button button-primary" name="status" value="publish" data-plb-status-btn="publish"><?php esc_html_e('Save', 'wp-user-avatar'); ?></button>
            <?php else : ?>
                <button type="submit" form="plb-course-form" class="button" name="status" value="draft" data-plb-status-btn="draft"><?php esc_html_e('Save draft', 'wp-user-avatar'); ?></button>
                <button type="submit" form="plb-course-form" class="button button-primary" name="status" value="publish" data-plb-status-btn="publish"><?php echo $can_publish ? esc_html__('Publish', 'wp-user-avatar') : esc_html__('Submit for review', 'wp-user-avatar'); ?></button>
            <?php endif; ?>
        </div>
    </div>

    <?php do_action('ppress_lms_builder_notices', $course); ?>

    <nav class="plb-tabs" role="tablist">
        <?php
        $tabs = [
            'curriculum' => [esc_html__('Curriculum', 'wp-user-avatar'), 'dashicons-list-view'],
            'details'    => [esc_html__('Details', 'wp-user-avatar'), 'dashicons-edit-page'],
            'pricing'    => [esc_html__('Pricing & Access', 'wp-user-avatar'), 'dashicons-tag'],
            'students'   => [esc_html__('Students', 'wp-user-avatar'), 'dashicons-groups'],
        ];
        foreach ($tabs as $tab_id => $tab) : ?>
            <button type="button" role="tab" class="plb-tab<?php echo $active_tab == $tab_id ? ' is-active' : ''; ?>" data-plb-tab="<?php echo esc_attr($tab_id); ?>" aria-selected="<?php echo $active_tab == $tab_id ? 'true' : 'false'; ?>">
                <span class="dashicons <?php echo esc_attr($tab[1]); ?>"></span> <?php echo esc_html($tab[0]); ?>
                <?php if ($tab_id == 'students') : ?>
                    <span class="plb-count"><?php echo esc_html($students_course->get_student_count()); ?></span>
                <?php endif; ?>
            </button>
        <?php endforeach; ?>
    </nav>

    <form id="plb-course-form" class="plb-course-form" autocomplete="off">

        <!-- Curriculum -->
        <section class="plb-panel" data-plb-panel="curriculum"<?php echo $active_tab != 'curriculum' ? ' hidden' : ''; ?>>
            <div class="plb-curriculum-layout">
                <div class="plb-curriculum" data-plb-curriculum></div>
                <aside class="plb-curriculum-aside">
                    <div class="plb-card">
                        <h3><?php esc_html_e('Course at a glance', 'wp-user-avatar'); ?></h3>
                        <ul class="plb-stats" data-plb-stats data-labels="<?php echo esc_attr(wp_json_encode([
                            'sections' => __('Sections', 'wp-user-avatar'),
                            'lessons'  => __('Lessons', 'wp-user-avatar'),
                            'quizzes'  => __('Quizzes', 'wp-user-avatar'),
                            'duration' => __('Total duration', 'wp-user-avatar'),
                            'previews' => __('Free previews', 'wp-user-avatar'),
                        ])); ?>"></ul>
                    </div>
                    <div class="plb-card plb-tips">
                        <h3><?php esc_html_e('Tips', 'wp-user-avatar'); ?></h3>
                        <ul>
                            <li><?php esc_html_e('Drag sections and lessons to reorder them, including across sections.', 'wp-user-avatar'); ?></li>
                            <li><?php esc_html_e('Mark a lesson as a free preview to let visitors sample your course.', 'wp-user-avatar'); ?></li>
                            <li><?php esc_html_e('Use drip in a lesson’s settings to release it a number of days after a student enrolls.', 'wp-user-avatar'); ?></li>
                        </ul>
                    </div>
                </aside>
            </div>
        </section>

        <!-- Details -->
        <section class="plb-panel" data-plb-panel="details"<?php echo $active_tab != 'details' ? ' hidden' : ''; ?>>
            <div class="plb-two-col">
                <div class="plb-main-col">
                    <div class="plb-card">
                        <div class="plb-field">
                            <label for="plb-subtitle"><?php esc_html_e('Subtitle', 'wp-user-avatar'); ?></label>
                            <input type="text" id="plb-subtitle" name="subtitle" value="<?php echo esc_attr($course->get_subtitle()); ?>" placeholder="<?php esc_attr_e('A one-line promise of what students will achieve', 'wp-user-avatar'); ?>">
                        </div>
                        <div class="plb-field">
                            <label for="plb-description"><?php esc_html_e('Description', 'wp-user-avatar'); ?></label>
                            <?php
                            wp_editor($course->post->post_content, 'plb-description', [
                                'textarea_name' => 'description',
                                'textarea_rows' => 14,
                                'media_buttons' => true,
                            ]);
                            ?>
                        </div>
                        <div class="plb-field">
                            <label for="plb-outcomes"><?php esc_html_e('What students will learn', 'wp-user-avatar'); ?></label>
                            <textarea id="plb-outcomes" name="outcomes" rows="5" placeholder="<?php esc_attr_e('One learning outcome per line', 'wp-user-avatar'); ?>"><?php echo esc_textarea(implode("\n", $course->get_outcomes())); ?></textarea>
                            <p class="description"><?php esc_html_e('Shown as a checklist on the course page. One outcome per line.', 'wp-user-avatar'); ?></p>
                        </div>
                        <div class="plb-field">
                            <label for="plb-excerpt"><?php esc_html_e('Short description', 'wp-user-avatar'); ?></label>
                            <textarea id="plb-excerpt" name="excerpt" rows="3" placeholder="<?php esc_attr_e('Used on course cards in the catalog', 'wp-user-avatar'); ?>"><?php echo esc_textarea($course->post->post_excerpt); ?></textarea>
                        </div>
                    </div>
                </div>
                <div class="plb-side-col">
                    <div class="plb-card">
                        <h3><?php esc_html_e('Course image', 'wp-user-avatar'); ?></h3>
                        <div class="plb-image-picker<?php echo $thumbnail_id ? ' has-image' : ''; ?>" data-plb-image-picker>
                            <input type="hidden" name="thumbnail_id" value="<?php echo esc_attr($thumbnail_id); ?>">
                            <button type="button" class="plb-image-preview" data-plb-image-choose>
                                <?php if ($thumbnail_id) echo wp_get_attachment_image($thumbnail_id, 'medium'); ?>
                                <span class="plb-image-empty"><span class="dashicons dashicons-format-image"></span><?php esc_html_e('Upload image', 'wp-user-avatar'); ?></span>
                            </button>
                            <button type="button" class="button-link plb-image-remove" data-plb-image-remove><?php esc_html_e('Remove image', 'wp-user-avatar'); ?></button>
                        </div>
                        <p class="description"><?php esc_html_e('Recommended size: 1280×720 pixels.', 'wp-user-avatar'); ?></p>
                    </div>
                    <div class="plb-card">
                        <div class="plb-field">
                            <label for="plb-intro-video"><?php esc_html_e('Promo video URL', 'wp-user-avatar'); ?></label>
                            <input type="url" id="plb-intro-video" name="intro_video" value="<?php echo esc_attr($course->get_intro_video()); ?>" placeholder="https://www.youtube.com/watch?v=…">
                            <p class="description"><?php esc_html_e('YouTube, Vimeo, Wistia or a video file URL. Replaces the image on the course page.', 'wp-user-avatar'); ?></p>
                        </div>
                        <div class="plb-field">
                            <label for="plb-level"><?php esc_html_e('Level', 'wp-user-avatar'); ?></label>
                            <select id="plb-level" name="level">
                                <?php foreach (Course::levels() as $key => $label) : ?>
                                    <option value="<?php echo esc_attr($key); ?>" <?php selected($course->get_level(), $key); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php $slug_field = apply_filters('ppress_lms_builder_slug_field', ['value' => $course->post->post_name, 'readonly' => false, 'description' => ''], $course); ?>
                        <div class="plb-field">
                            <label for="plb-slug"><?php esc_html_e('URL slug', 'wp-user-avatar'); ?></label>
                            <input type="text" id="plb-slug" name="slug" value="<?php echo esc_attr($slug_field['value']); ?>" <?php echo $slug_field['readonly'] ? 'readonly' : ''; ?>>
                            <?php if ($slug_field['description'] !== '') : ?>
                                <p class="description"><?php echo esc_html($slug_field['description']); ?></p>
                            <?php endif; ?>
                        </div>
                        <?php if ( ! empty($categories) && ! is_wp_error($categories)) : ?>
                            <div class="plb-field">
                                <label for="plb-categories"><?php esc_html_e('Categories', 'wp-user-avatar'); ?></label>
                                <select id="plb-categories" name="categories[]" multiple class="plb-select2">
                                    <?php foreach ($categories as $category) : ?>
                                        <option value="<?php echo esc_attr($category->term_id); ?>" <?php selected(in_array($category->term_id, $course_cats)); ?>><?php echo esc_html($category->name); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php do_action('ppress_lms_builder_details_side', $course); ?>
                </div>
            </div>
        </section>

        <!-- Pricing & Access -->
        <section class="plb-panel" data-plb-panel="pricing"<?php echo $active_tab != 'pricing' ? ' hidden' : ''; ?>>
            <div class="plb-narrow">
                <div class="plb-card">
                    <h3><?php esc_html_e('Who can take this course?', 'wp-user-avatar'); ?></h3>
                    <div class="plb-choice-cards">
                        <?php
                        $choices = [
                            Course::ACCESS_PAID       => [esc_html__('Paid', 'wp-user-avatar'), esc_html__('Students get access by purchasing one of the membership plans below.', 'wp-user-avatar'), 'dashicons-cart'],
                            Course::ACCESS_REGISTERED => [esc_html__('Free for members', 'wp-user-avatar'), esc_html__('Anyone with an account on your site can take the course.', 'wp-user-avatar'), 'dashicons-admin-users'],
                            Course::ACCESS_FREE       => [esc_html__('Free & open', 'wp-user-avatar'), esc_html__('Anyone can view the lessons. Signing in is only needed to track progress.', 'wp-user-avatar'), 'dashicons-unlock'],
                        ];
                        foreach ($choices as $value => $choice) : ?>
                            <label class="plb-choice-card">
                                <input type="radio" name="access" value="<?php echo esc_attr($value); ?>" <?php checked($access, $value); ?><?php disabled($access_locked && $value != Course::ACCESS_PAID); ?>>
                                <span class="plb-choice-card-body">
                                    <span class="dashicons <?php echo esc_attr($choice[2]); ?>"></span>
                                    <strong><?php echo esc_html($choice[0]); ?></strong>
                                    <span><?php echo esc_html($choice[1]); ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($access_locked) : ?>
                        <p class="description"><?php esc_html_e('This course is live and paid. Only a site administrator can make it free.', 'wp-user-avatar'); ?></p>
                    <?php endif; ?>
                </div>

                <div class="plb-card" data-plb-plans-card<?php echo $access != Course::ACCESS_PAID ? ' hidden' : ''; ?>>
                    <h3><?php esc_html_e('Plans that unlock this course', 'wp-user-avatar'); ?></h3>
                    <p class="description"><?php esc_html_e('Students with an active subscription to any of the selected plans can take this course. One plan can unlock several courses, which is how you sell bundles and all-access memberships.', 'wp-user-avatar'); ?></p>
                    <?php if ( ! current_user_can('manage_options')) : ?>
                        <p class="description"><strong><?php esc_html_e('The site administrator sets which plans sell this course.', 'wp-user-avatar'); ?></strong></p>
                    <?php endif; ?>

                    <div class="plb-plan-list" data-plb-plan-list>
                        <?php foreach ($plans as $plan) : ?>
                            <label class="plb-plan<?php echo ! $plan['active'] ? ' is-inactive' : ''; ?>">
                                <input type="checkbox" name="plans[]" value="<?php echo esc_attr($plan['id']); ?>" <?php checked(in_array($plan['id'], $course_plans, true)); ?><?php disabled( ! current_user_can('manage_options')); ?>>
                                <span class="plb-plan-name"><?php echo esc_html($plan['name']); ?><?php if ( ! $plan['active']) : ?> <em>(<?php esc_html_e('inactive', 'wp-user-avatar'); ?>)</em><?php endif; ?></span>
                                <span class="plb-plan-price"><?php echo esc_html($plan['price']); ?> <small><?php echo esc_html($plan['billing']); ?></small></span>
                                <a href="<?php echo esc_url($plan['edit_url']); ?>" target="_blank" class="plb-plan-edit" title="<?php esc_attr_e('Edit plan', 'wp-user-avatar'); ?>"><span class="dashicons dashicons-external"></span></a>
                            </label>
                        <?php endforeach; ?>
                        <p class="plb-plan-empty"<?php echo ! empty($plans) ? ' hidden' : ''; ?>><?php esc_html_e('You have no membership plans yet. Create one below to start selling this course.', 'wp-user-avatar'); ?></p>
                    </div>

                    <?php if (current_user_can('manage_options')) : ?>
                        <details class="plb-new-plan"<?php echo empty($plans) ? ' open' : ''; ?>>
                            <summary><span class="dashicons dashicons-plus-alt2"></span> <?php esc_html_e('Create a plan for this course', 'wp-user-avatar'); ?></summary>
                            <div class="plb-new-plan-fields" data-plb-new-plan>
                                <div class="plb-field">
                                    <label for="plb-plan-name"><?php esc_html_e('Plan name', 'wp-user-avatar'); ?></label>
                                    <input type="text" id="plb-plan-name" data-plb-plan-field="name" placeholder="<?php esc_attr_e('Defaults to the course title', 'wp-user-avatar'); ?>">
                                </div>
                                <div class="plb-field plb-field-price">
                                    <label for="plb-plan-price"><?php esc_html_e('Price', 'wp-user-avatar'); ?></label>
                                    <div class="plb-input-prefix">
                                        <span><?php echo esc_html(html_entity_decode(ppress_get_currency_symbol())); ?></span>
                                        <input type="text" inputmode="decimal" id="plb-plan-price" data-plb-plan-field="price" placeholder="49.00">
                                    </div>
                                </div>
                                <div class="plb-field">
                                    <label for="plb-plan-billing"><?php esc_html_e('Payment', 'wp-user-avatar'); ?></label>
                                    <select id="plb-plan-billing" data-plb-plan-field="billing_frequency">
                                        <option value="lifetime"><?php esc_html_e('One-time payment', 'wp-user-avatar'); ?></option>
                                        <?php foreach ($billing_options as $key => $label) : ?>
                                            <?php if ($key == 'lifetime') continue; ?>
                                            <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html(sprintf(__('Subscription — %s', 'wp-user-avatar'), $label)); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <button type="button" class="button button-secondary" data-plb-create-plan><?php esc_html_e('Create plan', 'wp-user-avatar'); ?></button>
                                <p class="description"><?php esc_html_e('Plans can be fine-tuned later (free trials, signup fees, limited payments) from Membership Plans.', 'wp-user-avatar'); ?></p>
                            </div>
                        </details>
                    <?php endif; ?>
                </div>

                <div class="plb-card">
                    <h3><?php esc_html_e('Learning experience', 'wp-user-avatar'); ?></h3>
                    <label class="plb-toggle">
                        <input type="checkbox" name="sequential" value="yes" <?php checked($course->is_sequential()); ?>>
                        <span class="plb-toggle-ui"></span>
                        <span>
                            <strong><?php esc_html_e('Require lessons to be completed in order', 'wp-user-avatar'); ?></strong>
                            <span class="description"><?php esc_html_e('Students must complete each lesson (and pass each quiz) before moving to the next.', 'wp-user-avatar'); ?></span>
                        </span>
                    </label>
                    <?php do_action('ppress_lms_builder_learning_experience', $course); ?>
                </div>

                <?php do_action('ppress_lms_builder_access_rules', $course); ?>
            </div>
        </section>
    </form>

    <!-- Students -->
    <section class="plb-panel" data-plb-panel="students"<?php echo $active_tab != 'students' ? ' hidden' : ''; ?>>
        <div class="plb-card">
            <div class="plb-students-toolbar">
                <form class="plb-enroll-form" data-plb-enroll-form>
                    <label for="plb-enroll-user" class="screen-reader-text"><?php esc_html_e('Username, email or user ID', 'wp-user-avatar'); ?></label>
                    <input type="text" id="plb-enroll-user" placeholder="<?php esc_attr_e('Username, email or user ID', 'wp-user-avatar'); ?>">
                    <button type="submit" class="button button-primary"><?php esc_html_e('Enroll student', 'wp-user-avatar'); ?></button>
                </form>
                <form method="get" class="plb-student-search">
                    <input type="hidden" name="page" value="<?php echo esc_attr(PPRESS_LMS_COURSES_SETTINGS_SLUG); ?>">
                    <input type="hidden" name="view" value="builder">
                    <input type="hidden" name="id" value="<?php echo esc_attr($course->get_id()); ?>">
                    <input type="hidden" name="tab" value="students">
                    <input type="search" name="student_search" value="<?php echo esc_attr($search); ?>" placeholder="<?php esc_attr_e('Search students', 'wp-user-avatar'); ?>">
                </form>
            </div>
            <p class="description"><?php esc_html_e('Students who buy a plan attached to this course are enrolled automatically. Students you enroll here get access regardless of their subscriptions.', 'wp-user-avatar'); ?></p>

            <div class="plb-table-scroll">
                <table class="widefat striped plb-students-table">
                    <thead>
                    <tr>
                        <th><?php esc_html_e('Student', 'wp-user-avatar'); ?></th>
                        <th><?php esc_html_e('Progress', 'wp-user-avatar'); ?></th>
                        <th><?php esc_html_e('Enrolled', 'wp-user-avatar'); ?></th>
                        <th><?php esc_html_e('Last activity', 'wp-user-avatar'); ?></th>
                        <th><?php esc_html_e('Source', 'wp-user-avatar'); ?></th>
                        <th></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($enrollments)) : ?>
                        <tr>
                            <td colspan="6" class="plb-empty-row"><?php esc_html_e('No students yet.', 'wp-user-avatar'); ?></td>
                        </tr>
                    <?php endif; ?>
                    <?php foreach ($enrollments as $enrollment) : ?>
                        <?php
                        $student = get_userdata($enrollment->user_id);
                        if ( ! $student) continue;
                        $progress = Progress::get_course_progress($student->ID, $students_course);
                        $sources  = [
                            Repository::SOURCE_PLAN   => esc_html__('Purchase', 'wp-user-avatar'),
                            Repository::SOURCE_MANUAL => esc_html__('Manual', 'wp-user-avatar'),
                            Repository::SOURCE_FREE   => esc_html__('Free', 'wp-user-avatar'),
                        ];
                        ?>
                        <tr data-user-id="<?php echo esc_attr($student->ID); ?>">
                            <td class="plb-student">
                                <?php echo get_avatar($student->ID, 32); ?>
                                <div>
                                    <a href="<?php echo esc_url(get_edit_user_link($student->ID)); ?>"><strong><?php echo esc_html($student->display_name); ?></strong></a>
                                    <span><?php echo esc_html($student->user_email); ?></span>
                                </div>
                            </td>
                            <td>
                                <div class="plb-progress"><span style="width:<?php echo esc_attr($progress['percent']); ?>%"></span></div>
                                <span class="description">
                                    <?php
                                    // lessons added after a student finished make the stored status stale, so check progress too.
                                    if ($enrollment->status == Repository::STATUS_COMPLETED && $progress['completed'] >= $progress['total']) {
                                        printf(esc_html__('Completed %s', 'wp-user-avatar'), esc_html(wp_date(get_option('date_format'), strtotime($enrollment->completed_at . ' UTC'))));
                                    } else {
                                        printf(esc_html__('%1$s/%2$s lessons', 'wp-user-avatar'), $progress['completed'], $progress['total']);
                                    }
                                    ?>
                                </span>
                            </td>
                            <td><?php echo esc_html(wp_date(get_option('date_format'), strtotime($enrollment->enrolled_at . ' UTC'))); ?></td>
                            <td><?php echo $enrollment->last_activity ? esc_html(sprintf(__('%s ago', 'wp-user-avatar'), human_time_diff(strtotime($enrollment->last_activity . ' UTC')))) : '&mdash;'; ?></td>
                            <td><?php echo esc_html($sources[$enrollment->source] ?? $enrollment->source); ?></td>
                            <td class="plb-row-actions">
                                <?php do_action('ppress_lms_builder_student_row_actions', $student->ID, $students_course, $enrollment); ?>
                                <button type="button" class="button-link button-link-delete" data-plb-unenroll="<?php echo esc_attr($student->ID); ?>"><?php esc_html_e('Remove', 'wp-user-avatar'); ?></button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($students_page > 1 || $has_next_page) : ?>
                <div class="tablenav"><div class="tablenav-pages">
                    <?php if ($students_page > 1) : ?>
                        <a class="button" href="<?php echo esc_url(add_query_arg(['tab' => 'students', 'student_page' => $students_page - 1])); ?>">&lsaquo; <?php esc_html_e('Previous', 'wp-user-avatar'); ?></a>
                    <?php endif; ?>
                    <?php if ($has_next_page) : ?>
                        <a class="button" href="<?php echo esc_url(add_query_arg(['tab' => 'students', 'student_page' => $students_page + 1])); ?>"><?php esc_html_e('Next', 'wp-user-avatar'); ?> &rsaquo;</a>
                    <?php endif; ?>
                </div></div>
            <?php endif; ?>
        </div>

        <?php do_action('ppress_lms_builder_students_panel', $students_course); ?>
    </section>
</div>

<!-- Lesson editor drawer -->
<div class="plb-drawer-backdrop" data-plb-drawer-backdrop hidden></div>
<aside class="plb-drawer" data-plb-drawer aria-hidden="true" aria-labelledby="plb-lesson-title" role="dialog">
    <div class="plb-drawer-header">
        <input type="text" id="plb-lesson-title" class="plb-drawer-title" data-plb-lesson-field="title" placeholder="<?php esc_attr_e('Lesson title', 'wp-user-avatar'); ?>">
        <button type="button" class="plb-icon-btn" data-plb-drawer-close title="<?php esc_attr_e('Close', 'wp-user-avatar'); ?>"><span class="dashicons dashicons-no-alt"></span></button>
    </div>
    <div class="plb-drawer-body">
        <div class="plb-drawer-main">
            <div class="plb-segmented" data-plb-lesson-types>
                <button type="button" data-type="video"><span class="dashicons dashicons-video-alt3"></span> <?php esc_html_e('Video', 'wp-user-avatar'); ?></button>
                <button type="button" data-type="text"><span class="dashicons dashicons-media-text"></span> <?php esc_html_e('Text', 'wp-user-avatar'); ?></button>
                <button type="button" data-type="quiz"><span class="dashicons dashicons-editor-help"></span> <?php esc_html_e('Quiz', 'wp-user-avatar'); ?></button>
                <?php
                /**
                 * Buttons for lesson types added with ppress_lms_lesson_types: <button type="button" data-type="my_type">.
                 * Fields wrapped in data-plb-show-for="my_type" only show for that type.
                 */
                do_action('ppress_lms_builder_lesson_type_buttons', $course);
                ?>
            </div>

            <div class="plb-field" data-plb-show-for="video">
                <label for="plb-lesson-video"><?php esc_html_e('Video URL', 'wp-user-avatar'); ?></label>
                <div class="plb-input-with-button">
                    <input type="url" id="plb-lesson-video" data-plb-lesson-field="video" placeholder="https://www.youtube.com/watch?v=… or https://vimeo.com/…">
                    <button type="button" class="button" data-plb-video-upload><?php esc_html_e('Upload', 'wp-user-avatar'); ?></button>
                </div>
                <p class="description"><?php esc_html_e('Paste a YouTube, Vimeo, Wistia, Loom or Bunny Stream link, or upload a video to your media library.', 'wp-user-avatar'); ?></p>
                <p class="description"><strong><?php esc_html_e('For paid lessons, host the video on Vimeo or Wistia and restrict it to play only on your site (domain-level privacy).', 'wp-user-avatar'); ?></strong> <?php esc_html_e('Videos uploaded to the media library or public YouTube links can be copied and shared by anyone who finds the address.', 'wp-user-avatar'); ?></p>
            </div>

            <?php
            /**
             * Extra lesson settings. Inputs with a data-plb-extra="key" attribute are filled from and saved to the
             * lesson's "extra" data automatically.
             */
            do_action('ppress_lms_builder_lesson_main_fields', $course);
            ?>

            <div class="plb-quiz-builder" data-plb-show-for="quiz">
                <div class="plb-quiz-settings">
                    <div class="plb-field">
                        <label for="plb-quiz-pass"><?php esc_html_e('Passing score', 'wp-user-avatar'); ?></label>
                        <div class="plb-input-suffix">
                            <input type="number" min="0" max="100" id="plb-quiz-pass" data-plb-quiz-setting="pass_mark">
                            <span>%</span>
                        </div>
                    </div>
                    <label class="plb-toggle plb-toggle-sm">
                        <input type="checkbox" data-plb-quiz-setting="show_answers" value="yes">
                        <span class="plb-toggle-ui"></span>
                        <span><?php esc_html_e('Show correct answers after passing', 'wp-user-avatar'); ?></span>
                    </label>
                    <label class="plb-toggle plb-toggle-sm">
                        <input type="checkbox" data-plb-quiz-setting="allow_retake" value="yes">
                        <span class="plb-toggle-ui"></span>
                        <span><?php esc_html_e('Allow retakes after passing', 'wp-user-avatar'); ?></span>
                    </label>
                    <label class="plb-toggle plb-toggle-sm">
                        <input type="checkbox" data-plb-quiz-setting="shuffle" value="yes">
                        <span class="plb-toggle-ui"></span>
                        <span><?php esc_html_e('Shuffle answer choices', 'wp-user-avatar'); ?></span>
                    </label>
                    <div class="plb-field">
                        <label for="plb-quiz-random"><?php esc_html_e('Questions per attempt', 'wp-user-avatar'); ?></label>
                        <input type="number" min="0" id="plb-quiz-random" data-plb-quiz-setting="random_count" placeholder="<?php esc_attr_e('All', 'wp-user-avatar'); ?>" title="<?php esc_attr_e('Draw this many random questions from the quiz for each attempt. Leave empty to use every question.', 'wp-user-avatar'); ?>">
                    </div>
                    <div class="plb-field">
                        <label for="plb-quiz-time"><?php esc_html_e('Time limit', 'wp-user-avatar'); ?></label>
                        <div class="plb-input-suffix">
                            <input type="number" min="0" id="plb-quiz-time" data-plb-quiz-setting="time_limit" placeholder="<?php esc_attr_e('None', 'wp-user-avatar'); ?>">
                            <span><?php esc_html_e('min', 'wp-user-avatar'); ?></span>
                        </div>
                    </div>
                    <div class="plb-field">
                        <label for="plb-quiz-attempts"><?php esc_html_e('Attempts allowed', 'wp-user-avatar'); ?></label>
                        <input type="number" min="0" id="plb-quiz-attempts" data-plb-quiz-setting="max_attempts" placeholder="<?php esc_attr_e('Unlimited', 'wp-user-avatar'); ?>">
                    </div>
                    <p class="description plb-quiz-settings-note"><?php esc_html_e('Questions per attempt turns the quiz into a question bank: each attempt draws a random set. Students who use up their attempts without passing are locked out of the quiz.', 'wp-user-avatar'); ?></p>
                </div>
                <div class="plb-questions" data-plb-questions></div>
                <button type="button" class="button plb-add-question" data-plb-add-question><span class="dashicons dashicons-plus-alt2"></span> <?php esc_html_e('Add question', 'wp-user-avatar'); ?></button>
            </div>

            <div class="plb-field plb-content-field">
                <label for="plb-lesson-content" data-plb-content-label><?php esc_html_e('Lesson content', 'wp-user-avatar'); ?></label>
                <textarea id="plb-lesson-content" rows="14"></textarea>
            </div>
        </div>

        <div class="plb-drawer-side">
            <div class="plb-field">
                <label for="plb-lesson-status"><?php esc_html_e('Status', 'wp-user-avatar'); ?></label>
                <select id="plb-lesson-status" data-plb-lesson-field="status">
                    <option value="publish"><?php esc_html_e('Published', 'wp-user-avatar'); ?></option>
                    <option value="draft"><?php esc_html_e('Draft', 'wp-user-avatar'); ?></option>
                </select>
            </div>
            <div class="plb-field">
                <label for="plb-lesson-duration"><?php esc_html_e('Duration', 'wp-user-avatar'); ?></label>
                <div class="plb-input-suffix">
                    <input type="number" min="0" id="plb-lesson-duration" data-plb-lesson-field="duration" placeholder="0">
                    <span><?php esc_html_e('min', 'wp-user-avatar'); ?></span>
                </div>
            </div>
            <label class="plb-toggle plb-toggle-sm">
                <input type="checkbox" data-plb-lesson-field="preview" value="yes">
                <span class="plb-toggle-ui"></span>
                <span>
                    <strong><?php esc_html_e('Free preview', 'wp-user-avatar'); ?></strong>
                    <span class="description"><?php esc_html_e('Anyone can view this lesson.', 'wp-user-avatar'); ?></span>
                </span>
            </label>
            <div class="plb-field">
                <label for="plb-lesson-drip"><?php esc_html_e('Drip', 'wp-user-avatar'); ?></label>
                <div class="plb-input-suffix">
                    <input type="number" min="0" id="plb-lesson-drip" data-plb-lesson-field="drip_days" placeholder="0">
                    <span><?php esc_html_e('days', 'wp-user-avatar'); ?></span>
                </div>
                <p class="description"><?php esc_html_e('Unlock this many days after the student enrolls (or after the course start date, if later). 0 makes it available immediately.', 'wp-user-avatar'); ?></p>
            </div>
            <div class="plb-field">
                <label><?php esc_html_e('Downloadable resources', 'wp-user-avatar'); ?></label>
                <ul class="plb-attachments" data-plb-attachments></ul>
                <button type="button" class="button" data-plb-add-attachment><span class="dashicons dashicons-paperclip"></span> <?php esc_html_e('Add file', 'wp-user-avatar'); ?></button>
                <p class="description"><?php esc_html_e('Only students who can open this lesson can download its files. Files you upload here are stored in a protected folder. Files picked from the Media Library keep their public URL, so upload private files here instead.', 'wp-user-avatar'); ?></p>
            </div>
            <?php do_action('ppress_lms_builder_lesson_side_fields', $course); ?>
        </div>
    </div>
    <div class="plb-drawer-footer">
        <button type="button" class="button-link button-link-delete" data-plb-lesson-delete><?php esc_html_e('Delete lesson', 'wp-user-avatar'); ?></button>
        <a href="#" class="button-link plb-open-editor" data-plb-lesson-editor-link target="_blank"><?php esc_html_e('Open in WordPress editor', 'wp-user-avatar'); ?> <span class="dashicons dashicons-external"></span></a>
        <span class="plb-spacer"></span>
        <button type="button" class="button" data-plb-drawer-close><?php esc_html_e('Cancel', 'wp-user-avatar'); ?></button>
        <button type="button" class="button button-primary" data-plb-lesson-save><?php esc_html_e('Save lesson', 'wp-user-avatar'); ?></button>
    </div>
</aside>
