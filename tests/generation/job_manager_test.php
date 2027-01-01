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

namespace local_oercourses\generation;

use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(job_manager::class)]
/**
 * Tests for who may open the list of course requests.
 *
 * @package    local_oercourses
 * @copyright  2027 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\generation\job_manager
 */
final class job_manager_test extends \advanced_testcase {
    /**
     * Gives a person a role.
     *
     * @param \stdClass $user Person
     * @param string $role Short name of the role
     * @param \context $context Place
     */
    private function assign(\stdClass $user, string $role, \context $context): void {
        global $DB;
        role_assign($DB->get_field('role', 'id', ['shortname' => $role]), $user->id, $context);
    }

    /**
     * People who may build courses nowhere have no list, and are not shown an empty one.
     */
    public function test_list_refused(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->setUser(null);
        $this->assertFalse(job_manager::can_view_list());
        $this->setGuestUser();
        $this->assertFalse(job_manager::can_view_list());
        foreach (['student', 'editingteacher'] as $role) {
            $this->setUser($generator->create_and_enrol($course, $role));
            $this->assertFalse(job_manager::can_view_list(), $role);
        }
        $this->setUser($generator->create_user());
        $this->assertFalse(job_manager::can_view_list());
    }

    /**
     * The right in a single category or for the site opens the list, also before the first request.
     */
    public function test_list_with_right(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $generator->create_category();
        $category = $generator->create_category();
        $creator = $generator->create_user();
        $this->assign($creator, 'coursecreator', \context_coursecat::instance($category->id));
        $this->setUser($creator);
        $this->assertTrue(job_manager::can_view_list());
        $manager = $generator->create_user();
        $this->assign($manager, 'manager', \context_system::instance());
        $this->setUser($manager);
        $this->assertTrue(job_manager::can_view_list());
    }

    /**
     * Somebody who has lost the right keeps the list of the own requests. The requests of others do not open it.
     */
    public function test_list_of_earlier_requests(): void {
        global $DB;
        $this->resetAfterTest();
        $former = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $DB->insert_record(job_manager::TABLE, (object)[
            'userid' => $former->id,
            'categoryid' => 1,
            'sourcemanifest' => '{}',
            'resolvedlicense' => 'MIT',
            'status' => job_manager::STATUS_COMPLETED,
            'timecreated' => 1,
            'timemodified' => 1,
        ]);
        $this->setUser($former);
        $this->assertTrue(job_manager::can_view_list());
        $this->setUser($other);
        $this->assertFalse(job_manager::can_view_list());
    }
}
