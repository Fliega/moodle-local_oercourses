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

use local_oercourses\tests\fake_github_client;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_github_client.php');

/**
 * Tests for the behaviour while GitHub does not answer.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\source\github_client
 * @covers     \local_oercourses\source\outage_exception
 * @covers     \local_oercourses\source\indexer
 * @covers     \local_oercourses\task\index_source
 */
final class outage_test extends \advanced_testcase {
    /**
     * Forgets the failures of other tests.
     */
    protected function setUp(): void {
        parent::setUp();
        github_client::forget_failures();
    }

    /**
     * Forgets the failures of this test.
     */
    protected function tearDown(): void {
        github_client::forget_failures();
        parent::tearDown();
    }

    /**
     * Client that answers each request with the next prepared answer.
     *
     * @param array $answers Exceptions, or arrays with body and status
     * @return github_client With the public property sent, the number of requests that left the site
     */
    private function client(array $answers): github_client {
        return new class ($answers) extends github_client {
            /** @var int Requests sent. */
            public int $sent = 0;

            /** @var string[] Headers of the last request. */
            public array $headers = [];

            /**
             * Constructor.
             *
             * @param array $answers Prepared answers
             */
            public function __construct(
                /** @var array Prepared answers. */
                private array $answers
            ) {
            }

            /**
             * Gives the next answer.
             *
             * @param string $url Address
             * @param array $headers Headers
             * @param int $maxbytes Size limit
             * @return array
             */
            protected function send(string $url, array $headers, int $maxbytes): array {
                $this->sent++;
                $this->headers = $headers;
                $answer = array_shift($this->answers);
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }
                return $answer;
            }
        };
    }

    /**
     * Asks for a file and returns the class of the error, or the content.
     *
     * @param github_client $client Client
     * @return string|null
     */
    private function ask(github_client $client): ?string {
        try {
            return $client->fetch_raw('example-uni', 'kurs', str_repeat('a', 40), 'README.md', 1000);
        } catch (\moodle_exception $e) {
            return get_class($e) . ' ' . $e->errorcode;
        }
    }

    /**
     * After three requests without an answer no more are sent, by any client, until the pause is over.
     */
    public function test_requests_pause_after_failures(): void {
        $timeout = fn() => new outage_exception('timed out');
        $client = $this->client([$timeout(), ['<html>', 503], $timeout(), ['text', 200]]);
        for ($i = 0; $i < 3; $i++) {
            $this->assertFalse(github_client::is_paused());
            $this->assertSame(outage_exception::class . ' errorupstream', $this->ask($client));
        }
        $this->assertTrue(github_client::is_paused());
        $this->assertSame(outage_exception::class . ' erroroutage', $this->ask($client));
        $other = $this->client([['text', 200]]);
        $this->assertSame(outage_exception::class . ' erroroutage', $this->ask($other));
        $this->assertSame([3, 0], [$client->sent, $other->sent]);

        github_client::forget_failures();
        $this->assertSame('text', $this->ask($client));
    }

    /**
     * An answer in between, a missing file and a large file on a slow line do not lead to a pause.
     */
    public function test_single_failures_do_not_pause(): void {
        $timeout = fn() => new outage_exception('timed out');
        $slow = fn() => new outage_exception('timed out', true);
        $client = $this->client([$timeout(), $timeout(), ['', 404], $timeout(), $timeout(), $slow(), $slow(), ['text', 200],
            $timeout(), $timeout(), ['text', 200]]);
        for ($i = 0; $i < 10; $i++) {
            $this->ask($client);
        }
        $this->assertFalse(github_client::is_paused());
        $this->assertSame('text', $this->ask($client));
    }

    /**
     * GitHub answers 422 for a branch that does not exist.
     */
    public function test_unknown_branch(): void {
        $client = $this->client([['{"message":"No commit found for SHA: nobranch","status":"422"}', 422]]);
        $this->assertNull($client->resolve_commit('example-uni', 'kurs', 'nobranch'));
    }

    /**
     * Only the SHA of the newest commit is asked for: with its changes, the answer can be larger than the limit.
     */
    public function test_commit_is_asked_without_changes(): void {
        $sha = 'a16552001d963d078390d5bbdfc321e7e7c94bd1';
        $client = $this->client([[$sha, 200], ['{"message":"Not Found","status":"404"}', 404]]);
        $this->assertSame($sha, $client->resolve_commit('example-uni', 'kurs', 'main'));
        $this->assertContains('Accept: application/vnd.github.sha', $client->headers);
        $this->assertNull($client->resolve_commit('example-uni', 'gone', 'main'));
    }

    /**
     * Refusals and answers that are no SHA do not count as a missing branch.
     */
    public function test_commit_errors(): void {
        $answers = [
            ['{"message":"API rate limit exceeded for 192.0.2.1."}', 403, 'errorratelimit'],
            ['{"message":"Too many requests"}', 429, 'errorratelimit'],
            ['{"message":"Git Repository is empty.","status":"409"}', 409, 'errorupstream'],
            ['<html>Sign in to the network</html>', 200, 'errorupstream'],
            ['', 200, 'errorupstream'],
        ];
        foreach ($answers as [$body, $code, $expected]) {
            try {
                $this->client([[$body, $code]])->resolve_commit('example-uni', 'kurs', 'main');
                $this->fail('No error for ' . $body);
            } catch (\moodle_exception $e) {
                $this->assertSame($expected, $e->errorcode);
            }
        }
    }

    /**
     * A file that could not be fetched is looked for again in the next run, although the commit is the same.
     */
    public function test_failed_file_is_tried_again(): void {
        global $DB;
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source(['licensespdx' => 'MIT']);
        $client = new fake_github_client(['a.md' => '# A', 'b.md' => '# B', 'c.md' => '# C']);
        $client->errors['b.md'] = new outage_exception('timed out');
        $stats = (new indexer($client))->index($source->id);
        $this->assertDebuggingCalled();
        $this->assertSame([2, 1], [$stats['added'], $stats['failed']]);

        $client->errors = $client->downloads = [];
        $stats = (new indexer($client))->index($source->id);
        $this->assertSame(['b.md'], $client->downloads);
        $this->assertSame([1, 2], [$stats['added'], $stats['unchanged']]);
        $this->assertSame(3, $DB->count_records(indexer::TABLE, ['sourceid' => $source->id]));
        $this->assertSame('unchanged', (new indexer($client))->index($source->id)['status']);
    }

    /**
     * A run that takes too long stops, keeps what it has read and is continued, also when every file is read again.
     */
    public function test_long_run_is_continued(): void {
        global $DB;
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source(['licensespdx' => 'MIT']);
        $client = new fake_github_client(['a.md' => '# A', 'b.md' => '# B', 'c.md' => '# C']);
        $indexer = new indexer($client);
        foreach (['partial', 'partial', 'indexed'] as $status) {
            $this->assertSame($status, $indexer->index($source->id, false, 0, 0)['status']);
        }
        $this->assertSame(['a.md', 'b.md', 'c.md'], $client->downloads);

        $DB->set_field(indexer::TABLE, 'lastsynced', 1000, ['sourceid' => $source->id]);
        $client->downloads = [];
        $since = time();
        foreach (['partial', 'partial', 'indexed'] as $status) {
            $this->assertSame($status, $indexer->index($source->id, true, $since, 0)['status']);
        }
        $this->assertSame(['a.md', 'b.md', 'c.md'], $client->downloads);
    }

    /**
     * Runs a source through the queue of Moodle, one file per run, until nothing is queued any more.
     *
     * @param bool $force Whether every file is read again
     * @param bool $both Whether a normal run waits as well
     * @return array{0: string[], 1: int} Files downloaded in order and number of rounds of cron
     */
    private function run_queue(bool $force, bool $both = false): array {
        global $DB;
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source(['licensespdx' => 'MIT']);
        $client = new fake_github_client(array_fill_keys(['a.md', 'b.md', 'c.md', 'd.md', 'e.md'], '# Text'));
        if ($force) {
            (new indexer($client))->index($source->id);
            $DB->set_field(indexer::TABLE, 'lastsynced', 1000, ['sourceid' => $source->id]);
            $client->downloads = [];
        }
        \core\di::set(indexer::class, new class ($client) extends indexer {
            /**
             * Reads one file per run.
             *
             * @param int $sourceid Source id
             * @param bool $force Read every file again
             * @param int $since Start of the forced run
             * @param int $maxseconds Not used
             * @return array
             */
            public function index(int $sourceid, bool $force = false, int $since = 0, int $maxseconds = 0): array {
                return parent::index($sourceid, $force, $since, 0);
            }
        });
        // Creating the source has queued a normal run already.
        $queued = ['classname' => '\\' . \local_oercourses\task\index_source::class];
        if (!$both) {
            $DB->delete_records('task_adhoc', $queued);
        }
        indexer::queue($source->id, $force);
        $runs = 0;
        $this->expectOutputRegex('/indexed at/');
        while ($DB->record_exists('task_adhoc', $queued) && $runs < 20) {
            $this->assertSame($both && !$runs ? 2 : 1, $DB->count_records('task_adhoc', $queued));
            $this->runAdhocTasks(\local_oercourses\task\index_source::class);
            $runs++;
        }
        $this->assertNotEmpty($DB->get_field(\local_oercourses\source\registry::TABLE, 'commitsha', ['id' => $source->id]));
        return [$client->downloads, $runs];
    }

    /**
     * Each continuation is queued although the run that asks for it is still in the queue, and the chain has an end.
     */
    public function test_long_run_in_the_queue(): void {
        $this->resetAfterTest();
        $this->assertSame([['a.md', 'b.md', 'c.md', 'd.md', 'e.md'], 5], $this->run_queue(false));
    }

    /**
     * The same for a run that reads every file again.
     */
    public function test_long_forced_run_in_the_queue(): void {
        $this->resetAfterTest();
        $this->assertSame([['a.md', 'b.md', 'c.md', 'd.md', 'e.md'], 5], $this->run_queue(true));
    }

    /**
     * A normal run that waits next to a forced one neither starts a second chain nor makes the forced run skip a file.
     */
    public function test_forced_and_normal_run_in_the_queue(): void {
        $this->resetAfterTest();
        $this->assertSame([['a.md', 'b.md', 'c.md', 'd.md', 'e.md'], 5], $this->run_queue(true, true));
    }

    /**
     * A normal run between two parts of a forced run does not mark files as read that it did not read.
     */
    public function test_normal_run_between_forced_parts(): void {
        global $DB;
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source(['licensespdx' => 'MIT']);
        $client = new fake_github_client(['a.md' => '# A', 'b.md' => '# B', 'c.md' => '# C']);
        $indexer = new indexer($client);
        $indexer->index($source->id);
        $DB->set_field(indexer::TABLE, 'lastsynced', 1000, ['sourceid' => $source->id]);
        $client->downloads = [];
        $since = time();
        $indexer->index($source->id, true, $since, 0);
        $client->commit = str_repeat('b', 40);
        $this->assertSame(3, $indexer->index($source->id)['unchanged']);
        $this->assertSame('indexed', $indexer->index($source->id, true, $since)['status']);
        $this->assertSame(['a.md', 'b.md', 'c.md'], $client->downloads);
    }

    /**
     * Files that are only missing because the list was cut stay in the index.
     */
    public function test_cut_file_list_removes_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source(['licensespdx' => 'MIT']);
        $client = new fake_github_client(['a.md' => '# A', 'b.md' => '# B']);
        (new indexer($client))->index($source->id);
        $client->commit = str_repeat('b', 40);
        $client->truncated = true;
        unset($client->files['b.md']);
        $this->assertSame(0, (new indexer($client))->index($source->id)['removed']);
        $this->assertSame(2, $DB->count_records(indexer::TABLE, ['sourceid' => $source->id]));
    }

    /**
     * Only one source is read at a time, and a repeated request for a run is queued once.
     */
    public function test_task_limits(): void {
        $this->resetAfterTest();
        $this->assertSame(1, (new \local_oercourses\task\index_source())->get_concurrency_limit());
        indexer::queue(5);
        indexer::queue(5);
        indexer::queue(5, true, 1000, 1);
        $tasks = \core\task\manager::get_adhoc_tasks(\local_oercourses\task\index_source::class);
        $this->assertCount(2, $tasks);
        $later = array_filter($tasks, fn($task) => $task->get_next_run_time() > time() + 30);
        $this->assertSame(1000, reset($later)->get_custom_data()->since);
    }
}
