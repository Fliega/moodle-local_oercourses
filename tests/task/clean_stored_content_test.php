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

namespace local_oercourses\task;

use local_oercourses\builder\book_builder;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the task that cleans content stored by earlier versions.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\task\clean_stored_content
 */
#[CoversClass(clean_stored_content::class)]
final class clean_stored_content_test extends \advanced_testcase {
    /** @var string HTML as earlier versions stored it. */
    private const UNSAFE = '<p>Text</p><img src="x.png" alt="x" onerror="alert(1)"><script>alert(1)</script>';

    /**
     * Creates a Book with one unsafe chapter.
     *
     * @param \stdClass $course Course
     * @return array{0: \stdClass, 1: int} Book with cmid, chapter id
     */
    private function create_book(\stdClass $course): array {
        global $DB;
        $book = $this->getDataGenerator()->create_module('book', ['course' => $course->id]);
        $chapter = $this->getDataGenerator()->get_plugin_generator('mod_book')->create_chapter(['bookid' => $book->id]);
        $DB->set_field('book_chapters', 'content', self::UNSAFE, ['id' => $chapter->id]);
        return [$book, (int)$chapter->id];
    }

    /**
     * Runs the task.
     */
    private function run_task(): void {
        ob_start();
        (new clean_stored_content())->execute();
        ob_end_clean();
    }

    /**
     * Generated Books are cleaned with their hash and files; other Books stay as they are.
     */
    public function test_books(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        [$generated, $chapter] = $this->create_book($course);
        [$edited, $editedchapter] = $this->create_book($course);
        [, $otherchapter] = $this->create_book($course);

        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $sourceid = $generator->create_source()->id;
        $common = ['courseid' => $course->id, 'sourceid' => $sourceid, 'itemtype' => 'book', 'status' => 'current'];
        $sync = $generator->create_sync($common + ['cmid' => $generated->cmid,
            'contenthash' => book_builder::content_hash((int)$generated->id)]);
        $editedsync = $generator->create_sync($common + ['cmid' => $edited->cmid, 'contenthash' => sha1('before the edit')]);

        $file = ['contextid' => \context_module::instance($generated->cmid)->id, 'component' => 'mod_book',
            'filearea' => 'chapter', 'itemid' => $chapter, 'filepath' => '/'];
        $fs = get_file_storage();
        $html = '<script>alert(1)</script>';
        $fs->create_file_from_string($file + ['filename' => 'page.html',
            'source' => 'https://github.com/example-org/repo/blob/x/a.md'], $html);
        $fs->create_file_from_string($file + ['filename' => 'teacher.html'], $html);

        $this->run_task();

        foreach ([$chapter, $editedchapter] as $id) {
            $content = $DB->get_field('book_chapters', 'content', ['id' => $id]);
            $this->assertStringNotContainsString('onerror', $content);
            $this->assertStringNotContainsString('<script', $content);
            $this->assertStringContainsString('<p>Text</p>', $content);
        }
        $this->assertSame(self::UNSAFE, $DB->get_field('book_chapters', 'content', ['id' => $otherchapter]));

        // The cleaned Book still counts as not edited, the edited one still as edited.
        $this->assertSame(
            book_builder::content_hash((int)$generated->id),
            $DB->get_field('local_oercourses_sync', 'contenthash', ['id' => $sync->id])
        );
        $this->assertSame(
            sha1('before the edit'),
            $DB->get_field('local_oercourses_sync', 'contenthash', ['id' => $editedsync->id])
        );

        $this->assertFalse($fs->file_exists($file['contextid'], 'mod_book', 'chapter', $chapter, '/', 'page.html'));
        $this->assertTrue($fs->file_exists($file['contextid'], 'mod_book', 'chapter', $chapter, '/', 'teacher.html'));

        // A second run changes nothing.
        $before = $DB->get_field('book', 'revision', ['id' => $generated->id]);
        $this->run_task();
        $this->assertSame($before, $DB->get_field('book', 'revision', ['id' => $generated->id]));
    }

    /**
     * Only questions with the attribution of this plugin are cleaned.
     */
    public function test_questions(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $match = $generator->create_question('match', null, ['category' => $category->id]);
        $essay = $generator->create_question('essay', null, ['category' => $category->id]);
        $other = $generator->create_question('essay', null, ['category' => $category->id]);
        $feedback = '<div class="local-oercourses-attribution border-top mt-4 pt-2"><p>Source</p></div>';
        foreach ([$match, $essay, $other] as $question) {
            $DB->set_field('question', 'questiontext', self::UNSAFE, ['id' => $question->id]);
        }
        foreach ([$match, $essay] as $question) {
            $DB->set_field('question', 'generalfeedback', $feedback, ['id' => $question->id]);
        }
        $DB->set_field('qtype_match_subquestions', 'questiontext', self::UNSAFE, ['questionid' => $match->id]);

        $this->run_task();

        $texts = $DB->get_fieldset_select('qtype_match_subquestions', 'questiontext', 'questionid = ?', [$match->id]);
        $texts[] = $DB->get_field('question', 'questiontext', ['id' => $match->id]);
        $texts[] = $DB->get_field('question', 'questiontext', ['id' => $essay->id]);
        foreach ($texts as $text) {
            $this->assertStringNotContainsString('onerror', $text);
            $this->assertStringNotContainsString('<script', $text);
            $this->assertStringContainsString('<p>Text</p>', $text);
        }
        $this->assertSame(self::UNSAFE, $DB->get_field('question', 'questiontext', ['id' => $other->id]));
    }
}
