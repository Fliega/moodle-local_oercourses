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

use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/../db/upgradelib.php');

#[CoversFunction('local_oercourses_reconcile_schema')]
#[CoversFunction('local_oercourses_legacy_table_name')]
/**
 * Tests for the installed schema and the schema reconciliation of the first upgrade step.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::local_oercourses_reconcile_schema
 * @covers     ::local_oercourses_legacy_table_name
 */
final class install_test extends \advanced_testcase {
    /**
     * Loads install.xml.
     *
     * @return \xmldb_structure
     */
    private function structure(): \xmldb_structure {
        $file = new \xmldb_file(__DIR__ . '/../db/install.xml');
        $this->assertTrue($file->loadXMLStructure());
        return $file->getStructure();
    }

    /**
     * Every table and column of install.xml exists, and no NOT NULL field has an empty default.
     */
    public function test_installed_schema_matches_install_xml(): void {
        global $DB;
        $dbman = $DB->get_manager();
        foreach ($this->structure()->getTables() as $table) {
            $this->assertLessThanOrEqual(28, strlen($table->getName()));
            $this->assertTrue($dbman->table_exists($table->getName()), $table->getName());
            $columns = $DB->get_columns($table->getName(), false);
            foreach ($table->getFields() as $field) {
                $this->assertArrayHasKey($field->getName(), $columns, $table->getName() . '.' . $field->getName());
                if ($field->getNotNull() && $field->getDefault() !== null) {
                    $this->assertNotSame('', $field->getDefault(), $table->getName() . '.' . $field->getName());
                }
            }
            $this->assertCount(count($table->getFields()), $columns, $table->getName());
        }
    }

    /**
     * A table with another schema is kept under a legacy name and recreated; a matching schema is left alone.
     */
    public function test_reconcile_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();

        $this->assertSame([], local_oercourses_reconcile_schema());

        // Simulate an earlier build: replace the jobs table with one of a different shape.
        $dbman->drop_table(new \xmldb_table('local_oercourses_jobs'));
        $old = new \xmldb_table('local_oercourses_jobs');
        $old->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $old->add_field('legacy', XMLDB_TYPE_CHAR, '20', null, null);
        $old->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $dbman->create_table($old);
        $DB->insert_record('local_oercourses_jobs', (object)['legacy' => 'keep me']);
        $dbman->drop_table(new \xmldb_table('local_oercourses_sync'));

        $this->assertSame(['local_oercourses_jobs'], local_oercourses_reconcile_schema());
        $legacy = local_oercourses_legacy_table_name('local_oercourses_jobs');
        $this->assertSame('oerc_old_jobs', $legacy);
        $this->assertTrue($dbman->table_exists($legacy));
        $this->assertSame('keep me', $DB->get_field($legacy, 'legacy', []));
        $this->assertArrayHasKey('sourcemanifest', $DB->get_columns('local_oercourses_jobs', false));
        $this->assertTrue($dbman->table_exists('local_oercourses_sync'));
        $this->assertSame([$legacy], local_oercourses_legacy_tables());

        $dbman->drop_table(new \xmldb_table($legacy));
    }

    /**
     * The upgrade ends requests without a task and leaves waiting and finished ones alone, also when it runs twice.
     */
    public function test_close_lost_requests(): void {
        global $DB;
        $this->resetAfterTest();
        $ids = [];
        foreach (['queued', 'running', 'queued', 'completed'] as $status) {
            $ids[] = $DB->insert_record('local_oercourses_jobs', (object)['userid' => 2, 'categoryid' => 1, 'courseid' => 0,
                'sourcemanifest' => '{}', 'resolvedlicense' => 'MIT', 'disclaimeraccepted' => 0, 'status' => $status,
                'progress' => 0, 'timecreated' => time(), 'timemodified' => time()]);
        }
        $task = new \local_oercourses\task\generate_course();
        $task->set_custom_data(['jobid' => (int)$ids[2]]);
        \core\task\manager::queue_adhoc_task($task);
        for ($i = 0; $i < 2; $i++) {
            local_oercourses_close_lost_requests();
            $statuses = array_map(fn($id) => $DB->get_field('local_oercourses_jobs', 'status', ['id' => $id]), $ids);
            $this->assertSame(['failed', 'failed', 'queued', 'completed'], $statuses);
        }
    }
}
