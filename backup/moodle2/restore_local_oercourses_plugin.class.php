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

/**
 * Restore of the upstream mapping of generated course modules.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Restores the upstream mapping of a module.
 *
 * The source is looked up by repository and branch. When the target site has no such source in its registry the
 * mapping is skipped: the module itself is restored normally and only loses upstream update notices.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_local_oercourses_plugin extends restore_local_plugin {
    /** @var int Id of the restored mapping of a Book that nobody edited, or 0. */
    private int $unedited = 0;

    /**
     * Returns the paths handled at module level.
     *
     * @return restore_path_element[]
     */
    protected function define_module_plugin_structure() {
        return [new restore_path_element('local_oercourses_sync', $this->get_pathfor('/sync'))];
    }

    /**
     * Restores one mapping.
     *
     * @param array $data Backed up data
     */
    public function process_local_oercourses_sync($data) {
        global $DB;

        $data = (object)$data;
        $parsed = \local_oercourses\source\registry::parse_repo_url((string)$data->repourl);
        // A backup file can come from anywhere. A path or commit that no request could use is not taken over.
        $path = \local_oercourses\source\github_client::clean_path((string)$data->filepath);
        $hash = fn($value): ?string => is_string($value) && preg_match('/^[0-9a-f]{40}$/', $value) ? $value : null;
        if ($parsed === null || $path === null || $path !== $data->filepath || $hash($data->commitsha) === null) {
            return;
        }
        $sourceid = $DB->get_field(
            'local_oercourses_sources',
            'id',
            ['repoowner' => $parsed['owner'], 'reponame' => $parsed['repo'], 'branch' => $data->branch]
        );
        $cmid = (int)$this->task->get_moduleid();
        if (!$sourceid || !$cmid || $DB->record_exists('local_oercourses_sync', ['cmid' => $cmid])) {
            return;
        }

        // Backups made before 0.4.6 do not say whether the content was edited: there, the hash stays as it was.
        $edited = $data->edited ?? null;
        $id = $DB->insert_record('local_oercourses_sync', (object)[
            'courseid' => (int)$this->task->get_courseid(),
            'cmid' => $cmid,
            'sourceid' => (int)$sourceid,
            'filepath' => $data->filepath,
            'commitsha' => $data->commitsha,
            // Backups made before 0.2.0 lack these; the upstream watcher then treats the module as changed.
            'blobsha' => $hash($data->blobsha ?? null),
            'itemtype' => 'book',
            'contenthash' => $hash($data->contenthash ?? null),
            // Upstream state is checked again for the restored course.
            'status' => 'current',
            'custommodified' => (int)($edited ?? $data->custommodified),
            'timecreated' => (int)$data->timecreated,
            'timemodified' => (int)$data->timemodified,
        ]);
        if ($edited !== null && !$edited && ($data->itemtype ?? '') === 'book' && $hash($data->contenthash ?? null) !== null) {
            $this->unedited = (int)$id;
        }
    }

    /**
     * Takes the hash of an unedited Book again, now that the links in it lead to the modules of this course.
     */
    protected function after_restore_module() {
        global $DB;
        if (!$this->unedited) {
            return;
        }
        $bookid = (int)$DB->get_field('course_modules', 'instance', ['id' => $this->task->get_moduleid()]);
        $hash = \local_oercourses\builder\book_builder::content_hash($bookid);
        $DB->set_field('local_oercourses_sync', 'contenthash', $hash, ['id' => $this->unedited]);
    }
}
