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
 * Library functions for local_assignmentaifeedback
 *
 * @package    local_assignmentaifeedback
 * @copyright  2026 Brian A. Pool, National Trail Local Schools
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Hook to extend the course module settings form (assignment settings)
 *
 * @param object $formwrapper The moodleform_mod instance
 * @param object $mform The MoodleQuickForm instance
 */
function local_assignmentaifeedback_coursemodule_standard_elements($formwrapper, $mform) {
    global $DB, $PAGE;
    
    $current = $formwrapper->get_current();

    // Only for assignment module
    if (!isset($current->modulename) || $current->modulename !== 'assign') {
        return;
    }

    // Editing the AI settings needs its own capability: being allowed to grade with the AI
    // does not imply being allowed to switch it on or to rewrite the prompt. get_context()
    // is the course context while the assignment is being created and the module context
    // afterwards; the capability is inherited down from category and course either way.
    if (!has_capability('local/assignmentaifeedback:configure', $formwrapper->get_context())) {
        return;
    }

    // Get existing config if editing
    $update = optional_param('update', 0, PARAM_INT);
    $aiconfig = null;
    
    if ($update) {
        $cm = get_coursemodule_from_id('assign', $update);
        if ($cm) {
            $aiconfig = $DB->get_record('local_assignmentaifeedback_config', ['assignmentid' => $cm->instance]);
        }
    }
    
    // Add AI Grading section
    $mform->addElement('header', 'assignmentaifeedback_header', get_string('assignmentaifeedback', 'local_assignmentaifeedback'));
    
    // Add warning message
    $mform->addElement('static', 'assignmentaifeedback_warning', '', get_string('assignmentaifeedback_warning_text', 'local_assignmentaifeedback'));
        
    // Enable AI grading checkbox
    $mform->addElement('advcheckbox', 'assignmentaifeedback_enabled', get_string('assignmentaifeedback', 'local_assignmentaifeedback'));
    $mform->addHelpButton('assignmentaifeedback_enabled', 'assignmentaifeedback', 'local_assignmentaifeedback');
    if ($aiconfig) {
        $mform->setDefault('assignmentaifeedback_enabled', $aiconfig->enabled);
    }

    // Automatically grade on submission (opt-in, runs asynchronously via cron).
    $mform->addElement('advcheckbox', 'assignmentaifeedback_auto_grade', get_string('assignmentaifeedback_auto_grade', 'local_assignmentaifeedback'));
    $mform->addHelpButton('assignmentaifeedback_auto_grade', 'assignmentaifeedback_auto_grade', 'local_assignmentaifeedback');
    $mform->setType('assignmentaifeedback_auto_grade', PARAM_INT);
    $mform->disabledIf('assignmentaifeedback_auto_grade', 'assignmentaifeedback_enabled');
    if ($aiconfig && isset($aiconfig->auto_grade)) {
        $mform->setDefault('assignmentaifeedback_auto_grade', $aiconfig->auto_grade);
    }

    // AI instructions WITH rubric - full Moodle editor
    $mform->addElement('editor', 'assignmentaifeedback_instructions_with_rubric_editor',
        get_string('assignmentaifeedback_instructions_with_rubric_field', 'local_assignmentaifeedback'),
        ['rows' => 8],
        ['maxfiles' => 0, 'context' => \context_system::instance()]);
    $mform->addHelpButton('assignmentaifeedback_instructions_with_rubric_editor', 'assignmentaifeedback_instructions_with_rubric_field', 'local_assignmentaifeedback');
    $mform->disabledIf('assignmentaifeedback_instructions_with_rubric_editor', 'assignmentaifeedback_enabled');
    if ($aiconfig && !empty($aiconfig->instructions_with_rubric)) {
        $mform->setDefault('assignmentaifeedback_instructions_with_rubric_editor', [
            'text'   => $aiconfig->instructions_with_rubric,
            'format' => FORMAT_HTML,
        ]);
    } else {
        $default = get_config('local_assignmentaifeedback', 'default_instructions_with_rubric');
        $mform->setDefault('assignmentaifeedback_instructions_with_rubric_editor', [
            'text'   => (string)$default,
            'format' => FORMAT_HTML,
        ]);
    }
    
    // AI instructions WITHOUT rubric - full Moodle editor
    $mform->addElement('editor', 'assignmentaifeedback_instructions_without_rubric_editor',
        get_string('assignmentaifeedback_instructions_without_rubric_field', 'local_assignmentaifeedback'),
        ['rows' => 8],
        ['maxfiles' => 0, 'context' => \context_system::instance()]);
    $mform->addHelpButton('assignmentaifeedback_instructions_without_rubric_editor', 'assignmentaifeedback_instructions_without_rubric_field', 'local_assignmentaifeedback');
    $mform->disabledIf('assignmentaifeedback_instructions_without_rubric_editor', 'assignmentaifeedback_enabled');
    if ($aiconfig && !empty($aiconfig->instructions_without_rubric)) {
        $mform->setDefault('assignmentaifeedback_instructions_without_rubric_editor', [
            'text'   => $aiconfig->instructions_without_rubric,
            'format' => FORMAT_HTML,
        ]);
    } else {
        $default = get_config('local_assignmentaifeedback', 'default_instructions_without_rubric');
        $mform->setDefault('assignmentaifeedback_instructions_without_rubric_editor', [
            'text'   => (string)$default,
            'format' => FORMAT_HTML,
        ]);
    }
    
    // Direct feedback to students (formative use): the feedback is generated on every
    // submission and shown to the student below the submission status.
    $mform->addElement('advcheckbox', 'assignmentaifeedback_student_feedback',
        get_string('assignmentaifeedback_student_feedback', 'local_assignmentaifeedback'));
    $mform->addHelpButton('assignmentaifeedback_student_feedback', 'assignmentaifeedback_student_feedback',
        'local_assignmentaifeedback');
    $mform->setType('assignmentaifeedback_student_feedback', PARAM_INT);
    $mform->disabledIf('assignmentaifeedback_student_feedback', 'assignmentaifeedback_enabled');
    if ($aiconfig && isset($aiconfig->student_feedback)) {
        $mform->setDefault('assignmentaifeedback_student_feedback', $aiconfig->student_feedback);
    }

    // AI instructions for the direct student feedback - full Moodle editor.
    $mform->addElement('editor', 'assignmentaifeedback_instructions_student_editor',
        get_string('assignmentaifeedback_instructions_student_field', 'local_assignmentaifeedback'),
        ['rows' => 8],
        ['maxfiles' => 0, 'context' => \context_system::instance()]);
    $mform->addHelpButton('assignmentaifeedback_instructions_student_editor',
        'assignmentaifeedback_instructions_student_field', 'local_assignmentaifeedback');
    $mform->disabledIf('assignmentaifeedback_instructions_student_editor', 'assignmentaifeedback_enabled');
    $mform->hideIf('assignmentaifeedback_instructions_student_editor', 'assignmentaifeedback_student_feedback', 'notchecked');
    if ($aiconfig && !empty($aiconfig->instructions_student)) {
        $mform->setDefault('assignmentaifeedback_instructions_student_editor', [
            'text'   => $aiconfig->instructions_student,
            'format' => FORMAT_HTML,
        ]);
    } else {
        $default = get_config('local_assignmentaifeedback', 'default_instructions_student');
        $mform->setDefault('assignmentaifeedback_instructions_student_editor', [
            'text'   => (string)$default,
            'format' => FORMAT_HTML,
        ]);
    }

    // Maximum number of feedback runs per student.
    $maxrunsoptions = [0 => get_string('student_max_runs_unlimited', 'local_assignmentaifeedback')];
    foreach ([1, 2, 3, 5, 10, 20] as $runs) {
        $maxrunsoptions[$runs] = $runs;
    }
    $mform->addElement('select', 'assignmentaifeedback_student_max_runs',
        get_string('assignmentaifeedback_student_max_runs', 'local_assignmentaifeedback'), $maxrunsoptions);
    $mform->addHelpButton('assignmentaifeedback_student_max_runs', 'assignmentaifeedback_student_max_runs',
        'local_assignmentaifeedback');
    $mform->setType('assignmentaifeedback_student_max_runs', PARAM_INT);
    $mform->disabledIf('assignmentaifeedback_student_max_runs', 'assignmentaifeedback_enabled');
    $mform->hideIf('assignmentaifeedback_student_max_runs', 'assignmentaifeedback_student_feedback', 'notchecked');
    $mform->setDefault('assignmentaifeedback_student_max_runs',
        ($aiconfig && isset($aiconfig->student_max_runs)) ? (int)$aiconfig->student_max_runs : 5);

    // Rubric file upload
    $mform->addElement('filemanager', 'assignmentaifeedback_rubric',
        get_string('assignmentaifeedback_rubric', 'local_assignmentaifeedback'), 
        null,
        array(
            'subdirs' => 0,
            'maxbytes' => 10485760, // 10MB
            'maxfiles' => 1,
            'accepted_types' => array('.pdf', '.txt', '.docx', '.doc')
        ));
    $mform->addHelpButton('assignmentaifeedback_rubric', 'assignmentaifeedback_rubric', 'local_assignmentaifeedback');
    $mform->disabledIf('assignmentaifeedback_rubric', 'assignmentaifeedback_enabled');
}

/**
 * Hook to populate form data when editing
 *
 * @param object $formwrapper
 */
function local_assignmentaifeedback_coursemodule_definition_after_data($formwrapper) {
    global $DB;
    
    $current = $formwrapper->get_current();
    
    // Only for assignment module
    if (!isset($current->modulename) || $current->modulename !== 'assign') {
        return;
    }
    
    // Only when editing existing assignment (not during initial creation)
    if (!isset($current->coursemodule) || !isset($current->instance) || empty($current->coursemodule) || $current->coursemodule <= 0) {
        return;
    }
    
    $assignmentid = $current->instance;
    $context = \context_module::instance($current->coursemodule);

    // The rubric filemanager only exists when the section above was rendered.
    if (!has_capability('local/assignmentaifeedback:configure', $context)) {
        return;
    }

    // Prepare the draft area
    $draftitemid = file_get_submitted_draft_itemid('assignmentaifeedback_rubric');
    
    file_prepare_draft_area(
        $draftitemid,
        $context->id,
        'local_assignmentaifeedback',
        'rubric',
        $assignmentid,
        array('subdirs' => 0, 'maxfiles' => 1, 'maxbytes' => 10485760)
    );
    
    // Load existing config data
    $config = $DB->get_record('local_assignmentaifeedback_config', ['assignmentid' => $assignmentid]);
    
    if ($config) {
        $formwrapper->set_data(array('assignmentaifeedback_rubric' => $draftitemid));
    }
}

/**
 * Hook to save AI grading configuration when assignment is saved
 *
 * @param object $data
 * @param object $course
 * @return object Modified data
 */
function local_assignmentaifeedback_coursemodule_edit_post_actions($data, $course) {
    global $DB;
    
    // Only process assignment module
    if ($data->modulename !== 'assign') {
        return $data;
    }
    
    // Get the assignment instance ID
    if (!isset($data->instance)) {
        return $data;
    }
    
    $assignmentid = $data->instance;

    // Without the capability the form section was never rendered, so none of the fields
    // below were submitted. Writing the record anyway would store enabled = 0 and empty
    // prompts -- every save of the assignment form by a teacher who may not configure the
    // AI would silently switch it off and discard the instructions. Leave the stored
    // configuration untouched instead.
    $context = !empty($data->coursemodule)
        ? context_module::instance($data->coursemodule)
        : context_course::instance($course->id);
    if (!has_capability('local/assignmentaifeedback:configure', $context)) {
        return $data;
    }

    // Check if config exists
    $config = $DB->get_record('local_assignmentaifeedback_config', ['assignmentid' => $assignmentid]);
    
    $record = new stdClass();
    $record->assignmentid = $assignmentid;
    $record->enabled = isset($data->assignmentaifeedback_enabled) ? $data->assignmentaifeedback_enabled : 0;
    $record->auto_grade = isset($data->assignmentaifeedback_auto_grade) ? $data->assignmentaifeedback_auto_grade : 0;

    // Editor elements submit as arrays with 'text' and 'format' keys.
    if (isset($data->assignmentaifeedback_instructions_with_rubric_editor)) {
        $record->instructions_with_rubric = is_array($data->assignmentaifeedback_instructions_with_rubric_editor)
            ? $data->assignmentaifeedback_instructions_with_rubric_editor['text']
            : $data->assignmentaifeedback_instructions_with_rubric_editor;
    } else {
        $record->instructions_with_rubric = '';
    }
    if (isset($data->assignmentaifeedback_instructions_without_rubric_editor)) {
        $record->instructions_without_rubric = is_array($data->assignmentaifeedback_instructions_without_rubric_editor)
            ? $data->assignmentaifeedback_instructions_without_rubric_editor['text']
            : $data->assignmentaifeedback_instructions_without_rubric_editor;
    } else {
        $record->instructions_without_rubric = '';
    }
    $record->student_feedback = !empty($data->assignmentaifeedback_student_feedback) ? 1 : 0;
    if (isset($data->assignmentaifeedback_instructions_student_editor)) {
        $record->instructions_student = is_array($data->assignmentaifeedback_instructions_student_editor)
            ? $data->assignmentaifeedback_instructions_student_editor['text']
            : $data->assignmentaifeedback_instructions_student_editor;
    } else {
        $record->instructions_student = '';
    }
    $record->student_max_runs = isset($data->assignmentaifeedback_student_max_runs)
        ? max(0, (int)$data->assignmentaifeedback_student_max_runs) : 0;
    $record->timemodified = time();
    
    if ($config) {
        $record->id = $config->id;
        $DB->update_record('local_assignmentaifeedback_config', $record);
    } else {
        $record->timecreated = time();
        $DB->insert_record('local_assignmentaifeedback_config', $record);
    }
    
    // Handle file upload
    if (isset($data->assignmentaifeedback_rubric)) {
        file_save_draft_area_files(
            $data->assignmentaifeedback_rubric,
            $context->id,
            'local_assignmentaifeedback',
            'rubric',
            $assignmentid,
            array('subdirs' => 0, 'maxfiles' => 1, 'maxbytes' => 10485760)
        );
    }
    
    return $data;
}

/**
 * Load the AI grading buttons, the feedback panel or the student's feedback row on
 * assignment pages.
 *
 * Called from the \core\hook\output\before_footer_html_generation hook (see
 * db/hooks.php and \local_assignmentaifeedback\hook_callbacks). It used to be the legacy
 * before_footer callback, which core replaced with that hook.
 *
 * @return string Empty string (JavaScript loaded via AMD)
 */
function local_assignmentaifeedback_init_assign_page() {
    global $PAGE, $DB;

    // Only on assignment module pages
    if ($PAGE->pagetype !== 'mod-assign-view' && 
        $PAGE->pagetype !== 'mod-assign-grader' &&
        $PAGE->pagetype !== 'mod-assign-grading' &&
        strpos($PAGE->pagetype, 'mod-assign') === false) {
        return '';
    }
    
    // Get course module
    $cm = $PAGE->cm;
    if (!$cm || $cm->modname !== 'assign') {
        return '';
    }
    
    // Check if AI Grade is enabled for this assignment
    $config = $DB->get_record('local_assignmentaifeedback_config', ['assignmentid' => $cm->instance]);
    if (!$config || !$config->enabled) {
        return '';
    }

    // With automatic grading on submission the event observer queues every run, so the bulk
    // button has nothing left to trigger and is not offered. The single grading page keeps
    // loading its module: the side panel displays the suggestion the automatic run produced,
    // and the single button reappears there when that run cannot be relied on (outdated
    // suggestion or failed run). Direct student feedback also runs on every submission.
    $autograde = !empty($config->auto_grade) || !empty($config->student_feedback);

    // Check capability
    $context = context_module::instance($cm->id);
    if (!has_capability('local/assignmentaifeedback:grade', $context)) {
        // Students: the AI feedback row below their submission status, where the
        // assignment sends the feedback directly to them.
        if (!empty($config->student_feedback) && $PAGE->pagetype === 'mod-assign-view'
                && has_capability('local/assignmentaifeedback:viewownfeedback', $context)) {
            $action = optional_param('action', '', PARAM_ALPHA);
            if ($action === '' || $action === 'view') {
                local_assignmentaifeedback_init_student_view($cm, $context, $config);
            }
        }
        return '';
    }
    
    // Determine if we're on individual grading page or bulk grading page
    $action = optional_param('action', '', PARAM_ALPHA);
    $is_individual = ($action === 'grader');
    
    // Get custom AI name
    $ai_name = get_config('local_assignmentaifeedback', 'ai_name');
    if (empty($ai_name)) {
        $ai_name = 'AI';
    }
    
    // Get sesskey
    $sesskey = sesskey();
    
    // Load appropriate AMD module
    if ($is_individual) {
        // No userid here: the grader switches students without reloading the page, so the
        // module adds the student currently on screen to every request itself.
        $url = new moodle_url('/local/assignmentaifeedback/grade_single.php', ['id' => $cm->id]);
        $button_text = get_string('button_grade_single', 'local_assignmentaifeedback', $ai_name);

        $strings = [
            'inprogress'      => get_string('js_grading_single', 'local_assignmentaifeedback'),
            'regrade'         => get_string('js_regrade', 'local_assignmentaifeedback', $ai_name),
            'confirmregrade'  => get_string('js_confirm_regrade', 'local_assignmentaifeedback'),
            'errorprefix'     => get_string('js_error_prefix', 'local_assignmentaifeedback'),
            'errorunknown'    => get_string('js_error_unknown', 'local_assignmentaifeedback'),
            'errorserver'     => get_string('js_error_server', 'local_assignmentaifeedback'),
            'paneltitle'      => get_string('js_panel_title', 'local_assignmentaifeedback', $ai_name),
            'paneljump'       => get_string('js_panel_jump', 'local_assignmentaifeedback'),
            'panelcollapse'   => get_string('js_panel_collapse', 'local_assignmentaifeedback'),
            'panelmove'       => get_string('js_panel_move', 'local_assignmentaifeedback'),
            'stale'           => get_string('js_panel_stale', 'local_assignmentaifeedback'),
            'staleauto'       => get_string('js_panel_stale_auto', 'local_assignmentaifeedback'),
            'error'           => get_string('js_panel_error', 'local_assignmentaifeedback'),
            'errorretry'      => get_string('js_panel_error_retry', 'local_assignmentaifeedback'),
            'apply'           => get_string('js_panel_apply', 'local_assignmentaifeedback'),
            'applyconfirm'    => get_string('js_panel_apply_confirm', 'local_assignmentaifeedback'),
            'applyfailed'     => get_string('js_panel_apply_failed', 'local_assignmentaifeedback'),
            'queued'          => get_string('js_queued', 'local_assignmentaifeedback'),
            'pendingtimeout'  => get_string('js_pending_timeout', 'local_assignmentaifeedback'),
            'studentvisible'  => get_string('js_panel_student', 'local_assignmentaifeedback'),
        ];

        $feedbackurl = new moodle_url('/local/assignmentaifeedback/get_feedback.php', ['id' => $cm->id]);

        $PAGE->requires->js_call_amd('local_assignmentaifeedback/grade_single', 'init', [
            $url->out(false),
            $button_text,
            $sesskey,
            $strings,
            $feedbackurl->out(false),
            !$autograde
        ]);
    } else {
        // The bulk module only ever adds the button, so there is nothing left to load.
        if ($autograde) {
            return '';
        }

        $url = new moodle_url('/local/assignmentaifeedback/grade.php', ['id' => $cm->id]);
        $button_text = get_string('button_grade_bulk', 'local_assignmentaifeedback', $ai_name);

        $strings = [
            'confirmbulk'  => get_string('js_confirm_bulk', 'local_assignmentaifeedback'),
            'inprogress'   => get_string('js_grading_bulk', 'local_assignmentaifeedback'),
            'successcount' => get_string('js_success_count', 'local_assignmentaifeedback'),
            'queuedcount'  => get_string('js_queued_count', 'local_assignmentaifeedback'),
            'errorprefix'  => get_string('js_error_prefix', 'local_assignmentaifeedback'),
            'errorunknown' => get_string('js_error_unknown', 'local_assignmentaifeedback'),
            'errorserver'  => get_string('js_error_server', 'local_assignmentaifeedback'),
        ];

        $PAGE->requires->js_call_amd('local_assignmentaifeedback/grade_bulk', 'init', [
            $url->out(false),
            $button_text,
            $sesskey,
            $strings
        ]);
    }
    
    return '';
}

/**
 * Load the student's AI feedback row on the assignment page.
 *
 * The current state is handed to the module with the page, so a finished feedback
 * shows without a request; the module polls only while the feedback is generated.
 *
 * @param cm_info|stdClass $cm
 * @param context_module $context
 * @param stdClass $config Row from local_assignmentaifeedback_config
 */
function local_assignmentaifeedback_init_student_view($cm, $context, $config) {
    global $CFG, $PAGE, $USER;

    require_once($CFG->dirroot . '/mod/assign/locallib.php');

    $assignment = new assign($context, $cm, get_course($cm->course));
    $grader = new \local_assignmentaifeedback\grader($assignment, $context, $config);
    $state = local_assignmentaifeedback_student_state($grader, $USER->id);

    $url = new moodle_url('/local/assignmentaifeedback/get_own_feedback.php', ['id' => $cm->id]);

    $strings = [
        'label'        => get_string('student_feedback_label', 'local_assignmentaifeedback'),
        'notsubmitted' => get_string('student_feedback_notsubmitted', 'local_assignmentaifeedback'),
        'pending'      => get_string('student_feedback_pending', 'local_assignmentaifeedback'),
        'pendinglong'  => get_string('student_feedback_pending_long', 'local_assignmentaifeedback'),
        'stale'        => get_string('student_feedback_stale', 'local_assignmentaifeedback'),
        'limit'        => get_string('student_feedback_limit', 'local_assignmentaifeedback', (int) $state['maxruns']),
        'failed'       => get_string('student_feedback_failed', 'local_assignmentaifeedback'),
        'disclaimer'   => get_string('student_feedback_disclaimer', 'local_assignmentaifeedback'),
    ];

    $PAGE->requires->js_call_amd('local_assignmentaifeedback/student_feedback', 'init', [
        $url->out(false),
        sesskey(),
        $state,
        $strings,
    ]);
}

/**
 * The student's feedback state as the student view consumes it.
 *
 * Adds 'meta': the creation time and, with a limit, the runs used, ready to show.
 *
 * @param \local_assignmentaifeedback\grader $grader
 * @param int $userid
 * @return array
 */
function local_assignmentaifeedback_student_state($grader, $userid) {
    $state = $grader->get_student_state($userid);

    $meta = [];
    if (!empty($state['timemodified'])) {
        $meta[] = get_string('student_feedback_created', 'local_assignmentaifeedback',
            userdate($state['timemodified'], get_string('strftimedatetimeshort', 'langconfig')));
    }
    if ($state['maxruns'] > 0) {
        $meta[] = get_string('student_feedback_runs', 'local_assignmentaifeedback',
            (object) ['runs' => $state['runs'], 'max' => $state['maxruns']]);
    }
    $state['meta'] = implode(' · ', $meta);

    return $state;
}

/**
 * Serves the plugin's backup/restore functionality
 *
 * @return array
 */
function local_assignmentaifeedback_backup_callback() {
    return [
        'backup' => [
            'mod/assign' => 'backup/moodle2/backup_local_assignmentaifeedback_plugin.class.php',
        ],
        'restore' => [
            'mod/assign' => 'backup/moodle2/restore_local_assignmentaifeedback_plugin.class.php',
        ],
    ];
}
