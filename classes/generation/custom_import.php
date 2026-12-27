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

namespace local_oercourses\generation;

use local_oercourses\event\custom_repository_imported;
use local_oercourses\helper;
use local_oercourses\source\github_client;
use local_oercourses\source\indexer;
use local_oercourses\source\license_gatekeeper;
use local_oercourses\source\license_verifier;
use local_oercourses\source\registry;

/**
 * Lets teachers add a public repository that is not in the registry, when the site allows it.
 *
 * The licence gate applies as for registry sources: only repositories whose licence allows adaptation are
 * accepted. A custom source is visible in the course builder of the teacher who added it only.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class custom_import {
    /**
     * Whether the user may add custom repositories in a category.
     *
     * @param \context_coursecat $context Category
     * @return bool
     */
    public static function allowed(\context_coursecat $context): bool {
        return helper::is_enabled() && get_config('local_oercourses', 'allowcustomrepos')
            && has_capability('local/oercourses:usecustomrepos', $context)
            && has_capability('local/oercourses:generatecourses', $context);
    }

    /**
     * Whether the legal responsibility notice must be accepted.
     *
     * @return bool
     */
    public static function needs_disclaimer(): bool {
        return (bool)get_config('local_oercourses', 'requiredisclaimer');
    }

    /**
     * Checks that a source that is already registered can be used by the current person.
     *
     * A custom source belongs to the person who added it. One that lost its owner, because the account or the data of that
     * person were deleted, goes to the next one who adds the repository.
     *
     * @param \stdClass $source Source from the registry
     * @return \stdClass The source
     * @throws \moodle_exception When the person would not find its modules
     */
    private static function reuse(\stdClass $source): \stdClass {
        global $DB, $USER;
        $usable = $source->enabled && $source->licensestatus === license_gatekeeper::STATUS_APPROVED;
        $custom = $source->origin === registry::ORIGIN_CUSTOM;
        $owned = $source->addedby && $DB->record_exists('user', ['id' => $source->addedby, 'deleted' => 0]);
        if (!$usable || ($custom && $owned && (int)$source->addedby !== (int)$USER->id)) {
            throw new \moodle_exception('errorcustomregistered', 'local_oercourses');
        }
        if ($custom && !$owned) {
            $source->addedby = (int)$USER->id;
            $DB->set_field(registry::TABLE, 'addedby', $source->addedby, ['id' => $source->id]);
        }
        return $source;
    }

    /**
     * Adds a repository as a custom source and queues its indexing.
     *
     * @param string $url Repository URL
     * @param bool $disclaimer Whether the notice was accepted
     * @param \context_coursecat $context Category the teacher builds in
     * @param github_client|null $client Client, replaced in tests
     * @return \stdClass The source, existing or created
     * @throws \moodle_exception When the notice was not accepted, the licence does not allow adaptation or the repository is taken
     */
    public static function import(
        string $url,
        bool $disclaimer,
        \context_coursecat $context,
        ?github_client $client = null
    ): \stdClass {
        global $DB, $USER;
        if (!self::allowed($context)) {
            throw new \required_capability_exception($context, 'local/oercourses:usecustomrepos', 'nopermissions', '');
        }
        if (self::needs_disclaimer() && !$disclaimer) {
            throw new \moodle_exception('errordisclaimer', 'local_oercourses');
        }
        $scan = (new license_verifier($client))->scan($url);
        if ($scan['status'] !== license_gatekeeper::STATUS_APPROVED) {
            throw new \moodle_exception('errorcustomlicense', 'local_oercourses', '', (object)[
                'license' => $scan['spdx'] ?? get_string('licensenone', 'local_oercourses'),
                'reason' => get_string('reason' . $scan['reason'], 'local_oercourses'),
            ]);
        }

        // A repository already in the registry is used as it is.
        $existing = $DB->get_record_select(
            registry::TABLE,
            'repoowner = ? AND reponame = ? AND branch = ?',
            [$scan['owner'], $scan['repo'], $scan['branch']],
            '*',
            IGNORE_MULTIPLE
        );
        if ($existing) {
            $source = self::reuse(registry::cast($existing));
        } else {
            $source = registry::create((object)[
                'name' => $scan['name'] ?: $scan['owner'] . '/' . $scan['repo'],
                'repourl' => $scan['repourl'],
                'branch' => $scan['branch'],
                'description' => $scan['description'],
                'origin' => registry::ORIGIN_CUSTOM,
                'licensespdx' => $scan['spdx'],
                'licensesource' => $scan['origin'] ?? 'scan',
            ]);
            indexer::queue($source->id);
        }

        custom_repository_imported::create([
            'objectid' => $source->id,
            'context' => $context,
            'userid' => (int)$USER->id,
            'other' => [
                'repository' => $scan['owner'] . '/' . $scan['repo'],
                'spdx' => (string)$scan['spdx'],
                'disclaimer' => $disclaimer,
                'existing' => (bool)$existing,
            ],
        ])->trigger();
        return $source;
    }
}
