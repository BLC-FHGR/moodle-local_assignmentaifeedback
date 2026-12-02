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
 * External service for grading single submission
 *
 * @package    local_assignmentaifeedback
 * @copyright  2025 Brian A. Pool, National Trail Local Schools
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_assignmentaifeedback\external;

use external_api;
use external_function_parameters;
use external_value;
use external_single_structure;
use context_module;
use assign;

defined('MOODLE_INTERNAL') || die();

// This file is pulled in by the class autoloader, which includes it from inside
// core_component::classloader() - a method, so the file scope here is NOT the
// global scope. $CFG therefore has to be imported explicitly; without it the
// requires below resolve to '/externallib.php' and abort with
// "Failed opening required".
global $CFG;

require_once($CFG->libdir . '/externallib.php');
require_once($CFG->dirroot . '/mod/assign/locallib.php');

/**
 * External service for single submission grading
 */
class grade_single extends external_api {

    /**
     * Returns description of method parameters
     *
     * @return external_function_parameters
     */
    public static function execute_parameters() {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module ID'),
            'userid' => new external_value(PARAM_INT, 'User ID of the student'),
            'forceregrade' => new external_value(PARAM_BOOL,
                'Whether to regenerate feedback that already exists', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Grade a single submission
     *
     * @param int $cmid Course module ID
     * @param int $userid User ID
     * @param bool $forceregrade Whether to regenerate feedback that already exists
     * @return array Result with success status and error message if any
     */
    public static function execute($cmid, $userid, $forceregrade = false) {
        global $DB, $USER;

        // Validate parameters.
        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'userid' => $userid,
            'forceregrade' => $forceregrade,
        ]);

        // Get course module and verify it exists.
        $cm = get_coursemodule_from_id('assign', $params['cmid'], 0, false, MUST_EXIST);
        $course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
        $context = context_module::instance($cm->id);

        // Validate context.
        self::validate_context($context);

        // Check capability.
        require_capability('local/assignmentaifeedback:grade', $context);

        // Create assignment object.
        $assignment = new assign($context, $cm, $course);

        // Check if AI grading is enabled for this assignment.
        $aiconfig = $DB->get_record('local_assignmentaifeedback_config', ['assignmentid' => $assignment->get_instance()->id]);

        if (!$aiconfig || !$aiconfig->enabled) {
            return [
                'success' => false,
                'error' => get_string('assignmentaifeedback_disabled', 'local_assignmentaifeedback'),
            ];
        }

        // Queue the grading rather than performing it here: the AI request regularly
        // outlives the web server request timeout. The suggestion is fetched
        // afterwards, e.g. via the plugin's feedback panel.
        $assignmentid = $assignment->get_instance()->id;

        // With separate groups, only students in one of the caller's groups may be graded.
        $grader = new \local_assignmentaifeedback\grader($assignment, $context, $aiconfig);
        if (!$grader->can_access_user($params['userid'])) {
            return [
                'success' => false,
                'error'   => get_string('error_user_not_accessible', 'local_assignmentaifeedback'),
            ];
        }

        if (empty($params['forceregrade'])
                && \local_assignmentaifeedback\grader::get_stored_feedback_record($assignmentid, $params['userid'])) {
            return [
                'success'        => false,
                'already_graded' => true,
                'error'          => get_string('already_has_feedback', 'local_assignmentaifeedback'),
            ];
        }

        if (!$assignment->get_user_submission($params['userid'], false)) {
            return [
                'success' => false,
                'error'   => get_string('error_no_submission', 'local_assignmentaifeedback'),
            ];
        }

        $queued = \local_assignmentaifeedback\task\autograde_task::queue(
            $cm->id,
            $params['userid'],
            true,
            (bool) $params['forceregrade'],
            (int) $USER->id
        );

        return [
            'success'  => $queued,
            'queued'   => $queued,
            'regraded' => (bool) $params['forceregrade'],
            'error'    => $queued ? '' : get_string('error_queue_failed', 'local_assignmentaifeedback'),
        ];
    }

    /**
     * Returns description of method result value
     *
     * @return external_single_structure
     */
    public static function execute_returns() {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the operation was successful'),
            'error' => new external_value(PARAM_TEXT, 'Error message if any', VALUE_OPTIONAL),
            'feedback' => new external_value(PARAM_RAW, 'The generated feedback (HTML)', VALUE_OPTIONAL),
            'regraded' => new external_value(PARAM_BOOL, 'Whether this was a regrade', VALUE_OPTIONAL),
            'already_graded' => new external_value(PARAM_BOOL, 'Whether feedback already existed', VALUE_OPTIONAL),
            'queued' => new external_value(PARAM_BOOL,
                'Whether a background grading run was queued', VALUE_OPTIONAL),
        ]);
    }
}
