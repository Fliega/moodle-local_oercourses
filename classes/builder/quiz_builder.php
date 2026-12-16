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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

/**
 * Creates a quiz that draws random questions from a category, so every attempt is different.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quiz_builder {
    /**
     * Adds a quiz to a section.
     *
     * @param \stdClass $course Course
     * @param int $section Section number
     * @param string $name Quiz name
     * @param string $intro Description (HTML)
     * @param \stdClass $category Question category
     * @param int $count Number of random questions
     * @return \stdClass Created module info (coursemodule, instance)
     */
    public static function build(
        \stdClass $course,
        int $section,
        string $name,
        string $intro,
        \stdClass $category,
        int $count
    ): \stdClass {
        $passgrade = self::pass_grade();
        $now = time();
        $moduleinfo = (object)[
            'modulename' => 'quiz',
            'cmidnumber' => '',
            'course' => $course->id,
            'section' => $section,
            'visible' => 1,
            'name' => \core_text::substr($name, 0, 255),
            'introeditor' => ['text' => $intro, 'format' => FORMAT_HTML, 'itemid' => 0],
            'timeopen' => 0, 'timeclose' => 0, 'timelimit' => 0, 'overduehandling' => 'autosubmit', 'graceperiod' => 0,
            'preferredbehaviour' => 'deferredfeedback', 'canredoquestions' => 0,
            'attempts' => 0, 'attemptonlast' => 0, 'grademethod' => QUIZ_GRADEHIGHEST,
            'decimalpoints' => 2, 'questiondecimalpoints' => -1,
            'questionsperpage' => 1, 'navmethod' => QUIZ_NAVMETHOD_FREE, 'shuffleanswers' => 1,
            'sumgrades' => 0, 'grade' => 100, 'gradepass' => $passgrade,
            'quizpassword' => '', 'subnet' => '', 'browsersecurity' => '-', 'delay1' => 0, 'delay2' => 0,
            'showuserpicture' => 0, 'showblocks' => 0,
            'timecreated' => $now, 'timemodified' => $now,
        ];
        foreach (
            ['attempt', 'correctness', 'maxmarks', 'marks', 'specificfeedback', 'generalfeedback', 'rightanswer',
                'overallfeedback'] as $option
        ) {
            foreach (['during', 'immediately', 'open', 'closed'] as $when) {
                $moduleinfo->{$option . $when} = ($when === 'during' && $option === 'overallfeedback') ? 0 : 1;
            }
        }
        if (!empty($course->enablecompletion)) {
            $moduleinfo->completion = COMPLETION_TRACKING_AUTOMATIC;
            $moduleinfo->completionusegrade = 1;
            $moduleinfo->completionpassgrade = $passgrade > 0 ? 1 : 0;
        }
        $moduleinfo = create_module($moduleinfo);

        $quizobj = \mod_quiz\quiz_settings::create((int)$moduleinfo->instance);
        $quizobj->get_structure()->add_random_questions(0, $count, [
            'filter' => [
                'category' => [
                    'jointype' => \core_question\local\bank\condition::JOINTYPE_DEFAULT,
                    'values' => [(int)$category->id],
                    'filteroptions' => ['includesubcategories' => false],
                ],
            ],
        ]);
        \mod_quiz\quiz_settings::create((int)$moduleinfo->instance)->get_grade_calculator()->recompute_quiz_sumgrades();
        return $moduleinfo;
    }

    /**
     * Pass grade from the settings. Generated quizzes and assignments are graded out of 100,
     * so the percentage is the pass grade itself.
     *
     * @return float
     */
    public static function pass_grade(): float {
        $passgrade = get_config('local_oercourses', 'quizpassgrade');
        return ($passgrade === false || $passgrade === '') ? 60.0 : (float)$passgrade;
    }
}
