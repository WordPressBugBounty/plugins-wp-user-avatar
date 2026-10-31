/* global ppress_lms */
(function () {
    'use strict';

    var config = window.ppress_lms || {};
    var i18n = config.i18n || {};

    function format(str) {
        var args = Array.prototype.slice.call(arguments, 1);
        return String(str || '').replace(/%(\d+)\$s/g, function (match, n) {
            return args[n - 1] !== undefined ? args[n - 1] : '';
        }).replace(/%%/g, '%');
    }

    function esc(str) {
        var div = document.createElement('div');
        div.textContent = str === undefined || str === null ? '' : String(str);
        return div.innerHTML;
    }

    function post(action, data) {
        var body = new FormData();
        body.append('action', 'ppress_lms_' + action);
        body.append('nonce', config.nonce);
        Object.keys(data || {}).forEach(function (key) {
            body.append(key, data[key]);
        });

        return fetch(config.ajaxurl, {method: 'POST', credentials: 'same-origin', body: body})
            .then(function (res) {
                return res.json();
            })
            .then(function (res) {
                if (!res || !res.success) {
                    throw new Error(res && res.data && res.data.message ? res.data.message : i18n.error);
                }
                return res.data;
            });
    }

    function updateProgress(progress) {
        if (!progress) return;

        document.querySelectorAll('[data-ppress-lms-progress-bar] span').forEach(function (el) {
            el.style.width = progress.percent + '%';
        });

        document.querySelectorAll('[data-ppress-lms-progress-text]').forEach(function (el) {
            el.textContent = format(i18n.progress_label, progress.completed, progress.total);
        });

        document.querySelectorAll('[data-ppress-lms-progress-percent]').forEach(function (el) {
            el.textContent = el.textContent.replace(/\d+%/, progress.percent + '%');
        });
    }

    function setLessonCompleted(lessonId, completed) {
        document.querySelectorAll('.ppress-lms-lesson[data-lesson-id="' + lessonId + '"]').forEach(function (item) {
            item.classList.toggle('is-completed', completed);
            var status = item.querySelector('.ppress-lms-lesson-status');
            if (!status) return;
            if (completed) {
                if (!status.dataset.original) status.dataset.original = status.innerHTML;
                status.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>';
            } else if (status.dataset.original) {
                status.innerHTML = status.dataset.original;
            }
        });
    }

    /* ------------------------------------------------------------------ focus mode sidebar */

    function initSidebar() {
        var root = document.querySelector('.ppress-lms-focus');
        if (!root) return;

        var toggle = root.querySelector('.ppress-lms-sidebar-toggle');
        var closeBtn = root.querySelector('.ppress-lms-sidebar-close');
        var overlay = root.querySelector('.ppress-lms-sidebar-overlay');
        var mobile = window.matchMedia('(max-width: 959px)');
        var storageKey = 'ppress_lms_sidebar_collapsed';

        function isOpen() {
            return mobile.matches ? root.classList.contains('is-sidebar-open') : !root.classList.contains('is-sidebar-collapsed');
        }

        function sync() {
            var open = isOpen();
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (overlay) overlay.hidden = !(mobile.matches && open);
            document.body.classList.toggle('ppress-lms-sidebar-is-open', mobile.matches && open);
        }

        function setOpen(open) {
            if (mobile.matches) {
                root.classList.toggle('is-sidebar-open', open);
            } else {
                root.classList.toggle('is-sidebar-collapsed', !open);
                try {
                    window.localStorage.setItem(storageKey, open ? '0' : '1');
                } catch (e) {
                }
            }
            sync();
        }

        try {
            if (window.localStorage.getItem(storageKey) === '1') root.classList.add('is-sidebar-collapsed');
        } catch (e) {
        }

        toggle.addEventListener('click', function () {
            setOpen(!isOpen());
        });

        if (closeBtn) closeBtn.addEventListener('click', function () {
            setOpen(false);
            toggle.focus();
        });

        if (overlay) overlay.addEventListener('click', function () {
            setOpen(false);
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && mobile.matches && isOpen()) {
                setOpen(false);
                toggle.focus();
            }
        });

        mobile.addEventListener ? mobile.addEventListener('change', sync) : mobile.addListener(sync);

        sync();

        // bring the current lesson into view in the outline.
        var current = root.querySelector('.ppress-lms-focus-sidebar .is-current');
        if (current && current.scrollIntoView) {
            current.scrollIntoView({block: 'center'});
            window.scrollTo(0, 0);
        }
    }

    /* ------------------------------------------------------------------ mark complete */

    function initCompleteButtons() {
        document.querySelectorAll('.ppress-lms-complete-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var completed = btn.getAttribute('data-completed') === '1';
                var nextUrl = btn.getAttribute('data-next-url');
                var lessonId = btn.getAttribute('data-lesson-id');
                var label = btn.querySelector('span');

                btn.classList.add('is-busy');

                post('complete_lesson', {lesson_id: lessonId, undo: completed ? 'yes' : 'no'}).then(function (res) {
                    updateProgress(res.progress);
                    setLessonCompleted(lessonId, res.completed);

                    btn.setAttribute('data-completed', res.completed ? '1' : '0');
                    btn.setAttribute('aria-pressed', res.completed ? 'true' : 'false');
                    btn.classList.toggle('ppress-lms-btn-success', res.completed);
                    btn.classList.toggle('ppress-lms-btn-primary', !res.completed);
                    label.textContent = res.completed ? i18n.completed : (nextUrl ? i18n.complete_continue : i18n.complete);

                    if (res.completed && nextUrl) {
                        window.location.href = nextUrl;
                    } else {
                        btn.classList.remove('is-busy');
                    }
                }).catch(function (err) {
                    btn.classList.remove('is-busy');
                    window.alert(err.message || i18n.error);
                });
            });
        });
    }

    /* ------------------------------------------------------------------ quiz */

    var LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /**
     * Question types added by modules, keyed by type: {render: function (question, answer) {return html}, hint: string}.
     * The answer box should carry data-quiz-text so typing saves the answer. Read when a question is shown, so modules
     * can register after this file loads.
     */
    function customType(q) {
        return (window.ppressLMSQuestionTypes || {})[q.type] || null;
    }

    function Quiz(el) {
        this.el = el;
        this.lessonId = el.getAttribute('data-lesson-id');
        this.stage = el.querySelector('.ppress-lms-quiz-stage');
        this.intro = el.querySelector('.ppress-lms-quiz-intro');
        this.data = null;
        this.answers = {};
        this.index = 0;
        this.timer = null;
        this.deadline = 0;

        var start = el.querySelector('.ppress-lms-quiz-start');
        var self = this;

        if (start) {
            start.addEventListener('click', function () {
                self.start(start);
            });
        }

        this.stage.addEventListener('click', function (e) {
            var action = e.target.closest('[data-quiz-action]');
            if (action) self.handleAction(action.getAttribute('data-quiz-action'), action);
        });

        this.stage.addEventListener('change', function (e) {
            self.handleInput(e.target);
        });

        this.stage.addEventListener('input', function (e) {
            if (e.target.matches('[data-quiz-text]')) self.handleInput(e.target);
        });

        this.stage.addEventListener('keydown', function (e) {
            // Enter moves on from a one-line answer; in a text box it starts a new line.
            if (e.key === 'Enter' && e.target.matches('[data-quiz-text]') && e.target.tagName !== 'TEXTAREA') {
                e.preventDefault();
                var next = self.stage.querySelector('[data-quiz-action="next"], [data-quiz-action="submit"]');
                if (next) next.click();
            }
        });
    }

    Quiz.prototype.start = function (btn) {
        var self = this;

        if (btn) btn.classList.add('is-busy');

        post('quiz_start', {lesson_id: this.lessonId}).then(function (data) {
            if (btn) btn.classList.remove('is-busy');

            self.data = data;
            self.index = 0;
            if (!data.resumed) self.answers = {};

            // seed ordering questions with the order they're shown in.
            data.questions.forEach(function (q) {
                if (q.type === 'ordering' && !self.answers[q.id]) {
                    self.answers[q.id] = q.items.map(function (item) {
                        return item.id;
                    });
                }
            });

            self.intro.hidden = true;
            self.stage.hidden = false;
            self.startTimer();
            self.renderQuestion();
        }).catch(function (err) {
            if (btn) btn.classList.remove('is-busy');
            window.alert(err.message || i18n.error);
        });
    };

    Quiz.prototype.startTimer = function () {
        var self = this;

        clearInterval(this.timer);

        if (!this.data.time_limit) return;

        this.deadline = Date.now() + this.data.time_left * 1000;

        this.timer = setInterval(function () {
            var left = Math.max(0, Math.round((self.deadline - Date.now()) / 1000));
            var el = self.stage.querySelector('.ppress-lms-quiz-timer');

            if (el) {
                el.textContent = self.formatTime(left);
                el.classList.toggle('is-low', left <= 30);
            }

            if (left <= 0) {
                clearInterval(self.timer);
                self.submit(null, true);
            }
        }, 1000);
    };

    Quiz.prototype.formatTime = function (seconds) {
        var m = Math.floor(seconds / 60), s = seconds % 60;
        return m + ':' + (s < 10 ? '0' : '') + s;
    };

    Quiz.prototype.question = function () {
        return this.data.questions[this.index];
    };

    Quiz.prototype.renderBody = function (q) {
        var answer = this.answers[q.id];
        var html = '';

        switch (q.type) {
            case 'fill_blank':
                return '<input type="text" class="ppress-lms-quiz-text" data-quiz-text autocomplete="off" value="' + esc(answer || '') + '" aria-label="' + esc(i18n.your_answer) + '" placeholder="' + esc(i18n.type_answer) + '">';

            case 'matching':
                html = '<div class="ppress-lms-quiz-matching">';
                q.prompts.forEach(function (prompt, i) {
                    var chosen = answer && answer[i] !== undefined ? String(answer[i]) : '';
                    html += '<label class="ppress-lms-quiz-match"><span>' + esc(prompt) + '</span>' +
                        '<select data-quiz-match="' + i + '"><option value="">' + esc(i18n.choose) + '</option>' +
                        q.choices.map(function (choice) {
                            return '<option value="' + choice.id + '"' + (chosen === String(choice.id) ? ' selected' : '') + '>' + esc(choice.text) + '</option>';
                        }).join('') + '</select></label>';
                });
                return html + '</div>';

            case 'ordering':
                var byId = {};
                q.items.forEach(function (item) {
                    byId[item.id] = item.text;
                });
                html = '<ol class="ppress-lms-quiz-order">';
                (answer || []).forEach(function (id, i, list) {
                    html += '<li><span class="ppress-lms-quiz-letter">' + (i + 1) + '</span><span class="ppress-lms-quiz-order-text">' + esc(byId[id]) + '</span>' +
                        '<button type="button" class="ppress-lms-icon-btn" data-quiz-action="up" data-pos="' + i + '"' + (i === 0 ? ' disabled' : '') + ' aria-label="' + esc(i18n.move_up) + '">&uarr;</button>' +
                        '<button type="button" class="ppress-lms-icon-btn" data-quiz-action="down" data-pos="' + i + '"' + (i === list.length - 1 ? ' disabled' : '') + ' aria-label="' + esc(i18n.move_down) + '">&darr;</button></li>';
                });
                return html + '</ol>';

            default:
                if (customType(q)) return customType(q).render(q, answer);

                var selected = answer || [];
                var isMultiple = q.type === 'multiple';
                return '<div class="ppress-lms-quiz-options">' + q.options.map(function (option, i) {
                    var checked = selected.indexOf(option.id) > -1;
                    return '<label class="ppress-lms-quiz-option' + (checked ? ' is-selected' : '') + '">' +
                        '<input type="' + (isMultiple ? 'checkbox' : 'radio') + '" name="ppress_lms_q" value="' + option.id + '"' + (checked ? ' checked' : '') + '>' +
                        '<span class="ppress-lms-quiz-letter">' + (LETTERS[i] || i + 1) + '</span>' +
                        '<span>' + esc(option.text) + '</span>' +
                        '</label>';
                }).join('') + '</div>';
        }
    };

    Quiz.prototype.hint = function (q) {
        if (customType(q)) return customType(q).hint || '';

        return {
            multiple: i18n.select_all,
            fill_blank: i18n.hint_fill,
            matching: i18n.hint_match,
            ordering: i18n.hint_order
        }[q.type] || '';
    };

    Quiz.prototype.renderQuestion = function () {
        var q = this.question();
        var total = this.data.questions.length;
        var isLast = this.index === total - 1;
        var timer = this.data.time_limit ? '<span class="ppress-lms-quiz-timer" role="timer">' + this.formatTime(Math.max(0, Math.round((this.deadline - Date.now()) / 1000))) + '</span>' : '';

        this.stage.innerHTML =
            '<div class="ppress-lms-quiz-top">' +
            '<div class="ppress-lms-quiz-top-row"><span class="ppress-lms-quiz-count">' + esc(format(i18n.question_x_of_y, this.index + 1, total)) + '</span>' + timer + '</div>' +
            '<div class="ppress-lms-progress"><span style="width:' + ((this.index + 1) / total * 100) + '%"></span></div>' +
            '</div>' +
            '<div class="ppress-lms-quiz-question" data-quiz-qid="' + esc(q.id) + '">' +
            '<div class="ppress-lms-quiz-question-text" id="ppress-lms-q-' + esc(q.id) + '">' + q.question + '</div>' +
            '<p class="ppress-lms-quiz-hint">' + esc(this.hint(q)) + '</p>' +
            '<div role="group" aria-labelledby="ppress-lms-q-' + esc(q.id) + '">' + this.renderBody(q) + '</div>' +
            '</div>' +
            '<div class="ppress-lms-quiz-footer">' +
            (this.index > 0 ? '<button type="button" class="ppress-lms-btn ppress-lms-btn-ghost" data-quiz-action="prev">' + esc(i18n.previous) + '</button>' : '<span></span>') +
            '<span class="ppress-lms-quiz-error" role="alert"></span>' +
            '<button type="button" class="ppress-lms-btn ppress-lms-btn-primary" data-quiz-action="' + (isLast ? 'submit' : 'next') + '">' + esc(isLast ? i18n.submit : i18n.next) + '</button>' +
            '</div>';

        var first = this.stage.querySelector('input, select');
        if (first && (this.index > 0 || q.type === 'fill_blank')) first.focus({preventScroll: true});
    };

    Quiz.prototype.handleInput = function (input) {
        var q = this.question();
        // a box typed in and then replaced by the next question (e.g. moving on with Enter) fires its change event
        // late, once the next question is current; it must not become that question's answer.
        var owner = input.closest ? input.closest('[data-quiz-qid]') : null;
        if (!q || !owner || owner.getAttribute('data-quiz-qid') !== String(q.id)) return;

        if (input.matches('[data-quiz-text]')) {
            this.answers[q.id] = input.value;
        } else if (input.matches('[data-quiz-match]')) {
            var map = this.answers[q.id] || {};
            if (input.value === '') delete map[input.getAttribute('data-quiz-match')];
            else map[input.getAttribute('data-quiz-match')] = parseInt(input.value, 10);
            this.answers[q.id] = map;
        } else if (input.name === 'ppress_lms_q') {
            var values = [];
            this.stage.querySelectorAll('.ppress-lms-quiz-option').forEach(function (label) {
                var box = label.querySelector('input');
                label.classList.toggle('is-selected', box.checked);
                if (box.checked) values.push(parseInt(box.value, 10));
            });
            this.answers[q.id] = values;
        } else {
            return;
        }

        this.stage.querySelector('.ppress-lms-quiz-error').textContent = '';
    };

    Quiz.prototype.isAnswered = function (q) {
        var a = this.answers[q.id];
        switch (q.type) {
            case 'fill_blank':
                return typeof a === 'string' && a.trim() !== '';
            case 'matching':
                return !!a && q.prompts.every(function (p, i) {
                    return a[i] !== undefined;
                });
            case 'ordering':
                return true;
            default:
                return !!a && a.length > 0;
        }
    };

    Quiz.prototype.handleAction = function (action, btn) {
        var q = this.question();

        if (action === 'up' || action === 'down') {
            var pos = parseInt(btn.getAttribute('data-pos'), 10);
            var target = action === 'up' ? pos - 1 : pos + 1;
            var order = this.answers[q.id];
            var moved = order[pos];
            order[pos] = order[target];
            order[target] = moved;
            this.renderQuestion();
            var focusBtn = this.stage.querySelector('[data-quiz-action="' + action + '"][data-pos="' + target + '"]') ||
                this.stage.querySelector('[data-pos="' + target + '"]');
            if (focusBtn) focusBtn.focus();
            return;
        }

        if (action === 'prev') {
            this.index--;
            this.renderQuestion();
            return;
        }

        if (action === 'retake') {
            this.start(null);
            return;
        }

        if ((action === 'next' || action === 'submit') && !this.isAnswered(q)) {
            this.stage.querySelector('.ppress-lms-quiz-error').textContent = i18n.select_answer;
            return;
        }

        if (action === 'next') {
            this.index++;
            this.renderQuestion();
            return;
        }

        if (action === 'submit') {
            this.submit(btn, false);
        }
    };

    Quiz.prototype.submit = function (btn, timedOut) {
        var self = this;

        clearInterval(this.timer);

        if (btn) {
            btn.classList.add('is-busy');
            btn.textContent = i18n.submitting;
        }

        post('submit_quiz', {lesson_id: this.lessonId, answers: JSON.stringify(this.answers)}).then(function (res) {
            updateProgress(res.progress);
            if (res.passed) setLessonCompleted(self.lessonId, true);
            res.timed_out = res.timed_out || timedOut;
            self.renderResult(res);
        }).catch(function (err) {
            if (btn) {
                btn.classList.remove('is-busy');
                btn.textContent = i18n.submit;
            }
            var error = self.stage.querySelector('.ppress-lms-quiz-error');
            if (error) error.textContent = err.message || i18n.error;
        });
    };

    Quiz.prototype.reviewItem = function (q, r) {
        var options = '';

        if (r.answer_text) {
            var given = '';
            if (q.type === 'fill_blank') given = r.given;
            options = (given !== '' && !r.correct ? '<li class="is-wrong"><span>' + esc(given) + '</span><small>' + esc(i18n.your_answer) + '</small></li>' : '') +
                r.answer_text.map(function (text) {
                    return '<li class="is-answer"><span>' + esc(text) + '</span>' + (q.type === 'fill_blank' ? '<small>' + esc(i18n.correct_answer) + '</small>' : '') + '</li>';
                }).join('');
        } else {
            var givenIds = r.given || [];
            var expected = r.expected || [];
            options = (q.options || []).slice().sort(function (a, b) {
                return a.id - b.id;
            }).map(function (option) {
                var isAnswer = expected.indexOf(option.id) > -1;
                var isGiven = givenIds.indexOf(option.id) > -1;
                var cls = isAnswer ? 'is-answer' : (isGiven ? 'is-wrong' : '');
                var tag = isAnswer ? i18n.correct_answer : (isGiven ? i18n.your_answer : '');
                if (isAnswer && isGiven) tag = i18n.your_answer + ' ✓';
                return '<li class="' + cls + '"><span>' + esc(option.text) + '</span>' + (tag ? '<small>' + esc(tag) + '</small>' : '') + '</li>';
            }).join('');
        }

        return '<div class="ppress-lms-quiz-review-item">' +
            '<div class="ppress-lms-quiz-review-q">' +
            '<span class="ppress-lms-quiz-mark' + (r.correct ? ' is-correct' : '') + '" aria-label="' + esc(r.correct ? i18n.correct : i18n.incorrect) + '">' + (r.correct ? '✓' : '✕') + '</span>' +
            '<div>' + q.question + '</div>' +
            '</div>' +
            (q.type === 'ordering' || q.type === 'matching' ? '<p class="ppress-lms-quiz-review-label">' + esc(i18n.correct_answer) + '</p>' : '') +
            '<ul' + (q.type === 'ordering' ? ' class="is-ordered"' : '') + '>' + options + '</ul>' +
            (r.explanation ? '<div class="ppress-lms-quiz-explanation">' + r.explanation + '</div>' : '') +
            '</div>';
    };

    Quiz.prototype.renderResult = function (res) {
        var self = this;
        var score = Math.round(res.score);

        // some answers are marked by hand: no score until they are.
        if (res.pending) {
            var auto = res.total - res.pending;
            this.stage.innerHTML =
                '<div class="ppress-lms-quiz-result is-pending">' +
                '<div class="ppress-lms-quiz-score is-pending"><strong aria-hidden="true">&#8987;</strong></div>' +
                '<h3>' + esc(i18n.pending_title) + '</h3>' +
                '<p>' + esc(auto > 0 ? format(i18n.pending_summary, res.correct, auto) : i18n.pending_only) + '</p>' +
                '<div class="ppress-lms-quiz-result-actions"><a class="ppress-lms-btn ppress-lms-btn-ghost" href="' + esc(this.el.getAttribute('data-course-url')) + '">' + esc(i18n.back_to_course) + '</a></div>' +
                '</div>';
            this.stage.scrollIntoView({behavior: 'smooth', block: 'start'});
            return;
        }

        var actions = '';
        if (res.can_retake) actions += '<button type="button" class="ppress-lms-btn ppress-lms-btn-ghost" data-quiz-action="retake">' + esc(i18n.retake) + '</button>';
        if (res.passed) {
            var nextUrl = res.next_url || this.el.getAttribute('data-course-url');
            if (nextUrl) actions += '<a class="ppress-lms-btn ppress-lms-btn-primary" href="' + esc(nextUrl) + '">' + esc(res.next_url ? i18n['continue'] : i18n.back_to_course) + '</a>';
        }

        var notes = '';
        if (res.timed_out) notes += '<p class="ppress-lms-quiz-note">' + esc(i18n.time_up) + '</p>';
        if (!res.passed && res.attempts_left !== null && res.attempts_left !== undefined) {
            notes += '<p class="ppress-lms-quiz-note">' + esc(res.attempts_left > 0 ? format(i18n.attempts_left, res.attempts_left) : i18n.no_attempts) + '</p>';
        }

        var review = '';
        if (res.results) {
            review = '<div class="ppress-lms-quiz-review"><h4>' + esc(i18n.review) + '</h4>' +
                this.data.questions.map(function (q) {
                    return res.results[q.id] ? self.reviewItem(q, res.results[q.id]) : '';
                }).join('') + '</div>';
        }

        this.stage.innerHTML =
            '<div class="ppress-lms-quiz-result">' +
            '<div class="ppress-lms-quiz-score' + (res.passed ? ' is-passed' : '') + '" style="--score:' + score + '"><strong>' + score + '%</strong></div>' +
            '<h3>' + esc(res.passed ? i18n.passed : i18n.failed) + '</h3>' +
            '<p>' + esc(format(i18n.score_summary, res.correct, res.total, res.pass_mark)) + '</p>' +
            notes +
            '<div class="ppress-lms-quiz-result-actions">' + actions + '</div>' +
            '</div>' + review;

        this.stage.scrollIntoView({behavior: 'smooth', block: 'start'});

        // passing a quiz unlocks the regular lesson navigation.
        if (res.passed) {
            document.querySelectorAll('.ppress-lms-nav-next').forEach(function (el) {
                el.classList.add('ppress-lms-btn-primary');
                el.classList.remove('ppress-lms-btn-ghost');
            });
        }
    };

    function initQuizzes() {
        document.querySelectorAll('.ppress-lms-quiz').forEach(function (el) {
            new Quiz(el);
        });
    }

    // shared with other LMS scripts, e.g. video progress tracking.
    window.ppressLMS = {
        post: post,
        esc: esc,
        format: format,
        updateProgress: updateProgress,
        setLessonCompleted: setLessonCompleted
    };

    function initThemeToggle() {
        var html = document.documentElement;

        document.querySelectorAll('[data-ppress-lms-theme-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var current = html.getAttribute('data-ppress-lms-theme');

                if (current === 'auto') {
                    current = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
                }

                var next = current === 'dark' ? 'light' : 'dark';
                html.setAttribute('data-ppress-lms-theme', next);

                try {
                    localStorage.setItem('ppress_lms_theme', next);
                } catch (e) {
                }
            });
        });
    }

    function init() {
        initSidebar();
        initCompleteButtons();
        initQuizzes();
        initThemeToggle();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
