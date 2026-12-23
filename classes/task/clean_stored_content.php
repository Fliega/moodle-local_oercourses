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

use local_oercourses\builder\asset_localizer;
use local_oercourses\builder\book_builder;

/**
 * Cleans the Books and questions that versions before 0.4.2 stored without cleaning. Queued once by the upgrade.
 *
 * It can run again after an interruption: content that is clean already stays as it is.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class clean_stored_content extends \core\task\adhoc_task {
    /**
     * Returns the task name shown to administrators.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskcleanstoredcontent', 'local_oercourses');
    }

    /**
     * Runs the task.
     */
    public function execute() {
        mtrace(sprintf('Cleaned %d Books and %d questions.', $this->clean_books(), $this->clean_questions()));
    }

    /**
     * Cleans the chapters of generated Books and removes copied files that are not images.
     *
     * @return int Books changed
     */
    private function clean_books(): int {
        global $DB;
        $changed = 0;
        $books = $DB->get_records_sql(
            "SELECT s.id, s.cmid, s.contenthash, cm.instance
               FROM {local_oercourses_sync} s
               JOIN {course_modules} cm ON cm.id = s.cmid
               JOIN {modules} m ON m.id = cm.module AND m.name = 'book'
              WHERE s.itemtype = 'book'"
        );
        foreach ($books as $row) {
            $bookid = (int)$row->instance;
            $this->remove_files((int)$row->cmid);
            // Only a Book nobody edited gets a new hash, so edited Books are still recognised as edited.
            $unedited = $row->contenthash === book_builder::content_hash($bookid);
            $dirty = false;
            foreach ($DB->get_records('book_chapters', ['bookid' => $bookid], 'pagenum', 'id, content') as $chapter) {
                $clean = clean_text($chapter->content, FORMAT_HTML);
                if ($clean !== (string)$chapter->content) {
                    $DB->set_field('book_chapters', 'content', $clean, ['id' => $chapter->id]);
                    $dirty = true;
                }
            }
            if (!$dirty) {
                continue;
            }
            $changed++;
            if ($unedited) {
                $DB->set_field('local_oercourses_sync', 'contenthash', book_builder::content_hash($bookid), ['id' => $row->id]);
            }
            $DB->execute('UPDATE {book} SET revision = revision + 1 WHERE id = ?', [$bookid]);
        }
        return $changed;
    }

    /**
     * Deletes files copied from a repository that are not images. Files added by teachers have no GitHub source.
     *
     * @param int $cmid Book course module id
     */
    private function remove_files(int $cmid): void {
        $context = \context_module::instance($cmid);
        foreach (get_file_storage()->get_area_files($context->id, 'mod_book', 'chapter', false, 'id', false) as $file) {
            if (
                str_starts_with((string)$file->get_source(), 'https://github.com/')
                    && !asset_localizer::is_image($file->get_filename(), $file->get_content())
            ) {
                $file->delete();
            }
        }
    }

    /**
     * Cleans the texts taken from repositories in generated questions, which carry the attribution in their feedback.
     *
     * @return int Questions changed
     */
    private function clean_questions(): int {
        global $CFG, $DB;
        require_once($CFG->libdir . '/questionlib.php');
        $changed = 0;
        $like = $DB->sql_like('generalfeedback', ':marker');
        $params = ['marker' => '%' . $DB->sql_like_escape('local-oercourses-attribution') . '%'];
        $questions = $DB->get_records_select('question', $like, $params, '', 'id, qtype, questiontext');
        foreach ($questions as $question) {
            $dirty = $this->clean_field('question', $question);
            if ($question->qtype === 'match') {
                $subs = $DB->get_records('qtype_match_subquestions', ['questionid' => $question->id], '', 'id, questiontext');
                foreach ($subs as $sub) {
                    $dirty = $this->clean_field('qtype_match_subquestions', $sub) || $dirty;
                }
            }
            if ($dirty) {
                \question_bank::notify_question_edited($question->id);
                $changed++;
            }
        }
        return $changed;
    }

    /**
     * Cleans the question text of one record.
     *
     * @param string $table Table
     * @param \stdClass $record Record with id and questiontext
     * @return bool Whether the text changed
     */
    private function clean_field(string $table, \stdClass $record): bool {
        global $DB;
        $clean = clean_text($record->questiontext, FORMAT_HTML);
        if ($clean === (string)$record->questiontext) {
            return false;
        }
        $DB->set_field($table, 'questiontext', $clean, ['id' => $record->id]);
        return true;
    }
}
