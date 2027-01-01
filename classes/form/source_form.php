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

namespace local_oercourses\form;

use local_oercourses\source\registry;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Form to add or edit a registry source.
 *
 * Custom data: 'isnew' (bool) adds the confirmation that the repository is openly licensed.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class source_form extends \moodleform {
    /**
     * Defines the fields.
     */
    protected function definition(): void {
        $mform = $this->_form;

        $mform->addElement('hidden', 'id', 0);
        $mform->setType('id', PARAM_INT);

        $mform->addElement('text', 'name', get_string('sourcename', 'local_oercourses'), ['size' => 60, 'maxlength' => 255]);
        // The registry cleans the name. PARAM_TEXT would cut it off at the sign of "p<0.05".
        $mform->setType('name', PARAM_RAW_TRIMMED);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        $mform->addElement(
            'text',
            'repourl',
            get_string('repository', 'local_oercourses'),
            ['size' => 60, 'maxlength' => 255, 'placeholder' => 'https://github.com/owner/repository']
        );
        $mform->setType('repourl', PARAM_URL);
        $mform->addRule('repourl', null, 'required', null, 'client');
        $mform->addHelpButton('repourl', 'repository', 'local_oercourses');

        $mform->addElement('text', 'branch', get_string('branch', 'local_oercourses'), ['size' => 30, 'maxlength' => 100]);
        $mform->setType('branch', PARAM_RAW_TRIMMED);
        $mform->setDefault('branch', 'main');
        $mform->addRule('branch', null, 'required', null, 'client');
        $mform->addHelpButton('branch', 'branch', 'local_oercourses');

        $mform->addElement(
            'text',
            'subjecttags',
            get_string('subjecttags', 'local_oercourses'),
            ['size' => 60, 'maxlength' => 255]
        );
        $mform->setType('subjecttags', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('subjecttags', 'subjecttags', 'local_oercourses');

        $mform->addElement('textarea', 'description', get_string('description'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('description', PARAM_RAW_TRIMMED);

        $mform->addElement('advcheckbox', 'enabled', get_string('enabled', 'local_oercourses'));
        $mform->setDefault('enabled', 1);
        $mform->addHelpButton('enabled', 'enabled', 'local_oercourses');

        $mform->addElement('static', 'licensenote', '', get_string('licensecheckinfo', 'local_oercourses'));

        if (!empty($this->_customdata['isnew'])) {
            // The administrator takes responsibility for the source, as the mockup's gatekeeper asks.
            $mform->addElement(
                'advcheckbox',
                'confirmopen',
                get_string('confirmopen', 'local_oercourses'),
                get_string('confirmopen_label', 'local_oercourses')
            );
            $mform->addHelpButton('confirmopen', 'confirmopen', 'local_oercourses');
        }

        $this->add_action_buttons();
    }

    /**
     * Server-side validation, shared with the registry API.
     *
     * @param array $data Submitted data
     * @param array $files Submitted files
     * @return array Errors
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        if (!empty($this->_customdata['isnew']) && empty($data['confirmopen'])) {
            $errors['confirmopen'] = get_string('errorconfirmopen', 'local_oercourses');
        }
        return array_merge($errors, registry::validate((object)$data, (int)($data['id'] ?? 0)));
    }
}
