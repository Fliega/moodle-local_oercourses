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

use local_oercourses\event\license_verified;
use local_oercourses\helper;

/**
 * Checks the licence of a source against its upstream repository and stores the decision.
 *
 * Detection order: the SPDX id GitHub reports, then the licence text itself (GitHub reports NOASSERTION for some
 * Creative Commons texts), then CITATION.cff. A repository with none of them is treated as all rights reserved
 * and flagged for review.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class license_verifier {
    /** @var github_client */
    private github_client $client;

    /**
     * Constructor.
     *
     * @param github_client|null $client Client to use; tests pass a stub
     */
    public function __construct(?github_client $client = null) {
        $this->client = $client ?? new github_client();
    }

    /**
     * Looks up the upstream licence, using the cache unless asked not to.
     *
     * @param \stdClass $source Source record
     * @param bool $usecache False to force a fresh lookup, for example when an admin clicks "Check now"
     * @return array{spdx: ?string, origin: ?string}
     * @throws \moodle_exception On network or API errors
     */
    public function lookup(\stdClass $source, bool $usecache = true): array {
        $cache = \cache::make('local_oercourses', 'licenselookup');
        $key = sha1($source->repoowner . '/' . $source->reponame . '@' . $source->branch);
        if ($usecache && ($cached = $cache->get($key)) !== false) {
            return $cached;
        }

        $result = ['spdx' => null, 'origin' => null];
        $license = $this->client->fetch_license($source->repoowner, $source->reponame, $source->branch);
        if ($license['found']) {
            $spdx = $license['spdx'];
            $detected = $license['text'] !== null ? license_gatekeeper::detect_from_text($license['text']) : null;
            if ($detected === license_gatekeeper::COMMONS_CLAUSE) {
                // GitHub may still name the licence the clause was added to.
                $result = ['spdx' => $detected, 'origin' => 'text'];
            } else if ($spdx !== null && license_gatekeeper::family($spdx) !== license_gatekeeper::FAMILY_UNKNOWN) {
                $result = ['spdx' => $spdx, 'origin' => 'api'];
            } else if ($detected !== null) {
                $result = ['spdx' => $detected, 'origin' => 'text'];
            } else if ($spdx !== null) {
                $result = ['spdx' => $spdx, 'origin' => 'api'];
            }
        }
        if ($result['spdx'] === null || $result['spdx'] === 'NOASSERTION') {
            $citation = $this->client->fetch_citation($source->repoowner, $source->reponame, $source->branch);
            if ($citation !== null && ($spdx = license_gatekeeper::detect_from_citation($citation))) {
                $result = ['spdx' => $spdx, 'origin' => 'citation'];
            }
        }

        $cache->set($key, $result);
        return $result;
    }

    /**
     * Scans a repository before it is added: metadata, licence, decision and permissions. Nothing is stored.
     *
     * @param string $repourl Repository URL as typed by the administrator
     * @return array{repourl: string, owner: string, repo: string, name: ?string, description: ?string,
     *     branch: string, archived: bool, spdx: ?string, origin: ?string, status: string, reason: string,
     *     permissions: array}
     * @throws \moodle_exception When the URL is invalid, the repository does not exist or GitHub cannot be reached
     */
    public function scan(string $repourl): array {
        $parsed = registry::parse_repo_url($repourl);
        if ($parsed === null) {
            throw new \moodle_exception('errorinvalidrepourl', 'local_oercourses');
        }
        $info = $this->client->fetch_repository($parsed['owner'], $parsed['repo']);
        if (!$info['found']) {
            throw new \moodle_exception('errorrepositorynotfound', 'local_oercourses');
        }
        $branch = $info['defaultbranch'] ?? 'main';
        $found = $this->lookup((object)['repoowner' => $parsed['owner'], 'reponame' => $parsed['repo'], 'branch' => $branch]);
        $decision = license_gatekeeper::classify($found['spdx']);

        return [
            'repourl' => $parsed['url'],
            'owner' => $parsed['owner'],
            'repo' => $parsed['repo'],
            'name' => $info['name'],
            'description' => $info['description'],
            'branch' => $branch,
            'archived' => $info['archived'],
            'spdx' => $found['spdx'],
            'origin' => $found['origin'],
            'status' => $decision['status'],
            'reason' => $decision['reason'],
            'permissions' => license_gatekeeper::permissions($found['spdx']),
        ];
    }

    /**
     * Checks one source and stores the result.
     *
     * Network failures leave the stored decision untouched, so a temporary GitHub outage never blocks or
     * approves anything.
     *
     * @param int $sourceid Source id
     * @param bool $usecache False to bypass the lookup cache
     * @return \stdClass Updated source record
     * @throws \moodle_exception On network or API errors
     */
    public function verify(int $sourceid, bool $usecache = true): \stdClass {
        global $DB;

        $source = registry::get($sourceid);
        $found = $this->lookup($source, $usecache);
        $decision = license_gatekeeper::classify($found['spdx']);
        $origin = $found['origin'];

        // An administrator approved this licence after review. Keep that decision while upstream still reports the
        // same licence; any change sends the source back to review.
        $sameaslast = license_gatekeeper::normalise($found['spdx']) === license_gatekeeper::normalise($source->licensespdx);
        if (
            $source->licensesource === registry::ORIGIN_ADMIN && $sameaslast &&
                license_gatekeeper::can_be_approved($found['spdx'])
        ) {
            $decision = ['status' => license_gatekeeper::STATUS_APPROVED, 'reason' => $source->licensereason];
            $origin = registry::ORIGIN_ADMIN;
        }

        $DB->update_record(registry::TABLE, (object)[
            'id' => $source->id,
            'licensespdx' => $found['spdx'] !== null ? \core_text::substr($found['spdx'], 0, 64) : null,
            'licensestatus' => $decision['status'],
            'licensesource' => $origin,
            'licensereason' => $decision['reason'],
            'licensecheckedat' => time(),
            'usermodified' => helper::actor(),
            'timemodified' => time(),
        ]);
        $updated = registry::get($source->id);

        license_verified::fire($updated, [
            'status' => $updated->licensestatus,
            'previousstatus' => $source->licensestatus,
            'spdx' => (string)$updated->licensespdx,
        ]);
        return $updated;
    }
}
