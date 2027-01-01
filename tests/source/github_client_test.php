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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(github_client::class)]
/**
 * Tests for the addresses, redirects and answers of the GitHub client. No request leaves the site.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\source\github_client
 */
final class github_client_test extends \advanced_testcase {
    /** @var string A commit. */
    private const SHA = 'a16552001d963d078390d5bbdfc321e7e7c94bd1';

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
     * Client whose single requests get prepared answers.
     *
     * @param array $answers Lists of body, status and address of a redirect
     * @return github_client With the public property asked: the addresses, in order
     */
    private function client(array $answers): github_client {
        return new class ($answers) extends github_client {
            /** @var string[] Addresses asked for. */
            public array $asked = [];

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
            protected function transfer(string $url, array $headers, int $maxbytes): array {
                $this->asked[] = $url;
                $answer = array_shift($this->answers);
                return [$answer[0], $answer[1], $answer[2] ?? ''];
            }
        };
    }

    /**
     * Addresses and whether a request may go there.
     *
     * @return array
     */
    public static function address_provider(): array {
        return [
            'interface' => ['https://api.github.com/repos/a/b', true],
            'files' => ['https://raw.githubusercontent.com/a/b/main/x.md', true],
            'no encryption' => ['http://api.github.com/repos/a/b', false],
            'the server itself' => ['https://127.0.0.1/', false],
            'address of a cloud service' => ['http://169.254.169.254/latest/meta-data/', false],
            'similar name' => ['https://api.github.com.example.org/', false],
            'name in front of the host' => ['https://api.github.com@example.org/', false],
            'user' => ['https://ada:secret@api.github.com/', false],
            'other port' => ['https://api.github.com:8443/', false],
            'file' => ['file:///etc/passwd', false],
            'relative' => ['/repos/a/b', false],
            'broken' => ['https:///x', false],
            'none' => ['', false],
        ];
    }

    /**
     * Requests go to the two servers of GitHub only, and only encrypted.
     *
     * @dataProvider address_provider
     * @param string $url Address
     * @param bool $expected Whether it is allowed
     */
    #[DataProvider('address_provider')]
    public function test_is_allowed(string $url, bool $expected): void {
        $this->assertSame($expected, github_client::is_allowed($url));
    }

    /**
     * GitHub redirects requests for a repository that got a new name.
     */
    public function test_renamed_repository(): void {
        $new = 'https://api.github.com/repositories/42';
        $client = $this->client([['{"message":"Moved Permanently"}', 301, $new], ['{"name":"Statistik"}', 200]]);
        $this->assertSame('Statistik', $client->fetch_repository('example-uni', 'alt')['name']);
        $this->assertSame(['https://api.github.com/repos/example-uni/alt', $new], $client->asked);
    }

    /**
     * Redirects that must not be followed.
     *
     * @return array
     */
    public static function redirect_provider(): array {
        return [
            'inside of the own network' => ['http://10.0.0.5/admin'],
            'another server' => ['https://example.org/kurs.json'],
            'without encryption' => ['http://api.github.com/repositories/42'],
            'nowhere' => [''],
        ];
    }

    /**
     * A redirect to any other place ends the request, before anything is sent there.
     *
     * @dataProvider redirect_provider
     * @param string $to Address of the redirect
     */
    #[DataProvider('redirect_provider')]
    public function test_foreign_redirect(string $to): void {
        $client = $this->client([['', 302, $to], ['{"name":"Statistik"}', 200]]);
        try {
            $client->fetch_repository('example-uni', 'kurs');
            $this->fail('Expected an exception');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorupstream', $e->errorcode);
        }
        $this->assertCount(1, $client->asked);
    }

    /**
     * Two addresses that point to each other do not keep the task busy.
     */
    public function test_redirect_loop(): void {
        $loop = array_fill(0, 50, ['', 302, 'https://api.github.com/repositories/42']);
        $client = $this->client($loop);
        try {
            $client->fetch_repository('example-uni', 'kurs');
            $this->fail('Expected an exception');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorupstream', $e->errorcode);
        }
        $this->assertCount(github_client::MAX_REDIRECTS + 1, $client->asked);
    }

    /**
     * The certificate of the server is checked, and Moodle's own handling of redirects is off.
     */
    public function test_options(): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $this->resetAfterTest();
        \curl::mock_response('{"name":"Statistik"}');
        $seen = [];
        $client = new class ($seen) extends github_client {
            /** @var array Options of the last request. */
            private array $seen;

            /**
             * Constructor.
             *
             * @param array $seen Receives the options
             */
            public function __construct(array &$seen) {
                $this->seen = &$seen;
            }

            /**
             * Notes the options.
             *
             * @param int $maxbytes Size limit
             * @return array
             */
            protected function options(int $maxbytes): array {
                return $this->seen = parent::options($maxbytes);
            }
        };
        try {
            $client->fetch_repository('example-uni', 'kurs');
        } catch (\moodle_exception $e) {
            // A mocked answer has no status. Only the options matter here.
            $this->assertNotEmpty($e->errorcode);
        }
        $this->assertTrue($seen['CURLOPT_SSL_VERIFYPEER']);
        $this->assertSame(2, $seen['CURLOPT_SSL_VERIFYHOST']);
        $this->assertFalse($seen['CURLOPT_FOLLOWLOCATION']);
    }

    /**
     * Answers with status 200 that hold no list of files.
     *
     * @return array
     */
    public static function tree_provider(): array {
        return [
            'message' => ['{"message":"Server Error"}', 200],
            'no list' => ['{"sha":"x","tree":"later"}', 200],
            'empty object' => ['{}', 200],
            'page of a proxy' => ['<!DOCTYPE html><title>Log in</title>', 200],
            'commit is gone' => ['{"message":"Not Found"}', 404],
        ];
    }

    /**
     * An answer without a list of files is an error and not an empty repository.
     *
     * @dataProvider tree_provider
     * @param string $body Body
     * @param int $code Status
     */
    #[DataProvider('tree_provider')]
    public function test_no_list_of_files(string $body, int $code): void {
        $this->expectException(\moodle_exception::class);
        $this->client([[$body, $code]])->fetch_tree('example-uni', 'kurs', self::SHA);
    }

    /**
     * The modules of a source stay in the index when GitHub sends no list of files.
     */
    public function test_index_survives(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $source = $generator->create_source(['licensespdx' => 'MIT']);
        $generator->create_module_index(['sourceid' => $source->id, 'filepath' => 'a.md', 'moduletitle' => 'Varianz']);
        try {
            (new indexer($this->client([[self::SHA, 200], ['{"message":"Server Error"}', 200]])))->index($source->id);
            $this->fail('Expected an exception');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorupstream', $e->errorcode);
        }
        $this->assertSame(1, $DB->count_records(indexer::TABLE, ['sourceid' => $source->id]));
    }

    /**
     * Entries of the list that are no files, or damaged, are left out.
     */
    public function test_damaged_list(): void {
        $tree = ['tree' => [
            ['type' => 'tree', 'path' => 'kapitel', 'sha' => 'x'],
            ['type' => 'blob', 'path' => ['a'], 'sha' => 'x'],
            ['type' => 'blob', 'path' => 'ohne-sha.md'],
            'text',
            ['type' => 'commit', 'path' => 'submodule', 'sha' => 'x'],
            ['type' => 'blob', 'path' => 'kapitel/größe.md', 'sha' => 'y', 'size' => 12],
        ]];
        $result = $this->client([[json_encode($tree), 200]])->fetch_tree('example-uni', 'kurs', self::SHA);
        $this->assertSame(['kapitel/größe.md' => ['sha' => 'y', 'size' => 12]], $result['files']);
        $this->assertFalse($result['truncated']);
    }

    /**
     * Too many requests: for files it passes in minutes, so the work is done again later. The interface names its limit.
     */
    public function test_too_many_requests(): void {
        try {
            $this->client([['429: Too Many Requests', 429]])->fetch_raw('example-uni', 'kurs', self::SHA, 'a.md', 100);
            $this->fail('Expected an exception');
        } catch (\moodle_exception $e) {
            $this->assertInstanceOf(outage_exception::class, $e);
        }
        try {
            $this->client([['{"message":"API rate limit exceeded"}', 429]])->fetch_repository('example-uni', 'kurs');
            $this->fail('Expected an exception');
        } catch (\moodle_exception $e) {
            $this->assertNotInstanceOf(outage_exception::class, $e);
            $this->assertSame('errorratelimit', $e->errorcode);
        }
    }

    /**
     * Names of files are sent encoded, so that a "?" or "#" in one cannot change the address.
     */
    public function test_file_names(): void {
        $client = $this->client([['text', 200]]);
        $client->fetch_raw('example-uni', 'kurs', self::SHA, 'Übung 1/what is p?#1 & more%2F..md', 100);
        $this->assertSame(
            'https://raw.githubusercontent.com/example-uni/kurs/' . self::SHA
                . '/%C3%9Cbung%201/what%20is%20p%3F%231%20%26%20more%252F..md',
            $client->asked[0]
        );
    }

    /**
     * Paths that leave the repository or cannot be stored.
     *
     * @return array
     */
    public static function path_provider(): array {
        return [
            'above the repository' => ['../../../etc/passwd'],
            'above it, in the middle' => ['a/../../b.md'],
            'backslashes' => ['a\\..\\..\\b.md'],
            'line break' => ["a\r\nHost: example.org/b.md"],
            'nothing' => ['./'],
            'longer than the column' => [str_repeat('ab/', 90) . 'c.md'],
        ];
    }

    /**
     * No request is sent for a path that is not valid.
     *
     * @dataProvider path_provider
     * @param string $path Path
     */
    #[DataProvider('path_provider')]
    public function test_invalid_path(string $path): void {
        $client = $this->client([['text', 200]]);
        try {
            $client->fetch_raw('example-uni', 'kurs', self::SHA, $path, 100);
            $this->fail('Expected an exception');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorinvalidpath', $e->errorcode);
        }
        $this->assertSame([], $client->asked);
    }
}
