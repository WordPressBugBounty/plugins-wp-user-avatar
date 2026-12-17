<?php

use ProfilePress\Core\Admin\SettingsPages\Membership\SettingsFieldsParser;
use ProfilePress\Core\Membership\Models\Group\GroupFactory;
use ProfilePress\Core\Membership\Repositories\PlanRepository;

$group_details = [
    [
        'id'    => 'name',
        'type'  => 'text',
        'label' => esc_html__('Group Name', 'wp-user-avatar'),
    ],
    [
        'id'          => 'plan_ids',
        'type'        => 'select2',
        'label'       => esc_html__('Membership Plans', 'wp-user-avatar'),
        'options'     => (function () {
            $bucket = [];
            foreach (PlanRepository::init()->retrieveAll() as $plan) {
                $bucket[$plan->get_id()] = $plan->get_name();
            }

            return $bucket;
        })(),
        'description' => esc_html__('Select membership plans to add to this group so customers can switch between the plans. A plan should belong to only one group. Adding a plan that is already in another group can break plan switching and proration.', 'wp-user-avatar')
    ],
    [
        'id'          => 'plans_display_field',
        'type'        => 'select',
        'label'       => esc_html__('Plans Checkout Display', 'wp-user-avatar'),
        'options'     => [
            'radio'  => esc_html__('Radio Buttons', 'wp-user-avatar'),
            'select' => esc_html__('Select Dropdown', 'wp-user-avatar'),
        ],
        'description' => esc_html__('Select how you want to display the membership plans for selection on the Group checkout page.', 'wp-user-avatar')
    ]
];

$group_data = GroupFactory::fromId(absint(ppressGET_var('id')));

if (ppressGET_var('ppress_group_action') == 'edit' && ! $group_data->exists()) {
    ppress_content_http_redirect(PPRESS_MEMBERSHIP_GROUPS_SETTINGS_PAGE);

    return;
}

add_action('add_meta_boxes', function () use ($group_details, $group_data) {

    add_meta_box(
        'ppress-membership-group-content',
        esc_html__('Group Details', 'wp-user-avatar'),
        function () use ($group_details, $group_data) {
            echo '<div class="ppress-membership-group-details">';
            (new SettingsFieldsParser($group_details, $group_data, 'ppress-group-control'))->build();
            echo '</div>';
        },
        'ppmembershipgroup'
    );

    add_meta_box(
        'submitdiv',
        __('Publish', 'wp-user-avatar'),
        function () {
            require dirname(__FILE__) . '/groups-page-sidebar.php';
        },
        'ppmembershipgroup',
        'sidebar'
    );


    if ($group_data->exists()) {
        add_meta_box(
            'ppress-plan-group-checkout-url',
            __('Checkout URL', 'wp-user-avatar'),
            function () use ($group_data) {
                ?>
                <div class="ppress-subscription-plan-payment-links">
                    <p>
                        <input type="text" id="ppress-group-checkout-url" onfocus="this.select();" readonly="readonly" value="<?= esc_url($group_data->get_checkout_url()) ?>" style="width: 100%;"/>
                    </p>
                    <p style="display: flex; align-items: center; gap: 10px;">
                        <button type="button" class="button ppress-copy-btn" data-copy="#ppress-group-checkout-url"><?php esc_html_e('Copy URL', 'wp-user-avatar'); ?></button>
                        <span class="ppress-copy-msg" style="color: green; display: none;"></span>
                    </p>
                </div>
                <?php
            },
            'ppmembershipgroup',
            'sidebar'
        );

        add_meta_box(
            'ppress-plan-group-shortcode',
            __('Pricing Section Shortcode', 'wp-user-avatar'),
            function () use ($group_data) {
                ?>
                <div class="ppress-subscription-plan-payment-links">
                    <p><?php esc_html_e("Shows this group's plans side by side on any page, each with a button to its checkout.", 'wp-user-avatar'); ?></p>
                    <p>
                        <input type="text" id="ppress-group-shortcode" onfocus="this.select();" readonly="readonly" value="<?= esc_attr(sprintf('[profilepress-plans group="%d"]', $group_data->get_id())) ?>" style="width: 100%;"/>
                    </p>
                    <p style="display: flex; align-items: center; gap: 10px;">
                        <button type="button" class="button ppress-copy-btn" data-copy="#ppress-group-shortcode"><?php esc_html_e('Copy Shortcode', 'wp-user-avatar'); ?></button>
                        <span class="ppress-copy-msg" style="color: green; display: none;"></span>
                    </p>
                    <div class="description ppress-shortcode-options">
                        <p><?php esc_html_e('Options you can add to it:', 'wp-user-avatar'); ?></p>
                        <ul style="list-style: disc; margin-left: 18px;">
                            <li><?php printf(
                                /* translators: 1: layout="grid", 2: layout="list", 3: name of the Plans Layout setting */
                                    esc_html__('%1$s shows cards side by side; %2$s shows one row per plan. Without it, the shortcode uses the %3$s setting (Settings → General → Payment Pages), which is Grid unless you changed it. So if the plans come out as a list, add %1$s.', 'wp-user-avatar'),
                                    '<code>layout="grid"</code>', '<code>layout="list"</code>', '<strong>' . esc_html__('Plans Layout', 'wp-user-avatar') . '</strong>'
                                ); ?></li>
                            <li><?php printf(
                                /* translators: %s: columns="3" */
                                    esc_html__('%s sets how many cards sit in a row, from 1 to 4. It only applies to the grid; without it, as many fit as there is room for. On phones the cards always stack.', 'wp-user-avatar'),
                                    '<code>columns="3"</code>'
                                ); ?></li>
                            <li><?php printf(
                                /* translators: %s: heading="yes" */
                                    esc_html__('%s adds a "Choose a plan" heading and a short intro above the plans.', 'wp-user-avatar'),
                                    '<code>heading="yes"</code>'
                                ); ?></li>
                            <li><?php printf(
                                /* translators: 1: featured="12", 2: featured="none", 3: name of the plan setting */
                                    esc_html__('%1$s highlights the plan with ID 12, with a badge, instead of the plans with %3$s ticked on their edit screen (Pricing Table tab); %2$s highlights none.', 'wp-user-avatar'),
                                    '<code>featured="12"</code>', '<code>featured="none"</code>', '<strong>' . esc_html__('Highlight this plan', 'wp-user-avatar') . '</strong>'
                                ); ?></li>
                            <li><?php printf(
                                /* translators: %s: button_text="Join now" */
                                    esc_html__('%s sets the text of the sign-up buttons. A plan with its own Button Text keeps it.', 'wp-user-avatar'),
                                    '<code>button_text="Join now"</code>'
                                ); ?></li>
                            <li><?php printf(
                                /* translators: %s: toggle="true" */
                                    esc_html__('%s adds a Monthly/Yearly toggle when the group has monthly and yearly plans. It shows the monthly or the yearly plans; plans billed otherwise, e.g. free or one-time, show under both.', 'wp-user-avatar'),
                                    '<code>toggle="true"</code>'
                                ); ?></li>
                        </ul>
                        <p><?php printf(
                            /* translators: %s: example shortcode */
                                esc_html__('Example: %s', 'wp-user-avatar'),
                                '<code>' . esc_html(sprintf('[profilepress-plans group="%d" layout="grid" columns="3" heading="yes"]', $group_data->get_id())) . '</code>'
                            ); ?></p>
                    </div>
                </div>
                <?php
            },
            'ppmembershipgroup',
            'sidebar'
        );
    }

});

do_action('add_meta_boxes', 'ppmembershipgroup', new WP_Post(new stdClass()));
?>
    <div id="poststuff">
        <div id="post-body" class="metabox-holder columns-2">

            <div id="postbox-container-1" class="postbox-container">
                <?php do_meta_boxes('ppmembershipgroup', 'sidebar', ''); ?>
            </div>
            <div id="postbox-container-2" class="postbox-container">
                <?php do_meta_boxes('ppmembershipgroup', 'advanced', ''); ?>
            </div>
        </div>
        <br class="clear">
    </div>

<?php add_action('admin_footer', function () { ?>
    <script type="text/javascript">
        (function ($) {

            $('.ppress-copy-btn').on('click', function () {
                var input = $($(this).data('copy'))[0];
                var msg = $(this).siblings('.ppress-copy-msg');

                input.select();
                input.setSelectionRange(0, 99999); // For mobile

                document.execCommand('copy');
                msg.text('<?php esc_html_e("Copied!", "wp-user-avatar");?>')
                    .css('color', 'green')
                    .show()
                    .fadeOut(3000);
            });

        })(jQuery);
    </script>
    <?php
});