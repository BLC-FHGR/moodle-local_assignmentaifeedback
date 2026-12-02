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
 * AJAX endpoint: return the stored AI feedback suggestion for a submission.
 *
 * @package    local_assignmentaifeedback
 * @copyright  2026 Anpassung Hochschulkontext FH Graubünden
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/mod/assign/locallib.php');

$cmid   = required_param('id', PARAM_INT);
$userid = required_param('userid', PARAM_INT);

$cm      = get_coursemodule_from_id('assign', $cmid, 0, false, MUST_EXIST);
$course  = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$context = context_module::instance($cm->id);

require_login($course, true, $cm);
require_sesskey();
require_capability('local/assignmentaifeedback:grade', $context);

$assignment = new assign($context, $cm, $course);

$aiconfig = $DB->get_record('local_assignmentaifeedback_config', ['assignmentid' => $assignment->get_instance()->id]);
$grader = new \local_assignmentaifeedback\grader($assignment, $context, $aiconfig ?: new stdClass());

// The student comes from the request: with separate groups, only students in one of the
// teacher's groups may be looked at.
if (!$grader->can_access_user($userid)) {
    echo json_encode(['success' => false, 'error' => get_string('error_user_not_accessible', 'local_assignmentaifeedback')]);
    die();
}

$record = \local_assignmentaifeedback\grader::get_stored_feedback_record($assignment->get_instance()->id, $userid);

// Whether the suggestion was generated from an earlier version of the submission.
$stale = false;
if ($record) {
    $stale = $grader->is_feedback_stale($record, $userid);
}

// The last grading run, if it failed. A successful run removes it.
$error = \local_assignmentaifeedback\grader::get_error_record($assignment->get_instance()->id, $userid);

// The suggestion is model output, and the model reads the student's submission: a
// submission can make it emit arbitrary HTML, including scripts. The panel inserts the
// feedback as HTML in the teacher's session, so it is cleaned here (HTMLPurifier through
// format_text(), which keeps the headings and tables the panel styles) and never sent raw.
$feedback = '';
if ($record && (string) $record->feedback !== '') {
    $feedback = format_text((string) $record->feedback, FORMAT_HTML, ['context' => $context]);
}

echo json_encode([
    'success'      => true,
    'feedback'     => $feedback,
    'timemodified' => $record ? (int) $record->timemodified : 0,
    'stale'        => $stale,
    'error'        => $error ? (string) $error->errormessage : '',
    'errortime'    => $error ? (int) $error->timemodified : 0,
    'retrying'     => $error && !empty($error->retrying),
    // The assignment shows the feedback to the student directly.
    'studentvisible' => $aiconfig && !empty($aiconfig->student_feedback),
]);
die();
