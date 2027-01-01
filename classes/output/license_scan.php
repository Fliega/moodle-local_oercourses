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

namespace local_oercourses\output;

use local_oercourses\source\license_gatekeeper;
use renderer_base;

/**
 * Result card of a repository scan: detected licence, decision and what the licence allows.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class license_scan implements \renderable, \templatable {
    /** @var array Scan result from {@see \local_oercourses\source\license_verifier::scan()}. */
    private array $scan;

    /**
     * Constructor.
     *
     * @param array $scan Scan result
     */
    public function __construct(array $scan) {
        $this->scan = $scan;
    }

    /**
     * Exports the data for the template.
     *
     * @param renderer_base $output Renderer
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $scan = $this->scan;
        $colours = [
            license_gatekeeper::STATUS_APPROVED => 'success',
            license_gatekeeper::STATUS_REVIEW => 'warning',
            license_gatekeeper::STATUS_BLOCKED => 'danger',
        ];
        $permissions = [];
        foreach (['derivatives', 'commercial', 'sharealike', 'attribution'] as $key) {
            $value = (bool)$scan['permissions'][$key];
            // ShareAlike and attribution are obligations; the others are permissions.
            $obligation = in_array($key, ['sharealike', 'attribution'], true);
            $permissions[] = [
                'label' => get_string('permission' . $key, 'local_oercourses'),
                'value' => get_string(
                    $obligation ? ($value ? 'required' : 'notrequired') : ($value ? 'allowed' : 'notallowed'),
                    'local_oercourses'
                ),
                'good' => $obligation || $value,
            ];
        }
        return [
            'repository' => $scan['owner'] . '/' . $scan['repo'],
            'repourl' => $scan['repourl'],
            'description' => $scan['description'],
            'branch' => $scan['branch'],
            'archived' => $scan['archived'],
            'spdx' => $scan['spdx'],
            'origin' => $scan['origin'] ? get_string('licenseorigin' . $scan['origin'], 'local_oercourses') : null,
            'statuslabel' => get_string('status' . $scan['status'], 'local_oercourses'),
            'colour' => $colours[$scan['status']] ?? 'secondary',
            'reason' => get_string('reason' . $scan['reason'], 'local_oercourses'),
            'known' => (bool)$scan['permissions']['known'],
            'permissions' => $permissions,
            'usable' => $scan['status'] === license_gatekeeper::STATUS_APPROVED,
            'review' => license_gatekeeper::can_be_approved($scan['spdx']),
            'nolicense' => $scan['status'] === license_gatekeeper::STATUS_REVIEW &&
                !license_gatekeeper::can_be_approved($scan['spdx']),
            'blocked' => $scan['status'] === license_gatekeeper::STATUS_BLOCKED,
        ];
    }
}
