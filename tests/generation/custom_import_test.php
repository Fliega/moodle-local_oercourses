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

use local_oercourses\event\custom_repository_imported;
use local_oercourses\source\registry;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(custom_import::class)]
#[CoversClass(custom_repository_imported::class)]
/**
 * Tests for custom repositories added by teachers.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\generation\custom_import
 * @covers     \local_oercourses\event\custom_repository_imported
 */
final class custom_import_test extends \advanced_testcase {
    /**
     * Queues the repository and licence responses of a scan.
     *
     * @param string|null $spdx Licence reported by GitHub
     */
    private function mock_scan(?string $spdx): void {
        $responses = [
            ['name' => 'netzwerke', 'description' => 'Advanced Networking', 'default_branch' => 'main', 'archived' => false],
            ['name' => 'LICENSE', 'encoding' => 'base64', 'content' => base64_encode('x'),
                'license' => $spdx === null ? null : ['key' => strtolower($spdx), 'spdx_id' => $spdx]],
        ];
        foreach (array_reverse($responses) as $response) {
            \curl::mock_response(json_encode($response));
        }
    }

    /**
     * A teacher with the capability in a category.
     *
     * @return \context_coursecat
     */
    private function teacher(): \context_coursecat {
        global $DB;
        $category = $this->getDataGenerator()->create_category();
        $context = \context_coursecat::instance($category->id);
        $user = $this->getDataGenerator()->create_user(['firstname' => 'James', 'lastname' => 'Carter']);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'coursecreator']);
        assign_capability('local/oercourses:usecustomrepos', CAP_ALLOW, $roleid, $context->id, true);
        role_assign($roleid, $user->id, $context);
        $this->setUser($user);
        return $context;
    }

    /**
     * The site policy and the capability decide; the notice is required when the site says so.
     */
    public function test_policy(): void {
        $this->resetAfterTest();
        $context = $this->teacher();
        set_config('allowcustomrepos', 0, 'local_oercourses');
        $this->assertFalse(custom_import::allowed($context));
        set_config('allowcustomrepos', 1, 'local_oercourses');
        $this->assertTrue(custom_import::allowed($context));
        $this->assertFalse(custom_import::allowed(\context_coursecat::instance(
            $this->getDataGenerator()->create_category()->id
        )));

        set_config('requiredisclaimer', 1, 'local_oercourses');
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errordisclaimer', 'local_oercourses'));
        custom_import::import('https://github.com/james-carter/netzwerke', false, $context);
    }

    /**
     * An open licence creates a custom source visible to its adder only, and the acceptance is logged.
     */
    public function test_import(): void {
        global $USER;
        $this->resetAfterTest();
        $context = $this->teacher();
        set_config('allowcustomrepos', 1, 'local_oercourses');
        set_config('requiredisclaimer', 1, 'local_oercourses');

        $this->mock_scan('MIT');
        $sink = $this->redirectEvents();
        $source = custom_import::import('https://github.com/james-carter/netzwerke', true, $context);
        $events = array_values(array_filter($sink->get_events(), fn($e) => $e instanceof custom_repository_imported));
        $sink->close();

        $this->assertSame(registry::ORIGIN_CUSTOM, $source->origin);
        $this->assertSame('MIT', $source->licensespdx);
        $this->assertSame('approved', $source->licensestatus);
        $this->assertEquals($USER->id, $source->addedby);
        $this->assertCount(1, $events);
        $this->assertTrue($events[0]->other['disclaimer']);
        $this->assertSame($context->id, $events[0]->get_context()->id);
        $this->assertStringContainsString('accepted the legal responsibility notice', $events[0]->get_description());
        $this->assertNotEmpty(\core\task\manager::get_adhoc_tasks(\local_oercourses\task\index_source::class));

        // The same repository again reuses the source.
        $this->mock_scan('MIT');
        $this->assertSame($source->id, custom_import::import('https://github.com/james-carter/netzwerke', true, $context)->id);
    }

    /**
     * Somebody who would not find the modules of a registered repository is told so. A source without an owner is taken over.
     */
    public function test_registered_repository(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $context = $this->teacher();
        set_config('allowcustomrepos', 1, 'local_oercourses');
        set_config('requiredisclaimer', 0, 'local_oercourses');
        $url = 'https://github.com/james-carter/netzwerke';
        $this->mock_scan('MIT');
        $source = custom_import::import($url, false, $context);
        $owner = (int)$USER->id;
        $other = (int)$this->getDataGenerator()->create_user()->id;

        $cases = [
            'added by somebody else' => ['addedby' => $other],
            'turned off' => ['addedby' => $owner, 'enabled' => 0],
            'waiting for review' => ['enabled' => 1, 'licensestatus' => 'review'],
        ];
        foreach ($cases as $case => $fields) {
            $DB->update_record(registry::TABLE, (object)(['id' => $source->id] + $fields));
            $this->mock_scan('MIT');
            try {
                custom_import::import($url, false, $context);
                $this->fail($case);
            } catch (\moodle_exception $e) {
                $this->assertSame('errorcustomregistered', $e->errorcode, $case);
            }
        }

        // The data of the owner were deleted.
        $DB->update_record(registry::TABLE, (object)['id' => $source->id, 'licensestatus' => 'approved', 'addedby' => 0]);
        $this->mock_scan('MIT');
        $this->assertSame($source->id, custom_import::import($url, false, $context)->id);
        $this->assertEquals($owner, $DB->get_field(registry::TABLE, 'addedby', ['id' => $source->id]));

        // The account of the owner was deleted, but the data not yet.
        $DB->set_field(registry::TABLE, 'addedby', $other, ['id' => $source->id]);
        delete_user(\core_user::get_user($other));
        $this->mock_scan('MIT');
        $this->assertSame($owner, custom_import::import($url, false, $context)->addedby);

        // Sources of the administrator are there for everybody.
        $DB->update_record(registry::TABLE, (object)['id' => $source->id, 'origin' => registry::ORIGIN_ADMIN, 'addedby' => $other]);
        $this->mock_scan('MIT');
        $this->assertSame($source->id, custom_import::import($url, false, $context)->id);
    }

    /**
     * Licences that do not allow adaptation are refused before anything is stored.
     */
    public function test_blocked_license(): void {
        global $DB;
        $this->resetAfterTest();
        $context = $this->teacher();
        set_config('allowcustomrepos', 1, 'local_oercourses');
        set_config('requiredisclaimer', 0, 'local_oercourses');
        $this->mock_scan('CC-BY-ND-4.0');
        try {
            custom_import::import('https://github.com/james-carter/netzwerke', false, $context);
            $this->fail('Expected an exception');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorcustomlicense', $e->errorcode);
            $this->assertDoesNotMatchRegularExpression('/\. [a-z]+$/', $e->getMessage());
        }
        $this->assertSame(0, $DB->count_records(registry::TABLE, ['origin' => registry::ORIGIN_CUSTOM]));
    }
}
