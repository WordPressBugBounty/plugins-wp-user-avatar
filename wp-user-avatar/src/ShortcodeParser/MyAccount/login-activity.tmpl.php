<?php

use ProfilePress\Core\Classes\LoginActivity;
use ProfilePress\Core\ShortcodeParser\MyAccount\MyAccountTag;

if ( ! defined('ABSPATH')) {
    exit;
}

if ( ! is_user_logged_in()) return;

$login_activity = LoginActivity::get_login_activity(get_current_user_id());

$date_time_format = get_option('date_format') . ' ' . get_option('time_format');

$other_sessions = LoginActivity::other_sessions_count();

echo '<div class="profilepress-myaccount-orders-subs">';

if (isset($_GET['sessions-ended']) && $_GET['sessions-ended'] == 'true') {
    MyAccountTag::alert_message(esc_html__('You have been signed out of all other devices.', 'wp-user-avatar'));
}

printf('<h2>%s</h2>', esc_html__('Login Activity', 'wp-user-avatar'));

if (empty($login_activity)) {
    printf('<p class="profilepress-myaccount-alert pp-alert-danger">%s</p>', esc_html__('No login activity recorded yet.', 'wp-user-avatar'));
} else {

    echo '<p>';
    esc_html_e('These are the most recent logins to your account.', 'wp-user-avatar');

    if (isset(MyAccountTag::myaccount_tabs()['change-password'])) {
        echo ' ';
        printf(
            esc_html__("If you don't recognise one, %schange your password%s.", 'wp-user-avatar'),
            '<a href="' . esc_url(MyAccountTag::get_endpoint_url('change-password')) . '">', '</a>'
        );
    }

    echo '</p>';
    ?>
    <div class="profilepress-myaccount-sub-order-details-table-wrap">
        <table class="ppress-details-table">
            <thead>
            <tr>
                <th><?php esc_html_e('Date', 'wp-user-avatar') ?></th>
                <th><?php esc_html_e('Device', 'wp-user-avatar') ?></th>
                <th><?php esc_html_e('IP Address', 'wp-user-avatar') ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($login_activity as $login) : ?>
                <tr>
                    <td><?php echo esc_html(wp_date($date_time_format, $login['time'])) ?></td>
                    <td>
                        <?php echo esc_html(ppress_user_agent_label($login['user_agent'])) ?>
                        <?php if ( ! empty($login['new_device'])) : ?>
                            <em>(<?php esc_html_e('new device', 'wp-user-avatar') ?>)</em>
                        <?php endif; ?>
                    </td>
                    <td><?php echo esc_html($login['ip']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}

if ($other_sessions > 0) : ?>
    <form method="post" class="ppress-logout-other-sessions">
        <p>
            <?php printf(
                esc_html(_n('You are also signed in on %d other device or browser.', 'You are also signed in on %d other devices or browsers.', $other_sessions, 'wp-user-avatar')),
                $other_sessions
            ); ?>
        </p>
        <?php wp_nonce_field('ppress_logout_other_sessions', 'ppress_logout_other_sessions_nonce'); ?>
        <div class="profilepress-myaccount-form-wrap">
            <div class="profilepress-myaccount-form-field">
                <input class="<?= esc_attr(\ProfilePress\Core\RegisterScripts::theme_button_class()) ?>" type="submit" name="ppress_logout_other_sessions" value="<?php esc_attr_e('Sign out of all other devices', 'wp-user-avatar') ?>">
            </div>
        </div>
    </form>
<?php endif;

echo '</div>';
