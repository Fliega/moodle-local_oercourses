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

/**
 * Reads the history of a registry source from the standard log.
 *
 * Every change to a source fires an event, so the standard log is the audit trail; the plugin keeps no copy of it.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class audit_log {
    /** @var \core\log\sql_reader|null First enabled reader that supports SQL selects. */
    private ?\core\log\sql_reader $reader;

    /**
     * Constructor.
     *
     * @param \core\log\sql_reader|null $reader Reader to use; the first enabled SQL reader when null
     */
    public function __construct(?\core\log\sql_reader $reader = null) {
        if ($reader === null) {
            $readers = get_log_manager()->get_readers(\core\log\sql_reader::class);
            $reader = $readers ? reset($readers) : null;
        }
        $this->reader = $reader;
    }

    /**
     * Whether a log store that can be queried is enabled.
     *
     * @return bool
     */
    public function is_available(): bool {
        return $this->reader !== null;
    }

    /**
     * Where clause selecting the events of one source.
     *
     * @param int $sourceid Source id
     * @return array{0: string, 1: array} SQL and parameters
     */
    private function where(int $sourceid): array {
        return [
            'component = :component AND objecttable = :objecttable AND objectid = :objectid',
            ['component' => 'local_oercourses', 'objecttable' => registry::TABLE, 'objectid' => $sourceid],
        ];
    }

    /**
     * Number of logged events of a source.
     *
     * @param int $sourceid Source id
     * @return int
     */
    public function count(int $sourceid): int {
        if (!$this->reader) {
            return 0;
        }
        [$where, $params] = $this->where($sourceid);
        return (int)$this->reader->get_events_select_count($where, $params);
    }

    /**
     * Logged events of a source, newest first.
     *
     * @param int $sourceid Source id
     * @param int $limitfrom Offset
     * @param int $limitnum Maximum number of entries
     * @return array<int, array{time: int, actor: string, userid: int, name: string, description: string, eventname: string}>
     */
    public function entries(int $sourceid, int $limitfrom = 0, int $limitnum = 50): array {
        global $DB;

        if (!$this->reader) {
            return [];
        }
        [$where, $params] = $this->where($sourceid);
        $events = $this->reader->get_events_select($where, $params, 'timecreated DESC, id DESC', $limitfrom, $limitnum);

        // Load the people in one query instead of one per row.
        $userids = array_unique(array_filter(array_map(static fn($event): int => (int)$event->userid, $events)));
        $users = [];
        if ($userids) {
            $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
            $users = $DB->get_records_list('user', 'id', $userids, '', $fields);
        }

        $entries = [];
        foreach ($events as $event) {
            $userid = (int)$event->userid;
            if ($userid === 0) {
                $actor = get_string('actorautomatic', 'local_oercourses');
            } else if (isset($users[$userid])) {
                $actor = fullname($users[$userid]);
            } else {
                $actor = get_string('actordeleted', 'local_oercourses', $userid);
            }
            $entries[] = [
                'time' => (int)$event->timecreated,
                'userid' => $userid,
                'actor' => $actor,
                'eventname' => $event->eventname,
                'name' => $event->get_name(),
                'description' => $event->get_description(),
            ];
        }
        return $entries;
    }
}
