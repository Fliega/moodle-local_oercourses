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

use local_oercourses\event\policy_updated;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(helper::class)]
/**
 * Tests for the helper: governance policy and actor.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\helper
 */
final class helper_test extends \advanced_testcase {
    /**
     * Saving the policy changes only what differs, logs the change and fires one event.
     */
    public function test_save_policy(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('allowcustomrepos', 0, 'local_oercourses');
        set_config('requiredisclaimer', 1, 'local_oercourses');

        $sink = $this->redirectEvents();
        $changed = helper::save_policy(['allowcustomrepos' => 1, 'requiredisclaimer' => 1, 'unknown' => 1]);
        // Core also logs each config change with its own event; only ours is checked here.
        $events = array_values(array_filter($sink->get_events(), fn($e): bool => $e instanceof policy_updated));
        $sink->close();

        $this->assertSame(['allowcustomrepos'], $changed);
        $this->assertSame(['allowcustomrepos' => true, 'requiredisclaimer' => true], helper::policy());
        $logs = $DB->get_records('config_log', ['plugin' => 'local_oercourses', 'name' => 'allowcustomrepos']);
        $log = end($logs);
        $this->assertSame('1', $log->value);
        $this->assertSame('0', $log->oldvalue);
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(policy_updated::class, $event);
        $this->assertSame(['allowcustomrepos'], $event->other['changed']);
        $this->assertFalse($event->other['automatic']);
        $this->assertEquals(get_admin()->id, $event->userid);
        $this->assertStringContainsString('allowcustomrepos', $event->get_description());
        $this->assertNotEmpty(policy_updated::get_name());

        // Saving the same values again changes nothing and fires nothing.
        $sink = $this->redirectEvents();
        $this->assertSame([], helper::save_policy(['allowcustomrepos' => 1, 'requiredisclaimer' => 1]));
        $this->assertCount(0, $sink->get_events());
        $sink->close();
    }

    /**
     * Guests and visitors who are not logged in count as automatic.
     */
    public function test_actor(): void {
        $this->resetAfterTest();
        $this->assertSame(0, helper::actor());
        $this->setGuestUser();
        $this->assertSame(0, helper::actor());
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->assertSame((int)$user->id, helper::actor());
    }

    /**
     * Names typed by people and what is kept of them.
     *
     * @return array
     */
    public static function name_provider(): array {
        return [
            'comparison' => ['Reject if p<0.05', 'Reject if p< 0.05'],
            'two comparisons' => ['a<b and b<c', 'a< b and b< c'],
            'ampersand' => [' Tom & Jerry ', 'Tom & Jerry'],
            'tag' => ['<b>Ann</b>', 'Ann'],
            'script' => ['Kurs <script>alert(1)</script>', 'Kurs alert(1)'],
            'open tag' => ['Kurs <img src=x onerror=alert(1)', 'Kurs < img src=x onerror=alert(1)'],
            'languages' => ['Statistik für Anfänger 你好', 'Statistik für Anfänger 你好'],
            'empty' => ['  ', ''],
        ];
    }

    /**
     * Moodle cuts names off at a "<"; here the text behind it stays, and no tag does.
     *
     * @dataProvider name_provider
     * @param string $typed What was typed
     * @param string $expected What is kept
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('name_provider')]
    public function test_name(string $typed, string $expected): void {
        $this->assertSame($expected, helper::name($typed));
        // Saving a name again changes nothing, and Moodle shows it in full.
        $this->assertSame($expected, helper::name($expected));
        $this->assertSame($expected, helper::plain(format_string($expected)));
    }
}
