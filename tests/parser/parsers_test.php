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

namespace local_oercourses\parser;

use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(notebook_parser::class)]
#[CoversClass(markdown_parser::class)]
#[CoversClass(markdown_renderer::class)]
#[CoversClass(splitter::class)]
#[CoversClass(code_analyzer::class)]
#[CoversClass(accessibility_fixer::class)]
/**
 * Tests for the notebook and Markdown parsers and their helpers.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\parser\notebook_parser
 * @covers     \local_oercourses\parser\markdown_parser
 * @covers     \local_oercourses\parser\markdown_renderer
 * @covers     \local_oercourses\parser\splitter
 * @covers     \local_oercourses\parser\code_analyzer
 * @covers     \local_oercourses\parser\accessibility_fixer
 */
final class parsers_test extends \advanced_testcase {
    /**
     * A notebook becomes chapters at its second-level headings, with code, outputs and images.
     */
    public function test_notebook(): void {
        $json = file_get_contents(__DIR__ . '/../fixtures/regression.ipynb');
        $document = notebook_parser::parse($json, 'labs/02_regression.ipynb');

        $this->assertSame('ipynb', $document->kind);
        $this->assertSame('Lineare Regression', $document->title);
        $this->assertSame(['Lineare Regression', 'Daten laden', 'Auswertung'], array_column($document->chapters, 'title'));
        $this->assertCount(2, $document->code);

        $data = $document->chapters[1]['html'];
        $this->assertStringContainsString('src="data:image/png;base64,', $data);
        $this->assertStringContainsString('local-oercourses-cell local-oercourses-lang-python', $data);
        $this->assertStringContainsString('<pre class="local-oercourses-stdout">0.5', $data);

        $last = $document->chapters[2]['html'];
        $this->assertStringContainsString("\u{2705}", $last);
        $this->assertStringContainsString('ValueError', $last);
        $this->assertStringNotContainsString("\x1b[", $last);
    }

    /**
     * Files that are not notebooks are refused.
     */
    public function test_notebook_invalid(): void {
        $this->expectException(\moodle_exception::class);
        notebook_parser::parse('{"no": "cells"}', 'broken.ipynb');
    }

    /**
     * Notebooks as other programs write them: parts with an unexpected type are left out, the rest is read.
     *
     * @param array $notebook Notebook
     * @param string[] $expected Texts in the result
     * @dataProvider malformed_provider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformed_provider')]
    public function test_notebook_malformed(array $notebook, array $expected): void {
        $json = json_encode($notebook);
        $document = notebook_parser::parse($json, 'labs/damaged.ipynb');
        $html = implode('', array_column($document->chapters, 'html'));
        foreach ($expected as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('Array', $html);
        $this->assertSame('ipynb', \local_oercourses\source\indexer::describe('labs/damaged.ipynb', $json)->filetype);
        $this->assertIsArray(\local_oercourses\parser\question_extractor::predict_output($json));
        $starter = \local_oercourses\parser\nbgrader_splitter::split($json)['starter'];
        $this->assertSame('ipynb', notebook_parser::parse($starter, 'labs/damaged.ipynb')->kind);
    }

    /**
     * Damaged notebooks.
     *
     * @return array<string, array{0: array, 1: string[]}>
     */
    public static function malformed_provider(): array {
        $code = fn(array $fields): array => ['cells' => [
            $fields + ['cell_type' => 'code', 'source' => "print(41 + 1)", 'outputs' => []],
            ['cell_type' => 'markdown', 'source' => 'After it'],
        ]];
        $output = fn($data): array => $code(['outputs' => [['output_type' => 'execute_result', 'data' => $data]]]);
        $both = ['print(41 + 1)', 'After it'];
        $image = ['cell_type' => 'markdown', 'source' => 'See ![plot](attachment:a.png)'];
        return [
            'cells of other types' => [
                ['cells' => ['text', 5, null, true, [], ['cell_type' => 'markdown', 'source' => 'After it']]],
                ['After it'],
            ],
            'type of a cell is a list' => [['cells' => [['cell_type' => ['code'], 'source' => 'x'],
                ['cell_type' => 'markdown', 'source' => 'After it']]], ['After it']],
            'outputs are text' => [$code(['outputs' => '42']), $both],
            'outputs are a number' => [$code(['outputs' => 42]), $both],
            'text between outputs' => [$code(['outputs' => ['42', null, ['output_type' => 'stream', 'name' => 'stdout',
                'text' => '43']]]), [...$both, '43']],
            'type of an output is a list' => [$code(['outputs' => [['output_type' => ['stream'], 'text' => 'x']]]), $both],
            'data is text' => [$output('42'), $both],
            'data is a list' => [$output(['42']), $both],
            'data with a nested list' => [$output(['text/plain' => ['4', ['x'], '2']]), [...$both, '42']],
            'source with a nested list' => [$code(['source' => ['print(41', ['x'], ' + 1)']]), $both],
            'source is an object' => [['cells' => [['cell_type' => 'code', 'source' => ['text' => ['x']]],
                ['cell_type' => 'markdown', 'source' => 'After it']]], ['After it']],
            'trace is a nested list' => [$code(['outputs' => [['output_type' => 'error', 'traceback' => [['x'], 'ValueError']]]]),
                [...$both, 'ValueError']],
            'trace is text' => [$code(['outputs' => [['output_type' => 'error', 'traceback' => 'ValueError']]]),
                [...$both, 'ValueError']],
            'attachments are text' => [['cells' => [$image + ['attachments' => 'a.png']]], ['See']],
            'attachments with text' => [['cells' => [$image + ['attachments' => ['a.png' => 'x']]]], ['See']],
            'metadata is text' => [['metadata' => 'python'] + $code([]), $both],
            'language is a list' => [['metadata' => ['language_info' => ['name' => ['python']]]] + $code([]), $both],
            'language is an object' => [['metadata' => ['language_info' => 'x', 'kernelspec' => ['language' => ['a' => 'b']]]] +
                $code([]), $both],
        ];
    }

    /**
     * Four hundred notebooks with random damage are read or refused, and never stop the run with a PHP error.
     */
    public function test_notebook_random_damage(): void {
        mt_srand(20261227);
        $notebooks = array_map(
            fn(string $name): array => json_decode(file_get_contents(__DIR__ . '/../fixtures/' . $name), true),
            ['regression.ipynb', 'uebung.ipynb', 'ausgaben.ipynb']
        );
        $values = ['text', '', 0, -1, 2.5, true, false, null, [], ['a', ['b']], ['x' => ['y' => 1]], [[[]]], "\u{0}",
            '### BEGIN SOLUTION'];
        $damage = function (&$node, int $depth) use (&$damage, $values): void {
            if (!is_array($node) || !$node || ($depth > 0 && mt_rand(0, 4) === 0)) {
                $node = $values[mt_rand(0, count($values) - 1)];
                return;
            }
            $damage($node[array_rand($node)], $depth + 1);
        };
        $read = 0;
        for ($i = 0; $i < 400; $i++) {
            $notebook = $notebooks[$i % count($notebooks)];
            for ($j = mt_rand(1, 6); $j > 0 && is_array($notebook); $j--) {
                $damage($notebook, 0);
            }
            $json = json_encode($notebook);
            try {
                $record = \local_oercourses\source\indexer::describe('labs/damaged.ipynb', $json);
                $read++;
                $this->assertSame('ipynb', $record->filetype);
                $starter = \local_oercourses\parser\nbgrader_splitter::split($json)['starter'];
                notebook_parser::parse($starter, 'labs/damaged.ipynb');
            } catch (\moodle_exception $e) {
                $this->assertSame('errornotebook', $e->errorcode, $json);
            } catch (\Error $e) {
                $this->fail($e->getMessage() . ' for ' . $json);
            }
            $this->assertIsArray(\local_oercourses\parser\question_extractor::predict_output($json));
        }
        $this->assertGreaterThan(300, $read);
    }

    /**
     * Markdown keeps maths, splits at headings and keeps only the preferred framework's code.
     */
    public function test_markdown(): void {
        $markdown = file_get_contents(__DIR__ . '/../fixtures/statistik.md');
        $document = markdown_parser::parse($markdown, 'statistik.md', 'pytorch');

        $this->assertSame('Grundlagen der Statistik', $document->title);
        $this->assertSame(
            ['Grundlagen der Statistik', 'Mittelwert', 'Gewichteter Mittelwert', 'Varianz'],
            array_column($document->chapters, 'title')
        );
        $this->assertSame([false, false, true, false], array_column($document->chapters, 'subchapter'));

        $intro = $document->chapters[0]['html'];
        $this->assertStringContainsString('\(\bar{x} = \frac{1}{n}\sum_i x_i\)', $intro);
        $this->assertStringContainsString('$5 and $10', $intro);
        $this->assertStringContainsString(
            '<div class="local-oercourses-math">$$\mu = \frac{1}{n} \sum_{i=1}^{n} x_i$$</div>',
            $document->chapters[1]['html']
        );

        // The file uses framework tabs, so untagged code belongs to the first framework (MXNet) and is left out
        // with the MXNet tab; only the PyTorch tab stays.
        $this->assertCount(1, $document->code);
        $this->assertStringContainsString('torch.ones', $document->code[0]);
        $mxnet = markdown_parser::parse($markdown, 'statistik.md', 'mxnet');
        $this->assertCount(2, $mxnet->code);
        $this->assertStringNotContainsString('#@tab', $document->chapters[3]['html']);
        $this->assertStringNotContainsString('mxnet', $document->chapters[3]['html']);
    }

    /**
     * A list directly after a paragraph becomes a list, as on GitHub.
     *
     * @dataProvider list_after_paragraph_provider
     * @param string $markdown Text without an empty line before the list
     * @param string $expected The same text with it
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('list_after_paragraph_provider')]
    public function test_list_after_paragraph(string $markdown, string $expected): void {
        $html = markdown_renderer::to_html($markdown);
        $this->assertMatchesRegularExpression('~<[uo]l>~', $html);
        $this->assertSame(markdown_renderer::to_html($expected), $html);
    }

    /**
     * Lists that may interrupt a paragraph.
     *
     * @return array
     */
    public static function list_after_paragraph_provider(): array {
        return [
            'hyphen' => ["As follows:\n- one\n- two", "As follows:\n\n- one\n- two"],
            'asterisk' => ["As follows:\n* one\n* two", "As follows:\n\n* one\n* two"],
            'plus' => ["As follows:\n+ one", "As follows:\n\n+ one"],
            'number 1' => ["Steps:\n1. one\n2. two", "Steps:\n\n1. one\n2. two"],
            'longer paragraph' => ["A line\nand a second\n- one", "A line\nand a second\n\n- one"],
            'hard break' => ["Steps:  \n- one", "Steps:\n\n- one"],
            'indented by three' => ["Steps:\n   - one\n   - two", "Steps:\n\n   - one\n   - two"],
            'tab after the marker' => ["Steps:\n-\tone", "Steps:\n\n-\tone"],
            'Windows line ends' => ["Steps:\r\n- one\r\n- two", "Steps:\n\n- one\n- two"],
            'after a heading' => ["#### Goals\nYou learn:\n- one", "#### Goals\n\nYou learn:\n\n- one"],
            'nested' => ["Steps:\n- one\n  - inner\n- two", "Steps:\n\n- one\n  - inner\n- two"],
            'formula and emphasis' => ["With *care* and \$x\$:\n- *one* \$-y\$", "With *care* and \$x\$:\n\n- *one* \$-y\$"],
            'price' => ["It costs \$5:\n- \$10 later", "It costs \$5:\n\n- \$10 later"],
            'after code' => ["\x60\x60\x60\nx\n\x60\x60\x60\nThen:\n- one", "\x60\x60\x60\nx\n\x60\x60\x60\n\nThen:\n\n- one"],
            'after a closed HTML block' => ["<div>\n\nx\n\n</div>\n\nThen:\n- one", "<div>\n\nx\n\n</div>\n\nThen:\n\n- one"],
            'in a quote' => ["> Text:\n> - one\n> - two\n\nNext", "> Text:\n>\n> - one\n> - two\n\nNext"],
            'in a quote of a quote' => ["> > Text:\n> > * one", "> > Text:\n> >\n> > * one"],
            'after a quote' => ["> **Resources:**\n  * one\n  * two", "> **Resources:**\n\n  * one\n  * two"],
            'after a quote with a second line' => ["> A\nand B\n- one", "> A\nand B\n\n- one"],
            'paragraph with an indent' => ["Text\n\n Note that\n* one\n* two", "Text\n\nNote that\n\n* one\n* two"],
            'after indented code' => ["Text\n\n    x = 1\n1. one\n1. two", "Text\n\n    x = 1\n\n1. one\n1. two"],
            'text after indented code' => ["Text\n\n    x = 1\nThen:\n- one", "Text\n\n    x = 1\n\nThen:\n\n- one"],
            'two paragraphs' => ["A:\n- one\n\nB:\n1. two", "A:\n\n- one\n\nB:\n\n1. two"],
        ];
    }

    /**
     * Texts with similar lines that are no list after a paragraph stay as they are.
     *
     * @dataProvider no_list_provider
     * @param string $markdown Markdown
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('no_list_provider')]
    public function test_no_list_after_paragraph(string $markdown): void {
        $this->assertSame($markdown, markdown_renderer::separate_lists($markdown));
    }

    /**
     * Texts that must not change.
     *
     * @return array
     */
    public static function no_list_provider(): array {
        return [
            'other number' => ["The year was\n1986. What a year"],
            'number 2' => ["Text\n2. two\n3. three"],
            'number 10' => ["Text\n10. ten"],
            'fenced code' => ["\x60\x60\x60yaml\nkeys:\n- a\n- b\n\x60\x60\x60"],
            'tilde fence with an empty line' => ["~~~\nx\n\nkeys:\n- a\n~~~"],
            'longer fence' => ["\x60\x60\x60\x60\n\x60\x60\x60\nkeys:\n- a\n\x60\x60\x60\nkeys:\n- a\n\x60\x60\x60\x60"],
            'fence after a paragraph' => ["Text\n\x60\x60\x60\nkeys:\n- a\n\x60\x60\x60"],
            'fence in a list' => ["1. one\n\n   \x60\x60\x60\nkeys:\n- a\n   \x60\x60\x60"],
            'fence that never ends' => ["\x60\x60\x60\nkeys:\n- a"],
            'indented code' => ["    keys:\n    - a\n\n    more:\n    - b"],
            'tab as indent' => ["\tkeys:\n\t- a"],
            'list line indented by four' => ["Text\n    - a"],
            'HTML block' => ["<div>\nText\n- a\n</div>"],
            'HTML block with empty lines' => ["<div>\n<div>\n\nText\n- a\n\n</div>\n\nText\n- a\n</div>"],
            'pre' => ["<pre>\n\nkeys:\n- a\n</pre>"],
            'comment' => ["<!-- note\n\nkeys:\n- a\n-->"],
            'table' => ["| a | b |\n|---|---|\n| - x | y |\n- x | y"],
            'table without outer lines' => ["a | b\n--- | ---\n- x | y\n* x | y"],
            'quote with a list and code' => ["> Text\n>\n> - a\n>   - b\n>\n> \x60\x60\x60\n> keys:\n> - a\n> \x60\x60\x60"],
            'quote with a table' => ["> | a | b |\n> |---|---|\n> - x | y"],
            'quote in a list' => ["- a\n\n  > Text\n  > - x\n- b"],
            'quoted text with a year' => ["> The year was\n> 1986. What a year"],
            'code after a list' => ["- a\n\n      code\n- b"],
            'list with an empty line before' => ["Text\n\n- a\n- b\n\n1. c"],
            'nested list' => ["- a\n  - b\n    - c\n- d"],
            'paragraph in a list' => ["- a\n\n  Text\n  - b"],
            'paragraph in a numbered list' => ["1. a\n\n   Text\n   - b"],
            'other kind of list' => ["- a\n1. b"],
            'definition list' => ["Term\n: Meaning\n- a"],
            'heading with underline' => ["Heading\n---\n\nHeading\n-\n"],
            'rules' => ["Text\n* * *\nText\n- - -\nText\n***\nText\n---"],
            'emphasis' => ["Text\n*word* and more\n**bold** text\n-word\n*"],
            'number without a space' => ["Text\n1.5 metres\n1.) x"],
            'inline formula over two lines' => ["Let \$a\n- b\$ be small"],
            'inline formula with brackets' => ["Let \\(a\n- b\\) be small"],
            'environment' => ["\\begin{aligned}\na\n- b\n\\end{aligned}"],
        ];
    }

    /**
     * Formulas that contain lines like those of a list stay complete.
     */
    public function test_formulas_with_minus_lines(): void {
        foreach (["\$\$a\n- b\n+ c\$\$", "\\[a\n- b\n+ c\\]", "\\begin{align}a\n- b\n+ c\\end{align}"] as $formula) {
            $html = markdown_renderer::to_html("Text\n$formula\nText:\n- one");
            $this->assertStringContainsString("a\n- b\n+ c", $html);
            $this->assertSame(1, substr_count($html, '<li>'));
        }
    }

    /**
     * Numbers between dollars are formulas, prices are not. A title shows neither dollars nor marks of formulas.
     */
    public function test_numbers_as_formulas(): void {
        $html = markdown_renderer::to_html('With $1$, $0.5$ and $10,000$ samples it costs $5 or $10.');
        $this->assertSame(
            '<p>With \(1\), \(0.5\) and \(10,000\) samples it costs $5 or $10.</p>',
            trim($html)
        );
        $this->assertSame('p-value and F1 for $5 or $10', splitter::plain('$p$-value and $F1$ for $5 or $10'));
        $this->assertSame('Learning rate $\alpha$', splitter::plain('Learning rate $\alpha$'));
    }

    /**
     * Formulas are found with doubled backslashes, as in files for Jekyll, and across a line break, but not across blocks.
     */
    public function test_formulas_in_other_notations(): void {
        $this->assertSame(
            '<p>Weights \(W\) and \(x_i\), \(a_1 *' . "\n" . ' b_1\).</p>',
            trim(markdown_renderer::to_html('Weights \\\\(W\\\\) and \\\\( x_i \\\\), $a_1 *' . "\n" . ' b_1$.'))
        );
        $this->assertStringContainsString('$$x_1 * y_1$$', markdown_renderer::to_html('\\\\[x_1 * y_1\\\\]'));
        $long = 'Text $5 ' . str_repeat('word ', 20000);
        $this->assertSame('<p>' . trim($long) . '</p>', trim(markdown_renderer::to_html($long)));
        foreach (["- $5\n- 6$ off", "It costs $5\n\n6$ off", "Pay $5\n# 6$ off", "Pay $5 for\nit or $6"] as $markdown) {
            $this->assertStringNotContainsString('\(', markdown_renderer::to_html($markdown));
        }
    }

    /**
     * Notebooks saved as MyST Markdown show their code, not the settings of the cells.
     */
    public function test_myst_notebook(): void {
        $fence = "\x60\x60\x60";
        $document = markdown_parser::parse("---\nkernelspec:\n  name: python3\n---\n\n+++ {\"id\": \"a1\"}\n\n# Arrays\n\n" .
            "$fence{code-cell} ipython3\n---\nid: b2\n---\nimport numpy\n$fence\n\n+++\n\nText\n\n" .
            "$fence{code-cell}\n:id: c3\n:tags: [hide]\n\nx = 1\n$fence\n", 'arrays.md');
        $this->assertSame(["import numpy\n", "\nx = 1\n"], $document->code);
        $this->assertSame('Arrays', $document->title);
        $html = implode('', array_column($document->chapters, 'html'));
        foreach (['+++', 'id', '---', 'tags'] as $text) {
            $this->assertStringNotContainsString($text, strip_tags($html));
        }
        $diff = "Text\n\n+++\n\n" . $fence . "diff\n+++ b/file\n$fence\n";
        $this->assertStringContainsString('<p>+++</p>', markdown_parser::parse($diff, 'x.md')->chapters[0]['html']);
    }

    /**
     * Book-style roles become plain text.
     */
    public function test_strip_roles(): void {
        $text = "Intro :cite:\x60Gauss.1809,Legendre.1805\x60 see :numref:\x60fig_x\x60.\n:label:\x60sec_x\x60\nNext";
        $this->assertSame("Intro [Gauss.1809, Legendre.1805] see fig_x.\nNext", markdown_renderer::strip_roles($text));
        $tabs = ":begin_tab:\x60pytorch\x60\n[Discussions](https://example.org)\n:end_tab:\n";
        $this->assertSame("[Discussions](https://example.org)\n", markdown_renderer::strip_roles($tabs));
    }

    /**
     * Frameworks, GPU use, browser support and difficulty.
     */
    public function test_code_analyzer(): void {
        $simple = code_analyzer::analyse(["import numpy as np\nimport matplotlib.pyplot as plt\n%matplotlib inline\nprint(1)"]);
        $this->assertSame(['Matplotlib', 'NumPy'], $simple['frameworks']);
        $this->assertTrue($simple['browser']);
        $this->assertFalse($simple['gpu']);
        $this->assertSame(code_analyzer::BEGINNER, $simple['difficulty']);

        $heavy = code_analyzer::analyse(["import torch\nfrom transformers import AutoModel\nmodel.to('cuda')\n!pip install x"]);
        $this->assertSame(['PyTorch', 'Transformers'], $heavy['frameworks']);
        $this->assertTrue($heavy['gpu']);
        $this->assertFalse($heavy['browser']);
        $this->assertGreaterThanOrEqual(code_analyzer::INTERMEDIATE, $heavy['difficulty']);

        $modules = code_analyzer::modules("import os, jax.numpy as jnp\nfrom sklearn.svm import SVC");
        $this->assertSame(['jax', 'os', 'sklearn'], $modules);
        $this->assertFalse(code_analyzer::analyse([])['browser']);
    }

    /**
     * Headings are renumbered without gaps and images get a text alternative.
     */
    public function test_accessibility_fixer(): void {
        $html = '<h1>A</h1><h4>B</h4><h6>C</h6>';
        $this->assertSame('<h3>A</h3><h4>B</h4><h5>C</h5>', accessibility_fixer::normalise_headings($html));

        $this->resetAfterTest();
        $fixed = accessibility_fixer::fill_alt('<img src="img/attention-heads.png"><img src="a.png" alt="">' .
            '<figure><img src="x.png"><figcaption>Lernkurve</figcaption></figure><img src="b.png" title="Titel">');
        $this->assertStringContainsString('<img alt="Attention heads" src="img/attention-heads.png">', $fixed);
        $this->assertStringContainsString('<img src="a.png" alt="">', $fixed);
        $this->assertStringContainsString('<img alt="Lernkurve" src="x.png">', $fixed);
        $this->assertStringContainsString('<img alt="Titel" src="b.png" title="Titel">', $fixed);
    }

    /**
     * Titles from file names.
     */
    public function test_title_from_filename(): void {
        $this->assertSame('Linear regression', notebook_parser::title_from_filename('03_linear-regression.ipynb'));
        $this->assertSame('Intro to ML', notebook_parser::title_from_filename('1-Introduction/1-intro-to-ML/README.md'));
    }

    /**
     * Repository paths cannot escape the repository.
     */
    public function test_clean_path(): void {
        $this->assertSame('a/c.png', \local_oercourses\source\github_client::clean_path('a/b/../c.png'));
        $this->assertSame('a/b.png', \local_oercourses\source\github_client::clean_path('./a//b.png'));
        $this->assertNull(\local_oercourses\source\github_client::clean_path('../etc/passwd'));
        $this->assertNull(\local_oercourses\source\github_client::clean_path(''));
    }

    /**
     * Formulas in descriptions of images lose their marks, those in the text keep them; labels of formulas go.
     */
    public function test_plain_attributes(): void {
        $html = markdown_renderer::plain_attributes(
            markdown_renderer::to_html("Angle \$\\theta\$.\n\n![Angle \$\\theta\$ and \$x\$](a.svg)\n\n:eqlabel:\x60eq_a\x60\n")
        );
        $this->assertStringContainsString('<p>Angle \(\theta\).</p>', $html);
        $this->assertStringContainsString('alt="Angle \theta and x"', $html);
        $this->assertStringNotContainsString('eqlabel', $html);
        $code = '<p>a &lt; b</p><pre><code>alt="\(x\)"</code></pre>';
        $this->assertSame($code, markdown_renderer::plain_attributes($code));
    }

    /**
     * Comparisons such as "p<0.05" do not cut off titles, definitions and objectives; tags still go.
     */
    public function test_comparisons_are_kept(): void {
        $this->assertSame('p<0.05 and n<30', markdown_renderer::strip_html('p<0.05 <b>and</b><!-- x --> n<30<br/>'));
        $this->assertSame('Samples with n< 30 in practice', splitter::plain('Samples with n<30 <em>in</em> practice'));
        $terms = question_extractor::terms("**Significant**: a result with p<0.05 in the <b>test</b>\n");
        $this->assertSame('a result with p<0.05 in the test', $terms[0]['definition']);
        $objectives = question_extractor::objectives("## Learning objectives\n\n- Explain why p<0.05 is a convention\n");
        $this->assertSame(['Explain why p<0.05 is a convention'], $objectives);
    }

    /**
     * A tag whose end comes late or never overflows the pattern compiler of PHP. The text is still converted, and the
     * settings of PHP are as before.
     */
    public function test_markdown_with_open_tag(): void {
        $settings = fn(): array => array_map('ini_get', ['pcre.jit', 'pcre.recursion_limit', 'pcre.backtrack_limit']);
        $before = $settings();
        foreach (['', '>'] as $end) {
            $html = markdown_renderer::to_html(
                "Use <table that ends late\n" . str_repeat('word ', 5000) . $end . "\n\n- *first*\n- second\n"
            );
            $this->assertSame(5000, substr_count($html, 'word'));
            $this->assertStringContainsString('<li><em>first</em></li>', $html);
        }
        $this->assertSame($before, $settings());
    }

    /**
     * A text the library cannot convert ends with an exception soon, never with an empty or shorter text.
     *
     * @dataProvider unconvertible_provider
     * @param string $markdown Text
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unconvertible_provider')]
    public function test_markdown_unconvertible(string $markdown): void {
        $jit = ini_get('pcre.jit');
        $start = hrtime(true);
        try {
            markdown_renderer::to_html($markdown);
            $this->fail('No exception');
        } catch (\RuntimeException $e) {
            $this->assertLessThan(30, (hrtime(true) - $start) / 1e9);
        }
        $this->assertSame($jit, ini_get('pcre.jit'));
        $this->assertSame("<p>Next <em>text</em></p>\n", markdown_renderer::to_html('Next *text*'));
    }

    /**
     * Texts that are too much for the library.
     *
     * @return array[]
     */
    public static function unconvertible_provider(): array {
        return [
            'one tag never ends' => ['Text <table ' . str_repeat('word ', 200000)],
            'many tags never end' => [str_repeat('word <p b ', 20000)],
            'many comments never end' => [str_repeat('<!-- word ', 20000)],
            'line that the library drops' => [str_repeat('| word ', 20000)],
        ];
    }

    /**
     * Texts without anything to show stay empty and are no error.
     */
    public function test_markdown_without_output(): void {
        foreach (['', " \n\t\n", "[a]: https://example.org\n", "[^1]: Unused note\n", "*[HTML]: Hypertext\n"] as $markdown) {
            $this->assertSame('', trim(markdown_renderer::to_html($markdown)));
        }
        $this->assertSame('<!-- note -->', trim(markdown_renderer::to_html('<!-- note -->')));
    }

    /**
     * A small notebook that names one attachment many thousand times is refused before it uses up the memory.
     */
    public function test_attachment_named_too_often(): void {
        $cell = fn(int $times): string => json_encode(['metadata' => [], 'nbformat' => 4, 'cells' => [[
            'cell_type' => 'markdown',
            'source' => "# Kurs\n\n" . str_repeat('![x](attachment:a.png) ', $times),
            'attachments' => ['a.png' => ['image/png' => str_repeat('A', 1024 * 1024)]],
        ]]]);
        // The limit counts per notebook, not for all together.
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('Kurs', (new notebook_parser())->parse($cell(4), 'a.ipynb')->title);
        }
        $this->expectException(\moodle_exception::class);
        (new notebook_parser())->parse($cell(20000), 'a.ipynb');
    }
}
