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
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/question/format.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');

/**
 * Writes extracted questions as Moodle XML and imports them with the core XML import format into a question
 * category of the course (Moodle 4.5) or of the course's question bank (Moodle 5.0 and later).
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class question_bank_builder {
    /**
     * Context that holds the course's questions, created when needed.
     *
     * @param \stdClass $course Course
     * @return \context
     */
    public static function bank_context(\stdClass $course): \context {
        $helper = \core_question\local\bank\question_bank_helper::class;
        if (class_exists($helper) && method_exists($helper, 'get_default_open_instance_system_type')) {
            // Moodle 5.0 and later keep questions in question bank activities.
            $cm = $helper::get_default_open_instance_system_type($course, true);
            return \context_module::instance($cm->id);
        }
        return \context_course::instance($course->id);
    }

    /**
     * Creates a question category for one module below the bank's default category.
     *
     * @param \context $context Bank context
     * @param string $name Category name
     * @return \stdClass Category record
     */
    public static function create_category(\context $context, string $name): \stdClass {
        global $DB;
        if (function_exists('question_make_default_categories') && $context->contextlevel === CONTEXT_COURSE) {
            $parent = question_make_default_categories([$context]);
        } else {
            $parent = question_get_default_category($context->id, true);
        }
        $category = (object)[
            'name' => \core_text::substr($name, 0, 255),
            'contextid' => $context->id,
            'info' => '',
            'infoformat' => FORMAT_HTML,
            'stamp' => make_unique_id_code(),
            'parent' => (int)$parent->id,
            'sortorder' => 999,
            'idnumber' => null,
        ];
        $category->id = $DB->insert_record('question_categories', $category);
        return $category;
    }

    /**
     * Builds the Moodle XML for extracted material.
     *
     * @param array $terms Glossary terms, see {@see \local_oercourses\parser\question_extractor::terms()}
     * @param array $outputs Output questions, see {@see \local_oercourses\parser\question_extractor::predict_output()}
     * @param string[] $exercises Exercises
     * @param string $footer Attribution HTML added to every question
     * @return array{xml: string, count: int}
     */
    public static function build_xml(array $terms, array $outputs, array $exercises, string $footer): array {
        $questions = [];
        foreach ($outputs as $i => $item) {
            $text = '<p>' . s(get_string('qpredictoutput', 'local_oercourses')) . '</p><pre><code>' . s($item['code']) .
                '</code></pre>';
            $answers = '';
            foreach (array_merge([$item['output']], $item['distractors']) as $n => $answer) {
                $answers .= '<answer fraction="' . ($n === 0 ? '100' : '0') . '" format="html"><text>' .
                    self::cdata('<pre>' . s($answer) . '</pre>') . '</text></answer>';
            }
            $questions[] = '<question type="multichoice"><name><text>' . s(get_string('qoutputname', 'local_oercourses', $i + 1)) .
                '</text></name><questiontext format="html"><text>' . self::cdata($text) . '</text></questiontext>' .
                '<generalfeedback format="html"><text>' . self::cdata($footer) . '</text></generalfeedback>' .
                '<defaultgrade>1</defaultgrade><penalty>0.3333333</penalty><hidden>0</hidden>' .
                '<single>true</single><shuffleanswers>true</shuffleanswers><answernumbering>abc</answernumbering>' .
                $answers . '</question>';
        }

        // Matching questions of four to six terms each.
        foreach (array_chunk($terms, 6) as $i => $group) {
            if (count($group) < 3) {
                continue;
            }
            $subs = '';
            foreach ($group as $term) {
                $subs .= '<subquestion format="html"><text>' . self::cdata(markdown_renderer::to_safe_html($term['definition'])) .
                    '</text><answer><text>' . s(\core_text::substr($term['term'], 0, 60)) . '</text></answer></subquestion>';
            }
            $questions[] = '<question type="match"><name><text>' . s(get_string('qtermsname', 'local_oercourses', $i + 1)) .
                '</text></name><questiontext format="html"><text>' .
                self::cdata('<p>' . s(get_string('qmatchterms', 'local_oercourses')) . '</p>') . '</text></questiontext>' .
                '<generalfeedback format="html"><text>' . self::cdata($footer) . '</text></generalfeedback>' .
                '<defaultgrade>1</defaultgrade><penalty>0.3333333</penalty><hidden>0</hidden>' .
                '<shuffleanswers>true</shuffleanswers>' . $subs . '</question>';
        }

        foreach ($exercises as $i => $exercise) {
            $questions[] = '<question type="essay"><name><text>' . s(get_string('qexercisename', 'local_oercourses', $i + 1)) .
                '</text></name><questiontext format="html"><text>' . self::cdata(markdown_renderer::to_safe_html($exercise)) .
                '</text></questiontext><generalfeedback format="html"><text>' . self::cdata($footer) .
                '</text></generalfeedback><defaultgrade>1</defaultgrade><penalty>0</penalty><hidden>0</hidden>' .
                '<responseformat>editor</responseformat><responserequired>1</responserequired>' .
                '<responsefieldlines>10</responsefieldlines><attachments>0</attachments></question>';
        }

        return [
            'xml' => '<?xml version="1.0" encoding="UTF-8"?>' . "\n<quiz>\n" . implode("\n", $questions) . "\n</quiz>\n",
            'count' => count($questions),
        ];
    }

    /**
     * Imports Moodle XML into a category with the core import format.
     *
     * @param string $xml Moodle XML
     * @param \stdClass $category Category
     * @param \stdClass $course Course
     * @return int Number of questions in the category after the import
     * @throws \moodle_exception When the import fails
     */
    public static function import(string $xml, \stdClass $category, \stdClass $course): int {
        global $DB;
        $file = make_request_directory() . '/questions.xml';
        file_put_contents($file, $xml);

        $format = new \qformat_xml();
        $format->setCategory($category);
        $format->setContexts([\context::instance_by_id($category->contextid)]);
        $format->setCourse($course);
        $format->setFilename($file);
        $format->setRealfilename('questions.xml');
        $format->setMatchgrades('nearest');
        $format->setCatfromfile(false);
        $format->setContextfromfile(false);
        $format->setStoponerror(true);
        $format->set_display_progress(false);

        // The import format prints its progress; keep it out of the task log.
        ob_start();
        try {
            $ok = $format->importpreprocess() && $format->importprocess() && $format->importpostprocess();
        } finally {
            ob_end_clean();
        }
        if (!$ok) {
            throw new \moodle_exception('errorquestionimport', 'local_oercourses');
        }
        return $DB->count_records_sql(
            'SELECT COUNT(1) FROM {question_bank_entries} WHERE questioncategoryid = ?',
            [$category->id]
        );
    }

    /**
     * Wraps text in a CDATA section.
     *
     * @param string $text Text
     * @return string
     */
    private static function cdata(string $text): string {
        return '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $text) . ']]>';
    }
}
