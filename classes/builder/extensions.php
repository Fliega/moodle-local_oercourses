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

use core_courseformat\formatactions;
use local_oercourses\ai\enrichment_service;
use local_oercourses\parser\question_extractor;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');

/**
 * The optional builders that run after each module's Book: questions, quiz, glossary, flashcards, assignments
 * and, once all modules are built, the completion chain.
 *
 * Every builder is deterministic: the material comes from the source file only.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class extensions {
    /** @var array<string, int> Settings and their defaults. */
    public const DEFAULTS = [
        'buildquizzes' => 1,
        'buildglossary' => 1,
        'buildh5p' => 1,
        'buildassignments' => 1,
        'completionchain' => 1,
        'quizquestions' => 10,
        'mapcompetencies' => 0,
        'aienrichment' => 0,
    ];

    /** @var int Fewest gradable questions for a quiz. */
    public const MIN_QUESTIONS = 3;

    /** @var array<string, int> Effective settings. */
    private array $settings;

    /** @var array<int, int[]> Section number => course module ids, in the order they were added. */
    private array $gates = [];

    /** @var glossary_builder Shared so that all modules add to one glossary. */
    private glossary_builder $glossary;

    /** @var bool Whether the missing H5P content type was reported already. */
    private bool $h5pwarned = false;

    /**
     * @var array<int, array[]> Section number => built modules, for the steps that run once all are built. The keys are
     *     those that competency_linker::link() and enrichment_service::bridge_summary() take.
     */
    private array $modules = [];

    /** @var enrichment_service|null|false AI enrichment, false until first checked. */
    private $enrichment = false;

    /**
     * Constructor.
     *
     * @param array|null $settings Settings, read from the configuration when null
     * @param enrichment_service|null $enrichment AI enrichment, replaced in tests
     */
    public function __construct(?array $settings = null, ?enrichment_service $enrichment = null) {
        $this->settings = $settings ?? self::settings();
        $this->enrichment = $this->settings['aienrichment'] && $enrichment ? $enrichment : false;
        $this->glossary = new glossary_builder();
    }

    /**
     * Effective settings.
     *
     * @return array<string, int>
     */
    public static function settings(): array {
        $config = (array)get_config('local_oercourses');
        $settings = [];
        foreach (self::DEFAULTS as $name => $default) {
            $settings[$name] = isset($config[$name]) && $config[$name] !== '' ? (int)$config[$name] : $default;
        }
        return $settings;
    }

    /**
     * Whether generated courses track completion.
     *
     * @return bool
     */
    public static function completion_enabled(): bool {
        return (bool)self::settings()['completionchain'];
    }

    /**
     * Adds the builders enabled in the settings to an assembler.
     *
     * @param course_assembler $assembler Assembler
     * @param enrichment_service|null $enrichment AI enrichment, replaced in tests
     */
    public static function register(course_assembler $assembler, ?enrichment_service $enrichment = null): void {
        $extensions = new self(null, $enrichment);
        $assembler->add_extension([$extensions, 'module']);
        $assembler->add_finisher([$extensions, 'finish']);
    }

    /**
     * Builds the extra activities of one module.
     *
     * @param array $build Build context, see {@see course_assembler::build_item()}
     * @return string[] Warnings
     */
    public function module(array $build): array {
        $course = $build['course'];
        $section = (int)$build['section'];
        $document = $build['document'];
        $title = $document->title;
        $footer = (string)$build['footer'];
        $warnings = [];
        // Recorded first, so a failed extra activity does not leave the module out of the steps at the end.
        $this->modules[$section][] = [
            'title' => $title,
            'source' => $build['source'],
            'path' => (string)$build['item']['filepath'],
            'sha' => (string)$build['item']['commitsha'],
            'assignment' => (bool)$build['split'],
            'objectives' => question_extractor::objectives($document->markdown),
        ];
        $this->add_gate($section, (int)$build['cm']->id);

        $terms = question_extractor::terms($document->markdown);
        $notebook = $build['split'] ? $build['split']['starter'] : $build['content'];
        $outputs = $document->kind === 'ipynb' ? question_extractor::predict_output($notebook) : [];
        $exercises = question_extractor::exercises($document->markdown);

        if ($this->settings['buildquizzes'] && ($terms || $outputs || $exercises)) {
            $quiz = $this->questions($course, $section, $title, $terms, $outputs, $exercises, $footer);
            if ($quiz) {
                $this->add_gate($section, $quiz);
            }
        }

        if ($this->settings['buildglossary'] && $terms) {
            $this->glossary->add_terms($course, $terms, $footer);
        }

        if ($this->settings['buildh5p'] && count($terms) >= 3) {
            if (h5p_compiler::library()) {
                h5p_compiler::build(
                    $course,
                    $section,
                    $title,
                    $terms,
                    (string)$build['source']->licensespdx,
                    $build['split'] ? (string)$build['source']->repourl : attribution::blob_url(
                        $build['source'],
                        (string)$build['item']['commitsha'],
                        (string)$build['item']['filepath']
                    )
                );
            } else if (!$this->h5pwarned) {
                $this->h5pwarned = true;
                $warnings[] = get_string('warningnoh5p', 'local_oercourses');
            }
        }

        if ($this->settings['buildassignments'] && $build['split']) {
            $assignment = assignment_builder::build(
                $course,
                $section,
                $title,
                (string)$build['item']['filepath'],
                $build['split'],
                $footer
            );
            $this->add_gate($section, (int)$assignment['assign']);
        }

        // Last, because it depends on an external service.
        $this->enrichment($course)?->questions($course, $title, $document->markdown, $footer);
        return $warnings;
    }

    /**
     * Records an activity of the module being built. The last one closes the module and its section.
     *
     * @param int $section Section number
     * @param int $cmid Course module id
     */
    private function add_gate(int $section, int $cmid): void {
        $this->gates[$section][] = $cmid;
        $this->modules[$section][array_key_last($this->modules[$section])]['cmid'] = $cmid;
    }

    /**
     * Creates the question categories, imports the questions and adds the quiz.
     *
     * Exercises are open questions that need a teacher's marking, so they go to their own category and stay out
     * of the quiz: a quiz with a pass grade must be able to complete without manual grading.
     *
     * @param \stdClass $course Course
     * @param int $section Section number
     * @param string $title Module title
     * @param array $terms Terms
     * @param array $outputs Output questions
     * @param string[] $exercises Exercises
     * @param string $footer Attribution
     * @return int|null Quiz course module id
     */
    private function questions(
        \stdClass $course,
        int $section,
        string $title,
        array $terms,
        array $outputs,
        array $exercises,
        string $footer
    ): ?int {
        $context = question_bank_builder::bank_context($course);
        $quizcm = null;
        $gradable = question_bank_builder::build_xml($terms, $outputs, [], $footer);
        if ($gradable['count']) {
            $category = question_bank_builder::create_category($context, $title);
            $count = question_bank_builder::import($gradable['xml'], $category, $course);
            if ($count >= self::MIN_QUESTIONS) {
                $quiz = quiz_builder::build(
                    $course,
                    $section,
                    get_string('quizname', 'local_oercourses', $title),
                    $footer,
                    $category,
                    min($count, max(1, $this->settings['quizquestions']))
                );
                $quizcm = (int)$quiz->coursemodule;
            }
        }
        if ($exercises) {
            $open = question_bank_builder::build_xml([], [], $exercises, $footer);
            $category = question_bank_builder::create_category(
                $context,
                get_string('qexercisescategory', 'local_oercourses', $title)
            );
            question_bank_builder::import($open['xml'], $category, $course);
        }
        return $quizcm;
    }

    /**
     * Runs once all modules are built: completion chain, competencies and section introductions, as far as turned on.
     *
     * The modules stand on their own, so a step that fails is reported and does not stop the others.
     *
     * @param \stdClass $course Course
     * @return string[] Warnings
     */
    public function finish(\stdClass $course): array {
        $steps = [
            'completionchain' => fn() => $this->chain($course),
            'mapcompetencies' => fn() => $this->competencies($course),
            'aienrichment' => fn() => $this->introductions($course),
        ];
        $warnings = [];
        foreach ($steps as $setting => $step) {
            if (!$this->settings[$setting]) {
                continue;
            }
            try {
                array_push($warnings, ...$step());
            } catch (\moodle_exception $e) {
                $warnings[] = get_string('warningstepfailed', 'local_oercourses', (object)[
                    'step' => get_string($setting, 'local_oercourses'), 'error' => $e->getMessage()]);
            }
        }
        if ($this->enrichment && $this->enrichment->has_failed()) {
            $warnings[] = get_string('warningaifailed', 'local_oercourses');
        }
        return $warnings;
    }

    /**
     * Opens each section once the previous one is complete.
     *
     * @param \stdClass $course Course
     * @return string[] Warnings
     */
    private function chain(\stdClass $course): array {
        completion_chainer::chain($course, $this->gates);
        return [];
    }

    /**
     * Links the modules to competencies.
     *
     * The administrator allows the frameworks with the setting. The links need the right of the requesting user to manage
     * the competencies of the course.
     *
     * @param \stdClass $course Course
     * @return string[] Warnings
     */
    private function competencies(\stdClass $course): array {
        if (!competency_linker::available()) {
            return [get_string('warningnocompetencies', 'local_oercourses')];
        }
        if (!has_capability('moodle/competency:coursecompetencymanage', \context_course::instance($course->id))) {
            return [get_string('warningcompetencypermission', 'local_oercourses')];
        }
        competency_linker::link($course, array_merge(...array_values($this->modules)));
        return [];
    }

    /**
     * Writes an introduction for each section that combines modules from different sources.
     *
     * @param \stdClass $course Course
     * @return string[] Warnings
     */
    private function introductions(\stdClass $course): array {
        $enrichment = $this->enrichment($course);
        if (!$enrichment) {
            return [];
        }
        foreach ($this->modules as $section => $modules) {
            if (count(array_unique(array_map(fn($m) => (int)$m['source']->id, $modules))) < 2) {
                continue;
            }
            $info = get_fast_modinfo($course)->get_section_info($section, MUST_EXIST);
            $summary = $enrichment->bridge_summary((string)$info->name, $modules);
            if ($summary !== null) {
                formatactions::section($course)->update($info, ['summary' => $summary, 'summaryformat' => FORMAT_HTML]);
            }
        }
        return [];
    }

    /**
     * AI enrichment for the course, when turned on and available to the requesting user.
     *
     * @param \stdClass $course Course
     * @return enrichment_service|null
     */
    private function enrichment(\stdClass $course): ?enrichment_service {
        global $USER;
        if ($this->enrichment === false) {
            $this->enrichment = $this->settings['aienrichment'] && enrichment_service::available((int)$USER->id)
                ? new enrichment_service(\context_course::instance($course->id), (int)$USER->id)
                : null;
        }
        return $this->enrichment;
    }

    /**
     * Gates collected so far, for tests.
     *
     * @return array<int, int[]>
     */
    public function get_gates(): array {
        return $this->gates;
    }
}
