<?php

namespace ProfilePress\Core\Membership\PaymentMethods\Stripe\WebhookHandlers;

use ProfilePress\Core\Membership\Models\Subscription\SubscriptionStatus;
use ProfilePress\Core\Membership\PaymentMethods\Stripe\PaymentHelpers;
use ProfilePress\Core\Membership\PaymentMethods\WebhookHandlerInterface;
use ProfilePress\Core\Membership\Repositories\SubscriptionRepository;
use ProfilePress\Core\Membership\Services\Calculator;
use ProfilePressVendor\Carbon\CarbonImmutable;

class CustomerSubscriptionUpdated implements WebhookHandlerInterface
{
    public function handle($event_data)
    {
        $subscription_profile_id = $event_data['id'];

        $subscription = SubscriptionRepository::init()->retrieveBy([
            'profile_id' => $subscription_profile_id
        ]);

        if (empty($subscription)) return;

        $subscription = $subscription[0];

        // cancelled in Stripe (dashboard or customer portal) to end at the period end. It stays cancelled here until then,
        // which keeps access until it expires, as after cancelling in My Account. Stripe sends more updates while it
        // waits; cancelling only once means those don't repeat the cancellation email, note and hooks.
        $scheduled_cancellation = true === $event_data['cancel_at_period_end'];

        if ($scheduled_cancellation && ! $subscription->is_cancelled()) {
            $subscription->add_note(
                sprintf(
                    esc_html__('Subscription is scheduled for cancellation on %s', 'wp-user-avatar'),
                    ppress_format_date($event_data['cancel_at'])
                )
            );

            $subscription->cancel();
        }

        // lets addons (e.g. Subscription Pausing) process the update. Return true to skip the status sync below.
        if (apply_filters('ppress_stripe_subscription_updated_pre_handle', false, $event_data, $subscription)) return;

        switch ($event_data['status']) {
            case 'active':
                if ( ! $subscription->is_active()) {
                    $subscription->activate_subscription($subscription_profile_id);
                } elseif ( ! $scheduled_cancellation) {
                    // e.g. the cancellation was undone in Stripe, or a trial converted to paid. The expiration date is set
                    // first so the status change saved by update_status() carries the date synced from Stripe.
                    $subscription->expiration_date = CarbonImmutable::createFromTimestampUTC($event_data['current_period_end'])->toDateTimeString();

                    if ($subscription->status !== SubscriptionStatus::ACTIVE) {
                        $subscription->update_status(SubscriptionStatus::ACTIVE);
                    }
                }
                // ensures expiration date is in sync with Stripe
                $subscription->expiration_date = CarbonImmutable::createFromTimestampUTC($event_data['current_period_end'])->toDateTimeString();
                break;
            case 'trialing':
                if ( ! $subscription->is_active()) {
                    $subscription->enable_subscription_trial($subscription_profile_id);
                } elseif ( ! $scheduled_cancellation) {
                    $subscription->expiration_date = CarbonImmutable::createFromTimestampUTC($event_data['trial_end'])->toDateTimeString();

                    if ($subscription->status !== SubscriptionStatus::TRIALLING) {
                        $subscription->update_status(SubscriptionStatus::TRIALLING);
                    }
                }
                // ensures expiration date is in sync with Stripe
                $subscription->expiration_date = CarbonImmutable::createFromTimestampUTC($event_data['trial_end'])->toDateTimeString();
                break;
            case 'unpaid':
                $subscription->expire();
                break;
            case 'canceled':
                if ($event_data['cancel_at_period_end'] !== true && apply_filters('ppress_stripe_subscription_set_cancelled_action_as_expired', false, $subscription)) {
                    $subscription->expire();
                } else {
                    $subscription->cancel();
                }
                break;
            case 'past_due':
                // At a renewal or the end of a trial, Stripe starts the new period and reports the subscription as
                // active before it charges the card, so the 'active' case above has already moved the expiration date
                // to the end of the new, unpaid period. When the charge fails, move it back to the start of that period
                // (the end of the last paid or trial period) so access ends after the usual grace period instead of
                // lasting a full unpaid period. If a retry succeeds, the 'active' update moves it forward again.
                if ( ! empty($event_data['current_period_start']) &&
                     apply_filters('ppress_stripe_past_due_end_access_at_period_start', true, $subscription, $event_data)
                ) {
                    $subscription->expiration_date = CarbonImmutable::createFromTimestampUTC($event_data['current_period_start'])->toDateTimeString();
                }

                $subscription->add_note(
                    esc_html__('Stripe payment failed (payment is past due)', 'wp-user-avatar')
                );
                $subscription->payment_failed();
                break;
        }

        do_action('ppress_stripe_subscription_status_change', $subscription->status, $event_data, $subscription);

        $old_amount = $subscription->recurring_amount;
        $new_amount = $event_data['plan']['amount'];

        if ( ! PaymentHelpers::is_zero_decimal_currency($event_data['plan']['currency'])) {
            $new_amount = Calculator::init($new_amount)->dividedBy('100')->val();
        }

        $old_amount = ppress_sanitize_amount($old_amount);
        $new_amount = ppress_sanitize_amount($new_amount);

        if ($new_amount !== $old_amount) {

            $subscription->recurring_amount = $new_amount;

            $subscription->add_note(sprintf(__('Recurring amount changed from %s to %s in Stripe.', 'wp-user-avatar'), $old_amount, $new_amount));
        }

        $subscription->save();
    }
}
