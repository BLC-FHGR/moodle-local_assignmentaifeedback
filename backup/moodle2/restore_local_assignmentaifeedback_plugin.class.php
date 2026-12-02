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
 * Restore task for local_assignmentaifeedback plugin
 *
 * @package    local_assignmentaifeedback
 * @copyright  2025 Brian A. Pool, National Trail Local Schools
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Restore plugin class for local_assignmentaifeedback
 */
class restore_local_assignmentaifeedback_plugin extends restore_local_plugin {

    /**
     * @var stdClass[] Config rows read from the backup, written once the module exists.
     *  Declared because PHP 8.2 deprecates creating properties dynamically.
     */
    protected array $assignmentaifeedback_configs = [];

    /**
     * Define the structure for restoring the plugin data
     *
     * @return array of restore_path_element
     */
    protected function define_module_plugin_structure() {
        
        $paths = [];
        
        // Define the path for the assignmentaifeedback config element.
        $paths[] = new restore_path_element('local_assignmentaifeedback_config', 
            $this->get_pathfor('/assignmentaifeedback_config'));
        
        return $paths;
    }
    
    /**
     * Process the assignmentaifeedback config element
     *
     * @param array $data The data from the backup file
     */
    public function process_local_assignmentaifeedback_config($data) {
        global $DB;
        
        $data = (object)$data;
        $oldid = $data->id;
        
        // Store data temporarily - we'll process it after the module is fully restored
        $this->assignmentaifeedback_configs[] = $data;
        
        //error_log('AI Grade Restore Debug - Stored config for later processing, old ID: ' . $oldid);
    }
    
    /**
     * Process after execution - when the module is fully created
     */
    public function after_restore_module() {
        global $DB;
        
        if (empty($this->assignmentaifeedback_configs)) {
            return;
        }
        
        // Get the course module ID
        $cmid = $this->task->get_moduleid();
        
        //error_log('AI Grade Restore Debug - after_execute - CM ID: ' . $cmid);
        
        // Get the assignment instance ID from the course module
        $cm = $DB->get_record('course_modules', ['id' => $cmid], '*', MUST_EXIST);
        $newassignmentid = $cm->instance;
        
        //error_log('AI Grade Restore Debug - after_execute - Assignment ID: ' . $newassignmentid);
        
        // Switching the AI on is reserved to local/assignmentaifeedback:configure, which the
        // teacher archetypes deliberately lack, while they may restore (and upload) backups.
        // A backup file can be edited, so without that capability the configuration is
        // restored switched off: the prompts stay visible in the assignment form for someone
        // who may configure the AI to review and enable, but nothing is sent to the AI
        // provider on the strength of a backup alone. This also applies to duplicating an
        // activity, which runs through backup and restore.
        $canconfigure = has_capability('local/assignmentaifeedback:configure',
            context_module::instance($cmid), $this->task->get_userid());

        // Columns that exist in the current schema. Backups from older plugin
        // versions may carry removed fields (e.g. grade_level, grading_strictness,
        // legacy instructions); those are dropped here so the restore stays robust.
        $allowedfields = [
            'id', 'assignmentid', 'enabled', 'auto_grade', 'instructions_with_rubric',
            'instructions_without_rubric', 'student_feedback', 'instructions_student', 'student_max_runs',
            'rubricfile', 'timecreated', 'timemodified',
        ];

        // Process all stored configs
        foreach ($this->assignmentaifeedback_configs as $data) {
            $oldid = $data->id;
            $data->assignmentid = $newassignmentid;

            // Strip any fields that no longer exist in the current schema.
            foreach (get_object_vars($data) as $field => $value) {
                if (!in_array($field, $allowedfields, true)) {
                    unset($data->$field);
                }
            }

            if (!$canconfigure) {
                $data->enabled = 0;
                $data->auto_grade = 0;
                $data->student_feedback = 0;
            }

            // Check if config already exists
            $existing = $DB->get_record('local_assignmentaifeedback_config', ['assignmentid' => $newassignmentid]);

            if ($existing && !$canconfigure) {
                // Leave a configuration that is already there as it is.
                continue;
            }

            if ($existing) {
                //error_log('AI Grade Restore Debug - Updating existing record ID: ' . $existing->id);
                $data->id = $existing->id;
                $data->timemodified = time();
                $DB->update_record('local_assignmentaifeedback_config', $data);
            } else {
                //error_log('AI Grade Restore Debug - Creating new record');
                unset($data->id);
                $data->timecreated = time();
                $data->timemodified = time();
                $data->rubricfile = null;
                
                $newid = $DB->insert_record('local_assignmentaifeedback_config', $data);
                //error_log('AI Grade Restore Debug - New record ID: ' . $newid);
                $this->set_mapping('local_assignmentaifeedback_config', $oldid, $newid);
            }
        }

        // The rubric file, whose item id is the assignment id. This plugin's data sits in
        // module.xml, which is restored before the assignment exists, so the file can only
        // be mapped to the new assignment id here, once the activity is restored. After-
        // restore methods still run before the restore's temporary tables are dropped.
        $this->add_related_files('local_assignmentaifeedback', 'rubric', 'assign');
    }
}
