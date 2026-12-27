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

use core_competency\competency;
use core_competency\competency_framework;
use core_competency\course_competency;
use core_competency\course_module_competency;
use local_oercourses\parser\markdown_renderer;

/**
 * Maps generated modules to competencies.
 *
 * Each source gets one competency framework, each module file one competency whose description lists the
 * learning objectives found in the file. The competency is added to the course and linked to the activity
 * that closes the module (quiz, assignment or Book), so completing that activity completes the competency.
 * Courses built later from the same files reuse the same competencies.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class competency_linker {
    /** @var string Prefix of the id numbers of frameworks and competencies created by the plugin. */
    public const IDNUMBER_PREFIX = 'oercourses-';

    /**
     * Whether competencies can be mapped on this site.
     *
     * @return bool
     */
    public static function available(): bool {
        return \core_competency\api::is_enabled();
    }

    /**
     * Links the modules of a course to their competencies.
     *
     * @param \stdClass $course Course
     * @param array $modules List of ['source' => record, 'path' => string, 'title' => string, 'objectives' => string[],
     *     'cmid' => int] entries
     * @return int Number of linked competencies
     */
    public static function link(\stdClass $course, array $modules): int {
        $linked = 0;
        foreach ($modules as $module) {
            $competency = self::module_competency($module);
            if (!$competency) {
                continue;
            }

            if (
                !course_competency::record_exists_select(
                    'courseid = ? AND competencyid = ?',
                    [$course->id, $competency->get('id')]
                )
            ) {
                $link = new course_competency(0, (object)['courseid' => $course->id, 'competencyid' => $competency->get('id'),
                    'ruleoutcome' => course_competency::OUTCOME_EVIDENCE]);
                $link->create();
            }
            if (
                !course_module_competency::record_exists_select(
                    'cmid = ? AND competencyid = ?',
                    [$module['cmid'], $competency->get('id')]
                )
            ) {
                $link = new course_module_competency(0, (object)['cmid' => $module['cmid'],
                    'competencyid' => $competency->get('id'), 'ruleoutcome' => course_module_competency::OUTCOME_COMPLETE]);
                $link->create();
            }
            $linked++;
        }
        return $linked;
    }

    /**
     * The competency of a module, unless an administrator has hidden the framework of its source.
     *
     * @param array $module Entry as in {@see self::link()}
     * @return competency|null
     * @throws \moodle_exception When another course keeps the lock
     */
    private static function module_competency(array $module): ?competency {
        // Two courses built at the same time from the same source share the framework.
        $factory = \core\lock\lock_config::get_lock_factory('local_oercourses');
        $lock = $factory->get_lock('competencies-' . $module['source']->id, 30);
        if (!$lock) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', get_string('locktimeout'));
        }
        try {
            $framework = self::framework($module['source']);
            return $framework->get('visible') ? self::competency(
                $framework,
                $module['source'],
                $module['path'],
                $module['title'],
                $module['objectives']
            ) : null;
        } finally {
            $lock->release();
        }
    }

    /**
     * Name for a framework or competency. Titles come from the repository, and these fields take plain text only.
     *
     * @param string $name Title
     * @param string $fallback Used when nothing is left of the title
     * @return string
     */
    private static function shortname(string $name, string $fallback): string {
        // The cleaning cuts a text off at a "<" that has no space behind it.
        $name = preg_replace('/<(?=\S)/', '< ', markdown_renderer::strip_html($name));
        $name = trim(clean_param($name, PARAM_TEXT));
        return clean_param(\core_text::substr($name === '' ? $fallback : $name, 0, 100), PARAM_TEXT);
    }

    /**
     * The framework of a source, created on first use.
     *
     * @param \stdClass $source Source
     * @return competency_framework
     */
    private static function framework(\stdClass $source): competency_framework {
        $idnumber = self::IDNUMBER_PREFIX . 'source-' . $source->id;
        $framework = competency_framework::get_record(['idnumber' => $idnumber]);
        if ($framework) {
            return $framework;
        }
        $scale = self::scale();
        $framework = new competency_framework(0, (object)[
            'shortname' => self::shortname($source->name, $idnumber),
            'idnumber' => $idnumber,
            'description' => get_string('competencyframeworkdesc', 'local_oercourses', (object)[
                'name' => s($source->name), 'url' => s($source->repourl)]),
            'descriptionformat' => FORMAT_HTML,
            'visible' => 1,
            'scaleid' => $scale['id'],
            'scaleconfiguration' => json_encode([['scaleid' => $scale['id']],
                ['id' => $scale['proficient'], 'scaledefault' => 1, 'proficient' => 1]]),
            'contextid' => \context_system::instance()->id,
            'taxonomies' => '',
        ]);
        $framework->create();
        return $framework;
    }

    /**
     * The competency of one file, created on first use.
     *
     * @param competency_framework $framework Framework
     * @param \stdClass $source Source
     * @param string $path File path
     * @param string $title Module title
     * @param string[] $objectives Learning objectives
     * @return competency
     */
    private static function competency(
        competency_framework $framework,
        \stdClass $source,
        string $path,
        string $title,
        array $objectives
    ): competency {
        $idnumber = self::IDNUMBER_PREFIX . $source->id . '-' . substr(sha1($path), 0, 16);
        $competency = competency::get_record(['competencyframeworkid' => $framework->get('id'), 'idnumber' => $idnumber]);
        if ($competency) {
            return $competency;
        }
        $description = $objectives
            ? \html_writer::alist(array_map(fn($o) => s($o), $objectives))
            : \html_writer::tag('p', get_string('competencynoobjectives', 'local_oercourses', s($path)));
        $competency = new competency(0, (object)[
            'shortname' => self::shortname($title, $idnumber),
            'idnumber' => $idnumber,
            'description' => $description,
            'descriptionformat' => FORMAT_HTML,
            'competencyframeworkid' => $framework->get('id'),
            'parentid' => 0,
        ]);
        $competency->create();
        return $competency;
    }

    /**
     * A two-item site scale for the frameworks: the core default competence scale, or one made like it.
     *
     * @return array{id: int, proficient: int}
     */
    private static function scale(): array {
        global $DB;
        $name = get_string('defaultcompetencescale');
        $scales = $DB->get_records('scale', ['courseid' => 0], 'id', 'id, name, scale');
        foreach ($scales as $scale) {
            if ($scale->name === $name && count(explode(',', $scale->scale)) === 2) {
                return ['id' => (int)$scale->id, 'proficient' => 2];
            }
        }
        $id = $DB->insert_record('scale', (object)[
            'courseid' => 0,
            'userid' => 0,
            'name' => $name,
            'scale' => get_string('defaultcompetencescalenotproficient') . ',' . get_string('defaultcompetencescaleproficient'),
            'description' => get_string('defaultcompetencescaledesc'),
            'descriptionformat' => FORMAT_HTML,
            'timemodified' => time(),
        ]);
        return ['id' => (int)$id, 'proficient' => 2];
    }
}
