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

/**
 * Admin settings and pages for local_oercourses.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig || has_capability('local/oercourses:managesources', context_system::instance())) {
    // In Moodle 4.5, this category exists for administrators only, but managers need the pages below.
    if (!$ADMIN->locate('localplugins')) {
        $ADMIN->add('modules', new admin_category('localplugins', new lang_string('localplugins')));
    }
    $ADMIN->add('localplugins', new admin_category(
        'local_oercourses',
        new lang_string('pluginname', 'local_oercourses')
    ));

    $ADMIN->add('local_oercourses', new admin_externalpage(
        'local_oercourses_sources',
        new lang_string('registry', 'local_oercourses'),
        new moodle_url('/local/oercourses/sources.php'),
        'local/oercourses:managesources'
    ));

    $settings = new admin_settingpage('local_oercourses_settings', new lang_string('settings', 'local_oercourses'));
    if ($ADMIN->fulltree) {
        $settings->add(new admin_setting_heading(
            'local_oercourses/generalheading',
            new lang_string('generalheading', 'local_oercourses'),
            ''
        ));

        $settings->add(new admin_setting_configcheckbox(
            'local_oercourses/enabled',
            new lang_string('enabled', 'local_oercourses'),
            new lang_string('enabled_desc', 'local_oercourses'),
            1
        ));

        $settings->add(new admin_setting_heading(
            'local_oercourses/governanceheading',
            new lang_string('governanceheading', 'local_oercourses'),
            new lang_string('governanceheading_desc', 'local_oercourses')
        ));

        $settings->add(new admin_setting_configcheckbox(
            'local_oercourses/allowcustomrepos',
            new lang_string('allowcustomrepos', 'local_oercourses'),
            new lang_string('allowcustomrepos_desc', 'local_oercourses'),
            0
        ));

        $settings->add(new admin_setting_configcheckbox(
            'local_oercourses/requiredisclaimer',
            new lang_string('requiredisclaimer', 'local_oercourses'),
            new lang_string('requiredisclaimer_desc', 'local_oercourses'),
            1
        ));
        $settings->hide_if('local_oercourses/requiredisclaimer', 'local_oercourses/allowcustomrepos');

        $settings->add(new admin_setting_heading(
            'local_oercourses/licenseheading',
            new lang_string('licenseheading', 'local_oercourses'),
            new lang_string('licenseheading_desc', 'local_oercourses')
        ));

        $settings->add(new admin_setting_configcheckbox(
            'local_oercourses/autoverify',
            new lang_string('autoverify', 'local_oercourses'),
            new lang_string('autoverify_desc', 'local_oercourses'),
            1
        ));
        $settings->hide_if('local_oercourses/autoverify', 'local_oercourses/enabled');

        $settings->add(new admin_setting_configpasswordunmask(
            'local_oercourses/githubtoken',
            new lang_string('githubtoken', 'local_oercourses'),
            new lang_string('githubtoken_desc', 'local_oercourses'),
            ''
        ));
        $settings->hide_if('local_oercourses/githubtoken', 'local_oercourses/enabled');

        $settings->add(new admin_setting_configduration(
            'local_oercourses/requesttimeout',
            new lang_string('requesttimeout', 'local_oercourses'),
            new lang_string('requesttimeout_desc', 'local_oercourses'),
            15,
            1
        ));
        $settings->hide_if('local_oercourses/requesttimeout', 'local_oercourses/enabled');

        $settings->add(new admin_setting_configcheckbox(
            'local_oercourses/promotebuilder',
            new lang_string('promotebuilder', 'local_oercourses'),
            new lang_string('promotebuilder_desc', 'local_oercourses'),
            1
        ));
        $settings->hide_if('local_oercourses/promotebuilder', 'local_oercourses/enabled');

        $settings->add(new admin_setting_heading(
            'local_oercourses/contentheading',
            new lang_string('contentheading', 'local_oercourses'),
            new lang_string('contentheading_desc', 'local_oercourses')
        ));

        $settings->add(new admin_setting_configselect(
            'local_oercourses/preferredframework',
            new lang_string('preferredframework', 'local_oercourses'),
            new lang_string('preferredframework_desc', 'local_oercourses'),
            'pytorch',
            ['pytorch' => 'PyTorch', 'tensorflow' => 'TensorFlow', 'jax' => 'JAX', 'mxnet' => 'MXNet']
        ));

        $settings->add(new admin_setting_configtext(
            'local_oercourses/maxindexfiles',
            new lang_string('maxindexfiles', 'local_oercourses'),
            new lang_string('maxindexfiles_desc', 'local_oercourses'),
            400,
            PARAM_INT
        ));

        $settings->add(new admin_setting_configselect(
            'local_oercourses/maxfilesize',
            new lang_string('maxfilesize', 'local_oercourses'),
            new lang_string('maxfilesize_desc', 'local_oercourses'),
            5,
            [1 => '1 MB', 2 => '2 MB', 5 => '5 MB', 10 => '10 MB', 20 => '20 MB', 50 => '50 MB']
        ));

        $settings->add(new admin_setting_configselect(
            'local_oercourses/maxassetsize',
            new lang_string('maxassetsize', 'local_oercourses'),
            new lang_string('maxassetsize_desc', 'local_oercourses'),
            5,
            [1 => '1 MB', 2 => '2 MB', 5 => '5 MB', 10 => '10 MB', 20 => '20 MB', 50 => '50 MB']
        ));

        $settings->add(new admin_setting_heading(
            'local_oercourses/activitiesheading',
            new lang_string('activitiesheading', 'local_oercourses'),
            new lang_string('activitiesheading_desc', 'local_oercourses')
        ));

        foreach (['buildquizzes', 'buildglossary', 'buildh5p', 'buildassignments', 'completionchain'] as $name) {
            $settings->add(new admin_setting_configcheckbox(
                'local_oercourses/' . $name,
                new lang_string($name, 'local_oercourses'),
                new lang_string($name . '_desc', 'local_oercourses'),
                1
            ));
        }

        $settings->add(new admin_setting_configselect(
            'local_oercourses/quizquestions',
            new lang_string('quizquestions', 'local_oercourses'),
            new lang_string('quizquestions_desc', 'local_oercourses'),
            10,
            array_combine(range(3, 30), range(3, 30))
        ));
        $settings->hide_if('local_oercourses/quizquestions', 'local_oercourses/buildquizzes');

        $settings->add(new admin_setting_configselect(
            'local_oercourses/quizpassgrade',
            new lang_string('quizpassgrade', 'local_oercourses'),
            new lang_string('quizpassgrade_desc', 'local_oercourses'),
            60,
            array_combine(range(0, 100, 5), array_map(fn($n) => $n . ' %', range(0, 100, 5)))
        ));
        $settings->hide_if('local_oercourses/quizpassgrade', 'local_oercourses/buildquizzes');

        $settings->add(new admin_setting_heading(
            'local_oercourses/advancedheading',
            new lang_string('advancedheading', 'local_oercourses'),
            new lang_string('advancedheading_desc', 'local_oercourses')
        ));

        $settings->add(new admin_setting_configcheckbox(
            'local_oercourses/watchupstream',
            new lang_string('watchupstream', 'local_oercourses'),
            new lang_string('watchupstream_desc', 'local_oercourses'),
            1
        ));

        $settings->add(new admin_setting_configcheckbox(
            'local_oercourses/mapcompetencies',
            new lang_string('mapcompetencies', 'local_oercourses'),
            new lang_string('mapcompetencies_desc', 'local_oercourses'),
            0
        ));

        $settings->add(new admin_setting_configcheckbox(
            'local_oercourses/aienrichment',
            new lang_string('aienrichment', 'local_oercourses'),
            new lang_string('aienrichment_desc', 'local_oercourses'),
            0
        ));

        $settings->add(new admin_setting_heading(
            'local_oercourses/runnerheading',
            new lang_string('runnerheading', 'local_oercourses'),
            new lang_string('runnerheading_desc', 'local_oercourses')
        ));

        $settings->add(new admin_setting_configcheckbox(
            'local_oercourses/enablerunner',
            new lang_string('enablerunner', 'local_oercourses'),
            new lang_string('enablerunner_desc', 'local_oercourses'),
            1
        ));

        $settings->add(new admin_setting_configtext(
            'local_oercourses/pyodideurl',
            new lang_string('pyodideurl', 'local_oercourses'),
            new lang_string('pyodideurl_desc', 'local_oercourses'),
            'https://cdn.jsdelivr.net/pyodide/v314.0.8/full/',
            PARAM_URL,
            60
        ));
        $settings->hide_if('local_oercourses/pyodideurl', 'local_oercourses/enablerunner');
    }
    $ADMIN->add('local_oercourses', $settings);
}

if ($hassiteconfig || has_capability('local/oercourses:generatecourses', context_system::instance())) {
    // In Moodle 4.5, this category exists for administrators only, but managers need the pages below.
    if (!$ADMIN->locate('localplugins')) {
        $ADMIN->add('modules', new admin_category('localplugins', new lang_string('localplugins')));
    }
    if (!$ADMIN->locate('local_oercourses')) {
        $ADMIN->add('localplugins', new admin_category('local_oercourses', new lang_string('pluginname', 'local_oercourses')));
    }
    $ADMIN->add('local_oercourses', new admin_externalpage(
        'local_oercourses_builder',
        new lang_string('coursebuilder', 'local_oercourses'),
        new moodle_url('/local/oercourses/builder.php'),
        'local/oercourses:generatecourses'
    ));
}
