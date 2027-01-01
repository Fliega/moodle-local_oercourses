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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(license_gatekeeper::class)]
/**
 * Tests for the licence gatekeeper.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\source\license_gatekeeper
 */
final class license_gatekeeper_test extends \basic_testcase {
    /**
     * Single licences and the expected decision.
     *
     * @return array
     */
    public static function classify_provider(): array {
        return [
            'MIT' => ['MIT', 'approved', 'by', 'permissive'],
            'Apache' => ['Apache-2.0', 'approved', 'by', 'permissive'],
            'CC BY 4.0' => ['CC-BY-4.0', 'approved', 'by', 'permissive'],
            'CC BY-SA 4.0' => ['CC-BY-SA-4.0', 'approved', 'bysa', 'sharealike'],
            'CC BY-SA 3.0 lower case' => ['cc-by-sa-3.0', 'approved', 'bysa', 'sharealike'],
            'CC0' => ['CC0-1.0', 'approved', 'public', 'publicdomain'],
            'MIT-0' => ['MIT-0', 'approved', 'public', 'publicdomain'],
            'GPL 3 or later' => ['GPL-3.0-or-later', 'approved', 'copyleft', 'copyleft'],
            'CC BY-NC' => ['CC-BY-NC-4.0', 'review', 'bync', 'noncommercial'],
            'CC BY-NC-SA' => ['CC-BY-NC-SA-4.0', 'review', 'byncsa', 'noncommercial'],
            'CC BY-ND' => ['CC-BY-ND-4.0', 'blocked', 'nd', 'noderivatives'],
            'CC BY-NC-ND' => ['CC-BY-NC-ND-4.0', 'blocked', 'nd', 'noderivatives'],
            'NOASSERTION' => ['NOASSERTION', 'review', 'unknown', 'unrecognised'],
            'none' => [null, 'review', 'unknown', 'unlicensed'],
            'empty' => ['', 'review', 'unknown', 'unlicensed'],
            'proprietary' => ['LicenseRef-Proprietary', 'review', 'unknown', 'unrecognised'],
        ];
    }

    /**
     * Classification of single licences.
     *
     * @dataProvider classify_provider
     * @param string|null $spdx Identifier
     * @param string $status Expected status
     * @param string $family Expected family
     * @param string $reason Expected reason
     */
    #[DataProvider('classify_provider')]
    public function test_classify(?string $spdx, string $status, string $family, string $reason): void {
        $this->assertSame(
            ['status' => $status, 'family' => $family, 'reason' => $reason],
            license_gatekeeper::classify($spdx)
        );
    }

    /**
     * Combinations of licences and the expected output licence.
     *
     * @return array
     */
    public static function resolve_provider(): array {
        return [
            'nothing' => [[], false, null, 'nosources'],
            'public only' => [['CC0-1.0', 'Unlicense'], true, 'CC0-1.0', 'publicdomain'],
            'attribution' => [['MIT', 'CC-BY-4.0'], true, 'CC-BY-4.0', 'permissive'],
            'sharealike propagates' => [['CC-BY-4.0', 'CC-BY-SA-4.0', 'Apache-2.0'], true, 'CC-BY-SA-4.0', 'sharealike'],
            'noncommercial' => [['CC-BY-NC-4.0', 'MIT'], true, 'CC-BY-NC-4.0', 'noncommercial'],
            'noncommercial sharealike' => [['CC-BY-NC-4.0', 'CC-BY-NC-SA-4.0'], true, 'CC-BY-NC-SA-4.0', 'noncommercial'],
            'nc with sa conflict' => [['CC-BY-NC-4.0', 'CC-BY-SA-4.0'], false, null, 'incompatible'],
            'nc with gpl conflict' => [['CC-BY-NC-SA-4.0', 'GPL-3.0-only'], false, null, 'incompatible'],
            'nd blocks' => [['CC-BY-4.0', 'CC-BY-ND-4.0'], false, null, 'noderivatives'],
            'unknown stops' => [['MIT', 'NOASSERTION'], false, null, 'unrecognised'],
            'single copyleft' => [['GPL-3.0-only', 'MIT'], true, 'GPL-3.0-only', 'copyleft'],
            'two copylefts' => [['GPL-3.0-only', 'MPL-2.0'], false, null, 'mixedcopyleft'],
            'copyleft with sa' => [['GPL-3.0-only', 'CC-BY-SA-4.0'], false, null, 'mixedcopyleft'],
        ];
    }

    /**
     * Resolution of combined licences.
     *
     * @dataProvider resolve_provider
     * @param array $ids Identifiers
     * @param bool $ok Expected ok flag
     * @param string|null $spdx Expected output licence
     * @param string $reason Expected reason
     */
    #[DataProvider('resolve_provider')]
    public function test_resolve(array $ids, bool $ok, ?string $spdx, string $reason): void {
        $result = license_gatekeeper::resolve($ids);
        $this->assertSame($ok, $result['ok']);
        $this->assertSame($spdx, $result['spdx']);
        $this->assertSame($reason, $result['reason']);
    }

    /**
     * Mapping to core licence short names, which must exist in the core licence table.
     */
    public function test_moodle_license(): void {
        $this->assertSame('cc-sa-4.0', license_gatekeeper::moodle_license('CC-BY-SA-4.0'));
        $this->assertSame('cc-4.0', license_gatekeeper::moodle_license('CC-BY-3.0'));
        $this->assertSame('cc-nc-sa-4.0', license_gatekeeper::moodle_license('CC-BY-NC-SA-4.0'));
        $this->assertSame('cc-nc-4.0', license_gatekeeper::moodle_license('CC-BY-NC-4.0'));
        $this->assertSame('cc-nd-4.0', license_gatekeeper::moodle_license('CC-BY-ND-4.0'));
        $this->assertSame('cc-nc-nd-4.0', license_gatekeeper::moodle_license('CC-BY-NC-ND-4.0'));
        $this->assertSame('public', license_gatekeeper::moodle_license('CC0-1.0'));
        $this->assertSame('unknown', license_gatekeeper::moodle_license('MIT'));
        $this->assertSame('unknown', license_gatekeeper::moodle_license(null));
    }

    /**
     * Licence texts and the expected identifier.
     *
     * @return array
     */
    public static function text_provider(): array {
        return [
            'cc by-sa' => [
                "Creative Commons Attribution-ShareAlike 4.0 International Public License\n\nBy exercising",
                'CC-BY-SA-4.0',
            ],
            'cc by' => ['Attribution 4.0 International', 'CC-BY-4.0'],
            'cc by-nc-nd' => ['Creative Commons Attribution-NonCommercial-NoDerivatives 4.0 International', 'CC-BY-NC-ND-4.0'],
            'cc by-nc-sa 3.0' => ['Attribution-NonCommercial-ShareAlike 3.0 Unported', 'CC-BY-NC-SA-3.0'],
            'cc by-nd' => ['Attribution-NoDerivs 3.0 Unported', 'CC-BY-ND-3.0'],
            'cc by-nc' => ['Attribution-NonCommercial 4.0 International', 'CC-BY-NC-4.0'],
            'mit' => ["MIT License\n\nCopyright (c) 2026\n\nPermission is hereby granted, free of charge, to any person", 'MIT'],
            'apache' => ["            Apache License\n            Version 2.0, January 2004", 'Apache-2.0'],
            'gpl3' => ["GNU GENERAL PUBLIC LICENSE\n Version 3, 29 June 2007", 'GPL-3.0-only'],
            'bsd3' => ['Redistribution and use in source and binary forms ... Neither the name of', 'BSD-3-Clause'],
            'unlicense' => ['This is free and unencumbered software released into the public domain.', 'Unlicense'],
            'commons clause above mit' => [
                "\"Commons  Clause\" License Condition v1.0\n\nMIT License\n\nPermission is hereby granted, free of charge, to any",
                license_gatekeeper::COMMONS_CLAUSE,
            ],
            'all rights reserved' => ['Copyright 2026. All rights reserved.', null],
        ];
    }

    /**
     * Detection from licence texts.
     *
     * @dataProvider text_provider
     * @param string $text Licence text
     * @param string|null $expected Expected identifier
     */
    #[DataProvider('text_provider')]
    public function test_detect_from_text(string $text, ?string $expected): void {
        $this->assertSame($expected, license_gatekeeper::detect_from_text($text));
    }

    /**
     * Detection from CITATION.cff.
     */
    public function test_detect_from_citation(): void {
        $this->assertSame('CC-BY-4.0', license_gatekeeper::detect_from_citation("cff-version: 1.2.0\nlicense: CC-BY-4.0\n"));
        $this->assertSame('MIT', license_gatekeeper::detect_from_citation("license: \"MIT\"\ntitle: x\n"));
        $this->assertSame('Apache-2.0', license_gatekeeper::detect_from_citation("license:\n  - Apache-2.0\n  - MIT\n"));
        $this->assertNull(license_gatekeeper::detect_from_citation("title: Something\n"));
    }

    /**
     * Data for {@see test_permissions()}.
     *
     * @return array
     */
    public static function permissions_provider(): array {
        return [
            'MIT' => ['MIT', [true, true, true, false, true]],
            'CC BY-SA' => ['CC-BY-SA-4.0', [true, true, true, true, true]],
            'CC BY-NC' => ['CC-BY-NC-4.0', [true, true, false, false, true]],
            'CC BY-ND' => ['CC-BY-ND-4.0', [true, false, true, false, true]],
            'CC BY-NC-ND' => ['CC-BY-NC-ND-4.0', [true, false, false, false, true]],
            'CC0' => ['CC0-1.0', [true, true, true, false, false]],
            'none' => [null, [false, false, false, false, false]],
        ];
    }

    /**
     * What each licence allows, as shown on the scan card.
     *
     * @dataProvider permissions_provider
     * @param string|null $spdx SPDX id
     * @param array $expected known, derivatives, commercial, sharealike, attribution
     */
    #[DataProvider('permissions_provider')]
    public function test_permissions(?string $spdx, array $expected): void {
        $this->assertSame(
            array_combine(['known', 'derivatives', 'commercial', 'sharealike', 'attribution'], $expected),
            license_gatekeeper::permissions($spdx)
        );
    }

    /**
     * Licence files that are not UTF-8 are recognised, for example because of a name in the copyright line.
     */
    public function test_text_in_another_encoding(): void {
        $text = "MIT License\n\nCopyright (c) 2019 J\xF6rg M\xFCller\n\nPermission is hereby granted, free of charge, to any "
            . "person obtaining a copy of this software and associated documentation files (the \"Software\"), to deal in "
            . 'the Software without restriction';
        $this->assertSame('MIT', license_gatekeeper::detect_from_text($text));
        $this->assertNull(license_gatekeeper::detect_from_text("\xFF\xFE\x00\x80"));
    }

    /**
     * An identifier that does not fit into the registry is no identifier.
     */
    public function test_citation_with_long_identifier(): void {
        $this->assertNull(license_gatekeeper::detect_from_citation('license: ' . str_repeat('A', 65)));
        $this->assertNull(license_gatekeeper::detect_from_citation("license:\n  - " . str_repeat('A', 65)));
        $this->assertSame('MIT', license_gatekeeper::detect_from_citation("license:\n- MIT\n"));
    }
}
