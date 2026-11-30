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
 * AJAX endpoint: the AI feedback on the current user's own submission.
 *
 * Used by the student view while the feedback is generated. It only ever returns
 * the feedback of the user who is logged in, and only on assignments that send the
 * feedback directly to the student.
 *
 * @package    local_assignmentaifeedback
 * @copyright  2026 Anpassung Hochschulkontext FH Graubünden
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/mod/assign/locallib.php');
require_once(__DIR__ . '/lib.php');

$cmid = required_param('id', PARAM_INT);

$cm      = get_coursemodule_from_id('assign', $cmid, 0, false, MUST_EXIST);
$course  = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$context = context_module::instance($cm->id);

require_login($course, true, $cm);
require_sesskey();
require_capability('local/assignmentaifeedback:viewownfeedback', $context);

$config = $DB->get_record('local_assignmentaifeedback_config', ['assignmentid' => $cm->instance]);
if (!$config || empty($config->enabled) || empty($config->student_feedback)) {
    echo json_encode(['success' => false]);
    die();
}

$assignment = new assign($context, $cm, $course);
$grader = new \local_assignmentaifeedback\grader($assignment, $context, $config);

echo json_encode(['success' => true] + local_assignmentaifeedback_student_state($grader, $USER->id));
die();
