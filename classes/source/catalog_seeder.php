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

namespace local_oercourses\source;

/**
 * Seeds the registry from the curated catalogue in manifests/catalog.json.
 *
 * The catalogue only points to upstream repositories; no third-party content ships with the plugin. Seeding is
 * idempotent: entries are matched by idnumber and by repository, so running it again only adds entries that are
 * missing, and never re-adds a source an administrator deleted on purpose unless asked to.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class catalog_seeder {
    /**
     * Reads and validates the bundled catalogue.
     *
     * @param string|null $file Path to a catalogue file; the bundled one when null
     * @return array[] Entries with idnumber, name, repourl, branch, license, subjects and description
     * @throws \moodle_exception When the file is missing or malformed
     */
    public static function load(?string $file = null): array {
        $file = $file ?? \core_component::get_plugin_directory('local', 'oercourses') . '/manifests/catalog.json';
        $json = is_readable($file) ? file_get_contents($file) : false;
        $data = $json !== false ? json_decode($json, true) : null;
        if (!is_array($data) || ($data['schema'] ?? null) !== 1 || !is_array($data['sources'] ?? null)) {
            throw new \moodle_exception('errorcatalogue', 'local_oercourses');
        }
        $entries = [];
        foreach ($data['sources'] as $entry) {
            if (!is_array($entry) || empty($entry['idnumber']) || empty($entry['name']) || empty($entry['repourl'])) {
                throw new \moodle_exception('errorcatalogue', 'local_oercourses');
            }
            $entries[] = $entry + ['branch' => 'main', 'license' => null, 'subjects' => '', 'description' => ''];
        }
        return $entries;
    }

    /**
     * Adds catalogue entries that are not in the registry yet.
     *
     * @param bool $includedeleted Also restore entries whose idnumber was used before but no longer exists
     * @param string|null $file Catalogue file, for tests
     * @return int Number of sources added
     */
    public static function seed(bool $includedeleted = true, ?string $file = null): int {
        global $DB;

        $added = 0;
        $seen = array_filter(explode(',', (string)get_config('local_oercourses', 'seededidnumbers')));

        foreach (self::load($file) as $entry) {
            if ($DB->record_exists(registry::TABLE, ['idnumber' => $entry['idnumber']])) {
                continue;
            }
            if (!$includedeleted && in_array($entry['idnumber'], $seen, true)) {
                continue;
            }
            $parsed = registry::parse_repo_url($entry['repourl']);
            if (
                $parsed === null || $DB->record_exists(
                    registry::TABLE,
                    ['repoowner' => $parsed['owner'], 'reponame' => $parsed['repo'], 'branch' => $entry['branch']]
                )
            ) {
                continue;
            }
            registry::create((object)[
                'idnumber' => $entry['idnumber'],
                'name' => $entry['name'],
                'repourl' => $entry['repourl'],
                'branch' => $entry['branch'],
                'description' => $entry['description'],
                'subjecttags' => $entry['subjects'],
                'isverified' => 1,
                'origin' => registry::ORIGIN_CATALOGUE,
                'enabled' => 1,
                'licensespdx' => $entry['license'],
                'licensesource' => 'manifest',
            ]);
            $seen[] = $entry['idnumber'];
            $added++;
        }

        set_config('seededidnumbers', implode(',', array_unique($seen)), 'local_oercourses');
        return $added;
    }
}
