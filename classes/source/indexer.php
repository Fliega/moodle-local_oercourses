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

declare(strict_types=1);

namespace local_oercourses\source;

use local_oercourses\event\source_indexed;
use local_oercourses\parser\code_analyzer;
use local_oercourses\parser\markdown_parser;
use local_oercourses\parser\notebook_parser;

/**
 * Builds the module index of a source: one row per notebook or Markdown file, pinned to a commit.
 *
 * Only files whose Git blob changed since the last run are downloaded again, so a weekly run of an unchanged
 * repository costs two API requests.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class indexer {
    /** @var string Index table. */
    public const TABLE = 'local_oercourses_index';

    /** @var string[] Directory names that never hold course content. */
    private const SKIP_DIRS = ['translations', 'translated_images', 'node_modules', 'site-packages', 'vendor', 'venv',
        '__pycache__', 'build', 'dist', 'static', 'img', 'images', 'assets'];

    /** @var string[] Repository housekeeping files. */
    private const SKIP_FILES = ['license', 'licence', 'code_of_conduct', 'contributing', 'security', 'support', 'changelog',
        'translations', 'agents', 'claude', 'copilot-instructions', 'pull_request_template', 'issue_template', 'notice',
        'citation', 'authors', 'maintainers', 'governance', 'history', 'style_guide', 'styleguide'];

    /** @var int Seconds one run may take before it stops and leaves the rest to the next one. */
    public const MAX_SECONDS = 60;

    /** @var github_client Client. */
    private github_client $client;

    /**
     * Constructor.
     *
     * @param github_client|null $client Client, replaced in tests
     */
    public function __construct(?github_client $client = null) {
        $this->client = $client ?? new github_client();
    }

    /**
     * Indexes a source.
     *
     * @param int $sourceid Source id
     * @param bool $force Re-read every file even when the commit did not change
     * @param int $since Start of a forced run that this one continues: files read after it are not read again
     * @param int $maxseconds Time after which the run stops with the status "partial"; the files read so far stay
     * @return array{status: string, commit: ?string, added: int, updated: int, unchanged: int, removed: int, failed: int}
     * @throws \moodle_exception When the source cannot be indexed
     */
    public function index(int $sourceid, bool $force = false, int $since = 0, int $maxseconds = self::MAX_SECONDS): array {
        global $DB;
        $started = hrtime(true);

        $source = registry::get($sourceid);
        $stats = ['status' => 'indexed', 'commit' => null, 'added' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0,
            'failed' => 0];
        if (!$source->enabled || $source->licensestatus !== license_gatekeeper::STATUS_APPROVED) {
            $stats['status'] = 'skipped';
            return $stats;
        }

        $sha = $this->client->resolve_commit($source->repoowner, $source->reponame, $source->branch);
        if ($sha === null) {
            throw new \moodle_exception('errorbranchnotfound', 'local_oercourses', '', s($source->branch));
        }
        $stats['commit'] = $sha;
        if (!$force && $sha === $source->commitsha) {
            $DB->set_field(registry::TABLE, 'lastindexed', time(), ['id' => $source->id]);
            $stats['status'] = 'unchanged';
            $stats['unchanged'] = $DB->count_records(self::TABLE, ['sourceid' => $source->id]);
            return $stats;
        }

        $tree = $this->client->fetch_tree($source->repoowner, $source->reponame, $sha);
        $files = self::select_files($tree['files']);
        $existing = $DB->get_records(self::TABLE, ['sourceid' => $source->id], '', '*');
        $bypath = [];
        foreach ($existing as $row) {
            $bypath[$row->filepath] = $row;
        }

        $maxsize = self::max_file_size();
        $framework = (string)(get_config('local_oercourses', 'preferredframework') ?: 'pytorch');
        $now = time();
        $complete = true;
        foreach ($files as $path => $blob) {
            $row = $bypath[$path] ?? null;
            unset($bypath[$path]);
            $isread = !$force || ($since && $row && $row->lastsynced >= $since);
            if ($row && $isread && $row->blobsha === $blob['sha']) {
                // The time stays: it tells a forced run which files it has read, and this one was not read now.
                $DB->update_record(self::TABLE, (object)['id' => $row->id, 'commitsha' => $sha]);
                $stats['unchanged']++;
                continue;
            }
            if ($stats['added'] + $stats['updated'] > 0 && hrtime(true) - $started > $maxseconds * 1e9) {
                $stats['status'] = 'partial';
                return $stats;
            }
            try {
                $content = $this->client->fetch_raw($source->repoowner, $source->reponame, $sha, $path, $maxsize);
                if ($content === null) {
                    throw new \moodle_exception('errorfilenotfound', 'local_oercourses', '', s($path));
                }
                $record = self::describe($path, $content, $framework);
            } catch (\moodle_exception | \Error $e) {
                // A file the parser stumbles over with a PHP error must not keep the others out of the index.
                if (($e->errorcode ?? '') === 'errorratelimit' || github_client::is_paused()) {
                    throw $e;
                }
                $complete = $complete && !$e instanceof outage_exception;
                debugging(
                    "local_oercourses: {$source->repoowner}/{$source->reponame}/{$path} skipped: " . $e->getMessage(),
                    DEBUG_DEVELOPER
                );
                $stats['failed']++;
                continue;
            }
            $record->sourceid = $source->id;
            $record->filepath = $path;
            $record->blobsha = $blob['sha'];
            $record->commitsha = $sha;
            $record->lastsynced = $now;
            if ($row) {
                $record->id = $row->id;
                $DB->update_record(self::TABLE, $record);
                $stats['updated']++;
            } else {
                $DB->insert_record(self::TABLE, $record);
                $stats['added']++;
            }
        }

        // Files that disappeared upstream leave the index; generated courses keep their copy.
        if ($bypath && !$tree['truncated']) {
            $DB->delete_records_list(self::TABLE, 'id', array_map(fn($r) => $r->id, $bypath));
            $stats['removed'] = count($bypath);
        }

        // Without the commit, the next run looks for the files again that could not be fetched this time.
        $DB->update_record(registry::TABLE, (object)['id' => $source->id, 'commitsha' => $complete ? $sha : null,
            'lastindexed' => $now]);
        source_indexed::fire($source, [
            'commit' => $sha,
            'added' => $stats['added'],
            'updated' => $stats['updated'],
            'removed' => $stats['removed'],
            'failed' => $stats['failed'],
        ]);
        return $stats;
    }

    /**
     * Parses one file and builds its index record.
     *
     * @param string $path Path in the repository
     * @param string $content File content
     * @param string $framework Preferred framework for multi-framework books
     * @return \stdClass Record without source, path and commit
     */
    public static function describe(string $path, string $content, string $framework = 'pytorch'): \stdClass {
        $content = fix_utf8($content);
        $isnotebook = str_ends_with(strtolower($path), '.ipynb');
        $document = $isnotebook ? notebook_parser::parse($content, $path) : markdown_parser::parse($content, $path, $framework);
        $analysis = code_analyzer::analyse($document->code, $document->markdown);
        return (object)[
            'moduletitle' => \core_text::substr($document->title, 0, 255),
            'frameworks' => $analysis['frameworks'] ? \core_text::substr(implode(', ', $analysis['frameworks']), 0, 255) : null,
            'difficulty' => $analysis['difficulty'],
            'gpurequired' => (int)$analysis['gpu'],
            'browserready' => (int)$analysis['browser'],
            'filetype' => $isnotebook ? 'ipynb' : 'md',
            'chapters' => count($document->chapters),
            'codecells' => count($document->code),
            'keywords' => self::keywords($document),
        ];
    }

    /**
     * Collects the words a teacher may search for that the title does not show: chapter titles, learning
     * objectives and the libraries the code imports.
     *
     * @param \local_oercourses\parser\document $document Parsed document
     * @return string|null Lower-case keywords, at most 1333 characters
     */
    public static function keywords(\local_oercourses\parser\document $document): ?string {
        $parts = [];
        foreach ($document->chapters as $chapter) {
            $parts[] = $chapter['title'];
        }
        foreach (\local_oercourses\parser\question_extractor::objectives($document->markdown) as $objective) {
            $parts[] = $objective;
        }
        $parts[] = implode(' ', code_analyzer::modules(implode("\n", $document->code)));
        $words = [];
        foreach ($parts as $part) {
            $part = \core_text::strtolower(\local_oercourses\parser\markdown_renderer::strip_html((string)$part));
            foreach (preg_split('/[^\p{L}\p{N}+#\-]+/u', $part, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                if (\core_text::strlen($word) > 2) {
                    $words[$word] = true;
                }
            }
        }
        if (!$words) {
            return null;
        }
        $text = implode(' ', array_keys($words));
        if (\core_text::strlen($text) > 1333) {
            $text = \core_text::substr($text, 0, 1333);
            $text = \core_text::substr($text, 0, (int)\core_text::strrpos($text, ' '));
        }
        return $text;
    }

    /**
     * Picks the course files of a repository tree, in a stable natural order and within the configured limit.
     *
     * @param array $files Tree files keyed by path
     * @return array<string, array{sha: string, size: int}>
     */
    public static function select_files(array $files): array {
        $maxsize = self::max_file_size();
        $selected = [];
        foreach ($files as $path => $blob) {
            if (!preg_match('/\.(ipynb|md)$/i', $path) || strlen($path) > 255 || $blob['size'] > $maxsize) {
                continue;
            }
            $segments = explode('/', $path);
            $name = strtolower(pathinfo(array_pop($segments), PATHINFO_FILENAME));
            if (in_array($name, self::SKIP_FILES, true) || str_contains($path, '.ipynb_checkpoints')) {
                continue;
            }
            foreach ($segments as $dir) {
                if ($dir === '' || $dir[0] === '.' || $dir[0] === '_' || in_array(strtolower($dir), self::SKIP_DIRS, true)) {
                    continue 2;
                }
            }
            $selected[$path] = $blob;
        }
        uksort($selected, 'strnatcasecmp');
        $limit = max(1, (int)(get_config('local_oercourses', 'maxindexfiles') ?: 400));
        return array_slice($selected, 0, $limit, true);
    }

    /**
     * Largest notebook or Markdown file read, in bytes.
     *
     * @return int
     */
    public static function max_file_size(): int {
        $mb = (int)(get_config('local_oercourses', 'maxfilesize') ?: 5);
        return max(1, min(50, $mb)) * 1024 * 1024;
    }

    /**
     * Queues an index run for a source, once.
     *
     * @param int $sourceid Source id
     * @param bool $force Re-read every file
     * @param int $since Start of the forced run to continue, 0 for a new one
     * @param int $part Number of the continuation, 0 for a new run. Continuations wait a minute, so other tasks get their turn
     */
    public static function queue(int $sourceid, bool $force = false, int $since = 0, int $part = 0): void {
        $task = new \local_oercourses\task\index_source();
        $task->set_custom_data(['sourceid' => $sourceid, 'force' => $force] + ($since ? ['since' => $since] : [])
            + ($part ? ['part' => $part] : []));
        if ($part) {
            $task->set_next_run_time(time() + MINSECS);
        }
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Queues an index run for every usable source: enabled, with an approved licence.
     *
     * Runs on install and upgrade, so a new site can search its catalogue as soon as cron has processed the
     * ad hoc tasks instead of waiting for the daily index task.
     *
     * @param bool $force Re-read every file of sources that were indexed before
     * @return int Number of sources queued
     */
    public static function queue_usable(bool $force = false): int {
        global $DB;
        $sources = $DB->get_records(
            registry::TABLE,
            ['enabled' => 1, 'licensestatus' => license_gatekeeper::STATUS_APPROVED],
            '',
            'id, lastindexed'
        );
        foreach ($sources as $source) {
            self::queue((int)$source->id, $force && (int)$source->lastindexed > 0);
        }
        return count($sources);
    }

    /**
     * Queues every usable source that has no indexed modules yet, on request of a user, and logs each request.
     *
     * @return int Number of sources queued
     */
    public static function queue_missing(): int {
        global $DB;
        $sources = $DB->get_records_sql(
            "SELECT s.*
               FROM {" . registry::TABLE . "} s
              WHERE s.enabled = 1 AND s.licensestatus = :approved
                AND NOT EXISTS (SELECT 1 FROM {" . self::TABLE . "} i WHERE i.sourceid = s.id)",
            ['approved' => license_gatekeeper::STATUS_APPROVED]
        );
        foreach ($sources as $source) {
            self::queue((int)$source->id);
            \local_oercourses\event\index_requested::fire($source);
        }
        return count($sources);
    }
}
