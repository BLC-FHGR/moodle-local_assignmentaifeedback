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
 * Event observer for local_assignmentaifeedback
 *
 * @package    local_assignmentaifeedback
 * @copyright  2025 Brian A. Pool, National Trail Local Schools
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_assignmentaifeedback;

defined('MOODLE_INTERNAL') || die();

/**
 * Event observer class
 */
class observer {

    /**
     * Handle an assignment submission: if auto-grading is enabled for the
     * assignment, queue a background (ad-hoc) task that generates the AI
     * feedback suggestion. The AI call itself never runs inside this event
     * (it must not block or slow down the student's submission).
     *
     * @param \mod_assign\event\assessable_submitted $event
     */
    public static function submission_submitted(\core\event\base $event) {
        global $CFG, $DB;

        try {
            $context = $event->get_context();
            if (!$context || $context->contextlevel != CONTEXT_MODULE) {
                return;
            }
            $cmid = $context->instanceid;

            $cm = get_coursemodule_from_id('assign', $cmid, 0, false, IGNORE_MISSING);
            if (!$cm) {
                return;
            }

            $config = $DB->get_record('local_assignmentaifeedback_config', ['assignmentid' => $cm->instance]);
            // Direct student feedback always runs on submission, also without the
            // "grade automatically" flag: the student waits for it.
            if (!$config || empty($config->enabled)
                    || (empty($config->auto_grade) && empty($config->student_feedback))) {
                return;
            }

            // The student who owns the submission (relateduserid when a teacher
            // submits on behalf, otherwise the acting user).
            $userid = !empty($event->relateduserid) ? $event->relateduserid : $event->userid;
            if (empty($userid)) {
                return;
            }

            // A group (team) submission belongs to the whole group: its row carries no
            // user, and the event names whoever pressed the button. Every member gets the
            // suggestion (and, with direct feedback, sees it), so a run is queued for each.
            $userids = [(int) $userid];
            $submission = $DB->get_record('assign_submission', ['id' => $event->objectid], 'id, userid, groupid');
            if ($submission && empty($submission->userid)) {
                require_once($CFG->dirroot . '/mod/assign/locallib.php');
                $assign = new \assign($context, $cm, null);
                $members = $assign->get_submission_group_members((int) $submission->groupid, true);
                $userids = array_map(function($member) {
                    return (int) $member->id;
                }, $members);
            }

            foreach ($userids as $memberid) {
                // The student used up the feedback runs this assignment allows. The task
                // checks again, this only spares queueing a run that would be skipped.
                if (!empty($config->student_feedback)
                        && \local_assignmentaifeedback\grader::student_runs_exhausted($config, $cm->instance, $memberid)) {
                    continue;
                }

                \local_assignmentaifeedback\task\autograde_task::queue($cmid, $memberid);
            }

        } catch (\Throwable $e) {
            // Never let AI grading interfere with the submission itself.
            debugging('local_assignmentaifeedback submission observer error: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /** @var string[] Tables keyed by assignmentid; all of them are removed with the assignment. */
    private const ASSIGNMENT_TABLES = [
        'local_assignmentaifeedback_feedback',
        'local_assignmentaifeedback_error',
        'local_assignmentaifeedback_config',
    ];

    /**
     * Remove the plugin's rows of a deleted assignment.
     *
     * The stored suggestions are student data. Left behind, they can no longer be found
     * by the privacy provider (which reaches them through course_modules), so they could
     * neither be exported nor deleted on request.
     *
     * @param \core\event\course_module_deleted $event
     */
    public static function course_module_deleted(\core\event\base $event) {
        global $DB;

        if (($event->other['modulename'] ?? '') !== 'assign' || empty($event->other['instanceid'])) {
            return;
        }
        foreach (self::ASSIGNMENT_TABLES as $table) {
            $DB->delete_records($table, ['assignmentid' => (int) $event->other['instanceid']]);
        }
    }

    /**
     * Remove the plugin's rows of assignments that no longer exist, after a course was emptied.
     *
     * Deleting a course removes its activities without a course_module_deleted event per
     * activity, so the rows are swept by the assignments that are gone instead. This also
     * removes rows left behind before this observer existed.
     *
     * @param \core\event\course_content_deleted $event
     */
    public static function course_content_deleted(\core\event\base $event) {
        global $DB;

        // $table is one of the constants above, never input.
        foreach (self::ASSIGNMENT_TABLES as $table) {
            $DB->delete_records_select($table,
                "NOT EXISTS (SELECT 1 FROM {assign} a WHERE a.id = {{$table}}.assignmentid)");
        }
    }
}
