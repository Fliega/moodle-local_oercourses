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

namespace local_oercourses\generation;

/**
 * Turns what a teacher types into search terms with their variants.
 *
 * Teachers search in English and German, with abbreviations, plurals, umlauts and quoted phrases. Each term
 * becomes a group of variants (spellings, singular and plural, synonyms and translations); a module matches a
 * term when it matches any variant. The vocabulary is local, so the search works offline.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class search_query {
    /** @var int Most terms taken from one query, to keep the SQL bounded. */
    public const MAX_TERMS = 6;

    /** @var int Most variants per term. */
    public const MAX_VARIANTS = 12;

    /** @var string[] Words that carry no meaning in a search, English and German. */
    private const STOPWORDS = ['a', 'an', 'and', 'the', 'of', 'for', 'to', 'in', 'on', 'with', 'about', 'how', 'what',
        'into', 'using', 'from', 'by', 'course', 'courses', 'kurs', 'kurse', 'und', 'oder', 'der', 'die', 'das', 'den',
        'dem', 'des', 'ein', 'eine', 'einer', 'mit', 'fuer', 'für', 'zu', 'zum', 'zur', 'im', 'von', 'auf', 'wie', 'mit'];

    /**
     * Groups of words that mean the same in a course search. Every word of a group finds the others.
     *
     * @var string[][]
     */
    private const SYNONYMS = [
        ['machine learning', 'ml', 'maschinelles lernen'],
        ['deep learning', 'dl', 'tiefes lernen'],
        ['artificial intelligence', 'ai', 'ki', 'künstliche intelligenz'],
        ['neural network', 'neural net', 'nn', 'neuronales netz', 'neuronale netze', 'perceptron', 'mlp'],
        ['natural language processing', 'nlp', 'language model', 'sprachverarbeitung', 'text mining'],
        ['large language model', 'llm', 'gpt', 'chatgpt', 'prompting', 'prompt engineering'],
        ['transformer', 'attention', 'bert'],
        ['convolutional', 'cnn', 'convnet', 'convolution', 'faltung'],
        ['recurrent', 'rnn', 'lstm', 'gru'],
        ['computer vision', 'cv', 'image classification', 'bildverarbeitung', 'object detection'],
        ['reinforcement learning', 'rl', 'bestärkendes lernen'],
        ['generative', 'genai', 'diffusion', 'gan', 'vae', 'generativ'],
        ['agent', 'agents', 'agenten', 'tool use'],
        ['statistics', 'stats', 'statistik', 'probability', 'wahrscheinlichkeit'],
        ['regression', 'linear model', 'lineare regression'],
        ['classification', 'classifier', 'klassifikation', 'klassifizierung'],
        ['clustering', 'cluster', 'k-means', 'kmeans'],
        ['linear algebra', 'lineare algebra', 'matrix', 'matrices', 'matrizen'],
        ['optimisation', 'optimization', 'gradient descent', 'sgd', 'optimierung'],
        ['data science', 'data analysis', 'datenanalyse', 'datenwissenschaft', 'pandas'],
        ['visualisation', 'visualization', 'plot', 'plotting', 'matplotlib', 'visualisierung'],
        ['pytorch', 'torch'],
        ['tensorflow', 'tf', 'keras'],
        ['jax', 'flax'],
        ['scikit-learn', 'sklearn', 'scikit'],
        ['python', 'programming', 'programmierung', 'coding'],
        // Not the bare word "network", which would also find every neural network.
        ['computer network', 'computer networks', 'networking', 'netzwerk', 'netzwerke', 'rechnernetze', 'tcp/ip',
            'routing'],
        ['introduction', 'intro', 'beginner', 'beginners', 'basics', 'fundamentals', 'getting started', 'grundlagen',
            'einführung', 'anfänger'],
        ['advanced', 'fortgeschritten', 'expert'],
        ['exercise', 'exercises', 'assignment', 'übung', 'übungen', 'aufgabe', 'aufgaben', 'lab', 'homework'],
        ['quiz', 'exam', 'prüfung', 'klausur', 'assessment'],
        ['tokenizer', 'tokenization', 'tokenisation', 'embedding', 'embeddings'],
        ['fine-tuning', 'fine tuning', 'finetuning', 'feinabstimmung'],
        ['ethics', 'responsible ai', 'fairness', 'ethik'],
    ];

    /**
     * Parses a query.
     *
     * Quoted phrases stay together. Words are lower-cased, stop words dropped, and each remaining term gets its
     * variants. A phrase that matches a synonym entry ("machine learning") is taken as one term.
     *
     * @param string $query What the user typed
     * @return array<int, string[]> Term groups, each a list of variants, the typed form first
     */
    public static function parse(string $query): array {
        $query = \core_text::strtolower(trim($query));
        if ($query === '') {
            return [];
        }
        $terms = [];
        if (preg_match_all('/"([^"]+)"/u', $query, $m)) {
            foreach ($m[1] as $phrase) {
                $terms[] = trim(preg_replace('/\s+/u', ' ', $phrase));
            }
            $query = preg_replace('/"[^"]*"/u', ' ', $query);
        }
        $query = str_replace('"', ' ', $query);
        $words = preg_split('/[^\p{L}\p{N}+#\-]+/u', $query, -1, PREG_SPLIT_NO_EMPTY);
        $words = array_values(array_filter($words, fn($w) => trim($w, '-') !== ''));

        // Join neighbouring words that form a known phrase, longest first.
        $phrases = self::phrases();
        $count = count($words);
        for ($i = 0; $i < $count; $i++) {
            for ($len = min(3, $count - $i); $len >= 2; $len--) {
                $candidate = implode(' ', array_slice($words, $i, $len));
                if (isset($phrases[$candidate])) {
                    $terms[] = $candidate;
                    $i += $len - 1;
                    continue 2;
                }
            }
            $word = trim($words[$i], '-');
            if (!in_array($word, self::STOPWORDS, true) && (\core_text::strlen($word) > 1 || ctype_digit($word))) {
                $terms[] = $word;
            }
        }
        if (!$terms && $words) {
            // Only stop words: search for the first word rather than show everything.
            $terms[] = $words[0];
        }

        $groups = [];
        foreach (array_unique($terms) as $term) {
            $groups[] = self::variants($term);
            if (count($groups) >= self::MAX_TERMS) {
                break;
            }
        }
        return $groups;
    }

    /**
     * All spellings and synonyms of one term.
     *
     * @param string $term Lower-case term
     * @return string[] Variants, the term first
     */
    public static function variants(string $term): array {
        $variants = [$term];
        foreach (self::spellings($term) as $spelling) {
            $variants[] = $spelling;
        }
        $stem = self::stem($term);
        if ($stem !== $term) {
            $variants[] = $stem;
        }
        foreach (self::SYNONYMS as $group) {
            if (in_array($term, $group, true) || ($stem !== $term && in_array($stem, $group, true))) {
                foreach ($group as $synonym) {
                    $variants[] = $synonym;
                    foreach (self::spellings($synonym) as $spelling) {
                        $variants[] = $spelling;
                    }
                }
            }
        }
        // Two-letter forms ("ai", "ml", "cv") match inside unrelated words ("train", "html"), so they only count
        // when nothing longer stands for them.
        $long = array_values(array_unique(array_filter($variants, fn($v) => \core_text::strlen($v) > 2)));
        $variants = $long ?: [$term];
        return array_slice($variants, 0, self::MAX_VARIANTS);
    }

    /**
     * Other spellings: umlauts written out or dropped, British and American endings, hyphens and spaces.
     *
     * @param string $word Lower-case word
     * @return string[]
     */
    private static function spellings(string $word): array {
        $out = [];
        if (preg_match('/[äöüß]/u', $word)) {
            $out[] = strtr($word, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
            $out[] = strtr($word, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss']);
        } else if (preg_match('/(ae|oe|ue)/', $word)) {
            $out[] = strtr($word, ['ae' => 'ä', 'oe' => 'ö', 'ue' => 'ü']);
        }
        if (str_contains($word, 'isation')) {
            $out[] = str_replace('isation', 'ization', $word);
        } else if (str_contains($word, 'ization')) {
            $out[] = str_replace('ization', 'isation', $word);
        }
        if (str_contains($word, '-')) {
            $out[] = str_replace('-', ' ', $word);
            $out[] = str_replace('-', '', $word);
        } else if (str_contains($word, ' ')) {
            $out[] = str_replace(' ', '-', $word);
            $out[] = str_replace(' ', '_', $word);
        }
        return array_diff(array_unique($out), [$word]);
    }

    /**
     * A light stem: drops common English and German plural and verb endings so "networks" finds "network".
     *
     * Used for LIKE matching, so a shorter stem is safe: "network" also finds "networks" and "networking".
     *
     * @param string $word Lower-case word
     * @return string
     */
    public static function stem(string $word): string {
        if (\core_text::strlen($word) < 5 || str_contains($word, ' ')) {
            return $word;
        }
        foreach (['ies' => 'y', 'ing' => '', 'ungen' => 'ung', 'es' => '', 's' => '', 'en' => '', 'e' => ''] as $end => $add) {
            if (str_ends_with($word, $end) && \core_text::strlen($word) - strlen($end) >= 4) {
                if ($end === 's' && str_ends_with($word, 'ss')) {
                    continue;
                }
                return substr($word, 0, -strlen($end)) . $add;
            }
        }
        return $word;
    }

    /**
     * Synonym entries of more than one word, for phrase detection.
     *
     * @return array<string, true>
     */
    private static function phrases(): array {
        $phrases = [];
        foreach (self::SYNONYMS as $group) {
            foreach ($group as $entry) {
                if (str_contains($entry, ' ')) {
                    $phrases[$entry] = true;
                }
            }
        }
        return $phrases;
    }

    /**
     * Words that describe the level a teacher asked for, so results at that level rank first.
     *
     * @param array $groups Parsed term groups
     * @return int 1 introductory, 3 advanced, 0 none
     */
    public static function level(array $groups): int {
        foreach ($groups as $variants) {
            if (in_array('introduction', $variants, true)) {
                return 1;
            }
            if (in_array('advanced', $variants, true)) {
                return 3;
            }
        }
        return 0;
    }
}
