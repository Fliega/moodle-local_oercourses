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

namespace local_oercourses\builder;

use local_oercourses\event\course_generated;
use local_oercourses\event\course_generation_requested;
use local_oercourses\generation\job_manager;
use local_oercourses\source\indexer;
use local_oercourses\tests\fake_github_client;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_github_client.php');

/**
 * Tests for course generation: jobs, the assembler, the Book builder and the asset localiser.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\builder\course_assembler
 * @covers     \local_oercourses\builder\book_builder
 * @covers     \local_oercourses\builder\asset_localizer
 * @covers     \local_oercourses\builder\attribution
 * @covers     \local_oercourses\generation\job_manager
 * @covers     \local_oercourses\generation\catalogue
 */
#[CoversClass(course_assembler::class)]
#[CoversClass(book_builder::class)]
#[CoversClass(asset_localizer::class)]
#[CoversClass(attribution::class)]
#[CoversClass(job_manager::class)]
#[CoversClass(\local_oercourses\generation\catalogue::class)]
final class course_assembler_test extends \advanced_testcase {
    /**
     * Sets up two indexed sources and a teacher.
     *
     * @return array{0: fake_github_client, 1: \stdClass, 2: \stdClass, 3: int[]}
     */
    private function setup_sources(): array {
        global $DB;
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
        $client = new fake_github_client([
            'lessons/01_statistik.md' => file_get_contents(__DIR__ . '/../fixtures/statistik.md'),
            'lessons/varianz.md' => "# Varianz\n\nBack to [Statistik](01_statistik.md).",
            'lessons/02_regression.ipynb' => file_get_contents(__DIR__ . '/../fixtures/regression.ipynb'),
            'lessons/img/histogram.png' => $png,
        ]);
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $mit = $generator->create_source(['licensespdx' => 'MIT', 'name' => 'Advanced Networking']);
        $bysa = $generator->create_source(['licensespdx' => 'CC-BY-SA-4.0', 'name' => 'Grundlagen der Statistik']);
        (new indexer($client))->index($mit->id);
        (new indexer($client))->index($bysa->id);
        $ids = [
            (int)$DB->get_field(indexer::TABLE, 'id', ['sourceid' => $bysa->id, 'filepath' => 'lessons/01_statistik.md']),
            (int)$DB->get_field(indexer::TABLE, 'id', ['sourceid' => $bysa->id, 'filepath' => 'lessons/varianz.md']),
            (int)$DB->get_field(indexer::TABLE, 'id', ['sourceid' => $mit->id, 'filepath' => 'lessons/02_regression.ipynb']),
        ];

        $teacher = $this->getDataGenerator()->create_user(['firstname' => 'Lena', 'lastname' => 'Müller']);
        $category = $this->getDataGenerator()->create_category(['name' => 'Informatik']);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'coursecreator']);
        role_assign($roleid, $teacher->id, \context_coursecat::instance($category->id));
        $this->setUser($teacher);
        return [$client, $category, $teacher, $ids];
    }

    /**
     * A full run: hidden course, sections, Books with chapters, stored images, links and the sync mapping.
     */
    public function test_generate_course(): void {
        global $DB;
        $this->resetAfterTest();
        [$client, $category, $teacher, $ids] = $this->setup_sources();

        $cart = ['sections' => [
            ['title' => 'Woche 1', 'items' => [$ids[0], $ids[1]]],
            ['title' => 'Week 2', 'items' => [$ids[2]]],
        ]];
        $details = ['fullname' => 'Grundlagen des maschinellen Lernens', 'shortname' => 'GML1', 'categoryid' => $category->id];

        $sink = $this->redirectEvents();
        $job = job_manager::create($cart, $details, false);
        $this->assertSame('CC-BY-SA-4.0', $job->resolvedlicense);
        $this->assertSame(job_manager::STATUS_QUEUED, $job->status);

        $job = (new course_assembler($client))->run((int)$job->id);
        $events = $sink->get_events();
        $sink->close();

        $this->assertSame(job_manager::STATUS_COMPLETED, $job->status, (string)$job->message);
        $this->assertSame(100, $job->progress);
        $course = get_course($job->courseid);
        $this->assertEquals(0, $course->visible);
        $this->assertStringContainsString('CC-BY-SA-4.0', $course->summary);
        $this->assertTrue(is_enrolled(\context_course::instance($course->id), $teacher->id));

        $modinfo = get_fast_modinfo($course);
        $this->assertSame('Woche 1', $modinfo->get_section_info(1)->name);
        $books = $modinfo->get_instances_of('book');
        $this->assertCount(3, $books);
        $this->assertCount(3, $DB->get_records('local_oercourses_sync', ['courseid' => $course->id]));

        // The Markdown Book: chapters, maths, stored image, link to the other module, attribution.
        $statistik = $DB->get_record('book', ['course' => $course->id, 'name' => 'Grundlagen der Statistik']);
        $chapters = array_values($DB->get_records('book_chapters', ['bookid' => $statistik->id], 'pagenum'));
        $this->assertSame(
            ['Grundlagen der Statistik', 'Mittelwert', 'Gewichteter Mittelwert', 'Varianz'],
            array_column($chapters, 'title')
        );
        $this->assertStringContainsString('src="@@PLUGINFILE@@/histogram.png"', $chapters[1]->content);
        $this->assertStringContainsString('alt="Histogram of the sample"', $chapters[1]->content);
        $cm = get_coursemodule_from_instance('book', $statistik->id);
        $this->assertTrue(get_file_storage()->file_exists(
            \context_module::instance($cm->id)->id,
            'mod_book',
            'chapter',
            $chapters[1]->id,
            '/',
            'histogram.png'
        ));
        $varianzcm = $DB->get_field('local_oercourses_sync', 'cmid', ['courseid' => $course->id,
            'filepath' => 'lessons/varianz.md']);
        $this->assertStringContainsString('/mod/book/view.php?id=' . $varianzcm, $chapters[2]->content);
        $this->assertStringContainsString('https://numpy.org', $chapters[2]->content);
        $this->assertStringContainsString('local-oercourses-attribution', $chapters[0]->content);
        $this->assertStringNotContainsString('local-oercourses-module:', $chapters[2]->content);

        // The notebook Book: Colab link and output image stored as a file.
        $regression = $DB->get_record('book', ['course' => $course->id, 'name' => 'Lineare Regression']);
        $first = $DB->get_record('book_chapters', ['bookid' => $regression->id, 'pagenum' => 1]);
        $this->assertStringContainsString('https://colab.research.google.com/github/', $first->content);
        $second = $DB->get_record('book_chapters', ['bookid' => $regression->id, 'pagenum' => 2]);
        $this->assertMatchesRegularExpression('~@@PLUGINFILE@@/output-[0-9a-f]{12}\.png~', $second->content);

        // The stored hash matches the content, so later teacher edits can be detected.
        $sync = $DB->get_record('local_oercourses_sync', ['cmid' => $cm->id]);
        $this->assertSame(book_builder::content_hash((int)$statistik->id), $sync->contenthash);

        $classes = array_map('get_class', $events);
        $this->assertContains(course_generation_requested::class, $classes);
        $generated = array_values(array_filter($events, fn($e) => $e instanceof course_generated))[0];
        $this->assertSame(0, (int)$generated->userid);
        $this->assertEquals($teacher->id, $generated->relateduserid);
        $this->assertTrue($generated->other['automatic']);
        $this->assertStringContainsString('3 modules', $generated->get_description());
    }

    /**
     * Requests are checked: empty cart, taken short name, licences that cannot be combined.
     */
    public function test_check(): void {
        $this->resetAfterTest();
        [$client, $category, $teacher, $ids] = $this->setup_sources();
        $this->getDataGenerator()->create_course(['shortname' => 'TAKEN']);

        $check = job_manager::check(
            ['sections' => [['title' => 'A', 'items' => []]]],
            ['fullname' => '', 'shortname' => 'TAKEN', 'categoryid' => $category->id],
            false
        );
        $this->assertSame(['cart', 'fullname', 'shortname'], array_keys($check['errors']));

        $nc = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source([
            'licensespdx' => 'CC-BY-NC-4.0']);
        \local_oercourses\source\registry::approve_license($nc->id);
        (new indexer($client))->index($nc->id);
        $ncid = (int)$GLOBALS['DB']->get_field(indexer::TABLE, 'id', ['sourceid' => $nc->id, 'filepath' => 'lessons/varianz.md']);
        $check = job_manager::check(
            ['sections' => [['title' => 'A', 'items' => [$ids[0], $ncid]]]],
            ['fullname' => 'X', 'shortname' => 'X1', 'categoryid' => $category->id],
            false
        );
        $this->assertArrayHasKey('cart', $check['errors']);

        $other = $this->getDataGenerator()->create_category();
        $check = job_manager::check(
            ['sections' => [['title' => 'A', 'items' => [$ids[0]]]]],
            ['fullname' => 'X', 'shortname' => 'X1', 'categoryid' => $other->id],
            false
        );
        $this->assertSame(['categoryid'], array_keys($check['errors']));
    }

    /**
     * Modules that fail are reported and the rest of the course is built.
     */
    public function test_partial_failure(): void {
        $this->resetAfterTest();
        [$client, $category, $teacher, $ids] = $this->setup_sources();
        $job = job_manager::create(
            ['sections' => [['title' => 'A', 'items' => [$ids[0], $ids[1]]]]],
            ['fullname' => 'Advanced Networking', 'shortname' => 'AN1', 'categoryid' => $category->id],
            false
        );
        unset($client->files['lessons/varianz.md']);
        $job = (new course_assembler($client))->run((int)$job->id);
        $this->assertSame(job_manager::STATUS_COMPLETED, $job->status);
        $this->assertStringContainsString('Varianz', (string)$job->message);
        $this->assertCount(1, get_fast_modinfo($job->courseid)->get_instances_of('book'));
    }

    /**
     * Attribution links.
     */
    public function test_attribution(): void {
        $this->assertSame('https://creativecommons.org/licenses/by-sa/4.0/', attribution::license_url('CC-BY-SA-4.0'));
        $this->assertSame('https://spdx.org/licenses/Apache-2.0.html', attribution::license_url('Apache-2.0'));
        $this->assertNull(attribution::license_url(null));
        $source = (object)['repoowner' => 'example-uni', 'reponame' => 'kurs'];
        $this->assertSame(
            'https://github.com/example-uni/kurs/blob/' . str_repeat('a', 40) . '/a%20b/c.ipynb',
            attribution::blob_url($source, str_repeat('a', 40), 'a b/c.ipynb')
        );
    }
}
