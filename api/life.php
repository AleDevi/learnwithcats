<?php
// The server's copy of the litter rules in js/world/life.js and js/rng.js.
//
// Every browser works out the same litters from the ids of the parents and the
// day. The server works them out again here and stores its own result, so a
// visitor can't invent kittens, names or genes: it only says "this litter is due".
// Keep this file in step with js/world/life.js (tests/api.test.js compares them).

declare(strict_types=1);

const LITTER_CHANCE = 0.15;
const KITTEN_PART = 0.15;
const SYLLABLES = ['mi', 'ka', 'lu', 'po', 'ne', 'ta', 'ri', 'su', 'bo', 'ze', 'fi', 'la', 'mo', 'ki', 'pi', 'nu'];
const LOOK_PARTS = ['ears', 'eyes', 'mouth', 'tail', 'body'];

// Math.imul of JavaScript, on unsigned 32-bit numbers.
function lwc_imul(int $a, int $b): int {
    $a &= 0xFFFFFFFF;
    $b &= 0xFFFFFFFF;
    $lo = (($a & 0xFFFF) * $b) & 0xFFFFFFFF;
    $hi = ((($a >> 16) * $b) & 0xFFFF) << 16;
    return ($lo + $hi) & 0xFFFFFFFF;
}

// FNV-1a, 32 bit, like hashString() in js/rng.js (the keys are plain ASCII).
function lwc_hash(string $text): int {
    $h = 0x811c9dc5;
    for ($i = 0, $n = strlen($text); $i < $n; $i++) {
        $h ^= ord($text[$i]);
        $h = lwc_imul($h, 0x01000193);
    }
    return $h;
}

// mulberry32, like makeRng() in js/rng.js.
final class LwcRng {
    private int $a;

    public function __construct(string $seed) {
        $this->a = lwc_hash($seed);
    }

    public function next(): float {
        $this->a = ($this->a + 0x6d2b79f5) & 0xFFFFFFFF;
        $t = $this->a;
        $t = lwc_imul($t ^ ($t >> 15), $t | 1);
        $t = ($t ^ (($t + lwc_imul($t ^ ($t >> 7), $t | 61)) & 0xFFFFFFFF)) & 0xFFFFFFFF;
        return (($t ^ ($t >> 14)) & 0xFFFFFFFF) / 4294967296;
    }

    public function chance(float $p): bool {
        return $this->next() < $p;
    }

    public function pick(array $list) {
        return $list[(int) floor($this->next() * count($list))];
    }

    public function int(int $min, int $max): int {
        return $min + (int) floor($this->next() * ($max - $min + 1));
    }
}

// Dominant (capital) alleles first, keeping the order otherwise.
function lwc_sort_alleles(array $pair): array {
    $big = array_values(array_filter($pair, fn ($a) => is_string($a) && $a === strtoupper($a)));
    $small = array_values(array_filter($pair, fn ($a) => !(is_string($a) && $a === strtoupper($a))));
    return array_merge($big, $small);
}

function lwc_inherit(array $mother, array $father, LwcRng $rng): array {
    $mg = $mother['genome'];
    $fg = $father['genome'];
    $fromDad = count($fg['O']) === 1 ? ($rng->chance(0.5) ? 'X' : 'Y') : 'X';
    $sex = $fromDad === 'X' ? 'female' : 'male';
    $genome = ['sex' => $sex];
    $genome['O'] = $sex === 'female' ? [$rng->pick($mg['O']), $fg['O'][0]] : [$rng->pick($mg['O'])];
    foreach (['D', 'A', 'S', 'L'] as $gene) {
        $genome[$gene] = [$rng->pick($mg[$gene]), $rng->pick($fg[$gene])];
    }
    foreach (['O', 'D', 'A', 'S'] as $gene) $genome[$gene] = lwc_sort_alleles($genome[$gene]);
    $looks = [];
    foreach (LOOK_PARTS as $part) {
        $from = $rng->chance(0.5) ? $mother : $father;
        if (isset($from['looks'][$part])) $looks[$part] = $from['looks'][$part];
    }
    return ['genome' => $genome, 'looks' => $looks];
}

function lwc_kitten_name(LwcRng $rng): string {
    $n = $rng->int(2, 3);
    $name = '';
    $last = null;
    for ($i = 0; $i < $n; $i++) {
        $options = array_values(array_filter(SYLLABLES, fn ($s) => $s !== $last));
        $last = $rng->pick($options);
        $name .= $last;
    }
    return ucfirst($name);
}

// The chance number of a couple on a day, in [0, 1).
function lwc_couple_number(string $motherId, string $fatherId, int $day): float {
    return lwc_hash("$motherId:$fatherId:$day") / 4294967296;
}

// The litter of a key, as dueLitters() makes it. $mother and $father have
// 'genome' and 'looks'. Returns ['born' => time, 'kittens' => [...]].
function lwc_litter(string $key, array $mother, array $father, int $day): array {
    $rng = new LwcRng($key);
    $size = $rng->int(1, 3);
    $kittens = [];
    for ($i = 0; $i < $size; $i++) {
        $kid = lwc_inherit($mother, $father, $rng);
        $kid['name'] = lwc_kitten_name($rng);
        $kittens[] = $kid;
    }
    $born = $day * 86400 + (int) floor($rng->next() * 86400 * 0.5);
    return ['born' => $born, 'kittens' => $kittens];
}
