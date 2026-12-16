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

namespace local_oercourses;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the event observers.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \\local_oercourses\\observer
 */
#[CoversClass(observer::class)]
final class observer_test extends \advanced_testcase {
    /**
     * Deleting modules and courses removes their mappings.
     */
    public function test_cleanup(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $source = $generator->create_source();
        $course = $this->getDataGenerator()->create_course();
        $page1 = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $page2 = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $generator->create_sync(['courseid' => $course->id, 'cmid' => $page1->cmid, 'sourceid' => $source->id]);
        $generator->create_sync(['courseid' => $course->id, 'cmid' => $page2->cmid, 'sourceid' => $source->id]);

        // Moodle 5.2 replaced course_delete_module() with the format actions API.
        if (method_exists(\core_courseformat\local\cmactions::class, 'delete')) {
            \core_courseformat\formatactions::cm($course->id)->delete((int)$page1->cmid);
        } else {
            course_delete_module($page1->cmid);
        }
        $this->assertFalse($DB->record_exists('local_oercourses_sync', ['cmid' => $page1->cmid]));
        $this->assertTrue($DB->record_exists('local_oercourses_sync', ['cmid' => $page2->cmid]));

        delete_course($course, false);
        $this->assertFalse($DB->record_exists('local_oercourses_sync', ['courseid' => $course->id]));
    }
}
