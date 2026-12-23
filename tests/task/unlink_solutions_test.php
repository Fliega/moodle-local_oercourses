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

use local_oercourses\builder\attribution;
use local_oercourses\builder\book_builder;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(unlink_solutions::class)]
#[CoversClass(attribution::class)]
/**
 * Tests for removing links to notebooks with solutions from content built by earlier versions.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\task\unlink_solutions
 * @covers     \local_oercourses\builder\attribution
 */
final class unlink_solutions_test extends \advanced_testcase {
    /** @var string Code that replaced a solution, as shown in a Book. */
    private const STARTER = '<pre># YOUR CODE HERE' . "\n" . 'raise NotImplementedError()</pre>';

    /**
     * Creates a Book as version 0.4.1 stored it, with its sync record.
     *
     * @param \stdClass $course Course
     * @param \stdClass $source Source
     * @param string $path File path
     * @param string $text Text of the chapter
     * @param bool $edited Whether a teacher has edited the Book
     * @return \stdClass Sync record with bookid
     */
    private function create_book(\stdClass $course, \stdClass $source, string $path, string $text, bool $edited): \stdClass {
        global $DB;
        $sha = str_repeat('a', 40);
        $footer = attribution::footer($source, $sha, $path);
        $book = $this->getDataGenerator()->create_module('book', ['course' => $course->id]);
        $DB->set_field('book', 'intro', $footer, ['id' => $book->id]);
        $chapter = $this->getDataGenerator()->get_plugin_generator('mod_book')->create_chapter(['bookid' => $book->id]);
        $content = attribution::notebook_links($source, $sha, $path) . $text . $footer;
        $DB->set_field('book_chapters', 'content', $content, ['id' => $chapter->id]);
        $sync = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_sync([
            'courseid' => $course->id, 'sourceid' => $source->id, 'itemtype' => 'book', 'status' => 'current',
            'cmid' => $book->cmid, 'filepath' => $path,
            'contenthash' => $edited ? sha1('before the edit') : book_builder::content_hash((int)$book->id),
        ]);
        $sync->bookid = (int)$book->id;
        return $sync;
    }

    /**
     * Links to the notebook go, its name and the repository stay, and other notebooks keep their links.
     */
    public function test_execute(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source();
        $solved = $this->create_book($course, $source, 'lab/Übung 1.ipynb', self::STARTER, false);
        $edited = $this->create_book($course, $source, 'lab/two.ipynb', '<p>Rewritten by the teacher.</p>', true);
        $plain = $this->create_book($course, $source, 'lab/plain.ipynb', '<p>Text</p>', false);
        $before = $DB->get_field('book_chapters', 'content', ['bookid' => $plain->bookid]);

        // The second Book is recognised by its assignment, which was built at another commit.
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $DB->set_field(
            'assign',
            'intro',
            attribution::footer($source, str_repeat('b', 40), 'lab/two.ipynb'),
            ['id' => $assign->id]
        );
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $question = $generator->create_question('essay', null, ['category' => $generator->create_question_category()->id]);
        $DB->set_field(
            'question',
            'generalfeedback',
            attribution::footer($source, str_repeat('a', 40), 'lab/Übung 1.ipynb'),
            ['id' => $question->id]
        );

        ob_start();
        (new unlink_solutions())->execute();
        (new unlink_solutions())->execute();
        ob_end_clean();

        foreach ([[$solved, 'lab/Übung 1.ipynb'], [$edited, 'lab/two.ipynb']] as [$sync, $path]) {
            $texts = [
                $DB->get_field('book_chapters', 'content', ['bookid' => $sync->bookid]),
                $DB->get_field('book', 'intro', ['id' => $sync->bookid]),
            ];
            foreach ($texts as $text) {
                $this->assertDoesNotMatchRegularExpression('~href="[^"]*ipynb~', $text);
                $this->assertStringNotContainsString('notebooklinks', $text);
                $this->assertStringContainsString($path, $text);
                $this->assertStringContainsString('href="' . $source->repourl . '"', $text);
            }
        }
        $this->assertStringNotContainsString('two.ipynb"', $DB->get_field('assign', 'intro', ['id' => $assign->id]));
        $this->assertStringNotContainsString(
            '.ipynb"',
            $DB->get_field('question', 'generalfeedback', ['id' => $question->id])
        );
        $this->assertSame($before, $DB->get_field('book_chapters', 'content', ['bookid' => $plain->bookid]));

        // The unlinked Book still counts as not edited, the edited one still as edited.
        $this->assertSame(
            book_builder::content_hash($solved->bookid),
            $DB->get_field('local_oercourses_sync', 'contenthash', ['id' => $solved->id])
        );
        $this->assertSame(
            sha1('before the edit'),
            $DB->get_field('local_oercourses_sync', 'contenthash', ['id' => $edited->id])
        );
    }
}
