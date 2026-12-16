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
 * Test data generator for local_oercourses.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_oercourses_generator extends component_generator_base {
    /** @var int Counter for unique names. */
    private int $count = 0;

    /**
     * Resets the counter between tests.
     */
    public function reset() {
        $this->count = 0;
    }

    /**
     * Creates a registry source through the registry API, so events and validation run as in real use.
     *
     * @param array $record Field overrides; licensespdx sets a declared licence
     * @return stdClass
     */
    public function create_source(array $record = []): stdClass {
        $this->count++;
        $record = (object)array_merge([
            'name' => 'Test source ' . $this->count,
            'repourl' => 'https://github.com/example-org/repo-' . $this->count,
            'branch' => 'main',
            'subjecttags' => 'linear algebra, pytorch',
            'description' => 'Open course material from a university repository',
            'enabled' => 1,
        ], $record);
        return \local_oercourses\source\registry::create($record);
    }

    /**
     * Creates a mapping between a course module and an upstream file.
     *
     * @param array $record courseid, cmid and sourceid are required
     * @return stdClass
     */
    public function create_sync(array $record): stdClass {
        global $DB;

        $record = (object)array_merge([
            'filepath' => 'chapter_' . (++$this->count) . '/index.md',
            'commitsha' => str_repeat('a', 40),
            'custommodified' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ], $record);
        $record->id = $DB->insert_record('local_oercourses_sync', $record);
        return $record;
    }

    /**
     * Adds a module to the index of a source, as the indexer would.
     *
     * @param array $record sourceid, filepath and moduletitle are required
     * @return stdClass
     */
    public function create_module_index(array $record): stdClass {
        global $DB;
        $record = (object)array_merge([
            'frameworks' => null,
            'difficulty' => 1,
            'gpurequired' => 0,
            'commitsha' => str_repeat('a', 40),
            'blobsha' => sha1($record['filepath'] ?? ''),
            'filetype' => str_ends_with($record['filepath'] ?? '', '.ipynb') ? 'ipynb' : 'md',
            'chapters' => 3,
            'codecells' => 0,
            'browserready' => 1,
            'lastsynced' => time(),
        ], $record);
        $record->id = $DB->insert_record('local_oercourses_index', $record);
        $DB->set_field('local_oercourses_sources', 'commitsha', $record->commitsha, ['id' => $record->sourceid]);
        return $record;
    }
}
