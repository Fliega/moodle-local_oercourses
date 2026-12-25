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

use local_oercourses\generation\job_manager;
use renderer_base;

/**
 * Progress card of a course generation job.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class job_status implements \renderable, \templatable {
    /**
     * Constructor.
     *
     * @param \stdClass $job Job record
     */
    public function __construct(
        /** @var \stdClass Job. */
        private \stdClass $job
    ) {
    }

    /**
     * Exports the data for the template.
     *
     * @param renderer_base $output Renderer
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $job = $this->job;
        $manifest = json_decode($job->sourcemanifest, true);
        $modules = 0;
        foreach ($manifest['sections'] ?? [] as $section) {
            $modules += count($section['items']);
        }
        $colours = [job_manager::STATUS_QUEUED => 'secondary', job_manager::STATUS_RUNNING => 'primary',
            job_manager::STATUS_COMPLETED => 'success', job_manager::STATUS_FAILED => 'danger'];
        $warnings = array_values(array_filter(explode("\n", (string)$job->message)));
        return [
            'fullname' => \local_oercourses\helper::plain(format_string($manifest['fullname'] ?? '')),
            'shortname' => $manifest['shortname'] ?? '',
            'modules' => $modules,
            'sections' => count($manifest['sections'] ?? []),
            'status' => get_string('jobstatus' . $job->status, 'local_oercourses'),
            'colour' => $colours[$job->status] ?? 'secondary',
            'progress' => $job->progress,
            'active' => in_array($job->status, [job_manager::STATUS_QUEUED, job_manager::STATUS_RUNNING], true),
            'completed' => $job->status === job_manager::STATUS_COMPLETED,
            'failed' => $job->status === job_manager::STATUS_FAILED,
            'courseurl' => $job->courseid ? (new \moodle_url('/course/view.php', ['id' => $job->courseid]))->out(false) : null,
            'license' => $job->resolvedlicense,
            'warnings' => array_map(fn($w) => ['text' => \local_oercourses\helper::plain($w)], $warnings),
            'haswarnings' => (bool)$warnings,
            'builderurl' => (new \moodle_url('/local/oercourses/builder.php', ['categoryid' => $job->categoryid]))->out(false),
        ];
    }
}
