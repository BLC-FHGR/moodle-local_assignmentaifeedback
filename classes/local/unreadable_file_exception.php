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
 * Exception for a rubric or submission file whose content could not be read.
 *
 * @package    local_assignmentaifeedback
 * @copyright  2026 Anpassung Hochschulkontext FH Graubünden
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_assignmentaifeedback\local;

defined('MOODLE_INTERNAL') || die();

/**
 * A rubric or submission file whose content could not be read.
 *
 * The grading run stops before the AI is asked: without the content the AI would
 * grade an empty submission. Retrying does not help, so the run is not retried.
 */
class unreadable_file_exception extends \moodle_exception {

    /**
     * Constructor.
     *
     * @param string $errorcode String identifier in local_assignmentaifeedback, taking the file name as {$a}
     * @param string $filename Name of the file that could not be read
     */
    public function __construct(string $errorcode, string $filename) {
        parent::__construct($errorcode, 'local_assignmentaifeedback', '', $filename);
    }
}
