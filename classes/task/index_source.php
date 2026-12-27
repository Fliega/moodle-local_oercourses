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

namespace local_oercourses\task;

use local_oercourses\helper;
use local_oercourses\source\indexer;
use local_oercourses\source\registry;

/**
 * Ad hoc task that indexes one source.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class index_source extends \core\task\adhoc_task {
    /**
     * Returns the task name shown to administrators.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskindexsource', 'local_oercourses');
    }

    /**
     * One source at a time, so that a slow server does not take all the places for background work.
     *
     * @return int
     */
    protected function get_default_concurrency_limit(): int {
        return 1;
    }

    /**
     * Runs the task.
     */
    public function execute() {
        if (!helper::is_enabled()) {
            mtrace('local_oercourses is disabled, nothing to do.');
            return;
        }
        $data = $this->get_custom_data();
        $sourceid = (int)($data->sourceid ?? 0);
        if (!$sourceid || !registry::get($sourceid, IGNORE_MISSING)) {
            mtrace("Source {$sourceid} no longer exists.");
            return;
        }
        $start = microtime(true);
        $since = (int)($data->since ?? 0);
        $stats = \core\di::get(indexer::class)->index($sourceid, !empty($data->force), $since);
        if ($stats['status'] === 'partial') {
            // This task is still in the queue, and Moodle drops a second one with the same data. The number makes each part
            // different, and the same part cannot be queued twice.
            $force = !empty($data->force);
            indexer::queue($sourceid, $force, $force ? ($since ?: (int)$start) : 0, (int)($data->part ?? 0) + 1);
        }
        mtrace(sprintf(
            'Source %d: %s at %s, %d added, %d updated, %d unchanged, %d removed, %d failed (%.1f s).',
            $sourceid,
            $stats['status'],
            $stats['commit'] ?? '-',
            $stats['added'],
            $stats['updated'],
            $stats['unchanged'],
            $stats['removed'],
            $stats['failed'],
            microtime(true) - $start
        ));
    }
}
