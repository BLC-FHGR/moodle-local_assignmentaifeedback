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
 * Event observers for local_assignmentaifeedback.
 *
 * @package    local_assignmentaifeedback
 * @copyright  2026 Anpassung Hochschulkontext FH Graubünden
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        // Fires when a student submits an assignment for grading.
        'eventname' => '\mod_assign\event\assessable_submitted',
        'callback'  => '\local_assignmentaifeedback\observer::submission_submitted',
    ],
    [
        // An assignment was deleted: remove its suggestions, errors and configuration.
        'eventname' => '\core\event\course_module_deleted',
        'callback'  => '\local_assignmentaifeedback\observer::course_module_deleted',
    ],
    [
        // A course was deleted, which removes its activities without the event above.
        'eventname' => '\core\event\course_content_deleted',
        'callback'  => '\local_assignmentaifeedback\observer::course_content_deleted',
    ],
];
