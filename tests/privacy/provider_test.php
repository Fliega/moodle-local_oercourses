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

namespace local_oercourses\privacy;

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the privacy provider.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \\local_oercourses\\privacy\\provider
 */
#[CoversClass(provider::class)]
final class provider_test extends provider_testcase {
    /** @var \stdClass First user. */
    private \stdClass $lena;

    /** @var \stdClass Second user. */
    private \stdClass $james;

    /**
     * Creates two users with jobs and sources.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();

        $this->lena = $this->getDataGenerator()->create_user(['firstname' => 'Lena', 'lastname' => 'Müller']);
        $this->james = $this->getDataGenerator()->create_user(['firstname' => 'James', 'lastname' => 'Carter']);
        foreach ([$this->lena, $this->james] as $user) {
            $DB->insert_record('local_oercourses_jobs', (object)[
                'userid' => $user->id,
                'sourcemanifest' => json_encode([['repo' => 'd2l-ai/d2l-en', 'path' => 'chapter_preliminaries']]),
                'resolvedlicense' => 'CC-BY-SA-4.0',
                'disclaimeraccepted' => 1,
                'disclaimerip' => '192.0.2.10',
                'status' => 'done',
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        }
        $this->setUser($this->lena);
        $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source();
        $this->setUser();
    }

    /**
     * Metadata lists the tables and the external location.
     */
    public function test_get_metadata(): void {
        $items = provider::get_metadata(new \core_privacy\local\metadata\collection('local_oercourses'))->get_collection();
        $this->assertCount(3, $items);
    }

    /**
     * Contexts and users are found.
     */
    public function test_contexts_and_users(): void {
        $context = \context_system::instance();
        $this->assertEquals([$context->id], provider::get_contexts_for_userid((int)$this->lena->id)->get_contextids());
        $nobody = $this->getDataGenerator()->create_user();
        $this->assertEquals([], provider::get_contexts_for_userid((int)$nobody->id)->get_contextids());

        $userlist = new userlist($context, 'local_oercourses');
        provider::get_users_in_context($userlist);
        $ids = $userlist->get_userids();
        sort($ids);
        $expected = [(int)$this->lena->id, (int)$this->james->id];
        sort($expected);
        $this->assertEquals($expected, $ids);
    }

    /**
     * Export contains the user's jobs and sources only.
     */
    public function test_export_user_data(): void {
        $context = \context_system::instance();
        $this->export_context_data_for_user((int)$this->lena->id, $context, 'local_oercourses');
        $writer = writer::with_context($context);
        $name = get_string('pluginname', 'local_oercourses');
        $jobs = $writer->get_data([$name, get_string('privacy:path:jobs', 'local_oercourses')]);
        $sources = $writer->get_data([$name, get_string('privacy:path:sources', 'local_oercourses')]);
        $this->assertCount(1, $jobs->jobs);
        $this->assertSame('192.0.2.10', $jobs->jobs[0]['disclaimerip']);
        $this->assertCount(1, $sources->sources);
    }

    /**
     * Deleting for one user anonymises only that user.
     */
    public function test_delete_data_for_user(): void {
        global $DB;
        $context = \context_system::instance();
        provider::delete_data_for_user(new approved_contextlist($this->lena, 'local_oercourses', [$context->id]));

        $this->assertFalse($DB->record_exists('local_oercourses_jobs', ['userid' => $this->lena->id]));
        $this->assertTrue($DB->record_exists('local_oercourses_jobs', ['userid' => $this->james->id]));
        $this->assertSame(2, $DB->count_records('local_oercourses_jobs'), 'Audit rows are kept, anonymised.');
        $this->assertSame(1, $DB->count_records_select('local_oercourses_jobs', 'disclaimerip IS NULL'));
        $this->assertFalse($DB->record_exists('local_oercourses_sources', ['addedby' => $this->lena->id]));
    }

    /**
     * Deleting for a user list and for the whole context.
     */
    public function test_delete_for_users_and_context(): void {
        global $DB;
        $context = \context_system::instance();
        provider::delete_data_for_users(new approved_userlist($context, 'local_oercourses', [$this->james->id]));
        $this->assertFalse($DB->record_exists('local_oercourses_jobs', ['userid' => $this->james->id]));
        $this->assertTrue($DB->record_exists('local_oercourses_jobs', ['userid' => $this->lena->id]));

        provider::delete_data_for_all_users_in_context($context);
        $this->assertSame(0, $DB->count_records_select('local_oercourses_jobs', 'userid > 0 OR disclaimerip IS NOT NULL'));
        $this->assertSame(0, $DB->count_records_select('local_oercourses_sources', 'addedby > 0 OR usermodified > 0'));
    }
}
