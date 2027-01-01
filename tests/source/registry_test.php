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

namespace local_oercourses\source;

use local_oercourses\event\license_approved;
use local_oercourses\event\source_created;
use local_oercourses\event\source_deleted;
use local_oercourses\event\source_disabled;
use local_oercourses\event\source_enabled;
use local_oercourses\event\source_updated;
use local_oercourses\task\verify_source_license;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(registry::class)]
/**
 * Tests for the source registry.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \\local_oercourses\\source\\registry
 */
final class registry_test extends \advanced_testcase {
    /**
     * Repository URLs and the expected parse result.
     *
     * @return array
     */
    public static function url_provider(): array {
        return [
            'plain' => ['https://github.com/d2l-ai/d2l-en', ['d2l-ai', 'd2l-en', 'https://github.com/d2l-ai/d2l-en']],
            'git suffix and case' => ['https://github.com/Microsoft/ML-For-Beginners.git',
                ['microsoft', 'ml-for-beginners', 'https://github.com/Microsoft/ML-For-Beginners']],
            'tree path' => ['https://github.com/huggingface/course/tree/main/chapters/',
                ['huggingface', 'course', 'https://github.com/huggingface/course']],
            'trailing slash' => ['https://github.com/a/b/', ['a', 'b', 'https://github.com/a/b']],
            'http' => ['http://github.com/a/b', null],
            'other host' => ['https://gitlab.com/a/b', null],
            'missing repo' => ['https://github.com/a', null],
            'query' => ['https://github.com/a/b?x=1', null],
            'traversal' => ['https://github.com/../b', null],
            'javascript' => ['javascript:alert(1)', null],
        ];
    }

    /**
     * Parsing of repository URLs.
     *
     * @dataProvider url_provider
     * @param string $url URL
     * @param array|null $expected Owner, repository and canonical URL, or null
     */
    #[DataProvider('url_provider')]
    public function test_parse_repo_url(string $url, ?array $expected): void {
        $result = registry::parse_repo_url($url);
        if ($expected === null) {
            $this->assertNull($result);
        } else {
            $this->assertSame(['owner' => $expected[0], 'repo' => $expected[1], 'url' => $expected[2]], $result);
        }
    }

    /**
     * Creating a source stores it, fires an event and queues a licence check.
     */
    public function test_create(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('autoverify', 1, 'local_oercourses');

        $sink = $this->redirectEvents();
        $source = registry::create((object)[
            'name' => '  Grundlagen der Statistik ',
            'repourl' => 'https://github.com/Example/Statistik.git',
            'branch' => 'main',
            'subjecttags' => 'Statistics, , statistics, Pandas',
        ]);
        $events = $sink->get_events();
        $sink->close();

        $this->assertSame('Grundlagen der Statistik', $source->name);
        $this->assertSame('example', $source->repoowner);
        $this->assertSame('statistik', $source->reponame);
        $this->assertSame('statistics, pandas', $source->subjecttags);
        $this->assertSame(license_gatekeeper::STATUS_PENDING, $source->licensestatus);
        $this->assertSame((int)get_admin()->id, $source->addedby);
        $this->assertSame(1, $source->enabled);
        $this->assertTrue($DB->record_exists(registry::TABLE, ['id' => $source->id]));

        $this->assertCount(1, $events);
        $this->assertInstanceOf(source_created::class, $events[0]);
        $this->assertSame($source->id, (int)$events[0]->objectid);
        $this->assertEquals(\context_system::instance(), $events[0]->get_context());
        $this->assertFalse($events[0]->other['automatic']);
        $this->assertStringContainsString((string)$source->id, $events[0]->get_description());
        $this->assertInstanceOf(\moodle_url::class, $events[0]->get_url());

        $tasks = \core\task\manager::get_adhoc_tasks(verify_source_license::class);
        $this->assertCount(1, $tasks);
        $this->assertSame($source->id, (int)reset($tasks)->get_custom_data()->sourceid);
    }

    /**
     * A declared licence (from the catalogue) is classified at once.
     */
    public function test_create_with_declared_license(): void {
        $this->resetAfterTest();
        $source = registry::create((object)['name' => 'D2L', 'repourl' => 'https://github.com/example-uni/deep-learning',
            'branch' => 'master', 'licensespdx' => 'CC-BY-SA-4.0', 'isverified' => 1]);
        $this->assertSame('approved', $source->licensestatus);
        $this->assertSame('sharealike', $source->licensereason);
        $this->assertSame('manifest', $source->licensesource);
        $this->assertSame(1, $source->isverified);
        $this->assertSame(0, $source->addedby, 'Changes without a logged-in user are recorded as automatic.');
    }

    /**
     * Validation rejects bad input and duplicates.
     */
    public function test_validate(): void {
        $this->resetAfterTest();
        $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source(
            ['repourl' => 'https://github.com/a/b', 'branch' => 'main']
        );

        $errors = registry::validate((object)['name' => '', 'repourl' => 'https://example.com/x', 'branch' => '../etc']);
        $this->assertArrayHasKey('name', $errors);
        $this->assertArrayHasKey('repourl', $errors);
        $this->assertArrayHasKey('branch', $errors);

        $errors = registry::validate((object)['name' => 'x', 'repourl' => 'https://github.com/A/B', 'branch' => 'main']);
        $this->assertSame(['repourl' => get_string('errorduplicaterepo', 'local_oercourses')], $errors);

        $this->assertSame([], registry::validate((object)['name' => 'x', 'repourl' => 'https://github.com/a/b',
            'branch' => 'release/2.0']));

        $this->expectException(\invalid_parameter_exception::class);
        registry::create((object)['name' => 'x', 'repourl' => 'https://github.com/a/b', 'branch' => 'main']);
    }

    /**
     * Updating the repository resets the licence and queues a new check.
     */
    public function test_update(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('autoverify', 1, 'local_oercourses');
        $source = registry::create((object)['name' => 'A', 'repourl' => 'https://github.com/a/b', 'branch' => 'main',
            'licensespdx' => 'MIT']);

        $sink = $this->redirectEvents();
        $updated = registry::update((object)['id' => $source->id, 'name' => 'Advanced Networking']);
        $this->assertSame('Advanced Networking', $updated->name);
        $this->assertSame('approved', $updated->licensestatus, 'A name change keeps the licence.');
        $this->assertInstanceOf(source_updated::class, $sink->get_events()[0]);
        $this->assertFalse($sink->get_events()[0]->other['repochanged']);
        $sink->clear();

        $updated = registry::update((object)['id' => $source->id, 'branch' => 'dev', 'enabled' => 0]);
        $this->assertSame('pending', $updated->licensestatus);
        $this->assertNull($updated->licensespdx);
        $this->assertSame(0, $updated->enabled);
        $events = $sink->get_events();
        $this->assertCount(2, $events);
        $this->assertTrue($events[0]->other['repochanged']);
        $this->assertInstanceOf(source_disabled::class, $events[1]);
        $sink->close();
    }

    /**
     * Enabling and disabling fires events only on change.
     */
    public function test_set_enabled(): void {
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source();

        $sink = $this->redirectEvents();
        $this->assertFalse(registry::set_enabled($source->id, true));
        $this->assertTrue(registry::set_enabled($source->id, false));
        $this->assertSame(0, registry::get($source->id)->enabled);
        $this->assertTrue(registry::set_enabled($source->id, true));
        $events = $sink->get_events();
        $sink->close();

        $this->assertCount(2, $events);
        $this->assertInstanceOf(source_disabled::class, $events[0]);
        $this->assertInstanceOf(source_enabled::class, $events[1]);
    }

    /**
     * Approving a licence works only for sources in review.
     */
    public function test_approve_license(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $nc = $generator->create_source(['licensespdx' => 'CC-BY-NC-4.0']);
        $this->assertSame('review', $nc->licensestatus);

        $sink = $this->redirectEvents();
        $approved = registry::approve_license($nc->id);
        $events = $sink->get_events();
        $sink->close();
        $this->assertSame('approved', $approved->licensestatus);
        $this->assertSame(registry::ORIGIN_ADMIN, $approved->licensesource);
        $this->assertInstanceOf(license_approved::class, $events[0]);
        $this->assertSame('CC-BY-NC-4.0', $events[0]->other['spdx']);

        $nd = $generator->create_source(['licensespdx' => 'CC-BY-ND-4.0']);
        $this->expectException(\moodle_exception::class);
        registry::approve_license($nd->id);
    }

    /**
     * Nobody can approve a source whose authors have not given a licence, or one that is not recognised.
     */
    public function test_approve_without_license(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        foreach ([null, '', 'NOASSERTION', 'LicenseRef-Proprietary'] as $spdx) {
            $source = $generator->create_source();
            $DB->update_record(registry::TABLE, (object)['id' => $source->id, 'licensespdx' => $spdx,
                'licensestatus' => 'review']);
            $sink = $this->redirectEvents();
            try {
                registry::approve_license($source->id);
                $this->fail('Approved: ' . var_export($spdx, true));
            } catch (\moodle_exception $e) {
                $this->assertSame('errornolicense', $e->errorcode);
            }
            $this->assertCount(0, $sink->get_events());
            $sink->close();
            $this->assertSame('review', $DB->get_field(registry::TABLE, 'licensestatus', ['id' => $source->id]));
        }
    }

    /**
     * Deleting a source removes its index and mappings and fires an event with a snapshot.
     */
    public function test_delete(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $source = $generator->create_source();
        $other = $generator->create_source();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $generator->create_sync(['courseid' => $course->id, 'cmid' => $page->cmid, 'sourceid' => $source->id]);
        $DB->insert_record('local_oercourses_index', (object)['sourceid' => $source->id, 'filepath' => 'a.md',
            'moduletitle' => 'A']);

        $sink = $this->redirectEvents();
        registry::delete($source->id);
        $events = $sink->get_events();
        $sink->close();

        $this->assertFalse($DB->record_exists(registry::TABLE, ['id' => $source->id]));
        $this->assertTrue($DB->record_exists(registry::TABLE, ['id' => $other->id]));
        $this->assertFalse($DB->record_exists('local_oercourses_sync', ['sourceid' => $source->id]));
        $this->assertFalse($DB->record_exists('local_oercourses_index', ['sourceid' => $source->id]));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $page->cmid]));
        $this->assertInstanceOf(source_deleted::class, $events[0]);
        $this->assertSame($source->name, $events[0]->get_record_snapshot(registry::TABLE, $source->id)->name);
    }

    /**
     * Status counts.
     */
    public function test_count_by_status(): void {
        global $DB;
        $this->resetAfterTest();
        $DB->delete_records(registry::TABLE);
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $generator->create_source(['licensespdx' => 'MIT']);
        $generator->create_source(['licensespdx' => 'CC-BY-NC-4.0', 'enabled' => 0]);
        $generator->create_source(['licensespdx' => 'CC-BY-ND-4.0']);
        $generator->create_source();

        $this->assertSame(
            ['total' => 4, 'enabled' => 3, 'approved' => 1, 'review' => 1, 'blocked' => 1, 'pending' => 1],
            registry::count_by_status()
        );
    }

    /**
     * No ad hoc task is queued while the plugin or automatic checks are off.
     */
    public function test_no_queue_when_disabled(): void {
        $this->resetAfterTest();
        set_config('enabled', 0, 'local_oercourses');
        $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source();
        set_config('enabled', 1, 'local_oercourses');
        set_config('autoverify', 0, 'local_oercourses');
        $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source();
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks(verify_source_license::class));
    }

    /**
     * A name with a comparison is stored and shown in full; one that is too long is refused.
     */
    public function test_name_of_a_source(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $data = (object)['name' => 'Is n<30 enough? A & B', 'repourl' => 'https://github.com/example-uni/kurs', 'branch' => 'main',
            'subjecttags' => 'p<0.05, tests', 'description' => 'Reject if p<0.05'];
        $source = registry::create($data);
        $this->assertSame('Is n< 30 enough? A & B', $source->name);
        $this->assertStringContainsString('0.05', $source->subjecttags);
        $this->assertStringContainsString('0.05', $source->description);

        $data->name = str_repeat('ü', 255);
        $this->assertArrayNotHasKey('name', registry::validate($data, $source->id));
        $data->name .= 'ü';
        $this->assertArrayHasKey('name', registry::validate($data, $source->id));
        $data->name = '<b></b>';
        $this->assertArrayHasKey('name', registry::validate($data, $source->id));
    }
}
