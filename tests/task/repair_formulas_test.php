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

#[CoversClass(repair_formulas::class)]
/**
 * Tests for the task that repairs formulas in Books built by earlier versions.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\task\repair_formulas
 */
final class repair_formulas_test extends \advanced_testcase {
    /** @var string Chapter as versions before 0.4.6 stored it. */
    private const BROKEN = '<p>The angle \(\theta\).</p><p>:eqlabel:<code>eq_dot</code></p>'
        . '<p><img src="@@PLUGINFILE@@/a.svg" alt="The angle \(\theta\) between two vectors" /></p>';

    /** @var string The same chapter after the repair. */
    private const REPAIRED = '<p>The angle \(\theta\).</p>'
        . '<p><img src="@@PLUGINFILE@@/a.svg" alt="The angle \theta between two vectors" /></p>';

    /**
     * Creates a Book with one chapter.
     *
     * @param \stdClass $course Course
     * @param string $content Chapter text
     * @return array{0: \stdClass, 1: int} Book with cmid, chapter id
     */
    private function create_book(\stdClass $course, string $content): array {
        global $DB;
        $book = $this->getDataGenerator()->create_module('book', ['course' => $course->id]);
        $chapter = $this->getDataGenerator()->get_plugin_generator('mod_book')->create_chapter(['bookid' => $book->id]);
        $DB->set_field('book_chapters', 'content', $content, ['id' => $chapter->id]);
        return [$book, (int)$chapter->id];
    }

    /**
     * Only generated Books with the fault change, and an edited Book is still recognised as edited.
     */
    public function test_execute(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        [$generated, $chapter] = $this->create_book($course, self::BROKEN);
        [$edited, $editedchapter] = $this->create_book($course, self::BROKEN);
        [$good, $goodchapter] = $this->create_book($course, self::REPAIRED);
        [, $foreignchapter] = $this->create_book($course, self::BROKEN);

        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $common = ['courseid' => $course->id, 'sourceid' => $generator->create_source()->id, 'itemtype' => 'book',
            'status' => 'current'];
        $sync = $generator->create_sync($common + ['cmid' => $generated->cmid,
            'contenthash' => book_builder::content_hash((int)$generated->id)]);
        $editedsync = $generator->create_sync($common + ['cmid' => $edited->cmid, 'contenthash' => sha1('before the edit')]);
        $generator->create_sync($common + ['cmid' => $good->cmid,
            'contenthash' => book_builder::content_hash((int)$good->id)]);
        $goodrevision = $DB->get_field('book', 'revision', ['id' => $good->id]);

        // The second run changes nothing.
        $this->expectOutputString("Repaired 2 Books.\nRepaired 0 Books.\n");
        (new repair_formulas())->execute();
        (new repair_formulas())->execute();

        foreach ([$chapter, $editedchapter, $goodchapter] as $id) {
            $this->assertSame(self::REPAIRED, $DB->get_field('book_chapters', 'content', ['id' => $id]));
        }
        $this->assertSame(self::BROKEN, $DB->get_field('book_chapters', 'content', ['id' => $foreignchapter]));
        $this->assertSame($goodrevision, $DB->get_field('book', 'revision', ['id' => $good->id]));
        $this->assertSame(
            book_builder::content_hash((int)$generated->id),
            $DB->get_field('local_oercourses_sync', 'contenthash', ['id' => $sync->id])
        );
        $this->assertSame(
            sha1('before the edit'),
            $DB->get_field('local_oercourses_sync', 'contenthash', ['id' => $editedsync->id])
        );
    }
}
