<?php

use ProfilePress\Core\Membership\CheckoutPlanGrid;
use ProfilePress\Core\Membership\Models\Group\GroupEntity;
use ProfilePress\Core\Membership\Models\Plan\PlanEntity;

/**
 * Plans to choose from (CheckoutPlanGrid), as cards (grid) or as one row per plan (list): the checkout page opened
 * without a plan, and the [profilepress-plans] shortcode.
 *
 * @var array $items
 * @var string $layout
 * @var string $checkout_url
 * @var int $columns cards per row in the grid; 0 fits as many as there's room for.
 * @var bool $heading whether to show "Choose a plan" and the intro.
 * @var string $button_text the sign-up buttons' text, unless a plan has its own; "" for the default.
 * @var bool $toggle whether to add a Monthly/Yearly toggle, when the plans include both.
 */

$is_list     = $layout == CheckoutPlanGrid::LAYOUT_LIST;
$columns     = isset($columns) ? (int)$columns : 0;
$heading     = isset($heading) ? (bool)$heading : true;
$button_text = isset($button_text) ? (string)$button_text : '';
// without JavaScript the toggle stays hidden and every card shows.
$toggle = ! empty($toggle) && CheckoutPlanGrid::has_monthly_and_yearly($items);

$has_featured = (bool)array_filter($items, function ($item) {
    return $item['type'] == 'plan' && ! empty($item['featured']);
});

$classes = ['ppress-plan-grid'];
if ($is_list) $classes[] = 'is-list';
if ( ! $is_list && $columns) $classes[] = 'has-columns-' . $columns;
if ($has_featured) $classes[] = 'has-featured';

$cards_id = $toggle ? wp_unique_id('ppress-plan-grid-cards-') : '';

// black text on a light theme primary, for browsers that can't work it out in CSS (see checkout.css).
$accent_text = CheckoutPlanGrid::accent_text_color();

if ($toggle) CheckoutPlanGrid::enqueue_toggle_script();

// a GET form drops the query string of its action (plain permalinks), so it's sent as fields.
$checkout_query = [];
wp_parse_str((string)wp_parse_url($checkout_url, PHP_URL_QUERY), $checkout_query);

$plan_button = function ($item) use ($button_text) {
    $plan = $item['plan'];

    if ($item['current']) {
        printf('<span class="ppress-plan-grid__button is-disabled">%s</span>', esc_html__('Your current plan', 'wp-user-avatar'));

        return;
    }

    if ( ! empty($item['switch_blocked'])) {
        printf(
            '<span class="ppress-plan-grid__button is-disabled" title="%s">%s</span>',
            esc_attr__('You can switch plans once your current subscription is active and paid.', 'wp-user-avatar'),
            /* translators: %s: plan name */
            esc_html(sprintf(__('Switch to %s', 'wp-user-avatar'), $plan->get_name()))
        );

        return;
    }

    if ( ! empty($item['switch_url'])) {
        printf(
            '<a class="ppress-plan-grid__button" href="%s">%s</a>',
            esc_url($item['switch_url']),
            /* translators: %s: plan name */
            esc_html(sprintf(__('Switch to %s', 'wp-user-avatar'), $plan->get_name()))
        );

        return;
    }

    $text = CheckoutPlanGrid::button_text($plan, $button_text);

    printf(
        '<a class="ppress-plan-grid__button" href="%s" aria-label="%s">%s</a>',
        esc_url($item['url']),
        esc_attr($text . ': ' . $plan->get_name()),
        esc_html($text)
    );
};

$plan_card_attributes = function ($item, $extra_classes = []) use ($toggle) {
    $classes = array_merge(['ppress-plan-grid__card'], $extra_classes);
    if ($item['current']) $classes[] = 'is-current';
    if ( ! empty($item['featured'])) $classes[] = 'is-featured';
    if (CheckoutPlanGrid::features($item['plan'])) $classes[] = 'has-features';

    printf('class="%s"', esc_attr(implode(' ', $classes)));

    $period = $toggle ? CheckoutPlanGrid::billing_period($item['plan']) : '';
    if ($period !== '') printf(' data-ppress-billing="%s"', esc_attr($period));
};

$featured_badge = function ($item) {
    if (empty($item['featured'])) return;

    printf('<span class="ppress-plan-grid__featured-badge">%s</span>', esc_html(CheckoutPlanGrid::badge_text($item['plan'])));
};

$features = function (PlanEntity $plan) {
    $list = CheckoutPlanGrid::features($plan);

    if (empty($list)) return;

    echo '<ul class="ppress-plan-grid__features">';
    foreach ($list as $feature) {
        printf('<li>%s</li>', esc_html($feature));
    }
    echo '</ul>';
};

$billing_toggle = function () use ($cards_id) {
    $periods = [
        CheckoutPlanGrid::BILLING_MONTHLY => __('Monthly', 'wp-user-avatar'),
        CheckoutPlanGrid::BILLING_YEARLY  => __('Yearly', 'wp-user-avatar'),
    ];

    printf('<div class="ppress-plan-grid__toggle" role="group" aria-label="%s" data-ppress-announce="%s" hidden>', esc_attr__('Billing period', 'wp-user-avatar'), esc_attr__('Showing %s plans.', 'wp-user-avatar'));
    foreach ($periods as $period => $label) {
        printf(
            '<button type="button" class="ppress-plan-grid__toggle-button" value="%s" aria-pressed="%s" aria-controls="%s">%s</button>',
            esc_attr($period),
            $period == CheckoutPlanGrid::BILLING_MONTHLY ? 'true' : 'false',
            esc_attr($cards_id),
            esc_html($label)
        );
    }
    echo '</div>';
};

$billing_attribute = function ($plan) use ($toggle) {
    $period = $toggle ? CheckoutPlanGrid::billing_period($plan) : '';

    if ($period !== '') printf(' data-ppress-billing="%s"', esc_attr($period));
};

// the list cuts a description to one line; the full text shows on hover.
$short_description = function (PlanEntity $plan) {
    $text = CheckoutPlanGrid::plain_description($plan);

    if ($text !== '') {
        printf('<p class="ppress-plan-grid__desc is-short" title="%1$s">%1$s</p>', esc_attr($text));
    }
};

$group_fields = function ($item) use ($checkout_query) {
    foreach ($checkout_query as $name => $value) {
        if ( ! is_array($value)) printf('<input type="hidden" name="%s" value="%s">', esc_attr($name), esc_attr($value));
    }
    // a member of the group is taken to the plan change checkout, with the chosen plan selected (FrontendController::change_plan_shim).
    printf('<input type="hidden" name="group" value="%s">', esc_attr($item['group']->get_id()));
};

$group_status = function ($item) {
    if ( ! $item['current_plan_id']) {
        esc_html_e('Choose a plan. You can switch later.', 'wp-user-avatar');
    } elseif ($item['can_switch']) {
        esc_html_e('Choose the plan to switch to.', 'wp-user-avatar');
    } else {
        esc_html_e('You can switch plans once your current subscription is active and paid.', 'wp-user-avatar');
    }
};

$group_button = function ($item) {
    if ($item['current_plan_id'] && ! $item['can_switch']) {
        printf('<span class="ppress-plan-grid__button is-disabled">%s</span>', esc_html__('Switch plan', 'wp-user-avatar'));

        return;
    }

    printf(
        '<button type="submit" class="ppress-plan-grid__button">%s</button>',
        $item['current_plan_id'] ? esc_html__('Switch plan', 'wp-user-avatar') : esc_html__('Continue', 'wp-user-avatar')
    );
};

$current_badge = function () {
    printf('<span class="ppress-plan-grid__badge">%s</span>', esc_html__('Your current plan', 'wp-user-avatar'));
};
?>
<div class="<?php echo esc_attr(implode(' ', $classes)); ?>"<?php echo $toggle ? ' data-ppress-billing-toggle' : ''; ?><?php echo $accent_text ? ' style="--_pp-plans-on-accent:' . esc_attr($accent_text) . '"' : ''; ?>>
    <?php if ($heading) : ?>
        <h2 class="ppress-plan-grid__title"><?php esc_html_e('Choose a plan', 'wp-user-avatar'); ?></h2>
        <p class="ppress-plan-grid__intro"><?php echo esc_html(apply_filters('ppress_checkout_plan_grid_intro', __('Pick the plan that suits you. You can change or cancel it later from your account.', 'wp-user-avatar'))); ?></p>
    <?php endif; ?>

    <?php if ($toggle) $billing_toggle(); ?>
    <?php if ($toggle) : ?><p class="ppress-plan-grid__status" role="status" aria-live="polite"></p><?php endif; ?>

    <div class="ppress-plan-grid__cards"<?php echo $cards_id ? ' id="' . esc_attr($cards_id) . '"' : ''; ?>>
        <?php foreach ($items as $item) : ?>
            <?php if ($item['type'] == 'plan') : /** @var PlanEntity $plan */ $plan = $item['plan']; $terms = CheckoutPlanGrid::terms($plan); ?>
                <?php if ($is_list) : ?>
                    <div <?php $plan_card_attributes($item, ['is-row']); ?>>
                        <div class="ppress-plan-grid__info">
                            <h3 class="ppress-plan-grid__name"><?php echo esc_html($plan->get_name()); ?><?php $featured_badge($item); ?><?php if ($item['current']) $current_badge(); ?></h3>
                            <?php $short_description($plan); ?>
                            <?php $features($plan); ?>
                        </div>
                        <div class="ppress-plan-grid__pricing">
                            <div class="ppress-plan-grid__price"><?php echo CheckoutPlanGrid::price_html($plan); ?></div>
                            <?php if ($terms) : ?><p class="ppress-plan-grid__terms"><?php echo esc_html($terms); ?></p><?php endif; ?>
                        </div>
                        <?php $plan_button($item); ?>
                    </div>
                <?php else : ?>
                    <div <?php $plan_card_attributes($item); ?>>
                        <?php $featured_badge($item); ?>
                        <?php if ($item['current']) $current_badge(); ?>
                        <h3 class="ppress-plan-grid__name"><?php echo esc_html($plan->get_name()); ?></h3>
                        <div class="ppress-plan-grid__price"><?php echo CheckoutPlanGrid::price_html($plan); ?></div>
                        <?php if ($terms) : ?><p class="ppress-plan-grid__terms"><?php echo esc_html($terms); ?></p><?php endif; ?>
                        <div class="ppress-plan-grid__desc"><?php echo wp_kses_post(wpautop($plan->get_description())); ?></div>
                        <?php $features($plan); ?>
                        <?php $plan_button($item); ?>
                    </div>
                <?php endif; ?>
            <?php else : /** @var GroupEntity $group */ $group = $item['group']; ?>
                <form class="ppress-plan-grid__card is-group" method="get" action="<?php echo esc_url($checkout_url); ?>">
                    <?php $group_fields($item); ?>
                    <div class="ppress-plan-grid__group-head">
                        <h3 class="ppress-plan-grid__name"><?php echo esc_html($group->get_name()); ?></h3>
                        <p class="ppress-plan-grid__terms"><?php $group_status($item); ?></p>
                    </div>
                    <div class="ppress-plan-grid__options">
                        <?php foreach ($item['plans'] as $plan) : $terms = CheckoutPlanGrid::terms($plan); ?>
                            <label class="ppress-plan-grid__option"<?php $billing_attribute($plan); ?>>
                                <input type="radio" name="default" value="<?php echo esc_attr($plan->get_id()); ?>" <?php checked($item['selected'], (int)$plan->get_id()); ?>>
                                <span class="ppress-plan-grid__option-name">
                                    <?php echo esc_html($plan->get_name()); ?>
                                    <?php if ((int)$plan->get_id() === $item['current_plan_id']) $current_badge(); ?>
                                    <?php if ($is_list) $short_description($plan); ?>
                                    <?php if ($terms) : ?><small><?php echo esc_html($terms); ?></small><?php endif; ?>
                                </span>
                                <span class="ppress-plan-grid__option-price"><?php echo CheckoutPlanGrid::price_html($plan); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="ppress-plan-grid__group-foot"><?php $group_button($item); ?></div>
                </form>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
</div>
