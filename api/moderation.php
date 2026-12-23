<?php
// Checks names against data/blocked-words.json. The browser uses the same list.

// Letters that don't split into a plain letter plus an accent.
const LWC_LETTERS = ['ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'ø' => 'o', 'đ' => 'd', 'ð' => 'd', 'ł' => 'l', 'þ' => 'th', 'ı' => 'i', 'ħ' => 'h', 'ĸ' => 'k'];

// Removes accents the same way on every server ("Fück" -> "fuck"). iconv was
// not used, because what it does with accents depends on the server's locale.
function lwc_strip_accents(string $t): string {
    if (class_exists('Normalizer')) {
        $n = Normalizer::normalize($t, Normalizer::FORM_KD);
        if (is_string($n)) return preg_replace('/\p{Mn}+/u', '', $n);
    }
    return lwc_strip_accents_by_table($t);
}

// For servers without the intl extension: the accented letters of Latin alphabets.
function lwc_strip_accents_by_table(string $t): string {
    static $map = null;
    if ($map === null) {
        $map = [];
        $groups = [
            'a' => 'àáâãäåāăąǎ', 'c' => 'çćĉċč', 'd' => 'ď', 'e' => 'èéêëēĕėęě', 'g' => 'ĝğġģ', 'h' => 'ĥ',
            'i' => 'ìíîïĩīĭįǐ', 'j' => 'ĵ', 'k' => 'ķ', 'l' => 'ĺļľŀ', 'n' => 'ñńņňŉ', 'o' => 'òóôõöōŏőǒ',
            'r' => 'ŕŗř', 's' => 'śŝşšș', 't' => 'ţťŧț', 'u' => 'ùúûüũūŭůűųǔ', 'w' => 'ŵ', 'y' => 'ýÿŷ', 'z' => 'źżž',
        ];
        foreach ($groups as $plain => $letters) {
            foreach (mb_str_split($letters) as $l) $map[$l] = $plain;
        }
        // full-width letters: ａ..ｚ
        for ($i = 0; $i < 26; $i++) $map[mb_chr(0xFF41 + $i)] = chr(97 + $i);
    }
    return strtr($t, $map);
}

function lwc_normalize(string $text): string {
    $t = mb_strtolower($text, 'UTF-8');
    $t = strtr($t, LWC_LETTERS);
    $t = lwc_strip_accents($t);
    $t = strtr($t, LWC_LETTERS);
    $t = strtr($t, ['4' => 'a', '@' => 'a', '3' => 'e', '1' => 'i', '!' => 'i', '0' => 'o', '5' => 's', '$' => 's', '7' => 't']);
    $t = preg_replace('/[^a-z ]+/', ' ', $t);
    $t = preg_replace('/(.)\1+/', '$1', $t); // "cazzzzo" -> "cazo"
    return trim(preg_replace('/\s+/', ' ', $t));
}

function lwc_word_list(): array {
    static $list = null;
    if ($list === null) {
        $list = json_decode(file_get_contents(__DIR__ . '/../data/blocked-words.json'), true);
    }
    return $list;
}

// True when a name looks like a way to contact someone: a web address, an
// email address, a social account or a phone number. Names can't hold "@",
// "." or "/" anyway (see NAME_RE in index.php); this catches the spelled-out
// forms, like "luca at gmail dot com" or "www luca com".
function lwc_is_contact(string $text): bool {
    if (preg_match('/[@:\/.]/u', $text)) return true;
    if (preg_match_all('/[0-9]/', $text) >= 6) return true;
    $t = lwc_strip_accents(mb_strtolower($text, 'UTF-8'));
    $words = preg_split('/[^a-z]+/', $t, -1, PREG_SPLIT_NO_EMPTY);
    foreach (lwc_word_list()['contact'] as $w) {
        if (in_array($w, $words, true)) return true;
    }
    return str_contains(str_replace(' ', '', $t), 'www') || str_contains($t, 'http');
}

function lwc_is_blocked(string $text): bool {
    $list = lwc_word_list();
    $norm = lwc_normalize($text);
    $joined = str_replace(' ', '', $norm);
    foreach ($list['contains'] as $w) {
        if (str_contains($joined, lwc_normalize($w))) return true;
    }
    $words = explode(' ', $norm);
    foreach ($list['words'] as $w) {
        if (in_array(lwc_normalize($w), $words, true)) return true;
    }
    return false;
}
