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
use local_oercourses\source\license_verifier;
use local_oercourses\source\registry;

/**
 * Scheduled task: re-checks upstream licences of registry sources.
 *
 * Sources that were never checked come first, then the oldest checks. Each run handles a bounded batch so the
 * GitHub rate limit (60 requests an hour without a token) is respected; a rate-limit answer ends the run early and
 * the remaining sources are picked up next time.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class verify_licenses extends \core\task\scheduled_task {
    /** @var int Sources checked per run. */
    public const BATCH = 25;

    /** @var int A check older than this is repeated. */
    public const MAX_AGE = WEEKSECS;

    /**
     * Returns the task name shown to administrators.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskverifylicenses', 'local_oercourses');
    }

    /**
     * Runs the task.
     */
    public function execute() {
        global $DB;

        if (!helper::is_enabled()) {
            mtrace('local_oercourses is disabled, nothing to do.');
            return;
        }

        $ids = $DB->get_fieldset_sql(
            'SELECT id FROM {' . registry::TABLE . '} WHERE licensecheckedat < :cutoff ORDER BY licensecheckedat, id',
            ['cutoff' => time() - self::MAX_AGE],
            0,
            self::BATCH
        );

        $verifier = new license_verifier();
        $checked = 0;
        $failed = 0;
        $started = microtime(true);
        foreach ($ids as $id) {
            try {
                $source = $verifier->verify((int)$id);
                $checked++;
                mtrace("  source {$source->id}: {$source->licensestatus} (" . ($source->licensespdx ?? 'none') . ')');
            } catch (\moodle_exception $e) {
                $failed++;
                mtrace("  source {$id}: " . $e->getMessage());
                if ($e->errorcode === 'errorratelimit') {
                    mtrace('  GitHub rate limit reached, stopping this run.');
                    break;
                }
            }
        }
        mtrace(sprintf(
            'Checked %d of %d sources, %d failed, in %.1f s.',
            $checked,
            count($ids),
            $failed,
            microtime(true) - $started
        ));
    }
}
