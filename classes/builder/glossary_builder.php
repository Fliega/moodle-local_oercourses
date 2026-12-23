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

namespace local_oercourses\builder;

use local_oercourses\parser\markdown_renderer;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');

/**
 * Collects the terms of all modules into one auto-linking course glossary.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class glossary_builder {
    /** @var array<int, \stdClass> Glossary per course id. */
    private array $glossaries = [];

    /**
     * Adds terms to the course glossary, creating it in the first section when needed.
     *
     * @param \stdClass $course Course
     * @param array $terms Terms, see {@see \local_oercourses\parser\question_extractor::terms()}
     * @param string $footer Attribution added to each definition
     * @return int Number of entries added
     */
    public function add_terms(\stdClass $course, array $terms, string $footer): int {
        global $CFG, $DB, $USER;
        if (!$terms) {
            return 0;
        }
        $glossary = $this->glossaries[$course->id] ?? null;
        if ($glossary === null) {
            $info = create_module((object)[
                'modulename' => 'glossary',
                'cmidnumber' => '',
                'course' => $course->id,
                'section' => 0,
                'visible' => 1,
                'name' => get_string('glossaryname', 'local_oercourses'),
                'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
                'globalglossary' => 0, 'mainglossary' => 1, 'defaultapproval' => 1, 'allowduplicatedentries' => 0,
                'allowcomments' => 0, 'usedynalink' => 1, 'displayformat' => 'dictionary', 'approvaldisplayformat' => 'default',
                'entbypage' => 20, 'showalphabet' => 1, 'showall' => 1, 'showspecial' => 1, 'allowprintview' => 1,
                'rsstype' => 0, 'rssarticles' => 0, 'grade' => 0, 'assessed' => 0,
            ]);
            $glossary = $DB->get_record('glossary', ['id' => $info->instance], '*', MUST_EXIST);
            $glossary->cmid = (int)$info->coursemodule;
            $this->glossaries[$course->id] = $glossary;
        }

        $existing = array_map('core_text::strtolower', $DB->get_fieldset_select(
            'glossary_entries',
            'concept',
            'glossaryid = ?',
            [$glossary->id]
        ));
        $now = time();
        $added = 0;
        foreach ($terms as $term) {
            if (in_array(\core_text::strtolower($term['term']), $existing, true)) {
                continue;
            }
            $DB->insert_record('glossary_entries', (object)[
                'glossaryid' => $glossary->id,
                'userid' => $USER->id,
                'concept' => \core_text::substr($term['term'], 0, 255),
                'definition' => markdown_renderer::to_safe_html($term['definition']) . $footer,
                'definitionformat' => FORMAT_HTML,
                'definitiontrust' => 0,
                'attachment' => '',
                'timecreated' => $now,
                'timemodified' => $now,
                'teacherentry' => 1,
                'sourceglossaryid' => 0,
                'usedynalink' => 1,
                'casesensitive' => 0,
                'fullmatch' => 1,
                'approved' => 1,
            ]);
            $existing[] = \core_text::strtolower($term['term']);
            $added++;
        }
        \mod_glossary\local\concept_cache::reset_glossary($glossary);
        return $added;
    }
}
