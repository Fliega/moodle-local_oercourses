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

declare(strict_types=1);

namespace local_oercourses;

/**
 * Tests which administration pages a manager without site configuration can open.
 *
 * @package    local_oercourses
 * @author     Fliega
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class settings_test extends \advanced_testcase {
    /**
     * Managers find the pages they may use, but not the settings.
     */
    public function test_manager(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        role_assign((int) $DB->get_field('role', 'id', ['shortname' => 'manager']), $user->id, \context_system::instance());
        $this->setUser($user);
        $root = admin_get_root(true, false);
        $this->resetDebugging();
        foreach (['local_oercourses_sources', 'local_oercourses_builder'] as $page) {
            $this->assertTrue($root->locate($page)?->check_access(), $page);
        }
        $this->assertFalse($root->locate('local_oercourses_settings')->check_access());
        admin_get_root(true, false);
        $this->resetDebugging();
    }
}
