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

use local_oercourses\builder\attribution;
use local_oercourses\builder\book_builder;
use local_oercourses\sync\upstream_watcher;

/**
 * Removes links to upstream notebooks with solutions from content that versions before 0.4.3 built. Queued by the upgrade.
 *
 * It can run again after an interruption: content without such a link stays as it is.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class unlink_solutions extends \core\task\adhoc_task {
    /**
     * Returns the task name shown to administrators.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskunlinksolutions', 'local_oercourses');
    }

    /**
     * Runs the task.
     */
    public function execute() {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT s.id, s.courseid, s.cmid, s.sourceid, s.filepath, s.contenthash, cm.instance
               FROM {local_oercourses_sync} s
               JOIN {course_modules} cm ON cm.id = s.cmid
               JOIN {modules} m ON m.id = cm.module AND m.name = 'book'
              WHERE s.itemtype = 'book'
           ORDER BY s.id"
        );
        $count = 0;
        foreach ($rows as $row) {
            $source = $DB->get_record('local_oercourses_sources', ['id' => $row->sourceid]);
            if ($source && str_ends_with(strtolower($row->filepath), '.ipynb') && $this->is_assignment($row, $source)) {
                $this->unlink($row, $source);
                $count++;
            }
        }
        mtrace(sprintf('Checked %d Books built from notebooks with solutions.', $count));
    }

    /**
     * Whether a Book was built from a notebook with solutions.
     *
     * Its text shows the code that replaced the solutions. If a teacher has removed that code, the assignment built from
     * the same file still names it.
     *
     * @param \stdClass $row Sync record with the Book id as instance
     * @param \stdClass $source Source record
     * @return bool
     */
    private function is_assignment(\stdClass $row, \stdClass $source): bool {
        global $DB;
        $chapters = implode('', $DB->get_fieldset('book_chapters', 'content', ['bookid' => $row->instance]));
        if (str_contains($chapters, 'YOUR CODE HERE') && str_contains($chapters, 'NotImplementedError')) {
            return true;
        }
        foreach ($DB->get_fieldset('assign', 'intro', ['course' => $row->courseid]) as $intro) {
            if (attribution::unlink_file((string)$intro, $source, $row->filepath) !== (string)$intro) {
                return true;
            }
        }
        return false;
    }

    /**
     * Unlinks the file everywhere in the course where the attribution was added.
     *
     * @param \stdClass $row Sync record with the Book id as instance
     * @param \stdClass $source Source record
     */
    private function unlink(\stdClass $row, \stdClass $source): void {
        global $DB;
        $bookid = (int)$row->instance;
        // Only a Book nobody edited gets a new hash, so edited Books are still recognised as edited.
        $unedited = $row->contenthash === book_builder::content_hash($bookid);
        if ($this->replace('book_chapters', 'content', 'bookid = :id', ['id' => $bookid], $source, $row->filepath)) {
            if ($unedited) {
                $DB->set_field(upstream_watcher::TABLE, 'contenthash', book_builder::content_hash($bookid), ['id' => $row->id]);
            }
            $DB->execute('UPDATE {book} SET revision = revision + 1 WHERE id = ?', [$bookid]);
        }

        $course = ['course' => $row->courseid];
        foreach (['book', 'assign', 'quiz'] as $table) {
            $this->replace($table, 'intro', 'course = :course', $course, $source, $row->filepath);
        }
        $this->replace('course_sections', 'summary', 'course = :course', $course, $source, $row->filepath);
        $this->replace(
            'glossary_entries',
            'definition',
            'glossaryid IN (SELECT id FROM {glossary} WHERE course = :course)',
            $course,
            $source,
            $row->filepath
        );
        $like = $DB->sql_like('generalfeedback', ':marker');
        $marker = ['marker' => '%' . $DB->sql_like_escape('local-oercourses-attribution') . '%'];
        foreach ($this->replace('question', 'generalfeedback', $like, $marker, $source, $row->filepath) as $questionid) {
            \question_bank::notify_question_edited($questionid);
        }
        rebuild_course_cache((int)$row->courseid, true);
    }

    /**
     * Unlinks the file in one field of the selected records.
     *
     * @param string $table Table
     * @param string $field Field with HTML
     * @param string $select SQL condition
     * @param array $params Named parameters
     * @param \stdClass $source Source record
     * @param string $path File path
     * @return int[] Ids of the changed records
     */
    private function replace(
        string $table,
        string $field,
        string $select,
        array $params,
        \stdClass $source,
        string $path
    ): array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/questionlib.php');
        $changed = [];
        $records = $DB->get_recordset_select($table, $select, $params, 'id', 'id, ' . $field);
        foreach ($records as $record) {
            $html = attribution::unlink_file((string)$record->$field, $source, $path);
            if ($html !== (string)$record->$field) {
                $DB->set_field($table, $field, $html, ['id' => $record->id]);
                $changed[] = (int)$record->id;
            }
        }
        $records->close();
        return $changed;
    }
}
