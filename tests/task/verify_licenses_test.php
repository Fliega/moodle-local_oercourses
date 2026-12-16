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

namespace local_oercourses\task;

use local_oercourses\source\registry;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/filelib.php');

/**
 * Tests for the licence tasks.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \\local_oercourses\\task\\verify_licenses
 * @covers     \\local_oercourses\\task\\verify_source_license
 */
#[CoversClass(verify_licenses::class)]
#[CoversClass(verify_source_license::class)]
final class verify_licenses_test extends \advanced_testcase {
    /**
     * Removes the seeded catalogue so only test sources are checked.
     */
    private function empty_registry(): void {
        global $DB;
        $DB->delete_records(registry::TABLE);
    }

    /**
     * The scheduled task checks due sources and records automatic events with user 0.
     */
    public function test_scheduled_task(): void {
        global $DB;
        $this->resetAfterTest();
        $this->empty_registry();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $due = $generator->create_source();
        $recent = $generator->create_source();
        $DB->set_field(registry::TABLE, 'licensecheckedat', time(), ['id' => $recent->id]);

        \curl::mock_response(json_encode(['encoding' => 'base64', 'content' => '',
            'license' => ['spdx_id' => 'Apache-2.0']]));

        $sink = $this->redirectEvents();
        $this->expectOutputRegex('/Checked 1 of 1 sources, 0 failed/');
        (new verify_licenses())->execute();
        $events = $sink->get_events();
        $sink->close();

        $this->assertSame('Apache-2.0', registry::get($due->id)->licensespdx);
        $this->assertSame('pending', registry::get($recent->id)->licensestatus);
        $this->assertCount(1, $events);
        $this->assertSame(0, (int)$events[0]->userid);
        $this->assertTrue($events[0]->other['automatic']);
        $this->assertStringContainsString('automatic', $events[0]->get_description());
    }

    /**
     * The scheduled task does nothing while the plugin is disabled.
     */
    public function test_scheduled_task_disabled(): void {
        $this->resetAfterTest();
        set_config('enabled', 0, 'local_oercourses');
        $this->expectOutputRegex('/disabled/');
        (new verify_licenses())->execute();
    }

    /**
     * The ad hoc task checks one source and ignores deleted ones.
     */
    public function test_adhoc_task(): void {
        $this->resetAfterTest();
        $this->empty_registry();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source();
        \curl::mock_response(json_encode(['encoding' => 'base64', 'content' => '',
            'license' => ['spdx_id' => 'CC-BY-SA-4.0']]));

        $task = new verify_source_license();
        $task->set_custom_data(['sourceid' => $source->id]);
        ob_start();
        $task->execute();
        $task->set_custom_data(['sourceid' => $source->id + 1000]);
        $task->execute();
        $output = ob_get_clean();

        $this->assertSame('approved', registry::get($source->id)->licensestatus);
        $this->assertStringContainsString('no longer exists', $output);
    }
}
