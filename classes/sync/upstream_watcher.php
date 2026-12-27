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
use local_oercourses\event\upstream_changed;
use local_oercourses\source\github_client;
use local_oercourses\source\license_gatekeeper;
use local_oercourses\source\registry;

/**
 * Compares generated modules with their upstream files and tells teachers when a file changed.
 *
 * One commit lookup and one tree listing per source cover all courses built from it. A module whose file
 * changed is marked "outdated"; a module whose file is gone is marked "removed". Teachers are notified once
 * per new upstream commit.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class upstream_watcher {
    /** @var string Sync table. */
    public const TABLE = 'local_oercourses_sync';

    /** @var string Generated content matches the upstream file. */
    public const STATUS_CURRENT = 'current';

    /** @var string The upstream file changed. */
    public const STATUS_OUTDATED = 'outdated';

    /** @var string The upstream file no longer exists. */
    public const STATUS_REMOVED = 'removed';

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
     * Checks the sources of the generated modules.
     *
     * @param int|null $courseid Only the modules of this course, or all
     * @return array{sources: int, changed: int, removed: int, errors: string[]}
     */
    public function check(?int $courseid = null): array {
        global $DB;
        $params = ['status' => license_gatekeeper::STATUS_APPROVED];
        $where = '';
        if ($courseid !== null) {
            $where = ' AND y.courseid = :courseid';
            $params['courseid'] = $courseid;
        }
        $sourceids = $DB->get_fieldset_sql("SELECT DISTINCT s.id
                                              FROM {" . self::TABLE . "} y
                                              JOIN {" . registry::TABLE . "} s ON s.id = y.sourceid
                                             WHERE s.enabled = 1 AND s.licensestatus = :status $where", $params);
        $summary = ['sources' => 0, 'changed' => 0, 'removed' => 0, 'errors' => []];
        foreach ($sourceids as $sourceid) {
            $source = registry::get((int)$sourceid);
            try {
                $result = $this->check_source($source, $courseid);
            } catch (\moodle_exception $e) {
                // One unreachable repository must not stop the others.
                $summary['errors'][] = $source->name . ': ' . $e->getMessage();
                continue;
            }
            $summary['sources']++;
            $summary['changed'] += $result['changed'];
            $summary['removed'] += $result['removed'];
        }
        return $summary;
    }

    /**
     * Checks the modules built from one source.
     *
     * @param \stdClass $source Source
     * @param int|null $courseid Only this course, or all
     * @return array{changed: int, removed: int}
     */
    public function check_source(\stdClass $source, ?int $courseid = null): array {
        global $DB;
        $latest = $this->client->resolve_commit($source->repoowner, $source->reponame, $source->branch);
        if ($latest === null) {
            throw new \moodle_exception('errorbranchnotfound', 'local_oercourses', '', s($source->branch));
        }
        $conditions = ['sourceid' => $source->id];
        if ($courseid !== null) {
            $conditions['courseid'] = $courseid;
        }
        $rows = array_filter(
            $DB->get_records(self::TABLE, $conditions),
            fn($row) => ($row->latestsha ?: $row->commitsha) !== $latest
        );
        if (!$rows) {
            return ['changed' => 0, 'removed' => 0];
        }

        $tree = $this->client->fetch_tree($source->repoowner, $source->reponame, $latest);
        $now = time();
        $changes = [];
        $counts = ['changed' => 0, 'removed' => 0];
        foreach ($rows as $row) {
            $blob = $tree['files'][$row->filepath]['sha'] ?? null;
            if ($blob === null && $tree['truncated']) {
                // GitHub cuts the list of very large repositories, so the file may still be there.
                continue;
            }
            $update = ['id' => $row->id, 'latestsha' => $latest, 'latestblobsha' => $blob, 'timemodified' => $now];
            if ($blob === null) {
                $update['status'] = self::STATUS_REMOVED;
                $counts['removed']++;
            } else if ($row->blobsha !== null && $blob === $row->blobsha) {
                // Same file content in a newer commit: nothing to do for the teacher.
                $update['status'] = self::STATUS_CURRENT;
            } else {
                $update['status'] = self::STATUS_OUTDATED;
                $counts['changed']++;
            }
            if ($update['status'] !== self::STATUS_CURRENT) {
                $update['custommodified'] = self::is_modified($row) ? 1 : 0;
                $changes[(int)$row->courseid][] = (object)array_merge((array)$row, $update);
            }
            $DB->update_record(self::TABLE, (object)$update);
        }

        foreach ($changes as $id => $modules) {
            $this->notify($id, $source, $modules);
        }
        return $counts;
    }

    /**
     * Whether a teacher changed a generated module since it was built or last updated.
     *
     * @param \stdClass $row Sync record
     * @return bool
     */
    public static function is_modified(\stdClass $row): bool {
        global $DB;
        if (!empty($row->custommodified)) {
            return true;
        }
        if ($row->itemtype !== 'book' || $row->contenthash === null) {
            return false;
        }
        $bookid = $DB->get_field('course_modules', 'instance', ['id' => $row->cmid]);
        return $bookid && book_builder::content_hash((int)$bookid) !== $row->contenthash;
    }

    /**
     * Logs the change and sends a notification to the course's teachers.
     *
     * @param int $courseid Course
     * @param \stdClass $source Source
     * @param \stdClass[] $modules Changed sync records
     */
    private function notify(int $courseid, \stdClass $source, array $modules): void {
        $course = get_course($courseid);
        $context = \context_course::instance($courseid);
        upstream_changed::create([
            'objectid' => $source->id,
            'context' => $context,
            'userid' => 0,
            'other' => ['modules' => count($modules), 'commitsha' => $modules[0]->latestsha, 'automatic' => true],
        ])->trigger();

        $titles = [];
        $modinfo = get_fast_modinfo($course);
        foreach ($modules as $module) {
            $cm = $modinfo->get_cms()[$module->cmid] ?? null;
            $titles[] = $cm ? \local_oercourses\helper::plain($cm->get_formatted_name()) : $module->filepath;
        }
        $url = new \moodle_url('/local/oercourses/updates.php', ['id' => $courseid]);
        $a = (object)[
            'course' => \local_oercourses\helper::plain(format_string($course->fullname, true, ['context' => $context])),
            'source' => \local_oercourses\helper::plain(format_string($source->name)),
            'count' => count($modules),
            'modules' => implode(', ', $titles),
            'url' => $url->out(false),
        ];
        foreach (get_enrolled_users($context, 'moodle/course:manageactivities', 0, 'u.*', null, 0, 0, true) as $user) {
            $message = new \core\message\message();
            $message->component = 'local_oercourses';
            $message->name = 'upstreamchanged';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->subject = get_string('upstreamchangedsubject', 'local_oercourses', $a);
            $message->fullmessage = get_string('upstreamchangedbody', 'local_oercourses', $a);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = '';
            $message->smallmessage = get_string('upstreamchangedsubject', 'local_oercourses', $a);
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = get_string('courseupdates', 'local_oercourses');
            $message->courseid = $courseid;
            message_send($message);
        }
    }
}
