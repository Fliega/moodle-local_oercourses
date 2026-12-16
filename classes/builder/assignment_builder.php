<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace local_oercourses\builder;

use local_oercourses\parser\nbgrader_splitter;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/assign/locallib.php');
require_once($CFG->dirroot . '/grade/grading/lib.php');
require_once($CFG->libdir . '/resourcelib.php');

/**
 * Turns an nbgrader notebook into a gradable assignment: the starter notebook for students, the solution in a hidden
 * resource for teachers, and a marking rubric.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class assignment_builder {
    /**
     * Builds the assignment and the hidden solution.
     *
     * @param \stdClass $course Course
     * @param int $section Section number
     * @param string $title Notebook title
     * @param string $path Notebook path
     * @param array $split Result of {@see nbgrader_splitter::split()}
     * @param string $footer Attribution HTML
     * @return array{assign: int, solution: int}
     */
    public static function build(
        \stdClass $course,
        int $section,
        string $title,
        string $path,
        array $split,
        string $footer
    ): array {
        global $USER;
        $filename = clean_filename(basename($path));
        $usercontext = \context_user::instance($USER->id);
        $fs = get_file_storage();

        $attachments = file_get_unused_draft_itemid();
        $fs->create_file_from_string(['contextid' => $usercontext->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $attachments, 'filepath' => '/', 'filename' => $filename], $split['starter']);

        $intro = \html_writer::tag('p', get_string('assignmentintro', 'local_oercourses', (object)[
            'tasks' => $split['tasks'], 'tests' => $split['tests']])) . $footer;
        $info = (object)[
            'modulename' => 'assign',
            'cmidnumber' => '',
            'course' => $course->id,
            'section' => $section,
            'visible' => 1,
            'name' => \core_text::substr(get_string('assignmentname', 'local_oercourses', $title), 0, 255),
            'introeditor' => ['text' => $intro, 'format' => FORMAT_HTML, 'itemid' => 0],
            'alwaysshowdescription' => 1,
            'introattachments' => $attachments,
            'submissiondrafts' => 0, 'requiresubmissionstatement' => 0, 'sendnotifications' => 0, 'sendlatenotifications' => 0,
            'sendstudentnotifications' => 1, 'duedate' => 0, 'cutoffdate' => 0, 'gradingduedate' => 0,
            'allowsubmissionsfromdate' => 0, 'grade' => 100, 'teamsubmission' => 0, 'requireallteammemberssubmit' => 0,
            'blindmarking' => 0, 'markingworkflow' => 0, 'markingallocation' => 0, 'attemptreopenmethod' => 'untilpass',
            'maxattempts' => -1, 'preventsubmissionnotingroup' => 0, 'teamsubmissiongroupingid' => 0,
            'assignsubmission_file_enabled' => 1, 'assignsubmission_file_maxfiles' => 3,
            'assignsubmission_file_maxsizebytes' => 0, 'assignsubmission_file_filetypes' => '.ipynb,.py',
            'assignsubmission_onlinetext_enabled' => 0, 'assignfeedback_comments_enabled' => 1,
            'gradepass' => quiz_builder::pass_grade(),
            'advancedgradingmethod_submissions' => 'rubric',
        ];
        if (!empty($course->enablecompletion)) {
            $info->completion = COMPLETION_TRACKING_AUTOMATIC;
            $info->completionsubmit = 1;
        }
        $info = create_module($info);
        $assigncmid = (int)$info->coursemodule;
        self::rubric(\context_module::instance($assigncmid));

        // The solution is a hidden resource: teachers see it, students do not.
        $solutiondraft = file_get_unused_draft_itemid();
        $fs->create_file_from_string(['contextid' => $usercontext->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $solutiondraft, 'filepath' => '/', 'filename' => $filename], $split['solution']);
        $solution = create_module((object)[
            'modulename' => 'resource',
            'cmidnumber' => '',
            'course' => $course->id,
            'section' => $section,
            'visible' => 0,
            'name' => \core_text::substr(get_string('solutionname', 'local_oercourses', $title), 0, 255),
            'introeditor' => ['text' => $footer, 'format' => FORMAT_HTML, 'itemid' => 0],
            'files' => $solutiondraft,
            'display' => RESOURCELIB_DISPLAY_DOWNLOAD,
            'printintro' => 1,
        ]);
        return ['assign' => $assigncmid, 'solution' => (int)$solution->coursemodule];
    }

    /**
     * Defines the marking rubric of a notebook assignment.
     *
     * @param \context_module $context Assignment context
     */
    private static function rubric(\context_module $context): void {
        $manager = get_grading_manager($context, 'mod_assign', 'submissions');
        $manager->set_active_method('rubric');
        $controller = $manager->get_controller('rubric');
        $criteria = [];
        $sortorder = 1;
        foreach (['correctness' => [0, 20, 40, 60], 'tests' => [0, 10, 20], 'clarity' => [0, 10, 20]] as $key => $scores) {
            $levels = [];
            foreach ($scores as $n => $score) {
                $levels['NEWID' . $n] = ['score' => $score,
                    'definition' => get_string('rubric' . $key . $n, 'local_oercourses'), 'definitionformat' => FORMAT_PLAIN];
            }
            $criteria['NEWID' . $sortorder] = ['sortorder' => $sortorder++,
                'description' => get_string('rubric' . $key, 'local_oercourses'), 'descriptionformat' => FORMAT_PLAIN,
                'levels' => $levels];
        }
        $controller->update_definition((object)[
            'name' => get_string('rubricname', 'local_oercourses'),
            'description_editor' => ['text' => '', 'format' => FORMAT_HTML],
            'rubric' => ['criteria' => $criteria, 'options' => [
                'sortlevelsasc' => 1, 'lockzeropoints' => 1, 'alwaysshowdefinition' => 1, 'showdescriptionteacher' => 1,
                'showdescriptionstudent' => 1, 'showscoreteacher' => 1, 'showscorestudent' => 1, 'enableremarks' => 1,
                'showremarksstudent' => 1,
            ]],
            'saverubric' => 1,
            'status' => \gradingform_controller::DEFINITION_STATUS_READY,
        ]);
    }
}
