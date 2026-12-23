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

namespace local_oercourses\event;

use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(source_event::class)]
#[CoversClass(registry_viewed::class)]
#[CoversClass(repository_scanned::class)]
#[CoversClass(policy_updated::class)]
/**
 * Tests for the event classes.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \\local_oercourses\\event\\source_event
 * @covers     \\local_oercourses\\event\\repository_scanned
 * @covers     \\local_oercourses\\event\\policy_updated
 * @covers     \\local_oercourses\\event\\registry_viewed
 */
final class events_test extends \advanced_testcase {
    /**
     * Every event has a name, description and URL, and validates its data.
     */
    public function test_event_metadata(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source();

        $classes = [source_created::class, source_updated::class, source_deleted::class, source_enabled::class,
            source_disabled::class];
        foreach ($classes as $class) {
            $sink = $this->redirectEvents();
            $class::fire($source);
            $event = $sink->get_events()[0];
            $sink->close();
            $this->assertInstanceOf($class, $event);
            $this->assertNotEmpty($class::get_name());
            $this->assertStringContainsString("'{$source->id}'", $event->get_description());
            $this->assertSame('/local/oercourses/sources.php', $event->get_url()->out_as_local_url(false));
            $this->assertSame((int)get_admin()->id, (int)$event->userid);
            $this->assertSame(\core\event\base::NOT_MAPPED, $class::get_objectid_mapping());
        }

        $sink = $this->redirectEvents();
        license_verified::fire($source, ['status' => 'approved', 'previousstatus' => 'pending', 'spdx' => '']);
        $this->assertStringContainsString("licence 'none'", $sink->get_events()[0]->get_description());
        $sink->close();

        $this->expectException(\coding_exception::class);
        license_verified::fire($source, ['status' => 'approved']);
    }

    /**
     * The registry view event.
     */
    public function test_registry_viewed(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $sink = $this->redirectEvents();
        registry_viewed::create(['context' => \context_system::instance()])->trigger();
        $event = $sink->get_events()[0];
        $sink->close();
        $this->assertSame('r', $event->crud);
        $this->assertNotEmpty(registry_viewed::get_name());
        $this->assertStringContainsString('viewed', $event->get_description());
    }

    /**
     * The repository scan event requires its data and describes the result.
     */
    public function test_repository_scanned(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $sink = $this->redirectEvents();
        repository_scanned::create([
            'context' => \context_system::instance(),
            'other' => ['repository' => 'lena-mueller/ml-kurs', 'spdx' => '', 'status' => 'review', 'automatic' => false],
        ])->trigger();
        $event = $sink->get_events()[0];
        $sink->close();
        $this->assertSame('r', $event->crud);
        $this->assertNotEmpty(repository_scanned::get_name());
        $this->assertStringContainsString("licence 'none'", $event->get_description());
        $this->assertSame('/local/oercourses/edit.php', $event->get_url()->out_as_local_url());

        $this->expectException(\coding_exception::class);
        repository_scanned::create(['context' => \context_system::instance(), 'other' => ['repository' => 'x/y']]);
    }
}
