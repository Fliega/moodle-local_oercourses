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
 * Summary panel at the top of the source registry: counts per licence status and plugin state.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class registry_summary implements \renderable, \templatable {
    /** @var array Counts per status. */
    private array $counts;

    /** @var bool Whether the plugin is enabled. */
    private bool $enabled;

    /**
     * Constructor.
     *
     * @param array $counts Counts from {@see \local_oercourses\source\registry::count_by_status()}
     * @param bool $enabled Whether the plugin is enabled
     */
    public function __construct(array $counts, bool $enabled) {
        $this->counts = $counts;
        $this->enabled = $enabled;
    }

    /**
     * Exports the data for the template.
     *
     * @param renderer_base $output Renderer
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $cards = [];
        foreach (
            ['approved' => 'success', 'review' => 'warning', 'blocked' => 'danger', 'pending' => 'secondary'] as $status => $colour
        ) {
            $cards[] = [
                'status' => $status,
                'label' => get_string('status' . $status, 'local_oercourses'),
                'count' => (int)$this->counts[$status],
                'colour' => $colour,
            ];
        }
        return [
            'total' => (int)$this->counts['total'],
            'enabledcount' => (int)$this->counts['enabled'],
            'cards' => $cards,
            'hasreview' => $this->counts['review'] > 0,
            'pluginenabled' => $this->enabled,
            // Managers of the registry do not always have the right to open the settings.
            'settingsurl' => has_capability('moodle/site:config', \context_system::instance())
                ? (new \moodle_url('/admin/settings.php', ['section' => 'local_oercourses_settings']))->out(false) : null,
        ];
    }
}
