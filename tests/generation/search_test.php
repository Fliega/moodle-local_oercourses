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

namespace local_oercourses\generation;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the module search: query parsing, matching across fields, ranking and the fallback to any word.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\generation\search_query
 * @covers     \local_oercourses\generation\catalogue
 */
#[CoversClass(search_query::class)]
#[CoversClass(catalogue::class)]
final class search_test extends \advanced_testcase {
    /**
     * Phrases, stop words, synonyms, translations, spellings and plurals.
     */
    public function test_parse(): void {
        $this->assertSame([], search_query::parse('   '));

        $groups = search_query::parse('Intro to "machine learning" with PyTorch');
        $this->assertCount(3, $groups);
        $this->assertSame('machine learning', $groups[0][0]);
        $this->assertContains('maschinelles lernen', $groups[0]);
        $this->assertContains('beginner', $groups[1]);
        $this->assertContains('grundlagen', $groups[1]);
        $this->assertContains('torch', $groups[2]);

        // Known phrases are recognised without quotes.
        $groups = search_query::parse('neural network basics');
        $this->assertSame('neural network', $groups[0][0]);
        $this->assertContains('neuronale netze', $groups[0]);

        // Two-letter abbreviations are replaced by what they stand for, so "ml" does not match "html".
        $groups = search_query::parse('ML');
        $this->assertNotContains('ml', $groups[0]);
        $this->assertContains('machine learning', $groups[0]);

        // Umlauts written out, and plurals.
        $groups = search_query::parse('Übungen networks');
        $this->assertContains('uebungen', $groups[0]);
        $this->assertContains('exercise', $groups[0]);
        $this->assertContains('network', $groups[1]);
        $this->assertContains('netzwerk', search_query::parse('networking')[0]);

        // British and American spellings.
        $this->assertContains('optimization', search_query::parse('optimisation')[0]);

        // Only stop words: the first word is searched rather than everything.
        $this->assertSame('the', search_query::parse('the')[0][0]);

        $this->assertLessThanOrEqual(search_query::MAX_TERMS, count(search_query::parse('a b c d e f g h i j k l m n')));
        $this->assertSame(1, search_query::level(search_query::parse('beginner regression')));
        $this->assertSame(3, search_query::level(search_query::parse('fortgeschritten')));
        $this->assertSame(0, search_query::level(search_query::parse('regression')));
    }

    /**
     * Light stemming.
     */
    public function test_stem(): void {
        $this->assertSame('network', search_query::stem('networks'));
        $this->assertSame('network', search_query::stem('networking'));
        $this->assertSame('category', search_query::stem('categories'));
        $this->assertSame('class', search_query::stem('class'));
        $this->assertSame('process', search_query::stem('process'));
        $this->assertSame('cnn', search_query::stem('cnn'));
    }

    /**
     * Matching titles, keywords, tags, repositories and German terms, with ranking and the any-word fallback.
     */
    public function test_search(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        /** @var \local_oercourses_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $dl = $generator->create_source(['name' => 'Deep Learning Book', 'licensespdx' => 'MIT',
            'subjecttags' => 'deep learning, pytorch', 'repourl' => 'https://github.com/uni-example/dl-book']);
        $net = $generator->create_source(['name' => 'Rechnernetze', 'licensespdx' => 'CC-BY-4.0',
            'subjecttags' => 'netzwerke, tcp', 'repourl' => 'https://github.com/hs-example/rechnernetze']);
        $blocked = $generator->create_source(['name' => 'Closed', 'licensespdx' => 'CC-BY-ND-4.0',
            'subjecttags' => 'deep learning']);

        $cnn = $generator->create_module_index(['sourceid' => $dl->id, 'filepath' => 'chapter_cnn/lenet.ipynb',
            'moduletitle' => 'Convolutional Neural Networks (LeNet)', 'frameworks' => 'pytorch', 'difficulty' => 2,
            'keywords' => 'padding stride pooling torch']);
        $intro = $generator->create_module_index(['sourceid' => $dl->id, 'filepath' => 'chapter_intro/index.md',
            'moduletitle' => 'Introduction', 'difficulty' => 1, 'keywords' => 'what you will learn neural networks basics']);
        $routing = $generator->create_module_index(['sourceid' => $net->id, 'filepath' => 'kapitel3/routing.md',
            'moduletitle' => 'Routing im Internet', 'difficulty' => 2, 'keywords' => 'dijkstra ospf bgp']);
        $generator->create_module_index(['sourceid' => $blocked->id, 'filepath' => 'x.md', 'moduletitle' => 'CNN']);

        $ids = fn(array $r) => array_map(fn($row) => (int)$row->id, $r['results']);

        // Abbreviation through the synonym list; the title match ranks first, the blocked source is never shown.
        $result = catalogue::search(['q' => 'CNN']);
        $this->assertSame([(int)$cnn->id], $ids($result));
        $this->assertFalse($result['partial']);

        // Keywords: chapter content not visible in the title.
        $this->assertSame([(int)$cnn->id], $ids(catalogue::search(['q' => 'pooling'])));

        // German query finds English material and the other way round.
        $result = catalogue::search(['q' => 'neuronale Netze']);
        $this->assertEqualsCanonicalizing([(int)$cnn->id, (int)$intro->id], $ids($result));
        $this->assertSame([(int)$routing->id], $ids(catalogue::search(['q' => 'computer networks'])));

        // Repository owner and source tags.
        $this->assertSame([(int)$routing->id], $ids(catalogue::search(['q' => 'hs-example'])));

        // A level word ranks modules of that level first.
        $result = catalogue::search(['q' => 'beginner neural networks']);
        $this->assertSame((int)$intro->id, $ids($result)[0]);

        // No module matches every word: fall back to any word and say so.
        $result = catalogue::search(['q' => 'routing pooling']);
        $this->assertTrue($result['partial']);
        $this->assertEqualsCanonicalizing([(int)$cnn->id, (int)$routing->id], $ids($result));

        // Nothing at all.
        $result = catalogue::search(['q' => 'quantum chromodynamics']);
        $this->assertSame(0, $result['total']);

        // Filters still apply.
        $this->assertSame([(int)$intro->id], $ids(catalogue::search(['q' => '', 'difficulty' => 1])));
        $this->assertSame(3, catalogue::search([])['total']);
    }

    /**
     * Coverage counts and sources that match but have no modules yet.
     */
    public function test_coverage_and_unindexed(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        /** @var \local_oercourses_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $DB = $GLOBALS['DB'];
        $DB->delete_records('local_oercourses_sources');
        $a = $generator->create_source(['name' => 'Statistik Grundlagen', 'licensespdx' => 'MIT', 'subjecttags' => 'statistik']);
        $generator->create_source(['name' => 'Waiting source', 'licensespdx' => 'MIT', 'subjecttags' => 'probability']);
        $generator->create_module_index(['sourceid' => $a->id, 'filepath' => 'a.md', 'moduletitle' => 'Mittelwert']);

        $this->assertSame(['sources' => 2, 'indexed' => 1, 'modules' => 1], catalogue::coverage());
        $this->assertSame(['Waiting source'], array_map(fn($s) => $s->name, catalogue::unindexed_matches('statistics')));
        $this->assertSame([], catalogue::unindexed_matches('networking'));
        $this->assertCount(1, catalogue::unindexed_matches(''));
    }
}
