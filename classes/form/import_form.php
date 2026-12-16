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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Form for teachers to add a public repository that is not in the registry.
 *
 * Custom data: 'disclaimer' (bool) adds the legal responsibility notice.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import_form extends \moodleform {
    /**
     * Defines the fields.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $mform->addElement('hidden', 'categoryid');
        $mform->setType('categoryid', PARAM_INT);

        $mform->addElement(
            'text',
            'repourl',
            get_string('repository', 'local_oercourses'),
            ['size' => 60, 'maxlength' => 255, 'placeholder' => 'https://github.com/owner/repository']
        );
        $mform->setType('repourl', PARAM_URL);
        $mform->addRule('repourl', null, 'required', null, 'client');
        $mform->addHelpButton('repourl', 'customrepository', 'local_oercourses');

        if (!empty($this->_customdata['disclaimer'])) {
            $mform->addElement(
                'checkbox',
                'disclaimer',
                get_string('legalnotice', 'local_oercourses'),
                get_string('disclaimertext', 'local_oercourses')
            );
            $mform->addRule('disclaimer', get_string('errordisclaimer', 'local_oercourses'), 'required', null, 'client');
        }
        $this->add_action_buttons(true, get_string('customimport', 'local_oercourses'));
    }

    /**
     * Server-side checks.
     *
     * @param array $data Data
     * @param array $files Files
     * @return array Errors
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        if (!\local_oercourses\source\registry::parse_repo_url((string)($data['repourl'] ?? ''))) {
            $errors['repourl'] = get_string('errorinvalidrepourl', 'local_oercourses');
        }
        if (!empty($this->_customdata['disclaimer']) && empty($data['disclaimer'])) {
            $errors['disclaimer'] = get_string('errordisclaimer', 'local_oercourses');
        }
        return $errors;
    }
}
