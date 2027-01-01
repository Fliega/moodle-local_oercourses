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

namespace local_oercourses;

use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once(__DIR__ . '/../backup/moodle2/backup_local_oercourses_plugin.class.php');
require_once(__DIR__ . '/../backup/moodle2/restore_local_oercourses_plugin.class.php');

#[CoversClass(\backup_local_oercourses_plugin::class)]
#[CoversClass(\restore_local_oercourses_plugin::class)]
/**
 * Tests for backup and restore of the upstream mapping.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \\backup_local_oercourses_plugin
 * @covers     \\restore_local_oercourses_plugin
 */
final class backup_restore_test extends \advanced_testcase {
    /**
     * Backs up a course and restores it into a new course.
     *
     * @param int $courseid Course to back up
     * @return int New course id
     */
    private function backup_and_restore(int $courseid): int {
        global $CFG, $USER;

        $CFG->backup_file_logger_level = \backup::LOG_NONE;
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $courseid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $newcourseid = \restore_dbops::create_new_course('Restored', 'restored', \core_course_category::get_default()->id);
        $rc = new \restore_controller(
            $backupid,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return (int)$newcourseid;
    }

    /**
     * Mappings follow their modules into the restored course.
     */
    public function test_backup_restore(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $source = $generator->create_source(['repourl' => 'https://github.com/d2l-ai/d2l-en-test', 'branch' => 'master']);
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Grundlagen der Statistik']);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Lineare Algebra']);
        $generator->create_sync(['courseid' => $course->id, 'cmid' => $page->cmid, 'sourceid' => $source->id,
            'filepath' => 'chapter_preliminaries/linear-algebra.md', 'commitsha' => str_repeat('b', 40),
            'blobsha' => str_repeat('c', 40), 'contenthash' => str_repeat('d', 40), 'status' => 'outdated',
            'latestsha' => str_repeat('e', 40), 'custommodified' => 1]);

        $newcourseid = $this->backup_and_restore((int)$course->id);

        $newcmid = $DB->get_field('course_modules', 'id', ['course' => $newcourseid, 'module' =>
            $DB->get_field('modules', 'id', ['name' => 'page'])], MUST_EXIST);
        $sync = $DB->get_record('local_oercourses_sync', ['cmid' => $newcmid], '*', MUST_EXIST);
        $this->assertSame($newcourseid, (int)$sync->courseid);
        $this->assertSame($source->id, (int)$sync->sourceid);
        $this->assertSame('chapter_preliminaries/linear-algebra.md', $sync->filepath);
        $this->assertSame(str_repeat('b', 40), $sync->commitsha);
        $this->assertSame(1, (int)$sync->custommodified);
        $this->assertSame(str_repeat('c', 40), $sync->blobsha);
        $this->assertSame(str_repeat('d', 40), $sync->contenthash);
        $this->assertSame('current', $sync->status);
        $this->assertNull($sync->latestsha);
    }

    /**
     * In a copied course, only the Books that were edited in the original count as edited, also when they hold links.
     */
    public function test_edited_books(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $source = $generator->create_source();
        $course = $this->getDataGenerator()->create_course();
        foreach (['a.md', 'b.md'] as $path) {
            $book = $this->getDataGenerator()->create_module('book', ['course' => $course->id]);
            $link = '<p><a href="' . (new \moodle_url('/mod/book/view.php', ['id' => $book->cmid]))->out() . '">Link</a></p>';
            $this->getDataGenerator()->get_plugin_generator('mod_book')
                ->create_chapter(['bookid' => $book->id, 'content' => $link]);
            $hash = $path === 'a.md' ? builder\book_builder::content_hash((int)$book->id) : sha1('before the edit');
            $generator->create_sync(['courseid' => $course->id, 'cmid' => $book->cmid, 'sourceid' => $source->id,
                'filepath' => $path, 'itemtype' => 'book', 'contenthash' => $hash]);
        }

        $newcourseid = $this->backup_and_restore((int)$course->id);

        $rows = $DB->get_records('local_oercourses_sync', ['courseid' => $newcourseid], 'filepath');
        $edited = array_map(fn($row) => sync\upstream_watcher::is_modified($row), array_values($rows));
        $this->assertSame([false, true], $edited);
    }

    /**
     * Without a matching source on the target site the mapping is skipped and the module restored.
     */
    public function test_restore_without_source(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $source = $generator->create_source();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $generator->create_sync(['courseid' => $course->id, 'cmid' => $page->cmid, 'sourceid' => $source->id]);

        // Backup first, then remove the source as if restoring on another site.
        global $CFG, $USER;
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        source\registry::delete($source->id);

        $newcourseid = \restore_dbops::create_new_course('Restored', 'restored2', \core_course_category::get_default()->id);
        $rc = new \restore_controller(
            $backupid,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();

        $this->assertSame(1, $DB->count_records('course_modules', ['course' => $newcourseid]));
        $this->assertSame(0, $DB->count_records('local_oercourses_sync', ['courseid' => $newcourseid]));
    }

    /**
     * Damaged or made up data in a backup file are left out, and the course is restored.
     */
    public function test_restore_damaged_mappings(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $source = $generator->create_source();
        $course = $this->getDataGenerator()->create_course();
        $rows = [
            ['filepath' => '../../secret.md'],
            ['filepath' => 'a.md', 'commitsha' => 'main'],
            ['filepath' => 'b.md', 'blobsha' => '<b>x</b>', 'contenthash' => 'x', 'itemtype' => 'other'],
        ];
        foreach ($rows as $row) {
            $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
            $generator->create_sync($row + ['courseid' => $course->id, 'cmid' => $page->cmid, 'sourceid' => $source->id]);
        }
        $newcourseid = $this->backup_and_restore((int)$course->id);
        $this->assertCount(3, get_fast_modinfo($newcourseid)->get_instances_of('page'));
        $restored = $DB->get_record('local_oercourses_sync', ['courseid' => $newcourseid], '*', MUST_EXIST);
        $this->assertSame(['b.md', null, null, 'book'], [$restored->filepath, $restored->blobsha, $restored->contenthash,
            $restored->itemtype]);
    }
}
