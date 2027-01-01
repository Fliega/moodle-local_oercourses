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

namespace local_oercourses\source;

use local_oercourses\event\license_verified;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/filelib.php');

#[CoversClass(license_verifier::class)]
#[CoversClass(github_client::class)]
/**
 * Tests for the licence verifier and the GitHub client, with mocked HTTP responses.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \\local_oercourses\\source\\license_verifier
 * @covers     \\local_oercourses\\source\\github_client
 */
final class license_verifier_test extends \advanced_testcase {
    /**
     * Queues mocked responses in request order (the curl mock pops from the end).
     *
     * @param array ...$responses Decoded JSON bodies
     */
    private function mock(array ...$responses): void {
        foreach (array_reverse($responses) as $response) {
            \curl::mock_response(json_encode($response));
        }
    }

    /**
     * Builds a licence API response.
     *
     * @param string|null $spdx SPDX id reported by GitHub
     * @param string $text Licence text
     * @return array
     */
    private function license_response(?string $spdx, string $text = 'x'): array {
        return [
            'name' => 'LICENSE',
            'encoding' => 'base64',
            'content' => base64_encode($text),
            'license' => $spdx === null ? null : ['key' => strtolower($spdx), 'spdx_id' => $spdx],
        ];
    }

    /**
     * A licence detected by GitHub is stored and an event is fired.
     */
    public function test_verify_api(): void {
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source();
        $this->mock($this->license_response('MIT'));

        $sink = $this->redirectEvents();
        $result = (new license_verifier())->verify($source->id, false);
        $events = $sink->get_events();
        $sink->close();

        $this->assertSame('MIT', $result->licensespdx);
        $this->assertSame('approved', $result->licensestatus);
        $this->assertSame('api', $result->licensesource);
        $this->assertGreaterThan(0, $result->licensecheckedat);
        $this->assertCount(1, $events);
        $this->assertInstanceOf(license_verified::class, $events[0]);
        $this->assertSame('pending', $events[0]->other['previousstatus']);
        $this->assertSame('approved', $events[0]->other['status']);
        $this->assertStringContainsString('MIT', $events[0]->get_description());
    }

    /**
     * NOASSERTION falls back to the licence text.
     */
    public function test_verify_text_fallback(): void {
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source();
        $this->mock($this->license_response(
            'NOASSERTION',
            'Creative Commons Attribution-NonCommercial-NoDerivatives 4.0 International Public License'
        ));

        $result = (new license_verifier())->verify($source->id, false);
        $this->assertSame('CC-BY-NC-ND-4.0', $result->licensespdx);
        $this->assertSame('blocked', $result->licensestatus);
        $this->assertSame('text', $result->licensesource);
    }

    /**
     * Without a licence file CITATION.cff is used, and without both the source goes to review.
     */
    public function test_verify_citation_and_unlicensed(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $source = $generator->create_source();
        $this->mock(['message' => 'Not Found'], ['encoding' => 'base64', 'content' => base64_encode("license: CC-BY-4.0\n"),
            'sha' => 'abc']);
        $result = (new license_verifier())->verify($source->id, false);
        $this->assertSame('CC-BY-4.0', $result->licensespdx);
        $this->assertSame('citation', $result->licensesource);
        $this->assertSame('approved', $result->licensestatus);

        $other = $generator->create_source();
        $this->mock(['message' => 'Not Found'], ['message' => 'Not Found']);
        $result = (new license_verifier())->verify($other->id, false);
        $this->assertNull($result->licensespdx);
        $this->assertSame('review', $result->licensestatus);
        $this->assertSame('unlicensed', $result->licensereason);
    }

    /**
     * An administrator approval survives re-checks while the licence is unchanged.
     */
    public function test_admin_approval_is_kept(): void {
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source(
            ['licensespdx' => 'CC-BY-NC-4.0']
        );
        registry::approve_license($source->id);

        $this->mock($this->license_response('CC-BY-NC-4.0'));
        $result = (new license_verifier())->verify($source->id, false);
        $this->assertSame('approved', $result->licensestatus);
        $this->assertSame(registry::ORIGIN_ADMIN, $result->licensesource);

        $this->mock($this->license_response('CC-BY-NC-SA-4.0'));
        $result = (new license_verifier())->verify($source->id, false);
        $this->assertSame('review', $result->licensestatus, 'A changed licence needs a new review.');
    }

    /**
     * Lookups are cached unless the caller asks for a fresh one.
     */
    public function test_lookup_cache(): void {
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source();
        $verifier = new license_verifier();

        $this->mock($this->license_response('MIT'));
        $this->assertSame(['spdx' => 'MIT', 'origin' => 'api'], $verifier->lookup($source));
        // No response queued: a second network call would fail, so this must come from the cache.
        $this->assertSame(['spdx' => 'MIT', 'origin' => 'api'], $verifier->lookup($source));

        $this->mock($this->license_response('Apache-2.0'));
        $this->assertSame(['spdx' => 'Apache-2.0', 'origin' => 'api'], $verifier->lookup($source, false));
    }

    /**
     * Invalid repository names never reach a URL.
     */
    public function test_client_rejects_invalid_names(): void {
        $this->expectException(\moodle_exception::class);
        (new github_client())->fetch_license('../etc', 'passwd', 'main');
    }

    /**
     * A scan reads the repository and its licence without storing anything.
     */
    public function test_scan(): void {
        global $DB;
        $this->resetAfterTest();
        $before = $DB->count_records(registry::TABLE);
        $this->mock(
            ['name' => 'ml-kurs', 'description' => 'Grundlagen des maschinellen Lernens', 'default_branch' => 'trunk',
                'archived' => true],
            $this->license_response('CC-BY-NC-4.0')
        );

        $scan = (new license_verifier())->scan('https://github.com/lena-mueller/ml-kurs.git');

        $this->assertSame('https://github.com/lena-mueller/ml-kurs', $scan['repourl']);
        $this->assertSame('ml-kurs', $scan['name']);
        $this->assertSame('trunk', $scan['branch']);
        $this->assertTrue($scan['archived']);
        $this->assertSame('CC-BY-NC-4.0', $scan['spdx']);
        $this->assertSame('review', $scan['status']);
        $this->assertSame('noncommercial', $scan['reason']);
        $this->assertFalse($scan['permissions']['commercial']);
        $this->assertTrue($scan['permissions']['derivatives']);
        $this->assertSame($before, $DB->count_records(registry::TABLE));
    }

    /**
     * Scanning an unknown repository or an invalid URL fails with a clear error.
     */
    public function test_scan_errors(): void {
        $this->resetAfterTest();
        $this->mock(['message' => 'Not Found']);
        try {
            (new license_verifier())->scan('https://github.com/james-carter/missing');
            $this->fail('Exception expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorrepositorynotfound', $e->errorcode);
        }

        $this->expectException(\moodle_exception::class);
        (new license_verifier())->scan('https://gitlab.com/james-carter/missing');
    }

    /**
     * A private repository the site's token can read is reported like one that does not exist.
     */
    public function test_scan_private_repository(): void {
        $this->resetAfterTest();
        $this->mock(['name' => 'secret', 'private' => true, 'default_branch' => 'main']);
        try {
            (new license_verifier())->scan('https://github.com/example-org/secret');
            $this->fail('A private repository was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorrepositorynotfound', $e->errorcode);
        }
    }

    /**
     * Downloads stop when they exceed the limit, also when the server does not announce the size.
     */
    public function test_size_guard(): void {
        $guard = github_client::size_guard(100);
        $this->assertSame(0, $guard(null, 0, 100));
        $this->assertSame(1, $guard(null, 0, 101));
        $this->assertSame(1, $guard(null, 101, 0));
    }

    /**
     * An approval from an earlier version does not survive the next check when there is no licence.
     */
    public function test_approval_without_license_ends(): void {
        global $DB;
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source();
        $DB->update_record(registry::TABLE, (object)['id' => $source->id, 'licensespdx' => null, 'licensestatus' => 'approved',
            'licensesource' => registry::ORIGIN_ADMIN, 'licensereason' => 'unlicensed']);
        $this->mock(['message' => 'Not Found'], ['message' => 'Not Found']);
        $result = (new license_verifier())->verify($source->id, false);
        $this->assertSame('review', $result->licensestatus);
        $this->assertNotSame(registry::ORIGIN_ADMIN, $result->licensesource);
    }

    /**
     * The Commons Clause forbids selling, also when GitHub names only the licence it was added to.
     */
    public function test_commons_clause(): void {
        $this->resetAfterTest();
        $text = "\"Commons Clause\" License Condition v1.0\n\nThe Software is provided to you by the Licensor under the " .
            "License, as defined below ...\n\nMIT License\n\nPermission is hereby granted, free of charge, to any person";
        foreach (['MIT', 'NOASSERTION'] as $spdx) {
            $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source();
            $this->mock($this->license_response($spdx, $text));
            $result = (new license_verifier())->verify($source->id, false);
            $this->assertSame(license_gatekeeper::COMMONS_CLAUSE, $result->licensespdx);
            $this->assertSame('review', $result->licensestatus);
            $this->assertSame('unrecognised', $result->licensereason);
        }
    }

    /**
     * The result of a scan offers a decision by an administrator only where one is possible.
     */
    public function test_scan_result_texts(): void {
        global $PAGE;
        $this->resetAfterTest();
        $output = $PAGE->get_renderer('core');
        foreach (['CC-BY-NC-4.0' => 'scanreview', 'NOASSERTION' => 'scannolicense'] as $spdx => $expected) {
            $this->mock(
                ['name' => 'ml-kurs', 'description' => '', 'default_branch' => 'main', 'archived' => false],
                $this->license_response($spdx, 'All rights reserved.')
            );
            $scan = (new license_verifier())->scan('https://github.com/lena-mueller/' . strtolower($spdx));
            $html = $output->render_from_template(
                'local_oercourses/license_scan',
                (new \local_oercourses\output\license_scan($scan))->export_for_template($output)
            );
            foreach (['scanreview', 'scannolicense'] as $key) {
                $found = str_contains($html, s(get_string($key, 'local_oercourses')));
                $this->assertSame($key === $expected, $found, "$spdx $key");
            }
        }
    }
}
