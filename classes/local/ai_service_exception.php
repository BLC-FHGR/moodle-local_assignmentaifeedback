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
 * Exception for a failure of the AI service or of Open WebUI.
 *
 * @package    local_assignmentaifeedback
 * @copyright  2026 Anpassung Hochschulkontext FH Graubünden
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_assignmentaifeedback\local;

defined('MOODLE_INTERNAL') || die();

/**
 * The AI service or Open WebUI failed: timeout, gateway error, quota, missing tool.
 *
 * Unlike a failure caused by the submission or by the code, a later attempt may well
 * succeed, so the grading task is retried for this exception only.
 */
class ai_service_exception extends \moodle_exception {

    /**
     * Constructor.
     *
     * @param string $message What the service reported, fit to show to the teacher
     * @param string $detail Technical details (HTTP responses, transport errors) for the
     *  task log only; they can name internal hosts and are never shown in the panel
     */
    public function __construct(string $message, string $detail = '') {
        parent::__construct('ai_error', 'local_assignmentaifeedback', '', $message, $detail);
    }
}
