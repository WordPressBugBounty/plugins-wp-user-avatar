/* global jQuery, wp, tinymce, ppress_lms_builder */
(function ($, data) {
    'use strict';

    if (!data) return;

    var i18n = data.i18n;

    var state = {
        curriculum: data.curriculum || [],
        lessons: data.lessons || {},
        lesson: null,       // lesson currently open in the drawer
        quiz: null,         // working copy of the open lesson's quiz
        lessonDirty: false,
        courseDirty: false,
        saveTimer: null
    };

    var $root = $('#ppress-lms-builder');
    var $curriculum = $root.find('[data-plb-curriculum]');
    var $drawer = $('[data-plb-drawer]');
    var $backdrop = $('[data-plb-drawer-backdrop]');
    var $saveState = $root.find('[data-plb-save-state]');

    var EDITOR_ID = 'plb-lesson-content';

    /* ------------------------------------------------------------------ helpers */

    function esc(str) {
        return String(str === undefined || str === null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function sprintf(str) {
        var args = Array.prototype.slice.call(arguments, 1);
        return str.replace(/%s/g, function () {
            return args.length ? args.shift() : '';
        });
    }

    function uid(prefix) {
        return prefix + Math.random().toString(36).slice(2, 10);
    }

    function request(action, payload) {
        return $.ajax({
            url: data.ajaxurl,
            method: 'POST',
            dataType: 'json',
            data: $.extend({action: 'ppress_lms_' + action, nonce: data.nonce, course_id: data.course_id}, payload || {})
        }).then(function (res) {
            if (!res || !res.success) {
                return $.Deferred().reject(res && res.data && res.data.message ? res.data.message : i18n.error).promise();
            }
            return res.data;
        }, function (xhr) {
            var msg = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
            return $.Deferred().reject(msg || i18n.error).promise();
        });
    }

    var toastTimer;

    function toast(message, isError) {
        var $toast = $('.plb-toast');
        if (!$toast.length) {
            $toast = $('<div class="plb-toast" role="status" aria-live="polite"></div>').appendTo('body');
        }
        $toast.text(message).toggleClass('is-error', !!isError).addClass('is-visible');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            $toast.removeClass('is-visible');
        }, 3200);
    }

    function setSaveState(status) {
        var text = {saving: i18n.saving, saved: i18n.saved, error: i18n.save_failed}[status] || '';
        $saveState.text(text).attr('data-state', status);
    }

    function lessonIcon(type) {
        return {
            video: 'dashicons-video-alt3',
            quiz: 'dashicons-editor-help',
            text: 'dashicons-media-text'
        }[type] || (data.type_icons || {})[type] || 'dashicons-media-text';
    }

    /* ------------------------------------------------------------------ curriculum */

    function renderLesson(id) {
        var lesson = state.lessons[id];
        if (!lesson) return '';

        var badges = '';
        if (lesson.status !== 'publish') badges += '<span class="plb-badge plb-badge-draft">' + esc(i18n.draft) + '</span>';
        if (lesson.preview) badges += '<span class="plb-badge plb-badge-preview">' + esc(i18n.preview) + '</span>';
        if (lesson.drip_days > 0) {
            badges += '<span class="plb-badge plb-badge-drip">' + esc(sprintf(i18n.drip, lesson.drip_days)) + '</span>';
        }
        if (lesson.unavailable) badges += '<span class="plb-badge plb-badge-draft">' + esc(i18n.unavailable_badge) + '</span>';
        if (lesson.type === 'quiz') {
            badges += lesson.q_count > 0 ?
                '<span class="plb-badge">' + esc(sprintf(i18n.questions, lesson.q_count)) + '</span>' :
                '<span class="plb-badge plb-badge-draft">' + esc(i18n.no_questions_badge) + '</span>';
        }

        return '<li class="plb-lesson plb-lesson-' + esc(lesson.type) + '" data-id="' + esc(lesson.id) + '">' +
            '<span class="plb-handle dashicons dashicons-menu" aria-hidden="true"></span>' +
            '<span class="plb-lesson-icon dashicons ' + lessonIcon(lesson.type) + '" aria-hidden="true"></span>' +
            '<button type="button" class="plb-lesson-title" data-plb-edit-lesson>' + esc(lesson.title) + '</button>' +
            '<span class="plb-badges">' + badges + '</span>' +
            (lesson.duration > 0 ? '<span class="plb-lesson-duration">' + esc(sprintf(i18n.min, lesson.duration)) + '</span>' : '') +
            '<span class="plb-lesson-actions">' +
            '<button type="button" class="plb-icon-btn" data-plb-edit-lesson title="' + esc(i18n.edit) + '"><span class="dashicons dashicons-edit"></span></button>' +
            '<button type="button" class="plb-icon-btn" data-plb-duplicate-lesson title="' + esc(i18n.duplicate) + '"><span class="dashicons dashicons-admin-page"></span></button>' +
            '<a class="plb-icon-btn" href="' + esc(lesson.url) + '" target="_blank" title="' + esc(i18n.view) + '"><span class="dashicons dashicons-visibility"></span></a>' +
            '<button type="button" class="plb-icon-btn plb-danger" data-plb-delete-lesson title="' + esc(i18n.delete) + '"><span class="dashicons dashicons-trash"></span></button>' +
            '</span>' +
            '</li>';
    }

    function renderSection(section, index) {
        var lessons = (section.lessons || []).map(renderLesson).join('');

        return '<div class="plb-section" data-id="' + esc(section.id) + '">' +
            '<div class="plb-section-header">' +
            '<span class="plb-handle plb-section-handle dashicons dashicons-move" aria-hidden="true"></span>' +
            '<span class="plb-section-index">' + (index + 1) + '</span>' +
            '<input type="text" class="plb-section-title" value="' + esc(section.title) + '" placeholder="' + esc(i18n.section_title) + '" aria-label="' + esc(i18n.section_title) + '">' +
            '<span class="plb-section-count">' + esc(sprintf((section.lessons || []).length === 1 ? i18n.lesson_count : i18n.lessons_count, (section.lessons || []).length)) + '</span>' +
            '<button type="button" class="plb-icon-btn plb-danger" data-plb-delete-section title="' + esc(i18n.delete) + '"><span class="dashicons dashicons-trash"></span></button>' +
            '<button type="button" class="plb-icon-btn" data-plb-toggle-section aria-expanded="true"><span class="dashicons dashicons-arrow-up-alt2"></span></button>' +
            '</div>' +
            '<ul class="plb-lessons" data-section-id="' + esc(section.id) + '">' + lessons +
            '<li class="plb-lessons-empty">' + esc(i18n.no_lessons) + '</li>' +
            '</ul>' +
            '<div class="plb-section-footer">' +
            '<div class="plb-quick-add" hidden>' +
            '<span class="plb-quick-add-icon dashicons"></span>' +
            '<input type="text" class="plb-quick-add-input">' +
            '<input type="hidden" class="plb-quick-add-type" value="text">' +
            '<button type="button" class="button button-primary" data-plb-quick-submit>' + esc(i18n.add) + '</button>' +
            '<button type="button" class="button-link" data-plb-quick-cancel>' + esc(i18n.cancel) + '</button>' +
            '</div>' +
            '<div class="plb-quick-buttons">' +
            '<button type="button" class="plb-add-btn" data-plb-quick="text"><span class="dashicons dashicons-plus-alt2"></span> ' + esc(i18n.add_lesson) + '</button>' +
            '<button type="button" class="plb-add-btn" data-plb-quick="quiz"><span class="dashicons dashicons-plus-alt2"></span> ' + esc(i18n.add_quiz) + '</button>' +
            '</div>' +
            '</div>' +
            '</div>';
    }

    function renderCurriculum() {
        var html;

        if (!state.curriculum.length) {
            html = '<div class="plb-empty">' +
                '<span class="dashicons dashicons-welcome-learn-more"></span>' +
                '<h2>' + esc(i18n.empty_title) + '</h2>' +
                '<p>' + esc(i18n.empty_text) + '</p>' +
                '<button type="button" class="button button-primary button-hero" data-plb-add-section>' + esc(i18n.add_section) + '</button>' +
                '<p><button type="button" class="button-link" data-plb-bulk-toggle>' + esc(i18n.bulk_add) + '</button></p>' +
                '</div>';
        } else {
            html = '<div class="plb-sections">' + state.curriculum.map(renderSection).join('') + '</div>' +
                '<div class="plb-add-row">' +
                '<button type="button" class="plb-add-section" data-plb-add-section><span class="dashicons dashicons-plus-alt2"></span> ' + esc(i18n.add_section) + '</button>' +
                '<button type="button" class="plb-add-section" data-plb-bulk-toggle><span class="dashicons dashicons-editor-ul"></span> ' + esc(i18n.bulk_add) + '</button>' +
                '</div>';
        }

        html += '<div class="plb-card plb-bulk-add" data-plb-bulk hidden>' +
            '<label for="plb-bulk-lines"><strong>' + esc(i18n.bulk_add) + '</strong></label>' +
            '<p class="description">' + esc(i18n.bulk_help) + '</p>' +
            '<textarea id="plb-bulk-lines" rows="8" placeholder="' + esc(i18n.bulk_placeholder) + '"></textarea>' +
            '<p><button type="button" class="button button-primary" data-plb-bulk-submit>' + esc(i18n.bulk_submit) + '</button> ' +
            '<button type="button" class="button-link" data-plb-bulk-toggle>' + esc(i18n.cancel) + '</button></p>' +
            '</div>';

        $curriculum.html(html);
        initSortables();
        renderStats();
    }

    function renderStats() {
        var lessons = 0, quizzes = 0, minutes = 0, previews = 0;

        state.curriculum.forEach(function (section) {
            (section.lessons || []).forEach(function (id) {
                var lesson = state.lessons[id];
                if (!lesson) return;
                if (lesson.type === 'quiz') quizzes++; else lessons++;
                if (lesson.preview) previews++;
                minutes += parseInt(lesson.duration, 10) || 0;
            });
        });

        var hours = Math.floor(minutes / 60), mins = minutes % 60;
        var duration = hours ? hours + 'h ' + (mins ? mins + 'm' : '') : mins + 'm';

        var rows = [
            ['dashicons-category', state.curriculum.length, 'sections'],
            ['dashicons-media-text', lessons, 'lessons'],
            ['dashicons-editor-help', quizzes, 'quizzes'],
            ['dashicons-clock', duration, 'duration'],
            ['dashicons-visibility', previews, 'previews']
        ];

        var labels = $root.find('[data-plb-stats]').data('labels') || {
            sections: 'Sections', lessons: 'Lessons', quizzes: 'Quizzes', duration: 'Total duration', previews: 'Free previews'
        };

        $root.find('[data-plb-stats]').html(rows.map(function (row) {
            return '<li><span class="dashicons ' + row[0] + '"></span><span>' + esc(labels[row[2]]) + '</span><strong>' + esc(row[1]) + '</strong></li>';
        }).join(''));
    }

    function initSortables() {
        $curriculum.find('.plb-sections').sortable({
            items: '> .plb-section',
            handle: '.plb-section-handle',
            axis: 'y',
            tolerance: 'pointer',
            placeholder: 'plb-section-placeholder',
            forcePlaceholderSize: true,
            update: function () {
                syncCurriculumFromDom();
                renderCurriculum();
                queueCurriculumSave();
            }
        });

        $curriculum.find('.plb-lessons').sortable({
            items: '> .plb-lesson',
            handle: '.plb-handle',
            connectWith: '.plb-lessons',
            tolerance: 'pointer',
            placeholder: 'plb-lesson-placeholder',
            forcePlaceholderSize: true,
            stop: function () {
                syncCurriculumFromDom();
                renderCurriculum();
                queueCurriculumSave();
            }
        });
    }

    function syncCurriculumFromDom() {
        state.curriculum = $curriculum.find('.plb-section').map(function () {
            var $section = $(this);
            // keep settings that aren't represented in the DOM.
            return $.extend({}, findSection($section.data('id')) || {}, {
                id: $section.data('id'),
                title: $section.find('.plb-section-title').val(),
                lessons: $section.find('.plb-lesson').map(function () {
                    return parseInt($(this).data('id'), 10);
                }).get()
            });
        }).get();
    }

    function queueCurriculumSave() {
        setSaveState('saving');
        clearTimeout(state.saveTimer);
        state.saveTimer = setTimeout(saveCurriculum, 600);
    }

    function saveCurriculum() {
        clearTimeout(state.saveTimer);
        state.saveTimer = null;

        return request('save_curriculum', {curriculum: JSON.stringify(state.curriculum)}).then(function () {
            setSaveState('saved');
        }, function (message) {
            setSaveState('error');
            toast(message, true);
        });
    }

    function findSection(id) {
        for (var i = 0; i < state.curriculum.length; i++) {
            if (state.curriculum[i].id === id) return state.curriculum[i];
        }
        return null;
    }

    function removeLessonFromState(lessonId) {
        state.curriculum.forEach(function (section) {
            section.lessons = (section.lessons || []).filter(function (id) {
                return parseInt(id, 10) !== parseInt(lessonId, 10);
            });
        });
        delete state.lessons[lessonId];
    }

    $curriculum.on('click', '[data-plb-add-section]', function () {
        var section = {id: uid('sec_'), title: i18n.new_section, lessons: []};
        state.curriculum.push(section);
        renderCurriculum();
        queueCurriculumSave();
        $curriculum.find('.plb-section[data-id="' + section.id + '"] .plb-section-title').trigger('focus').trigger('select');
    });

    $curriculum.on('input', '.plb-section-title', function () {
        var section = findSection($(this).closest('.plb-section').data('id'));
        if (section) {
            section.title = $(this).val();
            queueCurriculumSave();
        }
    });

    $curriculum.on('keydown', '.plb-section-title', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            $(this).trigger('blur');
        }
    });

    $curriculum.on('click', '[data-plb-delete-section]', function () {
        if (!window.confirm(i18n.confirm_del_section)) return;

        var id = $(this).closest('.plb-section').data('id');
        var index = -1;

        state.curriculum.forEach(function (section, i) {
            if (section.id === id) index = i;
        });

        if (index < 0) return;

        var orphans = state.curriculum[index].lessons || [];
        state.curriculum.splice(index, 1);

        if (orphans.length) {
            if (!state.curriculum.length) {
                state.curriculum.push({id: uid('sec_'), title: i18n.untitled_section, lessons: []});
            }
            var target = state.curriculum[Math.max(0, index - 1)];
            target.lessons = target.lessons.concat(orphans);
        }

        renderCurriculum();
        queueCurriculumSave();
    });

    $curriculum.on('click', '[data-plb-bulk-toggle]', function () {
        var $panel = $curriculum.find('[data-plb-bulk]');
        $panel.prop('hidden', !$panel.prop('hidden'));
        if (!$panel.prop('hidden')) $panel.find('textarea').trigger('focus');
    });

    $curriculum.on('click', '[data-plb-bulk-submit]', function () {
        var $panel = $curriculum.find('[data-plb-bulk]');
        var lines = $panel.find('textarea').val();
        if (!$.trim(lines)) return;

        var $btn = $(this).prop('disabled', true);

        // save pending curriculum changes first so the server adds to the latest version.
        var ready = state.saveTimer ? saveCurriculum() : $.Deferred().resolve().promise();

        ready.then(function () {
            return request('bulk_add_lessons', {lines: lines});
        }).then(function (res) {
            $.extend(state.lessons, res.lessons);
            state.curriculum = res.curriculum;
            renderCurriculum();
            toast(res.message);
        }, function (message) {
            $btn.prop('disabled', false);
            toast(message, true);
        });
    });

    $curriculum.on('click', '[data-plb-toggle-section]', function () {
        var $section = $(this).closest('.plb-section');
        var collapsed = $section.toggleClass('is-collapsed').hasClass('is-collapsed');
        $(this).attr('aria-expanded', collapsed ? 'false' : 'true')
            .find('.dashicons').toggleClass('dashicons-arrow-up-alt2', !collapsed).toggleClass('dashicons-arrow-down-alt2', collapsed);
    });

    // quick add: type a title, press enter, keep typing the next one.
    $curriculum.on('click', '[data-plb-quick]', function () {
        var type = $(this).data('plb-quick');
        var $footer = $(this).closest('.plb-section-footer');
        var $form = $footer.find('.plb-quick-add');

        $footer.find('.plb-quick-buttons').attr('hidden', true);
        $form.removeAttr('hidden');
        $form.find('.plb-quick-add-type').val(type);
        $form.find('.plb-quick-add-icon').attr('class', 'plb-quick-add-icon dashicons ' + lessonIcon(type));
        $form.find('.plb-quick-add-input').attr('placeholder', type === 'quiz' ? i18n.quiz_title_ph : i18n.lesson_title_ph).val('').trigger('focus');
    });

    $curriculum.on('click', '[data-plb-quick-cancel]', function () {
        closeQuickAdd($(this).closest('.plb-section-footer'));
    });

    $curriculum.on('keydown', '.plb-quick-add-input', function (e) {
        if (e.key === 'Escape') closeQuickAdd($(this).closest('.plb-section-footer'));
        if (e.key === 'Enter') {
            e.preventDefault();
            quickAdd($(this).closest('.plb-quick-add'));
        }
    });

    $curriculum.on('click', '[data-plb-quick-submit]', function () {
        quickAdd($(this).closest('.plb-quick-add'));
    });

    function closeQuickAdd($footer) {
        $footer.find('.plb-quick-add').attr('hidden', true);
        $footer.find('.plb-quick-buttons').removeAttr('hidden');
    }

    function quickAdd($form) {
        var $input = $form.find('.plb-quick-add-input');
        var title = $.trim($input.val());
        var type = $form.find('.plb-quick-add-type').val();
        var sectionId = $form.closest('.plb-section').data('id');

        if ($form.data('busy')) return;
        $form.data('busy', true).addClass('is-busy');

        // flush pending curriculum changes first so the server adds the lesson to the up-to-date curriculum.
        var ready = state.saveTimer ? saveCurriculum() : $.Deferred().resolve().promise();

        ready.then(function () {
            return request('add_lesson', {title: title, type: type, section_id: sectionId});
        }).then(function (res) {
            state.lessons[res.lesson.id] = res.lesson;
            state.curriculum = res.curriculum;
            renderCurriculum();
            setSaveState('saved');

            var $newForm = $curriculum.find('.plb-section[data-id="' + sectionId + '"] .plb-section-footer');
            $newForm.find('[data-plb-quick="' + type + '"]').trigger('click');

            $curriculum.find('.plb-lesson[data-id="' + res.lesson.id + '"]').addClass('is-new');
        }, function (message) {
            toast(message, true);
        }).always(function () {
            $form.data('busy', false).removeClass('is-busy');
        });
    }

    $curriculum.on('click', '[data-plb-edit-lesson]', function () {
        openLesson($(this).closest('.plb-lesson').data('id'));
    });

    $curriculum.on('click', '[data-plb-duplicate-lesson]', function () {
        var id = $(this).closest('.plb-lesson').data('id');
        var ready = state.saveTimer ? saveCurriculum() : $.Deferred().resolve().promise();

        ready.then(function () {
            return request('duplicate_lesson', {lesson_id: id});
        }).then(function (res) {
            state.lessons[res.lesson.id] = res.lesson;
            state.curriculum = res.curriculum;
            renderCurriculum();
            $curriculum.find('.plb-lesson[data-id="' + res.lesson.id + '"]').addClass('is-new');
        }, function (message) {
            toast(message, true);
        });
    });

    $curriculum.on('click', '[data-plb-delete-lesson]', function () {
        deleteLesson($(this).closest('.plb-lesson').data('id'));
    });

    function deleteLesson(id) {
        if (!window.confirm(i18n.confirm_del_lesson)) return $.Deferred().reject().promise();

        var ready = state.saveTimer ? saveCurriculum() : $.Deferred().resolve().promise();

        return ready.then(function () {
            return request('delete_lesson', {lesson_id: id});
        }).then(function (res) {
            removeLessonFromState(id);
            state.curriculum = res.curriculum;
            renderCurriculum();
        }, function (message) {
            if (message) toast(message, true);
            return $.Deferred().reject().promise();
        });
    }

    /* ------------------------------------------------------------------ lesson drawer */

    function destroyEditor() {
        if (window.wp && wp.editor && wp.editor.remove && document.getElementById(EDITOR_ID)) {
            wp.editor.remove(EDITOR_ID);
        }
    }

    function initEditor(content) {
        destroyEditor();
        $('#' + EDITOR_ID).val(content || '');

        if (!(window.wp && wp.editor && wp.editor.initialize)) return;

        wp.editor.initialize(EDITOR_ID, {
            tinymce: {
                wpautop: true,
                height: 320,
                plugins: 'charmap colorpicker hr lists paste tabfocus textcolor fullscreen wordpress wpautoresize wpeditimage wpemoji wpgallery wplink wptextpattern',
                toolbar1: 'formatselect bold italic underline bullist numlist blockquote alignleft aligncenter alignright link unlink hr forecolor wp_add_media fullscreen',
                setup: function (editor) {
                    editor.on('input change keyup NodeChange', function (e) {
                        if (e.type !== 'NodeChange' || editor.isDirty()) state.lessonDirty = true;
                    });
                }
            },
            quicktags: true,
            mediaButtons: true
        });
    }

    function getEditorContent() {
        if (window.wp && wp.editor && wp.editor.getContent) {
            return wp.editor.getContent(EDITOR_ID);
        }
        return $('#' + EDITOR_ID).val();
    }

    function setLessonType(type) {
        $drawer.find('[data-plb-lesson-types] button').each(function () {
            $(this).toggleClass('is-active', $(this).data('type') === type).attr('aria-pressed', $(this).data('type') === type ? 'true' : 'false');
        });

        $drawer.find('[data-plb-show-for]').each(function () {
            $(this).prop('hidden', $(this).data('plb-show-for') !== type);
        });

        $drawer.find('[data-plb-content-label]').text(type === 'quiz' ? i18n.quiz_intro_label : i18n.content_label);
        $drawer.attr('data-type', type);

        if (state.lesson) state.lesson.type = type;

        if (type === 'quiz' && !state.quiz) {
            state.quiz = {pass_mark: 70, show_answers: 'yes', allow_retake: 'yes', questions: []};
        }

        if (type === 'quiz') renderQuiz();

        // lets modules that add lesson types adjust the drawer.
        $(document).trigger('ppress_lms_builder_lesson_type', [type, $drawer]);
    }

    function openLesson(id) {
        var lesson = state.lessons[id];
        if (!lesson) return;

        $drawer.addClass('is-loading');
        showDrawer();

        request('get_lesson', {lesson_id: id}).then(function (res) {
            fillDrawer(res.lesson);
        }, function (message) {
            toast(message, true);
            hideDrawer(true);
        }).always(function () {
            $drawer.removeClass('is-loading');
        });
    }

    function fillDrawer(lesson) {
        state.lesson = lesson;
        state.quiz = lesson.quiz ? JSON.parse(JSON.stringify(lesson.quiz)) : null;

        $drawer.find('[data-plb-lesson-field="title"]').val(lesson.title);
        $drawer.find('[data-plb-lesson-field="video"]').val(lesson.video);
        $drawer.find('[data-plb-lesson-field="status"]').val(lesson.status === 'publish' ? 'publish' : 'draft');
        $drawer.find('[data-plb-lesson-field="duration"]').val(lesson.duration || '');
        $drawer.find('[data-plb-lesson-field="drip_days"]').val(lesson.drip_days || '');
        $drawer.find('[data-plb-lesson-field="preview"]').prop('checked', !!lesson.preview);
        $drawer.find('[data-plb-lesson-editor-link]').attr('href', lesson.edit_url || '#');

        if (state.quiz) {
            $drawer.find('[data-plb-quiz-setting]').each(function () {
                var value = state.quiz[$(this).data('plb-quiz-setting')];
                if ($(this).is(':checkbox')) {
                    $(this).prop('checked', value === 'yes');
                } else {
                    // 0 means "all/none/unlimited" for the numeric settings, shown as an empty field.
                    $(this).val(value && String(value) !== '0' ? value : ($(this).data('plb-quiz-setting') === 'pass_mark' ? 0 : ''));
                }
            });
        }

        // settings contributed by LMS modules.
        var extra = lesson.extra || {};
        $drawer.find('[data-plb-extra]').each(function () {
            var key = $(this).data('plb-extra');
            var value = extra[key];
            if ($(this).is(':checkbox')) {
                $(this).prop('checked', value === 'yes' || value === true);
            } else {
                $(this).val(value === undefined || value === null ? '' : value);
            }
        });

        renderAttachments(lesson.attachments || []);
        setLessonType(lesson.type);
        initEditor(lesson.content);

        state.lessonDirty = false;

        if (!lesson.title || /^Untitled/.test(lesson.title)) {
            $drawer.find('[data-plb-lesson-field="title"]').trigger('focus').trigger('select');
        }
    }

    function showDrawer() {
        $backdrop.removeAttr('hidden');
        $drawer.attr('aria-hidden', 'false').addClass('is-open');
        $('body').addClass('plb-drawer-open');
    }

    function hideDrawer(force) {
        if (!force && state.lessonDirty && !window.confirm(i18n.confirm_close)) return;

        destroyEditor();
        $drawer.attr('aria-hidden', 'true').removeClass('is-open');
        $backdrop.attr('hidden', true);
        $('body').removeClass('plb-drawer-open');

        state.lesson = null;
        state.quiz = null;
        state.lessonDirty = false;
    }

    $drawer.on('click', '[data-plb-drawer-close]', function () {
        hideDrawer();
    });

    $backdrop.on('click', function () {
        hideDrawer();
    });

    $(document).on('keydown', function (e) {
        if (e.key === 'Escape' && $drawer.hasClass('is-open') && !$('.media-modal:visible').length) {
            hideDrawer();
        }
    });

    $drawer.on('input change', 'input, select, textarea', function () {
        state.lessonDirty = true;
    });

    $drawer.on('click', '[data-plb-lesson-types] button', function () {
        setLessonType($(this).data('type'));
        state.lessonDirty = true;
    });

    $drawer.on('click', '[data-plb-video-upload]', function (e) {
        e.preventDefault();
        var frame = wp.media({title: i18n.choose_file, library: {type: 'video'}, button: {text: i18n.use_file}, multiple: false});
        frame.on('select', function () {
            var file = frame.state().get('selection').first().toJSON();
            $drawer.find('[data-plb-lesson-field="video"]').val(file.url).trigger('change');
            if (file.fileLength && !$drawer.find('[data-plb-lesson-field="duration"]').val()) {
                var parts = String(file.fileLength).split(':').map(Number);
                var minutes = parts.length === 3 ? parts[0] * 60 + parts[1] : parts[0];
                $drawer.find('[data-plb-lesson-field="duration"]').val(Math.max(1, Math.round(minutes)));
            }
        });
        frame.open();
    });

    /* attachments */

    function renderAttachments(list) {
        $drawer.find('[data-plb-attachments]').html(list.map(function (item) {
            return '<li data-id="' + esc(item.id || 0) + '" data-url="' + esc(item.url) + '">' +
                '<span class="dashicons dashicons-media-default"></span>' +
                '<input type="text" value="' + esc(item.title) + '" placeholder="' + esc(i18n.untitled_file) + '">' +
                '<button type="button" class="plb-icon-btn plb-danger" data-plb-remove-attachment title="' + esc(i18n.remove) + '"><span class="dashicons dashicons-no-alt"></span></button>' +
                '</li>';
        }).join(''));
    }

    function collectAttachments() {
        return $drawer.find('[data-plb-attachments] li').map(function () {
            return {id: $(this).data('id'), url: $(this).data('url'), title: $(this).find('input').val()};
        }).get();
    }

    $drawer.on('click', '[data-plb-add-attachment]', function (e) {
        e.preventDefault();
        var frame = wp.media({title: i18n.choose_file, button: {text: i18n.use_file}, multiple: true});
        // files uploaded here go to the protected ppress_uploads folder, like digital product files.
        frame.on('ready', function () {
            frame.uploader.options.uploader.params = {type: data.upload_type};
        });
        frame.on('select', function () {
            var list = collectAttachments();
            frame.state().get('selection').each(function (attachment) {
                var file = attachment.toJSON();
                list.push({id: file.id, url: file.url, title: file.title || file.filename});
            });
            renderAttachments(list);
            state.lessonDirty = true;
        });
        frame.open();
    });

    $drawer.on('click', '[data-plb-remove-attachment]', function () {
        $(this).closest('li').remove();
        state.lessonDirty = true;
    });

    /* quiz builder */

    function blankQuestion() {
        return {id: uid('q_'), type: 'single', question: '', explanation: '', points: 1, options: [{text: '', correct: true}, {text: '', correct: false}]};
    }

    // makes sure a question has the answer structure its type needs.
    function prepareQuestion(q) {
        if (q.type === 'fill_blank' && !(q.answers && q.answers.length)) q.answers = [''];
        if (q.type === 'matching' && !(q.pairs && q.pairs.length)) q.pairs = [{left: '', right: ''}, {left: '', right: ''}];
        if (q.type === 'ordering' && !(q.items && q.items.length)) q.items = ['', '', ''];
        if (['single', 'multiple', 'truefalse'].indexOf(q.type) > -1 && !(q.options && q.options.length)) {
            q.options = q.type === 'truefalse' ? [{text: i18n['true'], correct: true}, {text: i18n['false'], correct: false}] : [{text: '', correct: true}, {text: '', correct: false}];
        }
        return q;
    }

    function listRow(list, i, value, placeholder) {
        return '<div class="plb-option plb-list-row" data-list="' + list + '" data-i="' + i + '">' +
            (list === 'items' ? '<span class="plb-list-number">' + (i + 1) + '</span>' : '<span class="dashicons dashicons-yes plb-list-icon"></span>') +
            '<input type="text" class="plb-option-text" data-plb-list-text value="' + esc(value) + '" placeholder="' + esc(placeholder) + '">' +
            '<button type="button" class="plb-icon-btn plb-danger" data-plb-list-remove title="' + esc(i18n.remove) + '"><span class="dashicons dashicons-no-alt"></span></button>' +
            '</div>';
    }

    function addButton(attr, label) {
        return '<button type="button" class="button-link plb-add-option" ' + attr + '><span class="dashicons dashicons-plus-alt2"></span> ' + esc(label) + '</button>';
    }

    function renderQuiz() {
        if (!state.quiz) return;

        var questions = state.quiz.questions || [];
        var $wrap = $drawer.find('[data-plb-questions]');

        if (!questions.length) {
            $wrap.html('<p class="plb-questions-empty">' + esc(i18n.no_questions) + '</p>');
            return;
        }

        $wrap.html(questions.map(function (q, qi) {
            var typeOptions = Object.keys(data.question_types).map(function (key) {
                return '<option value="' + esc(key) + '"' + (q.type === key ? ' selected' : '') + '>' + esc(data.question_types[key]) + '</option>';
            }).join('');
            var unknown = !data.question_types.hasOwnProperty(q.type);

            // a type whose add-on is turned off: kept as it is until the add-on is back.
            if (unknown) typeOptions = '<option value="' + esc(q.type) + '" selected>' + esc(sprintf(i18n.unknown_type, q.type)) + '</option>' + typeOptions;

            var options;

            prepareQuestion(q);

            // question types added by modules: {render: function (question, helpers) {return html}}. Inputs carrying
            // data-plb-q-field="key" are saved to the question by the handler below.
            var custom = (window.ppressLMSBuilderQuestionTypes || {})[q.type];

            if (unknown) {
                options = '<p class="description plb-type-help">' + esc(i18n.unknown_question) + '</p>';
            } else if (custom) {
                options = custom.render(q, {esc: esc, index: qi});
            } else if (q.type === 'fill_blank') {
                options = '<p class="description plb-type-help">' + esc(i18n.fill_help) + '</p>' +
                    q.answers.map(function (answer, i) {
                        return listRow('answers', i, answer, i18n.accepted_ph);
                    }).join('') + addButton('data-plb-list-add="answers"', i18n.add_accepted);
            } else if (q.type === 'ordering') {
                options = '<p class="description plb-type-help">' + esc(i18n.order_help) + '</p>' +
                    q.items.map(function (item, i) {
                        return listRow('items', i, item, i18n.item_ph);
                    }).join('') + addButton('data-plb-list-add="items"', i18n.add_item);
            } else if (q.type === 'matching') {
                options = '<p class="description plb-type-help">' + esc(i18n.match_help) + '</p>' +
                    q.pairs.map(function (pair, i) {
                        return '<div class="plb-option plb-pair-row" data-i="' + i + '">' +
                            '<input type="text" class="plb-option-text" data-plb-pair="left" value="' + esc(pair.left) + '" placeholder="' + esc(i18n.pair_left_ph) + '">' +
                            '<span class="dashicons dashicons-arrow-right-alt plb-pair-arrow"></span>' +
                            '<input type="text" class="plb-option-text" data-plb-pair="right" value="' + esc(pair.right) + '" placeholder="' + esc(i18n.pair_right_ph) + '">' +
                            '<button type="button" class="plb-icon-btn plb-danger" data-plb-pair-remove title="' + esc(i18n.remove) + '"><span class="dashicons dashicons-no-alt"></span></button>' +
                            '</div>';
                    }).join('') + addButton('data-plb-pair-add', i18n.add_pair);
            } else if (q.type === 'truefalse') {
                var trueCorrect = !q.options || !q.options.length || !!q.options[0].correct;
                options = '<div class="plb-tf">' +
                    '<label class="plb-option' + (trueCorrect ? ' is-correct' : '') + '"><input type="radio" name="plb_q_' + qi + '" data-plb-tf="true"' + (trueCorrect ? ' checked' : '') + '> <span>' + esc(i18n['true']) + '</span></label>' +
                    '<label class="plb-option' + (!trueCorrect ? ' is-correct' : '') + '"><input type="radio" name="plb_q_' + qi + '" data-plb-tf="false"' + (!trueCorrect ? ' checked' : '') + '> <span>' + esc(i18n['false']) + '</span></label>' +
                    '</div>';
            } else {
                var inputType = q.type === 'multiple' ? 'checkbox' : 'radio';
                options = (q.options || []).map(function (opt, oi) {
                    return '<div class="plb-option' + (opt.correct ? ' is-correct' : '') + '" data-option="' + oi + '">' +
                        '<label class="plb-option-correct" title="' + esc(i18n.mark_correct) + '"><input type="' + inputType + '" name="plb_q_' + qi + '" data-plb-option-correct' + (opt.correct ? ' checked' : '') + '><span class="screen-reader-text">' + esc(i18n.mark_correct) + '</span></label>' +
                        '<input type="text" class="plb-option-text" data-plb-option-text value="' + esc(opt.text) + '" placeholder="' + esc(i18n.option_ph) + '">' +
                        '<button type="button" class="plb-icon-btn plb-danger" data-plb-option-remove title="' + esc(i18n.remove) + '"><span class="dashicons dashicons-no-alt"></span></button>' +
                        '</div>';
                }).join('') + '<button type="button" class="button-link plb-add-option" data-plb-option-add><span class="dashicons dashicons-plus-alt2"></span> ' + esc(i18n.add_option) + '</button>';
            }

            return '<div class="plb-question" data-index="' + qi + '">' +
                '<div class="plb-question-head">' +
                '<span class="plb-handle dashicons dashicons-menu" aria-hidden="true"></span>' +
                '<strong>' + esc(i18n.question) + ' ' + (qi + 1) + '</strong>' +
                '<select data-plb-question-type>' + typeOptions + '</select>' +
                '<label class="plb-points" title="' + esc(i18n.points_help) + '"><input type="number" min="1" max="100" data-plb-question-points value="' + esc(q.points || 1) + '"> ' + esc(i18n.points) + '</label>' +
                '<button type="button" class="plb-icon-btn plb-danger" data-plb-question-remove title="' + esc(i18n.remove) + '"><span class="dashicons dashicons-trash"></span></button>' +
                '</div>' +
                '<textarea class="plb-question-text" data-plb-question-text rows="2" placeholder="' + esc(i18n.question_ph) + '">' + esc(q.question) + '</textarea>' +
                '<div class="plb-options">' + options + '</div>' +
                '<textarea class="plb-question-explanation" data-plb-question-explanation rows="2" placeholder="' + esc(i18n.explanation_ph) + '">' + esc(q.explanation) + '</textarea>' +
                '</div>';
        }).join(''));

        $wrap.sortable({
            items: '> .plb-question',
            handle: '.plb-question-head .plb-handle',
            axis: 'y',
            placeholder: 'plb-question-placeholder',
            forcePlaceholderSize: true,
            update: function () {
                var order = $wrap.find('.plb-question').map(function () {
                    return $(this).data('index');
                }).get();
                state.quiz.questions = order.map(function (i) {
                    return state.quiz.questions[i];
                });
                state.lessonDirty = true;
                renderQuiz();
            }
        });
    }

    function questionAt(el) {
        return state.quiz.questions[$(el).closest('.plb-question').data('index')];
    }

    $drawer.on('click', '[data-plb-add-question]', function () {
        state.quiz.questions.push(blankQuestion());
        state.lessonDirty = true;
        renderQuiz();
        $drawer.find('.plb-question').last().find('[data-plb-question-text]').trigger('focus');
    });

    $drawer.on('click', '[data-plb-question-remove]', function () {
        state.quiz.questions.splice($(this).closest('.plb-question').data('index'), 1);
        state.lessonDirty = true;
        renderQuiz();
    });

    $drawer.on('change', '[data-plb-question-type]', function () {
        var q = questionAt(this);
        var type = $(this).val();

        if (type === 'truefalse') {
            q.options = [{text: i18n['true'], correct: true}, {text: i18n['false'], correct: false}];
        } else if (['single', 'multiple'].indexOf(type) > -1 && ['single', 'multiple'].indexOf(q.type) < 0) {
            q.options = [{text: '', correct: true}, {text: '', correct: false}];
        } else if (q.type === 'truefalse') {
            q.options = [{text: '', correct: true}, {text: '', correct: false}];
        } else if (type === 'single') {
            // keep only the first correct answer.
            var found = false;
            q.options.forEach(function (opt) {
                if (opt.correct && !found) found = true; else opt.correct = false;
            });
        }

        q.type = type;
        renderQuiz();
    });

    $drawer.on('input change', '[data-plb-q-field]', function () {
        questionAt(this)[$(this).data('plb-q-field')] = this.type === 'checkbox' ? (this.checked ? 'yes' : 'no') : $(this).val();
        state.lessonDirty = true;
    });

    $drawer.on('input', '[data-plb-question-text]', function () {
        questionAt(this).question = $(this).val();
    });

    $drawer.on('input', '[data-plb-question-explanation]', function () {
        questionAt(this).explanation = $(this).val();
    });

    $drawer.on('input', '[data-plb-question-points]', function () {
        questionAt(this).points = parseInt($(this).val(), 10) || 1;
    });

    // accepted answers (fill in the blank) and items (ordering)
    $drawer.on('input', '[data-plb-list-text]', function () {
        var $row = $(this).closest('.plb-list-row');
        questionAt(this)[$row.data('list')][$row.data('i')] = $(this).val();
    });

    $drawer.on('click', '[data-plb-list-add]', function () {
        var q = questionAt(this), list = $(this).data('plb-list-add');
        q[list].push('');
        state.lessonDirty = true;
        renderQuiz();
        $drawer.find('.plb-question[data-index="' + state.quiz.questions.indexOf(q) + '"] [data-plb-list-text]').last().trigger('focus');
    });

    $drawer.on('click', '[data-plb-list-remove]', function () {
        var $row = $(this).closest('.plb-list-row');
        questionAt(this)[$row.data('list')].splice($row.data('i'), 1);
        state.lessonDirty = true;
        renderQuiz();
    });

    $drawer.on('keydown', '[data-plb-list-text], [data-plb-pair]', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            $(this).closest('.plb-options').find('[data-plb-list-add], [data-plb-pair-add]').trigger('click');
        }
    });

    // matching pairs
    $drawer.on('input', '[data-plb-pair]', function () {
        questionAt(this).pairs[$(this).closest('.plb-pair-row').data('i')][$(this).data('plb-pair')] = $(this).val();
    });

    $drawer.on('click', '[data-plb-pair-add]', function () {
        var q = questionAt(this);
        q.pairs.push({left: '', right: ''});
        state.lessonDirty = true;
        renderQuiz();
        $drawer.find('.plb-question[data-index="' + state.quiz.questions.indexOf(q) + '"] [data-plb-pair="left"]').last().trigger('focus');
    });

    $drawer.on('click', '[data-plb-pair-remove]', function () {
        questionAt(this).pairs.splice($(this).closest('.plb-pair-row').data('i'), 1);
        state.lessonDirty = true;
        renderQuiz();
    });

    $drawer.on('input', '[data-plb-option-text]', function () {
        questionAt(this).options[$(this).closest('.plb-option').data('option')].text = $(this).val();
    });

    $drawer.on('change', '[data-plb-option-correct]', function () {
        var q = questionAt(this);
        var index = $(this).closest('.plb-option').data('option');

        if (q.type === 'single') {
            q.options.forEach(function (opt, i) {
                opt.correct = i === index;
            });
        } else {
            q.options[index].correct = $(this).is(':checked');
        }

        $(this).closest('.plb-options').find('.plb-option').each(function (i) {
            $(this).toggleClass('is-correct', !!q.options[i].correct);
        });
    });

    $drawer.on('change', '[data-plb-tf]', function () {
        var q = questionAt(this);
        var isTrue = $(this).data('plb-tf') === true || $(this).data('plb-tf') === 'true';
        q.options = [{text: i18n['true'], correct: isTrue}, {text: i18n['false'], correct: !isTrue}];
        $(this).closest('.plb-tf').find('.plb-option').each(function (i) {
            $(this).toggleClass('is-correct', !!q.options[i].correct);
        });
    });

    $drawer.on('click', '[data-plb-option-add]', function () {
        var q = questionAt(this);
        q.options.push({text: '', correct: false});
        state.lessonDirty = true;
        renderQuiz();
        $drawer.find('.plb-question[data-index="' + state.quiz.questions.indexOf(q) + '"] [data-plb-option-text]').last().trigger('focus');
    });

    $drawer.on('click', '[data-plb-option-remove]', function () {
        var q = questionAt(this);
        q.options.splice($(this).closest('.plb-option').data('option'), 1);
        state.lessonDirty = true;
        renderQuiz();
    });

    $drawer.on('keydown', '[data-plb-option-text]', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            $(this).closest('.plb-options').find('[data-plb-option-add]').trigger('click');
        }
    });

    $drawer.on('change input', '[data-plb-quiz-setting]', function () {
        if (!state.quiz) return;
        var key = $(this).data('plb-quiz-setting');
        state.quiz[key] = $(this).is(':checkbox') ? ($(this).is(':checked') ? 'yes' : 'no') : $(this).val();
    });

    function serializeQuiz() {
        var quiz = $.extend(true, {}, state.quiz);

        var filled = function (value) {
            return $.trim(value) !== '';
        };

        quiz.questions = (quiz.questions || []).filter(function (q) {
            return filled(q.question);
        }).map(function (q) {
            if (q.type === 'truefalse') {
                q.answer = q.options && q.options[0] && q.options[0].correct ? 'true' : 'false';
            } else if (q.type === 'fill_blank') {
                q.answers = (q.answers || []).filter(filled);
            } else if (q.type === 'ordering') {
                q.items = (q.items || []).filter(filled);
            } else if (q.type === 'matching') {
                q.pairs = (q.pairs || []).filter(function (pair) {
                    return filled(pair.left) && filled(pair.right);
                });
            } else {
                q.options = (q.options || []).filter(function (opt) {
                    return filled(opt.text);
                });
            }
            return q;
        });

        return quiz;
    }

    /**
     * @return string an error message, or an empty string when the quiz is valid.
     */
    function validateQuiz(quiz) {
        for (var i = 0; i < quiz.questions.length; i++) {
            var q = quiz.questions[i];
            var label = sprintf(i18n.question_n, i + 1) + ': ';

            if (q.type === 'truefalse') continue;
            if (q.type === 'fill_blank' && !q.answers.length) return label + i18n.needs_answer;
            if (q.type === 'ordering' && q.items.length < 2) return label + i18n.needs_items;
            if (q.type === 'matching' && q.pairs.length < 2) return label + i18n.needs_pairs;

            if (['single', 'multiple'].indexOf(q.type) > -1 && !q.options.some(function (opt) {
                return opt.correct;
            })) {
                return label + i18n.needs_correct;
            }
        }
        return '';
    }

    $drawer.on('click', '[data-plb-lesson-save]', function () {
        if (!state.lesson) return;

        var $btn = $(this);
        var type = state.lesson.type;
        var payload = {
            lesson_id: state.lesson.id,
            title: $drawer.find('[data-plb-lesson-field="title"]').val(),
            type: type,
            status: $drawer.find('[data-plb-lesson-field="status"]').val(),
            video: $drawer.find('[data-plb-lesson-field="video"]').val(),
            duration: $drawer.find('[data-plb-lesson-field="duration"]').val(),
            drip_days: $drawer.find('[data-plb-lesson-field="drip_days"]').val(),
            preview: $drawer.find('[data-plb-lesson-field="preview"]').is(':checked') ? 'yes' : 'no',
            content: getEditorContent(),
            attachments: JSON.stringify(collectAttachments())
        };

        $drawer.find('[data-plb-extra]').each(function () {
            var key = 'extra[' + $(this).data('plb-extra') + ']';
            payload[key] = $(this).is(':checkbox') ? ($(this).is(':checked') ? 'yes' : 'no') : $(this).val();
        });

        if (type === 'quiz') {
            var quiz = serializeQuiz();
            var invalid = validateQuiz(quiz);
            if (invalid) {
                toast(invalid, true);
                return;
            }
            payload.quiz = JSON.stringify(quiz);
        }

        $btn.prop('disabled', true).addClass('is-busy');

        request('save_lesson', payload).then(function (res) {
            state.lessons[res.lesson.id] = $.extend({}, res.lesson, {content: undefined, quiz: undefined, attachments: undefined});
            state.lessonDirty = false;
            renderCurriculum();
            toast(i18n.lesson_saved);
            hideDrawer(true);
        }, function (message) {
            toast(message, true);
        }).always(function () {
            $btn.prop('disabled', false).removeClass('is-busy');
        });
    });

    $drawer.on('click', '[data-plb-lesson-delete]', function () {
        if (!state.lesson) return;
        deleteLesson(state.lesson.id).then(function () {
            hideDrawer(true);
        });
    });

    /* ------------------------------------------------------------------ course form */

    var $form = $('#plb-course-form');

    function syncStatusUi(status, label) {
        var published = status === 'publish';
        var $pill = $root.find('[data-plb-status-pill]');
        $pill.attr('class', 'plb-status-pill plb-status-' + status).text(label || (published ? $pill.data('published') : (status === 'pending' ? $pill.data('pending') : $pill.data('draft'))));
        $root.find('[data-plb-status-btn="draft"]').text(published ? $root.data('label-unpublish') : $root.data('label-save-draft'));
        $root.find('[data-plb-status-btn="publish"]').text(published ? $root.data('label-save') : $root.data('label-publish'));
    }

    $form.on('input change', ':input', function () {
        // the curriculum autosaves, only the details and pricing fields need an explicit save.
        if (!$(this).closest('[data-plb-curriculum]').length) state.courseDirty = true;
    });

    $root.find('#plb-course-title').on('input', function () {
        state.courseDirty = true;
    });

    $(document).on('tinymce-editor-init', function (event, editor) {
        if (editor.id === 'plb-description') {
            editor.on('input change keyup', function () {
                state.courseDirty = true;
            });
        }
    });

    // Enter in curriculum and drawer inputs must never submit the course details form.
    $curriculum.on('keydown', 'input', function (e) {
        if (e.key === 'Enter') e.preventDefault();
    });

    $form.on('submit', function (e) {
        e.preventDefault();

        var submitter = e.originalEvent && e.originalEvent.submitter;
        var status = submitter && submitter.value ? submitter.value : ($root.find('[data-plb-status-pill]').hasClass('plb-status-publish') ? 'publish' : 'draft');

        if (window.tinymce) tinymce.triggerSave();

        var fields = $form.serializeArray();
        var payload = {status: status, title: $('#plb-course-title').val()};

        fields.forEach(function (field) {
            if (field.name.slice(-2) === '[]') {
                var key = field.name.slice(0, -2);
                payload[key] = payload[key] || [];
                payload[key].push(field.value);
            } else if (field.name !== 'title') {
                payload[field.name] = field.value;
            }
        });

        payload.plans = payload.plans || [];
        payload.categories = payload.categories || [];

        if (!confirmPlanRemoval(payload)) return;

        var $buttons = $root.find('[data-plb-status-btn]').prop('disabled', true);

        request('save_course', payload).then(function (res) {
            state.courseDirty = false;
            // e.g. after submitting edits for review, the page shows a different state.
            if (res.reload) {
                state.lessonDirty = false;
                window.location.reload();
                return;
            }
            if (res.plan_subscribers) data.plan_subscribers = res.plan_subscribers;
            syncStatusUi(res.status, res.status_label);
            $root.find('#plb-slug').val(res.slug);
            if (res.status === 'publish') $root.find('[data-plb-preview]').attr('href', res.permalink);
            toast(res.message || i18n.course_saved);
        }, function (message) {
            toast(message, true);
        }).always(function () {
            $buttons.prop('disabled', false);
        });
    });

    /**
     * Unticking a plan that has subscribers cuts them off this course, so ask first.
     */
    function confirmPlanRemoval(payload) {
        if (payload.access !== 'paid' || $root.find('input[name="plans[]"]:disabled').length) return true;

        var lines = [];

        $.each(data.plan_subscribers || {}, function (planId, count) {
            if (count > 0 && payload.plans.indexOf(String(planId)) === -1) {
                var name = $.trim($root.find('input[name="plans[]"][value="' + planId + '"]').closest('.plb-plan').find('.plb-plan-name').text()) || ('#' + planId);
                lines.push('• ' + i18n.plan_subscribers.replace('%1$s', name).replace('%2$d', count));
            }
        });

        return !lines.length || window.confirm(i18n.confirm_plan_removal + '\n\n' + lines.join('\n'));
    }

    // access type toggles the plans card.
    $form.on('change', 'input[name="access"]', function () {
        $root.find('[data-plb-plans-card]').prop('hidden', $(this).val() !== 'paid');
    });

    // course image
    $root.on('click', '[data-plb-image-choose]', function (e) {
        e.preventDefault();
        var $picker = $(this).closest('[data-plb-image-picker]');
        var frame = wp.media({title: i18n.choose_image, library: {type: 'image'}, button: {text: i18n.use_file}, multiple: false});
        frame.on('select', function () {
            var image = frame.state().get('selection').first().toJSON();
            var url = image.sizes && image.sizes.medium ? image.sizes.medium.url : image.url;
            $picker.find('input').val(image.id).trigger('change');
            $picker.find('.plb-image-preview img').remove();
            $picker.find('.plb-image-preview').prepend($('<img alt="">').attr('src', url));
            $picker.addClass('has-image');
        });
        frame.open();
    });

    $root.on('click', '[data-plb-image-remove]', function () {
        var $picker = $(this).closest('[data-plb-image-picker]');
        $picker.find('input').val('').trigger('change');
        $picker.find('.plb-image-preview img').remove();
        $picker.removeClass('has-image');
    });

    // create plan inline
    $root.on('click', '[data-plb-create-plan]', function () {
        var $wrap = $(this).closest('[data-plb-new-plan]');
        var $btn = $(this);
        var price = $.trim($wrap.find('[data-plb-plan-field="price"]').val());

        if (price === '') {
            toast(i18n.plan_name_required, true);
            $wrap.find('[data-plb-plan-field="price"]').trigger('focus');
            return;
        }

        $btn.prop('disabled', true);

        request('create_plan', {
            name: $.trim($wrap.find('[data-plb-plan-field="name"]').val()) || $('#plb-course-title').val(),
            price: price,
            billing_frequency: $wrap.find('[data-plb-plan-field="billing_frequency"]').val()
        }).then(function (res) {
            var plan = res.plan;
            var $label = $('<label class="plb-plan is-new"></label>').append(
                $('<input type="checkbox" name="plans[]" checked>').val(plan.id),
                $('<span class="plb-plan-name"></span>').text(plan.name),
                $('<span class="plb-plan-price"></span>').text(plan.price + ' ').append($('<small></small>').text(plan.billing)),
                $('<a target="_blank" class="plb-plan-edit"><span class="dashicons dashicons-external"></span></a>').attr('href', plan.edit_url)
            );
            $root.find('[data-plb-plan-list]').append($label);
            $root.find('.plb-plan-empty').attr('hidden', true);
            $root.find('input[name="access"][value="paid"]').prop('checked', true).trigger('change');
            $wrap.find('[data-plb-plan-field="price"]').val('');
            $wrap.find('[data-plb-plan-field="name"]').val('');
            $wrap.closest('details').prop('open', false);
            toast(i18n.plan_created);
        }, function (message) {
            toast(message, true);
        }).always(function () {
            $btn.prop('disabled', false);
        });
    });

    /* ------------------------------------------------------------------ students */

    $root.on('submit', '[data-plb-enroll-form]', function (e) {
        e.preventDefault();
        var user = $.trim($(this).find('input').val());
        if (!user) {
            toast(i18n.enter_user, true);
            return;
        }

        request('enroll_student', {user: user, course_id: data.students_course_id || data.course_id}).then(function () {
            window.location.href = updateQueryArg(window.location.href, 'tab', 'students');
        }, function (message) {
            toast(message, true);
        });
    });

    $root.on('click', '[data-plb-unenroll]', function () {
        if (!window.confirm(i18n.confirm_unenroll)) return;
        var $row = $(this).closest('tr');

        request('unenroll_student', {user_id: $(this).data('plb-unenroll'), course_id: data.students_course_id || data.course_id}).then(function (res) {
            $row.fadeOut(200, function () {
                $row.remove();
            });
            toast(res.message);
        }, function (message) {
            toast(message, true);
        });
    });

    /* ------------------------------------------------------------------ tabs */

    function updateQueryArg(url, key, value) {
        var u = new URL(url);
        u.searchParams.set(key, value);
        u.searchParams.delete('new');
        return u.toString();
    }

    $root.on('click', '[data-plb-tab]', function () {
        var tab = $(this).data('plb-tab');

        $root.find('[data-plb-tab]').removeClass('is-active').attr('aria-selected', 'false');
        $(this).addClass('is-active').attr('aria-selected', 'true');

        $root.find('[data-plb-panel]').each(function () {
            $(this).prop('hidden', $(this).data('plb-panel') !== tab);
        });

        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', updateQueryArg(window.location.href, 'tab', tab));
        }
    });

    /* ------------------------------------------------------------------ boot */

    $(window).on('beforeunload', function () {
        if (state.courseDirty || state.lessonDirty || state.saveTimer) {
            return i18n.confirm_leave;
        }
    });

    if ($.fn.select2) {
        $root.find('.plb-select2').select2({width: '100%'});
    }

    renderCurriculum();

    if (data.is_new) {
        $('#plb-course-title').trigger('focus').trigger('select');
    }

})(jQuery, window.ppress_lms_builder);
