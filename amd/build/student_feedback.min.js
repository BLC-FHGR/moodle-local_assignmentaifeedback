// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * AMD module for the student's AI feedback row on the assignment page.
 *
 * Adds a row "AI feedback" to the submission status table. If that table cannot be
 * found (changed core markup, another theme), the feedback is shown as a block below
 * the submission status instead. While the feedback is generated in the background,
 * the module polls for it.
 *
 * The feedback HTML arrives cleaned by the server (format_text).
 *
 * @module     local_assignmentaifeedback/student_feedback
 * @copyright  2026 Anpassung Hochschulkontext FH Graubünden
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define([], function() {

    // A run waits for cron and then for the model, so poll gently and give up after a
    // while: the student can reload the page later.
    var POLL_INTERVAL_MS = 5000;
    var POLL_MAX_MS = 20 * 60 * 1000;

    return {
        /**
         * @param {string} url      Endpoint returning the current state (get_own_feedback.php)
         * @param {string} sesskey  Session key
         * @param {Object} state    State at page load (see grader::get_student_state())
         * @param {Object} strings  Localised UI strings
         */
        init: function(url, sesskey, state, strings) {
            strings = strings || {};

            var cell = null;
            var lastrendered = '';

            // Find or create the place the feedback is shown in.
            var getCell = function() {
                if (cell && document.body.contains(cell)) {
                    return cell;
                }

                var table = document.querySelector('.submissionstatustable table');
                if (table) {
                    var tbody = table.tBodies.length ? table.tBodies[0] : table;
                    var row = document.createElement('tr');
                    row.className = 'local_assignmentaifeedback-student-row';

                    var th = document.createElement('th');
                    th.className = 'cell c0';
                    th.setAttribute('scope', 'row');
                    th.textContent = strings.label || 'AI feedback';

                    cell = document.createElement('td');
                    cell.className = 'cell c1 lastcol';

                    row.appendChild(th);
                    row.appendChild(cell);
                    tbody.appendChild(row);
                } else {
                    var box = document.createElement('div');
                    box.className = 'local_assignmentaifeedback-student-box';

                    var heading = document.createElement('h3');
                    heading.textContent = strings.label || 'AI feedback';
                    box.appendChild(heading);

                    cell = document.createElement('div');
                    box.appendChild(cell);

                    var anchor = document.querySelector('.submissionstatustable');
                    if (anchor && anchor.parentNode) {
                        anchor.parentNode.insertBefore(box, anchor.nextSibling);
                    } else {
                        var main = document.querySelector('#region-main, [role="main"]');
                        if (!main) {
                            cell = null;
                            return null;
                        }
                        main.appendChild(box);
                    }
                }

                // Screen readers announce the feedback once it arrives.
                cell.setAttribute('aria-live', 'polite');
                return cell;
            };

            var notice = function(text, kind) {
                var div = document.createElement('div');
                div.className = 'alert alert-' + kind + ' small mb-2';
                div.textContent = text;
                return div;
            };

            var render = function(s, timedout) {
                var key = JSON.stringify([s.state, s.feedback, s.meta, !!timedout]);
                if (key === lastrendered) {
                    return;
                }

                var target = getCell();
                if (!target) {
                    return;
                }
                lastrendered = key;
                target.innerHTML = '';

                if (s.state === 'notsubmitted') {
                    var hint = document.createElement('span');
                    hint.className = 'text-muted';
                    hint.textContent = strings.notsubmitted || '';
                    target.appendChild(hint);
                    return;
                }

                if (s.state === 'pending') {
                    if (timedout) {
                        target.appendChild(notice(strings.pendinglong || '', 'warning'));
                    } else {
                        target.appendChild(notice(s.feedback ? (strings.stale || '') : (strings.pending || ''), 'info'));
                    }
                } else if (s.state === 'limit') {
                    target.appendChild(notice(strings.limit || '', 'warning'));
                } else if (s.state === 'failed') {
                    target.appendChild(notice(strings.failed || '', 'warning'));
                }

                if (s.feedback) {
                    var feedback = document.createElement('div');
                    feedback.className = 'local_assignmentaifeedback-student-feedback';
                    if (s.state !== 'ready') {
                        // Belongs to an earlier version of the submission.
                        feedback.classList.add('local_assignmentaifeedback-outdated');
                    }
                    feedback.innerHTML = s.feedback;
                    target.appendChild(feedback);

                    var meta = document.createElement('p');
                    meta.className = 'local_assignmentaifeedback-student-meta small text-muted mb-0';
                    meta.textContent = (strings.disclaimer || '') + (s.meta ? ' · ' + s.meta : '');
                    target.appendChild(meta);
                }
            };

            var poll = function(started) {
                if (Date.now() - started > POLL_MAX_MS) {
                    render(state, true);
                    return;
                }

                setTimeout(function() {
                    var sep = url.indexOf('?') === -1 ? '?' : '&';
                    fetch(url + sep + 'sesskey=' + encodeURIComponent(sesskey), {credentials: 'same-origin'})
                        .then(function(response) {
                            return response.json();
                        })
                        .then(function(response) {
                            if (response && response.success) {
                                state = response;
                                render(state, false);
                            }
                            if (state.state === 'pending') {
                                poll(started);
                            }
                        })
                        .catch(function() {
                            // Network hiccup or session ended: try again until the time is up.
                            poll(started);
                        });
                }, POLL_INTERVAL_MS);
            };

            render(state, false);
            if (state.state === 'pending') {
                poll(Date.now());
            }
        }
    };
});
