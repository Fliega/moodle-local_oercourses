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

use local_oercourses\event\license_approved;
use local_oercourses\event\source_created;
use local_oercourses\event\source_deleted;
use local_oercourses\event\source_disabled;
use local_oercourses\event\source_enabled;
use local_oercourses\event\source_updated;
use local_oercourses\helper;
use local_oercourses\task\verify_source_license;

/**
 * Source registry: create, read, update, delete and toggle upstream repositories.
 *
 * All writes go through this class so validation, audit fields, events and licence re-checks stay consistent
 * between the admin UI, the catalogue seeder, tasks and tests.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class registry {
    /** @var string Table name. */
    public const TABLE = 'local_oercourses_sources';

    /** @var string Licence origin recorded when an administrator approved a licence after review. */
    public const ORIGIN_ADMIN = 'admin';

    /** @var string Source from the bundled catalogue. */
    public const ORIGIN_CATALOGUE = 'catalogue';

    /** @var string Source imported by a teacher; only that teacher sees it in the course builder. */
    public const ORIGIN_CUSTOM = 'custom';

    /** @var string[] Integer columns, cast when records are loaded because $DB returns strings. */
    private const INT_FIELDS = ['id', 'licensecheckedat', 'lastindexed', 'isverified', 'enabled', 'addedby', 'usermodified',
        'timecreated', 'timemodified'];

    /**
     * Parses a repository URL into owner and repository name.
     *
     * Accepts https://github.com/owner/repo with an optional .git suffix, trailing slash or /tree/branch part.
     *
     * @param string $url Repository URL
     * @return array{owner: string, repo: string, url: string}|null Lower case names and canonical URL, or null
     */
    public static function parse_repo_url(string $url): ?array {
        $url = trim($url);
        if (
            !preg_match(
                '~^https://(?:www\.)?github\.com/([^/\s]+)/([^/\s?#]+?)(?:\.git)?(?:/tree/[^\s?#]+)?/?$~i',
                $url,
                $matches
            )
        ) {
            return null;
        }
        [, $owner, $repo] = $matches;
        if (!preg_match(github_client::NAME_PATTERN, $owner) || !preg_match(github_client::NAME_PATTERN, $repo)) {
            return null;
        }
        return [
            'owner' => \core_text::strtolower($owner),
            'repo' => \core_text::strtolower($repo),
            'url' => 'https://github.com/' . $owner . '/' . $repo,
        ];
    }

    /**
     * Validates source data as submitted by the form or the seeder.
     *
     * @param \stdClass $data Data with name, repourl and branch
     * @param int $id Id of the source being edited, 0 for a new one
     * @return array Field name => error message; empty when valid
     */
    public static function validate(\stdClass $data, int $id = 0): array {
        global $DB;

        $errors = [];
        $name = helper::name((string)($data->name ?? ''));
        if ($name === '') {
            $errors['name'] = get_string('required');
        } else if (\core_text::strlen($name) > 255) {
            $errors['name'] = get_string('maximumchars', '', 255);
        }
        $parsed = self::parse_repo_url((string)($data->repourl ?? ''));
        if ($parsed === null) {
            $errors['repourl'] = get_string('errorinvalidrepourl', 'local_oercourses');
        }
        $branch = trim((string)($data->branch ?? ''));
        if ($branch === '' || !preg_match('#^[A-Za-z0-9._/-]{1,100}$#', $branch) || str_contains($branch, '..')) {
            $errors['branch'] = get_string('errorinvalidbranch', 'local_oercourses');
        }
        if ($parsed !== null && !isset($errors['branch'])) {
            $select = 'repoowner = :owner AND reponame = :repo AND branch = :branch AND id <> :id';
            $params = ['owner' => $parsed['owner'], 'repo' => $parsed['repo'], 'branch' => $branch, 'id' => $id];
            if ($DB->record_exists_select(self::TABLE, $select, $params)) {
                $errors['repourl'] = get_string('errorduplicaterepo', 'local_oercourses');
            }
        }
        return $errors;
    }

    /**
     * Loads one source.
     *
     * @param int $id Source id
     * @param int $strictness MUST_EXIST or IGNORE_MISSING
     * @return \stdClass|null Record with integer fields cast
     */
    public static function get(int $id, int $strictness = MUST_EXIST): ?\stdClass {
        global $DB;

        $record = $DB->get_record(self::TABLE, ['id' => $id], '*', $strictness);
        return $record ? self::cast($record) : null;
    }

    /**
     * Whether content may be taken from a source: it is enabled and its licence is approved.
     *
     * @param \stdClass $source Source record
     * @return bool
     */
    public static function is_usable(\stdClass $source): bool {
        return !empty($source->enabled) && $source->licensestatus === license_gatekeeper::STATUS_APPROVED;
    }

    /**
     * Stops when no content may be taken from a source.
     *
     * @param \stdClass $source Source record
     * @throws \moodle_exception When the source is disabled or its licence is not approved
     */
    public static function require_usable(\stdClass $source): void {
        if (!self::is_usable($source)) {
            throw new \moodle_exception('errorsourceunavailable', 'local_oercourses', '', s($source->name));
        }
    }

    /**
     * Counts sources per licence status, for the registry summary.
     *
     * @return array{total: int, enabled: int, approved: int, review: int, blocked: int, pending: int}
     */
    public static function count_by_status(): array {
        global $DB;

        $counts = ['total' => 0, 'enabled' => 0, 'approved' => 0, 'review' => 0, 'blocked' => 0, 'pending' => 0];
        $sql = 'SELECT licensestatus, enabled, COUNT(1) AS cnt
                  FROM {' . self::TABLE . '}
              GROUP BY licensestatus, enabled';
        foreach ($DB->get_recordset_sql($sql) as $row) {
            $count = (int)$row->cnt;
            $counts['total'] += $count;
            if ((int)$row->enabled === 1) {
                $counts['enabled'] += $count;
            }
            if (array_key_exists($row->licensestatus, $counts)) {
                $counts[$row->licensestatus] += $count;
            }
        }
        return $counts;
    }

    /**
     * Adds a source.
     *
     * @param \stdClass $data name, repourl, branch and optionally description, subjecttags, enabled, idnumber,
     *     isverified, origin, licensespdx and licensesource (the last two are set by the catalogue seeder)
     * @return \stdClass The created record
     * @throws \invalid_parameter_exception When the data is not valid
     */
    public static function create(\stdClass $data): \stdClass {
        global $DB;

        $errors = self::validate($data);
        if ($errors) {
            throw new \invalid_parameter_exception(implode(' ', $errors));
        }
        $parsed = self::parse_repo_url($data->repourl);
        $now = time();
        $actor = helper::actor();

        $record = (object)[
            'name' => helper::name($data->name),
            'idnumber' => isset($data->idnumber) && $data->idnumber !== '' ? $data->idnumber : null,
            'repourl' => $parsed['url'],
            'repoowner' => $parsed['owner'],
            'reponame' => $parsed['repo'],
            'branch' => trim($data->branch),
            'description' => self::clean_optional($data->description ?? null),
            'subjecttags' => self::normalise_tags($data->subjecttags ?? ''),
            'licensespdx' => null,
            'licensestatus' => license_gatekeeper::STATUS_PENDING,
            'licensesource' => null,
            'licensereason' => null,
            'licensecheckedat' => 0,
            'commitsha' => null,
            'lastindexed' => 0,
            'isverified' => empty($data->isverified) ? 0 : 1,
            'origin' => in_array($data->origin ?? '', [self::ORIGIN_CATALOGUE, self::ORIGIN_CUSTOM], true)
                ? $data->origin : self::ORIGIN_ADMIN,
            'enabled' => isset($data->enabled) ? (empty($data->enabled) ? 0 : 1) : 1,
            'addedby' => $actor,
            'usermodified' => $actor,
            'timecreated' => $now,
            'timemodified' => $now,
        ];

        // The catalogue declares the licence it was curated under. It counts until the upstream check confirms
        // or overrides it, so a fresh site is usable before cron has run.
        if (!empty($data->licensespdx)) {
            $decision = license_gatekeeper::classify($data->licensespdx);
            $record->licensespdx = $data->licensespdx;
            $record->licensestatus = $decision['status'];
            $record->licensereason = $decision['reason'];
            $record->licensesource = $data->licensesource ?? 'manifest';
        }

        $record->id = (int)$DB->insert_record(self::TABLE, $record);
        $record = self::cast($record);

        source_created::fire($record);
        self::queue_verification($record->id);
        return $record;
    }

    /**
     * Updates a source.
     *
     * Changing the repository or branch resets the licence to pending and queues a new check, because the
     * licence belongs to the repository and branch.
     *
     * @param \stdClass $data id plus the fields to change
     * @return \stdClass The updated record
     * @throws \invalid_parameter_exception When the data is not valid
     */
    public static function update(\stdClass $data): \stdClass {
        global $DB;

        $current = self::get((int)$data->id);
        $merged = (object)array_merge((array)$current, (array)$data);
        $errors = self::validate($merged, $current->id);
        if ($errors) {
            throw new \invalid_parameter_exception(implode(' ', $errors));
        }
        $parsed = self::parse_repo_url($merged->repourl);

        $record = (object)[
            'id' => $current->id,
            'name' => helper::name($merged->name),
            'repourl' => $parsed['url'],
            'repoowner' => $parsed['owner'],
            'reponame' => $parsed['repo'],
            'branch' => trim($merged->branch),
            'description' => self::clean_optional($merged->description ?? null),
            'subjecttags' => self::normalise_tags($merged->subjecttags ?? ''),
            'enabled' => empty($merged->enabled) ? 0 : 1,
            'usermodified' => helper::actor(),
            'timemodified' => time(),
        ];

        $repochanged = $record->repoowner !== $current->repoowner || $record->reponame !== $current->reponame ||
            $record->branch !== $current->branch;
        if ($repochanged) {
            $record->licensespdx = null;
            $record->licensestatus = license_gatekeeper::STATUS_PENDING;
            $record->licensesource = null;
            $record->licensereason = null;
            $record->licensecheckedat = 0;
        }

        $DB->update_record(self::TABLE, $record);
        $updated = self::get($current->id);

        source_updated::fire($updated, ['repochanged' => $repochanged]);
        if ($current->enabled !== $updated->enabled) {
            $updated->enabled ? source_enabled::fire($updated) : source_disabled::fire($updated);
        }
        if ($repochanged) {
            self::queue_verification($updated->id);
        }
        return $updated;
    }

    /**
     * Enables or disables a source.
     *
     * @param int $id Source id
     * @param bool $enabled New state
     * @return bool True when the state changed
     */
    public static function set_enabled(int $id, bool $enabled): bool {
        global $DB;

        $current = self::get($id);
        if ((bool)$current->enabled === $enabled) {
            return false;
        }
        $DB->update_record(self::TABLE, (object)[
            'id' => $id,
            'enabled' => $enabled ? 1 : 0,
            'usermodified' => helper::actor(),
            'timemodified' => time(),
        ]);
        $updated = self::get($id);
        $enabled ? source_enabled::fire($updated) : source_disabled::fire($updated);
        return true;
    }

    /**
     * Approves a licence that was flagged for review, for example NonCommercial content on a non-commercial site.
     *
     * NoDerivatives licences are blocked and cannot be approved: building a course is an adaptation.
     *
     * @param int $id Source id
     * @return \stdClass Updated record
     * @throws \moodle_exception When the source is not waiting for review, or has no recognised licence
     */
    public static function approve_license(int $id): \stdClass {
        global $DB;

        $current = self::get($id);
        if ($current->licensestatus !== license_gatekeeper::STATUS_REVIEW) {
            throw new \moodle_exception('errornotinreview', 'local_oercourses');
        }
        if (!license_gatekeeper::can_be_approved($current->licensespdx)) {
            throw new \moodle_exception('errornolicense', 'local_oercourses');
        }
        $DB->update_record(self::TABLE, (object)[
            'id' => $id,
            'licensestatus' => license_gatekeeper::STATUS_APPROVED,
            'licensesource' => self::ORIGIN_ADMIN,
            'usermodified' => helper::actor(),
            'timemodified' => time(),
        ]);
        $updated = self::get($id);
        license_approved::fire($updated, ['spdx' => (string)$updated->licensespdx]);
        return $updated;
    }

    /**
     * Deletes a source with its module index and course mappings.
     *
     * Generated courses are not touched; they only lose the link to the upstream repository.
     *
     * @param int $id Source id
     */
    public static function delete(int $id): void {
        global $DB;

        $source = self::get($id);
        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records('local_oercourses_index', ['sourceid' => $id]);
        $DB->delete_records('local_oercourses_sync', ['sourceid' => $id]);
        $DB->delete_records(self::TABLE, ['id' => $id]);
        $transaction->allow_commit();

        source_deleted::fire($source);
    }

    /**
     * Queues an ad hoc licence check when automatic checks are on.
     *
     * @param int $id Source id
     */
    public static function queue_verification(int $id): void {
        if (!helper::is_enabled() || !get_config('local_oercourses', 'autoverify')) {
            return;
        }
        $task = new verify_source_license();
        $task->set_custom_data(['sourceid' => $id]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Casts integer fields of a source record.
     *
     * @param \stdClass $record Record as returned by $DB
     * @return \stdClass
     */
    public static function cast(\stdClass $record): \stdClass {
        foreach (self::INT_FIELDS as $field) {
            if (isset($record->$field)) {
                $record->$field = (int)$record->$field;
            }
        }
        return $record;
    }

    /**
     * Normalises comma separated tags: trimmed, lower case, unique, within the column length.
     *
     * @param string|null $tags Raw input
     * @return string|null
     */
    public static function normalise_tags(?string $tags): ?string {
        $list = array_filter(
            array_map(fn($tag) => \core_text::strtolower(trim($tag)), explode(',', (string)$tags)),
            fn($tag) => $tag !== ''
        );
        $result = implode(', ', array_unique($list));
        return $result === '' ? null : \core_text::substr($result, 0, 255);
    }

    /**
     * Returns null for empty optional text.
     *
     * @param mixed $value Raw value
     * @return string|null
     */
    private static function clean_optional($value): ?string {
        $value = trim((string)$value);
        return $value === '' ? null : $value;
    }
}
