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

namespace local_oercourses\sync;

use local_oercourses\builder\book_builder;
use local_oercourses\builder\course_assembler;
use local_oercourses\event\module_updated;
use local_oercourses\event\update_dismissed;
use local_oercourses\event\upstream_changed;
use local_oercourses\generation\job_manager;
use local_oercourses\source\indexer;
use local_oercourses\tests\fake_github_client;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_github_client.php');

#[CoversClass(upstream_watcher::class)]
#[CoversClass(module_updater::class)]
#[CoversClass(\local_oercourses\output\course_updates::class)]
#[CoversClass(\local_oercourses\task\check_upstream::class)]
/**
 * Tests for the upstream diff watcher and the module updates.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\sync\upstream_watcher
 * @covers     \local_oercourses\sync\module_updater
 * @covers     \local_oercourses\output\course_updates
 * @covers     \local_oercourses\task\check_upstream
 */
final class upstream_test extends \advanced_testcase {
    /** @var fake_github_client Client. */
    private fake_github_client $client;

    /**
     * Builds a course of three Books and returns it with its teacher.
     *
     * @return array{0: \stdClass, 1: \stdClass}
     */
    private function build_course(): array {
        global $DB;
        $this->client = new fake_github_client([
            'kurs/a.md' => "# Kapitel A\n\n## Einleitung\n\nErste Fassung.",
            'kurs/b.md' => "# Kapitel B\n\nText B.",
            'kurs/c.md' => "# Kapitel C\n\nText C.",
        ]);
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source([
            'licensespdx' => 'CC-BY-4.0', 'name' => 'Statistik offen']);
        (new indexer($this->client))->index($source->id);
        $ids = $DB->get_records_menu(indexer::TABLE, ['sourceid' => $source->id], 'filepath', 'filepath, id');

        $teacher = $this->getDataGenerator()->create_user(['firstname' => 'Lena', 'lastname' => 'Müller']);
        $category = $this->getDataGenerator()->create_category();
        role_assign(
            $DB->get_field('role', 'id', ['shortname' => 'coursecreator']),
            $teacher->id,
            \context_coursecat::instance($category->id)
        );
        $this->setUser($teacher);
        $job = job_manager::create(
            ['sections' => [['title' => 'Woche 1', 'items' => array_map('intval', array_values($ids))]]],
            ['fullname' => 'Grundlagen der Statistik', 'shortname' => 'GS1', 'categoryid' => $category->id],
            false
        );
        $job = (new course_assembler($this->client))->run((int)$job->id);
        $this->assertSame(job_manager::STATUS_COMPLETED, $job->status, (string)$job->message);
        return [get_course($job->courseid), $teacher];
    }

    /**
     * Sync record of a file.
     *
     * @param string $path Path
     * @return \stdClass
     */
    private function row(string $path): \stdClass {
        global $DB;
        return $DB->get_record(upstream_watcher::TABLE, ['filepath' => $path], '*', MUST_EXIST);
    }

    /**
     * Teachers are not told that a file is gone when GitHub only cut the list of files.
     */
    public function test_cut_file_list(): void {
        $this->resetAfterTest();
        $this->build_course();
        $this->client->commit = str_repeat('b', 40);
        $this->client->truncated = true;
        unset($this->client->files['kurs/b.md']);
        $this->assertSame(0, (new upstream_watcher($this->client))->check()['removed']);
        $this->assertSame(upstream_watcher::STATUS_CURRENT, $this->row('kurs/b.md')->status);
    }

    /**
     * An update that breaks off while it loads the images leaves the Book as it was, and works later.
     */
    public function test_interrupted_update(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->build_course();
        $this->client->commit = str_repeat('b', 40);
        $this->client->files['kurs/a.md'] = "# Kapitel A\n\n## Einleitung\n\nZweite Fassung.\n\n![Bild](x.png)";
        (new upstream_watcher($this->client))->check();
        $row = $this->row('kurs/a.md');
        $bookid = (int)$DB->get_field('course_modules', 'instance', ['id' => $row->cmid]);
        $before = $DB->get_records('book_chapters', ['bookid' => $bookid]);

        $this->client->errors['kurs/x.png'] = new \Error('Out of memory');
        try {
            (new module_updater($this->client))->update((int)$row->id);
            $this->fail('Expected an error');
        } catch (\Error $e) {
            $this->assertSame('Out of memory', $e->getMessage());
        }
        $this->assertEquals($before, $DB->get_records('book_chapters', ['bookid' => $bookid]));

        $this->client->errors = [];
        (new module_updater($this->client))->update((int)$row->id);
        $contents = $DB->get_fieldset_select('book_chapters', 'content', 'bookid = ?', [$bookid]);
        $this->assertCount(count($before), $contents);
        $this->assertStringContainsString('Zweite Fassung', implode('', $contents));
        $this->assertSame(book_builder::content_hash($bookid), $this->row('kurs/a.md')->contenthash);
    }

    /**
     * Changed, removed and unchanged files; one notification per new commit; updates and dismissals.
     */
    public function test_watch_update_dismiss(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        [$course, $teacher] = $this->build_course();
        $old = $this->client->commit;

        // Nothing changed upstream.
        $this->assertSame(
            ['sources' => 1, 'changed' => 0, 'removed' => 0, 'errors' => []],
            (new upstream_watcher($this->client))->check()
        );

        $this->client->commit = str_repeat('b', 40);
        $this->client->files['kurs/a.md'] = "# Kapitel A\n\n## Einleitung\n\nZweite Fassung.";
        unset($this->client->files['kurs/b.md']);
        $DB->set_field('course', 'fullname', 'Biology & Chemistry', ['id' => $course->id]);

        $messages = $this->redirectMessages();
        $events = $this->redirectEvents();
        $summary = (new upstream_watcher($this->client))->check();
        $this->assertSame(1, $summary['changed']);
        $this->assertSame(1, $summary['removed']);
        $this->assertSame(upstream_watcher::STATUS_OUTDATED, $this->row('kurs/a.md')->status);
        $this->assertSame(upstream_watcher::STATUS_REMOVED, $this->row('kurs/b.md')->status);
        $this->assertSame(upstream_watcher::STATUS_CURRENT, $this->row('kurs/c.md')->status);
        $this->assertSame($old, $this->row('kurs/a.md')->commitsha);

        $sent = $messages->get_messages();
        $this->assertCount(1, $sent);
        $this->assertEquals($teacher->id, $sent[0]->useridto);
        $this->assertSame('upstreamchanged', $sent[0]->eventtype);
        $this->assertStringContainsString('Kapitel A', $sent[0]->fullmessage);
        $this->assertStringContainsString('Biology & Chemistry', $sent[0]->subject);
        $this->assertStringContainsString('Biology & Chemistry', $sent[0]->fullmessage);
        $changed = array_values(array_filter($events->get_events(), fn($e) => $e instanceof upstream_changed));
        $this->assertCount(1, $changed);
        $this->assertSame(0, (int)$changed[0]->userid);
        $this->assertSame(2, $changed[0]->other['modules']);
        $this->assertStringContainsString('2 generated modules', $changed[0]->get_description());

        // The same commit is reported once only.
        $messages->clear();
        (new upstream_watcher($this->client))->check();
        $this->assertCount(0, $messages->get_messages());

        // The page lists the modules with their state.
        $data = (new \local_oercourses\output\course_updates($course))->export_for_template(
            $GLOBALS['PAGE']->get_renderer('core')
        );
        $this->assertSame(2, $data['pending']);
        $this->assertCount(3, $data['modules']);
        $this->assertStringContainsString('/compare/' . $old . '...' . $this->client->commit, $data['modules'][0]['compareurl']);

        // Not edited: updated in place.
        $events->clear();
        $a = $this->row('kurs/a.md');
        $this->assertSame(module_updater::MODE_REPLACED, (new module_updater($this->client))->update((int)$a->id));
        $bookid = (int)$DB->get_field('course_modules', 'instance', ['id' => $a->cmid]);
        $content = implode('', $DB->get_fieldset_select('book_chapters', 'content', 'bookid = ?', [$bookid]));
        $this->assertStringContainsString('Zweite Fassung', $content);
        $this->assertStringContainsString($this->client->commit, $DB->get_field('book', 'intro', ['id' => $bookid]));
        $a = $this->row('kurs/a.md');
        $this->assertSame(upstream_watcher::STATUS_CURRENT, $a->status);
        $this->assertSame($this->client->commit, $a->commitsha);
        $this->assertSame(book_builder::content_hash($bookid), $a->contenthash);
        $updated = array_values(array_filter($events->get_events(), fn($e) => $e instanceof module_updated));
        $this->assertSame('replaced', $updated[0]->other['mode']);
        $this->assertEquals($teacher->id, $updated[0]->userid);

        // Removed upstream: the teacher keeps the Book.
        module_updater::dismiss((int)$this->row('kurs/b.md')->id);
        $this->assertSame(upstream_watcher::STATUS_CURRENT, $this->row('kurs/b.md')->status);
        $this->assertCount(1, array_filter($events->get_events(), fn($e) => $e instanceof update_dismissed));

        // Edited by the teacher: a hidden copy is added and the edited Book stays as it is.
        $DB->set_field('book_chapters', 'content', '<p>Meine eigene Fassung</p>', ['bookid' => $bookid, 'pagenum' => 1]);
        $this->client->commit = str_repeat('c', 40);
        $this->client->files['kurs/a.md'] = "# Kapitel A\n\n## Einleitung\n\nDritte Fassung.";
        (new upstream_watcher($this->client))->check();
        $a = $this->row('kurs/a.md');
        $this->assertSame(upstream_watcher::STATUS_OUTDATED, $a->status);
        $this->assertEquals(1, $a->custommodified);
        $this->assertSame('copied', (new module_updater($this->client))->update((int)$a->id));
        $this->assertSame('<p>Meine eigene Fassung</p>', $DB->get_field('book_chapters', 'content', ['bookid' => $bookid,
            'pagenum' => 1]));
        $rows = $DB->get_records(upstream_watcher::TABLE, ['filepath' => 'kurs/a.md'], 'id');
        $this->assertCount(2, $rows);
        $copy = end($rows);
        $cm = get_fast_modinfo($course)->get_cm($copy->cmid);
        $this->assertEquals(0, $cm->visible);
        $this->assertSame('Kapitel A (updated, ccccccc)', $cm->name);
        $this->assertSame(upstream_watcher::STATUS_CURRENT, reset($rows)->status);

        $this->expectException(\moodle_exception::class);
        (new module_updater($this->client))->update((int)$copy->id);
    }

    /**
     * Updates found before a source was disabled are not offered and cannot be applied.
     */
    public function test_disabled_source(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        [$course] = $this->build_course();
        $this->client->commit = str_repeat('b', 40);
        $this->client->files['kurs/a.md'] = "# Kapitel A\n\n## Einleitung\n\nZweite Fassung.";
        $this->redirectMessages();
        (new upstream_watcher($this->client))->check();
        $row = $this->row('kurs/a.md');
        $this->assertSame(upstream_watcher::STATUS_OUTDATED, $row->status);
        $DB->set_field(\local_oercourses\source\registry::TABLE, 'enabled', 0, ['id' => $row->sourceid]);

        $data = (new \local_oercourses\output\course_updates($course))->export_for_template(
            $GLOBALS['PAGE']->get_renderer('core')
        );
        $this->assertSame([], array_filter(array_column($data['modules'], 'updateurl')));

        try {
            (new module_updater($this->client))->update((int)$row->id);
            $this->fail('An update from a disabled source was applied.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorsourceunavailable', $e->errorcode);
        }
        $this->assertSame($row->commitsha, $this->row('kurs/a.md')->commitsha);
    }

    /**
     * The scheduled task does nothing while the watcher is off, and reports a summary otherwise.
     */
    public function test_task(): void {
        $this->resetAfterTest();
        set_config('watchupstream', 0, 'local_oercourses');
        $this->expectOutputRegex('/Upstream checks are disabled/');
        (new \local_oercourses\task\check_upstream())->execute();
    }
}
