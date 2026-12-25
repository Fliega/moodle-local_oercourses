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

namespace local_oercourses\output;

use local_oercourses\source\registry;
use local_oercourses\sync\upstream_watcher;
use renderer_base;

/**
 * List of the generated modules of a course with their upstream state.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_updates implements \renderable, \templatable {
    /**
     * Constructor.
     *
     * @param \stdClass $course Course
     */
    public function __construct(
        /** @var \stdClass Course. */
        private \stdClass $course
    ) {
    }

    /**
     * Exports the data for the template.
     *
     * @param renderer_base $output Renderer
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        global $DB;
        $modinfo = get_fast_modinfo($this->course);
        $cms = $modinfo->get_cms();
        $rows = $DB->get_records(upstream_watcher::TABLE, ['courseid' => $this->course->id], 'id');
        $sources = [];
        $modules = [];
        $pending = 0;
        $baseurl = new \moodle_url('/local/oercourses/updates.php', ['id' => $this->course->id, 'sesskey' => sesskey()]);
        foreach ($rows as $row) {
            $cm = $cms[$row->cmid] ?? null;
            if (!$cm) {
                continue;
            }
            $sources[$row->sourceid] ??= registry::get((int)$row->sourceid, IGNORE_MISSING);
            $source = $sources[$row->sourceid];
            $status = $row->status;
            $outdated = $status === upstream_watcher::STATUS_OUTDATED;
            $removed = $status === upstream_watcher::STATUS_REMOVED;
            $modified = ($outdated || $removed) && upstream_watcher::is_modified($row);
            if ($outdated || $removed) {
                $pending++;
            }
            $compare = null;
            if ($source && $outdated && $row->latestsha) {
                $compare = 'https://github.com/' . rawurlencode($source->repoowner) . '/' . rawurlencode($source->reponame) .
                    '/compare/' . $row->commitsha . '...' . $row->latestsha;
            }
            $canupdate = $outdated && $source && registry::is_usable($source);
            $modules[] = [
                'name' => \local_oercourses\helper::plain($cm->get_formatted_name()),
                'url' => $cm->url ? $cm->url->out(false) : null,
                'hidden' => !$cm->visible,
                'section' => \local_oercourses\helper::plain(get_section_name($this->course, $cm->sectionnum)),
                'source' => $source ? \local_oercourses\helper::plain(format_string($source->name)) : '-',
                'filepath' => $row->filepath,
                'commit' => substr($row->commitsha, 0, 7),
                'latest' => $row->latestsha ? substr($row->latestsha, 0, 7) : null,
                'current' => $status === upstream_watcher::STATUS_CURRENT,
                'outdated' => $outdated,
                'removed' => $removed,
                'modified' => $modified,
                'compareurl' => $compare,
                'updateurl' => $canupdate ? (new \moodle_url($baseurl, ['action' => 'update', 'sync' => $row->id]))->out(false)
                    : null,
                'dismissurl' => ($outdated || $removed)
                    ? (new \moodle_url($baseurl, ['action' => 'dismiss', 'sync' => $row->id]))->out(false) : null,
            ];
        }
        return [
            'modules' => $modules,
            'hasmodules' => (bool)$modules,
            'pending' => $pending,
            'checkurl' => (new \moodle_url($baseurl, ['action' => 'check']))->out(false),
            'watchenabled' => (bool)get_config('local_oercourses', 'watchupstream'),
        ];
    }
}
