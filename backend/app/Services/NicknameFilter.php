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
     * name Shitaye contains "shit", "grape" contains "rape"). A blocked word that lies wholly inside one
     * is allowed; one next to it, or sharing only some letters, is still caught. More can be added in
     * config/nickname_blocklist.php.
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

        // Where the allowed names sit (start and end, in letters).
        $names = [];
        foreach ($this->allowedWords() as $word) {
            foreach (self::positions($squashed, $word) as $start) {
                $names[] = [$start, $start + mb_strlen($word)];
            }
        }

        foreach ($this->words() as $word) {
            $needle = self::squash($word);
            if ($needle === '') {
                continue;
            }
            foreach (self::positions($squashed, $needle) as $start) {
                $end = $start + mb_strlen($needle);
                // Harmless only when it lies wholly inside an allowed name ("nazi" in "Nazir"); one
                // that only shares a letter with it ("rape" in "Nazirape") is caught.
                $inside = array_filter($names, fn (array $n): bool => $n[0] <= $start && $end <= $n[1]);
                if ($inside === []) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Every place (in letters) where [$needle] starts in [$haystack], overlapping ones too.
     *
     * @return list<int>
     */
    private static function positions(string $haystack, string $needle): array
    {
        $found = [];
        $offset = 0;
        while (($at = mb_strpos($haystack, $needle, $offset)) !== false) {
            $found[] = $at;
            $offset = $at + 1;
        }

        return $found;
    }

    public static function squash(string $text): string
    {
        $text = mb_strtolower($text);
        $text = strtr($text, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's']);

        return (string) preg_replace('/[^\p{L}]/u', '', $text);
    }

    /**
     * The allowed names, squashed like the nickname.
     *
     * @return list<string>
     */
    private function allowedWords(): array
    {
        /** @var list<string> $extra */
        $extra = config('nickname_blocklist.allowed', []);

        return array_values(array_unique(array_filter(array_map(self::squash(...), [...self::ALLOWED, ...$extra]))));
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
