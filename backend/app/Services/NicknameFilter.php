<?php

namespace App\Services;

/**
 * Blocks rude nicknames. The word list is a first line of defence; reports in Nova catch the rest.
 * Matching ignores case, spaces, punctuation and common letter swaps (0→o, 1→i, 3→e, 4→a, 5→s, 7→t, @→a, $→s).
 */
class NicknameFilter
{
    /**
     * English base list. Somali and Amharic words are added through config/nickname_blocklist.php
     * after native review.
     *
     * @var list<string>
     */
    private const BASE = [
        'fuck', 'shit', 'bitch', 'bastard', 'dick', 'pussy', 'cunt', 'whore', 'slut', 'nigger', 'nigga',
        'fag', 'rape', 'porn', 'sex', 'nazi', 'hitler', 'asshole', 'penis', 'vagina', 'admin', 'moderator',
        'kulmiss', 'guul12',
    ];

    /**
     * Real names and words that contain a blocked word (Nazir and Nazim contain "nazi", the Ethiopian
     * name Shitaye contains "shit", "grape" contains "rape"). They are taken out before the check, so a
     * rude word next to them is still caught. More can be added in config/nickname_blocklist.php.
     *
     * @var list<string>
     */
    private const ALLOWED = [
        'nazir', 'nazim', 'nazif', 'nazih', 'nazik', 'shitaye', 'shitu', 'shito',
        'grape', 'drape', 'essex', 'sussex', 'dickson', 'scunthorpe',
    ];

    public function isAllowed(string $nickname): bool
    {
        $squashed = self::squash($nickname);
        foreach ($this->allowedWords() as $word) {
            $squashed = str_replace($word, ' ', $squashed);
        }

        foreach ($this->words() as $word) {
            $needle = self::squash($word);

            if ($needle !== '' && str_contains($squashed, $needle)) {
                return false;
            }
        }

        return true;
    }

    public static function squash(string $text): string
    {
        $text = mb_strtolower($text);
        $text = strtr($text, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's']);

        return (string) preg_replace('/[^\p{L}]/u', '', $text);
    }

    /**
     * Squashed, longest first (so "nazira" is not left as "a" plus a shorter match).
     *
     * @return list<string>
     */
    private function allowedWords(): array
    {
        /** @var list<string> $extra */
        $extra = config('nickname_blocklist.allowed', []);
        $words = array_values(array_unique(array_filter(array_map(self::squash(...), [...self::ALLOWED, ...$extra]))));
        usort($words, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $words;
    }

    /**
     * @return list<string>
     */
    private function words(): array
    {
        /** @var list<string> $extra */
        $extra = config('nickname_blocklist.words', []);

        return array_values(array_unique([...self::BASE, ...$extra]));
    }
}
