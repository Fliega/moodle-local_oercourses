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

use local_oercourses\builder\book_builder;
use local_oercourses\parser\markdown_renderer;

/**
 * Repairs formulas in the Books that versions before 0.4.6 built. Queued once by the upgrade.
 *
 * It can run again after an interruption: only chapters with one of the two faults are changed.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class repair_formulas extends \core\task\adhoc_task {
    /**
     * Returns the task name shown to administrators.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskrepairformulas', 'local_oercourses');
    }

    /**
     * Runs the task.
     */
    public function execute() {
        global $DB;
        $label = $DB->sql_like('c.content', ':label');
        $formula = $DB->sql_like('c.content', ':formula');
        $chapters = $DB->get_recordset_sql(
            "SELECT c.id, c.bookid, c.content, s.id AS syncid, s.contenthash
               FROM {local_oercourses_sync} s
               JOIN {course_modules} cm ON cm.id = s.cmid
               JOIN {modules} m ON m.id = cm.module AND m.name = 'book'
               JOIN {book_chapters} c ON c.bookid = cm.instance
              WHERE s.itemtype = 'book' AND ($label OR $formula)
           ORDER BY c.bookid, c.pagenum",
            ['label' => '%:eqlabel:%', 'formula' => '%="%' . $DB->sql_like_escape('\\(') . '%']
        );
        $repaired = [];
        foreach ($chapters as $chapter) {
            $content = markdown_renderer::repair_stored((string)$chapter->content);
            if ($content === (string)$chapter->content) {
                continue;
            }
            $bookid = (int)$chapter->bookid;
            // Only a Book nobody edited gets a new hash, so edited Books are still recognised as edited.
            $repaired[$bookid] ??= $chapter->contenthash === book_builder::content_hash($bookid) ? (int)$chapter->syncid : 0;
            $DB->set_field('book_chapters', 'content', $content, ['id' => $chapter->id]);
        }
        $chapters->close();
        foreach ($repaired as $bookid => $syncid) {
            if ($syncid) {
                $DB->set_field('local_oercourses_sync', 'contenthash', book_builder::content_hash($bookid), ['id' => $syncid]);
            }
            $DB->execute('UPDATE {book} SET revision = revision + 1 WHERE id = ?', [$bookid]);
        }
        mtrace('Repaired ' . count($repaired) . ' Books.');
    }
}
