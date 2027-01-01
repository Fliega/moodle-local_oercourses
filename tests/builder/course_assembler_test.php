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

#[CoversClass(course_assembler::class)]
#[CoversClass(book_builder::class)]
#[CoversClass(asset_localizer::class)]
#[CoversClass(attribution::class)]
#[CoversClass(job_manager::class)]
#[CoversClass(\local_oercourses\generation\catalogue::class)]
/**
 * Tests for course generation: jobs, the assembler, the Book builder and the asset localiser.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\builder\course_assembler
 * @covers     \local_oercourses\builder\book_builder
 * @covers     \local_oercourses\builder\asset_localizer
 * @covers     \local_oercourses\builder\attribution
 * @covers     \local_oercourses\generation\job_manager
 * @covers     \local_oercourses\generation\catalogue
 */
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
        $this->assertStringNotContainsString('#local-oercourses-module-', $chapters[2]->content);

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
     * Fails when HTML holds anything that runs: event handlers, scripts, frames or script links.
     *
     * @param string $html HTML
     */
    private function assert_harmless(string $html): void {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        foreach ($dom->getElementsByTagName('*') as $element) {
            $this->assertNotContains($element->nodeName, ['script', 'svg', 'iframe', 'object', 'embed', 'form']);
            foreach ($element->attributes as $attribute) {
                $this->assertStringStartsNotWith('on', $attribute->nodeName);
                $this->assertStringStartsNotWith('javascript:', strtolower(trim($attribute->nodeValue)));
            }
        }
    }

    /**
     * HTML from a repository is cleaned when a Book is built and when it is updated; links and images keep working.
     */
    public function test_repository_html_is_cleaned(): void {
        global $DB;
        $this->resetAfterTest();
        [$client, $category, , $ids] = $this->setup_sources();
        // In the last paragraph every attribute is harmless until the image source and the link are rewritten as text.
        $client->files['lessons/varianz.md'] = "# Varianz\n\nSee [Statistik](01_statistik.md).\n\n" .
            "![Histogram](img/histogram.png)\n\n" .
            "<script>alert(1)</script>\n\n<svg onload=\"alert(1)\"></svg>\n\n<iframe src=\"https://example.com\"></iframe>\n\n" .
            "Text <img src=\"x.png\" onerror=\"alert(1)\"> and [link](javascript:alert(1)).\n\n" .
            "<p><img alt=\"src='\" src=\"img/histogram.png\"> it's <a title=\" onmouseover=alert(1) x\" href=\"y.md\">y</a></p>\n";
        $notebook = ['metadata' => [], 'nbformat' => 4, 'cells' => [
            ['cell_type' => 'markdown', 'source' => "# Lineare Regression\n\n<b onclick=\"alert(1)\">Bold</b>"],
            ['cell_type' => 'code', 'source' => 'df', 'outputs' => [['output_type' => 'execute_result',
                'data' => ['text/html' => '<table onclick="alert(1)"><tr><td>42</td></tr></table><script>alert(1)</script>']]]],
        ]];
        $client->files['lessons/02_regression.ipynb'] = json_encode($notebook);

        $job = job_manager::create(
            ['sections' => [['title' => 'A', 'items' => $ids]]],
            ['fullname' => 'Advanced Networking', 'shortname' => 'AN2', 'categoryid' => $category->id],
            false
        );
        $job = (new course_assembler($client))->run((int)$job->id);
        $this->assertSame(job_manager::STATUS_COMPLETED, $job->status, (string)$job->message);

        $sync = $DB->get_record('local_oercourses_sync', ['courseid' => $job->courseid, 'filepath' => 'lessons/varianz.md']);
        $statistik = $DB->get_field('local_oercourses_sync', 'cmid', ['courseid' => $job->courseid,
            'filepath' => 'lessons/01_statistik.md']);
        $bookid = (int)$DB->get_field('course_modules', 'instance', ['id' => $sync->cmid]);
        $content = $this->book_content($bookid);
        $this->assert_harmless($content);
        $this->assertStringContainsString('/mod/book/view.php?id=' . $statistik, $content);
        $this->assertStringContainsString('src="@@PLUGINFILE@@/histogram.png"', $content);
        $this->assertStringContainsString('local-oercourses-attribution', $content);
        $this->assertSame(book_builder::content_hash($bookid), $sync->contenthash);

        $cmid = $DB->get_field('local_oercourses_sync', 'cmid', ['courseid' => $job->courseid,
            'filepath' => 'lessons/02_regression.ipynb']);
        $content = $this->book_content((int)$DB->get_field('course_modules', 'instance', ['id' => $cmid]));
        $this->assert_harmless($content);
        $this->assertStringContainsString('42', $content);
        $this->assertStringContainsString('local-oercourses-lang-python', $content);

        // The same for an update.
        $source = \local_oercourses\source\registry::get((int)$sync->sourceid);
        $document = (new course_assembler($client))->load($source, $client->commit, 'lessons/varianz.md')['document'];
        $result = (new book_builder($client))->update((int)$sync->cmid, $document, $source, $client->commit, 'lessons/varianz.md');
        $content = $this->book_content($bookid);
        $this->assert_harmless($content);
        $this->assertStringContainsString('Statistik', $content);
        $this->assertSame(book_builder::content_hash($bookid), $result['contenthash']);
    }

    /**
     * All chapters of a Book as one text.
     *
     * @param int $bookid Book id
     * @return string
     */
    private function book_content(int $bookid): string {
        global $DB;
        return implode('', $DB->get_fieldset_select('book_chapters', 'content', 'bookid = ?', [$bookid]));
    }

    /**
     * Only images are copied to the site, judged by their name and their content.
     */
    public function test_only_images_are_stored(): void {
        global $DB;
        $this->resetAfterTest();
        [$client, $category, , $ids] = $this->setup_sources();
        $client->files['lessons/img/page.html'] = '<html><script>alert(1)</script></html>';
        $client->files['lessons/img/fake.png'] = '<html><script>alert(1)</script></html>';
        $client->files['lessons/varianz.md'] = "# Varianz\n\n![A](img/page.html)\n\n![B](img/fake.png)\n\n![C](img/histogram.png)";
        $job = job_manager::create(
            ['sections' => [['title' => 'A', 'items' => [$ids[1]]]]],
            ['fullname' => 'Advanced Networking', 'shortname' => 'AN3', 'categoryid' => $category->id],
            false
        );
        $job = (new course_assembler($client))->run((int)$job->id);
        $this->assertSame(job_manager::STATUS_COMPLETED, $job->status, (string)$job->message);
        $cmid = (int)$DB->get_field('local_oercourses_sync', 'cmid', ['courseid' => $job->courseid]);
        $files = get_file_storage()->get_area_files(
            \context_module::instance($cmid)->id,
            'mod_book',
            'chapter',
            false,
            'id',
            false
        );
        $names = array_values(array_map(fn($file) => $file->get_filename(), $files));
        $this->assertSame(['histogram.png'], $names);
        foreach (['lessons/img/page.html', 'lessons/img/fake.png'] as $path) {
            $this->assertStringContainsString(get_string('warningnotanimage', 'local_oercourses', $path), (string)$job->message);
        }
    }

    /**
     * Images beyond the size limit of a course request stay on GitHub.
     */
    public function test_image_budget(): void {
        $this->resetAfterTest();
        [$client] = $this->setup_sources();
        $client->files['lessons/img/second.png'] = $client->files['lessons/img/histogram.png'];
        $source = (object)['repoowner' => 'example-uni', 'reponame' => 'kurs', 'licensespdx' => 'MIT'];
        $localizer = new asset_localizer($client, $source, $client->commit, 'lessons/a.md', [], 10);
        $html = $localizer->localise(
            '<img src="img/histogram.png" alt=""><img src="img/second.png" alt="">',
            \context_system::instance(),
            'local_oercourses',
            'test',
            0
        );
        $this->assertStringContainsString('src="@@PLUGINFILE@@/histogram.png"', $html);
        $this->assertStringNotContainsString('@@PLUGINFILE@@/second.png', $html);
        $this->assertStringContainsString('example-uni/kurs', $html);
        $this->assertCount(1, $localizer->warnings);
    }

    /**
     * Images may shrink to the width of the page, whatever their tag looks like.
     */
    public function test_images_fit(): void {
        $this->resetAfterTest();
        [$client] = $this->setup_sources();
        $source = (object)['repoowner' => 'example-uni', 'reponame' => 'kurs', 'licensespdx' => 'MIT'];
        $localizer = new asset_localizer($client, $source, $client->commit, 'lessons/a.md');
        $html = $localizer->localise(
            '<img src="img/histogram.png" alt="a > b"><img class="wide" src="img/histogram.png" alt="">'
                . '<img class="img-fluid" src="img/histogram.png" alt="">',
            \context_system::instance(),
            'local_oercourses',
            'test',
            0
        );
        $this->assertSame(3, substr_count($html, 'img-fluid'));
        $this->assertStringContainsString('<img class="img-fluid" src="@@PLUGINFILE@@/histogram.png" alt="a > b">', $html);
        $this->assertStringContainsString('class="wide img-fluid"', $html);
    }

    /**
     * Images of the repository are stored although the material names them by their full address.
     */
    public function test_full_addresses(): void {
        $this->resetAfterTest();
        [$client] = $this->setup_sources();
        $source = (object)['repoowner' => 'example-uni', 'reponame' => 'kurs', 'licensespdx' => 'MIT'];
        $localizer = new asset_localizer($client, $source, $client->commit, 'lessons/a.md');
        $localise = fn(string $src): string => $localizer->localise(
            '<img src="' . s($src) . '" alt="">',
            \context_system::instance(),
            'local_oercourses',
            'test',
            0
        );
        foreach (
            [
                'https://raw.githubusercontent.com/example-uni/kurs/main/lessons/img/histogram.png',
                'https://raw.githubusercontent.com/Example-Uni/Kurs/refs/heads/main/lessons/img/histogram.png?raw=true',
                'https://github.com/example-uni/kurs/raw/main/lessons/img/histogram.png',
                'https://github.com/example-uni/kurs/blob/main/lessons/img/histogram.png?raw=true',
                '//www.github.com/example-uni/kurs/raw/main/lessons/img/histogram.png',
            ] as $src
        ) {
            $this->assertStringContainsString('src="@@PLUGINFILE@@/histogram.png"', $localise($src), $src);
        }
        $downloads = count($client->downloads);
        foreach (
            [
                'https://raw.githubusercontent.com/example-uni/other/main/lessons/img/histogram.png',
                'https://raw.githubusercontent.com/example-uni/kurs2/main/lessons/img/histogram.png',
                'https://example.org/github.com/example-uni/kurs/raw/main/lessons/img/histogram.png',
                'https://raw.githubusercontent.com.example.org/example-uni/kurs/main/lessons/img/histogram.png',
                'https://raw.githubusercontent.com/example-uni/kurs/main/../../../histogram.png',
            ] as $src
        ) {
            $this->assertStringContainsString('src="' . s($src) . '"', $localise($src));
        }
        $this->assertCount($downloads, $client->downloads);

        // An image that is not in this commit any more, and a file that is no image, stay links.
        $gone = 'https://raw.githubusercontent.com/example-uni/kurs/old/img/gone.png';
        $this->assertStringContainsString('src="' . $gone . '"', $localise($gone));
        $this->assertSame([], $localizer->warnings);
        $page = 'https://github.com/example-uni/kurs/raw/main/lessons/page.html';
        $this->assertStringContainsString('src="' . $page . '"', $localise($page));
        $this->assertCount(1, $localizer->warnings);
    }

    /**
     * A source that was disabled after the request is not used any more.
     */
    public function test_disabled_source_stops_queued_job(): void {
        global $DB;
        $this->resetAfterTest();
        [$client, $category, , $ids] = $this->setup_sources();
        $job = job_manager::create(
            ['sections' => [['title' => 'A', 'items' => [$ids[0]]]]],
            ['fullname' => 'Advanced Networking', 'shortname' => 'AN4', 'categoryid' => $category->id],
            false
        );
        $DB->set_field(\local_oercourses\source\registry::TABLE, 'enabled', 0, ['name' => 'Grundlagen der Statistik']);
        $job = (new course_assembler($client))->run((int)$job->id);
        $this->assertSame(job_manager::STATUS_FAILED, $job->status);
        $this->assertStringContainsString(
            get_string('errorsourceunavailable', 'local_oercourses', 'Grundlagen der Statistik'),
            (string)$job->message
        );
        $this->assertSame(0, $DB->count_records('local_oercourses_sync', ['courseid' => $job->courseid]));
    }

    /**
     * A request that waits ends with a message when the person may no longer build in the category, or when the category
     * is gone. Nothing is downloaded or created.
     */
    public function test_lost_right_stops_queued_job(): void {
        global $DB;
        $this->resetAfterTest();
        [$client, $category, $teacher, $ids] = $this->setup_sources();
        $request = fn(string $shortname) => (int)job_manager::create(
            ['sections' => [['title' => 'A', 'items' => [$ids[0]]]]],
            ['fullname' => 'Advanced Networking', 'shortname' => $shortname, 'categoryid' => $category->id],
            false
        )->id;
        $jobs = [$request('LR1'), $request('LR2')];
        $courses = $DB->count_records('course');
        $client->downloads = [];
        role_unassign_all(['userid' => $teacher->id]);
        $sink = $this->redirectEvents();
        $results = [(new course_assembler($client))->run($jobs[0])];
        $category->delete_full(false);
        $results[] = (new course_assembler($client))->run($jobs[1]);
        $events = array_filter($sink->get_events(), fn($e) => $e instanceof \local_oercourses\event\course_generation_failed);
        $this->assertCount(2, $events);
        foreach ($results as $job) {
            $this->assertSame([job_manager::STATUS_FAILED, 0], [$job->status, $job->courseid]);
            $this->assertSame(get_string('errorcategorylost', 'local_oercourses'), $job->message);
        }
        $this->assertSame([], $client->downloads);
        $this->assertSame($courses, $DB->count_records('course'));
    }

    /**
     * Modules of a repository the person added need the right to add repositories, in any category, also when the
     * request runs.
     */
    public function test_lost_right_for_own_repositories(): void {
        global $DB;
        $this->resetAfterTest();
        [$client, $category, $teacher, $ids] = $this->setup_sources();
        $DB->execute('UPDATE {local_oercourses_sources} SET origin = ?, addedby = ?', ['custom', $teacher->id]);
        $cart = ['sections' => [['title' => 'A', 'items' => [$ids[0]]]]];
        $course = ['fullname' => 'Advanced Networking', 'shortname' => 'LR3', 'categoryid' => $category->id];
        $message = get_string('errorcustomright', 'local_oercourses');
        $this->assertSame(['cart' => $message], job_manager::check($cart, $course, true)['errors']);

        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('local/oercourses:usecustomrepos', CAP_ALLOW, $roleid, \context_system::instance()->id);
        $elsewhere = \context_coursecat::instance($this->getDataGenerator()->create_category()->id);
        role_assign($roleid, $teacher->id, $elsewhere);
        $jobs = [];
        foreach (['LR3', 'LR4'] as $shortname) {
            $jobs[] = (int)job_manager::create($cart, ['shortname' => $shortname] + $course, true)->id;
        }
        $this->assertSame(job_manager::STATUS_COMPLETED, (new course_assembler($client))->run($jobs[0])->status);
        role_unassign($roleid, $teacher->id, $elsewhere->id);
        $job = (new course_assembler($client))->run($jobs[1]);
        $this->assertSame([job_manager::STATUS_FAILED, 0, $message], [$job->status, $job->courseid, $job->message]);
    }

    /**
     * A file that stops the parser is reported for its module; the rest of the course is built.
     *
     * @dataProvider parser_error_provider
     * @param \Throwable|null $error What the parser throws, or null for a text that the Markdown library cannot convert
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('parser_error_provider')]
    public function test_file_that_stops_the_parser(?\Throwable $error): void {
        $this->resetAfterTest();
        [$client, $category, , $ids] = $this->setup_sources();
        $id = (int)job_manager::create(
            ['sections' => [['title' => 'A', 'items' => [$ids[0], $ids[2]]]]],
            ['fullname' => 'Advanced Networking', 'shortname' => 'PE1', 'categoryid' => $category->id],
            false
        )->id;
        $assembler = new class ($client) extends course_assembler {
            /** @var \Throwable|null Error of the parser. */
            public ?\Throwable $error = null;

            #[\Override]
            public function parse(string $path, string $content): \local_oercourses\parser\document {
                if (str_ends_with($path, '.ipynb')) {
                    if ($this->error) {
                        throw $this->error;
                    }
                    $path = 'broken.md';
                    $content = 'Text <table that never ends ' . str_repeat('word ', 200000);
                }
                return parent::parse($path, $content);
            }
        };
        $assembler->error = $error;
        $job = $assembler->run($id);
        $this->assertDebuggingCalled();
        $this->assertSame(job_manager::STATUS_COMPLETED, $job->status);
        $this->assertStringContainsString(
            get_string('errorunreadable', 'local_oercourses', 'lessons/02_regression.ipynb'),
            $job->message
        );
        $this->assertStringNotContainsString('internal detail', $job->message);
        $this->assertCount(1, get_fast_modinfo($job->courseid)->get_instances_of('book'));
    }

    /**
     * Errors of a parser.
     *
     * @return array[]
     */
    public static function parser_error_provider(): array {
        return [
            'PHP error' => [new \TypeError('internal detail')],
            'other exception' => [new \RuntimeException('internal detail')],
            'text the library cannot convert' => [null],
        ];
    }

    /**
     * While GitHub does not answer, a request waits without a course; afterwards the whole course is built.
     */
    public function test_outage_delays_job(): void {
        global $DB;
        $this->resetAfterTest();
        [$client, $category, , $ids] = $this->setup_sources();
        $request = fn(string $shortname) => (int)job_manager::create(
            ['sections' => [['title' => 'A', 'items' => [$ids[0], $ids[1]]]]],
            ['fullname' => 'Advanced Networking', 'shortname' => $shortname, 'categoryid' => $category->id],
            false
        )->id;
        $id = $request('AN5');
        $courses = $DB->count_records('course');
        $client->errors['lessons/varianz.md'] = new \local_oercourses\source\outage_exception('timed out');
        try {
            (new course_assembler($client))->run($id);
            $this->fail('The task has to fail, so that it is run again.');
        } catch (\local_oercourses\source\outage_exception $e) {
            $job = job_manager::get($id);
        }
        $this->assertSame([job_manager::STATUS_QUEUED, 0], [$job->status, $job->courseid]);
        $this->assertStringContainsString('timed out', $job->message);
        $this->assertSame($courses, $DB->count_records('course'));

        // After a day, what can be fetched is built.
        $late = $request('AN6');
        $DB->set_field(job_manager::TABLE, 'timecreated', time() - DAYSECS - 1, ['id' => $late]);
        $job = (new course_assembler($client))->run($late);
        $this->assertSame(job_manager::STATUS_COMPLETED, $job->status);
        $this->assertCount(1, get_fast_modinfo($job->courseid)->get_instances_of('book'));

        $client->errors = [];
        $job = (new course_assembler($client))->run($id);
        $this->assertSame([job_manager::STATUS_COMPLETED, null], [$job->status, $job->message]);
        $this->assertCount(2, get_fast_modinfo($job->courseid)->get_instances_of('book'));
    }

    /**
     * A course without a single module is removed, so its short name can be used again.
     */
    public function test_empty_course_is_removed(): void {
        global $DB;
        $this->resetAfterTest();
        [$client, $category, , $ids] = $this->setup_sources();
        $cart = ['sections' => [['title' => 'A', 'items' => [$ids[0]]]]];
        $course = ['fullname' => 'Advanced Networking', 'shortname' => 'AN7', 'categoryid' => $category->id];
        $job = job_manager::create($cart, $course, false);
        $file = $client->files['lessons/01_statistik.md'];
        unset($client->files['lessons/01_statistik.md']);
        $job = (new course_assembler($client))->run((int)$job->id);
        $this->assertSame([job_manager::STATUS_FAILED, 0], [$job->status, $job->courseid]);
        $this->assertFalse($DB->record_exists('course', ['shortname' => 'AN7']));

        $client->files['lessons/01_statistik.md'] = $file;
        $job = job_manager::create($cart, $course, false);
        $this->assertSame(job_manager::STATUS_COMPLETED, (new course_assembler($client))->run((int)$job->id)->status);
    }

    /**
     * A request whose build was stopped half-way ends as failed instead of showing "Building" for ever.
     */
    public function test_interrupted_job_fails(): void {
        $this->resetAfterTest();
        [$client, $category, , $ids] = $this->setup_sources();
        $job = job_manager::create(
            ['sections' => [['title' => 'A', 'items' => [$ids[0]]]]],
            ['fullname' => 'Advanced Networking', 'shortname' => 'AN8', 'categoryid' => $category->id],
            false
        );
        job_manager::update((int)$job->id, ['status' => job_manager::STATUS_RUNNING, 'progress' => 35]);
        $job = (new course_assembler($client))->run((int)$job->id);
        $this->assertSame(job_manager::STATUS_FAILED, $job->status);
        $this->assertSame(get_string('errorinterrupted', 'local_oercourses'), $job->message);
    }

    /**
     * A request that comes up while the plugin is switched off is kept for later.
     */
    public function test_disabled_plugin_keeps_job(): void {
        $this->resetAfterTest();
        [, $category, $teacher, $ids] = $this->setup_sources();
        $job = job_manager::create(
            ['sections' => [['title' => 'A', 'items' => [$ids[0]]]]],
            ['fullname' => 'Advanced Networking', 'shortname' => 'AN9', 'categoryid' => $category->id],
            false
        );
        set_config('enabled', 0, 'local_oercourses');
        $class = \local_oercourses\task\generate_course::class;
        $task = \core\task\manager::get_next_adhoc_task(time(), true, $class);
        $this->expectOutputRegex('/stays queued/');
        $task->execute();
        \core\task\manager::adhoc_task_complete($task);
        $tasks = array_values(\core\task\manager::get_adhoc_tasks($class));
        $this->assertCount(1, $tasks);
        $this->assertEquals($job->id, $tasks[0]->get_custom_data()->jobid);
        $this->assertEquals($teacher->id, $tasks[0]->get_userid());
        $this->assertGreaterThan(time() + MINSECS, $tasks[0]->get_next_run_time());
    }

    /**
     * A user can have a limited number of requests waiting; abandoned ones do not count.
     */
    public function test_open_job_limit(): void {
        global $DB;
        $this->resetAfterTest();
        [, $category, , $ids] = $this->setup_sources();
        $cart = ['sections' => [['title' => 'A', 'items' => [$ids[0]]]]];
        $details = fn(int $n): array => ['fullname' => 'Advanced Networking', 'shortname' => 'LIMIT' . $n,
            'categoryid' => $category->id];
        for ($i = 1; $i <= job_manager::MAX_OPEN_JOBS; $i++) {
            $this->assertSame([], job_manager::check($cart, $details($i), false)['errors']);
            $job = job_manager::create($cart, $details($i), false);
        }
        $this->assertSame(['jobs'], array_keys(job_manager::check($cart, $details(99), false)['errors']));

        $DB->set_field(job_manager::TABLE, 'timemodified', time() - 2 * DAYSECS, ['id' => $job->id]);
        $this->assertSame([], job_manager::check($cart, $details(99), false)['errors']);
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

    /**
     * Two images of the same name in different folders are two images, each shown where it belongs.
     */
    public function test_images_with_the_same_name(): void {
        $this->resetAfterTest();
        [$client] = $this->setup_sources();
        $png = $client->files['lessons/img/histogram.png'];
        // The bytes after the image differ, so that the two files can be told apart.
        $client->files['lessons/week1/plot.png'] = $png . 'one';
        $client->files['lessons/week2/plot.png'] = $png . 'two';
        $source = (object)['repoowner' => 'example-uni', 'reponame' => 'kurs', 'licensespdx' => 'MIT'];
        $localizer = new asset_localizer($client, $source, $client->commit, 'lessons/a.md');
        $context = \context_system::instance();
        $html = $localizer->localise(
            '<img src="week1/plot.png" alt=""><img src="week2/plot.png" alt=""><img src="week1/plot.png" alt="">',
            $context,
            'local_oercourses',
            'test',
            0
        );
        preg_match_all('~src="@@PLUGINFILE@@/([^"]+)"~', $html, $m);
        $contents = array_map(fn($name) => substr(get_file_storage()->get_file(
            $context->id,
            'local_oercourses',
            'test',
            0,
            '/',
            rawurldecode($name)
        )->get_content(), -3), $m[1]);
        $this->assertSame(['one', 'two', 'one'], $contents);
        $this->assertSame('plot.png', $m[1][0]);
    }

    /**
     * A picture of several megabytes that is saved inside a notebook ends up in the Book, and the text around it too.
     */
    public function test_large_image_in_a_notebook(): void {
        global $DB;
        $this->resetAfterTest();
        [$client, $category, , $ids] = $this->setup_sources();
        $png = $client->files['lessons/img/histogram.png'] . random_bytes(2 * 1024 * 1024);
        $client->files['lessons/02_regression.ipynb'] = json_encode(['metadata' => [], 'nbformat' => 4, 'cells' => [
            ['cell_type' => 'markdown', 'source' => "# Lineare Regression\n\nBefore the picture."],
            ['cell_type' => 'code', 'source' => 'plt.show()', 'outputs' => [['output_type' => 'display_data',
                'data' => ['image/png' => base64_encode($png)]]]],
            ['cell_type' => 'markdown', 'source' => 'After the picture.'],
        ]]);
        $job = job_manager::create(
            ['sections' => [['title' => 'A', 'items' => [$ids[2]]]]],
            ['fullname' => 'Regression', 'shortname' => 'REG', 'categoryid' => $category->id],
            false
        );
        $job = (new course_assembler($client))->run((int)$job->id);
        $this->assertSame(job_manager::STATUS_COMPLETED, $job->status, (string)$job->message);
        $cmid = (int)$DB->get_field('local_oercourses_sync', 'cmid', ['courseid' => $job->courseid]);
        $content = $this->book_content((int)$DB->get_field('course_modules', 'instance', ['id' => $cmid]));
        $this->assertStringContainsString('Before the picture.', $content);
        $this->assertStringContainsString('After the picture.', $content);
        $this->assertStringNotContainsString('data:image', $content);
        $contextid = \context_module::instance($cmid)->id;
        $files = get_file_storage()->get_area_files($contextid, 'mod_book', 'chapter', false, 'id', false);
        $this->assertSame([strlen($png)], array_values(array_map(fn($file) => (int)$file->get_filesize(), $files)));
    }

    /**
     * The data of a person are deleted while a request waits: it ends, and no course appears for nobody.
     */
    public function test_deleted_person(): void {
        global $DB;
        $this->resetAfterTest();
        [$client, $category, $teacher, $ids] = $this->setup_sources();
        $job = job_manager::create(
            ['sections' => [['title' => 'A', 'items' => [$ids[0]]]]],
            ['fullname' => 'Statistik', 'shortname' => 'ST9', 'categoryid' => $category->id],
            false
        );
        \local_oercourses\privacy\provider::delete_data_for_user(new \core_privacy\local\request\approved_contextlist(
            $teacher,
            'local_oercourses',
            [\context_system::instance()->id]
        ));
        // Cron runs as an administrator, who has all rights.
        $this->setAdminUser();
        $job = (new course_assembler($client))->run((int)$job->id);
        $this->assertSame(job_manager::STATUS_FAILED, $job->status);
        $this->assertFalse($DB->record_exists('course', ['shortname' => 'ST9']));
    }

    /**
     * Names that are too long are refused at the form, not by the database in the background.
     */
    public function test_long_names(): void {
        $this->resetAfterTest();
        [, $category, , $ids] = $this->setup_sources();
        $check = fn(string $full, string $short): array => array_keys(job_manager::check(
            ['sections' => [['title' => 'A', 'items' => [$ids[0]]]]],
            ['fullname' => $full, 'shortname' => $short, 'categoryid' => $category->id],
            false
        )['errors']);
        $this->assertSame([], $check(str_repeat('ü', job_manager::MAX_FULLNAME), str_repeat('ü', job_manager::MAX_SHORTNAME)));
        $this->assertSame(
            ['fullname', 'shortname'],
            $check(str_repeat('ü', job_manager::MAX_FULLNAME + 1), str_repeat('ü', job_manager::MAX_SHORTNAME + 1))
        );
    }
}
