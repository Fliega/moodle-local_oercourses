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
require_once($CFG->libdir . '/completionlib.php');

/**
 * Chains the sections of a generated course: each section opens once the last activity of the previous one is
 * complete (the quiz passed when there is one, otherwise the reading viewed).
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class completion_chainer {
    /**
     * Sets view completion on the Books and restrictions on sections 2 and later.
     *
     * @param \stdClass $course Course
     * @param array $gates Section number => course module ids that close the section, in order
     * @return int Number of restricted sections
     */
    public static function chain(\stdClass $course, array $gates): int {
        global $CFG, $DB;
        if (empty($CFG->enablecompletion) || empty($CFG->enableavailability) || empty($course->enablecompletion)) {
            return 0;
        }
        ksort($gates);
        $restricted = 0;
        $previous = null;
        foreach ($gates as $section => $cmids) {
            if ($previous !== null) {
                $availability = json_encode([
                    'op' => '&',
                    'c' => [['type' => 'completion', 'cm' => $previous, 'e' => COMPLETION_COMPLETE]],
                    'showc' => [true],
                ]);
                $DB->set_field('course_sections', 'availability', $availability, ['course' => $course->id,
                    'section' => $section]);
                $restricted++;
            }
            if ($cmids) {
                $previous = (int)end($cmids);
            }
        }
        rebuild_course_cache($course->id, true);
        return $restricted;
    }
}
