/* global ppress_lms_video */
(function () {
    'use strict';

    var raw = window.ppress_lms_video;
    var lms = window.ppressLMS;

    if (!raw || !lms) return;

    // wp_localize_script() delivers every value as a string.
    var cfg = {
        lesson_id: String(raw.lesson_id),
        position: parseFloat(raw.position) || 0,
        played: parseFloat(raw.played) || 0,
        duration: parseFloat(raw.duration) || 0,
        autocomplete: String(raw.autocomplete) === '1',
        completed: String(raw.completed) === '1',
        i18n: raw.i18n || {}
    };

    var i18n = cfg.i18n || {};
    var box = document.querySelector('.ppress-lms-lesson-body .ppress-lms-video');

    if (!box) return;

    /* ------------------------------------------------------------------ player adapters */

    // Each adapter calls handlers.time(seconds, duration, playing), handlers.pause() and handlers.ended(),
    // and exposes seek(seconds).

    // media events don't bubble, so listen on the container in the capture phase. This also keeps working when
    // WordPress' MediaElement player replaces the original <video> element after load.
    function html5Adapter(container, handlers) {
        var current = function () {
            return container.querySelector('video');
        };

        container.addEventListener('timeupdate', function (e) {
            if (e.target.tagName === 'VIDEO') handlers.time(e.target.currentTime, e.target.duration, !e.target.paused);
        }, true);
        container.addEventListener('pause', function (e) {
            if (e.target.tagName === 'VIDEO') handlers.pause();
        }, true);
        container.addEventListener('ended', function (e) {
            if (e.target.tagName === 'VIDEO') handlers.ended();
        }, true);

        return {
            seek: function (t) {
                var video = current();
                if (!video) return;
                var go = function () {
                    try {
                        video.currentTime = t;
                    } catch (e) {
                    }
                };
                if (video.readyState >= 1) go(); else video.addEventListener('loadedmetadata', go, {once: true});
            }
        };
    }

    function messageAdapter(iframe, onMessage) {
        window.addEventListener('message', function (event) {
            if (event.source !== iframe.contentWindow) return;
            var data = event.data;
            if (typeof data === 'string') {
                try {
                    data = JSON.parse(data);
                } catch (e) {
                    return;
                }
            }
            if (data && typeof data === 'object') onMessage(data);
        });
    }

    function postTo(iframe, payload) {
        if (iframe.contentWindow) iframe.contentWindow.postMessage(JSON.stringify(payload), '*');
    }

    function youtubeAdapter(iframe, handlers) {
        var id = 'ppress-lms-yt';
        var duration = 0;
        var time = 0;
        var state = -1;
        var ready = false;

        var listen = function () {
            postTo(iframe, {event: 'listening', id: id, channel: 'widget'});
        };

        messageAdapter(iframe, function (data) {
            if (data.event === 'onReady' || data.event === 'initialDelivery') ready = true;

            var info = data.info;
            if (!info || typeof info !== 'object') return;

            ready = true;
            if (typeof info.duration === 'number' && info.duration > 0) duration = info.duration;

            if (typeof info.playerState === 'number' && info.playerState !== state) {
                state = info.playerState;
                if (state === 2) handlers.pause();
                if (state === 0) handlers.ended();
            }

            if (typeof info.currentTime === 'number') {
                time = info.currentTime;
                handlers.time(time, duration, state === 1);
            }
        });

        // keep announcing until the player answers; it may load after this script.
        var tries = 0;
        var timer = setInterval(function () {
            if (ready || ++tries > 40) {
                clearInterval(timer);
                postTo(iframe, {event: 'command', func: 'addEventListener', args: ['onStateChange'], id: id, channel: 'widget'});
                return;
            }
            listen();
        }, 250);
        iframe.addEventListener('load', listen);

        return {
            seek: function (t) {
                postTo(iframe, {event: 'command', func: 'seekTo', args: [t, true], id: id, channel: 'widget'});
            }
        };
    }

    function vimeoAdapter(iframe, handlers) {
        var playing = false;

        var subscribe = function () {
            ['timeupdate', 'play', 'pause', 'ended'].forEach(function (name) {
                postTo(iframe, {method: 'addEventListener', value: name});
            });
        };

        messageAdapter(iframe, function (data) {
            switch (data.event) {
                case 'ready':
                    subscribe();
                    break;
                case 'play':
                    playing = true;
                    break;
                case 'pause':
                    playing = false;
                    handlers.pause();
                    break;
                case 'ended':
                    playing = false;
                    handlers.ended();
                    break;
                case 'timeupdate':
                    // Vimeo only sends timeupdate during playback.
                    if (data.data) handlers.time(data.data.seconds, data.data.duration, true);
                    break;
            }
        });

        // in case the player was ready before this script ran.
        subscribe();

        return {
            seek: function (t) {
                postTo(iframe, {method: 'setCurrentTime', value: t});
            }
        };
    }

    function createPlayer(handlers) {
        if (box.querySelector('video, .wp-video')) return html5Adapter(box, handlers);

        var iframe = box.querySelector('iframe');
        if (!iframe) return null;

        var src = iframe.getAttribute('src') || '';

        if (/youtube(-nocookie)?\.com\/embed\//i.test(src)) return youtubeAdapter(iframe, handlers);
        if (/player\.vimeo\.com\/video\//i.test(src)) return vimeoAdapter(iframe, handlers);

        return null;
    }

    /* ------------------------------------------------------------------ tracking */

    var lastTime = null;
    var unsent = 0;           // seconds played since the last report
    var played = cfg.played;  // seconds played according to the server, plus what we've reported since
    var duration = cfg.duration;
    var position = cfg.position;
    var lastSent = Date.now();
    var resumed = false;
    var completed = !!cfg.completed;
    var sending = false;

    var completeBtn = document.querySelector('.ppress-lms-complete-btn[data-lesson-id="' + cfg.lesson_id + '"]');
    // two message slots: the resume notice and the completion requirement / completed notice.
    var notes = document.createElement('div');
    notes.className = 'ppress-lms-video-notes';
    notes.setAttribute('aria-live', 'polite');
    var resumeNote = document.createElement('p');
    var note = document.createElement('p');
    resumeNote.className = 'ppress-lms-video-note ppress-lms-video-resume';
    note.className = 'ppress-lms-video-note';
    notes.appendChild(resumeNote);
    notes.appendChild(note);
    box.insertAdjacentElement('afterend', notes);

    function format(seconds) {
        seconds = Math.max(0, Math.floor(seconds));
        var m = Math.floor(seconds / 60), s = seconds % 60;
        return m + ':' + (s < 10 ? '0' : '') + s;
    }

    function send(ended) {
        if (sending && !ended) return;

        var delta = unsent;
        unsent = 0;
        lastSent = Date.now();
        sending = true;

        lms.post('video_progress', {
            lesson_id: cfg.lesson_id,
            position: position,
            duration: duration || 0,
            played: delta,
            ended: ended ? 'yes' : 'no'
        }).then(function (res) {
            sending = false;
            played += delta;
            if (res.completed && !completed) onCompleted(res);
        }).catch(function () {
            sending = false;
            unsent += delta;
        });
    }

    function onCompleted(res) {
        completed = true;
        lms.updateProgress(res.progress);
        lms.setLessonCompleted(cfg.lesson_id, true);

        if (completeBtn) {
            completeBtn.disabled = false;
            completeBtn.classList.remove('is-locked', 'ppress-lms-btn-primary');
            completeBtn.classList.add('ppress-lms-btn-success');
            completeBtn.setAttribute('data-completed', '1');
            completeBtn.setAttribute('aria-pressed', 'true');
            var label = completeBtn.querySelector('span');
            if (label) label.textContent = (window.ppress_lms && ppress_lms.i18n.completed) || i18n.completed;
        }

        resumeNote.textContent = '';
        note.textContent = i18n.completed + ' ';

        if (res.next_url) {
            var link = document.createElement('a');
            link.href = res.next_url;
            link.className = 'ppress-lms-link-arrow';
            link.textContent = i18n.next + ' →';
            note.appendChild(link);
        }
    }

    function showResume(player) {
        resumeNote.textContent = lms.format(i18n.resumed.replace('%s', '%1$s'), format(cfg.position)) + ' ';

        var restart = document.createElement('button');
        restart.type = 'button';
        restart.className = 'ppress-lms-text-btn';
        restart.textContent = i18n.restart;
        restart.addEventListener('click', function () {
            player.seek(0);
            resumeNote.textContent = '';
        });
        resumeNote.appendChild(restart);
    }

    var player = createPlayer({
        time: function (t, d, playing) {
            if (d && isFinite(d)) duration = d;

            // resume once, as soon as the player is ready, unless the student nearly finished last time.
            if (!resumed && duration) {
                resumed = true;
                if (cfg.position > 5 && cfg.position < duration - 10 && t < 2) {
                    player.seek(cfg.position);
                    showResume(player);
                    lastTime = cfg.position;
                    return;
                }
            }

            // only continuous playback counts as watched; jumps (seeking) don't.
            if (lastTime !== null && playing) {
                var step = t - lastTime;
                if (step > 0 && step <= 2.5) unsent += step;
            }

            lastTime = t;
            position = t;

            if (Date.now() - lastSent > 10000 && unsent > 0) send(false);
        },
        pause: function () {
            if (unsent > 0) send(false);
        },
        ended: function () {
            send(true);
        }
    });

    if (!player) return;

    // flush what's left when the student leaves the page.
    var flush = function () {
        if (unsent <= 0 || !navigator.sendBeacon) return;
        var body = new FormData();
        body.append('action', 'ppress_lms_video_progress');
        body.append('nonce', window.ppress_lms.nonce);
        body.append('lesson_id', cfg.lesson_id);
        body.append('position', position);
        body.append('duration', duration || 0);
        body.append('played', unsent);
        unsent = 0;
        navigator.sendBeacon(window.ppress_lms.ajaxurl, body);
    };

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') flush();
    });
    window.addEventListener('pagehide', flush);
})();
