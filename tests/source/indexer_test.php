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

use local_oercourses\event\source_indexed;
use local_oercourses\tests\fake_github_client;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_github_client.php');

#[CoversClass(indexer::class)]
#[CoversClass(\local_oercourses\task\index_source::class)]
#[CoversClass(\local_oercourses\task\index_sources::class)]
/**
 * Tests for the module indexer.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\source\indexer
 * @covers     \local_oercourses\task\index_source
 * @covers     \local_oercourses\task\index_sources
 */
final class indexer_test extends \advanced_testcase {
    /**
     * Files of the fake repository.
     *
     * @return array<string, string>
     */
    private function files(): array {
        return [
            'lessons/01_statistik.md' => file_get_contents(__DIR__ . '/../fixtures/statistik.md'),
            'lessons/02_regression.ipynb' => file_get_contents(__DIR__ . '/../fixtures/regression.ipynb'),
            'README.md' => "# Kurs\n\nOverview.",
            'LICENSE.md' => 'MIT',
            'translations/de/README.md' => '# Kurs',
            '.github/ISSUE.md' => 'x',
            'img/histogram.png' => 'png',
        ];
    }

    /**
     * A first run indexes the course files; a second run with the same commit reads nothing.
     */
    public function test_index(): void {
        global $DB;
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source(['licensespdx' => 'MIT']);
        $client = new fake_github_client($this->files());

        $sink = $this->redirectEvents();
        $stats = (new indexer($client))->index($source->id);
        $events = array_values(array_filter($sink->get_events(), fn($e) => $e instanceof source_indexed));
        $sink->close();

        $this->assertSame('indexed', $stats['status']);
        $this->assertSame(3, $stats['added']);
        $rows = $DB->get_records(indexer::TABLE, ['sourceid' => $source->id], 'filepath');
        $paths = array_column($rows, 'filepath');
        // Databases sort upper and lower case differently.
        sort($paths, SORT_STRING);
        $this->assertSame(['README.md', 'lessons/01_statistik.md', 'lessons/02_regression.ipynb'], $paths);
        $notebook = $DB->get_record(indexer::TABLE, ['sourceid' => $source->id, 'filepath' => 'lessons/02_regression.ipynb']);
        $this->assertSame('Lineare Regression', $notebook->moduletitle);
        $this->assertSame('ipynb', $notebook->filetype);
        $this->assertEquals(3, $notebook->chapters);
        $this->assertSame('Matplotlib, Scikit-learn', $notebook->frameworks);
        $this->assertEquals(1, $notebook->browserready);
        $this->assertSame($client->commit, $notebook->commitsha);
        $this->assertCount(1, $events);
        $this->assertSame($client->commit, $events[0]->other['commit']);
        $this->assertSame($client->commit, registry::get($source->id)->commitsha);

        // Same commit: nothing is downloaded again.
        $client->downloads = [];
        $this->assertSame('unchanged', (new indexer($client))->index($source->id)['status']);
        $this->assertSame([], $client->downloads);

        // New commit, one file changed and one removed: only the changed file is read.
        $client->commit = str_repeat('b', 40);
        $client->files['README.md'] = "# Kurs\n\nNew overview.";
        unset($client->files['lessons/01_statistik.md']);
        $stats = (new indexer($client))->index($source->id);
        $this->assertSame(['README.md'], $client->downloads);
        $this->assertSame([1, 1, 1], [$stats['updated'], $stats['unchanged'], $stats['removed']]);
    }

    /**
     * Sources that are disabled or not approved are skipped; a missing branch is an error.
     */
    public function test_skip_and_errors(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $client = new fake_github_client($this->files());
        $review = $generator->create_source(['licensespdx' => 'CC-BY-NC-4.0']);
        $this->assertSame('skipped', (new indexer($client))->index($review->id)['status']);
        $disabled = $generator->create_source(['licensespdx' => 'MIT', 'enabled' => 0]);
        $this->assertSame('skipped', (new indexer($client))->index($disabled->id)['status']);

        $missing = $generator->create_source(['licensespdx' => 'MIT', 'branch' => 'missing']);
        $this->expectException(\moodle_exception::class);
        (new indexer($client))->index($missing->id);
    }

    /**
     * A file that stops the parser counts as failed. The other files are read, and the run has an end.
     *
     * @dataProvider parser_error_provider
     * @param \Throwable $error What the parser throws
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('parser_error_provider')]
    public function test_file_that_stops_the_parser(\Throwable $error): void {
        global $DB;
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source(['licensespdx' => 'MIT']);
        $client = new fake_github_client(['a.md' => '# A', 'b.md' => '# B', 'c.md' => '# C']);
        $client->errors['b.md'] = $error;
        $stats = (new indexer($client))->index($source->id);
        $this->assertDebuggingCalled();
        $this->assertSame(['indexed', 2, 1], [$stats['status'], $stats['added'], $stats['failed']]);
        $this->assertSame($client->commit, $DB->get_field('local_oercourses_sources', 'commitsha', ['id' => $source->id]));
    }

    /**
     * Errors of a parser.
     *
     * @return array[]
     */
    public static function parser_error_provider(): array {
        return [
            'PHP error' => [new \TypeError('must be of type array, string given')],
            'other exception' => [new \RuntimeException('internal detail')],
        ];
    }

    /**
     * A text that the Markdown library cannot convert is left out of the index, the files next to it are read.
     */
    public function test_file_the_library_cannot_convert(): void {
        global $DB;
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source(['licensespdx' => 'MIT']);
        $client = new fake_github_client([
            'a.md' => '# A',
            'b.md' => "# B\n\nText <table that never ends " . str_repeat('word ', 200000),
            'c.md' => '# C',
        ]);
        $stats = (new indexer($client))->index($source->id);
        $this->assertDebuggingCalled();
        $this->assertSame(['indexed', 2, 1], [$stats['status'], $stats['added'], $stats['failed']]);
        $this->assertSame(['a.md', 'c.md'], array_values($DB->get_fieldset_sql(
            'SELECT filepath FROM {local_oercourses_index} WHERE sourceid = ? ORDER BY filepath',
            [$source->id]
        )));
    }

    /**
     * Approving a licence queues an index run; the scheduled task queues stale sources.
     */
    public function test_queueing(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $source = $generator->create_source(['licensespdx' => 'CC-BY-NC-4.0']);
        registry::approve_license($source->id);
        $tasks = \core\task\manager::get_adhoc_tasks(\local_oercourses\task\index_source::class);
        $this->assertNotEmpty(array_filter($tasks, fn($t) => (int)$t->get_custom_data()->sourceid === $source->id));

        ob_start();
        (new \local_oercourses\task\index_sources())->execute();
        $output = ob_get_clean();
        $this->assertStringContainsString('Queued index runs for', $output);
    }

    /**
     * Install and upgrade queue every usable source; "Index now" queues only sources without modules and logs it.
     */
    public function test_queue_usable_and_missing(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $DB->delete_records('task_adhoc');
        $DB->delete_records(registry::TABLE);
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $indexed = $generator->create_source(['licensespdx' => 'MIT']);
        $waiting = $generator->create_source(['licensespdx' => 'MIT']);
        $generator->create_source(['licensespdx' => 'CC-BY-ND-4.0']);
        $generator->create_module_index(['sourceid' => $indexed->id, 'filepath' => 'a.md', 'moduletitle' => 'A']);
        $DB->set_field(registry::TABLE, 'lastindexed', time(), ['id' => $indexed->id]);
        $DB->delete_records('task_adhoc');

        $this->assertSame(2, indexer::queue_usable(true));
        $tasks = \core\task\manager::get_adhoc_tasks(\local_oercourses\task\index_source::class);
        $force = [];
        foreach ($tasks as $task) {
            $force[(int)$task->get_custom_data()->sourceid] = (bool)$task->get_custom_data()->force;
        }
        ksort($force);
        $expected = [$indexed->id => true, $waiting->id => false];
        ksort($expected);
        $this->assertSame($expected, $force);

        $DB->delete_records('task_adhoc');
        $sink = $this->redirectEvents();
        $this->assertSame(1, indexer::queue_missing());
        $events = array_values(array_filter(
            $sink->get_events(),
            fn($e) => $e instanceof \local_oercourses\event\index_requested
        ));
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertSame($waiting->id, (int)$events[0]->objectid);
        $this->assertSame((int)get_admin()->id, (int)$events[0]->userid);
        $this->assertStringContainsString("'$waiting->id'", $events[0]->get_description());
        $this->assertNotEmpty($events[0]->get_name());
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(\local_oercourses\task\index_source::class));
    }

    /**
     * Search keywords come from chapter titles, learning objectives and imported libraries.
     */
    public function test_keywords(): void {
        $markdown = "# Faltungsnetze\n\n## Lernziele\n\n- Padding und Stride verstehen\n\n## Pooling layers\n\n" .
            "\x60\x60\x60python\nimport torch\nfrom sklearn.metrics import accuracy_score\n\x60\x60\x60\n";
        $record = indexer::describe('kapitel/cnn.md', $markdown);
        $this->assertStringContainsString('pooling', $record->keywords);
        $this->assertStringContainsString('stride', $record->keywords);
        $this->assertStringContainsString('torch', $record->keywords);
        $this->assertStringContainsString('sklearn', $record->keywords);
        $this->assertLessThanOrEqual(1333, \core_text::strlen($record->keywords));
    }

    /**
     * Housekeeping files, translations and hidden folders are left out.
     */
    public function test_select_files(): void {
        $this->resetAfterTest();
        $files = [];
        foreach (array_keys($this->files()) as $path) {
            $files[$path] = ['sha' => sha1($path), 'size' => 10];
        }
        $files['big.ipynb'] = ['sha' => 'x', 'size' => 100 * 1024 * 1024];
        $this->assertSame(
            ['lessons/01_statistik.md', 'lessons/02_regression.ipynb', 'README.md'],
            array_keys(indexer::select_files($files))
        );
        set_config('maxindexfiles', 1, 'local_oercourses');
        $this->assertCount(1, indexer::select_files($files));
    }
}
