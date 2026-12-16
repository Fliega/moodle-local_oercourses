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

use renderer_base;

/**
 * Panels above the registry table: the governance policy and the "Add repository" scan card.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class registry_panels implements \renderable, \templatable {
    /** @var array<string, bool> Current governance policy. */
    private array $policy;

    /**
     * Constructor.
     *
     * @param array $policy Policy from {@see \local_oercourses\helper::policy()}
     */
    public function __construct(array $policy) {
        $this->policy = $policy;
    }

    /**
     * Exports the data for the template.
     *
     * @param renderer_base $output Renderer
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $switches = [];
        foreach ($this->policy as $name => $value) {
            $switches[] = [
                'name' => $name,
                'id' => 'local-oercourses-policy-' . $name,
                'label' => get_string($name, 'local_oercourses'),
                'hint' => get_string($name . '_hint', 'local_oercourses'),
                'checked' => $value,
            ];
        }
        return [
            'switches' => $switches,
            'policyaction' => (new \moodle_url('/local/oercourses/sources.php'))->out(false),
            'scanaction' => (new \moodle_url('/local/oercourses/edit.php'))->out(false),
            'manualaction' => (new \moodle_url('/local/oercourses/edit.php'))->out(false),
            'sesskey' => sesskey(),
        ];
    }
}
