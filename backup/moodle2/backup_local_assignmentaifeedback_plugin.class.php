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
 * Backup task for local_assignmentaifeedback plugin
 *
 * @package    local_assignmentaifeedback
 * @copyright  2025 Brian A. Pool, National Trail Local Schools
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Backup plugin class for local_assignmentaifeedback - extends assign activity
 */
class backup_local_assignmentaifeedback_plugin extends backup_local_plugin {

    /**
     * Define the structure for backing up the plugin data
     *
     * @return backup_plugin_element
     */
    protected function define_module_plugin_structure() {
        
        // Get the parent element (the assign module).
        $plugin = $this->get_plugin_element();
        
        // Create the plugin wrapper element.
        $pluginwrapper = new backup_nested_element($this->get_recommended_name());
        
        // Add it to the parent.
        $plugin->add_child($pluginwrapper);
        
        // Define the assignmentaifeedback config element. 'assignmentid' is included because
        // it is the item id of the rubric file (see the annotation below).
        $assignmentaifeedbackconfig = new backup_nested_element('assignmentaifeedback_config', ['id'], [
            'assignmentid',
            'enabled',
            'auto_grade',
            'instructions_with_rubric',
            'instructions_without_rubric',
            'student_feedback',
            'instructions_student',
            'student_max_runs',
            'rubricfile',
            'timecreated',
            'timemodified'
        ]);
        
        // Add config to wrapper.
        $pluginwrapper->add_child($assignmentaifeedbackconfig);
        
        // Set source to populate the data - only if this assignment has AI Grade config.
        $assignmentaifeedbackconfig->set_source_table('local_assignmentaifeedback_config', ['assignmentid' => backup::VAR_ACTIVITYID]);
        
        // The uploaded rubric. Without it a restored assignment would silently fall back to
        // the prompt without rubric. Restored in after_restore_module() of the restore class.
        $assignmentaifeedbackconfig->annotate_files('local_assignmentaifeedback', 'rubric', 'assignmentid');
        
        return $plugin;
    }
}
