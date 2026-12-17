import Checkout from './checkout';
import $ from 'jquery';

function Frontend() {

    var _this = this;

    this.init = function () {

        window.ppFormRecaptchaLoadCallback = this.recaptcha_processing;

        $('.pp-del-profile-avatar').on('click', this.delete_avatar);
        $('.pp-del-cover-image').on('click', this.delete_profile_image_cover);

        $(document).on('click', '.has-password-visibility-icon .pp-form-material-icons', this.toggle_password_visibility);

        // used by the WooCommerce module for toggling wc overridden checkout login form
        $(document.body).on('click', 'a.showlogin', function () {
            $(".pp_wc_login").slideToggle();
        });

        $(window).on('load resize ppress_updated_checkout', function () {
            _this.defaultUserProfileResponsive();
        });

        $(window).on('ppress_updated_checkout', function () {
            _this.recaptcha_processing();
        });

        $(document).on('click', '.ppress-confirm-delete', function (e) {
            e.preventDefault();
            if (confirm(pp_ajax_form.confirm_delete)) {
                window.location.href = $(this).attr('href');
            }
        });

        this.submit_reload_form_on_billing_country_field_change();

        this.myaccount_password_strength_meter();

        $(this.focus_form_notice);

        // the 2FA code step, after a correct password.
        $(document).on('click', 'form[data-pp-2fa-step] .ppress-2fa-step-back', function (e) {
            e.preventDefault();
            _this._remove_status_notice();
            _this.end_2fa_step($(this).closest('form'));
        });

        // a non-AJAX sign-in on this page asks for the code: show the step in place of its form.
        if (pp_ajax_form.twofa_step) {
            this.show_2fa_step(this.find_2fa_step_form(pp_ajax_form.twofa_step.target), pp_ajax_form.twofa_step);
        }

        // only enable if pp_disable_ajax_form filter is false.
        if (pp_ajax_form.disable_ajax_form === 'true') return;

        $(document).on('submit', 'form[data-pp-form-submit="login"]', this.ajax_login);
        $(document).on('submit', 'form[data-pp-form-submit="signup"]', this.ajax_registration);
        $(document).on('submit', 'form[data-pp-form-submit="passwordreset"]', this.ajax_password_reset);
        $(document).on('submit', 'form[data-pp-form-submit="editprofile"]', this.ajax_edit_profile);
    };

    this.recaptcha_processing = function () {

        $('.pp-g-recaptcha').each(function (index, el) {

            var $site_key = $(el).attr('data-sitekey'),
                $form = $(this).parents('.pp-form-container').find('form'),
                recaptchaApi = typeof grecaptcha.enterprise !== 'undefined' ? grecaptcha.enterprise : grecaptcha;

            if ($(el).attr('data-type') === 'v3') {

                $form.find('input.pp-submit-form').on('click', function (e) {
                    e.preventDefault();
                    _this._add_processing_label($form);
                    recaptchaApi.ready(function () {
                        recaptchaApi.execute($site_key, {action: 'form'}).then(function (token) {
                            $form.find('[name="g-recaptcha-response"]').remove();

                            $form.append($('<input>', {
                                type: 'hidden',
                                value: token,
                                name: 'g-recaptcha-response'
                            }));

                            $form.trigger('submit');
                        });
                    });
                });
            } else {

                try {

                    var widgetId1 = recaptchaApi.render(el, {
                        'sitekey': $site_key,
                        'theme': $(el).attr('data-theme'),
                        'size': $(el).attr('data-size')
                    });

                } catch (error) {
                }

                $form.on('pp_form_submitted', function () {
                    recaptchaApi.reset(widgetId1)
                });

                $(document).on('ppress_process_checkout_success_callback ppress_process_checkout_error_callback', function () {
                    recaptchaApi.reset(widgetId1)
                });
            }
        });
    };

    this.toggle_password_visibility = function (e) {
        e.preventDefault();
        var input = $(this).parents('.pp-form-field-input-textarea-wrap').find('.pp-form-field');

        if (input.attr('type') === 'password') {
            input.attr('type', 'text');
            $(this).text('visibility_off')
        } else {
            input.attr('type', 'password');
            $(this).text('visibility')
        }
    };

    this.submit_reload_form_on_billing_country_field_change = function () {
        $(document).on('change', '.pp-edit-profile-form-wrap select[name=ppress_billing_country]', function (e) {
            $(document).on('pp_form_edit_profile_success', function () {
                window.location.reload();
            });
            $(this).closest('form').find('input.pp-submit-form').trigger('click');
        });
    };

    this.ajax_edit_profile = function (e) {

        if (typeof window.FormData === 'undefined' || !window.FormData) return;

        e.preventDefault();

        var $editprofile_form = $('form[data-pp-form-submit="editprofile"]');

        var melange_id = _this.get_melange_id($editprofile_form);

        var formData = new FormData(this);
        formData.append("action", "pp_ajax_editprofile");
        formData.append("nonce", pp_ajax_form.nonce);
        formData.append("melange_id", melange_id);

        // remove any prior edit profile error.
        $('.profilepress-edit-profile-status').remove();
        $('.profilepress-edit-profile-success').remove();

        // remove any prior status message. Fixes removal of message with custom class.
        if ("" !== window.edit_profile_msg_class) {
            $('.' + window.edit_profile_msg_class).remove();
        }

        _this._add_processing_label($editprofile_form);

        $.post({
            url: pp_ajax_form.ajaxurl,
            data: formData,
            cache: false,
            contentType: false,
            enctype: 'multipart/form-data',
            processData: false,
            dataType: 'json',
            success: function (response) {
                $editprofile_form.trigger('pp_form_submitted');
                $editprofile_form.trigger('pp_form_edit_profile_success', [$editprofile_form]);
                if ("avatar_url" in response && response.avatar_url !== '') {
                    $("img[data-del='avatar'], img.pp-user-avatar").attr('src', response.avatar_url);
                    // remove the picture upload path text.
                    $('input[name=eup_avatar]', $editprofile_form).val('');
                }

                if ("cover_image_url" in response && response.cover_image_url !== '') {
                    $("img[data-del='cover-image'], img.pp-user-cover-image").attr('src', response.cover_image_url);
                    // remove the picture upload path text.
                    $('input[name=eup_cover_image]', $editprofile_form).val('');
                    $('.profilepress-myaccount-has-cover-image', $editprofile_form).show();
                    $('.profilepress-myaccount-cover-image-empty', $editprofile_form).hide();
                }

                if ('message' in response) {
                    // // re-enable the button first, so focus is back on it before the notice is announced.
                    _this._remove_processing_label($editprofile_form);

                    // save the response error message class for early removal in next request.
                    window.edit_profile_msg_class = $(response.message).attr('class');

                    _this._insert_notice($editprofile_form, response.message);

                    // Auto-scroll to the error message
                    if (response.message && response.message.includes('profilepress-edit-profile-status')) {
                        _this.scroll_to_notices($('.profilepress-edit-profile-status'));
                    }
                }

                if ('redirect' in response) {
                    $editprofile_form.trigger('pp_edit_profile_success_before_redirect');
                    window.location.assign(response.redirect)
                }

                _this._remove_processing_label($editprofile_form);
            }
        }, 'json');
    };

    this.ajax_password_reset = function (e) {
        e.preventDefault();

        var $passwordreset_form = $(this),
            melange_id = _this.get_melange_id($passwordreset_form),
            is_tab_widget = $passwordreset_form.find('input[name="is-pp-tab-widget"]').val() === 'true',
            ajaxData = {
                action: 'pp_ajax_passwordreset',
                // if this is melange, we need it ID thus "&melange_id".
                data: $(this).serialize() + '&melange_id=' + melange_id
            };

        _this._remove_status_notice();

        $passwordreset_form.parents('.pp-tab-widget-form').prev('.pp-tab-status').remove();

        _this._add_processing_label($passwordreset_form);

        $.post(pp_ajax_form.ajaxurl, ajaxData, function (response) {

            $passwordreset_form.trigger('pp_form_submitted');
            // remove the processing label and do nothing if 0 is returned which perhaps means the user is
            // already logged in.
            if (typeof response !== 'object') {
                return _this._remove_processing_label($passwordreset_form);
            }

            if ('message' in response) {
                $passwordreset_form.trigger('pp_password_reset_status');

                // // re-enable the button first, so focus is back on it before the notice is announced.
                _this._remove_processing_label($passwordreset_form);

                if (is_tab_widget) {
                    // tab widget has its own class for status notice/message which is pp-tab-status thus the replacement.
                    var notice = response.message.replace('profilepress-reset-status', 'pp-tab-status');
                    _this._insert_notice($passwordreset_form.parents('.pp-tab-widget-form'), notice);
                } else if ($passwordreset_form.parents('.lucidContainer').length > 0) {
                    _this._insert_notice($passwordreset_form.parents('.lucidContainer'), response.message);
                } else {
                    _this._insert_notice($passwordreset_form, response.message);
                }

                if ('status' in response && response.status === true) {
                    $passwordreset_form.hide();
                }

                $('input[name="user_login"]', $passwordreset_form).val('');
            }

            _this._remove_processing_label($passwordreset_form);

        }, 'json');
    };

    this.ajax_registration = function (e) {

        if (typeof window.FormData === 'undefined' || !window.FormData) return;

        e.preventDefault();

        var $signup_form = $(this),
            melange_id = _this.get_melange_id($signup_form),
            formData = new FormData(this),
            is_tab_widget = $signup_form.find('input[name="is-pp-tab-widget"]').val() === 'true';

        formData.append("action", "pp_ajax_signup");
        formData.append("melange_id", melange_id);

        _this._remove_status_notice();

        $signup_form.parents('.pp-tab-widget-form').prev('.pp-tab-status').remove();

        _this._add_processing_label($signup_form);

        $.post({
            url: pp_ajax_form.ajaxurl,
            data: formData,
            cache: false,
            contentType: false,
            enctype: 'multipart/form-data',
            processData: false,
            dataType: 'json',
            success: function (response) {
                $signup_form.trigger('pp_form_submitted');
                // remove the processing label and do nothing if 0 is returned which perhaps means the user is
                // already logged in.
                if (typeof response !== 'object') {
                    return _this._remove_processing_label($signup_form);
                }

                if ('message' in response) {
                    // backward compat. To be removed in future
                    $signup_form.trigger('pp_registration_error', [response]);

                    $signup_form.trigger('pp_registration_ajax_response', [response]);

                    // // re-enable the button first, so focus is back on it before the notice is announced.
                    _this._remove_processing_label($signup_form);

                    if (is_tab_widget) {
                        // tab widget has its own class for status notice/message which is pp-tab-status thus the replacement.
                        var notice = response.message.replace('profilepress-reg-status', 'pp-tab-status');
                        _this._insert_notice($signup_form.parents('.pp-tab-widget-form'), notice);
                    }
                    // if lucid tab widget
                    else if ($signup_form.parents('.lucidContainer').length > 0) {
                        _this._insert_notice($signup_form.parents('.lucidContainer'), response.message);
                    } else {
                        _this._insert_notice($signup_form, response.message);
                    }

                    // Auto-scroll to the error message
                    if (response.message && response.message.includes('profilepress-reg-status')) {
                        _this.scroll_to_notices();
                    }
                } else if ('redirect' in response) {
                    $signup_form.trigger('pp_registration_success', [response]);
                    window.location.assign(response.redirect)
                }
                _this._remove_processing_label($signup_form);
            }
        });
    };

    this.ajax_login = function (e) {
        e.preventDefault();

        var $login_form = $(this),
            ajaxData = {action: 'pp_ajax_login', data: $(this).serialize()},
            is_tab_widget = $login_form.find('input[name="is-pp-tab-widget"]').val() === 'true';

        _this._remove_status_notice();

        _this._add_processing_label($login_form);

        $.post(pp_ajax_form.ajaxurl, ajaxData, function (response) {
            $login_form.trigger('pp_form_submitted');
            // remove the processing label and do nothing if 0 is returned which perhaps means the user is
            // already logged in.
            // we are checking for null because response can be null hence we want the processing label removed.
            if (response === null || typeof response !== 'object') {
                return _this._remove_processing_label($login_form);
            }

            if ('success' in response && response.success === true && 'redirect' in response) {
                $login_form.trigger('pp_login_form_success');
                window.location.assign(response.redirect)
            } else {

                $login_form.trigger('pp_login_form_error');

                if (response.twofa_step) {
                    // the right password, and the member uses 2FA: ask for the code on the same page.
                    $login_form = _this.show_2fa_step($login_form, response.twofa_step);
                } else if ($login_form.is('[data-pp-2fa-step]')) {
                    // the step ended (timed out, locked out): back to the sign-in form, with the reason.
                    $login_form = _this.end_2fa_step($login_form);
                } else if ('code' in response && response.code == 'pp2fa_auth_code_invalid') {
                    $login_form.find('.pp-2fa').show();
                }

                // // re-enable the button first, so focus is back on it before the notice is announced.
                _this._remove_processing_label($login_form);

                if (is_tab_widget) {
                    // tab widget has its own class for status notice/message which is pp-tab-status thus the replacement.
                    var notice = response.message.replace('profilepress-login-status', 'pp-tab-status');
                    _this._insert_notice($login_form.parents('.pp-tab-widget-form'), notice);
                }
                // if lucid tab widget
                else if ($login_form.parents('.lucidContainer').length > 0) {
                    _this._insert_notice($login_form.parents('.lucidContainer'), response.message);
                } else {
                    _this._insert_notice($login_form, response.message);
                }
            }

            _this._remove_processing_label($login_form);

        }, 'json');
    };

    /**
     * The login form a non-AJAX sign-in asked for the 2FA code from.
     *
     * @param {{type: string, id: number}} target
     */
    this.find_2fa_step_form = function (target) {
        target = target || {};

        return $('form[data-pp-form-submit="login"]').filter(function () {
            var $form = $(this),
                melange_id = $form.find('input[name="pp_melange_id"]');

            if (target.type === 'tabbed') return $form.find('input[name="is-pp-tab-widget"]').val() === 'true';
            if (target.type === 'melange') return melange_id.length > 0 && melange_id.val() == target.id;

            return melange_id.length === 0 && $form.find('input[name="login_form_id"]').val() == target.id;
        }).first();
    };

    /**
     * Shows the 2FA code step in place of a login form. The step is a copy of the form, so it keeps the form's own
     * style: the username field becomes the code field, the password and remember-me fields go, and the button says
     * Verify. The form itself is kept aside, for "Back to sign in". Neither the username nor the password is sent with
     * the code; the request ID stands for the sign-in.
     *
     * @param {jQuery} $form the login form, or the step already showing (a wrong code)
     * @param {{request: string, texts: object}} step
     *
     * @return {jQuery} the step's form
     */
    this.show_2fa_step = function ($form, step) {
        if (!$form || !$form.length) return $form;

        var $step = $form, texts = step.texts || {};

        if (!$form.is('[data-pp-2fa-step]')) {
            var uid = 'ppress-2fa-' + Math.random().toString(36).slice(2, 10),
                $user = $form.find('input[name="login_username"], input[name="tabbed-login-name"]').first(),
                $pass = $form.find('input[type="password"]');

            // a form the step can't be made from: leave it as it is.
            if (!$user.length) return $form;

            $step = $form.clone();
            $step.attr('data-pp-2fa-step', 'true').removeAttr('id');

            var field_wrap = function ($input, $other) {
                var $wrap = $input.closest('.pp-form-field-wrap, li, p', $step[0]);
                return $wrap.length && !$wrap.is($step) && $wrap.find($other).length === 0 ? $wrap : $input;
            };

            var $s_user = $step.find('input[name="login_username"], input[name="tabbed-login-name"]').first(),
                $s_pass = $step.find('input[type="password"]'),
                $user_wrap = field_wrap($s_user, $s_pass),
                $code_wrap = $user_wrap.clone(),
                $code = $code_wrap.is('input') ? $code_wrap : $code_wrap.find('input[name="login_username"], input[name="tabbed-login-name"]').first();

            // the code field takes the username field's place and look.
            $code.attr({
                name: 'ppress_2fa_code',
                type: 'text',
                id: uid + '-code',
                placeholder: texts.label,
                title: texts.label,
                'aria-label': texts.label,
                'aria-describedby': uid + '-help',
                autocomplete: 'one-time-code',
                autocapitalize: 'characters',
                spellcheck: 'false',
                required: 'required'
            }).removeAttr('value inputmode pattern minlength maxlength').val('');
            $code_wrap.removeClass('login-username').addClass('ppress-2fa-step-field');
            $code_wrap.find('label').attr('for', uid + '-code').text(texts.label);
            $code_wrap.find('.pp-form-material-icons').text('lock');
            $user_wrap.replaceWith($code_wrap);

            // the password, remember me, the one-step 2FA field and CAPTCHAs aren't part of this step.
            $s_pass.each(function () {
                field_wrap($(this), $code).remove();
            });
            $step.find('input[name="login_remember"], input[name="tabbed-login-remember-me"]').each(function () {
                var $wrap = $(this).closest('.pp-form-field-wrap, li, p, label', $step[0]);
                ($wrap.length && !$wrap.is($step) && $wrap.find($code).length === 0 ? $wrap : $(this)).remove();
            });
            $step.find('.pp-2fa, input[name="ppress_2fa_code"]').not($code).not($code_wrap).remove();
            $step.find('.pp-g-recaptcha, .g-recaptcha, .cf-turnstile, .pp-turnstile, [name="g-recaptcha-response"], [name="cf-turnstile-response"]').remove();

            // heading and help.
            var $help = $('<div class="ppress-2fa-step-help"></div>').attr('id', uid + '-help').text(texts.help),
                $headline = $step.find('.ppbs-headline').first();

            if ($headline.length) {
                $headline.text(texts.heading).after($help);
            } else {
                $code_wrap.before($('<div class="ppress-2fa-step-heading-added"></div>').text(texts.heading), $help);
            }

            $step.find('input[type="submit"], button[type="submit"]').each(function () {
                var $btn = $(this);
                $btn.is('input') ? $btn.val(texts.button) : $btn.text(texts.button);
                $btn.attr({'data-pp-submit-label': texts.button, disabled: null}).css('opacity', '');
            });

            var $back = $('<a href="#" class="ppress-2fa-step-back"></a>').text('\u2190 ' + texts.back),
                $links = $step.find('.ppress-form-bottom-links');
            if ($links.length) {
                $links.first().empty().append($back);
                $links.not(':first').remove();
            } else {
                $step.append($('<div class="ppress-2fa-step-back-wrap"></div>').append($back));
            }

            $step.append($('<input type="hidden" name="ppress_2fa_request">'));

            $form.after($step);
            $step.data('pp-2fa-original', $form.detach());
        }

        $step.find('input[name="ppress_2fa_request"]').val(step.request);
        $step.find('input[name="ppress_2fa_code"]').val('').trigger('focus');

        return $step;
    };

    /**
     * Puts the login form back in place of the 2FA code step, with an empty password.
     *
     * @param {jQuery} $step
     *
     * @return {jQuery} the login form
     */
    this.end_2fa_step = function ($step) {
        var $form = $step.data('pp-2fa-original');

        if (!$form) return $step;

        $form.find('input[type="password"]').val('');
        $step.replaceWith($form);
        _this._remove_processing_label($form);
        $form.find('input[name="login_username"], input[name="tabbed-login-name"]').first().trigger('focus');

        return $form;
    };

    this.delete_avatar = function (e) {

        e.preventDefault();

        var button_text = $(this).text(),
            this_obj = $(this);

        e.preventDefault();
        if (confirm(pp_ajax_form.confirm_delete)) {

            if (this_obj.is('button')) {
                this_obj.text(pp_ajax_form.deleting_text);
            }

            $.post(pp_ajax_form.ajaxurl, {
                action: 'pp_del_avatar',
                nonce: pp_ajax_form.nonce
            }).done(function (data) {
                if ('error' in data && data.error === 'nonce_failed') {
                    this_obj.text(button_text);
                    alert(pp_ajax_form.deleting_error);
                } else if ('success' in data) {
                    $("img[data-del='avatar']").attr('src', data.default);
                    this_obj.remove();
                }
            });

        }
    };

    this.delete_profile_image_cover = function (e) {

        e.preventDefault();

        var button_text = $(this).text(), this_obj = $(this);

        e.preventDefault();

        if (confirm(pp_ajax_form.confirm_delete)) {

            if (this_obj.is('button')) {
                this_obj.text(pp_ajax_form.deleting_text);
            }

            $.post(pp_ajax_form.ajaxurl, {
                action: 'pp_del_cover_image',
                nonce: pp_ajax_form.nonce
            }).done(function (data) {
                if ('error' in data && data.error === 'nonce_failed') {
                    this_obj.text(button_text);
                    alert(pp_ajax_form.deleting_error);
                }

                if ('success' in data) {
                    if (data.default !== '') {
                        $("img[data-del='cover-image']").attr('src', data.default);
                        this_obj.parent().find('.profilepress-myaccount-has-cover-image').show();
                        this_obj.parent().find('.profilepress-myaccount-cover-image-empty').hide();
                    } else {
                        this_obj.parent().find('.profilepress-myaccount-has-cover-image').hide();
                        this_obj.parent().find('.profilepress-myaccount-cover-image-empty').show();
                    }

                    this_obj.remove();
                }
            });

        }
    };

    this.get_melange_id = function ($scope) {
        var melange_id = $('input.pp_melange_id', $scope).val();
        return melange_id === undefined ? '' : melange_id;
    };

    this._add_processing_label = function (obj) {
        var submit_btn = obj.find('input[data-pp-submit-label]');
        // disabling the focused button drops focus to the page. Remember it, to put focus back when it is re-enabled.
        submit_btn.not(':disabled').each(function () {
            $(this).data('pp-had-focus', this === document.activeElement);
        });
        submit_btn.attr({
            'value': submit_btn.data('pp-processing-label'),
            'disabled': 'disabled',
        }).css("opacity", ".4");
    };

    this._remove_processing_label = function (obj) {
        var submit_btn = obj.find('input[data-pp-submit-label]');
        submit_btn.attr('value', submit_btn.data('pp-submit-label'));
        submit_btn.attr({
            'value': submit_btn.data('pp-submit-label'),
            // set to null to remove. See https://api.jquery.com/attr/#attr-attributeName-value
            'disabled': null,
        }).css("opacity", "");

        var had_focus = submit_btn.filter(function () {
            return $(this).data('pp-had-focus') === true;
        }).first();
        submit_btn.removeData('pp-had-focus');
        if (had_focus.length && (!document.activeElement || document.activeElement === document.body)) {
            had_focus[0].focus();
        }
    };

    this._remove_status_notice = function () {
        $('.profilepress-login-status,.pp-tab-status,.profilepress-edit-profile-success,.profilepress-edit-profile-status,.pp-reset-success,.profilepress-reset-status,.profilepress-reg-status').remove();
    };

    /**
     * Insert the notice from an AJAX response before $target.
     *
     * The server gives errors role="alert" and success notices role="status". An element with role="alert" is
     * announced as soon as it is inserted, but screen readers only reliably announce a role="status" region
     * that is already in the page when its content changes. So a status notice goes in empty and gets its
     * content a moment later. Focus stays on the submit button: the notice is announced, and the visitor stays on
     * the form.
     */
    this._insert_notice = function ($target, notice) {
        var $notice = $($.parseHTML($.trim(notice), document, true));

        $notice.filter('[role="status"]').each(function () {
            var $status = $(this), $content = $status.contents().detach();
            setTimeout(function () {
                $status.append($content);
            }, 100);
        });

        $target.before($notice);
    };

    /**
     * After a full-page submit, the notice is in the page as it loads, so screen readers do not announce it.
     * Move focus to it, as with an error summary, so it is read out. Errors come before success notices.
     */
    this.focus_form_notice = function () {
        var $notices = $('[role="alert"],[role="status"]')
                .filter('.profilepress-login-status,.profilepress-reg-status,.profilepress-reset-status,.profilepress-edit-profile-status,.pp-tab-status,.profilepress-myaccount-alert,.pp-form-container > *')
                .filter(':visible'),
            $notice = $notices.filter('[role="alert"]').first();

        if (!$notice.length) $notice = $notices.first();

        if (!$notice.length) return;

        // focusable by script only, and without a focus ring: it is not a control, and should look as before.
        $notice.attr('tabindex', '-1').css('outline', 'none').one('blur', function () {
            $(this).removeAttr('tabindex').css('outline', '');
        });

        $notice[0].focus();
    };

    this.scroll_to_notices = function (scrollElement) {
        // Default to profilepress-reg-status if no specific element provided
        scrollElement = scrollElement || $('.profilepress-reg-status');
        if (scrollElement.length) {
            $('html, body').animate({
                scrollTop: (scrollElement.offset().top - 100)
            }, 1000);
        }
    };

    this.defaultUserProfileResponsive = function () {

        $('.ppress-default-profile, .pp-member-directory, .ppress-checkout__form').each(function () {

            var obj = $(this),
                element_width = obj.width();

            if (element_width <= 340) {

                obj.removeClass('ppressui340');
                obj.removeClass('ppressui500');
                obj.removeClass('ppressui800');
                obj.removeClass('ppressui768');
                obj.removeClass('ppressui960');

                obj.addClass('ppressui340');

            } else if (element_width <= 500) {

                obj.removeClass('ppressui340');
                obj.removeClass('ppressui500');
                obj.removeClass('ppressui768');
                obj.removeClass('ppressui800');
                obj.removeClass('ppressui960');

                obj.addClass('ppressui500');

            } else if (element_width <= 768) {

                obj.removeClass('ppressui340');
                obj.removeClass('ppressui500');
                obj.removeClass('ppressui768');
                obj.removeClass('ppressui800');
                obj.removeClass('ppressui960');

                obj.addClass('ppressui768');

            } else if (element_width <= 800) {

                obj.removeClass('ppressui340');
                obj.removeClass('ppressui500');
                obj.removeClass('ppressui768');
                obj.removeClass('ppressui800');
                obj.removeClass('ppressui960');

                obj.addClass('ppressui800');

            } else if (element_width <= 960) {

                obj.removeClass('ppressui340');
                obj.removeClass('ppressui500');
                obj.removeClass('ppressui768');
                obj.removeClass('ppressui800');
                obj.removeClass('ppressui960');

                obj.addClass('ppressui960');

            } else if (element_width > 960) {

                obj.removeClass('ppressui340');
                obj.removeClass('ppressui500');
                obj.removeClass('ppressui768');
                obj.removeClass('ppressui800');
                obj.removeClass('ppressui960');
            }

            obj.css('opacity', 1);
        });

        $('.ppress-default-profile-cover, .ppress-default-profile-cover-e').each(function () {

            var elem = $(this),
                calcHeight = Math.round(elem.width() / elem.data('ratio')) + 'px';

            elem.height(calcHeight);
            elem.find('.ppress-dpf-cover-add').height(calcHeight);
        });
    };

    this.myaccount_password_strength_meter = function () {
        function checkPasswordStrength($pass1,
                                       $pass2,
                                       $strengthResult,
                                       $submitButton,
                                       blacklistArray) {
            var pass1 = $pass1.val();
            var pass2 = $pass2.val();
            // Reset the form & meter
            $submitButton.attr('disabled', 'disabled');
            $strengthResult.removeClass('short bad good strong');
            // Extend our blacklist array with those from the inputs & site data
            blacklistArray = blacklistArray.concat(wp.passwordStrength.userInputDisallowedList());
            // Get the password strength
            var strength = wp.passwordStrength.meter(pass1, blacklistArray, pass2);
            // Add the strength meter results
            switch (strength) {
                case 2:
                    $strengthResult.addClass('bad').html(pwsL10n.bad);
                    break;
                case 3:
                    $strengthResult.addClass('good').html(pwsL10n.good);
                    break;
                case 4:
                    $strengthResult.addClass('strong').html(pwsL10n.strong);
                    break;
                case 5:
                    $strengthResult.addClass('short').html(pwsL10n.mismatch);
                    break;
                default:
                    $strengthResult.addClass('short').html(pwsL10n.short);
            }
            // The meter function returns a result even if pass2 is empty,
            // enable only the submit button if the password is strong and
            // both passwords are filled up
            if (myacPwsL10n.disable_enforcement === 'false' && 4 === strength && '' !== pass2.trim()) {
                $submitButton.removeAttr('disabled');
            }

            return strength;
        }

        $(function () {

            var password1 = $('input[name=password_new]');
            var password2 = $('input[name=password_confirm_new]');
            var submitButton = $('input[name=submit-form]');
            var strengthMeterId = $('#pp-pass-strength-result');

            // Binding to trigger checkPasswordStrength
            $('body').on('keyup', 'input[name=password_new], input[name=password_confirm_new]',
                function (event) {
                    checkPasswordStrength(
                        password1,         // First password field
                        password2, // Second password field
                        strengthMeterId,           // Strength meter
                        submitButton,           // Submit button
                        []        // Blacklisted words
                    );
                }
            );
        });
    };
}

(new Frontend()).init();

(new Checkout()).init();