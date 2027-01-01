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

use local_oercourses\generation\cart;
use local_oercourses\generation\catalogue;
use local_oercourses\parser\code_analyzer;
use local_oercourses\source\license_gatekeeper;
use renderer_base;

/**
 * The teacher course builder: module search on the left, the course cart on the right.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_builder implements \renderable, \templatable {
    /** @var int Results per page. */
    public const PERPAGE = 20;

    /**
     * Constructor.
     *
     * @param int $categoryid Selected category
     * @param array $categories Categories the user may build courses in
     * @param array $filters Search filters
     * @param int $page Result page
     * @param array $course Course details typed so far: fullname, shortname
     * @param array $check Result of {@see \local_oercourses\generation\job_manager::check()} after a build attempt
     */
    public function __construct(
        /** @var int Selected category. */
        private int $categoryid,
        /** @var array<int, string> Categories. */
        private array $categories,
        /** @var array Filters. */
        private array $filters,
        /** @var int Page. */
        private int $page,
        /** @var array Course details. */
        private array $course,
        /** @var array Check result. */
        private array $check = []
    ) {
    }

    /**
     * Exports the data for the template.
     *
     * @param renderer_base $output Renderer
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $baseurl = new \moodle_url('/local/oercourses/builder.php', ['categoryid' => $this->categoryid]);
        $search = catalogue::search($this->filters, $this->page, self::PERPAGE);
        $cartdata = cart::get();
        $incart = cart::item_ids($cartdata);
        $items = catalogue::get_usable($incart);

        $results = [];
        foreach ($search['results'] as $row) {
            $results[] = $this->module_context($row) + [
                'incart' => in_array((int)$row->id, $incart, true),
            ];
        }

        $sections = [];
        $lastsection = count($cartdata['sections']) - 1;
        foreach ($cartdata['sections'] as $position => $section) {
            $sectionitems = [];
            foreach ($section['items'] as $id) {
                if (isset($items[$id])) {
                    $sectionitems[] = $this->module_context($items[$id]);
                }
            }
            $sections[] = [
                'position' => $position,
                'number' => $position + 1,
                'title' => $section['title'],
                'items' => $sectionitems,
                'empty' => !$sectionitems,
                'removable' => $lastsection > 0,
            ];
        }

        $spdx = array_values(array_unique(array_map(fn($i) => (string)$i->licensespdx, $items)));
        $license = license_gatekeeper::resolve($spdx);
        $errors = array_map([\local_oercourses\helper::class, 'plain'], $this->check['errors'] ?? []);
        $needsdisclaimer = (bool)get_config('local_oercourses', 'requiredisclaimer')
            && (bool)array_filter($items, fn($i) => $i->origin === \local_oercourses\source\registry::ORIGIN_CUSTOM);

        // The category chosen for the course, which can be another one than that of the page.
        $chosen = (int)($this->course['categoryid'] ?? 0);
        $chosen = isset($this->categories[$chosen]) ? $chosen : $this->categoryid;
        $categories = [];
        foreach ($this->categories as $id => $name) {
            $categories[] = [
                'id' => $id,
                'name' => \local_oercourses\helper::plain($name),
                'selected' => $id === $chosen,
            ];
        }
        $difficulties = [];
        foreach ([code_analyzer::BEGINNER, code_analyzer::INTERMEDIATE, code_analyzer::ADVANCED] as $level) {
            $difficulties[] = ['value' => $level, 'label' => get_string('difficulty' . $level, 'local_oercourses'),
                'selected' => (int)($this->filters['difficulty'] ?? 0) === $level];
        }
        $sources = [];
        foreach (catalogue::sources() as $id => $name) {
            $selected = (int)($this->filters['source'] ?? 0) === (int)$id;
            $sources[] = [
                'value' => $id,
                'label' => \local_oercourses\helper::plain(format_string($name)),
                'selected' => $selected,
            ];
        }
        $frameworks = [];
        foreach (catalogue::frameworks() as $framework) {
            $frameworks[] = ['value' => $framework, 'label' => $framework,
                'selected' => ($this->filters['framework'] ?? '') === $framework];
        }

        $coverage = catalogue::coverage();
        $missing = $coverage['sources'] - $coverage['indexed'];
        $q = trim((string)($this->filters['q'] ?? ''));
        $unindexed = [];
        if ($missing && ($q !== '' || !$search['total'])) {
            foreach (catalogue::unindexed_matches($q) as $source) {
                $unindexed[] = ['name' => \local_oercourses\helper::plain(format_string($source->name))];
            }
        }
        $canindex = has_capability('local/oercourses:managesources', \context_system::instance());
        $lastcron = (int)get_config('tool_task', 'lastcronstart');
        $cronlate = $canindex && $missing && $lastcron < time() - HOURSECS;

        $searchurl = new \moodle_url($baseurl, array_filter([
            'q' => $this->filters['q'] ?? '', 'source' => $this->filters['source'] ?? 0,
            'framework' => $this->filters['framework'] ?? '', 'difficulty' => $this->filters['difficulty'] ?? 0,
            'browser' => $this->filters['browser'] ?? 0,
        ]));
        $pagingbar = $output->paging_bar($search['total'], $this->page, self::PERPAGE, $searchurl);

        return [
            // With the search, so that it is still there after a module was added.
            'actionurl' => (new \moodle_url($searchurl, array_filter(['page' => $this->page])))->out(false),
            'searchurl' => (new \moodle_url('/local/oercourses/builder.php'))->out(false),
            'categoryid' => $this->categoryid,
            'sesskey' => sesskey(),
            'q' => $this->filters['q'] ?? '',
            'browser' => !empty($this->filters['browser']),
            'sources' => $sources,
            'frameworks' => $frameworks,
            'difficulties' => $difficulties,
            'results' => $results,
            'hasresults' => (bool)$results,
            'partial' => $search['partial'] && $results,
            'coverage' => get_string('indexcoverage', 'local_oercourses', (object)$coverage),
            'missing' => $missing > 0 ? get_string('indexmissing', 'local_oercourses', $missing) : null,
            'nothingindexed' => $coverage['modules'] === 0,
            'unindexed' => $unindexed,
            'hasunindexed' => (bool)$unindexed,
            'canindex' => $canindex && $missing > 0,
            'cronlate' => $cronlate ? ($lastcron ? get_string('cronlate', 'local_oercourses', format_time(time() - $lastcron))
                : get_string('cronnever', 'local_oercourses')) : null,
            'total' => $search['total'],
            'pagingbar' => $pagingbar,
            'sections' => $sections,
            'count' => count($items),
            'cartempty' => !$items,
            'categories' => $categories,
            'fullname' => $this->course['fullname'] ?? '',
            'shortname' => $this->course['shortname'] ?? '',
            'license' => $items ? [
                'ok' => $license['ok'],
                'spdx' => $license['spdx'],
                'reason' => get_string('reason' . $license['reason'], 'local_oercourses'),
            ] : null,
            'needsdisclaimer' => $needsdisclaimer,
            'errors' => array_map(
                fn($field, $message) => ['field' => $field, 'message' => $message],
                array_keys($errors),
                $errors
            ),
            'haserrors' => (bool)$errors,
            'error_fullname' => $errors['fullname'] ?? null,
            'error_shortname' => $errors['shortname'] ?? null,
            'error_categoryid' => $errors['categoryid'] ?? null,
            'error_cart' => $errors['cart'] ?? null,
            'error_disclaimer' => $errors['disclaimer'] ?? null,
            'jobsurl' => (new \moodle_url('/local/oercourses/job.php'))->out(false),
        ];
    }

    /**
     * Template data of one module.
     *
     * @param \stdClass $row Index row with source fields
     * @return array
     */
    private function module_context(\stdClass $row): array {
        $frameworks = array_filter(array_map('trim', explode(',', (string)$row->frameworks)));
        return [
            'id' => (int)$row->id,
            'title' => \local_oercourses\helper::plain(format_string($row->moduletitle)),
            'source' => \local_oercourses\helper::plain(format_string($row->sourcename)),
            'repository' => $row->repoowner . '/' . $row->reponame,
            'path' => $row->filepath,
            'notebook' => $row->filetype === 'ipynb',
            'chapters' => (int)$row->chapters,
            'frameworks' => array_map(fn($f) => ['name' => $f], array_values($frameworks)),
            'difficulty' => get_string('difficulty' . max(1, min(3, (int)$row->difficulty)), 'local_oercourses'),
            'gpu' => !empty($row->gpurequired),
            'browserready' => !empty($row->browserready),
            'license' => $row->licensespdx ?: get_string('licensenone', 'local_oercourses'),
            'custom' => ($row->origin ?? '') === \local_oercourses\source\registry::ORIGIN_CUSTOM,
        ];
    }
}
