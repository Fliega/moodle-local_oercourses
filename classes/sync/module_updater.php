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

namespace local_oercourses\sync;

use local_oercourses\builder\book_builder;
use local_oercourses\builder\course_assembler;
use local_oercourses\event\module_updated;
use local_oercourses\event\update_dismissed;
use local_oercourses\source\github_client;
use local_oercourses\source\registry;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');

/**
 * Applies or dismisses an upstream change of a generated Book.
 *
 * Updates never overwrite teacher work: a Book nobody edited gets its chapters replaced, an edited Book gets
 * a hidden copy with the new version next to it, so the teacher can compare and choose.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class module_updater {
    /** @var string The Book was updated in place. */
    public const MODE_REPLACED = 'replaced';

    /** @var string A hidden copy with the new version was added. */
    public const MODE_COPIED = 'copied';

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
     * Loads a sync record.
     *
     * @param int $id Sync id
     * @return \stdClass
     */
    public static function get(int $id): \stdClass {
        global $DB;
        $row = $DB->get_record(upstream_watcher::TABLE, ['id' => $id], '*', MUST_EXIST);
        foreach (['id', 'courseid', 'cmid', 'sourceid', 'custommodified', 'timecreated', 'timemodified'] as $field) {
            $row->$field = (int)$row->$field;
        }
        return $row;
    }

    /**
     * Brings a Book to the upstream version found by the watcher.
     *
     * @param int $id Sync id
     * @return string One of the MODE_* constants
     * @throws \moodle_exception When there is no update or the file cannot be read
     */
    public function update(int $id): string {
        global $DB;
        $row = self::get($id);
        if ($row->status !== upstream_watcher::STATUS_OUTDATED || $row->itemtype !== 'book' || !$row->latestsha) {
            throw new \moodle_exception('errornoupdate', 'local_oercourses');
        }
        $source = registry::get($row->sourceid);
        registry::require_usable($source);
        $assembler = new course_assembler($this->client);
        $document = $assembler->load($source, $row->latestsha, $row->filepath)['document'];
        $modules = self::module_urls($row->courseid, $row->sourceid);
        $builder = new book_builder($this->client);
        $now = time();

        if (!upstream_watcher::is_modified($row)) {
            $result = $builder->update($row->cmid, $document, $source, $row->latestsha, $row->filepath, $modules);
            $DB->update_record(upstream_watcher::TABLE, (object)[
                'id' => $row->id,
                'commitsha' => $row->latestsha,
                'blobsha' => $row->latestblobsha,
                'contenthash' => $result['contenthash'],
                'status' => upstream_watcher::STATUS_CURRENT,
                'custommodified' => 0,
                'timemodified' => $now,
            ]);
            $mode = self::MODE_REPLACED;
            $cmid = $row->cmid;
        } else {
            $course = get_course($row->courseid);
            $section = (int)$DB->get_field('course_sections', 'section', ['id' => get_coursemodule_from_id(
                'book',
                $row->cmid,
                0,
                false,
                MUST_EXIST
            )->section]);
            $result = $builder->build($course, $section, $document, $source, $row->latestsha, $row->filepath, $modules);
            $cmid = $result['cmid'];
            set_coursemodule_visible($cmid, 0);
            set_coursemodule_name($cmid, \core_text::substr(get_string('updatedcopyname', 'local_oercourses', (object)[
                'title' => $document->title, 'sha' => substr($row->latestsha, 0, 7)]), 0, 255));
            $DB->insert_record(upstream_watcher::TABLE, (object)[
                'courseid' => $row->courseid,
                'cmid' => $cmid,
                'sourceid' => $row->sourceid,
                'filepath' => $row->filepath,
                'commitsha' => $row->latestsha,
                'blobsha' => $row->latestblobsha,
                'itemtype' => 'book',
                'contenthash' => $result['contenthash'],
                'status' => upstream_watcher::STATUS_CURRENT,
                'custommodified' => 0,
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
            // The edited Book stays as it is and is no longer offered for this commit.
            $DB->update_record(upstream_watcher::TABLE, (object)['id' => $row->id, 'status' => upstream_watcher::STATUS_CURRENT,
                'custommodified' => 1, 'timemodified' => $now]);
            $mode = self::MODE_COPIED;
        }

        module_updated::create([
            'objectid' => $row->id,
            'context' => \context_module::instance($cmid),
            'other' => ['mode' => $mode, 'commitsha' => $row->latestsha, 'originalcmid' => $row->cmid],
        ])->trigger();
        return $mode;
    }

    /**
     * Keeps a Book as it is: the change is no longer offered until a newer upstream commit.
     *
     * @param int $id Sync id
     */
    public static function dismiss(int $id): void {
        global $DB;
        $row = self::get($id);
        if ($row->status === upstream_watcher::STATUS_CURRENT) {
            return;
        }
        $DB->update_record(upstream_watcher::TABLE, (object)['id' => $row->id, 'status' => upstream_watcher::STATUS_CURRENT,
            'timemodified' => time()]);
        update_dismissed::create([
            'objectid' => $row->id,
            'context' => \context_module::instance($row->cmid),
            'other' => ['commitsha' => (string)$row->latestsha, 'status' => $row->status],
        ])->trigger();
    }

    /**
     * Links from one file to another file of the same source resolve to the other file's Book in the course.
     *
     * @param int $courseid Course
     * @param int $sourceid Source
     * @return array<string, string> Path => module URL
     */
    public static function module_urls(int $courseid, int $sourceid): array {
        global $DB;
        $urls = [];
        $rows = $DB->get_records(
            upstream_watcher::TABLE,
            ['courseid' => $courseid, 'sourceid' => $sourceid],
            'id',
            'id, filepath, cmid'
        );
        foreach ($rows as $row) {
            $urls[$row->filepath] ??= (new \moodle_url('/mod/book/view.php', ['id' => $row->cmid]))->out(false);
        }
        return $urls;
    }
}
