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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');

/**
 * Builds H5P Dialog Cards packages from glossary terms and adds them as H5P activities.
 *
 * The package holds only content (h5p.json and content/content.json); the Dialog Cards content type must be
 * installed on the site, which the compiler checks first.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class h5p_compiler {
    /** @var string Content type used for flashcards. */
    public const LIBRARY = 'H5P.Dialogcards';

    /**
     * The installed version of the Dialog Cards content type.
     *
     * @return \stdClass|null Library record with majorversion and minorversion, or null when not installed
     */
    public static function library(): ?\stdClass {
        global $DB;
        $records = $DB->get_records(
            'h5p_libraries',
            ['machinename' => self::LIBRARY, 'runnable' => 1],
            'majorversion DESC, minorversion DESC',
            'id, machinename, majorversion, minorversion',
            0,
            1
        );
        return $records ? reset($records) : null;
    }

    /**
     * Builds the package.
     *
     * @param string $title Title
     * @param array $terms Terms with term and definition
     * @param \stdClass $library Installed library
     * @param string $license H5P licence code, for example "CC BY-SA"
     * @param string $source Source URL for the metadata
     * @return string Zip file content
     */
    public static function package(string $title, array $terms, \stdClass $library, string $license, string $source): string {
        $dialogs = [];
        foreach ($terms as $term) {
            $dialogs[] = [
                'text' => '<p style="text-align:center;">' . s($term['term']) . '</p>',
                'answer' => '<p style="text-align:center;">' . s($term['definition']) . '</p>',
                'tips' => new \stdClass(),
            ];
        }
        $content = [
            'title' => '<p>' . s($title) . '</p>',
            'mode' => 'normal',
            'description' => '<p>' . s(get_string('flashcardsdescription', 'local_oercourses')) . '</p>',
            'dialogs' => $dialogs,
            'behaviour' => ['enableRetry' => true, 'disableBackwardsNavigation' => false, 'scaleTextNotCard' => false,
                'randomCards' => true, 'maxProficiency' => 5, 'quickProgression' => false],
            'answer' => get_string('flashcardsturn', 'local_oercourses'),
            'next' => get_string('next'),
            'prev' => get_string('previous'),
            'retry' => get_string('flashcardsretry', 'local_oercourses'),
            'correctAnswer' => get_string('flashcardsgotit', 'local_oercourses'),
            'incorrectAnswer' => get_string('flashcardsnotyet', 'local_oercourses'),
            'round' => get_string('flashcardsround', 'local_oercourses'),
            'cardsLeft' => get_string('flashcardsleft', 'local_oercourses'),
            'nextRound' => get_string('flashcardsnextround', 'local_oercourses'),
            'startOver' => get_string('flashcardsstartover', 'local_oercourses'),
            'showSummary' => get_string('flashcardsshowsummary', 'local_oercourses'),
            'summary' => get_string('flashcardssummary', 'local_oercourses'),
            'summaryCardsRight' => get_string('flashcardsright', 'local_oercourses'),
            'summaryCardsWrong' => get_string('flashcardswrong', 'local_oercourses'),
            'summaryCardsNotShown' => get_string('flashcardsnotshown', 'local_oercourses'),
            'summaryOverallScore' => get_string('flashcardsscore', 'local_oercourses'),
            'summaryCardsCompleted' => get_string('flashcardscompleted', 'local_oercourses'),
            'summaryCompletedRounds' => get_string('flashcardsrounds', 'local_oercourses'),
            'summaryAllDone' => get_string('flashcardsalldone', 'local_oercourses'),
            'progressText' => get_string('flashcardsprogress', 'local_oercourses'),
            'cardFrontLabel' => get_string('flashcardsfront', 'local_oercourses'),
            'cardBackLabel' => get_string('flashcardsback', 'local_oercourses'),
            'tipButtonLabel' => get_string('flashcardstip', 'local_oercourses'),
            'audioNotSupported' => get_string('flashcardsnoaudio', 'local_oercourses'),
            'confirmStartingOver' => ['header' => get_string('flashcardsstartover', 'local_oercourses'),
                'body' => get_string('flashcardsconfirm', 'local_oercourses'),
                'cancelLabel' => get_string('cancel'), 'confirmLabel' => get_string('flashcardsstartover', 'local_oercourses')],
        ];
        $h5p = [
            'title' => \core_text::substr($title, 0, 255),
            'language' => 'und',
            'mainLibrary' => self::LIBRARY,
            'embedTypes' => ['div'],
            'license' => $license,
            'source' => $source,
            'preloadedDependencies' => [[
                'machineName' => self::LIBRARY,
                'majorVersion' => (int)$library->majorversion,
                'minorVersion' => (int)$library->minorversion,
            ]],
        ];
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $file = make_request_directory() . '/package.h5p';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('h5p.json', json_encode($h5p, $flags));
        $zip->addFromString('content/content.json', json_encode($content, $flags));
        $zip->close();
        return file_get_contents($file);
    }

    /**
     * Adds an H5P activity with flashcards for the terms.
     *
     * @param \stdClass $course Course
     * @param int $section Section number
     * @param string $title Title
     * @param array $terms Terms
     * @param string $spdx Licence of the source
     * @param string $source Source URL
     * @return int|null Course module id, or null when the content type is not installed
     */
    public static function build(
        \stdClass $course,
        int $section,
        string $title,
        array $terms,
        string $spdx,
        string $source
    ): ?int {
        global $USER;
        $library = self::library();
        if (!$library || count($terms) < 3) {
            return null;
        }
        $package = self::package($title, $terms, $library, self::license_code($spdx), $source);

        // The package goes through the user's draft area, as with an upload in the activity form.
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftid,
            'filepath' => '/',
            'filename' => 'flashcards.h5p',
        ], $package);

        $info = create_module((object)[
            'modulename' => 'h5pactivity',
            'cmidnumber' => '',
            'course' => $course->id,
            'section' => $section,
            'visible' => 1,
            'name' => \core_text::substr($title, 0, 255),
            'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
            'packagefile' => $draftid,
            'displayoptions' => 0,
            'enabletracking' => 1,
            'grademethod' => 1,
            'reviewmode' => 1,
            'grade' => 100,
        ]);
        return (int)$info->coursemodule;
    }

    /**
     * Maps an SPDX id to the licence codes H5P metadata uses.
     *
     * @param string $spdx SPDX id
     * @return string
     */
    public static function license_code(string $spdx): string {
        $id = strtoupper($spdx);
        if (preg_match('/^CC-(BY(?:-NC)?(?:-SA|-ND)?)-/', $id, $m)) {
            return 'CC ' . $m[1];
        }
        if ($id === 'CC0-1.0') {
            return 'CC0 1.0';
        }
        return in_array($id, ['GPL-3.0', 'GPL-3.0-ONLY', 'GPL-3.0-OR-LATER'], true) ? 'GNU GPL' : 'U';
    }
}
