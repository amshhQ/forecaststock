<?php

namespace App\Services\Assistant;

/**
 * Menebak maksud pertanyaan dengan TF-IDF dan k-NN. Modelnya dilatih oleh
 * scripts/asisten/asisten.py, dan hasil di sini harus sama dengan script itu.
 */
class IntentClassifier
{
    public const UNKNOWN = 'di_luar';

    private const DIGITS = 6;

    private const NYA_KATA_DASAR = ['hanya', 'punya', 'tanya', 'bertanya', 'ditanya', 'menanya', 'karunya', 'senya'];

    private static ?array $model = null;

    private array $index;

    public function __construct()
    {
        self::$model ??= json_decode(file_get_contents(resource_path('asisten/model.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->index = array_flip(self::$model['vocab']);
    }

    public function model(): array
    {
        return self::$model;
    }

    /** @return list<string> */
    public function normalize(string $text): array
    {
        $tokens = [];
        $words = preg_split('/[^a-z0-9]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($words as $word) {
            if (str_ends_with($word, 'nya') && strlen($word) > 5 && ! in_array($word, self::NYA_KATA_DASAR, true)) {
                $word = substr($word, 0, -3);
            }
            foreach (explode(' ', self::$model['kamus'][$word] ?? $word) as $token) {
                if ($token !== '' && ! in_array($token, self::$model['stopword'], true)) {
                    $tokens[] = $token;
                }
            }
        }

        return $tokens;
    }

    public function knows(string $word): bool
    {
        return isset($this->index[$word]);
    }

    /** @return array{label: string, similarity: float} */
    public function classify(string $text): array
    {
        $vector = $this->vectorize($this->normalize($text));
        if ($vector === []) {
            return ['label' => self::UNKNOWN, 'similarity' => 0.0];
        }

        $scores = [];
        foreach (self::$model['contoh'] as $pos => $sample) {
            $sim = 0.0;
            foreach ($sample['vektor'] as [$i, $w]) {
                $sim += ($vector[$i] ?? 0.0) * $w;
            }
            $scores[] = [round($sim, self::DIGITS), $pos];
        }
        usort($scores, fn ($x, $y) => [$y[0], $x[1]] <=> [$x[0], $y[1]]);
        $nearest = array_slice($scores, 0, self::$model['k']);
        $top = $nearest[0][0];
        if ($top < self::$model['ambang']) {
            return ['label' => self::UNKNOWN, 'similarity' => $top];
        }

        $votes = [];
        foreach ($nearest as [$sim, $pos]) {
            $label = self::$model['contoh'][$pos]['label'];
            $votes[$label] = [($votes[$label][0] ?? 0) + 1, round(($votes[$label][1] ?? 0.0) + $sim, self::DIGITS)];
        }
        uksort($votes, fn ($a, $b) => [$votes[$b][0], $votes[$b][1], $a] <=> [$votes[$a][0], $votes[$a][1], $b]);

        return ['label' => array_key_first($votes), 'similarity' => $top];
    }

    /** @return array<int, float> */
    private function vectorize(array $tokens): array
    {
        $weights = [];
        foreach ($tokens as $token) {
            if (isset($this->index[$token])) {
                $i = $this->index[$token];
                $weights[$i] = ($weights[$i] ?? 0) + 1;
            }
        }
        foreach ($weights as $i => $count) {
            $weights[$i] = $count * self::$model['idf'][$i];
        }
        $norm = sqrt(array_sum(array_map(fn ($w) => $w * $w, $weights)));
        if ($norm == 0) {
            return [];
        }

        return array_map(fn ($w) => round($w / $norm, self::DIGITS), $weights);
    }
}
