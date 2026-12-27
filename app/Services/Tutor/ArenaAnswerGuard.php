<?php

namespace App\Services\Tutor;

/** Checks on the exact text that would be shown to the student. */
final class ArenaAnswerGuard
{
    private const CODE = '~\b(?:def|class|import|return|lambda)\s+|\bmake_(?:move|choice|support)\s*\(|^\s*(?:for|while|if|elif|else)\b.*:|^\s*\w+\s*=(?!=)~miu';

    /** One display-only Python example. The reviewer sees the entire unmodified draft. */
    public static function snippetRejection(string $code): ?string
    {
        if (mb_strlen($code) > 1600 || count(preg_split('~\R~u', $code)) > 20
            || preg_match('~[;\x60]|https?://|www\.|[\x00-\x08\x0B\x0C\x0E-\x1F]~iu', $code)) {
            return 'format';
        }
        if (preg_match('~\b(?:make_move|choose_move|make_choice|make_support)\b|\bclass\s+Bot\b~iu', $code)) {
            return 'solution';
        }
        if (preg_match('~\b(?:exec|eval|open|compile|input|__import__)\s*\(|\b__\w+__\b~u', $code)) {
            return 'unsafe';
        }
        return null;
    }

    public static function rejection(string $text, array $data, array $sources): ?string
    {
        if (preg_match('~https?://|www\.|\x60{3}|^\s*\~{3}~miu', $text)) return 'format';

        // A documented signature identifies the API without supplying an implementation.
        $references = array_map(static fn ($name) => $name === 'API'
            ? ($data['rules'] ?? '') : ($data['chapters'][$name] ?? ''), $sources);
        // The independent reviewer still sees the original, unmasked answer.
        $code = $data['code'] ?? '';
        $count = 0;
        $plain = preg_replace_callback('~(?<!\x60)\x60([^\x60\r\n]{1,80})\x60(?!\x60)~u',
            static function ($match) use ($code, $references, &$count) {
                $part = $match[1];
                if (preg_match('~^[a-zA-Z_]\w*\(\s*(?:[a-zA-Z_]\w*(?:\s*,\s*[a-zA-Z_]\w*)*)?\s*\)$~D', $part)) {
                    foreach ($references as $reference) {
                        if (str_contains($reference, $part)) return '…';
                    }
                }
                if (!preg_match(self::CODE, $part) || $count >= 2 || !str_contains($code, $part)
                    || preg_match('~;|\bdef\b.*:\s*\S~u', $part)) return $match[0];
                ++$count;
                return '…';
            }, $text);
        if ($plain === null) return 'format';
        if (preg_match(self::CODE, $plain)) {
            $unquoted = preg_replace('~\x60[^\x60\r\n]+\x60~u', '…', $plain);
            return $code !== '' && !preg_match(self::CODE, $unquoted) ? 'quotation' : 'solution';
        }

        if (!self::groundedCoordinates($text, $data, $references)) return 'coordinates';
        return null;
    }

    private static function pairs(string $text): array
    {
        preg_match_all('~(?:\(|\[|\bx\s*=\s*)\s*(-?\d+)\s*(?:[,;]\s*(?:y\s*=\s*)?|\]\s*\[\s*)(-?\d+)\s*(?:\)|\]|\b)~iu',
            $text, $matches, PREG_SET_ORDER);
        return array_map(static fn ($match) => [(int)$match[1], (int)$match[2]], $matches);
    }

    private static function groundedCoordinates(string $text, array $data, array $references): bool
    {
        $pairs = self::pairs($text);
        if (!$pairs) return true;
        $turn = $data['turn'] ?? [];
        $known = [$turn['start'] ?? null, $turn['move']['end'] ?? null, $turn['move']['target'] ?? null];
        foreach (['selected_frame','previous_frame','before_move'] as $key) {
            $frame = $turn[$key] ?? [];
            $known[] = $frame['pos'] ?? $frame['position'] ?? [$frame['x'] ?? null, $frame['y'] ?? null];
        }
        foreach ($references as $chapter) {
            $known = array_merge($known, self::pairs($chapter));
        }
        foreach ($pairs as [$x, $y]) {
            // Games may document signed offsets or use different board sizes.
            if (in_array([$x, $y], $known, true)) continue;
            if (($turn['source'] ?? '') === 'local_check' && $x >= 0 && $y >= 0) {
                if (in_array([$x, $y], $turn['state']['moves'] ?? [], true)) continue;
                foreach ([$turn['before'] ?? [], $turn['move']['after'] ?? []] as $board) {
                    if (($board[$x][$y] ?? '.') !== '.') continue 2;
                }
            }
            return false;
        }
        return true;
    }
}
