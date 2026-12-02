<?php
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
 * Ad-hoc task: generate an AI feedback suggestion for a submission in the background.
 *
 * @package    local_assignmentaifeedback
 * @copyright  2026 Anpassung Hochschulkontext FH Graubünden
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_assignmentaifeedback\task;

defined('MOODLE_INTERNAL') || die();

/**
 * Background grading task.
 */
class autograde_task extends \core\task\adhoc_task {

    /**
     * @return string
     */
    public function get_name() {
        return get_string('task_autograde', 'local_assignmentaifeedback');
    }

    /**
     * Queue a grading run for one submission.
     *
     * Used by the event observer (automatic grading) and by the grading buttons,
     * which do not perform the AI request in the web request itself: it can take
     * minutes, which would hold a web server process and run into the web server
     * request timeout.
     *
     * @param int $cmid Course module ID of the assignment
     * @param int $userid The student whose submission is graded
     * @param bool $manual True for a teacher-triggered run: it ignores the
     *  per-assignment "grade automatically on submission" flag and runs under the
     *  triggering teacher's account
     * @param bool $forceregrade Whether to replace feedback that already exists
     * @param int $graderid Account the AI request runs under; 0 resolves the
     *  configured service account
     * @return bool Whether the task was queued
     */
    public static function queue(int $cmid, int $userid, bool $manual = false,
            bool $forceregrade = false, int $graderid = 0): bool {
        $task = new self();
        $task->set_custom_data((object) [
            'cmid'         => $cmid,
            'userid'       => $userid,
            'manual'       => $manual ? 1 : 0,
            'forceregrade' => $forceregrade ? 1 : 0,
            'graderid'     => $graderid,
        ]);

        // Dedupe identical tasks that are still waiting: they read the submission
        // when they run, so they will pick up this change too. A task that already
        // started is not a duplicate, it may be grading the previous version of the
        // submission. core's own check (second argument of queue_adhoc_task()) also
        // matches running tasks, so it would swallow this run. A regrade carries
        // different custom data and is never swallowed by a pending plain run.
        if (self::is_waiting($task)) {
            return true;
        }
        return (bool) \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Whether an identical task is queued and has not started yet.
     *
     * @param self $task
     * @return bool
     */
    private static function is_waiting(self $task): bool {
        global $DB;

        $record = \core\task\manager::record_from_adhoc_task($task);
        // A task that used up its attempts stays in the table until core cleans it up,
        // but will never run again.
        $select = 'classname = :classname AND component = :component AND timestarted IS NULL'
            . ' AND (attemptsavailable > 0 OR attemptsavailable IS NULL) AND '
            . $DB->sql_compare_text('customdata', \core_text::strlen($record->customdata) + 1) . ' = :customdata';

        return $DB->record_exists_select('task_adhoc', $select, [
            'classname'  => $record->classname,
            'component'  => $record->component,
            'customdata' => $record->customdata,
        ]);
    }

    /**
     * Run the background grading.
     */
    public function execute() {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/mod/assign/locallib.php');

        $data = $this->get_custom_data();
        if (empty($data->cmid) || empty($data->userid)) {
            return;
        }

        $cm = get_coursemodule_from_id('assign', $data->cmid, 0, false, IGNORE_MISSING);
        // A deleted assignment keeps its row until the recycle bin or the deletion task
        // removes it, but it is no longer part of the course: \assign would fail with
        // "Invalid course module ID" and Moodle would retry the task again and again.
        if (!$cm || !empty($cm->deletioninprogress)) {
            if ($cm) {
                mtrace('local_assignmentaifeedback autograde: cmid=' . $cm->id
                    . ' is being deleted - skipped.');
            }
            return;
        }
        $course = $DB->get_record('course', ['id' => $cm->course]);
        if (!$course) {
            return;
        }
        $context = \context_module::instance($cm->id);

        $manual = !empty($data->manual);

        $config = $DB->get_record('local_assignmentaifeedback_config', ['assignmentid' => $cm->instance]);
        if (!$config || empty($config->enabled)) {
            return;
        }
        // The auto_grade flag only governs grading on submission. A run a teacher
        // triggered explicitly must go ahead regardless. Direct student feedback always
        // runs on submission.
        if (!$manual && empty($config->auto_grade) && empty($config->student_feedback)) {
            return;
        }

        // A run the student triggered by submitting counts against the runs the
        // assignment allows. Runs a teacher starts with the buttons do not.
        $countrun = !$manual && !empty($config->student_feedback);
        if ($countrun && \local_assignmentaifeedback\grader::student_runs_exhausted($config, $cm->instance, $data->userid)) {
            mtrace('local_assignmentaifeedback autograde: userid=' . $data->userid
                . ' used up the feedback runs of this assignment - skipped.');
            return;
        }

        // Resolve the user under which the AI request runs. This user needs the
        // ai_manager capability, confirmed AI usage and quota. A manual run carries
        // the teacher who triggered it, so capability and quota stay attributed to
        // the person who asked for the grading.
        $graderuser = self::resolve_grader_user($context, (int) ($data->graderid ?? 0));
        if (!$graderuser) {
            \local_assignmentaifeedback\grader::record_error($cm->instance, $data->userid,
                get_string('error_no_grader_account', 'local_assignmentaifeedback'), false);
            mtrace('local_assignmentaifeedback autograde: no valid grading account configured/found - skipped.');
            return;
        }

        // One run per submission at a time. Two runners could otherwise grade the same
        // submission at once (a manual regrade while the automatic run is still going, two
        // teachers clicking together): two AI requests, and the second insert of the
        // suggestion hits the unique index. A run that finds the lock taken fails and is
        // retried by Moodle later; by then a plain run finds the fresh suggestion and skips.
        $lockfactory = \core\lock\lock_config::get_lock_factory('local_assignmentaifeedback');
        $lock = $lockfactory->get_lock('grade_' . $cm->instance . '_' . (int) $data->userid, 5);
        if (!$lock) {
            mtrace('local_assignmentaifeedback autograde: userid=' . $data->userid
                . ' is being graded by another run - retried later.');
            throw new \moodle_exception('error_run_in_progress', 'local_assignmentaifeedback');
        }
        // A run that held the lock until now may have used up the student's last run.
        if ($countrun && \local_assignmentaifeedback\grader::student_runs_exhausted($config, $cm->instance, $data->userid)) {
            $lock->release();
            mtrace('local_assignmentaifeedback autograde: userid=' . $data->userid
                . ' used up the feedback runs of this assignment - skipped.');
            return;
        }

        // Run as that user (so capability/quota checks apply to a real account).
        self::setup_user($graderuser, $course);

        // A background request may legitimately take minutes: the site-wide
        // local_ai_manager timeout is dimensioned for interactive requests and
        // aborts long rubric prompts ("The API took too long to process your
        // request"). Raise it for this task only.
        $restoretimeout = \local_assignmentaifeedback\local\request_timeout::for_background();

        try {
            $assignment = new \assign($context, $cm, $course);
            $grader = new \local_assignmentaifeedback\grader($assignment, $context, $config);
            $result = $grader->grade_single_submission($data->userid, !empty($data->forceregrade), $countrun);

            if (empty($result['success'])) {
                $err = !empty($result['error']) ? $result['error'] : 'unknown error';
                // Technical details are kept out of the error record the panel shows and
                // only written to the task log, which site administrators can read.
                $logerr = $err . (!empty($result['detail']) ? ' [' . $result['detail'] . ']' : '');

                if (!empty($result['already_graded'])) {
                    mtrace('local_assignmentaifeedback autograde: userid=' . $data->userid . ' already has feedback - skipped.');
                } else if (!empty($result['retryable'])) {
                    // The AI service failed (timeout, gateway error, quota). Throwing
                    // makes Moodle mark the task as failed and retry it with its usual
                    // backoff, instead of silently dropping the submission: previously
                    // the task completed successfully here and the queued entry was
                    // deleted, so the suggestion was lost for good. Core decrements
                    // the attempts after this run, so 1 left means this was the last.
                    $retrying = $this->get_attempts_available() > 1;
                    \local_assignmentaifeedback\grader::record_error($cm->instance, $data->userid, $err, $retrying);
                    mtrace('local_assignmentaifeedback autograde: userid=' . $data->userid
                        . ($retrying ? ' failed, will be retried - ' : ' failed, no attempts left - ') . $logerr);
                    throw new \moodle_exception('error_autograde_failed', 'local_assignmentaifeedback', '', $err);
                } else {
                    // Nothing to retry (e.g. the submission carries no readable text).
                    \local_assignmentaifeedback\grader::record_error($cm->instance, $data->userid, $err, false);
                    mtrace('local_assignmentaifeedback autograde: userid=' . $data->userid . ' failed - ' . $logerr);
                }
            } else {
                mtrace('local_assignmentaifeedback autograde: userid=' . $data->userid . ' done.');
            }
        } finally {
            $restoretimeout();
            self::setup_user(null, null);
            $lock->release();
        }
    }

    /**
     * Set the current user for the duration of the task, tolerant to Moodle
     * versions (\core\cron::setup_user in 4.4+, global cron_setup_user before).
     *
     * @param \stdClass|null $user
     * @param \stdClass|null $course
     */
    private static function setup_user($user, $course) {
        if (class_exists('\\core\\cron') && method_exists('\\core\\cron', 'setup_user')) {
            \core\cron::setup_user($user, $course);
        } else if (function_exists('cron_setup_user')) {
            cron_setup_user($user, $course);
        }
    }

    /**
     * Resolve the account under which the AI request runs.
     *
     * @param \context_module $context
     * @param int $graderid Account requested by the caller, 0 for the service account
     * @return \stdClass|null
     */
    private static function resolve_grader_user(\context_module $context, int $graderid = 0) {
        // 0) Account handed over by the caller (the teacher who pressed the button).
        if ($graderid > 0) {
            $user = \core_user::get_user($graderid, '*', IGNORE_MISSING);
            if ($user && $user->confirmed && empty($user->deleted) && empty($user->suspended)
                    && has_capability('local/assignmentaifeedback:grade', $context, $user)) {
                return $user;
            }
            // Named but no longer usable: do not silently grade as someone else.
            return null;
        }

        // 1) Configured service account (username). There is deliberately no fallback to
        // a teacher of the course: the request would use up that person's AI quota and be
        // logged in local_ai_manager under their name, with the student's submission as
        // the prompt, although they never sent it. Without a service account the run
        // fails visibly (error_no_grader_account) instead.
        $username = trim((string) get_config('local_assignmentaifeedback', 'autograde_user'));
        if ($username === '') {
            return null;
        }
        $user = \core_user::get_user_by_username($username, '*', null, IGNORE_MISSING);
        if ($user && $user->confirmed && empty($user->deleted) && empty($user->suspended)) {
            return $user;
        }
        return null;
    }
}
