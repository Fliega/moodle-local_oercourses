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

namespace local_oercourses\builder;

use local_oercourses\event\course_generated;
use local_oercourses\event\course_generation_failed;
use local_oercourses\generation\job_manager;
use local_oercourses\parser\document;
use local_oercourses\parser\markdown_parser;
use local_oercourses\parser\nbgrader_splitter;
use local_oercourses\parser\notebook_parser;
use local_oercourses\source\github_client;
use local_oercourses\source\outage_exception;
use local_oercourses\source\registry;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/enrollib.php');

/**
 * Builds a hidden course from a generation job: sections, one activity per module, links between them and the
 * mapping back to the upstream files.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_assembler {
    /** @var string Sync table. */
    public const SYNC_TABLE = 'local_oercourses_sync';

    /** @var github_client Client. */
    private github_client $client;

    /** @var book_builder Builds the Books of one request, so its limit on images counts for the whole course. */
    private book_builder $books;

    /** @var array<string, string> Source id, commit and path => temporary copy of a file fetched before the build. */
    private array $fetched = [];

    /** @var array<int, callable> Extra builders run after each Book, see {@see self::add_extension()}. */
    private array $extensions = [];

    /** @var array<int, callable> Callbacks run once all modules are built: fn(\stdClass $course): string[]. */
    private array $finishers = [];

    /**
     * Constructor.
     *
     * @param github_client|null $client Client, replaced in tests
     */
    public function __construct(?github_client $client = null) {
        $this->client = $client ?? new github_client();
        $this->books = new book_builder($this->client);
    }

    /**
     * Registers an extra builder (quizzes, glossary, assignments) run after each module's Book.
     *
     * The callback receives one array with the keys course, section, document, source, item, cm (the Book),
     * content (the file as fetched), split (the nbgrader split or null) and footer (attribution HTML),
     * and returns a list of warnings.
     *
     * @param callable $extension Callback
     */
    public function add_extension(callable $extension): void {
        $this->extensions[] = $extension;
    }

    /**
     * Registers a callback run once after all modules are built.
     *
     * @param callable $finisher Callback taking the course and returning a list of warnings
     */
    public function add_finisher(callable $finisher): void {
        $this->finishers[] = $finisher;
    }

    /**
     * Runs a job.
     *
     * @param int $jobid Job id
     * @return \stdClass The job after the run
     * @throws outage_exception When GitHub does not answer: the job waits and the task is to be run again later
     */
    public function run(int $jobid): \stdClass {
        global $CFG;

        $job = job_manager::get($jobid);
        if ($job->status === job_manager::STATUS_RUNNING) {
            // Only one task works on a job, so an earlier run was stopped half-way, for example with the server.
            job_manager::update($job->id, [
                'status' => job_manager::STATUS_FAILED,
                'message' => get_string('errorinterrupted', 'local_oercourses'),
            ]);
            $this->fire_failed($job);
            return job_manager::get($job->id);
        }
        if ($job->status !== job_manager::STATUS_QUEUED) {
            return $job;
        }
        $manifest = json_decode($job->sourcemanifest, true);
        // The person may have lost the right while the request was waiting.
        $denied = job_manager::missing_rights($job->userid, $job->categoryid, self::has_custom_source($manifest));
        if ($denied) {
            if (isset($denied['categoryid'])) {
                $denied['categoryid'] = get_string('errorcategorylost', 'local_oercourses');
            }
            job_manager::update($job->id, ['status' => job_manager::STATUS_FAILED, 'message' => implode("\n", $denied)]);
            $this->fire_failed($job);
            return job_manager::get($job->id);
        }
        job_manager::update($job->id, ['status' => job_manager::STATUS_RUNNING, 'progress' => 1]);
        $warnings = [];
        $course = null;

        try {
            $this->fetch($manifest);
        } catch (outage_exception $e) {
            if ($job->timecreated > time() - DAYSECS) {
                job_manager::update($job->id, ['status' => job_manager::STATUS_QUEUED, 'progress' => 0,
                    'message' => get_string('joboutage', 'local_oercourses', $e->getMessage())]);
                throw $e;
            }
        }

        try {
            $course = $this->create_course($job, $manifest);
            job_manager::update($job->id, ['courseid' => $course->id, 'progress' => 5]);

            // Placeholders let a module link to one generated later; they are replaced at the end.
            $placeholders = [];
            foreach ($manifest['sections'] as $section) {
                foreach ($section['items'] as $item) {
                    $placeholders[$item['sourceid'] . ':' . $item['filepath']] = '#local-oercourses-module-' .
                        sha1($item['sourceid'] . ':' . $item['filepath']);
                }
            }

            $total = max(1, count($placeholders));
            $done = 0;
            $built = [];
            foreach ($manifest['sections'] as $position => $section) {
                foreach ($section['items'] as $item) {
                    try {
                        $result = $this->build_item($course, $position + 1, $item, $placeholders);
                        $built[$result['key']] = $result;
                        array_push($warnings, ...$result['warnings']);
                    } catch (\moodle_exception $e) {
                        $warnings[] = get_string('warningmodulefailed', 'local_oercourses', (object)[
                            'title' => s($item['title']), 'error' => $e->getMessage()]);
                    }
                    $done++;
                    job_manager::update($job->id, ['progress' => 5 + (int)floor(90 * $done / $total)]);
                }
            }

            $this->resolve_placeholders($built, $placeholders);
            if ($built) {
                foreach ($this->finishers as $finisher) {
                    array_push($warnings, ...(array)$finisher($course));
                }
            }
            rebuild_course_cache($course->id, true);

            $status = $built ? job_manager::STATUS_COMPLETED : job_manager::STATUS_FAILED;
            job_manager::update($job->id, [
                'status' => $status,
                'progress' => 100,
                'message' => $warnings ? implode("\n", $warnings) : null,
            ]);
            if (!$built) {
                // Nothing in it, and it would keep the short name from being used for the next try.
                delete_course($course->id, false);
                job_manager::update($job->id, ['courseid' => 0]);
            }
            if ($status === job_manager::STATUS_COMPLETED) {
                course_generated::create([
                    'objectid' => $job->id,
                    'context' => \context_course::instance($course->id),
                    'userid' => 0,
                    'relateduserid' => $job->userid,
                    'other' => ['modules' => count($built), 'warnings' => count($warnings), 'automatic' => true],
                ])->trigger();
            } else {
                $this->fire_failed($job);
            }
        } catch (\Throwable $e) {
            job_manager::update($job->id, [
                'status' => job_manager::STATUS_FAILED,
                'message' => implode("\n", array_merge($warnings, [$e->getMessage()])),
            ]);
            $this->fire_failed($job);
            if (!$e instanceof \moodle_exception) {
                throw $e;
            }
        }
        return job_manager::get($job->id);
    }

    /**
     * Whether a course uses a repository that a teacher added.
     *
     * @param array $manifest Manifest
     * @return bool
     */
    private static function has_custom_source(array $manifest): bool {
        foreach (array_unique(array_column(array_merge(...array_column($manifest['sections'], 'items')), 'sourceid')) as $id) {
            if (registry::get((int)$id, IGNORE_MISSING)?->origin === registry::ORIGIN_CUSTOM) {
                return true;
            }
        }
        return false;
    }

    /**
     * Fetches the files of all modules, so that an outage is noticed before the course exists.
     *
     * Any other problem with a file is left to the build, which reports it for the module.
     *
     * @param array $manifest Manifest
     * @throws outage_exception When GitHub does not answer
     */
    private function fetch(array $manifest): void {
        $dir = make_request_directory();
        foreach (array_merge(...array_column($manifest['sections'], 'items')) as $item) {
            $source = registry::get((int)$item['sourceid'], IGNORE_MISSING);
            if (!$source || !registry::is_usable($source)) {
                continue;
            }
            try {
                $content = $this->fetch_file($source, (string)$item['commitsha'], (string)$item['filepath']);
            } catch (outage_exception $e) {
                if ($e->slow) {
                    continue;
                }
                throw $e;
            } catch (\moodle_exception $e) {
                continue;
            }
            if ($content !== null) {
                $file = $dir . '/' . count($this->fetched);
                file_put_contents($file, $content);
                $this->fetched[self::file_key($source, (string)$item['commitsha'], (string)$item['filepath'])] = $file;
            }
        }
    }

    /**
     * Downloads a file of a source.
     *
     * @param \stdClass $source Source
     * @param string $sha Commit
     * @param string $path File path
     * @return string|null Null when the file does not exist
     */
    private function fetch_file(\stdClass $source, string $sha, string $path): ?string {
        return $this->client->fetch_raw(
            $source->repoowner,
            $source->reponame,
            $sha,
            $path,
            \local_oercourses\source\indexer::max_file_size()
        );
    }

    /**
     * Key of a file in the list of fetched files.
     *
     * @param \stdClass $source Source
     * @param string $sha Commit
     * @param string $path File path
     * @return string
     */
    private static function file_key(\stdClass $source, string $sha, string $path): string {
        return $source->id . ':' . $sha . ':' . $path;
    }

    /**
     * Creates the hidden course, its sections and the teacher's enrolment.
     *
     * @param \stdClass $job Job
     * @param array $manifest Manifest
     * @return \stdClass Course
     */
    private function create_course(\stdClass $job, array $manifest): \stdClass {
        global $CFG, $DB;

        $sources = [];
        foreach ($manifest['sections'] as $section) {
            foreach ($section['items'] as $item) {
                $sources[$item['sourceid']] = true;
            }
        }
        $summary = $this->course_summary(array_keys($sources), (string)$job->resolvedlicense);

        $course = create_course((object)[
            'fullname' => $manifest['fullname'],
            'shortname' => $manifest['shortname'],
            'category' => $manifest['categoryid'],
            'visible' => 0,
            'format' => 'topics',
            'numsections' => count($manifest['sections']),
            'summary' => $summary,
            'summaryformat' => FORMAT_HTML,
            'enablecompletion' => extensions::completion_enabled() ? 1 : 0,
        ]);

        // The requester can open the hidden course: enrol them like a course request would.
        $context = \context_course::instance($course->id);
        if (
            !empty($CFG->creatornewroleid) && !is_enrolled($context, $job->userid)
                && !has_capability('moodle/course:update', $context, $job->userid)
        ) {
            enrol_try_internal_enrol($course->id, $job->userid, $CFG->creatornewroleid);
        }

        foreach ($manifest['sections'] as $position => $section) {
            $record = $DB->get_record('course_sections', ['course' => $course->id, 'section' => $position + 1], '*', MUST_EXIST);
            course_update_section($course, $record, ['name' => \core_text::substr($section['title'], 0, 255)]);
        }
        $course = get_course((int)$course->id);
        $course->id = (int)$course->id;
        return $course;
    }

    /**
     * Course summary: what the course is built from and under which licence it may be shared.
     *
     * @param int[] $sourceids Sources
     * @param string $spdx Resolved licence
     * @return string HTML
     */
    private function course_summary(array $sourceids, string $spdx): string {
        $items = '';
        foreach ($sourceids as $id) {
            $source = registry::get((int)$id, IGNORE_MISSING);
            if ($source) {
                $items .= \html_writer::tag('li', \html_writer::link($source->repourl, s($source->name)) . ' (' .
                    s($source->licensespdx ?: get_string('licensenone', 'local_oercourses')) . ')');
            }
        }
        $licenseurl = attribution::license_url($spdx);
        $license = $licenseurl ? \html_writer::link($licenseurl, s($spdx)) : s($spdx);
        return \html_writer::tag('p', get_string('coursesummarysources', 'local_oercourses')) .
            \html_writer::tag('ul', $items) .
            \html_writer::tag('p', get_string('coursesummarylicense', 'local_oercourses', $license));
    }

    /**
     * Builds the activities of one module.
     *
     * @param \stdClass $course Course
     * @param int $section Section number
     * @param array $item Manifest item
     * @param array $placeholders Module key => placeholder URL
     * @return array{key: string, cmid: int, instance: int, warnings: string[]}
     */
    private function build_item(\stdClass $course, int $section, array $item, array $placeholders): array {
        global $DB;

        $source = registry::get((int)$item['sourceid']);
        // The source may have been disabled or blocked since the course was requested.
        registry::require_usable($source);
        $sha = (string)$item['commitsha'];
        $path = (string)$item['filepath'];
        ['document' => $document, 'split' => $split, 'content' => $content] = $this->load($source, $sha, $path);

        // Links to other files of the same source resolve to modules of this course.
        $modules = [];
        foreach ($placeholders as $key => $placeholder) {
            [$sourceid, $otherpath] = explode(':', $key, 2);
            if ((int)$sourceid === (int)$source->id) {
                $modules[$otherpath] = $placeholder;
            }
        }

        $result = $this->books->build($course, $section, $document, $source, $sha, $path, $modules);
        $now = time();
        $DB->insert_record(self::SYNC_TABLE, (object)[
            'courseid' => $course->id,
            'cmid' => $result['cmid'],
            'sourceid' => $source->id,
            'filepath' => $path,
            'commitsha' => $sha,
            'blobsha' => $item['blobsha'] ?? null,
            'itemtype' => 'book',
            'contenthash' => $result['contenthash'],
            'status' => 'current',
            'custommodified' => 0,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);

        $warnings = $result['warnings'];
        if ($split) {
            $warnings[] = get_string('warningsolutionpublic', 'local_oercourses', s($document->title));
        }
        $cm = get_coursemodule_from_id('book', $result['cmid'], $course->id, false, MUST_EXIST);
        $build = [
            'course' => $course,
            'section' => $section,
            'document' => $document,
            'source' => $source,
            'item' => $item,
            'cm' => $cm,
            'content' => $content,
            'split' => $split,
            'footer' => attribution::footer($source, $sha, $path, !$split),
        ];
        foreach ($this->extensions as $extension) {
            try {
                array_push($warnings, ...(array)$extension($build));
            } catch (\Throwable $e) {
                // The Book stands on its own; a failed extra activity is reported, not fatal.
                $error = $e->getMessage();
                if (!$e instanceof \moodle_exception) {
                    debugging("local_oercourses: {$path}: " . $error, DEBUG_DEVELOPER);
                    $error = get_string('errorunreadable', 'local_oercourses', s($path));
                }
                $warnings[] = get_string('warningextrafailed', 'local_oercourses', (object)[
                    'title' => s($document->title), 'error' => $error]);
            }
        }

        return ['key' => $source->id . ':' . $path, 'cmid' => $result['cmid'], 'instance' => $result['instance'],
            'warnings' => $warnings];
    }

    /**
     * Fetches and parses one file at a commit.
     *
     * Notebooks with nbgrader solution markers are parsed in their starter version, so students never see
     * the solutions in the Book.
     *
     * @param \stdClass $source Source
     * @param string $sha Commit
     * @param string $path File path
     * @return array{document: document, split: array|null, content: string}
     * @throws \moodle_exception When the file is missing or cannot be read
     */
    public function load(\stdClass $source, string $sha, string $path): array {
        $fetched = $this->fetched[self::file_key($source, $sha, $path)] ?? null;
        $content = $fetched !== null ? file_get_contents($fetched) : $this->fetch_file($source, $sha, $path);
        if ($content === null) {
            throw new \moodle_exception('errorfilenotfound', 'local_oercourses', '', s($path));
        }
        $split = null;
        try {
            if (str_ends_with(strtolower($path), '.ipynb') && nbgrader_splitter::is_assignment($content)) {
                $split = nbgrader_splitter::split(fix_utf8($content));
                $document = $this->parse($path, $split['starter']);
                $document->assignment = true;
            } else {
                $document = $this->parse($path, $content);
            }
        } catch (\moodle_exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Reported for this module; the other modules are built.
            debugging("local_oercourses: {$path} could not be read: " . $e->getMessage(), DEBUG_DEVELOPER);
            throw new \moodle_exception('errorunreadable', 'local_oercourses', '', s($path));
        }
        return ['document' => $document, 'split' => $split, 'content' => $content];
    }

    /**
     * Parses a file by its extension.
     *
     * @param string $path Path
     * @param string $content Content
     * @return document
     */
    public function parse(string $path, string $content): document {
        // Repositories occasionally hold files with broken encodings; the database only takes valid UTF-8.
        $content = fix_utf8($content);
        if (str_ends_with(strtolower($path), '.ipynb')) {
            return notebook_parser::parse($content, $path);
        }
        $framework = (string)(get_config('local_oercourses', 'preferredframework') ?: 'pytorch');
        return markdown_parser::parse($content, $path, $framework);
    }

    /**
     * Replaces module placeholders in the generated chapters with the real module URLs.
     *
     * Links to modules that were not built fall back to the course page.
     *
     * @param array $built Built modules keyed by module key
     * @param array $placeholders Module key => placeholder
     */
    private function resolve_placeholders(array $built, array $placeholders): void {
        global $DB;
        if (!$built) {
            return;
        }
        $map = [];
        foreach ($placeholders as $key => $placeholder) {
            $map[$placeholder] = isset($built[$key])
                ? (new \moodle_url('/mod/book/view.php', ['id' => $built[$key]['cmid']]))->out(false)
                : '#';
        }
        [$insql, $params] = $DB->get_in_or_equal(array_column($built, 'instance'));
        $chapters = $DB->get_recordset_select('book_chapters', "bookid $insql", $params, '', 'id, bookid, content');
        $changed = [];
        foreach ($chapters as $chapter) {
            if (!str_contains($chapter->content, '#local-oercourses-module-')) {
                continue;
            }
            $DB->set_field('book_chapters', 'content', strtr($chapter->content, $map), ['id' => $chapter->id]);
            $changed[$chapter->bookid] = true;
        }
        $chapters->close();

        // Keep the stored hashes in line with the final content, so teacher edits can be told apart later.
        foreach ($built as $result) {
            if (isset($changed[$result['instance']])) {
                $DB->set_field(
                    self::SYNC_TABLE,
                    'contenthash',
                    book_builder::content_hash($result['instance']),
                    ['cmid' => $result['cmid']]
                );
            }
        }
    }

    /**
     * Fires the failure event.
     *
     * @param \stdClass $job Job
     */
    private function fire_failed(\stdClass $job): void {
        course_generation_failed::create([
            'objectid' => $job->id,
            'context' => \context_coursecat::instance($job->categoryid, IGNORE_MISSING) ?: \context_system::instance(),
            'userid' => 0,
            'relateduserid' => $job->userid,
            'other' => ['automatic' => true],
        ])->trigger();
    }
}
