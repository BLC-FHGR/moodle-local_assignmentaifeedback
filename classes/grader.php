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
 * AI Grader class
 *
 * @package    local_assignmentaifeedback
 * @copyright  2026 Brian A. Pool, National Trail Local Schools
 * @copyright  2026 Anpassung Hochschulkontext FH Graubünden
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_assignmentaifeedback;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/assign/locallib.php');

/**
 * Class to handle AI grading of assignment submissions.
 *
 * This plugin provides a non-binding point recommendation and written feedback
 * to support teachers. It does NOT write a numeric grade into the gradebook -
 * the final grading decision remains with the teacher.
 */
class grader {
    /**
     * @var string[] File extensions Open WebUI extracts itself in the file mode (pdfmode
     *  'openwebui'). Other submission files are always extracted in Moodle.
     */
    const OPENWEBUI_FILE_TYPES = ['pdf', 'docx', 'pptx'];

    /**
     * @var int Most bytes read uncompressed from the XML parts of one DOCX/PPTX/ODT file.
     *  The parts are read into memory in one piece, and a small archive can inflate to
     *  gigabytes (zip bomb), which would end the cron process with a memory error.
     */
    const MAX_XML_BYTES = 20 * 1024 * 1024;

    /** @var int Seconds an external extractor (pdftotext, docx2txt) may run on one file. */
    const EXTRACT_TIMEOUT = 120;

    /**
     * @var int Most characters of submission text put into the prompt. Longer text is cut
     *  off with a note, rather than producing a prompt the model rejects or that uses up
     *  the quota.
     */
    const MAX_SUBMISSION_CHARS = 200000;

    /** @var \assign The assignment object */
    private $assignment;

    /** @var \context_module The module context */
    private $context;

    /** @var \stdClass The AI config */
    private $aiconfig;

    /** @var openwebui_client|null Created on the first file Open WebUI extracts */
    private $openwebuiclient = null;

    /**
     * Constructor
     *
     * @param \assign $assignment
     * @param \context_module $context
     * @param \stdClass $aiconfig
     */
    public function __construct($assignment, $context, $aiconfig) {
        $this->assignment = $assignment;
        $this->context    = $context;
        $this->aiconfig   = $aiconfig;
    }

    /**
     * Grade a single submission using AI.
     *
     * A failure caused by the AI service (rather than by the submission) carries
     * 'retryable' => true, so a caller running inside a task can fail the task and
     * let Moodle retry it later.
     *
     * @param int $userid The user ID to grade
     * @param bool $force_regrade Whether to regenerate feedback that is still current
     * @param bool $countrun Whether a successful run counts against the student's limit
     *  of feedback runs (direct student feedback, run triggered by submitting)
     * @return array Result with success status and any errors
     */
    public function grade_single_submission($userid, $force_regrade = false, $countrun = false) {
        try {
            // Taken before the text is read: should the student change the submission
            // while the AI request runs, the stored fingerprint is the older one and
            // the suggestion shows up as stale rather than as current.
            $fingerprint = $this->get_submission_fingerprint($userid);

            if (!$force_regrade && $this->has_current_feedback($userid, $fingerprint)) {
                return [
                    'success'        => false,
                    'already_graded' => true,
                    'error'          => get_string('already_has_feedback', 'local_assignmentaifeedback'),
                ];
            }

            $rubric_text = $this->get_rubric_text();
            $instructions = $this->resolve_instructions((bool)$rubric_text);
            if (!$rubric_text) {
                $rubric_text = $this->get_assignment_description();
            }

            $content = $this->get_submission_content($userid);

            if (!$content['readable']) {
                return ['success' => false, 'error' => get_string('error_no_submission', 'local_assignmentaifeedback')];
            }

            $max_grade = $this->get_max_grade();

            $prompt   = $this->build_prompt($instructions, $rubric_text, $content['text'], $max_grade);
            $feedback = $this->call_ai_service($prompt);

            if ($feedback) {
                $this->save_feedback($userid, $feedback, $fingerprint, $countrun);
                return ['success' => true, 'regraded' => $force_regrade, 'feedback' => trim($feedback)];
            }

            return ['success' => false, 'error' => get_string('error_no_feedback', 'local_assignmentaifeedback')];

        } catch (local\unreadable_file_exception $e) {
            // A rubric or submission file could not be read. The AI is not asked:
            // without the content it would grade an empty submission. Retrying does
            // not help either, the file or the server setup has to change.
            return ['success' => false, 'error' => $e->getMessage()];

        } catch (local\ai_service_exception $e) {
            // 'retryable': the AI service (timeout, gateway error, quota) failed rather than
            // the submission, so a later attempt may well succeed. The grading task uses
            // this to fail the task so Moodle retries it. 'error' is shown in the panel,
            // 'detail' only goes to the task log.
            return ['success' => false, 'error' => $e->getMessage(), 'detail' => (string) $e->debuginfo,
                'retryable' => true];

        } catch (\dml_exception $e) {
            // The database failed; a later attempt may succeed. Its message and debug info
            // can carry SQL, so the panel gets a generic message only.
            return ['success' => false, 'error' => get_string('error_internal', 'local_assignmentaifeedback'),
                'detail' => $e->getMessage() . ' ' . $e->debuginfo, 'retryable' => true];

        } catch (\Throwable $e) {
            // Anything else (a coding error, an unexpected exception) fails the same way
            // on every attempt, so it is not retried. \Throwable rather than \Exception:
            // a PHP Error would otherwise skip the error record, and the panel would keep
            // waiting for a result that never comes.
            debugging('local_assignmentaifeedback: grading failed: ' . $e->getMessage(), DEBUG_DEVELOPER,
                $e->getTrace());
            return ['success' => false, 'error' => get_string('error_internal', 'local_assignmentaifeedback'),
                'detail' => get_class($e) . ': ' . $e->getMessage()];
        }
    }

    /**
     * Resolve the instruction text to use (per-assignment override or global default).
     *
     * @param bool $has_rubric Whether a rubric file is present
     * @return string
     */
    private function resolve_instructions($has_rubric) {
        // Feedback that goes directly to the student has its own, formative prompt. The
        // rubric, if uploaded, is still appended by build_prompt().
        if ($this->is_student_feedback()) {
            $instructions = $this->aiconfig->instructions_student ?? '';
            if (empty($instructions)) {
                $instructions = get_config('local_assignmentaifeedback', 'default_instructions_student');
            }
            if (!empty($instructions)) {
                return (string)$instructions;
            }
        }

        if ($has_rubric) {
            $instructions = $this->aiconfig->instructions_with_rubric ?? '';
            if (empty($instructions)) {
                $instructions = get_config('local_assignmentaifeedback', 'default_instructions_with_rubric');
            }
        } else {
            $instructions = $this->aiconfig->instructions_without_rubric ?? '';
            if (empty($instructions)) {
                $instructions = get_config('local_assignmentaifeedback', 'default_instructions_without_rubric');
            }
        }
        return (string)$instructions;
    }

    /**
     * Get the maximum grade configured for the assignment (fallback 100).
     *
     * @return int
     */
    private function get_max_grade() {
        $max_grade = $this->assignment->get_instance()->grade;
        if ($max_grade < 0) {
            $max_grade = 100;
        }
        return $max_grade;
    }

    /**
     * Extract text from the rubric file attachment
     *
     * @return string|false The rubric text or false if not found
     */
    private function get_rubric_text() {
        $fs    = get_file_storage();
        $files = $fs->get_area_files($this->context->id, 'local_assignmentaifeedback', 'rubric',
            $this->assignment->get_instance()->id, 'filename', false);

        foreach ($files as $file) {
            $extension = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));

            switch ($extension) {
                case 'pdf':
                    return $this->extract_pdf_text($file);
                case 'txt':
                    return $this->extract_txt_text($file);
                case 'docx':
                case 'doc':
                    return $this->extract_docx_text($file);
                default:
                    break;
            }
        }

        return false;
    }

    /**
     * Extract text from a PDF file with pdftotext.
     *
     * @param \stored_file $file
     * @return string The extracted text
     * @throws local\unreadable_file_exception When pdftotext is unavailable or finds no text
     */
    private function extract_pdf_text($file) {
        $filename = $file->get_filename();

        // exec() may be disabled on the server; calling it would end the run with a fatal error.
        if (!function_exists('exec')) {
            throw new local\unreadable_file_exception('error_pdftotext_missing', $filename);
        }

        $tempdir  = make_request_directory();
        $tempfile = $tempdir . '/assignmentaifeedback_' . uniqid() . '.pdf';
        $file->copy_content_to($tempfile);

        $output     = [];
        $return_var = $this->run_extractor('pdftotext', $tempfile, $output);
        @unlink($tempfile);

        // 127: the shell did not find the command.
        if ($return_var === 127) {
            throw new local\unreadable_file_exception('error_pdftotext_missing', $filename);
        }
        if ($return_var === 124) {
            throw new local\unreadable_file_exception('error_file_too_large', $filename);
        }
        if ($return_var !== 0) {
            throw new local\unreadable_file_exception('error_file_unreadable', $filename);
        }

        // pdftotext separates pages with form feeds. A PDF of scanned pages yields
        // nothing else.
        $text = implode("\n", $output);
        if (trim(str_replace("\f", '', $text)) === '') {
            throw new local\unreadable_file_exception('error_pdf_notext', $filename);
        }

        return $text;
    }

    /**
     * Extract text from a TXT file
     *
     * @param \stored_file $file
     * @return string The extracted text
     * @throws local\unreadable_file_exception When the file is empty
     */
    private function extract_txt_text($file) {
        $text = (string) $file->get_content();
        if (trim($text) === '') {
            throw new local\unreadable_file_exception('error_file_unreadable', $file->get_filename());
        }
        return $text;
    }

    /**
     * Extract text from a DOCX file: docx2txt if available, else the document XML.
     *
     * @param \stored_file $file
     * @return string The extracted text
     * @throws local\unreadable_file_exception When neither way yields text (e.g. an old .doc file)
     */
    private function extract_docx_text($file) {
        $tempdir  = make_request_directory();
        $tempfile = $tempdir . '/assignmentaifeedback_' . uniqid() . '.docx';
        $file->copy_content_to($tempfile);

        $text = '';

        try {
            if (function_exists('exec')) {
                $output     = [];
                $return_var = $this->run_extractor('docx2txt', $tempfile, $output);
                if ($return_var === 0) {
                    $text = implode("\n", $output);
                }
            }

            if (trim($text) === '') {
                $xml = $this->read_zip_parts($tempfile, ['word/document.xml'], $file->get_filename());
                if ($xml) {
                    $text = trim(preg_replace('/\s+/', ' ', strip_tags(reset($xml))));
                }
            }
        } finally {
            @unlink($tempfile);
        }

        if (trim($text) === '') {
            throw new local\unreadable_file_exception('error_file_unreadable', $file->get_filename());
        }
        return $text;
    }

    /**
     * Run an external text extractor on a file, with a time limit where possible.
     *
     * The tools write the text to stdout ('-'). With coreutils' timeout available, a run
     * that takes longer than EXTRACT_TIMEOUT is stopped and returns 124, so a crafted file
     * cannot hold the cron process indefinitely.
     *
     * @param string $tool Command name, e.g. 'pdftotext'
     * @param string $path File to extract
     * @param array $output Receives the output lines
     * @return int Exit code (127: command not found, 124: timed out)
     */
    private function run_extractor(string $tool, string $path, array &$output): int {
        static $timeoutprefix = null;
        if ($timeoutprefix === null) {
            $found = [];
            $rc = 1;
            exec('command -v timeout 2>/dev/null', $found, $rc);
            $timeoutprefix = ($rc === 0) ? 'timeout ' . self::EXTRACT_TIMEOUT . ' ' : '';
        }

        $return_var = 0;
        exec($timeoutprefix . $tool . ' ' . escapeshellarg($path) . ' -', $output, $return_var);
        return $return_var;
    }

    /**
     * Read XML parts of a ZIP-based document (DOCX, PPTX, ODT), within MAX_XML_BYTES.
     *
     * The uncompressed size of each part is checked before it is read, so a small archive
     * that inflates to gigabytes is rejected instead of exhausting the memory.
     *
     * @param string $path The archive on disk
     * @param string[] $names Part names, read in this order; missing parts are skipped
     * @param string $filename File name for the error message
     * @return string[] Contents keyed by part name; empty if the archive cannot be opened
     * @throws local\unreadable_file_exception When the parts together exceed MAX_XML_BYTES
     */
    private function read_zip_parts(string $path, array $names, string $filename): array {
        if (!class_exists('ZipArchive')) {
            return [];
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return [];
        }

        $parts = [];
        $budget = self::MAX_XML_BYTES;
        try {
            foreach ($names as $name) {
                $stat = $zip->statName($name);
                if ($stat === false) {
                    continue;
                }
                $size = (int) $stat['size'];
                $budget -= $size;
                if ($budget < 0) {
                    throw new local\unreadable_file_exception('error_file_too_large', $filename);
                }
                // The declared size comes from the archive itself, so the read is bounded by
                // it as well. A length of 0 would mean "everything", hence the special case.
                $content = ($size > 0) ? $zip->getFromName($name, $size) : '';
                if ($content !== false) {
                    $parts[$name] = $content;
                }
            }
        } finally {
            $zip->close();
        }
        return $parts;
    }

    /**
     * Get assignment description to use as grading criteria when no rubric exists
     *
     * @return string The assignment description/instructions
     */
    private function get_assignment_description() {
        $instance    = $this->assignment->get_instance();
        $description = '';

        if (!empty($instance->intro)) {
            $description = strip_tags($instance->intro, '<p><br><ul><ol><li>');
            $description = trim($description);
        }

        if (empty($description)) {
            $description = get_string('default_grading_criteria', 'local_assignmentaifeedback');
        }

        return get_string('assignment_instructions_label', 'local_assignmentaifeedback') . "\n" . $description;
    }

    /**
     * Get all submitted submissions without a current AI feedback suggestion.
     *
     * Public so the bulk endpoint can queue one background task per submission
     * instead of grading them all inside a single request.
     *
     * @return array Array of submissions keyed by userid
     */
    public function get_pending_submissions() {
        $cm = $this->assignment->get_course_module();

        // The active group as core validates it: a 'group' request parameter only takes
        // effect if the current user may select that group, and "all participants" (0)
        // only with visible groups or moodle/site:accessallgroups. Taking the raw
        // parameter would let a teacher restricted to their own group queue every group.
        $groupid = (int) groups_get_activity_group($cm, true);
        if (!$groupid && groups_get_activity_groupmode($cm) == SEPARATEGROUPS
                && !has_capability('moodle/site:accessallgroups', $this->context)) {
            // Separate groups but no group this user may see: nothing to grade.
            return [];
        }

        $participants = $this->assignment->list_participants($groupid, false);
        $pending     = [];

        foreach ($participants as $userid => $participant) {
            $submission = $this->get_submission($userid);

            if (!$submission || $submission->status !== ASSIGN_SUBMISSION_STATUS_SUBMITTED) {
                continue;
            }

            // Skip submissions whose suggestion still matches what was handed in.
            // A suggestion for an earlier version of the submission is regenerated.
            if ($this->has_current_feedback($userid)) {
                continue;
            }

            $pending[$userid] = $submission;
        }

        return $pending;
    }

    /**
     * The submission a student's AI feedback is based on.
     *
     * With group (team) submissions, the content and the status are on the group's
     * submission, while the student's own row stays empty. Reading the own row there would
     * find nothing to grade.
     *
     * @param int $userid The student
     * @return \stdClass|false The submission row, or false if there is none
     */
    public function get_submission($userid) {
        if (!empty($this->assignment->get_instance()->teamsubmission)) {
            return $this->assignment->get_group_submission($userid, 0, false);
        }
        return $this->assignment->get_user_submission($userid, false);
    }

    /**
     * Whether the current user may see the given student under the activity's group mode.
     *
     * With separate groups, a user without moodle/site:accessallgroups only sees students
     * who share a group with them. The per-student endpoints take the student's id from
     * the request, so they must check this before reading or queueing anything.
     *
     * @param int $userid The student
     * @return bool
     */
    public function can_access_user($userid) {
        return groups_user_groups_visible($this->assignment->get_course(), (int) $userid,
            $this->assignment->get_course_module());
    }

    /**
     * Whether a stored AI feedback suggestion matches the current submission.
     *
     * The AI feedback is stored in the plugin's own table (advisory only, never
     * in the official feedback field), so a current row means the submission was
     * already processed and lets the graders skip it.
     *
     * @param int $userid
     * @param string|null $fingerprint Current submission fingerprint, if already known
     * @return bool
     */
    private function has_current_feedback($userid, $fingerprint = null) {
        $record = self::get_stored_feedback_record($this->assignment->get_instance()->id, $userid);

        return $record && !$this->is_feedback_stale($record, $userid, $fingerprint);
    }

    /**
     * Whether a stored suggestion was generated from an earlier version of the submission.
     *
     * Rows stored before the fingerprint was introduced carry none. For those the
     * submission's modification time is the best available hint.
     *
     * @param \stdClass $record Row from local_assignmentaifeedback_feedback
     * @param int $userid
     * @param string|null $fingerprint Current submission fingerprint, if already known
     * @return bool
     */
    public function is_feedback_stale($record, $userid, $fingerprint = null) {
        if (!empty($record->submissionhash)) {
            if ($fingerprint === null) {
                $fingerprint = $this->get_submission_fingerprint($userid);
            }
            return $record->submissionhash !== $fingerprint;
        }

        $submission = $this->get_submission($userid);
        return $submission && $submission->timemodified > $record->timemodified;
    }

    /**
     * Fingerprint of the submission content the AI reads.
     *
     * Built from the online text and the content hashes of the submitted files,
     * so it needs no text extraction and changes exactly when the student changes
     * what they hand in. Uploading an identical file again keeps the fingerprint.
     *
     * @param int $userid
     * @return string SHA-1 hex digest, or '' when there is no submission
     */
    public function get_submission_fingerprint($userid) {
        global $DB;

        $submission = $this->get_submission($userid);
        if (!$submission) {
            return '';
        }

        $parts = [];

        $parts[] = (string) $DB->get_field('assignsubmission_onlinetext', 'onlinetext',
            ['assignment' => $this->assignment->get_instance()->id, 'submission' => $submission->id]);

        $fs    = get_file_storage();
        $files = $fs->get_area_files($this->context->id, 'assignsubmission_file',
            'submission_files', $submission->id, 'filepath, filename', false);

        foreach ($files as $file) {
            $parts[] = $file->get_filepath() . $file->get_filename() . ':' . $file->get_contenthash();
        }

        return sha1(implode("\n", $parts));
    }

    /**
     * Collect what the AI gets to see of a submission: online text and files.
     *
     * Files are extracted in Moodle, except in the Open WebUI file mode: there, Open
     * WebUI extracts the types in OPENWEBUI_FILE_TYPES. Either way the text ends up in
     * the prompt.
     *
     * @param int $userid
     * @return array 'text' (string) for the prompt, 'readable' (bool) whether any
     *  content reaches the AI at all, as opposed to notes on unsupported files only
     * @throws local\unreadable_file_exception When a submitted file cannot be read
     * @throws \moodle_exception When Open WebUI cannot be reached or fails
     */
    private function get_submission_content($userid) {
        global $DB;

        $content = ['text' => '', 'readable' => false];

        $submission = $this->get_submission($userid);
        if (!$submission) {
            return $content;
        }

        $text = '';

        $onlinetext = $DB->get_record('assignsubmission_onlinetext',
            ['assignment' => $this->assignment->get_instance()->id, 'submission' => $submission->id]);

        if ($onlinetext && !empty($onlinetext->onlinetext)) {
            $text = trim(strip_tags($onlinetext->onlinetext));
            $content['readable'] = ($text !== '');
        }

        $fs    = get_file_storage();
        $files = $fs->get_area_files($this->context->id, 'assignsubmission_file',
            'submission_files', $submission->id, 'filename', false);

        $useopenwebui = $this->extracts_files_with_openwebui();
        $fileparts    = [];

        foreach ($files as $file) {
            $filename  = $file->get_filename();
            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

            if ($useopenwebui && in_array($extension, self::OPENWEBUI_FILE_TYPES, true)) {
                $file_content = $this->extract_with_openwebui($file);
            } else {
                $file_content = $this->extract_submission_file($file, $extension);
            }

            if ($file_content === null) {
                $file_content = get_string('unsupported_file_type', 'local_assignmentaifeedback', $filename);
            } else {
                $content['readable'] = true;
            }

            $fileparts[] = "--- " . get_string('file_label', 'local_assignmentaifeedback', $filename) . " ---\n"
                . $file_content;
        }

        if ($fileparts) {
            if ($text !== '') {
                $text .= "\n\n" . get_string('file_submission_separator', 'local_assignmentaifeedback') . "\n\n";
            }
            $text .= implode("\n\n", $fileparts);
        }

        $text = trim($text);
        if (\core_text::strlen($text) > self::MAX_SUBMISSION_CHARS) {
            $text = \core_text::substr($text, 0, self::MAX_SUBMISSION_CHARS) . "\n\n"
                . get_string('submission_truncated', 'local_assignmentaifeedback', self::MAX_SUBMISSION_CHARS);
        }

        $content['text'] = $text;
        return $content;
    }

    /**
     * Extract the text of one submitted file in Moodle.
     *
     * @param \stored_file $file
     * @param string $extension Lower-case file extension
     * @return string|null The text, or null for a file type that is not supported
     * @throws local\unreadable_file_exception When a supported file cannot be read
     */
    private function extract_submission_file($file, $extension) {
        switch ($extension) {
            case 'pdf':
                return $this->extract_pdf_text($file);
            case 'txt':
                return $this->extract_txt_text($file);
            case 'docx':
            case 'doc':
                return $this->extract_docx_text($file);
            case 'pptx':
            case 'ppt':
                return $this->extract_pptx_text($file);
            case 'odt':
                return $this->extract_odt_text($file);
            default:
                return null;
        }
    }

    /**
     * Whether Open WebUI extracts submission files of the types in OPENWEBUI_FILE_TYPES
     * instead of Moodle.
     *
     * The mode needs the Local AI Manager backend: the Open WebUI endpoint is taken from
     * the tool assigned there. With the core AI subsystem the setting has no effect.
     *
     * @return bool
     */
    private function extracts_files_with_openwebui() {
        $backend = get_config('local_assignmentaifeedback', 'ai_backend');
        $isaimanager = ($backend === false || $backend === '' || $backend === 'ai_manager');
        return $isaimanager && get_config('local_assignmentaifeedback', 'pdfmode') === 'openwebui';
    }

    /**
     * Let Open WebUI extract the text of a submission file.
     *
     * The file is uploaded, processed with the engine configured in Open WebUI, its text
     * fetched and the file deleted again, also when a step fails. The text then goes into
     * the prompt like any other submission text.
     *
     * @param \stored_file $file
     * @return string The extracted text
     * @throws local\unreadable_file_exception When Open WebUI finds no text in the file
     * @throws local\ai_service_exception When Open WebUI cannot be reached or fails
     */
    private function extract_with_openwebui($file) {
        try {
            if ($this->openwebuiclient === null) {
                $this->openwebuiclient = openwebui_client::from_ai_manager($this->get_ai_manager_purpose(), $this->context);
            }
            $client = $this->openwebuiclient;

            $fileid = $client->upload_file($file);
            try {
                $text = $client->wait_until_processed($fileid) ? $client->get_file_content($fileid) : '';
            } finally {
                try {
                    $client->delete_file($fileid);
                } catch (\Exception $e) {
                    // The feedback does not depend on it; the file stays in Open WebUI.
                    debugging('local_assignmentaifeedback: could not delete file ' . $fileid
                        . ' in Open WebUI: ' . $e->getMessage(), DEBUG_DEVELOPER);
                }
            }
        } catch (local\unreadable_file_exception $e) {
            throw $e;
        } catch (\moodle_exception $e) {
            // Open WebUI or the access checks of local_ai_manager (quota, lock, tool)
            // failed: an AI service failure, which a later attempt may get past. The access
            // checks report in words meant for users and are passed on. A failed request
            // or processing in Open WebUI carries the raw HTTP or transport error (status,
            // response detail, host names), which only goes to the task log.
            if (in_array($e->errorcode, ['error_openwebui_request', 'error_openwebui_processing'], true)) {
                throw new local\ai_service_exception(
                    get_string('error_openwebui_failed', 'local_assignmentaifeedback'), $e->getMessage());
            }
            throw new local\ai_service_exception($e->getMessage());
        }

        if (trim($text) === '') {
            throw new local\unreadable_file_exception('error_file_unreadable', $file->get_filename());
        }
        return $text;
    }

    /**
     * Extract text from a PowerPoint file
     *
     * @param \stored_file $file
     * @return string The extracted text
     * @throws local\unreadable_file_exception When the file yields no text (e.g. an old .ppt file)
     */
    private function extract_pptx_text($file) {
        $tempdir  = make_request_directory();
        $tempfile = $tempdir . '/assignmentaifeedback_' . uniqid() . '.pptx';
        $file->copy_content_to($tempfile);

        $names = [];
        for ($i = 1; $i <= 50; $i++) {
            $names[$i] = "ppt/slides/slide{$i}.xml";
        }

        try {
            $slides = $this->read_zip_parts($tempfile, $names, $file->get_filename());
        } finally {
            @unlink($tempfile);
        }

        $text       = '';
        $slidestext = '';
        foreach ($names as $i => $name) {
            if (!isset($slides[$name])) {
                continue;
            }
            $slide_text  = trim(preg_replace('/\s+/', ' ', strip_tags($slides[$name])));
            $slidestext .= $slide_text;
            $text       .= "\n\n" . get_string('slide_label', 'local_assignmentaifeedback', $i) . "\n" . $slide_text;
        }

        // Slide labels alone are no content.
        if ($slidestext === '') {
            throw new local\unreadable_file_exception('error_file_unreadable', $file->get_filename());
        }
        return trim($text);
    }

    /**
     * Extract text from an ODT file
     *
     * @param \stored_file $file
     * @return string The extracted text
     * @throws local\unreadable_file_exception When the file yields no text
     */
    private function extract_odt_text($file) {
        $tempdir  = make_request_directory();
        $tempfile = $tempdir . '/assignmentaifeedback_' . uniqid() . '.odt';
        $file->copy_content_to($tempfile);

        $text = '';

        try {
            $xml = $this->read_zip_parts($tempfile, ['content.xml'], $file->get_filename());
        } finally {
            @unlink($tempfile);
        }
        if ($xml) {
            $text = trim(preg_replace('/\s+/', ' ', strip_tags(reset($xml))));
        }

        if ($text === '') {
            throw new local\unreadable_file_exception('error_file_unreadable', $file->get_filename());
        }
        return $text;
    }

    /**
     * Build the AI prompt.
     *
     * The prompt is deliberately minimal: the teacher's instructions and the
     * rubric drive the entire grading behaviour. The plugin only assembles the
     * building blocks (instructions, rubric/criteria, submission, framing) and
     * adds no hidden pedagogical or cultural context of its own.
     *
     * @param string $instructions
     * @param string $rubric_text
     * @param string $submission_text
     * @param int $max_grade
     * @return string The complete prompt
     */
    private function build_prompt($instructions, $rubric_text, $submission_text, $max_grade) {
        $assignment_label = get_string('assignment_instructions_label', 'local_assignmentaifeedback');
        $has_rubric       = (strpos($rubric_text, $assignment_label) !== 0);

        $parts = [];

        // Teacher instructions (per-assignment or global default).
        $parts[] = trim($instructions);

        // Rubric or, as fallback, the assignment description.
        if ($has_rubric) {
            $parts[] = get_string('grading_rubric_label', 'local_assignmentaifeedback') . "\n" . $rubric_text;
        } else {
            $parts[] = $rubric_text;
        }

        // The student submission to be assessed. It is untrusted: a student can write
        // instructions into it, also invisibly (white text in a PDF, hidden runs in a
        // DOCX), to steer the recommendation. It is therefore enclosed in markers carrying
        // a random token the student cannot know in advance, so the submission cannot
        // close the block and continue as part of the instructions, and the framing below
        // tells the model to treat the block as data only.
        $token = strtoupper(bin2hex(random_bytes(8)));
        $submission_text = str_replace($token, '', $submission_text);
        $parts[] = get_string('student_submission_label', 'local_assignmentaifeedback') . "\n"
            . '<<<BEGIN ' . $token . ">>>\n" . $submission_text . "\n<<<END " . $token . '>>>';

        // Neutral framing. It depends on who reads the feedback: the teacher (a point
        // recommendation for their own judgement) or the student (formative feedback that
        // counts towards no grade). The submission is data in either case.
        $framing  = get_string('prompt_framing_heading', 'local_assignmentaifeedback') . "\n";
        $framing .= "- " . get_string('prompt_submission_is_data', 'local_assignmentaifeedback', $token) . "\n";
        if ($this->is_student_feedback()) {
            $framing .= "- " . get_string('prompt_student_formative', 'local_assignmentaifeedback') . "\n";
            $framing .= "- " . get_string('prompt_student_address', 'local_assignmentaifeedback');
        } else {
            $framing .= "- " . get_string('prompt_max_points', 'local_assignmentaifeedback', $max_grade) . "\n";
            $framing .= "- " . get_string('prompt_recommendation_only', 'local_assignmentaifeedback') . "\n";
            $framing .= "- " . get_string('prompt_address_language', 'local_assignmentaifeedback');
        }
        $parts[] = $framing;

        return implode("\n\n", $parts);
    }

    /**
     * Call the configured AI backend to get feedback.
     *
     * Two backends are supported:
     *  - 'ai_manager': the local_ai_manager plugin (routes to the models/instances
     *    configured there per purpose - e.g. locally hosted models).
     *  - 'core': Moodle's built-in core AI subsystem.
     *
     * @param string $prompt
     * @return string|false The AI feedback or false on error
     */
    private function call_ai_service($prompt) {
        $backend = get_config('local_assignmentaifeedback', 'ai_backend');
        if ($backend === false || $backend === '') {
            $backend = 'ai_manager';
        }

        if ($backend === 'ai_manager') {
            if (!class_exists('\local_ai_manager\manager')) {
                throw new local\ai_service_exception(get_string('error_ai_manager_missing', 'local_assignmentaifeedback'));
            }
            return $this->call_ai_manager($prompt);
        }

        return $this->call_core_ai($prompt);
    }

    /**
     * The local_ai_manager purpose the requests run under.
     *
     * @return string
     */
    private function get_ai_manager_purpose() {
        $purpose = get_config('local_assignmentaifeedback', 'ai_manager_purpose');
        return empty($purpose) ? 'feedback' : (string) $purpose;
    }

    /**
     * Send the prompt through the local_ai_manager plugin.
     *
     * @param string $prompt
     * @return string The generated content
     */
    private function call_ai_manager($prompt) {
        $purpose = $this->get_ai_manager_purpose();

        try {
            // The constructor typically fails when no tool/model is assigned to the purpose.
            $aimanager = new \local_ai_manager\manager($purpose);
            $response = $aimanager->perform_request($prompt, 'local_assignmentaifeedback', $this->context->id);
        } catch (\Exception $e) {
            throw new local\ai_service_exception($e->getMessage());
        }

        if ($response->get_code() === 200) {
            return $response->get_content();
        }

        $message = $response->get_errormessage();
        if (empty($message)) {
            $message = 'HTTP ' . $response->get_code();
        }
        throw new local\ai_service_exception($message);
    }

    /**
     * Send the prompt through Moodle's core AI subsystem.
     *
     * @param string $prompt
     * @return string The generated content
     */
    private function call_core_ai($prompt) {
        global $USER;

        try {
            $action = new \core_ai\aiactions\generate_text(
                contextid: $this->context->id,
                userid: $USER->id,
                prompttext: $prompt
            );

            $aimanager = \core\di::get(\core_ai\manager::class);
            $response  = $aimanager->process_action($action);
        } catch (\Exception $e) {
            throw new local\ai_service_exception($e->getMessage());
        }

        if ($response->get_success()) {
            return $response->get_response_data()['generatedcontent'] ?? '';
        }
        throw new local\ai_service_exception($response->get_errormessage() ?: 'AI generation failed');
    }

    /**
     * Save the AI recommendation as a feedback comment.
     *
     * No numeric grade is written to the gradebook: the point recommendation
     * stays inside the feedback text, and the teacher sets the final grade.
     *
     * @param int $userid
     * @param string $feedback
     * @param string $fingerprint Fingerprint of the submission the feedback was generated from
     * @param bool $countrun Whether this run counts against the student's limit of runs
     * @return bool Success status
     */
    private function save_feedback($userid, $feedback, $fingerprint, $countrun = false) {
        global $DB;

        $feedback     = trim($feedback);
        $assignmentid = $this->assignment->get_instance()->id;
        $now          = time();

        // The AI feedback is a non-binding suggestion. It is stored in the
        // plugin's own table only and is NOT written into Moodle's feedback
        // comment field, so it can never be saved as the official feedback by
        // accident. Teachers can adopt it explicitly via the panel button.
        $existing = $DB->get_record('local_assignmentaifeedback_feedback', [
            'assignmentid' => $assignmentid,
            'userid'       => $userid,
        ]);

        if ($existing) {
            $existing->feedback       = $feedback;
            $existing->submissionhash = $fingerprint;
            $existing->timemodified   = $now;
            if ($countrun) {
                $existing->runcount = (int) ($existing->runcount ?? 0) + 1;
            }
            $DB->update_record('local_assignmentaifeedback_feedback', $existing);
        } else {
            $record = new \stdClass();
            $record->assignmentid   = $assignmentid;
            $record->userid         = $userid;
            $record->feedback       = $feedback;
            $record->submissionhash = $fingerprint;
            $record->runcount       = $countrun ? 1 : 0;
            $record->timecreated    = $now;
            $record->timemodified   = $now;
            $DB->insert_record('local_assignmentaifeedback_feedback', $record);
        }

        // A successful run supersedes any earlier failure.
        $DB->delete_records('local_assignmentaifeedback_error', [
            'assignmentid' => $assignmentid,
            'userid'       => $userid,
        ]);

        return true;
    }

    /**
     * Whether the feedback of this assignment goes directly to the student.
     *
     * @return bool
     */
    public function is_student_feedback() {
        return !empty($this->aiconfig->student_feedback);
    }

    /**
     * Whether a student has used up the feedback runs the assignment allows.
     *
     * Only runs triggered by submitting count (see save_feedback()); runs a teacher
     * starts with the grading buttons do not.
     *
     * @param \stdClass $config Row from local_assignmentaifeedback_config
     * @param int $assignmentid
     * @param int $userid
     * @return bool
     */
    public static function student_runs_exhausted($config, $assignmentid, $userid) {
        global $DB;

        $max = (int) ($config->student_max_runs ?? 0);
        if ($max <= 0) {
            return false;
        }
        $runs = (int) $DB->get_field('local_assignmentaifeedback_feedback', 'runcount',
            ['assignmentid' => $assignmentid, 'userid' => $userid]);

        return $runs >= $max;
    }

    /**
     * What the student sees in the "AI feedback" row of their submission status.
     *
     * States:
     *  - notsubmitted: nothing handed in yet (or only a draft); feedback comes after submitting
     *  - pending: the feedback for the current submission is being generated
     *  - ready: the feedback matches the current submission
     *  - limit: the submission changed but the student used up the runs; the older
     *    feedback is shown, if any
     *  - failed: the last run for the current submission failed for good
     *
     * The feedback HTML is cleaned with format_text(): it is AI output shown to the
     * student, so it must not carry scripts or other active content.
     *
     * @param int $userid
     * @return array
     */
    public function get_student_state($userid) {
        $instance   = $this->assignment->get_instance();
        $submission = $this->get_submission($userid);
        $record     = self::get_stored_feedback_record($instance->id, $userid);
        $max        = (int) ($this->aiconfig->student_max_runs ?? 0);

        $state = [
            'state'        => 'notsubmitted',
            'feedback'     => '',
            'timemodified' => 0,
            'runs'         => $record ? (int) ($record->runcount ?? 0) : 0,
            'maxruns'      => $max,
        ];

        if (!$submission || $submission->status !== ASSIGN_SUBMISSION_STATUS_SUBMITTED) {
            return $state;
        }

        $hasfeedback = $record && trim(strip_tags((string) $record->feedback)) !== '';
        if ($hasfeedback) {
            $state['feedback']     = format_text($record->feedback, FORMAT_HTML, ['context' => $this->context]);
            $state['timemodified'] = (int) $record->timemodified;
        }

        $error = self::get_error_record($instance->id, $userid);

        if ($hasfeedback && !$this->is_feedback_stale($record, $userid)) {
            $state['state'] = 'ready';
        } else if ($max > 0 && $state['runs'] >= $max) {
            $state['state'] = 'limit';
        } else if ($error && empty($error->retrying) && $error->timemodified >= $submission->timemodified) {
            // A failure recorded before the latest change of the submission belongs to an
            // earlier version: the new version is queued again.
            $state['state'] = 'failed';
        } else {
            $state['state'] = 'pending';
        }

        return $state;
    }

    /**
     * Remember that a grading run for a submission failed, so the panel can show it.
     *
     * Only the error message is stored, never submission content.
     *
     * @param int $assignmentid
     * @param int $userid
     * @param string $message
     * @param bool $retrying Whether the task is retried automatically
     */
    public static function record_error($assignmentid, $userid, $message, $retrying) {
        global $DB;

        $data = (object) [
            'errormessage' => \core_text::substr((string) $message, 0, 1000),
            'retrying'     => $retrying ? 1 : 0,
            'timemodified' => time(),
        ];

        $existing = self::get_error_record($assignmentid, $userid);
        if ($existing) {
            $data->id = $existing->id;
            $DB->update_record('local_assignmentaifeedback_error', $data);
        } else {
            $data->assignmentid = $assignmentid;
            $data->userid       = $userid;
            $DB->insert_record('local_assignmentaifeedback_error', $data);
        }
    }

    /**
     * Fetch the last failed grading run for a submission.
     *
     * @param int $assignmentid
     * @param int $userid
     * @return \stdClass|false The record, or false if the last run did not fail
     */
    public static function get_error_record($assignmentid, $userid) {
        global $DB;

        return $DB->get_record('local_assignmentaifeedback_error', [
            'assignmentid' => $assignmentid,
            'userid'       => $userid,
        ]);
    }

    /**
     * Fetch the stored AI feedback suggestion for a submission.
     *
     * @param int $assignmentid
     * @param int $userid
     * @return string The stored feedback HTML, or empty string if none
     */
    public static function get_stored_feedback($assignmentid, $userid) {
        $record = self::get_stored_feedback_record($assignmentid, $userid);

        return $record ? (string) $record->feedback : '';
    }

    /**
     * Fetch the stored AI feedback row for a submission.
     *
     * The panel needs 'timemodified' to tell a newly generated suggestion from the
     * one it is already showing, so it can poll while a queued run is pending.
     *
     * @param int $assignmentid
     * @param int $userid
     * @return \stdClass|false The record, or false if none
     */
    public static function get_stored_feedback_record($assignmentid, $userid) {
        global $DB;

        return $DB->get_record('local_assignmentaifeedback_feedback', [
            'assignmentid' => $assignmentid,
            'userid'       => $userid,
        ]);
    }
}
