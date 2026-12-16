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

namespace local_oercourses\parser;

/**
 * Tags code with the frameworks it uses, whether it needs a GPU, whether it can run in the browser, and a difficulty.
 *
 * The analysis is deterministic: it reads import statements and a few well-known calls, it does not run anything.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class code_analyzer {
    /** @var int Difficulty: introductory. */
    public const BEGINNER = 1;
    /** @var int Difficulty: intermediate. */
    public const INTERMEDIATE = 2;
    /** @var int Difficulty: advanced. */
    public const ADVANCED = 3;

    /** @var array<string, string> Top-level module => framework label. */
    public const FRAMEWORKS = [
        'torch' => 'PyTorch', 'torchvision' => 'PyTorch', 'torchaudio' => 'PyTorch', 'lightning' => 'PyTorch',
        'tensorflow' => 'TensorFlow', 'keras' => 'Keras',
        'jax' => 'JAX', 'flax' => 'JAX', 'optax' => 'JAX',
        'transformers' => 'Transformers', 'datasets' => 'Transformers', 'diffusers' => 'Diffusers',
        'sklearn' => 'Scikit-learn', 'numpy' => 'NumPy', 'pandas' => 'pandas', 'matplotlib' => 'Matplotlib',
        'scipy' => 'SciPy', 'sympy' => 'SymPy', 'seaborn' => 'seaborn', 'mxnet' => 'MXNet', 'd2l' => 'D2L',
        'openai' => 'OpenAI', 'langchain' => 'LangChain', 'smolagents' => 'smolagents',
    ];

    /** @var string[] Modules that Pyodide provides, so the code can run in the browser. */
    public const BROWSER_MODULES = [
        'numpy', 'pandas', 'matplotlib', 'scipy', 'sympy', 'sklearn', 'seaborn', 'math', 'random', 'statistics',
        'collections', 'itertools', 'functools', 're', 'json', 'time', 'datetime', 'typing', 'dataclasses', 'string',
        'os', 'sys', 'io', 'csv', 'pathlib', 'copy', 'heapq', 'bisect', 'operator', 'fractions', 'decimal', 'abc',
        'enum', 'pprint', 'textwrap', 'warnings', 'micrograd', 'graphviz',
    ];

    /** @var string Shell commands and IPython magics that a browser cannot run; plotting magics are harmless. */
    public const SHELL = '/^\s*(!|%(?!matplotlib|config))/m';

    /** @var string[] Modules that need a GPU runtime for practical use. */
    private const HEAVY = ['torch', 'tensorflow', 'jax', 'transformers', 'diffusers', 'mxnet', 'keras', 'lightning'];

    /**
     * Analyses the code of a document.
     *
     * @param string[] $code Code cells
     * @param string $text Prose of the document, for maths density
     * @return array{frameworks: string[], gpu: bool, browser: bool, difficulty: int, modules: string[]}
     */
    public static function analyse(array $code, string $text = ''): array {
        $all = implode("\n", $code);
        $modules = self::modules($all);

        $frameworks = [];
        foreach ($modules as $module) {
            if (isset(self::FRAMEWORKS[$module])) {
                $frameworks[self::FRAMEWORKS[$module]] = true;
            }
        }
        $gpu = (bool)preg_match('/\.cuda\(|["\']cuda(:\d+)?["\']|torch\.cuda\.|tf\.config\.list_physical_devices\(\s*["\']GPU|' .
            'jax\.devices\(\s*["\']gpu|^\s*!\s*nvidia-smi|device_map\s*=|\.to\(\s*device\s*\)/mi', $all);
        $browser = $code !== [] && !$gpu && !array_diff($modules, self::BROWSER_MODULES)
            && !preg_match(self::SHELL, $all);

        // Score: heavy frameworks, amount of code, classes and maths each add points.
        $codelines = array_filter(
            preg_split('/(?:\r\n|\n|\r)/', $all),
            fn(string $l): bool => trim($l) !== '' && trim($l)[0] !== '#'
        );
        $lines = count($codelines);
        $score = 0;
        $score += count(array_intersect($modules, self::HEAVY)) ? 2 : 0;
        $score += $gpu ? 1 : 0;
        $score += $lines > 400 ? 2 : ($lines > 120 ? 1 : 0);
        $score += preg_match_all('/^\s*class\s+\w+/m', $all) > 2 ? 1 : 0;
        $maths = preg_match_all('/\$\$|\\\\(frac|sum|partial|nabla|mathbf|int)\b/', $text);
        $score += $maths > 20 ? 1 : 0;
        $difficulty = $score >= 4 ? self::ADVANCED : ($score >= 2 ? self::INTERMEDIATE : self::BEGINNER);

        $frameworks = array_keys($frameworks);
        sort($frameworks);
        return ['frameworks' => $frameworks, 'gpu' => $gpu, 'browser' => $browser, 'difficulty' => $difficulty,
            'modules' => $modules];
    }

    /**
     * Lists the top-level modules imported by Python code.
     *
     * @param string $code Code
     * @return string[] Sorted module names
     */
    public static function modules(string $code): array {
        $modules = [];
        if (preg_match_all('/^\s*import\s+([\w.]+(?:\s+as\s+\w+)?(?:\s*,\s*[\w.]+(?:\s+as\s+\w+)?)*)/m', $code, $m)) {
            foreach ($m[1] as $list) {
                foreach (explode(',', $list) as $item) {
                    $modules[] = strtok(trim($item), '. ');
                }
            }
        }
        if (preg_match_all('/^\s*from\s+([\w]+)[\w.]*\s+import\b/m', $code, $m)) {
            array_push($modules, ...$m[1]);
        }
        $modules = array_values(array_unique(array_filter($modules)));
        sort($modules);
        return $modules;
    }
}
