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

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
/**
 * Tests for the data generator.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class generator_test extends \advanced_testcase {
    /**
     * The generator creates sources and mappings.
     */
    public function test_generator(): void {
        global $DB;
        $this->resetAfterTest();

        /** @var \local_oercourses_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $source = $generator->create_source(['name' => 'Lineare Algebra']);
        $this->assertSame('Lineare Algebra', $source->name);

        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $generator->create_sync(['courseid' => $course->id, 'cmid' => $page->cmid, 'sourceid' => $source->id]);
        $this->assertTrue($DB->record_exists('local_oercourses_sync', ['cmid' => $page->cmid]));
    }
}
